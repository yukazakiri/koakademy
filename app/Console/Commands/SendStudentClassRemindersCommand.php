<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ClassEnrollment;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\User;
use App\Notifications\StudentClassReminderNotification;
use App\Services\GeneralSettingsService;
use App\Services\Push\FcmPushService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Automatically notifies enrolled students when they have scheduled classes today:
 * 1. Daily morning briefing (default 07:00) summarizing today's classes.
 * 2. Upcoming class reminder (default 15 minutes before start_time).
 *
 * Delivers simultaneously to the database Notification Center, Pusher/Reverb broadcast channel,
 * and Firebase Cloud Messaging (FCM) background push when configured.
 */
final class SendStudentClassRemindersCommand extends Command
{
    protected $signature = 'students:send-class-reminders
        {--lead-minutes= : Minutes before class start to send countdown reminders (defaults to config)}
        {--morning-hour= : Hour (0-23) to dispatch the daily "classes today" summary (defaults to config)}
        {--now= : Optional ISO/datetime override for testing (e.g. "2026-12-03 08:45")}
        {--morning-only : Only dispatch the daily morning class summary}
        {--upcoming-only : Only dispatch pre-class countdown reminders}';

    protected $description = 'Send realtime push and in-app reminders to students for today\'s scheduled classes';

    public function handle(FcmPushService $fcm, GeneralSettingsService $settings): int
    {
        $nowInput = $this->option('now');
        $now = is_string($nowInput) && mb_trim($nowInput) !== ''
            ? Carbon::parse($nowInput)
            : now();

        $leadMinutes = max(
            5,
            min(120, (int) ($this->option('lead-minutes') ?: config('mobile.fcm.default_lead_minutes', 15))),
        );
        $morningHour = max(
            0,
            min(23, (int) ($this->option('morning-hour') !== null ? $this->option('morning-hour') : config('mobile.fcm.daily_briefing_hour', 7))),
        );

        $morningOnly = (bool) $this->option('morning-only');
        $upcomingOnly = (bool) $this->option('upcoming-only');

        $dayFull = $now->format('l'); // e.g. "Monday"
        $dayShort = $now->format('D'); // e.g. "Mon"
        $dateKey = $now->format('Y-m-d');

        $currentSemester = (int) ($settings->getGlobalSettingsModel()?->semester ?? $settings->getCurrentSemester());
        $currentSchoolYear = $settings->getCurrentSchoolYearString();

        $todaySchedules = Schedule::query()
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
            ->where(static function ($q) use ($dayFull, $dayShort): void {
                $q->whereRaw('LOWER(day_of_week) = ?', [mb_strtolower($dayFull)])
                    ->orWhereRaw('LOWER(day_of_week) = ?', [mb_strtolower($dayShort)])
                    ->orWhereRaw('LOWER(day_of_week) LIKE ?', [mb_strtolower($dayShort).'%']);
            })
            ->where(static function ($q): void {
                $q->whereNull('status')
                    ->orWhereRaw('LOWER(status) != ?', ['cancelled']);
            })
            ->get()
            ->filter(static function (Schedule $schedule) use ($currentSchoolYear, $currentSemester): bool {
                $cls = $schedule->class;
                if ($cls === null) {
                    return false;
                }
                $normalizedClassYear = preg_replace('/\s+/', '', (string) $cls->school_year);
                $normalizedCurrentYear = preg_replace('/\s+/', '', (string) $currentSchoolYear);
                if ($normalizedClassYear !== '' && $normalizedCurrentYear !== '' && $normalizedClassYear !== $normalizedCurrentYear) {
                    return false;
                }
                if ($cls->semester !== null && $currentSemester > 0 && (int) $cls->semester !== $currentSemester) {
                    return false;
                }

                return true;
            })
            ->values();

        if ($todaySchedules->isEmpty()) {
            $this->info("No active classes scheduled for {$dayFull} ({$dateKey}).");

            return self::SUCCESS;
        }

        $classIds = $todaySchedules->pluck('class_id')->filter()->unique()->values()->all();
        $enrollmentsByClass = ClassEnrollment::withoutSchoolScope()
            ->whereIn('class_id', $classIds)
            ->where(static function ($q): void {
                $q->whereNull('enrollment_status')
                    ->orWhereIn('enrollment_status', ClassEnrollment::ACTIVE_ENROLLMENT_STATUSES);
            })
            ->with(['student' => static fn ($q) => $q->withoutSchoolScope()])
            ->get()
            ->groupBy('class_id');

        /** @var array<int, array{user: User, slots: list<array{schedule_id: int, code: string, title: string, room: string, start_at: Carbon, start_label: string, end_label: string}>}> $studentAgenda */
        $studentAgenda = [];
        $userCache = [];

        foreach ($todaySchedules as $schedule) {
            $startAt = $this->parseTodayTime($schedule->start_time, $now);
            if ($startAt === null) {
                continue;
            }
            $endAt = $this->parseTodayTime($schedule->end_time, $now);

            $cls = $schedule->class;
            $subject = $cls?->subject ?? $cls?->subjectByCode ?? $cls?->subjectByCodeFallback ?? $cls?->shsSubject;
            $code = mb_trim((string) ($subject?->code ?? $cls?->subject_code ?? 'Class'));
            $title = mb_trim((string) ($subject?->title ?? $code));
            $room = $schedule->isOnline()
                ? 'Online'
                : mb_trim((string) ($schedule->room?->name ?? $cls?->room?->name ?? 'TBA'));

            $slotInfo = [
                'schedule_id' => (int) $schedule->id,
                'code' => $code,
                'title' => $title,
                'room' => $room !== '' ? $room : 'TBA',
                'start_at' => $startAt,
                'start_label' => $startAt->format('g:i A'),
                'end_label' => $endAt ? $endAt->format('g:i A') : '',
            ];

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

                if (! isset($studentAgenda[$user->id])) {
                    $studentAgenda[$user->id] = ['user' => $user, 'slots' => []];
                }
                $studentAgenda[$user->id]['slots'][] = $slotInfo;
            }
        }

