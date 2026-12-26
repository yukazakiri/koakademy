<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Filament\Auth\MultiFactor\SecurityAwareAppAuthentication;
use App\Models\User;
use App\Notifications\FilamentEmailAuthenticationCode;
use App\Services\AdministratorUserAccessService;
use App\Services\Auth\PendingMfaChallengeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function mfaTestAdmin(array $permissions = ['Update:User']): User
{
    $admin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'email_verified_at' => now(),
    ]);
    $role = Role::findOrCreate(UserRole::SuperAdmin->value, 'web');
    $admin->assignRole($role);

    foreach ($permissions as $permission) {
        $admin->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $admin;
}

function mfaTestUser(array $overrides = []): array
{
    $appAuth = SecurityAwareAppAuthentication::make();
    $secret = $appAuth->generateSecret();
    $plainRecoveryCodes = $appAuth->generateRecoveryCodes();

    $user = User::factory()->create(array_merge([
        'role' => UserRole::Student,
        'password' => Hash::make('OldPass123!'),
        'app_authentication_secret' => $secret,
        'has_email_authentication' => true,
        'security_two_factor_enabled' => true,
        'session_version' => 1,
    ], $overrides));

    $appAuth->saveRecoveryCodes($user, $plainRecoveryCodes);
    $user->refresh();

    return [
        'user' => $user,
        'secret' => $secret,
        'recovery_codes' => $plainRecoveryCodes,
        'app_auth' => $appAuth,
    ];
}

function assertBrowserChallengeCleared(): void
{
    expect(session(PendingMfaChallengeService::SESSION_USER_ID))->toBeNull()
        ->and(session(PendingMfaChallengeService::SESSION_REMEMBER))->toBeNull()
        ->and(session(PendingMfaChallengeService::SESSION_VERSION))->toBeNull()
        ->and(session(PendingMfaChallengeService::SESSION_PASSWORD_FINGERPRINT))->toBeNull()
        ->and(session(PendingMfaChallengeService::SESSION_EXPIRES_AT))->toBeNull()
        ->and(session(PendingMfaChallengeService::SESSION_PASSKEY_OPTIONS))->toBeNull();
}

function dummyPasskeyCredentialPayload(): string
{
    $b64url = static fn (string $raw): string => mb_rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    $clientDataJson = json_encode([
        'type' => 'webauthn.get',
        'challenge' => 'dGVzdC1jaGFsbGVuZ2U',
        'origin' => 'http://localhost',
    ], JSON_THROW_ON_ERROR);

    return json_encode([
        'id' => $b64url('test-cred-id'),
        'rawId' => $b64url('test-cred-id'),
        'type' => 'public-key',
        'response' => [
            'clientDataJSON' => $b64url($clientDataJson),
            'authenticatorData' => $b64url(str_repeat("\x01", 37)),
            'signature' => $b64url('signature-bytes'),
        ],
    ], JSON_THROW_ON_ERROR);
}

it('binds browser pending MFA challenges to session version, password fingerprint, and short expiry without exposing the raw hash', function (): void {
    ['user' => $user] = mfaTestUser();

    $response = $this->post('/login', [
        'email' => $user->email,
        'password' => 'OldPass123!',
        'remember' => true,
    ]);

    $response->assertRedirect(route('two-factor.login'));
    $this->assertGuest();

    expect(session(PendingMfaChallengeService::SESSION_USER_ID))->toBe($user->id)
        ->and(session(PendingMfaChallengeService::SESSION_REMEMBER))->toBeTrue()
        ->and(session(PendingMfaChallengeService::SESSION_VERSION))->toBe(1)
        ->and(session(PendingMfaChallengeService::SESSION_PASSWORD_FINGERPRINT))->toBeString()->toHaveLength(64)
        ->and(session(PendingMfaChallengeService::SESSION_PASSWORD_FINGERPRINT))->not->toBe($user->password)
        ->and(session(PendingMfaChallengeService::SESSION_EXPIRES_AT))->toBeInt()
        ->and(session('user_session_version'))->toBeNull();
});

