<?php

declare(strict_types=1);

use App\Ai\Agents\AdminExecutiveAgent;
use App\Ai\Agents\BursarFinanceAgent;
use App\Ai\Agents\CampusSupportAgent;
use App\Ai\Agents\FacultyCopilotAgent;
use App\Ai\Agents\RegistrarAuditAgent;
use App\Ai\Agents\StudentAdvisorAgent;
use App\Ai\Mcp\DiscoverModuleCapabilitiesTool;
use App\Ai\Mcp\ExecuteModuleMcpTool;
use App\Ai\Mcp\ReadModuleMcpResourceTool;
use App\Enterprise\EntitlementService;
use App\Enums\UserRole;
use App\Mcp\Attributes\ReadOnlyActions;
use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use App\Mcp\Concerns\ProvidesModuleMcpDefaults;
use App\Mcp\Contracts\ModuleMcpContributor;
use App\Mcp\ModuleMcpRegistry;
use App\Mcp\Tools\GetMyContextTool;
use App\Models\GeneralSetting;
use App\Models\McpAuditLog;
use App\Models\School;
use App\Models\User;
use App\Modules\Contracts\InstalledModule;
use App\Modules\ModuleStateRepository;
use App\Services\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Koakademy\SchoolNotes\Models\SchoolNote;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Tools\Request as AiToolRequest;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response as McpResponse;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool as McpTool;
use Modules\EnterpriseReporting\Mcp\Tools\EnterpriseReportingSummaryTool;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\TestsModuleMcpContracts;
use Tests\Support\EnterpriseLicense;

uses(TestsModuleMcpContracts::class);

#[Name('school-notes-manage-dynamic-tool')]
#[Description('Dynamic contributor test tool with preview read-only action and write action.')]
#[ReadOnlyActions(['preview'])]
final class DynamicSchoolNotesContributorTool extends McpTool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin('school-notes.view');
    }

    public function handle(McpRequest $request): ResponseFactory
    {
        $this->requireAdmin($request);
        $action = (string) $request->get('action', 'preview');

        return McpResponse::structured([
            'action' => $action,
            'school_id' => $this->school()->id,
            'ok' => true,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['preview', 'create'])->required(),
            'note_secret' => $schema->string(),
        ];
    }

    protected function moduleName(): string
    {
        return 'SchoolNotes';
    }
}

final class DynamicSchoolNotesContributor implements ModuleMcpContributor
{
    use ProvidesModuleMcpDefaults;

    public function tools(InstalledModule $module): array
    {
        return [DynamicSchoolNotesContributorTool::class];
    }

    public function redactKeys(InstalledModule $module): array
    {
        return ['dynamic_secret_token'];
    }

    public function instructions(InstalledModule $module): ?string
    {
        return 'Dynamic SchoolNotes contributor active.';
    }
}

beforeEach(function (): void {
    config([
        'activitylog.enabled' => false,
        'api.mcp.enabled' => true,
        'api.mcp.modules_enabled' => true,
        'api.mcp.write_enabled' => true,
        'api.mcp.excluded_modules' => ['StudentMedicalRecords'],
    ]);

    $this->bootIsolatedModuleMcpEnvironment(scanVendor: true);

    // Enable SchoolNotes & OnlineResources & EnterpriseReporting in the isolated test statuses file.
    $states = app(ModuleStateRepository::class);
    $states->setEnabled('SchoolNotes', true);
    $states->setEnabled('OnlineResources', true);
    $states->setEnabled('EnterpriseReporting', true);
    $this->resetModuleMcpServices();

    GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'Dynamic MCP Bridge School',
    ]);

    Http::preventStrayRequests();
    Http::fake(['https://api.github.com/repos/yukazakiri/*' => Http::response([])]);
});

afterEach(function (): void {
    $this->teardownIsolatedModuleMcpEnvironment();
});

