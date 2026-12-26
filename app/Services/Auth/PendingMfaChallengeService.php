<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Binds pending browser and mobile MFA challenges to the target account's
 * security state (`session_version`, password fingerprint, and short expiry)
 * so revocations or password changes immediately invalidate in-flight logins.
 */
final class PendingMfaChallengeService
{
    public const string SESSION_USER_ID = 'auth.2fa.id';

    public const string SESSION_REMEMBER = 'auth.2fa.remember';

    public const string SESSION_VERSION = 'auth.2fa.session_version';

    public const string SESSION_PASSWORD_FINGERPRINT = 'auth.2fa.password_fingerprint';

    public const string SESSION_EXPIRES_AT = 'auth.2fa.expires_at';

    public const string SESSION_PASSKEY_OPTIONS = 'passkey.two_factor_verification_options';

    public const string MOBILE_CHALLENGE_PREFIX = 'mobile-api-auth-challenge:';

    public const int CHALLENGE_TTL_MINUTES = 5;

    /**
     * Lock the target user row inside an active database transaction.
     * On SQLite, performs a no-op write first so the deferred transaction
     * upgrades to a RESERVED write lock before reading the row.
     */
    public static function lockUser(int|string $userId): ?User
    {
        $model = new User;
        $connection = $model->getConnection();

        if ($connection->getDriverName() === 'sqlite') {
            $connection->table($model->getTable())->where('id', -1)->update(['session_version' => 0]);
        }

        return User::query()->whereKey($userId)->lockForUpdate()->first();
    }

    /**
     * Store a bound pending browser MFA challenge in the session.
     */
    public function startBrowserChallenge(Request $request, User $user, bool $remember): void
    {
        $fresh = $user->fresh();
        abort_if(! $fresh instanceof User || $fresh->suspended_at !== null, 403, 'Account access is unavailable. Please contact an administrator.');

        $this->clearBrowserChallenge($request);
        $request->session()->forget('user_session_version');

        $payload = $this->browserPayloadForUser($fresh, $remember);
        $request->session()->put($payload);
    }

    /**
     * Build session attributes representing a bound browser MFA challenge.
     *
     * @return array<string, int|bool|string>
     */
    public function browserPayloadForUser(User $user, bool $remember = false, ?Carbon $expiresAt = null): array
    {
        $expiry = $expiresAt ?? now()->addMinutes(self::CHALLENGE_TTL_MINUTES);

        return [
            self::SESSION_USER_ID => (int) $user->getKey(),
            self::SESSION_REMEMBER => $remember,
            self::SESSION_VERSION => (int) ($user->session_version ?? 0),
            self::SESSION_PASSWORD_FINGERPRINT => $this->passwordFingerprint($user),
            self::SESSION_EXPIRES_AT => $expiry->getTimestamp(),
        ];
    }

    public function hasBrowserChallenge(Request $request): bool
    {
        return $request->session()->has(self::SESSION_USER_ID);
    }

    /**
     * Parse and strictly type-check the bound browser MFA challenge from session.
     * Returns null (fail-closed) if any required binding field is missing or malformed.
     *
     * @return array{user_id: int, remember: bool, session_version: int, password_fingerprint: string, expires_at: int}|null
     */
    public function readBrowserChallenge(Request $request): ?array
    {
        $session = $request->session();
        $parsed = $this->parseBoundPayload([
            'user_id' => $session->get(self::SESSION_USER_ID),
            'session_version' => $session->get(self::SESSION_VERSION),
            'password_fingerprint' => $session->get(self::SESSION_PASSWORD_FINGERPRINT),
            'expires_at' => $session->get(self::SESSION_EXPIRES_AT),
        ]);

        if ($parsed === null) {
            return null;
        }

        return [
            ...$parsed,
            'remember' => $session->get(self::SESSION_REMEMBER, false) === true,
        ];
    }

    public function clearBrowserChallenge(Request $request): void
    {
        $request->session()->forget([
            self::SESSION_USER_ID,
            self::SESSION_REMEMBER,
            self::SESSION_VERSION,
            self::SESSION_PASSWORD_FINGERPRINT,
            self::SESSION_EXPIRES_AT,
            self::SESSION_PASSKEY_OPTIONS,
        ]);
    }

