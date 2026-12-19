<?php

declare(strict_types=1);

namespace App\Modules;

use App\Modules\Contracts\RegistryEntry;
use App\Modules\Exceptions\ModuleRegistryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;

final class RegistryClient
{
    private const string OFFICIAL_REGISTRY_URL = 'https://yukazakiri.github.io/koakademy-modules/registry.json';

    /** @var list<string> */
    private const array RETIRED_OFFICIAL_PUBLIC_KEYS = [
        'gnGm74yPDu7umv6sF0lzepJnEVEx7b9_HYDrAxjxYYs',
        'KCJJ_FC2iE_wABYvTlN9mAe-ShCj4bIN4CCcTqIKM8U',
        '1GpO3xQvNRd9G6NOxhQn4ZvdUdc7BmzQ_qvjzPp4RfU',
    ];

    private const string CURRENT_OFFICIAL_PUBLIC_KEY = 'uW2xN1JlUPgn7XbfaZaLe1DlmN3f7FXNUuIMh0Tvs4E';

    /**
     * @return list<RegistryEntry>
     */
    public function all(bool $forceRefresh = false): array
    {
        if (! (bool) config('modules-marketplace.enabled', false)) {
            return [];
        }

        $url = config('modules-marketplace.registry_url');

        if (! is_string($url) || mb_trim($url) === '') {
            return [];
        }

        if (! str_starts_with($url, 'https://')) {
            throw new ModuleRegistryException('The module registry URL must use HTTPS.');
        }

        $cacheKey = 'module-registry:'.hash('sha256', $url);
        $ttl = max(60, config()->integer('modules-marketplace.cache_ttl', 3600));

        if ($forceRefresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, $ttl, function () use ($url): array {
            $response = Http::acceptJson()
                ->connectTimeout(3)
                ->timeout(10)
                ->retry(2, 100)
                ->get($url)
                ->throw();

            $payload = $response->json();

            if (! is_array($payload)) {
                throw new ModuleRegistryException('The module registry response must be a JSON object.');
            }

            if (array_key_exists('packages_sha256', $payload)) {
                $packagesSha256 = $payload['packages_sha256'];
                if (! is_string($packagesSha256) || preg_match('/^[a-f0-9]{64}$/D', $packagesSha256) !== 1) {
                    throw new ModuleRegistryException('The module registry packages_sha256 value is invalid.');
                }
            }

            $this->verifySignature($payload, $url);

            if (($payload['schema'] ?? null) !== 1 || ! is_array($payload['modules'] ?? null) || ! array_is_list($payload['modules'])) {
                throw new ModuleRegistryException('The module registry response does not match schema version 1.');
            }

            try {
                return array_map(
                    static fn (mixed $entry): RegistryEntry => is_array($entry)
                        ? RegistryEntry::fromArray($entry)
                        : throw new ModuleRegistryException('Every registry module must be a JSON object.'),
                    $payload['modules'],
                );
            } catch (InvalidArgumentException $exception) {
                throw new ModuleRegistryException("The module registry contains an invalid module: {$exception->getMessage()}", previous: $exception);
            }
        });
    }

    public function find(string $identifier): ?RegistryEntry
    {
        foreach ($this->all() as $entry) {
            if (strcasecmp($entry->manifest->name, $identifier) === 0 || strcasecmp($entry->manifest->alias, $identifier) === 0) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function verifySignature(array $payload, string $registryUrl): void
    {
        if (! (bool) config('modules-marketplace.require_signature', true)) {
            return;
        }

        $signature = $payload['signature'] ?? null;
        $publicKey = config('modules-marketplace.public_key');

        if ((! is_string($publicKey) || mb_trim($publicKey) === '') && is_string(config('modules-marketplace.public_key_file'))) {
            $publicKey = is_file(config('modules-marketplace.public_key_file'))
                ? file_get_contents(config('modules-marketplace.public_key_file'))
                : null;
        }

        if (! is_array($signature) || ($signature['algorithm'] ?? null) !== 'ed25519' || ! is_string($signature['value'] ?? null)) {
            throw new ModuleRegistryException('The module registry must include an Ed25519 signature.');
        }

        if (! is_string($publicKey) || mb_trim($publicKey) === '') {
            throw new ModuleRegistryException('The module registry public key is not configured.');
        }

        $publicKey = mb_trim($publicKey);

        if ($registryUrl === self::OFFICIAL_REGISTRY_URL && in_array($publicKey, self::RETIRED_OFFICIAL_PUBLIC_KEYS, true)) {
            Log::warning('modules.retired_registry_public_key_used', [
                'registry_url' => $registryUrl,
                'message' => 'Configured MODULE_REGISTRY_PUBLIC_KEY is retired; migrate to the current official public key.',
            ]);
            $publicKey = self::CURRENT_OFFICIAL_PUBLIC_KEY;
        }

        $signatureBytes = $this->decodeBase64Url(mb_trim($signature['value']));
        $publicKeyBytes = $this->decodeBase64Url($publicKey);

        if (
            $signatureBytes === false
            || $signatureBytes === ''
            || $publicKeyBytes === false
            || $publicKeyBytes === ''
            || mb_strlen($signatureBytes, '8bit') !== SODIUM_CRYPTO_SIGN_BYTES
            || mb_strlen($publicKeyBytes, '8bit') !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
        ) {
            throw new ModuleRegistryException('The module registry signature or public key is invalid.');
        }

        unset($payload['signature']);

        try {
            $canonicalPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ModuleRegistryException('The module registry payload could not be canonicalized.', previous: $exception);
        }

        if (sodium_crypto_sign_verify_detached($signatureBytes, $canonicalPayload, $publicKeyBytes)) {
            return;
        }

        try {
            $sortedPayload = $this->sortKeysRecursively($payload);
            $sortedCanonicalPayload = json_encode($sortedPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ModuleRegistryException('The module registry payload could not be canonicalized.', previous: $exception);
        }

        if (! sodium_crypto_sign_verify_detached($signatureBytes, $sortedCanonicalPayload, $publicKeyBytes)) {
            throw new ModuleRegistryException('The module registry signature could not be verified.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function sortKeysRecursively(array $data): array
    {
        if (array_is_list($data)) {
            return array_map(
                fn (mixed $item): mixed => is_array($item) ? $this->sortKeysRecursively($item) : $item,
                $data,
            );
        }

        ksort($data);

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->sortKeysRecursively($value);
            }
        }

        return $data;
    }

    private function decodeBase64Url(string $value): string|false
    {
        $normalized = strtr(mb_trim($value), '-_', '+/');
        $remainder = mb_strlen($normalized, '8bit') % 4;

        if ($remainder !== 0) {
            $normalized .= str_repeat('=', 4 - $remainder);
        }

        return base64_decode($normalized, true);
    }
}