it('dynamically discovers active module capabilities scoped to caller persona and school', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    app(TenantContext::class)->setCurrentSchool($school);

    $admin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $school->id,
    ]);
    Auth::login($admin);

    $discover = new DiscoverModuleCapabilitiesTool;
    $adminPayload = json_decode((string) $discover->handle(new AiToolRequest(['module' => 'school-notes'])), true, 512, JSON_THROW_ON_ERROR);

    expect($adminPayload['modules_count'])->toBe(1);
    expect($adminPayload['modules'][0]['name'])->toBe('SchoolNotes');
    expect(collect($adminPayload['modules'][0]['tools'])->pluck('name')->all())->toContain('school-notes-list-tool');
    expect(collect($adminPayload['modules'][0]['resources'])->pluck('uri')->all())->toContain('module://school-notes/summary');
    expect(collect($adminPayload['modules'][0]['prompts'])->pluck('name')->all())->toContain('school-notes-digest-prompt');
    expect($adminPayload['modules'][0]['skills'])->not->toBeEmpty();

    // Student should NOT see admin-only SchoolNotes tools, but SHOULD see OnlineResources browse tool.
    $student = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);
    Auth::login($student);

    $studentSchoolNotes = json_decode((string) $discover->handle(new AiToolRequest(['module' => 'school-notes'])), true, 512, JSON_THROW_ON_ERROR);
    expect($studentSchoolNotes['modules_count'])->toBe(0);

    $studentOnline = json_decode((string) $discover->handle(new AiToolRequest(['module' => 'online-resources'])), true, 512, JSON_THROW_ON_ERROR);
    expect($studentOnline['modules_count'])->toBe(1);
    expect(collect($studentOnline['modules'][0]['tools'])->pluck('name')->all())->toBe(['online-resources-browse-tool']);
});

it('executes authorized module tools dynamically, enforces read-only vs approval rules, and audits with redaction', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $otherSchool = School::factory()->create(['is_active' => true]);
    app(TenantContext::class)->setCurrentSchool($school);

    $admin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $school->id,
    ]);
    Auth::login($admin);

    SchoolNote::query()->create(['school_id' => $school->id, 'created_by' => $admin->id, 'body' => 'School A note']);
    SchoolNote::query()->create(['school_id' => $otherSchool->id, 'created_by' => $admin->id, 'body' => 'School B secret']);

    ModuleMcpRegistry::registerContributor('SchoolNotes', DynamicSchoolNotesContributor::class);

    // 1. Read-only tool executes without approval and remains tenant-isolated.
    $executor = new ExecuteModuleMcpTool;
    $readReq = new AiToolRequest(['tool_name' => 'school-notes-list-tool', 'arguments' => ['limit' => 10]]);
    expect($executor->shouldRequestApproval($readReq))->toBeNull();

    $result = json_decode((string) $executor->handle($readReq), true, 512, JSON_THROW_ON_ERROR);
    expect($result['count'])->toBe(1);
    expect($result['notes'][0]['body'])->toBe('School A note');

    // 2. Multi-action contributor tool: preview is read-only (no approval), create requires approval!
    $previewReq = new AiToolRequest([
        'tool_name' => 'school-notes-manage-dynamic-tool',
        'arguments' => ['action' => 'preview', 'note_secret' => 'top-secret-123', 'dynamic_secret_token' => 'tok-999'],
    ]);
    $createReq = new AiToolRequest([
        'tool_name' => 'school-notes-manage-dynamic-tool',
        'arguments' => ['action' => 'create'],
    ]);

    expect($executor->shouldRequestApproval($previewReq))->toBeNull();
    expect($executor->shouldRequestApproval($createReq))->toBeInstanceOf(Approval::class);

    $previewResult = json_decode((string) $executor->handle($previewReq), true, 512, JSON_THROW_ON_ERROR);
    expect($previewResult['action'])->toBe('preview');
    expect($previewResult['ok'])->toBeTrue();

    // Verify audit log recorded module_name and redacted both manifest + contributor redact_keys!
    $audit = McpAuditLog::withoutSchoolScope()
        ->where('tool_name', 'school-notes-manage-dynamic-tool')
        ->latest('id')
        ->first();
    expect($audit)->not->toBeNull();
    expect($audit->module_name)->toBe('SchoolNotes');
    expect($audit->auth_guard)->toBe('ai_agent');
    expect($audit->arguments_redacted['note_secret'] ?? null)->toBe('[REDACTED]');
    expect($audit->arguments_redacted['dynamic_secret_token'] ?? null)->toBe('[REDACTED]');

    // 3. Read-only agent bridge blocks mutating actions even if invoked directly!
    $readOnlyExecutor = new ExecuteModuleMcpTool(readOnlyOnly: true);
    $denied = json_decode((string) $readOnlyExecutor->handle($createReq), true, 512, JSON_THROW_ON_ERROR);
    expect($denied['error'])->toBeTrue();
    expect($denied['denied'])->toBeTrue();

    // 4. Disabling the module immediately denies dynamic execution!
    app(ModuleStateRepository::class)->setEnabled('SchoolNotes', false);
    $this->resetModuleMcpServices();
    $afterDisable = json_decode((string) $executor->handle($readReq), true, 512, JSON_THROW_ON_ERROR);
    expect($afterDisable['error'])->toBeTrue();
    expect($afterDisable['denied'])->toBeTrue();
});

