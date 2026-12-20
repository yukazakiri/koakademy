<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Http\Middleware\RequireOwnPasskeyEnrollmentConfirmation;
use App\Models\User;

it('rejects requests without an authenticated administrator panel user', function (): void {
    $url = route('admin.passkeys.confirm-password');

    $this->postJson($url, ['password' => 'password'])->assertUnauthorized();

    $user = User::factory()->create(['role' => UserRole::Student]);

    $this->actingAs($user, 'web')
        ->postJson($url, ['password' => 'password'])
        ->assertForbidden()
        ->assertSessionMissing(RequireOwnPasskeyEnrollmentConfirmation::SESSION_KEY);
});

it('only unlocks passkey registration after confirming the current password', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $url = route('admin.passkeys.confirm-password');

    $this->actingAs($user, 'web');

    $this->getJson('/user/passkeys/options')->assertStatus(423);

    $this->postJson($url, ['password' => 'wrong password'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password')
        ->assertSessionMissing(RequireOwnPasskeyEnrollmentConfirmation::SESSION_KEY);

    $this->getJson('/user/passkeys/options')->assertStatus(423);

    $this->postJson($url, ['password' => 'password'])
        ->assertNoContent()
        ->assertSessionHas(RequireOwnPasskeyEnrollmentConfirmation::SESSION_KEY)
        ->assertSessionMissing('auth.password_confirmed_at');

    $this->getJson('/user/passkeys/options')
        ->assertOk()
        ->assertSessionMissing('auth.password_confirmed_at');
});

it('rate limits password confirmation attempts', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $url = route('admin.passkeys.confirm-password');

    $this->actingAs($user, 'web');
    foreach (range(1, 6) as $attempt) {
        $this->postJson($url, ['password' => 'wrong password'])->assertUnprocessable();
    }

    $this->postJson($url, ['password' => 'password'])
        ->assertTooManyRequests()
        ->assertSessionMissing(RequireOwnPasskeyEnrollmentConfirmation::SESSION_KEY);
});

it('gives the configured admin host a usable RP without changing the portal RP', function (
    string $configuredRp,
    string $expectedAdminRp,
): void {
    config([
        'app.url' => 'https://portal.koakademy.test',
        'app.admin_host' => 'admin.koakademy.test',
        'app.portal_host' => 'portal.koakademy.test',
        'passkeys.relying_party_id' => $configuredRp,
        'passkeys.allowed_origins' => ['https://portal.koakademy.test'],
    ]);

    $this->getJson('http://admin.koakademy.test/passkeys/login/options')
        ->assertForbidden();

    $this->getJson('https://admin.koakademy.test:8443/passkeys/login/options')
        ->assertForbidden();

    $this->getJson('https://admin.koakademy.test/passkeys/login/options')
        ->assertOk()
        ->assertJsonPath('options.rpId', $expectedAdminRp);

    $this->getJson('https://portal.koakademy.test/passkeys/login/options')
        ->assertOk()
        ->assertJsonPath('options.rpId', $configuredRp);

    $user = User::factory()->create(['role' => UserRole::Admin]);

    $this->actingAs($user, 'web')
        ->getJson('https://admin.koakademy.test/user/passkeys/options')
        ->assertStatus(423);

    $this->postJson('https://admin.koakademy.test/admin/passkeys/confirm-password', ['password' => 'password'])
        ->assertNoContent();

    $this->getJson('https://admin.koakademy.test/user/passkeys/options')
        ->assertOk()
        ->assertJsonPath('options.rp.id', $expectedAdminRp);

    expect(config('passkeys.relying_party_id'))->toBe($configuredRp)
        ->and(config('passkeys.allowed_origins'))->toBe(['https://portal.koakademy.test']);
})->with([
    'portal sibling RP' => ['portal.koakademy.test', 'admin.koakademy.test'],
    'shared parent RP' => ['koakademy.test', 'koakademy.test'],
]);

it('does not allow passkey enrollment while impersonating', function (string $impersonationKey): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);

    $this->actingAs($user, 'web')
        ->withSession([$impersonationKey => $user->getKey()])
        ->postJson(route('admin.passkeys.confirm-password'), ['password' => 'password'])
        ->assertForbidden()
        ->assertSessionMissing(RequireOwnPasskeyEnrollmentConfirmation::SESSION_KEY);

    $this->getJson('/user/passkeys/options')->assertForbidden();
    $this->postJson('/user/passkeys')->assertForbidden();
})->with(['impersonator_id', 'impersonated_by']);

it('rejects an expired confirmation', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);

    $this->actingAs($user, 'web')
        ->postJson(route('admin.passkeys.confirm-password'), ['password' => 'password'])
        ->assertNoContent();

    $this->travel(6)->minutes();

    $this->getJson('/user/passkeys/options')->assertStatus(423);
});

it('requires an account-specific confirmation for passkey enrollment', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $differentUser = User::factory()->create(['role' => UserRole::Admin]);

    $this->actingAs($user, 'web')
        ->withSession(['auth.password_confirmed_at' => now()->unix()])
        ->getJson('/user/passkeys/options')
        ->assertStatus(423);

    $this->withSession([RequireOwnPasskeyEnrollmentConfirmation::SESSION_KEY => [
        'user_id' => (string) $differentUser->getAuthIdentifier(),
        'confirmed_at' => now()->unix(),
    ]])->getJson('/user/passkeys/options')->assertStatus(423);
});
