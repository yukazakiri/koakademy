<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\Passkey;
use App\Models\School;
use App\Models\User;
use App\Services\MobilePasskeySettingsService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Spatie\Permission\Models\Permission;

const REAL_OFFICIAL_SHA256 = MobilePasskeySettingsService::OFFICIAL_DEFAULT_SHA256;
const REAL_DCCP_WHITELABEL_SHA256 = '9F:7C:C8:3D:DD:A4:44:74:8C:B3:4F:BB:23:69:91:9C:6F:2B:48:68:B3:86:96:85:22:CF:7E:35:30:D7:6E:2B';
const REAL_ATTACKER_SHA256 = 'FF:EE:DD:CC:BB:AA:99:88:77:66:55:44:33:22:11:00:FF:EE:DD:CC:BB:AA:99:88:77:66:55:44:33:22:11:00';

function realCborUint(int $major, int $val): string
{
    $m = $major << 5;
    if ($val < 24) {
        return chr($m | $val);
    }
    if ($val < 256) {
        return chr($m | 24).chr($val);
    }
    if ($val < 65536) {
        return chr($m | 25).pack('n', $val);
    }

    return chr($m | 26).pack('N', $val);
}

function realCborInt(int $v): string
{
    return $v >= 0 ? realCborUint(0, $v) : realCborUint(1, -$v - 1);
}

function realCborBytes(string $b): string
{
    return realCborUint(2, mb_strlen($b, '8bit')).$b;
}

function realCborText(string $s): string
{
    return realCborUint(3, mb_strlen($s, '8bit')).$s;
}

/**
 * @param  list<array{0: string, 1: string}>  $pairs
 */
function realCborMap(array $pairs): string
{
    $out = realCborUint(5, count($pairs));
    foreach ($pairs as [$k, $v]) {
        $out .= $k.$v;
    }

    return $out;
}

/**
 * @return array{key: OpenSSLAsymmetricKey, credId: string, cosePubKey: string}
 */
function createEs256PasskeyFixture(): array
{
    $ecKey = openssl_pkey_new([
        'curve_name' => 'prime256v1',
        'private_key_type' => OPENSSL_KEYTYPE_EC,
    ]);
    assert($ecKey !== false);
    $details = openssl_pkey_get_details($ecKey);
    assert(is_array($details));

    $x = mb_str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT, '8bit');
    $y = mb_str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT, '8bit');

    $cosePubKey = realCborMap([
        [realCborInt(1), realCborInt(2)],   // kty: EC2
        [realCborInt(3), realCborInt(-7)],  // alg: ES256
        [realCborInt(-1), realCborInt(1)],  // crv: P-256
        [realCborInt(-2), realCborBytes($x)],
        [realCborInt(-3), realCborBytes($y)],
    ]);

    return [
        'key' => $ecKey,
        'credId' => random_bytes(32),
        'cosePubKey' => $cosePubKey,
    ];
}

/**
 * @param  array{key: OpenSSLAsymmetricKey, credId: string, cosePubKey: string}  $fixture
 * @return array<string, mixed>
 */
