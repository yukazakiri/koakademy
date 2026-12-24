<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Filament\Auth\MultiFactor\SecurityAwareAppAuthentication;
use App\Models\EmailChangeRequest;
use App\Models\Faculty;
use App\Models\Student;
use App\Models\User;
use App\Notifications\EmailChangeReauthCodeNotification;
use App\Notifications\EmailChangeRequestedNotification;
use App\Notifications\SecurityActivityNotification;
use App\Notifications\VerifyEmailChangeNotification;
use App\Services\UserSecurityActivityService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use STS\FilamentImpersonate\Facades\Impersonation;
use Throwable;

final class AccountEmailChangeService
{
    public const int EXPIRY_MINUTES = 60;

    public const int REAUTH_OTP_TTL_SECONDS = 600;

    public const int REAUTH_OTP_COOLDOWN_SECONDS = 30;

    public const int REAUTH_OTP_MAX_ATTEMPTS = 5;

    private const string REAUTH_OTP_CACHE_PREFIX = 'email_change_reauth_otp:';

    private const string REAUTH_OTP_COOLDOWN_PREFIX = 'email_change_reauth_cooldown:';

    public function __construct(
        private readonly SecurityAwareAppAuthentication $appAuthentication,
        private readonly TwoFactorAttemptService $twoFactorAttempts,
    ) {}

    public function normalizeEmail(string $email): string
    {
        return mb_strtolower(mb_trim($email));
    }

    public function isEmailChange(User $user, string $proposedEmail): bool
    {
        return $this->normalizeEmail($proposedEmail) !== $this->normalizeEmail((string) $user->email);
    }

    public function ensureNotImpersonating(Request $request): void
    {
        if ($request->hasSession() && ($request->session()->has('impersonator_id') || Impersonation::isImpersonating())) {
            abort(403, 'Impersonated sessions cannot change account email addresses.');
        }
    }

    public function pendingFor(User $user): ?EmailChangeRequest
    {
        return EmailChangeRequest::query()
            ->where('user_id', $user->id)
            ->whereNull('confirmed_at')
            ->whereNull('cancelled_at')
            ->where('expires_at', '>', now())
            ->where('session_version', (int) ($user->session_version ?? 0))
            ->whereRaw('LOWER(TRIM(current_email)) = ?', [$this->normalizeEmail((string) $user->email)])
            ->latest('id')
            ->first();
    }

    /**
     * @return array{new_email: string, expires_at: string}|null
     */
    public function pendingPayload(User $user): ?array
    {
        $pending = $this->pendingFor($user);

        if (! $pending instanceof EmailChangeRequest) {
            return null;
        }

        return [
            'new_email' => $pending->new_email,
            'expires_at' => $pending->expires_at->toIso8601String(),
        ];
    }

    /**
     * Send a single-use HMAC-hashed OTP to the current verified email address
     * for social-only (passwordless) accounts to authorize an email change.
     */
    public function sendReauthCode(User $user, Request $request): void
    {
        $this->ensureNotImpersonating($request);

        if ($user->hasProvisionedPassword()) {
            throw ValidationException::withMessages([
                'reauth_code' => 'Please confirm your current password to change your email address.',
            ]);
        }

        if ($user->email_verified_at === null) {
            throw ValidationException::withMessages([
                'reauth_code' => 'Your current email address must be verified before requesting a verification code. Use your authenticator app if enabled.',
            ]);
        }

        $cooldownKey = self::REAUTH_OTP_COOLDOWN_PREFIX.$user->id;
        if (! Cache::add($cooldownKey, true, now()->addSeconds(self::REAUTH_OTP_COOLDOWN_SECONDS))) {
            throw ValidationException::withMessages([
                'reauth_code' => 'Please wait before requesting another verification code.',
            ]);
        }

        $code = mb_str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = now()->addSeconds(self::REAUTH_OTP_TTL_SECONDS);

        Cache::put($this->reauthOtpKey($user), [
            'code_hash' => $this->hashOtp($user, $code),
            'current_email' => $this->normalizeEmail((string) $user->email),
            'session_version' => (int) ($user->session_version ?? 0),
            'attempts' => 0,
            'locked' => false,
            'expires_at' => $expiresAt->getTimestamp(),
        ], $expiresAt);

        Notification::route('mail', (string) $user->email)->notify(
            new EmailChangeReauthCodeNotification(
                code: $code,
                expiresInMinutes: (int) ceil(self::REAUTH_OTP_TTL_SECONDS / 60),
            )
        );
    }

