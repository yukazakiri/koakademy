<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Passkey;
use App\Models\School;
use App\Models\User;
use App\Support\ConfiguresPasskeysForRequest;
use Illuminate\Support\Facades\Notification;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

const TEST_ANDROID_SHA256 = 'AA:BB:CC:DD:EE:FF:00:11:22:33:44:55:66:77:88:99:AA:BB:CC:DD:EE:FF:00:11:22:33:44:55:66:77:88:99';

function sampleAssertionPayload(): array
{
    $rawId = Base64UrlSafe::encodeUnpadded('test-cred-id-1234');
    $clientData = Base64UrlSafe::encodeUnpadded(json_encode([
        'type' => 'webauthn.get',
        'challenge' => Base64UrlSafe::encodeUnpadded('challenge-bytes'),
        'origin' => 'https://example.test',
    ], JSON_THROW_ON_ERROR));
    $authData = Base64UrlSafe::encodeUnpadded(str_repeat("\x01", 37));
    $sig = Base64UrlSafe::encodeUnpadded('signature-bytes');

    return [
        'id' => $rawId,
        'rawId' => $rawId,
        'type' => 'public-key',
        'response' => [
            'clientDataJSON' => $clientData,
            'authenticatorData' => $authData,
            'signature' => $sig,
        ],
    ];
}

function sampleAttestationPayload(): array
{
    $rawId = Base64UrlSafe::encodeUnpadded('new-cred-id-5678');
    $clientData = Base64UrlSafe::encodeUnpadded(json_encode([
        'type' => 'webauthn.create',
        'challenge' => Base64UrlSafe::encodeUnpadded('challenge-bytes'),
        'origin' => 'https://example.test',
    ], JSON_THROW_ON_ERROR));
    // Minimal CBOR map { "fmt": "none", "attStmt": {}, "authData": bstr(37) }
    $cbor = "\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData\x58\x25".str_repeat("\x01", 37);

    return [
        'id' => $rawId,
        'rawId' => $rawId,
        'type' => 'public-key',
        'response' => [
            'clientDataJSON' => $clientData,
            'attestationObject' => Base64UrlSafe::encodeUnpadded($cbor),
        ],
    ];
}

beforeEach(function (): void {
    $this->school = School::factory()->create();
    config([
        'mobile.passkeys_enabled' => null,
        'mobile.android.official_sha256' => TEST_ANDROID_SHA256,
        'mobile.android.white_label_sha256' => '',
    ]);
});

it('derives android apk-key-hash origins from configured SHA-256 fingerprints', function (): void {
    $expectedHash = Base64UrlSafe::encodeUnpadded(hex2bin(str_replace(':', '', TEST_ANDROID_SHA256)));

    expect(ConfiguresPasskeysForRequest::mobileAndroidPasskeyOrigins())
        ->toBe(["android:apk-key-hash:{$expectedHash}"])
        ->and(ConfiguresPasskeysForRequest::isMobilePasskeysEnabled())
        ->toBeTrue();

    config(['mobile.android.official_sha256' => '']);

    expect(ConfiguresPasskeysForRequest::mobileAndroidPasskeyOrigins())->toBe([])
        ->and(ConfiguresPasskeysForRequest::isMobilePasskeysEnabled())->toBeFalse();
});

it('advertises passkeys in auth methods and public mobile config when Android SHA-256 is set', function (): void {
    $this->getJson('/api/v1/auth/methods')
        ->assertOk()
        ->assertJsonPath('data.passkeys', true);

    $this->getJson('/api/v1/public/mobile-config')
        ->assertOk()
        ->assertJsonPath('capabilities', fn (array $caps): bool => in_array('auth.passkeys', $caps, true));

    config(['mobile.android.official_sha256' => '']);

    $this->getJson('/api/v1/auth/methods')
        ->assertOk()
        ->assertJsonPath('data.passkeys', false);
});

