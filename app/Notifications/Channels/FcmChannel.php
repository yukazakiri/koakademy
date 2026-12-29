<?php

declare(strict_types=1);

namespace App\Notifications\Channels;

use App\Models\User;
use App\Services\Push\FcmPushService;
use Illuminate\Notifications\Notification;

/**
 * Laravel Notification channel that dispatches background mobile push notifications
 * through Firebase Cloud Messaging (HTTP v1) while respecting per-device channel toggles
 * and quiet hours.
 */
final class FcmChannel
{
    public function __construct(private readonly FcmPushService $fcm) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! $notifiable instanceof User || ! $this->fcm->isConfigured()) {
            return;
        }

        $payload = null;

        if (method_exists($notification, 'toFcm')) {
            /** @var mixed $raw */
            $raw = $notification->toFcm($notifiable);
            if (is_array($raw)) {
                $payload = $raw;
            }
        } elseif (method_exists($notification, 'toDatabase')) {
            /** @var mixed $raw */
            $raw = $notification->toDatabase($notifiable);
            if (is_array($raw)) {
                $payload = $raw;
            }
        } elseif (method_exists($notification, 'toArray')) {
            /** @var mixed $raw */
            $raw = $notification->toArray($notifiable);
            if (is_array($raw)) {
                $payload = $raw;
            }
        }

        if (! is_array($payload)) {
            return;
        }

        $title = mb_trim((string) ($payload['title'] ?? config('app.name', 'KoAkademy')));
        $body = mb_trim((string) ($payload['body'] ?? $payload['message'] ?? ''));

        if ($title === '' && $body === '') {
            return;
        }

        $channelId = mb_trim((string) ($payload['channel_id'] ?? $this->inferChannelId($payload)));
        $category = isset($payload['category']) && is_string($payload['category']) && mb_trim($payload['category']) !== ''
            ? mb_trim($payload['category'])
            : (isset($payload['type']) && is_string($payload['type']) ? mb_trim($payload['type']) : null);
        $bypassQuietHours = (bool) ($payload['bypass_quiet_hours'] ?? (($payload['priority'] ?? null) === 'urgent'));

        $reservedEnvelopeKeys = [
            'title',
            'body',
            'message',
            'channel_id',
            'category',
            'bypass_quiet_hours',
            'icon',
            'action_text',
            'data',
        ];
        $topLevelMeta = [];
        foreach ($payload as $key => $value) {
            if (! is_string($key) || in_array($key, $reservedEnvelopeKeys, true)) {
                continue;
            }
            if (is_scalar($value) && $value !== '') {
                $topLevelMeta[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }

        $rawData = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $data = array_merge(
            $topLevelMeta,
            array_filter([
                'notification_id' => $notification->id ?? null,
                'type' => $payload['type'] ?? null,
                'action_url' => $payload['action_url'] ?? null,
            ], static fn (mixed $value): bool => $value !== null && $value !== ''),
            $rawData,
        );

        $stringData = [];
        foreach ($data as $key => $value) {
            if (is_scalar($value)) {
                $stringData[(string) $key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }

        $this->fcm->sendToUser(
            user: $notifiable,
            title: $title !== '' ? $title : 'KoAkademy',
            body: $body,
            channelId: $channelId !== '' ? $channelId : 'ko_announcements',
            data: $stringData,
            onlyClassReminderDevices: $channelId === 'ko_classes',
            category: $category,
            bypassQuietHours: $bypassQuietHours,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function inferChannelId(array $payload): string
    {
        $type = mb_strtolower((string) ($payload['type'] ?? ''));

        return match (true) {
            str_contains($type, 'tuition') || str_contains($type, 'finance') || str_contains($type, 'due') => 'ko_finance',
            str_contains($type, 'class') || str_contains($type, 'schedule') => 'ko_classes',
            str_contains($type, 'grade') || str_contains($type, 'lms') || str_contains($type, 'submission') || str_contains($type, 'enrollment') || str_contains($type, 'document') || str_contains($type, 'credential') => 'ko_academic',
            default => 'ko_announcements',
        };
    }
}