it('reads module resources dynamically and denies unauthorized personas', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    app(TenantContext::class)->setCurrentSchool($school);

    $admin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $school->id,
    ]);
    SchoolNote::query()->create(['school_id' => $school->id, 'created_by' => $admin->id, 'body' => 'Resource note']);

    Auth::login($admin);
    $reader = new ReadModuleMcpResourceTool;
    $content = json_decode((string) $reader->handle(new AiToolRequest(['uri' => 'module://school-notes/summary'])), true, 512, JSON_THROW_ON_ERROR);
    expect($content['school_id'])->toBe($school->id);
    expect($content['notes_count'])->toBe(1);

    // Student cannot read admin-only module resource.
    $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
    Auth::login($student);
    $denied = json_decode((string) $reader->handle(new AiToolRequest(['uri' => 'module://school-notes/summary'])), true, 512, JSON_THROW_ON_ERROR);
    expect($denied['error'])->toBeTrue();
    expect($denied['denied'])->toBeTrue();
});

it('wires dynamic module bridge tools and instructions into all persona built-in AI agents and GetMyContextTool', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    app(TenantContext::class)->setCurrentSchool($school);

    $admin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $school->id,
    ]);
    Auth::login($admin);

    foreach ([
        new AdminExecutiveAgent,
        new CampusSupportAgent,
        new RegistrarAuditAgent,
        new BursarFinanceAgent,
    ] as $agent) {
        $toolNames = collect(iterator_to_array($agent->tools(), false))
            ->map(static fn (object $tool): string => method_exists($tool, 'name') ? (string) $tool->name() : class_basename($tool))
            ->all();

        expect($toolNames)->toContain('discover-module-capabilities');
        expect($toolNames)->toContain('execute-module-mcp-tool');
        expect($toolNames)->toContain('read-module-mcp-resource');
        expect((string) $agent->instructions())->toContain('Dynamic Installed Module Extensions (MCP)');
        expect((string) $agent->instructions())->toContain('SchoolNotes');
    }

    // Faculty & Student agents also receive dynamic bridge tools for persona-authorized modules (OnlineResources).
    $faculty = User::factory()->create(['role' => UserRole::Professor, 'school_id' => $school->id]);
    Auth::login($faculty);
    expect((string) (new FacultyCopilotAgent)->instructions())->toContain('OnlineResources');

    $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
    Auth::login($student);
    expect((string) (new StudentAdvisorAgent)->instructions())->toContain('OnlineResources');
    expect((string) (new StudentAdvisorAgent)->instructions())->not->toContain('SchoolNotes');

    // GetMyContextTool returns active_modules scoped to caller.
    $contextTool = app(GetMyContextTool::class);
    $ctx = $contextTool->handle(new McpRequest([]))->getStructuredContent();
    expect(collect($ctx['active_modules'] ?? [])->pluck('name')->all())->toContain('OnlineResources');
    expect(collect($ctx['active_modules'] ?? [])->pluck('name')->all())->not->toContain('SchoolNotes');
});

