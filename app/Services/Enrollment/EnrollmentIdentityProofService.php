<?php

declare(strict_types=1);

namespace App\Services\Enrollment;

use App\Models\Student;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FailoverStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Short-lived, single-use, scoped identity proofs for public continuing-enrollment
 * and application-status endpoints.
 *
 * Security invariants:
 * - OTP challenges and opaque action proofs are stored only as HMAC-SHA256 digests.
 * - Every proof is bound to student primary key, effective school_id, action,
 *   normalized email, student identifier, requesting session (when available), and expiry.
 * - Consumption uses atomic cache primitives so concurrent replays cannot both succeed.
 */
final class EnrollmentIdentityProofService
{
    public const string ACTION_CONTINUING_LOOKUP = 'continuing_lookup';

    public const string ACTION_CONTINUING_SUBJECTS = 'continuing_subjects';

    public const string ACTION_CONTINUING_SUBMIT = 'continuing_submit';

    public const string ACTION_STATUS_LOOKUP = 'status_lookup';

    public const int OTP_TTL_SECONDS = 600;

    public const int PROOF_TTL_SECONDS = 900;

    public const string GENERIC_REQUEST_MESSAGE = 'If a matching student record is found, we have sent a 6-digit verification code to the email address on file.';

    public const string GENERIC_FAILURE_MESSAGE = 'We could not verify your identity. Please check your details or request a new verification code.';

    public const string VERIFICATION_REQUIRED_MESSAGE = 'Please verify your identity with a one-time code sent to your email address.';

    /**
     * @var list<string>
     */
    private const array OTP_ACTIONS = [
        self::ACTION_CONTINUING_LOOKUP,
        self::ACTION_STATUS_LOOKUP,
    ];

    /**
     * @var list<string>
     */
    private const array PROOF_ACTIONS = [
        self::ACTION_CONTINUING_SUBJECTS,
        self::ACTION_CONTINUING_SUBMIT,
    ];

    public function normalizeEmail(string $email): string
    {
        return Str::lower(mb_trim($email));
    }

    public function normalizeIdentifier(string $identifier): string
    {
        return mb_trim($identifier);
    }

    /**
     * Resolve an unambiguous candidate student for the current tenant context.
     * Fails closed when 0 or >1 students match (e.g., cross-school collision with no active tenant).
     */
    public function resolveCandidateStudent(string $email, string $studentNumber): ?Student
    {
        $normalizedEmail = $this->normalizeEmail($email);
        $normalizedNumber = $this->normalizeIdentifier($studentNumber);

        if ($normalizedEmail === '' || $normalizedNumber === '') {
            return null;
        }

        $tenantSchoolId = app(TenantContext::class)->getCurrentSchoolId();

        $matches = Student::withoutSchoolScope()
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->where('student_id', $normalizedNumber)
            ->when(
                $tenantSchoolId !== null,
                static fn ($query) => $query->where('school_id', $tenantSchoolId),
            )
            ->limit(2)
            ->get();

        if ($matches->count() !== 1) {
            return null;
        }

        return $matches->first();
    }

    /**
     * Determine whether an authenticated user is explicitly bound to the given student record
     * within a compatible school scope.
     */
    public function isUserBoundToStudent(?User $user, Student $student): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        $tenantSchoolId = app(TenantContext::class)->getCurrentSchoolId();
        if ($tenantSchoolId !== null && $student->school_id !== null && (int) $student->school_id !== $tenantSchoolId) {
            return false;
        }

        if ($student->school_id !== null && $user->school_id !== null && ! $user->hasAccessToOrganization((int) $student->school_id)) {
            return false;
        }

        if ($student->user_id !== null) {
            return (int) $student->user_id === (int) $user->id;
        }

