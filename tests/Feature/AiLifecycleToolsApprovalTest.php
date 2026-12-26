<?php

declare(strict_types=1);

use App\Ai\Mcp\ResilientMcpServerTool;
use App\Ai\Tools\InvestigateStudentEnrollmentTool;
use App\Ai\Tools\InvestigateStudentFinancesTool;
use App\Ai\Tools\ManageClassScheduleTool as AiManageClassScheduleTool;
use App\Ai\Tools\ManageEnrollmentTool as AiManageEnrollmentTool;
use App\Ai\Tools\ManageStudentTool as AiManageStudentTool;
use App\Ai\Tools\ManageSubjectEnrollmentTool as AiManageSubjectEnrollmentTool;
use App\Enums\UserRole;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\Admin\ManageHelpTicketTool;
use App\Mcp\Tools\ApplyApprovedCurriculumImportTool;
use App\Mcp\Tools\DropStudentSubjectEnrollmentTool;
use App\Mcp\Tools\EnrollStudentSubjectTool;
use App\Mcp\Tools\Faculty\GradeAssignmentSubmissionTool;
use App\Mcp\Tools\Faculty\RecordClassAttendanceSessionTool;
use App\Mcp\Tools\ManageEnrollmentTool as McpManageEnrollmentTool;
use App\Mcp\Tools\ManageStudentTool as McpManageStudentTool;
use App\Mcp\Tools\ManageSubjectEnrollmentTool as McpManageSubjectEnrollmentTool;
use App\Mcp\Tools\Student\ManageMyCredentialRequestTool;
use App\Mcp\Tools\Student\ManageMyHelpTicketTool;
use App\Mcp\Tools\Student\PlanAndSubmitContinuingEnrollmentTool;
use App\Mcp\Tools\Student\ToggleCampusEventRsvpTool;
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
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Tools\Request as AiRequest;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    config(['activitylog.enabled' => false]);

    $this->school = School::factory()->create();

    $this->settings = GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'KoAkademy AI Test School',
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
        'view_tuition_fees',
        'View:Cashier',
    ];

    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    $this->admin->assignRole('super_admin');
});

it('requires user approval for destructive and transferring actions in AI ManageStudentTool', function (): void {
    $tool = new AiManageStudentTool;

    $reflector = new ReflectionClass($tool);
    $needsApproval = $reflector->getMethod('needsApproval');
    $needsApproval->setAccessible(true);

    // Soft delete requires approval
    $approvalDelete = $needsApproval->invoke($tool, new AiRequest([
        'action' => 'soft_delete',
        'student_id' => '101',
    ]));
    expect($approvalDelete)->toBeInstanceOf(Approval::class)
        ->and($approvalDelete->reason)->toContain('Soft-delete student #101');

    // Restore requires approval
    $approvalRestore = $needsApproval->invoke($tool, new AiRequest([
        'action' => 'restore',
        'student_id' => '101',
    ]));
    expect($approvalRestore)->toBeInstanceOf(Approval::class)
        ->and($approvalRestore->reason)->toContain('Restore soft-deleted student record #101');

    // Transfer records requires approval (when preview is false)
    $approvalTransfer = $needsApproval->invoke($tool, new AiRequest([
        'action' => 'transfer_records',
        'student_id' => '101',
        'target_student_id' => '202',
    ]));
    expect($approvalTransfer)->toBeInstanceOf(Approval::class)
        ->and($approvalTransfer->reason)->toContain('Permanently transfer');

    // Transfer preview does NOT require approval
    $previewCheck = $needsApproval->invoke($tool, new AiRequest([
        'action' => 'transfer_records',
        'student_id' => '101',
        'target_student_id' => '202',
        'preview' => true,
    ]));
    expect($previewCheck)->toBeFalse();

    // Get does NOT require approval
    $getCheck = $needsApproval->invoke($tool, new AiRequest([
        'action' => 'get',
        'student_id' => '101',
    ]));
    expect($getCheck)->toBeFalse();
});

it('requires user approval for mutations in AI ManageEnrollmentTool', function (): void {
    $tool = new AiManageEnrollmentTool;

    $reflector = new ReflectionClass($tool);
    $needsApproval = $reflector->getMethod('needsApproval');
    $needsApproval->setAccessible(true);

    // Create requires approval
    $createApproval = $needsApproval->invoke($tool, new AiRequest([
        'action' => 'create',
        'student_id' => '101',
    ]));
    expect($createApproval)->toBeInstanceOf(Approval::class)
        ->and($createApproval->reason)->toContain('Create new official enrollment record');

    // Soft delete requires approval
    $deleteApproval = $needsApproval->invoke($tool, new AiRequest([
        'action' => 'soft_delete',
        'enrollment_id' => 55,
    ]));
    expect($deleteApproval)->toBeInstanceOf(Approval::class)
        ->and($deleteApproval->reason)->toContain('Soft-delete enrollment record #55');

    // Restore requires approval
    $restoreApproval = $needsApproval->invoke($tool, new AiRequest([
        'action' => 'restore',
        'enrollment_id' => 55,
    ]));
    expect($restoreApproval)->toBeInstanceOf(Approval::class)
        ->and($restoreApproval->reason)->toContain('Restore soft-deleted enrollment record #55');

    // Transfer requires approval
    $transferApproval = $needsApproval->invoke($tool, new AiRequest([
        'action' => 'transfer_to_student',
        'enrollment_id' => 55,
        'target_student_id' => '202',
    ]));
    expect($transferApproval)->toBeInstanceOf(Approval::class)
        ->and($transferApproval->reason)->toContain('Transfer enrollment #55 to student 202');
});

