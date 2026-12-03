<?php

declare(strict_types=1);

use App\Enums\NotificationChannel;
use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\MobileDeviceToken;
use App\Models\PushNotificationCampaign;
use App\Models\PushNotificationTemplate;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Announcement\Models\Announcement;

function makeAdminTestFcmKeyJson(string $projectId = 'dccphub-test-fcm'): string
{
    $options = [
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ];
    $resource = @openssl_pkey_new($options);
    $tempConf = null;

    if ($resource === false) {
        $candidates = array_filter([
            getenv('OPENSSL_CONF') ?: null,
            dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'extras'.DIRECTORY_SEPARATOR.'ssl'.DIRECTORY_SEPARATOR.'openssl.cnf',
            dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'openssl.cnf',
        ]);
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                $options['config'] = $candidate;
                break;
            }
        }
        if (! isset($options['config'])) {
            $tempConf = tempnam(sys_get_temp_dir(), 'ko_openssl_');
            if ($tempConf !== false) {
                file_put_contents($tempConf, "[req]\ndistinguished_name=dn\n[dn]\n");
                $options['config'] = $tempConf;
            }
        }
        $resource = openssl_pkey_new($options);
    }

    $privateKeyPem = '';
    openssl_pkey_export($resource, $privateKeyPem, null, $options);
    if (is_string($tempConf) && is_file($tempConf)) {
        @unlink($tempConf);
    }

    return (string) json_encode([
        'type' => 'service_account',
        'project_id' => $projectId,
        'client_email' => "fcm-sender@{$projectId}.iam.gserviceaccount.com",
        'private_key' => $privateKeyPem,
        'token_uri' => 'https://oauth2.googleapis.com/token',
    ]);
}

it('exposes Push Studio, default templates, and FCM push channel in the web admin Notifications page', function (): void {
    $school = School::factory()->create();
    GeneralSetting::firstOrCreateGlobal(['site_name' => 'DCCP Hub']);

    $admin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $school->id,
    ]);

    $response = $this->actingAs($admin)
        ->get(route('administrators.system-management.notifications.index'));

    $response->assertSuccessful();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('administrators/system-management/notifications')
        ->has('push_notifications.templates', 6)
        ->has('push_notifications.categories', 6)
        ->has('push_notifications.audience_stats.all')
    );

    // Enable the new `push` delivery channel alongside `mail` and `database`
    $this->actingAs($admin)
        ->put(route('administrators.system-management.notifications.update'), [
            'enabled_channels' => [
                NotificationChannel::Mail->value,
                NotificationChannel::Database->value,
                NotificationChannel::Push->value,
            ],
        ])
        ->assertRedirect();

    $settings = GeneralSetting::first();
    expect($settings->more_configs['notification_channels']['enabled_channels'] ?? [])
        ->toContain('push');
});

