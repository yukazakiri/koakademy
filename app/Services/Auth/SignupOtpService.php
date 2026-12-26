<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Cache\FailoverStore;
use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use LogicException;
use RuntimeException;

/**
 * Verification codes issued while signing up.
 *
 * The hashed code, challenge identifier, expiry timestamp, and attempt counter
 * live under a single cache key guarded by a per-email atomic lock. That
 * prevents concurrent guesses from losing increments, keeps failed attempts
 * from extending the code's expiry, ensures stale attempts cannot overwrite or
 * unlock a replacement challenge, and allows atomic one-time consumption.
 */
final class SignupOtpService
{
    private const string CACHE_PREFIX = 'signup_otp_';

    private const string LOCK_PREFIX = 'signup_otp_lock:';

    private const int TTL_SECONDS = 600;

    private const int LOCK_TTL_SECONDS = 10;

    private const int LOCK_WAIT_SECONDS = 10;

    /**
     * Issue a verification code for the email address and return its challenge ID.
     *
     * @throws LockTimeoutException
     */
    public function issue(string $email, string $code): string
    {
        $normalizedEmail = $this->normalizeEmail($email);

        return $this->withLock($normalizedEmail, function (CacheRepository $cache) use ($normalizedEmail, $code): string {
            $challengeId = bin2hex(random_bytes(16));
            $expiresAt = now()->getTimestamp() + self::TTL_SECONDS;

            $stored = $cache->put($this->key($normalizedEmail), [
                'challenge_id' => $challengeId,
                'code_hash' => $this->hashCode($normalizedEmail, $challengeId, $code),
                'attempts' => 0,
                'locked' => false,
                'expires_at' => $expiresAt,
            ], self::TTL_SECONDS);

            if (! $stored) {
                throw new RuntimeException('Failed to store signup OTP challenge.');
            }

            return $challengeId;
        });
    }

    /**
     * Check a submitted code and count the attempt atomically.
     *
     * A wrong code never succeeds and always counts. The challenge is marked
     * as spent once the allowed number of attempts is used up, so the correct
     * code stops working too until a new one is requested.
     *
     * @throws LockTimeoutException
     */
    public function verify(string $email, string $code, ?string $expectedChallengeId = null): bool
    {
        return $this->verifyWithStatus($email, $code, consume: false, expectedChallengeId: $expectedChallengeId)['verified'];
    }

    /**
     * Atomically verify and consume a submitted code in one lock acquisition.
     *
     * Concurrent callers submitting the correct code will see at most one
     * success; every other caller observes the consumed challenge and fails.
     *
     * @throws LockTimeoutException
     */
    public function consume(string $email, string $code, ?string $expectedChallengeId = null): bool
    {
        return $this->verifyWithStatus($email, $code, consume: true, expectedChallengeId: $expectedChallengeId)['verified'];
    }

