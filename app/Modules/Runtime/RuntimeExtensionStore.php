<?php

declare(strict_types=1);

namespace App\Modules\Runtime;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Manages persistent runtime-installed extensions under storage/app/extensions.
 *
 * Active extensions live under active/<slug>/ (scanned by ModuleManifestRepository
 * and nwidart/laravel-modules), while rollback snapshots live under
 * backups/<slug>/<version>/ and are never scanned until explicitly restored.
 */
final class RuntimeExtensionStore
{
    private const int MAX_BACKUP_VERSIONS = 2;

    public function __construct(
        private readonly ?string $basePath = null,
    ) {}

    public function basePath(): string
    {
        if ($this->basePath !== null) {
            return mb_rtrim($this->basePath, '\\/');
        }

        $configured = config('modules-marketplace.runtime_install.path');

        return mb_rtrim(
            is_string($configured) && mb_trim($configured) !== ''
                ? mb_trim($configured)
                : storage_path('app/extensions'),
            '\\/',
        );
    }

    public function activeRoot(): string
    {
        return $this->basePath().DIRECTORY_SEPARATOR.'active';
    }

    public function backupsRoot(): string
    {
        return $this->basePath().DIRECTORY_SEPARATOR.'backups';
    }

    public function stagingRoot(): string
    {
        return $this->basePath().DIRECTORY_SEPARATOR.'.staging';
    }

    public function manifestFilePath(): string
    {
        return $this->basePath().DIRECTORY_SEPARATOR.'installed.json';
    }

    public function activePathForSlug(string $slug): string
    {
        $this->assertSafeSlug($slug);

        return $this->activeRoot().DIRECTORY_SEPARATOR.$slug;
    }

    public function backupPathFor(string $slug, string $version): string
    {
        $this->assertSafeSlug($slug);
        $this->assertSafeVersion($version);

        return $this->backupsRoot().DIRECTORY_SEPARATOR.$slug.DIRECTORY_SEPARATOR.$version;
    }