it('requires user approval for mutations in AI ManageSubjectEnrollmentTool', function (): void {
    $tool = new AiManageSubjectEnrollmentTool;

    $reflector = new ReflectionClass($tool);
    $needsApproval = $reflector->getMethod('needsApproval');
    $needsApproval->setAccessible(true);

    $enrollApproval = $needsApproval->invoke($tool, new AiRequest([
        'action' => 'enroll',
        'student_id' => '101',
        'subject_code' => 'CS101',
    ]));
    expect($enrollApproval)->toBeInstanceOf(Approval::class)
        ->and($enrollApproval->reason)->toContain('Enroll student 101 into subject CS101');

    $dropApproval = $needsApproval->invoke($tool, new AiRequest([
        'action' => 'drop',
        'subject_enrollment_id' => 42,
    ]));
    expect($dropApproval)->toBeInstanceOf(Approval::class)
        ->and($dropApproval->reason)->toContain('Drop subject enrollment #42');

    $transferApproval = $needsApproval->invoke($tool, new AiRequest([
        'action' => 'transfer_to_student',
        'subject_enrollment_id' => 42,
        'target_student_id' => '202',
    ]));
    expect($transferApproval)->toBeInstanceOf(Approval::class)
        ->and($transferApproval->reason)->toContain('Transfer subject enrollment #42 to student 202');
});

it('enforces approvals in ResilientMcpServerTool for wrapped MCP tools', function (): void {
    $wrappedEnrollment = new ResilientMcpServerTool(new McpManageEnrollmentTool);
    $wrappedSubject = new ResilientMcpServerTool(new McpManageSubjectEnrollmentTool);
    $wrappedRoom = new ResilientMcpServerTool(new App\Mcp\Tools\ManageRoomTool);

    $reflector = new ReflectionClass(ResilientMcpServerTool::class);
    $needsApproval = $reflector->getMethod('needsApproval');
    $needsApproval->setAccessible(true);

    $enrollmentApproval = $needsApproval->invoke($wrappedEnrollment, new AiRequest([]));
    expect($enrollmentApproval)->toBeInstanceOf(Approval::class)
        ->and($enrollmentApproval->reason)->toContain('modify official registration');

    $subjectApproval = $needsApproval->invoke($wrappedSubject, new AiRequest([]));
    expect($subjectApproval)->toBeInstanceOf(Approval::class)
        ->and($subjectApproval->reason)->toContain('modifies official coursework');

    $roomMutationApproval = $needsApproval->invoke($wrappedRoom, new AiRequest(['action' => 'create', 'name' => 'Room 401']));
    expect($roomMutationApproval)->toBeInstanceOf(Approval::class)
        ->and($roomMutationApproval->reason)->toContain('room or facility');

    $roomReadCheck = $needsApproval->invoke($wrappedRoom, new AiRequest(['action' => 'get']));
    expect($roomReadCheck)->toBeFalse();
});

it('executes AI investigation tools returning structured findings', function (): void {
    $dept = Department::factory()->create();
    $course = Course::factory()->create(['department_id' => $dept->id]);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
    ]);

    $this->actingAs($this->admin);

    $enrollmentTool = new InvestigateStudentEnrollmentTool;
    $enrollmentResult = json_decode((string) $enrollmentTool->handle(new AiRequest([
        'student_id' => (string) $student->id,
    ])), true);

    expect($enrollmentResult['investigation_type'])->toBe('enrollment_records_audit')
        ->and($enrollmentResult['status'])->toBe('clean');

    $financeTool = new InvestigateStudentFinancesTool;
    $financeResult = json_decode((string) $financeTool->handle(new AiRequest([
        'student_id' => (string) $student->id,
    ])), true);

    expect($financeResult['investigation_type'])->toBe('financial_ledger_audit')
        ->and($financeResult['status'])->toBe('clean');
});

it('never auto-approves high-impact native AI manage actions and gates non-destructive auto-approve behind config and admin role', function (): void {
    $studentTool = new AiManageStudentTool;
    $enrollmentTool = new AiManageEnrollmentTool;
    $subjectTool = new AiManageSubjectEnrollmentTool;

    $invokeNeedsApproval = static function (object $tool, array $payload): Approval|bool {
        $method = (new ReflectionClass($tool))->getMethod('needsApproval');
        $method->setAccessible(true);

        return $method->invoke($tool, new AiRequest($payload));
    };

    $this->actingAs($this->admin);
    session(['ai_auto_approve_actions' => true]);

    // With config disabled (default), even non-destructive updates still require approval
    config(['ai.mcp.allow_non_destructive_auto_approve' => false]);
    expect($invokeNeedsApproval($studentTool, ['action' => 'update', 'student_id' => '101']))
        ->toBeInstanceOf(Approval::class);

    // With config enabled for verified admin, non-destructive update may auto-approve
    config(['ai.mcp.allow_non_destructive_auto_approve' => true]);
    expect($invokeNeedsApproval($studentTool, ['action' => 'update', 'student_id' => '101']))
        ->toBeFalse();

    // High-impact / destructive actions MUST NEVER auto-approve even when config + session flag are true
    expect($invokeNeedsApproval($studentTool, ['action' => 'soft_delete', 'student_id' => '101']))
        ->toBeInstanceOf(Approval::class);
    expect($invokeNeedsApproval($studentTool, ['action' => 'transfer_records', 'student_id' => '101', 'target_student_id' => '202']))
        ->toBeInstanceOf(Approval::class);
    expect($invokeNeedsApproval($enrollmentTool, ['action' => 'soft_delete', 'enrollment_id' => 55]))
        ->toBeInstanceOf(Approval::class);
    expect($invokeNeedsApproval($subjectTool, ['action' => 'drop', 'subject_enrollment_id' => 42]))
        ->toBeInstanceOf(Approval::class);
    expect($invokeNeedsApproval($subjectTool, ['action' => 'update_grade', 'subject_enrollment_id' => 42]))
        ->toBeInstanceOf(Approval::class);

    // Non-admin callers can never auto-approve even when config + session flag are true
    $studentUser = User::factory()->create(['role' => UserRole::Student, 'school_id' => $this->school->id]);
    $this->actingAs($studentUser);
    expect($invokeNeedsApproval($studentTool, ['action' => 'update', 'student_id' => '101']))
        ->toBeInstanceOf(Approval::class);
});

