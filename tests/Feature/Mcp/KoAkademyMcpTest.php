<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\AdvanceEnrollmentStepTool;
use App\Mcp\Tools\DropStudentSubjectEnrollmentTool;
use App\Mcp\Tools\EnrollStudentSubjectTool;
use App\Mcp\Tools\GetAvailableSubjectsTool;
use App\Mcp\Tools\GetCourseCurriculumTool;
use App\Mcp\Tools\GetEnrollmentAuditTrailTool;
use App\Mcp\Tools\GetEnrollmentStatusTool;
use App\Mcp\Tools\GetMyContextTool;
use App\Mcp\Tools\GetSchoolDetailsTool;
use App\Mcp\Tools\GetSchoolMetricsTool;
use App\Mcp\Tools\GetStatementOfAccountTool;
use App\Mcp\Tools\GetStudentFinancialSummaryTool;
use App\Mcp\Tools\GetStudentProfileTool;
use App\Mcp\Tools\GetStudentScheduleTool;
use App\Mcp\Tools\GetStudentSubjectEnrollmentsTool;
use App\Mcp\Tools\ListAcademicOfferingsTool;
use App\Mcp\Tools\ListPendingEnrollmentsTool;
use App\Mcp\Tools\ListStudentEnrollmentsTool;
use App\Mcp\Tools\SearchFacultyTool;
use App\Mcp\Tools\SearchStudentsTool;
use App\Mcp\Tools\TransferStudentSectionTool;
use App\Mcp\Tools\UpdateEnrollmentRemarksTool;
use App\Mcp\Tools\UpdateSubjectEnrollmentGradeTool;
use App\Mcp\Tools\VerifyEnrollmentRequirementTool;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Department;
use App\Models\EnrollmentRequirement;
use App\Models\EnrollmentWorkflowEvent;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\FeatureAccessService;
use App\Services\GeneralSettingsService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    config(['activitylog.enabled' => false]);
    config(['api.mcp.enabled' => true]);

    $this->school = School::factory()->create();

    $this->settings = GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'KoAkademy MCP Test School',
    ]);

    $this->staff = User::factory()->create([
        'role' => UserRole::AdministrativeAssistant,
        'school_id' => $this->school->id,
    ]);

    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);

    app(TenantContext::class)->setCurrentSchool($this->school);

    $permissions = [
        'ViewAny:Student',
        'View:Student',
        'ViewAny:StudentEnrollment',
        'View:StudentEnrollment',
        'Update:StudentEnrollment',
        'ViewAny:Course',
        'View:Course',
        'ViewAny:Classes',
        'View:Classes',
        'View:Cashier',
        'view_tuition_fees',
        'ViewAny:Faculty',
        'View:Faculty',
        'ViewAny:ClassSchedule',
        'Update:Student',
        'Update:Subject',
        'View:Subject',
        'Update:Classes',
        'View:Room',
        'Update:Room',
        'Create:Student',
        'Create:Subject',
        'Delete:Subject',
        'Create:Classes',
        'Delete:Classes',
        'Create:Room',
    ];

    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    Spatie\Permission\Models\Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
});

it('registers all core mcp tools on the server', function (): void {
    KoAkademyServer::tools()
        ->assertRegistered([
            GetMyContextTool::class,
            GetSchoolDetailsTool::class,
            GetSchoolMetricsTool::class,
            SearchStudentsTool::class,
            GetStudentProfileTool::class,
            GetStudentScheduleTool::class,
            SearchFacultyTool::class,
            ListStudentEnrollmentsTool::class,
            GetEnrollmentStatusTool::class,
            ListPendingEnrollmentsTool::class,
            GetEnrollmentAuditTrailTool::class,
            GetCourseCurriculumTool::class,
            GetAvailableSubjectsTool::class,
            GetStudentSubjectEnrollmentsTool::class,
            ListAcademicOfferingsTool::class,
            GetStatementOfAccountTool::class,
            GetStudentFinancialSummaryTool::class,
            AdvanceEnrollmentStepTool::class,
            VerifyEnrollmentRequirementTool::class,
            UpdateEnrollmentRemarksTool::class,
            EnrollStudentSubjectTool::class,
            UpdateSubjectEnrollmentGradeTool::class,
            DropStudentSubjectEnrollmentTool::class,
            TransferStudentSectionTool::class,
            App\Mcp\Tools\QueryTimetableScheduleTool::class,
            App\Mcp\Tools\ManageStudentTool::class,
            App\Mcp\Tools\ManageCurriculumSubjectTool::class,
            App\Mcp\Tools\ManageClassScheduleTool::class,
            App\Mcp\Tools\ManageRoomTool::class,
            App\Mcp\Tools\ManageEnrollmentTool::class,
            App\Mcp\Tools\ManageSubjectEnrollmentTool::class,
            App\Mcp\Tools\InvestigateStudentEnrollmentTool::class,
            App\Mcp\Tools\InvestigateStudentFinancesTool::class,
            App\Mcp\Tools\GetStudentChecklistTool::class,
        ]);
});

it('returns caller context and academic period for an authorized staff member', function (): void {
    $token = $this->staff->createToken('Staff Agent', ['mcp:read']);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(GetMyContextTool::class, []);

    $response->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('user.id', $this->staff->id)
                ->where('school.id', $this->school->id)
                ->where('school.name', $this->school->name)
                ->where('academic_period.semester', 1)
                ->where('mcp.token_name', 'Staff Agent')
                ->where('mcp.can_write', false)
                ->etc();
        });
});

it('rejects an mcp call when the token lacks mcp:read ability', function (): void {
    $this->staff->createToken('Legacy API Key', ['read']);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(GetMyContextTool::class, []);

    $response->assertHasErrors(['The API key does not have mcp:read access.']);
});

it('rejects wildcard tokens for mcp calls', function (): void {
    $this->staff->createToken('Wildcard API Key', ['*']);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(GetMyContextTool::class, []);

    $response->assertHasErrors(['The API key does not have mcp:read access.']);
});

it('searches students within the authorized school and enforces permissions', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'first_name' => 'Maria',
        'last_name' => 'Santos',
        'student_id' => 202601,
        'email' => 'maria.santos@student.koakademy.edu',
    ]);

    $otherSchool = School::factory()->create();
    Student::factory()->create([
        'school_id' => $otherSchool->id,
        'institution_id' => $otherSchool->id,
        'first_name' => 'Maria',
        'last_name' => 'Clara',
        'student_id' => 202602,
        'email' => 'maria.clara@other.koakademy.edu',
    ]);

    $unpermittedResponse = KoAkademyServer::actingAs($this->staff)
        ->tool(SearchStudentsTool::class, ['query' => 'Maria']);

    $unpermittedResponse->assertHasErrors(['You are not authorized to access this tool.']);

    $this->staff->givePermissionTo('ViewAny:Student');

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(SearchStudentsTool::class, ['query' => 'Maria']);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($student): void {
            $json->where('count', 1)
                ->where('total_matched', 1)
                ->where('students.0.id', $student->id)
                ->where('students.0.student_number', '202601')
                ->where('students.0.name', $student->full_name)
                // Direct contact details are withheld from MCP output.
                ->where('students.0', fn ($row): bool => ! array_key_exists('lrn', (array) $row))
                ->etc();
        });

    // Case-insensitive formatted name query
    $formatted = KoAkademyServer::actingAs($this->staff)
        ->tool(SearchStudentsTool::class, ['query' => 'SANTOS, MARIA']);
    $formatted->assertOk()
        ->assertStructuredContent(function ($json) use ($student): void {
            $json->where('count', 1)
                ->where('students.0.id', $student->id)
                ->etc();
        });

    // Batch queries support
    $batch = KoAkademyServer::actingAs($this->staff)
        ->tool(SearchStudentsTool::class, ['queries' => ['SANTOS, MARIA', 'SANTOS, UNKNOWNGIVEN', 'UNKNOWN PERSON']]);
    $batch->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('count', 3)
                ->where('found_count', 1)
                ->where('students.0.found', true)
                ->where('students.0.email', 'maria.santos@student.koakademy.edu')
                ->where('students.1.found', false)
                ->where('students.2.found', false)
                ->etc();
        });

    // Rejects oversized batch exceeding limit
    $oversizedBatch = KoAkademyServer::actingAs($this->staff)
        ->tool(SearchStudentsTool::class, ['queries' => array_fill(0, 151, 'SANTOS, MARIA')]);
    $oversizedBatch->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('error', true)
                ->where('limit', 150)
                ->where('count', 151)
                ->etc();
        });
});

it('lists a program cohort for the current term via MCP SearchStudentsTool', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);
    $this->staff->givePermissionTo('ViewAny:Student');

    $term = app(GeneralSettingsService::class)->getCurrentSchoolYearString();
    $semester = app(GeneralSettingsService::class)->getCurrentSemester();

    $bsit = Course::factory()->create(['code' => 'BSIT', 'title' => 'Information Technology']);
    $bscs = Course::factory()->create(['code' => 'BSCS', 'title' => 'Computer Science']);

    $bsitStudent = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $bsit->id,
        'first_name' => 'Juan',
        'last_name' => 'Dela Cruz',
    ]);

    $bscsStudent = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $bscs->id,
        'first_name' => 'Maria',
        'last_name' => 'Santos',
    ]);

    foreach ([$bsitStudent, $bscsStudent] as $student) {
        StudentEnrollment::factory()->create([
            'student_id' => (string) $student->id,
            'course_id' => $student->course_id,
            'school_year' => $term,
            'semester' => $semester,
            'terminal_outcome' => null,
        ]);
    }

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(SearchStudentsTool::class, [
            'program' => ['BSIT'],
            'fields' => 'emails',
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($bsitStudent, $bscsStudent): void {
            $json->where('total_matched', 1)
                ->where('emails.0', $bsitStudent->email)
                ->where('has_more', false)
                ->where('term.enrollment_basis', 'enrollment')
                ->etc();

            expect($json->toArray()['emails'])->not->toContain($bscsStudent->email);
        });
});

it('returns student schedule and detected conflict details', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);
    $this->staff->givePermissionTo('View:Student');

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(GetStudentScheduleTool::class, ['student_id' => $student->id]);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($student): void {
            $json->where('student.id', $student->id)
                ->has('classes')
                ->has('conflicts')
                ->etc();
        });
});

it('returns enrollment workflow status and requirements', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);
    $this->staff->givePermissionTo('View:StudentEnrollment');

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
        'status' => 'submitted',
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
        'current_step_key' => 'submitted',
    ]);

    $enrollment->requirements()->create([
        'requirement_key' => 'form_138',
        'label' => 'Form 138 (Report Card)',
        'is_required' => true,
        'status' => EnrollmentRequirement::Pending,
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(GetEnrollmentStatusTool::class, ['enrollment_id' => $enrollment->id]);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($enrollment): void {
            $json->where('id', $enrollment->id)
                ->where('status', 'submitted')
                ->where('current_step_key', 'submitted')
                ->where('requirements.0.key', 'form_138')
                ->where('requirements.0.status', 'pending')
                ->etc();
        });
});

