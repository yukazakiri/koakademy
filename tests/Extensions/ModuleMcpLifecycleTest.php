<?php

declare(strict_types=1);

use App\Enterprise\EntitlementService;
use App\Enums\UserRole;
use App\Mcp\ModuleMcpRegistry;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\Admin\QueryAuditLogsTool;
use App\Models\GeneralSetting;
use App\Models\McpAuditLog;
use App\Models\School;
use App\Models\User;
use App\Modules\CompatibilityChecker;
use App\Modules\Contracts\ModuleManifest;
use App\Modules\ModuleAccessService;
use App\Modules\ModuleManifestRepository;
use App\Modules\ModulePermissionService;
use App\Modules\ModuleStateRepository;
use App\Services\GeneralSettingsService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse as LaravelTestResponse;
use Koakademy\SchoolNotes\Mcp\Tools\SchoolNotesListTool;
use Koakademy\SchoolNotes\Models\SchoolNote;
use Laravel\Mcp\Server\Tools\ToolSearch;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\EnterpriseLicense;

beforeEach(function (): void {
    config([
        'activitylog.enabled' => false,
        'api.mcp.enabled' => true,
        'api.mcp.modules_enabled' => true,
        'api.mcp.write_enabled' => true,
        'api.mcp.excluded_modules' => ['StudentMedicalRecords'],
    ]);

    $this->extensionStatuses = storage_path('framework/testing/mcp-lifecycle-'.bin2hex(random_bytes(6)).'.json');
    File::ensureDirectoryExists(dirname($this->extensionStatuses));
    $statuses = json_decode(File::get(base_path('modules_statuses.json')), true, 512, JSON_THROW_ON_ERROR);
    $statuses['SchoolNotes'] = true;
    File::put($this->extensionStatuses, json_encode($statuses, JSON_THROW_ON_ERROR));

    $this->originalScanPaths = config('modules.scan.paths', []);
    config([
        'modules.scan.enabled' => true,
        'modules.statuses-file' => $this->extensionStatuses,
    ]);

    foreach ([
        ModuleStateRepository::class,
        ModuleManifestRepository::class,
        ModuleAccessService::class,
        CompatibilityChecker::class,
        ModuleMcpRegistry::class,
        GeneralSettingsService::class,
    ] as $class) {
        app()->forgetInstance($class);
    }

    app(ModulePermissionService::class)->sync();

    GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'MCP Lifecycle School',
    ]);

    Http::preventStrayRequests();
    Http::fake(['https://api.github.com/repos/yukazakiri/*' => Http::response([])]);

    $this->tempScanDirs = [];
});

afterEach(function (): void {
    config(['modules.scan.paths' => $this->originalScanPaths]);
    File::delete([$this->extensionStatuses, $this->extensionStatuses.'.lock']);

    foreach ($this->tempScanDirs as $dir) {
        File::deleteDirectory($dir);
    }

    foreach ([
        ModuleStateRepository::class,
        ModuleManifestRepository::class,
        ModuleAccessService::class,
        CompatibilityChecker::class,
        ModuleMcpRegistry::class,
        GeneralSettingsService::class,
    ] as $class) {
        app()->forgetInstance($class);
    }
});

/**
 * Create a temporary extension package under a fresh scan path for isolated SDK tests.
 *
 * @param  array<string, mixed>  $manifestOverrides
 * @return array{scan_dir: string, module_dir: string, namespace: string, prefix: string, alias: string, module_name: string}
 */