it('does not allow HTTP query preview=1 to bypass transfer approval in native AI Manage tools', function (): void {
    $studentTool = new AiManageStudentTool;
    $enrollmentTool = new AiManageEnrollmentTool;
    $subjectTool = new AiManageSubjectEnrollmentTool;

    $invokeNeedsApproval = static function (object $tool, array $payload): Approval|bool {
        $method = (new ReflectionClass($tool))->getMethod('needsApproval');
        $method->setAccessible(true);

        return $method->invoke($tool, new AiRequest($payload));
    };

    $previousRequest = app('request');
    app()->instance('request', HttpRequest::create('/administrators/ai/chat?preview=1', 'POST'));

    try {
        expect(request()->boolean('preview', false))->toBeTrue();

        // Omitting preview in tool args MUST still require approval despite ?preview=1 on HTTP request
        expect($invokeNeedsApproval($studentTool, [
            'action' => 'transfer_records',
            'student_id' => '101',
            'target_student_id' => '202',
        ]))->toBeInstanceOf(Approval::class);

        expect($invokeNeedsApproval($enrollmentTool, [
            'action' => 'transfer_to_student',
            'enrollment_id' => 55,
            'target_student_id' => '202',
        ]))->toBeInstanceOf(Approval::class);

        expect($invokeNeedsApproval($subjectTool, [
            'action' => 'transfer_to_student',
            'subject_enrollment_id' => 42,
            'target_student_id' => '202',
        ]))->toBeInstanceOf(Approval::class);

        // Explicit preview=false in tool args MUST still require approval
        expect($invokeNeedsApproval($studentTool, [
            'action' => 'transfer_records',
            'student_id' => '101',
            'target_student_id' => '202',
            'preview' => false,
        ]))->toBeInstanceOf(Approval::class);

        // Explicit preview=true in tool args returns false (read-only preview)
        expect($invokeNeedsApproval($studentTool, [
            'action' => 'transfer_records',
            'student_id' => '101',
            'target_student_id' => '202',
            'preview' => true,
        ]))->toBeFalse();
        expect($invokeNeedsApproval($enrollmentTool, [
            'action' => 'transfer_to_student',
            'enrollment_id' => 55,
            'target_student_id' => '202',
            'preview' => true,
        ]))->toBeFalse();
        expect($invokeNeedsApproval($subjectTool, [
            'action' => 'transfer_to_student',
            'subject_enrollment_id' => 42,
            'target_student_id' => '202',
            'preview' => true,
        ]))->toBeFalse();
    } finally {
        app()->instance('request', $previousRequest);
    }
});

it('keeps ManageSubjectEnrollmentTool transfer preview read-only and enforces finance and grade-release lock guards', function (): void {
    foreach (['manage_tuition_fees', 'process_payments', 'Manage:GradeRelease'] as $perm) {
        Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }

    $dept = Department::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create(['department_id' => $dept->id]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CS201']);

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

    $sourceEnrollment = StudentEnrollment::factory()->create([
        'student_id' => (string) $sourceStudent->id,
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $subjectEnrollment = SubjectEnrollment::factory()->create([
        'student_id' => $sourceStudent->id,
        'enrollment_id' => $sourceEnrollment->id,
        'subject_id' => $subject->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'grade' => 1.75,
        'remarks' => 'Passed',
    ]);

    $tool = new AiManageSubjectEnrollmentTool;

    // 1. Transfer preview to a target student with NO existing enrollment MUST create zero StudentEnrollment rows
    $this->actingAs($this->admin);
    $enrollmentCountBefore = StudentEnrollment::query()->count();

    $previewResult = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'transfer_to_student',
        'subject_enrollment_id' => $subjectEnrollment->id,
        'target_student_id' => (string) $targetStudent->id,
        'preview' => true,
    ])), true);

    expect($previewResult['success'] ?? false)->toBeTrue()
        ->and($previewResult['action'] ?? null)->toBe('transfer_subject_preview')
        ->and($previewResult['will_create_target_enrollment'] ?? null)->toBeTrue()
        ->and(array_key_exists('target_enrollment_id', $previewResult))->toBeTrue()
        ->and($previewResult['target_enrollment_id'])->toBeNull()
        ->and(StudentEnrollment::query()->count())->toBe($enrollmentCountBefore)
        ->and($subjectEnrollment->fresh()->student_id)->toBe($sourceStudent->id);

    // 2. Finance guards on enroll and update_details
    $registrarOnly = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->school->id,
    ]);
    $registrarOnly->givePermissionTo('Update:StudentEnrollment');
    $this->actingAs($registrarOnly);

    $enrollFeeDenied = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'enroll',
        'student_id' => (string) $targetStudent->id,
        'subject_id' => $subject->id,
        'lecture_fee' => 1500,
    ])), true);
    expect($enrollFeeDenied['error'] ?? false)->toBeTrue()
        ->and($enrollFeeDenied['message'] ?? '')->toContain('not permitted')
        ->and(StudentEnrollment::query()->count())->toBe($enrollmentCountBefore);

    $enrollExcludeDenied = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'enroll',
        'student_id' => (string) $targetStudent->id,
        'subject_id' => $subject->id,
        'exclude_from_tuition' => true,
    ])), true);
    expect($enrollExcludeDenied['error'] ?? false)->toBeTrue()
        ->and($enrollExcludeDenied['message'] ?? '')->toContain('not permitted');

    $detailsFeeDenied = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'update_details',
        'subject_enrollment_id' => $subjectEnrollment->id,
        'laboratory_fee' => 500,
    ])), true);
    expect($detailsFeeDenied['error'] ?? false)->toBeTrue()
        ->and($detailsFeeDenied['message'] ?? '')->toContain('not permitted');

    // Non-finance details remain allowed for registrar
    $detailsModularAllowed = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'update_details',
        'subject_enrollment_id' => $subjectEnrollment->id,
        'is_modular' => true,
    ])), true);
    expect($detailsModularAllowed['success'] ?? false)->toBeTrue()
        ->and((bool) $subjectEnrollment->fresh()->is_modular)->toBeTrue();

    // Negative fees are rejected even for finance-authorized users
    $financeRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->school->id,
    ]);
    $financeRegistrar->givePermissionTo(['Update:StudentEnrollment', 'manage_tuition_fees']);
    $this->actingAs($financeRegistrar);

    $negativeEnroll = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'enroll',
        'student_id' => (string) $targetStudent->id,
        'subject_id' => $subject->id,
        'lecture_fee' => -100,
    ])), true);
    expect($negativeEnroll['error'] ?? false)->toBeTrue()
        ->and($negativeEnroll['message'] ?? '')->toContain('non-negative');

    $negativeUpdate = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'update_details',
        'subject_enrollment_id' => $subjectEnrollment->id,
        'laboratory_fee' => -50,
    ])), true);
    expect($negativeUpdate['error'] ?? false)->toBeTrue()
        ->and($negativeUpdate['message'] ?? '')->toContain('non-negative');

    $validUpdate = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'update_details',
        'subject_enrollment_id' => $subjectEnrollment->id,
        'lecture_fee' => 1250,
    ])), true);
    expect($validUpdate['success'] ?? false)->toBeTrue()
        ->and((float) $subjectEnrollment->fresh()->lecture_fee)->toBe(1250.0);

    // 3. Published grade-release lock guard on update_grade
    GradeRelease::query()->create([
        'student_id' => $sourceStudent->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'snapshot' => ['subjects' => [(string) $subjectEnrollment->id => ['grade' => 1.75, 'remarks' => 'Passed']], 'classes' => []],
        'revision' => 1,
        'published_by' => $this->admin->id,
        'published_at' => now(),
    ]);

    $this->actingAs($registrarOnly);
    $lockedGradeResult = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'update_grade',
        'subject_enrollment_id' => $subjectEnrollment->id,
        'grade' => 1.25,
    ])), true);
    expect($lockedGradeResult['error'] ?? false)->toBeTrue()
        ->and($lockedGradeResult['message'] ?? '')->toContain('published and locked')
        ->and((float) $subjectEnrollment->fresh()->grade)->toBe(1.75);

    // Caller with Manage:GradeRelease is allowed to modify published grade
    $registrarOnly->givePermissionTo('Manage:GradeRelease');
    $unlockedGradeResult = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'update_grade',
        'subject_enrollment_id' => $subjectEnrollment->id,
        'grade' => 1.25,
    ])), true);
    expect($unlockedGradeResult['success'] ?? false)->toBeTrue()
        ->and((float) $subjectEnrollment->fresh()->grade)->toBe(1.25);

    // 4. Non-preview transfer creates target StudentEnrollment and moves the subject enrollment
    $this->actingAs($this->admin);
    $commitTransfer = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'transfer_to_student',
        'subject_enrollment_id' => $subjectEnrollment->id,
        'target_student_id' => (string) $targetStudent->id,
    ])), true);
    expect($commitTransfer['success'] ?? false)->toBeTrue()
        ->and($commitTransfer['action'] ?? null)->toBe('transfer_to_student')
        ->and(StudentEnrollment::query()->count())->toBe($enrollmentCountBefore + 1)
        ->and($subjectEnrollment->fresh()->student_id)->toBe($targetStudent->id)
        ->and($subjectEnrollment->fresh()->enrollment_id)->not->toBe($sourceEnrollment->id);
});