    /**
     * Verify recent strong reauthentication AND target email availability
     * before any profile fields are saved or any pending change is stored.
     *
     * @return array{reauth_otp_key: string|null, reauth_otp_payload: array<string, mixed>|null}
     */
    public function prepareEmailChange(
        User $user,
        string $proposedEmail,
        Request $request,
        ?int $ignoreStudentId = null,
        ?string $ignoreFacultyId = null,
    ): array {
        $this->ensureNotImpersonating($request);

        // Verify strong reauthentication FIRST so an attacker without credentials
        // cannot use email uniqueness errors as an enumeration oracle.
        $reauthContext = $this->verifyStrongReauthentication($user, $request);

        $currentEmail = $this->normalizeEmail((string) $user->email);
        $newEmail = $this->normalizeEmail($proposedEmail);

        if ($newEmail === '' || $newEmail === $currentEmail) {
            throw ValidationException::withMessages([
                'email' => 'Please enter a different email address.',
            ]);
        }

        $this->assertEmailAvailable($user, $newEmail, $ignoreStudentId, $ignoreFacultyId);

        return $reauthContext;
    }

    /**
     * Persist a pending email change request (superseding any prior pending request).
     * Call dispatchNotifications() only AFTER the surrounding DB transaction commits.
     *
     * @param  array{reauth_otp_key?: string|null, reauth_otp_payload?: array<string, mixed>|null}  $reauthContext
     * @return array{request: EmailChangeRequest, raw_confirm_token: string, raw_cancel_token: string}
     */
    public function createPendingRequest(
        User $user,
        string $proposedEmail,
        Request $request,
        array $reauthContext = [],
    ): array {
        $this->consumeReauthOtpIfUsed($reauthContext);

        $currentEmail = $this->normalizeEmail((string) $user->email);
        $newEmail = $this->normalizeEmail($proposedEmail);
        $rawConfirmToken = bin2hex(random_bytes(32));
        $rawCancelToken = bin2hex(random_bytes(32));
        $confirmTokenHash = $this->hashToken($rawConfirmToken);
        $cancelTokenHash = $this->hashToken($rawCancelToken);

        $changeRequest = DB::transaction(function () use (
            $user,
            $currentEmail,
            $newEmail,
            $confirmTokenHash,
            $cancelTokenHash,
            $request,
        ): EmailChangeRequest {
            $this->acquireSqliteWriteLock();

            /** @var User|null $lockedUser */
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->first();
            if (
                ! $lockedUser instanceof User
                || $lockedUser->suspended_at !== null
                || $this->normalizeEmail((string) $lockedUser->email) !== $currentEmail
            ) {
                throw ValidationException::withMessages([
                    'email' => 'Your account state changed. Please refresh and try again.',
                ]);
            }

            // Supersede any existing pending requests so older links cannot apply later.
            EmailChangeRequest::query()
                ->where('user_id', $lockedUser->id)
                ->whereNull('confirmed_at')
                ->whereNull('cancelled_at')
                ->update([
                    'cancelled_at' => now(),
                    'updated_at' => now(),
                ]);

            $model = new EmailChangeRequest;
            $model->forceFill([
                'user_id' => $lockedUser->id,
                'current_email' => $currentEmail,
                'new_email' => $newEmail,
                'confirm_token_hash' => $confirmTokenHash,
                'cancel_token_hash' => $cancelTokenHash,
                'session_version' => (int) ($lockedUser->session_version ?? 0),
                'requested_ip' => $request->ip(),
                'requested_user_agent' => mb_substr((string) $request->userAgent(), 0, 512) ?: null,
                'expires_at' => now()->addMinutes(self::EXPIRY_MINUTES),
            ])->save();

            return $model;
        });

        return [
            'request' => $changeRequest,
            'raw_confirm_token' => $rawConfirmToken,
            'raw_cancel_token' => $rawCancelToken,
        ];
    }