function createTempMcpExtension(array $manifestOverrides = [], bool $enable = true): array
{
    $suffix = bin2hex(random_bytes(5));
    $moduleName = 'TempMcp'.$suffix;
    $alias = 'temp-mcp-'.$suffix;
    $prefix = $alias;
    $namespace = 'TempMcpNs'.$suffix;
    $scanDir = storage_path('framework/testing/mcp-ext-scan-'.$suffix);
    $moduleDir = $scanDir.DIRECTORY_SEPARATOR.$moduleName;

    File::ensureDirectoryExists($moduleDir.'/app/Providers');
    File::ensureDirectoryExists($moduleDir.'/app/Mcp/Tools');
    File::ensureDirectoryExists($moduleDir.'/app/Mcp/Resources');
    File::ensureDirectoryExists($moduleDir.'/app/Mcp/Prompts');
    File::ensureDirectoryExists($moduleDir.'/resources/mcp/skills/temp-skill-'.$suffix);

    $manifest = array_replace_recursive([
        'name' => $moduleName,
        'alias' => $alias,
        'composer_package' => 'koakademy/'.$alias,
        'version' => '1.0.0',
        'description' => 'Temporary MCP extension fixture.',
        'author' => 'KoAkademy tests',
        'license' => 'AGPL-3.0-or-later',
        'requires' => [
            'core' => '>=1.0.0',
            'php' => '>=8.5',
            'modules' => [],
        ],
        'compatibility' => [
            'laravel' => '^13.0',
            'filament' => '^5.0',
        ],
        'providers' => [$namespace.'\\Providers\\'.$moduleName.'ServiceProvider'],
        'permissions' => [$alias.'.view'],
        'mcp' => [
            'enabled_by_default' => true,
            'prefix' => $prefix,
            'redact_keys' => ['fixture_secret'],
            'instructions' => "Use {$prefix}-* tools for temporary fixture operations.",
        ],
    ], $manifestOverrides);

    File::put($moduleDir.'/module.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    File::put($moduleDir.'/composer.json', json_encode([
        'name' => $manifest['composer_package'],
        'version' => '1.0.0',
        'autoload' => [
            'psr-4' => [
                $namespace.'\\' => 'app/',
            ],
        ],
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

    $providerPath = $moduleDir.'/app/Providers/'.$moduleName.'ServiceProvider.php';
    File::put($providerPath, <<<PHP
<?php
declare(strict_types=1);
namespace {$namespace}\\Providers;
use App\\Modules\\ExtensionServiceProvider;
final class {$moduleName}ServiceProvider extends ExtensionServiceProvider
{
    public function moduleName(): string
    {
        return '{$moduleName}';
    }
}
PHP);
    require_once $providerPath;

    File::put($moduleDir.'/resources/mcp/skills/temp-skill-'.$suffix.'/SKILL.md', <<<MD
---
name: temp-skill-{$suffix}
description: Temporary fixture skill for MCP SDK lifecycle testing.
---

# Temp Skill

Follow school isolation rules.
MD);

    if ($enable) {
        app(ModuleStateRepository::class)->setEnabled($moduleName, true);
    }

    return [
        'scan_dir' => $scanDir,
        'module_dir' => $moduleDir,
        'namespace' => $namespace,
        'prefix' => $prefix,
        'alias' => $alias,
        'module_name' => $moduleName,
    ];
}

/**
 * @param  LaravelTestResponse<Symfony\Component\HttpFoundation\Response>  $response
 * @return array<string, mixed>
 */
function decodeMcpHttpPayload(LaravelTestResponse $response): array
{
    $base = $response->baseResponse;
    if ($base instanceof StreamedResponse) {
        $raw = $response->streamedContent();
        $lines = array_values(array_filter(
            preg_split('/\R/', $raw) ?: [],
            static fn (string $line): bool => str_starts_with($line, 'data: '),
        ));
        $last = end($lines);
        expect($last)->toBeString();
        $decoded = json_decode(mb_substr((string) $last, 6), true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    $decoded = $response->json();

    return is_array($decoded) ? $decoded : [];
}

function resetMcpDiscoveryContainers(string $scanDir): void
{
    $paths = config('modules.scan.paths', []);
    if (! is_array($paths)) {
        $paths = [];
    }
    $paths[] = $scanDir;
    config(['modules.scan.paths' => $paths]);

    foreach ([
        ModuleManifestRepository::class,
        ModuleAccessService::class,
        CompatibilityChecker::class,
        ModuleMcpRegistry::class,
        App\Enterprise\CapabilityRegistry::class,
    ] as $class) {
        app()->forgetInstance($class);
    }
}

it('validates ModuleManifest mcp metadata and rejects unsafe mcp.skills paths', function (): void {
    $base = [
        'name' => 'Notes',
        'alias' => 'notes',
        'version' => '1.0.0',
        'license' => 'AGPL-3.0-or-later',
        'providers' => ['Modules\\Notes\\Providers\\NotesServiceProvider'],
    ];

    $valid = ModuleManifest::fromArray([
        ...$base,
        'mcp' => [
            'enabled_by_default' => true,
            'prefix' => 'notes',
            'tools' => ['Modules\\Notes\\Mcp\\Tools\\ListTool'],
            'resources' => [],
            'prompts' => [],
            'skills' => ['resources/mcp/skills'],
            'redact_keys' => ['private_note'],
            'instructions' => 'Use notes-* tools.',
        ],
    ]);

    expect($valid->mcp['prefix'] ?? null)->toBe('notes')
        ->and($valid->toArray())->toHaveKey('mcp');

    foreach (['../outside', 'a/../b', '/abs/path', 'resources\\mcp\\skills', 'C:\\skills'] as $unsafePath) {
        expect(fn (): ModuleManifest => ModuleManifest::fromArray([
            ...$base,
            'mcp' => ['skills' => [$unsafePath]],
        ]))->toThrow(InvalidArgumentException::class);
    }

    expect(fn (): ModuleManifest => ModuleManifest::fromArray([
        ...$base,
        'mcp' => ['unknown_key' => true],
    ]))->toThrow(InvalidArgumentException::class);

    expect(fn (): ModuleManifest => ModuleManifest::fromArray([
        ...$base,
        'mcp' => ['prefix' => 'Invalid_Prefix'],
    ]))->toThrow(InvalidArgumentException::class);
});

it('discovers starter module tools behind ToolSearch, enforces school scoping, and keeps KoAkademyServer tools flat', function (): void {
    $defaultProps = (new ReflectionClass(KoAkademyServer::class))->getDefaultProperties();
    $defaultTools = $defaultProps['tools'] ?? [];

    expect($defaultTools)->toBeArray()
        ->and(array_is_list($defaultTools))->toBeTrue()
        ->and(array_key_exists(ToolSearch::class, $defaultTools))->toBeFalse()
        ->and($defaultProps['maxPaginationLength'] ?? null)->toBe(250)
        ->and($defaultProps['defaultPaginationLength'] ?? null)->toBe(250);

    $schoolA = School::factory()->create(['name' => 'Alpha Academy']);
    $schoolB = School::factory()->create(['name' => 'Beta Academy']);

    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $schoolA->id]);
    $admin->givePermissionTo('school-notes.view');
    $token = $admin->createToken('MCP Starter', ['mcp:read'])->plainTextToken;

    SchoolNote::query()->create(['school_id' => $schoolA->id, 'created_by' => $admin->id, 'body' => 'School A Orientation']);
    SchoolNote::query()->create(['school_id' => $schoolB->id, 'created_by' => $admin->id, 'body' => 'School B Confidential']);

    $registry = app(ModuleMcpRegistry::class);
    expect($registry->tools())->toContain(SchoolNotesListTool::class)
        ->and($registry->activeInstructions())->not->toBeEmpty();

    // search_tools discovers SchoolNotesListTool
    $searchResponse = $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $schoolA->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'search_tools',
                'arguments' => ['query' => 'school-notes'],
            ],
        ])
        ->assertOk();

    $searchPayload = json_decode((string) $searchResponse->json('result.content.0.text'), true, 512, JSON_THROW_ON_ERROR);
    expect($searchPayload['ok'] ?? false)->toBeTrue()
        ->and(collect($searchPayload['tools'] ?? [])->pluck('name')->all())->toContain('school-notes-list-tool');

    // execute_tools invokes SchoolNotesListTool with active school isolation
    $execResponse = $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $schoolA->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'execute_tools',
                'arguments' => [
                    'calls' => [
                        ['name' => 'school-notes-list-tool', 'arguments' => ['note_secret' => 'top-secret-value']],
                    ],
                ],
            ],
        ])
        ->assertOk();

    $execJson = decodeMcpHttpPayload($execResponse);
    $execPayload = json_decode((string) ($execJson['result']['content'][0]['text'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
    expect($execPayload['ok'] ?? false)->toBeTrue()
        ->and($execPayload['results'][0]['structuredContent']['school_id'] ?? null)->toBe($schoolA->id)
        ->and($execPayload['results'][0]['structuredContent']['count'] ?? null)->toBe(1)
        ->and($execPayload['results'][0]['structuredContent']['notes'][0]['body'] ?? null)->toBe('School A Orientation');
});

it('hides disabled or mcp-disabled or excluded module tools and rejects direct and batched calls fail-closed', function (): void {
    Permission::firstOrCreate(['name' => 'View:ActivityLog', 'guard_name' => 'web']);

    $school = School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $admin->givePermissionTo(['school-notes.view', 'View:ActivityLog']);
    $token = $admin->createToken('Admin Gate', ['mcp:read'])->plainTextToken;
    app(TenantContext::class)->setCurrentSchool($school);

    $settings = app(GeneralSettingsService::class);
    $settings->setModuleMcpEnabled('SchoolNotes', false);

    // Updating unrelated API config preserves mcp_modules toggles when omitted, and bulk updates normalize case duplicates
    $updated = $settings->updateApiManagementConfig(['mcp_enabled' => true]);
    expect($updated['mcp_modules']['SchoolNotes'] ?? null)->toBeFalse();

    $normalized = $settings->updateApiManagementConfig([
        'mcp_modules' => [
            'schoolnotes' => true,
            'SchoolNotes' => false,
        ],
    ]);
    expect($normalized['mcp_modules'])->toHaveKey('SchoolNotes')
        ->and($normalized['mcp_modules'])->not->toHaveKey('schoolnotes')
        ->and($normalized['mcp_modules']['SchoolNotes'])->toBeFalse();

    expect(app(ModuleMcpRegistry::class)->tools())->not->toContain(SchoolNotesListTool::class);

    // Direct HTTP tools/call to disabled MCP module fails closed, records module_name, and redacts redact_keys
    $direct = $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 10,
            'method' => 'tools/call',
            'params' => [
                'name' => 'school-notes-list-tool',
                'arguments' => ['note_secret' => 'should-still-be-redacted'],
            ],
        ])
        ->assertOk();

    expect($direct->json('result.isError'))->toBeTrue()
        ->and((string) $direct->json('result.content.0.text'))->toContain('You are not authorized');

    $log = McpAuditLog::query()->latest('id')->first();
    expect($log)->not->toBeNull()
        ->and($log->module_name)->toBe('SchoolNotes')
        ->and($log->status)->toBe('denied')
        ->and($log->arguments_redacted['note_secret'] ?? null)->toBe('[REDACTED]');

    // Re-enable module MCP, then test QueryAuditLogsTool module filter
    $settings->setModuleMcpEnabled('SchoolNotes', true);
    expect(app(ModuleMcpRegistry::class)->tools())->toContain(SchoolNotesListTool::class);

    KoAkademyServer::actingAs($admin)
        ->tool(QueryAuditLogsTool::class, ['source' => 'mcp', 'module' => 'SchoolNotes'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('mcp_audit_logs_count', 1)
            ->where('mcp_audit_logs.0.module_name', 'SchoolNotes')
            ->etc());

    // Disable at ModuleStateRepository level
    app(ModuleStateRepository::class)->setEnabled('SchoolNotes', false);
    expect(app(ModuleMcpRegistry::class)->tools())->not->toContain(SchoolNotesListTool::class);

    KoAkademyServer::actingAs($admin)
        ->tool(SchoolNotesListTool::class, [])
        ->assertHasErrors(['You are not authorized']);

    // Excluded modules denylist blocks even if enabled
    app(ModuleStateRepository::class)->setEnabled('SchoolNotes', true);
    config(['api.mcp.excluded_modules' => ['StudentMedicalRecords', 'SchoolNotes']]);

    expect(app(ModuleMcpRegistry::class)->tools())->not->toContain(SchoolNotesListTool::class);
    KoAkademyServer::actingAs($admin)
        ->tool(SchoolNotesListTool::class, [])
        ->assertHasErrors(['excluded from MCP']);
});

