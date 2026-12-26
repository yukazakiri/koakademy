<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Filament\Auth\MultiFactor\SecurityAwareAppAuthentication;
use App\Models\Passkey;
use App\Models\School;
use App\Models\User;
use App\Notifications\FilamentEmailAuthenticationCode;
use App\Services\Auth\MobileTokenAuthService;
use App\Support\ConfiguresPasskeysForRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PragmaRX\Google2FA\Google2FA;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

const DCC99_TEST_ANDROID_SHA256 = '11:22:33:44:55:66:77:88:99:AA:BB:CC:DD:EE:FF:00:11:22:33:44:55:66:77:88:99:AA:BB:CC:DD:EE:FF:00';

function dcc99SampleAssertionPayload(string $rawCredentialId = 'passkey-cred-id-1', string $challenge = 'challenge-bytes'): array
{
    $credId = Base64UrlSafe::encodeUnpadded($rawCredentialId);
    $clientData = Base64UrlSafe::encodeUnpadded(json_encode([
        'type' => 'webauthn.get',
        'challenge' => Base64UrlSafe::encodeUnpadded($challenge),
        'origin' => 'http://localhost',
    ], JSON_THROW_ON_ERROR));

    return [
        'id' => $credId,
        'rawId' => $credId,
        'type' => 'public-key',
        'response' => [
            'clientDataJSON' => $clientData,
            'authenticatorData' => Base64UrlSafe::encodeUnpadded(str_repeat("\x01", 37)),
            'signature' => Base64UrlSafe::encodeUnpadded('signature-bytes'),
        ],
    ];
}

function dcc99CreatePasskey(User $user, string $name, string $rawCredentialId): Passkey
{
    $credentialId = Base64UrlSafe::encodeUnpadded($rawCredentialId);

    return $user->passkeys()->create([
        'name' => $name,
        'credential_id' => $credentialId,
        'credential' => ['publicKeyCredentialId' => $credentialId],
    ]);
}

function dcc99BindPasskeyVerifier(Passkey $passkey, ?string $expectedAndroidOrigin = null, ?User $expectedUser = null): void
{
    app()->bind(VerifyPasskey::class, static fn (): VerifyPasskey => new class($passkey, $expectedAndroidOrigin, $expectedUser) extends VerifyPasskey
    {
        public function __construct(
            private readonly Passkey $resolvedPasskey,
            private readonly ?string $expectedAndroidOrigin,
            private readonly ?User $expectedUser,
        ) {}

        public function __invoke(
            PublicKeyCredential $credential,
            PublicKeyCredentialRequestOptions $options,
            ?PasskeyUser $user = null,
        ): Passkey {
            if ($this->expectedAndroidOrigin !== null) {
                expect(config('passkeys.allowed_origins'))->toContain($this->expectedAndroidOrigin);
            }

            if ($this->expectedUser !== null) {
                expect($user?->getKey())->toBe($this->expectedUser->getKey());
            }

            return $this->resolvedPasskey;
        }
    });
}

beforeEach(function (): void {
    Cache::flush();
    $this->school = School::factory()->create();
    config([
        'mobile.passkeys_enabled' => null,
        'mobile.android.official_sha256' => DCC99_TEST_ANDROID_SHA256,
        'mobile.android.white_label_sha256' => '',
        'security.two_factor_max_attempts' => 5,
    ]);
});