it('rejects and clears a pending browser MFA challenge after password reset for TOTP, recovery code, email code, resend, GET page, and passkey', function (string $factor): void {
    Notification::fake();
    ['user' => $user, 'secret' => $secret, 'recovery_codes' => $codes, 'app_auth' => $appAuth] = mfaTestUser();

    $user->passkeys()->create([
        'name' => 'Laptop',
        'credential_id' => 'Y3JlZGVudGlhbC1kY2M5OA',
        'credential' => [],
    ]);

    $this->post('/login', ['email' => $user->email, 'password' => 'OldPass123!'])
        ->assertRedirect(route('two-factor.login'));

    $emailCode = null;
    if ($factor === 'email') {
        $this->withCredentials()
            ->withCookie(config('session.cookie'), session()->getId())
            ->postJson(route('two-factor.send-email'))
            ->assertOk();
        $emailCode = Notification::sent($user, FilamentEmailAuthenticationCode::class)->first()->code;
    }

    if ($factor === 'passkey_verify') {
        session()->put(PendingMfaChallengeService::SESSION_PASSKEY_OPTIONS, json_encode([
            'challenge' => 'dGVzdC1jaGFsbGVuZ2U',
            'rpId' => 'localhost',
        ], JSON_THROW_ON_ERROR));
    }

    $pendingChallengeSession = session()->all();
    $initialRecoveryCount = count($user->fresh()->app_authentication_recovery_codes);

    // Perform web password reset between first and second factors.
    $resetToken = PasswordBroker::broker('users')->createToken($user);
    $this->post('/reset-password', [
        'token' => $resetToken,
        'email' => $user->email,
        'password' => 'NewResetPass123!',
        'password_confirmation' => 'NewResetPass123!',
    ])->assertRedirect('/login');

    expect($user->fresh()->session_version)->toBe(2);

    $this->withSession($pendingChallengeSession);

    match ($factor) {
        'get' => $this->get(route('two-factor.login'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('code'),
        'totp' => $this->post('/two-factor-challenge', ['code' => $appAuth->getCurrentCode($user, $secret)])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('code'),
        'recovery' => $this->post('/two-factor-challenge', ['recovery_code' => $codes[0]])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('code'),
        'email' => $this->post('/two-factor-challenge', ['code' => $emailCode])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('code'),
        'send_email' => $this->postJson(route('two-factor.send-email'))
            ->assertForbidden(),
        'passkey_options' => $this->postJson(route('two-factor.passkey-options'))
            ->assertForbidden(),
        'passkey_verify' => $this->postJson(route('two-factor.passkey-verify'), [
            'passkey' => dummyPasskeyCredentialPayload(),
        ])->assertForbidden(),
    };

    $this->assertGuest();
    assertBrowserChallengeCleared();

    if ($factor === 'recovery') {
        expect($user->fresh()->app_authentication_recovery_codes)->toHaveCount($initialRecoveryCount);
    }
})->with(['get', 'totp', 'recovery', 'email', 'send_email', 'passkey_options', 'passkey_verify']);

it('rejects and clears a pending browser MFA challenge after password change, suspension, reactivation, revoke-all, admin password update, or direct DB password change', function (string $action): void {
    ['user' => $user, 'secret' => $secret, 'app_auth' => $appAuth] = mfaTestUser([
        'role' => UserRole::Instructor,
        'faculty_id_number' => 'FAC-DCC98',
    ]);

    $pendingPayload = app(PendingMfaChallengeService::class)->browserPayloadForUser($user);

    match ($action) {
        'self_password_change' => $this->actingAs($user)
            ->withSession(['user_session_version' => 1])
            ->put(portalUrlForAdministrators('/faculty/profile/password'), [
                'current_password' => 'OldPass123!',
                'password' => 'ChangedPass123!',
                'password_confirmation' => 'ChangedPass123!',
            ])->assertSessionHasNoErrors(),
        'admin_suspend' => $this->actingAs(mfaTestAdmin())
            ->put(portalUrlForAdministrators('/administrators/users/'.$user->id.'/access'), [
                'suspended' => true,
                'reason' => 'Incident response',
            ])->assertRedirect(),
        'admin_suspend_and_reactivate' => (function () use ($user): void {
            $admin = mfaTestAdmin();
            $this->actingAs($admin)
                ->put(portalUrlForAdministrators('/administrators/users/'.$user->id.'/access'), [
                    'suspended' => true,
                    'reason' => 'Temporary lock',
                ])->assertRedirect();
            $this->actingAs($admin)
                ->put(portalUrlForAdministrators('/administrators/users/'.$user->id.'/access'), [
                    'suspended' => false,
                    'reason' => 'Cleared after review',
                ])->assertRedirect();
        })(),
        'revoke_all_service' => app(AdministratorUserAccessService::class)->revokeAll($user),
        'admin_api_toggle_suspend_and_reactivate' => (function () use ($user): void {
            $admin = mfaTestAdmin();
            Sanctum::actingAs($admin, ['mobile:read', 'mobile:write']);
            $this->postJson("/api/v1/admin/users/{$user->id}/toggle-suspend")->assertOk();
            $this->postJson("/api/v1/admin/users/{$user->id}/toggle-suspend")->assertOk();
        })(),
        'admin_api_revoke_sessions' => (function () use ($user): void {
            $admin = mfaTestAdmin();
            Sanctum::actingAs($admin, ['mobile:read', 'mobile:write']);
            $this->postJson("/api/v1/admin/users/{$user->id}/revoke-sessions")->assertOk();
        })(),
        'admin_web_password_update' => $this->actingAs(mfaTestAdmin())
            ->put(portalUrlForAdministrators('/administrators/users/'.$user->id), [
                'name' => $user->name,
                'email' => $user->email,
                'role' => UserRole::Instructor->value,
                'password' => 'AdminSetPass123!',
                'password_confirmation' => 'AdminSetPass123!',
            ])->assertRedirect(),
        'admin_api_delete_and_restore' => (function () use ($user): void {
            $admin = mfaTestAdmin();
            Sanctum::actingAs($admin, ['mobile:read', 'mobile:write']);
            $this->deleteJson("/api/v1/admin/users/{$user->id}")->assertOk();
            $this->postJson("/api/v1/admin/users/{$user->id}/restore")->assertOk();
        })(),
        'direct_db_password_change' => DB::table('users')
            ->where('id', $user->id)
            ->update(['password' => Hash::make('DirectUpdate123!')]),
    };

    $this->app['auth']->forgetGuards();
    auth()->shouldUse('web');
    $this->withSession($pendingPayload);

    $this->post('/two-factor-challenge', [
        'code' => $appAuth->getCurrentCode($user->fresh(), $secret),
    ])->assertRedirect(route('login'))
        ->assertSessionHasErrors('code');

    $this->assertGuest();
    assertBrowserChallengeCleared();
})->with([
    'self_password_change',
    'admin_suspend',
    'admin_suspend_and_reactivate',
    'revoke_all_service',
    'admin_api_toggle_suspend_and_reactivate',
    'admin_api_revoke_sessions',
    'admin_web_password_update',
    'admin_api_delete_and_restore',
    'direct_db_password_change',
]);

it('rejects and clears expired or malformed legacy browser MFA challenges', function (string $case): void {
    ['user' => $user, 'secret' => $secret, 'app_auth' => $appAuth] = mfaTestUser();
    $valid = app(PendingMfaChallengeService::class)->browserPayloadForUser($user);

    $session = match ($case) {
        'expired' => $valid,
        'missing_version' => array_diff_key($valid, [PendingMfaChallengeService::SESSION_VERSION => true]),
        'missing_fingerprint' => array_diff_key($valid, [PendingMfaChallengeService::SESSION_PASSWORD_FINGERPRINT => true]),
        'missing_expiry' => array_diff_key($valid, [PendingMfaChallengeService::SESSION_EXPIRES_AT => true]),
        'wrong_version_type' => [...$valid, PendingMfaChallengeService::SESSION_VERSION => '1'],
        'wrong_user_id_type' => [...$valid, PendingMfaChallengeService::SESSION_USER_ID => (string) $user->id],
    };

    if ($case === 'expired') {
        $this->travel(PendingMfaChallengeService::CHALLENGE_TTL_MINUTES)->minutes();
    }

    $this->withSession($session)
        ->post('/two-factor-challenge', ['code' => $appAuth->getCurrentCode($user, $secret)])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('code');

    $this->assertGuest();
    assertBrowserChallengeCleared();
})->with([
    'expired',
    'missing_version',
    'missing_fingerprint',
    'missing_expiry',
    'wrong_version_type',
    'wrong_user_id_type',
]);

it('re-validates browser MFA challenge under row lock after passkey verification to prevent races with revocation', function (): void {
    ['user' => $user] = mfaTestUser();
    $passkey = $user->passkeys()->create([
        'name' => 'Security Key',
        'credential_id' => 'Y3JlZGVudGlhbC1yYWNl',
        'credential' => [],
    ]);

    $mockVerify = Mockery::mock(VerifyPasskey::class);
    $mockVerify->shouldReceive('__invoke')
        ->once()
        ->andReturnUsing(function () use ($user, $passkey) {
            // Simulate a concurrent revocation committing while WebAuthn verification runs.
            app(AdministratorUserAccessService::class)->revokeAll($user);

            return $passkey;
        });
    app()->instance(VerifyPasskey::class, $mockVerify);

    $this->withSession([
        ...app(PendingMfaChallengeService::class)->browserPayloadForUser($user),
        PendingMfaChallengeService::SESSION_PASSKEY_OPTIONS => json_encode([
            'challenge' => 'dGVzdC1jaGFsbGVuZ2U',
            'rpId' => 'localhost',
        ], JSON_THROW_ON_ERROR),
    ])->postJson(route('two-factor.passkey-verify'), [
        'passkey' => dummyPasskeyCredentialPayload(),
    ])->assertForbidden();

    $this->assertGuest();
    assertBrowserChallengeCleared();
});

it('preserves legitimate browser MFA completion for TOTP, recovery code, and email OTP and keeps user_session_version in sync', function (string $method): void {
    Notification::fake();
    ['user' => $user, 'secret' => $secret, 'recovery_codes' => $codes, 'app_auth' => $appAuth] = mfaTestUser();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'OldPass123!',
    ])->assertRedirect(route('two-factor.login'));

    $this->get(route('two-factor.login'))->assertOk();

    if ($method === 'email') {
        $this->withCredentials()
            ->withCookie(config('session.cookie'), session()->getId())
            ->postJson(route('two-factor.send-email'))
            ->assertOk();
        $code = Notification::sent($user, FilamentEmailAuthenticationCode::class)->first()->code;
        $payload = ['code' => $code];
        $this->withCookie(config('session.cookie'), session()->getId());
    } elseif ($method === 'recovery') {
        $payload = ['recovery_code' => $codes[0]];
    } else {
        $payload = ['code' => $appAuth->getCurrentCode($user, $secret)];
    }

    $this->post('/two-factor-challenge', $payload)->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
    assertBrowserChallengeCleared();
    expect(session('user_session_version'))->toBe($user->fresh()->session_version);

    $this->get('/dashboard')->assertRedirect('/student/dashboard');
})->with(['totp', 'recovery', 'email']);

