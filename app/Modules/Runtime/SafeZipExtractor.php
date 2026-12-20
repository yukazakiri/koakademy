<?php

declare(strict_types=1);

namespace App\Modules\Runtime;

use Illuminate\Support\Facades\File;
use RuntimeException;
use ZipArchive;

/**
 * Extracts signed module ZIP archives safely into a staging directory.
 *
 * Enforces strict ZipSlip traversal rejection, symlink/special-file rejection,
 * entry count limits, real streamed byte limits (immune to forged ZIP headers),
 * and strips a single top-level GitHub-style wrapper folder when present.
 */
final class SafeZipExtractor
{
    private const int UNIX_FILE_TYPE_MASK = 0xF000;

    private const int UNIX_SYMLINK = 0xA000;

    private const int UNIX_REGULAR_FILE = 0x8000;

    private const int UNIX_DIRECTORY = 0x4000;

    public function extract(
        string $zipPath,
        string $destinationDirectory,
        ?int $maxEntries = null,
        ?int $maxExtractedBytes = null,
    ): void {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('The PHP zip extension is required to install runtime modules.');
        }

        $maxEntries ??= max(1, (int) config('modules-marketplace.runtime_install.max_entries', 4000));
        $maxExtractedBytes ??= max(1024, (int) config('modules-marketplace.runtime_install.max_extracted_bytes', 64 * 1024 * 1024));

        $zip = new ZipArchive;
        $openResult = $zip->open($zipPath, ZipArchive::RDONLY);

        if ($openResult !== true) {
            throw new RuntimeException('The downloaded module archive is not a valid ZIP file.');
        }