it('does not invoke hidden tool handlers or allow side effects through direct and batched calls', function (): void {
    $fixture = createTempMcpExtension();
    $this->tempScanDirs[] = $fixture['scan_dir'];

    $toolPath = $fixture['module_dir'].'/app/Mcp/Tools/HiddenWriteTool.php';
    $name = $fixture['prefix'].'-hidden-write-tool';
    File::put($toolPath, <<<PHP
<?php
declare(strict_types=1);
namespace {$fixture['namespace']}\\Mcp\\Tools;
use Laravel\\Mcp\\Request;
use Laravel\\Mcp\\Response;
use Laravel\\Mcp\\ResponseFactory;
use Laravel\\Mcp\\Server\\Attributes\\Name;
use Laravel\\Mcp\\Server\\Tool;
#[Name('{$name}')]
final class HiddenWriteTool extends Tool
{
    public static int \$handleCalls = 0;
    public function shouldRegister(): bool { return false; }
    public function handle(Request \$request): ResponseFactory
    {
        self::\$handleCalls++;
        cache()->put('{$name}', 'unexpected-write', 60);

        return Response::structured(['ok' => true]);
    }
}
PHP);
    require_once $toolPath;
    resetMcpDiscoveryContainers($fixture['scan_dir']);

    $toolClass = $fixture['namespace'].'\\Mcp\\Tools\\HiddenWriteTool';
    expect(app(ModuleMcpRegistry::class)->tools())->toContain($toolClass);
    cache()->forget($name);

    $school = School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $token = $admin->createToken('Hidden Handler Regression', ['mcp:read', 'mcp:write'])->plainTextToken;

    $direct = $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => []],
        ])
        ->assertOk();

    expect($direct->json('result.isError'))->toBeTrue()
        ->and((string) $direct->json('result.content.0.text'))->toContain('You are not authorized')
        ->and($toolClass::$handleCalls)->toBe(0)
        ->and(cache()->has($name))->toBeFalse()
        ->and(McpAuditLog::query()->latest('id')->first()?->module_name)->toBe($fixture['module_name'])
        ->and(McpAuditLog::query()->latest('id')->first()?->status)->toBe('denied');

    $batch = $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'execute_tools',
                'arguments' => ['calls' => [['name' => $name, 'arguments' => []]]],
            ],
        ])
        ->assertOk();

    expect($batch->json('result.isError'))->toBeTrue()
        ->and((string) $batch->json('result.content.0.text'))->toContain('You are not authorized')
        ->and($toolClass::$handleCalls)->toBe(0)
        ->and(cache()->has($name))->toBeFalse();
});

