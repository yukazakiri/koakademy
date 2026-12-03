<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

final class AdminPushBroadcastNotification extends Notification
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $extraData
     */
    public function __construct(
        private readonly string $title,
        private readonly string $body,
        private readonly string $category = 'announcement',
        private readonly bool $urgent = false,
        private readonly string $channelId = 'ko_announcements',
        private readonly ?int $campaignId = null,
        private readonly ?int $announcementId = null,
        private readonly array $extraData = [],
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $status = match (true) {
            $this->urgent || in_array($this->category, ['suspension', 'emergency'], true) => 'warning',
            $this->category === 'event' => 'success',
            default => 'info',
        };

        return array_merge([
            'title' => $this->title,
            'body' => $this->body,
            'message' => $this->body,
            'category' => $this->category,
            'status' => $status,
            'urgent' => $this->urgent,
            'channel_id' => $this->channelId,
            'campaign_id' => $this->campaignId,
            'announcement_id' => $this->announcementId,
            'action_url' => '/',
        ], $this->extraData);
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }
}