    /**
     * Send verification to the proposed new mailbox and a security notice with
     * a cancel link to the current mailbox after the DB transaction commits.
     *
     * @param  array{request: EmailChangeRequest, raw_confirm_token: string, raw_cancel_token: string}  $pending
     */
    public function dispatchNotifications(User $user, array $pending, Request $request, ?string $guard = null): void
    {
        /** @var EmailChangeRequest $changeRequest */
        $changeRequest = $pending['request'];
        $confirmUrl = route('email-change.verify', ['token' => $pending['raw_confirm_token']]);
        $cancelUrl = route('email-change.cancel', ['token' => $pending['raw_cancel_token']]);

        try {
            app(UserSecurityActivityService::class)->record(
                $user,
                'email_change_requested',
                'success',
                guard: $guard,
            );
        } catch (Throwable) {
            // Do not fail a committed request if activity logging is unavailable.
        }

        Notification::route('mail', $changeRequest->new_email)->notify(
            new VerifyEmailChangeNotification(
                confirmUrl: $confirmUrl,
                newEmail: $changeRequest->new_email,
                maskedCurrentEmail: $this->maskEmail($changeRequest->current_email),
                expiresInMinutes: self::EXPIRY_MINUTES,
                requestIp: $request->ip(),
            )
        );

        Notification::route('mail', $changeRequest->current_email)->notify(
            new EmailChangeRequestedNotification(
                currentEmail: $changeRequest->current_email,
                newEmail: $changeRequest->new_email,
                cancelUrl: $cancelUrl,
                expiresInMinutes: self::EXPIRY_MINUTES,
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            )
        );
    }

    public function findPendingByConfirmToken(string $rawToken): ?EmailChangeRequest
    {
        return $this->findPendingByTokenColumn('confirm_token_hash', $rawToken);
    }

    public function findPendingByCancelToken(string $rawToken): ?EmailChangeRequest
    {
        return $this->findPendingByTokenColumn('cancel_token_hash', $rawToken);
    }

