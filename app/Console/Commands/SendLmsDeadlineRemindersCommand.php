<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Models\ClassEnrollment;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\Student;
use App\Models\User;
use App\Notifications\LmsActivityNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Dispatches 24-hour and 2-hour LMS assignment/quiz/activity deadline reminders
 * to enrolled students who have not yet submitted or been excused.
 */
final class SendLmsDeadlineRemindersCommand extends Command
{
    protected $signature = 'lms:send-deadline-reminders {--now= : Optional ISO/datetime override for testing}';

    protected $description = 'Send 24h and 2h reminders for upcoming LMS assignment deadlines to unsubmitted students';

    public function handle(): int
    {
        if (! Schema::hasTable('class_posts')) {
            return self::SUCCESS;
        }

        $nowInput = $this->option('now');
        $now = is_string($nowInput) && mb_trim($nowInput) !== ''
            ? Carbon::parse($nowInput)
            : now();

        $submittableTypes = [
            ClassPostType::Assignment->value,
            ClassPostType::Activity->value,
            ClassPostType::Quiz->value,
        ];

        $posts = ClassPost::query()
            ->with(['class' => static fn ($q) => $q->withoutGlobalScopes()])
            ->whereIn('type', $submittableTypes)
            ->where(static function ($q): void {
                $q->whereNull('publication_status')
                    ->orWhere('publication_status', ClassPostPublicationStatus::Published->value);
            })
            ->whereNotNull('due_at')
            ->where('due_at', '>', $now)
            ->where('due_at', '<=', $now->copy()->addHours(24))
            ->get();

        $sentCount = 0;

        foreach ($posts as $post) {
            $class = $post->class;
            if ($class === null || $post->due_at === null) {
                continue;
            }

            $minutesUntil = (int) round(($post->due_at->timestamp - $now->timestamp) / 60);
            $bucket = $minutesUntil <= 120 ? '2h' : '24h';

            $enrollmentQuery = ClassEnrollment::withoutSchoolScope()
                ->where('class_id', $class->id)
                ->where(static function ($q): void {
                    $q->whereNull('status')->orWhere('status', true);
                })
                ->where(static function ($q): void {
                    $q->whereNull('enrollment_status')
                        ->orWhereNotIn('enrollment_status', [
                            ClassEnrollment::STATUS_DROPPED,
                            ClassEnrollment::STATUS_WITHDRAWN,
                        ]);
                });

            if ($post->audience_mode === 'specific_students' && is_array($post->assigned_student_ids) && $post->assigned_student_ids !== []) {
                $enrollmentQuery->whereIn('id', array_map(intval(...), $post->assigned_student_ids));
            }

            $studentIds = $enrollmentQuery->pluck('student_id')->filter()->unique()->values()->all();
            if ($studentIds === []) {
                continue;
            }

            $completedStudentIds = ClassPostSubmission::query()
                ->where('class_post_id', $post->id)
                ->whereIn('student_id', $studentIds)
                ->where(static function ($q): void {
                    $q->whereIn('status', ['submitted', 'graded'])
                        ->orWhere('is_excused', true);
                })
                ->pluck('student_id')
                ->map(intval(...))
                ->all();

            $pendingStudentIds = array_values(array_diff(array_map(intval(...), $studentIds), $completedStudentIds));
            if ($pendingStudentIds === []) {
                continue;
            }

            $students = Student::withoutSchoolScope()
                ->whereIn('id', $pendingStudentIds)
                ->get(['id', 'user_id', 'email']);

            $courseLabel = mb_trim((string) ($class->subject_code ?? "Class #{$class->id}"));
            $leadLabel = $bucket === '2h' ? 'Due in less than 2 hours' : 'Due within 24 hours';

            foreach ($students as $student) {
                $dedupeKey = "koakademy:lms_deadline:{$bucket}:post:{$post->id}:student:{$student->id}";
                if (! Cache::add($dedupeKey, true, now()->addHours($bucket === '2h' ? 6 : 30))) {
                    continue;
                }

                $user = $student->user_id !== null
                    ? User::query()->whereNull('suspended_at')->find($student->user_id)
                    : (filled($student->email)
                        ? User::query()->whereNull('suspended_at')->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $student->email))])->first()
                        : null);

                if (! $user instanceof User) {
                    continue;
                }

                $user->notify(new LmsActivityNotification(
                    title: "{$courseLabel} · {$leadLabel}",
                    message: "\"{$post->title}\" is due {$post->due_at->format('M j, g:i A')}.",
                    activityType: 'lms_deadline_reminder',
                    actionUrl: "/student/classes/{$class->id}",
                    meta: [
                        'class_id' => (int) $class->id,
                        'post_id' => (int) $post->id,
                        'bucket' => $bucket,
                        'due_at' => $post->due_at->toIso8601String(),
                    ],
                    channelId: 'ko_academic',
                    category: 'lms',
                ));
                $sentCount++;
            }
        }

        $this->info("Dispatched {$sentCount} LMS deadline reminder(s).");

        return self::SUCCESS;
    }
}
