<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Filament\Auth\MultiFactor\SecurityAwareAppAuthentication;
use App\Filament\Auth\MultiFactor\SecurityAwareEmailAuthentication;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use App\Notifications\FilamentEmailAuthenticationCode;
use App\Services\OnlineUserPresenceService;
use App\Services\UserSecurityActivityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\NewAccessToken;

final class MobileTokenAuthService
{
    public const string CHALLENGE_PREFIX = PendingMfaChallengeService::MOBILE_CHALLENGE_PREFIX;

    public const string CHALLENGE_CODE_SUFFIX = ':code';

    public const string CHALLENGE_PASSKEY_OPTIONS_SUFFIX = ':passkey-options';

    public const string SOCIAL_EXCHANGE_PREFIX = 'mobile-api-social-exchange:';

    public function __construct(
        private readonly SecurityAwareAppAuthentication $appAuthentication,
        private readonly SecurityAwareEmailAuthentication $emailAuthentication,
        private readonly PendingMfaChallengeService $pendingMfa,
    ) {}

    public function canUseMobile(User $user): bool
    {
        return $user->isStudentRole()
            || $user->isFaculty()
            || ($user->role?->canAccessAdminPortal() ?? false);
    }

    /**
     * Validate whether a user is allowed to authenticate into the mobile app before mutating linked accounts.
     *
     * @return array{status: int, code: string, message: string}|null
     */
    public function eligibilityError(User $user): ?array
    {
        if ($user->fresh()?->suspended_at !== null) {
            return [
                'status' => 403,
                'code' => 'ACCOUNT_SUSPENDED',
                'message' => 'Account access is unavailable.',
            ];
        }

        if (! $this->canUseMobile($user)) {
            return [
                'status' => 403,
                'code' => 'MOBILE_ROLE_UNSUPPORTED',
                'message' => 'This mobile application is available to Student, Faculty, and Admin accounts only.',
            ];
        }

        return null;
    }

    /**
     * Complete a mobile sign-in by enforcing account eligibility and 2FA before issuing a Sanctum token.
     */
    public function issueMobileResponse(User $user, string $deviceName, ?string $statusMessage = null): JsonResponse
    {
        if ($eligibility = $this->eligibilityError($user)) {
            if ($eligibility['code'] === 'ACCOUNT_SUSPENDED') {
                abort(403, $eligibility['message']);
            }

            return response()->json([
                'error' => true,
                'message' => $eligibility['message'],
                'code' => $eligibility['code'],
            ], $eligibility['status']);
        }

        if ($user->requiresTwoFactorChallenge()) {
            return $this->twoFactorChallengeResponse($user, $deviceName);
        }

        return $this->tokenResponse($user, $deviceName, $statusMessage);
    }

    /**
     * Issue a scoped Sanctum personal access token and build the mobile authentication response.
     */
    public function tokenResponse(User $user, string $deviceName, ?string $statusMessage = null): JsonResponse
    {
        abort_if($user->fresh()?->suspended_at !== null, 403, 'Account access is unavailable.');

        $token = $this->issueToken($user, $deviceName);

        return $this->buildTokenResponse($user, $token, $statusMessage);
    }

    /**
     * Mint a scoped Sanctum personal access token for an already-verified user.
     * Callers holding a database row lock should invoke this inside the transaction
     * so token creation cannot race with revocation.
     */
    public function issueToken(User $user, string $deviceName): NewAccessToken
    {
        $cleanDevice = mb_trim($deviceName);

        return $user->createToken(
            $cleanDevice !== '' ? $cleanDevice : 'KoAkademy Mobile',
            [config('api.abilities.read'), config('api.abilities.write')],
            now()->addMinutes((int) config('sanctum.expiration')),
        );
    }

    public function buildTokenResponse(User $user, NewAccessToken $token, ?string $statusMessage = null): JsonResponse
    {
        app(UserSecurityActivityService::class)->signedIn($user, 'sanctum');
        app(OnlineUserPresenceService::class)->recordFromApiRequest((int) $user->id, request());

        return response()->json([
            'message' => $statusMessage ?? 'Authenticated successfully.',
            'data' => [
                'token' => $token->plainTextToken,
                'token_type' => 'Bearer',
                'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
                'user' => new UserResource($user),
            ],
        ]);
    }

