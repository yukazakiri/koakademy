<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Models\MobileDeviceToken;
use App\Models\User;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response as HttpResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Firebase Cloud Messaging (FCM) HTTP v1 sender using Google Service Account OAuth2 JWTs.
 * Supports white-label & self-hosted deployments via either a service account JSON file path
 * (`FCM_SERVICE_ACCOUNT_PATH`) or inline/base64 JSON (`FCM_SERVICE_ACCOUNT_JSON`).
 */
final class FcmPushService
{
    private const string ACCESS_TOKEN_CACHE_KEY = 'koakademy:fcm:oauth2_access_token';

    private const string OAUTH_TOKEN_URI = 'https://oauth2.googleapis.com/token';

    private const string FCM_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function isConfigured(): bool
    {
        if (! (bool) config('mobile.fcm.enabled', false)) {
            return false;
        }

        return $this->resolveCredentials() !== null;
    }

    /**
     * Send a push notification to all registered mobile devices belonging to the given user.
     *
     * @param  array<string, string>  $data
     * @return array{sent: int, failed: int, skipped: bool}
     */
    public function sendToUser(
        User $user,
        string $title,
        string $body,
        string $channelId = 'ko_classes',
        array $data = [],
        bool $onlyClassReminderDevices = false,
        ?string $category = null,
        bool $bypassQuietHours = false,
    ): array {
        return $this->sendToUsers(
            userIds: [$user->id],
            title: $title,
            body: $body,
            data: $data,
            channelId: $channelId,
            onlyClassReminderDevices: $onlyClassReminderDevices,
            category: $category,
            bypassQuietHours: $bypassQuietHours,
        );
    }

    /**
     * Send a push notification to all registered mobile devices belonging to the given user IDs.
     *
     * @param  array<int, int>  $userIds
     * @param  array<string, string>  $data
     * @return array{sent: int, failed: int, skipped: bool}
     */
    public function sendToUsers(
        array $userIds,
        string $title,
        string $body,
        array $data = [],
        string $channelId = 'ko_announcements',
        bool $onlyClassReminderDevices = false,
        ?string $category = null,
        bool $bypassQuietHours = false,
    ): array {
        if (! $this->isConfigured() || $userIds === []) {
            return ['sent' => 0, 'failed' => 0, 'skipped' => true];
        }

        $query = MobileDeviceToken::query()->whereIn('user_id', array_values(array_unique($userIds)));
        if ($onlyClassReminderDevices) {
            $query->where('class_reminders_enabled', true);
        }

        $devices = $query->get()->filter(
            static fn (MobileDeviceToken $device): bool => $device->allowsNotification(
                channelId: $channelId,
                category: $category ?? ($data['type'] ?? null),
                bypassQuietHours: $bypassQuietHours,
            ),
        )->values();

        return $this->sendToDevices(
            devices: $devices,
            title: $title,
            body: $body,
            data: $data,
            channelId: $channelId,
        );
    }

