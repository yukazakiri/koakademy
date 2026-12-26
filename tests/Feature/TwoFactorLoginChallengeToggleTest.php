<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Filament\Auth\MultiFactor\SecurityAwareAppAuthentication;
use App\Filament\Auth\MultiFactor\SecurityAwareEmailAuthentication;
use App\Models\User;
use App\Notifications\FilamentEmailAuthenticationCode;
use App\Services\Auth\PendingMfaChallengeService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

it('requires a two factor challenge when configured credentials are active for login', function (): void {
    $user = User::factory()->create([
        'app_authentication_secret' => 'authenticator-secret',
    ]);

    $response = $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertRedirect(route('two-factor.login'));
    $response->assertSessionHas('auth.2fa.id', $user->id);
    $this->assertGuest();
});

it('renders the two factor challenge page without registered passkeys', function (): void {
    $user = User::factory()->create([
        'app_authentication_secret' => 'authenticator-secret',
    ]);

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('two-factor.login'));

    $this->get(route('two-factor.login'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('auth/two-factor-challenge', false)
            ->where('has_app_auth', true)
            ->where('has_email_auth', false)
            ->where('has_passkeys', false)
        );
});

it('skips two factor login challenges when the security toggle is disabled', function (): void {
    $user = User::factory()->create([
        'app_authentication_secret' => 'authenticator-secret',
        'has_email_authentication' => true,
        'security_two_factor_enabled' => false,
    ]);

    $response = $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertRedirect('/faculty/dashboard');
    $response->assertSessionMissing('auth.2fa.id');
    $this->assertAuthenticatedAs($user);
});

it('disables login challenges without deleting existing two factor credentials', function (): void {
    $user = User::factory()->create([
        'role' => UserRole::Student,
        'app_authentication_secret' => 'authenticator-secret',
        'app_authentication_recovery_codes' => ['first-code', 'second-code'],
        'has_email_authentication' => true,
        'security_two_factor_enabled' => true,
    ]);

    $credentialId = mb_rtrim(strtr(base64_encode('laptop-touch-id-'.$user->id), '+/', '-_'), '=');

    $user->passkeys()->create([
        'name' => 'Laptop Touch ID',
        'credential_id' => $credentialId,
        'credential' => ['publicKeyCredentialId' => $credentialId],
    ]);

    // Pausing 2FA without password confirmation must be rejected
    $this->actingAs($user)
        ->post(route('student.profile.two-factor.login-challenges'), [
            'enabled' => false,
        ])
        ->assertSessionHasErrors('password');

    expect($user->fresh()->security_two_factor_enabled)->toBeTrue();

    $response = $this
        ->actingAs($user)
        ->post(route('student.profile.two-factor.login-challenges'), [
            'enabled' => false,
            'password' => 'password',
        ]);

    $response->assertRedirect();
    $response->assertSessionHas('flash.success', 'Two-factor login challenges disabled.');

    $user->refresh();

    expect($user->security_two_factor_enabled)->toBeFalse()
        ->and($user->app_authentication_secret)->toBe('authenticator-secret')
        ->and($user->app_authentication_recovery_codes)->toBe(['first-code', 'second-code'])
        ->and($user->hasEmailAuthentication())->toBeTrue()
        ->and($user->passkeys()->count())->toBe(1);
});

it('disables Filament app and email multi factor providers when login challenges are paused', function (): void {
    $user = User::factory()->create([
        'app_authentication_secret' => 'authenticator-secret',
        'has_email_authentication' => true,
        'security_two_factor_enabled' => false,
    ]);

    expect(SecurityAwareAppAuthentication::make()->isEnabled($user))->toBeFalse()
        ->and(SecurityAwareEmailAuthentication::make()->isEnabled($user))->toBeFalse();

    $user->forceFill(['security_two_factor_enabled' => true])->save();
    $user->refresh();

    expect(SecurityAwareAppAuthentication::make()->isEnabled($user))->toBeTrue()
        ->and(SecurityAwareEmailAuthentication::make()->isEnabled($user))->toBeTrue();
});

it('verifies portal authenticator challenges with the Filament app authentication provider', function (): void {
    $appAuthentication = SecurityAwareAppAuthentication::make();
    $secret = $appAuthentication->generateSecret();

    $user = User::factory()->create([
        'app_authentication_secret' => $secret,
    ]);

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('two-factor.login'));

    $response = $this->post('/two-factor-challenge', [
        'code' => $appAuthentication->getCurrentCode($user, $secret),
    ]);

    $response->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
});

it('accepts the emailed code for the pending login and prevents reuse', function (): void {
    Notification::fake();
    $user = User::factory()->create([
        'has_email_authentication' => true,
        'security_two_factor_enabled' => true,
    ]);

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    $this->assertGuest();

    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId())
        ->postJson(route('two-factor.send-email'))->assertOk();
    Notification::assertSentTo($user, FilamentEmailAuthenticationCode::class);
    $code = Notification::sent($user, FilamentEmailAuthenticationCode::class)->first()->code;

    $this->withCookie(config('session.cookie'), session()->getId());
    $this->post('/two-factor-challenge', ['code' => $code])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);

    Auth::logout();
    $this->withSession(app(PendingMfaChallengeService::class)->browserPayloadForUser($user));
    $this->post('/two-factor-challenge', ['code' => $code])->assertSessionHasErrors('code');
    $this->assertGuest();
});

it('rejects an incorrect or expired email code', function (bool $expired): void {
    Notification::fake();
    $user = User::factory()->create([
        'has_email_authentication' => true,
        'security_two_factor_enabled' => true,
    ]);

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId())
        ->postJson(route('two-factor.send-email'))->assertOk();
    Notification::assertSentTo($user, FilamentEmailAuthenticationCode::class);
    $code = Notification::sent($user, FilamentEmailAuthenticationCode::class)->first()->code;

    if ($expired) {
        $this->travel(5)->minutes();
    } else {
        $code = $code === '000000' ? '000001' : '000000';
    }

    $this->withCookie(config('session.cookie'), session()->getId())
        ->post('/two-factor-challenge', ['code' => $code])->assertSessionHasErrors('code');
    $this->assertGuest();
})->with(['incorrect' => [false], 'expired' => [true]]);

it('does not accept an email code for a different account or browser session', function (bool $differentUser): void {
    Notification::fake();
    $user = User::factory()->create([
        'has_email_authentication' => true,
        'security_two_factor_enabled' => true,
    ]);
    $otherUser = User::factory()->create([
        'has_email_authentication' => true,
        'security_two_factor_enabled' => true,
    ]);

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId())
        ->postJson(route('two-factor.send-email'))->assertOk();
    Notification::assertSentTo($user, FilamentEmailAuthenticationCode::class);
    $code = Notification::sent($user, FilamentEmailAuthenticationCode::class)->first()->code;

    if ($differentUser) {
        $this->withSession(app(PendingMfaChallengeService::class)->browserPayloadForUser($otherUser));
        session()->save();
    } else {
        session()->regenerate();
        session()->save();
    }

    $this->withCookie(config('session.cookie'), session()->getId())
        ->post('/two-factor-challenge', ['code' => $code])->assertSessionHasErrors('code');
    $this->assertGuest();
})->with(['different user' => [true], 'different session' => [false]]);