it('lists courses and classes for the active school and academic period', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);
    $this->staff->givePermissionTo(['ViewAny:Course', 'ViewAny:Classes']);

    Course::factory()->create([
        'school_id' => $this->school->id,
        'code' => 'CS101',
        'title' => 'Introduction to Computing',
        'is_active' => true,
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(ListAcademicOfferingsTool::class, []);

    $response->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('school.id', $this->school->id)
                ->where('courses.0.code', 'CS101')
                ->etc();
        });
});

it('gates statement of account behind finance permissions', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'school_id' => $this->school->id,
    ]);

    StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'academic_year' => 1,
        'total_tuition' => 15000.00,
        'total_balance' => 10000.00,
        'total_lectures' => 12000.00,
        'total_laboratory' => 3000.00,
        'total_miscelaneous_fees' => 1500.00,
        'downpayment' => 5000.00,
        'overall_tuition' => 16500.00,
        'paid' => 5000.00,
        'status' => 'Downpayment',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $denied = KoAkademyServer::actingAs($this->staff)
        ->tool(GetStatementOfAccountTool::class, ['enrollment_id' => $enrollment->id]);

    $denied->assertHasErrors(['You are not authorized to access this tool.']);

    $this->staff->givePermissionTo('View:Cashier');

    $allowed = KoAkademyServer::actingAs($this->staff)
        ->tool(GetStatementOfAccountTool::class, ['enrollment_id' => $enrollment->id]);

    $allowed->assertOk()
        ->assertStructuredContent(function ($json) use ($enrollment): void {
            $json->where('enrollment_id', $enrollment->id)
                ->where('statement_available', true)
                ->where('summary.total_tuition', 15000)
                ->where('summary.total_balance', 11500)
                ->etc();
        });
});

it('verifies an enrollment requirement with mcp:write and domain permissions', function (): void {
    $readOnlyToken = $this->staff->createToken('Read Only Agent', ['mcp:read']);
    $this->staff->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'school_id' => $this->school->id,
    ]);

    $requirement = $enrollment->requirements()->create([
        'requirement_key' => 'birth_certificate',
        'label' => 'PSA Birth Certificate',
        'is_required' => true,
        'status' => EnrollmentRequirement::Pending,
    ]);

    $deniedWrite = KoAkademyServer::actingAs($this->staff)
        ->tool(VerifyEnrollmentRequirementTool::class, [
            'requirement_id' => $requirement->id,
            'idempotency_key' => 'mcp-write-test-1',
        ]);

    $deniedWrite->assertHasErrors(['The API key does not have mcp:write access.']);

    $this->staff->tokens()->delete();
    $writeToken = $this->staff->createToken('Write Agent', ['mcp:read', 'mcp:write']);
    $this->staff->withAccessToken($writeToken->accessToken);

    $verified = KoAkademyServer::actingAs($this->staff)
        ->tool(VerifyEnrollmentRequirementTool::class, [
            'requirement_id' => $requirement->id,
            'idempotency_key' => 'mcp-write-test-1',
        ]);

    $verified->assertOk()
        ->assertStructuredContent(function ($json) use ($requirement): void {
            $json->where('id', $requirement->id)
                ->where('status', 'verified')
                ->where('verified_by', $this->staff->id)
                ->where('idempotency_key', 'mcp-write-test-1')
                ->etc();
        });

    expect($requirement->refresh()->status)->toBe(EnrollmentRequirement::Verified)
        ->and($requirement->verified_by)->toBe($this->staff->id);

    // Replay with identical idempotency key is safe
    $replayed = KoAkademyServer::actingAs($this->staff)
        ->tool(VerifyEnrollmentRequirementTool::class, [
            'requirement_id' => $requirement->id,
            'idempotency_key' => 'mcp-write-test-1',
        ]);

    $replayed->assertOk();
});

it('blocks mcp mutations when mcp_write_enabled is toggled off in settings', function (): void {
    $this->staff->createToken('Write Agent', ['mcp:read', 'mcp:write']);
    $this->staff->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);

    app(GeneralSettingsService::class)->updateApiManagementConfig([
        'public_api_enabled' => true,
        'public_settings_enabled' => true,
        'public_settings_fields' => ['site_name'],
        'mcp_enabled' => true,
        'mcp_write_enabled' => false,
    ]);

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'school_id' => $this->school->id,
    ]);

    $requirement = $enrollment->requirements()->create([
        'requirement_key' => 'good_moral',
        'label' => 'Good Moral Certificate',
        'is_required' => true,
        'status' => EnrollmentRequirement::Pending,
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(VerifyEnrollmentRequirementTool::class, [
            'requirement_id' => $requirement->id,
            'idempotency_key' => 'mcp-blocked-write-1',
        ]);

    $response->assertHasErrors(['MCP data modifications are disabled in system settings.']);
});

it('reports effective write capability when the global write switch is disabled', function (): void {
    $this->staff->createToken('Write Agent', ['mcp:read', 'mcp:write']);

    app(GeneralSettingsService::class)->updateApiManagementConfig([
        'public_api_enabled' => true,
        'public_settings_enabled' => true,
        'public_settings_fields' => ['site_name'],
        'mcp_enabled' => true,
        'mcp_write_enabled' => false,
    ]);

    KoAkademyServer::actingAs($this->staff)
        ->tool(GetMyContextTool::class, [])
        ->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('mcp.can_write', false)->etc();
        });
});

it('serves http mcp requests with bearer authentication and tenant headers', function (): void {
    $token = $this->staff->createToken('Staff Bearer', ['mcp:read'])->plainTextToken;

    $response = $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $this->school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => [],
        ]);

    $response->assertOk()
        ->assertJsonPath('jsonrpc', '2.0')
        ->assertJsonPath('id', 1)
        ->assertJsonStructure([
            'result' => [
                'tools',
            ],
        ]);
});

it('returns 401 with www-authenticate when unauthenticated', function (): void {
    $response = $this->postJson('/mcp/koakademy', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
    ]);

    $response->assertUnauthorized()
        ->assertHeader('WWW-Authenticate');
});

it('returns 404 when mcp is disabled in settings', function (): void {
    app(GeneralSettingsService::class)->updateApiManagementConfig([
        'public_api_enabled' => true,
        'public_settings_enabled' => true,
        'public_settings_fields' => ['site_name'],
        'mcp_enabled' => false,
    ]);

    $token = $this->staff->createToken('Staff Bearer', ['mcp:read'])->plainTextToken;

    $response = $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $this->school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ]);

    $response->assertNotFound();
});

it('returns 404 when the authenticated user is not enrolled in inbound mcp access', function (): void {
    app(GeneralSettingsService::class)->updateApiManagementConfig([
        'public_api_enabled' => true,
        'public_settings_enabled' => true,
        'public_settings_fields' => ['site_name'],
        'mcp_enabled' => true,
    ]);

    DB::table('feature_definitions')
        ->where('key', 'mcp-server-access')
        ->update(['mode' => 'enforced', 'enabled' => false]);
    app(FeatureAccessService::class)->reset();
    Feature::flushCache();

    $token = $this->staff->createToken('Staff Bearer', ['mcp:read'])->plainTextToken;

    $this->withToken($token)
        ->withHeader('X-KoAkademy-School', (string) $this->school->id)
        ->postJson('/mcp/koakademy', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ])
        ->assertNotFound();
});

it('returns school details with active departments and capabilities', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);

    Department::factory()->create([
        'school_id' => $this->school->id,
        'name' => 'Department of Computer Studies',
        'code' => 'DCS',
        'is_active' => true,
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(GetSchoolDetailsTool::class, []);

    $response->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('id', $this->school->id)
                ->where('name', $this->school->name)
                ->where('departments.0.code', 'DCS')
                ->has('curriculum_capabilities')
                ->etc();
        });
});

it('restricts school metrics tool to administrators', function (): void {
    $instructor = User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $this->school->id,
    ]);
    $instructor->createToken('Instructor Agent', ['mcp:read']);

    $denied = KoAkademyServer::actingAs($instructor)
        ->tool(GetSchoolMetricsTool::class, []);

    $denied->assertHasErrors(['You are not authorized to access this tool.']);

    $this->admin->createToken('Admin Agent', ['mcp:read']);

    Student::factory()->create(['school_id' => $this->school->id, 'status' => 'enrolled']);
    Student::factory()->create(['school_id' => $this->school->id, 'status' => 'applicant']);

    $allowed = KoAkademyServer::actingAs($this->admin)
        ->tool(GetSchoolMetricsTool::class, []);

    $allowed->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('school.id', $this->school->id)
                ->where('metrics.total_students', 2)
                ->where('metrics.enrolled_students', 1)
                ->where('metrics.applicants', 1)
                ->etc();
        });
});

it('lists pending enrollments for administrators', function (): void {
    $this->admin->createToken('Admin Agent', ['mcp:read']);
    $this->admin->givePermissionTo('ViewAny:StudentEnrollment');

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
        'status' => 'submitted',
        'school_year' => app(GeneralSettingsService::class)->getCurrentSchoolYearString(),
        'semester' => 1,
    ]);

    $response = KoAkademyServer::actingAs($this->admin)
        ->tool(ListPendingEnrollmentsTool::class, []);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($enrollment): void {
            $json->where('count', 1)
                ->where('enrollments.0.id', $enrollment->id)
                ->where('enrollments.0.status', 'submitted')
                ->etc();
        });
});

it('searches faculty members with ViewAny:Faculty permission', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);

    $denied = KoAkademyServer::actingAs($this->staff)
        ->tool(SearchFacultyTool::class, ['query' => 'Cruz']);

    $denied->assertHasErrors(['You are not authorized to access this tool.']);

    $this->staff->givePermissionTo('ViewAny:Faculty');

    $faculty = Faculty::factory()->create([
        'school_id' => $this->school->id,
        'first_name' => 'Juan',
        'last_name' => 'Cruz',
        'faculty_id_number' => 'FAC-901',
        'department' => 'Engineering',
        'position' => 'Assistant Professor',
    ]);

    $allowed = KoAkademyServer::actingAs($this->staff)
        ->tool(SearchFacultyTool::class, ['query' => 'Cruz']);

    $allowed->assertOk()
        ->assertStructuredContent(function ($json) use ($faculty): void {
            $json->where('count', 1)
                ->where('faculty.0.id', $faculty->id)
                ->where('faculty.0.name', $faculty->full_name)
                ->where('faculty.0.faculty_id_number', 'FAC-901')
                ->etc();
        });
});

