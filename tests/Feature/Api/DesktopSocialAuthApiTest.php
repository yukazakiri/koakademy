<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Http\Controllers\Api\V1\Auth\MobileSocialAuthController;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use App\Services\Auth\MobileTokenAuthService;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    $this->school = School::factory()->create(['is_active' => true]);
    GeneralSetting::query()->create([
        'site_name' => 'KoAkademy',
        'semester' => 1,
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-31',
        'social_network' => [
            'google_enabled' => true,
            'google_client_id' => 'test-google-client-id',
            'google_client_secret' => 'test-google-secret',
        ],
    ]);
});

it('validates RFC 8252 desktop loopback callback URLs strictly', function (string $url, bool $expected): void {
    expect(MobileSocialAuthController::isValidDesktopLoopbackUrl($url))->toBe($expected);
})->with([
    'valid high loopback port' => ['http://127.0.0.1:49152/callback', true],
    'valid min port 1024' => ['http://127.0.0.1:1024/callback', true],
    'rejects privileged port' => ['http://127.0.0.1:80/callback', false],
    'rejects external host' => ['https://evil.example/callback', false],
    'rejects localhost alias' => ['http://localhost:49152/callback', false],
    'rejects wrong path' => ['http://127.0.0.1:49152/other', false],
    'rejects query injection' => ['http://127.0.0.1:49152/callback?x=1', false],
]);

it('passes valid desktop loopback redirect and PKCE challenge through social redirect', function (): void {
    $challenge = str_repeat('A', 43);
    $state = str_repeat('b', 32);

    $response = $this->get('/api/v1/auth/social/google/redirect?'.http_build_query([
        'code_challenge' => $challenge,
        'desktop_redirect' => 'http://127.0.0.1:51234/callback',
        'desktop_state' => $state,
    ]));

    $response->assertRedirect();
    $location = (string) $response->headers->get('Location');
    expect($location)
        ->toContain('desktop_redirect='.rawurlencode('http://127.0.0.1:51234/callback'))
        ->toContain('desktop_state='.$state)
        ->toContain('code_challenge='.$challenge);

    // Invalid external redirect must be dropped
    $badResponse = $this->get('/api/v1/auth/social/google/redirect?'.http_build_query([
        'desktop_redirect' => 'https://attacker.example/callback',
        'desktop_state' => $state,
    ]));
    $badLocation = (string) $badResponse->headers->get('Location');
    expect($badLocation)->not->toContain('desktop_redirect');
});

it('requires MFA challenge after PKCE social exchange when admin has 2FA enabled', function (): void {
    Notification::fake();

    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
        'has_email_authentication' => true,
        'security_two_factor_enabled' => true,
    ]);

    $verifier = str_repeat('v', 64);
    $challenge = mb_rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    $code = app(MobileTokenAuthService::class)->issueSocialExchangeCode($admin, 'google', $challenge);

    // Wrong PKCE verifier is rejected
    $this->postJson('/api/v1/auth/social/exchange', [
        'code' => $code,
        'code_verifier' => str_repeat('x', 64),
        'device_name' => 'KoAkademy Desktop',
    ])->assertUnprocessable();

    // Fresh code with valid verifier returns 202 MFA challenge
    $code2 = app(MobileTokenAuthService::class)->issueSocialExchangeCode($admin, 'google', $challenge);
    $response = $this->postJson('/api/v1/auth/social/exchange', [
        'code' => $code2,
        'code_verifier' => $verifier,
        'device_name' => 'KoAkademy Desktop',
    ]);

    $response->assertStatus(202)
        ->assertJsonStructure([
            'message',
            'data' => ['challenge_id', 'methods', 'email_code_sent', 'expires_at'],
        ])
        ->assertJsonPath('data.methods', ['email'])
        ->assertJsonPath('data.email_code_sent', true);
});
