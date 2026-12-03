<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MobileDeviceToken;
use App\Models\User;
use App\Notifications\StudentClassReminderNotification;
use App\Services\NotificationShareService;
use App\Services\Push\FcmPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

final class NotificationApiController extends Controller
{
    public function index(
        Request $request,
        NotificationShareService $notificationService,
        FcmPushService $fcm,
    ): JsonResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $status = (string) $request->query('status', 'all');
        if (! in_array($status, ['all', 'unread', 'read'], true)) {
            $status = 'all';
        }

        $perPage = max(5, min(50, (int) $request->query('per_page', 30)));
        $paginator = $notificationService->paginateNotifications($user, $status, $perPage);

        $registeredDevices = Schema::hasTable('mobile_device_tokens')
            ? MobileDeviceToken::query()->where('user_id', $user->id)->count()
            : 0;

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'unread_count' => $notificationService->getUnreadCount($user),
            ],
            'realtime' => $this->buildRealtimeConfig($user),
            'push' => [
                'fcm_enabled' => $fcm->isConfigured(),
                'registered_devices' => $registeredDevices,
            ],
        ]);
    }

    /**
     * Register or refresh a mobile device's Firebase Cloud Messaging (FCM) push token.
     */
    public function registerDevice(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:4096'],
            'platform' => ['nullable', 'string', 'in:android,ios'],
            'app_id' => ['nullable', 'string', 'max:160'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'class_reminders_enabled' => ['nullable', 'boolean'],
            'reminder_minutes_before' => ['nullable', 'integer', 'min:5', 'max:120'],
        ]);

        $token = mb_trim((string) $validated['token']);
        $record = MobileDeviceToken::query()->updateOrCreate(
            ['token_hash' => MobileDeviceToken::hashToken($token)],
            [
                'user_id' => $user->id,
                'school_id' => $user->school_id,
                'token' => $token,
                'platform' => (string) ($validated['platform'] ?? 'android'),
                'app_id' => isset($validated['app_id']) ? mb_trim((string) $validated['app_id']) : null,
                'device_name' => isset($validated['device_name']) ? mb_trim((string) $validated['device_name']) : null,
                'timezone' => isset($validated['timezone']) ? mb_trim((string) $validated['timezone']) : null,
                'class_reminders_enabled' => (bool) ($validated['class_reminders_enabled'] ?? true),
                'reminder_minutes_before' => (int) ($validated['reminder_minutes_before'] ?? config('mobile.fcm.default_lead_minutes', 15)),
                'last_seen_at' => now(),
            ],
        );

        return response()->json([
            'message' => 'Push notification device registered.',
            'data' => [
                'id' => $record->id,
                'platform' => $record->platform,
                'class_reminders_enabled' => $record->class_reminders_enabled,
                'reminder_minutes_before' => $record->reminder_minutes_before,
            ],
        ]);
    }

    /**
     * Unregister a mobile device's FCM token (typically on sign-out) so shared devices never leak alerts.
     */
    public function unregisterDevice(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'token' => ['required', 'string', 'min:10', 'max:4096'],
        ]);

        $deleted = MobileDeviceToken::query()
            ->where('user_id', $user->id)
            ->where('token_hash', MobileDeviceToken::hashToken((string) $validated['token']))
            ->delete();

        return response()->json([
            'message' => $deleted > 0 ? 'Push notification device unregistered.' : 'Device token was not registered.',
            'deleted' => $deleted > 0,
        ]);
    }

    /**
     * Send an immediate test class reminder notification to the signed-in user (database, Pusher, and FCM).
     */
    public function sendTestPush(Request $request, FcmPushService $fcm): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $title = 'KoAkademy Push Ready';
        $body = 'Realtime push & automatic class reminders are connected to your device.';

        $user->notify(new StudentClassReminderNotification(
            title: $title,
            message: $body,
            kind: 'test_push',
        ));

        $pushOutcome = $fcm->sendToUser(
            user: $user,
            title: $title,
            body: $body,
            channelId: 'ko_classes',
            data: ['type' => 'test_push'],
        );

        return response()->json([
            'message' => $pushOutcome['sent'] > 0
                ? 'Sent test push notification to your device.'
                : 'Saved to Notification Center (configure FCM on the server for background push).',
            'data' => $pushOutcome,
        ]);
    }

    public function markAsRead(Request $request, string $id, NotificationShareService $notificationService): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $notification = DatabaseNotification::query()
            ->where('id', $id)
            ->where('notifiable_id', $user->id)
            ->where('notifiable_type', $user::class)
            ->firstOrFail();

        if ($notification->read_at === null) {
            $notification->markAsRead();
        }

        return response()->json([
            'message' => 'Notification marked as read.',
            'unread_count' => $notificationService->getUnreadCount($user),
        ]);
    }

    public function markAllAsRead(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $user->unreadNotifications()->update(['read_at' => now()]);

        return response()->json([
            'message' => 'All notifications marked as read.',
            'unread_count' => 0,
        ]);
    }

    public function destroy(Request $request, string $id, NotificationShareService $notificationService): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $notification = DatabaseNotification::query()
            ->where('id', $id)
            ->where('notifiable_id', $user->id)
            ->where('notifiable_type', $user::class)
            ->firstOrFail();

        $notification->delete();

        return response()->json([
            'message' => 'Notification removed.',
            'unread_count' => $notificationService->getUnreadCount($user),
        ]);
    }

    /**
     * Authorize Pusher / Reverb private channels for Sanctum-authenticated mobile clients.
     */
    public function broadcastAuth(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $request->validate([
            'socket_id' => ['required', 'string', 'max:128'],
            'channel_name' => ['required', 'string', 'max:255'],
        ]);

        $response = Broadcast::auth($request);

        if ($response instanceof Response) {
            return $response;
        }

        return response()->json($response);
    }

    /** @return array<string, mixed> */
    private function buildRealtimeConfig(User $user): array
    {
        $driver = (string) config('broadcasting.default', 'null');
        if (! in_array($driver, ['pusher', 'reverb'], true)) {
            return ['enabled' => false, 'driver' => $driver];
        }

        /** @var array<string, mixed> $conn */
        $conn = (array) config("broadcasting.connections.{$driver}", []);
        $key = is_string($conn['key'] ?? null) ? mb_trim($conn['key']) : '';
        if ($key === '') {
            return ['enabled' => false, 'driver' => $driver];
        }

        /** @var array<string, mixed> $options */
        $options = (array) ($conn['options'] ?? []);
        $cluster = is_string($options['cluster'] ?? null) && mb_trim($options['cluster']) !== ''
            ? mb_trim($options['cluster'])
            : 'mt1';
        $scheme = is_string($options['scheme'] ?? null) ? mb_strtolower($options['scheme']) : 'https';
        $useTls = (bool) ($options['useTLS'] ?? ($scheme === 'https'));
        $rawHost = is_string($options['host'] ?? null) ? mb_trim($options['host']) : '';
        $port = (int) ($options['port'] ?? ($useTls ? 443 : 80));

        // Pusher PHP SDK uses api-{cluster}.pusher.com for HTTP publishing; WebSocket clients connect to ws-{cluster}.pusher.com.
        $wsHost = match (true) {
            $driver === 'pusher' && ($rawHost === '' || str_starts_with($rawHost, 'api-') && str_ends_with($rawHost, '.pusher.com')) => "ws-{$cluster}.pusher.com",
            $rawHost !== '' => $rawHost,
            default => "ws-{$cluster}.pusher.com",
        };

        return [
            'enabled' => true,
            'driver' => $driver,
            'key' => $key,
            'cluster' => $cluster,
            'ws_host' => $wsHost,
            'ws_port' => $port,
            'use_tls' => $useTls,
            'channel' => "private-App.Models.User.{$user->id}",
            'auth_endpoint' => '/api/v1/broadcasting/auth',
        ];
    }
}
