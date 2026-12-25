<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Http\Middleware\RequireOwnPasskeyEnrollmentConfirmation;
use App\Models\Passkey;
use App\Models\User;
use App\Notifications\PasskeyReauthenticationCodeNotification;
use App\Notifications\SecurityActivityNotification;
use App\Services\Auth\PasskeyReauthenticationService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Passkeys\Actions\StorePasskey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PragmaRX\Google2FA\Google2FA;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

function createPortalUserForPasskeyTests(string $portal, array $overrides = []): User
{
    $attributes = match ($portal) {
        'student' => [
            'role' => UserRole::Student,
        ],
        'faculty' => [
            'role' => UserRole::Instructor,
            'faculty_id_number' => 'F'.random_int(100000, 999999),
        ],
        'administrators' => [
            'role' => UserRole::Admin,
        ],
    };

    return User::factory()->create(array_merge([
        'password' => Hash::make('SecretPass123!'),
        'email_verified_at' => now(),
        'session_version' => 1,
    ], $attributes, $overrides));
}

function portalPasskeyRoutes(string $portal): array
{
    return match ($portal) {
        'student' => [
            'reauth' => route('student.passkeys.reauth'),
            'reauth_code' => route('student.passkeys.reauth.code'),
            'options' => route('student.passkeys.options'),
            'store' => route('student.passkeys.store'),
            'destroy' => fn (int|string $id): string => route('student.passkeys.destroy', ['id' => $id]),
        ],
        'faculty' => [
            'reauth' => route('faculty.passkeys.reauth'),
            'reauth_code' => route('faculty.passkeys.reauth.code'),
            'options' => route('faculty.passkeys.options'),
            'store' => route('faculty.passkeys.store'),
            'destroy' => fn (int|string $id): string => route('faculty.passkeys.destroy', ['id' => $id]),
        ],
        'administrators' => [
            'reauth' => route('administrators.settings.passkeys.reauth'),
            'reauth_code' => route('administrators.settings.passkeys.reauth.code'),
            'options' => route('administrators.settings.passkeys.options'),
            'store' => route('administrators.settings.passkeys.store'),
            'destroy' => fn (int|string $id): string => route('administrators.settings.passkeys.destroy', ['id' => $id]),
        ],
    };
}

function samplePasskeyRegistrationPayload(): array
{
    $rawId = Base64UrlSafe::encodeUnpadded('dcc-120-cred-'.Str::random(8));
    $clientData = Base64UrlSafe::encodeUnpadded(json_encode([
        'type' => 'webauthn.create',
        'challenge' => Base64UrlSafe::encodeUnpadded('challenge-bytes'),
        'origin' => 'http://localhost',
    ], JSON_THROW_ON_ERROR));
    $cbor = "\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData\x58\x25".str_repeat("\x01", 37);

    return [
        'name' => 'Test Security Key',
        'credential' => [
            'id' => $rawId,
            'rawId' => $rawId,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => $clientData,
                'attestationObject' => Base64UrlSafe::encodeUnpadded($cbor),
            ],
        ],
    ];
}

function bindFakeStorePasskey(User $targetUser): void
{
    app()->bind(StorePasskey::class, function () use ($targetUser): StorePasskey {
        return new class($targetUser) extends StorePasskey
        {
            public function __construct(private readonly User $targetUser) {}

            public function __invoke(
                Authenticatable $user,
                string $name,
                PublicKeyCredential $credential,
                PublicKeyCredentialCreationOptions $options,
            ): Passkey {
                return $this->targetUser->passkeys()->create([
                    'name' => $name,
                    'credential_id' => 'stored-'.Str::random(12),
                    'credential' => ['publicKeyCredentialId' => 'stored-cred'],
                ]);
            }
        };
    });
}

it('attaches passkey.reauth middleware to every custom portal passkey registration route', function (string $routeName): void {
    $route = Route::getRoutes()->getByName($routeName);

    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->toContain('passkey.reauth');
})->with([
    'student.passkeys.options',
    'student.passkeys.store',
    'faculty.passkeys.options',
    'faculty.passkeys.store',
    'administrators.settings.passkeys.options',
    'administrators.settings.passkeys.store',
]);