it('advances enrollment workflow step for administrators with mcp:write', function (): void {
    Illuminate\Support\Facades\Notification::fake();
    $this->admin->givePermissionTo('Update:StudentEnrollment');

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
        'status' => app(App\Services\EnrollmentPipelineService::class)->getPendingStatus(),
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimeLegacy,
    ]);

    $this->admin->createToken('Admin Read Only', ['mcp:read']);

    $denied = KoAkademyServer::actingAs($this->admin)
        ->tool(AdvanceEnrollmentStepTool::class, [
            'enrollment_id' => $enrollment->id,
            'idempotency_key' => 'adv-step-1',
        ]);

    $denied->assertHasErrors(['The API key does not have mcp:write access.']);

    $this->admin->tokens()->delete();
    $writeToken = $this->admin->createToken('Admin Write', ['mcp:read', 'mcp:write']);
    $this->admin->withAccessToken($writeToken->accessToken);

    $allowed = KoAkademyServer::actingAs($this->admin)
        ->tool(AdvanceEnrollmentStepTool::class, [
            'enrollment_id' => $enrollment->id,
            'reason' => 'Documents verified by administrator',
            'idempotency_key' => 'adv-step-1',
        ]);

    $allowed->assertOk()
        ->assertStructuredContent(function ($json) use ($enrollment): void {
            $json->where('enrollment_id', $enrollment->id)
                ->where('successful', true)
                ->where('idempotency_key', 'adv-step-1')
                ->etc();
        });

    $replayed = KoAkademyServer::actingAs($this->admin)
        ->tool(AdvanceEnrollmentStepTool::class, [
            'enrollment_id' => $enrollment->id,
            'reason' => 'Documents verified by administrator',
            'idempotency_key' => 'adv-step-1',
        ]);

    $replayed->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('successful', true)
                ->where('idempotency_key', 'adv-step-1')
                ->where('message', 'This transition attempt was already processed.')
                ->etc();
        });
});

it('updates enrollment remarks with mcp:write and domain permissions', function (): void {
    $writeToken = $this->staff->createToken('Staff Write', ['mcp:read', 'mcp:write']);
    $this->staff->withAccessToken($writeToken->accessToken);
    $this->staff->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'school_id' => $this->school->id,
        'remarks' => 'Initial note',
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(UpdateEnrollmentRemarksTool::class, [
            'enrollment_id' => $enrollment->id,
            'remarks' => 'Follow up on original birth certificate by Friday.',
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($enrollment): void {
            $json->where('enrollment_id', $enrollment->id)
                ->where('remarks', 'Follow up on original birth certificate by Friday.')
                ->etc();
        });

    expect($enrollment->refresh()->remarks)->toBe('Follow up on original birth certificate by Friday.');
});

it('retrieves enrollment audit trail of workflow events', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);
    $this->staff->givePermissionTo('View:StudentEnrollment');

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'school_id' => $this->school->id,
    ]);

    EnrollmentWorkflowEvent::query()->create([
        'student_enrollment_id' => $enrollment->id,
        'actor_id' => $this->staff->id,
        'event_type' => 'step_transition',
        'from_step_key' => 'submitted',
        'to_step_key' => 'academic_verified',
        'status' => 'academic_verified',
        'reason' => 'Form 138 validated',
        'idempotency_key' => 'audit-trail-event-1',
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(GetEnrollmentAuditTrailTool::class, ['enrollment_id' => $enrollment->id]);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($enrollment): void {
            $json->where('enrollment_id', $enrollment->id)
                ->where('count', 1)
                ->where('events.0.event_type', 'step_transition')
                ->where('events.0.reason', 'Form 138 validated')
                ->where('events.0.actor.id', $this->staff->id)
                ->etc();
        });
});

it('retrieves detailed student profile for authorized staff', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);
    $this->staff->givePermissionTo('View:Student');

    $course = Course::factory()->create(['school_id' => $this->school->id, 'code' => 'BSCS', 'title' => 'Computer Science']);
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'first_name' => 'Eduardo',
        'last_name' => 'Reyes',
        'student_id' => 202611,
        'course_id' => $course->id,
        'status' => 'enrolled',
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(GetStudentProfileTool::class, ['student_id' => $student->id]);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($student): void {
            $json->where('id', $student->id)
                ->where('student_number', '202611')
                ->where('first_name', 'Eduardo')
                ->where('last_name', 'Reyes')
                ->where('course.code', 'BSCS')
                ->where('status', 'enrolled')
                ->etc();
        });
});

it('allows student to retrieve their own profile without student_id argument', function (): void {
    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
    ]);
    $studentRecord = Student::factory()->create([
        'user_id' => $studentUser->id,
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'first_name' => 'Ana',
        'last_name' => 'Cruz',
        'student_id' => 202612,
    ]);

    $studentUser->createToken('Student Agent', ['mcp:read']);

    $response = KoAkademyServer::actingAs($studentUser)
        ->tool(GetStudentProfileTool::class, []);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($studentRecord): void {
            $json->where('id', $studentRecord->id)
                ->where('student_number', '202612')
                ->where('first_name', 'Ana')
                ->where('last_name', 'Cruz')
                ->etc();
        });
});

it('withholds student mcp grades until the posted semester is cleared while staff retain access', function (): void {
    $this->settings->update(['more_configs' => ['grade_release' => ['require_clearance' => true]]]);
    $year = $this->settings->getSchoolYearString();
    $studentUser = User::factory()->create(['role' => UserRole::Student, 'school_id' => $this->school->id]);
    $student = Student::factory()->create(['user_id' => $studentUser->id, 'email' => $studentUser->email, 'school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id, 'school_id' => $this->school->id, 'course_id' => $student->course_id,
        'school_year' => $year, 'semester' => 1,
    ]);
    $subject = Subject::factory()->create(['course_id' => $student->course_id, 'school_id' => $this->school->id]);
    $subjectEnrollment = SubjectEnrollment::factory()->create([
        'student_id' => $student->id, 'enrollment_id' => $enrollment->id, 'subject_id' => $subject->id,
        'school_id' => $this->school->id, 'school_year' => $year, 'semester' => 1, 'grade' => 87,
        'grade_symbol' => null, 'grade_outcome' => 'pass', 'remarks' => 'Passed', 'is_credited' => true,
    ]);
    $studentUser->createToken('Student Agent', ['mcp:read']);
    $this->staff->createToken('Staff Agent', ['mcp:read']);
    $this->staff->givePermissionTo('View:StudentEnrollment');

    KoAkademyServer::actingAs($studentUser)->tool(GetStudentSubjectEnrollmentsTool::class, ['enrollment_id' => $enrollment->id])
        ->assertOk()->assertStructuredContent(fn ($json) => $json->where('subjects.0.grade', null)->where('subjects.0.remarks', null)->where('subjects.0.is_credited', false)->etc());
    KoAkademyServer::actingAs($this->staff)->tool(GetStudentSubjectEnrollmentsTool::class, ['enrollment_id' => $enrollment->id])
        ->assertOk()->assertStructuredContent(fn ($json) => $json->where('subjects.0.grade', 87)->where('subjects.0.is_credited', true)->etc());

    $service = app(App\Services\GradeReleaseService::class);
    $service->publish($student, $year, 1, $this->admin);
    KoAkademyServer::actingAs($studentUser)->tool(GetStudentSubjectEnrollmentsTool::class, ['enrollment_id' => $enrollment->id])
        ->assertOk()->assertStructuredContent(fn ($json) => $json->where('subjects.0.grade', null)->where('subjects.0.remarks', null)->where('subjects.0.is_credited', false)->etc());

    $service->updateClearance($student, $year, 1, true, null, $this->admin);
    KoAkademyServer::actingAs($studentUser)->tool(GetStudentSubjectEnrollmentsTool::class, ['enrollment_id' => $enrollment->id])
        ->assertOk()->assertStructuredContent(fn ($json) => $json->where('subjects.0.grade', 87)->where('subjects.0.remarks', 'Passed')->where('subjects.0.is_credited', true)->etc());
    $subjectEnrollment->update(['grade' => 92, 'remarks' => 'Edited draft', 'is_credited' => false]);
    KoAkademyServer::actingAs($studentUser)->tool(GetStudentSubjectEnrollmentsTool::class, ['enrollment_id' => $enrollment->id])
        ->assertOk()->assertStructuredContent(fn ($json) => $json->where('subjects.0.grade', 87)->where('subjects.0.remarks', 'Passed')->where('subjects.0.is_credited', true)->etc());
    $service->updateClearance($student, $year, 1, false, null, $this->admin);
    KoAkademyServer::actingAs($studentUser)->tool(GetStudentSubjectEnrollmentsTool::class, ['enrollment_id' => $enrollment->id])
        ->assertOk()->assertStructuredContent(fn ($json) => $json->where('subjects.0.grade', null)->where('subjects.0.remarks', null)->where('subjects.0.is_credited', false)->etc());
});

it('lists all student enrollments across academic history', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);
    $this->staff->givePermissionTo('View:StudentEnrollment');

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create(['school_id' => $this->school->id]);

    $enrollment1 = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'status' => 'completed',
    ]);

    $enrollment2 = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'status' => 'enrolled',
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(ListStudentEnrollmentsTool::class, ['student_id' => $student->id]);

    $response->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('count', 2)
                ->has('enrollments')
                ->etc();
        });
});

it('retrieves complete course curriculum broken down by term', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);
    $this->staff->givePermissionTo('View:Course');

    $course = Course::factory()->create(['school_id' => $this->school->id, 'code' => 'BSIT', 'title' => 'Information Technology']);

    $subject1 = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'IT111',
        'title' => 'Intro to IT',
        'units' => 3,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $subject2 = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'IT121',
        'title' => 'Computer Programming 1',
        'units' => 3,
        'academic_year' => 1,
        'semester' => 2,
        'pre_riquisite' => ['IT111'],
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(GetCourseCurriculumTool::class, [
            'course_id' => $course->id,
            'year_level' => 1,
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($course): void {
            $json->where('course.id', $course->id)
                ->where('course.code', 'BSIT')
                ->where('subjects_count', 2)
                ->where('subjects.0.code', 'IT111')
                ->where('subjects.1.code', 'IT121')
                ->where('subjects.1.prerequisites.0', 'IT111')
                ->etc();
        });
});