        try {
            $numFiles = $zip->numFiles;

            if ($numFiles <= 0) {
                throw new RuntimeException('The downloaded module archive is empty.');
            }

            if ($numFiles > $maxEntries) {
                throw new RuntimeException("The module archive exceeds the maximum allowed entry limit ({$maxEntries}).");
            }

            $entries = [];
            for ($index = 0; $index < $numFiles; $index++) {
                $stat = $zip->statIndex($index);
                $rawName = $zip->getNameIndex($index);

                if (! is_array($stat) || ! is_string($rawName)) {
                    throw new RuntimeException('The module archive contains an unreadable entry.');
                }

                $opsys = 0;
                $externalAttributes = 0;
                $zip->getExternalAttributesIndex($index, $opsys, $externalAttributes);

                $this->assertSafeEntry($rawName, $opsys, $externalAttributes);

                $normalized = $this->normalizeEntryName($rawName);
                if ($normalized === '') {
                    continue;
                }

                $entries[] = [
                    'index' => $index,
                    'name' => $normalized,
                    'isDir' => str_ends_with($rawName, '/'),
                ];
            }

            $stripPrefix = $this->detectSingleRootPrefix($entries);

            File::ensureDirectoryExists($destinationDirectory);
            $realDestination = realpath($destinationDirectory);

            if ($realDestination === false) {
                throw new RuntimeException('Unable to resolve the extension staging directory.');
            }

            $realDestinationPrefix = mb_rtrim($realDestination, '\\/').DIRECTORY_SEPARATOR;
            $totalBytesWritten = 0;

            foreach ($entries as $entry) {
                $relative = $stripPrefix !== null
                    ? mb_substr($entry['name'], mb_strlen($stripPrefix))
                    : $entry['name'];

                $relative = mb_ltrim($relative, '/');
                if ($relative === '') {
                    continue;
                }

                $this->assertSafeRelativePath($relative);

                $targetPath = $realDestinationPrefix.str_replace('/', DIRECTORY_SEPARATOR, $relative);

                if ($entry['isDir']) {
                    File::ensureDirectoryExists($targetPath);
                    $this->assertWithinRoot($targetPath, $realDestinationPrefix);

                    continue;
                }

                $parentDir = dirname($targetPath);
                File::ensureDirectoryExists($parentDir);
                $this->assertWithinRoot($parentDir, $realDestinationPrefix);

                $sourceStream = $zip->getStreamIndex($entry['index']);
                if ($sourceStream === false) {
                    throw new RuntimeException("Unable to read archive entry [{$relative}].");
                }

                $destStream = @fopen($targetPath, 'wb');
                if ($destStream === false) {
                    fclose($sourceStream);

                    throw new RuntimeException("Unable to write extracted file [{$relative}].");
                }

                try {
                    while (! feof($sourceStream)) {
                        $chunk = fread($sourceStream, 65536);
                        if ($chunk === false) {
                            throw new RuntimeException("Failed reading archive entry [{$relative}].");
                        }

                        $chunkLength = mb_strlen($chunk, '8bit');
                        $totalBytesWritten += $chunkLength;

                        if ($totalBytesWritten > $maxExtractedBytes) {
                            throw new RuntimeException('The module archive exceeds the maximum allowed extracted size.');
                        }

                        if ($chunkLength > 0 && fwrite($destStream, $chunk) !== $chunkLength) {
                            throw new RuntimeException("Failed writing extracted file [{$relative}].");
                        }
                    }
                } finally {
                    fclose($sourceStream);
                    fclose($destStream);
                }

                $this->assertWithinRoot($targetPath, $realDestinationPrefix);
            }
        } finally {
            $zip->close();
        }
    }

    private function assertSafeEntry(string $rawName, int $opsys, int $externalAttributes): void
    {
        if (str_contains($rawName, "\0") || str_contains($rawName, '\\')) {
            throw new RuntimeException("Archive entry [{$rawName}] contains illegal path characters.");
        }

        if (str_starts_with($rawName, '/') || preg_match('/^[A-Za-z]:/', $rawName) === 1) {
            throw new RuntimeException("Archive entry [{$rawName}] uses an absolute path.");
        }

        // OPS_UNIX is 3 per the PKWARE APPNOTE specification.
        if ($opsys !== 3) {
            return;
        }

        $unixMode = ($externalAttributes >> 16) & self::UNIX_FILE_TYPE_MASK;

        if ($unixMode === self::UNIX_SYMLINK) {
            throw new RuntimeException("Archive entry [{$rawName}] is a symbolic link, which is not permitted.");
        }

        if (
            $unixMode !== 0
            && $unixMode !== self::UNIX_REGULAR_FILE
            && $unixMode !== self::UNIX_DIRECTORY
        ) {
            throw new RuntimeException("Archive entry [{$rawName}] has an unsupported file type.");
        }
    }

    private function normalizeEntryName(string $rawName): string
    {
        $trimmed = mb_rtrim($rawName, '/');
        $segments = explode('/', $trimmed);

        foreach ($segments as $segment) {
            if ($segment === '..' || $segment === '.') {
                throw new RuntimeException("Archive entry [{$rawName}] contains unsafe path traversal.");
            }
        }

        return $trimmed;
    }

    /**
     * Strip a single top-level wrapper folder (standard in GitHub archive ZIPs)
     * when every archive entry sits under that single prefix and module.json
     * resides directly inside it.
     *
     * @param  list<array{index: int, name: string, isDir: bool}>  $entries
     */
    private function detectSingleRootPrefix(array $entries): ?string
    {
        $topLevel = [];
        $hasRootManifest = false;

        foreach ($entries as $entry) {
            if ($entry['name'] === 'module.json' && ! $entry['isDir']) {
                $hasRootManifest = true;
            }

            $firstSegment = explode('/', $entry['name'], 2)[0];
            $topLevel[$firstSegment] = true;
        }

        if ($hasRootManifest || count($topLevel) !== 1) {
            return null;
        }

        $root = (string) array_key_first($topLevel);
        $expectedManifest = $root.'/module.json';

        foreach ($entries as $entry) {
            if ($entry['name'] === $expectedManifest && ! $entry['isDir']) {
                return $root.'/';
            }
        }

        return null;
    }

    private function assertSafeRelativePath(string $relative): void
    {
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException("Archive entry [{$relative}] contains unsafe path traversal.");
            }
        }
    }

    private function assertWithinRoot(string $path, string $realDestinationPrefix): void
    {
        $real = realpath($path);

        if ($real === false) {
            throw new RuntimeException('Unable to verify extracted extension path boundary.');
        }

        $normalizedTarget = DIRECTORY_SEPARATOR === '\\' ? mb_strtolower($real) : $real;
        $normalizedPrefix = DIRECTORY_SEPARATOR === '\\' ? mb_strtolower($realDestinationPrefix) : $realDestinationPrefix;
        $normalizedRoot = mb_rtrim($normalizedPrefix, '\\/');

        if ($normalizedTarget !== $normalizedRoot && ! str_starts_with($normalizedTarget, $normalizedPrefix)) {
            throw new RuntimeException('Extracted file escapes the extension staging directory.');
        }
    }
}
