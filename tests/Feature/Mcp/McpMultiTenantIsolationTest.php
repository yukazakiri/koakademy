<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\Admin\ManageHelpTicketTool;
use App\Mcp\Tools\Admin\ManageStudentHoldsTool;
use App\Mcp\Tools\Analytics\GetCampusAnalyticsTool;
use App\Mcp\Tools\Analytics\GetFinanceAnalyticsReportTool;
use App\Mcp\Tools\GetEnrollmentStatusTool;
use App\Mcp\Tools\GetSchoolDetailsTool;
use App\Mcp\Tools\GetStudentProfileTool;
use App\Mcp\Tools\ManageRoomTool;
use App\Mcp\Tools\ManageStudentTool;
use App\Mcp\Tools\SearchStudentsTool;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\HelpTicket;
use App\Models\Room;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTuition;
use App\Models\User;
use App\Services\TenantContext;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    config(['activitylog.enabled' => false, 'api.mcp.enabled' => true, 'api.mcp.write_enabled' => true]);

    GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'Tenant Test',
    ]);

    foreach ([
        'ViewAny:Student', 'View:Student', 'Create:Student', 'Update:Student', 'Delete:Student',
        'ViewAny:StudentEnrollment', 'View:StudentEnrollment', 'Update:StudentEnrollment',
        'View:Room', 'Create:Room', 'Update:Room',
        'View:Cashier', 'view_tuition_fees', 'view_payments',
    ] as $perm) {
        Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }

    $this->schoolA = School::factory()->create(['name' => 'School Alpha', 'code' => 'ALPHA']);
    $this->schoolB = School::factory()->create(['name' => 'School Beta', 'code' => 'BETA']);

    $this->adminA = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->schoolA->id,
    ]);
    $this->adminA->givePermissionTo([
        'ViewAny:Student', 'View:Student', 'Create:Student', 'Update:Student', 'Delete:Student',
        'ViewAny:StudentEnrollment', 'View:StudentEnrollment', 'Update:StudentEnrollment',
        'View:Room', 'Create:Room', 'Update:Room',
        'View:Cashier', 'view_tuition_fees', 'view_payments',
    ]);
    $this->adminA->createToken('Admin A', ['mcp:read', 'mcp:write']);

    app(TenantContext::class)->setCurrentSchool($this->schoolA);
});