it('gates EnterpriseReporting MCP primitives by enterprise.consolidated-reports license and permission', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    app(TenantContext::class)->setCurrentSchool($school);

    Permission::findOrCreate('ViewAny:StudentEnrollment', 'web');
    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $school->id,
    ]);
    $admin->givePermissionTo('ViewAny:StudentEnrollment');
    Auth::login($admin);

    // Without enterprise license: hidden from registry and denied on direct execution.
    $registry = app(ModuleMcpRegistry::class);
    expect($registry->tools())->not->toContain(EnterpriseReportingSummaryTool::class);

    // Grant enterprise license for consolidated reports.
    EnterpriseLicense::activate($school, ['enterprise.consolidated-reports']);
    app()->forgetInstance(EntitlementService::class);
    $this->resetModuleMcpServices();

    $registry = app(ModuleMcpRegistry::class);
    expect($registry->tools())->toContain(EnterpriseReportingSummaryTool::class);

    $executor = new ExecuteModuleMcpTool;
    $summary = json_decode((string) $executor->handle(new AiToolRequest([
        'tool_name' => 'enterprise-reporting-summary-tool',
        'arguments' => [],
    ])), true, 512, JSON_THROW_ON_ERROR);

    expect($summary['capability'] ?? null)->toBe('enterprise.consolidated-reports');
    expect($summary['totals']['schools'] ?? null)->toBe(1);

    $reader = new ReadModuleMcpResourceTool;
    $schools = json_decode((string) $reader->handle(new AiToolRequest([
        'uri' => 'module://enterprise-reporting/licensed-schools',
    ])), true, 512, JSON_THROW_ON_ERROR);

    expect($schools['schools_count'])->toBe(1);
    expect($schools['schools'][0]['id'])->toBe($school->id);
});

it('supports developer CLI inspection and scaffolding commands', function (): void {
    $exitCode = Artisan::call('modules:mcp-inspect', ['--all' => true, '--json' => true]);
    expect($exitCode)->toBe(0);

    $decoded = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['validation_errors'])->toBe([]);
    expect(collect($decoded['modules'])->pluck('name')->all())->toContain('SchoolNotes', 'EnterpriseReporting');

    // Scaffold into a temporary module directory.
    $tempModule = storage_path('framework/testing/scaffold-mcp-'.bin2hex(random_bytes(5)));
    File::ensureDirectoryExists($tempModule);
    File::put($tempModule.'/module.json', json_encode([
        'name' => 'DemoWidget',
        'alias' => 'demo-widget',
        'version' => '1.0.0',
        'license' => 'MIT',
        'providers' => ['Modules\\DemoWidget\\Providers\\DemoWidgetServiceProvider'],
        'mcp' => ['prefix' => 'demo-widget'],
    ], JSON_PRETTY_PRINT));

    try {
        expect(Artisan::call('make:module-mcp', [
            'name' => 'DemoWidgetStatusTool',
            '--type' => 'tool',
            '--path' => $tempModule,
            '--persona' => 'shared',
            '--read-only' => true,
            '--with-test' => true,
        ]))->toBe(0);

        expect(Artisan::call('make:module-mcp', [
            'name' => 'DemoWidgetOverviewResource',
            '--type' => 'resource',
            '--path' => $tempModule,
            '--persona' => 'admin',
        ]))->toBe(0);

        expect(Artisan::call('make:module-mcp', [
            'name' => 'DemoWidgetGuidePrompt',
            '--type' => 'prompt',
            '--path' => $tempModule,
            '--persona' => 'faculty',
        ]))->toBe(0);

        expect(Artisan::call('make:module-mcp', [
            'name' => 'operations',
            '--type' => 'skill',
            '--path' => $tempModule,
        ]))->toBe(0);

        expect(Artisan::call('make:module-mcp', [
            'name' => 'DemoWidgetMcpContributor',
            '--type' => 'contributor',
            '--path' => $tempModule,
        ]))->toBe(0);

        expect(File::exists($tempModule.'/app/Mcp/Tools/DemoWidgetStatusTool.php'))->toBeTrue();
        expect(File::exists($tempModule.'/app/Mcp/Resources/DemoWidgetOverviewResource.php'))->toBeTrue();
        expect(File::exists($tempModule.'/app/Mcp/Prompts/DemoWidgetGuidePrompt.php'))->toBeTrue();
        expect(File::exists($tempModule.'/resources/mcp/skills/demo-widget-operations/SKILL.md'))->toBeTrue();
        expect(File::exists($tempModule.'/app/Mcp/DemoWidgetMcpContributor.php'))->toBeTrue();
        expect(File::exists($tempModule.'/tests/Feature/DemoWidgetMcpContractTest.php'))->toBeTrue();

        expect((string) File::get($tempModule.'/app/Mcp/Tools/DemoWidgetStatusTool.php'))
            ->toContain("#[Name('demo-widget-status-tool')]")
            ->toContain('#[IsReadOnly]')
            ->toContain('AuthorizesModuleMcpRequests');
    } finally {
        File::deleteDirectory($tempModule);
    }
});