it('issues passkey authentication options and verifies web passkeys for admin mobile sign-in', function (): void {
    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
        'has_email_authentication' => true,
    ]);

    $passkey = $admin->passkeys()->create([
        'name' => 'Chrome on Windows',
        'credential_id' => 'cred-web-1',
        'credential' => ['publicKeyCredentialId' => 'cred-web-1'],
    ]);

    $optionsRes = $this->postJson('/api/v1/auth/passkeys/options');
    $optionsRes->assertOk()
        ->assertJsonStructure([
            'data' => [
                'challenge_id',
                'options' => ['challenge', 'rpId', 'userVerification'],
            ],
        ]);

    $challengeId = (string) $optionsRes->json('data.challenge_id');
    $expectedOrigin = ConfiguresPasskeysForRequest::mobileAndroidPasskeyOrigins()[0];

    $this->app->bind(VerifyPasskey::class, function () use ($passkey, $expectedOrigin): VerifyPasskey {
        return new class($passkey, $expectedOrigin) extends VerifyPasskey
        {
            public function __construct(
                private readonly Passkey $resolvedPasskey,
                private readonly string $expectedAndroidOrigin,
            ) {}

            public function __invoke(
                PublicKeyCredential $credential,
                PublicKeyCredentialRequestOptions $options,
                ?Laravel\Passkeys\Contracts\PasskeyUser $user = null,
            ): Passkey {
                expect(config('passkeys.allowed_origins'))->toContain($this->expectedAndroidOrigin);

                return $this->resolvedPasskey;
            }
        };
    });

    $this->postJson('/api/v1/auth/passkeys/verify', [
        'challenge_id' => $challengeId,
        'credential' => sampleAssertionPayload(),
        'device_name' => 'Pixel 9 Pro',
    ])
        ->assertOk()
        ->assertJsonPath('message', 'Authenticated with passkey.')
        ->assertJsonPath('data.user.email', $admin->email)
        ->assertJsonStructure(['data' => ['token', 'token_type', 'user']]);

    // Challenge is single-use and cannot be replayed
    $this->postJson('/api/v1/auth/passkeys/verify', [
        'challenge_id' => $challengeId,
        'credential' => sampleAssertionPayload(),
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'PASSKEY_CHALLENGE_EXPIRED');
});

it('lists, generates registration options, registers, and deletes passkeys for authenticated mobile users', function (): void {
    Notification::fake();

    $user = User::factory()->create([
        'role' => UserRole::Student,
        'password' => 'PasskeySecret123!',
        'school_id' => $this->school->id,
    ]);

    $existing = $user->passkeys()->create([
        'name' => 'Laptop Web Passkey',
        'credential_id' => Base64UrlSafe::encodeUnpadded('existing-cred-1'),
        'credential' => ['publicKeyCredentialId' => Base64UrlSafe::encodeUnpadded('existing-cred-1')],
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/auth/passkeys')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Laptop Web Passkey');

    $regOptsRes = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/auth/passkeys/register/options');

    $regOptsRes->assertOk()
        ->assertJsonStructure([
            'data' => [
                'challenge_id',
                'options' => ['challenge', 'rp', 'user', 'pubKeyCredParams'],
            ],
        ]);

    $regChallengeId = (string) $regOptsRes->json('data.challenge_id');

    $this->app->bind(StorePasskey::class, function () use ($user): StorePasskey {
        return new class($user) extends StorePasskey
        {
            public function __construct(private readonly User $targetUser) {}

            public function __invoke(
                Illuminate\Contracts\Auth\Authenticatable $user,
                string $name,
                PublicKeyCredential $credential,
                PublicKeyCredentialCreationOptions $options,
            ): Passkey {
                return $this->targetUser->passkeys()->create([
                    'name' => $name,
                    'credential_id' => 'mobile-cred-2',
                    'credential' => ['publicKeyCredentialId' => 'mobile-cred-2'],
                ]);
            }
        };
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/auth/passkeys/register', [
            'challenge_id' => $regChallengeId,
            'name' => 'Pixel 9 Pro',
            'credential' => sampleAttestationPayload(),
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Pixel 9 Pro');

    // Wrong password rejected on delete
    $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/v1/auth/passkeys/{$existing->id}", [
            'password' => 'wrong-password',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'INVALID_PASSWORD');

    // Correct password deletes passkey
    $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/v1/auth/passkeys/{$existing->id}", [
            'password' => 'PasskeySecret123!',
        ])
        ->assertOk();

    expect(Passkey::query()->whereKey($existing->id)->exists())->toBeFalse();
});
