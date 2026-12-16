<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;

final class CalendarScheduleService
{
    /**
     * @var array<string, int>
     */
    private const array WEEKDAY_NUMBERS = [
        'monday' => 1, 'mon' => 1,
        'tuesday' => 2, 'tue' => 2,
        'wednesday' => 3, 'wed' => 3,
        'thursday' => 4, 'thu' => 4,
        'friday' => 5, 'fri' => 5,
        'saturday' => 6, 'sat' => 6,
        'sunday' => 7, 'sun' => 7,
    ];

    public function __construct(
        private readonly GeneralSettingsService $generalSettings,
        private readonly ApplicationIntegrationSettingsService $integrationSettings,
    ) {}

    /**
     * Resolve the date boundaries of the given user's academic period.
     *
     * Without a user, the authenticated or global period is used. A null
     * boundary means the institution has not configured the school calendar;
     * callers must not invent one.
     *
     * @return array{starts_at: CarbonImmutable|null, ends_at: CarbonImmutable|null}
     */
    public function getAcademicPeriodBounds(?User $user = null): array
    {
        if (! $user instanceof User) {
            return $this->generalSettings->getCurrentAcademicPeriodDates();
        }

        return $this->generalSettings->getCurrentAcademicPeriodDates(
            $this->generalSettings->getCurrentSchoolYearString($user),
            $this->generalSettings->getCurrentSemester($user),
        );
    }

    /**
     * Build the calendar occurrences for a student or faculty member.
     *
     * Each entry describes one weekly class meeting. UIDs are derived from the
     * user, class and schedule row so they survive refreshes and list reorderings.
     *
     * @return list<array{
     *     uid: string,
     *     title: string,
     *     room: string,
     *     description: string,
     *     starts_at: CarbonImmutable,
     *     ends_at: CarbonImmutable,
     *     rrule: string,
     *     recurrence_until: CarbonImmutable|null,
     * }>
     */
    public function getOccurrences(User $user): array
    {
        $period = $this->getAcademicPeriodBounds($user);
        $schoolYear = $this->generalSettings->getCurrentSchoolYearString($user);
        $semester = $this->generalSettings->getCurrentSemester($user);
        $now = CarbonImmutable::now((string) config('app.timezone', 'UTC'));
        $rruleWeeks = max(1, $this->integrationSettings->getCalendarFeedRruleWeeks());
        $occurrences = [];

        $student = Student::query()
            ->where('email', $user->email)
            ->orWhere('user_id', $user->id)
            ->first();

        if ($student instanceof Student) {
            $enrollments = $student->classEnrollments()
                ->forAcademicPeriod($schoolYear, $semester)
                ->with([
                    'class.subject',
                    'class.subjectByCode',
                    'class.subjectByCodeFallback',
                    'class.shsSubject',
                    'class.faculty',
                    'class.schedules.room',
                    'class.room',
                ])
                ->get()
                ->filter(fn (ClassEnrollment $enrollment): bool => in_array(
                    $enrollment->resolvedEnrollmentStatus(),
                    ClassEnrollment::ACTIVE_ENROLLMENT_STATUSES,
                    true,
                ));

            foreach ($enrollments as $enrollment) {
                $class = $enrollment->class;

                if (! $class instanceof Classes) {
                    continue;
                }

                $this->appendClassOccurrences(
                    $class,
                    $user,
                    'student',
                    'Class',
                    $period,
                    $now,
                    $rruleWeeks,
                    $occurrences,
                );
            }
        }

        $faculty = Faculty::query()->where('email', $user->email)->first();

        if ($faculty instanceof Faculty) {
            $classes = $faculty->classes()
                ->forAcademicPeriod($schoolYear, $semester)
                ->with([
                    'subject',
                    'subjectByCode',
                    'subjectByCodeFallback',
                    'shsSubject',
                    'schedules.room',
                ])
                ->get();

            foreach ($classes as $class) {
                $this->appendClassOccurrences(
                    $class,
                    $user,
                    'faculty',
                    'Teaching',
                    $period,
                    $now,
                    $rruleWeeks,
                    $occurrences,
                );
            }
        }

        return $occurrences;
    }

