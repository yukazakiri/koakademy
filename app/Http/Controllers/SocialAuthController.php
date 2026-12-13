<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Controllers\Api\V1\Auth\MobileSocialAuthController;
use App\Models\ConnectedAccount;
use App\Models\User;
use App\Services\Auth\MobileTokenAuthService;
use App\Services\Auth\PendingSocialSignupService;
use App\Services\SocialiteProviderService;
use App\Services\StudentOrganizationAssignmentService;
use App\Services\UserSecurityActivityService;
use Exception;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\Response;

final class SocialAuthController extends Controller
{
    private const string MOBILE_AUTH_SESSION_KEY = 'mobile_social_auth';

    public function __construct(
        private readonly SocialiteProviderService $socialiteProviders,
        private readonly StudentOrganizationAssignmentService $studentOrganizations,
        private readonly PendingSocialSignupService $pendingSocialSignup,
        private readonly MobileTokenAuthService $mobileAuth,
    ) {}

    public function redirect(Request $request, string $provider): RedirectResponse
    {
        abort_unless($this->socialiteProviders->isEnabled($provider), 404);

        if ($request->boolean('mobile')) {
            $server = mb_rtrim($request->getSchemeAndHttpHost() ?: (string) config('app.url'), '/');
            $rawChallenge = $request->query('code_challenge');
            $method = mb_strtoupper((string) $request->query('code_challenge_method', 'S256'));
            $codeChallenge = (
                is_string($rawChallenge)
                && $method === 'S256'
                && preg_match('/^[A-Za-z0-9\-_]{43,128}$/', mb_trim($rawChallenge)) === 1
            ) ? mb_trim($rawChallenge) : null;

            $rawDesktopRedirect = $request->query('desktop_redirect');
            $desktopRedirect = is_string($rawDesktopRedirect) && MobileSocialAuthController::isValidDesktopLoopbackUrl($rawDesktopRedirect)
                ? mb_trim($rawDesktopRedirect)
                : null;

            $rawDesktopState = $request->query('desktop_state');
            $desktopState = (
                $desktopRedirect !== null
                && is_string($rawDesktopState)
                && preg_match('/^[A-Za-z0-9\-_]{16,128}$/', mb_trim($rawDesktopState)) === 1
            ) ? mb_trim($rawDesktopState) : null;

            $request->session()->put(self::MOBILE_AUTH_SESSION_KEY, [
                'started_at' => now()->timestamp,
                'server' => $server,
                'code_challenge' => $codeChallenge,
                'desktop_redirect' => $desktopRedirect,
                'desktop_state' => $desktopState,
            ]);
            $request->session()->save();
        } else {
            $request->session()->forget(self::MOBILE_AUTH_SESSION_KEY);
        }

        return $this->driver($provider)->redirect();
    }