it('defaults third-party community modules off for MCP even when enabled_by_default is true until explicitly opted in', function (): void {
    $fixture = createTempMcpExtension([
        'composer_package' => 'community/notes-addon',
        'mcp' => [
            'enabled_by_default' => true,
        ],
    ]);

    $this->tempScanDirs[] = $fixture['scan_dir'];

    $toolPath = $fixture['module_dir'].'/app/Mcp/Tools/CommunityPingTool.php';
    File::put($toolPath, <<<PHP
<?php
declare(strict_types=1);
namespace {$fixture['namespace']}\\Mcp\\Tools;
use App\\Mcp\\Concerns\\AuthorizesModuleMcpRequests;
use Laravel\\Mcp\\Request;
use Laravel\\Mcp\\Response;
use Laravel\\Mcp\\ResponseFactory;
use Laravel\\Mcp\\Server\\Attributes\\Name;
use Laravel\\Mcp\\Server\\Tool;
#[Name('{$fixture['prefix']}-ping-tool')]
final class CommunityPingTool extends Tool
{
    use AuthorizesModuleMcpRequests;
    public function shouldRegister(): bool { return \$this->canRegisterForModuleAdmin(); }
    public function handle(Request \$request): ResponseFactory { \$this->requireAdmin(\$request); return Response::structured(['ok' => true]); }
}
PHP);
    require_once $toolPath;
    resetMcpDiscoveryContainers($fixture['scan_dir']);

    $toolClass = $fixture['namespace'].'\\Mcp\\Tools\\CommunityPingTool';
    expect(app(ModuleMcpRegistry::class)->tools())->not->toContain($toolClass);

    app(GeneralSettingsService::class)->setModuleMcpEnabled($fixture['module_name'], true);
    expect(app(ModuleMcpRegistry::class)->tools())->toContain($toolClass);
});

