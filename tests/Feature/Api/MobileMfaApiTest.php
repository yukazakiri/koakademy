<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Filament\Auth\MultiFactor\SecurityAwareAppAuthentication;
use App\Models\User;
use App\Notifications\SecurityActivityNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use PragmaRX\Google2FA\Google2FA;

it('returns the current MFA configuration summary for an authenticated user', function (): void {
    $user = User::factory()->create([
        'role' => UserRole::Student,
        'email' => 'ada.mfa@koakademy.edu',
        'has_email_authentication' => false,
        'security_two_factor_enabled' => true,
    ]);

    Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);

    $this->getJson('/api/v1/auth/mfa')
        ->assertSuccessful()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.security_two_factor_enabled', true)
        ->assertJsonPath('data.requires_two_factor_challenge', false)
        ->assertJsonPath('data.has_password', true)
        ->assertJsonPath('data.authenticator_app.enabled', false)
        ->assertJsonPath('data.authenticator_app.recovery_codes_count', 0)
        ->assertJsonPath('data.email_authentication.enabled', false)
        ->assertJsonPath('data.email_authentication.email', 'ada.mfa@koakademy.edu')
        ->assertJsonPath('data.passkeys.count', 0)
        ->assertJsonPath('data.configured_methods_count', 0);

    $this->getJson('/api/v1/profile/me')
        ->assertSuccessful()
        ->assertJsonPath('data.mfa.security_two_factor_enabled', true)
        ->assertJsonPath('data.mfa.configured_methods_count', 0);
});

it('enables and confirms authenticator app MFA, generates working recovery codes, and enforces cross-user setup isolation', function (): void {
    Notification::fake();

    $user = User::factory()->create([
        'role' => UserRole::Student,
        'email' => 'totp.student@koakademy.edu',
        'password' => Hash::make('SecretPass123!'),
    ]);
    $otherUser = User::factory()->create([
        'role' => UserRole::Student,
    ]);

    Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);

    $setupResponse = $this->postJson('/api/v1/auth/mfa/app/setup')
        ->assertSuccessful();

    $setupId = (string) $setupResponse->json('data.setup_id');
    $secret = (string) $setupResponse->json('data.secret');
    $otpauthUri = (string) $setupResponse->json('data.otpauth_uri');

    expect($setupId)->not->toBeEmpty()
        ->and($secret)->not->toBeEmpty()
        ->and($otpauthUri)->toStartWith('otpauth://totp/');

    // Another user cannot confirm this setup_id (IDOR protection)
    Sanctum::actingAs($otherUser, ['mobile:read', 'mobile:write']);
    $this->postJson('/api/v1/auth/mfa/app/confirm', [
        'setup_id' => $setupId,
        'code' => (new Google2FA())->getCurrentOtp($secret),
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'MFA_SETUP_EXPIRED');

    // Back as owner: invalid code is rejected without erasing setup
    Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);
    $this->postJson('/api/v1/auth/mfa/app/confirm', [
        'setup_id' => $setupId,
        'code' => '000000',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'INVALID_TOTP_CODE');

    // Valid TOTP activates authenticator app and issues recovery codes once
    $validOtp = (new Google2FA())->getCurrentOtp($secret);
    $confirmResponse = $this->postJson('/api/v1/auth/mfa/app/confirm', [
        'setup_id' => $setupId,
        'code' => $validOtp,
    ])->assertSuccessful()
        ->assertJsonPath('data.authenticator_app.enabled', true)
        ->assertJsonPath('data.requires_two_factor_challenge', true)
        ->assertJsonPath('data.configured_methods_count', 1);

    $recoveryCodes = $confirmResponse->json('recovery_codes');
    expect($recoveryCodes)->toBeArray()->not->toBeEmpty();

    $user->refresh();
    expect($user->getAppAuthenticationSecret())->toBe($secret);
    expect(app(SecurityAwareAppAuthentication::class)->verifyRecoveryCode($recoveryCodes[0], $user))->toBeTrue();

    Notification::assertSentTo($user, SecurityActivityNotification::class);

    // Subsequent login now challenges for authenticator & recovery_code
    $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'SecretPass123!',
        'device_name' => 'KoAkademy Android',
    ])->assertStatus(202)
        ->assertJsonPath('data.methods', ['authenticator', 'recovery_code']);
});