it('strictly isolates students, enrollments, rooms, holds, and tickets across schools', function (): void {
    $courseB = Course::factory()->create(['school_id' => $this->schoolB->id, 'code' => 'BETA-CS']);
    $studentB = Student::factory()->create([
        'school_id' => $this->schoolB->id,
        'institution_id' => $this->schoolB->id,
        'course_id' => $courseB->id,
        'first_name' => 'SecretBeta',
        'last_name' => 'Learner',
        'lrn' => '999888777666',
        'email' => 'secret-beta@example.test',
    ]);
    $enrollmentB = StudentEnrollment::factory()->create([
        'school_id' => $this->schoolB->id,
        'student_id' => $studentB->id,
        'course_id' => $courseB->id,
        'school_year' => now()->year.' - '.(now()->year + 1),
        'semester' => 1,
    ]);
    $roomB = Room::query()->create(['school_id' => $this->schoolB->id, 'name' => 'Beta Lab', 'is_active' => true]);
    $holdB = StudentHold::query()->create([
        'student_id' => $studentB->id,
        'office' => 'registrar',
        'hold_type' => 'balance',
        'severity' => 'blocking',
        'title' => 'Beta Hold',
        'reason' => 'Beta balance',
        'status' => StudentHold::StatusActive,
        'placed_at' => now(),
    ]);
    $userB = User::factory()->create(['role' => UserRole::Student, 'school_id' => $this->schoolB->id]);
    $ticketB = HelpTicket::query()->create([
        'user_id' => $userB->id,
        'subject' => 'Beta Secret Ticket',
        'type' => 'general',
        'priority' => 'high',
        'status' => 'open',
        'message' => 'Confidential beta issue',
    ]);

    // Search cannot leak School B students
    KoAkademyServer::actingAs($this->adminA)
        ->tool(SearchStudentsTool::class, ['query' => 'SecretBeta'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('count', 0)->etc());

    // Direct profile lookup by ID or LRN fails closed
    KoAkademyServer::actingAs($this->adminA)
        ->tool(GetStudentProfileTool::class, ['student_id' => $studentB->id])
        ->assertHasErrors();

    // ManageStudentTool cannot resolve School B student by LRN or email (OR-clause grouping check)
    KoAkademyServer::actingAs($this->adminA)
        ->tool(ManageStudentTool::class, ['action' => 'get', 'student_id' => '999888777666'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('found', false)->etc());

    // Enrollment lookup fails closed
    KoAkademyServer::actingAs($this->adminA)
        ->tool(GetEnrollmentStatusTool::class, ['enrollment_id' => $enrollmentB->id])
        ->assertHasErrors();

    // Room update across schools fails closed
    KoAkademyServer::actingAs($this->adminA)
        ->tool(ManageRoomTool::class, ['action' => 'update', 'room_id' => $roomB->id, 'name' => 'Hijacked'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('error', true)->etc());
    expect($roomB->fresh()->name)->toBe('Beta Lab');

    // Student hold release across schools fails closed
    KoAkademyServer::actingAs($this->adminA)
        ->tool(ManageStudentHoldsTool::class, [
            'action' => 'release',
            'hold_id' => $holdB->id,
            'idempotency_key' => 'cross-tenant-hold-1',
        ])
        ->assertHasErrors();
    expect($holdB->fresh()->status)->toBe(StudentHold::StatusActive);

    // Help ticket across schools fails closed
    KoAkademyServer::actingAs($this->adminA)
        ->tool(ManageHelpTicketTool::class, ['action' => 'get', 'ticket_id' => $ticketB->id])
        ->assertHasErrors();
});

it('excludes other school financial tuition records from analytics and finance reports', function (): void {
    $schoolYear = now()->year.' - '.(now()->year + 1);

    $studentA = Student::factory()->create(['school_id' => $this->schoolA->id, 'institution_id' => $this->schoolA->id]);
    $enrollmentA = StudentEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $studentA->id,
        'school_year' => $schoolYear,
        'semester' => 1,
    ]);
    StudentTuition::query()->create([
        'student_id' => $studentA->id,
        'enrollment_id' => $enrollmentA->id,
        'school_year' => $schoolYear,
        'semester' => 1,
        'academic_year' => 1,
        'total_tuition' => 10000,
        'overall_tuition' => 10000,
        'paid' => 2500,
        'total_balance' => 7500,
        'discount' => 0,
    ]);

    $studentB = Student::factory()->create(['school_id' => $this->schoolB->id, 'institution_id' => $this->schoolB->id]);
    $enrollmentB = StudentEnrollment::factory()->create([
        'school_id' => $this->schoolB->id,
        'student_id' => $studentB->id,
        'school_year' => $schoolYear,
        'semester' => 1,
    ]);
    StudentTuition::query()->create([
        'student_id' => $studentB->id,
        'enrollment_id' => $enrollmentB->id,
        'school_year' => $schoolYear,
        'semester' => 1,
        'academic_year' => 1,
        'total_tuition' => 99999,
        'overall_tuition' => 99999,
        'paid' => 0,
        'total_balance' => 99999,
        'discount' => 0,
    ]);

    KoAkademyServer::actingAs($this->adminA)
        ->tool(GetCampusAnalyticsTool::class, ['category' => 'finance', 'school_year' => $schoolYear, 'semester' => 1])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('records_in_scope', 1)
            ->where('assessed_tuition', 10000)
            ->etc());

    KoAkademyServer::actingAs($this->adminA)
        ->tool(GetFinanceAnalyticsReportTool::class, ['report' => 'outstanding_balances', 'school_year' => $schoolYear, 'semester' => 1])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('summary.total_students', 1)
            ->where('summary.total_collectible', 10000)
            ->etc());
});

it('fails closed when a non-super-admin has no school context and refuses unscoped super-admin mutations', function (): void {
    app(TenantContext::class)->clear();

    $homelessAdmin = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => null,
    ]);
    $homelessAdmin->createToken('Homeless', ['mcp:read']);

    KoAkademyServer::actingAs($homelessAdmin)
        ->tool(GetSchoolDetailsTool::class, [])
        ->assertHasErrors(['accessible school context']);

    $superAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => null,
    ]);
    $superAdmin->createToken('Super', ['mcp:read', 'mcp:write']);
    app(TenantContext::class)->clear();

    KoAkademyServer::actingAs($superAdmin)
        ->tool(ManageRoomTool::class, ['action' => 'create', 'name' => 'No School Room'])
        ->assertHasErrors(['explicit school selection']);
});