    /**
     * Verify a submitted code atomically and report the outcome from the same lock scope.
     *
     * When $expectedChallengeId is provided, a stale request referencing an older
     * challenge cannot increment, consume, unlock, or overwrite a replacement.
     *
     * @return array{verified: bool, exhausted: bool, challenge_id: ?string}
     *
     * @throws LockTimeoutException
     */
    public function verifyWithStatus(
        string $email,
        string $code,
        bool $consume = false,
        ?string $expectedChallengeId = null,
    ): array {
        $normalizedEmail = $this->normalizeEmail($email);

        return $this->withLock($normalizedEmail, function (CacheRepository $cache) use ($normalizedEmail, $code, $consume, $expectedChallengeId): array {
            $key = $this->key($normalizedEmail);
            $payload = $cache->get($key);

            if ($payload === null) {
                return $this->failure(exhausted: false);
            }

            $now = now()->getTimestamp();

            if (is_string($payload)) {
                return $this->verifyLegacyString($cache, $key, $normalizedEmail, $payload, $code, $now, $consume, $expectedChallengeId);
            }

            if (! is_array($payload)) {
                if ($expectedChallengeId === null) {
                    $cache->forget($key);
                }

                return $this->failure(exhausted: false);
            }

            $challenge = $this->parseArrayPayload($payload);

            if ($challenge === null) {
                if ($expectedChallengeId === null) {
                    $cache->forget($key);
                }

                return $this->failure(exhausted: false);
            }

            if ($expectedChallengeId !== null && ($challenge['challenge_id'] === null || ! hash_equals($challenge['challenge_id'], $expectedChallengeId))) {
                return $this->failure(exhausted: false);
            }

            if ($challenge['expires_at'] <= $now) {
                $cache->forget($key);

                return $this->failure(exhausted: false);
            }

            if ($challenge['locked'] || $challenge['attempts'] >= $this->maxAttempts()) {
                return $this->failure(exhausted: true);
            }

            $challengeId = $challenge['challenge_id'] ?? bin2hex(random_bytes(16));
            $codeHash = $challenge['code_hash'] ?? $this->hashCode($normalizedEmail, $challengeId, $challenge['legacy_code']);
            $matches = $challenge['code_hash'] !== null
                ? hash_equals($challenge['code_hash'], $this->hashCode($normalizedEmail, $challengeId, $code))
                : hash_equals($challenge['legacy_code'], $code);

            if ($matches) {
                if ($consume) {
                    $cache->forget($key);
                } elseif ($challenge['challenge_id'] === null || $challenge['code_hash'] === null) {
                    // Persist a challenge ID and hashed code without extending expiry so
                    // post-transaction cleanup only deletes this exact challenge.
                    $remaining = $challenge['expires_at'] - $now;
                    $stored = $cache->put($key, [
                        'challenge_id' => $challengeId,
                        'code_hash' => $codeHash,
                        'attempts' => $challenge['attempts'],
                        'locked' => false,
                        'expires_at' => $challenge['expires_at'],
                    ], $remaining);

                    if (! $stored) {
                        throw new RuntimeException('Failed to upgrade signup OTP challenge.');
                    }
                }

                return [
                    'verified' => true,
                    'exhausted' => false,
                    'challenge_id' => $challengeId,
                ];
            }

            $attempts = $challenge['attempts'] + 1;
            $locked = $attempts >= $this->maxAttempts();
            $remaining = $challenge['expires_at'] - $now;

            $stored = $cache->put($key, [
                'challenge_id' => $challengeId,
                'code_hash' => $codeHash,
                'attempts' => $attempts,
                'locked' => $locked,
                'expires_at' => $challenge['expires_at'],
            ], $remaining);

            if (! $stored) {
                throw new RuntimeException('Failed to update signup OTP attempt counter.');
            }

            return $this->failure(exhausted: $locked);
        });
    }

    /**
     * Determine whether the active, unexpired challenge ran out of attempts.
     *
     * @throws LockTimeoutException
     */
    public function exhausted(string $email): bool
    {
        $normalizedEmail = $this->normalizeEmail($email);

        return $this->withLock($normalizedEmail, function (CacheRepository $cache) use ($normalizedEmail): bool {
            $challenge = $this->readActiveChallenge($cache, $normalizedEmail);

            if ($challenge === null) {
                return false;
            }

            return $challenge['locked'] || $challenge['attempts'] >= $this->maxAttempts();
        });
    }

    /**
     * The number of wrong guesses recorded for the active, unexpired challenge.
     *
     * @throws LockTimeoutException
     */
    public function attempts(string $email): int
    {
        $normalizedEmail = $this->normalizeEmail($email);

        return $this->withLock($normalizedEmail, function (CacheRepository $cache) use ($normalizedEmail): int {
            $challenge = $this->readActiveChallenge($cache, $normalizedEmail);

            return $challenge['attempts'] ?? 0;
        });
    }

