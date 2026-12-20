<?php

declare(strict_types=1);

namespace App\Modules\Runtime;

use App\Mcp\ModuleMcpRegistry;
use App\Modules\CompatibilityChecker;
use App\Modules\Contracts\ModuleManifest;
use App\Modules\Contracts\ModuleRelease;
use App\Modules\Contracts\RegistryEntry;
use App\Modules\InstalledModuleCatalog;
use App\Modules\ModuleAccessService;
use App\Modules\ModuleManifestRepository;
use App\Modules\ModulePermissionService;
use App\Modules\ModuleStateRepository;
use App\Modules\RegistryClient;
use App\Modules\VersionConstraint;
use App\Services\Ai\AiEndpointGuard;
use App\Services\ModuleAdminNavigationService;
use Composer\InstalledVersions;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use Nwidart\Modules\Contracts\RepositoryInterface;
use OutOfBoundsException;
use RuntimeException;
use Throwable;

/**
 * Downloads, cryptographically verifies, validates, installs, updates, rolls back,
 * and uninstalls signed KoAkademy extensions at runtime inside storage/app/extensions.
 */
final class ExtensionInstallerService
{
    private const int MAX_REDIRECT_HOPS = 3;

    public function __construct(
        private readonly RegistryClient $registry,
        private readonly RuntimeExtensionStore $store,
        private readonly SafeZipExtractor $extractor,
        private readonly InstalledModuleCatalog $catalog,
        private readonly ModuleManifestRepository $manifests,
        private readonly ModuleStateRepository $states,
        private readonly CompatibilityChecker $compatibility,
        private readonly ModulePermissionService $permissions,
        private readonly ModuleAdminNavigationService $navigation,
        private readonly AiEndpointGuard $endpointGuard,
        private readonly VersionConstraint $constraints = new VersionConstraint,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('modules-marketplace.enabled', false)
            && (bool) config('modules-marketplace.runtime_install.enabled', true);
    }

