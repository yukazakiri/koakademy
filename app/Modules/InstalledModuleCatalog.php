<?php

declare(strict_types=1);

namespace App\Modules;

use App\Modules\Contracts\InstalledModule;
use App\Modules\Contracts\ModuleManifest;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Process-warmed index of installed module manifests on disk.
 *
 * Installed package directories inside a container are immutable across HTTP
 * requests unless a runtime extension install explicitly calls forget(), so
 * keeping this catalog as a singleton avoids per-request filesystem globs and
 * JSON decoding under Laravel Octane / FrankenPHP.
 */
final class InstalledModuleCatalog
{
    /**
     * @var array<string, list<InstalledModule>>
     */
    private array $installedByKey = [];

    /**
     * @var array<string, array<string, InstalledModule>>
     */
    private array $byIdentifierByKey = [];

    /**
     * @var array<string, array<string, ?InstalledModule>>
     */
    private array $owningFilesByKey = [];

    /**
     * @param  list<string>  $directories
     * @param  list<string>  $runtimeDirectories
     * @return list<InstalledModule>
     */
    public function installed(array $directories, array $runtimeDirectories = []): array
    {
        $cacheKey = $this->cacheKey($directories, $runtimeDirectories);

        if (isset($this->installedByKey[$cacheKey])) {
            return $this->installedByKey[$cacheKey];
        }

        $manifestsByPath = [];
        $manifestPaths = [];
        $identities = [];
        $byIdentifier = [];
        $vendorPrefix = mb_rtrim(str_replace('\\', '/', realpath(base_path('vendor')) ?: base_path('vendor')), '/').'/';

        foreach ($directories as $path) {
            $path = mb_rtrim($path, DIRECTORY_SEPARATOR);
            $manifestPattern = str_contains($path, '*')
                ? $path.DIRECTORY_SEPARATOR.'module.json'
                : $path.DIRECTORY_SEPARATOR.'*'.DIRECTORY_SEPARATOR.'module.json';

            foreach (glob($manifestPattern) ?: [] as $manifestPath) {
                $manifestPaths[realpath($manifestPath) ?: $manifestPath] = $manifestPath;
            }
        }

        foreach ($manifestPaths as $manifestPath) {
            $manifest = $this->read($manifestPath);
            $path = dirname(realpath($manifestPath) ?: $manifestPath);
            $normalizedPath = str_replace('\\', '/', $path);
            $source = str_starts_with(
                DIRECTORY_SEPARATOR === '\\' ? mb_strtolower($normalizedPath) : $normalizedPath,
                DIRECTORY_SEPARATOR === '\\' ? mb_strtolower($vendorPrefix) : $vendorPrefix,
            ) ? 'composer' : 'source';
            $installedModule = new InstalledModule($manifest, $path, dirname($manifestPath), $source);

            foreach (array_filter([$manifest->name, $manifest->alias, $manifest->composerPackage]) as $identifier) {
                $key = mb_strtolower($identifier);
                if (isset($identities[$key]) && $identities[$key] !== $path) {
                    throw new InvalidArgumentException("Duplicate module identity [{$identifier}] in [{$identities[$key]}] and [{$path}]. Remove the duplicate before deployment.");
                }
                $identities[$key] = $path;
                $byIdentifier[$key] = $installedModule;
            }

            $manifestsByPath[$path] = $installedModule;
        }

        // Overlay runtime-installed extensions with explicit precedence so a
        // runtime update cleanly supersedes an older bundled vendor/ copy while
        // still rejecting duplicate identities among runtime extensions.
        $runtimeIdentities = [];

        foreach ($runtimeDirectories as $runtimeDir) {
            $runtimeDir = mb_rtrim($runtimeDir, '\\/');
            $manifestPath = $runtimeDir.DIRECTORY_SEPARATOR.'module.json';
            if (! is_file($manifestPath)) {
                continue;
            }

            $manifest = $this->read($manifestPath);
            $path = dirname(realpath($manifestPath) ?: $manifestPath);
            $superseded = null;

            foreach (array_filter([$manifest->name, $manifest->alias, $manifest->composerPackage]) as $identifier) {
                $key = mb_strtolower($identifier);
                if (isset($runtimeIdentities[$key]) && $runtimeIdentities[$key] !== $path) {
                    throw new InvalidArgumentException("Duplicate runtime module identity [{$identifier}] in [{$runtimeIdentities[$key]}] and [{$path}].");
                }
                $runtimeIdentities[$key] = $path;
                if ($superseded === null && isset($byIdentifier[$key])) {
                    $superseded = $byIdentifier[$key];
                }
            }

            if ($superseded !== null) {
                unset($manifestsByPath[$superseded->path]);
                foreach (array_filter([$superseded->manifest->name, $superseded->manifest->alias, $superseded->manifest->composerPackage]) as $oldId) {
                    unset($byIdentifier[mb_strtolower($oldId)]);
                }
            }

            $installedModule = new InstalledModule(
                manifest: $manifest,
                path: $path,
                discoveryPath: dirname($manifestPath),
                source: 'runtime',
                bundledVersion: $superseded?->manifest->version,
            );

            foreach (array_filter([$manifest->name, $manifest->alias, $manifest->composerPackage]) as $identifier) {
                $byIdentifier[mb_strtolower($identifier)] = $installedModule;
            }

            $manifestsByPath[$path] = $installedModule;
        }

        $manifests = array_values($manifestsByPath);
        usort($manifests, static fn (InstalledModule $first, InstalledModule $second): int => strcasecmp($first->manifest->name, $second->manifest->name));

        $this->installedByKey[$cacheKey] = $manifests;
        $this->byIdentifierByKey[$cacheKey] = $byIdentifier;
        $this->owningFilesByKey[$cacheKey] = [];

        return $manifests;
    }

