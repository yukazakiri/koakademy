<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Reusable admin push notification template (Class Suspension, School-Wide Announcement,
 * Campus Event, Exam/Enrollment Reminder, Emergency Advisory, or custom institution templates).
 */
final class PushNotificationTemplate extends Model
{
    public const CATEGORY_SUSPENSION = 'suspension';

    public const CATEGORY_ANNOUNCEMENT = 'announcement';

    public const CATEGORY_EVENT = 'event';

    public const CATEGORY_REMINDER = 'reminder';

    public const CATEGORY_EMERGENCY = 'emergency';

    public const CATEGORY_CUSTOM = 'custom';

    public const AUDIENCE_ALL = 'all';

    public const AUDIENCE_STUDENTS = 'students';

    public const AUDIENCE_FACULTY = 'faculty';

    public const AUDIENCE_ADMINS = 'admins';

    protected $fillable = [
        'school_id',
        'slug',
        'name',
        'category',
        'title',
        'body',
        'default_audience',
        'channel',
        'is_urgent',
        'is_system',
        'created_by',
        'updated_by',
    ];

    /**
     * @return array<int, string>
     */
    public static function categories(): array
    {
        return [
            self::CATEGORY_SUSPENSION,
            self::CATEGORY_ANNOUNCEMENT,
            self::CATEGORY_EVENT,
            self::CATEGORY_REMINDER,
            self::CATEGORY_EMERGENCY,
            self::CATEGORY_CUSTOM,
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function audiences(): array
    {
        return [
            self::AUDIENCE_ALL,
            self::AUDIENCE_STUDENTS,
            self::AUDIENCE_FACULTY,
            self::AUDIENCE_ADMINS,
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'category' => $this->category,
            'title' => $this->title,
            'body' => $this->body,
            'default_audience' => $this->default_audience,
            'channel' => $this->channel,
            'is_urgent' => (bool) $this->is_urgent,
            'is_system' => (bool) $this->is_system,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    protected function casts(): array
    {
        return [
            'school_id' => 'integer',
            'is_urgent' => 'boolean',
            'is_system' => 'boolean',
        ];
    }
}
