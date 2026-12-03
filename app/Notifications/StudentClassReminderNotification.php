<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Notifications\Notification;

/**
 * Automatic student class schedule notification delivered to the database inbox
 * and realtime Pusher/Reverb broadcast channel (paired with FCM push delivery).
 */
final class StudentClassReminderNotification extends Notification implements ShouldBroadcast
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        private readonly string $title,
        private readonly string $message,
        private readonly string $kind = 'class_reminder',
        private readonly array $meta = [],
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return array_merge([
            'title' => $this->title,
            'message' => $this->message,
            'icon' => 'heroicon-o-calendar-days',
            'type' => 'class_reminder',
            'kind' => $this->kind,
            'action_url' => null,
        ], $this->meta);
    }

    /** @return array<string, mixed> */
    public function toBroadcast(object $notifiable): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'message' => $this->message,
            'icon' => 'heroicon-o-calendar-days',
            'type' => 'class_reminder',
            'kind' => $this->kind,
            'created_at' => now()->toIso8601String(),
        ];
    }
}