it('requires password confirmation to regenerate recovery codes and remove authenticator app', function (): void {
    Notification::fake();

    $user = User::factory()->create([
        'role' => UserRole::Admin,
        'password' => Hash::make('AdminPass123!'),
    ]);

    $secret = (new Google2FA())->generateSecretKey();
    $user->saveAppAuthenticationSecret($secret);
    $appAuth = app(SecurityAwareAppAuthentication::class);
    $initialCodes = $appAuth->generateRecoveryCodes();
    $appAuth->saveRecoveryCodes($user, $initialCodes);

    Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);

    // Wrong password rejected for regeneration
    $this->postJson('/api/v1/auth/mfa/app/recovery-codes', [
        'password' => 'WrongPass!',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'INVALID_PASSWORD');

    // Valid password regenerates recovery codes
    $regenResponse = $this->postJson('/api/v1/auth/mfa/app/recovery-codes', [
        'password' => 'AdminPass123!',
    ])->assertSuccessful();

    $newCodes = $regenResponse->json('recovery_codes');
    expect($newCodes)->toBeArray()->not->toBeEmpty()
        ->and($newCodes)->not->toBe($initialCodes);

    // Wrong password rejected for removal
    $this->deleteJson('/api/v1/auth/mfa/app', [
        'password' => 'WrongPass!',
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'INVALID_PASSWORD');

    // Valid password removes authenticator app & recovery codes
    $this->deleteJson('/api/v1/auth/mfa/app', [
        'password' => 'AdminPass123!',
    ])->assertSuccessful()
        ->assertJsonPath('data.authenticator_app.enabled', false)
        ->assertJsonPath('data.authenticator_app.recovery_codes_count', 0);

    $user->refresh();
    expect($user->getAppAuthenticationSecret())->toBeNull()
        ->and($user->getAppAuthenticationRecoveryCodes())->toBeNull();
});

it('toggles email authentication and master login protection with password checks when weakening security', function (): void {
    Notification::fake();

    $user = User::factory()->create([
        'role' => UserRole::Professor,
        'email' => 'prof.mfa@koakademy.edu',
        'password' => Hash::make('FacultyPass123!'),
        'has_email_authentication' => false,
        'security_two_factor_enabled' => true,
    ]);

    Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);

    // Enable email codes without password
    $this->putJson('/api/v1/auth/mfa/email', ['enabled' => true])
        ->assertSuccessful()
        ->assertJsonPath('data.email_authentication.enabled', true)
        ->assertJsonPath('data.requires_two_factor_challenge', true);

    // Pausing master protection requires current password
    $this->putJson('/api/v1/auth/mfa/protection', ['enabled' => false])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'INVALID_PASSWORD');

    $this->putJson('/api/v1/auth/mfa/protection', [
        'enabled' => false,
        'password' => 'FacultyPass123!',
    ])->assertSuccessful()
        ->assertJsonPath('data.security_two_factor_enabled', false)
        ->assertJsonPath('data.requires_two_factor_challenge', false)
        ->assertJsonPath('data.email_authentication.enabled', true);

    // While paused, login bypasses 2FA while saved method stays intact
    $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'FacultyPass123!',
        'device_name' => 'KoAkademy Android',
    ])->assertSuccessful()
        ->assertJsonStructure(['data' => ['token']]);

    // Resume protection without password
    $this->putJson('/api/v1/auth/mfa/protection', ['enabled' => true])
        ->assertSuccessful()
        ->assertJsonPath('data.security_two_factor_enabled', true)
        ->assertJsonPath('data.requires_two_factor_challenge', true);

    // Disabling email codes requires password
    $this->putJson('/api/v1/auth/mfa/email', ['enabled' => false, 'password' => 'wrong'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'INVALID_PASSWORD');

    $this->putJson('/api/v1/auth/mfa/email', ['enabled' => false, 'password' => 'FacultyPass123!'])
        ->assertSuccessful()
        ->assertJsonPath('data.email_authentication.enabled', false)
        ->assertJsonPath('data.requires_two_factor_challenge', false);
});

it('allows social-only accounts without a provisioned password to update MFA settings cleanly', function (): void {
    Notification::fake();

    $user = User::factory()->create([
        'role' => UserRole::Student,
        'has_email_authentication' => true,
        'security_two_factor_enabled' => true,
    ]);
    $user->markPasswordProvisioned(false);
    $user->save();

    Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);

    $this->getJson('/api/v1/auth/mfa')
        ->assertSuccessful()
        ->assertJsonPath('data.has_password', false);

    $this->putJson('/api/v1/auth/mfa/protection', ['enabled' => false])
        ->assertSuccessful()
        ->assertJsonPath('data.security_two_factor_enabled', false);

    $this->putJson('/api/v1/auth/mfa/email', ['enabled' => false])
        ->assertSuccessful()
        ->assertJsonPath('data.email_authentication.enabled', false);
});
