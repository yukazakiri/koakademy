<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Notifications\PasskeyReauthenticationCodeNotification;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use STS\FilamentImpersonate\Facades\Impersonation;
use Throwable;

final class PasskeyReauthenticationService
{
    public const string SESSION_KEY = 'auth.passkey_reauthentication';

    public const string EMAIL_CHALLENGE_SESSION_KEY = 'auth.passkey_reauth_email_challenge';

    public const string REGISTRATION_OPTIONS_SESSION_KEY = 'passkey.registration_options';

    public const int MAX_AGE_SECONDS = 300;

    private const string OTP_CACHE_PREFIX = 'passkey-reauth-otp:';

    private const string OTP_COOLDOWN_PREFIX = 'passkey-reauth-otp-cooldown:';

    private const string ATTEMPT_KEY_PREFIX = 'passkey-reauth-attempts:';

    private const int OTP_TTL_SECONDS = 300;

    private const int OTP_COOLDOWN_SECONDS = 30;

    public function __construct(private readonly RateLimiter $limiter) {}

    public static function clearSession(Session $session): void
    {
        $challengeId = $session->get(self::EMAIL_CHALLENGE_SESSION_KEY);
        if (is_array($challengeId) && is_string($challengeId['user_id'] ?? null) && is_string($challengeId['id'] ?? null)) {
            Cache::forget(self::otpCacheKey($challengeId['user_id'], $challengeId['id']));
        }

        $session->forget([
            self::SESSION_KEY,
            self::EMAIL_CHALLENGE_SESSION_KEY,
            self::REGISTRATION_OPTIONS_SESSION_KEY,
        ]);
    }

    public function hasUsablePassword(User $user): bool
    {
        return $user->hasProvisionedPassword()
            && is_string($user->password)
            && $user->password !== '';
    }

    public function canUseEmailOtp(User $user): bool
    {
        return $user->email_verified_at !== null && filled($user->email);
    }

    public function canUseTotp(User $user): bool
    {
        return filled($user->app_authentication_secret);
    }

    /**
     * @return list<string>
     */
    public function availableMethods(User $user): array
    {
        if ($this->hasUsablePassword($user)) {
            return ['password'];
        }

        $methods = [];

        if ($this->canUseTotp($user)) {
            $methods[] = 'totp';
        }

        if ($this->canUseEmailOtp($user)) {
            $methods[] = 'email_otp';
        }

        return $methods;
    }

    public function isImpersonating(Session $session): bool
    {
        return $session->has('impersonator_id')
            || $session->has('impersonated_by')
            || Impersonation::isImpersonating();
    }

    public function timeoutSeconds(): int
    {
        $configured = (int) config('auth.password_timeout', self::MAX_AGE_SECONDS);

        return min(self::MAX_AGE_SECONDS, max(0, $configured));
    }

    public function isConfirmed(Session $session, User $user): bool
    {
        if ($this->isImpersonating($session)) {
            return false;
        }

        $confirmation = $session->get(self::SESSION_KEY);
        if (! is_array($confirmation)) {
            return false;
        }

        $confirmedAt = $confirmation['confirmed_at'] ?? null;
        $confirmedUserId = $confirmation['user_id'] ?? null;
        $confirmedSessionVersion = $confirmation['session_version'] ?? null;
        $method = $confirmation['method'] ?? null;

        $timeout = $this->timeoutSeconds();
        $now = now()->unix();

        return is_int($confirmedAt)
            && $confirmedAt > 0
            && $confirmedAt <= $now
            && ($now - $confirmedAt) < $timeout
            && $confirmedUserId === (string) $user->getAuthIdentifier()
            && is_int($confirmedSessionVersion)
            && $confirmedSessionVersion === (int) ($user->session_version ?? 0)
            && is_string($method)
            && in_array($method, $this->availableMethods($user), true);
    }