it('lets admins create/update/delete push templates and dispatch targeted FCM broadcasts from both web and mobile API', function (): void {
    Cache::flush();

    $school = School::factory()->create();
    GeneralSetting::firstOrCreateGlobal(['site_name' => 'DCCP Hub']);

    $admin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $school->id,
    ]);
    $student = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);
    $faculty = User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $school->id,
    ]);

    $studentFcm = str_repeat('stud_tok_', 6);
    $facultyFcm = str_repeat('fac_tok_', 6);

    MobileDeviceToken::query()->create([
        'user_id' => $student->id,
        'school_id' => $school->id,
        'platform' => 'android',
        'token_hash' => MobileDeviceToken::hashToken($studentFcm),
        'token' => $studentFcm,
        'class_reminders_enabled' => true,
        'reminder_minutes_before' => 15,
    ]);
    MobileDeviceToken::query()->create([
        'user_id' => $faculty->id,
        'school_id' => $school->id,
        'platform' => 'android',
        'token_hash' => MobileDeviceToken::hashToken($facultyFcm),
        'token' => $facultyFcm,
        'class_reminders_enabled' => true,
        'reminder_minutes_before' => 15,
    ]);

    config()->set('mobile.fcm.enabled', true);
    config()->set('mobile.fcm.project_id', 'dccphub-test-fcm');
    config()->set('mobile.fcm.service_account_json', base64_encode(makeAdminTestFcmKeyJson('dccphub-test-fcm')));

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'fake-google-oauth-token',
            'expires_in' => 3600,
        ], 200),
        'https://fcm.googleapis.com/v1/projects/dccphub-test-fcm/messages:send' => Http::response([
            'name' => 'projects/dccphub-test-fcm/messages/0:999',
        ], 200),
    ]);

    // 1. Non-admin students are blocked (403)
    $studentToken = $student->createToken('student-mobile', ['mobile:read', 'mobile:write'])->plainTextToken;
    $this->withToken($studentToken)
        ->getJson('/api/v1/admin/push-notifications')
        ->assertForbidden();

    // 2. Mobile Admin API: load overview & seeded templates
    app('auth')->forgetGuards();
    $adminToken = $admin->createToken('admin-mobile', ['mobile:read', 'mobile:write'])->plainTextToken;
    $this->withToken($adminToken)
        ->getJson('/api/v1/admin/push-notifications')
        ->assertOk()
        ->assertJsonPath('data.fcm_configured', true)
        ->assertJsonPath('data.audience_stats.students.devices', 1)
        ->assertJsonPath('data.audience_stats.faculty.devices', 1)
        ->assertJsonPath('data.audience_stats.all.devices', 2);

    // 3. Create, update, and verify custom template via Mobile Admin API
    $createTpl = $this->withToken($adminToken)
        ->postJson('/api/v1/admin/push-notifications/templates', [
            'name' => 'Typhoon Signal #2 Suspension',
            'category' => 'suspension',
            'title' => 'Classes Suspended Today (Typhoon)',
            'body' => 'All classes are suspended immediately due to Typhoon Signal #2.',
            'default_audience' => 'all',
            'is_urgent' => true,
        ])
        ->assertCreated();

    $templateId = (int) $createTpl->json('data.id');
    expect($templateId)->toBeGreaterThan(0);

    $this->withToken($adminToken)
        ->putJson("/api/v1/admin/push-notifications/templates/{$templateId}", [
            'name' => 'Typhoon Signal #3 Suspension',
            'category' => 'suspension',
            'title' => 'URGENT: Classes Suspended (Signal #3)',
            'body' => 'All face-to-face and online classes are suspended today.',
            'default_audience' => 'students',
            'is_urgent' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Typhoon Signal #3 Suspension')
        ->assertJsonPath('data.default_audience', 'students');

    // 4. Execute targeted Students-Only push via Mobile Admin API
    $this->withToken($adminToken)
        ->postJson('/api/v1/admin/push-notifications/send', [
            'title' => 'URGENT: Classes Suspended (Signal #3)',
            'body' => 'All face-to-face and online classes are suspended today.',
            'category' => 'suspension',
            'audience' => 'students',
            'is_urgent' => true,
            'publish_announcement' => true,
            'template_id' => $templateId,
        ])
        ->assertCreated()
        ->assertJsonPath('data.audience', 'students')
        ->assertJsonPath('data.in_app_sent_count', 1)
        ->assertJsonPath('data.push_sent_count', 1)
        ->assertJsonPath('data.status', 'sent');

    // Only student received the notification, NOT faculty
    expect($student->notifications()->count())->toBe(1)
        ->and($faculty->notifications()->count())->toBe(0);

    if (class_exists(Announcement::class) && Schema::hasTable('announcements')) {
        $urgentAnnouncement = Announcement::query()->where('title', 'URGENT: Classes Suspended (Signal #3)')->first();
        expect($urgentAnnouncement)->not->toBeNull()
            ->and($urgentAnnouncement->priority)->toBe('high');
    }

    // 5. Execute School-Wide broadcast from Web Admin Panel
    $this->actingAs($admin)
        ->post(route('administrators.system-management.notifications.push.send'), [
            'title' => 'Foundation Day Assembly Tomorrow',
            'body' => 'Please gather at the main gymnasium at 8:00 AM.',
            'category' => 'event',
            'audience' => 'all',
            'is_urgent' => false,
            'publish_announcement' => true,
        ])
        ->assertRedirect();

    if (class_exists(Announcement::class) && Schema::hasTable('announcements')) {
        $regularAnnouncement = Announcement::query()->where('title', 'Foundation Day Assembly Tomorrow')->first();
        expect($regularAnnouncement)->not->toBeNull()
            ->and($regularAnnouncement->priority)->toBe('medium');
    }

    expect(PushNotificationCampaign::query()->count())->toBe(2)
        ->and($student->notifications()->count())->toBe(2)
        ->and($faculty->notifications()->count())->toBe(1);

    // 6. Delete the custom template via Mobile Admin API
    $this->withToken($adminToken)
        ->deleteJson("/api/v1/admin/push-notifications/templates/{$templateId}")
        ->assertOk();

    expect(PushNotificationTemplate::query()->whereKey($templateId)->exists())->toBeFalse();
});