    public function callback(Request $request, string $provider): Response
    {
        abort_unless($this->socialiteProviders->isEnabled($provider), 404);

        $mobileAuth = $request->session()->pull(self::MOBILE_AUTH_SESSION_KEY);
        $isMobile = is_array($mobileAuth)
            && (now()->timestamp - (int) ($mobileAuth['started_at'] ?? 0)) <= 600;
        $mobileServer = is_string($mobileAuth['server'] ?? null) && $mobileAuth['server'] !== ''
            ? $mobileAuth['server']
            : mb_rtrim($request->getSchemeAndHttpHost() ?: (string) config('app.url'), '/');
        $mobileCodeChallenge = is_string($mobileAuth['code_challenge'] ?? null) && $mobileAuth['code_challenge'] !== ''
            ? $mobileAuth['code_challenge']
            : null;
        $desktopRedirect = is_string($mobileAuth['desktop_redirect'] ?? null)
            && MobileSocialAuthController::isValidDesktopLoopbackUrl($mobileAuth['desktop_redirect'])
            ? $mobileAuth['desktop_redirect']
            : null;
        $desktopState = is_string($mobileAuth['desktop_state'] ?? null) && $mobileAuth['desktop_state'] !== ''
            ? $mobileAuth['desktop_state']
            : null;

        try {
            $socialUser = $this->driver($provider)->user();
            $email = $socialUser->getEmail();

            if (! filled($email)) {
                $message = ucfirst($provider).' did not provide an email address.';

                return $isMobile
                    ? $this->mobileErrorRedirect($mobileServer, $provider, $message, $desktopRedirect, $desktopState)
                    : redirect('/login')->withErrors(['email' => $message]);
            }

            $email = mb_strtolower(mb_trim($email));

            $connectedAccount = ConnectedAccount::query()
                ->where('provider', $provider)
                ->where('provider_id', $socialUser->getId())
                ->first();

            if ($connectedAccount instanceof ConnectedAccount) {
                $user = $connectedAccount->user;

                if (! $user instanceof User) {
                    $message = 'This social account is no longer linked to a user.';

                    return $isMobile
                        ? $this->mobileErrorRedirect($mobileServer, $provider, $message, $desktopRedirect, $desktopState)
                        : redirect('/login')->withErrors(['email' => $message]);
                }

                if ($isMobile && ($eligibility = $this->mobileAuth->eligibilityError($user)) !== null) {
                    return $this->mobileErrorRedirect($mobileServer, $provider, $eligibility['message'], $desktopRedirect, $desktopState);
                }

                $this->storeConnectedAccount($user, $provider, $socialUser);
                if ($provider === 'google') {
                    $this->syncAvatar($user, $socialUser);
                }
                $this->studentOrganizations->reconcileExistingStudent($user);

                return $isMobile
                    ? $this->mobileSuccessRedirect($user, $mobileServer, $provider, $mobileCodeChallenge, $desktopRedirect, $desktopState)
                    : $this->completeLogin($request, $user);
            }

            $emailMatches = User::query()
                ->whereRaw('LOWER(email) = ?', [$email])
                ->get();

            if ($emailMatches->count() > 1) {
                $message = 'Multiple accounts match this email. Please contact support.';

                return $isMobile
                    ? $this->mobileErrorRedirect($mobileServer, $provider, $message, $desktopRedirect, $desktopState)
                    : redirect('/login')->withErrors(['email' => $message]);
            }

            $user = $emailMatches->first();

            if ($user instanceof User) {
                if (! $this->hasVerifiedProviderEmail($provider, $socialUser)) {
                    $message = 'This '.ucfirst($provider).' email address is not verified. Please sign in with your password and link '.ucfirst($provider).' from your profile settings.';

                    return $isMobile
                        ? $this->mobileErrorRedirect($mobileServer, $provider, $message, $desktopRedirect, $desktopState)
                        : redirect('/login')->withErrors(['email' => $message]);
                }

                if ($isMobile && ($eligibility = $this->mobileAuth->eligibilityError($user)) !== null) {
                    return $this->mobileErrorRedirect($mobileServer, $provider, $eligibility['message'], $desktopRedirect, $desktopState);
                }

                $this->storeConnectedAccount($user, $provider, $socialUser);
                $this->syncAvatar($user, $socialUser);
                $this->studentOrganizations->reconcileExistingStudent($user);

                return $isMobile
                    ? $this->mobileSuccessRedirect($user, $mobileServer, $provider, $mobileCodeChallenge, $desktopRedirect, $desktopState)
                    : $this->completeLogin(
                        $request,
                        $user,
                        ucfirst($provider).' is now linked. You can use it to sign in next time.',
                    );
            }

            if ($isMobile) {
                return $this->mobileErrorRedirect(
                    $mobileServer,
                    $provider,
                    "No KoAkademy account matches {$email}. Create an account first or link ".ucfirst($provider).' from your campus web portal.',
                    $desktopRedirect,
                    $desktopState,
                );
            }

            $this->pendingSocialSignup->store(
                request: $request,
                provider: $provider,
                socialUser: $socialUser,
                normalizedEmail: $email,
                emailVerified: $this->hasVerifiedProviderEmail($provider, $socialUser),
                expiresAt: $this->expiresAt($socialUser),
            );

            return redirect('/signup')->with('status', 'Finish creating your account to link '.ucfirst($provider).'.');
        } catch (Exception $e) {
            Log::error(ucfirst($provider).' OAuth login error: '.$e->getMessage());

            $message = 'Failed to sign in with '.ucfirst($provider).'.';

            return $isMobile
                ? $this->mobileErrorRedirect($mobileServer, $provider, $message, $desktopRedirect, $desktopState)
                : redirect('/login')->withErrors(['email' => $message]);
        }
    }

    public function connect(string $provider): RedirectResponse
    {
        abort_unless($this->socialiteProviders->isEnabled($provider), 404);

        return $this->driver($provider, true)->redirect();
    }