    /**
     * @param  list<string>  $directories
     * @param  list<string>  $runtimeDirectories
     */
    public function findByIdentifier(array $directories, string $identifier, array $runtimeDirectories = []): ?InstalledModule
    {
        $cacheKey = $this->cacheKey($directories, $runtimeDirectories);
        $this->installed($directories, $runtimeDirectories);

        return $this->byIdentifierByKey[$cacheKey][mb_strtolower($identifier)] ?? null;
    }

    /**
     * @param  list<string>  $directories
     * @param  list<string>  $runtimeDirectories
     */
    public function owningFile(array $directories, string $file, bool $allowCoreFastPath = true, array $runtimeDirectories = []): ?InstalledModule
    {
        $cacheKey = $this->cacheKey($directories, $runtimeDirectories);

        if (isset($this->owningFilesByKey[$cacheKey]) && array_key_exists($file, $this->owningFilesByKey[$cacheKey])) {
            return $this->owningFilesByKey[$cacheKey][$file];
        }

        $realFile = realpath($file) ?: $file;

        if ($allowCoreFastPath && $this->isCoreApplicationFile($realFile, $directories)) {
            return $this->owningFilesByKey[$cacheKey][$file] = null;
        }

        foreach ($this->installed($directories, $runtimeDirectories) as $module) {
            if ($module->containsFile($realFile)) {
                return $this->owningFilesByKey[$cacheKey][$file] = $module;
            }
        }

        // Laravel may auto-discover a package even when module scanning is off.
        // Recognize its ownership so availability fails closed in that case.
        $directory = dirname($realFile);
        while ($directory !== dirname($directory)) {
            if (is_file($directory.'/module.json')) {
                return $this->owningFilesByKey[$cacheKey][$file] = new InstalledModule($this->read($directory.'/module.json'), $directory);
            }
            $directory = dirname($directory);
        }

        return $this->owningFilesByKey[$cacheKey][$file] = null;
    }

    public function forget(): void
    {
        $this->installedByKey = [];
        $this->byIdentifierByKey = [];
        $this->owningFilesByKey = [];
    }

    public function read(string $path): ModuleManifest
    {
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Unable to read module manifest [{$path}].");
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException("Module manifest [{$path}] contains invalid JSON.", previous: $exception);
        }

        if (! is_array($data)) {
            throw new InvalidArgumentException("Module manifest [{$path}] must contain a JSON object.");
        }

        try {
            return ModuleManifest::fromArray($data);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException("Invalid module manifest [{$path}]: {$exception->getMessage()}", previous: $exception);
        }
    }

    /**
     * @param  list<string>  $directories
     * @param  list<string>  $runtimeDirectories
     */
    private function cacheKey(array $directories, array $runtimeDirectories = []): string
    {
        return implode("\0", $directories)."\1".implode("\0", $runtimeDirectories);
    }

    /**
     * @param  list<string>  $directories
     */
    private function isCoreApplicationFile(string $realFile, array $directories): bool
    {
        $appRoot = realpath(app_path()) ?: app_path();
        $normalizedAppRoot = str_replace('\\', '/', mb_rtrim($appRoot, '\\/')).'/';
        $normalizedFile = str_replace('\\', '/', $realFile);

        if (DIRECTORY_SEPARATOR === '\\') {
            $normalizedAppRoot = mb_strtolower($normalizedAppRoot);
            $normalizedFile = mb_strtolower($normalizedFile);
        }

        if (! str_starts_with($normalizedFile, $normalizedAppRoot)) {
            return false;
        }

        foreach ($directories as $directory) {
            $normalizedDir = str_replace('\\', '/', mb_rtrim($directory, '\\/'));
            if (DIRECTORY_SEPARATOR === '\\') {
                $normalizedDir = mb_strtolower($normalizedDir);
            }

            if (str_starts_with($normalizedDir.'/', $normalizedAppRoot)) {
                return false;
            }
        }

        return true;
    }
}
