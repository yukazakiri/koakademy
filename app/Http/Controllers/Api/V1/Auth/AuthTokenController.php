<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Filament\Auth\MultiFactor\SecurityAwareAppAuthentication;
use App\Filament\Auth\MultiFactor\SecurityAwareEmailAuthentication;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\MobileChallengeRequest;
use App\Http\Requests\Api\V1\MobileForgotPasswordRequest;
use App\Http\Requests\Api\V1\MobileLoginRequest;
use App\Http\Requests\Api\V1\MobileResetPasswordRequest;
use App\Http\Requests\Api\V1\UpdateMobilePasswordRequest;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use App\Notifications\FilamentEmailAuthenticationCode;
use App\Notifications\SecurityActivityNotification;
use App\Services\AdministratorUserAccessService;
use App\Services\Auth\LoginAttemptService;
use App\Services\Auth\MobileTokenAuthService;
use App\Services\Auth\PendingMfaChallengeService;
use App\Services\Auth\TwoFactorAttemptService;
use App\Services\UserSecurityActivityService;
use App\Support\ConfiguresPasskeysForRequest;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Support\WebAuthn;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

final class AuthTokenController extends Controller
{
    use ConfiguresPasskeysForRequest;

    private const string CHALLENGE_PREFIX = MobileTokenAuthService::CHALLENGE_PREFIX;

    public function __construct(
        private readonly SecurityAwareAppAuthentication $appAuthentication,
        private readonly SecurityAwareEmailAuthentication $emailAuthentication,
        private readonly LoginAttemptService $loginAttempts,
        private readonly TwoFactorAttemptService $twoFactorAttempts,
        private readonly MobileTokenAuthService $mobileAuth,
        private readonly PendingMfaChallengeService $pendingMfa,
        private readonly AdministratorUserAccessService $access,
    ) {}

    public function login(MobileLoginRequest $request): JsonResponse
    {
        $email = mb_strtolower(mb_trim((string) $request->validated('email')));
        $ip = (string) $request->ip();

        if ($this->loginAttempts->tooManyAttempts($email, $ip)) {
            return response()->json([
                'error' => true,
                'message' => 'Too many failed sign-in attempts. Please try again later.',
                'code' => 'AUTHENTICATION_LOCKED',
            ], 429);
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $user instanceof User || ! Hash::check((string) $request->validated('password'), $user->password)) {
            $this->loginAttempts->recordFailure($email, $ip);

            if ($user instanceof User) {
                app(UserSecurityActivityService::class)->record($user, 'sign_in_failed', 'failure', guard: 'sanctum');
            }

            return response()->json([
                'error' => true,
                'message' => 'The provided credentials are invalid.',
                'code' => 'AUTHENTICATION_FAILED',
            ], 401);
        }

        $this->loginAttempts->recordSuccess($email, $ip);

        return $this->mobileAuth->issueMobileResponse($user, (string) $request->validated('device_name'));
    }

    public function sendEmailChallenge(MobileChallengeRequest $request): JsonResponse
    {
        $challengeId = (string) $request->validated('challenge_id');
        $challenge = $this->readRawChallenge($challengeId);
        $parsed = $this->pendingMfa->parseMobileChallenge($challenge);

        if ($parsed === null || $this->pendingMfa->isExpired($parsed)) {
            $this->pendingMfa->clearMobileChallenge($challengeId);

            return $this->invalidatedChallengeResponse();
        }

        $user = DB::transaction(function () use ($parsed): ?User {
            $locked = PendingMfaChallengeService::lockUser($parsed['user_id']);

            return $this->pendingMfa->matchesUser($parsed, $locked) ? $locked : null;
        });

        if (! $user instanceof User) {
            $this->pendingMfa->clearMobileChallenge($challengeId);

            return $this->invalidatedChallengeResponse();
        }

        abort_unless($this->emailAuthentication->isEnabled($user) && filled($user->email), 404, 'Authentication challenge not found.');

        $cooldownKey = self::CHALLENGE_PREFIX.'email-cooldown:'.$user->getKey();
        if (Cache::has($cooldownKey)) {
            return response()->json([
                'error' => true,
                'message' => 'Please wait before requesting another email verification code.',
                'code' => 'CHALLENGE_EMAIL_COOLDOWN',
            ], 429);
        }

        $remainingSeconds = max(1, min(240, $parsed['expires_at'] - now()->getTimestamp()));
        $code = mb_str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put(self::CHALLENGE_PREFIX.$challengeId.MobileTokenAuthService::CHALLENGE_CODE_SUFFIX, Hash::make($code), now()->addSeconds($remainingSeconds));
        Cache::put($cooldownKey, true, now()->addSeconds(30));
        $user->notify(new FilamentEmailAuthenticationCode($code, (int) ceil($remainingSeconds / 60)));

        return response()->json(['message' => 'An authentication code was sent to the account email address.']);
    }

