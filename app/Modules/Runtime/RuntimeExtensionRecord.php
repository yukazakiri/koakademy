<?php

declare(strict_types=1);

namespace App\Modules\Runtime;

use InvalidArgumentException;

final readonly class RuntimeExtensionRecord
{
    /**
     * @param  array<string, array{version: string, sha256: string, asset_url: string, installed_at: string}>  $versions
     */
    public function __construct(
        public string $name,
        public string $alias,
        public string $slug,
        public ?string $composerPackage,
        public string $activeVersion,
        public ?string $previousVersion,
        public ?string $bundledVersion,
        public array $versions,
        public string $updatedAt,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $name = self::requiredString($data, 'name');
        $alias = self::requiredString($data, 'alias');
        $slug = self::requiredString($data, 'slug');
        $activeVersion = self::requiredString($data, 'active_version');
        $updatedAt = self::requiredString($data, 'updated_at');

        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) !== 1) {
            throw new InvalidArgumentException("Invalid runtime extension slug [{$slug}].");
        }

        $composerPackage = is_string($data['composer_package'] ?? null) && mb_trim($data['composer_package']) !== ''
            ? mb_trim($data['composer_package'])
            : null;

        $previousVersion = is_string($data['previous_version'] ?? null) && mb_trim($data['previous_version']) !== ''
            ? mb_trim($data['previous_version'])
            : null;

        $bundledVersion = is_string($data['bundled_version'] ?? null) && mb_trim($data['bundled_version']) !== ''
            ? mb_trim($data['bundled_version'])
            : null;

        $versions = [];
        if (is_array($data['versions'] ?? null)) {
            foreach ($data['versions'] as $versionKey => $meta) {
                if (! is_string($versionKey) || ! is_array($meta)) {
                    continue;
                }

                $version = is_string($meta['version'] ?? null) ? mb_trim($meta['version']) : $versionKey;
                $sha256 = is_string($meta['sha256'] ?? null) ? mb_strtolower(mb_trim($meta['sha256'])) : '';
                $assetUrl = is_string($meta['asset_url'] ?? null) ? mb_trim($meta['asset_url']) : '';
                $installedAt = is_string($meta['installed_at'] ?? null) ? mb_trim($meta['installed_at']) : $updatedAt;

                if ($version !== '' && $sha256 !== '') {
                    $versions[$version] = [
                        'version' => $version,
                        'sha256' => $sha256,
                        'asset_url' => $assetUrl,
                        'installed_at' => $installedAt,
                    ];
                }
            }
        }

        return new self(
            name: $name,
            alias: $alias,
            slug: $slug,
            composerPackage: $composerPackage,
            activeVersion: $activeVersion,
            previousVersion: $previousVersion,
            bundledVersion: $bundledVersion,
            versions: $versions,
            updatedAt: $updatedAt,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'alias' => $this->alias,
            'slug' => $this->slug,
            'composer_package' => $this->composerPackage,
            'active_version' => $this->activeVersion,
            'previous_version' => $this->previousVersion,
            'bundled_version' => $this->bundledVersion,
            'versions' => $this->versions,
            'updated_at' => $this->updatedAt,
        ];
    }

    public function activeSha256(): ?string
    {
        return $this->versions[$this->activeVersion]['sha256'] ?? null;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function requiredString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        if (! is_string($value) || mb_trim($value) === '') {
            throw new InvalidArgumentException("Runtime extension record field [{$key}] must be a non-empty string.");
        }

        return mb_trim($value);
    }
}