it('allows a passkey-only MFA user to complete mobile sign-in with user-scoped WebAuthn options and consumes the challenge', function (): void {
    Notification::fake();

    $user = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'password' => Hash::make('SecretPass123!'),
        'has_email_authentication' => false,
        'app_authentication_secret' => null,
        'security_two_factor_enabled' => true,
    ]);
    $otherUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
    ]);

    $passkey = dcc99CreatePasskey($user, 'Pixel 9 Passkey', 'user-only-cred-1');
    $otherPasskey = dcc99CreatePasskey($otherUser, 'Other User Passkey', 'other-user-cred-9');

    $loginResponse = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'SecretPass123!',
        'device_name' => 'Pixel 9 Pro',
    ])
        ->assertStatus(202)
        ->assertJsonPath('data.methods', ['passkey'])
        ->assertJsonPath('data.email_code_sent', false);

    Notification::assertNothingSent();

    $challengeId = (string) $loginResponse->json('data.challenge_id');
    expect($challengeId)->toHaveLength(64);

    $this->postJson('/api/v1/auth/challenge/email', ['challenge_id' => $challengeId])
        ->assertNotFound();

    $optionsResponse = $this->postJson('/api/v1/auth/challenge/passkey/options', [
        'challenge_id' => $challengeId,
    ])
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.challenge_id', $challengeId)
        ->assertJsonStructure([
            'data' => [
                'challenge_id',
                'options' => ['challenge', 'rpId', 'userVerification', 'allowCredentials'],
            ],
        ]);

    $allowIds = collect($optionsResponse->json('data.options.allowCredentials'))->pluck('id')->all();
    expect($allowIds)->toBe([$passkey->credential_id])
        ->not->toContain($otherPasskey->credential_id);

    $expectedOrigin = ConfiguresPasskeysForRequest::mobileAndroidPasskeyOrigins()[0];
    dcc99BindPasskeyVerifier($passkey, $expectedOrigin, $user);

    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeId,
        'method' => 'passkey',
        'credential' => dcc99SampleAssertionPayload('user-only-cred-1'),
    ])
        ->assertOk()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.user.email', $user->email)
        ->assertJsonStructure(['data' => ['token', 'token_type', 'expires_at', 'user']]);

    expect(Cache::has(MobileTokenAuthService::CHALLENGE_PREFIX.$challengeId))->toBeFalse()
        ->and(Cache::has(MobileTokenAuthService::CHALLENGE_PREFIX.$challengeId.MobileTokenAuthService::CHALLENGE_PASSKEY_OPTIONS_SUFFIX))->toBeFalse()
        ->and($user->tokens()->count())->toBe(1);

    // Replaying the consumed challenge fails closed.
    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeId,
        'method' => 'passkey',
        'credential' => dcc99SampleAssertionPayload('user-only-cred-1'),
    ])->assertNotFound();
});

it('rejects invalid, missing, expired, or cross-user passkey challenge options requests', function (): void {
    $userWithoutPasskey = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'has_email_authentication' => true,
        'security_two_factor_enabled' => true,
    ]);
    $suspendedUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'suspended_at' => now(),
    ]);
    dcc99CreatePasskey($suspendedUser, 'Suspended Passkey', 'suspended-cred-1');

    $this->postJson('/api/v1/auth/challenge/passkey/options', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['challenge_id']);

    $this->postJson('/api/v1/auth/challenge/passkey/options', ['challenge_id' => 'short'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['challenge_id']);

    $this->postJson('/api/v1/auth/challenge/passkey/options', ['challenge_id' => str_repeat('z', 64)])
        ->assertNotFound();

    $pendingMfa = app(App\Services\Auth\PendingMfaChallengeService::class);
    $emailChallengeId = str_repeat('e', 64);
    Cache::put(
        MobileTokenAuthService::CHALLENGE_PREFIX.$emailChallengeId,
        $pendingMfa->mobilePayloadForUser($userWithoutPasskey, 'Phone'),
        now()->addMinutes(5),
    );

    $this->postJson('/api/v1/auth/challenge/passkey/options', ['challenge_id' => $emailChallengeId])
        ->assertNotFound();

    $suspendedChallengeId = str_repeat('s', 64);
    Cache::put(
        MobileTokenAuthService::CHALLENGE_PREFIX.$suspendedChallengeId,
        $pendingMfa->mobilePayloadForUser($suspendedUser, 'Phone'),
        now()->addMinutes(5),
    );

    $this->postJson('/api/v1/auth/challenge/passkey/options', ['challenge_id' => $suspendedChallengeId])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'CHALLENGE_INVALIDATED');

    expect(Cache::has(MobileTokenAuthService::CHALLENGE_PREFIX.$suspendedChallengeId))->toBeFalse();
});

