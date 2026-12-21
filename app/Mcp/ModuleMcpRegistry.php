<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Enterprise\CapabilityAccessService;
use App\Mcp\Attributes\ReadOnlyActions;
use App\Mcp\Attributes\RequiresCapability;
use App\Mcp\Contracts\ModuleMcpContributor;
use App\Mcp\Servers\KoAkademyServer;
use App\Models\School;
use App\Models\User;
use App\Modules\Contracts\InstalledModule;
use App\Modules\Contracts\ModuleManifest;
use App\Modules\ModuleAccessService;
use App\Modules\ModuleManifestRepository;
use App\Services\GeneralSettingsService;
use App\Services\TenantContext;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Resource as McpResource;
use Laravel\Mcp\Server\Skills\DirectorySkill;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use ReflectionClass;
use Throwable;

final class ModuleMcpRegistry
{
    /**
     * Programmatic contributors registered by module service providers at boot time.
     * Kept static so they survive Octane per-request scoped flushes of this registry.
     *
     * @var array<string, list<ModuleMcpContributor|class-string<ModuleMcpContributor>>>
     */
    private static array $contributors = [];

    private ?InstalledModule $dispatchedOwner = null;

    public function __construct(
        private readonly ModuleManifestRepository $manifests,
        private readonly ModuleAccessService $access,
        private readonly GeneralSettingsService $settings,
        private readonly CapabilityAccessService $capabilityAccess,
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * Register a programmatic MCP contributor for an installed module.
     *
     * @param  ModuleMcpContributor|class-string<ModuleMcpContributor>  $contributor
     */
    public static function registerContributor(string $moduleName, ModuleMcpContributor|string $contributor): void
    {
        $normalized = mb_trim($moduleName);
        if ($normalized === '') {
            throw new InvalidArgumentException('Module name for MCP contributor registration cannot be empty.');
        }

        if (is_string($contributor) && (! class_exists($contributor) || ! is_subclass_of($contributor, ModuleMcpContributor::class))) {
            throw new InvalidArgumentException("MCP contributor [{$contributor}] must implement ".ModuleMcpContributor::class.'.');
        }

        self::$contributors[$normalized] ??= [];

        foreach (self::$contributors[$normalized] as $existing) {
            if ($existing === $contributor || (is_object($existing) && is_object($contributor) && $existing::class === $contributor::class)) {
                return;
            }
        }

        self::$contributors[$normalized][] = $contributor;
    }

    /**
     * Clear programmatic contributors (primarily for isolated test suites).
     */
    public static function clearContributors(?string $moduleName = null): void
    {
        if ($moduleName === null) {
            self::$contributors = [];

            return;
        }

        unset(self::$contributors[mb_trim($moduleName)]);
    }

    public function recordDispatchedOwner(?InstalledModule $module): void
    {
        $this->dispatchedOwner = $module;
    }

    public function consumeDispatchedOwner(): ?InstalledModule
    {
        $owner = $this->dispatchedOwner;
        $this->dispatchedOwner = null;

        return $owner;
    }

    public function isExcluded(InstalledModule $module): bool
    {
        $excluded = config('api.mcp.excluded_modules', ['StudentMedicalRecords']);
        if (! is_array($excluded)) {
            return false;
        }

        $identifiers = array_filter([
            $module->manifest->name,
            $module->manifest->alias,
            $module->manifest->composerPackage,
        ]);

        foreach ($excluded as $entry) {
            if (! is_string($entry) || mb_trim($entry) === '') {
                continue;
            }

            foreach ($identifiers as $identifier) {
                if (strcasecmp($identifier, mb_trim($entry)) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    public function isFirstParty(InstalledModule $module): bool
    {
        if (str_starts_with((string) $module->manifest->composerPackage, 'koakademy/')) {
            return true;
        }

        $modulesRoot = realpath(config()->string('modules.paths.modules', base_path('Modules')));
        $modulePath = realpath($module->path);

        if ($modulesRoot === false || $modulePath === false) {
            return false;
        }

        return str_starts_with($modulePath, $modulesRoot.DIRECTORY_SEPARATOR);
    }

    public function isModuleMcpEnabled(InstalledModule $module): bool
    {
        if ($this->isExcluded($module)) {
            return false;
        }

        $default = $this->isFirstParty($module)
            ? (bool) ($module->manifest->mcp['enabled_by_default'] ?? true)
            : false;

        try {
            return $this->settings->isModuleMcpEnabled($module->manifest->name, $default);
        } catch (Throwable) {
            return $default;
        }
    }

    /**
     * @return list<class-string<Tool>>
     */
    public function tools(): array
    {
        if (! class_exists(Tool::class)) {
            return [];
        }

        $user = Auth::user();
        if ($user instanceof User && $user->suspended_at !== null) {
            return [];
        }

        $tools = $this->resolveActivePrimitives()['tools'];

        if (! $user instanceof User) {
            return $tools;
        }

        return array_values(array_filter(
            $tools,
            fn (string $toolClass): bool => $this->passesCapabilityAttributes($toolClass, $user),
        ));
    }

    /**
     * @return list<class-string<McpResource>>
     */
    public function resources(): array
    {
        if (! class_exists(McpResource::class)) {
            return [];
        }

        return $this->resolveActivePrimitives()['resources'];
    }

    /**
     * @return list<class-string<Prompt>>
     */
    public function prompts(): array
    {
        if (! class_exists(Prompt::class)) {
            return [];
        }

        return $this->resolveActivePrimitives()['prompts'];
    }

    /**
     * @return list<string>
     */
    public function skills(): array
    {
        if (! class_exists(Tool::class)) {
            return [];
        }

        return $this->resolveActivePrimitives()['skills'];
    }

    /**
     * @return list<string>
     */
    public function allInstalledRedactKeys(): array
    {
        $keys = [];

        foreach ($this->manifests->installed() as $module) {
            foreach ($this->moduleRedactKeys($module) as $key) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @return list<string>
     */
    public function activeRedactKeys(): array
    {
        $keys = [];

        foreach ($this->activeModules() as $module) {
            foreach ($this->moduleRedactKeys($module) as $key) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @return list<string>
     */
    public function activeInstructions(): array
    {
        $instructions = [];

        foreach ($this->activeModules() as $module) {
            foreach ($this->moduleInstructionSnippets($module) as $snippet) {
                $instructions[] = "- {$module->manifest->name}: {$snippet}";
            }
        }

        return $instructions;
    }

    /**
     * Determine whether an MCP tool (or a specific action call on a multi-action tool)
     * is strictly read-only based on `#[IsReadOnly]` and `#[ReadOnlyActions]`.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function isToolReadOnly(Tool $tool, array $arguments = []): bool
    {
        $reflection = new ReflectionClass($tool);

        if ($reflection->getAttributes(IsReadOnly::class) !== []) {
            return true;
        }

        $annotations = $tool->annotations();
        if (($annotations['readOnlyHint'] ?? false) === true) {
            return true;
        }

        $readOnlyActions = $this->readOnlyActionsFor($tool);
        if ($readOnlyActions === []) {
            return false;
        }

        $rawAction = $arguments['action'] ?? null;
        if (! is_scalar($rawAction)) {
            return false;
        }

        $action = mb_strtolower(mb_trim((string) $rawAction));

        return $action !== '' && in_array($action, $readOnlyActions, true);
    }

    /**
     * @return list<string>
     */
    public function readOnlyActionsFor(Tool $tool): array
    {
        $attributes = (new ReflectionClass($tool))->getAttributes(ReadOnlyActions::class);
        if ($attributes === []) {
            return [];
        }

        $actions = [];
        foreach ($attributes as $attribute) {
            /** @var ReadOnlyActions $instance */
            $instance = $attribute->newInstance();
            foreach ($instance->actions as $action) {
                $actions[] = $action;
            }
        }

        return array_values(array_unique($actions));
    }

    /**
     * Resolve the owning module for a primitive class (including contributor-registered classes).
     *
     * @param  class-string  $class
     */
    public function owningModuleForClass(string $class): ?InstalledModule
    {
        foreach ($this->orderedCandidateModules() as $module) {
            foreach (['tools' => [Tool::class, 'app/Mcp/Tools'], 'resources' => [McpResource::class, 'app/Mcp/Resources'], 'prompts' => [Prompt::class, 'app/Mcp/Prompts']] as $key => [$baseClass, $dir]) {
                if (in_array($class, $this->discoverModuleClasses($module, $key, $dir, $baseClass), true)) {
                    return $module;
                }
            }
        }

        return null;
    }

    public function findActiveToolByName(string $toolName): ?Tool
    {
        if (! class_exists(Tool::class) || $toolName === '') {
            return null;
        }

        $container = Container::getInstance();

        foreach ($this->tools() as $toolClass) {
            try {
                /** @var Tool $instance */
                $instance = $container->make($toolClass);
                if ($instance->name() === $toolName) {
                    return $instance;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    public function findActiveResourceByUri(string $uri): ?McpResource
    {
        if (! class_exists(McpResource::class) || $uri === '') {
            return null;
        }

        $container = Container::getInstance();

        foreach ($this->resources() as $resourceClass) {
            try {
                /** @var McpResource $instance */
                $instance = $container->make($resourceClass);
                if ($this->resourceMatchesUri($instance, $uri)) {
                    return $instance;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    /**
     * Build a dynamic, caller-authorized catalog of active module MCP capabilities
     * for AI agents, `GetMyContextTool`, and developer introspection.
     *
     * @return list<array{
     *     name: string,
     *     alias: string,
     *     prefix: string,
     *     version: string,
     *     description: string,
     *     instructions: list<string>,
     *     tools: list<array<string, mixed>>,
     *     resources: list<array<string, mixed>>,
     *     prompts: list<array<string, mixed>>,
     *     skills: list<array{name: string, uri: string, description: string}>
     * }>
     */
    public function catalogFor(
        ?User $user = null,
        ?string $moduleFilter = null,
        ?string $query = null,
        bool $readOnlyOnly = false,
        bool $includeSchemas = true,
    ): array {
        if (! class_exists(Tool::class)) {
            return [];
        }

        $user ??= Auth::user();
        if ($user instanceof User && $user->suspended_at !== null) {
            return [];
        }

        $container = Container::getInstance();
        $resolved = $this->resolveActivePrimitivesByModule();
        $filterNeedle = $moduleFilter !== null ? mb_strtolower(mb_trim($moduleFilter)) : '';
        $queryNeedle = $query !== null ? mb_strtolower(mb_trim($query)) : '';
        $catalog = [];

        foreach ($resolved as $entry) {
            $module = $entry['module'];
            $prefix = $this->modulePrefix($module);

            if ($filterNeedle !== '') {
                $matchesModule = strcasecmp($module->manifest->name, $filterNeedle) === 0
                    || strcasecmp($module->manifest->alias, $filterNeedle) === 0
                    || strcasecmp($prefix, $filterNeedle) === 0
                    || str_contains(mb_strtolower($module->manifest->name), $filterNeedle)
                    || str_contains(mb_strtolower($module->manifest->alias), $filterNeedle);

                if (! $matchesModule) {
                    continue;
                }
            }

            $tools = [];
            foreach ($entry['tools'] as $toolClass) {
                if ($user instanceof User && ! $this->passesCapabilityAttributes($toolClass, $user)) {
                    continue;
                }

                try {
                    /** @var Tool $tool */
                    $tool = $container->make($toolClass);
                    if (! $tool->eligibleForRegistration()) {
                        continue;
                    }

                    $isReadOnly = $this->isToolReadOnly($tool);
                    $readOnlyActions = $this->readOnlyActionsFor($tool);

                    if ($readOnlyOnly && ! $isReadOnly && $readOnlyActions === []) {
                        continue;
                    }

                    $payload = $tool->toArray();
                    $toolEntry = [
                        'name' => $payload['name'],
                        'title' => $payload['title'] ?? $tool->title(),
                        'description' => (string) ($payload['description'] ?? ''),
                        'is_read_only' => $isReadOnly,
                        'read_only_actions' => $readOnlyActions,
                        'requires_approval_for_mutations' => ! $isReadOnly,
                    ];

                    if ($includeSchemas) {
                        $toolEntry['input_schema'] = $payload['inputSchema'] ?? [];
                    }

                    if ($queryNeedle !== '' && ! $this->matchesSearch($queryNeedle, [
                        $module->manifest->name,
                        $module->manifest->alias,
                        $prefix,
                        $toolEntry['name'],
                        $toolEntry['title'],
                        $toolEntry['description'],
                    ])) {
                        continue;
                    }

                    $tools[] = $toolEntry;
                } catch (Throwable) {
                    continue;
                }
            }

            $resources = [];
            foreach ($entry['resources'] as $resourceClass) {
                if ($user instanceof User && ! $this->passesCapabilityAttributes($resourceClass, $user)) {
                    continue;
                }

                try {
                    /** @var McpResource $resource */
                    $resource = $container->make($resourceClass);
                    if (! $resource->eligibleForRegistration()) {
                        continue;
                    }

                    $payload = $resource->toArray();
                    $uri = (string) ($payload['uri'] ?? $payload['uriTemplate'] ?? $this->resourceIdentifier($resource));
                    $resourceEntry = [
                        'uri' => $uri,
                        'name' => $payload['name'],
                        'title' => $payload['title'],
                        'description' => $payload['description'],
                        'mime_type' => $payload['mimeType'],
                    ];

                    if ($queryNeedle !== '' && ! $this->matchesSearch($queryNeedle, [
                        $module->manifest->name,
                        $module->manifest->alias,
                        $uri,
                        $resourceEntry['name'],
                        $resourceEntry['title'],
                        $resourceEntry['description'],
                    ])) {
                        continue;
                    }

                    $resources[] = $resourceEntry;
                } catch (Throwable) {
                    continue;
                }
            }

            $prompts = [];
            foreach ($entry['prompts'] as $promptClass) {
                if ($user instanceof User && ! $this->passesCapabilityAttributes($promptClass, $user)) {
                    continue;
                }

                try {
                    /** @var Prompt $prompt */
                    $prompt = $container->make($promptClass);
                    if (! $prompt->eligibleForRegistration()) {
                        continue;
                    }

                    $payload = $prompt->toArray();
                    $promptEntry = [
                        'name' => $payload['name'],
                        'title' => $payload['title'] ?? $prompt->title(),
                        'description' => (string) ($payload['description'] ?? ''),
                        'arguments' => $payload['arguments'] ?? [],
                    ];

                    if ($queryNeedle !== '' && ! $this->matchesSearch($queryNeedle, [
                        $module->manifest->name,
                        $module->manifest->alias,
                        $promptEntry['name'],
                        $promptEntry['title'],
                        $promptEntry['description'],
                    ])) {
                        continue;
                    }

                    $prompts[] = $promptEntry;
                } catch (Throwable) {
                    continue;
                }
            }

            $skills = [];
            if (($tools !== [] || $resources !== [] || $prompts !== []) && class_exists(DirectorySkill::class)) {
                foreach ($entry['skills'] as $skillDir) {
                    try {
                        $skill = new DirectorySkill($skillDir);
                        $frontmatter = $skill->frontmatter();
                        $skillEntry = [
                            'name' => (string) $frontmatter['name'],
                            'uri' => $skill->uri(),
                            'description' => (string) $frontmatter['description'],
                        ];

                        if ($queryNeedle !== '' && ! $this->matchesSearch($queryNeedle, [
                            $module->manifest->name,
                            $module->manifest->alias,
                            $skillEntry['name'],
                            $skillEntry['description'],
                        ])) {
                            continue;
                        }

                        $skills[] = $skillEntry;
                    } catch (Throwable) {
                        continue;
                    }
                }
            }

            if ($tools === [] && $resources === [] && $prompts === []) {
                continue;
            }

            $catalog[] = [
                'name' => $module->manifest->name,
                'alias' => $module->manifest->alias,
                'prefix' => $prefix,
                'version' => $module->manifest->version,
                'description' => $module->manifest->description,
                'instructions' => $this->moduleInstructionSnippets($module),
                'tools' => $tools,
                'resources' => $resources,
                'prompts' => $prompts,
                'skills' => $skills,
            ];
        }

        return $catalog;
    }

    /**
     * Compact module MCP summary suitable for `GetMyContextTool` and AI agent instructions.
     *
     * @return list<array{
     *     name: string,
     *     alias: string,
     *     prefix: string,
     *     version: string,
     *     tools_count: int,
     *     resources_count: int,
     *     prompts_count: int,
     *     skills_count: int,
     *     instructions: list<string>
     * }>
     */
    public function activeModuleSummaryFor(?User $user = null, bool $readOnlyOnly = false): array
    {
        return array_map(
            static fn (array $module): array => [
                'name' => $module['name'],
                'alias' => $module['alias'],
                'prefix' => $module['prefix'],
                'version' => $module['version'],
                'tools_count' => count($module['tools']),
                'resources_count' => count($module['resources']),
                'prompts_count' => count($module['prompts']),
                'skills_count' => count($module['skills']),
                'instructions' => $module['instructions'],
            ],
            $this->catalogFor(user: $user, readOnlyOnly: $readOnlyOnly, includeSchemas: false),
        );
    }

    /**
     * Full developer inspection report across ALL installed modules (active, disabled, and excluded).
     *
     * @return list<array<string, mixed>>
     */
    public function inspectAll(): array
    {
        $container = Container::getInstance();
        $report = [];

        foreach ($this->manifests->installed() as $module) {
            $excluded = $this->isExcluded($module);
            $available = $this->access->isAvailable($module->manifest->name);
            $mcpEnabled = $this->isModuleMcpEnabled($module);
            $prefix = $this->modulePrefix($module);

            $tools = [];
            if (class_exists(Tool::class)) {
                foreach ($this->discoverModuleClasses($module, 'tools', 'app/Mcp/Tools', Tool::class) as $toolClass) {
                    try {
                        /** @var Tool $tool */
                        $tool = $container->make($toolClass);
                        $tools[] = [
                            'class' => $toolClass,
                            'name' => $tool->name(),
                            'description' => $tool->description(),
                            'is_read_only' => $this->isToolReadOnly($tool),
                            'read_only_actions' => $this->readOnlyActionsFor($tool),
                        ];
                    } catch (Throwable $exception) {
                        $tools[] = [
                            'class' => $toolClass,
                            'error' => $exception->getMessage(),
                        ];
                    }
                }
            }

            $resources = [];
            if (class_exists(McpResource::class)) {
                foreach ($this->discoverModuleClasses($module, 'resources', 'app/Mcp/Resources', McpResource::class) as $resourceClass) {
                    try {
                        /** @var McpResource $resource */
                        $resource = $container->make($resourceClass);
                        $resources[] = [
                            'class' => $resourceClass,
                            'uri' => $this->resourceIdentifier($resource),
                            'name' => $resource->name(),
                        ];
                    } catch (Throwable $exception) {
                        $resources[] = [
                            'class' => $resourceClass,
                            'error' => $exception->getMessage(),
                        ];
                    }
                }
            }

            $prompts = [];
            if (class_exists(Prompt::class)) {
                foreach ($this->discoverModuleClasses($module, 'prompts', 'app/Mcp/Prompts', Prompt::class) as $promptClass) {
                    try {
                        /** @var Prompt $prompt */
                        $prompt = $container->make($promptClass);
                        $prompts[] = [
                            'class' => $promptClass,
                            'name' => $prompt->name(),
                        ];
                    } catch (Throwable $exception) {
                        $prompts[] = [
                            'class' => $promptClass,
                            'error' => $exception->getMessage(),
                        ];
                    }
                }
            }

            $skillErrors = [];
            $skillDirs = $this->resolveSkillDirectories($module, $skillErrors);
            $skills = array_values(array_filter(array_map(
                fn (string $dir): ?string => $this->skillUriForDirectory($dir),
                $skillDirs,
            )));

            $status = match (true) {
                $excluded => 'excluded',
                ! $available => 'module_disabled',
                ! $mcpEnabled => 'mcp_disabled',
                default => 'active',
            };

            $report[] = [
                'name' => $module->manifest->name,
                'alias' => $module->manifest->alias,
                'version' => $module->manifest->version,
                'prefix' => $prefix,
                'first_party' => $this->isFirstParty($module),
                'status' => $status,
                'contributor' => $module->manifest->mcp['contributor'] ?? null,
                'programmatic_contributors' => count(self::$contributors[$module->manifest->name] ?? []),
                'redact_keys' => $this->moduleRedactKeys($module),
                'instructions' => $this->moduleInstructionSnippets($module),
                'tools' => $tools,
                'resources' => $resources,
                'prompts' => $prompts,
                'skills' => $skills,
                'skill_errors' => $skillErrors,
            ];
        }

        return $report;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function ownerForPrimitive(string $rpcMethod, string $identifier, array $arguments = []): ?InstalledModule
    {
        if (! class_exists(Tool::class) || $identifier === '') {
            return null;
        }

        if ($rpcMethod === 'tools/call') {
            if ($identifier === 'execute_tools') {
                return $this->ownerForExecuteTools($arguments);
            }

            return $this->ownerForToolName($identifier);
        }

        if ($rpcMethod === 'prompts/get') {
            return $this->ownerForPromptName($identifier);
        }

        if ($rpcMethod === 'resources/read') {
            return $this->ownerForResourceUri($identifier);
        }

        return null;
    }

    public function findInstalledToolByName(string $toolName): ?Tool
    {
        if (! class_exists(Tool::class) || $toolName === '') {
            return null;
        }

        $container = Container::getInstance();

        foreach ($this->manifests->installed() as $module) {
            foreach ($this->discoverModuleClasses($module, 'tools', 'app/Mcp/Tools', Tool::class) as $toolClass) {
                try {
                    /** @var Tool $instance */
                    $instance = $container->make($toolClass);
                    if ($instance->name() === $toolName) {
                        return $instance;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    public function findInstalledResourceByUri(string $uri): ?McpResource
    {
        if (! class_exists(McpResource::class) || $uri === '') {
            return null;
        }

        $container = Container::getInstance();

        foreach ($this->manifests->installed() as $module) {
            foreach ($this->discoverModuleClasses($module, 'resources', 'app/Mcp/Resources', McpResource::class) as $resourceClass) {
                try {
                    /** @var McpResource $instance */
                    $instance = $container->make($resourceClass);
                    if ($this->resourceMatchesUri($instance, $uri)) {
                        return $instance;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    public function findInstalledPromptByName(string $promptName): ?Prompt
    {
        if (! class_exists(Prompt::class) || $promptName === '') {
            return null;
        }

        $container = Container::getInstance();

        foreach ($this->manifests->installed() as $module) {
            foreach ($this->discoverModuleClasses($module, 'prompts', 'app/Mcp/Prompts', Prompt::class) as $promptClass) {
                try {
                    /** @var Prompt $instance */
                    $instance = $container->make($promptClass);
                    if ($instance->name() === $promptName) {
                        return $instance;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<InstalledModule>  $installed
     * @param  list<class-string<Tool>>  $coreTools
     * @param  list<class-string<McpResource>>  $coreResources
     * @param  list<class-string<Prompt>>  $corePrompts
     * @return list<string>
     */
    public function validateModules(array $installed, array $coreTools, array $coreResources, array $corePrompts): array
    {
        if (! class_exists(Tool::class)) {
            return [];
        }

        $errors = [];
        $container = Container::getInstance();

        $seenTools = [];
        foreach ($coreTools as $toolClass) {
            /** @var Tool $tool */
            $tool = $container->make($toolClass);
            $seenTools[$tool->name()] = 'core';
        }

        $seenResources = [];
        foreach ($coreResources as $resourceClass) {
            /** @var McpResource $resource */
            $resource = $container->make($resourceClass);
            $seenResources[$this->resourceIdentifier($resource)] = 'core';
        }

        $seenPrompts = [];
        foreach ($corePrompts as $promptClass) {
            /** @var Prompt $prompt */
            $prompt = $container->make($promptClass);
            $seenPrompts[$prompt->name()] = 'core';
        }

        $seenSkills = [];

        foreach ($installed as $module) {
            if ($this->isExcluded($module)) {
                continue;
            }

            $moduleName = $module->manifest->name;
            $prefix = $this->modulePrefix($module);

            $manifestContributor = $module->manifest->mcp['contributor'] ?? null;
            if (is_string($manifestContributor) && $manifestContributor !== '') {
                if (! class_exists($manifestContributor) || ! is_subclass_of($manifestContributor, ModuleMcpContributor::class)) {
                    $errors[] = "{$moduleName}: Configured mcp.contributor [{$manifestContributor}] must implement ".ModuleMcpContributor::class.'.';
                }
            }

            foreach ($this->validateConfiguredAndDiscoveredClasses($module, 'tools', 'app/Mcp/Tools', Tool::class, $errors) as $toolClass) {
                try {
                    /** @var Tool $tool */
                    $tool = $container->make($toolClass);
                    $name = $tool->name();

                    if (! str_starts_with($name, $prefix.'-')) {
                        $errors[] = "{$moduleName}: MCP tool [{$name}] must start with [{$prefix}-].";
                    }

                    if (isset($seenTools[$name])) {
                        $errors[] = "{$moduleName}: MCP tool [{$name}] collides with [{$seenTools[$name]}].";
                    } else {
                        $seenTools[$name] = $moduleName;
                    }
                } catch (Throwable $exception) {
                    $errors[] = "{$moduleName}: MCP tool [{$toolClass}] could not be instantiated: {$exception->getMessage()}";
                }
            }

            foreach ($this->validateConfiguredAndDiscoveredClasses($module, 'resources', 'app/Mcp/Resources', McpResource::class, $errors) as $resourceClass) {
                try {
                    /** @var McpResource $resource */
                    $resource = $container->make($resourceClass);
                    $uri = $this->resourceIdentifier($resource);

                    if (! $this->isAllowedResourceUri($module, $uri)) {
                        $errors[] = "{$moduleName}: MCP resource [{$uri}] must start with [module://{$module->manifest->alias}/] or [ui://koakademy/modules/{$module->manifest->alias}/].";
                    }

                    if (isset($seenResources[$uri])) {
                        $errors[] = "{$moduleName}: MCP resource [{$uri}] collides with [{$seenResources[$uri]}].";
                    } else {
                        $seenResources[$uri] = $moduleName;
                    }
                } catch (Throwable $exception) {
                    $errors[] = "{$moduleName}: MCP resource [{$resourceClass}] could not be instantiated: {$exception->getMessage()}";
                }
            }

            foreach ($this->validateConfiguredAndDiscoveredClasses($module, 'prompts', 'app/Mcp/Prompts', Prompt::class, $errors) as $promptClass) {
                try {
                    /** @var Prompt $prompt */
                    $prompt = $container->make($promptClass);
                    $name = $prompt->name();

                    if (! str_starts_with($name, $prefix.'-')) {
                        $errors[] = "{$moduleName}: MCP prompt [{$name}] must start with [{$prefix}-].";
                    }

                    if (isset($seenPrompts[$name])) {
                        $errors[] = "{$moduleName}: MCP prompt [{$name}] collides with [{$seenPrompts[$name]}].";
                    } else {
                        $seenPrompts[$name] = $moduleName;
                    }
                } catch (Throwable $exception) {
                    $errors[] = "{$moduleName}: MCP prompt [{$promptClass}] could not be instantiated: {$exception->getMessage()}";
                }
            }

            foreach ($this->resolveSkillDirectories($module, $errors) as $skillDir) {
                $uri = $this->skillUriForDirectory($skillDir);
                if ($uri === null) {
                    continue;
                }

                if (isset($seenSkills[$uri])) {
                    $errors[] = "{$moduleName}: MCP skill [{$uri}] collides with [{$seenSkills[$uri]}].";
                } else {
                    $seenSkills[$uri] = $moduleName;
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<InstalledModule>
     */
    private function activeModules(): array
    {
        return array_values(array_filter(
            $this->manifests->installed(),
            fn (InstalledModule $module): bool => ! $this->isExcluded($module)
                && $this->access->isAvailable($module->manifest->name)
                && $this->isModuleMcpEnabled($module),
        ));
    }

    /**
     * @return array{
     *     tools: list<class-string<Tool>>,
     *     resources: list<class-string<McpResource>>,
     *     prompts: list<class-string<Prompt>>,
     *     skills: list<string>
     * }
     */
    private function resolveActivePrimitives(): array
    {
        $tools = [];
        $resources = [];
        $prompts = [];
        $skills = [];

        foreach ($this->resolveActivePrimitivesByModule() as $entry) {
            array_push($tools, ...$entry['tools']);
            array_push($resources, ...$entry['resources']);
            array_push($prompts, ...$entry['prompts']);
            array_push($skills, ...$entry['skills']);
        }

        return [
            'tools' => $tools,
            'resources' => $resources,
            'prompts' => $prompts,
            'skills' => array_values(array_unique($skills)),
        ];
    }

    /**
     * @return list<array{
     *     module: InstalledModule,
     *     tools: list<class-string<Tool>>,
     *     resources: list<class-string<McpResource>>,
     *     prompts: list<class-string<Prompt>>,
     *     skills: list<string>
     * }>
     */
    private function resolveActivePrimitivesByModule(): array
    {
        $container = Container::getInstance();

        $seenTools = [];
        foreach (KoAkademyServer::coreTools() as $toolClass) {
            try {
                /** @var Tool $tool */
                $tool = $container->make($toolClass);
                $seenTools[$tool->name()] = 'core';
            } catch (Throwable) {
                continue;
            }
        }

        $seenResources = [];
        foreach (KoAkademyServer::coreResources() as $resourceClass) {
            try {
                /** @var McpResource $resource */
                $resource = $container->make($resourceClass);
                $seenResources[$this->resourceIdentifier($resource)] = 'core';
            } catch (Throwable) {
                continue;
            }
        }

        $seenPrompts = [];
        foreach (KoAkademyServer::corePrompts() as $promptClass) {
            try {
                /** @var Prompt $prompt */
                $prompt = $container->make($promptClass);
                $seenPrompts[$prompt->name()] = 'core';
            } catch (Throwable) {
                continue;
            }
        }

        $byModule = [];
        $seenSkills = [];

        foreach ($this->activeModules() as $module) {
            $prefix = $this->modulePrefix($module);
            $moduleName = $module->manifest->name;
            $moduleTools = [];
            $moduleResources = [];
            $modulePrompts = [];
            $moduleSkills = [];

            foreach ($this->discoverModuleClasses($module, 'tools', 'app/Mcp/Tools', Tool::class) as $toolClass) {
                try {
                    /** @var Tool $tool */
                    $tool = $container->make($toolClass);
                    $name = $tool->name();

                    if (! str_starts_with($name, $prefix.'-') || isset($seenTools[$name])) {
                        Log::warning('mcp.module_tool_skipped', [
                            'module' => $moduleName,
                            'tool' => $toolClass,
                            'name' => $name,
                            'reason' => isset($seenTools[$name]) ? "Collides with {$seenTools[$name]}" : "Missing [{$prefix}-] prefix",
                        ]);

                        continue;
                    }

                    $seenTools[$name] = $moduleName;
                    $moduleTools[] = $toolClass;
                } catch (Throwable $exception) {
                    Log::warning('mcp.module_tool_skipped', [
                        'module' => $moduleName,
                        'tool' => $toolClass,
                        'reason' => $exception->getMessage(),
                    ]);
                }
            }

            foreach ($this->discoverModuleClasses($module, 'resources', 'app/Mcp/Resources', McpResource::class) as $resourceClass) {
                try {
                    /** @var McpResource $resource */
                    $resource = $container->make($resourceClass);
                    $uri = $this->resourceIdentifier($resource);

                    if (! $this->isAllowedResourceUri($module, $uri) || isset($seenResources[$uri])) {
                        Log::warning('mcp.module_resource_skipped', [
                            'module' => $moduleName,
                            'resource' => $resourceClass,
                            'uri' => $uri,
                            'reason' => isset($seenResources[$uri]) ? "Collides with {$seenResources[$uri]}" : 'Disallowed URI scheme',
                        ]);

                        continue;
                    }

                    $seenResources[$uri] = $moduleName;
                    $moduleResources[] = $resourceClass;
                } catch (Throwable $exception) {
                    Log::warning('mcp.module_resource_skipped', [
                        'module' => $moduleName,
                        'resource' => $resourceClass,
                        'reason' => $exception->getMessage(),
                    ]);
                }
            }

            foreach ($this->discoverModuleClasses($module, 'prompts', 'app/Mcp/Prompts', Prompt::class) as $promptClass) {
                try {
                    /** @var Prompt $prompt */
                    $prompt = $container->make($promptClass);
                    $name = $prompt->name();

                    if (! str_starts_with($name, $prefix.'-') || isset($seenPrompts[$name])) {
                        Log::warning('mcp.module_prompt_skipped', [
                            'module' => $moduleName,
                            'prompt' => $promptClass,
                            'name' => $name,
                            'reason' => isset($seenPrompts[$name]) ? "Collides with {$seenPrompts[$name]}" : "Missing [{$prefix}-] prefix",
                        ]);

                        continue;
                    }

                    $seenPrompts[$name] = $moduleName;
                    $modulePrompts[] = $promptClass;
                } catch (Throwable $exception) {
                    Log::warning('mcp.module_prompt_skipped', [
                        'module' => $moduleName,
                        'prompt' => $promptClass,
                        'reason' => $exception->getMessage(),
                    ]);
                }
            }

            $skillErrors = [];
            foreach ($this->resolveSkillDirectories($module, $skillErrors) as $skillDir) {
                $uri = $this->skillUriForDirectory($skillDir);
                if ($uri !== null && isset($seenSkills[$uri])) {
                    $skillErrors[] = "{$moduleName}: MCP skill [{$uri}] collides with [{$seenSkills[$uri]}].";

                    continue;
                }

                if ($uri !== null) {
                    $seenSkills[$uri] = $moduleName;
                }

                $moduleSkills[] = $skillDir;
            }
            if ($skillErrors !== []) {
                Log::warning('mcp.module_skills_skipped', [
                    'module' => $moduleName,
                    'errors' => $skillErrors,
                ]);
            }

            $byModule[] = [
                'module' => $module,
                'tools' => $moduleTools,
                'resources' => $moduleResources,
                'prompts' => $modulePrompts,
                'skills' => array_values(array_unique($moduleSkills)),
            ];
        }

        return $byModule;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $baseClass
     * @return list<class-string<T>>
     */
    private function discoverModuleClasses(InstalledModule $module, string $manifestKey, string $directory, string $baseClass): array
    {
        $configured = $module->manifest->mcp[$manifestKey] ?? [];
        $contributed = $this->contributedClasses($module, $manifestKey);
        $candidates = array_values(array_unique([
            ...(is_array($configured) ? array_filter($configured, 'is_string') : []),
            ...$contributed,
            ...$module->classesIn($directory),
        ]));

        $valid = [];

        foreach ($candidates as $class) {
            if (! class_exists($class) || ! is_subclass_of($class, $baseClass)) {
                continue;
            }

            if ((new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            $valid[] = $class;
        }

        return $valid;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $baseClass
     * @param  list<string>  $errors
     * @return list<class-string<T>>
     */
    private function validateConfiguredAndDiscoveredClasses(
        InstalledModule $module,
        string $manifestKey,
        string $directory,
        string $baseClass,
        array &$errors,
    ): array {
        $moduleName = $module->manifest->name;
        $configured = $module->manifest->mcp[$manifestKey] ?? [];
        $configuredList = array_values(array_unique([
            ...(is_array($configured) ? array_filter($configured, 'is_string') : []),
            ...$this->contributedClasses($module, $manifestKey),
        ]));
        $discoveredList = $module->classesIn($directory);

        $valid = [];

        foreach ($configuredList as $class) {
            if (! class_exists($class) || ! is_subclass_of($class, $baseClass) || (new ReflectionClass($class))->isAbstract()) {
                $errors[] = "{$moduleName}: Configured MCP {$manifestKey} class [{$class}] must be a non-abstract subclass of {$baseClass}.";

                continue;
            }

            $valid[] = $class;
        }

        foreach ($discoveredList as $class) {
            if (! class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract()) {
                continue;
            }

            if (! is_subclass_of($class, $baseClass)) {
                $errors[] = "{$moduleName}: Discovered MCP class [{$class}] in {$directory} must extend {$baseClass}.";

                continue;
            }

            if (! in_array($class, $valid, true)) {
                $valid[] = $class;
            }
        }

        return $valid;
    }

    /**
     * @param  list<string>  $errors
     * @return list<string>
     */
    private function resolveSkillDirectories(InstalledModule $module, array &$errors): array
    {
        $moduleRoot = realpath($module->path);
        if ($moduleRoot === false) {
            return [];
        }

        $contributedSkills = [];
        foreach ($this->contributorsForModule($module) as $contributor) {
            try {
                foreach ($contributor->skills($module) as $skillPath) {
                    if (is_string($skillPath) && mb_trim($skillPath) !== '') {
                        $contributedSkills[] = mb_trim($skillPath);
                    }
                }
            } catch (Throwable $exception) {
                $errors[] = "{$module->manifest->name}: MCP contributor skills() failed: {$exception->getMessage()}";
            }
        }

        $hasExplicit = array_key_exists('skills', $module->manifest->mcp) || $contributedSkills !== [];
        $configured = array_values(array_unique([
            ...(array_key_exists('skills', $module->manifest->mcp)
                ? $module->manifest->mcp['skills']
                : ($contributedSkills === [] ? ['resources/mcp/skills'] : [])),
            ...$contributedSkills,
        ]));

        $resolvedSkills = [];

        foreach ($configured as $relativeDir) {
            try {
                ModuleManifest::assertSafeRelativeSkillPath($relativeDir);
            } catch (InvalidArgumentException $exception) {
                $errors[] = "{$module->manifest->name}: {$exception->getMessage()}";

                continue;
            }

            $candidate = realpath($moduleRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativeDir));
            if (
                $candidate === false
                || ! is_dir($candidate)
                || ! str_starts_with($candidate, $moduleRoot.DIRECTORY_SEPARATOR)
            ) {
                if ($hasExplicit) {
                    $errors[] = "{$module->manifest->name}: Configured mcp.skills directory [{$relativeDir}] does not exist inside the module root.";
                }

                continue;
            }

            if (is_file($candidate.DIRECTORY_SEPARATOR.'SKILL.md')) {
                if ($this->validateSkillDirectory($module, $candidate, $errors)) {
                    $resolvedSkills[] = $candidate;
                }

                continue;
            }

            $foundSubSkill = false;
            foreach (glob($candidate.DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [] as $subDir) {
                $realSubDir = realpath($subDir);
                if (
                    $realSubDir !== false
                    && str_starts_with($realSubDir, $moduleRoot.DIRECTORY_SEPARATOR)
                    && is_file($realSubDir.DIRECTORY_SEPARATOR.'SKILL.md')
                ) {
                    $foundSubSkill = true;
                    if ($this->validateSkillDirectory($module, $realSubDir, $errors)) {
                        $resolvedSkills[] = $realSubDir;
                    }
                }
            }

            if ($hasExplicit && ! $foundSubSkill) {
                $errors[] = "{$module->manifest->name}: Configured mcp.skills directory [{$relativeDir}] contains no SKILL.md.";
            }
        }

        return array_values(array_unique($resolvedSkills));
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateSkillDirectory(InstalledModule $module, string $directory, array &$errors): bool
    {
        if (! class_exists(DirectorySkill::class)) {
            return true;
        }

        try {
            $skill = new DirectorySkill($directory);
            $skill->files();
            $skill->uri();

            return true;
        } catch (Throwable $exception) {
            $errors[] = "{$module->manifest->name}: Invalid MCP skill directory [{$directory}]: {$exception->getMessage()}";

            return false;
        }
    }

    private function skillUriForDirectory(string $directory): ?string
    {
        if (! class_exists(DirectorySkill::class)) {
            return null;
        }

        try {
            return (new DirectorySkill($directory))->uri();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  class-string<Tool>  $toolClass
     */
    private function passesCapabilityAttributes(string $toolClass, User $user): bool
    {
        $attributes = (new ReflectionClass($toolClass))->getAttributes(RequiresCapability::class);
        if ($attributes === []) {
            return true;
        }

        $school = $this->tenantContext->getCurrentSchool();
        if (! $school instanceof School && $user->school_id) {
            $school = $user->school;
        }

        if (! $school instanceof School) {
            return false;
        }

        foreach ($attributes as $attribute) {
            /** @var RequiresCapability $instance */
            $instance = $attribute->newInstance();
            if (! $this->capabilityAccess->decide($instance->key, $user, $school)->allowed) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function ownerForExecuteTools(array $arguments): ?InstalledModule
    {
        $calls = $arguments['calls'] ?? null;
        if (! is_array($calls)) {
            return null;
        }

        /** @var array<string, InstalledModule> $matched */
        $matched = [];

        foreach ($calls as $call) {
            if (! is_array($call) || ! is_string($call['name'] ?? null)) {
                continue;
            }

            $owner = $this->ownerForToolName($call['name']);
            if ($owner instanceof InstalledModule) {
                $matched[$owner->manifest->name] = $owner;
            }
        }

        return count($matched) === 1 ? reset($matched) : null;
    }

    private function ownerForToolName(string $toolName): ?InstalledModule
    {
        $container = Container::getInstance();

        foreach ($this->orderedCandidateModules() as $module) {
            foreach ($this->discoverModuleClasses($module, 'tools', 'app/Mcp/Tools', Tool::class) as $toolClass) {
                try {
                    /** @var Tool $tool */
                    $tool = $container->make($toolClass);
                    if ($tool->name() === $toolName) {
                        return $module;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    private function ownerForPromptName(string $promptName): ?InstalledModule
    {
        $container = Container::getInstance();

        foreach ($this->orderedCandidateModules() as $module) {
            foreach ($this->discoverModuleClasses($module, 'prompts', 'app/Mcp/Prompts', Prompt::class) as $promptClass) {
                try {
                    /** @var Prompt $prompt */
                    $prompt = $container->make($promptClass);
                    if ($prompt->name() === $promptName) {
                        return $module;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    private function ownerForResourceUri(string $uri): ?InstalledModule
    {
        $container = Container::getInstance();

        foreach ($this->orderedCandidateModules() as $module) {
            foreach ($this->discoverModuleClasses($module, 'resources', 'app/Mcp/Resources', McpResource::class) as $resourceClass) {
                try {
                    /** @var McpResource $resource */
                    $resource = $container->make($resourceClass);
                    if ($this->resourceMatchesUri($resource, $uri)) {
                        return $module;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    /**
     * @return list<InstalledModule>
     */
    private function orderedCandidateModules(): array
    {
        $active = $this->activeModules();
        $seen = [];
        $ordered = [];

        foreach ($active as $module) {
            $seen[$module->manifest->name] = true;
            $ordered[] = $module;
        }

        foreach ($this->manifests->installed() as $module) {
            if (! isset($seen[$module->manifest->name])) {
                $ordered[] = $module;
            }
        }

        return $ordered;
    }

    private function resourceMatchesUri(McpResource $resource, string $uri): bool
    {
        if ($resource instanceof HasUriTemplate) {
            $template = $resource->uriTemplate();

            return (string) $template === $uri || $template->match($uri) !== null;
        }

        return $resource->uri() === $uri;
    }

    private function resourceIdentifier(McpResource $resource): string
    {
        return $resource instanceof HasUriTemplate
            ? (string) $resource->uriTemplate()
            : $resource->uri();
    }

    private function isAllowedResourceUri(InstalledModule $module, string $uri): bool
    {
        $alias = $module->manifest->alias;

        return str_starts_with($uri, "module://{$alias}/")
            || str_starts_with($uri, "ui://koakademy/modules/{$alias}/");
    }

    private function modulePrefix(InstalledModule $module): string
    {
        $prefix = $module->manifest->mcp['prefix'] ?? null;

        return is_string($prefix) && $prefix !== '' ? $prefix : $module->manifest->alias;
    }

    /**
     * @return list<ModuleMcpContributor>
     */
    private function contributorsForModule(InstalledModule $module): array
    {
        $container = Container::getInstance();
        $resolved = [];
        $seenClasses = [];

        $candidates = [];
        $manifestContributor = $module->manifest->mcp['contributor'] ?? null;
        if (is_string($manifestContributor) && $manifestContributor !== '') {
            $candidates[] = $manifestContributor;
        }

        foreach (self::$contributors[$module->manifest->name] ?? [] as $registered) {
            $candidates[] = $registered;
        }

        foreach ($candidates as $candidate) {
            try {
                if ($candidate instanceof ModuleMcpContributor) {
                    $class = $candidate::class;
                    if (! isset($seenClasses[$class])) {
                        $seenClasses[$class] = true;
                        $resolved[] = $candidate;
                    }

                    continue;
                }

                if (! class_exists($candidate) || ! is_subclass_of($candidate, ModuleMcpContributor::class)) {
                    continue;
                }

                if (isset($seenClasses[$candidate])) {
                    continue;
                }

                /** @var ModuleMcpContributor $instance */
                $instance = $container->make($candidate);
                $seenClasses[$candidate] = true;
                $resolved[] = $instance;
            } catch (Throwable $exception) {
                Log::warning('mcp.module_contributor_skipped', [
                    'module' => $module->manifest->name,
                    'contributor' => is_object($candidate) ? $candidate::class : $candidate,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }

        return $resolved;
    }

    /**
     * @return list<string>
     */
    private function contributedClasses(InstalledModule $module, string $manifestKey): array
    {
        $classes = [];

        foreach ($this->contributorsForModule($module) as $contributor) {
            try {
                $items = match ($manifestKey) {
                    'tools' => $contributor->tools($module),
                    'resources' => $contributor->resources($module),
                    'prompts' => $contributor->prompts($module),
                    default => [],
                };

                foreach ($items as $item) {
                    if (is_string($item) && $item !== '') {
                        $classes[] = $item;
                    }
                }
            } catch (Throwable $exception) {
                Log::warning('mcp.module_contributor_failed', [
                    'module' => $module->manifest->name,
                    'contributor' => $contributor::class,
                    'method' => $manifestKey,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * @return list<string>
     */
    private function moduleRedactKeys(InstalledModule $module): array
    {
        $keys = [];

        foreach ($module->manifest->mcp['redact_keys'] ?? [] as $key) {
            if (is_string($key) && mb_trim($key) !== '') {
                $keys[] = mb_trim($key);
            }
        }

        foreach ($this->contributorsForModule($module) as $contributor) {
            try {
                foreach ($contributor->redactKeys($module) as $key) {
                    if (is_string($key) && mb_trim($key) !== '') {
                        $keys[] = mb_trim($key);
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @return list<string>
     */
    private function moduleInstructionSnippets(InstalledModule $module): array
    {
        $snippets = [];
        $manifestSnippet = $module->manifest->mcp['instructions'] ?? null;
        if (is_string($manifestSnippet) && mb_trim($manifestSnippet) !== '') {
            $snippets[] = mb_trim($manifestSnippet);
        }

        foreach ($this->contributorsForModule($module) as $contributor) {
            try {
                $dynamic = $contributor->instructions($module);
                if (is_string($dynamic) && mb_trim($dynamic) !== '') {
                    $snippets[] = mb_trim($dynamic);
                }
            } catch (Throwable) {
                continue;
            }
        }

        return array_values(array_unique($snippets));
    }

    /**
     * @param  list<string>  $haystacks
     */
    private function matchesSearch(string $needle, array $haystacks): bool
    {
        $terms = array_values(array_filter(
            preg_split('/[\s_-]+/', $needle) ?: [],
            static fn (string $term): bool => $term !== '',
        ));

        $combined = mb_strtolower(implode(' ', $haystacks));
        if (str_contains($combined, $needle)) {
            return true;
        }

        if ($terms === []) {
            return true;
        }

        foreach ($terms as $term) {
            if (! str_contains($combined, $term)) {
                return false;
            }
        }

        return true;
    }
}
