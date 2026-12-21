<?php

declare(strict_types=1);

namespace App\Modules\Contracts;

use App\Enterprise\Capability;
use InvalidArgumentException;

final readonly class ModuleManifest
{
    /**
     * @param  array{core?: string, php?: string, modules?: array<string, string>}  $requires
     * @param  array<string, string>  $compatibility
     * @param  list<string>  $providers
     * @param  list<array<array-key, mixed>>  $capabilities
     * @param  list<string>  $permissions
     * @param  array{
     *     enabled_by_default?: bool,
     *     prefix?: string,
     *     contributor?: string,
     *     tools?: list<string>,
     *     resources?: list<string>,
     *     prompts?: list<string>,
     *     skills?: list<string>,
     *     redact_keys?: list<string>,
     *     instructions?: string
     * }  $mcp
     */
    public function __construct(
        public string $name,
        public string $alias,
        public string $version,
        public string $description,
        public string $author,
        public string $license,
        public array $requires,
        public array $compatibility,
        public array $providers,
        public ?string $composerPackage = null,
        public ?string $repository = null,
        public ?string $homepage = null,
        public array $capabilities = [],
        public array $permissions = [],
        public array $mcp = [],
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $name = self::requiredString($data, 'name');
        $alias = self::requiredString($data, 'alias');
        $version = self::requiredString($data, 'version');
        $description = self::optionalString($data, 'description') ?? '';
        $author = self::optionalString($data, 'author') ?? '';
        $license = self::requiredString($data, 'license');
        $capabilities = $data['capabilities'] ?? [];
        if (! is_array($capabilities) || ! array_is_list($capabilities)) {
            throw new InvalidArgumentException('Module capabilities must be a list.');
        }
        foreach ($capabilities as $capability) {
            if (! is_array($capability)) {
                throw new InvalidArgumentException('Each module capability must be an object.');
            }
            Capability::fromArray($capability, $name);
        }
        $permissions = self::stringList($data['permissions'] ?? [], 'permissions');
        $providers = self::stringList($data['providers'] ?? null, 'providers');
        $requires = ModuleRequirements::fromArray($data['requires'] ?? []);
        $compatibility = self::stringMap($data['compatibility'] ?? [], 'compatibility');

        if (! preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $name)) {
            throw new InvalidArgumentException("Module name [{$name}] is invalid.");
        }

        if (! preg_match('/^[a-z0-9][a-z0-9-]*$/', $alias)) {
            throw new InvalidArgumentException("Module alias [{$alias}] is invalid.");
        }

        if (! preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $version)) {
            throw new InvalidArgumentException("Module version [{$version}] must be semantic versioning.");
        }

        if ($providers === []) {
            throw new InvalidArgumentException("Module [{$name}] must declare at least one provider.");
        }

        $composerPackage = self::optionalString($data, 'composer_package');

        if ($composerPackage !== null && ! preg_match('/^[a-z0-9][a-z0-9_.-]*\/[a-z0-9][a-z0-9_.-]*$/', $composerPackage)) {
            throw new InvalidArgumentException("Module Composer package [{$composerPackage}] is invalid.");
        }

        $mcp = self::parseMcp($data['mcp'] ?? null, array_key_exists('mcp', $data));

        return new self(
            name: $name,
            alias: $alias,
            version: $version,
            description: $description,
            author: $author,
            license: $license,
            requires: $requires,
            compatibility: $compatibility,
            providers: $providers,
            composerPackage: $composerPackage,
            repository: self::optionalString($data, 'repository'),
            homepage: self::optionalString($data, 'homepage'),
            capabilities: $capabilities,
            permissions: $permissions,
            mcp: $mcp,
        );
    }

    public static function assertSafeRelativeSkillPath(string $skillPath): void
    {
        if (
            $skillPath === ''
            || str_starts_with($skillPath, '/')
            || str_starts_with($skillPath, '\\')
            || str_contains($skillPath, '\\')
            || preg_match('/^[A-Za-z]:/', $skillPath) === 1
        ) {
            throw new InvalidArgumentException("Module manifest field [mcp.skills] contains an invalid non-relative path [{$skillPath}].");
        }

        $segments = explode('/', $skillPath);
        if (in_array('..', $segments, true)) {
            throw new InvalidArgumentException("Module manifest field [mcp.skills] path [{$skillPath}] must not contain parent directory traversal (..).");
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'alias' => $this->alias,
            'version' => $this->version,
            'description' => $this->description,
            'author' => $this->author,
            'license' => $this->license,
            'requires' => $this->requires,
            'compatibility' => $this->compatibility,
            'providers' => $this->providers,
            ...($this->capabilities !== [] ? ['capabilities' => $this->capabilities] : []),
            ...($this->permissions !== [] ? ['permissions' => $this->permissions] : []),
            ...($this->mcp !== [] ? ['mcp' => $this->mcp] : []),
            ...array_filter([
                'composer_package' => $this->composerPackage,
                'repository' => $this->repository,
                'homepage' => $this->homepage,
            ]),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function requiredString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        if (! is_string($value) || mb_trim($value) === '') {
            throw new InvalidArgumentException("Module manifest field [{$key}] must be a non-empty string.");
        }

        return mb_trim($value);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function optionalString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        if ($value === null) {
            return null;
        }

        if (! is_string($value) || mb_trim($value) === '') {
            throw new InvalidArgumentException("Module manifest field [{$key}] must be a string.");
        }

        return mb_trim($value);
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value, string $key): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("Module manifest field [{$key}] must be a list of strings.");
        }

        $values = [];

        foreach ($value as $item) {
            if (! is_string($item) || mb_trim($item) === '') {
                throw new InvalidArgumentException("Module manifest field [{$key}] must contain only non-empty strings.");
            }

            $values[] = mb_trim($item);
        }

        return $values;
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $value, string $key): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("Module manifest field [{$key}] must be an object of version constraints.");
        }

        $values = [];

        foreach ($value as $mapKey => $mapValue) {
            if (! is_string($mapKey) || $mapKey === '' || ! is_string($mapValue) || mb_trim($mapValue) === '') {
                throw new InvalidArgumentException("Module manifest field [{$key}] must contain string keys and values.");
            }

            $values[$mapKey] = mb_trim($mapValue);
        }

        return $values;
    }

    /**
     * @return array{
     *     enabled_by_default?: bool,
     *     prefix?: string,
     *     contributor?: string,
     *     tools?: list<string>,
     *     resources?: list<string>,
     *     prompts?: list<string>,
     *     skills?: list<string>,
     *     redact_keys?: list<string>,
     *     instructions?: string
     * }
     */
    private static function parseMcp(mixed $rawMcp, bool $hasMcpKey): array
    {
        if (! $hasMcpKey) {
            return [];
        }

        if (! is_array($rawMcp) || ($rawMcp !== [] && array_is_list($rawMcp))) {
            throw new InvalidArgumentException('Module manifest field [mcp] must be an object.');
        }

        $allowedKeys = [
            'enabled_by_default',
            'prefix',
            'contributor',
            'tools',
            'resources',
            'prompts',
            'skills',
            'redact_keys',
            'instructions',
        ];

        foreach (array_keys($rawMcp) as $key) {
            if (! is_string($key) || ! in_array($key, $allowedKeys, true)) {
                $displayKey = (string) $key;
                throw new InvalidArgumentException("Module manifest field [mcp.{$displayKey}] is not supported.");
            }
        }

        $parsed = [];

        if (array_key_exists('enabled_by_default', $rawMcp)) {
            if (! is_bool($rawMcp['enabled_by_default'])) {
                throw new InvalidArgumentException('Module manifest field [mcp.enabled_by_default] must be a boolean.');
            }
            $parsed['enabled_by_default'] = $rawMcp['enabled_by_default'];
        }

        if (array_key_exists('prefix', $rawMcp)) {
            $prefix = $rawMcp['prefix'];
            if (! is_string($prefix) || mb_trim($prefix) === '' || preg_match('/^[a-z0-9][a-z0-9-]*$/', mb_trim($prefix)) !== 1) {
                throw new InvalidArgumentException('Module manifest field [mcp.prefix] must match /^[a-z0-9][a-z0-9-]*$/.');
            }
            $parsed['prefix'] = mb_trim($prefix);
        }

        if (array_key_exists('contributor', $rawMcp)) {
            $contributor = $rawMcp['contributor'];
            if (! is_string($contributor) || mb_trim($contributor) === '') {
                throw new InvalidArgumentException('Module manifest field [mcp.contributor] must be a non-empty class name string.');
            }
            $parsed['contributor'] = mb_trim($contributor);
        }

        foreach (['tools', 'resources', 'prompts', 'redact_keys'] as $listKey) {
            if (array_key_exists($listKey, $rawMcp)) {
                $parsed[$listKey] = self::stringList($rawMcp[$listKey], "mcp.{$listKey}");
            }
        }

        if (array_key_exists('skills', $rawMcp)) {
            $skills = self::stringList($rawMcp['skills'], 'mcp.skills');
            foreach ($skills as $skillPath) {
                self::assertSafeRelativeSkillPath($skillPath);
            }
            $parsed['skills'] = $skills;
        }

        if (array_key_exists('instructions', $rawMcp)) {
            $instructions = $rawMcp['instructions'];
            if (! is_string($instructions) || mb_trim($instructions) === '') {
                throw new InvalidArgumentException('Module manifest field [mcp.instructions] must be a non-empty string.');
            }
            $parsed['instructions'] = mb_trim($instructions);
        }

        return $parsed;
    }
}
