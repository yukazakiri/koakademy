<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentTuition;
use App\Models\User;
use App\Notifications\LmsActivityNotification;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Sends 7-day, 1-day, and overdue tuition installment reminders to students with an open balance.
 */
final class SendTuitionDueRemindersCommand extends Command
{
    protected $signature = 'finance:send-tuition-reminders {--now= : Optional ISO/datetime override for testing}';

    protected $description = 'Send 7d, 1d, and overdue tuition due-date reminders to students with remaining balances';

    public function handle(): int
    {
        if (! Schema::hasTable((new StudentTuition)->getTable())) {
            return self::SUCCESS;
        }

        $nowInput = $this->option('now');
        $now = is_string($nowInput) && mb_trim($nowInput) !== ''
            ? Carbon::parse($nowInput)
            : now();

        $general = GeneralSetting::query()->first();
        $globalTermEnd = $general?->school_ending_date ? Carbon::parse((string) $general->school_ending_date)->endOfDay() : null;

        /** @var array<int, ?Carbon> $schoolDueDateCache */
        $schoolDueDateCache = [];
        $sentCount = 0;

        StudentTuition::withoutGlobalScopes()
            ->where('total_balance', '>', 0)
            ->with(['student' => static fn ($q) => $q->withoutSchoolScope()])
            ->chunkById(200, function (EloquentCollection $tuitions) use ($now, $globalTermEnd, &$schoolDueDateCache, &$sentCount): void {
                foreach ($tuitions as $tuition) {
                    $balance = (float) $tuition->total_balance;
                    if ($balance <= 0.0 || ! $tuition->student instanceof Student) {
                        continue;
                    }

                    $student = $tuition->student;
                    $schoolId = $student->school_id !== null ? (int) $student->school_id : 0;
                    $termEnd = $this->resolveTermEndForSchool($schoolId, $globalTermEnd, $schoolDueDateCache);
                    if ($termEnd === null) {
                        continue;
                    }

                    $daysUntil = (int) floor(($termEnd->copy()->startOfDay()->timestamp - $now->copy()->startOfDay()->timestamp) / 86400);
                    $milestone = match (true) {
                        $daysUntil === 7 => '7d',
                        $daysUntil === 1 => '1d',
                        $daysUntil < 0 && ($daysUntil === -1 || $daysUntil % 7 === 0) => 'overdue',
                        default => null,
                    };

                    if ($milestone === null) {
                        continue;
                    }

                    $dedupeKey = "koakademy:tuition_reminder:{$milestone}:{$now->format('Y-m-d')}:tuition:{$tuition->id}";
                    if (! Cache::add($dedupeKey, true, now()->addDays(5))) {
                        continue;
                    }

                    $user = $this->resolveStudentUser($student);
                    if (! $user instanceof User) {
                        continue;
                    }

                    $formattedBalance = '₱'.number_format($balance, 2);
                    $title = match ($milestone) {
                        '7d' => 'Tuition balance due in 7 days',
                        '1d' => 'Tuition balance due tomorrow',
                        default => 'Overdue tuition balance reminder',
                    };
                    $message = match ($milestone) {
                        'overdue' => "Remaining balance of {$formattedBalance} is past the {$termEnd->format('M j, Y')} due date. Visit Finance to settle or upload a receipt.",
                        default => "Remaining balance of {$formattedBalance} is due on {$termEnd->format('M j, Y')}. Visit Finance to review your statement.",
                    };

                    $user->notify(new LmsActivityNotification(
                        title: $title,
                        message: $message,
                        activityType: 'tuition_due_reminder',
                        actionUrl: '/student/tuition',
                        meta: [
                            'student_tuition_id' => (int) $tuition->id,
                            'balance' => round($balance, 2),
                            'milestone' => $milestone,
                            'due_date' => $termEnd->toDateString(),
                        ],
                        channelId: 'ko_finance',
                        category: 'finance',
                    ));
                    $sentCount++;
                }
            });

        $this->info("Dispatched {$sentCount} tuition due reminder(s).");

        return self::SUCCESS;
    }

    /**
     * @param  array<int, ?Carbon>  $cache
     */
    private function resolveTermEndForSchool(int $schoolId, ?Carbon $globalTermEnd, array &$cache): ?Carbon
    {
        if (array_key_exists($schoolId, $cache)) {
            return $cache[$schoolId];
        }

        $resolved = $globalTermEnd;
        if ($schoolId > 0) {
            try {
                $school = School::query()->find($schoolId);
                if ($school instanceof School && is_array($school->metadata)) {
                    $rawDate = $school->metadata['tuition_due_date']
                        ?? $school->metadata['school_ending_date']
                        ?? null;
                    if (is_string($rawDate) && mb_trim($rawDate) !== '') {
                        $resolved = Carbon::parse($rawDate)->endOfDay();
                    }
                }
            } catch (Throwable) {
                $resolved = $globalTermEnd;
            }
        }

        return $cache[$schoolId] = $resolved;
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

        return User::query()
            ->whereNull('suspended_at')
            ->whereRaw('LOWER(email) = ?', [$email])
            ->when(
                $student->school_id !== null,
                static fn ($q) => $q->where(static function ($nested) use ($student): void {
                    $nested->where('school_id', $student->school_id)->orWhereNull('school_id');
                }),
            )
            ->first();
    }
}