    /**
     * Persist a bound mobile MFA challenge in cache and return its ID and expiry.
     *
     * @return array{challenge_id: string, expires_at: Carbon}
     */
    public function issueMobileChallenge(User $user, string $deviceName, ?Carbon $expiresAt = null): array
    {
        $fresh = $user->fresh();
        abort_if(! $fresh instanceof User || $fresh->suspended_at !== null, 403, 'Account access is unavailable.');

        $challengeId = Str::random(64);
        $expiry = $expiresAt ?? now()->addMinutes(self::CHALLENGE_TTL_MINUTES);

        Cache::put(
            self::MOBILE_CHALLENGE_PREFIX.$challengeId,
            $this->mobilePayloadForUser($fresh, $deviceName, $expiry),
            $expiry,
        );

        return [
            'challenge_id' => $challengeId,
            'expires_at' => $expiry,
        ];
    }

    /**
     * Build cache payload representing a bound mobile MFA challenge.
     *
     * @return array{user_id: int, device_name: string, session_version: int, password_fingerprint: string, expires_at: int}
     */
    public function mobilePayloadForUser(User $user, string $deviceName, ?Carbon $expiresAt = null): array
    {
        $expiry = $expiresAt ?? now()->addMinutes(self::CHALLENGE_TTL_MINUTES);

        return [
            'user_id' => (int) $user->getKey(),
            'device_name' => $deviceName,
            'session_version' => (int) ($user->session_version ?? 0),
            'password_fingerprint' => $this->passwordFingerprint($user),
            'expires_at' => $expiry->getTimestamp(),
        ];
    }

    /**
     * Parse and strictly type-check a bound mobile MFA challenge from cache.
     *
     * @return array{user_id: int, device_name: string, session_version: int, password_fingerprint: string, expires_at: int}|null
     */
    public function parseMobileChallenge(mixed $payload): ?array
    {
        $parsed = $this->parseBoundPayload($payload);
        if ($parsed === null || ! is_array($payload) || ! is_string($payload['device_name'] ?? null)) {
            return null;
        }

        return [
            ...$parsed,
            'device_name' => $payload['device_name'],
        ];
    }

    public function clearMobileChallenge(string $challengeId): void
    {
        Cache::forget(self::MOBILE_CHALLENGE_PREFIX.$challengeId);
        Cache::forget(self::MOBILE_CHALLENGE_PREFIX.$challengeId.MobileTokenAuthService::CHALLENGE_CODE_SUFFIX);
        Cache::forget(self::MOBILE_CHALLENGE_PREFIX.$challengeId.MobileTokenAuthService::CHALLENGE_PASSKEY_OPTIONS_SUFFIX);
    }

    public function mobileLockKey(string $challengeId): string
    {
        return self::MOBILE_CHALLENGE_PREFIX.'lock:'.$challengeId;
    }

    /**
     * Verify that the challenge payload is not expired and still matches the locked user state.
     *
     * @param  array{user_id: int, session_version: int, password_fingerprint: string, expires_at: int}  $challenge
     */
    public function matchesUser(array $challenge, ?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        if ($user->trashed() || $user->suspended_at !== null) {
            return false;
        }

        if ($this->isExpired($challenge)) {
            return false;
        }

        if ((int) ($user->session_version ?? 0) !== $challenge['session_version']) {
            return false;
        }

        return hash_equals($this->passwordFingerprint($user), $challenge['password_fingerprint']);
    }

    /**
     * @param  array{expires_at: int}  $challenge
     */
    public function isExpired(array $challenge): bool
    {
        return now()->getTimestamp() >= $challenge['expires_at'];
    }

    /**
     * Compute a non-reversible HMAC fingerprint of the stored password hash so
     * direct or unhooked password changes also invalidate pending challenges
     * without storing the raw password hash in session or cache.
     */
    public function passwordFingerprint(User $user): string
    {
        return hash_hmac('sha256', (string) $user->password, (string) config('app.key'));
    }

    /**
     * @return array{user_id: int, session_version: int, password_fingerprint: string, expires_at: int}|null
     */
    private function parseBoundPayload(mixed $payload): ?array
    {
        if (! is_array($payload)) {
            return null;
        }

        $userId = $payload['user_id'] ?? null;
        $sessionVersion = $payload['session_version'] ?? null;
        $passwordFingerprint = $payload['password_fingerprint'] ?? null;
        $expiresAt = $payload['expires_at'] ?? null;

        if (! is_int($userId) || $userId <= 0) {
            return null;
        }

        if (! is_int($sessionVersion) || $sessionVersion < 0) {
            return null;
        }

        if (! is_string($passwordFingerprint) || mb_strlen($passwordFingerprint) !== 64) {
            return null;
        }

        if (! is_int($expiresAt) || $expiresAt <= 0) {
            return null;
        }

        return [
            'user_id' => $userId,
            'session_version' => $sessionVersion,
            'password_fingerprint' => $passwordFingerprint,
            'expires_at' => $expiresAt,
        ];
    }
}