        // Legacy fallback only for unlinked student rows where the authenticated student
        // account holds a verified matching email and matching record_id.
        return ($user->role?->isStudent() ?? false)
            && $user->email_verified_at !== null
            && $user->record_id !== null
            && (string) $user->record_id === (string) $student->id
            && filled($user->email)
            && filled($student->email)
            && hash_equals($this->normalizeEmail((string) $user->email), $this->normalizeEmail((string) $student->email));
    }

    /**
     * Resolve the single student record bound to an authenticated user for UI convenience.
     */
    public function resolveAuthenticatedStudent(?User $user): ?Student
    {
        if (! $user instanceof User) {
            return null;
        }

        $tenantSchoolId = app(TenantContext::class)->getCurrentSchoolId();

        $student = Student::withoutSchoolScope()
            ->with(['Course' => fn ($query) => $query->withoutSchoolScope()->with('department')])
            ->where('user_id', $user->id)
            ->when(
                $tenantSchoolId !== null,
                static fn ($query) => $query->where('school_id', $tenantSchoolId),
            )
            ->limit(2)
            ->get();

        if ($student->count() === 1) {
            $candidate = $student->first();

            return $candidate instanceof Student && $this->isUserBoundToStudent($user, $candidate)
                ? $candidate
                : null;
        }

        if ($student->count() > 1 || ! ($user->role?->isStudent() ?? false) || $user->record_id === null || $user->email_verified_at === null || blank($user->email)) {
            return null;
        }

        $legacy = Student::withoutSchoolScope()
            ->with(['Course' => fn ($query) => $query->withoutSchoolScope()->with('department')])
            ->whereKey((int) $user->record_id)
            ->whereNull('user_id')
            ->when(
                $tenantSchoolId !== null,
                static fn ($query) => $query->where('school_id', $tenantSchoolId),
            )
            ->first();

        return $legacy instanceof Student && $this->isUserBoundToStudent($user, $legacy)
            ? $legacy
            : null;
    }

    /**
     * Issue a short-lived, single-use 6-digit OTP challenge for a matched student.
     * Returns null when no unambiguous student with an email on file matches.
     *
     * @return array{student: Student, code: string}|null
     */
    public function issueOtp(string $action, string $email, string $studentNumber, ?string $sessionId = null): ?array
    {
        if (! in_array($action, self::OTP_ACTIONS, true)) {
            throw new InvalidArgumentException("Unsupported enrollment OTP action: {$action}");
        }

        $cache = $this->atomicCache();
        $student = $this->resolveCandidateStudent($email, $studentNumber);

        if (! $student instanceof Student || blank($student->email)) {
            return null;
        }

        $normalizedEmail = $this->normalizeEmail($email);
        $normalizedNumber = $this->normalizeIdentifier($studentNumber);
        $schoolId = $this->resolveEffectiveSchoolId($student);
        $code = mb_str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $nonce = bin2hex(random_bytes(16));

        $sessionHash = $this->sessionHash($sessionId);
        $key = $this->otpCacheKey($action, $normalizedEmail, $normalizedNumber, $schoolId, $sessionHash);

        $this->withLock($cache, "{$key}:lock", function () use ($cache, $key, $nonce, $student, $schoolId, $action, $normalizedEmail, $normalizedNumber, $code, $sessionHash): bool {
            $cache->put($key, [
                'nonce' => $nonce,
                'student_pk' => (int) $student->id,
                'school_id' => $schoolId,
                'action' => $action,
                'email_hash' => $this->hash($normalizedEmail),
                'student_number_hash' => $this->hash($normalizedNumber),
                'code_hash' => $this->hash($code),
                'session_hash' => $sessionHash,
                'attempts' => 0,
                'locked' => false,
                'expires_at' => now()->addSeconds(self::OTP_TTL_SECONDS)->getTimestamp(),
            ], self::OTP_TTL_SECONDS);

            return true;
        });

        return [
            'student' => $student,
            'code' => $code,
        ];
    }

    /**
     * Verify and atomically consume an OTP challenge.
     * Wrong guesses increment the bounded attempt counter and lock the challenge at maxAttempts().
     */
    public function verifyAndConsumeOtp(
        string $action,
        string $code,
        Student $student,
        string $email,
        string $studentNumber,
        ?string $sessionId = null,
    ): bool {
        if (! in_array($action, self::OTP_ACTIONS, true)) {
            return false;
        }

        $cache = $this->atomicCache();
        $normalizedEmail = $this->normalizeEmail($email);
        $normalizedNumber = $this->normalizeIdentifier($studentNumber);
        $schoolId = $this->resolveEffectiveSchoolId($student);
        $sessionHash = $this->sessionHash($sessionId);
        $key = $this->otpCacheKey($action, $normalizedEmail, $normalizedNumber, $schoolId, $sessionHash);

        return $this->withLock($cache, "{$key}:lock", function () use ($cache, $key, $action, $code, $student, $normalizedEmail, $normalizedNumber, $schoolId, $sessionId): bool {
            /** @var mixed $payload */
            $payload = $cache->get($key);

            if (! is_array($payload) || ! $this->payloadMatches($payload, $action, $student, $normalizedEmail, $normalizedNumber, $schoolId, $sessionId)) {
                return false;
            }

            if ((bool) ($payload['locked'] ?? false)) {
                return false;
            }

            $storedCodeHash = $payload['code_hash'] ?? null;
            $nonce = $payload['nonce'] ?? null;
            $expiresAt = (int) ($payload['expires_at'] ?? 0);

            if (! is_string($storedCodeHash) || $storedCodeHash === '' || ! is_string($nonce) || $nonce === '') {
                return false;
            }

            if (preg_match('/^\d{6}$/', $code) !== 1 || ! hash_equals($storedCodeHash, $this->hash($code))) {
                $attempts = (int) ($payload['attempts'] ?? 0) + 1;
                $locked = $attempts >= $this->maxAttempts();
                $remaining = max(1, $expiresAt - now()->getTimestamp());

                $payload['attempts'] = $attempts;
                $payload['locked'] = $locked;
                $cache->put($key, $payload, $remaining);

                return false;
            }

            if (! $cache->add("{$key}:consumed:{$nonce}", true, now()->addSeconds(self::OTP_TTL_SECONDS + 60))) {
                return false;
            }

            /** @var mixed $current */
            $current = $cache->get($key);
            if (! is_array($current) || ($current['nonce'] ?? null) !== $nonce || (int) ($current['expires_at'] ?? 0) < now()->getTimestamp()) {
                return false;
            }

            $cache->forget($key);

            return true;
        });
    }

    /**
     * Issue a high-entropy, single-use action proof bound to a specific student, school,
     * action, identifiers, session (when available), and short expiry.
     */
    public function issueActionProof(
        string $action,
        Student $student,
        string $email,
        string $studentNumber,
        ?string $sessionId = null,
    ): string {
        if (! in_array($action, self::PROOF_ACTIONS, true)) {
            throw new InvalidArgumentException("Unsupported enrollment proof action: {$action}");
        }

        $cache = $this->atomicCache();
        $normalizedEmail = $this->normalizeEmail($email);
        $normalizedNumber = $this->normalizeIdentifier($studentNumber);
        $schoolId = $this->resolveEffectiveSchoolId($student);
        $token = bin2hex(random_bytes(32));
        $key = $this->proofCacheKey($this->hash($token));

        $cache->put($key, [
            'student_pk' => (int) $student->id,
            'school_id' => $schoolId,
            'action' => $action,
            'email_hash' => $this->hash($normalizedEmail),
            'student_number_hash' => $this->hash($normalizedNumber),
            'session_hash' => $this->sessionHash($sessionId),
            'expires_at' => now()->addSeconds(self::PROOF_TTL_SECONDS)->getTimestamp(),
        ], self::PROOF_TTL_SECONDS);

        return $token;
    }

    /**
     * Validate an action proof without consuming it.
     * Used before non-mutating form validation so typo/course errors do not burn a valid token.
     */
    public function isActionProofValid(
        string $token,
        string $expectedAction,
        Student $student,
        string $email,
        string $studentNumber,
        ?string $sessionId = null,
    ): bool {
        if (! $this->isCandidateProofToken($token) || ! in_array($expectedAction, self::PROOF_ACTIONS, true)) {
            return false;
        }

        $cache = $this->atomicCache();
        $key = $this->proofCacheKey($this->hash($token));

        if ($cache->has("{$key}:consumed")) {
            return false;
        }

        /** @var mixed $payload */
        $payload = $cache->get($key);
        if (! is_array($payload)) {
            return false;
        }

        return $this->payloadMatches(
            $payload,
            $expectedAction,
            $student,
            $this->normalizeEmail($email),
            $this->normalizeIdentifier($studentNumber),
            $this->resolveEffectiveSchoolId($student),
            $sessionId,
        );
    }

    /**
     * Validate and atomically consume a single-use action proof.
     */
    public function consumeActionProof(
        string $token,
        string $expectedAction,
        Student $student,
        string $email,
        string $studentNumber,
        ?string $sessionId = null,
    ): bool {
        if (! $this->isCandidateProofToken($token) || ! in_array($expectedAction, self::PROOF_ACTIONS, true)) {
            return false;
        }

        $cache = $this->atomicCache();
        $normalizedEmail = $this->normalizeEmail($email);
        $normalizedNumber = $this->normalizeIdentifier($studentNumber);
        $schoolId = $this->resolveEffectiveSchoolId($student);
        $key = $this->proofCacheKey($this->hash($token));

        return $this->withLock($cache, "{$key}:lock", function () use ($cache, $key, $expectedAction, $student, $normalizedEmail, $normalizedNumber, $schoolId, $sessionId): bool {
            /** @var mixed $payload */
            $payload = $cache->get($key);

            if (! is_array($payload) || ! $this->payloadMatches($payload, $expectedAction, $student, $normalizedEmail, $normalizedNumber, $schoolId, $sessionId)) {
                return false;
            }

            if (! $cache->add("{$key}:consumed", true, now()->addSeconds(self::PROOF_TTL_SECONDS + 60))) {
                return false;
            }

            /** @var mixed $current */
            $current = $cache->get($key);
            if (! is_array($current) || (int) ($current['expires_at'] ?? 0) < now()->getTimestamp()) {
                return false;
            }

            $cache->forget($key);

            return true;
        });
    }

    public function maxAttempts(): int
    {
        return max(1, (int) config('security.otp_max_attempts', 5));
    }

    public function purposeLabel(string $action): string
    {
        return match ($action) {
            self::ACTION_STATUS_LOOKUP => 'application status check',
            default => 'continuing student enrollment',
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payloadMatches(
        array $payload,
        string $expectedAction,
        Student $student,
        string $normalizedEmail,
        string $normalizedNumber,
        ?int $schoolId,
        ?string $sessionId,
    ): bool {
        $expiresAt = (int) ($payload['expires_at'] ?? 0);
        if ($expiresAt < now()->getTimestamp()) {
            return false;
        }

        if (($payload['action'] ?? null) !== $expectedAction) {
            return false;
        }

        if (($payload['student_pk'] ?? null) !== (int) $student->id) {
            return false;
        }

        if (! array_key_exists('school_id', $payload) || $payload['school_id'] !== $schoolId) {
            return false;
        }

        $tenantSchoolId = app(TenantContext::class)->getCurrentSchoolId();
        if ($tenantSchoolId !== null && $payload['school_id'] !== $tenantSchoolId) {
            return false;
        }

        if (! hash_equals((string) ($payload['email_hash'] ?? ''), $this->hash($normalizedEmail))) {
            return false;
        }

        if (! hash_equals((string) ($payload['student_number_hash'] ?? ''), $this->hash($normalizedNumber))) {
            return false;
        }

        $storedSessionHash = $payload['session_hash'] ?? null;
        if ($storedSessionHash !== null) {
            $currentSessionHash = $this->sessionHash($sessionId);
            if ($currentSessionHash === null || ! hash_equals((string) $storedSessionHash, $currentSessionHash)) {
                return false;
            }
        }

        return true;
    }

    private function resolveEffectiveSchoolId(Student $student): ?int
    {
        if ($student->school_id !== null) {
            return (int) $student->school_id;
        }

        return app(TenantContext::class)->getCurrentSchoolId();
    }

    private function isCandidateProofToken(string $token): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', $token) === 1;
    }

    private function sessionHash(?string $sessionId): ?string
    {
        if ($sessionId === null || $sessionId === '') {
            return null;
        }

        return $this->hash($sessionId);
    }

    private function hash(string $value): string
    {
        return hash_hmac('sha256', $value, $this->hmacKey());
    }

    private function hmacKey(): string
    {
        $key = (string) config('app.key', '');
        if ($key === '') {
            throw new LogicException('Enrollment identity proofs require APP_KEY to be configured.');
        }

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(mb_substr($key, 7), true);
            if ($decoded !== false && $decoded !== '') {
                return $decoded;
            }
        }

        return $key;
    }

    private function otpCacheKey(
        string $action,
        string $normalizedEmail,
        string $normalizedNumber,
        ?int $schoolId,
        ?string $sessionHash,
    ): string {
        $schoolSegment = $schoolId === null ? 'none' : (string) $schoolId;
        $sessionSegment = $sessionHash ?? 'none';

        return 'enrollment_otp:'.$this->hash(implode('|', [$action, $schoolSegment, $sessionSegment, $normalizedEmail, $normalizedNumber]));
    }

    private function proofCacheKey(string $tokenHash): string
    {
        return 'enrollment_proof:'.$tokenHash;
    }

    private function atomicCache(): CacheRepository
    {
        $cache = Cache::store();
        $store = $cache->getStore();

        if ($store instanceof FailoverStore || (! method_exists($store, 'add') && ! ($store instanceof ArrayStore))) {
            throw new LogicException('Enrollment identity proofs require a single cache store that supports atomic add.');
        }

        return $cache;
    }

    private function withLock(CacheRepository $cache, string $lockKey, callable $callback): bool
    {
        $store = $cache->getStore();
        if ($store instanceof LockProvider) {
            return (bool) $store->lock($lockKey, 5)->block(3, $callback);
        }

        return (bool) $callback();
    }
}