    /**
     * Issue user-scoped WebAuthn assertion options bound to a pending mobile MFA challenge.
     */
    public function passkeyChallengeOptions(MobileChallengeRequest $request, GenerateVerificationOptions $generate): JsonResponse
    {
        $challengeId = (string) $request->validated('challenge_id');
        $challenge = $this->readRawChallenge($challengeId);
        $parsed = $this->pendingMfa->parseMobileChallenge($challenge);

        if ($parsed === null || $this->pendingMfa->isExpired($parsed)) {
            $this->pendingMfa->clearMobileChallenge($challengeId);

            return $this->invalidatedChallengeResponse();
        }

        $user = DB::transaction(function () use ($parsed): ?User {
            $locked = PendingMfaChallengeService::lockUser($parsed['user_id']);

            return $this->pendingMfa->matchesUser($parsed, $locked) ? $locked : null;
        });

        if (! $user instanceof User) {
            $this->pendingMfa->clearMobileChallenge($challengeId);

            return $this->invalidatedChallengeResponse();
        }

        if ($this->twoFactorAttempts->tooManyAttempts((string) $user->getKey())) {
            $this->pendingMfa->clearMobileChallenge($challengeId);

            return $this->challengeLockedResponse();
        }

        abort_unless($user->passkeys()->exists(), 404, 'Authentication challenge not found.');

        $this->configurePasskeysForRequest($request, includeMobileOrigins: true);

        $options = $generate($user);
        $remainingSeconds = max(1, $parsed['expires_at'] - now()->getTimestamp());

        Cache::put(
            self::CHALLENGE_PREFIX.$challengeId.MobileTokenAuthService::CHALLENGE_PASSKEY_OPTIONS_SUFFIX,
            [
                'user_id' => $user->getKey(),
                'options' => WebAuthn::toJson($options),
            ],
            now()->addSeconds($remainingSeconds),
        );

        return response()->json([
            'data' => [
                'challenge_id' => $challengeId,
                'options' => WebAuthn::toBrowserArray($options),
            ],
        ], 200, [
            'Cache-Control' => 'no-store',
        ]);
    }