    /**
     * @param  array{starts_at: CarbonImmutable|null, ends_at: CarbonImmutable|null}  $period
     * @param  list<array{
     *     uid: string,
     *     title: string,
     *     room: string,
     *     description: string,
     *     starts_at: CarbonImmutable,
     *     ends_at: CarbonImmutable,
     *     rrule: string,
     *     recurrence_until: CarbonImmutable|null,
     * }>  $occurrences
     */
    private function appendClassOccurrences(
        Classes $class,
        User $user,
        string $role,
        string $titlePrefix,
        array $period,
        CarbonImmutable $now,
        int $rruleWeeks,
        array &$occurrences,
    ): void {
        $class->loadMissing([
            'subject',
            'subjectByCode',
            'subjectByCodeFallback',
            'shsSubject',
            'schedules.room',
        ]);

        $subject = $class->subject
            ?? $class->subjectByCode
            ?? $class->subjectByCodeFallback
            ?? $class->shsSubject;
        $subjectTitle = $subject?->title ?? $class->subject_code ?? 'Class';
        $title = "{$titlePrefix}: {$subjectTitle}";
        $description = 'Section: '.($class->section ?? 'N/A');

        foreach ($class->schedules as $schedule) {
            if (! $schedule->start_time || ! $schedule->end_time || ! $schedule->day_of_week) {
                continue;
            }

            $status = mb_strtolower((string) ($schedule->status ?? 'published'));

            if (in_array($status, ['draft', 'cancelled'], true)) {
                continue;
            }

            $dayNumber = self::WEEKDAY_NUMBERS[mb_strtolower(mb_trim((string) $schedule->day_of_week))] ?? null;

            if ($dayNumber === null) {
                continue;
            }

            $first = $this->firstOccurrence(
                $dayNumber,
                (int) $schedule->start_time->format('H'),
                (int) $schedule->start_time->format('i'),
                (int) $schedule->start_time->format('s'),
                $now,
                $period['starts_at'],
            );

            if ($period['ends_at'] !== null) {
                $last = $this->lastOccurrence($first, $period['ends_at']);

                if ($last === null) {
                    continue;
                }

                $until = $last->setTimezone('UTC');
                $rrule = 'FREQ=WEEKLY;UNTIL='.$until->format('Ymd\THis\Z');
            } else {
                $until = null;
                $rrule = "FREQ=WEEKLY;COUNT={$rruleWeeks}";
            }

            $endsAt = $first->setTime(
                (int) $schedule->end_time->format('H'),
                (int) $schedule->end_time->format('i'),
                (int) $schedule->end_time->format('s'),
            );

            if ($endsAt->lessThanOrEqualTo($first)) {
                $endsAt = $endsAt->addDay();
            }

            $uid = md5("calendar-feed:{$role}:{$user->id}:class:{$class->id}:schedule:{$schedule->id}")
                .'@koakademy.edu';

            $occurrences[] = [
                'uid' => $uid,
                'title' => $title,
                'room' => $schedule->room?->name ?? 'TBA',
                'description' => $description,
                'starts_at' => $first,
                'ends_at' => $endsAt,
                'rrule' => $rrule,
                'recurrence_until' => $until,
            ];
        }
    }

    private function firstOccurrence(
        int $dayNumber,
        int $hour,
        int $minute,
        int $second,
        CarbonImmutable $now,
        ?CarbonImmutable $periodStart,
    ): CarbonImmutable {
        $base = $now->startOfDay();

        if ($periodStart !== null && $periodStart->startOfDay()->greaterThan($base)) {
            $base = $periodStart->startOfDay();
        }

        $daysUntil = ($dayNumber - $base->dayOfWeekIso + 7) % 7;
        $occurrence = $base->addDays($daysUntil)->setTime($hour, $minute, $second);

        // A meeting earlier today has already started; the next weekly occurrence is due.
        if ($occurrence->isSameDay($now) && $occurrence->lessThanOrEqualTo($now)) {
            $occurrence = $occurrence->addWeek();
        }

        return $occurrence;
    }

    private function lastOccurrence(CarbonImmutable $first, CarbonImmutable $periodEnd): ?CarbonImmutable
    {
        if ($first->greaterThan($periodEnd)) {
            return null;
        }

        $daysBetween = (int) $first->startOfDay()->diffInDays($periodEnd->startOfDay());

        return $first->addWeeks(intdiv(max(0, $daysBetween), 7));
    }
}