    /**
     * Send a push notification directly to a pre-filtered collection of mobile devices.
     *
     * @param  iterable<int, MobileDeviceToken>  $devices
     * @param  array<string, string>  $data
     * @return array{sent: int, failed: int, skipped: bool}
     */
    public function sendToDevices(
        iterable $devices,
        string $title,
        string $body,
        array $data = [],
        string $channelId = 'ko_announcements',
    ): array {
        $deviceCollection = collect($devices)->values();
        if (! $this->isConfigured() || $deviceCollection->isEmpty()) {
            return ['sent' => 0, 'failed' => 0, 'skipped' => true];
        }

        $credentials = $this->resolveCredentials();
        if ($credentials === null) {
            return ['sent' => 0, 'failed' => 0, 'skipped' => true];
        }

        $accessToken = $this->fetchAccessToken($credentials);
        if ($accessToken === null) {
            return ['sent' => 0, 'failed' => $deviceCollection->count(), 'skipped' => false];
        }

        $projectId = $credentials['project_id'];
        $endpoint = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";

        $sent = 0;
        $failed = 0;

        $stringData = array_merge(
            [
                'title' => $title,
                'body' => $body,
                'channel_id' => $channelId,
            ],
            array_map(static fn (mixed $v): string => (string) $v, $data),
        );

        foreach ($deviceCollection->chunk(25) as $deviceBatch) {
            $deviceList = $deviceBatch->values();

            $responses = Http::pool(static function (Pool $pool) use (
                $deviceList,
                $accessToken,
                $endpoint,
                $title,
                $body,
                $stringData,
                $channelId,
            ): void {
                foreach ($deviceList as $device) {
                    $payload = [
                        'message' => [
                            'token' => $device->token,
                            'notification' => [
                                'title' => $title,
                                'body' => $body,
                            ],
                            'data' => $stringData,
                            'android' => [
                                'priority' => 'HIGH',
                                'notification' => [
                                    'channel_id' => $channelId,
                                    'sound' => 'default',
                                ],
                            ],
                        ],
                    ];

                    $pool->as('device_'.$device->id)
                        ->timeout(6)
                        ->connectTimeout(4)
                        ->withToken($accessToken)
                        ->acceptJson()
                        ->post($endpoint, $payload);
                }
            });

            foreach ($deviceList as $device) {
                $response = $responses['device_'.$device->id] ?? null;

                if ($response instanceof HttpResponse) {
                    if ($response->successful()) {
                        $sent++;

                        continue;
                    }

                    $failed++;
                    $errorCode = (string) ($response->json('error.details.0.errorCode')
                        ?? $response->json('error.status')
                        ?? '');

                    if (in_array($errorCode, ['UNREGISTERED', 'INVALID_ARGUMENT', 'NOT_FOUND'], true) || $response->status() === 404) {
                        $device->delete();
                    } else {
                        Log::warning('FCM push send failed.', [
                            'user_id' => $device->user_id,
                            'device_id' => $device->id,
                            'status' => $response->status(),
                            'error' => $errorCode,
                        ]);
                    }
                } else {
                    $failed++;
                    Log::warning('FCM push request exception.', [
                        'user_id' => $device->user_id,
                        'device_id' => $device->id,
                        'error' => $response instanceof Throwable ? $response->getMessage() : 'Unknown pool error',
                    ]);
                }
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'skipped' => false];
    }

    /**
     * @return array{project_id: string, client_email: string, private_key: string, token_uri: string}|null
     */
    private function resolveCredentials(): ?array
    {
        $rawJson = mb_trim((string) config('mobile.fcm.service_account_json', ''));
        if ($rawJson === '') {
            $path = mb_trim((string) config('mobile.fcm.service_account_path', ''));
            if ($path !== '' && is_file($path) && is_readable($path)) {
                $contents = file_get_contents($path);
                $rawJson = is_string($contents) ? mb_trim($contents) : '';
            }
        }

        if ($rawJson === '') {
            return null;
        }

        if (! str_starts_with($rawJson, '{')) {
            $decodedB64 = base64_decode($rawJson, true);
            if (is_string($decodedB64) && str_starts_with(mb_trim($decodedB64), '{')) {
                $rawJson = mb_trim($decodedB64);
            }
        }

        $parsed = json_decode($rawJson, true);
        if (! is_array($parsed)) {
            return null;
        }

        $projectId = mb_trim((string) (config('mobile.fcm.project_id') ?: ($parsed['project_id'] ?? '')));
        $clientEmail = mb_trim((string) ($parsed['client_email'] ?? ''));
        $privateKey = (string) ($parsed['private_key'] ?? '');
        $tokenUri = mb_trim((string) ($parsed['token_uri'] ?? self::OAUTH_TOKEN_URI));

        if ($projectId === '' || $clientEmail === '' || $privateKey === '') {
            return null;
        }

        return [
            'project_id' => $projectId,
            'client_email' => $clientEmail,
            'private_key' => $privateKey,
            'token_uri' => $tokenUri !== '' ? $tokenUri : self::OAUTH_TOKEN_URI,
        ];
    }

    /**
     * @param  array{project_id: string, client_email: string, private_key: string, token_uri: string}  $credentials
     */
    private function fetchAccessToken(array $credentials): ?string
    {
        $cacheKey = self::ACCESS_TOKEN_CACHE_KEY.':'.hash('sha256', $credentials['project_id'].'|'.$credentials['client_email']);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $assertion = $this->buildSignedJwtAssertion($credentials);
        if ($assertion === null) {
            return null;
        }

        try {
            $response = Http::timeout(10)
                ->asForm()
                ->post($credentials['token_uri'], [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $assertion,
                ]);

            if (! $response->successful()) {
                Log::warning('FCM OAuth2 token exchange failed.', [
                    'status' => $response->status(),
                ]);

                return null;
            }

            $token = $response->json('access_token');
            $expiresIn = max(120, (int) ($response->json('expires_in') ?? 3600));
            if (! is_string($token) || $token === '') {
                return null;
            }

            Cache::put($cacheKey, $token, now()->addSeconds($expiresIn - 120));

            return $token;
        } catch (Throwable $e) {
            Log::warning('FCM OAuth2 token exchange error.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * @param  array{project_id: string, client_email: string, private_key: string, token_uri: string}  $credentials
     */
    private function buildSignedJwtAssertion(array $credentials): ?string
    {
        $now = time();
        $header = $this->base64UrlEncode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $this->base64UrlEncode((string) json_encode([
            'iss' => $credentials['client_email'],
            'scope' => self::FCM_SCOPE,
            'aud' => $credentials['token_uri'],
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        $unsigned = "{$header}.{$claims}";
        $signature = '';
        $key = openssl_pkey_get_private($credentials['private_key']);
        if ($key === false) {
            Log::warning('FCM service account private key could not be loaded.');

            return null;
        }

        $ok = openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256);
        if (! $ok) {
            return null;
        }

        return $unsigned.'.'.$this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string $raw): string
    {
        return mb_rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