it('never auto-approves archive, drop, or update_grade and gates student self-service mutations in ResilientMcpServerTool', function (): void {
    $invokeNeedsApproval = static function (ResilientMcpServerTool $tool, array $payload): Approval|bool {
        $method = (new ReflectionClass(ResilientMcpServerTool::class))->getMethod('needsApproval');
        $method->setAccessible(true);

        return $method->invoke($tool, new AiRequest($payload));
    };

    $this->actingAs($this->admin);
    config(['ai.mcp.allow_non_destructive_auto_approve' => true]);
    session(['ai_auto_approve_actions' => true]);

    $wrappedStudent = new ResilientMcpServerTool(new McpManageStudentTool);
    $wrappedSubject = new ResilientMcpServerTool(new McpManageSubjectEnrollmentTool);

    // High-impact actions must never auto-approve
    expect($invokeNeedsApproval($wrappedStudent, ['action' => 'archive', 'student_id' => '101']))
        ->toBeInstanceOf(Approval::class);
    expect($invokeNeedsApproval($wrappedSubject, ['action' => 'drop', 'subject_enrollment_id' => 42]))
        ->toBeInstanceOf(Approval::class);
    expect($invokeNeedsApproval($wrappedSubject, ['action' => 'update_grade', 'subject_enrollment_id' => 42, 'grade' => 1.5]))
        ->toBeInstanceOf(Approval::class);

    // Non-destructive student self-service mutations must require approval for students
    $studentUser = User::factory()->create(['role' => UserRole::Student, 'school_id' => $this->school->id]);
    $this->actingAs($studentUser);

    $wrappedPlan = new ResilientMcpServerTool(new PlanAndSubmitContinuingEnrollmentTool);
    $wrappedCredential = new ResilientMcpServerTool(new ManageMyCredentialRequestTool);
    $wrappedTicket = new ResilientMcpServerTool(new ManageMyHelpTicketTool);
    $wrappedRsvp = new ResilientMcpServerTool(new ToggleCampusEventRsvpTool);

    expect($invokeNeedsApproval($wrappedPlan, ['action' => 'preview']))->toBeFalse()
        ->and($invokeNeedsApproval($wrappedPlan, ['action' => 'submit', 'subject_ids' => [1]]))->toBeInstanceOf(Approval::class)
        ->and($invokeNeedsApproval($wrappedCredential, ['action' => 'submit', 'credential_type' => 'tor']))->toBeInstanceOf(Approval::class)
        ->and($invokeNeedsApproval($wrappedCredential, ['action' => 'cancel', 'request_id' => 1]))->toBeInstanceOf(Approval::class)
        ->and($invokeNeedsApproval($wrappedTicket, ['action' => 'create', 'subject' => 'Help', 'message' => 'Need help']))->toBeInstanceOf(Approval::class)
        ->and($invokeNeedsApproval($wrappedTicket, ['action' => 'reply', 'ticket_id' => 1, 'message' => 'Follow up']))->toBeInstanceOf(Approval::class)
        ->and($invokeNeedsApproval($wrappedRsvp, ['event_id' => 1, 'response' => 'attending']))->toBeInstanceOf(Approval::class);
});

