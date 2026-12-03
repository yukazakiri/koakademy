<?php

declare(strict_types=1);

use App\Contracts\GoogleIdTokenVerifier;
use App\Enums\UserRole;
use App\Models\ConnectedAccount;
use App\Models\GeneralSetting;
use App\Models\User;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

function configureMobileSocialProviders(array $overrides = []): void
{
    $config = array_merge([
        'google_client_id' => 'google-web-client-id.apps.googleusercontent.com',
        'google_client_secret' => 'google-client-secret',
        'google_enabled' => true,
        'google_redirect_uri' => portalUrlForAdministrators('/auth/google/callback'),
        'github_client_id' => 'github-client-id',
        'github_client_secret' => 'github-client-secret',
        'github_enabled' => true,
        'github_redirect_uri' => portalUrlForAdministrators('/auth/github/callback'),
        'facebook_client_id' => 'fb-id-only',
        'facebook_client_secret' => '',
        'facebook_enabled' => true,
    ], $overrides);

    GeneralSetting::factory()->create([
        'social_network' => $config,
    ]);
}

function fakeMobileSocialiteUser(string $provider, array $attributes = [], array $raw = ['email_verified' => true]): void
{
    $user = SocialiteUser::fake(array_merge([
        'id' => "{$provider}-user-1",
        'name' => ucfirst($provider).' Student',
        'email' => 'mobile.student@example.com',
        'avatar' => 'https://example.com/avatar.jpg',
        'token' => "{$provider}-oauth-token",
        'refreshToken' => "{$provider}-refresh-token",
        'expiresIn' => 3600,
    ], $attributes));

    $user->setRaw($raw);

    Socialite::fake($provider, $user);
}

it('advertises only configured and enabled social providers in /api/v1/auth/methods', function (): void {
    configureMobileSocialProviders();

    $response = $this->getJson('/api/v1/auth/methods');

    $response->assertOk()
        ->assertJsonPath('data.password_reset', true)
        ->assertJsonPath('data.social.google.client_id', 'google-web-client-id.apps.googleusercontent.com')
        ->assertJsonPath('data.social.google.native_enabled', false)
        ->assertJsonCount(2, 'data.social.providers')
        ->assertJsonPath('data.social.providers.0.key', 'google')
        ->assertJsonPath('data.social.providers.1.key', 'github');

    expect($response->json('data.social.providers.0.redirect_url'))->toContain('/auth/google/redirect')
        ->and($response->json('data.social.providers.0.redirect_url'))->toContain('mobile=1')
        ->and($response->json('data.social.providers.1.redirect_url'))->toContain('/auth/github/redirect')
        ->and($response->json('data.social.providers.1.redirect_url'))->toContain('mobile=1');
});

it('redirects /api/v1/auth/social/{provider}/redirect into the session-backed Socialite entry route', function (): void {
    configureMobileSocialProviders();

    $this->get('/api/v1/auth/social/github/redirect')
        ->assertRedirect(route('social.auth.redirect', ['provider' => 'github', 'mobile' => 1]));

    $this->get('/api/v1/auth/social/linkedin/redirect')
        ->assertNotFound();
});