    /**
     * Atomically verify and apply a pending email change.
     *
     * @return array{status: 'confirmed'|'invalid'|'conflict', user: User|null, previous_email: string|null, new_email: string|null}
     */
    public function confirm(string $rawToken, Request $request): array
    {
        if (! $this->isValidRawToken($rawToken)) {
            return ['status' => 'invalid', 'user' => null, 'previous_email' => null, 'new_email' => null];
        }

        $tokenHash = $this->hashToken($rawToken);

        try {
            $result = DB::transaction(function () use ($tokenHash): array {
                $this->acquireSqliteWriteLock();

                /** @var EmailChangeRequest|null $changeRequest */
                $changeRequest = EmailChangeRequest::query()
                    ->where('confirm_token_hash', $tokenHash)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $changeRequest instanceof EmailChangeRequest
                    || ! hash_equals($changeRequest->confirm_token_hash, $tokenHash)
                    || ! $changeRequest->isPending()
                ) {
                    return ['status' => 'invalid', 'user' => null, 'previous_email' => null, 'new_email' => null];
                }

                /** @var User|null $user */
                $user = User::query()->whereKey($changeRequest->user_id)->lockForUpdate()->first();

                if (
                    ! $user instanceof User
                    || $user->suspended_at !== null
                    || (int) ($user->session_version ?? 0) !== (int) $changeRequest->session_version
                    || $this->normalizeEmail((string) $user->email) !== $this->normalizeEmail($changeRequest->current_email)
                ) {
                    return ['status' => 'invalid', 'user' => null, 'previous_email' => null, 'new_email' => null];
                }

                $previousEmail = (string) $user->email;
                $previousNormalized = $this->normalizeEmail($previousEmail);
                $newEmail = $this->normalizeEmail($changeRequest->new_email);

                $student = $user->role?->isStudent()
                    ? Student::withoutSchoolScope()->where('user_id', $user->id)->first()
                    : null;
                $faculty = $user->isFaculty()
                    ? $this->findFacultyForUser($user, $previousNormalized)
                    : null;

                if ($this->emailIsTakenByAnother($user, $newEmail, $student?->id, $faculty?->id)) {
                    EmailChangeRequest::query()
                        ->whereKey($changeRequest->id)
                        ->whereNull('confirmed_at')
                        ->whereNull('cancelled_at')
                        ->update([
                            'cancelled_at' => now(),
                            'updated_at' => now(),
                        ]);

                    return ['status' => 'conflict', 'user' => null, 'previous_email' => $previousEmail, 'new_email' => $newEmail];
                }

                $claimed = EmailChangeRequest::query()
                    ->whereKey($changeRequest->id)
                    ->whereNull('confirmed_at')
                    ->whereNull('cancelled_at')
                    ->where('expires_at', '>', now())
                    ->update([
                        'confirmed_at' => now(),
                        'updated_at' => now(),
                    ]);

                if ($claimed !== 1) {
                    return ['status' => 'invalid', 'user' => null, 'previous_email' => null, 'new_email' => null];
                }

                // Cancel any other lingering requests for this user.
                EmailChangeRequest::query()
                    ->where('user_id', $user->id)
                    ->whereKeyNot($changeRequest->id)
                    ->whereNull('confirmed_at')
                    ->whereNull('cancelled_at')
                    ->update([
                        'cancelled_at' => now(),
                        'updated_at' => now(),
                    ]);

                $nextSessionVersion = ((int) ($user->session_version ?? 0)) + 1;

                $user->forceFill([
                    'email' => $newEmail,
                    'email_verified_at' => now(),
                    'session_version' => $nextSessionVersion,
                    'remember_token' => Str::random(60),
                ])->save();

                if ($faculty instanceof Faculty) {
                    $faculty->forceFill(['email' => $newEmail])->save();
                }

                if ($student instanceof Student) {
                    $student->forceFill(['email' => $newEmail])->save();
                }

                $resetTable = (string) config('auth.passwords.users.table', 'password_reset_tokens');
                DB::table($resetTable)
                    ->whereRaw('LOWER(TRIM(email)) IN (?, ?)', [$previousNormalized, $newEmail])
                    ->delete();

                $user->tokens()->delete();
                $user->revokeMcpOAuthTokens();

                return [
                    'status' => 'confirmed',
                    'user' => $user,
                    'previous_email' => $previousEmail,
                    'new_email' => $newEmail,
                ];
            });
        } catch (UniqueConstraintViolationException) {
            return ['status' => 'conflict', 'user' => null, 'previous_email' => null, 'new_email' => null];
        }

        if ($result['status'] !== 'confirmed' || ! $result['user'] instanceof User) {
            return $result;
        }

        /** @var User $user */
        $user = $result['user'];
        $previousEmail = (string) $result['previous_email'];
        $newEmail = (string) $result['new_email'];

        if (
            $request->hasSession()
            && $request->user() instanceof User
            && (int) $request->user()->getAuthIdentifier() === (int) $user->getAuthIdentifier()
            && ! $request->session()->has('impersonator_id')
            && ! Impersonation::isImpersonating()
        ) {
            $request->session()->regenerate();
            $request->session()->put('user_session_version', (int) $user->session_version);
        }

        try {
            app(UserSecurityActivityService::class)->record($user, 'email_changed', 'success');
        } catch (Throwable) {
            // Do not fail a committed email change if activity logging is unavailable.
        }