it('accepts tesda and dhrt student types and respects external identifier config during AI ManageStudentTool batch_upsert', function (): void {
    $studentConfig = app(App\Services\StudentConfigurationService::class);
    $config = $studentConfig->get($this->school->id);
    $config['enabled_types'] = ['college', 'shs', 'tesda', 'dhrt'];
    $config['external_identifier']['enabled'] = false;
    $studentConfig->update($config, $this->school->id);

    $dept = Department::factory()->create(['school_id' => $this->school->id]);
    Course::factory()->create([
        'department_id' => $dept->id,
        'code' => 'TESDA1',
        'curriculum_kind' => 'tesda_qualification',
    ]);

    $this->actingAs($this->admin);
    $tool = new AiManageStudentTool;

    $result = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'batch_upsert',
        'students' => [
            [
                'first_name' => 'Elena',
                'last_name' => 'Reyes',
                'email' => 'elena.tesda@example.com',
                'course_code' => 'TESDA1',
                'student_type' => 'tesda',
                'lrn' => '123456789012',
                'birth_date' => '2004-05-10',
            ],
            [
                'first_name' => 'Marco',
                'last_name' => 'Diaz',
                'email' => 'marco.dhrt@example.com',
                'course_code' => 'TESDA1',
                'student_type' => 'dhrt',
                'lrn' => '987654321098',
                'birth_date' => '2003-11-22',
            ],
        ],
    ])), true);

    expect($result['errors'] ?? [])->toBe([])
        ->and($result['success'] ?? false)->toBeTrue()
        ->and($result['created_count'] ?? 0)->toBe(2);

    $elena = Student::query()->where('email', 'elena.tesda@example.com')->first();
    $marco = Student::query()->where('email', 'marco.dhrt@example.com')->first();

    expect($elena)->not->toBeNull()
        ->and($elena->student_type?->value ?? $elena->student_type)->toBe('tesda')
        ->and($elena->lrn)->toBeNull()
        ->and($marco)->not->toBeNull()
        ->and($marco->student_type?->value ?? $marco->student_type)->toBe('dhrt')
        ->and($marco->lrn)->toBeNull();

    // When external identifier IS enabled for shs, batch_upsert preserves lrn
    $config['external_identifier']['enabled'] = true;
    $config['external_identifier']['student_types'] = ['shs'];
    $config['external_identifier']['use_as_student_id'] = false;
    $studentConfig->update($config, $this->school->id);

    $shsResult = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'batch_upsert',
        'students' => [
            [
                'first_name' => 'Lia',
                'last_name' => 'Cruz',
                'email' => 'lia.shs@example.com',
                'course_code' => 'TESDA1',
                'student_type' => 'shs',
                'academic_year' => 11,
                'lrn' => '123456789012',
                'birth_date' => '2008-07-04',
            ],
        ],
    ])), true);

    expect($shsResult['errors'] ?? [])->toBe([])
        ->and($shsResult['created_count'] ?? 0)->toBe(1);
    $lia = Student::query()->where('email', 'lia.shs@example.com')->first();
    expect($lia)->not->toBeNull()
        ->and($lia->lrn)->toBe('123456789012');
});

it('blocks spoofed read-only action arguments on single-action MCP tools and handles malformed actions in ResilientMcpServerTool', function (): void {
    $invokeNeedsApproval = static function (ResilientMcpServerTool $tool, array $payload): Approval|bool {
        $method = (new ReflectionClass(ResilientMcpServerTool::class))->getMethod('needsApproval');
        $method->setAccessible(true);

        return $method->invoke($tool, new AiRequest($payload));
    };

    $this->actingAs($this->admin);
    config(['ai.mcp.allow_non_destructive_auto_approve' => true]);
    session(['ai_auto_approve_actions' => true]);

    // Single-action destructive/mutating tools ignore any `action` field; passing
    // action='preview', 'list', or 'status' MUST NOT bypass human approval.
    $singleActionTools = [
        new DropStudentSubjectEnrollmentTool,
        new UpdateSubjectEnrollmentGradeTool,
        new ApplyApprovedCurriculumImportTool,
        new EnrollStudentSubjectTool,
        new ToggleCampusEventRsvpTool,
        new RecordClassAttendanceSessionTool,
        new GradeAssignmentSubmissionTool,
    ];

    // Disable auto-approve first to verify the read-only shortcut itself cannot be spoofed
    config(['ai.mcp.allow_non_destructive_auto_approve' => false]);
    foreach ($singleActionTools as $mcpTool) {
        $wrapped = new ResilientMcpServerTool($mcpTool);
        foreach (['preview', 'list', 'status', 'inspect', 'get'] as $spoofedAction) {
            expect($invokeNeedsApproval($wrapped, ['action' => $spoofedAction, 'subject_enrollment_id' => 42]))
                ->toBeInstanceOf(Approval::class, class_basename($mcpTool)." bypassed approval with action={$spoofedAction}");
        }
    }

    // Legitimate read-only action='get' on ManageHelpTicketTool remains un-gated
    $wrappedTicket = new ResilientMcpServerTool(new ManageHelpTicketTool);
    expect($invokeNeedsApproval($wrappedTicket, ['action' => 'get', 'ticket_id' => 1]))->toBeFalse()
        ->and($invokeNeedsApproval($wrappedTicket, ['action' => 'list']))->toBeFalse()
        ->and($invokeNeedsApproval($wrappedTicket, ['action' => 'reply', 'ticket_id' => 1]))->toBeInstanceOf(Approval::class);

    // Non-scalar and whitespace-padded high-impact actions fail closed without crashing
    config(['ai.mcp.allow_non_destructive_auto_approve' => true]);
    $wrappedSubject = new ResilientMcpServerTool(new McpManageSubjectEnrollmentTool);
    expect($invokeNeedsApproval($wrappedSubject, ['action' => ' drop ', 'subject_enrollment_id' => 42]))
        ->toBeInstanceOf(Approval::class);
    config(['ai.mcp.allow_non_destructive_auto_approve' => false]);
    expect($invokeNeedsApproval($wrappedSubject, ['action' => ['drop']]))
        ->toBeInstanceOf(Approval::class);
});

