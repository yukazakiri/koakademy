<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\InvestigateStudentEnrollmentTool;
use App\Mcp\Tools\InvestigateStudentFinancesTool;
use App\Mcp\Tools\ManageClassScheduleTool;
use App\Mcp\Tools\ManageEnrollmentTool;
use App\Mcp\Tools\ManageStudentTool;
use App\Mcp\Tools\ManageSubjectEnrollmentTool;
use App\Mcp\Tools\UpdateSubjectEnrollmentGradeTool;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Department;
use App\Models\GeneralSetting;
use App\Models\GradeRelease;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request as McpRequest;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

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

    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);

    app(TenantContext::class)->setCurrentSchool($this->school);

    $permissions = [
        'ViewAny:Student',
        'View:Student',
        'Create:Student',
        'Update:Student',
        'Delete:Student',
        'Restore:Student',
        'ViewAny:StudentEnrollment',
        'View:StudentEnrollment',
        'Create:StudentEnrollment',
        'Update:StudentEnrollment',
        'Delete:StudentEnrollment',
        'Restore:StudentEnrollment',
        'View:Cashier',
        'view_tuition_fees',
        'manage_tuition_fees',
        'ViewAny:Classes',
        'View:Classes',
        'Update:Classes',
    ];

    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $this->admin->givePermissionTo($permissions);

    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

    $this->token = $this->admin->createToken('Admin Agent', ['mcp:read', 'mcp:write']);
});

it('soft deletes and restores student record via ManageStudentTool', function (): void {
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'first_name' => 'Arthur',
        'last_name' => 'Dent',
    ]);

    // Soft delete requires explicit confirm=true (returns preview without confirm)
    $deletePreview = KoAkademyServer::actingAs($this->admin)
        ->tool(ManageStudentTool::class, [
            'action' => 'soft_delete',
            'student_id' => (string) $student->id,
            'reason' => 'Duplicate record created accidentally',
        ]);
    $deletePreview->assertOk()->assertStructuredContent(fn ($json) => $json->where('confirmation_required', true)->etc());
    expect($student->fresh()->trashed())->toBeFalse();

    $deleteResponse = KoAkademyServer::actingAs($this->admin)
        ->tool(ManageStudentTool::class, [
            'action' => 'soft_delete',
            'student_id' => (string) $student->id,
            'reason' => 'Duplicate record created accidentally',
            'confirm' => true,
        ]);

    $deleteResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('action', 'soft_delete')
                ->etc();
        });

    expect($student->fresh()->trashed())->toBeTrue();

    // Inspect with trashed
    $getResponse = KoAkademyServer::actingAs($this->admin)
        ->tool(ManageStudentTool::class, [
            'action' => 'get',
            'student_id' => (string) $student->id,
            'include_trashed' => true,
        ]);

    $getResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('found', true)
                ->where('is_trashed', true)
                ->etc();
        });

    // Restore
    $restoreResponse = KoAkademyServer::actingAs($this->admin)
        ->tool(ManageStudentTool::class, [
            'action' => 'restore',
            'student_id' => (string) $student->id,
        ]);

    $restoreResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('action', 'restore')
                ->etc();
        });

    expect($student->fresh()->trashed())->toBeFalse();
});

