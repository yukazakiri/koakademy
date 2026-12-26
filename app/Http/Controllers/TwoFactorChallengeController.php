<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Filament\Auth\MultiFactor\SecurityAwareAppAuthentication;
use App\Filament\Auth\MultiFactor\SecurityAwareEmailAuthentication;
use App\Models\User;
use App\Services\Auth\PendingMfaChallengeService;
use App\Services\Auth\PendingSocialSignupService;
use App\Services\Auth\TwoFactorAttemptService;
use App\Services\UserSecurityActivityService;
use App\Support\ConfiguresPasskeysForRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Support\WebAuthn;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

final class TwoFactorChallengeController extends Controller
{
    use ConfiguresPasskeysForRequest;

    private const string VERIFICATION_OPTIONS_SESSION_KEY = PendingMfaChallengeService::SESSION_PASSKEY_OPTIONS;

    private const string EXPIRED_CHALLENGE_MESSAGE = 'Your two-factor verification session expired. Please sign in again.';

    public function __construct(
        private readonly SecurityAwareAppAuthentication $appAuthentication,
        private readonly SecurityAwareEmailAuthentication $emailAuthentication,
        private readonly TwoFactorAttemptService $attempts,
        private readonly PendingMfaChallengeService $challenges,
    ) {}

    public function create(Request $request)
    {
        if (! $this->challenges->hasBrowserChallenge($request)) {
            return redirect()->route('login');
        }

        $challenge = $this->challenges->readBrowserChallenge($request);
        $user = $challenge !== null ? User::query()->find($challenge['user_id']) : null;

        if ($challenge === null || ! $this->challenges->matchesUser($challenge, $user)) {
            return $this->invalidateChallengeRedirect($request);
        }

        return Inertia::render('auth/two-factor-challenge', [
            'has_app_auth' => $this->appAuthentication->isEnabled($user),
            'has_email_auth' => $this->emailAuthentication->isEnabled($user),
            'has_passkeys' => $user->passkeys()->exists(),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'code' => 'nullable|string',
            'recovery_code' => 'nullable|string',
        ]);

        if (! $this->challenges->hasBrowserChallenge($request)) {
            return redirect()->route('login');
        }

        $challenge = $this->challenges->readBrowserChallenge($request);

        if ($challenge === null) {
            return $this->invalidateChallengeRedirect($request);
        }

        $recoveryCode = $request->filled('recovery_code') ? (string) $request->recovery_code : null;
        $code = preg_replace('/[\s-]+/', '', (string) $request->code) ?? '';

        /** @var array{status: string, user?: User, attempt_key?: string, field?: string, message?: string} $result */
        $result = DB::transaction(function () use ($challenge, $recoveryCode, $code): array {
            $user = PendingMfaChallengeService::lockUser($challenge['user_id']);

            if (! $this->challenges->matchesUser($challenge, $user)) {
                return ['status' => 'invalid_challenge'];
            }

            $attemptKey = $this->challengeKey($user);

            // A six digit code has a million possible values, so the challenge
            // itself has to be the thing that is bounded.
            if ($this->attempts->tooManyAttempts($attemptKey)) {
                return ['status' => 'locked'];
            }

            if ($recoveryCode !== null) {
                if ($this->appAuthentication->isEnabled($user) && $this->verifyRecoveryCode($user, $recoveryCode)) {
                    Auth::login($user, $challenge['remember']);

                    return [
                        'status' => 'verified',
                        'user' => $user,
                        'attempt_key' => $attemptKey,
                    ];
                }

                return [
                    'status' => 'failed',
                    'user' => $user,
                    'attempt_key' => $attemptKey,
                    'field' => 'recovery_code',
                    'message' => 'The provided recovery code was invalid.',
                ];
            }

            if (blank($code)) {
                return ['status' => 'missing_code'];
            }

            if ($this->appAuthentication->isEnabled($user)) {
                $secret = $user->getAppAuthenticationSecret();

                if (filled($secret) && $this->appAuthentication->verifyCode($code, $secret, shouldPreventCodeReuse: true)) {
                    Auth::login($user, $challenge['remember']);

                    return [
                        'status' => 'verified',
                        'user' => $user,
                        'attempt_key' => $attemptKey,
                    ];
                }
            }

            // The user is not authenticated until this challenge succeeds.
            if ($this->emailAuthentication->isEnabled($user) && $this->emailAuthentication->verifyCode($code, $user)) {
                Auth::login($user, $challenge['remember']);

                return [
                    'status' => 'verified',
                    'user' => $user,
                    'attempt_key' => $attemptKey,
                ];
            }

            return [
                'status' => 'failed',
                'user' => $user,
                'attempt_key' => $attemptKey,
                'field' => 'code',
                'message' => 'The provided authentication code was invalid.',
            ];
        });

        return match ($result['status']) {
            'invalid_challenge' => $this->invalidateChallengeRedirect($request),
            'locked' => $this->destroyChallenge($request),
            'missing_code' => back()->withErrors(['code' => 'The authentication code is required.']),
            'verified' => $this->completeAuthenticatedChallenge($request, $result['user'], $result['attempt_key']),
            default => $this->recordFailedStoreAttempt(
                $request,
                $result['user'],
                $result['attempt_key'],
                $result['field'],
                $result['message'],
            ),
        };
    }