it('treats string preview="false" as requiring approval in native AI Manage tools and enforces soft-deleted grade lock and fee edge cases', function (): void {
    foreach (['manage_tuition_fees', 'process_payments', 'Manage:GradeRelease'] as $perm) {
        Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }

    $studentTool = new AiManageStudentTool;
    $enrollmentTool = new AiManageEnrollmentTool;
    $subjectTool = new AiManageSubjectEnrollmentTool;

    $invokeNeedsApproval = static function (object $tool, array $payload): Approval|bool {
        $method = (new ReflectionClass($tool))->getMethod('needsApproval');
        $method->setAccessible(true);

        return $method->invoke($tool, new AiRequest($payload));
    };

    // String "false" MUST require approval (not evaluate truthy as PHP (bool) 'false')
    expect($invokeNeedsApproval($studentTool, [
        'action' => 'transfer_records',
        'student_id' => '101',
        'target_student_id' => '202',
        'preview' => 'false',
    ]))->toBeInstanceOf(Approval::class);
    expect($invokeNeedsApproval($enrollmentTool, [
        'action' => 'transfer_to_student',
        'enrollment_id' => 55,
        'target_student_id' => '202',
        'preview' => 'false',
    ]))->toBeInstanceOf(Approval::class);
    expect($invokeNeedsApproval($subjectTool, [
        'action' => 'transfer_to_student',
        'subject_enrollment_id' => 42,
        'target_student_id' => '202',
        'preview' => 'false',
    ]))->toBeInstanceOf(Approval::class);

    // String "true" is treated consistently as read-only preview
    expect($invokeNeedsApproval($studentTool, [
        'action' => 'transfer_records',
        'student_id' => '101',
        'target_student_id' => '202',
        'preview' => 'true',
    ]))->toBeFalse();

    $dept = Department::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create(['department_id' => $dept->id]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CS301']);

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
        'grade' => 2.00,
        'exclude_from_tuition' => true,
        'lecture_fee' => 1000,
    ]);

    // Registrar without finance permission MUST NOT toggle exclude_from_tuition off (false)
    $registrarOnly = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->school->id,
    ]);
    $registrarOnly->givePermissionTo('Update:StudentEnrollment');
    $this->actingAs($registrarOnly);

    $toggleExcludeDenied = json_decode((string) $subjectTool->handle(new AiRequest([
        'action' => 'update_details',
        'subject_enrollment_id' => $subjectEnrollment->id,
        'exclude_from_tuition' => false,
    ])), true);
    expect($toggleExcludeDenied['error'] ?? false)->toBeTrue()
        ->and((bool) $subjectEnrollment->fresh()->exclude_from_tuition)->toBeTrue();

    // User with process_payments permission IS permitted to manage subject fees & exclusion
    $cashierRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->school->id,
    ]);
    $cashierRegistrar->givePermissionTo(['Update:StudentEnrollment', 'process_payments']);
    $this->actingAs($cashierRegistrar);

    // Non-numeric / non-finite fees MUST be rejected in AI ManageSubjectEnrollmentTool
    foreach (['abc', INF, NAN] as $invalidFee) {
        $badFee = json_decode((string) $subjectTool->handle(new AiRequest([
            'action' => 'update_details',
            'subject_enrollment_id' => $subjectEnrollment->id,
            'lecture_fee' => $invalidFee,
        ])), true);
        expect($badFee['error'] ?? false)->toBeTrue()
            ->and((float) $subjectEnrollment->fresh()->lecture_fee)->toBe(1000.0);
    }

    // String exclude_from_tuition='false' toggles exclusion to false (not PHP (bool)'false' === true)
    $stringFalseExclude = json_decode((string) $subjectTool->handle(new AiRequest([
        'action' => 'update_details',
        'subject_enrollment_id' => $subjectEnrollment->id,
        'exclude_from_tuition' => 'false',
        'lecture_fee' => 0,
    ])), true);
    expect($stringFalseExclude['success'] ?? false)->toBeTrue()
        ->and((bool) $subjectEnrollment->fresh()->exclude_from_tuition)->toBeFalse()
        ->and((float) $subjectEnrollment->fresh()->lecture_fee)->toBe(0.0);

    // MCP ManageSubjectEnrollmentTool also rejects non-numeric fee strings instead of zeroing to 0.0
    config(['api.mcp.enabled' => true, 'api.mcp.write_enabled' => true]);
    $cashierToken = $cashierRegistrar->createToken('Cashier Write', ['mcp:read', 'mcp:write']);
    $cashierRegistrar->withAccessToken($cashierToken->accessToken);
    $subjectEnrollment->update(['lecture_fee' => 950]);

    KoAkademyServer::actingAs($cashierRegistrar)
        ->tool(McpManageSubjectEnrollmentTool::class, [
            'action' => 'update_details',
            'subject_enrollment_id' => $subjectEnrollment->id,
            'lecture_fee' => 'abc',
        ])
        ->assertStructuredContent(fn ($json) => $json->where('error', true)->etc());
    expect((float) $subjectEnrollment->fresh()->lecture_fee)->toBe(950.0);

    // Published grade-release lock MUST STILL apply even when the student is soft-deleted (both AI and MCP)
    GradeRelease::query()->create([
        'student_id' => $student->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'snapshot' => ['subjects' => [(string) $subjectEnrollment->id => ['grade' => 2.00, 'remarks' => 'Passed']], 'classes' => []],
        'revision' => 1,
        'published_by' => $this->admin->id,
        'published_at' => now(),
    ]);
    $student->delete();
    expect($student->fresh()->trashed())->toBeTrue();

    $this->actingAs($registrarOnly);
    $aiLockedSoftDeleted = json_decode((string) $subjectTool->handle(new AiRequest([
        'action' => 'update_grade',
        'subject_enrollment_id' => $subjectEnrollment->id,
        'grade' => 1.00,
    ])), true);
    expect($aiLockedSoftDeleted['error'] ?? false)->toBeTrue()
        ->and($aiLockedSoftDeleted['message'] ?? '')->toContain('published and locked')
        ->and((float) $subjectEnrollment->fresh()->grade)->toBe(2.0);

    $registrarToken = $registrarOnly->createToken('Registrar Write', ['mcp:read', 'mcp:write']);
    $registrarOnly->withAccessToken($registrarToken->accessToken);
    KoAkademyServer::actingAs($registrarOnly)
        ->tool(McpManageSubjectEnrollmentTool::class, [
            'action' => 'update_grade',
            'subject_enrollment_id' => $subjectEnrollment->id,
            'grade' => 1.00,
        ])
        ->assertStructuredContent(fn ($json) => $json->where('error', true)->etc());
    expect((float) $subjectEnrollment->fresh()->grade)->toBe(2.0);
});