it('enforces per-school RequiresCapability gating in search_tools, tools/call, and execute_tools', function (): void {
    $capKey = 'temp-cap.analytics-access';
    $fixture = createTempMcpExtension([
        'capabilities' => [[
            'key' => $capKey,
            'name' => 'Temp Analytics',
            'description' => 'Temp capability gate test.',
            'permission' => 'ViewAny:Student',
        ]],
    ]);
    $this->tempScanDirs[] = $fixture['scan_dir'];

    $toolPath = $fixture['module_dir'].'/app/Mcp/Tools/CapReportTool.php';
    File::put($toolPath, <<<PHP
<?php
declare(strict_types=1);
namespace {$fixture['namespace']}\\Mcp\\Tools;
use App\\Mcp\\Attributes\\RequiresCapability;
use App\\Mcp\\Concerns\\AuthorizesModuleMcpRequests;
use Laravel\\Mcp\\Request;
use Laravel\\Mcp\\Response;
use Laravel\\Mcp\\ResponseFactory;
use Laravel\\Mcp\\Server\\Attributes\\Name;
use Laravel\\Mcp\\Server\\Tool;
#[Name('{$fixture['prefix']}-cap-report-tool')]
#[RequiresCapability('{$capKey}')]
final class CapReportTool extends Tool
{
    use AuthorizesModuleMcpRequests;
    public function shouldRegister(): bool { return \$this->canRegisterForModuleAdmin('ViewAny:Student', '{$capKey}'); }
    public function handle(Request \$request): ResponseFactory
    {
        \$user = \$this->requireAdmin(\$request);
        \$this->requireModuleCapability('{$capKey}', \$user);
        return Response::structured(['school_id' => \$this->school()->id, 'granted' => true]);
    }
}
PHP);
    require_once $toolPath;
    resetMcpDiscoveryContainers($fixture['scan_dir']);

    Permission::firstOrCreate(['name' => 'ViewAny:Student', 'guard_name' => 'web']);

    $schoolLicensed = School::factory()->create(['name' => 'Licensed School']);
    $schoolUnlicensed = School::factory()->create(['name' => 'Unlicensed School']);

    EnterpriseLicense::configure();
    app(EntitlementService::class)->import(
        $schoolLicensed,
        EnterpriseLicense::sign(EnterpriseLicense::claims($schoolLicensed, ['grants' => [$capKey]])),
    );
    DB::table('school_capabilities')->upsert([[
        'school_id' => $schoolLicensed->id,
        'capability_key' => $capKey,
        'enabled' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]], ['school_id', 'capability_key'], ['enabled', 'updated_at']);

    $userLicensed = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $schoolLicensed->id]);
    $userLicensed->givePermissionTo('ViewAny:Student');
    $tokenLicensed = $userLicensed->createToken('Licensed', ['mcp:read'])->plainTextToken;

    $userUnlicensed = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $schoolUnlicensed->id]);
    $userUnlicensed->givePermissionTo('ViewAny:Student');
    $tokenUnlicensed = $userUnlicensed->createToken('Unlicensed', ['mcp:read'])->plainTextToken;

    // Licensed school sees tool in search_tools and executes it
    $searchOk = $this->withToken($tokenLicensed)
        ->withHeader('X-KoAkademy-School', (string) $schoolLicensed->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 20,
            'method' => 'tools/call',
            'params' => ['name' => 'search_tools', 'arguments' => ['query' => 'cap-report']],
        ])
        ->assertOk();
    $searchOkData = json_decode((string) $searchOk->json('result.content.0.text'), true, 512, JSON_THROW_ON_ERROR);
    expect(collect($searchOkData['tools'] ?? [])->pluck('name')->all())->toContain($fixture['prefix'].'-cap-report-tool');

    $execOk = $this->withToken($tokenLicensed)
        ->withHeader('X-KoAkademy-School', (string) $schoolLicensed->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 21,
            'method' => 'tools/call',
            'params' => [
                'name' => 'execute_tools',
                'arguments' => ['calls' => [['name' => $fixture['prefix'].'-cap-report-tool', 'arguments' => []]]],
            ],
        ])
        ->assertOk();
    $execOkJson = decodeMcpHttpPayload($execOk);
    $execOkData = json_decode((string) ($execOkJson['result']['content'][0]['text'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
    expect($execOkData['ok'] ?? false)->toBeTrue()
        ->and($execOkData['results'][0]['structuredContent']['school_id'] ?? null)->toBe($schoolLicensed->id);

    // Unlicensed school omits tool from ModuleMcpRegistry/search_tools and denies direct + execute_tools calls
    Auth::forgetGuards();
    Auth::setUser($userUnlicensed);
    app(TenantContext::class)->setCurrentSchool($schoolUnlicensed);
    expect(app(ModuleMcpRegistry::class)->tools())->not->toContain($fixture['namespace'].'\\Mcp\\Tools\\CapReportTool');

    Auth::forgetGuards();
    $directDenied = $this->withToken($tokenUnlicensed)
        ->withHeader('X-KoAkademy-School', (string) $schoolUnlicensed->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 22,
            'method' => 'tools/call',
            'params' => ['name' => $fixture['prefix'].'-cap-report-tool', 'arguments' => []],
        ])
        ->assertOk();

    expect($directDenied->json('result.isError'))->toBeTrue()
        ->and((string) $directDenied->json('result.content.0.text'))->toContain('You are not authorized');

    Auth::forgetGuards();
    $execDenied = $this->withToken($tokenUnlicensed)
        ->withHeader('X-KoAkademy-School', (string) $schoolUnlicensed->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 23,
            'method' => 'tools/call',
            'params' => [
                'name' => 'execute_tools',
                'arguments' => ['calls' => [['name' => $fixture['prefix'].'-cap-report-tool', 'arguments' => []]]],
            ],
        ])
        ->assertOk();

    expect($execDenied->json('result.isError'))->toBeTrue()
        ->and((string) $execDenied->json('result.content.0.text'))->toContain('You are not authorized');

    $lastLog = McpAuditLog::query()->latest('id')->first();
    expect($lastLog)->not->toBeNull()
        ->and($lastLog->module_name)->toBe($fixture['module_name'])
        ->and($lastLog->status)->toBe('denied');
});

