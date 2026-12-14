<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Mcp\McpOAuth;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\Admin\QueryAuditLogsTool;
use App\Mcp\Tools\Analytics\GetCampusAnalyticsTool;
use App\Mcp\Tools\Analytics\GetFinanceAnalyticsReportTool;
use App\Mcp\Tools\Faculty\GetMyAssignedClassesTool;
use App\Mcp\Tools\GetSchoolMetricsTool;
use App\Mcp\Tools\ManageStudentTool;
use App\Mcp\Tools\Student\GetStudentDashboardSummaryTool;
use App\Models\Department;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\TenantContext;
use Database\Seeders\RolesSeeder;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    config(['activitylog.enabled' => false, 'api.mcp.enabled' => true, 'api.mcp.write_enabled' => true]);

    $this->seed(RolesSeeder::class);

    GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'Role Matrix School',
    ]);

    $this->school = School::factory()->create();
    $this->deptA = Department::factory()->create(['school_id' => $this->school->id, 'code' => 'CS']);
    $this->deptB = Department::factory()->create(['school_id' => $this->school->id, 'code' => 'BA']);

    app(TenantContext::class)->setCurrentSchool($this->school);
});

it('enforces exact least-privilege permissions across seeded roles without substring leaks', function (): void {
    $cashierPerms = Role::findByName(UserRole::Cashier->value, 'web')->permissions->pluck('name');
    expect($cashierPerms->contains('View:Cashier'))->toBeTrue()
        ->and($cashierPerms->contains('Delete:Student'))->toBeFalse()
        ->and($cashierPerms->contains('Delete:User'))->toBeFalse()
        ->and($cashierPerms->contains('Update:Student'))->toBeFalse();

    $deanPerms = Role::findByName(UserRole::Dean->value, 'web')->permissions->pluck('name');
    expect($deanPerms->contains('ViewAny:Student'))->toBeTrue()
        ->and($deanPerms->contains('Delete:Student'))->toBeFalse()
        ->and($deanPerms->contains('View:Cashier'))->toBeFalse();

    $deptHeadPerms = Role::findByName(UserRole::DepartmentHead->value, 'web')->permissions->pluck('name');
    expect($deptHeadPerms->contains('ViewAny:Classes'))->toBeTrue()
        ->and($deptHeadPerms->contains('Delete:Student'))->toBeFalse()
        ->and($deptHeadPerms->contains('View:Cashier'))->toBeFalse()
        ->and($deptHeadPerms->contains('Delete:User'))->toBeFalse();

    $registrarPerms = Role::findByName(UserRole::Registrar->value, 'web')->permissions->pluck('name');
    expect($registrarPerms->contains('ViewAny:StudentEnrollment'))->toBeTrue()
        ->and($registrarPerms->contains('Manage:GradeRelease'))->toBeTrue()
        ->and($registrarPerms->contains('View:Cashier'))->toBeFalse()
        ->and($registrarPerms->contains('ViewAny:User'))->toBeFalse();

    $guidancePerms = Role::findByName(UserRole::GuidanceCounselor->value, 'web')->permissions->pluck('name');
    expect($guidancePerms->contains('ViewAny:Student'))->toBeTrue()
        ->and($guidancePerms->contains('Delete:Student'))->toBeFalse()
        ->and($guidancePerms->contains('View:Cashier'))->toBeFalse();

    $facultyPerms = Role::findByName(UserRole::Instructor->value, 'web')->permissions->pluck('name');
    expect($facultyPerms->contains('Delete:Student'))->toBeFalse()
        ->and($facultyPerms->contains('View:Cashier'))->toBeFalse()
        ->and($facultyPerms->contains('Create:Room'))->toBeFalse();
});