    /**
     * Install or update a module from the Ed25519-signed registry catalog.
     */
    public function install(
        string $identifier,
        ?string $targetVersion = null,
        bool $enableAfterInstall = true,
        bool $forceRefreshCatalog = false,
    ): ExtensionInstallResult {
        $this->assertEnabled();

        if ($forceRefreshCatalog) {
            $this->registry->all(forceRefresh: true);
        }

        $entry = $this->registry->find($identifier);

        if (! $entry instanceof RegistryEntry) {
            throw new RuntimeException("Module [{$identifier}] was not found in the signed module registry.");
        }

        $release = $this->selectRelease($entry, $targetVersion);
        $existingInstalled = $this->manifests->installedModule($entry->manifest->name);
        $existingRuntime = $this->store->find($entry->manifest->name);
        $isUpdate = $existingInstalled !== null;
        $previousVersion = $existingInstalled?->manifest->version;
        $bundledVersion = $existingRuntime?->bundledVersion
            ?? ($existingInstalled !== null && ! $existingInstalled->isRuntime() ? $existingInstalled->manifest->version : null);

        $tempArchive = $this->createTempArchivePath();
        $stagingDir = $this->store->createStagingDirectory();

        try {
            $this->downloadVerifiedArchive($release->assetUrl, $release->sha256, $tempArchive);
            $this->extractor->extract($tempArchive, $stagingDir);
            $extractedManifest = $this->validateExtractedPackage($stagingDir, $entry, $release);

            $slug = $this->store->normalizeSlug($extractedManifest->alias);

            $record = $this->store->activateFromStaging(
                stagingDirectory: $stagingDir,
                name: $extractedManifest->name,
                alias: $extractedManifest->alias,
                slug: $slug,
                composerPackage: $extractedManifest->composerPackage,
                version: $release->version,
                sha256: $release->sha256,
                assetUrl: $release->assetUrl,
                bundledVersion: $bundledVersion,
            );
            $stagingDir = null;

            $activePath = $this->store->activePathForSlug($record->slug);

            try {
                $this->refreshRuntimeLoaders($activePath);

                $ranMigrations = $this->runExtensionMigrations($activePath);
                $this->permissions->sync();
            } catch (Throwable $activationError) {
                try {
                    if ($this->store->canRollback($record)) {
                        $this->store->rollback($record->name);
                    } else {
                        $this->store->remove($record->name);
                    }
                    $this->refreshRuntimeLoaders();
                    $this->flushRuntimeCaches();
                } catch (Throwable $rollbackError) {
                    Log::error('Failed to revert runtime extension after activation error.', [
                        'module' => $record->name,
                        'message' => $rollbackError->getMessage(),
                    ]);
                }

                throw $activationError;
            }

            $restartRequired = ! $this->tryReloadOctane();

            $shouldEnable = $enableAfterInstall || ($isUpdate && $this->states->isEnabled($extractedManifest->name));
            $this->states->recordRuntimeInstallation(
                moduleName: $extractedManifest->name,
                composerPackage: $extractedManifest->composerPackage,
                version: $release->version,
                previousVersion: $previousVersion,
                installationSource: 'runtime',
                enabled: $shouldEnable,
                restartRequired: $restartRequired,
            );

            $this->flushRuntimeCaches();

            $action = $isUpdate ? 'updated' : 'installed';
            $message = $isUpdate
                ? "Updated [{$extractedManifest->name}] from {$previousVersion} to {$release->version}."
                : "Installed [{$extractedManifest->name}] {$release->version} and enabled it.";

            if ($restartRequired) {
                $message .= ' Reload or restart background workers if changes are not yet visible across all replicas.';
            }

            return new ExtensionInstallResult(
                moduleName: $extractedManifest->name,
                action: $action,
                version: $release->version,
                previousVersion: $previousVersion,
                ranMigrations: $ranMigrations,
                reloadedOctane: ! $restartRequired,
                restartRequired: $restartRequired,
                message: $message,
            );
        } finally {
            @unlink($tempArchive);
            if ($stagingDir !== null && is_dir($stagingDir)) {
                File::deleteDirectory($stagingDir);
            }
        }
    }

    /**
     * Roll back a runtime-installed extension to its previous runtime version
     * or restore the bundled image version when overlaying a bundled package.
     */
    public function rollback(string $identifier): ExtensionInstallResult
    {
        $this->assertEnabled();

        $existing = $this->store->find($identifier);
        if (! $existing instanceof RuntimeExtensionRecord) {
            throw new RuntimeException("Module [{$identifier}] does not have a runtime installation to roll back.");
        }

        $previousActive = $existing->activeVersion;
        $rolled = $this->store->rollback($existing->name);
        $targetVersion = $rolled['target_version'];
        $source = $rolled['mode'] === 'bundled' ? 'composer' : 'runtime';

        $this->refreshRuntimeLoaders();
        $this->permissions->sync();

        $restartRequired = ! $this->tryReloadOctane();

        $this->states->recordRuntimeInstallation(
            moduleName: $existing->name,
            composerPackage: $existing->composerPackage,
            version: $targetVersion,
            previousVersion: $previousActive,
            installationSource: $source,
            enabled: $this->states->isEnabled($existing->name),
            restartRequired: $restartRequired,
        );

        $this->flushRuntimeCaches();

        $message = $rolled['mode'] === 'bundled'
            ? "Rolled back [{$existing->name}] to the bundled image version ({$targetVersion})."
            : "Rolled back [{$existing->name}] from {$previousActive} to {$targetVersion}.";

        return new ExtensionInstallResult(
            moduleName: $existing->name,
            action: 'rolled_back',
            version: $targetVersion,
            previousVersion: $previousActive,
            reloadedOctane: ! $restartRequired,
            restartRequired: $restartRequired,
            message: $message,
        );
    }