it('enforces fail-closed gates on AuthorizedReadResource (exact + HasUriTemplate) and AuthorizedGetPrompt and discovers skills', function (): void {
    $fixture = createTempMcpExtension();
    $this->tempScanDirs[] = $fixture['scan_dir'];

    $exactResourcePath = $fixture['module_dir'].'/app/Mcp/Resources/OverviewResource.php';
    File::put($exactResourcePath, <<<PHP
<?php
declare(strict_types=1);
namespace {$fixture['namespace']}\\Mcp\\Resources;
use App\\Mcp\\Concerns\\AuthorizesModuleMcpRequests;
use Laravel\\Mcp\\Request;
use Laravel\\Mcp\\Response;
use Laravel\\Mcp\\Server\\Attributes\\Name;
use Laravel\\Mcp\\Server\\Attributes\\Uri;
use Laravel\\Mcp\\Server\\Resource;
#[Name('overview')]
#[Uri('module://{$fixture['alias']}/overview')]
final class OverviewResource extends Resource
{
    use AuthorizesModuleMcpRequests;
    public function shouldRegister(): bool { return \$this->canRegisterForModuleAdmin(); }
    public function handle(Request \$request): Response { \$this->requireAdmin(\$request); return Response::text('overview-ok'); }
}
PHP);

    $templateResourcePath = $fixture['module_dir'].'/app/Mcp/Resources/ItemTemplateResource.php';
    File::put($templateResourcePath, <<<PHP
<?php
declare(strict_types=1);
namespace {$fixture['namespace']}\\Mcp\\Resources;
use App\\Mcp\\Concerns\\AuthorizesModuleMcpRequests;
use Laravel\\Mcp\\Request;
use Laravel\\Mcp\\Response;
use Laravel\\Mcp\\Server\\Attributes\\Name;
use Laravel\\Mcp\\Server\\Contracts\\HasUriTemplate;
use Laravel\\Mcp\\Server\\Resource;
use Laravel\\Mcp\\Support\\UriTemplate;
#[Name('item-template')]
final class ItemTemplateResource extends Resource implements HasUriTemplate
{
    use AuthorizesModuleMcpRequests;
    public function uriTemplate(): UriTemplate { return new UriTemplate('module://{$fixture['alias']}/items/{itemId}'); }
    public function shouldRegister(): bool { return \$this->canRegisterForModuleAdmin(); }
    public function handle(Request \$request): Response
    {
        \$this->requireAdmin(\$request);
        return Response::text('item:'.\$request->get('itemId'));
    }
}
PHP);

    // Hidden resource intentionally omits handle() guard to prove AuthorizedReadResource fails closed
    $hiddenResourcePath = $fixture['module_dir'].'/app/Mcp/Resources/HiddenSecretResource.php';
    File::put($hiddenResourcePath, <<<PHP
<?php
declare(strict_types=1);
namespace {$fixture['namespace']}\\Mcp\\Resources;
use App\\Mcp\\Concerns\\AuthorizesModuleMcpRequests;
use Laravel\\Mcp\\Request;
use Laravel\\Mcp\\Response;
use Laravel\\Mcp\\Server\\Attributes\\Name;
use Laravel\\Mcp\\Server\\Attributes\\Uri;
use Laravel\\Mcp\\Server\\Resource;
#[Name('hidden-secret')]
#[Uri('module://{$fixture['alias']}/secret')]
final class HiddenSecretResource extends Resource
{
    use AuthorizesModuleMcpRequests;
    public static int \$handleCalls = 0;
    public function shouldRegister(): bool { return false; }
    public function handle(Request \$request): Response
    {
        self::\$handleCalls++;
        cache()->put('{$fixture['prefix']}-hidden-resource', 'unexpected-write', 60);

        return Response::text('MUST-NOT-LEAK');
    }
}
PHP);

    $promptPath = $fixture['module_dir'].'/app/Mcp/Prompts/SummaryPrompt.php';
    File::put($promptPath, <<<PHP
<?php
declare(strict_types=1);
namespace {$fixture['namespace']}\\Mcp\\Prompts;
use App\\Mcp\\Concerns\\AuthorizesModuleMcpRequests;
use Laravel\\Mcp\\Request;
use Laravel\\Mcp\\Response;
use Laravel\\Mcp\\Server\\Attributes\\Name;
use Laravel\\Mcp\\Server\\Prompt;
#[Name('{$fixture['prefix']}-summary-prompt')]
final class SummaryPrompt extends Prompt
{
    use AuthorizesModuleMcpRequests;
    public function shouldRegister(): bool { return \$this->canRegisterForModuleAdmin(); }
    public function handle(Request \$request): array { \$this->requireAdmin(\$request); return [Response::text('prompt-ok')]; }
}
PHP);

    $hiddenPromptPath = $fixture['module_dir'].'/app/Mcp/Prompts/HiddenAdminPrompt.php';
    File::put($hiddenPromptPath, <<<PHP
<?php
declare(strict_types=1);
namespace {$fixture['namespace']}\\Mcp\\Prompts;
use App\\Mcp\\Concerns\\AuthorizesModuleMcpRequests;
use Laravel\\Mcp\\Request;
use Laravel\\Mcp\\Response;
use Laravel\\Mcp\\Server\\Attributes\\Name;
use Laravel\\Mcp\\Server\\Prompt;
#[Name('{$fixture['prefix']}-hidden-prompt')]
final class HiddenAdminPrompt extends Prompt
{
    use AuthorizesModuleMcpRequests;
    public static int \$handleCalls = 0;
    public function shouldRegister(): bool { return false; }
    public function handle(Request \$request): array
    {
        self::\$handleCalls++;

        return [Response::text('MUST-NOT-LEAK-PROMPT')];
    }
}
PHP);

    require_once $exactResourcePath;
    require_once $templateResourcePath;
    require_once $hiddenResourcePath;
    require_once $promptPath;
    require_once $hiddenPromptPath;
    resetMcpDiscoveryContainers($fixture['scan_dir']);

    $registry = app(ModuleMcpRegistry::class);
    expect($registry->skills())->not->toBeEmpty();

    $school = School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $token = $admin->createToken('Admin', ['mcp:read'])->plainTextToken;
    $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
    $studentToken = $student->createToken('Student', ['mcp:read'])->plainTextToken;

    // Admin reads exact resource and HasUriTemplate resource
    $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 30,
            'method' => 'resources/read',
            'params' => ['uri' => 'module://'.$fixture['alias'].'/overview'],
        ])
        ->assertOk()
        ->assertJsonPath('result.contents.0.text', 'overview-ok');

    $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 31,
            'method' => 'resources/read',
            'params' => ['uri' => 'module://'.$fixture['alias'].'/items/42'],
        ])
        ->assertOk()
        ->assertJsonPath('result.contents.0.text', 'item:42');

    // Audit log recorded module_name for HasUriTemplate read
    expect(McpAuditLog::query()->latest('id')->first()?->module_name)->toBe($fixture['module_name']);

    // Student cannot read admin-only template resource (and fail-closed returns denial)
    Auth::forgetGuards();
    $studentRead = $this->withToken($studentToken)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 32,
            'method' => 'resources/read',
            'params' => ['uri' => 'module://'.$fixture['alias'].'/items/42'],
        ])
        ->assertStatus(400);
    expect((string) $studentRead->json('error.message'))->toContain('You are not authorized')
        ->and(McpAuditLog::query()->latest('id')->first()?->status)->toBe('denied');

    // Hidden resource without handle guard still fails closed
    Auth::forgetGuards();
    $hiddenRead = $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 33,
            'method' => 'resources/read',
            'params' => ['uri' => 'module://'.$fixture['alias'].'/secret'],
        ])
        ->assertStatus(400);
    $hiddenResourceClass = $fixture['namespace'].'\\Mcp\\Resources\\HiddenSecretResource';
    expect((string) $hiddenRead->json('error.message'))->toContain('not authorized')
        ->and($hiddenResourceClass::$handleCalls)->toBe(0)
        ->and(cache()->has($fixture['prefix'].'-hidden-resource'))->toBeFalse();

    // Admin invokes allowed prompt; hidden prompt fails closed
    $allowedPrompt = $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 34,
            'method' => 'prompts/get',
            'params' => ['name' => $fixture['prefix'].'-summary-prompt'],
        ])
        ->assertOk();
    $allowedPromptPayload = decodeMcpHttpPayload($allowedPrompt);
    expect($allowedPromptPayload['result']['messages'][0]['content']['text'] ?? null)->toBe('prompt-ok');

    $hiddenPrompt = $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 35,
            'method' => 'prompts/get',
            'params' => ['name' => $fixture['prefix'].'-hidden-prompt'],
        ])
        ->assertStatus(400);
    $hiddenPromptClass = $fixture['namespace'].'\\Mcp\\Prompts\\HiddenAdminPrompt';
    expect((string) $hiddenPrompt->json('error.message'))->toContain('not authorized')
        ->and($hiddenPromptClass::$handleCalls)->toBe(0);

    // Disabled module blocks resource & prompt via EnforcesModuleMcpAccess and still records module_name
    app(ModuleStateRepository::class)->setEnabled($fixture['module_name'], false);

    $disabledRead = $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 36,
            'method' => 'resources/read',
            'params' => ['uri' => 'module://'.$fixture['alias'].'/items/99'],
        ])
        ->assertStatus(400);
    expect((string) $disabledRead->json('error.message'))->toContain('You are not authorized')
        ->and(McpAuditLog::query()->latest('id')->first()?->module_name)->toBe($fixture['module_name'])
        ->and(McpAuditLog::query()->latest('id')->first()?->status)->toBe('denied');
});

