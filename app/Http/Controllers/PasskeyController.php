<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Filament\Auth\MultiFactor\SecurityAwareAppAuthentication;
use App\Models\User;
use App\Notifications\SecurityActivityNotification;
use App\Services\Auth\PasskeyReauthenticationService;
use App\Services\UserSecurityActivityService;
use App\Support\ConfiguresPasskeysForRequest;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Support\WebAuthn;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

final class PasskeyController extends Controller
{
    use ConfiguresPasskeysForRequest;

    private const string REGISTRATION_OPTIONS_SESSION_KEY = PasskeyReauthenticationService::REGISTRATION_OPTIONS_SESSION_KEY;

    public function sendReauthCode(Request $request, PasskeyReauthenticationService $reauth): JsonResponse|RedirectResponse
    {
        $user = $this->currentUser();
        abort_unless($user instanceof User, 403);

        if ($reauth->isImpersonating($request->session())) {
            PasskeyReauthenticationService::clearSession($request->session());
            abort(403, 'Passkeys cannot be added while impersonating another account.');
        }

        if ($reauth->hasUsablePassword($user)) {
            return $this->reauthError($request, 'password', 'Confirm your current password to add a passkey.', 422, 'password_required');
        }

        if (! $reauth->canUseEmailOtp($user)) {
            return $this->reauthError($request, 'code', 'Verify your email address or use an authenticator app before adding a passkey.', 422, 'email_not_verified');
        }

        if ($reauth->tooManyVerificationAttempts($user)) {
            return $this->reauthError($request, 'code', 'Too many failed verification attempts. Please wait before trying again.', 429, 'reauth_locked');
        }

        if ($reauth->isOnEmailCooldown($user)) {
            return $this->reauthError($request, 'code', 'Please wait before requesting another verification code.', 429, 'reauth_code_cooldown');
        }

        try {
            $reauth->issueAndSendEmailOtp($request->session(), $user, $request->ip(), $request->userAgent());
        } catch (Throwable) {
            return $this->reauthError($request, 'code', 'Unable to send a verification code right now. Please try again later.', 500, 'reauth_code_send_failed');
        }

        $message = 'A verification code has been sent to your verified email address.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'expires_in' => $reauth->timeoutSeconds(),
            ]);
        }

        return back()->with('flash', ['success' => $message]);
    }

    public function reauthenticate(
        Request $request,
        PasskeyReauthenticationService $reauth,
        SecurityAwareAppAuthentication $appAuthentication,
    ): JsonResponse|RedirectResponse {
        $user = $this->currentUser();
        abort_unless($user instanceof User, 403);

        if ($reauth->isImpersonating($request->session())) {
            PasskeyReauthenticationService::clearSession($request->session());
            abort(403, 'Passkeys cannot be added while impersonating another account.');
        }

        if ($reauth->hasUsablePassword($user)) {
            $validated = $request->validate([
                'password' => ['required', 'string', 'max:4096'],
            ]);

            if (! Hash::check((string) $validated['password'], $user->password)) {
                app(UserSecurityActivityService::class)->record($user, 'passkey_reauth_failed', 'failure', reason: 'password');

                return $this->reauthError($request, 'password', 'This password does not match our records.', 422, 'invalid_password');
            }

            $reauth->markConfirmed($request->session(), $user, 'password');
            app(UserSecurityActivityService::class)->record($user, 'passkey_reauth_succeeded', 'success', reason: 'password');

            return $this->reauthSuccess($request, 'password', $reauth->timeoutSeconds());
        }

        if ($request->input('method') === 'password' || ($request->has('password') && ! $request->filled('code'))) {
            return $this->reauthError(
                $request,
                'code',
                'This account does not have a portal password. Verify with a one-time code instead.',
                422,
                'password_unavailable',
            );
        }

        $validated = $request->validate([
            'method' => ['nullable', 'string', 'in:email_otp,totp'],
            'code' => ['required', 'string', 'max:32'],
        ]);

        $code = preg_replace('/[\s-]+/', '', (string) $validated['code']) ?? '';
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return $this->reauthError($request, 'code', 'Enter the 6-digit verification code.', 422, 'invalid_code_format');
        }

        $method = $validated['method'] ?? ($reauth->canUseEmailOtp($user) ? 'email_otp' : 'totp');

        if ($reauth->tooManyVerificationAttempts($user)) {
            $reauth->forgetEmailChallenge($request->session());

            return $this->reauthError($request, 'code', 'Too many failed verification attempts. Please wait before trying again.', 429, 'reauth_locked');
        }

        if ($method === 'totp') {
            if (! $reauth->canUseTotp($user)) {
                return $this->reauthError($request, 'code', 'Authenticator app verification is not configured for this account.', 422, 'totp_unavailable');
            }

            $secret = $user->getAppAuthenticationSecret();
            if (! filled($secret) || ! $appAuthentication->verifyCode($code, (string) $secret, shouldPreventCodeReuse: true)) {
                $reauth->recordFailedVerificationAttempt($user);
                app(UserSecurityActivityService::class)->record($user, 'passkey_reauth_failed', 'failure', reason: 'totp');

                if ($reauth->tooManyVerificationAttempts($user)) {
                    $reauth->forgetEmailChallenge($request->session());

                    return $this->reauthError($request, 'code', 'Too many failed verification attempts. Please wait before trying again.', 429, 'reauth_locked');
                }

                return $this->reauthError($request, 'code', 'Invalid authenticator verification code.', 422, 'invalid_code');
            }

            $reauth->clearVerificationAttempts($user);
            $reauth->markConfirmed($request->session(), $user, 'totp');
            app(UserSecurityActivityService::class)->record($user, 'passkey_reauth_succeeded', 'success', reason: 'totp');

            return $this->reauthSuccess($request, 'totp', $reauth->timeoutSeconds());
        }

        if (! $reauth->canUseEmailOtp($user)) {
            return $this->reauthError($request, 'code', 'Verify your email address or use an authenticator app before adding a passkey.', 422, 'email_not_verified');
        }

        if (! $reauth->verifyEmailOtp($request->session(), $user, $code)) {
            app(UserSecurityActivityService::class)->record($user, 'passkey_reauth_failed', 'failure', reason: 'email_otp');

            if ($reauth->tooManyVerificationAttempts($user)) {
                $reauth->forgetEmailChallenge($request->session());

                return $this->reauthError($request, 'code', 'Too many failed verification attempts. Please wait before trying again.', 429, 'reauth_locked');
            }

            return $this->reauthError($request, 'code', 'Invalid or expired verification code.', 422, 'invalid_code');
        }

        $reauth->markConfirmed($request->session(), $user, 'email_otp');
        app(UserSecurityActivityService::class)->record($user, 'passkey_reauth_succeeded', 'success', reason: 'email_otp');

        return $this->reauthSuccess($request, 'email_otp', $reauth->timeoutSeconds());
    }

    public function generateRegistrationOptions(
        Request $request,
        GenerateRegistrationOptions $generate,
        PasskeyReauthenticationService $reauth,
    ): JsonResponse|RedirectResponse {
        $user = $this->currentUser();

        if ($denied = $reauth->denyIfUnconfirmed($request, $user)) {
            return $denied;
        }

        $this->configurePasskeysForRequest($request);

        $options = $generate($user);

        $request->session()->put(self::REGISTRATION_OPTIONS_SESSION_KEY, WebAuthn::toJson($options));

        return response()->json([
            'options' => json_decode(WebAuthn::toJson($options), true),
        ]);
    }

    public function store(
        Request $request,
        StorePasskey $storePasskey,
        PasskeyReauthenticationService $reauth,
    ): RedirectResponse|JsonResponse {
        $user = $this->currentUser();

        if ($denied = $reauth->denyIfUnconfirmed($request, $user)) {
            return $denied;
        }

        $request->validate([
            'passkey' => ['required_without:credential', 'string'],
            'credential' => ['nullable', 'array'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        $this->configurePasskeysForRequest($request);

        $serializedOptions = $request->session()->pull(self::REGISTRATION_OPTIONS_SESSION_KEY);

        if (! is_string($serializedOptions) || $serializedOptions === '') {
            return $this->passkeyError($request, 'Registration options not found or expired.');
        }

        try {
            $storePasskey(
                $user,
                $request->string('name')->toString(),
                $this->credentialFromRequest($request),
                WebAuthn::fromJson($serializedOptions, PublicKeyCredentialCreationOptions::class),
            );

            PasskeyReauthenticationService::clearSession($request->session());

            if ($user instanceof User) {
                app(UserSecurityActivityService::class)->record($user, 'passkey_added', 'success');
                $user->notify(new SecurityActivityNotification(
                    actionTitle: 'New Passkey Registered',
                    actionSummary: sprintf('A new passkey ("%s") was added to your account.', $request->string('name')->toString()),
                    ipAddress: $request->ip(),
                    userAgent: $request->userAgent(),
                ));
            }

            return back()->with('flash', [
                'success' => 'Passkey added successfully.',
            ]);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            return $this->passkeyError($request, 'Failed to add passkey: '.$exception->getMessage());
        }
    }

    public function destroy(Request $request, DeletePasskey $deletePasskey, int|string $id): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'string'],
        ]);

        $user = $this->currentUser();

        if ($user instanceof User && ! Hash::check((string) $request->input('password'), $user->password)) {
            return back()->withErrors(['password' => 'This password does not match our records.']);
        }

        /** @var Passkey $passkey */
        $passkey = $user->passkeys()->whereKey($id)->firstOrFail();
        $passkeyName = (string) $passkey->name;

        $deletePasskey($user, $passkey);

        if ($user instanceof User) {
            app(UserSecurityActivityService::class)->record($user, 'passkey_deleted', 'success');
            $user->notify(new SecurityActivityNotification(
                actionTitle: 'Passkey Removed',
                actionSummary: sprintf('The passkey ("%s") was removed from your account.', $passkeyName),
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            ));
        }

        return back()->with('flash', [
            'success' => 'Passkey deleted successfully.',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $passkeys = $this->currentUser()
            ->passkeys()
            ->select(['id', 'name', 'created_at', 'last_used_at'])
            ->get();

        return response()->json([
            'passkeys' => $passkeys,
        ]);
    }

    private function currentUser(): Authenticatable&PasskeyUser
    {
        $user = Auth::user();

        abort_unless($user instanceof Authenticatable && $user instanceof PasskeyUser, 403);

        return $user;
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

    private function passkeyError(Request $request, string $message): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['error' => $message], 400);
        }

        return back()->withErrors(['error' => $message]);
    }

    private function reauthSuccess(Request $request, string $method, int $expiresIn): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'confirmed' => true,
                'method' => $method,
                'expires_in' => $expiresIn,
            ]);
        }

        return back()->with('flash', [
            'success' => 'Identity confirmed. You can now add a passkey.',
        ]);
    }

    private function reauthError(
        Request $request,
        string $field,
        string $message,
        int $status,
        string $code,
    ): JsonResponse|RedirectResponse {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'code' => $code,
                'errors' => [$field => [$message]],
            ], $status);
        }

        return back()->withErrors([$field => $message]);
    }
}