    /**
     * Discard the challenge for the email address, optionally only if it matches $expectedChallengeId.
     *
     * @throws LockTimeoutException
     */
    public function forget(string $email, ?string $expectedChallengeId = null): bool
    {
        $normalizedEmail = $this->normalizeEmail($email);

        return $this->withLock($normalizedEmail, function (CacheRepository $cache) use ($normalizedEmail, $expectedChallengeId): bool {
            $key = $this->key($normalizedEmail);

            if ($expectedChallengeId === null) {
                $cache->forget($key);

                return true;
            }

            $payload = $cache->get($key);
            if (
                ! is_array($payload)
                || ! isset($payload['challenge_id'])
                || ! is_string($payload['challenge_id'])
                || $payload['challenge_id'] === ''
                || ! hash_equals($payload['challenge_id'], $expectedChallengeId)
            ) {
                return false;
            }

            $cache->forget($key);

            return true;
        });
    }

    /**
     * The number of wrong guesses allowed before the challenge is burned.
     */
    public function maxAttempts(): int
    {
        return max(1, (int) config('security.otp_max_attempts', 5));
    }

    /**
     * @return array{verified: bool, exhausted: bool, challenge_id: ?string}
     */
    private function verifyLegacyString(
        CacheRepository $cache,
        string $key,
        string $normalizedEmail,
        string $legacyCode,
        string $submittedCode,
        int $now,
        bool $consume,
        ?string $expectedChallengeId,
    ): array {
        if ($legacyCode === '') {
            if ($expectedChallengeId === null) {
                $cache->forget($key);
            }

            return $this->failure(exhausted: false);
        }

        // Codes written before challenge IDs existed cannot match a specific ID.
        if ($expectedChallengeId !== null) {
            return $this->failure(exhausted: false);
        }

        $challengeId = bin2hex(random_bytes(16));
        $expiresAt = $now + self::TTL_SECONDS;
        $codeHash = $this->hashCode($normalizedEmail, $challengeId, $legacyCode);

        if (hash_equals($legacyCode, $submittedCode)) {
            if ($consume) {
                $cache->forget($key);
            } else {
                $stored = $cache->put($key, [
                    'challenge_id' => $challengeId,
                    'code_hash' => $codeHash,
                    'attempts' => 0,
                    'locked' => false,
                    'expires_at' => $expiresAt,
                ], self::TTL_SECONDS);

                if (! $stored) {
                    throw new RuntimeException('Failed to upgrade signup OTP challenge.');
                }
            }

            return [
                'verified' => true,
                'exhausted' => false,
                'challenge_id' => $challengeId,
            ];
        }

        $locked = $this->maxAttempts() <= 1;
        $stored = $cache->put($key, [
            'challenge_id' => $challengeId,
            'code_hash' => $codeHash,
            'attempts' => 1,
            'locked' => $locked,
            'expires_at' => $expiresAt,
        ], self::TTL_SECONDS);

        if (! $stored) {
            throw new RuntimeException('Failed to update signup OTP attempt counter.');
        }

        return $this->failure(exhausted: $locked);
    }

