<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Mcp\ModuleMcpRegistry;
use App\Mcp\Servers\KoAkademyServer;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\McpAuditLog;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Modules\CompatibilityChecker;
use App\Modules\ModuleAccessService;
use App\Modules\ModuleManifestRepository;
use App\Modules\ModulePermissionService;
use App\Modules\ModuleStateRepository;
use App\Services\GeneralSettingsService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse as LaravelTestResponse;
use Laravel\Mcp\Server\Tool;
use Modules\OnlineResources\Enums\OnlineResourceVisibility;
use Modules\OnlineResources\Models\OnlineResourceCategory;
use Modules\OnlineResources\Models\OnlineResourceLink;
use Modules\OnlineResources\Services\OnlineResourceService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @return list<class-string<Tool>>
 */
function onlineResourcesPilotToolClasses(): array
{
    /** @var list<string> $shortNames */
    $shortNames = [
        'OnlineResourcesListHubsTool',
        'OnlineResourcesManageCategoryTool',
        'OnlineResourcesManageLinkTool',
        'OnlineResourcesExportQrTool',
        'OnlineResourcesManageClassLinksTool',
        'OnlineResourcesBrowseTool',
    ];

    $classes = [];
    foreach ($shortNames as $shortName) {
        $fqcn = 'Modules\\OnlineResources\\Mcp\\Tools\\'.$shortName;
        if (class_exists($fqcn) && is_subclass_of($fqcn, Tool::class)) {
            $classes[] = $fqcn;
        }
    }

    return $classes;
}

/**
 * @return class-string<Tool>
 */
function onlineResourcesPilotToolClass(string $shortName): string
{
    $fqcn = 'Modules\\OnlineResources\\Mcp\\Tools\\'.$shortName;
    if (! class_exists($fqcn) || ! is_subclass_of($fqcn, Tool::class)) {
        throw new RuntimeException("Pilot MCP tool [{$fqcn}] is not available.");
    }

    return $fqcn;
}

function onlineResourcesPilotToolsAvailable(): bool
{
    if (count(onlineResourcesPilotToolClasses()) !== 6) {
        return false;
    }

    $module = app(ModuleManifestRepository::class)->installedModule('OnlineResources');

    return $module !== null && $module->manifest->mcp !== [];
}

/**
 * @param  LaravelTestResponse<Symfony\Component\HttpFoundation\Response>  $response
 * @return array<array-key, mixed>
 */
function decodeOnlineResourcesMcpPayload(LaravelTestResponse $response): array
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

function mcpTextContent(mixed $value): string
{
    return is_string($value) ? $value : '';
}

beforeEach(function (): void {
    config([
        'activitylog.enabled' => false,
        'api.mcp.enabled' => true,
        'api.mcp.modules_enabled' => true,
        'api.mcp.write_enabled' => true,
        'api.mcp.excluded_modules' => ['StudentMedicalRecords'],
    ]);

    $this->pilotStatuses = storage_path('framework/testing/online-resources-pilot-'.bin2hex(random_bytes(6)).'.json');
    File::ensureDirectoryExists(dirname($this->pilotStatuses));
    /** @var array<string, bool> $statuses */
    $statuses = json_decode(File::get(base_path('modules_statuses.json')), true, 512, JSON_THROW_ON_ERROR);
    $statuses['OnlineResources'] = true;
    File::put($this->pilotStatuses, json_encode($statuses, JSON_THROW_ON_ERROR));

    config([
        'modules.scan.enabled' => true,
        'modules.statuses-file' => $this->pilotStatuses,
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
        'site_name' => 'OnlineResources Pilot School',
    ]);

    Http::preventStrayRequests();
    Http::fake(['https://api.github.com/repos/yukazakiri/*' => Http::response([])]);
});

