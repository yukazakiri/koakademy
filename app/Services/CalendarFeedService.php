<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;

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
        $occurrences = $this->calendarScheduleService->getOccurrences($user);

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//KoAkademy//Timetable Schedule Feed//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.$this->escapeIcsText($calendarName),
            'X-WR-TIMEZONE:'.config('app.timezone', 'UTC'),
        ];

        $dtStamp = Carbon::now('UTC')->format('Ymd\THis\Z');

        foreach ($occurrences as $occurrence) {
            $dtStart = $occurrence['starts_at']->setTimezone('UTC')->format('Ymd\THis\Z');
            $dtEnd = $occurrence['ends_at']->setTimezone('UTC')->format('Ymd\THis\Z');

            $lines[] = 'BEGIN:VEVENT';
            $lines[] = "UID:{$occurrence['uid']}";
            $lines[] = "DTSTAMP:{$dtStamp}";
            $lines[] = "DTSTART:{$dtStart}";
            $lines[] = "DTEND:{$dtEnd}";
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