function buildRealAttestationCredential(
    array $fixture,
    string $rpId,
    string $challengeB64Url,
    string $origin,
    int $signCount = 0,
    bool $gpmBackupFlags = true,
    ?string $androidPackage = null,
): array {
    $rpIdHash = hash('sha256', $rpId, true);
    $flags = 0x01 | 0x04 | 0x40; // UP | UV | AT
    if ($gpmBackupFlags) {
        $flags |= 0x08 | 0x10; // BE | BS (Google Password Manager)
    }

    $authData = $rpIdHash
        .chr($flags)
        .pack('N', $signCount)
        .str_repeat("\x00", 16)
        .pack('n', mb_strlen($fixture['credId'], '8bit'))
        .$fixture['credId']
        .$fixture['cosePubKey'];

    $attestationObject = realCborMap([
        [realCborText('fmt'), realCborText('none')],
        [realCborText('attStmt'), realCborMap([])],
        [realCborText('authData'), realCborBytes($authData)],
    ]);

    $clientData = [
        'type' => 'webauthn.create',
        'challenge' => $challengeB64Url,
        'origin' => $origin,
    ];
    if ($androidPackage !== null) {
        $clientData['androidPackageName'] = $androidPackage;
    }

    $encodedId = Base64UrlSafe::encodeUnpadded($fixture['credId']);

    return [
        'id' => $encodedId,
        'rawId' => $encodedId,
        'type' => 'public-key',
        'authenticatorAttachment' => 'platform',
        'response' => [
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded(json_encode($clientData, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            'attestationObject' => Base64UrlSafe::encodeUnpadded($attestationObject),
            'transports' => ['internal', 'hybrid'],
            'publicKeyAlgorithm' => -7,
            'publicKey' => Base64UrlSafe::encodeUnpadded($fixture['cosePubKey']),
            'authenticatorData' => Base64UrlSafe::encodeUnpadded($authData),
        ],
        'clientExtensionResults' => [
            'credProps' => ['rk' => true],
        ],
    ];
}

/**
 * @param  array{key: OpenSSLAsymmetricKey, credId: string, cosePubKey: string}  $fixture
 * @return array<string, mixed>
 */
function buildRealAssertionCredential(
    array $fixture,
    string $rpId,
    string $challengeB64Url,
    string $origin,
    string $userHandleRaw,
    int $signCount = 0,
    bool $gpmBackupFlags = true,
    ?string $androidPackage = null,
): array {
    $rpIdHash = hash('sha256', $rpId, true);
    $flags = 0x01 | 0x04; // UP | UV
    if ($gpmBackupFlags) {
        $flags |= 0x08 | 0x10;
    }

    $authData = $rpIdHash.chr($flags).pack('N', $signCount);
    $clientData = [
        'type' => 'webauthn.get',
        'challenge' => $challengeB64Url,
        'origin' => $origin,
    ];
    if ($androidPackage !== null) {
        $clientData['androidPackageName'] = $androidPackage;
    }
    $clientDataJson = json_encode($clientData, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $ok = openssl_sign($authData.hash('sha256', $clientDataJson, true), $signature, $fixture['key'], OPENSSL_ALGO_SHA256);
    assert($ok === true);

    $encodedId = Base64UrlSafe::encodeUnpadded($fixture['credId']);

    return [
        'id' => $encodedId,
        'rawId' => $encodedId,
        'type' => 'public-key',
        'authenticatorAttachment' => 'platform',
        'response' => [
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientDataJson),
            'authenticatorData' => Base64UrlSafe::encodeUnpadded($authData),
            'signature' => Base64UrlSafe::encodeUnpadded($signature),
            'userHandle' => Base64UrlSafe::encodeUnpadded($userHandleRaw),
        ],
        'clientExtensionResults' => [],
    ];
}

beforeEach(function (): void {
    $this->school = School::factory()->create();
    GeneralSetting::firstOrCreateGlobal(['site_name' => 'DCCP Campus']);
    config([
        'app.url' => 'https://portal.dccp.edu.ph',
        'mobile.passkeys_enabled' => null,
        'mobile.android.official_package' => MobilePasskeySettingsService::OFFICIAL_DEFAULT_PACKAGE,
        'mobile.android.official_sha256' => REAL_OFFICIAL_SHA256,
        'mobile.android.white_label_package' => '',
        'mobile.android.white_label_sha256' => '',
    ]);
});

it('completes real cryptographic ES256 passkey registration, login, and cross-platform web verification for official Android app', function (): void {
    Notification::fake();

    $student = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'password' => Hash::make('StudentPass123!'),
    ]);

    $fixture = createEs256PasskeyFixture();
    $officialOrigin = MobilePasskeySettingsService::sha256ToAndroidOrigin(REAL_OFFICIAL_SHA256);
    expect($officialOrigin)->not->toBeNull();

    // 1. Register a real ES256 passkey from the official Android app (GPM BE|BS flags, signCount=0)
    $regOpts = $this->actingAs($student, 'sanctum')
        ->postJson('/api/v1/auth/passkeys/register/options')
        ->assertOk();

    $regChallengeId = (string) $regOpts->json('data.challenge_id');
    $regChallenge = (string) $regOpts->json('data.options.challenge');
    $rpId = (string) $regOpts->json('data.options.rp.id');
    expect($rpId)->toBe('portal.dccp.edu.ph');

    $this->actingAs($student, 'sanctum')
        ->postJson('/api/v1/auth/passkeys/register', [
            'challenge_id' => $regChallengeId,
            'name' => 'Pixel 9 · KoAkademy',
            'credential' => buildRealAttestationCredential(
                $fixture,
                $rpId,
                $regChallenge,
                (string) $officialOrigin,
                signCount: 0,
                gpmBackupFlags: true,
                androidPackage: 'com.koamishin.koakademy',
            ),
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Pixel 9 · KoAkademy');

    expect($student->passkeys()->count())->toBe(1);

    // 2. Sign in passwordlessly from official Android app using real ES256 assertion
    $authOpts = $this->postJson('/api/v1/auth/passkeys/options')->assertOk();
    $authChallengeId = (string) $authOpts->json('data.challenge_id');
    $authChallenge = (string) $authOpts->json('data.options.challenge');

    $this->postJson('/api/v1/auth/passkeys/verify', [
        'challenge_id' => $authChallengeId,
        'credential' => buildRealAssertionCredential(
            $fixture,
            $rpId,
            $authChallenge,
            (string) $officialOrigin,
            $student->getPasskeyUserHandle(),
            signCount: 0,
            gpmBackupFlags: true,
            androidPackage: 'com.koamishin.koakademy',
        ),
        'device_name' => 'Pixel 9 (KoAkademy)',
    ])
        ->assertOk()
        ->assertJsonPath('data.user.email', $student->email)
        ->assertJsonStructure(['data' => ['token', 'token_type', 'user']]);

    // 3. Same Android-registered passkey verifies cleanly on Web origin (https://portal.dccp.edu.ph)
    $webAuthOpts = $this->postJson('/api/v1/auth/passkeys/options')->assertOk();
    $this->postJson('/api/v1/auth/passkeys/verify', [
        'challenge_id' => (string) $webAuthOpts->json('data.challenge_id'),
        'credential' => buildRealAssertionCredential(
            $fixture,
            $rpId,
            (string) $webAuthOpts->json('data.options.challenge'),
            'https://portal.dccp.edu.ph',
            $student->getPasskeyUserHandle(),
            signCount: 0,
            gpmBackupFlags: true,
        ),
    ])
        ->assertOk()
        ->assertJsonPath('data.user.email', $student->email);
});

it('completes real ES256 web-registered passkey sign-in and 2FA challenge on a white-label app configured in Admin settings', function (): void {
    Notification::fake();

    $service = app(MobilePasskeySettingsService::class);
    $service->updateConfig([
        'mode' => 'auto',
        'include_official_app' => true,
        'official_extra_sha256' => [],
        'white_label_apps' => [
            [
                'label' => 'DCCP Hub',
                'package_name' => 'edu.dccp.hub',
                // Supply lowercase without colons to prove normalization into Android AA:BB:... format
                'sha256_fingerprints' => [mb_strtolower(str_replace(':', '', REAL_DCCP_WHITELABEL_SHA256))],
                'enabled' => true,
            ],
        ],
    ]);

    // /.well-known/assetlinks.json must emit normalized uppercase colon-separated fingerprints for BOTH official and white-label
    $this->get('/.well-known/assetlinks.json')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('0.target.package_name', 'com.koamishin.koakademy')
        ->assertJsonPath('1.target.package_name', 'edu.dccp.hub')
        ->assertJsonPath('1.target.sha256_cert_fingerprints.0', REAL_DCCP_WHITELABEL_SHA256);

    // /api/v1/auth/methods verifies the white-label app's exact package + SHA-256
    $this->getJson('/api/v1/auth/methods?android_package=edu.dccp.hub&android_sha256='.urlencode(REAL_DCCP_WHITELABEL_SHA256))
        ->assertOk()
        ->assertJsonPath('data.passkeys', true)
        ->assertJsonPath('data.passkey_app_verified', true)
        ->assertJsonPath('data.passkey_rp_id', 'portal.dccp.edu.ph');

    // Unknown/unregistered app reports passkey_app_verified = false
    $this->getJson('/api/v1/auth/methods?android_package=edu.untrusted.app&android_sha256='.urlencode(REAL_ATTACKER_SHA256))
        ->assertOk()
        ->assertJsonPath('data.passkeys', true)
        ->assertJsonPath('data.passkey_app_verified', false);

    $student = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'password' => Hash::make('WhiteLabelPass123!'),
        'security_two_factor_enabled' => true,
    ]);

    // Register passkey on WEB origin first
    $fixture = createEs256PasskeyFixture();
    $regOpts = $this->actingAs($student, 'sanctum')
        ->postJson('/api/v1/auth/passkeys/register/options')
        ->assertOk();

    $this->actingAs($student, 'sanctum')
        ->postJson('/api/v1/auth/passkeys/register', [
            'challenge_id' => (string) $regOpts->json('data.challenge_id'),
            'name' => 'Chrome on Desktop',
            'credential' => buildRealAttestationCredential(
                $fixture,
                'portal.dccp.edu.ph',
                (string) $regOpts->json('data.options.challenge'),
                'https://portal.dccp.edu.ph',
                signCount: 1,
                gpmBackupFlags: false,
            ),
        ])
        ->assertCreated();

    // Now sign in with email + password on DCCP Hub -> triggers 202 2FA challenge with ['passkey']
    $login = $this->postJson('/api/v1/auth/login', [
        'email' => $student->email,
        'password' => 'WhiteLabelPass123!',
        'device_name' => 'Pixel 9 (DCCP Hub)',
    ])
        ->assertStatus(202)
        ->assertJsonPath('data.methods', ['passkey']);

    $challengeId = (string) $login->json('data.challenge_id');
    $challengeOpts = $this->postJson('/api/v1/auth/challenge/passkey/options', [
        'challenge_id' => $challengeId,
    ])->assertOk();

    $dccpOrigin = (string) MobilePasskeySettingsService::sha256ToAndroidOrigin(REAL_DCCP_WHITELABEL_SHA256);

    // Complete 2FA challenge with real ES256 assertion signed from DCCP Hub white-label Android origin
    $this->postJson('/api/v1/auth/challenge/verify', [
        'challenge_id' => $challengeId,
        'method' => 'passkey',
        'credential' => buildRealAssertionCredential(
            $fixture,
            'portal.dccp.edu.ph',
            (string) $challengeOpts->json('data.options.challenge'),
            $dccpOrigin,
            $student->getPasskeyUserHandle(),
            signCount: 2,
            gpmBackupFlags: false,
            androidPackage: 'edu.dccp.hub',
        ),
        'device_name' => 'Pixel 9 (DCCP Hub)',
    ])
        ->assertOk()
        ->assertJsonPath('data.user.email', $student->email)
        ->assertJsonStructure(['data' => ['token', 'token_type', 'user']]);
});