afterEach(function (): void {
    File::delete([$this->pilotStatuses, $this->pilotStatuses.'.lock']);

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

it('discovers OnlineResources pilot tools behind ToolSearch and passes module MCP validation', function (): void {
    if (! onlineResourcesPilotToolsAvailable()) {
        $this->markTestSkipped('koakademy/online-resources pilot MCP tools are not installed in vendor yet.');
    }

    $registry = app(ModuleMcpRegistry::class);
    $registeredTools = $registry->tools();

    foreach (onlineResourcesPilotToolClasses() as $toolClass) {
        expect($registeredTools)->toContain($toolClass);
    }

    $validationErrors = $registry->validateModules(
        app(ModuleManifestRepository::class)->installed(),
        KoAkademyServer::coreTools(),
        KoAkademyServer::coreResources(),
        KoAkademyServer::corePrompts(),
    );
    expect($validationErrors)->toBe([])
        ->and(implode("\n", $registry->activeInstructions()))->toContain('OnlineResources');

    $school = School::factory()->create(['name' => 'Pilot University', 'code' => 'PILOT']);
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $admin->givePermissionTo(['online-resources.view', 'online-resources.manage', 'online-resources.export-qr']);
    $token = $admin->createToken('Pilot Admin', ['mcp:read', 'mcp:write'])->plainTextToken;

    $searchResponse = $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'search_tools',
                'arguments' => ['query' => 'online-resources'],
            ],
        ])
        ->assertOk();

    /** @var array<string, mixed> $searchPayload */
    $searchPayload = json_decode(mcpTextContent($searchResponse->json('result.content.0.text')), true, 512, JSON_THROW_ON_ERROR);
    /** @var list<array<string, mixed>> $foundTools */
    $foundTools = is_array($searchPayload['tools'] ?? null) ? $searchPayload['tools'] : [];
    $foundNames = collect($foundTools)->pluck('name')->all();

    expect($searchPayload['ok'] ?? false)->toBeTrue()
        ->and($foundNames)->toContain(
            'online-resources-list-hubs-tool',
            'online-resources-manage-category-tool',
            'online-resources-manage-link-tool',
            'online-resources-export-qr-tool',
            'online-resources-browse-tool',
        )
        ->and($foundNames)->not->toContain('online-resources-manage-class-links-tool');
});

