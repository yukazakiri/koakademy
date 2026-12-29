<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\DeliversRealtimeAndPush;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

final class AdminFacultyNoticeNotification extends Notification
{
    use DeliversRealtimeAndPush;
    use Queueable;

    public function __construct(
        private readonly string $title,
        private readonly string $message,
        private readonly string $priority = 'normal',
        private readonly ?string $actionUrl = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return array_values(array_unique(array_merge(['database'], $this->realtimeAndPushChannels($notifiable))));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'message' => $this->message,
            'type' => $this->priority,
            'priority' => $this->priority,
            'icon' => 'heroicon-o-megaphone',
            'action_url' => $this->actionUrl,
            'action_text' => $this->actionUrl ? 'Open' : null,
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return $this->buildBroadcastPayload($this->toArray($notifiable));
    }

    /** @return array<string, mixed> */
    public function toFcm(object $notifiable): array
    {
        return array_merge($this->toArray($notifiable), [
            'channel_id' => 'ko_announcements',
            'category' => 'announcements',
            'bypass_quiet_hours' => in_array(mb_strtolower($this->priority), ['high', 'urgent'], true),
        ]);
    }
}
