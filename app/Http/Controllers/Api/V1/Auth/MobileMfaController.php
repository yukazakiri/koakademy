<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Filament\Auth\MultiFactor\SecurityAwareAppAuthentication;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\SecurityActivityNotification;
use App\Services\MobilePasskeySettingsService;
use App\Services\UserSecurityActivityService;
use App\Support\ConfiguresPasskeysForRequest;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Throwable;

final class MobileMfaController extends Controller
{
    private const string APP_SETUP_PREFIX = 'mobile-api-mfa-app-setup:';

    private const int APP_SETUP_TTL_MINUTES = 15;

    private const int MAX_CONFIRM_ATTEMPTS = 5;

    public function __construct(
        private readonly SecurityAwareAppAuthentication $appAuthentication,
    ) {}

    /**
     * Build the standardized MFA state payload shared by `/api/v1/auth/mfa` and `/api/v1/profile/me`.
     *
     * @return array<string, mixed>
     */
    public static function buildMfaPayload(User $user, ?Request $request = null): array
    {
        $appEnabled = filled($user->getAppAuthenticationSecret());
        $recoveryCodes = $user->getAppAuthenticationRecoveryCodes();
        $recoveryCodesCount = is_array($recoveryCodes) ? count($recoveryCodes) : 0;
        $emailEnabled = $user->hasEmailAuthentication();
        $passkeyCount = $user->passkeys()->count();
        $passkeysSupported = ConfiguresPasskeysForRequest::isMobilePasskeysEnabled();
        $mobilePasskeys = app(MobilePasskeySettingsService::class);
        $androidPackage = $request?->query('android_package') ?? $request?->header('X-KoAkademy-App-Package');
        $androidSha256 = $request?->query('android_sha256') ?? $request?->header('X-KoAkademy-App-Sha256');
        $appVerified = $mobilePasskeys->isAndroidAppTrusted(
            is_string($androidPackage) ? $androidPackage : null,
            is_string($androidSha256) ? $androidSha256 : null,
        );

        $configuredMethodsCount = ($appEnabled ? 1 : 0)
            + ($emailEnabled ? 1 : 0)
            + ($passkeyCount > 0 ? 1 : 0);

        return [
            'security_two_factor_enabled' => (bool) ($user->security_two_factor_enabled ?? true),
            'requires_two_factor_challenge' => $user->requiresTwoFactorChallenge(),
            'has_password' => $user->hasProvisionedPassword(),
            'authenticator_app' => [
                'enabled' => $appEnabled,
                'recovery_codes_count' => $recoveryCodesCount,
            ],
            'email_authentication' => [
                'enabled' => $emailEnabled,
                'email' => (string) $user->email,
            ],
            'passkeys' => [
                'supported' => $passkeysSupported,
                'count' => $passkeyCount,
                'rp_id' => $mobilePasskeys->relyingPartyId($request),
                'app_verified' => $appVerified,
            ],
            'configured_methods_count' => $configuredMethodsCount,
        ];
    }

    /**
     * Return the authenticated user's multi-factor authentication configuration summary.
     */
    public function show(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $this->noStoreJson([
            'data' => self::buildMfaPayload($user, $request),
        ]);
    }

