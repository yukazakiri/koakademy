<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\NotificationShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Broadcast;
use Symfony\Component\HttpFoundation\Response;

final class NotificationApiController extends Controller
{
    public function index(Request $request, NotificationShareService $notificationService): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $status = (string) $request->query('status', 'all');
        if (! in_array($status, ['all', 'unread', 'read'], true)) {
            $status = 'all';
        }

        $perPage = max(5, min(50, (int) $request->query('per_page', 30)));
        $paginator = $notificationService->paginateNotifications($user, $status, $perPage);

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
