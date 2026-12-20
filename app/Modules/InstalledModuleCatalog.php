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
     * @return list<InstalledModule>
     */
    public function installed(array $directories): array
    {
        $cacheKey = $this->cacheKey($directories);

        if (isset($this->installedByKey[$cacheKey])) {
            return $this->installedByKey[$cacheKey];
        }

        $manifests = [];
        $manifestPaths = [];
        $identities = [];
        $byIdentifier = [];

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
            $installedModule = new InstalledModule($manifest, $path, dirname($manifestPath));

            foreach (array_filter([$manifest->name, $manifest->alias, $manifest->composerPackage]) as $identifier) {
                $key = mb_strtolower($identifier);
                if (isset($identities[$key]) && $identities[$key] !== $path) {
                    throw new InvalidArgumentException("Duplicate module identity [{$identifier}] in [{$identities[$key]}] and [{$path}]. Remove the duplicate before deployment.");
                }
                $identities[$key] = $path;
                $byIdentifier[$key] = $installedModule;
            }

            $manifests[] = $installedModule;
        }

        usort($manifests, static fn (InstalledModule $first, InstalledModule $second): int => strcasecmp($first->manifest->name, $second->manifest->name));

        $this->installedByKey[$cacheKey] = $manifests;
        $this->byIdentifierByKey[$cacheKey] = $byIdentifier;
        $this->owningFilesByKey[$cacheKey] = [];

        return $manifests;
    }

    /**
     * @param  list<string>  $directories
     */
    public function findByIdentifier(array $directories, string $identifier): ?InstalledModule
    {
        $cacheKey = $this->cacheKey($directories);
        $this->installed($directories);

        return $this->byIdentifierByKey[$cacheKey][mb_strtolower($identifier)] ?? null;
    }

    /**
     * @param  list<string>  $directories
     */
    public function owningFile(array $directories, string $file, bool $allowCoreFastPath = true): ?InstalledModule
    {
        $cacheKey = $this->cacheKey($directories);

        if (isset($this->owningFilesByKey[$cacheKey]) && array_key_exists($file, $this->owningFilesByKey[$cacheKey])) {
            return $this->owningFilesByKey[$cacheKey][$file];
        }

        $realFile = realpath($file) ?: $file;

        if ($allowCoreFastPath && $this->isCoreApplicationFile($realFile, $directories)) {
            return $this->owningFilesByKey[$cacheKey][$file] = null;
        }

        foreach ($this->installed($directories) as $module) {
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
     */
    private function cacheKey(array $directories): string
    {
        return implode("\0", $directories);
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