it('rejects bad MCP tool prefixes, disallowed resource URIs, and core collisions in modules:validate', function (): void {
    $fixture = createTempMcpExtension();
    $this->tempScanDirs[] = $fixture['scan_dir'];

    $badToolPath = $fixture['module_dir'].'/app/Mcp/Tools/BadTool.php';
    File::put($badToolPath, <<<PHP
<?php
declare(strict_types=1);
namespace {$fixture['namespace']}\\Mcp\\Tools;
use Laravel\\Mcp\\Request;
use Laravel\\Mcp\\Response;
use Laravel\\Mcp\\Server\\Attributes\\Name;
use Laravel\\Mcp\\Server\\Tool;
#[Name('get-my-context-tool')]
final class BadTool extends Tool
{
    public function handle(Request \$request): Response { return Response::text('bad'); }
}
PHP);

    $badResourcePath = $fixture['module_dir'].'/app/Mcp/Resources/SquatResource.php';
    File::put($badResourcePath, <<<PHP
<?php
declare(strict_types=1);
namespace {$fixture['namespace']}\\Mcp\\Resources;
use Laravel\\Mcp\\Request;
use Laravel\\Mcp\\Response;
use Laravel\\Mcp\\Server\\Attributes\\Name;
use Laravel\\Mcp\\Server\\Attributes\\Uri;
use Laravel\\Mcp\\Server\\Resource;
#[Name('squat')]
#[Uri('school://squatted/data')]
final class SquatResource extends Resource
{
    public function handle(Request \$request): Response { return Response::text('bad'); }
}
PHP);

    require_once $badToolPath;
    require_once $badResourcePath;
    resetMcpDiscoveryContainers($fixture['scan_dir']);

    $errors = app(ModuleMcpRegistry::class)->validateModules(
        app(ModuleManifestRepository::class)->installed(),
        KoAkademyServer::coreTools(),
        KoAkademyServer::coreResources(),
        KoAkademyServer::corePrompts(),
    );

    expect(implode("\n", $errors))
        ->toContain('must start with')
        ->toContain('collides with [core]')
        ->toContain('must start with [module://'.$fixture['alias'].'/]');

    $this->artisan('modules:validate', ['--all' => true])->assertFailed();
});