it('completes browser Custom Tab OAuth via single-use deep link exchange code without creating a web session', function (): void {
    configureMobileSocialProviders();
    fakeMobileSocialiteUser('github', [
        'id' => 'gh-student-42',
        'email' => 'gh.student@example.com',
    ]);

    $user = User::factory()->create([
        'email' => 'gh.student@example.com',
        'role' => UserRole::Student,
    ]);

    $this->get(portalUrlForAdministrators('/auth/github/redirect?mobile=1'))
        ->assertRedirect();

    $callback = $this->get(portalUrlForAdministrators('/auth/github/callback'))
        ->assertOk();

    $this->assertGuest();

    $location = (string) $callback->headers->get('X-Mobile-Deep-Link');
    expect($location)->toStartWith('koakademy://auth/social?')
        ->and($callback->getContent())->toContain('Open KoAkademy')
        ->and($callback->getContent())->toContain('koakademy://auth/social?');

    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
    $code = $params['code'] ?? '';
    expect($code)->not->toBeEmpty()
        ->and($params['provider'] ?? null)->toBe('github');

    $exchange = $this->postJson('/api/v1/auth/social/exchange', [
        'code' => $code,
        'device_name' => 'KoAkademy Android',
    ]);

    $exchange->assertOk()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.user.email', 'gh.student@example.com');

    expect($exchange->json('data.token'))->toBeString()->not->toBeEmpty();

    // Single-use code must fail on replay
    $this->postJson('/api/v1/auth/social/exchange', [
        'code' => $code,
        'device_name' => 'KoAkademy Android',
    ])->assertStatus(422)
        ->assertJsonPath('code', 'SOCIAL_EXCHANGE_INVALID');

    $this->assertDatabaseHas('connected_accounts', [
        'user_id' => $user->id,
        'provider' => 'github',
        'provider_id' => 'gh-student-42',
    ]);
});

it('redirects to deep link with error when mobile social callback email is unverified or unknown', function (): void {
    configureMobileSocialProviders();

    $user = User::factory()->create([
        'email' => 'unverified@example.com',
        'role' => UserRole::Student,
    ]);

    fakeMobileSocialiteUser('github', [
        'id' => 'gh-unverified-1',
        'email' => 'unverified@example.com',
    ], ['email_verified' => false]);

    $this->get(portalUrlForAdministrators('/auth/github/redirect?mobile=1'))->assertRedirect();
    $callback = $this->get(portalUrlForAdministrators('/auth/github/callback'))->assertOk();

    $location = (string) $callback->headers->get('X-Mobile-Deep-Link');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);

    expect($location)->toStartWith('koakademy://auth/social?')
        ->and($params['code'] ?? null)->toBeNull()
        ->and($params['error'] ?? '')->toContain('not verified');

    $this->assertDatabaseMissing('connected_accounts', [
        'user_id' => $user->id,
        'provider' => 'github',
    ]);
});

it('enforces 2FA challenge when exchanging a mobile social code for a 2FA-enabled account', function (): void {
    configureMobileSocialProviders();
    fakeMobileSocialiteUser('google', [
        'id' => 'google-2fa-1',
        'email' => 'mfa.student@example.com',
    ]);

    $user = User::factory()->create([
        'email' => 'mfa.student@example.com',
        'role' => UserRole::Admin,
        'app_authentication_secret' => 'JBSWY3DPEHPK3PXP',
        'security_two_factor_enabled' => true,
    ]);

    $this->get(portalUrlForAdministrators('/auth/google/redirect?mobile=1'))->assertRedirect();
    $callback = $this->get(portalUrlForAdministrators('/auth/google/callback'))->assertOk();

    parse_str((string) parse_url((string) $callback->headers->get('X-Mobile-Deep-Link'), PHP_URL_QUERY), $params);

    $this->postJson('/api/v1/auth/social/exchange', [
        'code' => $params['code'],
        'device_name' => 'KoAkademy Android',
    ])->assertStatus(202)
        ->assertJsonStructure([
            'message',
            'data' => ['challenge_id', 'methods', 'expires_at'],
        ]);
});