    public function verifyChallenge(MobileChallengeRequest $request, VerifyPasskey $verify): JsonResponse
    {
        $challengeId = (string) $request->validated('challenge_id');
        $rawInitial = $this->readRawChallenge($challengeId);
        $initialChallenge = $this->pendingMfa->parseMobileChallenge($rawInitial);

        if ($initialChallenge === null || $this->pendingMfa->isExpired($initialChallenge)) {
            $this->pendingMfa->clearMobileChallenge($challengeId);

            return $this->invalidatedChallengeResponse();
        }

        $method = $request->validated('method');
        $recoveryCode = $request->validated('recovery_code');
        $rawCode = $request->validated('code');
        $code = is_string($rawCode) ? (preg_replace('/[\s-]+/', '', $rawCode) ?? '') : null;
        $hasPasskeyPayload = is_array($request->validated('credential'))
            || (is_string($request->validated('passkey')) && $request->validated('passkey') !== '');
        $requestedDeviceName = $request->validated('device_name');

        try {
            /** @var array{status: string, user?: User, attempt_key?: string, token?: NewAccessToken, passkey_options_missing?: bool} $result */
            $result = Cache::lock($this->pendingMfa->mobileLockKey($challengeId), 10)->block(5, function () use (
                $request,
                $verify,
                $challengeId,
                $method,
                $recoveryCode,
                $code,
                $hasPasskeyPayload,
                $requestedDeviceName,
            ): array {
                $challenge = $this->pendingMfa->parseMobileChallenge(Cache::get(self::CHALLENGE_PREFIX.$challengeId));
                if ($challenge === null) {
                    if (Cache::has(self::CHALLENGE_PREFIX.$challengeId)) {
                        $this->pendingMfa->clearMobileChallenge($challengeId);

                        return ['status' => 'invalidated'];
                    }

                    return ['status' => 'missing'];
                }

                if ($this->pendingMfa->isExpired($challenge)) {
                    $this->pendingMfa->clearMobileChallenge($challengeId);

                    return ['status' => 'invalidated'];
                }

                // Serialize verification and Sanctum token creation against concurrent
                // resets, password changes, suspensions, and revoke-all actions.
                return DB::transaction(function () use (
                    $request,
                    $verify,
                    $challengeId,
                    $challenge,
                    $method,
                    $recoveryCode,
                    $code,
                    $hasPasskeyPayload,
                    $requestedDeviceName,
                ): array {
                    $user = PendingMfaChallengeService::lockUser($challenge['user_id']);

                    if (! $this->pendingMfa->matchesUser($challenge, $user)) {
                        $this->pendingMfa->clearMobileChallenge($challengeId);

                        return ['status' => 'invalidated'];
                    }

                    $attemptKey = (string) $user->getKey();

                    // Scope attempt limits to the account rather than the ephemeral challenge_id
                    // so creating new challenges after knowing the password cannot reset guesses.
                    if ($this->twoFactorAttempts->tooManyAttempts($attemptKey)) {
                        $this->pendingMfa->clearMobileChallenge($challengeId);

                        return ['status' => 'locked'];
                    }

                    $verified = false;
                    $passkeyOptionsMissing = false;

                    if ($method === 'passkey' || ($method === null && $hasPasskeyPayload)) {
                        $optionsPayload = Cache::pull(self::CHALLENGE_PREFIX.$challengeId.MobileTokenAuthService::CHALLENGE_PASSKEY_OPTIONS_SUFFIX);

                        if (
                            ! is_array($optionsPayload)
                            || (string) ($optionsPayload['user_id'] ?? '') !== (string) $user->getKey()
                            || ! is_string($optionsPayload['options'] ?? null)
                            || $optionsPayload['options'] === ''
                        ) {
                            $passkeyOptionsMissing = true;
                        } elseif ($user->passkeys()->exists()) {
                            $this->configurePasskeysForRequest($request, includeMobileOrigins: true);

                            try {
                                $credential = $this->parsePasskeyCredential($request);
                                $passkey = $verify(
                                    $credential,
                                    WebAuthn::fromJson($optionsPayload['options'], PublicKeyCredentialRequestOptions::class),
                                    $user,
                                );
                                $verified = (string) $passkey->user_id === (string) $user->getKey();
                            } catch (InvalidPasskeyException|ValidationException) {
                                $verified = false;
                            } catch (Throwable $exception) {
                                Log::warning('Mobile two-factor passkey verification failed.', [
                                    'user_id' => $user->getKey(),
                                    'exception' => $exception->getMessage(),
                                ]);
                                $verified = false;
                            }
                        }
                    } elseif ($method === 'recovery_code' || ($method === null && is_string($recoveryCode) && $recoveryCode !== '')) {
                        if (is_string($recoveryCode) && $recoveryCode !== '' && $this->appAuthentication->isEnabled($user) && $this->mobileAuth->hasUsableRecoveryCodes($user)) {
                            $verified = $this->appAuthentication->verifyRecoveryCode($recoveryCode, $user);
                        }
                    } elseif ($method === 'authenticator') {
                        if (is_string($code) && $code !== '' && $this->appAuthentication->isEnabled($user)) {
                            $verified = $this->appAuthentication->verifyCode($code, $user->getAppAuthenticationSecret(), true);
                        }
                    } elseif ($method === 'email') {
                        if (is_string($code) && $code !== '' && $this->emailAuthentication->isEnabled($user)) {
                            $hash = Cache::get(self::CHALLENGE_PREFIX.$challengeId.MobileTokenAuthService::CHALLENGE_CODE_SUFFIX);
                            $verified = is_string($hash) && Hash::check($code, $hash);
                        }
                    } elseif (is_string($code) && $code !== '') {
                        if ($this->appAuthentication->isEnabled($user)) {
                            $verified = $this->appAuthentication->verifyCode($code, $user->getAppAuthenticationSecret(), true);
                        }

                        if (! $verified && $this->emailAuthentication->isEnabled($user)) {
                            $hash = Cache::get(self::CHALLENGE_PREFIX.$challengeId.MobileTokenAuthService::CHALLENGE_CODE_SUFFIX);
                            $verified = is_string($hash) && Hash::check($code, $hash);
                        }
                    }

                    if (! $verified) {
                        return [
                            'status' => 'failed',
                            'user' => $user,
                            'attempt_key' => $attemptKey,
                            'passkey_options_missing' => $passkeyOptionsMissing,
                        ];
                    }

                    $deviceName = (string) ($requestedDeviceName ?? $challenge['device_name']);
                    $token = $this->mobileAuth->issueToken($user, $deviceName);
                    $this->pendingMfa->clearMobileChallenge($challengeId);

                    return [
                        'status' => 'verified',
                        'user' => $user,
                        'attempt_key' => $attemptKey,
                        'token' => $token,
                    ];
                });
            });
        } catch (LockTimeoutException) {
            return response()->json([
                'error' => true,
                'message' => 'Authentication challenge is already being processed. Please try again.',
                'code' => 'CHALLENGE_BUSY',
            ], 409);
        }

        if ($result['status'] === 'missing') {
            abort(404, 'Authentication challenge not found.');
        }

        if ($result['status'] === 'invalidated') {
            return $this->invalidatedChallengeResponse();
        }

        if ($result['status'] === 'locked') {
            return $this->challengeLockedResponse();
        }

        if ($result['status'] === 'failed') {
            app(UserSecurityActivityService::class)->record($result['user'], 'mfa_failed', 'failure', guard: 'sanctum');
            $this->twoFactorAttempts->recordFailure($result['attempt_key']);

            if ($this->twoFactorAttempts->tooManyAttempts($result['attempt_key'])) {
                $this->pendingMfa->clearMobileChallenge($challengeId);

                return $this->challengeLockedResponse();
            }

            if ($result['passkey_options_missing'] ?? false) {
                return response()->json([
                    'error' => true,
                    'message' => 'This passkey challenge expired or was already used. Please request a new passkey prompt.',
                    'code' => 'PASSKEY_CHALLENGE_EXPIRED',
                ], 422);
            }

            return response()->json([
                'error' => true,
                'message' => 'The authentication code is invalid or expired.',
                'code' => 'CHALLENGE_FAILED',
            ], 422);
        }

        $this->twoFactorAttempts->recordSuccess($result['attempt_key']);
        app(UserSecurityActivityService::class)->record($result['user'], 'mfa_passed', 'success', guard: 'sanctum');

        return $this->mobileAuth->buildTokenResponse($result['user'], $result['token']);
    }