it('identifies available subjects for a student term based on course curriculum', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);
    $this->staff->givePermissionTo('View:Student');

    $course = Course::factory()->create(['school_id' => $this->school->id]);
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'academic_year' => 1,
    ]);

    $subject1 = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'ENG101',
        'title' => 'Communication Skills',
        'units' => 3,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $subject2 = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'MATH101',
        'title' => 'College Algebra',
        'units' => 3,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $subject3 = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'MATH102',
        'title' => 'Advanced Algebra',
        'units' => 3,
        'academic_year' => 1,
        'semester' => 1,
        'pre_riquisite' => ['MATH101'],
    ]);

    // Student has already completed ENG101 with grade 1.75
    $priorEnrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
    ]);

    SubjectEnrollment::factory()->create([
        'student_id' => $student->id,
        'subject_id' => $subject1->id,
        'enrollment_id' => $priorEnrollment->id,
        'grade' => 1.75,
        'remarks' => 'Passed',
        'school_id' => $this->school->id,
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(GetAvailableSubjectsTool::class, [
            'student_id' => $student->id,
            'year_level' => 1,
            'semester' => 1,
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($subject1, $subject2, $subject3): void {
            $json->where('subjects_count', 3)
                ->where('available_count', 1)
                ->where('prerequisites_unfulfilled_count', 1)
                ->where('subjects.0.id', $subject1->id)
                ->where('subjects.0.status', 'completed')
                ->where('subjects.0.last_grade', 1.75)
                ->where('subjects.1.id', $subject2->id)
                ->where('subjects.1.status', 'available')
                ->where('subjects.2.id', $subject3->id)
                ->where('subjects.2.status', 'prerequisites_unfulfilled')
                ->where('subjects.2.unmet_prerequisites.0', 'MATH101')
                ->etc();
        });
});

it('retrieves student subject enrollments with grades and instructor details', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);
    $this->staff->givePermissionTo('View:StudentEnrollment');

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $subject = Subject::factory()->create(['code' => 'PHY101', 'title' => 'General Physics', 'units' => 3]);

    SubjectEnrollment::factory()->create([
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'enrollment_id' => $enrollment->id,
        'school_id' => $this->school->id,
        'section' => 'A',
        'grade' => 1.5,
        'remarks' => 'Passed',
        'instructor' => 'Prof. Mendoza',
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(GetStudentSubjectEnrollmentsTool::class, ['enrollment_id' => $enrollment->id]);

    $response->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('subjects_count', 1)
                ->where('total_units', 3)
                ->where('subjects.0.subject_code', 'PHY101')
                ->where('subjects.0.grade', 1.5)
                ->where('subjects.0.remarks', 'Passed')
                ->where('subjects.0.instructor', 'Prof. Mendoza')
                ->etc();
        });
});

it('enrolls a student in a subject under an enrollment with idempotency and validates curriculum and classes', function (): void {
    $writeToken = $this->staff->createToken('Staff Write', ['mcp:read', 'mcp:write']);
    $this->staff->withAccessToken($writeToken->accessToken);
    $this->staff->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'lec_per_unit' => 500,
        'lab_per_unit' => 1000,
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'HIST101',
        'title' => 'Philippine History',
        'units' => 3,
        'lecture' => 3,
        'laboratory' => 0,
    ]);

    // Reject subjects outside enrollment program
    $otherCourse = Course::factory()->create(['school_id' => $this->school->id]);
    $unrelatedSubject = Subject::factory()->create([
        'course_id' => $otherCourse->id,
        'code' => 'NURS101',
    ]);

    $deniedProgram = KoAkademyServer::actingAs($this->staff)
        ->tool(EnrollStudentSubjectTool::class, [
            'enrollment_id' => $enrollment->id,
            'subject_id' => $unrelatedSubject->id,
            'idempotency_key' => 'enroll-unrelated-1',
        ]);

    $deniedProgram->assertHasErrors(['does not belong to the enrollment program']);

    // Reject class with full capacity
    $fullClass = Classes::factory()->create([
        'school_id' => $this->school->id,
        'subject_id' => $subject->id,
        'subject_code' => $subject->code,
        'school_year' => $enrollment->school_year,
        'semester' => $enrollment->semester,
        'maximum_slots' => 1,
    ]);
    ClassEnrollment::factory()->create([
        'class_id' => $fullClass->id,
        'status' => true,
    ]);

    $deniedFull = KoAkademyServer::actingAs($this->staff)
        ->tool(EnrollStudentSubjectTool::class, [
            'enrollment_id' => $enrollment->id,
            'subject_id' => $subject->id,
            'class_id' => $fullClass->id,
            'idempotency_key' => 'enroll-full-1',
        ]);

    $deniedFull->assertHasErrors(['has no available seats']);

    // Setup tuition to verify recalculation
    $tuition = StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'academic_year' => 1,
        'total_tuition' => 0.00,
        'total_balance' => 500.00,
        'total_lectures' => 0.00,
        'total_laboratory' => 0.00,
        'total_miscelaneous_fees' => 500.00,
        'overall_tuition' => 500.00,
        'paid' => 0.00,
        'status' => 'Pending',
        'school_year' => $enrollment->school_year,
        'semester' => $enrollment->semester,
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(EnrollStudentSubjectTool::class, [
            'enrollment_id' => $enrollment->id,
            'subject_id' => $subject->id,
            'section' => 'Section-B',
            'idempotency_key' => 'enroll-subj-1',
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($enrollment): void {
            $json->where('enrollment_id', $enrollment->id)
                ->where('subject.code', 'HIST101')
                ->where('section', 'Section-B')
                ->where('replayed', false)
                ->etc();
        });

    expect(SubjectEnrollment::query()->where('enrollment_id', $enrollment->id)->where('subject_id', $subject->id)->count())->toBe(1);
    expect($tuition->refresh()->total_tuition)->toBeGreaterThan(0.00);

    // Replay with identical idempotency key is safe
    $replayed = KoAkademyServer::actingAs($this->staff)
        ->tool(EnrollStudentSubjectTool::class, [
            'enrollment_id' => $enrollment->id,
            'subject_id' => $subject->id,
            'section' => 'Section-B',
            'idempotency_key' => 'enroll-subj-1',
        ]);

    $replayed->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('replayed', true)->etc();
        });

    expect(SubjectEnrollment::query()->where('enrollment_id', $enrollment->id)->where('subject_id', $subject->id)->count())->toBe(1);
});

it('previews a section transfer and reports conflicts, seats, and the resulting timetable', function (): void {
    $writeToken = $this->staff->createToken('Staff Write', ['mcp:read', 'mcp:write']);
    $this->staff->withAccessToken($writeToken->accessToken);
    $this->staff->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'student_id' => 2026401,
        'first_name' => 'Maria',
        'last_name' => 'Santos',
    ]);

    $course = Course::factory()->create(['school_id' => $this->school->id, 'lec_per_unit' => 500, 'lab_per_unit' => 0]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'GE-3',
        'title' => 'Ethics',
        'units' => 3,
        'lecture' => 3,
        'laboratory' => 0,
    ]);

    // Current section: Tuesday 15:00-16:00. Destination: Wednesday 15:00-16:00.
    $sectionB = Classes::factory()->create([
        'school_id' => $this->school->id,
        'subject_id' => $subject->id,
        'subject_code' => 'GE-3',
        'section' => 'B',
        'school_year' => $enrollment->school_year,
        'semester' => 1,
        'maximum_slots' => 40,
    ]);
    App\Models\Schedule::factory()->create([
        'class_id' => $sectionB->id,
        'day_of_week' => 'Tuesday',
        'start_time' => '15:00:00',
        'end_time' => '16:00:00',
    ]);

    $sectionA = Classes::factory()->create([
        'school_id' => $this->school->id,
        'subject_id' => $subject->id,
        'subject_code' => 'GE-3',
        'section' => 'A',
        'school_year' => $enrollment->school_year,
        'semester' => 1,
        'maximum_slots' => 40,
    ]);
    App\Models\Schedule::factory()->create([
        'class_id' => $sectionA->id,
        'day_of_week' => 'Wednesday',
        'start_time' => '15:00:00',
        'end_time' => '16:00:00',
    ]);

    // A second class the student already sits in, on Friday, to prove the
    // projected timetable carries their other commitments forward.
    $otherSubject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'PE-1', 'lecture' => 2, 'units' => 2]);
    $peClass = Classes::factory()->create([
        'school_id' => $this->school->id,
        'subject_id' => $otherSubject->id,
        'subject_code' => 'PE-1',
        'section' => 'A',
        'school_year' => $enrollment->school_year,
        'semester' => 1,
    ]);
    App\Models\Schedule::factory()->create([
        'class_id' => $peClass->id,
        'day_of_week' => 'Friday',
        'start_time' => '08:00:00',
        'end_time' => '10:00:00',
    ]);

    StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'academic_year' => 1,
        'total_tuition' => 3000.00,
        'total_balance' => 3000.00,
        'total_lectures' => 3000.00,
        'total_laboratory' => 0.00,
        'total_miscelaneous_fees' => 0.00,
        'overall_tuition' => 3000.00,
        'paid' => 1000.00,
        'status' => 'Pending',
        'school_year' => $enrollment->school_year,
        'semester' => $enrollment->semester,
    ]);

    // The student currently sits in GE-3 Section B and PE-1. Section A is the
    // open destination, so its roster is empty.
    foreach ([$sectionB, $peClass] as $class) {
        SubjectEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'subject_id' => $class->subject_id,
            'class_id' => $class->id,
            'section' => $class->section,
            'school_year' => $enrollment->school_year,
            'semester' => $enrollment->semester,
        ]);
        ClassEnrollment::factory()->create([
            'class_id' => $class->id,
            'student_id' => $student->id,
            'status' => true,
        ]);
    }

    $preview = KoAkademyServer::actingAs($this->staff)
        ->tool(TransferStudentSectionTool::class, [
            'action' => 'preview',
            'student' => '2026401',
            'subject' => 'GE-3',
            'to_section' => 'GE-3 Section A',
        ]);

    $preview->assertOk()
        ->assertStructuredContent(function ($json) use ($sectionA, $sectionB): void {
            $json->where('can_transfer', true)
                ->where('blockers', [])
                ->where('current.class_id', $sectionB->id)
                ->where('proposed.class_id', $sectionA->id)
                ->where('subject_match.matches', true)
                ->where('seats.available', true)
                ->where('schedule_conflicts', [])
                ->where('resulting_timetable', fn ($rows) => count($rows) === 2)
                ->etc();
        });

    // The preview is read-only: nothing moved.
    expect(SubjectEnrollment::query()
        ->where('enrollment_id', $enrollment->id)
        ->where('subject_id', $subject->id)
        ->first()
        ->class_id)->toBe($sectionB->id);

    $transferred = KoAkademyServer::actingAs($this->staff)
        ->tool(TransferStudentSectionTool::class, [
            'action' => 'transfer',
            'student' => '2026401',
            'subject' => 'GE-3',
            'to_section' => 'GE-3 Section A',
            'reason' => 'Schedule conflict with the original section',
            'idempotency_key' => 'transfer-ge3-1',
        ]);

    $transferred->assertOk()
        ->assertStructuredContent(function ($json) use ($sectionA, $sectionB): void {
            $json->where('transferred', true)
                ->where('replayed', false)
                ->where('from.class_id', $sectionB->id)
                ->where('to.class_id', $sectionA->id)
                ->etc();
        });

    // Both the curricular record and the roster moved together, and the old
    // roster row is gone so the vacated seat is not double counted.
    $moved = SubjectEnrollment::query()
        ->where('enrollment_id', $enrollment->id)
        ->where('subject_id', $subject->id)
        ->first();

    expect($moved->class_id)->toBe($sectionA->id)
        ->and($moved->section)->toBe('A')
        ->and(ClassEnrollment::query()->where('student_id', $student->id)->where('class_id', $sectionA->id)->exists())->toBeTrue()
        ->and(ClassEnrollment::query()->where('student_id', $student->id)->where('class_id', $sectionB->id)->exists())->toBeFalse();

    // The move is recorded in the enrollment audit trail.
    expect(EnrollmentWorkflowEvent::query()
        ->where('student_enrollment_id', $enrollment->id)
        ->where('event_type', 'section_transferred')
        ->count())->toBe(1);

    // Replaying the same idempotency key must not transfer twice.
    $replayed = KoAkademyServer::actingAs($this->staff)
        ->tool(TransferStudentSectionTool::class, [
            'action' => 'transfer',
            'student' => '2026401',
            'subject' => 'GE-3',
            'to_section' => 'GE-3 Section A',
            'idempotency_key' => 'transfer-ge3-1',
        ]);

    $replayed->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('replayed', true)->etc();
        });

    expect(EnrollmentWorkflowEvent::query()
        ->where('student_enrollment_id', $enrollment->id)
        ->where('event_type', 'section_transferred')
        ->count())->toBe(1);
});