it('signs in natively with a verified Google Credential Manager ID token and preserves custom avatars and tokens', function (): void {
    configureMobileSocialProviders();

    $user = User::factory()->create([
        'email' => 'native.google@example.com',
        'role' => UserRole::Student,
        'avatar_url' => '/storage/avatars/custom-upload.jpg',
    ]);

    ConnectedAccount::query()->create([
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => 'google-sub-999',
        'email' => 'native.google@example.com',
        'token' => 'existing-calendar-oauth-token',
    ]);

    $verifier = Mockery::mock(GoogleIdTokenVerifier::class);
    $verifier->shouldReceive('verify')
        ->once()
        ->with('valid-google-id-token', 'google-web-client-id.apps.googleusercontent.com')
        ->andReturn([
            'sub' => 'google-sub-999',
            'email' => 'native.google@example.com',
            'email_verified' => true,
            'name' => 'Native Google User',
            'picture' => 'https://lh3.googleusercontent.com/new-pic.jpg',
        ]);
    app()->instance(GoogleIdTokenVerifier::class, $verifier);

    $response = $this->postJson('/api/v1/auth/social/google', [
        'id_token' => 'valid-google-id-token',
        'device_name' => 'KoAkademy Android',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.user.email', 'native.google@example.com');

    expect($user->refresh()->avatar_url)->toBe('/storage/avatars/custom-upload.jpg')
        ->and(ConnectedAccount::query()->where('provider_id', 'google-sub-999')->first()?->token)
        ->toBe('existing-calendar-oauth-token');
});

it('rejects invalid or unverified native Google ID tokens cleanly', function (): void {
    configureMobileSocialProviders();

    User::factory()->create([
        'email' => 'victim.mobile@example.com',
        'role' => UserRole::Student,
    ]);

    $verifier = Mockery::mock(GoogleIdTokenVerifier::class);
    $verifier->shouldReceive('verify')
        ->once()
        ->with('bad-token', 'google-web-client-id.apps.googleusercontent.com')
        ->andReturn(null);
    $verifier->shouldReceive('verify')
        ->once()
        ->with('unverified-token', 'google-web-client-id.apps.googleusercontent.com')
        ->andReturn([
            'sub' => 'google-sub-unverified',
            'email' => 'victim.mobile@example.com',
            'email_verified' => false,
            'name' => 'Attacker',
            'picture' => null,
        ]);
    app()->instance(GoogleIdTokenVerifier::class, $verifier);

    $this->postJson('/api/v1/auth/social/google', [
        'id_token' => 'bad-token',
    ])->assertStatus(401)
        ->assertJsonPath('code', 'INVALID_GOOGLE_TOKEN');

    $this->postJson('/api/v1/auth/social/google', [
        'id_token' => 'unverified-token',
    ])->assertStatus(422)
        ->assertJsonPath('code', 'SOCIAL_EMAIL_UNVERIFIED');
});

it('auto-links a verified native Google ID token, syncs unset avatar, and enforces 2FA when enabled', function (): void {
    configureMobileSocialProviders();

    $student = User::factory()->create([
        'email' => 'autolink.student@example.com',
        'role' => UserRole::Student,
        'avatar_url' => null,
    ]);

    $mfaAdmin = User::factory()->create([
        'email' => 'mfa.google@example.com',
        'role' => UserRole::Admin,
        'app_authentication_secret' => 'JBSWY3DPEHPK3PXP',
        'security_two_factor_enabled' => true,
    ]);

    $verifier = Mockery::mock(GoogleIdTokenVerifier::class);
    $verifier->shouldReceive('verify')
        ->once()
        ->with('autolink-token', 'google-web-client-id.apps.googleusercontent.com')
        ->andReturn([
            'sub' => 'google-sub-autolink',
            'email' => 'autolink.student@example.com',
            'email_verified' => true,
            'name' => 'Auto Linked Student',
            'picture' => 'https://lh3.googleusercontent.com/student-pic.jpg',
        ]);
    $verifier->shouldReceive('verify')
        ->once()
        ->with('mfa-google-token', 'google-web-client-id.apps.googleusercontent.com')
        ->andReturn([
            'sub' => 'google-sub-mfa',
            'email' => 'mfa.google@example.com',
            'email_verified' => true,
            'name' => 'MFA Admin',
            'picture' => null,
        ]);
    app()->instance(GoogleIdTokenVerifier::class, $verifier);

    $this->postJson('/api/v1/auth/social/google', [
        'id_token' => 'autolink-token',
        'device_name' => 'Pixel 9',
    ])->assertOk()
        ->assertJsonPath('message', 'Google is now linked. You can use it to sign in next time.')
        ->assertJsonPath('data.user.email', 'autolink.student@example.com');

    expect($student->refresh()->avatar_url)->toBe('https://lh3.googleusercontent.com/student-pic.jpg');
    $this->assertDatabaseHas('connected_accounts', [
        'user_id' => $student->id,
        'provider' => 'google',
        'provider_id' => 'google-sub-autolink',
    ]);

    $this->postJson('/api/v1/auth/social/google', [
        'id_token' => 'mfa-google-token',
        'device_name' => 'Pixel 9',
    ])->assertStatus(202)
        ->assertJsonStructure(['data' => ['challenge_id', 'methods', 'expires_at']]);
});

it('rejects suspended and non-mobile-role users on social login without creating connected accounts', function (): void {
    configureMobileSocialProviders();

    $suspended = User::factory()->create([
        'email' => 'suspended.social@example.com',
        'role' => UserRole::Student,
        'suspended_at' => now(),
    ]);

    $basicUser = User::factory()->create([
        'email' => 'basic.role@example.com',
        'role' => UserRole::User,
    ]);

    $verifier = Mockery::mock(GoogleIdTokenVerifier::class);
    $verifier->shouldReceive('verify')
        ->once()
        ->with('suspended-google-token', 'google-web-client-id.apps.googleusercontent.com')
        ->andReturn([
            'sub' => 'google-sub-suspended',
            'email' => 'suspended.social@example.com',
            'email_verified' => true,
            'name' => 'Suspended',
            'picture' => null,
        ]);
    $verifier->shouldReceive('verify')
        ->once()
        ->with('basic-role-token', 'google-web-client-id.apps.googleusercontent.com')
        ->andReturn([
            'sub' => 'google-sub-basic',
            'email' => 'basic.role@example.com',
            'email_verified' => true,
            'name' => 'Basic Role',
            'picture' => null,
        ]);
    app()->instance(GoogleIdTokenVerifier::class, $verifier);

    $this->postJson('/api/v1/auth/social/google', ['id_token' => 'suspended-google-token'])
        ->assertStatus(403)
        ->assertJsonPath('code', 'ACCOUNT_SUSPENDED');

    $this->postJson('/api/v1/auth/social/google', ['id_token' => 'basic-role-token'])
        ->assertStatus(403)
        ->assertJsonPath('code', 'MOBILE_ROLE_UNSUPPORTED');

    // Browser Custom Tab callback must also reject without linking connected_accounts
    fakeMobileSocialiteUser('github', [
        'id' => 'gh-basic-user',
        'email' => 'basic.role@example.com',
    ]);

    $this->get(portalUrlForAdministrators('/auth/github/redirect?mobile=1'))->assertRedirect();
    $callback = $this->get(portalUrlForAdministrators('/auth/github/callback'))->assertOk();
    parse_str((string) parse_url((string) $callback->headers->get('X-Mobile-Deep-Link'), PHP_URL_QUERY), $params);

    expect($params['code'] ?? null)->toBeNull()
        ->and($params['error'] ?? '')->toContain('Student, Faculty, and Admin accounts only');

    $this->assertDatabaseMissing('connected_accounts', ['user_id' => $suspended->id]);
    $this->assertDatabaseMissing('connected_accounts', ['user_id' => $basicUser->id]);
});

it('forwards HTTPS /mobile/social-callback App Link into the koakademy:// deep link', function (): void {
    $response = $this->get('/mobile/social-callback?code=abc123&provider=github');

    $response->assertRedirect();
    $location = (string) $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);

    expect($location)->toStartWith('koakademy://auth/social?')
        ->and($params['code'] ?? null)->toBe('abc123')
        ->and($params['provider'] ?? null)->toBe('github')
        ->and($params['server'] ?? null)->not->toBeEmpty();
});