    public function connectCallback(string $provider): RedirectResponse
    {
        abort_unless($this->socialiteProviders->isEnabled($provider), 404);

        try {
            $socialUser = $this->driver($provider, true)->user();
            $user = Auth::user();

            abort_unless($user instanceof User, 403);

            $existingAccount = ConnectedAccount::query()
                ->where('provider', $provider)
                ->where('provider_id', $socialUser->getId())
                ->first();

            if ($existingAccount instanceof ConnectedAccount && (int) $existingAccount->user_id !== (int) $user->id) {
                return redirect('/profile')->withErrors([
                    'socialite' => 'That '.ucfirst($provider).' account is already linked to another user.',
                ]);
            }

            $this->storeConnectedAccount($user, $provider, $socialUser);
            app(UserSecurityActivityService::class)->record($user, 'social_account_connected', 'success', reason: $provider);

            if ($provider === 'google') {
                $this->syncAvatar($user, $socialUser);
            }

            return redirect('/profile')->with('status', ucfirst($provider).' connected successfully.');
        } catch (Exception $e) {
            Log::error(ucfirst($provider).' OAuth connect error: '.$e->getMessage());

            return redirect('/profile')->withErrors([
                'socialite' => 'Failed to connect '.ucfirst($provider).'.',
            ]);
        }
    }

    public function disconnect(Request $request, string $provider): RedirectResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $query = ConnectedAccount::query()
            ->where('user_id', $user->id)
            ->where('provider', $provider);

        if ($provider === 'google' && $request->filled('account_id')) {
            $query->whereKey($request->integer('account_id'));
        }

        $deleted = $query->delete();
        if ($deleted > 0) {
            app(UserSecurityActivityService::class)->record($user, 'social_account_disconnected', 'success', reason: $provider);
        }