it('blocks a section transfer that would clash and names a non-conflicting alternative', function (): void {
    $writeToken = $this->staff->createToken('Staff Write', ['mcp:read', 'mcp:write']);
    $this->staff->withAccessToken($writeToken->accessToken);
    $this->staff->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);

    $student = Student::factory()->create(['school_id' => $this->school->id, 'institution_id' => $this->school->id, 'student_id' => 2026402]);
    $course = Course::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'MATH1', 'lecture' => 3, 'units' => 3]);
    $other = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CHEM1', 'lecture' => 3, 'units' => 3]);

    $makeClass = function (Subject $subject, string $section, string $day, string $start) {
        $class = Classes::factory()->create([
            'school_id' => $this->school->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'section' => $section,
            'school_year' => '2026 - 2027',
            'semester' => 1,
            'maximum_slots' => 40,
        ]);
        App\Models\Schedule::factory()->create([
            'class_id' => $class->id,
            'day_of_week' => $day,
            'start_time' => $start.':00',
            'end_time' => date('H:i:s', strtotime($start.':00') + 3600),
        ]);

        return $class;
    };

    $mathB = $makeClass($subject, 'B', 'Monday', '09:00');
    $mathA = $makeClass($subject, 'A', 'Monday', '09:00');   // clashing candidate
    $mathC = $makeClass($subject, 'C', 'Thursday', '13:00'); // free alternative
    // The student's *other* class genuinely overlaps mathA, which is what must
    // block the transfer. The source section (mathB) is no longer compared.
    $chemA = $makeClass($other, 'A', 'Monday', '09:30');

    foreach ([$mathB, $chemA] as $class) {
        SubjectEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'subject_id' => $class->subject_id,
            'class_id' => $class->id,
            'section' => $class->section,
            'school_year' => '2026 - 2027',
            'semester' => 1,
        ]);
        ClassEnrollment::factory()->create(['class_id' => $class->id, 'student_id' => $student->id, 'status' => true]);
    }

    $preview = KoAkademyServer::actingAs($this->staff)
        ->tool(TransferStudentSectionTool::class, [
            'action' => 'preview',
            'student' => '2026402',
            'subject' => 'MATH1',
            'to_section' => 'MATH1 Section A',
        ]);

    $preview->assertOk()
        ->assertStructuredContent(function ($json) use ($mathB): void {
            $json->where('can_transfer', false)
                ->where('current.class_id', $mathB->id)
                ->where('schedule_conflicts', fn ($rows) => count($rows) === 1)
                ->etc();
        });

    // Without force the transfer refuses and leaves the record untouched.
    $blocked = KoAkademyServer::actingAs($this->staff)
        ->tool(TransferStudentSectionTool::class, [
            'action' => 'transfer',
            'student' => '2026402',
            'subject' => 'MATH1',
            'to_section' => 'MATH1 Section A',
        ]);

    $blocked->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('transferred', false)->etc();
        });

    expect(SubjectEnrollment::query()->where('subject_id', $subject->id)->first()->class_id)->toBe($mathB->id);

    // The free section is transferrable and the preview says so.
    $free = KoAkademyServer::actingAs($this->staff)
        ->tool(TransferStudentSectionTool::class, [
            'action' => 'preview',
            'student' => '2026402',
            'subject' => 'MATH1',
            'to_section' => 'MATH1 Section C',
        ]);

    $free->assertOk()
        ->assertStructuredContent(function ($json) use ($mathC): void {
            $json->where('can_transfer', true)
                ->where('proposed.class_id', $mathC->id)
                ->etc();
        });
});

it('keeps the subject enrollment when a section is removed and refuses a subject swap', function (): void {
    $writeToken = $this->staff->createToken('Staff Write', ['mcp:read', 'mcp:write']);
    $this->staff->withAccessToken($writeToken->accessToken);
    $this->staff->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);

    $student = Student::factory()->create(['school_id' => $this->school->id, 'institution_id' => $this->school->id, 'student_id' => 2026403]);
    $course = Course::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $math = Subject::factory()->create(['course_id' => $course->id, 'code' => 'MATH2', 'lecture' => 3, 'units' => 3]);
    $english = Subject::factory()->create(['course_id' => $course->id, 'code' => 'ENG2', 'lecture' => 3, 'units' => 3]);

    $makeClass = function (Subject $subject, string $section) {
        $class = Classes::factory()->create([
            'school_id' => $this->school->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'section' => $section,
            'school_year' => '2026 - 2027',
            'semester' => 1,
            'maximum_slots' => 40,
        ]);
        App\Models\Schedule::factory()->create([
            'class_id' => $class->id,
            'day_of_week' => 'Monday',
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
        ]);

        return $class;
    };

    $mathA = $makeClass($math, 'A');
    $englishA = $makeClass($english, 'A');

    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $math->id,
        'class_id' => $mathA->id,
        'section' => 'A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    ClassEnrollment::factory()->create(['class_id' => $mathA->id, 'student_id' => $student->id, 'status' => true]);

    // A destination in a different subject is not a section move; the tool must
    // say so instead of silently relabelling the student's load.
    $mismatch = KoAkademyServer::actingAs($this->staff)
        ->tool(TransferStudentSectionTool::class, [
            'action' => 'preview',
            'student' => '2026403',
            'subject' => 'MATH2',
            'to_section' => 'ENG2 Section A',
        ]);

    $mismatch->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('can_transfer', false)
                ->where('subject_match.matches', false)
                ->where('recommendation', fn ($text) => str_contains($text, 'EnrollStudentSubjectTool'))
                ->etc();
        });

    // Omitting the destination removes the section but keeps the subject.
    $removed = KoAkademyServer::actingAs($this->staff)
        ->tool(TransferStudentSectionTool::class, [
            'action' => 'transfer',
            'student' => '2026403',
            'subject' => 'MATH2',
            'reason' => 'Dropped the class, keeps the credit',
        ]);

    $removed->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('transferred', true)
                ->where('to.class_id', null)
                ->etc();
        });

    $kept = SubjectEnrollment::query()->where('subject_id', $math->id)->first();

    expect($kept)->not->toBeNull()
        ->and($kept->class_id)->toBeNull()
        ->and(ClassEnrollment::query()->where('student_id', $student->id)->where('class_id', $mathA->id)->exists())->toBeFalse();
});

it('allows a transfer between parallel sections that meet at the same time', function (): void {
    $writeToken = $this->staff->createToken('Staff Write', ['mcp:read', 'mcp:write']);
    $this->staff->withAccessToken($writeToken->accessToken);
    $this->staff->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'student_id' => 2026410,
    ]);

    $course = Course::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'GE-3', 'lecture' => 3, 'units' => 3]);

    // Both sections meet Monday 09:00. Parallel sections of one subject
    // routinely share a time slot, and that is the ordinary reason to move a
    // student between them, so the destination must not be reported as
    // clashing with the section being left behind.
    $sectionB = Classes::factory()->create([
        'school_id' => $this->school->id, 'subject_id' => $subject->id, 'subject_code' => 'GE-3',
        'section' => 'B', 'school_year' => '2026 - 2027', 'semester' => 1, 'maximum_slots' => 40,
    ]);
    App\Models\Schedule::factory()->create(['class_id' => $sectionB->id, 'day_of_week' => 'Monday', 'start_time' => '09:00:00', 'end_time' => '10:00:00']);

    $sectionA = Classes::factory()->create([
        'school_id' => $this->school->id, 'subject_id' => $subject->id, 'subject_code' => 'GE-3',
        'section' => 'A', 'school_year' => '2026 - 2027', 'semester' => 1, 'maximum_slots' => 40,
    ]);
    App\Models\Schedule::factory()->create(['class_id' => $sectionA->id, 'day_of_week' => 'Monday', 'start_time' => '09:00:00', 'end_time' => '10:00:00']);

    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id, 'student_id' => $student->id, 'subject_id' => $subject->id,
        'class_id' => $sectionB->id, 'section' => 'B', 'school_year' => '2026 - 2027', 'semester' => 1,
    ]);
    ClassEnrollment::factory()->create(['class_id' => $sectionB->id, 'student_id' => $student->id, 'status' => true]);

    $preview = KoAkademyServer::actingAs($this->staff)
        ->tool(TransferStudentSectionTool::class, [
            'action' => 'preview',
            'student' => '2026410',
            'subject' => 'GE-3',
            'to_section' => 'GE-3 Section A',
        ]);

    $preview->assertOk()
        ->assertStructuredContent(function ($json) use ($sectionB, $sectionA): void {
            $json->where('can_transfer', true)
                ->where('blockers', [])
                ->where('schedule_conflicts', [])
                ->where('current.class_id', $sectionB->id)
                ->where('proposed.class_id', $sectionA->id)
                // The projected timetable must show the destination once, not
                // both the section being left and the section being joined.
                ->where('resulting_timetable', fn ($rows) => count($rows) === 1)
                ->where('resulting_timetable.0.section', 'A')
                ->etc();
        });
});

