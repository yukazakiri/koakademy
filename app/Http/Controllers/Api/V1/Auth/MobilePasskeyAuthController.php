<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\Passkey;
use App\Models\User;
use App\Notifications\SecurityActivityNotification;
use App\Services\Auth\MobileTokenAuthService;
use App\Services\UserSecurityActivityService;
use App\Support\ConfiguresPasskeysForRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Support\WebAuthn;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

final class MobilePasskeyAuthController extends Controller
{
    use ConfiguresPasskeysForRequest;

    private const string AUTH_CHALLENGE_PREFIX = 'mobile-api-passkey-auth:';

    private const string REGISTER_CHALLENGE_PREFIX = 'mobile-api-passkey-register:';

    public function __construct(
        private readonly MobileTokenAuthService $mobileAuth,
    ) {}

    /**
     * Issue WebAuthn discoverable authentication options for mobile Credential Manager.
     */
    public function options(Request $request, GenerateVerificationOptions $generate): JsonResponse
    {
        $request->validate([
            'email' => ['nullable', 'string', 'max:255'],
        ]);

        $this->configurePasskeysForRequest($request, includeMobileOrigins: true);

        // Always return discoverable credential options so we do not leak account existence
        // and so synced web passkeys appear seamlessly in Android Credential Manager.
        $options = $generate(null);
        $challengeId = Str::random(64);

        Cache::put(
            self::AUTH_CHALLENGE_PREFIX.$challengeId,
            WebAuthn::toJson($options),
            now()->addMinutes(5),
        );

        return response()->json([
            'data' => [
                'challenge_id' => $challengeId,
                'options' => WebAuthn::toBrowserArray($options),
            ],
        ]);
    }

