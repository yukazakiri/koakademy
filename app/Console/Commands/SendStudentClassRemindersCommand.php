<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\EnrollmentPeriod;
use App\Models\Faculty;
use App\Models\MobileDeviceToken;
use App\Models\Schedule;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Notifications\StudentClassReminderNotification;
use App\Services\GeneralSettingsService;
use App\Services\Push\FcmPushService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Automatically notifies enrolled students and teaching faculty when they have scheduled classes today:
 * 1. Daily morning briefing (default 07:00 in each user's device timezone) summarizing today's classes.
 * 2. Upcoming class reminder (respecting each device's reminder_minutes_before 5..120 & timezone).
 *
 * Scopes classes per-school active term, respects class_reminders_enabled and quiet hours,
 * and delivers simultaneously to the database inbox, Pusher/Reverb broadcast channel, and FCM push.
 */
final class SendStudentClassRemindersCommand extends Command
{
    protected $signature = 'students:send-class-reminders
        {--lead-minutes= : Explicit override for minutes before class start (otherwise uses per-device preference)}
        {--morning-hour= : Hour (0-23) to dispatch the daily "classes today" summary (defaults to config)}
        {--now= : Optional ISO/datetime override for testing (e.g. "2026-12-03 08:45")}
        {--morning-only : Only dispatch the daily morning class summary}
        {--upcoming-only : Only dispatch pre-class countdown reminders}';

    protected $description = 'Send realtime push and in-app reminders to students and faculty for today\'s scheduled classes';

    public function handle(FcmPushService $fcm, GeneralSettingsService $settings): int
    {
        $nowInput = $this->option('now');
        $baseNow = is_string($nowInput) && mb_trim($nowInput) !== ''
            ? Carbon::parse($nowInput)
            : now();

        $explicitLead = $this->option('lead-minutes');
        $overrideLeadMinutes = $explicitLead !== null && $explicitLead !== ''
            ? max(5, min(120, (int) $explicitLead))
            : null;
        $defaultLeadMinutes = max(5, min(120, (int) config('mobile.fcm.default_lead_minutes', 15)));

        $morningHour = max(
            0,
            min(23, (int) ($this->option('morning-hour') !== null ? $this->option('morning-hour') : config('mobile.fcm.daily_briefing_hour', 7))),
        );

        $morningOnly = (bool) $this->option('morning-only');
        $upcomingOnly = (bool) $this->option('upcoming-only');

        // Load candidate schedules across today and adjacent day (for devices in different timezones)
        $candidateDays = collect([
            $baseNow->copy()->subDay(),
            $baseNow,
            $baseNow->copy()->addDay(),
        ])->flatMap(static fn (Carbon $d): array => [
            mb_strtolower($d->format('l')),
            mb_strtolower($d->format('D')),
        ])->unique()->values()->all();

        $schoolTermCache = [];
        $allSchedules = Schedule::query()
            ->with([
                'room' => static fn ($q) => $q->withoutGlobalScopes()->select(['id', 'name', 'building']),
                'class' => static fn ($q) => $q->withoutGlobalScopes()->with([
                    'subject' => static fn ($sq) => $sq->withoutGlobalScopes()->select(['id', 'code', 'title']),
                    'subjectByCode' => static fn ($sq) => $sq->withoutGlobalScopes()->select(['id', 'code', 'title']),
                    'subjectByCodeFallback' => static fn ($sq) => $sq->withoutGlobalScopes()->select(['id', 'code', 'title']),
                    'shsSubject' => static fn ($sq) => $sq->withoutGlobalScopes()->select(['id', 'code', 'title']),
                    'room' => static fn ($rq) => $rq->withoutGlobalScopes()->select(['id', 'name']),
                ]),
            ])
            ->where(static function ($q) use ($candidateDays): void {
                foreach ($candidateDays as $dayToken) {
                    $q->orWhereRaw('LOWER(day_of_week) = ?', [$dayToken]);
                    if (mb_strlen($dayToken) === 3) {
                        $q->orWhereRaw('LOWER(day_of_week) LIKE ?', [$dayToken.'%']);
                    }
                }
            })
            ->where(static function ($q): void {
                $q->whereNull('status')
                    ->orWhereRaw('LOWER(status) != ?', ['cancelled']);
            })
            ->get()
            ->filter(function (Schedule $schedule) use ($settings, &$schoolTermCache): bool {
                $cls = $schedule->class;
                if ($cls === null) {
                    return false;
                }

                $schoolId = $cls->school_id !== null ? (int) $cls->school_id : 0;
                if (! array_key_exists($schoolId, $schoolTermCache)) {
                    $schoolTermCache[$schoolId] = $this->resolveActiveTermForSchool(
                        $schoolId > 0 ? $schoolId : null,
                        $settings,
                    );
                }

                $activeTerm = $schoolTermCache[$schoolId];
                $normalizedClassYear = preg_replace('/\s+/', '', (string) $cls->school_year);
                $normalizedSchoolYear = preg_replace('/\s+/', '', (string) $activeTerm['school_year']);
                if ($normalizedClassYear !== '' && $normalizedSchoolYear !== '' && $normalizedClassYear !== $normalizedSchoolYear) {
                    return false;
                }
                if ($cls->semester !== null && $activeTerm['semester'] > 0 && (int) $cls->semester !== $activeTerm['semester']) {
                    return false;
                }

                return true;
            })
            ->values();

        if ($allSchedules->isEmpty()) {
            $this->info('No active classes scheduled for the current period.');

            return self::SUCCESS;
        }

        $classIds = $allSchedules->pluck('class_id')->filter()->unique()->values()->all();
        $enrollmentsByClass = ClassEnrollment::withoutSchoolScope()
            ->whereIn('class_id', $classIds)
            ->activeForNotices()
            ->with(['student' => static fn ($q) => $q->withoutSchoolScope()])
            ->get()
            ->groupBy('class_id');

        $facultyIds = $allSchedules
            ->map(static fn (Schedule $s) => $s->class?->faculty_id)
            ->filter()
            ->unique()
            ->values()
            ->all();
        $facultiesById = $facultyIds === []
            ? collect()
            : Faculty::withoutSchoolScope()->whereIn('id', $facultyIds)->get()->keyBy('id');

        /** @var array<int, array{user: User, role: 'student'|'faculty', schedules: list<Schedule>}> $userSchedules */
        $userSchedules = [];
        $userCache = [];

        foreach ($allSchedules as $schedule) {
            $cls = $schedule->class;
            if ($cls === null) {
                continue;
            }

            // 1. Enrolled students
            $enrollments = $enrollmentsByClass->get($schedule->class_id, collect());
            foreach ($enrollments as $enrollment) {
                $student = $enrollment->student;
                if (! $student instanceof Student) {
                    continue;
                }
                $user = $this->resolveStudentUser($student, $userCache);
                if (! $user instanceof User || $user->suspended_at !== null) {
                    continue;
                }

                if (! isset($userSchedules[$user->id])) {
                    $userSchedules[$user->id] = ['user' => $user, 'role' => 'student', 'schedules' => []];
                }
                $userSchedules[$user->id]['schedules'][] = $schedule;
            }

            // 2. Assigned teaching faculty
            if ($cls->faculty_id !== null) {
                $faculty = $facultiesById->get($cls->faculty_id);
                if ($faculty instanceof Faculty) {
                    $facultyUser = $this->resolveFacultyUser($faculty, $userCache);
                    if ($facultyUser instanceof User && $facultyUser->suspended_at === null) {
                        if (! isset($userSchedules[$facultyUser->id])) {
                            $userSchedules[$facultyUser->id] = ['user' => $facultyUser, 'role' => 'faculty', 'schedules' => []];
                        }
                        $userSchedules[$facultyUser->id]['schedules'][] = $schedule;
                    }
                }
            }
        }

        if ($userSchedules === []) {
            $this->info('No eligible users found for scheduled classes.');

            return self::SUCCESS;
        }

        $devicesByUser = Schema::hasTable('mobile_device_tokens')
            ? MobileDeviceToken::query()
                ->whereIn('user_id', array_keys($userSchedules))
                ->get()
                ->groupBy('user_id')
            : collect();

        $morningSent = 0;
        $upcomingSent = 0;

        foreach ($userSchedules as $userId => $entry) {
            /** @var User $user */
            $user = $entry['user'];
            $role = $entry['role'];
            $isFaculty = $role === 'faculty';

            /** @var Collection<int, MobileDeviceToken> $allUserDevices */
            $allUserDevices = $devicesByUser->get($userId, collect());

            // If the user has registered mobile devices and explicitly disabled class reminders on ALL of them, respect that choice.
            if ($allUserDevices->isNotEmpty() && $allUserDevices->every(static fn (MobileDeviceToken $d): bool => ! (bool) $d->class_reminders_enabled)) {
                continue;
            }

            $enabledDevices = $allUserDevices->filter(static fn (MobileDeviceToken $d): bool => (bool) $d->class_reminders_enabled)->values();

            // Determine timezone & lead minutes from the user's primary enabled device (or defaults if web-only user)
            $primaryDevice = $enabledDevices->sortByDesc('last_seen_at')->first();
            $timezone = $primaryDevice instanceof MobileDeviceToken
                ? $primaryDevice->resolvedTimezone()
                : (string) config('app.timezone', 'UTC');
            $localNow = $baseNow->copy()->timezone($timezone);
            $dayFull = $localNow->format('l');
            $dayShort = $localNow->format('D');
            $dateKey = $localNow->format('Y-m-d');

            $leadMinutes = $overrideLeadMinutes ?? (
                $primaryDevice instanceof MobileDeviceToken
                    ? max(5, min(120, (int) ($primaryDevice->reminder_minutes_before ?: $defaultLeadMinutes)))
                    : $defaultLeadMinutes
            );

            $slots = [];
            foreach ($entry['schedules'] as $schedule) {
                if (! $this->matchesLocalDay($schedule->day_of_week, $dayFull, $dayShort)) {
                    continue;
                }
                $startAt = $this->parseTodayTime($schedule->start_time, $localNow);
                if ($startAt === null) {
                    continue;
                }
                $endAt = $this->parseTodayTime($schedule->end_time, $localNow);

                $cls = $schedule->class;
                $subject = $cls?->subject ?? $cls?->subjectByCode ?? $cls?->subjectByCodeFallback ?? $cls?->shsSubject;
                $code = mb_trim((string) ($subject?->code ?? $cls?->subject_code ?? 'Class'));
                $title = mb_trim((string) ($subject?->title ?? $code));
                $section = mb_trim((string) ($cls?->section ?? ''));
                $room = $schedule->isOnline()
                    ? 'Online'
                    : mb_trim((string) ($schedule->room?->name ?? $cls?->room?->name ?? 'TBA'));

                $slots[] = [
                    'schedule_id' => (int) $schedule->id,
                    'class_id' => (int) ($cls?->id ?? 0),
                    'code' => $code,
                    'section' => $section,
                    'title' => $title,
                    'room' => $room !== '' ? $room : 'TBA',
                    'start_at' => $startAt,
                    'start_label' => $startAt->format('g:i A'),
                    'end_label' => $endAt ? $endAt->format('g:i A') : '',
                ];
            }

            $slots = collect($slots)
                ->unique('schedule_id')
                ->sortBy(static fn (array $s): int => $s['start_at']->timestamp)
                ->values()
                ->all();

            if ($slots === []) {
                continue;
            }

            // Filter enabled devices that are not currently in quiet hours for FCM delivery
            $pushEligibleDevices = $enabledDevices->filter(
                static fn (MobileDeviceToken $d): bool => $d->allowsNotification('ko_classes', 'class_reminder', $localNow),
            )->values();

            // 1. Daily morning briefing (dispatched once per day during the configured morning hour in device timezone)
            $inMorningWindow = $morningOnly || (! $upcomingOnly && (int) $localNow->format('G') === $morningHour && (int) $localNow->format('i') < 30);
            if ($inMorningWindow) {
                $dedupeKey = "koakademy:class_reminder:daily:{$dateKey}:user:{$userId}";
                if (Cache::add($dedupeKey, true, now()->addHours(20))) {
                    $count = count($slots);
                    $first = $slots[0];
                    $summaryTitle = $isFaculty
                        ? ($count === 1 ? "You teach 1 class today ({$dayShort})" : "You teach {$count} classes today ({$dayShort})")
                        : ($count === 1 ? "You have 1 class today ({$dayShort})" : "You have {$count} classes today ({$dayShort})");
                    $extraCodes = array_slice(array_map(static fn (array $s): string => $s['code'], $slots), 1, 3);
                    $firstLabel = $isFaculty && $first['section'] !== '' ? "{$first['code']} ({$first['section']})" : $first['code'];
                    $summaryBody = "First up: {$firstLabel} at {$first['start_label']} ({$first['room']})";
                    if ($extraCodes !== []) {
                        $summaryBody .= ' · Then '.implode(', ', $extraCodes);
                    }

                    $this->dispatchReminder(
                        user: $user,
                        fcm: $fcm,
                        devices: $pushEligibleDevices,
                        title: $summaryTitle,
                        body: $summaryBody,
                        kind: $isFaculty ? 'faculty_daily_class_briefing' : 'daily_class_briefing',
                        meta: [
                            'date' => $dateKey,
                            'role' => $role,
                            'class_count' => $count,
                            'first_class_code' => $first['code'],
                        ],
                    );
                    $morningSent++;
                }
            }

            // 2. Pre-class countdown reminders (fires when class starts within user's configured lead window)
            if (! $morningOnly) {
                foreach ($slots as $slot) {
                    $minutesUntil = (int) round(($slot['start_at']->timestamp - $localNow->timestamp) / 60);
                    if ($minutesUntil < 1 || $minutesUntil > $leadMinutes) {
                        continue;
                    }

                    $slotDedupeKey = "koakademy:class_reminder:slot:{$dateKey}:user:{$userId}:sched:{$slot['schedule_id']}";
                    if (! Cache::add($slotDedupeKey, true, now()->addHours(18))) {
                        continue;
                    }

                    $timeWindow = $slot['end_label'] !== ''
                        ? "{$slot['start_label']} – {$slot['end_label']}"
                        : $slot['start_label'];
                    $codeWithSection = $isFaculty && $slot['section'] !== ''
                        ? "{$slot['code']} · {$slot['section']}"
                        : $slot['code'];
                    $title = $isFaculty
                        ? "Teaching in {$minutesUntil} min · {$codeWithSection}"
                        : "Class in {$minutesUntil} min · {$slot['code']}";
                    $body = "{$slot['title']} · {$timeWindow} · {$slot['room']}";

                    $this->dispatchReminder(
                        user: $user,
                        fcm: $fcm,
                        devices: $pushEligibleDevices,
                        title: $title,
                        body: $body,
                        kind: $isFaculty ? 'faculty_upcoming_class' : 'upcoming_class',
                        meta: [
                            'date' => $dateKey,
                            'role' => $role,
                            'class_id' => (string) $slot['class_id'],
                            'schedule_id' => (string) $slot['schedule_id'],
                            'subject_code' => $slot['code'],
                            'room' => $slot['room'],
                        ],
                    );
                    $upcomingSent++;
                }
            }
        }

        $this->info("Dispatched {$morningSent} morning briefing(s) and {$upcomingSent} upcoming class reminder(s).");

        return self::SUCCESS;
    }

    /**
     * Resolve the active academic period scoped to a specific school, falling back to global settings.
     *
     * @return array{school_year: string, semester: int}
     */
    private function resolveActiveTermForSchool(?int $schoolId, GeneralSettingsService $settings): array
    {
        if ($schoolId !== null && $schoolId > 0) {
            try {
                $school = School::query()->find($schoolId);
                if ($school instanceof School && is_array($school->metadata)) {
                    $metaYear = mb_trim((string) ($school->metadata['current_school_year'] ?? $school->metadata['school_year'] ?? ''));
                    $metaSem = is_numeric($school->metadata['current_semester'] ?? $school->metadata['semester'] ?? null)
                        ? (int) ($school->metadata['current_semester'] ?? $school->metadata['semester'])
                        : 0;
                    if ($metaYear !== '' && $metaSem > 0) {
                        return ['school_year' => $metaYear, 'semester' => $metaSem];
                    }
                }

                if (Schema::hasTable('enrollment_periods')) {
                    $period = EnrollmentPeriod::withoutSchoolScope()
                        ->where('school_id', $schoolId)
                        ->where('is_manually_closed', false)
                        ->latest('id')
                        ->first();
                    if ($period instanceof EnrollmentPeriod && filled($period->school_year) && (int) $period->semester > 0) {
                        return [
                            'school_year' => (string) $period->school_year,
                            'semester' => (int) $period->semester,
                        ];
                    }
                }
            } catch (Throwable) {
                // Fall back to global settings below.
            }
        }

        return [
            'school_year' => $settings->getCurrentSchoolYearString(),
            'semester' => (int) ($settings->getGlobalSettingsModel()?->semester ?? $settings->getCurrentSemester()),
        ];
    }

    private function matchesLocalDay(mixed $rawDay, string $dayFull, string $dayShort): bool
    {
        $clean = mb_strtolower(mb_trim((string) ($rawDay ?? '')));
        if ($clean === '') {
            return false;
        }

        $fullLower = mb_strtolower($dayFull);
        $shortLower = mb_strtolower($dayShort);

        return $clean === $fullLower || $clean === $shortLower || str_starts_with($clean, $shortLower);
    }

    /**
     * @param  Collection<int, MobileDeviceToken>  $devices
     * @param  array<string, mixed>  $meta
     */
    private function dispatchReminder(
        User $user,
        FcmPushService $fcm,
        Collection $devices,
        string $title,
        string $body,
        string $kind,
        array $meta = [],
    ): void {
        try {
            $user->notify(new StudentClassReminderNotification(
                title: $title,
                message: $body,
                kind: $kind,
                meta: $meta,
            ));
        } catch (Throwable) {
            // Never block FCM push if broadcast/queue hiccups.
        }

        if ($devices->isNotEmpty()) {
            $fcm->sendToDevices(
                devices: $devices,
                title: $title,
                body: $body,
                data: array_merge(['type' => $kind], array_map(static fn (mixed $v): string => (string) $v, $meta)),
                channelId: 'ko_classes',
            );
        }
    }

    /**
     * @param  array<string, User|null>  $cache
     */
    private function resolveStudentUser(Student $student, array &$cache): ?User
    {
        if ($student->user_id !== null) {
            $key = 'id:'.$student->user_id;
            if (! array_key_exists($key, $cache)) {
                $cache[$key] = User::query()->find($student->user_id);
            }

            return $cache[$key];
        }

        $email = mb_strtolower(mb_trim((string) ($student->email ?? '')));
        if ($email === '') {
            return null;
        }

        $key = 'email:'.$email;
        if (! array_key_exists($key, $cache)) {
            $cache[$key] = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        }

        return $cache[$key];
    }

    /**
     * @param  array<string, User|null>  $cache
     */
    private function resolveFacultyUser(Faculty $faculty, array &$cache): ?User
    {
        $email = mb_strtolower(mb_trim((string) ($faculty->email ?? '')));
        if ($email !== '') {
            $key = 'email:'.$email;
            if (! array_key_exists($key, $cache)) {
                $cache[$key] = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
            }
            if ($cache[$key] instanceof User && $this->isEligibleFacultyReminderUser($cache[$key])) {
                return $cache[$key];
            }
        }

        $recKey = 'fac_rec:'.$faculty->id;
        if (! array_key_exists($recKey, $cache)) {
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

            $cache[$recKey] = $match;
        }

        return $cache[$recKey];
    }

    private function isEligibleFacultyReminderUser(User $user): bool
    {
        return ! $user->isStudentRole() && ($user->isFaculty() || $user->canAccessAdminPortal());
    }

    /**
     * @param  Collection<int, User>  $candidates
     */
    private function pickBestFacultyCandidate(Collection $candidates, Faculty $faculty, string $normalizedEmail): ?User
    {
        $eligible = $candidates->filter(function (User $candidate) use ($faculty, $normalizedEmail): bool {
            if (! $this->isEligibleFacultyReminderUser($candidate)) {
                return false;
            }

            if ($faculty->school_id !== null && $candidate->school_id !== null && ! $candidate->hasAccessToOrganization((int) $faculty->school_id)) {
                return false;
            }

            if (! $candidate->isFaculty() && $normalizedEmail !== '' && mb_strtolower(mb_trim((string) $candidate->email)) !== $normalizedEmail) {
                return false;
            }

            return true;
        });

        return $eligible->first(static fn (User $u): bool => $u->isFaculty()) ?? $eligible->first();
    }

    private function parseTodayTime(mixed $raw, Carbon $now): ?Carbon
    {
        if ($raw === null) {
            return null;
        }

        $text = mb_trim((string) $raw);
        if ($text === '') {
            return null;
        }

        try {
            $parsed = Carbon::parse($text, $now->timezone);

            return $now->copy()->setTime($parsed->hour, $parsed->minute, 0);
        } catch (Throwable) {
            return null;
        }
    }
}
