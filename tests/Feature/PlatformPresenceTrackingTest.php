<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Auth\MobileTokenAuthService;
use App\Services\OnlineUserPresenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('tracks live web vs mobile presence and computes platform popularity', function (): void {
    $webUser = User::factory()->create();
    $mobileUser = User::factory()->create();
    $bothUser = User::factory()->create();

    $presence = app(OnlineUserPresenceService::class);
    $presence->recordActivity($webUser->id, OnlineUserPresenceService::PLATFORM_WEB);
    $presence->recordActivity($mobileUser->id, OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID, '0.2.2', 'whitelabel');
    $presence->recordActivity($bothUser->id, OnlineUserPresenceService::PLATFORM_WEB);
    $presence->recordActivity($bothUser->id, OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID, '0.2.2', 'official');

    $live = $presence->liveBreakdown();
    expect($live['total'])->toBe(3)
        ->and($live['web'])->toBe(2)
        ->and($live['mobile'])->toBe(2)
        ->and($live['both'])->toBe(1);

    $summary = $presence->popularitySummary(7);
    expect($summary['web_users'])->toBe(2)
        ->and($summary['mobile_users'])->toBe(2)
        ->and($summary['both_users'])->toBe(1)
        ->and($summary['total_active_users'])->toBe(3)
        ->and($summary['popular_platform'])->toBe('tie')
        ->and($summary['app_versions'])->toBe([['version' => '0.2.2', 'users' => 2]]);
});

it('records mobile activity through the api heartbeat endpoint', function (): void {
    $user = User::factory()->create();
    $token = $user->createToken('KoAkademy Android', [config('api.abilities.read'), config('api.abilities.write')])->plainTextToken;

    $this->withToken($token)
        ->withHeaders([
            'X-KoAkademy-Client' => 'android',
            'X-KoAkademy-App-Version' => '0.2.2',
            'X-KoAkademy-App-Variant' => 'whitelabel',
        ])
        ->postJson('/api/v1/auth/heartbeat')
        ->assertOk()
        ->assertJsonPath('ok', true);

    $user->refresh();
    expect($user->last_client_platform)->toBe(OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID)
        ->and($user->last_app_version)->toBe('0.2.2')
        ->and($user->last_mobile_active_at)->not->toBeNull();
});

it('immediately refreshes active app version within the 60-second throttle window without retaining previous versions', function (): void {
    Cache::flush();
    $user = User::factory()->create();
    $presence = app(OnlineUserPresenceService::class);

    // User active on previous version
    $presence->recordActivity($user->id, OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID, 'v0.5.22', 'official');
    expect($user->fresh()->last_app_version)->toBe('0.5.22');

    // User upgrades seconds later within the same 60s window
    $presence->recordActivity($user->id, OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID, 'v0.5.23', 'official');

    expect($user->fresh()->last_app_version)->toBe('0.5.23');

    $snapshot = $presence->livePresenceSnapshot();
    expect($snapshot['online_mobile'])->toBe(1)
        ->and($snapshot['online_app_versions'])->toHaveCount(1)
        ->and($snapshot['online_app_versions'][0]['version'])->toBe('0.5.23')
        ->and($snapshot['online_app_versions'][0]['users'])->toBe(1)
        ->and($snapshot['online_app_versions'][0]['is_latest'])->toBeTrue();

    $summary = $presence->popularitySummary(7);
    expect($summary['app_versions'])->toBe([['version' => '0.5.23', 'users' => 1]]);
});