    public function me(): JsonResponse
    {
        return response()->json(['data' => new UserResource(request()->user())]);
    }

    /** Lightweight foreground presence heartbeat; TrackApiPresenceMiddleware records platform activity. */
    public function heartbeat(): JsonResponse
    {
        return response()->json(['ok' => true, 'ts' => now()->toIso8601String()]);
    }

    /**
     * Revoke the personal access token for the current authenticated device.
     */
    public function logout(): JsonResponse
    {
        $token = request()->user()?->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken, 403, 'A personal access token is required.');
        $token->delete();
        app(UserSecurityActivityService::class)->record(request()->user(), 'signed_out', 'success', guard: 'sanctum');

        return response()->json(['message' => 'The device was signed out.']);
    }

    public function logoutAll(): JsonResponse
    {
        $user = request()->user();
        if ($user instanceof User) {
            $this->access->revokeAll($user);
        }

        return response()->json(['message' => 'All mobile devices were signed out.']);
    }

    public function tokens(): JsonResponse
    {
        $tokens = request()->user()->tokens()->latest('id')->get()->map(fn ($token): array => [
            'id' => (int) $token->id,
            'name' => $token->name,
            'abilities' => $token->abilities,
            'last_used_at' => $token->last_used_at?->toIso8601String(),
            'expires_at' => $token->expires_at?->toIso8601String(),
            'created_at' => $token->created_at?->toIso8601String(),
        ]);

        return response()->json(['data' => $tokens]);
    }

    public function revokeToken(int $token): JsonResponse
    {
        $deleted = request()->user()->tokens()->whereKey($token)->delete();
        abort_unless($deleted > 0, 404, 'Token not found.');

        return response()->json(['message' => 'The device token was revoked.']);
    }

    public function forgotPassword(MobileForgotPasswordRequest $request): JsonResponse
    {
        Password::broker()->sendResetLink(['email' => $request->validated('email')]);

        return response()->json(['message' => 'If the account exists, a password reset link has been sent.']);
    }

    public function resetPassword(MobileResetPasswordRequest $request): JsonResponse
    {
        $status = Password::broker()->reset(
            $request->validated(),
            function (User $user, string $password): void {
                $updated = null;

                DB::transaction(function () use ($user, $password, &$updated): void {
                    $locked = PendingMfaChallengeService::lockUser($user->getKey());
                    if (! $locked instanceof User) {
                        return;
                    }

                    $locked->markPasswordProvisioned(true);
                    $locked->forceFill([
                        'password' => Hash::make($password),
                        'session_version' => ((int) ($locked->session_version ?? 0)) + 1,
                        'remember_token' => Str::random(60),
                    ])->save();
                    $locked->tokens()->delete();
                    $locked->revokeMcpOAuthTokens();
                    $updated = $locked;
                });

                if ($updated instanceof User) {
                    event(new PasswordReset($updated));
                }
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'error' => true,
                'message' => __($status),
                'code' => 'PASSWORD_RESET_FAILED',
            ], 422);
        }

        return response()->json(['message' => 'The password has been reset.']);
    }

    /**
     * Update account password and revoke other mobile access tokens.
     */
    public function updatePassword(UpdateMobilePasswordRequest $request): JsonResponse
    {
        $user = $request->user();
        $currentToken = $user->currentAccessToken();

        $updated = DB::transaction(function () use ($user, $currentToken, $request): User {
            $locked = PendingMfaChallengeService::lockUser($user->getKey());
            abort_unless($locked instanceof User, 404);

            $locked->markPasswordProvisioned(true);
            $locked->forceFill([
                'password' => Hash::make((string) $request->validated('password')),
                'session_version' => ((int) ($locked->session_version ?? 0)) + 1,
                'remember_token' => Str::random(60),
            ])->save();

            $tokens = $locked->tokens();
            if ($currentToken instanceof PersonalAccessToken) {
                $tokens->whereKeyNot($currentToken->getKey());
            }
            $tokens->delete();
            $locked->revokeMcpOAuthTokens();

            return $locked;
        });

        app(UserSecurityActivityService::class)->record($updated, 'password_changed', 'success', guard: 'sanctum');
        $updated->notify(new SecurityActivityNotification(
            actionTitle: 'Password Changed',
            actionSummary: 'Your account password was changed from the mobile app and other active sessions/tokens were signed out.',
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        ));

        return response()->json(['message' => 'The password has been updated.']);
    }

    private function readRawChallenge(string $challengeId): mixed
    {
        $key = self::CHALLENGE_PREFIX.$challengeId;
        abort_unless(Cache::has($key), 404, 'Authentication challenge not found.');

        return Cache::get($key);
    }

    private function challengeLockedResponse(): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => 'Too many invalid authentication attempts. Please sign in again.',
            'code' => 'CHALLENGE_LOCKED',
        ], 429);
    }

    private function parsePasskeyCredential(MobileChallengeRequest $request): PublicKeyCredential
    {
        $credential = $request->validated('credential');

        if (! is_array($credential) && is_string($request->validated('passkey'))) {
            $credential = json_decode((string) $request->validated('passkey'), true);
        }

        if (! is_array($credential)) {
            throw ValidationException::withMessages([
                'credential' => __('Invalid credential format.'),
            ]);
        }

        try {
            return WebAuthn::fromJson(
                json_encode($credential, JSON_THROW_ON_ERROR),
                PublicKeyCredential::class,
            );
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'credential' => __('Invalid credential format.'),
            ]);
        }
    }

    private function invalidatedChallengeResponse(): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => 'Your authentication challenge is no longer valid. Please sign in again.',
            'code' => 'CHALLENGE_INVALIDATED',
        ], 401);
    }
}