    public function sendEmailCode(Request $request)
    {
        if (! $this->challenges->hasBrowserChallenge($request)) {
            return $this->missingEmailChallengeResponse($request);
        }

        $challenge = $this->challenges->readBrowserChallenge($request);

        if ($challenge === null) {
            $this->challenges->clearBrowserChallenge($request);

            return $this->missingEmailChallengeResponse($request);
        }

        $user = DB::transaction(function () use ($challenge): ?User {
            $locked = PendingMfaChallengeService::lockUser($challenge['user_id']);

            return $this->challenges->matchesUser($challenge, $locked) ? $locked : null;
        });

        if (! $user instanceof User) {
            $this->challenges->clearBrowserChallenge($request);

            return $this->missingEmailChallengeResponse($request);
        }

        if (! $this->emailAuthentication->isEnabled($user)) {
            return $request->expectsJson()
                ? response()->json(['error' => 'Email authentication is not enabled for this account.'], 422)
                : back()->withErrors(['code' => 'Email authentication is not enabled for this account.']);
        }

        if (! $this->emailAuthentication->sendCode($user)) {
            return $request->expectsJson()
                ? response()->json(['error' => 'Please wait before requesting another email code.'], 429)
                : back()->withErrors(['code' => 'Please wait before requesting another email code.']);
        }

        return $request->expectsJson()
            ? response()->json(['message' => 'Verification code sent to your email.'])
            : back()->with('flash', ['success' => 'Code sent to your email.']);
    }

    public function passkeyOptions(Request $request, GenerateVerificationOptions $generate): JsonResponse
    {
        if (! $this->challenges->hasBrowserChallenge($request)) {
            return response()->json(['error' => 'No active two-factor session.'], 403);
        }

        $challenge = $this->challenges->readBrowserChallenge($request);

        if ($challenge === null) {
            $this->challenges->clearBrowserChallenge($request);

            return response()->json(['error' => 'No active two-factor session. Please sign in again.'], 403);
        }

        $user = DB::transaction(function () use ($challenge): ?User {
            $locked = PendingMfaChallengeService::lockUser($challenge['user_id']);

            return $this->challenges->matchesUser($challenge, $locked) ? $locked : null;
        });

        if (! $user instanceof User) {
            $this->challenges->clearBrowserChallenge($request);

            return response()->json(['error' => 'No active two-factor session. Please sign in again.'], 403);
        }

        if (! $user->passkeys()->exists()) {
            return response()->json(['error' => 'No passkeys registered.'], 404);
        }

        $this->configurePasskeysForRequest($request);

        $options = $generate($user);

        $request->session()->put(self::VERIFICATION_OPTIONS_SESSION_KEY, WebAuthn::toJson($options));

        return response()->json([
            'options' => json_decode(WebAuthn::toJson($options), true),
        ]);
    }

