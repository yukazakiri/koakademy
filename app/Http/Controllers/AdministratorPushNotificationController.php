<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\GeneralSetting;
use App\Models\PushNotificationTemplate;
use App\Models\User;
use App\Services\Push\AdminPushBroadcastService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;

final class AdministratorPushNotificationController extends Controller
{
    public function __construct(
        private readonly AdminPushBroadcastService $broadcastService,
    ) {}

    public function send(Request $request): RedirectResponse
    {
        $this->authorize('updateNotifications', GeneralSetting::class);

        $validated = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'body' => ['required', 'string', 'min:2', 'max:4000'],
            'category' => ['nullable', 'string', 'in:'.implode(',', PushNotificationTemplate::categories())],
            'audience' => ['nullable', 'string', 'in:'.implode(',', PushNotificationTemplate::audiences())],
            'channel' => ['nullable', 'string', 'in:ko_announcements,ko_classes'],
            'is_urgent' => ['nullable', 'boolean'],
            'publish_announcement' => ['nullable', 'boolean'],
            'template_id' => ['nullable', 'integer', 'exists:push_notification_templates,id'],
        ]);

        /** @var User $admin */
        $admin = $request->user();
        $campaign = $this->broadcastService->dispatch($admin, $validated);

        $summary = sprintf(
            'Push broadcast "%s" sent to %d user%s (%d mobile device%s delivered).',
            $campaign->title,
            $campaign->in_app_sent_count,
            $campaign->in_app_sent_count === 1 ? '' : 's',
            $campaign->push_sent_count,
            $campaign->push_sent_count === 1 ? '' : 's',
        );

        return Redirect::back()->with('success', $summary);
    }

    public function storeTemplate(Request $request): RedirectResponse
    {
        $this->authorize('updateNotifications', GeneralSetting::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'category' => ['nullable', 'string', 'in:'.implode(',', PushNotificationTemplate::categories())],
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'body' => ['required', 'string', 'min:2', 'max:4000'],
            'default_audience' => ['nullable', 'string', 'in:'.implode(',', PushNotificationTemplate::audiences())],
            'channel' => ['nullable', 'string', 'in:ko_announcements,ko_classes'],
            'is_urgent' => ['nullable', 'boolean'],
        ]);

        /** @var User $admin */
        $admin = $request->user();
        $template = $this->broadcastService->createTemplate($admin, $validated);

        return Redirect::back()->with('success', "Push template \"{$template->name}\" created.");
    }

    public function updateTemplate(Request $request, PushNotificationTemplate $template): RedirectResponse
    {
        $this->authorize('updateNotifications', GeneralSetting::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'category' => ['nullable', 'string', 'in:'.implode(',', PushNotificationTemplate::categories())],
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'body' => ['required', 'string', 'min:2', 'max:4000'],
            'default_audience' => ['nullable', 'string', 'in:'.implode(',', PushNotificationTemplate::audiences())],
            'channel' => ['nullable', 'string', 'in:ko_announcements,ko_classes'],
            'is_urgent' => ['nullable', 'boolean'],
        ]);

        /** @var User $admin */
        $admin = $request->user();
        $this->broadcastService->updateTemplate($admin, $template, $validated);

        return Redirect::back()->with('success', "Push template \"{$template->name}\" updated.");
    }

    public function destroyTemplate(PushNotificationTemplate $template): RedirectResponse
    {
        $this->authorize('updateNotifications', GeneralSetting::class);

        $name = $template->name;
        $template->delete();

        return Redirect::back()->with('success', "Push template \"{$name}\" deleted.");
    }
}