it('deduplicates multi-day upgrades so historical summaries only count each user under their active version', function (): void {
    Cache::flush();
    $upgradedUser = User::factory()->create([
        'last_client_platform' => OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID,
        'last_app_version' => '0.5.23',
        'last_mobile_active_at' => now(),
        'last_active_at' => now(),
    ]);
    $offlineOldUser = User::factory()->create([
        'last_client_platform' => OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID,
        'last_app_version' => '0.5.20',
        'last_mobile_active_at' => now()->subHours(5),
        'last_active_at' => now()->subHours(5),
    ]);

    DB::table('user_platform_daily')->insert([
        [
            'user_id' => $upgradedUser->id,
            'activity_date' => now()->subDays(2)->toDateString(),
            'platform' => OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID,
            'app_variant' => 'official',
            'app_version' => '0.5.21',
            'hit_count' => 4,
            'last_seen_at' => now()->subDays(2),
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ],
        [
            'user_id' => $upgradedUser->id,
            'activity_date' => now()->subDay()->toDateString(),
            'platform' => OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID,
            'app_variant' => 'official',
            'app_version' => '0.5.22',
            'hit_count' => 3,
            'last_seen_at' => now()->subDay(),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ],
        [
            'user_id' => $upgradedUser->id,
            'activity_date' => now()->toDateString(),
            'platform' => OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID,
            'app_variant' => 'official',
            'app_version' => '0.5.23',
            'hit_count' => 2,
            'last_seen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'user_id' => $offlineOldUser->id,
            'activity_date' => now()->toDateString(),
            'platform' => OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID,
            'app_variant' => 'official',
            'app_version' => '0.5.20',
            'hit_count' => 1,
            'last_seen_at' => now()->subHours(5),
            'created_at' => now()->subHours(5),
            'updated_at' => now()->subHours(5),
        ],
    ]);

    $presence = app(OnlineUserPresenceService::class);

    // Live snapshot ONLY includes the currently online user (0.5.23), NOT the offline 0.5.20 user
    $snapshot = $presence->livePresenceSnapshot();
    expect($snapshot['online_mobile'])->toBe(1)
        ->and($snapshot['online_app_versions'])->toHaveCount(1)
        ->and($snapshot['online_app_versions'][0]['version'])->toBe('0.5.23')
        ->and($snapshot['online_users'])->toHaveCount(1)
        ->and($snapshot['online_users'][0]['active_mobile_version'])->toBe('0.5.23');

    // 7D summary includes both users, each counted ONCE under their current active version (no 0.5.21 or 0.5.22 ghosts!)
    $summary = $presence->popularitySummary(7);
    expect($summary['mobile_users'])->toBe(2)
        ->and($summary['app_versions'])->toBe([
            ['version' => '0.5.23', 'users' => 1],
            ['version' => '0.5.20', 'users' => 1],
        ]);
});

it('updates the calling admin version before rendering admin portal and presence endpoints', function (): void {
    Cache::flush();
    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'last_client_platform' => OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID,
        'last_app_version' => '0.5.22',
        'last_mobile_active_at' => now(),
        'last_active_at' => now(),
    ]);
    $webUser = User::factory()->create(['role' => UserRole::Student]);
    app(OnlineUserPresenceService::class)->recordActivity($webUser->id, OnlineUserPresenceService::PLATFORM_WEB, '1.33.0', 'web');

    $token = $admin->createToken('KoAkademy Android', [config('api.abilities.read'), config('api.abilities.write')])->plainTextToken;

    $response = $this->withToken($token)
        ->withHeaders([
            'X-KoAkademy-Client' => 'android',
            'X-KoAkademy-App-Version' => '0.5.23',
            'X-KoAkademy-App-Variant' => 'official',
        ])
        ->getJson('/api/v1/admin/presence')
        ->assertOk();

    $response->assertJsonPath('data.live_presence.online_mobile', 1)
        ->assertJsonPath('data.live_presence.online_web', 1)
        ->assertJsonPath('data.live_presence.online_app_versions.0.version', '0.5.23')
        ->assertJsonPath('data.live_presence.online_app_versions.0.users', 1)
        ->assertJsonPath('data.live_presence.online_web_versions.0.version', '1.33.0')
        ->assertJsonPath('data.live_presence.online_web_versions.0.users', 1);

    expect($admin->fresh()->last_app_version)->toBe('0.5.23');
});

it('records mobile token authentication as mobile presence rather than web', function (): void {
    Cache::flush();
    $user = User::factory()->create(['role' => UserRole::Student]);

    $request = Request::create('/api/v1/auth/login', 'POST', server: [
        'HTTP_X_KOAKADEMY_CLIENT' => 'android',
        'HTTP_X_KOAKADEMY_APP_VERSION' => '0.5.23',
        'HTTP_X_KOAKADEMY_APP_VARIANT' => 'official',
    ]);
    app()->instance('request', $request);

    app(MobileTokenAuthService::class)->tokenResponse($user, 'Pixel 10a');

    $user->refresh();
    expect($user->last_client_platform)->toBe(OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID)
        ->and($user->last_app_version)->toBe('0.5.23')
        ->and($user->last_mobile_active_at)->not->toBeNull()
        ->and($user->last_web_active_at)->toBeNull();
});

