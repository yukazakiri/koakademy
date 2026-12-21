<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Contracts\ModuleManifest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Override;

final class MakeModuleMcp extends Command
{
    #[Override]
    protected $signature = 'make:module-mcp
        {name : StudlyCase class name (or skill folder slug when --type=skill)}
        {--type=tool : Primitive type to scaffold: tool, resource, prompt, skill, or contributor}
        {--module= : Module directory name under Modules/ (e.g. EnterpriseReporting)}
        {--path= : Absolute or workspace-relative path to a standalone module root containing module.json}
        {--persona=admin : Default persona gate: admin, faculty, student, or shared}
        {--read-only : Mark the generated tool with #[IsReadOnly] (default for read tools)}
        {--with-test : Also scaffold a standalone MCP contract test if missing}
        {--force : Overwrite an existing file}';

    #[Override]
    protected $description = 'Scaffold a role-scoped, KoAkademy-compliant MCP tool, resource, prompt, skill, or contributor inside an extension module.';

    public function handle(): int
    {
        $type = mb_strtolower(mb_trim((string) $this->option('type')));
        if (! in_array($type, ['tool', 'resource', 'prompt', 'skill', 'contributor'], true)) {
            $this->error("Invalid --type [{$type}]. Use one of: tool, resource, prompt, skill, contributor.");

            return self::FAILURE;
        }

        $persona = mb_strtolower(mb_trim((string) $this->option('persona')));
        if (! in_array($persona, ['admin', 'faculty', 'student', 'shared'], true)) {
            $this->error("Invalid --persona [{$persona}]. Use one of: admin, faculty, student, shared.");

            return self::FAILURE;
        }

        $moduleRoot = $this->resolveModuleRoot();
        if ($moduleRoot === null) {
            return self::FAILURE;
        }

        $manifestPath = $moduleRoot.DIRECTORY_SEPARATOR.'module.json';
        if (! File::exists($manifestPath)) {
            $this->error("No module.json found at [{$manifestPath}].");

            return self::FAILURE;
        }

        $manifestData = json_decode((string) File::get($manifestPath), true);
        if (! is_array($manifestData)) {
            $this->error("Invalid JSON in [{$manifestPath}].");

            return self::FAILURE;
        }

        $manifest = ModuleManifest::fromArray($manifestData);
        $prefix = is_string($manifest->mcp['prefix'] ?? null) && $manifest->mcp['prefix'] !== ''
            ? $manifest->mcp['prefix']
            : $manifest->alias;
        $namespace = $this->resolveRootNamespace($moduleRoot, $manifest);
        $rawName = mb_trim((string) $this->argument('name'));

        if ($type === 'skill') {
            return $this->generateSkill($moduleRoot, $manifest, $prefix, $rawName);
        }

        $className = Str::studly($rawName);
        $target = match ($type) {
            'tool' => [
                'dir' => $moduleRoot.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Mcp'.DIRECTORY_SEPARATOR.'Tools',
                'namespace' => $namespace.'\\Mcp\\Tools',
                'content' => $this->renderToolStub($namespace.'\\Mcp\\Tools', $className, $manifest, $prefix, $persona, (bool) $this->option('read-only')),
            ],
            'resource' => [
                'dir' => $moduleRoot.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Mcp'.DIRECTORY_SEPARATOR.'Resources',
                'namespace' => $namespace.'\\Mcp\\Resources',
                'content' => $this->renderResourceStub($namespace.'\\Mcp\\Resources', $className, $manifest, $persona),
            ],
            'prompt' => [
                'dir' => $moduleRoot.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Mcp'.DIRECTORY_SEPARATOR.'Prompts',
                'namespace' => $namespace.'\\Mcp\\Prompts',
                'content' => $this->renderPromptStub($namespace.'\\Mcp\\Prompts', $className, $manifest, $prefix, $persona),
            ],
            'contributor' => [
                'dir' => $moduleRoot.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Mcp',
                'namespace' => $namespace.'\\Mcp',
                'content' => $this->renderContributorStub($namespace.'\\Mcp', $className, $manifest),
            ],
        };

        $filePath = $target['dir'].DIRECTORY_SEPARATOR.$className.'.php';
        if (File::exists($filePath) && ! (bool) $this->option('force')) {
            $this->error("File already exists: {$filePath} (pass --force to overwrite).");

            return self::FAILURE;
        }

        File::ensureDirectoryExists($target['dir']);
        File::put($filePath, $target['content']);
        $this->info("Created {$type}: {$filePath}");

        if ((bool) $this->option('with-test')) {
            $this->generateContractTest($moduleRoot, $manifest, $prefix);
        }

        $this->line("Next: run `php artisan modules:validate --all` and `php artisan modules:mcp-inspect --all --module={$manifest->alias}`.");

        return self::SUCCESS;
    }

    private function resolveModuleRoot(): ?string
    {
        $pathOption = $this->option('path');
        if (is_string($pathOption) && mb_trim($pathOption) !== '') {
            $trimmed = mb_trim($pathOption);
            $resolved = is_dir($trimmed) ? realpath($trimmed) : realpath(base_path($trimmed));
            if ($resolved === false || ! is_dir($resolved)) {
                $this->error("Module path [{$trimmed}] does not exist.");

                return null;
            }

            return $resolved;
        }

        $moduleOption = $this->option('module');
        if (is_string($moduleOption) && mb_trim($moduleOption) !== '') {
            $modulesRoot = config()->string('modules.paths.modules', base_path('Modules'));
            $candidate = realpath($modulesRoot.DIRECTORY_SEPARATOR.mb_trim($moduleOption));
            if ($candidate === false || ! is_dir($candidate)) {
                $this->error("Module [{$moduleOption}] not found under {$modulesRoot}.");

                return null;
            }

            return $candidate;
        }

        $this->error('Specify either --module=<Name> (under Modules/) or --path=<module-root>.');

        return null;
    }

    private function resolveRootNamespace(string $moduleRoot, ModuleManifest $manifest): string
    {
        $composerPath = $moduleRoot.DIRECTORY_SEPARATOR.'composer.json';
        if (File::exists($composerPath)) {
            $composer = json_decode((string) File::get($composerPath), true);
            $psr4 = is_array($composer['autoload']['psr-4'] ?? null) ? $composer['autoload']['psr-4'] : [];
            foreach ($psr4 as $ns => $dir) {
                if (is_string($ns) && is_string($dir) && in_array(mb_rtrim($dir, '/\\'), ['app', 'src'], true)) {
                    return mb_rtrim($ns, '\\');
                }
            }
        }

        return 'Modules\\'.$manifest->name;
    }

    private function generateSkill(string $moduleRoot, ModuleManifest $manifest, string $prefix, string $rawName): int
    {
        $slug = Str::kebab($rawName);
        if (! str_starts_with($slug, $prefix.'-')) {
            $slug = $prefix.'-'.$slug;
        }

        $dir = $moduleRoot.DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'mcp'.DIRECTORY_SEPARATOR.'skills'.DIRECTORY_SEPARATOR.$slug;
        $filePath = $dir.DIRECTORY_SEPARATOR.'SKILL.md';

        if (File::exists($filePath) && ! (bool) $this->option('force')) {
            $this->error("Skill already exists: {$filePath} (pass --force to overwrite).");

            return self::FAILURE;
        }

        File::ensureDirectoryExists($dir);
        $content = <<<MARKDOWN
---
name: {$slug}
description: Guidance for AI agents using {$manifest->name} MCP tools and resources safely within the active school.
---

# {$manifest->name} MCP Workflow

1. Confirm the caller's role, school, and write capability before running mutations.
2. Discover available `{$prefix}-*` tools and `module://{$manifest->alias}/...` resources before taking action.
3. Always run read-only or preview actions first and request explicit confirmation before modifying records.
4. Keep all queries and mutations strictly scoped to the active school.
MARKDOWN;

        File::put($filePath, $content."\n");
        $this->info("Created skill: {$filePath}");

        return self::SUCCESS;
    }

    private function renderToolStub(
        string $namespace,
        string $className,
        ModuleManifest $manifest,
        string $prefix,
        string $persona,
        bool $readOnly,
    ): string {
        $kebab = Str::kebab($className);
        $toolName = str_starts_with($kebab, $prefix.'-') ? $kebab : "{$prefix}-{$kebab}";
        if (! str_ends_with($toolName, '-tool')) {
            $toolName .= '-tool';
        }

        $annotationImports = $readOnly
            ? "use Laravel\\Mcp\\Server\\Tools\\Annotations\\IsReadOnly;\n"
            : "use App\\Mcp\\Attributes\\ReadOnlyActions;\n";
        $annotationAttr = $readOnly
            ? "#[IsReadOnly]\n"
            : "#[ReadOnlyActions(['list', 'get', 'preview'])]\n";

        $shouldRegisterBody = match ($persona) {
            'faculty' => 'return $this->canRegisterForModuleFaculty();',
            'student' => 'return $this->canRegisterForModuleStudent();',
            'shared' => "return \$this->isModuleMcpAvailable()\n            && \$this->canRegisterForPersonas(admin: true, faculty: true, student: true);",
            default => 'return $this->canRegisterForModuleAdmin();',
        };

        $authCall = match ($persona) {
            'faculty' => $readOnly ? '$user = $this->requireFaculty($request);' : '$user = $this->requireFacultyWrite($request);',
            'student' => $readOnly ? '$user = $this->requireRead($request);' : "['user' => \$user, 'student' => \$student] = \$this->requireStudentSelfService(\$request);",
            'shared' => '$user = $this->requireRead($request);',
            default => $readOnly ? '$user = $this->requireAdmin($request);' : '$user = $this->requireAdminWrite($request);',
        };

        $schemaBody = $readOnly
            ? "            'query' => \$schema->string()->max(120)->description('Optional search query.'),"
            : "            'action' => \$schema->string()->enum(['list', 'get', 'preview', 'apply'])->description('Operation to perform. Use list/get/preview before apply.')->required(),\n            'confirm' => \$schema->boolean()->description('Set true after explicit user confirmation for mutating actions.'),";

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

{$annotationImports}use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('{$toolName}')]
#[Description('Describe what {$className} does within the active school for {$manifest->name}.')]
{$annotationAttr}final class {$className} extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        {$shouldRegisterBody}
    }

