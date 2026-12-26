<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\PendingMfaChallengeService;
use Illuminate\Support\Facades\Route;
use Laravel\Passkeys\Actions\VerifyPasskey;

function oauthTestPasskeyCredential(): array
{
    return [
        'id' => 'Y3JlZGVudGlhbA', 'rawId' => 'Y3JlZGVudGlhbA', 'type' => 'public-key',
        'response' => [
            'clientDataJSON' => mb_rtrim(strtr(base64_encode(json_encode(['type' => 'webauthn.get', 'challenge' => 'Y2hhbGxlbmdl', 'origin' => 'http://localhost'])), '+/', '-_'), '='),
            'authenticatorData' => base64_encode(str_repeat('a', 32).chr(1).pack('N', 0)),
            'signature' => base64_encode('signature'),
        ],
    ];
}

test('passkey options endpoint returns options without email (discoverable credentials)', function () {
    $response = $this->postJson('/passkeys/options', []);

    $response->assertOk()
        ->assertJsonStructure([
            'options' => [
                'challenge',
            ],
        ]);

    // Without email, allowCredentials should be empty for discoverable credentials
    $options = $response->json('options');
    expect($options['allowCredentials'])->toBeEmpty();
});

test('passkey options endpoint does not reveal whether an account exists', function () {
    $response = $this->postJson('/passkeys/options', [
        'email' => 'nonexistent@example.com',
    ]);

    // Answering 404 for unknown addresses turned this endpoint into an
    // account existence oracle, so unknown and known addresses get the same
    // answer.
    $response->assertOk()
        ->assertJsonStructure([
            'options' => [
                'challenge',
            ],
        ]);

    expect($response->json('options.allowCredentials'))->toBeEmpty();
});

test('passkey options endpoint uses configured app url for production origin', function () {
    config(['app.url' => 'https://portal.koakademy.edu.ph']);

    $response = $this->withServerVariables([
        'HTTP_HOST' => 'portal.koakademy.edu.ph',
        'HTTPS' => 'off',
    ])->postJson('/passkeys/options', []);

    $response->assertOk()
        ->assertJsonPath('options.rpId', 'portal.koakademy.edu.ph');

    expect(config('passkeys.allowed_origins'))->toContain('https://portal.koakademy.edu.ph');
});

test('passkey options endpoint returns options for valid user with passkey', function () {
    $user = User::factory()->create();

    $credentialId = mb_rtrim(strtr(base64_encode('test-credential-'.$user->id), '+/', '-_'), '=');

    $user->passkeys()->create([
        'name' => 'Test Passkey',
        'credential_id' => $credentialId,
        'credential' => ['publicKeyCredentialId' => $credentialId],
    ]);

    $response = $this->postJson('/passkeys/options', [
        'email' => $user->email,
    ]);

    $response->assertOk()
        ->assertJsonStructure([
            'options' => [
                'challenge',
            ],
        ]);
});

test('passkey login endpoint requires passkey parameter', function () {
    $response = $this->postJson('/passkeys/login', []);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['passkey']);
});

test('passkey login endpoint returns error when no options in session', function () {
    $response = $this->postJson('/passkeys/login', [
        'passkey' => json_encode(['id' => 'test', 'type' => 'public-key']),
    ]);

    $response->assertBadRequest()
        ->assertJson(['error' => 'Authentication options not found or expired.']);
});

test('passkey routes are accessible without domain restriction', function () {
    // Test that the app's custom passkey routes exist and don't require a specific domain.
    $routes = collect(['passkeys.login.options', 'passkeys.login.verify'])
        ->map(fn (string $name) => Route::getRoutes()->getByName($name));

    expect($routes)->not->toContain(null);
    $routes->each(fn ($route) => expect($route->getDomain())->toBeNull());
});

test('passkey sign in returns to the oauth consent request or the default dashboard', function (?string $intended, string $expected) {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create([
        'name' => 'Test passkey',
        'credential_id' => 'Y3JlZGVudGlhbA',
        'credential' => [],
    ]);
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()->andReturn($passkey);

    $this->postJson('/passkeys/options', [])->assertOk();
    $this->withSession($intended ? ['url.intended' => $intended] : [])
        ->postJson('/passkeys/login', ['credential' => oauthTestPasskeyCredential()])
        ->assertOk()
        ->assertJsonPath('redirect', $expected);
    $this->assertAuthenticatedAs($user);
})->with([
    'oauth consent' => ['http://localhost/oauth/authorize?client_id=test', 'http://localhost/oauth/authorize?client_id=test'],
    'default dashboard' => [null, '/faculty/dashboard'],
]);

test('passkey two factor returns to the oauth consent request', function () {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create([
        'name' => 'Test passkey',
        'credential_id' => 'Y3JlZGVudGlhbA',
        'credential' => [],
    ]);
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()->andReturn($passkey);

    $this->withSession(app(PendingMfaChallengeService::class)->browserPayloadForUser($user))
        ->postJson('/two-factor-challenge/passkey-options', [])->assertOk();
    $this->withSession(['url.intended' => 'http://localhost/oauth/authorize?client_id=test'])
        ->postJson('/two-factor-challenge/passkey-verify', ['credential' => oauthTestPasskeyCredential()])
        ->assertOk()
        ->assertJsonPath('redirect', 'http://localhost/oauth/authorize?client_id=test');
    $this->assertAuthenticatedAs($user);
});
