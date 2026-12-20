<?php

declare(strict_types=1);

use App\Modules\Exceptions\ModuleRegistryException;
use App\Modules\RegistryClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

function moduleRegistryTestUrl(string $case): string
{
    return "https://registry.example.test/catalog-{$case}.json";
}

function unsignedModuleRegistryPayload(): array
{
    return [
        'schema' => 1,
        'modules' => [[
            'name' => 'LibrarySystem',
            'alias' => 'library-system',
            'description' => 'Library operations.',
            'author' => 'KoAkademy contributors',
            'license' => 'AGPL-3.0-or-later',
            'compatibility' => [
                'laravel' => '^13.0',
                'filament' => '^5.0',
            ],
            'providers' => ['Modules\\LibrarySystem\\Providers\\LibrarySystemServiceProvider'],
            'versions' => [[
                'version' => '1.4.2',
                'asset_url' => 'https://github.com/example/library-system/releases/download/v1.4.2/library-system.zip',
                'sha256' => str_repeat('a', 64),
                'released_at' => '2026-08-01',
                'requires' => [
                    'core' => '>=1.20.0',
                    'php' => '>=8.5',
                ],
            ]],
        ]],
    ];
}

beforeEach(function (): void {
    config([
        'modules-marketplace.enabled' => true,
        'modules-marketplace.require_signature' => false,
        'modules-marketplace.public_key' => null,
        'modules-marketplace.cache_ttl' => 60,
    ]);
});

it('fetches and validates a public module catalog', function (): void {
    $url = moduleRegistryTestUrl('valid');
    config(['modules-marketplace.registry_url' => $url]);
    Http::fake([$url => Http::response(unsignedModuleRegistryPayload())]);

    $entry = app(RegistryClient::class)->find('library-system');

    expect($entry)->not->toBeNull()
        ->and($entry->manifest->version)->toBe('1.4.2')
        ->and($entry->latestRelease()->sha256)->toBe(str_repeat('a', 64));

    Http::assertSentCount(1);
});

it('accepts a catalog with a valid Ed25519 signature', function (): void {
    $keyPair = sodium_crypto_sign_keypair();
    $publicKey = sodium_crypto_sign_publickey($keyPair);
    $secretKey = sodium_crypto_sign_secretkey($keyPair);
    $url = moduleRegistryTestUrl('signed');
    $payload = unsignedModuleRegistryPayload();
    $canonicalPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    $payload['signature'] = [
        'algorithm' => 'ed25519',
        'value' => mb_rtrim(strtr(base64_encode(sodium_crypto_sign_detached($canonicalPayload, $secretKey)), '+/', '-_'), '='),
    ];

    config([
        'modules-marketplace.registry_url' => $url,
        'modules-marketplace.require_signature' => true,
        'modules-marketplace.public_key' => mb_rtrim(strtr(base64_encode($publicKey), '+/', '-_'), '='),
    ]);
    Http::fake([$url => Http::response($payload)]);

    expect(app(RegistryClient::class)->all())->toHaveCount(1);
});

it('refuses an unsigned catalog when signature verification is required', function (): void {
    $url = moduleRegistryTestUrl('unsigned');
    config([
        'modules-marketplace.registry_url' => $url,
        'modules-marketplace.require_signature' => true,
    ]);
    Http::fake([$url => Http::response(unsignedModuleRegistryPayload())]);

    expect(fn (): array => app(RegistryClient::class)->all())
        ->toThrow(ModuleRegistryException::class, 'Ed25519 signature');
});

it('refuses registry URLs that are not HTTPS', function (): void {
    config(['modules-marketplace.registry_url' => 'http://registry.example.test/catalog.json']);

    expect(fn (): array => app(RegistryClient::class)->all())
        ->toThrow(ModuleRegistryException::class, 'must use HTTPS');
});

it('can force a fresh catalog fetch without waiting for the cache ttl', function (): void {
    $url = moduleRegistryTestUrl('refresh');
    config(['modules-marketplace.registry_url' => $url]);

    Http::fake([$url => Http::sequence()
        ->push(unsignedModuleRegistryPayload())
        ->push(unsignedModuleRegistryPayload())]);

    $client = app(RegistryClient::class);
    $client->all();
    $client->all(forceRefresh: true);

    Http::assertSentCount(2);
});

it('trims trailing newlines when reading the public key from a file', function (): void {
    $keyPair = sodium_crypto_sign_keypair();
    $publicKey = sodium_crypto_sign_publickey($keyPair);
    $secretKey = sodium_crypto_sign_secretkey($keyPair);
    $url = moduleRegistryTestUrl('key-file');
    $payload = unsignedModuleRegistryPayload();
    $canonicalPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    $payload['signature'] = [
        'algorithm' => 'ed25519',
        'value' => mb_rtrim(strtr(base64_encode(sodium_crypto_sign_detached($canonicalPayload, $secretKey)), '+/', '-_'), '='),
    ];

    $keyFile = tempnam(sys_get_temp_dir(), 'registry-key-');
    expect($keyFile)->toBeString();

    try {
        file_put_contents($keyFile, mb_rtrim(strtr(base64_encode($publicKey), '+/', '-_'), '=')."\n");

        config([
            'modules-marketplace.registry_url' => $url,
            'modules-marketplace.require_signature' => true,
            'modules-marketplace.public_key' => null,
            'modules-marketplace.public_key_file' => $keyFile,
        ]);
        Http::fake([$url => Http::response($payload)]);

        expect(app(RegistryClient::class)->all())->toHaveCount(1);
    } finally {
        @unlink($keyFile);
    }
});

