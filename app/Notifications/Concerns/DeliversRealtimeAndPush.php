<?php

declare(strict_types=1);

namespace App\Notifications\Concerns;

use App\Models\User;
use App\Notifications\Channels\FcmChannel;
use App\Services\Push\FcmPushService;
use Illuminate\Notifications\Messages\BroadcastMessage;

/**
 * Adds real-time WebSocket ('broadcast') and background mobile push (FcmChannel)
 * delivery channels whenever broadcasting and/or FCM push are active for the deployment.
 */
trait DeliversRealtimeAndPush
{
    /**
     * @return list<string>
     */
    protected function realtimeAndPushChannels(object $notifiable): array
    {
        if (! $notifiable instanceof User) {
            return [];
        }

        $channels = [];

        $broadcastDriver = (string) config('broadcasting.default', 'null');
        if (in_array($broadcastDriver, ['pusher', 'reverb'], true)) {
            $channels[] = 'broadcast';
        }

        if ((bool) config('mobile.fcm.enabled', false) && app(FcmPushService::class)->isConfigured()) {
            $channels[] = FcmChannel::class;
        }

        return $channels;
    }

    /**
     * Build a consistent BroadcastMessage payload for KoAkademy's Pusher/Reverb listeners.
     *
     * @param  array<string, mixed>  $base
     */
    protected function buildBroadcastPayload(array $base): BroadcastMessage
    {
        $title = (string) ($base['title'] ?? 'KoAkademy Notice');
        $message = (string) ($base['message'] ?? $base['body'] ?? '');

        return new BroadcastMessage(array_merge($base, [
            'id' => $this->id,
            'title' => $title,
            'message' => $message,
            'created_at' => now()->toIso8601String(),
        ]));
    }
}