    /**
     * Verify a mobile WebAuthn assertion (including web-registered passkeys via Android AssetLinks)
     * and issue a scoped Sanctum bearer token.
     */
    public function verify(Request $request, VerifyPasskey $verify): JsonResponse
    {
        $validated = $request->validate([
            'challenge_id' => ['required', 'string', 'max:128'],
            'credential' => ['required_without:passkey', 'nullable', 'array'],
            'passkey' => ['required_without:credential', 'nullable', 'string', 'max:16384'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        $challengeId = (string) $validated['challenge_id'];
        $serializedOptions = Cache::pull(self::AUTH_CHALLENGE_PREFIX.$challengeId);

        if (! is_string($serializedOptions) || $serializedOptions === '') {
            return response()->json([
                'error' => true,
                'message' => 'This passkey sign-in request expired. Please try again.',
                'code' => 'PASSKEY_CHALLENGE_EXPIRED',
            ], 422);
        }

        $this->configurePasskeysForRequest($request, includeMobileOrigins: true);

        $rawCredential = $this->extractCredentialArray($validated);
        $credential = $this->parseCredential($rawCredential);

        try {
            $passkey = $verify(
                $credential,
                WebAuthn::fromJson($serializedOptions, PublicKeyCredentialRequestOptions::class),
            );
        } catch (InvalidPasskeyException $exception) {
            $this->recordFailedSignIn($credential);
            Log::warning('Mobile passkey verification rejected.', [
                'exception' => $exception->getMessage(),
                'received_origin' => $this->extractClientDataOrigin($rawCredential),
                'rp_id' => config('passkeys.relying_party_id'),
                'allowed_origins_count' => count((array) config('passkeys.allowed_origins', [])),
            ]);

            return response()->json([
                'error' => true,
                'message' => $exception->getMessage(),
                'code' => 'PASSKEY_VERIFICATION_FAILED',
            ], 401);
        } catch (Throwable $exception) {
            $this->recordFailedSignIn($credential);
            Log::warning('Mobile passkey verification failed.', [
                'exception' => $exception->getMessage(),
                'received_origin' => $this->extractClientDataOrigin($rawCredential),
                'rp_id' => config('passkeys.relying_party_id'),
                'allowed_origins_count' => count((array) config('passkeys.allowed_origins', [])),
            ]);

            return response()->json([
                'error' => true,
                'message' => 'Passkey verification failed. Please try again.',
                'code' => 'PASSKEY_VERIFICATION_FAILED',
            ], 401);
        }

        $user = $passkey->user;
        if (! $user instanceof User) {
            return response()->json([
                'error' => true,
                'message' => 'No account is associated with this passkey.',
                'code' => 'PASSKEY_USER_NOT_FOUND',
            ], 404);
        }

        if ($eligibility = $this->mobileAuth->eligibilityError($user)) {
            return response()->json([
                'error' => true,
                'message' => $eligibility['message'],
                'code' => $eligibility['code'],
            ], $eligibility['status']);
        }

        // User-verified WebAuthn passkeys already satisfy strong multi-factor authentication,
        // matching KoAkademy web sign-in behavior.
        return $this->mobileAuth->tokenResponse(
            $user,
            (string) ($validated['device_name'] ?? 'KoAkademy Mobile'),
            'Authenticated with passkey.',
        );
    }

    /**
     * List passkeys registered to the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $passkeys = $user->passkeys()
            ->latest('id')
            ->get(['id', 'name', 'created_at', 'last_used_at'])
            ->map(static fn (Passkey $passkey): array => [
                'id' => (string) $passkey->id,
                'name' => (string) $passkey->name,
                'created_at' => $passkey->created_at?->toIso8601String(),
                'last_used_at' => $passkey->last_used_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => $passkeys,
        ]);
    }

    /**
     * Issue WebAuthn registration options so the authenticated user can add a passkey from mobile.
     */
    public function registerOptions(Request $request, GenerateRegistrationOptions $generate): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $this->configurePasskeysForRequest($request, includeMobileOrigins: true);

        $options = $generate($user);
        $challengeId = Str::random(64);

        Cache::put(
            self::REGISTER_CHALLENGE_PREFIX.$challengeId,
            [
                'user_id' => $user->id,
                'options' => WebAuthn::toJson($options),
            ],
            now()->addMinutes(5),
        );

        return response()->json([
            'data' => [
                'challenge_id' => $challengeId,
                'options' => WebAuthn::toBrowserArray($options),
            ],
        ]);
    }

    /**
     * Verify and persist a newly registered mobile passkey.
     */
    public function register(Request $request, StorePasskey $storePasskey): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $validated = $request->validate([
            'challenge_id' => ['required', 'string', 'max:128'],
            'name' => ['required', 'string', 'max:255'],
            'credential' => ['required_without:passkey', 'nullable', 'array'],
            'passkey' => ['required_without:credential', 'nullable', 'string', 'max:16384'],
        ]);

        $payload = Cache::pull(self::REGISTER_CHALLENGE_PREFIX.(string) $validated['challenge_id']);
        if (! is_array($payload) || (int) ($payload['user_id'] ?? 0) !== (int) $user->id || ! is_string($payload['options'] ?? null)) {
            return response()->json([
                'error' => true,
                'message' => 'Registration options not found or expired. Please try again.',
                'code' => 'PASSKEY_REGISTRATION_EXPIRED',
            ], 422);
        }

        $this->configurePasskeysForRequest($request, includeMobileOrigins: true);
        $rawCredential = $this->extractCredentialArray($validated);

        // Reject untrusted native app origins before deserialization. The WebAuthn
        // validator still verifies the origin, challenge and signature for trusted apps.
        $origin = $this->extractClientDataOrigin($rawCredential);
        if (is_string($origin)
            && str_starts_with($origin, 'android:apk-key-hash:')
            && ! in_array($origin, (array) config('passkeys.allowed_origins', []), true)) {
            return response()->json([
                'error' => true,
                'message' => 'Passkey registration failed: untrusted Android app origin.',
                'code' => 'PASSKEY_REGISTRATION_FAILED',
            ], 422);
        }

        try {
            $name = mb_trim((string) $validated['name']);
            $passkey = $storePasskey(
                $user,
                $name,
                $this->parseCredential($rawCredential),
                WebAuthn::fromJson($payload['options'], PublicKeyCredentialCreationOptions::class),
            );
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('Mobile passkey registration failed.', [
                'user_id' => $user->id,
                'exception' => $exception->getMessage(),
                'received_origin' => $this->extractClientDataOrigin($rawCredential),
                'rp_id' => config('passkeys.relying_party_id'),
                'allowed_origins_count' => count((array) config('passkeys.allowed_origins', [])),
            ]);

            return response()->json([
                'error' => true,
                'message' => 'Failed to register passkey: '.$exception->getMessage(),
                'code' => 'PASSKEY_REGISTRATION_FAILED',
            ], 422);
        }

        app(UserSecurityActivityService::class)->record($user, 'passkey_added', 'success', guard: 'sanctum');
        $user->notify(new SecurityActivityNotification(
            actionTitle: 'New Passkey Registered',
            actionSummary: sprintf('A new passkey ("%s") was added to your account from mobile.', $passkey->name),
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        ));

        return response()->json([
            'message' => 'Passkey added to your account.',
            'data' => [
                'id' => (string) $passkey->id,
                'name' => (string) $passkey->name,
                'created_at' => $passkey->created_at?->toIso8601String(),
                'last_used_at' => $passkey->last_used_at?->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * Remove one of the authenticated user's passkeys after confirming their password.
     */
    public function destroy(Request $request, DeletePasskey $deletePasskey, Passkey|int|string $passkey): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        if (! Hash::check((string) $validated['password'], $user->password)) {
            return response()->json([
                'error' => true,
                'message' => 'This password does not match our records.',
                'code' => 'INVALID_PASSWORD',
            ], 422);
        }

        $recordId = $passkey instanceof Passkey ? $passkey->getKey() : $passkey;
        $record = $user->passkeys()->whereKey($recordId)->first();
        if (! $record instanceof Passkey) {
            return response()->json([
                'error' => true,
                'message' => 'Passkey not found.',
                'code' => 'PASSKEY_NOT_FOUND',
            ], 404);
        }

        $passkeyName = (string) $record->name;
        $deletePasskey($user, $record);

        app(UserSecurityActivityService::class)->record($user, 'passkey_deleted', 'success', guard: 'sanctum');
        $user->notify(new SecurityActivityNotification(
            actionTitle: 'Passkey Removed',
            actionSummary: sprintf('The passkey ("%s") was removed from your account from mobile.', $passkeyName),
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        ));

        return response()->json([
            'message' => 'Passkey removed.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function extractCredentialArray(array $validated): array
    {
        $credential = $validated['credential'] ?? null;

        if (! is_array($credential) && is_string($validated['passkey'] ?? null)) {
            $decoded = json_decode($validated['passkey'], true);
            $credential = is_array($decoded) ? $decoded : null;
        }

        if (! is_array($credential)) {
            throw ValidationException::withMessages([
                'credential' => __('Invalid credential format.'),
            ]);
        }

        return $credential;
    }

    /**
     * Best-effort extraction of `clientDataJSON.origin` for diagnostic logging on failed ceremonies.
     *
     * @param  array<string, mixed>  $credential
     */
    private function extractClientDataOrigin(array $credential): ?string
    {
        try {
            $encoded = $credential['response']['clientDataJSON'] ?? null;
            if (! is_string($encoded) || $encoded === '') {
                return null;
            }
            $decoded = json_decode(Base64UrlSafe::decodeNoPadding($encoded), true);

            return is_array($decoded) && is_string($decoded['origin'] ?? null) ? $decoded['origin'] : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $credential
     */
    private function parseCredential(array $credential): PublicKeyCredential
    {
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

    private function recordFailedSignIn(PublicKeyCredential $credential): void
    {
        $passkey = Passkey::query()
            ->where('credential_id', Base64UrlSafe::encodeUnpadded($credential->rawId))
            ->first();

        if (! $passkey instanceof Passkey || ! $passkey->user instanceof User) {
            return;
        }

        app(UserSecurityActivityService::class)->record($passkey->user, 'sign_in_failed', 'failure', guard: 'sanctum');
    }
}
