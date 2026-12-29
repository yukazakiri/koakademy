<?php

declare(strict_types=1);

namespace App\Learning;

use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Enums\UserRole;
use App\Models\ClassComment;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\Faculty;
use App\Models\Student;
use App\Models\User;
use App\Notifications\LmsActivityNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Safely dispatches classroom LMS lifecycle notifications to students and faculty.
 * Wrapped defensively so notification transport issues never fail core LMS writes.
 */
final class LmsNotificationService
{
    public function notifyPostPublished(Classes $class, ClassPost $post): void
    {
        try {
            $pubStatus = is_string($post->publication_status) ? $post->publication_status : ClassPostPublicationStatus::Published->value;
            if ($pubStatus !== ClassPostPublicationStatus::Published->value) {
                return;
            }
            if ($post->published_at !== null && $post->published_at->isFuture()) {
                return;
            }

            $users = $this->resolveTargetStudentUsers($class, $post);
            if ($users === []) {
                return;
            }

            $type = $post->type instanceof ClassPostType ? $post->type->value : (string) $post->type;
            $typeLabel = ucfirst($type);
            $courseLabel = mb_trim((string) ($class->subject_code ?? "Class #{$class->id}"));
            $dueLabel = $post->due_at !== null
                ? ' · Due '.$post->due_at->format('M j, g:i A')
                : ($post->due_date !== null ? ' · Due '.$post->due_date->format('M j') : '');

            Notification::send($users, new LmsActivityNotification(
                title: "{$courseLabel} · New {$typeLabel}",
                message: mb_trim((string) $post->title).$dueLabel,
                activityType: 'lms_post_published',
                actionUrl: "/student/classes/{$class->id}",
                meta: [
                    'class_id' => (int) $class->id,
                    'post_id' => (int) $post->id,
                    'subject_code' => $courseLabel,
                    'post_type' => $type,
                ],
                channelId: 'ko_academic',
                category: 'lms',
            ));
        } catch (Throwable) {
            // Never block post publishing if notifications fail.
        }
    }

    public function notifySubmissionReceived(Classes $class, ClassPost $post, Student $student, ClassPostSubmission $submission): void
    {
        try {
            $facultyUser = $this->resolveFacultyUser($class);
            if (! $facultyUser instanceof User) {
                return;
            }

            $studentName = mb_trim((string) ($student->full_name ?: "{$student->first_name} {$student->last_name}")) ?: "Student #{$student->id}";
            $courseLabel = mb_trim((string) ($class->subject_code ?? "Class #{$class->id}"));
            $lateTag = $submission->is_late ? ' (Late)' : '';

            $facultyUser->notify(new LmsActivityNotification(
                title: "{$courseLabel} · Submission Received",
                message: "{$studentName} submitted \"{$post->title}\"{$lateTag}.",
                activityType: 'lms_submission_received',
                actionUrl: "/faculty/classes/{$class->id}",
                meta: [
                    'class_id' => (int) $class->id,
                    'post_id' => (int) $post->id,
                    'submission_id' => (int) $submission->id,
                    'student_id' => (int) $student->id,
                    'subject_code' => $courseLabel,
                    'is_late' => (bool) $submission->is_late,
                ],
                channelId: 'ko_academic',
                category: 'lms',
            ));
        } catch (Throwable) {
            // Never block student submission if notifications fail.
        }
    }

    public function notifySubmissionGraded(ClassPostSubmission $submission): void
    {
        try {
            $submission->loadMissing(['classPost.class', 'student']);
            $post = $submission->classPost;
            $student = $submission->student;
            if (! $post instanceof ClassPost || ! $student instanceof Student) {
                return;
            }

            $studentUser = $this->resolveStudentUser($student);
            if (! $studentUser instanceof User) {
                return;
            }

            $class = $post->class;
            $courseLabel = mb_trim((string) ($class?->subject_code ?? "Class #{$post->class_id}"));
            $scoreSummary = $submission->is_excused
                ? 'Marked as excused'
                : ($submission->points !== null
                    ? ($post->total_points !== null
                        ? "Scored {$submission->points} / {$post->total_points}"
                        : "Scored {$submission->points}")
                    : 'Graded and returned');

            $studentUser->notify(new LmsActivityNotification(
                title: "{$courseLabel} · Graded: {$post->title}",
                message: $scoreSummary.($submission->feedback ? " — {$submission->feedback}" : ''),
                activityType: 'lms_submission_graded',
                actionUrl: "/student/classes/{$post->class_id}",
                meta: [
                    'class_id' => (int) $post->class_id,
                    'post_id' => (int) $post->id,
                    'submission_id' => (int) $submission->id,
                    'subject_code' => $courseLabel,
                    'is_excused' => (bool) $submission->is_excused,
                ],
                channelId: 'ko_academic',
                category: 'grades',
            ));
        } catch (Throwable) {
            // Never block grading if notifications fail.
        }
    }

