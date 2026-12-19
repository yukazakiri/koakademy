<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Enterprise\CapabilityAccessService;
use App\Mcp\Attributes\RequiresCapability;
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
use ReflectionClass;
use Throwable;

final class ModuleMcpRegistry
{
    private ?InstalledModule $dispatchedOwner = null;

    public function __construct(
        private readonly ModuleManifestRepository $manifests,
        private readonly ModuleAccessService $access,
        private readonly GeneralSettingsService $settings,
        private readonly CapabilityAccessService $capabilityAccess,
        private readonly TenantContext $tenantContext,
    ) {}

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

        return $this->settings->isModuleMcpEnabled($module->manifest->name, $default);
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
            $redactKeys = $module->manifest->mcp['redact_keys'] ?? [];

            foreach ($redactKeys as $key) {
                if (mb_trim($key) !== '') {
                    $keys[] = mb_trim($key);
                }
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
            $redactKeys = $module->manifest->mcp['redact_keys'] ?? [];

            foreach ($redactKeys as $key) {
                if (mb_trim($key) !== '') {
                    $keys[] = mb_trim($key);
                }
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
            $snippet = $module->manifest->mcp['instructions'] ?? null;
            if (is_string($snippet) && mb_trim($snippet) !== '') {
                $instructions[] = "- {$module->manifest->name}: ".mb_trim($snippet);
            }
        }

        return $instructions;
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

        $tools = [];
        $resources = [];
        $prompts = [];
        $skills = [];
        $seenSkills = [];

        foreach ($this->activeModules() as $module) {
            $prefix = $this->modulePrefix($module);
            $moduleName = $module->manifest->name;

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
                    $tools[] = $toolClass;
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
                    $resources[] = $resourceClass;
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
                    $prompts[] = $promptClass;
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

                $skills[] = $skillDir;
            }
            if ($skillErrors !== []) {
                Log::warning('mcp.module_skills_skipped', [
                    'module' => $moduleName,
                    'errors' => $skillErrors,
                ]);
            }
        }

        return [
            'tools' => $tools,
            'resources' => $resources,
            'prompts' => $prompts,
            'skills' => array_values(array_unique($skills)),
        ];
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
        $candidates = array_values(array_unique([
            ...(is_array($configured) ? array_filter($configured, 'is_string') : []),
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
        $configuredList = is_array($configured) ? array_filter($configured, 'is_string') : [];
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

        $hasExplicit = array_key_exists('skills', $module->manifest->mcp);
        $configured = $hasExplicit
            ? $module->manifest->mcp['skills']
            : ['resources/mcp/skills'];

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
}
