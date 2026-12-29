<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\DeliversRealtimeAndPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * Unified classroom LMS lifecycle notification (post published, submission received,
 * submission graded/excused, comment posted, deadline reminders, faculty digests).
 */
final class LmsActivityNotification extends Notification implements ShouldQueue
{
    use DeliversRealtimeAndPush;
    use Queueable;

    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        private readonly string $title,
        private readonly string $message,
        private readonly string $activityType,
        private readonly ?string $actionUrl = null,
        private readonly array $meta = [],
        private readonly string $channelId = 'ko_academic',
        private readonly string $category = 'lms',
    ) {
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
        return array_merge($this->meta, [
            'title' => $this->title,
            'message' => $this->message,
            'type' => $this->activityType,
            'icon' => $this->resolveIcon(),
            'action_url' => $this->actionUrl,
            'action_text' => $this->actionUrl !== null ? 'Open' : null,
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return $this->buildBroadcastPayload($this->toDatabase($notifiable));
    }

    /** @return array<string, mixed> */
    public function toFcm(object $notifiable): array
    {
        return array_merge($this->toDatabase($notifiable), [
            'channel_id' => $this->channelId,
            'category' => $this->category,
        ]);
    }

    private function resolveIcon(): string
    {
        return match ($this->activityType) {
            'lms_submission_graded' => 'heroicon-o-academic-cap',
            'lms_submission_received' => 'heroicon-o-inbox-arrow-down',
            'lms_comment_posted' => 'heroicon-o-chat-bubble-left-right',
            'lms_deadline_reminder' => 'heroicon-o-clock',
            'tuition_due_reminder' => 'heroicon-o-banknotes',
            'faculty_action_digest' => 'heroicon-o-clipboard-document-check',
            default => 'heroicon-o-book-open',
        };
    }
}