it('previews and transfers records from one student to another', function (): void {
    $dept = Department::factory()->create();
    $course = Course::factory()->create(['department_id' => $dept->id]);

    $studentA = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
    ]);

    $studentB = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $studentA->id,
        'school_id' => $this->school->id,
        'course_id' => $course->id,
    ]);

    $subject = Subject::factory()->create(['course_id' => $course->id]);
    SubjectEnrollment::factory()->create([
        'student_id' => $studentA->id,
        'enrollment_id' => $enrollment->id,
        'subject_id' => $subject->id,
        'school_id' => $this->school->id,
    ]);

    // Preview
    $previewResponse = KoAkademyServer::actingAs($this->admin)
        ->tool(ManageStudentTool::class, [
            'action' => 'transfer_records',
            'student_id' => (string) $studentA->id,
            'target_student_id' => (string) $studentB->id,
            'preview' => true,
        ]);

    $previewResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('action', 'transfer_records_preview')
                ->where('records_to_transfer.enrollments_count', 1)
                ->where('records_to_transfer.subject_enrollments_count', 1)
                ->etc();
        });

    // Execute transfer with confirm=true
    $transferResponse = KoAkademyServer::actingAs($this->admin)
        ->tool(ManageStudentTool::class, [
            'action' => 'transfer_records',
            'student_id' => (string) $studentA->id,
            'target_student_id' => (string) $studentB->id,
            'confirm' => true,
            'reason' => 'Consolidating duplicated identity profiles',
        ]);

    $transferResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('transferred.enrollments', 1)
                ->where('transferred.subject_enrollments', 1)
                ->etc();
        });

    expect($enrollment->fresh()->student_id)->toBe($studentB->id);
});

it('manages enrollment lifecycle including soft delete and restore via ManageEnrollmentTool', function (): void {
    $dept = Department::factory()->create();
    $course = Course::factory()->create(['department_id' => $dept->id, 'code' => 'BSCS']);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
    ]);

    // Create enrollment
    $createResponse = KoAkademyServer::actingAs($this->admin)
        ->tool(ManageEnrollmentTool::class, [
            'action' => 'create',
            'student_id' => (string) $student->id,
            'course_code' => 'BSCS',
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'status' => 'enrolled',
            'downpayment' => 3000,
        ]);

    $createResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('action', 'create')
                ->where('enrollment.school_year', '2025 - 2026')
                ->etc();
        });

    $enrollment = StudentEnrollment::query()->where('student_id', (string) $student->id)->first();
    expect($enrollment)->not->toBeNull();
    $enrollmentId = $enrollment->id;

    // Update status
    $statusResponse = KoAkademyServer::actingAs($this->admin)
        ->tool(ManageEnrollmentTool::class, [
            'action' => 'update_status',
            'enrollment_id' => $enrollmentId,
            'status' => 'cancelled',
            'reason' => 'Student opted for leave of absence',
        ]);

    $statusResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('new_status', 'cancelled')
                ->etc();
        });

    // Soft delete enrollment requires confirm=true
    $deleteResponse = KoAkademyServer::actingAs($this->admin)
        ->tool(ManageEnrollmentTool::class, [
            'action' => 'soft_delete',
            'enrollment_id' => $enrollmentId,
            'reason' => 'Testing deletion',
            'confirm' => true,
        ]);

    $deleteResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('action', 'soft_delete')
                ->etc();
        });

    $enrollmentModel = StudentEnrollment::withTrashed()->find($enrollmentId);
    expect($enrollmentModel->trashed())->toBeTrue();

    // Restore enrollment
    $restoreResponse = KoAkademyServer::actingAs($this->admin)
        ->tool(ManageEnrollmentTool::class, [
            'action' => 'restore',
            'enrollment_id' => $enrollmentId,
        ]);

    $restoreResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('action', 'restore')
                ->etc();
        });

    expect($enrollmentModel->fresh()->trashed())->toBeFalse();
});