it('rejects cross-user assertions, mismatched bound options, invalid WebAuthn assertions, and assertion replay', function (): void {
    config(['api.otp_rate_limit' => 20]);

    $user = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'password' => Hash::make('SecretPass123!'),
        'security_two_factor_enabled' => true,
    ]);
    $otherUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
    ]);

    dcc99CreatePasskey($user, 'Owner Passkey', 'owner-cred-1');
    $otherPasskey = dcc99CreatePasskey($otherUser, 'Other Passkey', 'other-cred-2');

    $challengeId = (string) $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'SecretPass123!',
        'device_name' => 'Phone',
    ])->assertStatus(202)->json('data.challenge_id');

    // 1. Options bound to another user ID are rejected and purged.
    Cache::put(
        MobileTokenAuthService::CHALLENGE_PREFIX.$challengeId.MobileTokenAuthService::CHALLENGE_PASSKEY_OPTIONS_SUFFIX,
        ['user_id' => $otherUser->id, 'options' => json_encode(['challenge' => 'YWJj', 'rpId' => 'localhost'])],
        now()->addMinutes(5),
    );

    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeId,
        'method' => 'passkey',
        'credential' => dcc99SampleAssertionPayload('owner-cred-1'),
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'PASSKEY_CHALLENGE_EXPIRED');

    expect($user->tokens()->count())->toBe(0)
        ->and(Cache::has(MobileTokenAuthService::CHALLENGE_PREFIX.$challengeId.MobileTokenAuthService::CHALLENGE_PASSKEY_OPTIONS_SUFFIX))->toBeFalse();

    // 2. Real VerifyPasskey rejects another user's credential ID and consumes the options.
    $this->postJson('/api/v1/auth/challenge/passkey/options', ['challenge_id' => $challengeId])
        ->assertOk();

    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeId,
        'method' => 'passkey',
        'credential' => dcc99SampleAssertionPayload('other-cred-2'),
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CHALLENGE_FAILED');

    expect($user->tokens()->count())->toBe(0);

    // 3. Replaying verification without requesting fresh options fails.
    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeId,
        'method' => 'passkey',
        'credential' => dcc99SampleAssertionPayload('owner-cred-1'),
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'PASSKEY_CHALLENGE_EXPIRED');

    // 4. Defense in depth: even if VerifyPasskey returned another user's passkey, controller rejects it.
    $this->postJson('/api/v1/auth/challenge/passkey/options', ['challenge_id' => $challengeId])
        ->assertOk();

    dcc99BindPasskeyVerifier($otherPasskey);

    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeId,
        'method' => 'passkey',
        'credential' => dcc99SampleAssertionPayload('other-cred-2'),
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CHALLENGE_FAILED');

    expect($user->tokens()->count())->toBe(0)
        ->and($otherUser->tokens()->count())->toBe(0);
});

it('masks passkey verification exceptions, accepts JSON passkey strings, and locks out repeated failures', function (): void {
    config(['security.two_factor_max_attempts' => 2, 'api.otp_rate_limit' => 20]);

    $user = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'password' => Hash::make('SecretPass123!'),
        'security_two_factor_enabled' => true,
    ]);
    $passkey = dcc99CreatePasskey($user, 'Main Passkey', 'main-cred-1');

    $challengeId = (string) $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'SecretPass123!',
        'device_name' => 'Phone',
    ])->assertStatus(202)->json('data.challenge_id');

    $this->postJson('/api/v1/auth/challenge/passkey/options', ['challenge_id' => $challengeId])->assertOk();

    $mockVerify = Mockery::mock(VerifyPasskey::class);
    $mockVerify->shouldReceive('__invoke')
        ->twice()
        ->andThrow(new RuntimeException('SENSITIVE_WEBAUTHN_INTERNAL_ERROR'));
    app()->instance(VerifyPasskey::class, $mockVerify);

    $first = $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeId,
        'passkey' => json_encode(dcc99SampleAssertionPayload('main-cred-1'), JSON_THROW_ON_ERROR),
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CHALLENGE_FAILED');

    expect($first->getContent())->not->toContain('SENSITIVE_WEBAUTHN_INTERNAL_ERROR');

    $this->postJson('/api/v1/auth/challenge/passkey/options', ['challenge_id' => $challengeId])->assertOk();

    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeId,
        'passkey' => json_encode(dcc99SampleAssertionPayload('main-cred-1'), JSON_THROW_ON_ERROR),
    ])
        ->assertStatus(429)
        ->assertJsonPath('code', 'CHALLENGE_LOCKED');

    expect(Cache::has(MobileTokenAuthService::CHALLENGE_PREFIX.$challengeId))->toBeFalse()
        ->and(Cache::has(MobileTokenAuthService::CHALLENGE_PREFIX.$challengeId.MobileTokenAuthService::CHALLENGE_PASSKEY_OPTIONS_SUFFIX))->toBeFalse()
        ->and($user->tokens()->count())->toBe(0);

    // Locked-out account cannot mint fresh passkey challenge options either.
    $lockedChallengeId = str_repeat('l', 64);
    Cache::put(
        MobileTokenAuthService::CHALLENGE_PREFIX.$lockedChallengeId,
        app(App\Services\Auth\PendingMfaChallengeService::class)->mobilePayloadForUser($user, 'Phone'),
        now()->addMinutes(5),
    );

    $this->postJson('/api/v1/auth/challenge/passkey/options', ['challenge_id' => $lockedChallengeId])
        ->assertStatus(429)
        ->assertJsonPath('code', 'CHALLENGE_LOCKED');

    expect(Cache::has(MobileTokenAuthService::CHALLENGE_PREFIX.$lockedChallengeId))->toBeFalse();

    // Verify a fresh login after clearing cache/attempts can still succeed via JSON passkey string.
    Cache::flush();
    $freshChallengeId = (string) $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'SecretPass123!',
        'device_name' => 'Phone',
    ])->assertStatus(202)->json('data.challenge_id');

    $this->postJson('/api/v1/auth/challenge/passkey/options', ['challenge_id' => $freshChallengeId])->assertOk();
    dcc99BindPasskeyVerifier($passkey, expectedUser: $user);

    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $freshChallengeId,
        'passkey' => json_encode(dcc99SampleAssertionPayload('main-cred-1'), JSON_THROW_ON_ERROR),
    ])->assertOk()->assertJsonStructure(['data' => ['token']]);
});