it('rejects passkey options and store without recent authentication on every custom portal', function (string $portal): void {
    $user = createPortalUserForPasskeyTests($portal);
    $routes = portalPasskeyRoutes($portal);

    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->postJson($routes['options'])
        ->assertStatus(423)
        ->assertJsonPath('code', 'reauth_required')
        ->assertJsonPath('has_password', true)
        ->assertJsonPath('reauth_methods', ['password'])
        ->assertJsonMissingPath('options')
        ->assertSessionMissing(PasskeyReauthenticationService::REGISTRATION_OPTIONS_SESSION_KEY);

    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->postJson($routes['store'], samplePasskeyRegistrationPayload())
        ->assertStatus(423)
        ->assertJsonPath('code', 'reauth_required');

    // Non-JSON requests are also denied with 423.
    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->post($routes['store'], samplePasskeyRegistrationPayload())
        ->assertStatus(423);

    // Inertia requests receive a validation error for reauth without creating a passkey.
    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->withHeader('X-Inertia', 'true')
        ->post($routes['store'], samplePasskeyRegistrationPayload())
        ->assertRedirect()
        ->assertSessionHasErrors('reauth');

    expect($user->passkeys()->count())->toBe(0);
})->with(['student', 'faculty', 'administrators']);

it('rejects stale, tampered, cross-user, wrong-method, and stale session_version confirmations', function (string $case): void {
    $user = createPortalUserForPasskeyTests('student');
    $otherUser = createPortalUserForPasskeyTests('student');
    $routes = portalPasskeyRoutes('student');
    $now = now()->unix();

    $session = match ($case) {
        'expired timestamp' => [
            PasskeyReauthenticationService::SESSION_KEY => [
                'user_id' => (string) $user->getAuthIdentifier(),
                'session_version' => 1,
                'confirmed_at' => $now - PasskeyReauthenticationService::MAX_AGE_SECONDS,
                'method' => 'password',
            ],
        ],
        'future timestamp' => [
            PasskeyReauthenticationService::SESSION_KEY => [
                'user_id' => (string) $user->getAuthIdentifier(),
                'session_version' => 1,
                'confirmed_at' => $now + 60,
                'method' => 'password',
            ],
        ],
        'non-integer timestamp' => [
            PasskeyReauthenticationService::SESSION_KEY => [
                'user_id' => (string) $user->getAuthIdentifier(),
                'session_version' => 1,
                'confirmed_at' => (string) $now,
                'method' => 'password',
            ],
        ],
        'different user' => [
            PasskeyReauthenticationService::SESSION_KEY => [
                'user_id' => (string) $otherUser->getAuthIdentifier(),
                'session_version' => 1,
                'confirmed_at' => $now,
                'method' => 'password',
            ],
        ],
        'stale session_version' => [
            PasskeyReauthenticationService::SESSION_KEY => [
                'user_id' => (string) $user->getAuthIdentifier(),
                'session_version' => 0,
                'confirmed_at' => $now,
                'method' => 'password',
            ],
        ],
        'bare password_confirmed_at' => [
            'auth.password_confirmed_at' => $now,
        ],
        'email_otp spoofed for password user' => [
            PasskeyReauthenticationService::SESSION_KEY => [
                'user_id' => (string) $user->getAuthIdentifier(),
                'session_version' => 1,
                'confirmed_at' => $now,
                'method' => 'email_otp',
            ],
        ],
    };

    $this->actingAs($user)
        ->withSession(array_merge(['user_session_version' => 1], $session))
        ->postJson($routes['options'])
        ->assertStatus(423)
        ->assertJsonPath('code', 'reauth_required');

    $this->actingAs($user)
        ->withSession(array_merge(['user_session_version' => 1], $session))
        ->postJson($routes['store'], samplePasskeyRegistrationPayload())
        ->assertStatus(423);

    expect($user->passkeys()->count())->toBe(0);
})->with([
    'expired timestamp',
    'future timestamp',
    'non-integer timestamp',
    'different user',
    'stale session_version',
    'bare password_confirmed_at',
    'email_otp spoofed for password user',
]);