it('scopes resolveStudent to active TenantContext first and falls back to user school_id when TenantContext is unset', function (): void {
    $schoolB = School::factory()->create();
    $deptA = Department::factory()->create(['school_id' => $this->school->id]);
    $courseA = Course::factory()->create(['department_id' => $deptA->id]);
    $deptB = Department::factory()->create(['school_id' => $schoolB->id]);
    $courseB = Course::factory()->create(['department_id' => $deptB->id]);

    $studentA = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $courseA->id,
    ]);
    $studentB = Student::factory()->create([
        'school_id' => $schoolB->id,
        'institution_id' => $schoolB->id,
        'course_id' => $courseB->id,
    ]);

    // SuperAdmin assigned to school A switches TenantContext to school B -> ManageStudentTool MUST find student B
    $this->actingAs($this->admin);
    app(TenantContext::class)->setCurrentSchool($schoolB);

    $studentTool = new AiManageStudentTool;
    $foundInB = json_decode((string) $studentTool->handle(new AiRequest([
        'action' => 'get',
        'student_id' => (string) $studentB->id,
    ])), true);
    expect($foundInB['found'] ?? false)->toBeTrue()
        ->and($foundInB['id'] ?? null)->toBe($studentB->id);

    // When TenantContext is unset (getCurrentSchoolId() === null), ManageEnrollmentTool and ManageSubjectEnrollmentTool MUST fall back to user school_id
    app(TenantContext::class)->setCurrentSchool(null);
    expect(app(TenantContext::class)->getCurrentSchoolId())->toBeNull();
    $schoolAAdmin = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->school->id,
    ]);
    $schoolAAdmin->givePermissionTo(['View:Student', 'View:StudentEnrollment']);
    $this->actingAs($schoolAAdmin);

    $enrollmentTool = new AiManageEnrollmentTool;
    $subjectTool = new AiManageSubjectEnrollmentTool;

    $crossSchoolEnrollmentGet = json_decode((string) $enrollmentTool->handle(new AiRequest([
        'action' => 'get',
        'student_id' => (string) $studentB->id,
    ])), true);
    expect($crossSchoolEnrollmentGet['found'] ?? true)->toBeFalse();

    $crossSchoolSubjectGet = json_decode((string) $subjectTool->handle(new AiRequest([
        'action' => 'get',
        'student_id' => (string) $studentB->id,
    ])), true);
    expect($crossSchoolSubjectGet['found'] ?? true)->toBeFalse();

    $ownSchoolEnrollmentGet = json_decode((string) $enrollmentTool->handle(new AiRequest([
        'action' => 'get',
        'student_id' => (string) $studentA->id,
    ])), true);
    expect($ownSchoolEnrollmentGet['found'] ?? false)->toBeTrue();
});

it('enforces downpayment validation and finance permissions in AI ManageEnrollmentTool', function (): void {
    foreach (['manage_tuition_fees', 'process_payments', 'View:Cashier'] as $perm) {
        Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }

    $dept = Department::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create(['department_id' => $dept->id, 'school_id' => $this->school->id, 'code' => 'BSIT']);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
    ]);
    $targetStudent = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $course->id,
    ]);

    $registrarOnly = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->school->id,
    ]);
    $registrarOnly->givePermissionTo(['View:StudentEnrollment', 'Create:StudentEnrollment', 'Update:StudentEnrollment']);
    $this->actingAs($registrarOnly);

    $tool = new AiManageEnrollmentTool;

    // Non-finance registrar cannot create enrollment with positive downpayment
    $createDenied = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'create',
        'student_id' => (string) $student->id,
        'course_code' => 'BSIT',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'downpayment' => 1500,
    ])), true);
    expect($createDenied['error'] ?? false)->toBeTrue()
        ->and($createDenied['message'] ?? '')->toContain('not permitted')
        ->and(StudentEnrollment::query()->count())->toBe(0);

    // Non-finance registrar CAN create enrollment with 0 downpayment
    $createZeroAllowed = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'create',
        'student_id' => (string) $student->id,
        'course_code' => 'BSIT',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'downpayment' => 0,
    ])), true);
    expect($createZeroAllowed['success'] ?? false)->toBeTrue();

    $enrollment = StudentEnrollment::query()->where('student_id', (string) $student->id)->firstOrFail();
    $enrollment->update(['downpayment' => 800]);

    // Non-finance registrar cannot modify downpayment on update (even to 0)
    $updateDenied = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'update',
        'enrollment_id' => $enrollment->id,
        'downpayment' => 0,
    ])), true);
    expect($updateDenied['error'] ?? false)->toBeTrue()
        ->and($updateDenied['message'] ?? '')->toContain('not permitted')
        ->and((float) $enrollment->fresh()->downpayment)->toBe(800.0);

    // Finance-permitted caller rejects invalid downpayment values on create and update
    $cashierRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->school->id,
    ]);
    $cashierRegistrar->givePermissionTo(['View:StudentEnrollment', 'Create:StudentEnrollment', 'Update:StudentEnrollment', 'process_payments']);
    $this->actingAs($cashierRegistrar);

    $countBefore = StudentEnrollment::query()->count();
    foreach (['abc', INF, NAN, -100, '1e500'] as $invalidAmount) {
        $badCreate = json_decode((string) $tool->handle(new AiRequest([
            'action' => 'create',
            'student_id' => (string) $student->id,
            'course_code' => 'BSIT',
            'school_year' => '2026 - 2027',
            'semester' => 2,
            'downpayment' => $invalidAmount,
        ])), true);
        expect($badCreate['error'] ?? false)->toBeTrue();
    }
    expect(StudentEnrollment::query()->count())->toBe($countBefore);

    foreach (['abc', INF, NAN, -100, '1e500', null] as $invalidAmount) {
        $badUpdate = json_decode((string) $tool->handle(new AiRequest([
            'action' => 'update',
            'enrollment_id' => $enrollment->id,
            'downpayment' => $invalidAmount,
        ])), true);
        expect($badUpdate['error'] ?? false)->toBeTrue()
            ->and((float) $enrollment->fresh()->downpayment)->toBe(800.0);
    }

    // Finance-permitted caller succeeds with valid positive downpayment on update & create
    $validUpdate = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'update',
        'enrollment_id' => $enrollment->id,
        'downpayment' => 2250.5,
    ])), true);
    expect($validUpdate['success'] ?? false)->toBeTrue()
        ->and((float) $enrollment->fresh()->downpayment)->toBe(2250.5);

    $validCreate = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'create',
        'student_id' => (string) $targetStudent->id,
        'course_code' => 'BSIT',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'downpayment' => 1750,
    ])), true);
    expect($validCreate['success'] ?? false)->toBeTrue()
        ->and((float) ($validCreate['enrollment']['downpayment'] ?? 0))->toBe(1750.0);

    // include_trashed='false' does not expose soft-deleted enrollment; transfer preview works for soft-deleted source student
    $enrollment->delete();
    $hiddenTrashed = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'get',
        'enrollment_id' => $enrollment->id,
        'include_trashed' => 'false',
    ])), true);
    expect($hiddenTrashed['found'] ?? true)->toBeFalse();

    $student->delete();
    expect($student->fresh()->trashed())->toBeTrue();
    $trashedSourceTransfer = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'transfer_to_student',
        'enrollment_id' => $enrollment->id,
        'target_student_id' => (string) $targetStudent->id,
        'preview' => true,
    ])), true);
    expect($trashedSourceTransfer['success'] ?? false)->toBeTrue()
        ->and($trashedSourceTransfer['action'] ?? null)->toBe('transfer_enrollment_preview');
});