it('only advertises recovery_code when usable recovery codes exist and supports authenticator-only sign-in', function (): void {
    $appAuth = app(SecurityAwareAppAuthentication::class);
    $secret = (new Google2FA)->generateSecretKey();

    $userNoRecovery = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'password' => Hash::make('SecretPass123!'),
        'app_authentication_secret' => $secret,
        'app_authentication_recovery_codes' => [],
        'security_two_factor_enabled' => true,
    ]);

    $loginNoRecovery = $this->postJson('/api/v1/auth/login', [
        'email' => $userNoRecovery->email,
        'password' => 'SecretPass123!',
        'device_name' => 'Phone',
    ])
        ->assertStatus(202)
        ->assertJsonPath('data.methods', ['authenticator']);

    $challengeNoRecovery = (string) $loginNoRecovery->json('data.challenge_id');

    // Submitting a recovery code without stored recovery codes fails cleanly instead of throwing 500.
    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeNoRecovery,
        'method' => 'recovery_code',
        'recovery_code' => 'FAKE-CODE',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CHALLENGE_FAILED');

    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeNoRecovery,
        'method' => 'authenticator',
        'code' => (new Google2FA)->getCurrentOtp($secret),
    ])
        ->assertOk()
        ->assertJsonStructure(['data' => ['token']]);

    // When recovery codes exist, both authenticator and recovery_code are advertised and usable.
    $codes = $appAuth->generateRecoveryCodes();
    $appAuth->saveRecoveryCodes($userNoRecovery, $codes);

    $loginWithRecovery = $this->postJson('/api/v1/auth/login', [
        'email' => $userNoRecovery->email,
        'password' => 'SecretPass123!',
        'device_name' => 'Phone',
    ])
        ->assertStatus(202)
        ->assertJsonPath('data.methods', ['authenticator', 'recovery_code']);

    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => (string) $loginWithRecovery->json('data.challenge_id'),
        'method' => 'recovery_code',
        'recovery_code' => $codes[0],
    ])
        ->assertOk()
        ->assertJsonStructure(['data' => ['token']]);
});