    /**
     * @return array{challenge_id: ?string, code_hash: ?string, legacy_code: string, attempts: int, locked: bool, expires_at: int}|null
     */
    private function readActiveChallenge(CacheRepository $cache, string $normalizedEmail): ?array
    {
        $key = $this->key($normalizedEmail);
        $payload = $cache->get($key);

        if (! is_array($payload)) {
            return null;
        }

        $challenge = $this->parseArrayPayload($payload);

        if ($challenge === null) {
            return null;
        }

        if ($challenge['expires_at'] <= now()->getTimestamp()) {
            $cache->forget($key);

            return null;
        }

        return $challenge;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array{challenge_id: ?string, code_hash: ?string, legacy_code: string, attempts: int, locked: bool, expires_at: int}|null
     */
    private function parseArrayPayload(array $payload): ?array
    {
        if (
            ! array_key_exists('attempts', $payload)
            || ! is_int($payload['attempts'])
            || $payload['attempts'] < 0
            || ! array_key_exists('locked', $payload)
            || ! is_bool($payload['locked'])
            || ! array_key_exists('expires_at', $payload)
            || ! is_int($payload['expires_at'])
            || $payload['expires_at'] <= 0
        ) {
            return null;
        }

        if (array_key_exists('code_hash', $payload)) {
            if (
                array_key_exists('code', $payload)
                || ! is_string($payload['code_hash'])
                || preg_match('/\A[0-9a-f]{64}\z/', $payload['code_hash']) !== 1
                || ! array_key_exists('challenge_id', $payload)
                || ! is_string($payload['challenge_id'])
                || $payload['challenge_id'] === ''
            ) {
                return null;
            }

            return [
                'challenge_id' => $payload['challenge_id'],
                'code_hash' => $payload['code_hash'],
                'legacy_code' => '',
                'attempts' => $payload['attempts'],
                'locked' => $payload['locked'],
                'expires_at' => $payload['expires_at'],
            ];
        }

        if (
            ! array_key_exists('code', $payload)
            || ! is_string($payload['code'])
            || $payload['code'] === ''
        ) {
            return null;
        }

        $challengeId = null;
        if (array_key_exists('challenge_id', $payload)) {
            if (! is_string($payload['challenge_id']) || $payload['challenge_id'] === '') {
                return null;
            }
            $challengeId = $payload['challenge_id'];
        }

        return [
            'challenge_id' => $challengeId,
            'code_hash' => null,
            'legacy_code' => $payload['code'],
            'attempts' => $payload['attempts'],
            'locked' => $payload['locked'],
            'expires_at' => $payload['expires_at'],
        ];
    }

    /**
     * @template TReturn
     *
     * @param  callable(CacheRepository): TReturn  $callback
     * @return TReturn
     *
     * @throws LockTimeoutException
     */
    private function withLock(string $normalizedEmail, callable $callback): mixed
    {
        $cache = $this->cache();
        $store = $cache->getStore();

        assert($store instanceof LockProvider);

        $lock = $store->lock($this->lockKey($normalizedEmail), self::LOCK_TTL_SECONDS);

        return $lock->block(self::LOCK_WAIT_SECONDS, static fn (): mixed => $callback($cache));
    }

    private function cache(): CacheRepository
    {
        $cache = Cache::store();
        $store = $cache->getStore();

        // FailoverStore cannot guarantee the lock and value hit the same store,
        // and NullStore hands out a NoLock that performs no synchronization.
        if (
            $store instanceof FailoverStore
            || $store instanceof NullStore
            || ! $store instanceof LockProvider
        ) {
            throw new LogicException('Signup OTP verification requires a single cache store that supports atomic locks.');
        }

        return $cache;
    }

    private function hashCode(string $normalizedEmail, string $challengeId, string $code): string
    {
        $key = (string) config('app.key', '');

        if ($key === '') {
            throw new LogicException('Application key must be configured to hash signup OTP challenges.');
        }

        return hash_hmac('sha256', $normalizedEmail."\0".$challengeId."\0".$code, $key);
    }

    /**
     * @return array{verified: bool, exhausted: bool, challenge_id: ?string}
     */
    private function failure(bool $exhausted): array
    {
        return [
            'verified' => false,
            'exhausted' => $exhausted,
            'challenge_id' => null,
        ];
    }

    private function normalizeEmail(string $email): string
    {
        return mb_strtolower(mb_trim($email));
    }

    private function key(string $normalizedEmail): string
    {
        return self::CACHE_PREFIX.$normalizedEmail;
    }

    private function lockKey(string $normalizedEmail): string
    {
        return self::LOCK_PREFIX.hash('sha256', $normalizedEmail);
    }
}