    /**
     * Uninstall a runtime-installed extension cleanly while preserving its database tables.
     *
     * If a bundled image copy also exists, removing the runtime overlay restores the bundled copy
     * rather than deleting the image's immutable vendor files.
     */
    public function uninstall(string $identifier): ExtensionInstallResult
    {
        $this->assertEnabled();

        $existing = $this->store->find($identifier);
        if (! $existing instanceof RuntimeExtensionRecord) {
            throw new RuntimeException("Module [{$identifier}] is not installed as a runtime extension.");
        }

        // Prevent uninstalling a module that other enabled modules depend on.
        $dependent = collect($this->manifests->enabled())
            ->first(function (ModuleManifest $candidate) use ($existing): bool {
                if (strcasecmp($candidate->name, $existing->name) === 0) {
                    return false;
                }

                return collect(array_keys($candidate->requires['modules'] ?? []))
                    ->contains(static fn (string $required): bool => strcasecmp($required, $existing->name) === 0);
            });

        if ($dependent instanceof ModuleManifest) {
            throw new RuntimeException("Disable dependent module [{$dependent->name}] before uninstalling [{$existing->name}].");
        }

        $removed = $this->store->remove($existing->name);
        $this->refreshRuntimeLoaders();

        $bundledRemaining = $this->manifests->installedModule($removed->name);
        $restartRequired = ! $this->tryReloadOctane();

        $this->states->recordRuntimeInstallation(
            moduleName: $removed->name,
            composerPackage: $removed->composerPackage,
            version: $bundledRemaining?->manifest->version,
            previousVersion: $removed->activeVersion,
            installationSource: $bundledRemaining !== null ? ($bundledRemaining->isComposer() ? 'composer' : 'source') : null,
            enabled: false,
            restartRequired: $restartRequired,
        );

        $this->flushRuntimeCaches();

        $message = $bundledRemaining !== null
            ? "Removed runtime overlay for [{$removed->name}] and disabled it (bundled {$bundledRemaining->manifest->version} remains in the image). Database tables were preserved."
            : "Uninstalled [{$removed->name}] ({$removed->activeVersion}). Database records were preserved so your school data is never lost.";

        return new ExtensionInstallResult(
            moduleName: $removed->name,
            action: 'uninstalled',
            version: $removed->activeVersion,
            previousVersion: $removed->activeVersion,
            reloadedOctane: ! $restartRequired,
            restartRequired: $restartRequired,
            message: $message,
        );
    }

    private function assertEnabled(): void
    {
        if (! $this->isEnabled()) {
            throw new RuntimeException('Runtime extension installation is disabled by configuration.');
        }
    }

    private function selectRelease(RegistryEntry $entry, ?string $targetVersion): ModuleRelease
    {
        if ($targetVersion === null || mb_trim($targetVersion) === '') {
            return $entry->latestRelease();
        }

        $wanted = mb_ltrim(mb_trim($targetVersion), 'vV');

        foreach ($entry->releases as $release) {
            if ($release->version === $wanted) {
                return $release;
            }
        }

        throw new RuntimeException("Version [{$wanted}] of module [{$entry->manifest->name}] was not found in the signed registry.");
    }

