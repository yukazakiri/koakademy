<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\OnlineUserPresenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;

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