    /**
     * @return array<string, RuntimeExtensionRecord>
     */
    public function all(): array
    {
        $path = $this->manifestFilePath();

        if (! is_file($path)) {
            return [];
        }

        $contents = @file_get_contents($path);
        if ($contents === false || mb_trim($contents) === '') {
            return [];
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (! is_array($decoded) || ! is_array($decoded['extensions'] ?? null)) {
            return [];
        }

        $records = [];

        foreach ($decoded['extensions'] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            try {
                $record = RuntimeExtensionRecord::fromArray($entry);
            } catch (InvalidArgumentException) {
                continue;
            }

            if (is_file($this->activePathForSlug($record->slug).DIRECTORY_SEPARATOR.'module.json')) {
                $records[$record->name] = $record;
            }
        }

        return $records;
    }

    public function find(string $identifier): ?RuntimeExtensionRecord
    {
        foreach ($this->all() as $record) {
            if (
                strcasecmp($record->name, $identifier) === 0
                || strcasecmp($record->alias, $identifier) === 0
                || strcasecmp($record->slug, $identifier) === 0
                || ($record->composerPackage !== null && strcasecmp($record->composerPackage, $identifier) === 0)
            ) {
                return $record;
            }
        }

        return null;
    }

    /**
     * Return absolute paths to all currently active runtime extension directories.
     *
     * @return list<string>
     */
    public function activeDirectories(): array
    {
        $directories = [];

        foreach ($this->all() as $record) {
            $dir = $this->activePathForSlug($record->slug);
            if (is_file($dir.DIRECTORY_SEPARATOR.'module.json')) {
                $directories[] = realpath($dir) ?: $dir;
            }
        }

        return $directories;
    }

    public function hasBackup(RuntimeExtensionRecord $record, string $version): bool
    {
        if (! $this->isSafeVersion($version)) {
            return false;
        }

        return is_file($this->backupPathFor($record->slug, $version).DIRECTORY_SEPARATOR.'module.json');
    }

    public function canRollback(RuntimeExtensionRecord $record): bool
    {
        if ($record->previousVersion !== null && $this->hasBackup($record, $record->previousVersion)) {
            return true;
        }

        return $record->bundledVersion !== null;
    }

    /**
     * Atomically promote a validated staging directory into active/<slug>/,
     * preserving the currently active version (if any) under backups/<slug>/<version>/.
     */
    public function activateFromStaging(
        string $stagingDirectory,
        string $name,
        string $alias,
        string $slug,
        ?string $composerPackage,
        string $version,
        string $sha256,
        string $assetUrl,
        ?string $bundledVersion = null,
    ): RuntimeExtensionRecord {
        $this->assertSafeSlug($slug);
        $this->assertSafeVersion($version);

        return $this->withLock(function () use (
            $stagingDirectory,
            $name,
            $alias,
            $slug,
            $composerPackage,
            $version,
            $sha256,
            $assetUrl,
            $bundledVersion,
        ): RuntimeExtensionRecord {
            File::ensureDirectoryExists($this->activeRoot());
            File::ensureDirectoryExists($this->backupsRoot());

            $records = $this->all();
            $existing = $this->matchRecord($records, $name, $alias, $slug);
            $activeDir = $this->activePathForSlug($slug);
            $previousVersion = null;
            $movedActiveToBackup = null;

            if (is_dir($activeDir)) {
                $existingVersion = $existing?->activeVersion;
                if ($existingVersion !== null && $existingVersion !== $version && $this->isSafeVersion($existingVersion)) {
                    $backupDir = $this->backupPathFor($slug, $existingVersion);
                    File::ensureDirectoryExists(dirname($backupDir));
                    if (is_dir($backupDir)) {
                        File::deleteDirectory($backupDir);
                    }
                    $this->moveDirectory($activeDir, $backupDir);
                    $movedActiveToBackup = $backupDir;
                    $previousVersion = $existingVersion;
                } else {
                    File::deleteDirectory($activeDir);
                    $previousVersion = $existing?->previousVersion;
                }
            } else {
                $previousVersion = $existing?->previousVersion;
            }

            try {
                $this->moveDirectory($stagingDirectory, $activeDir);
            } catch (RuntimeException $exception) {
                if ($movedActiveToBackup !== null && is_dir($movedActiveToBackup) && ! is_dir($activeDir)) {
                    $this->moveDirectory($movedActiveToBackup, $activeDir);
                }

                throw $exception;
            }

            $now = now()->toIso8601String();
            $versions = $existing?->versions ?? [];
            $versions[$version] = [
                'version' => $version,
                'sha256' => mb_strtolower($sha256),
                'asset_url' => $assetUrl,
                'installed_at' => $now,
            ];

            $record = new RuntimeExtensionRecord(
                name: $name,
                alias: $alias,
                slug: $slug,
                composerPackage: $composerPackage,
                activeVersion: $version,
                previousVersion: $previousVersion,
                bundledVersion: $existing?->bundledVersion ?? $bundledVersion,
                versions: $versions,
                updatedAt: $now,
            );

            // Remove any prior entry under a differently-cased name before writing.
            if ($existing !== null && $existing->name !== $name) {
                unset($records[$existing->name]);
            }

            $records[$name] = $record;
            $this->writeManifest($records);
            $this->pruneBackups($slug, $previousVersion);

            return $record;
        });
    }

    /**
     * Roll back an active runtime extension to its previous runtime backup,
     * or remove the runtime overlay to restore a bundled image version.
     *
     * @return array{mode: 'runtime'|'bundled', target_version: string, record: ?RuntimeExtensionRecord}
     */
    public function rollback(string $identifier): array
    {
        return $this->withLock(function () use ($identifier): array {
            $records = $this->all();
            $record = $this->matchRecord($records, $identifier, $identifier, $identifier);

            if ($record === null) {
                throw new RuntimeException("No runtime-installed version found for module [{$identifier}].");
            }

            $activeDir = $this->activePathForSlug($record->slug);

            if ($record->previousVersion !== null && $this->hasBackup($record, $record->previousVersion)) {
                $targetVersion = $record->previousVersion;
                $backupDir = $this->backupPathFor($record->slug, $targetVersion);
                $currentBackupDir = $this->backupPathFor($record->slug, $record->activeVersion);

                File::ensureDirectoryExists(dirname($currentBackupDir));
                if (is_dir($currentBackupDir)) {
                    File::deleteDirectory($currentBackupDir);
                }

                if (is_dir($activeDir)) {
                    $this->moveDirectory($activeDir, $currentBackupDir);
                }

                try {
                    $this->moveDirectory($backupDir, $activeDir);
                } catch (RuntimeException $exception) {
                    if (is_dir($currentBackupDir) && ! is_dir($activeDir)) {
                        $this->moveDirectory($currentBackupDir, $activeDir);
                    }

                    throw $exception;
                }

                $updated = new RuntimeExtensionRecord(
                    name: $record->name,
                    alias: $record->alias,
                    slug: $record->slug,
                    composerPackage: $record->composerPackage,
                    activeVersion: $targetVersion,
                    previousVersion: $record->activeVersion,
                    bundledVersion: $record->bundledVersion,
                    versions: $record->versions,
                    updatedAt: now()->toIso8601String(),
                );

                $records[$record->name] = $updated;
                $this->writeManifest($records);

                return [
                    'mode' => 'runtime',
                    'target_version' => $targetVersion,
                    'record' => $updated,
                ];
            }

            if ($record->bundledVersion !== null) {
                $bundledVersion = $record->bundledVersion;
                if (is_dir($activeDir)) {
                    File::deleteDirectory($activeDir);
                }

                $slugBackupsDir = $this->backupsRoot().DIRECTORY_SEPARATOR.$record->slug;
                if (is_dir($slugBackupsDir)) {
                    File::deleteDirectory($slugBackupsDir);
                }

                unset($records[$record->name]);
                $this->writeManifest($records);

                return [
                    'mode' => 'bundled',
                    'target_version' => $bundledVersion,
                    'record' => null,
                ];
            }

            throw new RuntimeException("Module [{$record->name}] has no previous version available for rollback.");
        });
    }

    /**
     * Remove a runtime extension's active files, backups, and manifest entry.
     */
    public function remove(string $identifier): RuntimeExtensionRecord
    {
        return $this->withLock(function () use ($identifier): RuntimeExtensionRecord {
            $records = $this->all();
            $record = $this->matchRecord($records, $identifier, $identifier, $identifier);

            if ($record === null) {
                throw new RuntimeException("Module [{$identifier}] is not installed as a runtime extension.");
            }

            $activeDir = $this->activePathForSlug($record->slug);
            if (is_dir($activeDir)) {
                File::deleteDirectory($activeDir);
            }

            $slugBackupsDir = $this->backupsRoot().DIRECTORY_SEPARATOR.$record->slug;
            if (is_dir($slugBackupsDir)) {
                File::deleteDirectory($slugBackupsDir);
            }

            unset($records[$record->name]);
            $this->writeManifest($records);

            return $record;
        });
    }

    /**
     * Create a unique staging directory inside storage/app/extensions/.staging.
     */
    public function createStagingDirectory(): string
    {
        File::ensureDirectoryExists($this->stagingRoot());
        $directory = $this->stagingRoot().DIRECTORY_SEPARATOR.'stage-'.bin2hex(random_bytes(10));
        File::ensureDirectoryExists($directory);

        return $directory;
    }

    public function normalizeSlug(string $aliasOrName): string
    {
        $slug = mb_strtolower((string) preg_replace('/[^a-zA-Z0-9-]+/', '-', mb_trim($aliasOrName)));
        $slug = mb_trim((string) preg_replace('/-+/', '-', $slug), '-');

        $this->assertSafeSlug($slug);

        return $slug;
    }

    /**
     * @param  array<string, RuntimeExtensionRecord>  $records
     */
    private function matchRecord(array $records, string $name, string $alias, string $slug): ?RuntimeExtensionRecord
    {
        foreach ($records as $record) {
            if (
                strcasecmp($record->name, $name) === 0
                || strcasecmp($record->alias, $alias) === 0
                || strcasecmp($record->slug, $slug) === 0
                || ($record->composerPackage !== null && strcasecmp($record->composerPackage, $name) === 0)
            ) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @param  array<string, RuntimeExtensionRecord>  $records
     */
    private function writeManifest(array $records): void
    {
        File::ensureDirectoryExists($this->basePath());

        ksort($records);

        $payload = [
            'schema' => 1,
            'updated_at' => now()->toIso8601String(),
            'extensions' => array_map(
                static fn (RuntimeExtensionRecord $record): array => $record->toArray(),
                $records,
            ),
        ];

        try {
            $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
        } catch (JsonException $exception) {
            throw new RuntimeException('Unable to encode runtime extension manifest.', previous: $exception);
        }

        $target = $this->manifestFilePath();
        $temp = $target.'.'.bin2hex(random_bytes(8)).'.tmp';

        if (file_put_contents($temp, $encoded) === false) {
            throw new RuntimeException('Unable to write runtime extension manifest.');
        }

        if (! @rename($temp, $target)) {
            if (is_file($target)) {
                @unlink($target);
            }
            if (! @rename($temp, $target)) {
                @unlink($temp);

                throw new RuntimeException('Unable to atomically update runtime extension manifest.');
            }
        }
    }

    private function pruneBackups(string $slug, ?string $keepVersion): void
    {
        $slugBackupsDir = $this->backupsRoot().DIRECTORY_SEPARATOR.$slug;
        if (! is_dir($slugBackupsDir)) {
            return;
        }

        $dirs = glob($slugBackupsDir.DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [];
        if (count($dirs) <= self::MAX_BACKUP_VERSIONS) {
            return;
        }

        usort($dirs, static fn (string $a, string $b): int => (int) (@filemtime($b) <=> @filemtime($a)));

        $kept = 0;
        foreach ($dirs as $dir) {
            $version = basename($dir);
            if ($keepVersion !== null && $version === $keepVersion) {
                $kept++;

                continue;
            }

            if ($kept < self::MAX_BACKUP_VERSIONS) {
                $kept++;

                continue;
            }

            File::deleteDirectory($dir);
        }
    }

    private function moveDirectory(string $from, string $to): void
    {
        File::ensureDirectoryExists(dirname($to));

        if (@rename($from, $to)) {
            return;
        }

        if (File::copyDirectory($from, $to)) {
            File::deleteDirectory($from);

            return;
        }

        throw new RuntimeException("Unable to move extension directory into [{$to}].");
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withLock(callable $callback): mixed
    {
        File::ensureDirectoryExists($this->basePath());
        $lockPath = $this->manifestFilePath().'.lock';
        $handle = fopen($lockPath, 'c+');

        if ($handle === false) {
            throw new RuntimeException("Unable to open runtime extension lockfile [{$lockPath}].");
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                throw new RuntimeException("Unable to lock runtime extension store [{$lockPath}].");
            }

            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function assertSafeSlug(string $slug): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,127}$/', $slug) !== 1) {
            throw new InvalidArgumentException("Invalid runtime extension slug [{$slug}].");
        }
    }

    private function assertSafeVersion(string $version): void
    {
        if (! $this->isSafeVersion($version)) {
            throw new InvalidArgumentException("Invalid runtime extension version [{$version}].");
        }
    }

    private function isSafeVersion(string $version): bool
    {
        return preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $version) === 1
            && ! str_contains($version, '..');
    }
}
