<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Enums\UserRole;
use App\Models\MobileDeviceToken;
use App\Models\PushNotificationCampaign;
use App\Models\PushNotificationTemplate;
use App\Models\User;
use App\Notifications\AdminPushBroadcastNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Announcement\Models\Announcement;
use Throwable;

/**
 * Shared service powering both the Web Admin Panel (System Management → Notifications)
 * and the Mobile Admin Portal Push Broadcast Studio & Templates manager.
 */
final class AdminPushBroadcastService
{
    public function __construct(
        private readonly FcmPushService $fcm,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function categoryDefinitions(): array
    {
        return [
            [
                'key' => PushNotificationTemplate::CATEGORY_SUSPENSION,
                'label' => 'School Suspension',
                'description' => 'Weather, typhoon, or sudden class suspension advisories.',
                'default_channel' => 'ko_announcements',
                'default_urgent' => true,
            ],
            [
                'key' => PushNotificationTemplate::CATEGORY_ANNOUNCEMENT,
                'label' => 'School-Wide Announcement',
                'description' => 'General memoranda, campus updates, and policy notices.',
                'default_channel' => 'ko_announcements',
                'default_urgent' => false,
            ],
            [
                'key' => PushNotificationTemplate::CATEGORY_EVENT,
                'label' => 'Campus Event',
                'description' => 'Assemblies, intramurals, seminars, and academic events.',
                'default_channel' => 'ko_announcements',
                'default_urgent' => false,
            ],
            [
                'key' => PushNotificationTemplate::CATEGORY_REMINDER,
                'label' => 'Reminder',
                'description' => 'Enrollment, tuition, exam, or class schedule reminders.',
                'default_channel' => 'ko_classes',
                'default_urgent' => false,
            ],
            [
                'key' => PushNotificationTemplate::CATEGORY_EMERGENCY,
                'label' => 'Emergency Advisory',
                'description' => 'High-priority safety, evacuation, or campus security alerts.',
                'default_channel' => 'ko_announcements',
                'default_urgent' => true,
            ],
            [
                'key' => PushNotificationTemplate::CATEGORY_CUSTOM,
                'label' => 'Custom',
                'description' => 'Custom institutional alert or reusable broadcast template.',
                'default_channel' => 'ko_announcements',
                'default_urgent' => false,
            ],
        ];
    }

    public function normalizeAudience(?string $raw): string
    {
        $lower = mb_strtolower(mb_trim((string) $raw));
        if ($lower === '' || $lower === 'all' || (str_contains($lower, 'student') && str_contains($lower, 'faculty'))) {
            return PushNotificationTemplate::AUDIENCE_ALL;
        }
        if (str_contains($lower, 'student')) {
            return PushNotificationTemplate::AUDIENCE_STUDENTS;
        }
        if (str_contains($lower, 'faculty') || str_contains($lower, 'teacher') || str_contains($lower, 'instructor')) {
            return PushNotificationTemplate::AUDIENCE_FACULTY;
        }
        if (str_contains($lower, 'admin') || str_contains($lower, 'staff')) {
            return PushNotificationTemplate::AUDIENCE_ADMINS;
        }

        return PushNotificationTemplate::AUDIENCE_ALL;
    }

    public function normalizeCategory(?string $raw): string
    {
        $lower = mb_strtolower(mb_trim((string) $raw));
        if (in_array($lower, PushNotificationTemplate::categories(), true)) {
            return $lower;
        }

        return PushNotificationTemplate::CATEGORY_ANNOUNCEMENT;
    }

    /**
     * Seed default starter templates once when none exist for the school/global scope.
     */
    public function ensureDefaultTemplates(?int $schoolId): void
    {
        if (! Schema::hasTable('push_notification_templates')) {
            return;
        }

        $exists = PushNotificationTemplate::query()
            ->where(static function (Builder $q) use ($schoolId): void {
                if ($schoolId !== null) {
                    $q->where('school_id', $schoolId)->orWhereNull('school_id');
                } else {
                    $q->whereNull('school_id');
                }
            })
            ->exists();

        if ($exists) {
            return;
        }

        $defaults = [
            [
                'slug' => 'class-suspension-weather',
                'name' => 'Class Suspension (Weather / Typhoon)',
                'category' => PushNotificationTemplate::CATEGORY_SUSPENSION,
                'title' => 'Class Suspension Advisory',
                'body' => 'Classes at all levels are suspended today due to inclement weather. Please stay safe indoors and watch for official resumption updates.',
                'default_audience' => PushNotificationTemplate::AUDIENCE_ALL,
                'channel' => 'ko_announcements',
                'is_urgent' => true,
            ],
            [
                'slug' => 'school-wide-announcement',
                'name' => 'School-Wide Announcement',
                'category' => PushNotificationTemplate::CATEGORY_ANNOUNCEMENT,
                'title' => 'Official Campus Announcement',
                'body' => 'Please review the latest campus memorandum from the Administration Office. Open the portal for full details and schedule adjustments.',
                'default_audience' => PushNotificationTemplate::AUDIENCE_ALL,
                'channel' => 'ko_announcements',
                'is_urgent' => false,
            ],
            [
                'slug' => 'upcoming-campus-event',
                'name' => 'Upcoming Campus Event',
                'category' => PushNotificationTemplate::CATEGORY_EVENT,
                'title' => 'Campus Event Invitation',
                'body' => 'Join us for our upcoming campus event! Check your schedule and venue details inside the portal so you do not miss out.',
                'default_audience' => PushNotificationTemplate::AUDIENCE_ALL,
                'channel' => 'ko_announcements',
                'is_urgent' => false,
            ],
            [
                'slug' => 'student-enrollment-exam-reminder',
                'name' => 'Enrollment & Exam Reminder',
                'category' => PushNotificationTemplate::CATEGORY_REMINDER,
                'title' => 'Academic Deadline Reminder',
                'body' => 'Friendly reminder to complete your enrollment clearance, tuition settlement, and exam permit requirements before the posted deadline.',
                'default_audience' => PushNotificationTemplate::AUDIENCE_STUDENTS,
                'channel' => 'ko_classes',
                'is_urgent' => false,
            ],
            [
                'slug' => 'faculty-meeting-grading-reminder',
                'name' => 'Faculty Meeting & Grade Submission',
                'category' => PushNotificationTemplate::CATEGORY_REMINDER,
                'title' => 'Faculty Advisory & Deadline',
                'body' => 'Reminder to all faculty members: please review upcoming department meeting schedules and finalize pending class grade submissions.',
                'default_audience' => PushNotificationTemplate::AUDIENCE_FACULTY,
                'channel' => 'ko_classes',
                'is_urgent' => false,
            ],
            [
                'slug' => 'campus-emergency-advisory',
                'name' => 'Campus Emergency Advisory',
                'category' => PushNotificationTemplate::CATEGORY_EMERGENCY,
                'title' => 'URGENT: Campus Safety Advisory',
                'body' => 'Immediate attention required: follow instructions from campus security and administration personnel until the all-clear notice is issued.',
                'default_audience' => PushNotificationTemplate::AUDIENCE_ALL,
                'channel' => 'ko_announcements',
                'is_urgent' => true,
            ],
        ];

        foreach ($defaults as $tpl) {
            PushNotificationTemplate::query()->create(array_merge($tpl, [
                'school_id' => $schoolId,
                'is_system' => true,
            ]));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function buildOverview(?int $schoolId): array
    {
        $this->ensureDefaultTemplates($schoolId);

        $templates = Schema::hasTable('push_notification_templates')
            ? PushNotificationTemplate::query()
                ->where(static function (Builder $q) use ($schoolId): void {
                    if ($schoolId !== null) {
                        $q->where('school_id', $schoolId)->orWhereNull('school_id');
                    } else {
                        $q->whereNull('school_id');
                    }
                })
                ->orderByDesc('is_urgent')
                ->orderBy('category')
                ->orderBy('name')
                ->get()
                ->map(static fn (PushNotificationTemplate $t): array => $t->toApiArray())
                ->values()
                ->all()
            : [];

        $campaigns = Schema::hasTable('push_notification_campaigns')
            ? PushNotificationCampaign::query()
                ->with('sender:id,name')
                ->when($schoolId !== null, static fn (Builder $q) => $q->where(static function (Builder $nested) use ($schoolId): void {
                    $nested->where('school_id', $schoolId)->orWhereNull('school_id');
                }))
                ->orderByDesc('sent_at')
                ->orderByDesc('id')
                ->limit(25)
                ->get()
                ->map(static fn (PushNotificationCampaign $c): array => $c->toApiArray())
                ->values()
                ->all()
            : [];

        return [
            'fcm_configured' => $this->fcm->isConfigured(),
            'fcm_enabled' => (bool) config('mobile.fcm.enabled', false),
            'fcm_project_id' => (string) config('mobile.fcm.project_id', ''),
            'daily_briefing_hour' => (int) config('mobile.fcm.daily_briefing_hour', 7),
            'default_lead_minutes' => (int) config('mobile.fcm.default_lead_minutes', 15),
            'audience_stats' => $this->audienceStats($schoolId),
            'categories' => $this->categoryDefinitions(),
            'templates' => $templates,
            'recent_campaigns' => $campaigns,
        ];
    }

    /**
     * @return array<string, array{users: int, devices: int, label: string}>
     */
    public function audienceStats(?int $schoolId): array
    {
        $audiences = [
            PushNotificationTemplate::AUDIENCE_ALL => 'All Students & Faculty',
            PushNotificationTemplate::AUDIENCE_STUDENTS => 'Students Only',
            PushNotificationTemplate::AUDIENCE_FACULTY => 'Faculty Only',
            PushNotificationTemplate::AUDIENCE_ADMINS => 'Admins Only',
        ];

        $hasDeviceTable = Schema::hasTable('mobile_device_tokens');
        $stats = [];

        foreach ($audiences as $key => $label) {
            $userQuery = $this->targetUsersQuery($key, $schoolId);
            $userCount = (clone $userQuery)->count();
            $deviceCount = 0;

            if ($hasDeviceTable && $userCount > 0) {
                $deviceCount = MobileDeviceToken::query()
                    ->whereIn('user_id', (clone $userQuery)->select('id'))
                    ->count();
            }

            $stats[$key] = [
                'label' => $label,
                'users' => $userCount,
                'devices' => $deviceCount,
            ];
        }

        return $stats;
    }

    /**
     * @param  array{
     *     name: string,
     *     category?: string,
     *     title: string,
     *     body: string,
     *     default_audience?: string,
     *     channel?: string,
     *     is_urgent?: bool,
     * }  $payload
     */
    public function createTemplate(User $admin, array $payload): PushNotificationTemplate
    {
        $name = mb_trim((string) $payload['name']);
        $category = $this->normalizeCategory($payload['category'] ?? null);
        $audience = $this->normalizeAudience($payload['default_audience'] ?? null);
        $channel = in_array($payload['channel'] ?? '', ['ko_announcements', 'ko_classes'], true)
            ? (string) $payload['channel']
            : ($category === PushNotificationTemplate::CATEGORY_REMINDER ? 'ko_classes' : 'ko_announcements');

        return PushNotificationTemplate::query()->create([
            'school_id' => $admin->school_id,
            'slug' => Str::slug(Str::limit($name, 80, '')).'-'.Str::lower(Str::random(5)),
            'name' => $name,
            'category' => $category,
            'title' => mb_trim((string) $payload['title']),
            'body' => mb_trim((string) $payload['body']),
            'default_audience' => $audience,
            'channel' => $channel,
            'is_urgent' => (bool) ($payload['is_urgent'] ?? false),
            'is_system' => false,
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function updateTemplate(User $admin, PushNotificationTemplate $template, array $payload): PushNotificationTemplate
    {
        $category = array_key_exists('category', $payload)
            ? $this->normalizeCategory((string) $payload['category'])
            : $template->category;
        $audience = array_key_exists('default_audience', $payload)
            ? $this->normalizeAudience((string) $payload['default_audience'])
            : $template->default_audience;
        $channel = array_key_exists('channel', $payload) && in_array($payload['channel'], ['ko_announcements', 'ko_classes'], true)
            ? (string) $payload['channel']
            : $template->channel;

        $template->update([
            'name' => array_key_exists('name', $payload) ? mb_trim((string) $payload['name']) : $template->name,
            'category' => $category,
            'title' => array_key_exists('title', $payload) ? mb_trim((string) $payload['title']) : $template->title,
            'body' => array_key_exists('body', $payload) ? mb_trim((string) $payload['body']) : $template->body,
            'default_audience' => $audience,
            'channel' => $channel,
            'is_urgent' => array_key_exists('is_urgent', $payload) ? (bool) $payload['is_urgent'] : $template->is_urgent,
            'updated_by' => $admin->id,
        ]);

        return $template->fresh() ?? $template;
    }

    /**
     * Execute a push notification broadcast to the targeted audience:
     * 1. Optionally creates a published Announcement banner/feed entry.
     * 2. Sends in-app Notification Center + Pusher realtime notification to target users.
     * 3. Sends FCM HTTP v1 mobile push notifications to all active registered devices.
     * 4. Records an auditable PushNotificationCampaign row.
     *
     * @param  array{
     *     title: string,
     *     body: string,
     *     category?: string,
     *     audience?: string,
     *     channel?: string,
     *     is_urgent?: bool,
     *     publish_announcement?: bool,
     *     template_id?: int|null,
     * }  $payload
     */
    public function dispatch(User $sender, array $payload): PushNotificationCampaign
    {
        $title = mb_trim((string) $payload['title']);
        $body = mb_trim((string) $payload['body']);
        $category = $this->normalizeCategory($payload['category'] ?? null);
        $audience = $this->normalizeAudience($payload['audience'] ?? null);
        $urgent = (bool) ($payload['is_urgent'] ?? in_array($category, [
            PushNotificationTemplate::CATEGORY_SUSPENSION,
            PushNotificationTemplate::CATEGORY_EMERGENCY,
        ], true));
        $channel = in_array($payload['channel'] ?? '', ['ko_announcements', 'ko_classes'], true)
            ? (string) $payload['channel']
            : ($category === PushNotificationTemplate::CATEGORY_REMINDER ? 'ko_classes' : 'ko_announcements');
        $publishAnnouncement = array_key_exists('publish_announcement', $payload)
            ? (bool) $payload['publish_announcement']
            : true;
        $templateId = isset($payload['template_id']) && is_numeric($payload['template_id'])
            ? (int) $payload['template_id']
            : null;
        if ($templateId !== null && ! PushNotificationTemplate::query()->whereKey($templateId)->exists()) {
            $templateId = null;
        }

        $schoolId = $sender->school_id;

        // 1. Optional Announcement entry for web portal banners & feeds
        $announcementId = null;
        if ($publishAnnouncement && class_exists(Announcement::class) && Schema::hasTable('announcements')) {
            try {
                $audienceRoles = match ($audience) {
                    PushNotificationTemplate::AUDIENCE_STUDENTS => ['student'],
                    PushNotificationTemplate::AUDIENCE_FACULTY => ['faculty'],
                    PushNotificationTemplate::AUDIENCE_ADMINS => ['admin'],
                    default => ['student', 'faculty'],
                };

                $announcementType = match ($category) {
                    PushNotificationTemplate::CATEGORY_SUSPENSION,
                    PushNotificationTemplate::CATEGORY_EMERGENCY => 'warning',
                    PushNotificationTemplate::CATEGORY_EVENT => 'success',
                    default => $urgent ? 'warning' : 'info',
                };

                $announcement = Announcement::query()->create([
                    'title' => $title,
                    'content' => $body,
                    'slug' => Str::slug(Str::limit($title, 60, '')).'-'.Str::lower(Str::random(6)),
                    'status' => 'published',
                    'type' => $announcementType,
                    'priority' => $urgent ? 'high' : 'normal',
                    'is_global' => true,
                    'visibility_scope' => 'global',
                    'audience_roles' => $audienceRoles,
                    'display_locations' => ['all'],
                    'is_active' => true,
                    'published_at' => now(),
                    'created_by' => $sender->id,
                    'school_id' => $schoolId,
                ]);
                $announcementId = $announcement->id;
            } catch (Throwable) {
                $announcementId = null;
            }
        }

        // 2. Resolve target users
        $targetUserIds = $this->targetUsersQuery($audience, $schoolId)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        $devicesTargeted = Schema::hasTable('mobile_device_tokens') && $targetUserIds !== []
            ? MobileDeviceToken::query()
                ->whereIn('user_id', $targetUserIds)
                ->count()
            : 0;

        // 3. Create campaign audit record first so notifications can reference campaign_id
        $campaign = PushNotificationCampaign::query()->create([
            'school_id' => $schoolId,
            'template_id' => $templateId,
            'category' => $category,
            'title' => $title,
            'body' => $body,
            'audience' => $audience,
            'channel' => $channel,
            'is_urgent' => $urgent,
            'publish_announcement' => $publishAnnouncement,
            'announcement_id' => $announcementId,
            'target_users_count' => count($targetUserIds),
            'in_app_sent_count' => 0,
            'push_devices_targeted' => $devicesTargeted,
            'push_sent_count' => 0,
            'push_failed_count' => 0,
            'status' => 'sending',
            'sent_by' => $sender->id,
            'sent_at' => now(),
        ]);

        // 4. Bulk-insert in-app Notification Center rows (chunks of 500 = ~25ms for 2,000 users;
        // avoids synchronous per-user Pusher HTTP fan-out that caused 20s+ API timeouts).
        $inAppSent = 0;
        if ($targetUserIds !== [] && Schema::hasTable('notifications')) {
            $notification = new AdminPushBroadcastNotification(
                title: $title,
                body: $body,
                category: $category,
                urgent: $urgent,
                channelId: $channel,
                campaignId: $campaign->id,
                announcementId: $announcementId,
            );
            $payloadJson = (string) json_encode($notification->toArray($sender));
            $notifiableType = (new User)->getMorphClass();
            $timestamp = now()->toDateTimeString();

            foreach (array_chunk($targetUserIds, 500) as $chunkIds) {
                $rows = [];
                foreach ($chunkIds as $uid) {
                    $rows[] = [
                        'id' => (string) Str::uuid(),
                        'type' => AdminPushBroadcastNotification::class,
                        'notifiable_type' => $notifiableType,
                        'notifiable_id' => $uid,
                        'data' => $payloadJson,
                        'read_at' => null,
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ];
                }

                try {
                    DB::table('notifications')->insert($rows);
                    $inAppSent += count($rows);
                } catch (Throwable) {
                }
            }
        }

        // 5. Deliver FCM HTTP v1 native mobile push notifications concurrently in batches of 25
        $pushTitle = $title;

        $fcmResult = $targetUserIds !== []
            ? $this->fcm->sendToUsers(
                userIds: $targetUserIds,
                title: $pushTitle,
                body: $body,
                data: [
                    'type' => 'admin_broadcast',
                    'category' => $category,
                    'urgent' => $urgent ? 'true' : 'false',
                    'campaign_id' => (string) $campaign->id,
                    'announcement_id' => $announcementId !== null ? (string) $announcementId : '',
                ],
                channelId: $channel,
            )
            : ['sent' => 0, 'failed' => 0, 'skipped' => true];

        $pushSent = (int) ($fcmResult['sent'] ?? 0);
        $pushFailed = (int) ($fcmResult['failed'] ?? 0);
        $skipped = (bool) ($fcmResult['skipped'] ?? false);

        $status = match (true) {
            $pushSent > 0 && $pushFailed === 0 => 'sent',
            $pushSent > 0 && $pushFailed > 0 => 'partial',
            $devicesTargeted === 0 || $skipped => $inAppSent > 0 ? 'in_app_only' : 'no_devices',
            default => 'failed',
        };

        $campaign->update([
            'in_app_sent_count' => $inAppSent,
            'push_sent_count' => $pushSent,
            'push_failed_count' => $pushFailed,
            'status' => $status,
        ]);

        return $campaign->fresh(['sender:id,name']) ?? $campaign;
    }

    /**
     * @return Builder<User>
     */
    private function targetUsersQuery(string $audience, ?int $schoolId): Builder
    {
        $studentRoles = [
            UserRole::Student->value,
            UserRole::GraduateStudent->value,
            UserRole::ShsStudent->value,
        ];

        $facultyRoles = array_merge(
            array_map(static fn (UserRole $r): string => $r->value, UserRole::facultyRanks()),
            ['faculty'],
        );

        $adminRoles = [
            UserRole::Developer->value,
            UserRole::SuperAdmin->value,
            UserRole::Admin->value,
            UserRole::President->value,
            UserRole::VicePresident->value,
            UserRole::Dean->value,
            UserRole::AssociateDean->value,
            UserRole::DepartmentHead->value,
            UserRole::ProgramChair->value,
            UserRole::Registrar->value,
            UserRole::AssistantRegistrar->value,
            UserRole::StudentAffairsOfficer->value,
            UserRole::Cashier->value,
            UserRole::AccountingOfficer->value,
            UserRole::BursarOfficer->value,
            UserRole::HRManager->value,
            UserRole::ITSupport->value,
            UserRole::AdministrativeAssistant->value,
        ];

        $query = User::query();

        if ($schoolId !== null && Schema::hasColumn('users', 'school_id')) {
            $query->where(static function (Builder $q) use ($schoolId): void {
                $q->where('school_id', $schoolId)->orWhereNull('school_id');
            });
        }

        if (Schema::hasColumn('users', 'is_active')) {
            $query->where(static function (Builder $q): void {
                $q->where('is_active', true)->orWhereNull('is_active');
            });
        }

        return match ($audience) {
            PushNotificationTemplate::AUDIENCE_STUDENTS => $query->whereIn('role', $studentRoles),
            PushNotificationTemplate::AUDIENCE_FACULTY => $query->whereIn('role', $facultyRoles),
            PushNotificationTemplate::AUDIENCE_ADMINS => $query->whereIn('role', $adminRoles),
            default => $query->whereIn('role', array_merge($studentRoles, $facultyRoles, $adminRoles)),
        };
    }
}
