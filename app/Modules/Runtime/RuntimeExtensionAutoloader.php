<?php

declare(strict_types=1);

namespace App\Modules\Runtime;

use JsonException;

/**
 * Prepended PSR-4 SPL autoloader for active runtime-installed extensions.
 *
 * Registered with prepend=true before Laravel's RegisterProviders phase so
 * runtime-installed extension releases transparently supersede older bundled
 * copies in vendor/ without modifying vendor/ or regenerating Composer's classmap.
 */
final class RuntimeExtensionAutoloader
{
    /**
     * @var list<array{prefix: string, directory: string}>
     */
    private array $prefixes = [];

    private bool $registered = false;

    /**
     * @param  list<string>  $extensionDirectories
     */
    public function syncDirectories(array $extensionDirectories): void
    {
        $prefixes = [];

        foreach ($extensionDirectories as $directory) {
            foreach ($this->extractPsr4Mappings($directory) as $mapping) {
                $prefixes[] = $mapping;
            }
        }

        // Longest namespace prefix first so more specific namespaces always match before parent namespaces.
        usort(
            $prefixes,
            static fn (array $a, array $b): int => mb_strlen($b['prefix']) <=> mb_strlen($a['prefix']),
        );

        $this->prefixes = $prefixes;

        if ($this->prefixes !== [] && ! $this->registered) {
            spl_autoload_register([$this, 'loadClass'], true, true);
            $this->registered = true;
        }
    }

    public function loadClass(string $class): bool
    {
        $normalizedClass = mb_ltrim($class, '\\');

        foreach ($this->prefixes as $mapping) {
            if (! str_starts_with($normalizedClass, $mapping['prefix'])) {
                continue;
            }

            $relativeClass = mb_substr($normalizedClass, mb_strlen($mapping['prefix']));
            $file = $mapping['directory'].DIRECTORY_SEPARATOR.str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass).'.php';

            if (is_file($file)) {
                require_once $file;

                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{prefix: string, directory: string}>
     */
    public function mappings(): array
    {
        return $this->prefixes;
    }

    public function unregister(): void
    {
        if ($this->registered) {
            spl_autoload_unregister([$this, 'loadClass']);
            $this->registered = false;
        }

        $this->prefixes = [];
    }

    /**
     * @return list<array{prefix: string, directory: string}>
     */
    private function extractPsr4Mappings(string $extensionDirectory): array
    {
        $composerPath = mb_rtrim($extensionDirectory, '\\/').DIRECTORY_SEPARATOR.'composer.json';
        if (! is_file($composerPath)) {
            return [];
        }

        $raw = @file_get_contents($composerPath);
        if ($raw === false) {
            return [];
        }

        try {
            $composer = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        $psr4 = is_array($composer) && is_array($composer['autoload'] ?? null)
            ? ($composer['autoload']['psr-4'] ?? [])
            : [];

        if (! is_array($psr4)) {
            return [];
        }

        $realExtensionRoot = realpath($extensionDirectory);
        if ($realExtensionRoot === false) {
            return [];
        }

        $normalizedRoot = DIRECTORY_SEPARATOR === '\\'
            ? mb_strtolower(mb_rtrim($realExtensionRoot, '\\/'))
            : mb_rtrim($realExtensionRoot, '\\/');
        $normalizedRootPrefix = $normalizedRoot.DIRECTORY_SEPARATOR;

        $mappings = [];

        foreach ($psr4 as $namespace => $relativePaths) {
            if (! is_string($namespace) || mb_trim($namespace) === '') {
                continue;
            }

            $prefix = mb_rtrim(mb_ltrim($namespace, '\\'), '\\').'\\';

            foreach ((array) $relativePaths as $relativePath) {
                if (! is_string($relativePath)) {
                    continue;
                }

                $target = realpath($extensionDirectory.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath));
                if ($target === false || ! is_dir($target)) {
                    continue;
                }

                $normalizedTarget = DIRECTORY_SEPARATOR === '\\' ? mb_strtolower($target) : $target;
                if ($normalizedTarget !== $normalizedRoot && ! str_starts_with($normalizedTarget, $normalizedRootPrefix)) {
                    continue;
                }

                $mappings[] = [
                    'prefix' => $prefix,
                    'directory' => $target,
                ];
            }
        }

        return $mappings;
    }
}