    /**
     * Issue a short-lived, single-use exchange code returned via deep link after browser/Custom Tab OAuth.
     * When a PKCE S256 `code_challenge` is supplied by the mobile app, it is bound to the exchange code
     * so an intercepted custom-scheme redirect cannot be redeemed without the app's private `code_verifier`.
     */
    public function issueSocialExchangeCode(User $user, string $provider, ?string $codeChallenge = null): string
    {
        $code = Str::random(64);
        $cleanChallenge = $codeChallenge !== null ? mb_trim($codeChallenge) : '';

        Cache::put(
            self::SOCIAL_EXCHANGE_PREFIX.hash('sha256', $code),
            [
                'user_id' => $user->id,
                'provider' => $provider,
                'code_challenge' => $cleanChallenge !== '' ? $cleanChallenge : null,
            ],
            now()->addSeconds(60),
        );

        return $code;
    }

    /**
     * Atomically consume a single-use social exchange code and verify any bound PKCE S256 verifier.
     *
     * @return array{user_id: int, provider: string}|null
     */
    public function consumeSocialExchangeCode(string $code, ?string $codeVerifier = null): ?array
    {
        $trimmed = mb_trim($code);
        if ($trimmed === '') {
            return null;
        }

        $payload = Cache::pull(self::SOCIAL_EXCHANGE_PREFIX.hash('sha256', $trimmed));
        if (! is_array($payload) || ! isset($payload['user_id'], $payload['provider'])) {
            return null;
        }

        $expectedChallenge = is_string($payload['code_challenge'] ?? null) ? mb_trim($payload['code_challenge']) : '';
        if ($expectedChallenge !== '') {
            $verifier = $codeVerifier !== null ? mb_trim($codeVerifier) : '';
            if ($verifier === '' || mb_strlen($verifier) < 43 || mb_strlen($verifier) > 128) {
                return null;
            }

            $computedChallenge = mb_rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            if (! hash_equals($expectedChallenge, $computedChallenge)) {
                return null;
            }
        }

        return [
            'user_id' => (int) $payload['user_id'],
            'provider' => (string) $payload['provider'],
        ];
    }

    /**
     * List the second-factor methods the user can actually complete during a mobile login challenge.
     *
     * @return list<string>
     */
    public function availableChallengeMethods(User $user): array
    {
        $methods = [];

        if ($this->appAuthentication->isEnabled($user)) {
            $methods[] = 'authenticator';

            if ($this->hasUsableRecoveryCodes($user)) {
                $methods[] = 'recovery_code';
            }
        }

        if ($this->emailAuthentication->isEnabled($user) && filled($user->email)) {
            $methods[] = 'email';
        }

        if ($user->passkeys()->exists()) {
            $methods[] = 'passkey';
        }

        return array_values(array_unique($methods));
    }

    public function hasUsableRecoveryCodes(User $user): bool
    {
        $codes = $user->getAppAuthenticationRecoveryCodes();

        if (! is_array($codes)) {
            return false;
        }

        return array_filter(
            $codes,
            static fn (mixed $code): bool => is_string($code) && $code !== '',
        ) !== [];
    }

    private function twoFactorChallengeResponse(User $user, string $deviceName): JsonResponse
    {
        $methods = $this->availableChallengeMethods($user);

        // Fail closed rather than issuing an uncompletable challenge or bypassing MFA.
        if ($methods === []) {
            return response()->json([
                'error' => true,
                'message' => 'No usable two-factor authentication method is available for mobile sign-in. Please sign in on the web portal to configure another method or contact an administrator.',
                'code' => 'MFA_NO_USABLE_METHOD',
            ], 403);
        }

        $issued = $this->pendingMfa->issueMobileChallenge($user, $deviceName);
        $challengeId = $issued['challenge_id'];
        $expiresAt = $issued['expires_at'];

        $emailCodeSent = false;

        // If email OTP is the only configured MFA method, dispatch the 6-digit code
        // immediately so the user doesn't have to tap a second button on mobile.
        if ($methods === ['email']) {
            $cooldownKey = self::CHALLENGE_PREFIX.'email-cooldown:'.$user->getKey();
            if (! Cache::has($cooldownKey)) {
                $code = mb_str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                Cache::put(self::CHALLENGE_PREFIX.$challengeId.self::CHALLENGE_CODE_SUFFIX, Hash::make($code), now()->addMinutes(4));
                Cache::put($cooldownKey, true, now()->addSeconds(30));
                $user->notify(new FilamentEmailAuthenticationCode($code, 4));
                $emailCodeSent = true;
            }
        }

        return response()->json([
            'message' => $emailCodeSent
                ? 'A 6-digit verification code was sent to your email address.'
                : 'Additional authentication is required.',
            'data' => [
                'challenge_id' => $challengeId,
                'methods' => $methods,
                'email_code_sent' => $emailCodeSent,
                'expires_at' => $expiresAt->toIso8601String(),
            ],
        ], 202);
    }
}