it('strictly rejects untrusted Android apk-key-hash origins and disabled white-label apps', function (): void {
    $student = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'password' => Hash::make('StrictPass123!'),
    ]);

    app(MobilePasskeySettingsService::class)->updateConfig([
        'mode' => 'auto',
        'include_official_app' => true,
        'official_extra_sha256' => [],
        'white_label_apps' => [
            [
                'label' => 'Paused School App',
                'package_name' => 'edu.paused.app',
                'sha256_fingerprints' => [REAL_ATTACKER_SHA256],
                'enabled' => false,
            ],
        ],
    ]);

    // Paused white-label app must NOT appear in assetlinks.json
    $assetLinks = $this->get('/.well-known/assetlinks.json')->assertOk()->json();
    $packages = collect($assetLinks)->pluck('target.package_name')->all();
    expect($packages)->not->toContain('edu.paused.app');

    // Registration from untrusted/paused Android origin must be rejected before credential persistence
    $fixture = createEs256PasskeyFixture();
    $untrustedOrigin = (string) MobilePasskeySettingsService::sha256ToAndroidOrigin(REAL_ATTACKER_SHA256);
    $regOpts = $this->actingAs($student, 'sanctum')
        ->postJson('/api/v1/auth/passkeys/register/options')
        ->assertOk();

    $this->actingAs($student, 'sanctum')
        ->postJson('/api/v1/auth/passkeys/register', [
            'challenge_id' => (string) $regOpts->json('data.challenge_id'),
            'name' => 'Untrusted App',
            'credential' => buildRealAttestationCredential(
                $fixture,
                'portal.dccp.edu.ph',
                (string) $regOpts->json('data.options.challenge'),
                $untrustedOrigin,
            ),
        ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'PASSKEY_REGISTRATION_FAILED');

    expect(Passkey::query()->count())->toBe(0);
});