        if ($previousEmail !== '' && $this->normalizeEmail($previousEmail) !== $newEmail) {
            Notification::route('mail', $previousEmail)->notify(new SecurityActivityNotification(
                actionTitle: 'Account Email Address Changed',
                actionSummary: "The email address on your account was changed from {$previousEmail} to {$newEmail}.",
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            ));
        }

        return $result;
    }

    public function cancelByToken(string $rawToken, Request $request): bool
    {
        if (! $this->isValidRawToken($rawToken)) {
            return false;
        }

        $tokenHash = $this->hashToken($rawToken);

        $cancelledUser = DB::transaction(function () use ($tokenHash): ?User {
            $this->acquireSqliteWriteLock();

            /** @var EmailChangeRequest|null $changeRequest */
            $changeRequest = EmailChangeRequest::query()
                ->where('cancel_token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if (
                ! $changeRequest instanceof EmailChangeRequest
                || ! hash_equals($changeRequest->cancel_token_hash, $tokenHash)
                || ! $changeRequest->isPending()
            ) {
                return null;
            }

            /** @var User|null $user */
            $user = User::query()->whereKey($changeRequest->user_id)->lockForUpdate()->first();
            if (
                ! $user instanceof User
                || $user->suspended_at !== null
                || (int) ($user->session_version ?? 0) !== (int) $changeRequest->session_version
                || $this->normalizeEmail((string) $user->email) !== $this->normalizeEmail($changeRequest->current_email)
            ) {
                return null;
            }

            $updated = EmailChangeRequest::query()
                ->whereKey($changeRequest->id)
                ->whereNull('confirmed_at')
                ->whereNull('cancelled_at')
                ->where('expires_at', '>', now())
                ->update([
                    'cancelled_at' => now(),
                    'updated_at' => now(),
                ]);

            return $updated === 1 ? $user : null;
        });

        if (! $cancelledUser instanceof User) {
            return false;
        }

        try {
            app(UserSecurityActivityService::class)->record($cancelledUser, 'email_change_cancelled', 'success');
        } catch (Throwable) {
            // Do not fail cancellation if activity logging is unavailable.
        }

        return true;
    }

    public function cancelPendingForUser(User $user, Request $request): int
    {
        $this->ensureNotImpersonating($request);

        $count = EmailChangeRequest::query()
            ->where('user_id', $user->id)
            ->whereNull('confirmed_at')
            ->whereNull('cancelled_at')
            ->update([
                'cancelled_at' => now(),
                'updated_at' => now(),
            ]);

        if ($count > 0) {
            try {
                app(UserSecurityActivityService::class)->record($user, 'email_change_cancelled', 'success');
            } catch (Throwable) {
                // Do not fail cancellation if activity logging is unavailable.
            }
        }

        return $count;
    }

    public function maskEmail(string $email): string
    {
        if (! str_contains($email, '@')) {
            return $email;
        }

        [$local, $domain] = explode('@', $email, 2);
        $visible = mb_substr($local, 0, min(2, mb_strlen($local)));

        return $visible.'•••@'.$domain;
    }

    public function assertEmailAvailable(
        User $user,
        string $normalizedNewEmail,
        ?int $ignoreStudentId = null,
        ?string $ignoreFacultyId = null,
    ): void {
        if ($this->emailIsTakenByAnother($user, $normalizedNewEmail, $ignoreStudentId, $ignoreFacultyId)) {
            throw ValidationException::withMessages([
                'email' => 'The email has already been taken.',
            ]);
        }
    }

    public function findFacultyForUser(User $user, string $normalizedEmail): ?Faculty
    {
        if (filled($user->record_id) && Str::isUuid((string) $user->record_id)) {
            $byRecordId = Faculty::withoutSchoolScope()->find((string) $user->record_id);
            if ($byRecordId instanceof Faculty) {
                return $byRecordId;
            }
        }

        $query = Faculty::withoutSchoolScope()
            ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail]);

        if ($user->school_id !== null) {
            return $query
                ->where(static function ($scope) use ($user): void {
                    $scope->where('school_id', $user->school_id)->orWhereNull('school_id');
                })
                ->orderByRaw('CASE WHEN school_id = ? THEN 0 ELSE 1 END', [$user->school_id])
                ->first();
        }

        return $query->first();
    }

    /**
     * @return array{reauth_otp_key: string|null, reauth_otp_payload: array<string, mixed>|null}
     */
    private function verifyStrongReauthentication(User $user, Request $request): array
    {
        if ($user->hasProvisionedPassword()) {
            $rawPassword = $request->input('current_password');
            $password = is_string($rawPassword) ? $rawPassword : '';

            if ($password === '') {
                throw ValidationException::withMessages([
                    'current_password' => 'Please confirm your current password to change your email address.',
                ]);
            }

            if (! Hash::check($password, (string) $user->password)) {
                throw ValidationException::withMessages([
                    'current_password' => 'The current password is incorrect.',
                ]);
            }

            return ['reauth_otp_key' => null, 'reauth_otp_payload' => null];
        }

        // Social-only / passwordless accounts cannot spoof an empty or placeholder password.
        $rawTotp = $request->input('totp_code');
        if (is_string($rawTotp) && mb_trim($rawTotp) !== '') {
            $secret = $user->getAppAuthenticationSecret();
            if (! filled($secret)) {
                throw ValidationException::withMessages([
                    'totp_code' => 'Authenticator app verification is not enabled on this account.',
                ]);
            }

            $attemptKey = 'email-change-totp:'.$user->id;
            if ($this->twoFactorAttempts->tooManyAttempts($attemptKey)) {
                throw ValidationException::withMessages([
                    'totp_code' => 'Too many invalid verification attempts. Please try again later.',
                ]);
            }

            $code = preg_replace('/[\s-]+/', '', $rawTotp) ?? '';
            if ($code === '' || ! $this->appAuthentication->verifyCode($code, $secret, shouldPreventCodeReuse: true)) {
                $this->twoFactorAttempts->recordFailure($attemptKey);

                throw ValidationException::withMessages([
                    'totp_code' => 'The provided authenticator verification code was invalid.',
                ]);
            }

            $this->twoFactorAttempts->recordSuccess($attemptKey);

            return ['reauth_otp_key' => null, 'reauth_otp_payload' => null];
        }

        $rawOtp = $request->input('reauth_code');
        $otp = is_string($rawOtp) ? (preg_replace('/[\s-]+/', '', $rawOtp) ?? '') : '';

        if ($otp === '') {
            throw ValidationException::withMessages([
                'reauth_code' => 'Please verify your identity with the one-time code sent to your current email address or your authenticator app.',
            ]);
        }

        $otpKey = $this->reauthOtpKey($user);
        $payload = Cache::get($otpKey);

        if (
            ! is_array($payload)
            || ($payload['locked'] ?? false) === true
            || ! is_string($payload['code_hash'] ?? null)
            || (int) ($payload['expires_at'] ?? 0) <= now()->getTimestamp()
            || ($payload['current_email'] ?? null) !== $this->normalizeEmail((string) $user->email)
            || (int) ($payload['session_version'] ?? -1) !== (int) ($user->session_version ?? 0)
        ) {
            throw ValidationException::withMessages([
                'reauth_code' => 'Your verification code has expired or is unavailable. Please request a new code.',
            ]);
        }

        if (! hash_equals($payload['code_hash'], $this->hashOtp($user, $otp))) {
            $attempts = ((int) ($payload['attempts'] ?? 0)) + 1;
            $locked = $attempts >= self::REAUTH_OTP_MAX_ATTEMPTS;
            $remaining = max(1, (int) $payload['expires_at'] - now()->getTimestamp());

            $payload['attempts'] = $attempts;
            $payload['locked'] = $locked;
            Cache::put($otpKey, $payload, $remaining);

            throw ValidationException::withMessages([
                'reauth_code' => $locked
                    ? 'Too many invalid verification codes. Please request a new code.'
                    : 'The verification code is invalid.',
            ]);
        }

        return ['reauth_otp_key' => $otpKey, 'reauth_otp_payload' => $payload];
    }

    /**
     * @param  array{reauth_otp_key?: string|null, reauth_otp_payload?: array<string, mixed>|null}  $reauthContext
     */
    private function consumeReauthOtpIfUsed(array $reauthContext): void
    {
        $otpKey = $reauthContext['reauth_otp_key'] ?? null;
        $payload = $reauthContext['reauth_otp_payload'] ?? null;

        if (! is_string($otpKey) || ! is_array($payload)) {
            return;
        }

        $codeHash = (string) ($payload['code_hash'] ?? '');
        $ttl = max(60, ((int) ($payload['expires_at'] ?? 0)) - now()->getTimestamp() + 60);
        $consumedKey = "{$otpKey}:consumed:{$codeHash}";

        // Atomic single-use claim prevents concurrent requests from reusing the same OTP.
        if (! Cache::add($consumedKey, true, $ttl)) {
            throw ValidationException::withMessages([
                'reauth_code' => 'This verification code has already been used. Please request a new code.',
            ]);
        }

        Cache::forget($otpKey);
    }

    private function findPendingByTokenColumn(string $column, string $rawToken): ?EmailChangeRequest
    {
        if (! $this->isValidRawToken($rawToken)) {
            return null;
        }

        $tokenHash = $this->hashToken($rawToken);

        /** @var EmailChangeRequest|null $changeRequest */
        $changeRequest = EmailChangeRequest::query()
            ->where($column, $tokenHash)
            ->first();

        if (
            ! $changeRequest instanceof EmailChangeRequest
            || ! hash_equals((string) $changeRequest->getAttribute($column), $tokenHash)
            || ! $changeRequest->isPending()
        ) {
            return null;
        }

        /** @var User|null $user */
        $user = User::query()->find($changeRequest->user_id);

        if (
            ! $user instanceof User
            || $user->suspended_at !== null
            || (int) ($user->session_version ?? 0) !== (int) $changeRequest->session_version
            || $this->normalizeEmail((string) $user->email) !== $this->normalizeEmail($changeRequest->current_email)
        ) {
            return null;
        }

        $changeRequest->setRelation('user', $user);

        return $changeRequest;
    }

    private function emailIsTakenByAnother(
        User $user,
        string $normalizedNewEmail,
        ?int $ignoreStudentId = null,
        ?string $ignoreFacultyId = null,
    ): bool {
        // Include soft-deleted users because users.email has a database-level unique index.
        if (
            DB::table('users')
                ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedNewEmail])
                ->where('id', '!=', $user->id)
                ->exists()
        ) {
            return true;
        }

        if (
            Student::withoutSchoolScope()
                ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedNewEmail])
                ->when($ignoreStudentId !== null, static fn ($query) => $query->where('id', '!=', $ignoreStudentId))
                ->exists()
        ) {
            return true;
        }

        return Faculty::withoutSchoolScope()
            ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedNewEmail])
            ->when($ignoreFacultyId !== null, static fn ($query) => $query->where('id', '!=', $ignoreFacultyId))
            ->exists();
    }

    private function acquireSqliteWriteLock(): void
    {
        $connection = (new User)->getConnection();
        if ($connection->getDriverName() === 'sqlite') {
            $connection->table((new User)->getTable())->where('id', -1)->update(['session_version' => 0]);
        }
    }

    private function isValidRawToken(string $rawToken): bool
    {
        return $rawToken !== '' && mb_strlen($rawToken) <= 128;
    }

    private function reauthOtpKey(User $user): string
    {
        return self::REAUTH_OTP_CACHE_PREFIX.$user->id;
    }

    private function hashToken(string $rawToken): string
    {
        return hash_hmac('sha256', $rawToken, $this->hmacKey());
    }

    private function hashOtp(User $user, string $otp): string
    {
        return hash_hmac('sha256', $user->id.'|'.$otp, $this->hmacKey());
    }

    private function hmacKey(): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('Application key is required to hash email change tokens.');
        }

        return $key;
    }
}