it('rejects and clears pending mobile MFA challenges after reset, password change, suspension, reactivation, revoke-all, logout-all, or direct DB password change', function (string $action): void {
    Notification::fake();
    ['user' => $user, 'secret' => $secret, 'recovery_codes' => $codes, 'app_auth' => $appAuth] = mfaTestUser();

    $loginResponse = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'OldPass123!',
        'device_name' => 'Pixel 9',
    ])->assertStatus(202);

    $challengeId = (string) $loginResponse->json('data.challenge_id');
    expect($challengeId)->not->toBeEmpty();

    $cached = Cache::get(PendingMfaChallengeService::MOBILE_CHALLENGE_PREFIX.$challengeId);
    expect($cached)->toBeArray()
        ->and($cached['session_version'])->toBe(1)
        ->and($cached['password_fingerprint'])->toBeString()->toHaveLength(64)
        ->and($cached['password_fingerprint'])->not->toBe($user->password)
        ->and($cached['expires_at'])->toBeInt();

    $issuedForVerify = app(PendingMfaChallengeService::class)->issueMobileChallenge($user, 'Pixel 9');
    $existingToken = null;
    match ($action) {
        'web_password_reset' => (function () use ($user): void {
            $token = PasswordBroker::broker('users')->createToken($user);
            $this->post('/reset-password', [
                'token' => $token,
                'email' => $user->email,
                'password' => 'ResetMobilePass123!',
                'password_confirmation' => 'ResetMobilePass123!',
            ])->assertRedirect('/login');
        })(),
        'mobile_password_reset' => (function () use ($user): void {
            $token = PasswordBroker::broker('users')->createToken($user);
            $this->postJson('/api/v1/auth/reset-password', [
                'token' => $token,
                'email' => $user->email,
                'password' => 'ResetMobilePass123!',
                'password_confirmation' => 'ResetMobilePass123!',
            ])->assertOk();
        })(),
        'mobile_password_change' => (function () use ($user, &$existingToken): void {
            $existingToken = $user->createToken('Existing Phone', ['mobile:read', 'mobile:write']);
            $this->withToken($existingToken->plainTextToken)
                ->putJson('/api/v1/auth/password', [
                    'current_password' => 'OldPass123!',
                    'password' => 'UpdatedMobilePass123!',
                    'password_confirmation' => 'UpdatedMobilePass123!',
                ])->assertOk();
        })(),
        'admin_suspend' => $this->actingAs(mfaTestAdmin())
            ->put(portalUrlForAdministrators('/administrators/users/'.$user->id.'/access'), [
                'suspended' => true,
                'reason' => 'Incident response',
            ])->assertRedirect(),
        'admin_suspend_and_reactivate' => (function () use ($user): void {
            $admin = mfaTestAdmin();
            $this->actingAs($admin)
                ->put(portalUrlForAdministrators('/administrators/users/'.$user->id.'/access'), [
                    'suspended' => true,
                    'reason' => 'Temporary suspension',
                ])->assertRedirect();
            $this->actingAs($admin)
                ->put(portalUrlForAdministrators('/administrators/users/'.$user->id.'/access'), [
                    'suspended' => false,
                    'reason' => 'Reactivated',
                ])->assertRedirect();
        })(),
        'revoke_all_service' => app(AdministratorUserAccessService::class)->revokeAll($user),
        'mobile_logout_all' => (function () use ($user): void {
            $token = $user->createToken('Existing Phone', ['mobile:read', 'mobile:write']);
            $this->withToken($token->plainTextToken)
                ->postJson('/api/v1/auth/logout-all')
                ->assertOk();
        })(),
        'direct_db_password_change' => DB::table('users')
            ->where('id', $user->id)
            ->update(['password' => Hash::make('DirectUpdate123!')]),
    };

    $expectedTokensBefore = $action === 'mobile_password_change' ? 1 : 0;
    expect($user->tokens()->count())->toBe($expectedTokensBefore);

    // Attempt email resend first on one path, then verify challenge — both must reject and clear.
    $this->postJson('/api/v1/auth/challenge/email', [
        'challenge_id' => $challengeId,
    ])->assertUnauthorized()
        ->assertJsonPath('code', 'CHALLENGE_INVALIDATED');

    Notification::assertNotSentTo($user, FilamentEmailAuthenticationCode::class);
    expect(Cache::has(PendingMfaChallengeService::MOBILE_CHALLENGE_PREFIX.$challengeId))->toBeFalse();

    // Subsequent verification with a valid TOTP or recovery code sees the challenge is gone.
    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeId,
        'code' => $appAuth->getCurrentCode($user->fresh(), $secret),
    ])->assertNotFound();

    // Verify the second pre-revocation challenge directly returns 401 and leaves recovery codes intact.
    $initialRecoveryCount = count($user->fresh()->app_authentication_recovery_codes);

    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $issuedForVerify['challenge_id'],
        'recovery_code' => $codes[0],
    ])->assertUnauthorized()
        ->assertJsonPath('code', 'CHALLENGE_INVALIDATED');

    expect(Cache::has(PendingMfaChallengeService::MOBILE_CHALLENGE_PREFIX.$issuedForVerify['challenge_id']))->toBeFalse()
        ->and($user->tokens()->count())->toBe($expectedTokensBefore)
        ->and($user->fresh()->app_authentication_recovery_codes)->toHaveCount($initialRecoveryCount);
})->with([
    'web_password_reset',
    'mobile_password_reset',
    'mobile_password_change',
    'admin_suspend',
    'admin_suspend_and_reactivate',
    'revoke_all_service',
    'mobile_logout_all',
    'direct_db_password_change',
]);