        return redirect('/profile')->with('status', ucfirst($provider).' disconnected.');
    }

    public function storeConnectedAccount(User $user, string $provider, SocialiteUser $socialUser): ConnectedAccount
    {
        return ConnectedAccount::query()->updateOrCreate(
            [
                'provider' => $provider,
                'provider_id' => (string) $socialUser->getId(),
            ],
            [
                'user_id' => $user->id,
                'name' => $socialUser->getName(),
                'nickname' => $socialUser->getNickname(),
                'email' => $socialUser->getEmail(),
                'avatar_path' => $socialUser->getAvatar(),
                'token' => (string) ($socialUser->token ?? ''),
                'secret' => $socialUser->tokenSecret ?? null,
                'refresh_token' => $socialUser->refreshToken ?? null,
                'expires_at' => $this->expiresAt($socialUser),
            ]
        );
    }

    private function driver(string $provider, bool $forConnection = false): mixed
    {
        $this->socialiteProviders->applyRuntimeConfig(
            $provider,
            $forConnection ? url("/integrations/{$provider}/callback") : null,
        );

        $driver = Socialite::driver($provider);

        if ($provider === 'google') {
            $driver->with(['prompt' => 'select_account']);

            if ($forConnection) {
                $driver
                    ->scopes(['https://www.googleapis.com/auth/calendar'])
                    ->with(['access_type' => 'offline', 'prompt' => 'consent select_account']);
            }
        }

        return $driver;
    }

    private function syncAvatar(User $user, SocialiteUser $socialUser): void
    {
        $avatar = $socialUser->getAvatar();

        if (! filled($avatar)) {
            return;
        }

        // Preserve any custom uploaded profile photo stored under /storage/avatars/
        if (is_string($user->avatar_url) && str_contains($user->avatar_url, 'avatars/')) {
            return;
        }

        $user->forceFill(['avatar_url' => $avatar])->save();
    }

    private function mobileSuccessRedirect(
        User $user,
        string $serverUrl,
        string $provider,
        ?string $codeChallenge = null,
        ?string $desktopRedirect = null,
        ?string $desktopState = null,
    ): Response {
        if ($user->fresh()?->suspended_at !== null) {
            return $this->mobileErrorRedirect($serverUrl, $provider, 'Account access is unavailable.', $desktopRedirect, $desktopState);
        }

        if (! $this->mobileAuth->canUseMobile($user)) {
            return $this->mobileErrorRedirect(
                $serverUrl,
                $provider,
                'This application is available to Student, Faculty, and Admin accounts only.',
                $desktopRedirect,
                $desktopState,
            );
        }

        $code = $this->mobileAuth->issueSocialExchangeCode($user, $provider, $codeChallenge);

        if ($desktopRedirect !== null) {
            $query = http_build_query(array_filter([
                'code' => $code,
                'provider' => $provider,
                'state' => $desktopState,
            ], static fn (?string $value): bool => $value !== null && $value !== ''));

            return redirect()->away("{$desktopRedirect}?{$query}", 302, [
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]);
        }

        $deepLink = 'koakademy://auth/social?code='.rawurlencode($code)
            .'&provider='.rawurlencode($provider)
            .'&server='.rawurlencode($serverUrl);

        return $this->mobileDeepLinkHandoffResponse(
            deepLink: $deepLink,
            title: 'Returning to KoAkademy…',
            subtitle: 'Sign-in with '.ucfirst($provider).' succeeded. Tap below if the app did not open automatically.',
            buttonLabel: 'Open KoAkademy',
            isError: false,
        );
    }

    private function mobileErrorRedirect(
        string $serverUrl,
        string $provider,
        string $message,
        ?string $desktopRedirect = null,
        ?string $desktopState = null,
    ): Response {
        if ($desktopRedirect !== null) {
            $query = http_build_query(array_filter([
                'error' => $message,
                'provider' => $provider,
                'state' => $desktopState,
            ], static fn (?string $value): bool => $value !== null && $value !== ''));

            return redirect()->away("{$desktopRedirect}?{$query}", 302, [
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]);
        }

        $deepLink = 'koakademy://auth/social?error='.rawurlencode($message)
            .'&provider='.rawurlencode($provider)
            .'&server='.rawurlencode($serverUrl);

        return $this->mobileDeepLinkHandoffResponse(
            deepLink: $deepLink,
            title: 'Could not finish sign-in',
            subtitle: $message,
            buttonLabel: 'Return to KoAkademy',
            isError: true,
        );
    }

    /**
     * Render a self-contained HTML handoff page that immediately invokes the `koakademy://` deep link
     * and provides a 1-tap fallback button for strict Android browsers (Chrome Custom Tabs, Brave,
     * Samsung Internet, Firefox) that require a user gesture for custom-scheme navigation.
     */
    private function mobileDeepLinkHandoffResponse(
        string $deepLink,
        string $title,
        string $subtitle,
        string $buttonLabel,
        bool $isError,
    ): HttpResponse {
        $safeHref = htmlspecialchars($deepLink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeSubtitle = htmlspecialchars($subtitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeButton = htmlspecialchars($buttonLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $jsLink = json_encode($deepLink, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $accent = $isError ? '#BA1A1A' : '#3B5BDB';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta http-equiv="refresh" content="0;url={$safeHref}">
    <title>{$safeTitle}</title>
    <style>
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#0f172a;color:#f8fafc;}
        .card{max-width:400px;width:100%;background:#1e293b;border-radius:24px;padding:28px 24px;text-align:center;box-shadow:0 20px 45px rgba(0,0,0,.35);}
        h1{margin:0 0 10px;font-size:20px;line-height:1.3;}
        p{margin:0 0 22px;font-size:14px;line-height:1.5;color:#cbd5e1;}
        a.btn{display:inline-block;padding:13px 24px;border-radius:999px;background:{$accent};color:#ffffff;text-decoration:none;font-weight:600;font-size:15px;}
    </style>
</head>
<body>
    <main class="card">
        <h1>{$safeTitle}</h1>
        <p>{$safeSubtitle}</p>
        <a id="open-app" class="btn" href="{$safeHref}">{$safeButton}</a>
    </main>
    <script>
        (function(){
            var target = {$jsLink};
            try { window.location.replace(target); } catch (e) {}
            setTimeout(function(){ try { window.location.href = target; } catch (e) {} }, 250);
        })();
    </script>
</body>
</html>
HTML;

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Mobile-Deep-Link' => $deepLink,
        ]);
    }

    private function completeLogin(Request $request, User $user, ?string $status = null): RedirectResponse
    {
        Auth::login($user);
        $request->session()->regenerate();

        if ($user->requiresTwoFactorChallenge()) {
            Auth::logout();
            $request->session()->put('auth.2fa.id', $user->id);
            $request->session()->put('auth.2fa.remember', false);

            return redirect()->route('two-factor.login');
        }

        $redirect = redirect()->intended($this->redirectForUser($user));

        return $status !== null ? $redirect->with('status', $status) : $redirect;
    }

    private function hasVerifiedProviderEmail(string $provider, SocialiteUser $socialUser): bool
    {
        $raw = method_exists($socialUser, 'getRaw')
            ? $socialUser->getRaw()
            : (property_exists($socialUser, 'user') && is_array($socialUser->user) ? $socialUser->user : []);

        if (! is_array($raw)) {
            return false;
        }

        if ($provider === 'google') {
            return ($raw['email_verified'] ?? $raw['verified_email'] ?? false) === true;
        }

        return ($raw['email_verified'] ?? false) === true;
    }

    private function redirectForUser(User $user): string
    {
        if ($user->role === UserRole::User) {
            return '/dashboard';
        }

        return $user->homeUrl();
    }

    private function expiresAt(SocialiteUser $socialUser): ?\Illuminate\Support\Carbon
    {
        $expiresIn = $socialUser->expiresIn ?? null;

        return is_numeric($expiresIn) ? now()->addSeconds((int) $expiresIn) : null;
    }
}