    public function handle(Request \$request): ResponseFactory
    {
        {$authCall}
        \$school = \$this->school();

        return Response::structured([
            'module' => '{$manifest->name}',
            'school_id' => \$school->id,
            'actor_id' => \$user->id,
            'status' => 'ok',
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema \$schema): array
    {
        return [
{$schemaBody}
        ];
    }
}
PHP."\n";
    }

    private function renderResourceStub(string $namespace, string $className, ModuleManifest $manifest, string $persona): string
    {
        $slug = Str::kebab(Str::replaceLast('Resource', '', $className));
        $uri = "module://{$manifest->alias}/{$slug}";

        $shouldRegisterBody = match ($persona) {
            'faculty' => 'return $this->canRegisterForModuleFaculty();',
            'student' => 'return $this->canRegisterForModuleStudent();',
            'shared' => "return \$this->isModuleMcpAvailable()\n            && \$this->canRegisterForPersonas(admin: true, faculty: true, student: true);",
            default => 'return $this->canRegisterForModuleAdmin();',
        };

        $authCall = match ($persona) {
            'faculty' => '$user = $this->requireFaculty($request);',
            'student', 'shared' => '$user = $this->requireRead($request);',
            default => '$user = $this->requireAdmin($request);',
        };

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('{$manifest->alias}-{$slug}')]
#[Uri('{$uri}')]
#[MimeType('application/json')]
#[Description('School-scoped JSON snapshot for {$manifest->name}.')]
final class {$className} extends Resource
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        {$shouldRegisterBody}
    }

    public function handle(Request \$request): Response
    {
        {$authCall}
        \$school = \$this->school();

        return Response::text((string) json_encode([
            'module' => '{$manifest->name}',
            'school_id' => \$school->id,
            'actor_id' => \$user->id,
            'generated_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
PHP."\n";
    }

    private function renderPromptStub(string $namespace, string $className, ModuleManifest $manifest, string $prefix, string $persona): string
    {
        $kebab = Str::kebab($className);
        $promptName = str_starts_with($kebab, $prefix.'-') ? $kebab : "{$prefix}-{$kebab}";
        if (! str_ends_with($promptName, '-prompt')) {
            $promptName .= '-prompt';
        }

        $shouldRegisterBody = match ($persona) {
            'faculty' => 'return $this->canRegisterForModuleFaculty();',
            'student' => 'return $this->canRegisterForModuleStudent();',
            'shared' => "return \$this->isModuleMcpAvailable()\n            && \$this->canRegisterForPersonas(admin: true, faculty: true, student: true);",
            default => 'return $this->canRegisterForModuleAdmin();',
        };

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('{$promptName}')]
#[Description('Guided workflow prompt for {$manifest->name}.')]
final class {$className} extends Prompt
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        {$shouldRegisterBody}
    }

    /**
     * @return list<Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('goal', 'Specific task or question for {$manifest->name}.', required: false),
        ];
    }

    /**
     * @return list<Response>
     */
    public function handle(Request \$request): array
    {
        \$this->requireRead(\$request);
        \$goal = is_scalar(\$request->get('goal')) ? mb_trim((string) \$request->get('goal')) : 'Review current {$manifest->name} status';

        return [
            Response::text(
                "You are assisting with {$manifest->name} inside the caller's active school.\n"
                ."1. Inspect available `{$prefix}-*` tools and `module://{$manifest->alias}/...` resources first.\n"
                ."2. Run read-only/preview steps before proposing any mutations.\n"
                ."3. Never fabricate figures or probe other schools.\n\n"
                ."Goal: {\$goal}"
            )->asAssistant(),
        ];
    }
}
PHP."\n";
    }

    private function renderContributorStub(string $namespace, string $className, ModuleManifest $manifest): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use App\Mcp\Concerns\ProvidesModuleMcpDefaults;
