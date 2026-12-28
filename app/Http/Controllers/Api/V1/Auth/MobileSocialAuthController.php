<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Contracts\GoogleIdTokenVerifier;
use App\Http\Controllers\Controller;
use App\Models\ConnectedAccount;
use App\Models\User;
use App\Services\Auth\MobileTokenAuthService;
use App\Services\MobilePasskeySettingsService;
use App\Services\SocialiteProviderService;
use App\Services\StudentOrganizationAssignmentService;
use App\Support\ConfiguresPasskeysForRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

final class MobileSocialAuthController extends Controller
{
    public function __construct(
        private readonly SocialiteProviderService $socialiteProviders,
        private readonly MobileTokenAuthService $mobileAuth,
        private readonly GoogleIdTokenVerifier $googleVerifier,
        private readonly StudentOrganizationAssignmentService $studentOrganizations,
    ) {}

    public static function isValidDesktopLoopbackUrl(string $url): bool
    {
        $trimmed = mb_trim($url);
        if (preg_match('/^http:\/\/127\.0\.0\.1:(\d{4,5})\/callback$/', $trimmed, $matches) !== 1) {
            return false;
        }

        $port = (int) $matches[1];

        return $port >= 1024 && $port <= 65535;
    }

    /**
     * Advertise available mobile authentication methods and enabled Socialite providers.
     */
    public function methods(Request $request, MobilePasskeySettingsService $mobilePasskeys): JsonResponse
    {
        $enabledProviders = collect($this->socialiteProviders->enabledProviders())
            ->map(fn (array $provider): array => [
                'key' => $provider['key'],
                'label' => $provider['label'],
                'redirect_url' => route('social.auth.redirect', [
                    'provider' => $provider['key'],
                    'mobile' => 1,
                ]),
            ])
            ->values()
            ->all();

        $googleClientId = null;
        $googleNativeEnabled = false;
        if ($this->socialiteProviders->isEnabled('google')) {
            $socialConfig = $this->socialiteProviders->config();
            $configuredId = Arr::get($socialConfig, 'google_client_id');
            if (is_string($configuredId) && mb_trim($configuredId) !== '') {
                $googleClientId = mb_trim($configuredId);
            }
            $googleNativeEnabled = (bool) (
                Arr::get($socialConfig, 'google_mobile_native_enabled', false)
                || config('services.google.mobile_native_enabled', false)
            );
        }

        $androidPackage = $request->query('android_package') ?? $request->header('X-KoAkademy-App-Package');
        $androidSha256 = $request->query('android_sha256') ?? $request->header('X-KoAkademy-App-Sha256');
        $appVerified = $mobilePasskeys->isAndroidAppTrusted(
            is_string($androidPackage) ? $androidPackage : null,
            is_string($androidSha256) ? $androidSha256 : null,
        );

        return response()->json([
            'data' => [
                'password_reset' => true,
                'magic_link' => false,
                'email_otp' => false,
                'passkeys' => ConfiguresPasskeysForRequest::isMobilePasskeysEnabled(),
                'passkey_rp_id' => $mobilePasskeys->relyingPartyId($request),
                'passkey_app_verified' => $appVerified,
                'social' => [
                    'google' => $googleClientId !== null ? [
                        'client_id' => $googleClientId,
                        'native_enabled' => $googleNativeEnabled,
                    ] : null,
                    'providers' => $enabledProviders,
                ],
            ],
        ], 200, [
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Redirect mobile clients into the session-backed Socialite OAuth entry route
     * so institutions reuse their existing registered `/auth/{provider}/callback` URL.
     */
    public function redirect(Request $request, string $provider): RedirectResponse
    {
        abort_unless($this->socialiteProviders->isEnabled($provider), 404);

        $params = [
            'provider' => $provider,
            'mobile' => 1,
        ];
        $challenge = $request->query('code_challenge');
        if (is_string($challenge) && preg_match('/^[A-Za-z0-9\-_]{43,128}$/', mb_trim($challenge)) === 1) {
            $params['code_challenge'] = mb_trim($challenge);
            $params['code_challenge_method'] = 'S256';
        }

        $desktopRedirect = $request->query('desktop_redirect');
        if (is_string($desktopRedirect) && self::isValidDesktopLoopbackUrl($desktopRedirect)) {
            $params['desktop_redirect'] = mb_trim($desktopRedirect);
            $desktopState = $request->query('desktop_state');
            if (is_string($desktopState) && preg_match('/^[A-Za-z0-9\-_]{16,128}$/', mb_trim($desktopState)) === 1) {
                $params['desktop_state'] = mb_trim($desktopState);
            }
        }

        return redirect()->to(route('social.auth.redirect', $params));
    }

    /**
     * Exchange a single-use 60-second social callback code for a Sanctum token (or 202 2FA challenge).
     */
    public function exchange(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:256'],
            'code_verifier' => ['nullable', 'string', 'min:43', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        $payload = $this->mobileAuth->consumeSocialExchangeCode(
            (string) $validated['code'],
            isset($validated['code_verifier']) ? (string) $validated['code_verifier'] : null,
        );
        if ($payload === null) {
            return response()->json([
                'error' => true,
                'message' => 'This social sign-in session expired or was already used. Please sign in again.',
                'code' => 'SOCIAL_EXCHANGE_INVALID',
            ], 422);
        }

        $user = User::query()->find($payload['user_id']);
        if (! $user instanceof User) {
            return response()->json([
                'error' => true,
                'message' => 'This social account is no longer linked to a user.',
                'code' => 'SOCIAL_ACCOUNT_NOT_FOUND',
            ], 404);
        }

        return $this->mobileAuth->issueMobileResponse(
            $user,
            (string) ($validated['device_name'] ?? 'KoAkademy Mobile'),
        );
    }

    /**
     * Verify a native Android Credential Manager Google ID token and issue a Sanctum token (or 202 2FA challenge).
     */
    public function google(Request $request): JsonResponse
    {
        abort_unless($this->socialiteProviders->isEnabled('google'), 404, 'Google sign-in is not enabled on this campus.');

        $validated = $request->validate([
            'id_token' => ['required', 'string', 'max:4096'],
            'nonce' => ['nullable', 'string', 'max:256'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        $googleClientId = (string) Arr::get($this->socialiteProviders->config(), 'google_client_id', '');
        $nonce = isset($validated['nonce']) ? mb_trim((string) $validated['nonce']) : '';
        $claims = $nonce !== ''
            ? $this->googleVerifier->verify((string) $validated['id_token'], $googleClientId, $nonce)
            : $this->googleVerifier->verify((string) $validated['id_token'], $googleClientId);

        if ($claims === null) {
            return response()->json([
                'error' => true,
                'message' => 'Google sign-in could not be verified. Please try again.',
                'code' => 'INVALID_GOOGLE_TOKEN',
            ], 401);
        }

        $deviceName = (string) ($validated['device_name'] ?? 'KoAkademy Mobile');
        $email = $claims['email'];
        $providerId = $claims['sub'];

        $connectedAccount = ConnectedAccount::query()
            ->where('provider', 'google')
            ->where('provider_id', $providerId)
            ->first();

        if ($connectedAccount instanceof ConnectedAccount) {
            $user = $connectedAccount->user;

            if (! $user instanceof User) {
                return response()->json([
                    'error' => true,
                    'message' => 'This Google account is no longer linked to a user.',
                    'code' => 'SOCIAL_ACCOUNT_ORPHANED',
                ], 422);
            }

            if ($eligibility = $this->mobileAuth->eligibilityError($user)) {
                return response()->json([
                    'error' => true,
                    'message' => $eligibility['message'],
                    'code' => $eligibility['code'],
                ], $eligibility['status']);
            }

            $this->upsertGoogleAccount($user, $claims);
            $this->syncAvatarIfUnset($user, $claims['picture']);
            $this->studentOrganizations->reconcileExistingStudent($user);

            return $this->mobileAuth->issueMobileResponse($user, $deviceName);
        }

        $emailMatches = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->get();

        if ($emailMatches->count() > 1) {
            return response()->json([
                'error' => true,
                'message' => 'Multiple accounts match this email. Please contact your campus IT or registrar.',
                'code' => 'MULTIPLE_ACCOUNTS_MATCH',
            ], 422);
        }

        $user = $emailMatches->first();
        if (! $user instanceof User) {
            return response()->json([
                'error' => true,
                'message' => "No KoAkademy account matches {$email}. Create an account first or link Google on your web portal.",
                'code' => 'SOCIAL_ACCOUNT_NOT_FOUND',
            ], 422);
        }

        if (! $claims['email_verified']) {
            return response()->json([
                'error' => true,
                'message' => 'This Google email address is not verified. Sign in with your password and link Google from profile settings.',
                'code' => 'SOCIAL_EMAIL_UNVERIFIED',
            ], 422);
        }

        if ($eligibility = $this->mobileAuth->eligibilityError($user)) {
            return response()->json([
                'error' => true,
                'message' => $eligibility['message'],
                'code' => $eligibility['code'],
            ], $eligibility['status']);
        }

        $this->upsertGoogleAccount($user, $claims);
        $this->syncAvatarIfUnset($user, $claims['picture']);
        $this->studentOrganizations->reconcileExistingStudent($user);

        return $this->mobileAuth->issueMobileResponse(
            $user,
            $deviceName,
            'Google is now linked. You can use it to sign in next time.',
        );
    }

    /**
     * @param  array{sub: string, email: string, email_verified: bool, name: ?string, picture: ?string}  $claims
     */
    private function upsertGoogleAccount(User $user, array $claims): void
    {
        $existing = ConnectedAccount::query()
            ->where('provider', 'google')
            ->where('provider_id', $claims['sub'])
            ->first();

        ConnectedAccount::query()->updateOrCreate(
            [
                'provider' => 'google',
                'provider_id' => $claims['sub'],
            ],
            [
                'user_id' => $user->id,
                'name' => $claims['name'] ?? $existing?->name ?? $user->name,
                'email' => $claims['email'],
                'avatar_path' => $claims['picture'] ?? $existing?->avatar_path,
                // Preserve any existing OAuth access token (e.g. Calendar integration) if already linked.
                'token' => $existing?->token ?? '',
            ],
        );
    }

    private function syncAvatarIfUnset(User $user, ?string $pictureUrl): void
    {
        if (! filled($pictureUrl)) {
            return;
        }

        // Preserve any custom uploaded profile photo stored under /storage/avatars/
        if (is_string($user->avatar_url) && str_contains($user->avatar_url, 'avatars/')) {
            return;
        }

        $user->forceFill(['avatar_url' => $pictureUrl])->save();
    }
}