it('enforces persona isolation across Admin, Faculty, and Student and records mcp_audit_logs.module_name', function (): void {
    if (! onlineResourcesPilotToolsAvailable()) {
        $this->markTestSkipped('koakademy/online-resources pilot MCP tools are not installed in vendor yet.');
    }

    $school = School::factory()->create(['name' => 'Persona Academy', 'code' => 'PERS']);
    $otherSchool = School::factory()->create(['name' => 'Other Academy', 'code' => 'OTHR']);
    $resourceService = app(OnlineResourceService::class);

    $schoolCat = $resourceService->createCategory($school, [
        'name' => 'Campus Portals',
        'visibility' => OnlineResourceVisibility::Public->value,
    ]);
    $resourceService->createLink($schoolCat, [
        'title' => 'Student Portal',
        'url' => 'https://portal.persona.edu',
    ]);

    $otherCat = $resourceService->createCategory($otherSchool, [
        'name' => 'Other School Only',
        'visibility' => OnlineResourceVisibility::Public->value,
    ]);
    $resourceService->createLink($otherCat, [
        'title' => 'Secret Other Link',
        'url' => 'https://other.edu',
    ]);

    // Enrolled vs non-enrolled class in the same school
    $faculty = Faculty::factory()->create(['school_id' => $school->id, 'email' => 'prof@persona.edu']);
    $enrolledClass = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $faculty->id,
        'subject_code' => 'CS101',
        'section' => 'A',
    ]);
    $otherClass = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $faculty->id,
        'subject_code' => 'CS202',
        'section' => 'B',
    ]);

    $enrolledCat = $resourceService->createCategory($enrolledClass, [
        'name' => 'CS101 Handouts',
        'visibility' => OnlineResourceVisibility::EnrolledOnly->value,
    ]);
    $resourceService->createLink($enrolledCat, [
        'title' => 'Week 1 Slides',
        'url' => 'https://slides.persona.edu/cs101',
    ]);

    $hiddenClassCat = $resourceService->createCategory($otherClass, [
        'name' => 'CS202 Private',
        'visibility' => OnlineResourceVisibility::EnrolledOnly->value,
    ]);
    $resourceService->createLink($hiddenClassCat, [
        'title' => 'CS202 Exam',
        'url' => 'https://slides.persona.edu/cs202',
    ]);

    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
        'email' => 'stu@persona.edu',
    ]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $studentUser->id,
        'email' => 'stu@persona.edu',
    ]);
    ClassEnrollment::query()->create([
        'student_id' => $student->id,
        'class_id' => $enrolledClass->id,
        'school_id' => $school->id,
    ]);
    $studentToken = $studentUser->createToken('Student Read', ['mcp:read'])->plainTextToken;

    // Student can browse school + enrolled class resources
    $browseRes = $this->withToken($studentToken)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 10,
            'method' => 'tools/call',
            'params' => [
                'name' => 'execute_tools',
                'arguments' => [
                    'calls' => [
                        ['name' => 'online-resources-browse-tool', 'arguments' => []],
                    ],
                ],
            ],
        ])
        ->assertOk();

    $browseJson = decodeOnlineResourcesMcpPayload($browseRes);
    /** @var array<string, mixed> $browsePayload */
    $browsePayload = json_decode(mcpTextContent(data_get($browseJson, 'result.content.0.text')), true, 512, JSON_THROW_ON_ERROR);
    /** @var array<string, mixed> $browseStructured */
    $browseStructured = is_array(data_get($browsePayload, 'results.0.structuredContent'))
        ? data_get($browsePayload, 'results.0.structuredContent')
        : [];
    /** @var list<array<string, mixed>> $schoolCategories */
    $schoolCategories = is_array($browseStructured['school_categories'] ?? null) ? $browseStructured['school_categories'] : [];
    /** @var list<array<string, mixed>> $classGroups */
    $classGroups = is_array($browseStructured['class_groups'] ?? null) ? $browseStructured['class_groups'] : [];

    expect($browsePayload['ok'] ?? false)->toBeTrue()
        ->and($browseStructured['school_id'] ?? null)->toBe($school->id)
        ->and($browseStructured['persona'] ?? null)->toBe('student')
        ->and(collect($schoolCategories)->pluck('name')->all())->toBe(['Campus Portals'])
        ->and(collect($classGroups)->pluck('class_id')->all())->toBe([$enrolledClass->id]);

    $auditAfterBrowse = McpAuditLog::query()->latest('id')->first();
    expect($auditAfterBrowse?->module_name)->toBe('OnlineResources')
        ->and($auditAfterBrowse?->status)->toBe('ok');

    // Student is denied admin hubs tool (and audit log records module_name + denied)
    Auth::forgetGuards();
    $studentDeniedAdmin = $this->withToken($studentToken)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 11,
            'method' => 'tools/call',
            'params' => [
                'name' => 'online-resources-list-hubs-tool',
                'arguments' => [],
            ],
        ])
        ->assertOk();

    expect($studentDeniedAdmin->json('result.isError'))->toBeTrue()
        ->and(mcpTextContent($studentDeniedAdmin->json('result.content.0.text')))->toContain('You are not authorized to access this tool.');

    $auditAfterDeny = McpAuditLog::query()->latest('id')->first();
    expect($auditAfterDeny?->module_name)->toBe('OnlineResources')
        ->and($auditAfterDeny?->status)->toBe('denied');

    // Student is denied faculty class links tool
    Auth::forgetGuards();
    $studentDeniedFaculty = $this->withToken($studentToken)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 12,
            'method' => 'tools/call',
            'params' => [
                'name' => 'online-resources-manage-class-links-tool',
                'arguments' => ['action' => 'list', 'class_id' => $enrolledClass->id],
            ],
        ])
        ->assertOk();

    expect($studentDeniedFaculty->json('result.isError'))->toBeTrue()
        ->and(mcpTextContent($studentDeniedFaculty->json('result.content.0.text')))->toContain('You are not authorized to access this tool.');

    // Admin without online-resources.manage / export-qr cannot mutate or export QR
    Auth::forgetGuards();
    $viewOnlyAdmin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $viewOnlyAdmin->givePermissionTo('online-resources.view');
    $viewOnlyToken = $viewOnlyAdmin->createToken('View Only Admin', ['mcp:read', 'mcp:write'])->plainTextToken;

    $adminDeniedManage = $this->withToken($viewOnlyToken)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 13,
            'method' => 'tools/call',
            'params' => [
                'name' => 'online-resources-manage-category-tool',
                'arguments' => ['action' => 'create', 'name' => 'Unauthorized Cat'],
            ],
        ])
        ->assertOk();
    expect($adminDeniedManage->json('result.isError'))->toBeTrue();

    Auth::forgetGuards();
    $adminDeniedQr = $this->withToken($viewOnlyToken)
        ->withHeader('X-KoAkademy-School', (string) $school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 14,
            'method' => 'tools/call',
            'params' => [
                'name' => 'online-resources-export-qr-tool',
                'arguments' => ['target_type' => 'hub'],
            ],
        ])
        ->assertOk();
    expect($adminDeniedQr->json('result.isError'))->toBeTrue();
});