    private function downloadVerifiedArchive(string $url, string $expectedSha256, string $destinationPath): void
    {
        $maxBytes = max(1024, (int) config('modules-marketplace.runtime_install.max_archive_bytes', 25 * 1024 * 1024));
        $currentUrl = mb_trim($url);

        for ($hop = 0; $hop <= self::MAX_REDIRECT_HOPS; $hop++) {
            $pinned = $this->validateDownloadUrl($currentUrl);

            $curlOptions = [
                CURLOPT_MAXFILESIZE_LARGE => $maxBytes,
            ];

            if ($pinned !== []) {
                $curlOptions[CURLOPT_RESOLVE] = $pinned;
            }

            $request = Http::connectTimeout(10)
                ->timeout(60)
                ->withoutRedirecting()
                ->withOptions([
                    'proxy' => '',
                    'allow_redirects' => false,
                    'curl' => $curlOptions,
                ]);

            try {
                $response = $request->get($currentUrl);
            } catch (Throwable) {
                $host = (string) (parse_url($currentUrl, PHP_URL_HOST) ?: 'download-host');

                throw new RuntimeException("Unable to download module archive from [{$host}].");
            }

            $status = $response->status();

            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                $location = mb_trim((string) $response->header('Location'));

                if ($location === '' || $hop === self::MAX_REDIRECT_HOPS) {
                    throw new RuntimeException('Module archive download exceeded safe redirect limits.');
                }

                $currentUrl = $this->resolveRedirectUrl($currentUrl, $location);

                continue;
            }

            if (! $response->successful()) {
                throw new RuntimeException("Module archive download returned HTTP {$status}.");
            }

            $contentLength = $response->header('Content-Length');
            if (is_string($contentLength) && ctype_digit($contentLength) && (int) $contentLength > $maxBytes) {
                throw new RuntimeException('The downloaded module archive exceeds the maximum permitted size.');
            }

            $stream = $response->toPsrResponse()->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }

            $dest = @fopen($destinationPath, 'wb');
            if ($dest === false) {
                throw new RuntimeException('Unable to write the downloaded module archive to temporary storage.');
            }

            $hashContext = hash_init('sha256');
            $totalBytes = 0;

            try {
                while (! $stream->eof()) {
                    $chunk = $stream->read(65536);
                    if ($chunk === '') {
                        break;
                    }

                    $chunkBytes = mb_strlen($chunk, '8bit');
                    $totalBytes += $chunkBytes;

                    if ($totalBytes > $maxBytes) {
                        throw new RuntimeException('The downloaded module archive exceeds the maximum permitted size.');
                    }

                    hash_update($hashContext, $chunk);

                    if (fwrite($dest, $chunk) !== $chunkBytes) {
                        throw new RuntimeException('Unable to write the downloaded module archive to temporary storage.');
                    }
                }
            } finally {
                fclose($dest);
            }

            $actualSha256 = hash_final($hashContext);
            if (! hash_equals(mb_strtolower($expectedSha256), mb_strtolower($actualSha256))) {
                throw new RuntimeException('Module archive SHA-256 verification failed. The download was rejected.');
            }