    public function passkeyVerify(Request $request, VerifyPasskey $verify): JsonResponse
    {
        $request->validate([
            'passkey' => ['required_without:credential', 'string'],
            'credential' => ['nullable', 'array'],
        ]);

        if (! $this->challenges->hasBrowserChallenge($request)) {
            return response()->json(['error' => 'No active two-factor session.'], 403);
        }

        $challenge = $this->challenges->readBrowserChallenge($request);

        if ($challenge === null) {
            $this->challenges->clearBrowserChallenge($request);

            return response()->json(['error' => 'No active two-factor session. Please sign in again.'], 403);
        }

        $user = User::query()->find($challenge['user_id']);

        if (! $this->challenges->matchesUser($challenge, $user)) {
            $this->challenges->clearBrowserChallenge($request);

            return response()->json(['error' => 'No active two-factor session. Please sign in again.'], 403);
        }

        $attemptKey = $this->challengeKey($user);

        if ($this->attempts->tooManyAttempts($attemptKey)) {
            $this->challenges->clearBrowserChallenge($request);

            return response()->json(['error' => 'Too many failed authentication attempts. Please sign in again.'], 429);
        }

        $this->configurePasskeysForRequest($request);

        $serializedOptions = $request->session()->pull(self::VERIFICATION_OPTIONS_SESSION_KEY);

        if (! is_string($serializedOptions) || $serializedOptions === '') {
            return response()->json(['error' => 'Authentication options not found or expired.'], 400);
        }

        try {
            $verify(
                $this->credentialFromRequest($request),
                WebAuthn::fromJson($serializedOptions, PublicKeyCredentialRequestOptions::class),
                $user,
            );

            // Re-validate under a user row lock so revocation cannot race between
            // WebAuthn verification and establishing the authenticated session.
            /** @var array{status: string, user?: User} $completion */
            $completion = DB::transaction(function () use ($challenge): array {
                $locked = PendingMfaChallengeService::lockUser($challenge['user_id']);

                if (! $this->challenges->matchesUser($challenge, $locked)) {
                    return ['status' => 'invalid_challenge'];
                }

                if ($this->attempts->tooManyAttempts($this->challengeKey($locked))) {
                    return ['status' => 'locked'];
                }

                Auth::login($locked, $challenge['remember']);

                return ['status' => 'verified', 'user' => $locked];
            });

            if ($completion['status'] === 'invalid_challenge') {
                $this->challenges->clearBrowserChallenge($request);

                return response()->json(['error' => 'No active two-factor session. Please sign in again.'], 403);
            }

            if ($completion['status'] === 'locked') {
                $this->challenges->clearBrowserChallenge($request);

                return response()->json(['error' => 'Too many failed authentication attempts. Please sign in again.'], 429);
            }

            $authenticatedUser = $completion['user'];
            $this->attempts->recordSuccess($attemptKey);
            $this->challenges->clearBrowserChallenge($request);
            $request->session()->regenerate();
            app(UserSecurityActivityService::class)->record($authenticatedUser, 'mfa_passed', 'success');
            $defaultRedirect = $this->getRedirectForUser($authenticatedUser);
            $redirect = redirect()->intended($defaultRedirect)->getTargetUrl();
            $redirect = $redirect === url($defaultRedirect) ? $defaultRedirect : $redirect;
            $request->session()->save();

            return response()->json(['url' => $redirect, 'redirect' => $redirect]);
        } catch (ValidationException $exception) {
            $this->attempts->recordFailure($attemptKey);
            app(UserSecurityActivityService::class)->record($user, 'mfa_failed', 'failure');

            if ($this->attempts->tooManyAttempts($attemptKey)) {
                $this->challenges->clearBrowserChallenge($request);

                return response()->json(['error' => 'Too many failed authentication attempts. Please sign in again.'], 429);
            }

            throw $exception;
        } catch (Throwable $exception) {
            $this->attempts->recordFailure($attemptKey);
            app(UserSecurityActivityService::class)->record($user, 'mfa_failed', 'failure');
            Log::warning('Two-factor passkey verification failed.', [
                'user_id' => $user->id,
                'exception' => $exception->getMessage(),
            ]);

            if ($this->attempts->tooManyAttempts($attemptKey)) {
                $this->challenges->clearBrowserChallenge($request);

                return response()->json(['error' => 'Too many failed authentication attempts. Please sign in again.'], 429);
            }

            return response()->json(['error' => 'Passkey verification failed.'], 400);
        }
    }