it('manages subject enrollments including grades and details via ManageSubjectEnrollmentTool', function (): void {
    $dept = Department::factory()->create();
    $course = Course::factory()->create(['department_id' => $dept->id]);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => (string) $student->id,
        'school_id' => $this->school->id,
        'course_id' => $course->id,
    ]);

    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CS101']);

    // Enroll in subject
    $enrollResponse = KoAkademyServer::actingAs($this->admin)
        ->tool(ManageSubjectEnrollmentTool::class, [
            'action' => 'enroll',
            'student_id' => (string) $student->id,
            'enrollment_id' => $enrollment->id,
            'subject_code' => 'CS101',
            'is_modular' => false,
            'lecture_fee' => 1500,
        ]);

    $enrollResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('action', 'enroll')
                ->where('subject_enrollment.subject_code', 'CS101')
                ->etc();
        });

    $subjectEnrollment = SubjectEnrollment::query()->where('student_id', $student->id)->first();
    expect($subjectEnrollment)->not->toBeNull();
    $subjectEnrollmentId = $subjectEnrollment->id;

    // Update grade
    $gradeResponse = KoAkademyServer::actingAs($this->admin)
        ->tool(ManageSubjectEnrollmentTool::class, [
            'action' => 'update_grade',
            'subject_enrollment_id' => $subjectEnrollmentId,
            'grade' => 1.5,
            'grade_symbol' => '1.50',
            'remarks' => 'Passed',
        ]);

    $gradeResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('subject_enrollment.grade', 1.5)
                ->where('subject_enrollment.remarks', 'Passed')
                ->etc();
        });

    // Drop subject
    $dropResponse = KoAkademyServer::actingAs($this->admin)
        ->tool(ManageSubjectEnrollmentTool::class, [
            'action' => 'drop',
            'subject_enrollment_id' => $subjectEnrollmentId,
            'reason' => 'Schedule adjustment',
        ]);

    $dropResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('action', 'drop')
                ->etc();
        });

    expect(SubjectEnrollment::query()->find($subjectEnrollmentId))->toBeNull();
});

it('investigates enrollment records detecting prerequisite violations and duplicate subjects', function (): void {
    $dept = Department::factory()->create();
    $course = Course::factory()->create(['department_id' => $dept->id]);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => (string) $student->id,
        'school_id' => $this->school->id,
        'course_id' => $course->id,
    ]);

    // Subject with prerequisite CS101 that the student has NOT passed
    $advancedSubject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'CS102',
        'pre_riquisite' => 'CS101',
    ]);

    // Enroll in CS102
    SubjectEnrollment::factory()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'subject_id' => $advancedSubject->id,
        'school_id' => $this->school->id,
    ]);

    // Also add duplicate enrollment for CS102
    SubjectEnrollment::factory()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'subject_id' => $advancedSubject->id,
        'school_id' => $this->school->id,
    ]);

    $investigationResponse = KoAkademyServer::actingAs($this->admin)
        ->tool(InvestigateStudentEnrollmentTool::class, [
            'student_id' => (string) $student->id,
        ]);

    $investigationResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('investigation_type', 'enrollment_records_audit')
                ->where('status', 'critical_attention_required')
                ->where('critical_issues', 3) // 2 prereq violations (both instances) + 1 duplicate enrollment
                ->etc();
        });
});

it('investigates finances detecting balance desynchronization and status mismatch', function (): void {
    $dept = Department::factory()->create();
    $course = Course::factory()->create(['department_id' => $dept->id]);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => (string) $student->id,
        'school_id' => $this->school->id,
        'course_id' => $course->id,
    ]);

    // Create a corrupted tuition ledger where stored balance does not equal overall_tuition - paid
    StudentTuition::create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'overall_tuition' => 25000,
        'total_balance' => 10000, // Should be 25000 since paid=0!
        'paid' => 0,
        'status' => 'Paid', // Marked 'Paid' when balance is actually due!
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);

    $investigationResponse = KoAkademyServer::actingAs($this->admin)
        ->tool(InvestigateStudentFinancesTool::class, [
            'student_id' => (string) $student->id,
        ]);

    $investigationResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('investigation_type', 'financial_ledger_audit')
                ->where('discrepancies_found', 2) // balance desync + status mismatch
                ->where('critical_discrepancies', 1)
                ->etc();
        });
});

