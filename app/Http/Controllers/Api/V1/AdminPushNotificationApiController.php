<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PushNotificationTemplate;
use App\Models\User;
use App\Services\Push\AdminPushBroadcastService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminPushNotificationApiController extends Controller
{
    public function __construct(
        private readonly AdminPushBroadcastService $broadcastService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        return response()->json([
            'data' => $this->broadcastService->buildOverview($admin->school_id),
        ]);
    }

    public function send(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'body' => ['required', 'string', 'min:2', 'max:4000'],
            'category' => ['nullable', 'string', 'in:'.implode(',', PushNotificationTemplate::categories())],
            'audience' => ['nullable', 'string', 'max:80'],
            'channel' => ['nullable', 'string', 'in:ko_announcements,ko_classes'],
            'is_urgent' => ['nullable', 'boolean'],
            'publish_announcement' => ['nullable', 'boolean'],
            'template_id' => ['nullable', 'integer', 'exists:push_notification_templates,id'],
        ]);

        $campaign = $this->broadcastService->dispatch($admin, $validated);

        return response()->json([
            'message' => sprintf(
                'Sent to %d user%s (%d mobile device%s via FCM).',
                $campaign->in_app_sent_count,
                $campaign->in_app_sent_count === 1 ? '' : 's',
                $campaign->push_sent_count,
                $campaign->push_sent_count === 1 ? '' : 's',
            ),
            'data' => $campaign->toApiArray(),
        ], 201);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'category' => ['nullable', 'string', 'in:'.implode(',', PushNotificationTemplate::categories())],
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'body' => ['required', 'string', 'min:2', 'max:4000'],
            'default_audience' => ['nullable', 'string', 'max:80'],
            'channel' => ['nullable', 'string', 'in:ko_announcements,ko_classes'],
            'is_urgent' => ['nullable', 'boolean'],
        ]);

        $template = $this->broadcastService->createTemplate($admin, $validated);

        return response()->json([
            'message' => 'Push notification template created.',
            'data' => $template->toApiArray(),
        ], 201);
    }

    public function updateTemplate(Request $request, PushNotificationTemplate $template): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'category' => ['nullable', 'string', 'in:'.implode(',', PushNotificationTemplate::categories())],
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'body' => ['required', 'string', 'min:2', 'max:4000'],
            'default_audience' => ['nullable', 'string', 'max:80'],
            'channel' => ['nullable', 'string', 'in:ko_announcements,ko_classes'],
            'is_urgent' => ['nullable', 'boolean'],
        ]);

        $updated = $this->broadcastService->updateTemplate($admin, $template, $validated);

        return response()->json([
            'message' => 'Push notification template updated.',
            'data' => $updated->toApiArray(),
        ]);
    }

    public function destroyTemplate(Request $request, PushNotificationTemplate $template): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $template->delete();

        return response()->json([
            'message' => 'Push notification template deleted.',
        ]);
    }

    private function requireAdmin(Request $request): ?User
    {
        $user = $request->user();

        return ($user instanceof User && ($user->role?->canAccessAdminPortal() ?? false)) ? $user : null;
    }

    private function forbidden(): JsonResponse
    {
        return response()->json([
            'message' => 'Administrator access is required to manage push notifications.',
        ], 403);
    }
}
