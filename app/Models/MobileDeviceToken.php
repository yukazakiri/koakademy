<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
 * @property \Illuminate\Support\Carbon|null $last_seen_at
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
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'class_reminders_enabled' => 'boolean',
            'reminder_minutes_before' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', mb_trim($token));
    }
}