it('enforces published grade-release lock on UpdateSubjectEnrollmentGradeTool including soft-deleted student and parent enrollment fallback', function (): void {
    Permission::firstOrCreate(['name' => 'Manage:GradeRelease', 'guard_name' => 'web']);

    $dept = Department::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create(['department_id' => $dept->id, 'school_id' => $this->school->id]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CS401']);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => (string) $student->id,
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $directSubjectEnrollment = SubjectEnrollment::factory()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'subject_id' => $subject->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'grade' => 88.0,
        'remarks' => 'Passed',
    ]);

    // Blank school_year / zero semester on SubjectEnrollment must fall back to parent StudentEnrollment
    $fallbackSubjectEnrollment = SubjectEnrollment::factory()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'subject_id' => $subject->id,
        'school_id' => $this->school->id,
        'school_year' => '',
        'semester' => 0,
        'grade' => 84.0,
        'remarks' => 'Passed',
    ]);

    GradeRelease::query()->create([
        'student_id' => $student->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'snapshot' => [
            'subjects' => [
                (string) $directSubjectEnrollment->id => ['grade' => 88.0, 'remarks' => 'Passed'],
                (string) $fallbackSubjectEnrollment->id => ['grade' => 84.0, 'remarks' => 'Passed'],
            ],
            'classes' => [],
        ],
        'revision' => 1,
        'published_by' => $this->admin->id,
        'published_at' => now(),
    ]);

    $registrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->school->id,
    ]);
    $registrar->givePermissionTo(['Update:StudentEnrollment']);
    $registrarToken = $registrar->createToken('Registrar Write', ['mcp:read', 'mcp:write']);
    $registrar->withAccessToken($registrarToken->accessToken);

    // Active student: blocked without Manage:GradeRelease
    KoAkademyServer::actingAs($registrar)
        ->tool(UpdateSubjectEnrollmentGradeTool::class, [
            'subject_enrollment_id' => $directSubjectEnrollment->id,
            'grade' => 95.0,
            'idempotency_key' => 'grade-lock-active-1',
        ])
        ->assertHasErrors(['published and locked']);
    expect((float) $directSubjectEnrollment->fresh()->grade)->toBe(88.0);

    // Soft-deleted student + soft-deleted parent enrollment: lock MUST still enforce via withTrashed() fallback
    $enrollment->delete();
    $student->delete();
    expect($student->fresh()->trashed())->toBeTrue()
        ->and($enrollment->fresh()->trashed())->toBeTrue();

    KoAkademyServer::actingAs($registrar)
        ->tool(UpdateSubjectEnrollmentGradeTool::class, [
            'subject_enrollment_id' => $fallbackSubjectEnrollment->id,
            'grade' => 96.0,
            'idempotency_key' => 'grade-lock-trashed-1',
        ])
        ->assertHasErrors(['published and locked']);
    expect((float) $fallbackSubjectEnrollment->fresh()->grade)->toBe(84.0);

    // Caller with Manage:GradeRelease is allowed to modify published grade
    $registrar->givePermissionTo('Manage:GradeRelease');
    KoAkademyServer::actingAs($registrar)
        ->tool(UpdateSubjectEnrollmentGradeTool::class, [
            'subject_enrollment_id' => $fallbackSubjectEnrollment->id,
            'grade' => 96.0,
            'idempotency_key' => 'grade-lock-allowed-1',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('grade', 96)->etc());
    expect((float) $fallbackSubjectEnrollment->fresh()->grade)->toBe(96.0);

    // Platform SuperAdmin can bypass without explicit Manage:GradeRelease permission
    $superAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $this->school->id,
    ]);
    $superAdmin->assignRole('super_admin');
    $superToken = $superAdmin->createToken('SuperAdmin Write', ['mcp:read', 'mcp:write']);
    $superAdmin->withAccessToken($superToken->accessToken);

    KoAkademyServer::actingAs($superAdmin)
        ->tool(UpdateSubjectEnrollmentGradeTool::class, [
            'subject_enrollment_id' => $directSubjectEnrollment->id,
            'grade' => 94.5,
            'idempotency_key' => 'grade-lock-superadmin-1',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('grade', 94.5)->etc());
    expect((float) $directSubjectEnrollment->fresh()->grade)->toBe(94.5);
});