    private function recordFailedStoreAttempt(
        Request $request,
        User $user,
        string $challenge,
        string $field,
        string $message,
    ): RedirectResponse {
        app(UserSecurityActivityService::class)->record($user, 'mfa_failed', 'failure');

        return $this->failedAttempt($request, $challenge, $field, $message);
    }

    /**
     * Record a wrong code and end the challenge once the attempts run out.
     */
    private function failedAttempt(Request $request, string $challenge, string $field, string $message): RedirectResponse
    {
        $this->attempts->recordFailure($challenge);

        if ($this->attempts->tooManyAttempts($challenge)) {
            return $this->destroyChallenge($request);
        }

        return back()->withErrors([$field => $message]);
    }

    /**
     * Clear an invalidated, expired, or tampered challenge and prompt sign-in again.
     */
    private function invalidateChallengeRedirect(Request $request): RedirectResponse
    {
        $this->challenges->clearBrowserChallenge($request);
        $request->session()->regenerate();

        return redirect()->route('login')->withErrors([
            'code' => self::EXPIRED_CHALLENGE_MESSAGE,
        ]);
    }

    /**
     * End a challenge that used up its attempts.
     */
    private function destroyChallenge(Request $request): RedirectResponse
    {
        $this->challenges->clearBrowserChallenge($request);
        $request->session()->regenerate();

        return redirect()->route('login')->withErrors([
            'code' => 'Too many incorrect verification attempts. Please sign in again.',
        ]);
    }

    private function missingEmailChallengeResponse(Request $request): JsonResponse|RedirectResponse
    {
        return $request->expectsJson()
            ? response()->json(['error' => 'No active two-factor session. Please sign in again.'], 403)
            : redirect()->route('login')->withErrors(['code' => self::EXPIRED_CHALLENGE_MESSAGE]);
    }

    /**
     * The counter key for a challenge.
     *
     * The counter follows the account rather than the challenge, because a
     * new challenge can be started as soon as the password is known. Keying
     * it on the session would hand the attacker a fresh set of guesses every
     * time they started a challenge.
     */
    private function challengeKey(User $user): string
    {
        return (string) $user->getKey();
    }

    private function verifyRecoveryCode(User $user, string $recoveryCode): bool
    {
        try {
            if ($this->appAuthentication->verifyRecoveryCode($recoveryCode, $user)) {
                return true;
            }
        } catch (Throwable) {
            // Fall through to legacy recovery code handling below.
        }

        $recoveryCodes = $user->app_authentication_recovery_codes;

        if (! is_array($recoveryCodes) || ! in_array($recoveryCode, $recoveryCodes, true)) {
            return false;
        }

        $user->app_authentication_recovery_codes = array_values(array_diff($recoveryCodes, [$recoveryCode]));
        $user->save();

        return true;
    }

    private function completeAuthenticatedChallenge(Request $request, User $user, string $attemptKey): RedirectResponse
    {
        $this->attempts->recordSuccess($attemptKey);
        $this->challenges->clearBrowserChallenge($request);
        $request->session()->regenerate();
        app(UserSecurityActivityService::class)->record($user, 'mfa_passed', 'success');

        $pendingSocial = app(PendingSocialSignupService::class);
        $linkedProvider = $pendingSocial->pendingLoginLinkPayload($request) !== null
            ? $pendingSocial->linkToUser($request, $user, allowDifferentEmail: true)
            : null;

        $defaultRedirect = $this->getRedirectForUser($user);
        $redirect = redirect()->intended($defaultRedirect);

        if ($linkedProvider !== null) {
            return $redirect->with('status', ucfirst($linkedProvider).' is now linked to your account.');
        }

        return $redirect;
    }

    private function getRedirectForUser(User $user): string
    {
        return $user->isAdministrative()
            ? '/administrators'
            : '/dashboard';
    }

    private function credentialFromRequest(Request $request): PublicKeyCredential
    {
        $credential = $request->input('credential');

        if (! is_array($credential) && is_string($request->input('passkey'))) {
            $credential = json_decode($request->input('passkey'), true);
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
}
