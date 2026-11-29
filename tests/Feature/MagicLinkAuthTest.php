<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use App\Notifications\FilamentEmailAuthenticationCode;
use App\Notifications\MagicLoginLinkNotification;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

beforeEach(function (): void {
    School::factory()->create();
});

it('displays the magic link request page', function (): void {
    $response = $this->get(route('magic-link.request'));

    $response->assertOk();
});

it('dispatches a magic login notification for an existing user', function (): void {
    Notification::fake();

    /** @var User $user */
    $user = User::factory()->create([
        'email' => 'student.magic@school.edu',
    ]);

    $response = $this->from(route('login'))->post(route('magic-link.send'), [
        'email' => 'student.magic@school.edu',
        'remember' => true,
    ]);

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('status');

    Notification::assertSentTo(
        $user,
        MagicLoginLinkNotification::class,
        function (MagicLoginLinkNotification $notification): bool {
            return str_contains($notification->url, 'magic-link/verify');
        }
    );
});

it('returns generic confirmation without sending mail when email does not exist', function (): void {
    Notification::fake();

    $response = $this->from(route('login'))->post(route('magic-link.send'), [
        'email' => 'nonexistent@school.edu',
    ]);

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('status');

    Notification::assertNothingSent();
});

it('authenticates a user with a valid signed magic link and enforces single-use replay protection', function (): void {
    /** @var User $user */
    $user = User::factory()->create([
        'email' => 'verify.magic@school.edu',
    ]);

    $token = Str::random(40);
    Cache::put("magic_link:{$user->id}:{$token}", true, now()->addMinutes(15));

    $signedUrl = URL::temporarySignedRoute(
        'magic-link.verify',
        now()->addMinutes(15),
        [
            'user' => $user->id,
            'token' => $token,
            'remember' => 1,
        ]
    );

    // First GET visit: renders confirmation page WITHOUT consuming the token (scanner-safe)
    $previewResponse = $this->get($signedUrl);
    $previewResponse->assertOk();
    $this->assertGuest();
    expect(Cache::has("magic_link:{$user->id}:{$token}"))->toBeTrue();

    $consumeUrl = $previewResponse->inertiaProps('consumeUrl');
    expect($consumeUrl)->toBeString()->toContain('/magic-link/verify/');

    // POST confirmation: successfully logs in and consumes the single-use token
    $firstResponse = $this->post($consumeUrl);

    $firstResponse->assertRedirect();
    $this->assertAuthenticatedAs($user);
    expect(Cache::has("magic_link:{$user->id}:{$token}"))->toBeFalse();

    // Log out to test replay attempt
    Auth::logout();
    $this->assertGuest();

    // Second GET and POST visits: token already consumed, replay rejected
    $replayGet = $this->get($signedUrl);
    $replayGet->assertRedirect(route('login'));
    $replayGet->assertSessionHasErrors('email');

    $replayPost = $this->post($consumeUrl);
    $replayPost->assertRedirect(route('login'));
    $replayPost->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('rejects an invalid or tampered signature on magic link verification', function (): void {
    /** @var User $user */
    $user = User::factory()->create();

    $token = Str::random(40);
    Cache::put("magic_link:{$user->id}:{$token}", true, now()->addMinutes(15));

    $tamperedUrl = route('magic-link.verify', [
        'user' => $user->id,
        'token' => $token,
        'signature' => 'invalid-hmac-signature',
    ]);

    $response = $this->get($tamperedUrl);

    $response->assertRedirect(route('login'));
    $response->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('completes a magic link login with an email two factor challenge', function (): void {
    Notification::fake();
    $user = User::factory()->create([
        'has_email_authentication' => true,
        'security_two_factor_enabled' => true,
    ]);

    $this->post(route('magic-link.send'), ['email' => $user->email])->assertRedirect();
    Notification::assertSentTo($user, MagicLoginLinkNotification::class);
    $url = Notification::sent($user, MagicLoginLinkNotification::class)->first()->url;

    $preview = $this->get($url)->assertOk();
    $this->post($preview->inertiaProps('consumeUrl'))
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHas('auth.2fa.id', $user->id);
    $this->assertGuest();

    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId())
        ->postJson(route('two-factor.send-email'))->assertOk();
    Notification::assertSentTo($user, FilamentEmailAuthenticationCode::class);
    $code = Notification::sent($user, FilamentEmailAuthenticationCode::class)->first()->code;
    $this->withCookie(config('session.cookie'), session()->getId())
        ->post('/two-factor-challenge', ['code' => $code])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
});

it('rejects a magic link already claimed by another request', function (): void {
    $user = User::factory()->create();
    $token = Str::random(40);
    $key = "magic_link:{$user->id}:{$token}";
    Cache::put($key, true, now()->addMinutes(15));
    $url = URL::temporarySignedRoute('magic-link.consume', now()->addMinutes(5), [
        'user' => $user->id,
        'token' => $token,
    ]);

    Cache::put("{$key}:consumed", true, now()->addMinutes(16));

    $previewUrl = URL::temporarySignedRoute('magic-link.verify', now()->addMinutes(5), [
        'user' => $user->id,
        'token' => $token,
    ]);
    $this->get($previewUrl)->assertRedirect(route('login'))->assertSessionHasErrors('email');
    $this->post($url)->assertRedirect(route('login'))->assertSessionHasErrors('email');
    $this->assertGuest();
    expect(Cache::has($key))->toBeTrue();
});

it('rejects expired magic links without consuming the token', function (): void {
    $user = User::factory()->create();
    $token = Str::random(40);
    $key = "magic_link:{$user->id}:{$token}";
    Cache::put($key, true, now()->addMinutes(15));
    $url = URL::temporarySignedRoute('magic-link.verify', now()->subMinute(), [
        'user' => $user->id,
        'token' => $token,
    ]);

    $this->get($url)->assertRedirect(route('login'))->assertSessionHasErrors('email');
    $this->assertGuest();
    expect(Cache::has($key))->toBeTrue();
});

it('accepts https magic links through a trusted proxy but not a spoofed proxy', function (): void {
    $user = User::factory()->create();
    $token = Str::random(40);
    Cache::put("magic_link:{$user->id}:{$token}", true, now()->addMinutes(15));
    URL::forceScheme('https');
    $url = URL::temporarySignedRoute('magic-link.verify', now()->addMinutes(15), [
        'user' => $user->id,
        'token' => $token,
    ]);
    $httpUrl = preg_replace('/^https:/', 'http:', $url);
    TrustProxies::at(['10.0.1.4']);

    try {
        $headers = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => '443'];
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.5'])
            ->withHeaders($headers)
            ->get($httpUrl)
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $preview = $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.4'])
            ->withHeaders($headers)
            ->get($httpUrl)
            ->assertOk();
        expect($preview->inertiaProps('consumeUrl'))->toStartWith('https://');

        $consumeHttpUrl = preg_replace('/^https:/', 'http:', $preview->inertiaProps('consumeUrl'));
        $this->post($consumeHttpUrl)->assertRedirect();
        $this->assertAuthenticatedAs($user);
    } finally {
        TrustProxies::flushState();
        URL::forceScheme(null);
    }
});

it('accepts an https magic link forwarded by Cloudflare through the trusted proxy', function (): void {
    $user = User::factory()->create();
    $token = Str::random(40);
    Cache::put("magic_link:{$user->id}:{$token}", true, now()->addMinutes(15));
    URL::forceScheme('https');
    $url = URL::temporarySignedRoute('magic-link.verify', now()->addMinutes(15), [
        'user' => $user->id,
        'token' => $token,
    ]);
    $httpUrl = preg_replace('/^https:/', 'http:', $url);
    TrustProxies::at(['10.0.1.7']);

    try {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.7'])
            ->withHeaders([
                'X-Forwarded-Proto' => 'http',
                'X-Forwarded-Port' => '80',
                'X-Forwarded-For' => '172.64.213.12',
                'CF-Visitor' => '{"scheme":"https"}',
                'CF-Connecting-IP' => '203.0.113.42',
            ])
            ->get($httpUrl)
            ->assertOk();
    } finally {
        TrustProxies::flushState();
        URL::forceScheme(null);
    }
});