it('does not remap the retired official key for non-official registry URLs', function (): void {
    $keyPair = sodium_crypto_sign_keypair();
    $secretKey = sodium_crypto_sign_secretkey($keyPair);
    $url = moduleRegistryTestUrl('custom-retired-key');
    $payload = unsignedModuleRegistryPayload();
    $canonicalPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    $payload['signature'] = [
        'algorithm' => 'ed25519',
        'value' => mb_rtrim(strtr(base64_encode(sodium_crypto_sign_detached($canonicalPayload, $secretKey)), '+/', '-_'), '='),
    ];

    config([
        'modules-marketplace.registry_url' => $url,
        'modules-marketplace.require_signature' => true,
        'modules-marketplace.public_key' => 'gnGm74yPDu7umv6sF0lzepJnEVEx7b9_HYDrAxjxYYs',
    ]);
    Http::fake([$url => Http::response($payload)]);

    expect(fn (): array => app(RegistryClient::class)->all())
        ->toThrow(ModuleRegistryException::class, 'could not be verified');
});

it('verifies the official registry signed with the rotated key even when an older deployment still configures the retired default key', function (): void {
    Log::spy();

    $officialUrl = 'https://yukazakiri.github.io/koakademy-modules/registry.json';
    $payload = [
        'schema' => 1,
        'modules' => [],
        'signature' => [
            'algorithm' => 'ed25519',
            'value' => str_repeat('A', 86),
        ],
    ];

    config([
        'modules-marketplace.registry_url' => $officialUrl,
        'modules-marketplace.require_signature' => true,
        'modules-marketplace.public_key' => 'gnGm74yPDu7umv6sF0lzepJnEVEx7b9_HYDrAxjxYYs',
    ]);
    Http::fake([$officialUrl => Http::response($payload)]);

    // Still strictly enforces Ed25519 verification against the current official key.
    expect(fn (): array => app(RegistryClient::class)->all(forceRefresh: true))
        ->toThrow(ModuleRegistryException::class, 'could not be verified');

    Log::shouldHaveReceived('warning')
        ->once()
        ->with('modules.retired_registry_public_key_used', Mockery::type('array'));
});

it('validates packages_sha256 format when present in the registry catalog', function (): void {
    $validUrl = moduleRegistryTestUrl('valid-packages-sha256');
    $validPayload = unsignedModuleRegistryPayload();
    $validPayload['packages_sha256'] = str_repeat('b', 64);

    config(['modules-marketplace.registry_url' => $validUrl]);
    Http::fake([$validUrl => Http::response($validPayload)]);

    expect(app(RegistryClient::class)->all(forceRefresh: true))->toHaveCount(1);
    Http::assertSentCount(1);

    $invalidUrl = moduleRegistryTestUrl('invalid-packages-sha256');
    $invalidPayload = unsignedModuleRegistryPayload();
    $invalidPayload['packages_sha256'] = 'NOT-A-VALID-SHA256';

    config(['modules-marketplace.registry_url' => $invalidUrl]);
    Http::fake([$invalidUrl => Http::response($invalidPayload)]);

    expect(fn (): array => app(RegistryClient::class)->all(forceRefresh: true))
        ->toThrow(ModuleRegistryException::class, 'packages_sha256');
});

it('verifies a signature when associative keys were reordered relative to a recursively ksort-ed payload', function (): void {
    $keyPair = sodium_crypto_sign_keypair();
    $publicKey = sodium_crypto_sign_publickey($keyPair);
    $secretKey = sodium_crypto_sign_secretkey($keyPair);
    $url = moduleRegistryTestUrl('ksort-fallback');

    $payload = unsignedModuleRegistryPayload();
    $sortKeys = static function (array $data) use (&$sortKeys): array {
        if (array_is_list($data)) {
            return array_map(static fn (mixed $item): mixed => is_array($item) ? $sortKeys($item) : $item, $data);
        }

        ksort($data);
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $sortKeys($value);
            }
        }

        return $data;
    };

    $sortedCanonical = json_encode(
        $sortKeys($payload),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
    );

    // Deliver the payload in its original unsorted insertion order, signed with sorted canonical JSON.
    $payload['signature'] = [
        'algorithm' => 'ed25519',
        'value' => mb_rtrim(strtr(base64_encode(sodium_crypto_sign_detached($sortedCanonical, $secretKey)), '+/', '-_'), '='),
    ];

    config([
        'modules-marketplace.registry_url' => $url,
        'modules-marketplace.require_signature' => true,
        'modules-marketplace.public_key' => mb_rtrim(strtr(base64_encode($publicKey), '+/', '-_'), '='),
    ]);
    Http::fake([$url => Http::response($payload)]);

    expect(app(RegistryClient::class)->all(forceRefresh: true))->toHaveCount(1);

    // Tampered payload still fails both primary and ksort-ed verification.
    $tamperedUrl = moduleRegistryTestUrl('ksort-tampered');
    $tampered = $payload;
    $tampered['modules'][0]['author'] = 'Tampered Author';
    config(['modules-marketplace.registry_url' => $tamperedUrl]);
    Http::fake([$tamperedUrl => Http::response($tampered)]);

    expect(fn (): array => app(RegistryClient::class)->all(forceRefresh: true))
        ->toThrow(ModuleRegistryException::class, 'could not be verified');
});