it('refuses a forced transfer across different subjects or academic periods', function (): void {
    $writeToken = $this->staff->createToken('Staff Write', ['mcp:read', 'mcp:write']);
    $this->staff->withAccessToken($writeToken->accessToken);
    $this->staff->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'student_id' => 2026411,
    ]);

    $course = Course::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $math = Subject::factory()->create(['course_id' => $course->id, 'code' => 'MATH3', 'lecture' => 3, 'units' => 3]);
    $english = Subject::factory()->create(['course_id' => $course->id, 'code' => 'ENG3', 'lecture' => 3, 'units' => 3]);

    $schoolId = $this->school->id;

    $makeClass = function (Subject $subject, string $section, string $schoolYear = '2026 - 2027', int $semester = 1) use ($schoolId) {
        $class = Classes::factory()->create([
            'school_id' => $schoolId, 'subject_id' => $subject->id, 'subject_code' => $subject->code,
            'section' => $section, 'school_year' => $schoolYear, 'semester' => $semester, 'maximum_slots' => 40,
        ]);
        App\Models\Schedule::factory()->create(['class_id' => $class->id, 'day_of_week' => 'Monday', 'start_time' => '09:00:00', 'end_time' => '10:00:00']);

        return $class;
    };

    $mathA = $makeClass($math, 'A');
    $englishA = $makeClass($english, 'A');
    // A MATH3 section offered for a different term.
    $mathNextTerm = $makeClass($math, 'B', '2027 - 2028', 1);

    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id, 'student_id' => $student->id, 'subject_id' => $math->id,
        'class_id' => $mathA->id, 'section' => 'A', 'school_year' => '2026 - 2027', 'semester' => 1,
    ]);
    ClassEnrollment::factory()->create(['class_id' => $mathA->id, 'student_id' => $student->id, 'status' => true]);

    // A subject mismatch is structural: forcing it would leave subject_id and
    // the assessed units tied to MATH3 while the roster says ENG3.
    $forcedMismatch = KoAkademyServer::actingAs($this->staff)
        ->tool(TransferStudentSectionTool::class, [
            'action' => 'transfer',
            'student' => '2026411',
            'subject' => 'MATH3',
            'to_section' => 'ENG3 Section A',
            'force' => true,
        ]);

    $forcedMismatch->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('transferred', false)
                ->where('force_ignored', true)
                ->etc();
        });

    expect(SubjectEnrollment::query()->where('subject_id', $math->id)->first()->class_id)->toBe($mathA->id);
    expect(ClassEnrollment::query()->where('student_id', $student->id)->where('class_id', $englishA->id)->exists())->toBeFalse();

    // So is a term change, even for the same subject.
    $forcedTerm = KoAkademyServer::actingAs($this->staff)
        ->tool(TransferStudentSectionTool::class, [
            'action' => 'transfer',
            'student' => '2026411',
            'subject' => 'MATH3',
            'to_section' => (string) $mathNextTerm->id,
            'force' => true,
        ]);

    $forcedTerm->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('transferred', false)
                ->where('force_ignored', true)
                ->where('academic_period.mismatch', fn ($text) => str_contains((string) $text, '2027 - 2028'))
                ->etc();
        });

    expect(SubjectEnrollment::query()->where('subject_id', $math->id)->first()->class_id)->toBe($mathA->id);
});

it('refuses to move a student into a class belonging to another school', function (): void {
    $writeToken = $this->staff->createToken('Staff Write', ['mcp:read', 'mcp:write']);
    $this->staff->withAccessToken($writeToken->accessToken);
    $this->staff->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);

    $otherSchool = School::factory()->create();
    $otherCourse = Course::factory()->create(['school_id' => $otherSchool->id]);
    // `subject.code` is globally unique, so the foreign school uses its own
    // subject record while presenting the same code on the class row.
    $otherSubject = Subject::factory()->create(['course_id' => $otherCourse->id, 'code' => 'MATH3-FOREIGN', 'lecture' => 3, 'units' => 3]);

    $foreignClass = Classes::factory()->create([
        'school_id' => $otherSchool->id, 'subject_id' => $otherSubject->id, 'subject_code' => 'MATH3',
        'section' => 'Z', 'school_year' => '2026 - 2027', 'semester' => 1, 'maximum_slots' => 40,
    ]);
    App\Models\Schedule::factory()->create(['class_id' => $foreignClass->id, 'day_of_week' => 'Monday', 'start_time' => '09:00:00', 'end_time' => '10:00:00']);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'student_id' => 2026412,
    ]);

    $course = Course::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'MATH3', 'lecture' => 3, 'units' => 3]);
    $mathA = Classes::factory()->create([
        'school_id' => $this->school->id, 'subject_id' => $subject->id, 'subject_code' => 'MATH3',
        'section' => 'A', 'school_year' => '2026 - 2027', 'semester' => 1, 'maximum_slots' => 40,
    ]);

    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id, 'student_id' => $student->id, 'subject_id' => $subject->id,
        'class_id' => $mathA->id, 'section' => 'A', 'school_year' => '2026 - 2027', 'semester' => 1,
    ]);

    // The foreign class shares the subject code, so a code-only match would
    // resolve it and disclose its schedule while writing a cross-school roster
    // row. Tenant scoping must reject it before any of that happens.
    $preview = KoAkademyServer::actingAs($this->staff)
        ->tool(TransferStudentSectionTool::class, [
            'action' => 'preview',
            'student' => '2026412',
            'subject' => 'MATH3',
            'to_section' => (string) $foreignClass->id,
        ]);

    $preview->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('can_transfer', false)
                ->where('error', true)
                ->where('blockers', fn ($rows) => str_contains((string) $rows[0], 'your school'))
                ->etc();
        });

    $transfer = KoAkademyServer::actingAs($this->staff)
        ->tool(TransferStudentSectionTool::class, [
            'action' => 'transfer',
            'student' => '2026412',
            'subject' => 'MATH3',
            'to_section' => (string) $foreignClass->id,
            'force' => true,
        ]);

    $transfer->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('transferred', false)->etc();
        });

    expect(SubjectEnrollment::query()->where('subject_id', $subject->id)->first()->class_id)->toBe($mathA->id);
    expect(ClassEnrollment::query()->where('class_id', $foreignClass->id)->exists())->toBeFalse();
});

it('requires write access to move a student and only exposes the read-only preview', function (): void {
    $readToken = $this->staff->createToken('Staff Read', ['mcp:read']);
    $this->staff->withAccessToken($readToken->accessToken);
    $this->staff->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);

    $denied = KoAkademyServer::actingAs($this->staff)
        ->tool(TransferStudentSectionTool::class, [
            'action' => 'transfer',
            'student' => '2026499',
            'subject' => 'GE-3',
            'to_section' => 'GE-3 Section A',
        ]);

    $denied->assertHasErrors(['does not have mcp:write access']);
});

it('returns a student financial summary without needing an enrollment id', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);
    $this->staff->givePermissionTo('view_tuition_fees');

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'student_id' => 2026501,
        'first_name' => 'Maria',
        'last_name' => 'Santos',
    ]);

    $course = Course::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'academic_year' => 1,
        'total_tuition' => 20000.00,
        'total_lectures' => 16000.00,
        'total_laboratory' => 4000.00,
        'total_miscelaneous_fees' => 0.00,
        'overall_tuition' => 25000.00,
        'paid' => 10000.00,
        'status' => 'Pending',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(GetStudentFinancialSummaryTool::class, [
            'student' => '2026501',
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($enrollment): void {
            $json->where('student.student_number', '2026501')
                ->where('account_count', 1)
                ->where('accounts.0.enrollment_id', $enrollment->id)
                ->where('accounts.0.assessment.total_assessed', 25000)
                ->where('accounts.0.total_paid', 10000)
                ->where('accounts.0.balance_due', 15000)
                ->where('accounts.0.payment_status', 'Downpayment')
                ->where('totals.balance_due', 15000)
                ->etc();
        });
});

it('gates the student financial summary behind a finance permission', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);

    $unpermitted = KoAkademyServer::actingAs($this->staff)
        ->tool(GetStudentFinancialSummaryTool::class, [
            'student' => '2026501',
        ]);

    $unpermitted->assertHasErrors(['You are not authorized to access this tool.']);
});

it('resolves student and subject dynamically and supports batch subject enrollment in EnrollStudentSubjectTool', function (): void {
    $writeToken = $this->staff->createToken('Staff Write', ['mcp:read', 'mcp:write']);
    $this->staff->withAccessToken($writeToken->accessToken);
    $this->staff->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $sub1 = Subject::factory()->create(['course_id' => $course->id, 'code' => 'ENG101', 'units' => 3]);
    $sub2 = Subject::factory()->create(['course_id' => $course->id, 'code' => 'MATH101', 'units' => 3]);

    // 1. Single dynamic resolution by student_id and subject_code
    $singleRes = KoAkademyServer::actingAs($this->staff)
        ->tool(EnrollStudentSubjectTool::class, [
            'student_id' => (string) $student->student_id,
            'subject_code' => 'ENG101',
            'idempotency_key' => 'mcp-dyn-single-1',
        ]);

    $singleRes->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('subject.code', 'ENG101')
                ->where('replayed', false)
                ->etc();
        });

    expect(SubjectEnrollment::query()->where('enrollment_id', $enrollment->id)->where('subject_id', $sub1->id)->exists())->toBeTrue();

    // 2. Batch enrollment by subjects list
    $batchRes = KoAkademyServer::actingAs($this->staff)
        ->tool(EnrollStudentSubjectTool::class, [
            'student_id' => (string) $student->id,
            'idempotency_key' => 'mcp-dyn-batch-1',
            'subjects' => [
                ['subject_code' => 'ENG101'],
                ['subject_code' => 'MATH101'],
            ],
        ]);

    $batchRes->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('action', 'batch_enroll')
                ->where('total_enrolled', 2)
                ->where('total_units', 6)
                ->etc();
        });

    expect(SubjectEnrollment::query()->where('enrollment_id', $enrollment->id)->where('subject_id', $sub2->id)->exists())->toBeTrue();

    // 3. Drop dynamically by student_id and subject_code
    $dropRes = KoAkademyServer::actingAs($this->staff)
        ->tool(DropStudentSubjectEnrollmentTool::class, [
            'student_id' => (string) $student->student_id,
            'subject_code' => 'ENG101',
            'reason' => 'Schedule adjustment',
        ]);

    $dropRes->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('dropped', true)
                ->where('subject.code', 'ENG101')
                ->etc();
        });

    expect(SubjectEnrollment::query()->where('enrollment_id', $enrollment->id)->where('subject_id', $sub1->id)->exists())->toBeFalse();
});

it('updates grades and remarks on a subject enrollment with idempotency and evaluates policy outcomes', function (): void {
    $writeToken = $this->staff->createToken('Staff Write', ['mcp:read', 'mcp:write']);
    $this->staff->withAccessToken($writeToken->accessToken);
    $this->staff->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'school_id' => $this->school->id,
    ]);
    $subject = Subject::factory()->create(['code' => 'CS201', 'units' => 3]);

    $subjectEnrollment = SubjectEnrollment::factory()->create([
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'enrollment_id' => $enrollment->id,
        'class_id' => null,
        'school_id' => $this->school->id,
        'grade' => null,
        'remarks' => null,
    ]);

    // Reject term-grade update when no class_id is linked
    $deniedTerm = KoAkademyServer::actingAs($this->staff)
        ->tool(UpdateSubjectEnrollmentGradeTool::class, [
            'subject_enrollment_id' => $subjectEnrollment->id,
            'prelim_grade' => 85.0,
            'idempotency_key' => 'grade-term-denied-1',
        ]);

    $deniedTerm->assertHasErrors(['Term-grade components (prelim, midterm, finals) require a linked scheduled class enrollment.']);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(UpdateSubjectEnrollmentGradeTool::class, [
            'subject_enrollment_id' => $subjectEnrollment->id,
            'grade' => 92.5,
            'remarks' => 'Passed with honors',
            'idempotency_key' => 'grade-update-1',
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($subjectEnrollment): void {
            $json->where('id', $subjectEnrollment->id)
                ->where('grade', 92.5)
                ->where('remarks', 'Passed with honors')
                ->where('replayed', false)
                ->has('grade_outcome')
                ->etc();
        });

    expect((float) $subjectEnrollment->refresh()->grade)->toBe(92.5)
        ->and($subjectEnrollment->remarks)->toBe('Passed with honors')
        ->and($subjectEnrollment->grade_outcome)->not->toBeNull();

    // Replaying returns cached successful response
    $replayed = KoAkademyServer::actingAs($this->staff)
        ->tool(UpdateSubjectEnrollmentGradeTool::class, [
            'subject_enrollment_id' => $subjectEnrollment->id,
            'grade' => 92.5,
            'remarks' => 'Passed with honors',
            'idempotency_key' => 'grade-update-1',
        ]);

    $replayed->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('replayed', true)->etc();
        });
});