it('sets institution_id and school_id from resolveSchoolId in AI ManageStudentTool when TenantContext is unset', function (): void {
    $dept = Department::factory()->create(['school_id' => $this->school->id]);
    Course::factory()->create(['department_id' => $dept->id, 'school_id' => $this->school->id, 'code' => 'BSCS']);

    app(TenantContext::class)->setCurrentSchool(null);
    expect(app(TenantContext::class)->getCurrentSchoolId())->toBeNull();

    $this->actingAs($this->admin);
    $tool = new AiManageStudentTool;

    $createResult = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'create',
        'first_name' => 'NoTenant',
        'last_name' => 'CreateUser',
        'email' => 'notenant.create@example.com',
        'course_code' => 'BSCS',
        'birth_date' => '2004-09-15',
    ])), true);

    expect($createResult['success'] ?? false)->toBeTrue();
    $created = Student::query()->withoutSchoolScope()->where('email', 'notenant.create@example.com')->first();
    expect($created)->not->toBeNull()
        ->and((int) $created->institution_id)->toBe($this->school->id)
        ->and((int) $created->school_id)->toBe($this->school->id);

    $batchResult = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'batch_upsert',
        'students' => [
            [
                'first_name' => 'NoTenant',
                'last_name' => 'BatchUser',
                'email' => 'notenant.batch@example.com',
                'course_code' => 'BSCS',
                'birth_date' => '2004-10-20',
            ],
        ],
    ])), true);

    expect($batchResult['success'] ?? false)->toBeTrue()
        ->and($batchResult['errors'] ?? [])->toBe([])
        ->and($batchResult['created_count'] ?? 0)->toBe(1);
    $batchCreated = Student::query()->withoutSchoolScope()->where('email', 'notenant.batch@example.com')->first();
    expect($batchCreated)->not->toBeNull()
        ->and((int) $batchCreated->institution_id)->toBe($this->school->id)
        ->and((int) $batchCreated->school_id)->toBe($this->school->id);

    // include_trashed='false' does not expose soft-deleted student
    $created->delete();
    $hiddenStudent = json_decode((string) $tool->handle(new AiRequest([
        'action' => 'get',
        'student_id' => (string) $created->id,
        'include_trashed' => 'false',
    ])), true);
    expect($hiddenStudent['error'] ?? false)->toBeTrue();
});

it('rejects invalid grade values in AI ManageSubjectEnrollmentTool and treats string force="false" safely in AI ManageClassScheduleTool', function (): void {
    $dept = Department::factory()->create(['school_id' => $this->school->id]);
    $course = Course::factory()->create(['department_id' => $dept->id, 'school_id' => $this->school->id]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CS503']);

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
        'grade' => 91.0,
    ]);

    $this->actingAs($this->admin);

    // 1. AI ManageSubjectEnrollmentTool rejects non-numeric / negative / non-finite grade values
    $subjectTool = new AiManageSubjectEnrollmentTool;
    foreach (['abc', -5, INF, NAN] as $invalidGrade) {
        $result = json_decode((string) $subjectTool->handle(new AiRequest([
            'action' => 'update_grade',
            'subject_enrollment_id' => $subjectEnrollment->id,
            'grade' => $invalidGrade,
        ])), true);
        expect($result['error'] ?? false)->toBeTrue();
    }
    expect((float) $subjectEnrollment->fresh()->grade)->toBe(91.0);

    // 2. AI ManageClassScheduleTool delete_class treats string force='false' as false (refuses deleting class with enrolled students)
    $class = Classes::factory()->create([
        'school_id' => $this->school->id,
        'subject_id' => $subject->id,
        'subject_code' => 'CS503',
        'section' => 'A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    ClassEnrollment::query()->create([
        'student_id' => $student->id,
        'class_id' => $class->id,
        'school_id' => $this->school->id,
        'status' => true,
    ]);

    $scheduleTool = new AiManageClassScheduleTool;
    $deleteDenied = json_decode((string) $scheduleTool->handle(new AiRequest([
        'action' => 'delete_class',
        'class_id' => $class->id,
        'force' => 'false',
    ])), true);
    expect($deleteDenied['error'] ?? false)->toBeTrue()
        ->and(Classes::query()->find($class->id))->not->toBeNull();
});