it('validates finite non-negative downpayment and resolves soft-deleted source students in MCP ManageEnrollmentTool', function (): void {
    $dept = Department::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create(['department_id' => $dept->id, 'school_id' => $this->school->id, 'code' => 'BSIT']);

    $sourceStudent = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
        'student_id' => '2026-8801',
    ]);
    $targetStudent = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
        'student_id' => '2026-8802',
    ]);

    // 1. Reject non-numeric, negative, and non-finite downpayments on create
    foreach (['abc', -250, '1e500'] as $invalidAmount) {
        KoAkademyServer::actingAs($this->admin)
            ->tool(ManageEnrollmentTool::class, [
                'action' => 'create',
                'student_id' => (string) $sourceStudent->id,
                'course_code' => 'BSIT',
                'downpayment' => $invalidAmount,
            ])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('error', true)->etc());
    }
    expect(StudentEnrollment::query()->count())->toBe(0);

    // Direct invocation rejects PHP INF and NAN on create as well
    $this->actingAs($this->admin);
    $this->admin->withAccessToken($this->token->accessToken);
    $directTool = new ManageEnrollmentTool;
    foreach ([INF, NAN] as $nonFinite) {
        $resp = $directTool->handle(new McpRequest([
            'action' => 'create',
            'student_id' => (string) $sourceStudent->id,
            'course_code' => 'BSIT',
            'downpayment' => $nonFinite,
        ]));
        expect($resp->getStructuredContent()['error'] ?? false)->toBeTrue();
    }
    expect(StudentEnrollment::query()->count())->toBe(0);

    // Create a valid enrollment, then test invalid downpayments on update
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => (string) $sourceStudent->id,
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'downpayment' => 1200,
    ]);

    foreach (['abc', -50, '1e500', null] as $invalidAmount) {
        KoAkademyServer::actingAs($this->admin)
            ->tool(ManageEnrollmentTool::class, [
                'action' => 'update',
                'enrollment_id' => $enrollment->id,
                'downpayment' => $invalidAmount,
            ])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('error', true)->etc());
        expect((float) $enrollment->fresh()->downpayment)->toBe(1200.0);
    }

    foreach ([INF, NAN] as $nonFinite) {
        $resp = $directTool->handle(new McpRequest([
            'action' => 'update',
            'enrollment_id' => $enrollment->id,
            'downpayment' => $nonFinite,
        ]));
        expect($resp->getStructuredContent()['error'] ?? false)->toBeTrue();
        expect((float) $enrollment->fresh()->downpayment)->toBe(1200.0);
    }

    // 2. Transfer from soft-deleted source student (both active and soft-deleted enrollments) works via withTrashed()
    $activeEnrollmentOnTrashedStudent = StudentEnrollment::factory()->create([
        'student_id' => (string) $sourceStudent->id,
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 2,
    ]);

    $enrollment->delete();
    $sourceStudent->delete();
    expect($sourceStudent->fresh()->trashed())->toBeTrue();

    // Preview on active enrollment belonging to soft-deleted source student
    KoAkademyServer::actingAs($this->admin)
        ->tool(ManageEnrollmentTool::class, [
            'action' => 'transfer_to_student',
            'enrollment_id' => $activeEnrollmentOnTrashedStudent->id,
            'target_student_id' => (string) $targetStudent->id,
            'preview' => true,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('success', true)
            ->where('action', 'transfer_enrollment_preview')
            ->where('records_to_transfer.enrollments_count', 1)
            ->etc());

    // Commit transfer on soft-deleted enrollment belonging to soft-deleted source student
    KoAkademyServer::actingAs($this->admin)
        ->tool(ManageEnrollmentTool::class, [
            'action' => 'transfer_to_student',
            'enrollment_id' => $enrollment->id,
            'target_student_id' => (string) $targetStudent->id,
            'confirm' => true,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('success', true)->where('transferred.enrollments', 1)->etc());

    expect((int) $enrollment->fresh()->student_id)->toBe($targetStudent->id);
});