it('validates and persists mobile_passkeys configuration through System Management API update endpoint', function (): void {
    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);
    $permission = Permission::findOrCreate('Update:SystemManagementApi', 'web');
    $admin->givePermissionTo($permission);

    // Malformed SHA-256 must fail validation
    $this->actingAs($admin)
        ->put(route('administrators.system-management.api.update'), [
            'public_api_enabled' => true,
            'public_settings_enabled' => true,
            'public_settings_fields' => ['site_name'],
            'school_portal_enabled' => true,
            'online_enrollment_enabled' => false,
            'school_portal_maintenance' => false,
            'mobile_passkeys' => [
                'mode' => 'auto',
                'include_official_app' => true,
                'official_extra_sha256' => [],
                'white_label_apps' => [
                    [
                        'label' => 'Bad App',
                        'package_name' => 'edu.bad.app',
                        'enabled' => true,
                        'sha256_fingerprints' => ['NOT-A-VALID-SHA256'],
                    ],
                ],
            ],
        ])
        ->assertSessionHasErrors(['mobile_passkeys.white_label_apps.0.sha256_fingerprints.0']);

    // Valid white-label app saves cleanly and updates /.well-known/assetlinks.json immediately
    $this->actingAs($admin)
        ->put(route('administrators.system-management.api.update'), [
            'public_api_enabled' => true,
            'public_settings_enabled' => true,
            'public_settings_fields' => ['site_name'],
            'school_portal_enabled' => true,
            'online_enrollment_enabled' => false,
            'school_portal_maintenance' => false,
            'mobile_passkeys' => [
                'mode' => 'auto',
                'include_official_app' => true,
                'official_extra_sha256' => [],
                'white_label_apps' => [
                    [
                        'label' => 'DCCP Hub',
                        'package_name' => 'edu.dccp.hub',
                        'enabled' => true,
                        'sha256_fingerprints' => [REAL_DCCP_WHITELABEL_SHA256],
                    ],
                ],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->get('/.well-known/assetlinks.json')
        ->assertOk()
        ->assertJsonFragment(['package_name' => 'edu.dccp.hub'])
        ->assertJsonFragment(['package_name' => 'com.koamishin.koakademy']);

    // Also verify /api/v1/auth/mfa returns app_verified = true for DCCP Hub
    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/v1/auth/mfa?android_package=edu.dccp.hub&android_sha256='.urlencode(REAL_DCCP_WHITELABEL_SHA256))
        ->assertOk()
        ->assertJsonPath('data.passkeys.supported', true)
        ->assertJsonPath('data.passkeys.app_verified', true)
        ->assertJsonPath('data.passkeys.rp_id', 'portal.dccp.edu.ph');
});
