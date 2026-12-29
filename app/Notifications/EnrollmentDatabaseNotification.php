<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\DeliversRealtimeAndPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/** Snapshot only: later workflow changes must not rewrite queued notification content. */
final class EnrollmentDatabaseNotification extends Notification implements ShouldQueue
{
    use DeliversRealtimeAndPush;
    use Queueable;

    /** @param array<string, mixed> $snapshot */
    public function __construct(public readonly array $snapshot)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return array_values(array_unique(array_merge(['database'], $this->realtimeAndPushChannels($notifiable))));
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return $this->snapshot;
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return $this->buildBroadcastPayload($this->snapshot);
    }

    /** @return array<string, mixed> */
    public function toFcm(object $notifiable): array
    {
        return array_merge($this->snapshot, [
            'title' => (string) ($this->snapshot['title'] ?? 'Enrollment Update'),
            'message' => (string) ($this->snapshot['message'] ?? $this->snapshot['body'] ?? 'Your enrollment status was updated.'),
            'channel_id' => 'ko_academic',
            'category' => 'enrollment',
        ]);
    }
}