it('enforces school isolation, safe URLs, destination category_id guard, and QR export metadata for Admin tools', function (): void {
    if (! onlineResourcesPilotToolsAvailable()) {
        $this->markTestSkipped('koakademy/online-resources pilot MCP tools are not installed in vendor yet.');
    }

    $manageCategoryTool = onlineResourcesPilotToolClass('OnlineResourcesManageCategoryTool');
    $manageLinkTool = onlineResourcesPilotToolClass('OnlineResourcesManageLinkTool');
    $exportQrTool = onlineResourcesPilotToolClass('OnlineResourcesExportQrTool');

    $schoolA = School::factory()->create(['name' => 'Alpha School', 'code' => 'ALPHA']);
    $schoolB = School::factory()->create(['name' => 'Beta School', 'code' => 'BETA']);

    $resourceService = app(OnlineResourceService::class);
    $schoolBCat = $resourceService->createCategory($schoolB, ['name' => 'Beta Category']);
    $schoolBLink = $resourceService->createLink($schoolBCat, [
        'title' => 'Beta Link',
        'url' => 'https://beta.example.edu',
    ]);

    $facultyA = Faculty::factory()->create(['school_id' => $schoolA->id]);
    $classA = Classes::factory()->create(['school_id' => $schoolA->id, 'faculty_id' => $facultyA->id]);
    $classACat = $resourceService->createCategory($classA, ['name' => 'Class Only Category']);

    $adminA = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $schoolA->id]);
    $adminA->givePermissionTo(['online-resources.view', 'online-resources.manage', 'online-resources.export-qr']);
    $tokenA = $adminA->createToken('Alpha Admin', ['mcp:read', 'mcp:write'])->plainTextToken;
    app(TenantContext::class)->setCurrentSchool($schoolA);

    // 1. Create category in School A
    KoAkademyServer::actingAs($adminA)
        ->tool($manageCategoryTool, [
            'action' => 'create',
            'name' => 'Library Links',
            'visibility' => 'public',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('success', true)
            ->where('school_id', $schoolA->id)
            ->where('category.name', 'Library Links')
            ->etc());

    $catA = OnlineResourceCategory::withoutSchoolScope()
        ->where('school_id', $schoolA->id)
        ->forOwner('school', $schoolA->id)
        ->where('name', 'Library Links')
        ->firstOrFail();

    // 2. Reject unsafe URL on link creation
    KoAkademyServer::actingAs($adminA)
        ->tool($manageLinkTool, [
            'action' => 'create',
            'category_id' => $catA->id,
            'title' => 'XSS Link',
            'url' => 'javascript:alert(1)',
        ])
        ->assertHasErrors(['valid http:// or https://']);

    // 3. Create valid link in School A
    KoAkademyServer::actingAs($adminA)
        ->tool($manageLinkTool, [
            'action' => 'create',
            'category_id' => $catA->id,
            'title' => 'OPAC Search',
            'url' => 'https://library.alpha.edu/search',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('success', true)
            ->where('school_id', $schoolA->id)
            ->where('link.title', 'OPAC Search')
            ->etc());

    $linkA = OnlineResourceLink::withoutSchoolScope()
        ->where('category_id', $catA->id)
        ->firstOrFail();

    // 4. Cross-tenant destination category_id guard on update (School B category and Class category rejected)
    KoAkademyServer::actingAs($adminA)
        ->tool($manageLinkTool, [
            'action' => 'update',
            'link_id' => $linkA->id,
            'category_id' => $schoolBCat->id,
        ])
        ->assertHasErrors();

    KoAkademyServer::actingAs($adminA)
        ->tool($manageLinkTool, [
            'action' => 'update',
            'link_id' => $linkA->id,
            'category_id' => $classACat->id,
        ])
        ->assertHasErrors();

    expect($linkA->fresh()?->category_id)->toBe($catA->id);

    // 5. Cross-school category/link update & delete rejected
    KoAkademyServer::actingAs($adminA)
        ->tool($manageCategoryTool, [
            'action' => 'update',
            'category_id' => $schoolBCat->id,
            'name' => 'Hijacked',
        ])
        ->assertHasErrors();

    KoAkademyServer::actingAs($adminA)
        ->tool($manageLinkTool, [
            'action' => 'delete',
            'link_id' => $schoolBLink->id,
        ])
        ->assertHasErrors();

    // 6. List hubs & export QR metadata + inline SVG
    Auth::forgetGuards();
    $listRes = $this->withToken($tokenA)
        ->withHeader('X-KoAkademy-School', (string) $schoolA->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 20,
            'method' => 'tools/call',
            'params' => [
                'name' => 'online-resources-list-hubs-tool',
                'arguments' => ['include_links' => true],
            ],
        ])
        ->assertOk();

    $listJson = decodeOnlineResourcesMcpPayload($listRes);
    /** @var array<string, mixed> $listStructured */
    $listStructured = is_array(data_get($listJson, 'result.structuredContent')) ? data_get($listJson, 'result.structuredContent') : [];
    expect(data_get($listJson, 'result.isError'))->not->toBeTrue(mcpTextContent(data_get($listJson, 'result.content.0.text')))
        ->and($listStructured['school_id'] ?? null)->toBe($schoolA->id)
        ->and($listStructured['count'] ?? null)->toBe(1)
        ->and(data_get($listStructured, 'categories.0.links_count'))->toBe(1);

    Auth::forgetGuards();
    KoAkademyServer::actingAs($adminA)
        ->tool($exportQrTool, [
            'target_type' => 'category',
            'target_id' => $catA->id,
            'include_svg' => true,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('school_id', $schoolA->id)
            ->where('target_type', 'category')
            ->where('target_id', $catA->id)
            ->where('short_code', $catA->short_code)
            ->where('svg', fn (string $svg): bool => str_contains($svg, '<svg'))
            ->etc());

    KoAkademyServer::actingAs($adminA)
        ->tool($exportQrTool, [
            'target_type' => 'link',
            'target_id' => $linkA->id,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('school_id', $schoolA->id)
            ->where('target_type', 'link')
            ->where('target_id', $linkA->id)
            ->where('short_code', $linkA->short_code)
            ->etc());

    // Cross-school QR export rejected
    KoAkademyServer::actingAs($adminA)
        ->tool($exportQrTool, [
            'target_type' => 'category',
            'target_id' => $schoolBCat->id,
        ])
        ->assertHasErrors();
});

it('enforces faculty owned-class isolation, read vs write tokens, and class category_id update guards', function (): void {
    if (! onlineResourcesPilotToolsAvailable()) {
        $this->markTestSkipped('koakademy/online-resources pilot MCP tools are not installed in vendor yet.');
    }

    $manageClassLinksTool = onlineResourcesPilotToolClass('OnlineResourcesManageClassLinksTool');

    $schoolA = School::factory()->create(['name' => 'Faculty Alpha', 'code' => 'FA']);
    $schoolB = School::factory()->create(['name' => 'Faculty Beta', 'code' => 'FB']);

    $facultyA = Faculty::factory()->create(['school_id' => $schoolA->id, 'email' => 'fac.a@alpha.edu']);
    $facultyB = Faculty::factory()->create(['school_id' => $schoolA->id, 'email' => 'fac.b@alpha.edu']);

    $userA = User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $schoolA->id,
        'email' => 'fac.a@alpha.edu',
        'record_id' => $facultyA->id,
    ]);

    $classA1 = Classes::factory()->create(['school_id' => $schoolA->id, 'faculty_id' => $facultyA->id, 'subject_code' => 'MATH101', 'section' => 'A']);
    $classA2 = Classes::factory()->create(['school_id' => $schoolA->id, 'faculty_id' => $facultyB->id, 'subject_code' => 'MATH202', 'section' => 'B']);
    $classB1 = Classes::factory()->create(['school_id' => $schoolB->id, 'faculty_id' => $facultyA->id, 'subject_code' => 'MATH303', 'section' => 'C']);

    $resourceService = app(OnlineResourceService::class);
    $schoolACat = $resourceService->createCategory($schoolA, ['name' => 'School Resources']);
    $classA2Cat = $resourceService->createCategory($classA2, ['name' => 'Other Faculty Cat']);

    app(TenantContext::class)->setCurrentSchool($schoolA);

    // Read-only faculty token can list own class but cannot mutate
    $readToken = $userA->createToken('Faculty Read', ['mcp:read'])->accessToken;
    $userA->withAccessToken($readToken);

    KoAkademyServer::actingAs($userA)
        ->tool($manageClassLinksTool, [
            'action' => 'list',
            'class_id' => $classA1->id,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('school_id', $schoolA->id)
            ->where('class_id', $classA1->id)
            ->etc());

    KoAkademyServer::actingAs($userA)
        ->tool($manageClassLinksTool, [
            'action' => 'create',
            'class_id' => $classA1->id,
            'target' => 'category',
            'name' => 'Should Fail Read Token',
        ])
        ->assertHasErrors(['mcp:write']);

    // Read+Write faculty token can create class category & link in classA1
    $writeToken = $userA->createToken('Faculty Write', ['mcp:read', 'mcp:write'])->accessToken;
    $userA->withAccessToken($writeToken);

    KoAkademyServer::actingAs($userA)
        ->tool($manageClassLinksTool, [
            'action' => 'create',
            'class_id' => $classA1->id,
            'target' => 'category',
            'name' => 'Syllabus & Videos',
            'visibility' => 'enrolled_only',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('success', true)
            ->where('class_id', $classA1->id)
            ->where('category.name', 'Syllabus & Videos')
            ->etc());

    $classA1Cat = OnlineResourceCategory::withoutSchoolScope()
        ->forOwner('class', $classA1->id)
        ->firstOrFail();

    KoAkademyServer::actingAs($userA)
        ->tool($manageClassLinksTool, [
            'action' => 'create',
            'class_id' => $classA1->id,
            'target' => 'link',
            'category_id' => $classA1Cat->id,
            'title' => 'Course Syllabus PDF',
            'url' => 'https://docs.alpha.edu/math101',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('success', true)
            ->where('link.title', 'Course Syllabus PDF')
            ->etc());

    $classA1Link = OnlineResourceLink::withoutSchoolScope()
        ->where('category_id', $classA1Cat->id)
        ->firstOrFail();

    // Destination category_id guard: cannot move link to another faculty's class category or school category
    KoAkademyServer::actingAs($userA)
        ->tool($manageClassLinksTool, [
            'action' => 'update',
            'class_id' => $classA1->id,
            'target' => 'link',
            'link_id' => $classA1Link->id,
            'category_id' => $classA2Cat->id,
        ])
        ->assertHasErrors();

    KoAkademyServer::actingAs($userA)
        ->tool($manageClassLinksTool, [
            'action' => 'update',
            'class_id' => $classA1->id,
            'target' => 'link',
            'link_id' => $classA1Link->id,
            'category_id' => $schoolACat->id,
        ])
        ->assertHasErrors();

    expect($classA1Link->fresh()?->category_id)->toBe($classA1Cat->id);

    // Cannot access another faculty's class in the same school or a class in another school
    KoAkademyServer::actingAs($userA)
        ->tool($manageClassLinksTool, [
            'action' => 'list',
            'class_id' => $classA2->id,
        ])
        ->assertHasErrors(['assigned to you']);

    KoAkademyServer::actingAs($userA)
        ->tool($manageClassLinksTool, [
            'action' => 'list',
            'class_id' => $classB1->id,
        ])
        ->assertHasErrors();
});