    public function notifyCommentPosted(Classes $class, ClassPost $post, ClassComment $comment, User $author): void
    {
        try {
            $courseLabel = mb_trim((string) ($class->subject_code ?? "Class #{$class->id}"));
            $snippet = mb_strimwidth(mb_trim((string) $comment->body), 0, 120, '…');
            $isPrivate = $comment->visibility === 'private';

            $recipients = [];
            if ($author->isStudentRole()) {
                $facultyUser = $this->resolveFacultyUser($class);
                if ($facultyUser instanceof User && (int) $facultyUser->id !== (int) $author->id) {
                    $recipients[] = $facultyUser;
                }
            } elseif ($isPrivate && $comment->student_id !== null) {
                $student = Student::withoutSchoolScope()->find($comment->student_id);
                $studentUser = $student instanceof Student ? $this->resolveStudentUser($student) : null;
                if ($studentUser instanceof User && (int) $studentUser->id !== (int) $author->id) {
                    $recipients[] = $studentUser;
                }
            } else {
                foreach ($this->resolveTargetStudentUsers($class, $post) as $u) {
                    if ((int) $u->id !== (int) $author->id) {
                        $recipients[] = $u;
                    }
                }
            }

            if ($recipients === []) {
                return;
            }

            $prefix = $isPrivate ? 'Private comment' : 'Class comment';
            $actionBase = $author->isStudentRole() ? '/faculty/classes/' : '/student/classes/';

            $meta = [
                'class_id' => (int) $class->id,
                'post_id' => (int) $post->id,
                'comment_id' => (int) $comment->id,
                'visibility' => (string) $comment->visibility,
                'subject_code' => $courseLabel,
            ];
            if ($comment->student_id !== null) {
                $meta['student_id'] = (int) $comment->student_id;
            }

            Notification::send($recipients, new LmsActivityNotification(
                title: "{$courseLabel} · {$prefix} on {$post->title}",
                message: "{$author->name}: {$snippet}",
                activityType: 'lms_comment_posted',
                actionUrl: "{$actionBase}{$class->id}",
                meta: $meta,
                channelId: 'ko_academic',
                category: 'lms',
            ));
        } catch (Throwable) {
            // Never block commenting if notifications fail.
        }
    }

    public function resolveFacultyUser(Classes $class): ?User
    {
        if ($class->faculty_id === null) {
            return null;
        }

        $faculty = Faculty::withoutSchoolScope()->find($class->faculty_id);
        if (! $faculty instanceof Faculty) {
            return null;
        }

        $email = mb_strtolower(mb_trim((string) ($faculty->email ?? '')));
        if ($email !== '') {
            $byEmail = User::query()->whereNull('suspended_at')->whereRaw('LOWER(email) = ?', [$email])->first();
            if ($byEmail instanceof User && $this->isEligibleFacultyUser($byEmail)) {
                return $byEmail;
            }
        }

        $excludedRoles = [
            UserRole::Student->value,
            UserRole::GraduateStudent->value,
            UserRole::ShsStudent->value,
            UserRole::User->value,
        ];

        $candidates = User::query()
            ->whereNull('suspended_at')
            ->where('record_id', (string) $faculty->id)
            ->whereNotNull('role')
            ->whereNotIn('role', $excludedRoles)
            ->get();

        $match = $this->pickBestFacultyCandidate($candidates, $faculty, $email);

        if (! $match instanceof User && filled($faculty->faculty_id_number)) {
            $idNumCandidates = User::query()
                ->whereNull('suspended_at')
                ->where('faculty_id_number', (string) $faculty->faculty_id_number)
                ->whereNotNull('role')
                ->whereNotIn('role', $excludedRoles)
                ->get();

            $match = $this->pickBestFacultyCandidate($idNumCandidates, $faculty, $email);
        }

        return $match;
    }

    /**
     * @return list<User>
     */
    private function resolveTargetStudentUsers(Classes $class, ClassPost $post): array
    {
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
            return [];
        }

        $students = Student::withoutSchoolScope()
            ->whereIn('id', $studentIds)
            ->get(['id', 'user_id', 'email']);

        $userIds = $students->pluck('user_id')->filter()->map(intval(...))->unique()->values()->all();
        $emails = $students
            ->whereNull('user_id')
            ->pluck('email')
            ->filter(static fn (mixed $e): bool => is_string($e) && mb_trim($e) !== '')
            ->map(static fn (string $e): string => mb_strtolower(mb_trim($e)))
            ->unique()
            ->values()
            ->all();

        $users = collect();
        if ($userIds !== []) {
            $users = $users->merge(User::query()->whereIn('id', $userIds)->whereNull('suspended_at')->get());
        }
        if ($emails !== []) {
            $users = $users->merge(
                User::query()
                    ->whereNull('suspended_at')
                    ->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(email)'), $emails)
                    ->get(),
            );
        }

        return $users->unique('id')->values()->all();
    }

    private function resolveStudentUser(Student $student): ?User
    {
        if ($student->user_id !== null) {
            return User::query()->whereNull('suspended_at')->find($student->user_id);
        }

        $email = mb_strtolower(mb_trim((string) ($student->email ?? '')));
        if ($email === '') {
            return null;
        }

        return User::query()->whereNull('suspended_at')->whereRaw('LOWER(email) = ?', [$email])->first();
    }

    private function isEligibleFacultyUser(User $user): bool
    {
        return ! $user->isStudentRole() && ($user->isFaculty() || $user->canAccessAdminPortal());
    }

    /**
     * @param  Collection<int, User>  $candidates
     */
    private function pickBestFacultyCandidate(Collection $candidates, Faculty $faculty, string $normalizedEmail): ?User
    {
        $eligible = $candidates->filter(function (User $candidate) use ($faculty, $normalizedEmail): bool {
            if (! $this->isEligibleFacultyUser($candidate)) {
                return false;
            }

            if ($faculty->school_id !== null && $candidate->school_id !== null && ! $candidate->hasAccessToOrganization((int) $faculty->school_id)) {
                return false;
            }

            // Pure faculty accounts (UserRole::Faculty/Professor/etc.) explicitly link record_id/faculty_id_number
            // to faculties.id even if their login email was updated; non-faculty admin accounts require email alignment.
            if (! $candidate->isFaculty() && $normalizedEmail !== '' && mb_strtolower(mb_trim((string) $candidate->email)) !== $normalizedEmail) {
                return false;
            }

            return true;
        });

        return $eligible->first(static fn (User $u): bool => $u->isFaculty()) ?? $eligible->first();
    }
}