    /**
     * Enable or pause two-factor login challenges without erasing saved methods.
     */
    public function toggleProtection(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'password' => ['nullable', 'string'],
        ]);

        $enabled = (bool) $validated['enabled'];

        if (! $enabled) {
            if ($error = $this->verifyPasswordIfProvisioned(
                $user,
                $validated['password'] ?? null,
                'Please confirm your current password to pause two-factor login protection.',
            )) {
                return $error;
            }
        }

        $user->toggleSecurityTwoFactor($enabled);
        app(UserSecurityActivityService::class)->record(
            $user,
            $enabled ? 'mfa_challenges_enabled' : 'mfa_challenges_paused',
            'success',
            guard: 'sanctum',
        );

        if (! $enabled) {
            $user->notify(new SecurityActivityNotification(
                actionTitle: 'Two-Factor Login Protection Paused',
                actionSummary: 'Two-factor login challenges were paused on your account from mobile.',
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            ));
        }

        /** @var User $fresh */
        $fresh = $user->fresh() ?? $user;

        return $this->noStoreJson([
            'message' => $enabled
                ? 'Two-factor login protection is now on.'
                : 'Two-factor login protection has been paused.',
            'data' => self::buildMfaPayload($fresh, $request),
        ]);
    }

    /**
     * Enable or disable email one-time authentication codes.
     */
    public function toggleEmail(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'password' => ['nullable', 'string'],
        ]);

        $enabled = (bool) $validated['enabled'];

        if (! $enabled) {
            if ($error = $this->verifyPasswordIfProvisioned(
                $user,
                $validated['password'] ?? null,
                'Please confirm your current password to disable email authentication.',
            )) {
                return $error;
            }
        }

        $user->toggleEmailAuthentication($enabled);
        app(UserSecurityActivityService::class)->record(
            $user,
            $enabled ? 'mfa_email_enabled' : 'mfa_email_disabled',
            'success',
            guard: 'sanctum',
        );

        if (! $enabled) {
            $user->notify(new SecurityActivityNotification(
                actionTitle: 'Email Verification Codes Disabled',
                actionSummary: 'Email one-time verification codes were turned off for your account from mobile.',
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            ));
        }

        /** @var User $fresh */
        $fresh = $user->fresh() ?? $user;

        return $this->noStoreJson([
            'message' => $enabled
                ? 'Email verification codes enabled.'
                : 'Email verification codes disabled.',
            'data' => self::buildMfaPayload($fresh, $request),
        ]);
    }

    /**
     * Start authenticator app (TOTP) enrollment by issuing an encrypted cache-backed setup secret,
     * otpauth:// deep link, and PNG QR code data URI.
     */
    public function beginAppSetup(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $google2fa = new Google2FA();
        $secret = $google2fa->generateSecretKey();
        $setupId = Str::random(64);
        $expiresAt = now()->addMinutes(self::APP_SETUP_TTL_MINUTES);

        Cache::put(
            self::APP_SETUP_PREFIX.$setupId,
            [
                'user_id' => $user->id,
                'secret' => Crypt::encryptString($secret),
                'attempts' => 0,
            ],
            $expiresAt,
        );

        $issuer = (string) config('app.name', 'KoAkademy');
        $holder = $user->getAppAuthenticationHolderName();
        $otpauthUri = $google2fa->getQRCodeUrl($issuer, $holder, $secret);

        $qrCodeDataUri = null;
        try {
            $result = new Builder(
                writer: new PngWriter(),
                writerOptions: [],
                validateResult: false,
                data: $otpauthUri,
                encoding: new Encoding('UTF-8'),
                errorCorrectionLevel: ErrorCorrectionLevel::High,
                size: 240,
                margin: 8,
                roundBlockSizeMode: RoundBlockSizeMode::Margin,
            )->build();
            $qrCodeDataUri = 'data:image/png;base64,'.base64_encode($result->getString());
        } catch (Throwable) {
            // Manual setup key and otpauth:// URI remain available even if GD/PNG writer fails.
        }

        return $this->noStoreJson([
            'data' => [
                'setup_id' => $setupId,
                'secret' => $secret,
                'otpauth_uri' => $otpauthUri,
                'qr_code' => $qrCodeDataUri,
                'expires_at' => $expiresAt->toIso8601String(),
            ],
        ]);
    }

    /**
     * Confirm and activate authenticator app (TOTP) MFA using a 6-digit verification code.
     */
    public function confirmAppSetup(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'setup_id' => ['required', 'string', 'max:128'],
            'code' => ['required', 'string', 'max:32'],
        ]);

        $cacheKey = self::APP_SETUP_PREFIX.(string) $validated['setup_id'];
        $payload = Cache::get($cacheKey);

        if (
            ! is_array($payload)
            || (int) ($payload['user_id'] ?? 0) !== (int) $user->id
            || ! is_string($payload['secret'] ?? null)
        ) {
            return $this->noStoreJson([
                'error' => true,
                'message' => 'Authenticator setup session expired. Please start setup again.',
                'code' => 'MFA_SETUP_EXPIRED',
            ], 422);
        }

        $attempts = (int) ($payload['attempts'] ?? 0);
        if ($attempts >= self::MAX_CONFIRM_ATTEMPTS) {
            Cache::forget($cacheKey);

            return $this->noStoreJson([
                'error' => true,
                'message' => 'Too many invalid verification codes. Please start setup again.',
                'code' => 'MFA_SETUP_LOCKED',
            ], 429);
        }

        try {
            $secret = Crypt::decryptString($payload['secret']);
        } catch (Throwable) {
            Cache::forget($cacheKey);

            return $this->noStoreJson([
                'error' => true,
                'message' => 'Authenticator setup session is no longer valid. Please start setup again.',
                'code' => 'MFA_SETUP_EXPIRED',
            ], 422);
        }

        $normalizedCode = preg_replace('/[\s-]+/', '', (string) $validated['code']) ?? '';
        $google2fa = new Google2FA();
        $valid = $normalizedCode !== '' && $google2fa->verifyKey($secret, $normalizedCode);

        if (! $valid) {
            $nextAttempts = $attempts + 1;
            if ($nextAttempts >= self::MAX_CONFIRM_ATTEMPTS) {
                Cache::forget($cacheKey);

                return $this->noStoreJson([
                    'error' => true,
                    'message' => 'Too many invalid verification codes. Please start setup again.',
                    'code' => 'MFA_SETUP_LOCKED',
                ], 429);
            }

            $payload['attempts'] = $nextAttempts;
            Cache::put($cacheKey, $payload, now()->addMinutes(self::APP_SETUP_TTL_MINUTES));

            return $this->noStoreJson([
                'error' => true,
                'message' => 'The verification code is invalid. Check your authenticator app and try again.',
                'code' => 'INVALID_TOTP_CODE',
            ], 422);
        }

        $user->saveAppAuthenticationSecret($secret);
        $recoveryCodes = $this->appAuthentication->generateRecoveryCodes();
        $this->appAuthentication->saveRecoveryCodes($user, $recoveryCodes);
        Cache::forget($cacheKey);

        app(UserSecurityActivityService::class)->record($user, 'mfa_app_enabled', 'success', guard: 'sanctum');
        $user->notify(new SecurityActivityNotification(
            actionTitle: 'Authenticator App Enabled',
            actionSummary: 'An authenticator app was added to your account from mobile.',
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        ));

        /** @var User $fresh */
        $fresh = $user->fresh() ?? $user;

        return $this->noStoreJson([
            'message' => 'Authenticator app enabled. Save your recovery codes now.',
            'recovery_codes' => array_values($recoveryCodes),
            'data' => self::buildMfaPayload($fresh, $request),
        ]);
    }

    /**
     * Regenerate hashed recovery codes for an already-configured authenticator app.
     */
    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'password' => ['nullable', 'string'],
        ]);

        if ($error = $this->verifyPasswordIfProvisioned(
            $user,
            $validated['password'] ?? null,
            'This password does not match our records.',
        )) {
            return $error;
        }

        if (! filled($user->getAppAuthenticationSecret())) {
            return $this->noStoreJson([
                'error' => true,
                'message' => 'Authenticator app is not enabled on this account.',
                'code' => 'MFA_APP_NOT_ENABLED',
            ], 422);
        }

        $recoveryCodes = $this->appAuthentication->generateRecoveryCodes();
        $this->appAuthentication->saveRecoveryCodes($user, $recoveryCodes);

        app(UserSecurityActivityService::class)->record($user, 'mfa_recovery_codes_regenerated', 'success', guard: 'sanctum');
        $user->notify(new SecurityActivityNotification(
            actionTitle: 'Recovery Codes Regenerated',
            actionSummary: 'New two-factor recovery codes were generated for your account from mobile.',
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        ));

        /** @var User $fresh */
        $fresh = $user->fresh() ?? $user;

        return $this->noStoreJson([
            'message' => 'Recovery codes have been regenerated.',
            'recovery_codes' => array_values($recoveryCodes),
            'data' => self::buildMfaPayload($fresh, $request),
        ]);
    }

    /**
     * Remove the authenticator app secret and invalidate all recovery codes.
     */
    public function disableApp(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'password' => ['nullable', 'string'],
        ]);

        if ($error = $this->verifyPasswordIfProvisioned(
            $user,
            $validated['password'] ?? null,
            'This password does not match our records.',
        )) {
            return $error;
        }

        $user->app_authentication_secret = null;
        $user->app_authentication_recovery_codes = null;
        $user->save();

        app(UserSecurityActivityService::class)->record($user, 'mfa_app_disabled', 'success', guard: 'sanctum');
        $user->notify(new SecurityActivityNotification(
            actionTitle: 'Authenticator App Removed',
            actionSummary: 'Authenticator app two-factor authentication was removed from your account from mobile.',
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        ));

        /** @var User $fresh */
        $fresh = $user->fresh() ?? $user;

        return $this->noStoreJson([
            'message' => 'Authenticator app has been removed.',
            'data' => self::buildMfaPayload($fresh, $request),
        ]);
    }

    private function verifyPasswordIfProvisioned(User $user, mixed $rawPassword, string $errorMessage): ?JsonResponse
    {
        if (! $user->hasProvisionedPassword()) {
            return null;
        }

        $password = is_string($rawPassword) ? $rawPassword : '';
        if ($password === '' || ! Hash::check($password, $user->password)) {
            return $this->noStoreJson([
                'error' => true,
                'message' => $errorMessage,
                'code' => 'INVALID_PASSWORD',
            ], 422);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function noStoreJson(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status, [
            'Cache-Control' => 'no-store',
        ]);
    }
}
