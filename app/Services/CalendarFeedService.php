<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class CalendarFeedService
{
    private const string PREFERENCE_SECRET_KEY = 'calendar_feed_secret';

    public function __construct(
        private readonly CalendarScheduleService $calendarScheduleService,
    ) {}

    /**
     * Generate a per-user rotatable token for a user's calendar feed.
     */
    public function generateToken(User $user): string
    {
        $secret = $this->ensureUserSecret($user);

        return $this->computeToken($user, $secret);
    }

    /**
     * Rotate the per-user calendar feed secret, invalidating all previously issued feed URLs.
     */
    public function rotateToken(User $user): string
    {
        $secret = bin2hex(random_bytes(32));
        $preferences = is_array($user->preferences) ? $user->preferences : [];
        $preferences[self::PREFERENCE_SECRET_KEY] = $secret;
        $user->forceFill(['preferences' => $preferences])->saveQuietly();

        return $this->computeToken($user, $secret);
    }

    /**
     * Validate the provided token against the user's expected token.
     */
    public function validateToken(User $user, string $token): bool
    {
        if ($user->suspended_at !== null) {
            return false;
        }

        $preferences = is_array($user->preferences) ? $user->preferences : [];
        $secret = $preferences[self::PREFERENCE_SECRET_KEY] ?? null;

        if (! is_string($secret) || $secret === '') {
            return false;
        }

        return hash_equals($this->computeToken($user, $secret), $token);
    }

    /**
     * Get HTTP subscription URL.
     */
    public function getFeedUrl(User $user): string
    {
        return route('calendar.feed', [
            'user' => $user->id,
            'token' => $this->generateToken($user),
        ]);
    }

    /**
     * Get Webcal subscription URL for one-click addition to Outlook / Apple Calendar.
     */
    public function getWebcalUrl(User $user): string
    {
        $url = $this->getFeedUrl($user);

        return preg_replace('/^https?:\/\//i', 'webcal://', $url) ?? $url;
    }

    /**
     * Render RFC 5545 compliant iCalendar (.ics) string.
     */
    public function renderIcs(User $user): string
    {
        $integrationService = app(ApplicationIntegrationSettingsService::class);
        $appName = $integrationService->getCalendarFeedTitlePrefix();
        $calendarName = "{$appName} Schedule - {$user->name}";
        $timezoneName = $this->resolveTimezoneName();
        $timezone = new DateTimeZone($timezoneName);
        $isUtc = in_array($timezoneName, ['UTC', 'Etc/UTC', 'GMT'], true);
        $occurrences = $this->calendarScheduleService->getOccurrences($user);

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//KoAkademy//Timetable Schedule Feed//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.$this->escapeIcsText($calendarName),
            'X-WR-TIMEZONE:'.$timezoneName,
        ];

        if (! $isUtc) {
            foreach ($this->buildVtimezoneLines($timezoneName, $timezone, $occurrences) as $tzLine) {
                $lines[] = $tzLine;
            }
        }

        $dtStamp = Carbon::now('UTC')->format('Ymd\THis\Z');

        foreach ($occurrences as $occurrence) {
            if ($isUtc) {
                $dtStartLine = 'DTSTART:'.$occurrence['starts_at']->setTimezone('UTC')->format('Ymd\THis\Z');
                $dtEndLine = 'DTEND:'.$occurrence['ends_at']->setTimezone('UTC')->format('Ymd\THis\Z');
            } else {
                $localStart = $occurrence['starts_at']->setTimezone($timezoneName);
                $localEnd = $occurrence['ends_at']->setTimezone($timezoneName);
                $dtStartLine = "DTSTART;TZID={$timezoneName}:".$localStart->format('Ymd\THis');
                $dtEndLine = "DTEND;TZID={$timezoneName}:".$localEnd->format('Ymd\THis');
            }

            $lines[] = 'BEGIN:VEVENT';
            $lines[] = "UID:{$occurrence['uid']}";
            $lines[] = "DTSTAMP:{$dtStamp}";
            $lines[] = $dtStartLine;
            $lines[] = $dtEndLine;
            $lines[] = "RRULE:{$occurrence['rrule']}";
            $lines[] = 'SUMMARY:'.$this->escapeIcsText($occurrence['title']);
            $lines[] = 'LOCATION:'.$this->escapeIcsText($occurrence['room']);
            $lines[] = 'DESCRIPTION:'.$this->escapeIcsText($occurrence['description']);
            $lines[] = 'STATUS:CONFIRMED';
            $lines[] = 'END:VEVENT';
        }

        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", $lines)."\r\n";
    }

    private function resolveTimezoneName(): string
    {
        $configured = config('app.timezone', 'UTC');
        if (! is_string($configured) || mb_trim($configured) === '') {
            return 'UTC';
        }

        $candidate = mb_trim($configured);
        try {
            new DateTimeZone($candidate);

            return $candidate;
        } catch (Throwable) {
            return 'UTC';
        }
    }

    /**
     * Build an RFC 5545 VTIMEZONE block covering the emitted events' span (plus
     * padding) using PHP's tzdata transitions so DST shifts preserve local time.
     *
     * @param  list<array{starts_at: \Carbon\CarbonImmutable, ends_at: \Carbon\CarbonImmutable, recurrence_until: \Carbon\CarbonImmutable|null}>  $occurrences
     * @return list<string>
     */
    private function buildVtimezoneLines(string $timezoneName, DateTimeZone $timezone, array $occurrences): array
    {
        $nowTs = Carbon::now('UTC')->getTimestamp();
        $minTs = $nowTs;
        $maxTs = $nowTs;

        foreach ($occurrences as $occurrence) {
            $minTs = min($minTs, $occurrence['starts_at']->getTimestamp());
            $maxTs = max($maxTs, $occurrence['ends_at']->getTimestamp());
            if ($occurrence['recurrence_until'] !== null) {
                $maxTs = max($maxTs, $occurrence['recurrence_until']->getTimestamp());
            } else {
                // COUNT-based recurrences can span up to the configured weeks beyond starts_at.
                $maxTs = max($maxTs, $occurrence['starts_at']->addYears(2)->getTimestamp());
            }
        }

        $windowStart = $minTs - (366 * 86400);
        $windowEnd = $maxTs + (366 * 86400);
        $transitions = $timezone->getTransitions($windowStart, $windowEnd);

        $lines = [
            'BEGIN:VTIMEZONE',
            "TZID:{$timezoneName}",
        ];

        if (! is_array($transitions) || $transitions === []) {
            $offset = $timezone->getOffset(new DateTimeImmutable('@'.$nowTs));
            $formatted = $this->formatUtcOffset($offset);
            $abbr = (new DateTimeImmutable('@'.$nowTs))->setTimezone($timezone)->format('T');
            $lines[] = 'BEGIN:STANDARD';
            $lines[] = 'DTSTART:19700101T000000';
            $lines[] = "TZOFFSETFROM:{$formatted}";
            $lines[] = "TZOFFSETTO:{$formatted}";
            $lines[] = "TZNAME:{$abbr}";
            $lines[] = 'END:STANDARD';
            $lines[] = 'END:VTIMEZONE';

            return $lines;
        }

        // Start from the latest transition strictly at or before $minTs, or index 0.
        $firstRelevant = 0;
        foreach ($transitions as $index => $transition) {
            if ($transition['ts'] <= $minTs) {
                $firstRelevant = $index;
            }
        }

        $previousOffset = $firstRelevant > 0
            ? (int) $transitions[$firstRelevant - 1]['offset']
            : (int) $transitions[0]['offset'];

        for ($i = $firstRelevant, $count = count($transitions); $i < $count; $i++) {
            $transition = $transitions[$i];
            $component = ! empty($transition['isdst']) ? 'DAYLIGHT' : 'STANDARD';
            $offsetTo = (int) $transition['offset'];
            $offsetFrom = $i === $firstRelevant && $firstRelevant === 0
                ? $offsetTo
                : $previousOffset;
            $ts = (int) $transition['ts'];
            $dtStartLocal = $i === 0 && $ts <= $windowStart
                ? '19700101T000000'
                : gmdate('Ymd\THis', $ts + $offsetFrom);
            $tzName = is_string($transition['abbr'] ?? null) && $transition['abbr'] !== ''
                ? $transition['abbr']
                : $timezoneName;

            $lines[] = "BEGIN:{$component}";
            $lines[] = "DTSTART:{$dtStartLocal}";
            $lines[] = 'TZOFFSETFROM:'.$this->formatUtcOffset($offsetFrom);
            $lines[] = 'TZOFFSETTO:'.$this->formatUtcOffset($offsetTo);
            $lines[] = "TZNAME:{$tzName}";
            $lines[] = "END:{$component}";

            $previousOffset = $offsetTo;
        }

        $lines[] = 'END:VTIMEZONE';

        return $lines;
    }

    private function formatUtcOffset(int $offsetSeconds): string
    {
        $sign = $offsetSeconds < 0 ? '-' : '+';
        $abs = abs($offsetSeconds);
        $hours = intdiv($abs, 3600);
        $minutes = intdiv($abs % 3600, 60);

        return sprintf('%s%02d%02d', $sign, $hours, $minutes);
    }

    private function ensureUserSecret(User $user): string
    {
        $preferences = is_array($user->preferences) ? $user->preferences : [];
        $existing = $preferences[self::PREFERENCE_SECRET_KEY] ?? null;

        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $secret = bin2hex(random_bytes(32));
        $preferences[self::PREFERENCE_SECRET_KEY] = $secret;
        $user->forceFill(['preferences' => $preferences])->saveQuietly();

        return $secret;
    }

    private function computeToken(User $user, string $secret): string
    {
        $appKey = (string) config('app.key');
        $version = (int) ($user->session_version ?? 0);

        return hash_hmac('sha256', "calendar-feed:{$user->id}:v{$version}:{$secret}", $appKey);
    }

    private function escapeIcsText(string $text): string
    {
        return str_replace(
            ['\\', ';', ',', "\n"],
            ['\\\\', '\;', '\,', '\n'],
            mb_trim($text)
        );
    }
}