it('rejects expired or unbound legacy mobile MFA challenges without issuing tokens', function (string $case): void {
    ['user' => $user, 'secret' => $secret, 'app_auth' => $appAuth] = mfaTestUser();
    $challengeId = str_repeat('c', 64);
    $cacheKey = PendingMfaChallengeService::MOBILE_CHALLENGE_PREFIX.$challengeId;

    if ($case === 'expired') {
        Cache::put($cacheKey, app(PendingMfaChallengeService::class)->mobilePayloadForUser($user, 'Pixel 9', now()->subSecond()), now()->addMinutes(5));
    } elseif ($case === 'unbound_legacy') {
        Cache::put($cacheKey, [
            'user_id' => $user->id,
            'device_name' => 'Pixel 9',
        ], now()->addMinutes(5));
    }

    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeId,
        'code' => $appAuth->getCurrentCode($user, $secret),
    ])->assertUnauthorized()
        ->assertJsonPath('code', 'CHALLENGE_INVALIDATED');

    expect(Cache::has($cacheKey))->toBeFalse()
        ->and($user->tokens()->count())->toBe(0);
})->with(['expired', 'unbound_legacy']);

it('completes legitimate mobile MFA challenges, preserves retry on wrong code, and prevents replay', function (): void {
    ['user' => $user, 'secret' => $secret, 'app_auth' => $appAuth] = mfaTestUser();

    $loginResponse = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'OldPass123!',
        'device_name' => 'Pixel 9',
    ])->assertStatus(202);

    $challengeId = (string) $loginResponse->json('data.challenge_id');
    $validCode = $appAuth->getCurrentCode($user, $secret);
    $wrongCode = $validCode === '000000' ? '000001' : '000000';

    // Transient wrong code preserves the challenge for retry within TTL.
    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeId,
        'code' => $wrongCode,
    ])->assertStatus(422)
        ->assertJsonPath('code', 'CHALLENGE_FAILED');

    // Valid code completes authentication and clears the challenge.
    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeId,
        'code' => $validCode,
    ])->assertOk()
        ->assertJsonStructure(['data' => ['token', 'token_type', 'expires_at', 'user']]);

    expect($user->tokens()->count())->toBe(1)
        ->and(Cache::has(PendingMfaChallengeService::MOBILE_CHALLENGE_PREFIX.$challengeId))->toBeFalse();

    // Replay is rejected and does not issue a second token.
    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeId,
        'code' => $validCode,
    ])->assertNotFound();

    expect($user->tokens()->count())->toBe(1);
});

it('returns 409 without issuing a token or deleting the challenge when the mobile challenge lock is already held', function (): void {
    ['user' => $user, 'secret' => $secret, 'app_auth' => $appAuth] = mfaTestUser();
    $service = app(PendingMfaChallengeService::class);
    $issued = $service->issueMobileChallenge($user, 'Pixel 9');
    $lock = Cache::lock($service->mobileLockKey($issued['challenge_id']), 10);

    expect($lock->get())->toBeTrue();

    try {
        $this->postJson('/api/v1/auth/challenge/verify', [
            'challenge_id' => $issued['challenge_id'],
            'code' => $appAuth->getCurrentCode($user, $secret),
        ])->assertStatus(409)
            ->assertJsonPath('code', 'CHALLENGE_BUSY');

        expect(Cache::has(PendingMfaChallengeService::MOBILE_CHALLENGE_PREFIX.$issued['challenge_id']))->toBeTrue()
            ->and($user->tokens()->count())->toBe(0);
    } finally {
        $lock->release();
    }
});