it('enforces persona tool visibility and access boundaries across all 16 representative roles', function (): void {
    $matrix = [
        [UserRole::SuperAdmin, true, true, true, true],
        [UserRole::Admin, true, true, true, true],
        [UserRole::Registrar, true, false, false, true],
        [UserRole::AssistantRegistrar, true, false, false, true],
        [UserRole::Dean, true, false, false, true],
        [UserRole::DepartmentHead, true, false, false, true],
        [UserRole::ProgramChair, true, false, false, true],
        [UserRole::Cashier, true, true, false, true],
        [UserRole::AccountingOfficer, true, true, false, true],
        [UserRole::BursarOfficer, true, true, false, true],
        [UserRole::GuidanceCounselor, true, false, false, true],
        [UserRole::Librarian, true, false, false, true],
        [UserRole::Instructor, false, false, false, true],
        [UserRole::Student, false, false, false, false],
        [UserRole::SecurityGuard, false, false, false, false],
        [UserRole::User, false, false, false, false],
    ];

    foreach ($matrix as [$role, $isAdmin, $canFinance, $canAudit, $canWrite]) {
        $user = User::factory()->create([
            'role' => $role,
            'school_id' => $this->school->id,
            'department_id' => in_array($role, [UserRole::DepartmentHead, UserRole::ProgramChair], true) ? $this->deptA->id : null,
        ]);
        if (Role::where('name', $role->value)->where('guard_name', 'web')->exists()) {
            $user->assignRole($role->value);
        }

        expect($user->isMcpAdmin())->toBe($isAdmin, "isMcpAdmin mismatch for {$role->value}");
        expect(McpOAuth::userMayWrite($user))->toBe($canWrite, "userMayWrite mismatch for {$role->value}");

        $abilities = $canWrite ? ['mcp:read', 'mcp:write'] : ['mcp:read'];
        $token = $user->createToken('Matrix Token '.$role->value, $abilities);
        $user->withAccessToken($token->accessToken);

        $metricsRes = KoAkademyServer::actingAs($user)->tool(GetSchoolMetricsTool::class, []);
        if ($isAdmin) {
            $metricsRes->assertOk();
        } else {
            $metricsRes->assertHasErrors();
        }

        $financeRes = KoAkademyServer::actingAs($user)->tool(GetFinanceAnalyticsReportTool::class, ['report' => 'revenue_breakdown']);
        if ($canFinance) {
            $financeRes->assertOk();
        } else {
            $financeRes->assertHasErrors();
        }

        $auditRes = KoAkademyServer::actingAs($user)->tool(QueryAuditLogsTool::class, ['source' => 'mcp']);
        if ($canAudit) {
            $auditRes->assertOk();
        } else {
            $auditRes->assertHasErrors();
        }
    }
});

it('pins department heads to their own department and blocks unauthorized student deletion and medical tools', function (): void {
    $deptHead = User::factory()->create([
        'role' => UserRole::DepartmentHead,
        'school_id' => $this->school->id,
        'department_id' => $this->deptA->id,
    ]);
    $deptHead->assignRole(UserRole::DepartmentHead->value);
    $deptHead->createToken('DeptHead', ['mcp:read', 'mcp:write']);

    // Allowed on own department
    KoAkademyServer::actingAs($deptHead)
        ->tool(GetCampusAnalyticsTool::class, ['category' => 'overview', 'department_id' => $this->deptA->id])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('department_id', $this->deptA->id)->etc());

    // Blocked on another department
    KoAkademyServer::actingAs($deptHead)
        ->tool(GetCampusAnalyticsTool::class, ['category' => 'overview', 'department_id' => $this->deptB->id])
        ->assertHasErrors(['assigned department']);

    // Blocked from soft-deleting a student
    $student = Student::factory()->create(['school_id' => $this->school->id]);
    KoAkademyServer::actingAs($deptHead)
        ->tool(ManageStudentTool::class, ['action' => 'soft_delete', 'student_id' => (string) $student->id, 'confirm' => true])
        ->assertHasErrors();

    // Ensure zero medical-record tools are registered anywhere on KoAkademyServer
    $serverTools = (new ReflectionClass(KoAkademyServer::class))->getDefaultProperties()['tools'] ?? [];
    expect($serverTools)->not->toBeEmpty();
    foreach ($serverTools as $toolClass) {
        expect(mb_strtolower((string) $toolClass))->not->toContain('medical');
    }

    $superAdmin = User::factory()->create(['role' => UserRole::SuperAdmin, 'school_id' => $this->school->id]);
    $superToken = $superAdmin->createToken('Super Inspect', ['mcp:read', 'mcp:write'])->plainTextToken;
    $listed = $this->withToken($superToken)->postJson('/mcp/koakademy', [
        'jsonrpc' => '2.0',
        'id' => 99,
        'method' => 'tools/list',
        'params' => [],
    ])->assertOk()->json('result.tools', []);
    expect($listed)->not->toBeEmpty();
    foreach ($listed as $toolDef) {
        expect(mb_strtolower((string) ($toolDef['name'] ?? '')))->not->toContain('medical');
    }

    // Ensure non-student/non-faculty admins don't see student/faculty-only tools in tools/list
    KoAkademyServer::actingAs($deptHead)
        ->tools()
        ->assertNotRegistered([
            GetMyAssignedClassesTool::class,
            GetStudentDashboardSummaryTool::class,
        ]);
});