it('detects Windows Desktop users via client header and User-Agent without misclassifying them as Web', function (): void {
    Cache::flush();
    $desktopAdmin = User::factory()->create(['role' => UserRole::Admin]);
    $token = $desktopAdmin->createToken('KoAkademy Desktop', [config('api.abilities.read'), config('api.abilities.write')])->plainTextToken;

    // Works even for existing Desktop builds that send X-KoAkademy-Client + User-Agent without X-KoAkademy-App-Version
    $this->withToken($token)
        ->withHeaders([
            'X-KoAkademy-Client' => 'windows-desktop',
            'User-Agent' => 'KoAkademyDesktop/0.30.0 (Windows)',
        ])
        ->postJson('/api/v1/auth/heartbeat')
        ->assertOk()
        ->assertJsonPath('ok', true);

    $desktopAdmin->refresh();
    expect($desktopAdmin->last_client_platform)->toBe(OnlineUserPresenceService::PLATFORM_DESKTOP_WINDOWS)
        ->and($desktopAdmin->last_desktop_version)->toBe('0.30.0')
        ->and($desktopAdmin->last_desktop_active_at)->not->toBeNull()
        ->and($desktopAdmin->last_web_active_at)->toBeNull()
        ->and($desktopAdmin->last_mobile_active_at)->toBeNull();

    // Immediate upgrade to 0.31.0 via explicit headers updates version within 60s throttle window
    $response = $this->withToken($token)
        ->withHeaders([
            'X-KoAkademy-Client' => 'windows-desktop',
            'X-KoAkademy-App-Version' => '0.31.0',
            'X-KoAkademy-App-Variant' => 'whitelabel',
            'User-Agent' => 'KoAkademyDesktop/0.31.0 (Windows)',
        ])
        ->getJson('/api/v1/admin/presence')
        ->assertOk();

    $response->assertJsonPath('data.server_metrics_presence.online_desktop', 1)
        ->assertJsonPath('data.server_metrics_presence.online_web', 0)
        ->assertJsonPath('data.server_metrics_presence.online_mobile', 0)
        ->assertJsonPath('data.live_presence.online_desktop', 1)
        ->assertJsonPath('data.live_presence.online_desktop_only', 1)
        ->assertJsonPath('data.live_presence.latest_desktop_version', '0.31.0')
        ->assertJsonPath('data.live_presence.online_desktop_versions.0.version', '0.31.0')
        ->assertJsonPath('data.live_presence.online_desktop_versions.0.users', 1)
        ->assertJsonPath('data.live_presence.online_users.0.on_desktop', true)
        ->assertJsonPath('data.live_presence.online_users.0.on_web', false)
        ->assertJsonPath('data.live_presence.online_users.0.desktop_platform', 'windows')
        ->assertJsonPath('data.live_presence.online_users.0.active_desktop_version', '0.31.0')
        ->assertJsonPath('data.live_presence.online_users.0.desktop_variant', 'whitelabel')
        ->assertJsonPath('data.platform_usage.desktop_users', 1)
        ->assertJsonPath('data.platform_usage.desktop_share_percent', 100)
        ->assertJsonPath('data.platform_usage.popular_platform', 'desktop')
        ->assertJsonPath('data.platform_usage.desktop_versions.0.version', '0.31.0');
});

it('tracks concurrent Web, Mobile, and Desktop users independently and includes desktop in onlineUserIds', function (): void {
    Cache::flush();
    $webUser = User::factory()->create();
    $mobileUser = User::factory()->create();
    $desktopUser = User::factory()->create();
    $multiUser = User::factory()->create();

    $presence = app(OnlineUserPresenceService::class);
    $presence->recordActivity($webUser->id, OnlineUserPresenceService::PLATFORM_WEB, '1.40.0', 'web');
    $presence->recordActivity($mobileUser->id, OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID, '0.6.0', 'official');
    $presence->recordActivity($desktopUser->id, OnlineUserPresenceService::PLATFORM_DESKTOP_WINDOWS, '0.31.0', 'official');
    $presence->recordActivity($multiUser->id, OnlineUserPresenceService::PLATFORM_MOBILE_IOS, '0.6.1', 'official');
    $presence->recordActivity($multiUser->id, OnlineUserPresenceService::PLATFORM_DESKTOP_WINDOWS, '0.31.0', 'official');

    $onlineIds = $presence->onlineUserIds();
    expect($onlineIds)->toContain($desktopUser->id, $multiUser->id, $mobileUser->id, $webUser->id);

    $live = $presence->liveBreakdown();
    expect($live['total'])->toBe(4)
        ->and($live['web'])->toBe(1)
        ->and($live['mobile'])->toBe(2)
        ->and($live['desktop'])->toBe(2)
        ->and($live['web_only'])->toBe(1)
        ->and($live['mobile_only'])->toBe(1)
        ->and($live['desktop_only'])->toBe(1)
        ->and($live['both'])->toBe(1)
        ->and($live['multi_platform'])->toBe(1);

    $summary = $presence->popularitySummary(7);
    expect($summary['web_users'])->toBe(1)
        ->and($summary['mobile_users'])->toBe(2)
        ->and($summary['desktop_users'])->toBe(2)
        ->and($summary['both_users'])->toBe(1)
        ->and($summary['total_active_users'])->toBe(4)
        ->and($summary['web_share_percent'] + $summary['mobile_share_percent'] + $summary['desktop_share_percent'])->toBe(100)
        ->and($summary['desktop_versions'])->toBe([['version' => '0.31.0', 'users' => 2]]);
});