it('keeps destructive MCP tools in preview mode when confirm="false" or force="false" is passed as a string', function (): void {
    Permission::firstOrCreate(['name' => 'Delete:Classes', 'guard_name' => 'web']);
    $this->admin->givePermissionTo('Delete:Classes');

    $dept = Department::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create(['department_id' => $dept->id, 'school_id' => $this->school->id]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CS501']);

    $sourceStudent = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
    ]);
    $targetStudent = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => (string) $sourceStudent->id,
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    $subjectEnrollment = SubjectEnrollment::factory()->create([
        'student_id' => $sourceStudent->id,
        'enrollment_id' => $enrollment->id,
        'subject_id' => $subject->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $class = Classes::factory()->create([
        'school_id' => $this->school->id,
        'subject_id' => $subject->id,
        'subject_code' => 'CS501',
        'section' => 'A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    ClassEnrollment::query()->create([
        'student_id' => $sourceStudent->id,
        'class_id' => $class->id,
        'school_id' => $this->school->id,
        'status' => true,
    ]);

    // 1. ManageStudentTool: soft_delete and transfer_records with confirm='false' stay in preview
    KoAkademyServer::actingAs($this->admin)
        ->tool(ManageStudentTool::class, [
            'action' => 'soft_delete',
            'student_id' => (string) $sourceStudent->id,
            'confirm' => 'false',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('action', 'soft_delete_preview')
            ->where('confirmation_required', true)
            ->etc());
    expect($sourceStudent->fresh()->trashed())->toBeFalse();

    KoAkademyServer::actingAs($this->admin)
        ->tool(ManageStudentTool::class, [
            'action' => 'transfer_records',
            'student_id' => (string) $sourceStudent->id,
            'target_student_id' => (string) $targetStudent->id,
            'preview' => 'false',
            'confirm' => 'false',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('action', 'transfer_records_preview')
            ->where('confirmation_required', true)
            ->etc());
    expect((int) $enrollment->fresh()->student_id)->toBe($sourceStudent->id);

    // 2. ManageEnrollmentTool: soft_delete and transfer_to_student with confirm='false' stay in preview
    KoAkademyServer::actingAs($this->admin)
        ->tool(ManageEnrollmentTool::class, [
            'action' => 'soft_delete',
            'enrollment_id' => $enrollment->id,
            'confirm' => 'false',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('action', 'soft_delete_preview')
            ->where('confirmation_required', true)
            ->etc());
    expect($enrollment->fresh()->trashed())->toBeFalse();

    KoAkademyServer::actingAs($this->admin)
        ->tool(ManageEnrollmentTool::class, [
            'action' => 'transfer_to_student',
            'enrollment_id' => $enrollment->id,
            'target_student_id' => (string) $targetStudent->id,
            'preview' => 'false',
            'confirm' => 'false',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('action', 'transfer_enrollment_preview')
            ->where('confirmation_required', true)
            ->etc());
    expect((int) $enrollment->fresh()->student_id)->toBe($sourceStudent->id);

    // 3. ManageSubjectEnrollmentTool: delete and transfer_to_student with confirm='false' stay in preview
    KoAkademyServer::actingAs($this->admin)
        ->tool(ManageSubjectEnrollmentTool::class, [
            'action' => 'delete',
            'subject_enrollment_id' => $subjectEnrollment->id,
            'confirm' => 'false',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('action', 'delete_preview')
            ->where('confirmation_required', true)
            ->etc());
    expect(SubjectEnrollment::query()->find($subjectEnrollment->id))->not->toBeNull();

    KoAkademyServer::actingAs($this->admin)
        ->tool(ManageSubjectEnrollmentTool::class, [
            'action' => 'transfer_to_student',
            'subject_enrollment_id' => $subjectEnrollment->id,
            'target_student_id' => (string) $targetStudent->id,
            'confirm' => 'false',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('action', 'transfer_subject_preview')
            ->where('confirmation_required', true)
            ->etc());
    expect((int) $subjectEnrollment->fresh()->student_id)->toBe($sourceStudent->id);

    // 4. ManageClassScheduleTool: delete_class with force='false', confirm='false' rejects; force=true, confirm='false' previews
    KoAkademyServer::actingAs($this->admin)
        ->tool(ManageClassScheduleTool::class, [
            'action' => 'delete_class',
            'class_id' => $class->id,
            'force' => 'false',
            'confirm' => 'false',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('error', true)->etc());
    expect(Classes::query()->find($class->id))->not->toBeNull();

    KoAkademyServer::actingAs($this->admin)
        ->tool(ManageClassScheduleTool::class, [
            'action' => 'delete_class',
            'class_id' => $class->id,
            'force' => true,
            'confirm' => 'false',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('action', 'delete_class_preview')
            ->where('confirmation_required', true)
            ->etc());
    expect(Classes::query()->find($class->id))->not->toBeNull();

    // 5. include_trashed='false' does not expose soft-deleted students or enrollments
    $enrollment->delete();
    $sourceStudent->delete();

    KoAkademyServer::actingAs($this->admin)
        ->tool(ManageStudentTool::class, [
            'action' => 'get',
            'student_id' => (string) $sourceStudent->id,
            'include_trashed' => 'false',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('found', false)->etc());

    KoAkademyServer::actingAs($this->admin)
        ->tool(ManageEnrollmentTool::class, [
            'action' => 'get',
            'enrollment_id' => $enrollment->id,
            'include_trashed' => 'false',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('found', false)->etc());
});

it('rejects non-finite and invalid grade values cleanly in UpdateSubjectEnrollmentGradeTool and MCP ManageSubjectEnrollmentTool', function (): void {
    $dept = Department::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create(['department_id' => $dept->id, 'school_id' => $this->school->id]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CS502']);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
    ]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => (string) $student->id,
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    $subjectEnrollment = SubjectEnrollment::factory()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'subject_id' => $subject->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'grade' => 87.5,
        'remarks' => 'Passed',
    ]);

    // 1. UpdateSubjectEnrollmentGradeTool rejects NAN / INF floats with ValidationException (not ErrorException)
    $this->actingAs($this->admin);
    $gradeTool = new UpdateSubjectEnrollmentGradeTool;
    foreach ([NAN, INF, -INF] as $idx => $nonFinite) {
        expect(fn () => $gradeTool->handle(new McpRequest([
            'subject_enrollment_id' => $subjectEnrollment->id,
            'grade' => $nonFinite,
            'idempotency_key' => "non-finite-grade-{$idx}",
        ])))->toThrow(ValidationException::class);
    }
    expect((float) $subjectEnrollment->fresh()->grade)->toBe(87.5);

    // Also rejects out-of-range / non-numeric grades via server dispatch
    foreach (['abc', -1, 101] as $idx => $invalid) {
        KoAkademyServer::actingAs($this->admin)
            ->tool(UpdateSubjectEnrollmentGradeTool::class, [
                'subject_enrollment_id' => $subjectEnrollment->id,
                'grade' => $invalid,
                'idempotency_key' => "invalid-grade-{$idx}",
            ])
            ->assertHasErrors();
    }
    expect((float) $subjectEnrollment->fresh()->grade)->toBe(87.5);

    // 2. MCP ManageSubjectEnrollmentTool rejects NAN, INF, negative, and non-numeric grade strings cleanly
    $manageTool = new ManageSubjectEnrollmentTool;
    foreach ([NAN, INF, -5, 'abc'] as $invalidGrade) {
        $response = $manageTool->handle(new McpRequest([
            'action' => 'update_grade',
            'subject_enrollment_id' => $subjectEnrollment->id,
            'grade' => $invalidGrade,
        ]));
        expect(json_decode((string) $response->responses()->first()->content(), true)['error'] ?? false)->toBeTrue();
    }
    expect((float) $subjectEnrollment->fresh()->grade)->toBe(87.5);
});