    public function markConfirmed(Session $session, User $user, string $method): void
    {
        $session->put(self::SESSION_KEY, [
            'user_id' => (string) $user->getAuthIdentifier(),
            'session_version' => (int) ($user->session_version ?? 0),
            'confirmed_at' => now()->unix(),
            'method' => $method,
        ]);
    }

    public function clear(Session $session): void
    {
        $session->forget([
            self::SESSION_KEY,
            self::REGISTRATION_OPTIONS_SESSION_KEY,
        ]);
    }

    public function denyIfUnconfirmed(Request $request, Authenticatable $user): JsonResponse|RedirectResponse|null
    {
        if (! $user instanceof User) {
            abort(403);
        }

        $session = $request->session();

        if ($this->isImpersonating($session)) {
            self::clearSession($session);

            abort(403, 'Passkeys cannot be added while impersonating another account.');
        }

        if ($this->isConfirmed($session, $user)) {
            return null;
        }

        $session->forget(self::REGISTRATION_OPTIONS_SESSION_KEY);

        $message = 'Recent authentication is required before adding a passkey.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'code' => 'reauth_required',
                'has_password' => $this->hasUsablePassword($user),
                'reauth_methods' => $this->availableMethods($user),
            ], 423);
        }

        if ($request->header('X-Inertia')) {
            return back()->withErrors(['reauth' => $message]);
        }

        abort(423, $message);
    }

    public function isOnEmailCooldown(User $user): bool
    {
        return Cache::has(self::OTP_COOLDOWN_PREFIX.$user->getAuthIdentifier());
    }

    public function issueAndSendEmailOtp(Session $session, User $user, ?string $ipAddress = null, ?string $userAgent = null): void
    {
        $this->forgetEmailChallenge($session);

        $userId = (string) $user->getAuthIdentifier();
        $challengeId = Str::random(40);
        $code = mb_str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $email = $this->normalizeEmail((string) $user->email);
        $sessionVersion = (int) ($user->session_version ?? 0);
        $expiresAt = now()->unix() + self::OTP_TTL_SECONDS;
        $cacheKey = self::otpCacheKey($userId, $challengeId);
        $cooldownKey = self::OTP_COOLDOWN_PREFIX.$userId;

        Cache::put($cacheKey, [
            'user_id' => $userId,
            'session_version' => $sessionVersion,
            'email' => $email,
            'challenge_id' => $challengeId,
            'code_hash' => $this->hashCode($userId, $sessionVersion, $email, $challengeId, $code),
            'attempts' => 0,
            'locked' => false,
            'expires_at' => $expiresAt,
        ], self::OTP_TTL_SECONDS);

        Cache::put($cooldownKey, true, self::OTP_COOLDOWN_SECONDS);

        $session->put(self::EMAIL_CHALLENGE_SESSION_KEY, [
            'user_id' => $userId,
            'id' => $challengeId,
        ]);

        try {
            $user->notify(new PasskeyReauthenticationCodeNotification(
                code: $code,
                codeExpiryMinutes: (int) (self::OTP_TTL_SECONDS / 60),
                ipAddress: $ipAddress,
                userAgent: $userAgent,
            ));
        } catch (Throwable $exception) {
            Cache::forget($cacheKey);
            Cache::forget($cooldownKey);
            $session->forget(self::EMAIL_CHALLENGE_SESSION_KEY);

            throw $exception;
        }
    }

    public function verifyEmailOtp(Session $session, User $user, string $code): bool
    {
        $challenge = $session->get(self::EMAIL_CHALLENGE_SESSION_KEY);
        if (! is_array($challenge)) {
            $this->recordFailedVerificationAttempt($user);

            return false;
        }

        $userId = (string) $user->getAuthIdentifier();
        $challengeUserId = $challenge['user_id'] ?? null;
        $challengeId = $challenge['id'] ?? null;

        if ($challengeUserId !== $userId || ! is_string($challengeId) || $challengeId === '') {
            $this->forgetEmailChallenge($session);
            $this->recordFailedVerificationAttempt($user);

            return false;
        }

        $cacheKey = self::otpCacheKey($userId, $challengeId);
        $payload = Cache::get($cacheKey);

        if (! is_array($payload)) {
            $this->forgetEmailChallenge($session);
            $this->recordFailedVerificationAttempt($user);

            return false;
        }

        $sessionVersion = (int) ($user->session_version ?? 0);
        $email = $this->normalizeEmail((string) $user->email);
        $storedHash = $payload['code_hash'] ?? null;
        $expiresAt = $payload['expires_at'] ?? null;
        $locked = (bool) ($payload['locked'] ?? false);
        $attempts = is_int($payload['attempts'] ?? null) ? $payload['attempts'] : 0;

        if (
            $locked
            || ! is_string($storedHash)
            || ! is_int($expiresAt)
            || $expiresAt <= now()->unix()
            || ($payload['user_id'] ?? null) !== $userId
            || ($payload['session_version'] ?? null) !== $sessionVersion
            || ($payload['email'] ?? null) !== $email
            || ($payload['challenge_id'] ?? null) !== $challengeId
        ) {
            Cache::forget($cacheKey);
            $session->forget(self::EMAIL_CHALLENGE_SESSION_KEY);
            $this->recordFailedVerificationAttempt($user);

            return false;
        }

        $expectedHash = $this->hashCode($userId, $sessionVersion, $email, $challengeId, $code);

        if (hash_equals($storedHash, $expectedHash)) {
            Cache::forget($cacheKey);
            $session->forget(self::EMAIL_CHALLENGE_SESSION_KEY);
            $this->clearVerificationAttempts($user);

            return true;
        }

        $attempts++;
        $this->recordFailedVerificationAttempt($user);

        if ($attempts >= $this->maxAttempts() || $this->tooManyVerificationAttempts($user)) {
            Cache::forget($cacheKey);
            $session->forget(self::EMAIL_CHALLENGE_SESSION_KEY);
        } else {
            $remaining = max(1, $expiresAt - now()->unix());
            $payload['attempts'] = $attempts;
            Cache::put($cacheKey, $payload, $remaining);
        }

        return false;
    }

    public function forgetEmailChallenge(Session $session): void
    {
        $challenge = $session->get(self::EMAIL_CHALLENGE_SESSION_KEY);
        if (is_array($challenge) && is_string($challenge['user_id'] ?? null) && is_string($challenge['id'] ?? null)) {
            Cache::forget(self::otpCacheKey($challenge['user_id'], $challenge['id']));
        }

        $session->forget(self::EMAIL_CHALLENGE_SESSION_KEY);
    }

    public function tooManyVerificationAttempts(User $user): bool
    {
        return $this->limiter->tooManyAttempts($this->attemptKey($user), $this->maxAttempts());
    }

    public function recordFailedVerificationAttempt(User $user): void
    {
        $decaySeconds = max(60, (int) config('security.lockout_minutes', 15) * 60);
        $this->limiter->hit($this->attemptKey($user), $decaySeconds);
    }

    public function clearVerificationAttempts(User $user): void
    {
        $this->limiter->clear($this->attemptKey($user));
    }

    public function maxAttempts(): int
    {
        return max(1, (int) config('security.otp_max_attempts', 5));
    }

    private static function otpCacheKey(string $userId, string $challengeId): string
    {
        return self::OTP_CACHE_PREFIX.$userId.':'.$challengeId;
    }

    private function attemptKey(User $user): string
    {
        return self::ATTEMPT_KEY_PREFIX.$user->getAuthIdentifier();
    }

    private function normalizeEmail(string $email): string
    {
        return mb_strtolower(mb_trim($email));
    }

    private function hashCode(string $userId, int $sessionVersion, string $email, string $challengeId, string $code): string
    {
        return hash_hmac(
            'sha256',
            implode('|', [$userId, (string) $sessionVersion, $email, $challengeId, $code]),
            (string) config('app.key'),
        );
    }
}