it('detects invalid skill frontmatter and duplicate skill URIs across modules during validation', function (): void {
    $fixtureA = createTempMcpExtension();
    $fixtureB = createTempMcpExtension();
    $this->tempScanDirs[] = $fixtureA['scan_dir'];
    $this->tempScanDirs[] = $fixtureB['scan_dir'];

    // Shared skill name across two modules -> collides on skill://shared-onboarding/SKILL.md
    File::ensureDirectoryExists($fixtureA['module_dir'].'/resources/mcp/skills/shared-onboarding');
    File::put($fixtureA['module_dir'].'/resources/mcp/skills/shared-onboarding/SKILL.md', <<<'MD'
---
name: shared-onboarding
description: Module A onboarding skill.
---

# Onboarding A
MD);

    File::ensureDirectoryExists($fixtureB['module_dir'].'/resources/mcp/skills/shared-onboarding');
    File::put($fixtureB['module_dir'].'/resources/mcp/skills/shared-onboarding/SKILL.md', <<<'MD'
---
name: shared-onboarding
description: Module B onboarding skill.
---

# Onboarding B
MD);

    // Plain markdown SKILL.md without required YAML frontmatter
    File::ensureDirectoryExists($fixtureA['module_dir'].'/resources/mcp/skills/plain-markdown');
    File::put($fixtureA['module_dir'].'/resources/mcp/skills/plain-markdown/SKILL.md', "# Plain Markdown Only\n");

    resetMcpDiscoveryContainers($fixtureA['scan_dir']);
    resetMcpDiscoveryContainers($fixtureB['scan_dir']);

    $errors = app(ModuleMcpRegistry::class)->validateModules(
        app(ModuleManifestRepository::class)->installed(),
        KoAkademyServer::coreTools(),
        KoAkademyServer::coreResources(),
        KoAkademyServer::corePrompts(),
    );

    expect(implode("\n", $errors))
        ->toContain('Invalid MCP skill directory')
        ->toContain('skill://shared-onboarding/SKILL.md')
        ->toContain('collides with');
});
