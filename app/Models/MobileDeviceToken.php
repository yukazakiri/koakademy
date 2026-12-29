<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $school_id
 * @property string $token_hash
 * @property string $token
 * @property string $platform
 * @property string|null $app_id
 * @property string|null $device_name
 * @property string|null $timezone
 * @property bool $class_reminders_enabled
 * @property int $reminder_minutes_before
 * @property bool $grades_notifications_enabled
 * @property bool $announcements_notifications_enabled
 * @property bool $dues_notifications_enabled
 * @property bool $lms_notifications_enabled
 * @property string|null $quiet_hours_start
 * @property string|null $quiet_hours_end
 * @property Carbon|null $last_seen_at
 * @property-read User|null $user
 */
final class MobileDeviceToken extends Model
{
    protected $table = 'mobile_device_tokens';

    protected $fillable = [
        'user_id',
        'school_id',
        'token_hash',
        'token',
        'platform',
        'app_id',
        'device_name',
        'timezone',
        'class_reminders_enabled',
        'reminder_minutes_before',
        'grades_notifications_enabled',
        'announcements_notifications_enabled',
        'dues_notifications_enabled',
        'lms_notifications_enabled',
        'quiet_hours_start',
        'quiet_hours_end',
        'last_seen_at',
    ];

    public static function hashToken(string $token): string
    {
        return hash('sha256', mb_trim($token));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function resolvedTimezone(): string
    {
        $tz = mb_trim((string) ($this->timezone ?? ''));
        if ($tz !== '' && in_array($tz, timezone_identifiers_list(), true)) {
            return $tz;
        }

        return (string) config('app.timezone', 'UTC');
    }

    public function allowsNotification(string $channelId, ?string $category = null, ?CarbonInterface $now = null, bool $bypassQuietHours = false): bool
    {
        $key = mb_strtolower(mb_trim((string) ($category ?: $channelId)));

        $channelAllowed = match (true) {
            str_contains($key, 'class') || $channelId === 'ko_classes' => (bool) ($this->class_reminders_enabled ?? true),
            str_contains($key, 'grade') => (bool) ($this->grades_notifications_enabled ?? true),
            str_contains($key, 'finance') || str_contains($key, 'tuition') || str_contains($key, 'due') || $channelId === 'ko_finance' => (bool) ($this->dues_notifications_enabled ?? true),
            str_contains($key, 'lms') || str_contains($key, 'submission') || str_contains($key, 'comment') || str_contains($key, 'assignment') => (bool) ($this->lms_notifications_enabled ?? true),
            str_contains($key, 'announcement') || str_contains($key, 'event') || str_contains($key, 'notice') || $channelId === 'ko_announcements' => (bool) ($this->announcements_notifications_enabled ?? true),
            default => true,
        };

        if (! $channelAllowed) {
            return false;
        }

        if (! $bypassQuietHours && $this->isInQuietHours($now)) {
            return false;
        }

        return true;
    }

    public function isInQuietHours(?CarbonInterface $now = null): bool
    {
        $start = mb_trim((string) ($this->quiet_hours_start ?? ''));
        $end = mb_trim((string) ($this->quiet_hours_end ?? ''));

        if ($start === '' || $end === '' || $start === $end) {
            return false;
        }

        try {
            $localNow = ($now !== null ? Carbon::instance($now) : now())->copy()->timezone($this->resolvedTimezone());
            $currentMinutes = ($localNow->hour * 60) + $localNow->minute;
            $startMinutes = self::parseClockToMinutes($start);
            $endMinutes = self::parseClockToMinutes($end);

            if ($startMinutes === null || $endMinutes === null || $startMinutes === $endMinutes) {
                return false;
            }

            if ($startMinutes < $endMinutes) {
                return $currentMinutes >= $startMinutes && $currentMinutes < $endMinutes;
            }

            // Overnight quiet hours (e.g., 22:00 to 07:00)
            return $currentMinutes >= $startMinutes || $currentMinutes < $endMinutes;
        } catch (Throwable) {
            return false;
        }
    }

    protected function casts(): array
    {
        return [
            'class_reminders_enabled' => 'boolean',
            'reminder_minutes_before' => 'integer',
            'grades_notifications_enabled' => 'boolean',
            'announcements_notifications_enabled' => 'boolean',
            'dues_notifications_enabled' => 'boolean',
            'lms_notifications_enabled' => 'boolean',
            'last_seen_at' => 'datetime',
        ];
    }

    private static function parseClockToMinutes(string $hhmm): ?int
    {
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $hhmm, $m) !== 1) {
            return null;
        }

        $h = (int) $m[1];
        $min = (int) $m[2];
        if ($h < 0 || $h > 23 || $min < 0 || $min > 59) {
            return null;
        }

        return ($h * 60) + $min;
    }
}