it('supports email-only MFA users and sends the initial code automatically', function (): void {
    Notification::fake();

    $user = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'password' => Hash::make('SecretPass123!'),
        'has_email_authentication' => true,
        'security_two_factor_enabled' => true,
    ]);

    $login = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'SecretPass123!',
        'device_name' => 'Phone',
    ])
        ->assertStatus(202)
        ->assertJsonPath('data.methods', ['email'])
        ->assertJsonPath('data.email_code_sent', true);

    Notification::assertSentTo($user, FilamentEmailAuthenticationCode::class);
    $code = Notification::sent($user, FilamentEmailAuthenticationCode::class)->first()->code;

    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => (string) $login->json('data.challenge_id'),
        'method' => 'email',
        'code' => $code,
    ])
        ->assertOk()
        ->assertJsonStructure(['data' => ['token']]);
});

it('lists all usable methods for multiple-method accounts and respects explicit method selection', function (): void {
    Notification::fake();

    $appAuth = app(SecurityAwareAppAuthentication::class);
    $secret = (new Google2FA)->generateSecretKey();

    $user = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'password' => Hash::make('SecretPass123!'),
        'app_authentication_secret' => $secret,
        'has_email_authentication' => true,
        'security_two_factor_enabled' => true,
    ]);
    $appAuth->saveRecoveryCodes($user, $appAuth->generateRecoveryCodes());
    $passkey = dcc99CreatePasskey($user, 'Multi-method Passkey', 'multi-cred-1');

    $login1 = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'SecretPass123!',
        'device_name' => 'Phone 1',
    ])
        ->assertStatus(202)
        ->assertJsonPath('data.methods', ['authenticator', 'recovery_code', 'email', 'passkey'])
        ->assertJsonPath('data.email_code_sent', false);

    Notification::assertNothingSent();

    $challenge1 = (string) $login1->json('data.challenge_id');

    // Explicit method 'email' must NOT accept a valid TOTP code.
    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challenge1,
        'method' => 'email',
        'code' => (new Google2FA)->getCurrentOtp($secret),
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CHALLENGE_FAILED');

    // Completing challenge 1 with passkey succeeds.
    $this->postJson('/api/v1/auth/challenge/passkey/options', ['challenge_id' => $challenge1])->assertOk();
    dcc99BindPasskeyVerifier($passkey, expectedUser: $user);

    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challenge1,
        'method' => 'passkey',
        'credential' => dcc99SampleAssertionPayload('multi-cred-1'),
    ])
        ->assertOk()
        ->assertJsonStructure(['data' => ['token']]);

    // Completing challenge 2 with TOTP succeeds.
    $login2 = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'SecretPass123!',
        'device_name' => 'Phone 2',
    ])->assertStatus(202);

    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => (string) $login2->json('data.challenge_id'),
        'method' => 'authenticator',
        'code' => (new Google2FA)->getCurrentOtp($secret),
    ])
        ->assertOk()
        ->assertJsonStructure(['data' => ['token']]);
});

it('issues a token directly for disabled-MFA and no-factor accounts', function (bool $hasPasskey, bool $mfaEnabled): void {
    $user = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'password' => Hash::make('SecretPass123!'),
        'app_authentication_secret' => null,
        'has_email_authentication' => false,
        'security_two_factor_enabled' => $mfaEnabled,
    ]);

    if ($hasPasskey) {
        dcc99CreatePasskey($user, 'Paused MFA Passkey', 'paused-cred-1');
    }

    $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'SecretPass123!',
        'device_name' => 'Phone',
    ])
        ->assertOk()
        ->assertJsonStructure(['data' => ['token', 'token_type', 'user']])
        ->assertJsonMissingPath('data.challenge_id');
})->with([
    'disabled MFA with passkey' => [true, false],
    'no configured factors' => [false, true],
]);

it('fails closed without issuing a token or empty challenge when MFA is required but no usable method is available', function (): void {
    $user = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'email' => '',
        'app_authentication_secret' => null,
        'has_email_authentication' => true,
        'security_two_factor_enabled' => true,
    ]);

    expect($user->requiresTwoFactorChallenge())->toBeTrue();

    $exchangeCode = app(MobileTokenAuthService::class)->issueSocialExchangeCode($user, 'google');

    $this->postJson('/api/v1/auth/social/exchange', [
        'code' => $exchangeCode,
        'device_name' => 'Phone',
    ])
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'MFA_NO_USABLE_METHOD')
        ->assertJsonMissingPath('data.token')
        ->assertJsonMissingPath('data.challenge_id');

    expect($user->tokens()->count())->toBe(0);
});