it('drops an enrolled subject releasing the record and recalculating tuition with idempotency', function (): void {
    $writeToken = $this->staff->createToken('Staff Write', ['mcp:read', 'mcp:write']);
    $this->staff->withAccessToken($writeToken->accessToken);
    $this->staff->givePermissionTo(['View:StudentEnrollment', 'Update:StudentEnrollment']);

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create(['school_id' => $this->school->id, 'lec_per_unit' => 300]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $this->school->id,
    ]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CHEM101', 'title' => 'General Chemistry', 'lecture' => 3]);

    $subjectEnrollment = SubjectEnrollment::factory()->create([
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'enrollment_id' => $enrollment->id,
        'school_id' => $this->school->id,
    ]);

    $tuition = StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'academic_year' => 1,
        'total_tuition' => 900.00,
        'total_balance' => 900.00,
        'total_lectures' => 900.00,
        'total_laboratory' => 0.00,
        'total_miscelaneous_fees' => 0.00,
        'overall_tuition' => 900.00,
        'paid' => 0.00,
        'status' => 'Pending',
        'school_year' => $enrollment->school_year,
        'semester' => $enrollment->semester,
    ]);

    $id = $subjectEnrollment->id;

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(DropStudentSubjectEnrollmentTool::class, [
            'subject_enrollment_id' => $id,
            'reason' => 'Schedule conflict with job training',
            'idempotency_key' => 'drop-chem-1',
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($id): void {
            $json->where('subject_enrollment_id', $id)
                ->where('dropped', true)
                ->where('subject.code', 'CHEM101')
                ->where('replayed', false)
                ->etc();
        });

    expect(SubjectEnrollment::query()->find($id))->toBeNull();
    expect((float) $tuition->refresh()->total_tuition)->toBe(0.00);

    // Replaying drop with same idempotency key is safely idempotent
    $replayed = KoAkademyServer::actingAs($this->staff)
        ->tool(DropStudentSubjectEnrollmentTool::class, [
            'subject_enrollment_id' => $id,
            'reason' => 'Schedule conflict with job training',
            'idempotency_key' => 'drop-chem-1',
        ]);

    $replayed->assertOk()
        ->assertStructuredContent(function ($json) use ($id): void {
            $json->where('subject_enrollment_id', $id)
                ->where('dropped', true)
                ->where('replayed', true)
                ->etc();
        });
});

it('queries timetable schedule across rooms, students, and faculty via MCP', function (): void {
    $this->staff->createToken('Staff Agent', ['mcp:read']);
    $this->staff->givePermissionTo(['ViewAny:ClassSchedule', 'View:Student', 'ViewAny:Faculty']);

    $room = App\Models\Room::create(['name' => 'Room 402', 'is_active' => true]);
    $faculty = Faculty::factory()->create([
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'faculty_id_number' => 'FAC-402',
    ]);
    // Match the same configured default term the MCP query will resolve.
    $settings = app(GeneralSettingsService::class);
    $class = Classes::factory()->create([
        'subject_code' => 'CS402',
        'section' => 'BSCS-4A',
        'school_year' => str_replace(' ', '', $settings->getSystemDefaultSchoolYearString()),
        'semester' => $settings->getSystemDefaultSemester(),
        'room_id' => $room->id,
        'faculty_id' => $faculty->id,
    ]);
    App\Models\Schedule::create([
        'class_id' => $class->id,
        'day_of_week' => 'Monday',
        'start_time' => '09:00:00',
        'end_time' => '11:00:00',
        'room_id' => $room->id,
    ]);

    // Query room schedule
    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\QueryTimetableScheduleTool::class, [
            'target_type' => 'room',
            'identifier' => 'Room 402',
            'check_availability' => true,
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('type', 'room')
                ->where('rooms.0.name', 'Room 402')
                ->where('rooms.0.schedules.0.subject_code', 'CS402')
                ->where('rooms.0.schedules.0.day_of_week', 'Monday')
                ->etc();
        });

    // Query faculty schedule
    $facultyResponse = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\QueryTimetableScheduleTool::class, [
            'target_type' => 'faculty',
            'identifier' => 'Hopper',
        ]);

    $facultyResponse->assertOk()
        ->assertStructuredContent(function ($json) use ($faculty): void {
            $json->where('type', 'faculty')
                ->where('faculty.0.name', $faculty->full_name)
                ->where('faculty.0.schedules.0.subject_code', 'CS402')
                ->etc();
        });
});

it('performs student CRUD via MCP ManageStudentTool', function (): void {
    config(['api.mcp.write_enabled' => true]);
    $this->staff->createToken('Staff Agent', ['mcp:read', 'mcp:write']);
    $this->staff->givePermissionTo(['View:Student', 'Update:Student', 'Create:Student']);

    $course = Course::factory()->create(['code' => 'BSSE', 'title' => 'Software Engineering']);

    // Create student
    $createResponse = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageStudentTool::class, [
            'action' => 'create',
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada.lovelace@example.com',
            'course_code' => 'BSSE',
            'academic_year' => 1,
            'student_type' => 'college',
            'birth_date' => '2004-12-10',
            'idempotency_key' => 'create-ada-1',
        ]);

    $createResponse->assertOk();
    $student = Student::query()->where('email', 'ada.lovelace@example.com')->firstOrFail();

    $createResponse->assertStructuredContent(function ($json) use ($student): void {
        $json->where('success', true)
            ->where('action', 'create')
            ->where('student.name', $student->full_name)
            ->where('student.email', 'ada.lovelace@example.com')
            ->where('replayed', false)
            ->etc();
    });

    // Replay student creation with same idempotency key
    $replayResponse = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageStudentTool::class, [
            'action' => 'create',
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada.lovelace@example.com',
            'course_code' => 'BSSE',
            'academic_year' => 1,
            'student_type' => 'college',
            'birth_date' => '2004-12-10',
            'idempotency_key' => 'create-ada-1',
        ]);

    $replayResponse->assertOk()
        ->assertStructuredContent(function ($json) use ($student): void {
            $json->where('success', true)
                ->where('action', 'create')
                ->where('student.id', $student->id)
                ->where('replayed', true)
                ->etc();
        });

    // Update student
    $updateResponse = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageStudentTool::class, [
            'action' => 'update',
            'student_id' => $student->id,
            'academic_year' => 2,
            'status' => 'enrolled',
        ]);

    $updateResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('action', 'update')
                ->where('student.status', 'enrolled')
                ->etc();
        });

    expect($student->refresh()->academic_year)->toBe(2);
});

it('writes and reads special equity data via MCP ManageStudentTool', function (): void {
    config(['api.mcp.write_enabled' => true]);
    app(App\Services\StudentConfigurationService::class)->update(App\Services\StudentConfigurationService::defaults(legacy: true), $this->school->id);
    $this->staff->createToken('Staff Agent', ['mcp:read', 'mcp:write']);
    $this->staff->givePermissionTo(['View:Student', 'Update:Student', 'Create:Student']);

    $student = Student::factory()->create([
        'first_name' => 'Maria',
        'last_name' => 'Dela Cruz',
        'email' => 'maria.dc@example.com',
    ]);

    // Raw form values: full region label, human income label, "Yes"-style disability type.
    $updateResponse = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageStudentTool::class, [
            'action' => 'update',
            'student_id' => $student->id,
            'ethnicity' => 'Kankanaey',
            'region_of_origin' => 'CAR - Cordillera Administrative Region',
            'province_of_origin' => 'Benguet',
            'city_of_origin' => 'Baguio City',
            'is_indigenous_person' => true,
            'indigenous_group' => 'Kankanaey',
            'is_pwd' => true,
            'pwd_type' => 'hearing',
            'is_solo_parent' => false,
            'is_solo_parent_dependent' => true,
            'is_senior_citizen' => false,
            'is_magna_carta' => false,
            'is_underprivileged' => true,
            'is_first_generation' => true,
            'family_income_bracket' => '₱250,000 and below',
        ]);

    $updateResponse->assertOk();

    $student->refresh();

    // Region and income labels are canonicalized to the stored keys.
    expect($student->region_of_origin)->toBe('CAR')
        ->and($student->family_income_bracket)->toBe('below_250k')
        ->and($student->ethnicity)->toBe('Kankanaey')
        ->and($student->indigenous_group)->toBe('Kankanaey')
        // A disability alias must land on a real CHED category, not a free-text string.
        ->and($student->pwd_type)->toBe('Deaf/Hard of Hearing Disability')
        ->and($student->is_indigenous_person)->toBeTrue()
        ->and($student->is_pwd)->toBeTrue()
        // An explicit false must be persisted, not dropped as "absent".
        ->and($student->is_solo_parent)->toBeFalse()
        ->and($student->is_senior_citizen)->toBeFalse()
        ->and($student->is_magna_carta)->toBeFalse()
        ->and($student->is_solo_parent_dependent)->toBeTrue()
        ->and($student->is_underprivileged)->toBeTrue()
        ->and($student->is_first_generation)->toBeTrue();

    $updateResponse->assertStructuredContent(function ($json): void {
        $json->where('success', true)
            ->where('action', 'update')
            ->where('equity.is_indigenous_person', true)
            ->where('equity.is_pwd', true)
            ->where('equity.pwd_type', 'Deaf/Hard of Hearing Disability')
            ->where('equity.region_of_origin', 'CAR')
            ->where('equity.family_income_bracket', 'below_250k')
            ->where('equity.is_solo_parent', false)
            ->etc();
    });

    // Read back through the get action.
    $getResponse = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageStudentTool::class, [
            'action' => 'get',
            'student_id' => (string) $student->id,
        ]);

    $getResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('found', true)
                ->where('equity.is_first_generation', true)
                ->where('equity.indigenous_group', 'Kankanaey')
                ->etc();
        });

    // A later partial update must not wipe equity fields it does not mention.
    KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageStudentTool::class, [
            'action' => 'update',
            'student_id' => $student->id,
            'academic_year' => 3,
        ])->assertOk();

    expect($student->refresh()->is_underprivileged)->toBeTrue()
        ->and($student->academic_year)->toBe(3);
});

