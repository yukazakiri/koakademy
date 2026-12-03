<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit record of an executed admin push notification campaign across in-app,
 * Pusher broadcast, optional campus announcement, and Firebase Cloud Messaging (FCM).
 */
final class PushNotificationCampaign extends Model
{
    protected $fillable = [
        'school_id',
        'template_id',
        'category',
        'title',
        'body',
        'audience',
        'channel',
        'is_urgent',
        'publish_announcement',
        'announcement_id',
        'target_users_count',
        'in_app_sent_count',
        'push_devices_targeted',
        'push_sent_count',
        'push_failed_count',
        'status',
        'sent_by',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'school_id' => 'integer',
            'template_id' => 'integer',
            'announcement_id' => 'integer',
            'is_urgent' => 'boolean',
            'publish_announcement' => 'boolean',
            'target_users_count' => 'integer',
            'in_app_sent_count' => 'integer',
            'push_devices_targeted' => 'integer',
            'push_sent_count' => 'integer',
            'push_failed_count' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(PushNotificationTemplate::class, 'template_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        $audienceLabel = match ($this->audience) {
            PushNotificationTemplate::AUDIENCE_STUDENTS => 'Students Only',
            PushNotificationTemplate::AUDIENCE_FACULTY => 'Faculty Only',
            PushNotificationTemplate::AUDIENCE_ADMINS => 'Admins Only',
            default => 'All Students & Faculty',
        };

        return [
            'id' => $this->id,
            'template_id' => $this->template_id,
            'category' => $this->category,
            'title' => $this->title,
            'body' => $this->body,
            'audience' => $this->audience,
            'audience_label' => $audienceLabel,
            'channel' => $this->channel,
            'is_urgent' => (bool) $this->is_urgent,
            'publish_announcement' => (bool) $this->publish_announcement,
            'announcement_id' => $this->announcement_id,
            'target_users_count' => (int) $this->target_users_count,
            'in_app_sent_count' => (int) $this->in_app_sent_count,
            'push_devices_targeted' => (int) $this->push_devices_targeted,
            'push_sent_count' => (int) $this->push_sent_count,
            'push_failed_count' => (int) $this->push_failed_count,
            'status' => $this->status,
            'sent_by_name' => $this->sender?->name ?? 'Administrator',
            'sent_at' => $this->sent_at?->toIso8601String() ?? $this->created_at?->toIso8601String(),
            'sent_at_human' => ($this->sent_at ?? $this->created_at)?->diffForHumans() ?? 'Just now',
        ];
    }
}