        $morningSent = 0;
        $upcomingSent = 0;

        foreach ($studentAgenda as $userId => $entry) {
            /** @var User $user */
            $user = $entry['user'];
            $slots = collect($entry['slots'])
                ->unique('schedule_id')
                ->sortBy(static fn (array $s): int => $s['start_at']->timestamp)
                ->values()
                ->all();

            if ($slots === []) {
                continue;
            }

            // 1. Daily morning briefing (dispatched once per day during the configured morning hour)
            $inMorningWindow = $morningOnly || (! $upcomingOnly && (int) $now->format('G') === $morningHour && (int) $now->format('i') < 30);
            if ($inMorningWindow) {
                $dedupeKey = "koakademy:class_reminder:daily:{$dateKey}:user:{$userId}";
                if (Cache::add($dedupeKey, true, now()->addHours(20))) {
                    $count = count($slots);
                    $first = $slots[0];
                    $summaryTitle = $count === 1
                        ? "You have 1 class today ({$dayShort})"
                        : "You have {$count} classes today ({$dayShort})";
                    $extraCodes = array_slice(array_map(static fn (array $s): string => $s['code'], $slots), 1, 3);
                    $summaryBody = "First up: {$first['code']} at {$first['start_label']} ({$first['room']})";
                    if ($extraCodes !== []) {
                        $summaryBody .= ' · Then '.implode(', ', $extraCodes);
                    }

                    $this->dispatchReminder(
                        user: $user,
                        fcm: $fcm,
                        title: $summaryTitle,
                        body: $summaryBody,
                        kind: 'daily_class_briefing',
                        meta: [
                            'date' => $dateKey,
                            'class_count' => $count,
                            'first_class_code' => $first['code'],
                        ],
                    );
                    $morningSent++;
                }
            }

            // 2. Pre-class countdown reminders (fires when class starts within lead window)
            if (! $morningOnly) {
                foreach ($slots as $slot) {
                    $minutesUntil = (int) round(($slot['start_at']->timestamp - $now->timestamp) / 60);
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
                    $title = "Class in {$minutesUntil} min · {$slot['code']}";
                    $body = "{$slot['title']} · {$timeWindow} · {$slot['room']}";

                    $this->dispatchReminder(
                        user: $user,
                        fcm: $fcm,
                        title: $title,
                        body: $body,
                        kind: 'upcoming_class',
                        meta: [
                            'date' => $dateKey,
                            'schedule_id' => (string) $slot['schedule_id'],
                            'subject_code' => $slot['code'],
                            'room' => $slot['room'],
                        ],
                    );
                    $upcomingSent++;
                }
            }
        }

        $this->info("Dispatched {$morningSent} morning briefing(s) and {$upcomingSent} upcoming class reminder(s) for {$dayFull} ({$dateKey}).");

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function dispatchReminder(
        User $user,
        FcmPushService $fcm,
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

        $fcm->sendToUser(
            user: $user,
            title: $title,
            body: $body,
            channelId: 'ko_classes',
            data: array_merge(['type' => $kind], array_map(static fn (mixed $v): string => (string) $v, $meta)),
            onlyClassReminderDevices: true,
        );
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