            return;
        }

        throw new RuntimeException('Module archive download failed after following redirects.');
    }

    /**
     * Enforce HTTPS, host allowlist, public-only resolved IPs (independent of
     * AI_ALLOWED_PRIVATE_HOSTS), and return CURLOPT_RESOLVE entries.
     *
     * @return list<string>
     */
    private function validateDownloadUrl(string $url): array
    {
        if (! str_starts_with(mb_strtolower($url), 'https://')) {
            throw new RuntimeException('Module archive URLs must use HTTPS.');
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            throw new RuntimeException('Module archive URL is invalid.');
        }

        $host = mb_strtolower(mb_trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            throw new RuntimeException('Module archive URL must specify a host.');
        }

        $this->assertAllowedDownloadHost($host);

        try {
            $addresses = $this->endpointGuard->validatedAddresses($url);
        } catch (Throwable $exception) {
            throw new RuntimeException("Module archive URL failed network safety validation: {$exception->getMessage()}", previous: $exception);
        }

        if ($addresses === []) {
            throw new RuntimeException('Module archive host could not be resolved.');
        }

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new RuntimeException('Module archive URL must resolve only to public network addresses.');
            }
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [];
        }

        $port = (int) ($parts['port'] ?? 443);
        $formatted = array_map(
            static fn (string $address): string => str_contains($address, ':') ? "[{$address}]" : $address,
            $addresses,
        );

        return ["{$host}:{$port}:".implode(',', $formatted)];
    }

    private function assertAllowedDownloadHost(string $host): void
    {
        $allowed = config('modules-marketplace.runtime_install.allowed_download_hosts', []);
        if (! is_array($allowed) || $allowed === []) {
            return;
        }

        $normalizedAllowed = array_values(array_filter(array_map(
            static fn (mixed $entry): string => is_string($entry) ? mb_strtolower(mb_trim($entry)) : '',
            $allowed,
        )));

        $registryUrl = config('modules-marketplace.registry_url');
        if (is_string($registryUrl) && $registryUrl !== '') {
            $registryHost = mb_strtolower(mb_trim((string) (parse_url($registryUrl, PHP_URL_HOST) ?? ''), '[]'));
            if ($registryHost !== '') {
                $normalizedAllowed[] = $registryHost;
            }
        }

        foreach ($normalizedAllowed as $pattern) {
            if ($pattern === $host) {
                return;
            }

            if (str_starts_with($pattern, '*.')) {
                $suffix = mb_substr($pattern, 2);
                if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                    return;
                }
            }
        }

        throw new RuntimeException("Module archive host [{$host}] is not in the allowed download hosts list.");
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        if (preg_match('~^https?://~i', $location) === 1) {
            return $location;
        }

        $base = parse_url($baseUrl);
        if (! is_array($base) || ! isset($base['scheme'], $base['host'])) {
            throw new RuntimeException('Unable to resolve redirect location for module archive.');
        }

        $port = isset($base['port']) ? ':'.$base['port'] : '';

        if (str_starts_with($location, '//')) {
            return $base['scheme'].':'.$location;
        }

        if (str_starts_with($location, '/')) {
            return $base['scheme'].'://'.$base['host'].$port.$location;
        }

        $baseDir = dirname((string) ($base['path'] ?? '/'));

        return $base['scheme'].'://'.$base['host'].$port.mb_rtrim($baseDir, '/').'/'.$location;
    }

    private function validateExtractedPackage(string $stagingDir, RegistryEntry $entry, ModuleRelease $release): ModuleManifest
    {
        $manifestPath = $stagingDir.DIRECTORY_SEPARATOR.'module.json';
        if (! is_file($manifestPath)) {
            throw new RuntimeException('The module archive is missing a top-level module.json manifest.');
        }

        $manifest = $this->catalog->read($manifestPath);

        if (strcasecmp($manifest->name, $entry->manifest->name) !== 0) {
            throw new RuntimeException("Archive module name [{$manifest->name}] does not match signed registry entry [{$entry->manifest->name}].");
        }

        if (strcasecmp($manifest->alias, $entry->manifest->alias) !== 0) {
            throw new RuntimeException("Archive module alias [{$manifest->alias}] does not match signed registry entry [{$entry->manifest->alias}].");
        }

        if ($manifest->version !== $release->version) {
            throw new RuntimeException("Archive manifest version [{$manifest->version}] does not match signed release [{$release->version}].");
        }

        if (
            $entry->manifest->composerPackage !== null
            && $manifest->composerPackage !== null
            && strcasecmp($manifest->composerPackage, $entry->manifest->composerPackage) !== 0
        ) {
            throw new RuntimeException("Archive package [{$manifest->composerPackage}] does not match signed registry package [{$entry->manifest->composerPackage}].");
        }

        $compatibility = $this->compatibility->check($manifest);
        if (! $compatibility->isCompatible()) {
            throw new RuntimeException('Incompatible release: '.implode(' ', $compatibility->errors));
        }

        $this->validateComposerDependencies($stagingDir, $manifest);
        $this->validateDeclaredProviders($stagingDir, $manifest);

        return $manifest;
    }

    private function validateComposerDependencies(string $stagingDir, ModuleManifest $manifest): void
    {
        $composerPath = $stagingDir.DIRECTORY_SEPARATOR.'composer.json';
        if (! is_file($composerPath)) {
            return;
        }

        try {
            $composer = json_decode((string) file_get_contents($composerPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('The module archive contains invalid composer.json.', previous: $exception);
        }

        if (! is_array($composer) || ! is_array($composer['require'] ?? null)) {
            return;
        }

        $bundledVendorExists = is_dir($stagingDir.DIRECTORY_SEPARATOR.'vendor');

        foreach ($composer['require'] as $package => $constraint) {
            if (! is_string($package) || ! is_string($constraint)) {
                continue;
            }

            if ($package === 'php') {
                $phpVersion = (string) (config('modules.compatibility.php_version') ?: PHP_VERSION);
                if (! $this->constraints->matches($phpVersion, $constraint)) {
                    throw new RuntimeException("Module requires PHP [{$constraint}], but runtime is {$phpVersion}.");
                }

                continue;
            }

            if (str_starts_with($package, 'ext-')) {
                $extension = mb_substr($package, 4);
                if (! extension_loaded($extension)) {
                    throw new RuntimeException("Module requires PHP extension [{$extension}], which is not loaded in this runtime.");
                }

                continue;
            }

            if (str_starts_with($package, 'lib-') || $package === 'composer-plugin-api' || $package === 'composer-runtime-api') {
                continue;
            }

            if ($manifest->composerPackage !== null && strcasecmp($package, $manifest->composerPackage) === 0) {
                continue;
            }

            // Allow dependencies on other already-installed KoAkademy modules (checked by CompatibilityChecker).
            if ($this->manifests->installedModule($package) !== null) {
                continue;
            }

            if ($bundledVendorExists && is_dir($stagingDir.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.$package)) {
                continue;
            }

            $installedVersion = null;
            try {
                if (InstalledVersions::isInstalled($package)) {
                    $installedVersion = InstalledVersions::getPrettyVersion($package);
                }
            } catch (OutOfBoundsException) {
                $installedVersion = null;
            }

            if ($installedVersion === null) {
                throw new RuntimeException(
                    "Module requires Composer library [{$package} {$constraint}], which is not included in this container image. Install it via a custom image build instead."
                );
            }

            $normalizedInstalled = mb_ltrim($installedVersion, 'vV');
            if (
                ! str_starts_with($normalizedInstalled, 'dev-')
                && ! str_ends_with($normalizedInstalled, '-dev')
                && ! $this->constraints->matches($normalizedInstalled, $constraint)
            ) {
                throw new RuntimeException(
                    "Module requires Composer library [{$package} {$constraint}], but this container ships {$installedVersion}."
                );
            }
        }
    }

    private function validateDeclaredProviders(string $stagingDir, ModuleManifest $manifest): void
    {
        $composerPath = $stagingDir.DIRECTORY_SEPARATOR.'composer.json';
        if (! is_file($composerPath)) {
            return;
        }

        $composer = json_decode((string) file_get_contents($composerPath), true);
        $psr4 = is_array($composer) && is_array($composer['autoload'] ?? null)
            ? ($composer['autoload']['psr-4'] ?? [])
            : [];

        if (! is_array($psr4) || $psr4 === []) {
            throw new RuntimeException('Runtime-installable modules must declare PSR-4 autoload mappings in composer.json.');
        }

        foreach ($manifest->providers as $providerClass) {
            if (! $this->providerFileExistsInStaging($stagingDir, $psr4, $providerClass)) {
                throw new RuntimeException("Declared service provider [{$providerClass}] was not found in the module archive.");
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $psr4
     */
    private function providerFileExistsInStaging(string $stagingDir, array $psr4, string $class): bool
    {
        $normalized = mb_ltrim($class, '\\');

        foreach ($psr4 as $namespace => $paths) {
            if (! is_string($namespace)) {
                continue;
            }

            $prefix = mb_rtrim(mb_ltrim($namespace, '\\'), '\\').'\\';
            if (! str_starts_with($normalized, $prefix)) {
                continue;
            }

            $relative = str_replace('\\', DIRECTORY_SEPARATOR, mb_substr($normalized, mb_strlen($prefix))).'.php';

            foreach ((array) $paths as $baseDir) {
                if (! is_string($baseDir)) {
                    continue;
                }

                $candidate = $stagingDir.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $baseDir).DIRECTORY_SEPARATOR.$relative;
                if (is_file($candidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function refreshRuntimeLoaders(?string $newlyActivatedPath = null): void
    {
        $autoloader = app()->bound(RuntimeExtensionAutoloader::class)
            ? app(RuntimeExtensionAutoloader::class)
            : new RuntimeExtensionAutoloader;

        app()->instance(RuntimeExtensionAutoloader::class, $autoloader);
        $autoloader->syncDirectories($this->store->activeDirectories());

        if ($this->store->activeDirectories() !== []) {
            RuntimeExtensionBootstrapper::registerNwidartScanPath(app(), $this->store->activeRoot());
        }

        $this->catalog->forget();

        if (app()->bound(RepositoryInterface::class)) {
            $repository = app(RepositoryInterface::class);
            if (method_exists($repository, 'resetModules')) {
                $repository->resetModules();
            }
        }

        if ($newlyActivatedPath !== null) {
            $manifest = $this->catalog->read($newlyActivatedPath.DIRECTORY_SEPARATOR.'module.json');
            foreach ($manifest->providers as $provider) {
                if (class_exists($provider) && ! isset(app()->getLoadedProviders()[$provider])) {
                    app()->register($provider);
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function runExtensionMigrations(string $activePath): array
    {
        $migrationRelative = (string) config('modules.paths.generator.migration.path', 'database/migrations');
        $migrationDir = $activePath.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $migrationRelative);

        if (! is_dir($migrationDir)) {
            return [];
        }

        /** @var Migrator $migrator */
        $migrator = app('migrator');

        if (! $migrator->repositoryExists()) {
            return [];
        }

        $migrator->path($migrationDir);

        /** @var list<string> $ran */
        $ran = $migrator->run([$migrationDir]);

        return array_values(array_map(static fn (string $file): string => basename($file), $ran));
    }

    private function flushRuntimeCaches(): void
    {
        $this->catalog->forget();
        $this->navigation->forgetCache();

        foreach ([ModuleManifestRepository::class, ModuleStateRepository::class, ModuleAccessService::class, ModuleMcpRegistry::class] as $binding) {
            if (app()->bound($binding)) {
                app()->forgetInstance($binding);
            }
        }

        if (app()->bound(RepositoryInterface::class)) {
            $repository = app(RepositoryInterface::class);
            if (method_exists($repository, 'resetModules')) {
                $repository->resetModules();
            }
        }
    }

    /**
     * Trigger a graceful Octane / FrankenPHP worker reload when running under Octane.
     * Returns true when workers were reloaded or when running under stateless PHP-FPM / CLI,
     * and false when a long-running worker reload could not be confirmed.
     */
    private function tryReloadOctane(): bool
    {
        $runningUnderOctane = isset($_SERVER['LARAVEL_OCTANE'])
            || (getenv('LARAVEL_OCTANE') !== false && getenv('LARAVEL_OCTANE') !== '');

        if (! $runningUnderOctane) {
            return true;
        }

        if (! (bool) config('modules-marketplace.runtime_install.auto_reload_octane', true)) {
            return false;
        }

        try {
            $exitCode = Artisan::call('octane:reload');

            return $exitCode === 0;
        } catch (Throwable $exception) {
            Log::warning('Unable to gracefully reload Octane workers after runtime extension change.', [
                'message' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    private function createTempArchivePath(): string
    {
        File::ensureDirectoryExists($this->store->stagingRoot());

        return $this->store->stagingRoot().DIRECTORY_SEPARATOR.'archive-'.bin2hex(random_bytes(10)).'.zip';
    }
}