it('redacts student equity for view-only roles, denies unsupported actions on hidden admin tools, and handles null prior role on role assignment', function (): void {
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'is_indigenous_person' => true,
        'indigenous_group' => 'Kankanaey',
        'family_income_bracket' => 'below_250k',
    ]);

    // Cashier has View:Student only (no Update:Student) -> equity must be redacted
    $cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $this->school->id]);
    $cashier->assignRole(UserRole::Cashier->value);
    $cashierToken = $cashier->createToken('Cashier Read', ['mcp:read']);
    $cashier->withAccessToken($cashierToken->accessToken);

    KoAkademyServer::actingAs($cashier)
        ->tool(ManageStudentTool::class, ['action' => 'get', 'student_id' => (string) $student->id])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('found', true)
            ->where('equity_redacted', true)
            ->missing('equity')
            ->etc());

    // Student calling an admin tool with a bogus action must receive an authorization error, not "Unsupported action"
    $studentUser = User::factory()->create(['role' => UserRole::Student, 'school_id' => $this->school->id]);
    $studentToken = $studentUser->createToken('Student Read', ['mcp:read']);
    $studentUser->withAccessToken($studentToken->accessToken);

    KoAkademyServer::actingAs($studentUser)
        ->tool(App\Mcp\Tools\Admin\ResolveScheduleConflictTool::class, ['action' => 'bogus_action'])
        ->assertHasErrors();

    KoAkademyServer::actingAs($studentUser)
        ->tool(App\Mcp\Tools\Admin\ManageStudentDocumentReviewTool::class, ['action' => 'bogus_action'])
        ->assertHasErrors();

    // UserSystemRoleService::assign() must not crash if a legacy user has a null prior role
    $legacyUser = User::factory()->create(['role' => UserRole::User, 'school_id' => $this->school->id]);
    $legacyUser->setRawAttributes(array_replace($legacyUser->getAttributes(), ['role' => null]), true);
    app(App\Services\UserSystemRoleService::class)->assign($legacyUser, UserRole::Student);
    expect($legacyUser->fresh()->role)->toBe(UserRole::Student);
});

it('registers zero tools, resources, or prompts for suspended users across admin, super_admin, faculty, and student personas', function (): void {
    $serverDefaults = (new ReflectionClass(KoAkademyServer::class))->getDefaultProperties();
    $allServerTools = $serverDefaults['tools'] ?? [];
    $allServerResources = $serverDefaults['resources'] ?? [];
    $allServerPrompts = $serverDefaults['prompts'] ?? [];
    expect($allServerTools)->not->toBeEmpty()
        ->and($allServerResources)->not->toBeEmpty()
        ->and($allServerPrompts)->not->toBeEmpty();

    $suspendedAdmin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
        'suspended_at' => now(),
    ]);
    $suspendedAdmin->assignRole(UserRole::Admin->value);

    $suspendedSuperAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $this->school->id,
        'suspended_at' => now(),
    ]);
    $suspendedSuperAdmin->assignRole(UserRole::SuperAdmin->value);

    $suspendedFaculty = User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $this->school->id,
        'suspended_at' => now(),
    ]);
    $suspendedFaculty->assignRole(UserRole::Instructor->value);

    $suspendedStudent = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'suspended_at' => now(),
    ]);

    foreach ([$suspendedAdmin, $suspendedSuperAdmin, $suspendedFaculty, $suspendedStudent] as $suspendedUser) {
        KoAkademyServer::actingAs($suspendedUser)
            ->tools()
            ->assertNotRegistered($allServerTools);

        KoAkademyServer::actingAs($suspendedUser)
            ->resources()
            ->assertNotRegistered($allServerResources);

        KoAkademyServer::actingAs($suspendedUser)
            ->prompts()
            ->assertNotRegistered($allServerPrompts);
    }
});