it('allows password-enabled users to register a passkey after fresh password confirmation and consumes confirmation', function (string $portal): void {
    Notification::fake();

    $user = createPortalUserForPasskeyTests($portal);
    $routes = portalPasskeyRoutes($portal);
    bindFakeStorePasskey($user);

    // Wrong password is denied and does not unlock options.
    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->postJson($routes['reauth'], ['password' => 'WrongPassword!'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password')
        ->assertSessionMissing(PasskeyReauthenticationService::SESSION_KEY);

    // Password-enabled users cannot downgrade to email OTP.
    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->postJson($routes['reauth_code'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'password_required');

    // Correct password unlocks registration options and store.
    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->postJson($routes['reauth'], ['password' => 'SecretPass123!'])
        ->assertOk()
        ->assertJsonPath('confirmed', true)
        ->assertJsonPath('method', 'password')
        ->assertSessionHas(PasskeyReauthenticationService::SESSION_KEY)
        ->assertSessionMissing('auth.password_confirmed_at');

    $this->postJson($routes['options'])
        ->assertOk()
        ->assertJsonStructure(['options' => ['challenge', 'rp', 'user']]);

    $this->postJson($routes['store'], samplePasskeyRegistrationPayload())
        ->assertRedirect()
        ->assertSessionHas('flash.success', 'Passkey added successfully.')
        ->assertSessionMissing(PasskeyReauthenticationService::SESSION_KEY);

    expect($user->passkeys()->count())->toBe(1);
    Notification::assertSentTo($user, SecurityActivityNotification::class);

    // Confirmation is single-ceremony: adding another passkey requires reauthenticating again.
    $this->postJson($routes['options'])->assertStatus(423);
})->with(['student', 'faculty', 'administrators']);

it('rejects store when recent authentication expires between options and store', function (): void {
    $user = createPortalUserForPasskeyTests('student');
    $routes = portalPasskeyRoutes('student');
    bindFakeStorePasskey($user);

    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->postJson($routes['reauth'], ['password' => 'SecretPass123!'])
        ->assertOk();

    $this->postJson($routes['options'])->assertOk();

    $this->travel(6)->minutes();

    $this->postJson($routes['store'], samplePasskeyRegistrationPayload())
        ->assertStatus(423)
        ->assertJsonPath('code', 'reauth_required')
        ->assertSessionMissing(PasskeyReauthenticationService::REGISTRATION_OPTIONS_SESSION_KEY);

    expect($user->passkeys()->count())->toBe(0);
});

it('rate limits password reauthentication attempts', function (): void {
    $user = createPortalUserForPasskeyTests('student');
    $routes = portalPasskeyRoutes('student');

    $this->actingAs($user)->withSession(['user_session_version' => 1]);

    foreach (range(1, 6) as $attempt) {
        $this->postJson($routes['reauth'], ['password' => 'wrong'])->assertUnprocessable();
    }

    $this->postJson($routes['reauth'], ['password' => 'SecretPass123!'])
        ->assertTooManyRequests()
        ->assertSessionMissing(PasskeyReauthenticationService::SESSION_KEY);
});

it('supports secure single-use email OTP reauthentication for passwordless social-only accounts', function (string $portal): void {
    Notification::fake();

    $user = createPortalUserForPasskeyTests($portal, [
        'password' => Hash::make(Str::password(40)),
        'email_verified_at' => now(),
    ]);
    $user->markPasswordProvisioned(false);
    $user->save();

    $routes = portalPasskeyRoutes($portal);
    bindFakeStorePasskey($user);

    // Stale session is denied with passwordless reauth metadata.
    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->postJson($routes['options'])
        ->assertStatus(423)
        ->assertJsonPath('code', 'reauth_required')
        ->assertJsonPath('has_password', false)
        ->assertJsonPath('reauth_methods', ['email_otp']);

    // Passwordless accounts cannot spoof password confirmation with empty or arbitrary password.
    $this->postJson($routes['reauth'], ['password' => ''])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'password_unavailable')
        ->assertSessionMissing(PasskeyReauthenticationService::SESSION_KEY);

    $this->postJson($routes['reauth'], ['method' => 'password', 'password' => 'anything'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'password_unavailable')
        ->assertSessionMissing(PasskeyReauthenticationService::SESSION_KEY);

    // Requesting a code sends it by notification and never exposes it in the response.
    $sendResponse = $this->postJson($routes['reauth_code'])->assertOk();
    $capturedCode = null;

    Notification::assertSentTo($user, PasskeyReauthenticationCodeNotification::class, function (PasskeyReauthenticationCodeNotification $notification) use (&$capturedCode): bool {
        $capturedCode = $notification->code;

        return preg_match('/^\d{6}$/', $notification->code) === 1;
    });

    expect($capturedCode)->not->toBeNull()
        ->and($sendResponse->getContent())->not->toContain((string) $capturedCode);

    // Cooldown prevents immediate resend spamming.
    $this->postJson($routes['reauth_code'])
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'reauth_code_cooldown');

    // Wrong code is rejected and does not unlock options.
    $wrongCode = $capturedCode === '000000' ? '111111' : '000000';
    $this->postJson($routes['reauth'], ['method' => 'email_otp', 'code' => $wrongCode])
        ->assertUnprocessable()
        ->assertSessionMissing(PasskeyReauthenticationService::SESSION_KEY);
    $this->postJson($routes['options'])->assertStatus(423);

    // Valid code unlocks registration and stores passkey.
    $this->postJson($routes['reauth'], ['method' => 'email_otp', 'code' => $capturedCode])
        ->assertOk()
        ->assertJsonPath('confirmed', true)
        ->assertJsonPath('method', 'email_otp');

    // Code is single-use and cannot be replayed.
    $this->postJson($routes['reauth'], ['method' => 'email_otp', 'code' => $capturedCode])
        ->assertUnprocessable();

    $this->postJson($routes['options'])->assertOk();
    $this->postJson($routes['store'], samplePasskeyRegistrationPayload())
        ->assertRedirect()
        ->assertSessionHas('flash.success', 'Passkey added successfully.');

    expect($user->passkeys()->count())->toBe(1);
})->with(['student', 'faculty', 'administrators']);

it('rejects expired, cross-user, and cross-session OTP codes for passwordless accounts', function (): void {
    Notification::fake();

    $user = createPortalUserForPasskeyTests('student', ['password' => Hash::make(Str::password(40))]);
    $user->markPasswordProvisioned(false);
    $user->save();

    $otherUser = createPortalUserForPasskeyTests('student', ['password' => Hash::make(Str::password(40))]);
    $otherUser->markPasswordProvisioned(false);
    $otherUser->save();

    $routes = portalPasskeyRoutes('student');

    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->postJson($routes['reauth_code'])
        ->assertOk();

    $capturedCode = null;
    Notification::assertSentTo($user, PasskeyReauthenticationCodeNotification::class, function (PasskeyReauthenticationCodeNotification $notification) use (&$capturedCode): bool {
        $capturedCode = $notification->code;

        return true;
    });

    // Cross-user attempt using the captured code fails.
    $this->actingAs($otherUser)
        ->withSession(['user_session_version' => 1])
        ->postJson($routes['reauth'], ['method' => 'email_otp', 'code' => $capturedCode])
        ->assertUnprocessable();

    // Cross-session attempt (no challenge ID in fresh session) fails.
    $this->flushSession();
    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->postJson($routes['reauth'], ['method' => 'email_otp', 'code' => $capturedCode])
        ->assertUnprocessable();

    // Expired OTP fails even with matching session challenge.
    $this->travel(31)->seconds();
    $this->flushSession();
    Notification::fake();
    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->postJson($routes['reauth_code'])
        ->assertOk();

    $secondCode = null;
    Notification::assertSentTo($user, PasskeyReauthenticationCodeNotification::class, function (PasskeyReauthenticationCodeNotification $notification) use (&$secondCode): bool {
        $secondCode = $notification->code;

        return true;
    });

    $this->travel(6)->minutes();
    $this->postJson($routes['reauth'], ['method' => 'email_otp', 'code' => $secondCode])
        ->assertUnprocessable();

    expect($user->passkeys()->count())->toBe(0);
});

it('locks out email OTP verification after repeated wrong guesses', function (): void {
    Notification::fake();
    config(['security.otp_max_attempts' => 3]);

    $user = createPortalUserForPasskeyTests('student', ['password' => Hash::make(Str::password(40))]);
    $user->markPasswordProvisioned(false);
    $user->save();

    $routes = portalPasskeyRoutes('student');

    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->postJson($routes['reauth_code'])
        ->assertOk();

    $capturedCode = null;
    Notification::assertSentTo($user, PasskeyReauthenticationCodeNotification::class, function (PasskeyReauthenticationCodeNotification $notification) use (&$capturedCode): bool {
        $capturedCode = $notification->code;

        return true;
    });

    $wrongCode = $capturedCode === '000000' ? '111111' : '000000';
    $this->postJson($routes['reauth'], ['method' => 'email_otp', 'code' => $wrongCode])->assertUnprocessable();
    $this->postJson($routes['reauth'], ['method' => 'email_otp', 'code' => $wrongCode])->assertUnprocessable();
    $this->postJson($routes['reauth'], ['method' => 'email_otp', 'code' => $wrongCode])
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'reauth_locked');

    // Even the real code is rejected after lockout.
    $this->postJson($routes['reauth'], ['method' => 'email_otp', 'code' => $capturedCode])
        ->assertTooManyRequests();
    $this->postJson($routes['options'])->assertStatus(423);
});

it('denies email OTP for passwordless accounts whose email is unverified', function (): void {
    Notification::fake();

    $user = createPortalUserForPasskeyTests('student', [
        'password' => Hash::make(Str::password(40)),
        'email_verified_at' => null,
    ]);
    $user->markPasswordProvisioned(false);
    $user->save();

    $routes = portalPasskeyRoutes('student');

    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->postJson($routes['reauth_code'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'email_not_verified');

    Notification::assertNothingSent();
});

it('supports TOTP reauthentication for passwordless accounts with an authenticator app', function (): void {
    $secret = (new Google2FA)->generateSecretKey();
    $validCode = (new Google2FA)->getCurrentOtp($secret);

    $user = createPortalUserForPasskeyTests('student', [
        'password' => Hash::make(Str::password(40)),
        'app_authentication_secret' => $secret,
    ]);
    $user->markPasswordProvisioned(false);
    $user->save();

    $routes = portalPasskeyRoutes('student');
    bindFakeStorePasskey($user);

    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->postJson($routes['reauth'], ['method' => 'totp', 'code' => $validCode])
        ->assertOk()
        ->assertJsonPath('confirmed', true)
        ->assertJsonPath('method', 'totp');

    $this->postJson($routes['options'])->assertOk();
    $this->postJson($routes['store'], samplePasskeyRegistrationPayload())
        ->assertRedirect()
        ->assertSessionHas('flash.success', 'Passkey added successfully.');

    expect($user->passkeys()->count())->toBe(1);
});

it('blocks passkey reauthentication and registration while impersonating', function (): void {
    $user = createPortalUserForPasskeyTests('student');
    $routes = portalPasskeyRoutes('student');

    $this->actingAs($user)
        ->withSession([
            'user_session_version' => 1,
            'impersonator_id' => 999,
        ])
        ->postJson($routes['reauth'], ['password' => 'SecretPass123!'])
        ->assertForbidden()
        ->assertSessionMissing(PasskeyReauthenticationService::SESSION_KEY);

    $this->postJson($routes['options'])->assertForbidden();
    $this->postJson($routes['store'], samplePasskeyRegistrationPayload())->assertForbidden();

    // clearStepUp wipes custom portal passkey reauthentication state too.
    $store = app('session.store');
    $store->put(PasskeyReauthenticationService::SESSION_KEY, ['user_id' => (string) $user->id]);
    RequireOwnPasskeyEnrollmentConfirmation::clearStepUp($store);
    expect($store->has(PasskeyReauthenticationService::SESSION_KEY))->toBeFalse();
});

it('exposes passkey reauth endpoints and methods on profile pages', function (string $portal, string $basePath): void {
    $user = createPortalUserForPasskeyTests($portal);
    $url = $portal === 'administrators' ? '/administrators/settings' : ($portal === 'faculty' ? portalUrlForAdministrators('/faculty/profile') : route('student.profile'));

    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->get($url)
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page
            ->where('endpoints.passkeys_reauth', $basePath.'/passkeys/reauth')
            ->where('endpoints.passkeys_reauth_code', $basePath.'/passkeys/reauth/code')
            ->where('user.passkey_reauth_methods', ['password'])
        );
})->with([
    'student' => ['student', '/student/profile'],
    'faculty' => ['faculty', '/faculty/profile'],
    'administrators' => ['administrators', '/administrators/settings'],
]);

it('keeps passkey deletion password check working', function (): void {
    Notification::fake();

    $user = createPortalUserForPasskeyTests('student');
    $passkey = $user->passkeys()->create([
        'name' => 'Existing Key',
        'credential_id' => 'existing-delete-test',
        'credential' => ['publicKeyCredentialId' => 'existing-delete-test'],
    ]);
    $routes = portalPasskeyRoutes('student');

    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->delete($routes['destroy']($passkey->id), ['password' => 'wrong'])
        ->assertSessionHasErrors('password');

    expect($user->passkeys()->whereKey($passkey->id)->exists())->toBeTrue();

    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->delete($routes['destroy']($passkey->id), ['password' => 'SecretPass123!'])
        ->assertRedirect()
        ->assertSessionHas('flash.success', 'Passkey deleted successfully.');

    expect($user->passkeys()->whereKey($passkey->id)->exists())->toBeFalse();
});