use App\Mcp\Contracts\ModuleMcpContributor;
use App\Modules\Contracts\InstalledModule;

final class {$className} implements ModuleMcpContributor
{
    use ProvidesModuleMcpDefaults;

    public function tools(InstalledModule \$module): array
    {
        return [];
    }

    public function instructions(InstalledModule \$module): ?string
    {
        return 'Use {$manifest->name} tools for dynamic school-scoped operations.';
    }
}
PHP."\n";
    }

    private function generateContractTest(string $moduleRoot, ModuleManifest $manifest, string $prefix): void
    {
        $testDir = $moduleRoot.DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'Feature';
        $testFile = $testDir.DIRECTORY_SEPARATOR.$manifest->name.'McpContractTest.php';

        if (File::exists($testFile) && ! (bool) $this->option('force')) {
            $this->line("Contract test already exists (skipped): {$testFile}");

            return;
        }

        File::ensureDirectoryExists($testDir);
        $content = <<<PHP
<?php

declare(strict_types=1);

it('declares valid MCP manifest metadata and suggests laravel/mcp', function (): void {
    \$root = dirname(__DIR__, 2);
    \$manifest = json_decode((string) file_get_contents(\$root.'/module.json'), true, 512, JSON_THROW_ON_ERROR);
    \$composer = json_decode((string) file_get_contents(\$root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    expect(\$composer['require']['laravel/mcp'] ?? null)->toBeNull();
    expect(\$composer['suggest']['laravel/mcp'] ?? null)->toBe('^1.0');
    expect(\$manifest['mcp']['prefix'] ?? \$manifest['alias'])->toBe('{$prefix}');
});

it('prefixes every MCP tool and prompt with {$prefix}-', function (): void {
    \$root = dirname(__DIR__, 2);

    foreach (glob(\$root.'/app/Mcp/Tools/*.php') ?: [] as \$file) {
        \$source = (string) file_get_contents(\$file);
        expect(\$source)->toMatch("/#\\[Name\\('{$prefix}-[a-z0-9-]+'\\)\\]/");
        expect(\$source)->toContain('AuthorizesModuleMcpRequests');
    }

    foreach (glob(\$root.'/app/Mcp/Prompts/*.php') ?: [] as \$file) {
        \$source = (string) file_get_contents(\$file);
        expect(\$source)->toMatch("/#\\[Name\\('{$prefix}-[a-z0-9-]+'\\)\\]/");
    }

    foreach (glob(\$root.'/app/Mcp/Resources/*.php') ?: [] as \$file) {
        \$source = (string) file_get_contents(\$file);
        expect(\$source)->toMatch("/#\\[Uri\\('module:\\/\\/{$manifest->alias}\\/[a-z0-9\\/-]+|ui:\\/\\/koakademy\\/modules\\/{$manifest->alias}\\/[a-z0-9\\/-]+/");
    }
});
PHP."\n";

        File::put($testFile, $content);
        $this->info("Created contract test: {$testFile}");
    }
}
