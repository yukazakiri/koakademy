<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\User;
use App\Modules\InstalledModuleCatalog;
use App\Modules\ModuleManifestRepository;
use App\Modules\ModuleStateRepository;
use App\Modules\Runtime\ExtensionInstallerService;
use App\Modules\Runtime\RuntimeExtensionAutoloader;
use App\Modules\Runtime\RuntimeExtensionStore;
use App\Modules\Runtime\SafeZipExtractor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

function encodeBase64UrlForRuntimeTest(string $bytes): string
{
    return mb_rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/**
 * @param  array<string, string>  $files
 */
function buildExtensionZipBytes(array $files, ?string $wrapperFolder = null, ?string $symlinkEntry = null): string
{
    $tempZip = storage_path('framework/testing/ext-zip-'.bin2hex(random_bytes(8)).'.zip');
    File::ensureDirectoryExists(dirname($tempZip));

    $zip = new ZipArchive;
    expect($zip->open($tempZip, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();

    foreach ($files as $relativePath => $contents) {
        $entryPath = $wrapperFolder !== null ? "{$wrapperFolder}/{$relativePath}" : $relativePath;
        $zip->addFromString($entryPath, $contents);
    }

    if ($symlinkEntry !== null) {
        $zip->addFromString($symlinkEntry, '/etc/passwd');
        $index = $zip->locateName($symlinkEntry);
        expect($index)->not->toBeFalse();
        // Mark entry as a Unix symlink (OPS_UNIX = 3, mode 0120777 << 16).
        $zip->setExternalAttributesIndex((int) $index, 3, 0120777 << 16);
    }

    $zip->close();
    $bytes = (string) file_get_contents($tempZip);
    @unlink($tempZip);

    return $bytes;
}

/**
 * @param  list<array<string, mixed>>  $modules
 * @return array{payload: array<string, mixed>, publicKey: string}
 */
function buildSignedRegistryPayload(array $modules): array
{
    $keypair = sodium_crypto_sign_keypair();
    $publicKey = encodeBase64UrlForRuntimeTest(sodium_crypto_sign_publickey($keypair));
    $secretKey = sodium_crypto_sign_secretkey($keypair);

    $payload = [
        'schema' => 1,
        'generated_at' => now()->toIso8601String(),
        'modules' => $modules,
    ];

    $canonical = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    $signature = sodium_crypto_sign_detached($canonical, $secretKey);

    $payload['signature'] = [
        'algorithm' => 'ed25519',
        'value' => encodeBase64UrlForRuntimeTest($signature),
    ];

    return [
        'payload' => $payload,
        'publicKey' => $publicKey,
    ];
}

/**
 * @param  array<string, string>  $composerRequire
 */
function buildSampleRuntimeArchive(
    string $version,
    string $name = 'SampleRuntime',
    string $alias = 'sample-runtime',
    string $composerPackage = 'acme/sample-runtime',
    string $namespace = 'Acme\\SampleRuntime',
    string $providerShort = 'SampleRuntimeServiceProvider',
    array $composerRequire = ['php' => '>=8.5'],
    bool $includeMigration = true,
): string {
    $providerClass = "{$namespace}\\Providers\\{$providerShort}";
    $migrationTimestamp = str_replace('.', '_', $version);

    $files = [
        'module.json' => json_encode([
            'name' => $name,
            'alias' => $alias,
            'composer_package' => $composerPackage,
            'version' => $version,
            'description' => "Runtime test module {$version}",
            'author' => 'KoAkademy Test Suite',
            'license' => 'MIT',
            'requires' => [
                'core' => '>=0.0.1',
                'php' => '>=8.5',
                'modules' => [],
            ],
            'compatibility' => [
                'laravel' => '^13.0',
                'filament' => '^5.0',
            ],
            'providers' => [$providerClass],
            'permissions' => ["{$alias}.view"],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'composer.json' => json_encode([
            'name' => $composerPackage,
            'version' => $version,
            'require' => $composerRequire,
            'autoload' => [
                'psr-4' => [
                    "{$namespace}\\" => 'app/',
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        "app/Providers/{$providerShort}.php" => <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Providers;

use Illuminate\\Support\\ServiceProvider;

final class {$providerShort} extends ServiceProvider
{
    public const string VERSION = '{$version}';

    public function register(): void {}

    public function boot(): void {}
}
PHP,
        'dist/widget.js' => "export const version = '{$version}';\n",
        'dist/icon.svg' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"></svg>',
    ];

    if ($includeMigration) {
        $files["database/migrations/2026_12_20_000{$migrationTimestamp}_create_sample_runtime_items_table.php"] = <<<'PHP'
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sample_runtime_items')) {
            Schema::create('sample_runtime_items', function (Blueprint $table): void {
                $table->id();
                $table->string('title');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sample_runtime_items');
    }
};
PHP;
    }

    return buildExtensionZipBytes($files, wrapperFolder: "koakademy-module-{$alias}-{$version}");
}

beforeEach(function (): void {
    $this->runtimeExtensionsPath = storage_path('framework/testing/runtime-extensions-'.bin2hex(random_bytes(8)));
    File::ensureDirectoryExists($this->runtimeExtensionsPath);

    $this->statusesPath = storage_path('framework/testing/runtime-statuses-'.bin2hex(random_bytes(8)).'.json');
    File::copy(base_path('modules_statuses.json'), $this->statusesPath);

    config([
        'modules-marketplace.enabled' => true,
        'modules-marketplace.require_signature' => true,
        'modules-marketplace.runtime_install.enabled' => true,
        'modules-marketplace.runtime_install.path' => $this->runtimeExtensionsPath,
        'modules-marketplace.runtime_install.allowed_download_hosts' => ['1.1.1.1'],
        'modules-marketplace.runtime_install.auto_reload_octane' => false,
        'modules.statuses-file' => $this->statusesPath,
    ]);

    $this->app->instance(RuntimeExtensionStore::class, new RuntimeExtensionStore($this->runtimeExtensionsPath));
    app(InstalledModuleCatalog::class)->forget();
    foreach ([ModuleManifestRepository::class, ModuleStateRepository::class, ExtensionInstallerService::class] as $binding) {
        app()->forgetInstance($binding);
    }
    Cache::flush();
});

afterEach(function (): void {
    if (app()->bound(RuntimeExtensionAutoloader::class)) {
        app(RuntimeExtensionAutoloader::class)->unregister();
    }

    Schema::dropIfExists('sample_runtime_items');
    File::deleteDirectory($this->runtimeExtensionsPath);
    File::delete([$this->statusesPath, $this->statusesPath.'.lock']);
    app(InstalledModuleCatalog::class)->forget();
});

it('installs, migrates, serves assets, updates, rolls back, and uninstalls a signed runtime extension', function (): void {
    Role::firstOrCreate(['name' => UserRole::Admin->value, 'guard_name' => 'web']);
    $superAdmin = User::factory()->create(['role' => UserRole::Admin]);
    $superAdmin->assignRole(UserRole::Admin->value);

    $zipV1 = buildSampleRuntimeArchive('1.0.0');
    $shaV1 = hash('sha256', $zipV1);
    $zipV2 = buildSampleRuntimeArchive('1.1.0', includeMigration: false);
    $shaV2 = hash('sha256', $zipV2);

    $signed = buildSignedRegistryPayload([
        [
            'name' => 'SampleRuntime',
            'alias' => 'sample-runtime',
            'composer_package' => 'acme/sample-runtime',
            'version' => '1.1.0',
            'description' => 'Signed runtime module',
            'author' => 'KoAkademy Test Suite',
            'license' => 'MIT',
            'requires' => ['core' => '>=0.0.1', 'php' => '>=8.5', 'modules' => []],
            'compatibility' => ['laravel' => '^13.0', 'filament' => '^5.0'],
            'providers' => ['Acme\\SampleRuntime\\Providers\\SampleRuntimeServiceProvider'],
            'versions' => [
                [
                    'version' => '1.1.0',
                    'asset_url' => 'https://1.1.1.1/releases/sample-runtime-1.1.0.zip',
                    'sha256' => $shaV2,
                    'released_at' => '2026-12-20T12:00:00Z',
                ],
                [
                    'version' => '1.0.0',
                    'asset_url' => 'https://1.1.1.1/releases/sample-runtime-1.0.0.zip',
                    'sha256' => $shaV1,
                    'released_at' => '2026-12-19T12:00:00Z',
                ],
            ],
        ],
    ]);

    config([
        'modules-marketplace.registry_url' => 'https://1.1.1.1/registry.json',
        'modules-marketplace.public_key' => $signed['publicKey'],
    ]);

    Http::fake([
        'https://1.1.1.1/registry.json' => Http::response($signed['payload'], 200),
        'https://1.1.1.1/releases/sample-runtime-1.0.0.zip' => Http::response($zipV1, 200, ['Content-Type' => 'application/zip']),
        'https://1.1.1.1/releases/sample-runtime-1.1.0.zip' => Http::response($zipV2, 200, ['Content-Type' => 'application/zip']),
    ]);

    // 1. Install v1.0.0 via one-click Marketplace endpoint
    actingAs($superAdmin)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/SampleRuntime/install'), ['version' => '1.0.0'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $installed = app(ModuleManifestRepository::class)->installedModule('SampleRuntime');
    expect($installed)->not->toBeNull()
        ->and($installed->isRuntime())->toBeTrue()
        ->and($installed->manifest->version)->toBe('1.0.0')
        ->and(Schema::hasTable('sample_runtime_items'))->toBeTrue()
        ->and(Permission::where('name', 'sample-runtime.view')->where('guard_name', 'web')->exists())->toBeTrue()
        ->and(class_exists('Acme\\SampleRuntime\\Providers\\SampleRuntimeServiceProvider'))->toBeTrue();

    // 2. Serve pre-built runtime extension static/ESM assets safely
    $assetResponse = actingAs($superAdmin)
        ->get('/extensions/sample-runtime/1.0.0/widget.js')
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($assetResponse->baseResponse)->toBeInstanceOf(Symfony\Component\HttpFoundation\BinaryFileResponse::class);
    expect(file_get_contents($assetResponse->baseResponse->getFile()->getPathname()))
        ->toContain("export const version = '1.0.0';");

    actingAs($superAdmin)
        ->get('/extensions/sample-runtime/1.0.0/icon.svg')
        ->assertOk()
        ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");

    actingAs($superAdmin)
        ->get('/extensions/sample-runtime/1.0.0/../module.json')
        ->assertNotFound();

    // Disabling immediately hides runtime assets too
    app(ModuleStateRepository::class)->setEnabled('SampleRuntime', false);
    app()->forgetScopedInstances();
    actingAs($superAdmin)
        ->get('/extensions/sample-runtime/1.0.0/widget.js')
        ->assertNotFound();

    app(ModuleStateRepository::class)->setEnabled('SampleRuntime', true);
    app()->forgetScopedInstances();

    // 3. Verify Marketplace UI exposes update + uninstall metadata
    actingAs($superAdmin)
        ->get(portalUrlForAdministrators('/administrators/module-marketplace'))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $page->where('marketplace.runtime_install_enabled', true);
            $modules = collect($page->toArray()['props']['marketplace']['modules']);
            $sample = $modules->firstWhere('name', 'SampleRuntime');
            expect($sample)->not->toBeNull()
                ->and($sample['installed'])->toBeTrue()
                ->and($sample['installation_source'])->toBe('runtime')
                ->and($sample['installed_version'])->toBe('1.0.0')
                ->and($sample['update_available'])->toBeTrue()
                ->and($sample['can_update'])->toBeTrue()
                ->and($sample['can_uninstall'])->toBeTrue();
        });

    // 4. One-click update from 1.0.0 -> 1.1.0
    actingAs($superAdmin)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/SampleRuntime/update'), ['version' => '1.1.0'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updated = app(ModuleManifestRepository::class)->installedModule('SampleRuntime');
    $store = app(RuntimeExtensionStore::class);
    $record = $store->find('SampleRuntime');
    expect($updated?->manifest->version)->toBe('1.1.0')
        ->and($record?->previousVersion)->toBe('1.0.0')
        ->and($store->canRollback($record))->toBeTrue();

    // 5. One-click rollback from 1.1.0 -> 1.0.0
    actingAs($superAdmin)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/SampleRuntime/rollback'))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(app(ModuleManifestRepository::class)->installedModule('SampleRuntime')?->manifest->version)->toBe('1.0.0');

    // 6. One-click uninstall removes runtime files while preserving database tables
    actingAs($superAdmin)
        ->delete(portalUrlForAdministrators('/administrators/module-marketplace/SampleRuntime/uninstall'))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(app(ModuleManifestRepository::class)->installedModule('SampleRuntime'))->toBeNull()
        ->and($store->find('SampleRuntime'))->toBeNull()
        ->and(Schema::hasTable('sample_runtime_items'))->toBeTrue();
});

it('supersedes a bundled Composer package with a runtime overlay and rolls back cleanly to the bundled copy', function (): void {
    $bundled = app(ModuleManifestRepository::class)->installedModule('OnlineResources');
    expect($bundled)->not->toBeNull()
        ->and($bundled->isComposer())->toBeTrue();
    $bundledVersion = $bundled->manifest->version;

    $overlayZip = buildSampleRuntimeArchive(
        version: '9.9.9',
        name: 'OnlineResources',
        alias: 'online-resources',
        composerPackage: 'koakademy/online-resources',
        namespace: 'Modules\\OnlineResources',
        providerShort: 'OnlineResourcesServiceProvider',
        includeMigration: false,
    );

    $signed = buildSignedRegistryPayload([
        [
            'name' => 'OnlineResources',
            'alias' => 'online-resources',
            'composer_package' => 'koakademy/online-resources',
            'version' => '9.9.9',
            'description' => 'Runtime overlay for OnlineResources',
            'author' => 'KoAkademy contributors',
            'license' => 'AGPL-3.0-or-later',
            'requires' => ['core' => '>=0.0.1', 'php' => '>=8.5', 'modules' => []],
            'compatibility' => ['laravel' => '^13.0', 'filament' => '^5.0'],
            'providers' => ['Modules\\OnlineResources\\Providers\\OnlineResourcesServiceProvider'],
            'versions' => [
                [
                    'version' => '9.9.9',
                    'asset_url' => 'https://1.1.1.1/releases/online-resources-9.9.9.zip',
                    'sha256' => hash('sha256', $overlayZip),
                    'released_at' => '2026-12-20T12:00:00Z',
                ],
            ],
        ],
    ]);

    config([
        'modules-marketplace.registry_url' => 'https://1.1.1.1/registry.json',
        'modules-marketplace.public_key' => $signed['publicKey'],
    ]);

    Http::fake([
        'https://1.1.1.1/registry.json' => Http::response($signed['payload'], 200),
        'https://1.1.1.1/releases/online-resources-9.9.9.zip' => Http::response($overlayZip, 200),
    ]);

    $this->artisan('modules:install', ['module' => 'OnlineResources'])->assertSuccessful();

    $active = app(ModuleManifestRepository::class)->installedModule('OnlineResources');
    expect($active)->not->toBeNull()
        ->and($active->isRuntime())->toBeTrue()
        ->and($active->manifest->version)->toBe('9.9.9')
        ->and($active->bundledVersion)->toBe($bundledVersion);

    $this->artisan('modules:rollback', ['module' => 'OnlineResources'])->assertSuccessful();

    $restored = app(ModuleManifestRepository::class)->installedModule('OnlineResources');
    expect($restored)->not->toBeNull()
        ->and($restored->isComposer())->toBeTrue()
        ->and($restored->manifest->version)->toBe($bundledVersion);
});

it('rejects tampered SHA-256 hashes, missing Composer dependencies, and disallowed download hosts fail-closed', function (): void {
    $goodZip = buildSampleRuntimeArchive('1.0.0');
    $wrongHash = str_repeat('a', 64);

    $signedBadHash = buildSignedRegistryPayload([
        [
            'name' => 'TamperedModule',
            'alias' => 'tampered-module',
            'composer_package' => 'acme/tampered-module',
            'version' => '1.0.0',
            'description' => 'Tampered checksum test',
            'author' => 'Test',
            'license' => 'MIT',
            'requires' => ['core' => '>=0.0.1', 'php' => '>=8.5', 'modules' => []],
            'compatibility' => ['laravel' => '^13.0', 'filament' => '^5.0'],
            'providers' => ['Acme\\Tampered\\Providers\\TamperedServiceProvider'],
            'versions' => [
                [
                    'version' => '1.0.0',
                    'asset_url' => 'https://1.1.1.1/releases/tampered.zip',
                    'sha256' => $wrongHash,
                ],
            ],
        ],
    ]);

    config([
        'modules-marketplace.registry_url' => 'https://1.1.1.1/registry-bad.json',
        'modules-marketplace.public_key' => $signedBadHash['publicKey'],
    ]);

    Http::fake([
        'https://1.1.1.1/registry-bad.json' => Http::response($signedBadHash['payload'], 200),
        'https://1.1.1.1/releases/tampered.zip' => Http::response($goodZip, 200),
    ]);

    expect(fn () => app(ExtensionInstallerService::class)->install('TamperedModule'))
        ->toThrow(RuntimeException::class, 'SHA-256 verification failed');
    expect(app(RuntimeExtensionStore::class)->find('TamperedModule'))->toBeNull();

    // Missing third-party Composer library in host vendor/ must be rejected before activation
    $missingDepZip = buildSampleRuntimeArchive(
        version: '1.0.0',
        name: 'MissingDep',
        alias: 'missing-dep',
        composerPackage: 'acme/missing-dep',
        namespace: 'Acme\\MissingDep',
        providerShort: 'MissingDepServiceProvider',
        composerRequire: ['php' => '>=8.5', 'acme/not-in-container-image' => '^1.0'],
        includeMigration: false,
    );

    $signedMissingDep = buildSignedRegistryPayload([
        [
            'name' => 'MissingDep',
            'alias' => 'missing-dep',
            'composer_package' => 'acme/missing-dep',
            'version' => '1.0.0',
            'description' => 'Missing library test',
            'author' => 'Test',
            'license' => 'MIT',
            'requires' => ['core' => '>=0.0.1', 'php' => '>=8.5', 'modules' => []],
            'compatibility' => ['laravel' => '^13.0', 'filament' => '^5.0'],
            'providers' => ['Acme\\MissingDep\\Providers\\MissingDepServiceProvider'],
            'versions' => [
                [
                    'version' => '1.0.0',
                    'asset_url' => 'https://1.1.1.1/releases/missing-dep.zip',
                    'sha256' => hash('sha256', $missingDepZip),
                ],
            ],
        ],
    ]);

    config([
        'modules-marketplace.registry_url' => 'https://1.1.1.1/registry-dep.json',
        'modules-marketplace.public_key' => $signedMissingDep['publicKey'],
    ]);

    Http::fake([
        'https://1.1.1.1/registry-dep.json' => Http::response($signedMissingDep['payload'], 200),
        'https://1.1.1.1/releases/missing-dep.zip' => Http::response($missingDepZip, 200),
    ]);

    expect(fn () => app(ExtensionInstallerService::class)->install('MissingDep'))
        ->toThrow(RuntimeException::class, 'not included in this container image');
    expect(app(RuntimeExtensionStore::class)->find('MissingDep'))->toBeNull();

    // Disallowed host & private IP bypass via AI_ALLOWED_PRIVATE_HOSTS must both fail
    $signedPrivate = buildSignedRegistryPayload([
        [
            'name' => 'PrivateHost',
            'alias' => 'private-host',
            'composer_package' => 'acme/private-host',
            'version' => '1.0.0',
            'description' => 'Private IP test',
            'author' => 'Test',
            'license' => 'MIT',
            'requires' => ['core' => '>=0.0.1', 'php' => '>=8.5', 'modules' => []],
            'compatibility' => ['laravel' => '^13.0', 'filament' => '^5.0'],
            'providers' => ['Acme\\PrivateHost\\Providers\\PrivateHostServiceProvider'],
            'versions' => [
                [
                    'version' => '1.0.0',
                    'asset_url' => 'https://127.0.0.1/releases/private.zip',
                    'sha256' => hash('sha256', $goodZip),
                ],
            ],
        ],
    ]);

    config([
        'ai.security.allowed_private_hosts' => ['127.0.0.1'],
        'modules-marketplace.runtime_install.allowed_download_hosts' => ['127.0.0.1', '1.1.1.1'],
        'modules-marketplace.registry_url' => 'https://1.1.1.1/registry-private.json',
        'modules-marketplace.public_key' => $signedPrivate['publicKey'],
    ]);

    Http::fake([
        'https://1.1.1.1/registry-private.json' => Http::response($signedPrivate['payload'], 200),
    ]);

    expect(fn () => app(ExtensionInstallerService::class)->install('PrivateHost'))
        ->toThrow(RuntimeException::class, 'public network addresses');
});

it('rejects ZipSlip traversal, symlinks, and zip bombs in SafeZipExtractor', function (): void {
    $extractor = new SafeZipExtractor;
    $dest = $this->runtimeExtensionsPath.DIRECTORY_SEPARATOR.'extract-test';

    // 1. ZipSlip path traversal
    $traversalZip = $this->runtimeExtensionsPath.DIRECTORY_SEPARATOR.'traversal.zip';
    file_put_contents($traversalZip, buildExtensionZipBytes(['../escape.php' => '<?php echo 1;']));
    expect(fn () => $extractor->extract($traversalZip, $dest))
        ->toThrow(RuntimeException::class, 'unsafe path traversal');

    // 2. Symlink entry
    $symlinkZip = $this->runtimeExtensionsPath.DIRECTORY_SEPARATOR.'symlink.zip';
    file_put_contents($symlinkZip, buildExtensionZipBytes(['module.json' => '{}'], symlinkEntry: 'evil-link'));
    expect(fn () => $extractor->extract($symlinkZip, $dest))
        ->toThrow(RuntimeException::class, 'symbolic link');

    // 3. Zip bomb (exceeds maxExtractedBytes)
    $bombZip = $this->runtimeExtensionsPath.DIRECTORY_SEPARATOR.'bomb.zip';
    file_put_contents($bombZip, buildExtensionZipBytes(['big.bin' => str_repeat('A', 20000)]));
    expect(fn () => $extractor->extract($bombZip, $dest, maxEntries: 100, maxExtractedBytes: 4096))
        ->toThrow(RuntimeException::class, 'maximum allowed extracted size');
});

it('forbids non-super administrators and returns 404 when runtime installation is disabled', function (): void {
    Role::firstOrCreate(['name' => UserRole::Admin->value, 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => UserRole::Registrar->value, 'guard_name' => 'web']);
    $superAdmin = User::factory()->create(['role' => UserRole::Admin]);
    $superAdmin->assignRole(UserRole::Admin->value);
    $registrar = User::factory()->create(['role' => UserRole::Registrar]);
    $registrar->assignRole(UserRole::Registrar->value);

    actingAs($registrar)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/SampleRuntime/install'))
        ->assertForbidden();

    actingAs($registrar)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/SampleRuntime/update'))
        ->assertForbidden();

    actingAs($registrar)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/SampleRuntime/rollback'))
        ->assertForbidden();

    actingAs($registrar)
        ->delete(portalUrlForAdministrators('/administrators/module-marketplace/SampleRuntime/uninstall'))
        ->assertForbidden();

    config(['modules-marketplace.runtime_install.enabled' => false]);

    actingAs($superAdmin)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/SampleRuntime/install'))
        ->assertNotFound();

    actingAs($superAdmin)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/SampleRuntime/rollback'))
        ->assertNotFound();

    actingAs($superAdmin)
        ->delete(portalUrlForAdministrators('/administrators/module-marketplace/SampleRuntime/uninstall'))
        ->assertNotFound();
});