it('rejects special equity values outside the allowed vocabularies', function (): void {
    config(['api.mcp.write_enabled' => true]);
    $this->staff->createToken('Staff Agent', ['mcp:read', 'mcp:write']);
    $this->staff->givePermissionTo(['View:Student', 'Update:Student']);

    $student = Student::factory()->create(['email' => 'reject@example.com']);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageStudentTool::class, [
            'action' => 'update',
            'student_id' => $student->id,
            'pwd_type' => 'Some Category CHED Does Not Recognise',
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('error', true)
                ->where('invalid_fields.0.field', 'pwd_type')
                ->etc();
        });

    // Nothing may be written when part of the payload is invalid.
    expect($student->refresh()->pwd_type)->toBeNull();
});

it('advertises special equity fields in the ManageStudentTool schema', function (): void {
    $tool = new App\Mcp\Tools\ManageStudentTool();
    $schema = $tool->schema(new Illuminate\JsonSchema\JsonSchemaTypeFactory);

    $fields = collect($schema)->map(fn ($type) => $type->toArray())->all();

    foreach (['is_indigenous_person', 'indigenous_group', 'is_pwd', 'pwd_type', 'is_solo_parent',
        'is_solo_parent_dependent', 'is_senior_citizen', 'is_magna_carta', 'is_underprivileged',
        'is_first_generation', 'family_income_bracket', 'ethnicity', 'region_of_origin',
        'province_of_origin', 'city_of_origin'] as $key) {
        expect(array_key_exists($key, $fields))->toBeTrue("schema is missing equity field '{$key}'");
    }

    // Constrained fields must publish their allowed values so a caller can pick one.
    expect($fields['is_pwd']['type'])->toBe('boolean')
        ->and($fields['pwd_type']['enum'])->toContain('Deaf/Hard of Hearing Disability')
        ->and($fields['region_of_origin']['enum'])->toContain('CAR')
        ->and($fields['family_income_bracket']['enum'])->toContain('below_250k')
        ->and($fields['family_income_bracket']['enum'])->toContain('above_8m');
});

it('normalizes special equity aliases to canonical CHED categories', function (): void {
    $workbook = app(App\Support\RegistrarStudentProfileWorkbook::class);

    $canonical = array_keys($workbook->field('pwd_type')['options']);

    foreach (['hearing', 'physical', 'psychosocial', 'visual', 'orthopedic', 'speech'] as $alias) {
        [$normalized, $error] = $workbook->normalizeInput('pwd_type', $alias);

        expect($error)->toBeNull("alias '{$alias}' should normalize cleanly")
            ->and(in_array($normalized, $canonical, true))->toBeTrue(
                "alias '{$alias}' produced '{$normalized}', which is not a CHED category"
            );
    }

    // Values with no canonical CHED counterpart must fail rather than be stored uncountable.
    [$normalized, $error] = $workbook->normalizeInput('pwd_type', 'multiple');
    expect($error)->not->toBeNull()
        ->and($normalized)->toBeNull();

    // A real boolean must survive normalization rather than reading as blank.
    [$value, $error] = $workbook->normalizeInput('is_pwd', false);
    expect($error)->toBeNull()
        ->and($value)->toBeFalse();

    // Excel-style region strings map to the stored region code.
    [$value, $error] = $workbook->normalizeInput('region_of_origin', 'Region I - Ilocos Region');
    expect($error)->toBeNull()
        ->and($value)->toBe('Region I');
});

it('refuses to attach a subject to a program of another school', function (): void {
    config(['api.mcp.write_enabled' => true]);
    $this->staff->createToken('Staff Agent', ['mcp:read', 'mcp:write']);
    $this->staff->givePermissionTo(['View:Subject', 'Update:Subject', 'Create:Subject']);

    $otherSchool = School::factory()->create();
    $otherProgram = Course::factory()->create(['school_id' => $otherSchool->id, 'code' => 'OTHER-SCHOOL']);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageCurriculumSubjectTool::class, [
            'action' => 'create',
            'code' => 'CROSS-SCHOOL',
            'title' => 'Subject of another school',
            'units' => 3,
            'academic_year' => 1,
            'semester' => 1,
            'course_id' => $otherProgram->id,
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json) use ($otherProgram): void {
            $json->where('error', true)
                ->where('message', "Program {$otherProgram->id} does not belong to this school.")
                ->etc();
        });

    expect(Subject::query()->where('code', 'CROSS-SCHOOL')->count())->toBe(0);
});

it('refuses to resolve a subject code that more than one program uses', function (): void {
    config(['api.mcp.write_enabled' => true]);
    $this->staff->createToken('Staff Agent', ['mcp:read', 'mcp:write']);
    $this->staff->givePermissionTo(['View:Subject', 'Update:Subject']);

    $programA = Course::factory()->create(['school_id' => $this->school->id, 'code' => 'BSDS']);
    $programB = Course::factory()->create(['school_id' => $this->school->id, 'code' => 'BSIT']);

    $subjectA = Subject::factory()->for($programA)->create([
        'school_id' => $this->school->id,
        'code' => 'NSTP 1',
        'title' => 'National Service Training Program I',
    ]);
    Subject::factory()->for($programB)->create([
        'school_id' => $this->school->id,
        'code' => 'NSTP 1',
        'title' => 'National Service Training Program I',
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageCurriculumSubjectTool::class, [
            'action' => 'update',
            'code' => 'NSTP 1',
            'title' => 'Renamed without a program',
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('error', true)
                ->where('message', 'Subject code NSTP 1 exists in more than one program. Pass course_id or course_code to identify the program.')
                ->etc();
        });

    expect($subjectA->fresh()->title)->toBe('National Service Training Program I');
});

it('refuses to resolve a subject code when the named program does not exist', function (): void {
    config(['api.mcp.write_enabled' => true]);
    $this->staff->createToken('Staff Agent', ['mcp:read', 'mcp:write']);
    $this->staff->givePermissionTo(['View:Subject', 'Update:Subject']);

    $program = Course::factory()->create(['school_id' => $this->school->id, 'code' => 'BSDS']);
    $subject = Subject::factory()->for($program)->create([
        'school_id' => $this->school->id,
        'code' => 'NSTP 1',
        'title' => 'National Service Training Program I',
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageCurriculumSubjectTool::class, [
            'action' => 'update',
            'code' => 'NSTP 1',
            'course_code' => 'DOES-NOT-EXIST',
            'title' => 'Renamed through a program that does not exist',
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('error', true)
                ->where('message', 'Subject not found.')
                ->etc();
        });

    expect($subject->fresh()->title)->toBe('National Service Training Program I');
});

it('refuses to create a class for a subject code that more than one program uses', function (): void {
    config(['api.mcp.write_enabled' => true]);
    $this->staff->createToken('Staff Agent', ['mcp:read', 'mcp:write']);
    $this->staff->givePermissionTo(['View:Subject', 'View:Classes', 'Create:Classes', 'Update:Classes']);

    $programA = Course::factory()->create(['school_id' => $this->school->id, 'code' => 'BSDS']);
    $programB = Course::factory()->create(['school_id' => $this->school->id, 'code' => 'BSIT']);

    Subject::factory()->for($programA)->create([
        'school_id' => $this->school->id,
        'code' => 'NSTP 1',
        'title' => 'National Service Training Program I',
    ]);
    Subject::factory()->for($programB)->create([
        'school_id' => $this->school->id,
        'code' => 'NSTP 1',
        'title' => 'National Service Training Program I',
    ]);

    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageClassScheduleTool::class, [
            'action' => 'create_class',
            'subject_code' => 'NSTP 1',
            'section' => 'NSTP-1A',
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('error', true)
                ->where('message', 'Subject code NSTP 1 exists in more than one program. Pass a program to identify the subject.')
                ->etc();
        });

    expect(Classes::query()->where('section', 'NSTP-1A')->count())->toBe(0);
});

it('keeps a subject code that another program of the school already uses', function (): void {
    config(['api.mcp.write_enabled' => true]);
    $this->staff->createToken('Staff Agent', ['mcp:read', 'mcp:write']);
    $this->staff->givePermissionTo(['View:Subject', 'Update:Subject', 'Create:Subject']);

    $program = Course::factory()->create(['school_id' => $this->school->id, 'code' => 'BSDS', 'title' => 'Data Science']);
    $otherProgram = Course::factory()->create(['school_id' => $this->school->id, 'code' => 'BSIT', 'title' => 'Information Technology']);

    $existing = Subject::factory()->for($otherProgram)->create([
        'school_id' => $this->school->id,
        'code' => 'NSTP 1',
        'title' => 'National Service Training Program I',
    ]);

    // A subject code is unique inside the program it belongs to. The upsert
    // has to leave the subject of the other program alone.
    $response = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageCurriculumSubjectTool::class, [
            'action' => 'batch_upsert',
            'subjects' => [[
                'code' => 'NSTP 1',
                'title' => 'National Service Training Program I',
                'units' => 3,
                'lecture' => 2,
                'laboratory' => 1,
                'academic_year' => 1,
                'semester' => 1,
                'course_code' => 'BSDS',
            ]],
        ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('created_count', 1)
                ->where('updated_count', 0)
                ->etc();
        });

    expect($existing->fresh()->course_id)->toBe($otherProgram->id)
        ->and($existing->fresh()->title)->toBe('National Service Training Program I')
        ->and(Subject::query()->where('code', 'NSTP 1')->where('course_id', $program->id)->count())->toBe(1);
});

it('performs curriculum subject and class schedule management via MCP', function (): void {
    config(['api.mcp.write_enabled' => true]);
    $this->staff->createToken('Staff Agent', ['mcp:read', 'mcp:write']);
    Permission::firstOrCreate(['name' => 'Create:Room', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'Create:Classes', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'Delete:Classes', 'guard_name' => 'web']);
    $this->staff->givePermissionTo(['View:Subject', 'Create:Subject', 'Update:Subject', 'View:Classes', 'Create:Classes', 'Update:Classes', 'Delete:Classes', 'View:Room', 'Create:Room', 'Update:Room']);

    $course = Course::factory()->create(['code' => 'BSDS', 'title' => 'Data Science']);

    // Manage room
    $roomResponse = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageRoomTool::class, [
            'action' => 'create',
            'name' => 'Analytics Lab 1',
        ]);
    $roomResponse->assertOk();
    $room = App\Models\Room::query()->where('name', 'Analytics Lab 1')->firstOrFail();

    // Create subject
    $subjectResponse = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageCurriculumSubjectTool::class, [
            'action' => 'create',
            'code' => 'DS101',
            'title' => 'Introduction to Data Science',
            'units' => 3,
            'academic_year' => 1,
            'semester' => 1,
            'course_code' => 'BSDS',
        ]);
    $subjectResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('subject.code', 'DS101')
                ->etc();
        });

    // Create class schedule
    $classResponse = KoAkademyServer::actingAs($this->staff)
        ->tool(App\Mcp\Tools\ManageClassScheduleTool::class, [
            'action' => 'create_class',
            'subject_code' => 'DS101',
            'section' => 'BSDS-1A',
            'room_id' => $room->id,
            'day_of_week' => 'Wednesday',
            'start_time' => '13:00',
            'end_time' => '15:00',
        ]);

    $classResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('action', 'create_class')
                ->where('class.subject_code', 'DS101')
                ->etc();
        });
});
