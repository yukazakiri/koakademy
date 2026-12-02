<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;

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
            $request->session()->put(self::MOBILE_AUTH_SESSION_KEY, [
                'started_at' => now()->timestamp,
                'server' => $server,
            ]);
        } else {
            $request->session()->forget(self::MOBILE_AUTH_SESSION_KEY);
        }

        return $this->driver($provider)->redirect();
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        abort_unless($this->socialiteProviders->isEnabled($provider), 404);

        $mobileAuth = $request->session()->pull(self::MOBILE_AUTH_SESSION_KEY);
        $isMobile = is_array($mobileAuth)
            && (now()->timestamp - (int) ($mobileAuth['started_at'] ?? 0)) <= 600;
        $mobileServer = is_string($mobileAuth['server'] ?? null) && $mobileAuth['server'] !== ''
            ? $mobileAuth['server']
            : mb_rtrim($request->getSchemeAndHttpHost() ?: (string) config('app.url'), '/');

        try {
            $socialUser = $this->driver($provider)->user();
            $email = $socialUser->getEmail();

            if (! filled($email)) {
                $message = ucfirst($provider).' did not provide an email address.';

                return $isMobile
                    ? $this->mobileErrorRedirect($mobileServer, $provider, $message)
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
                        ? $this->mobileErrorRedirect($mobileServer, $provider, $message)
                        : redirect('/login')->withErrors(['email' => $message]);
                }

                if ($isMobile && ($eligibility = $this->mobileAuth->eligibilityError($user)) !== null) {
                    return $this->mobileErrorRedirect($mobileServer, $provider, $eligibility['message']);
                }

                $this->storeConnectedAccount($user, $provider, $socialUser);
                if ($provider === 'google') {
                    $this->syncAvatar($user, $socialUser);
                }
                $this->studentOrganizations->reconcileExistingStudent($user);

                return $isMobile
                    ? $this->mobileSuccessRedirect($user, $mobileServer, $provider)
                    : $this->completeLogin($request, $user);
            }

            $emailMatches = User::query()
                ->whereRaw('LOWER(email) = ?', [$email])
                ->get();

            if ($emailMatches->count() > 1) {
                $message = 'Multiple accounts match this email. Please contact support.';

                return $isMobile
                    ? $this->mobileErrorRedirect($mobileServer, $provider, $message)
                    : redirect('/login')->withErrors(['email' => $message]);
            }

            $user = $emailMatches->first();

            if ($user instanceof User) {
                if (! $this->hasVerifiedProviderEmail($provider, $socialUser)) {
                    $message = 'This '.ucfirst($provider).' email address is not verified. Please sign in with your password and link '.ucfirst($provider).' from your profile settings.';

                    return $isMobile
                        ? $this->mobileErrorRedirect($mobileServer, $provider, $message)
                        : redirect('/login')->withErrors(['email' => $message]);
                }

                if ($isMobile && ($eligibility = $this->mobileAuth->eligibilityError($user)) !== null) {
                    return $this->mobileErrorRedirect($mobileServer, $provider, $eligibility['message']);
                }

                $this->storeConnectedAccount($user, $provider, $socialUser);
                $this->syncAvatar($user, $socialUser);
                $this->studentOrganizations->reconcileExistingStudent($user);

                return $isMobile
                    ? $this->mobileSuccessRedirect($user, $mobileServer, $provider)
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
                ? $this->mobileErrorRedirect($mobileServer, $provider, $message)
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

    private function mobileSuccessRedirect(User $user, string $serverUrl, string $provider): RedirectResponse
    {
        if ($user->fresh()?->suspended_at !== null) {
            return $this->mobileErrorRedirect($serverUrl, $provider, 'Account access is unavailable.');
        }

        if (! $this->mobileAuth->canUseMobile($user)) {
            return $this->mobileErrorRedirect(
                $serverUrl,
                $provider,
                'This mobile application is available to Student, Faculty, and Admin accounts only.',
            );
        }

        $code = $this->mobileAuth->issueSocialExchangeCode($user, $provider);

        return redirect()->away(
            'koakademy://auth/social?code='.rawurlencode($code)
            .'&provider='.rawurlencode($provider)
            .'&server='.rawurlencode($serverUrl),
        );
    }

    private function mobileErrorRedirect(string $serverUrl, string $provider, string $message): RedirectResponse
    {
        return redirect()->away(
            'koakademy://auth/social?error='.rawurlencode($message)
            .'&provider='.rawurlencode($provider)
            .'&server='.rawurlencode($serverUrl),
        );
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
