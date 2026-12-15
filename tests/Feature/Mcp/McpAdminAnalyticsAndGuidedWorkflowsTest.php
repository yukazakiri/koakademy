<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Mcp\Prompts\Admin\TriagePendingOperationsPrompt;
use App\Mcp\Resources\AdminPolicySnapshotResource;
use App\Mcp\Resources\Apps\AdminApprovalQueueApp;
use App\Mcp\Resources\Apps\ExecutiveAnalyticsApp;
use App\Mcp\Resources\Apps\FinanceAnalyticsApp;
use App\Mcp\Resources\Apps\SchedulingUtilizationApp;
use App\Mcp\Resources\SchoolAnalyticsSnapshotResource;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\Admin\ListAdminActionQueuesTool;
use App\Mcp\Tools\Admin\ManageGradeReleaseTool;
use App\Mcp\Tools\Admin\ManageHelpTicketTool;
use App\Mcp\Tools\Admin\ManageStudentHoldsTool;
use App\Mcp\Tools\Admin\PreviewAndApplyTuitionAdjustmentBatchTool;
use App\Mcp\Tools\Admin\QueryAuditLogsTool;
use App\Mcp\Tools\Admin\ResolveScheduleConflictTool;
use App\Mcp\Tools\Analytics\GetCampusAnalyticsTool;
use App\Mcp\Tools\Analytics\GetFinanceAnalyticsReportTool;
use App\Mcp\Tools\Analytics\GetRegistrarAnalyticsTool;
use App\Mcp\Tools\Analytics\GetSchedulingAnalyticsTool;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Department;
use App\Models\GeneralSetting;
use App\Models\HelpTicket;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    config(['activitylog.enabled' => false, 'api.mcp.enabled' => true, 'api.mcp.write_enabled' => true]);

    GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'Admin Analytics School',
    ]);

    $perms = [
        'ViewAny:Student', 'View:Student', 'Update:Student', 'Delete:Student',
        'ViewAny:StudentEnrollment', 'View:StudentEnrollment', 'Update:StudentEnrollment',
        'ViewAny:Classes', 'Update:Classes',
        'View:Cashier', 'view_tuition_fees', 'view_payments', 'manage_tuition_fees',
        'Manage:GradeRelease', 'manage_clearance', 'View:ActivityLog', 'view_student_equity',
    ];
    foreach ($perms as $perm) {
        Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }

    $this->school = School::factory()->create(['name' => 'Analytics College', 'code' => 'AC']);
    $this->dept = Department::factory()->create(['school_id' => $this->school->id, 'code' => 'CS']);
    $this->course = Course::factory()->create(['school_id' => $this->school->id, 'department_id' => $this->dept->id, 'code' => 'BSCS']);

    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);
    $this->admin->givePermissionTo($perms);
    $this->admin->createToken('Admin Agent', ['mcp:read', 'mcp:write']);

    app(TenantContext::class)->setCurrentSchool($this->school);
});

it('serves live campus, registrar, finance, and scheduling analytics and renders MCP UI apps for administrators', function (): void {
    $schoolYear = now()->year.' - '.(now()->year + 1);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'status' => StudentStatus::Enrolled->value,
        'gender' => 'female',
    ]);
    $enrollment = StudentEnrollment::factory()->create([
        'school_id' => $this->school->id,
        'student_id' => $student->id,
        'course_id' => $this->course->id,
        'school_year' => $schoolYear,
        'semester' => 1,
        'status' => 'enrolled',
    ]);
    StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'school_year' => $schoolYear,
        'semester' => 1,
        'academic_year' => 1,
        'total_tuition' => 15000,
        'overall_tuition' => 15000,
        'paid' => 5000,
        'total_balance' => 10000,
        'discount' => 0,
    ]);

    // Create a room scheduling conflict
    $room = Room::query()->create(['school_id' => $this->school->id, 'name' => 'Room 101', 'capacity' => 40, 'is_active' => true]);
    $roomAlt = Room::query()->create(['school_id' => $this->school->id, 'name' => 'Room 102', 'capacity' => 40, 'is_active' => true]);
    $class1 = Classes::factory()->create(['school_id' => $this->school->id, 'subject_code' => 'CS101', 'section' => 'A', 'school_year' => $schoolYear, 'semester' => 1, 'room_id' => $room->id]);
    $class2 = Classes::factory()->create(['school_id' => $this->school->id, 'subject_code' => 'CS102', 'section' => 'B', 'school_year' => $schoolYear, 'semester' => 1, 'room_id' => $room->id]);

    $sched1 = Schedule::query()->create([
        'class_id' => $class1->id, 'room_id' => $room->id, 'day_of_week' => 'Monday',
        'start_time' => '09:00:00', 'end_time' => '10:30:00', 'delivery_mode' => 'face_to_face', 'status' => 'published',
    ]);
    Schedule::query()->create([
        'class_id' => $class2->id, 'room_id' => $room->id, 'day_of_week' => 'Monday',
        'start_time' => '09:30:00', 'end_time' => '11:00:00', 'delivery_mode' => 'face_to_face', 'status' => 'published',
    ]);

    KoAkademyServer::actingAs($this->admin)
        ->tool(GetCampusAnalyticsTool::class, ['category' => 'overview'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('category', 'overview')
            ->where('headline_metrics.currently_enrolled', 1)
            ->etc());

    KoAkademyServer::actingAs($this->admin)
        ->tool(GetRegistrarAnalyticsTool::class, ['school_year' => $schoolYear, 'semester' => 1])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('school.id', $this->school->id)
            ->where('analytics.current_semester_count', 1)
            ->etc());

    KoAkademyServer::actingAs($this->admin)
        ->tool(GetFinanceAnalyticsReportTool::class, ['report' => 'outstanding_balances', 'school_year' => $schoolYear, 'semester' => 1])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('summary.total_students', 1)
            ->where('summary.total_outstanding', 10000)
            ->etc());

    KoAkademyServer::actingAs($this->admin)
        ->tool(GetSchedulingAnalyticsTool::class, ['school_year' => $schoolYear, 'semester' => 1])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('summary.conflicts_count', 1)
            ->etc());

    // Suggest and apply conflict resolution
    KoAkademyServer::actingAs($this->admin)
        ->tool(ResolveScheduleConflictTool::class, ['action' => 'suggest', 'schedule_id' => $sched1->id])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('action', 'suggest')
            ->has('suggestions.available_rooms')
            ->etc());

    KoAkademyServer::actingAs($this->admin)
        ->tool(ResolveScheduleConflictTool::class, [
            'action' => 'apply',
            'schedule_id' => $sched1->id,
            'room_id' => $roomAlt->id,
            'confirm' => true,
            'idempotency_key' => 'resolve-sched-1',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('success', true)->where('schedule.room_id', $roomAlt->id)->etc());

    // MCP UI Apps & Snapshot Resources render for admin
    KoAkademyServer::actingAs($this->admin)->resource(ExecutiveAnalyticsApp::class)->assertOk()->assertSee('Analytics College');
    KoAkademyServer::actingAs($this->admin)->resource(FinanceAnalyticsApp::class)->assertOk()->assertSee('Finance Analytics');
    KoAkademyServer::actingAs($this->admin)->resource(SchedulingUtilizationApp::class)->assertOk()->assertSee('Scheduling & Room Utilization');
    KoAkademyServer::actingAs($this->admin)->resource(AdminApprovalQueueApp::class)->assertOk()->assertSee('Action Queues');
    KoAkademyServer::actingAs($this->admin)->resource(SchoolAnalyticsSnapshotResource::class)->assertOk()->assertSee('enrolled_students');
    KoAkademyServer::actingAs($this->admin)->resource(AdminPolicySnapshotResource::class)->assertOk()->assertSee('mcp_governance');
    KoAkademyServer::actingAs($this->admin)->prompt(TriagePendingOperationsPrompt::class)->assertOk()->assertSee('list-admin-action-queues-tool');

    // Non-admin (student) cannot read admin UI apps or resources
    $studentUser = User::factory()->create(['role' => UserRole::Student, 'school_id' => $this->school->id]);
    $studentUser->createToken('Student', ['mcp:read']);
    KoAkademyServer::actingAs($studentUser)->resources()->assertNotRegistered([
        ExecutiveAnalyticsApp::class,
        FinanceAnalyticsApp::class,
        SchedulingUtilizationApp::class,
        AdminApprovalQueueApp::class,
        SchoolAnalyticsSnapshotResource::class,
        AdminPolicySnapshotResource::class,
    ]);
});

it('enforces preview-before-commit and idempotency across holds, grade release, tuition batches, queues, tickets, and audit logs', function (): void {
    $schoolYear = now()->year.' - '.(now()->year + 1);
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
    ]);
    $enrollment = StudentEnrollment::factory()->create([
        'school_id' => $this->school->id,
        'student_id' => $student->id,
        'course_id' => $this->course->id,
        'school_year' => $schoolYear,
        'semester' => 1,
        'status' => 'pending',
    ]);
    $subject = Subject::factory()->create(['school_id' => $this->school->id, 'course_id' => $this->course->id, 'code' => 'CS201']);
    SubjectEnrollment::factory()->create([
        'school_id' => $this->school->id,
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'subject_id' => $subject->id,
        'school_year' => $schoolYear,
        'semester' => 1,
        'grade' => 90,
    ]);
    $tuition = StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'school_year' => $schoolYear,
        'semester' => 1,
        'academic_year' => 1,
        'total_tuition' => 12000,
        'total_lectures' => 10000,
        'total_laboratory' => 2000,
        'total_miscelaneous_fees' => 0,
        'overall_tuition' => 12000,
        'paid' => 2000,
        'total_balance' => 10000,
        'discount' => 0,
    ]);

    // 1. Place hold → override preview → override commit
    $placeRes = KoAkademyServer::actingAs($this->admin)->tool(ManageStudentHoldsTool::class, [
        'action' => 'place',
        'student_id' => (string) $student->id,
        'office' => 'finance',
        'title' => 'Unpaid Balance',
        'reason' => 'Outstanding tuition balance',
        'idempotency_key' => 'hold-place-1',
    ])->assertOk();
    $holdId = StudentHold::query()->where('student_id', $student->id)->value('id');
    expect($holdId)->not->toBeNull();

    // Override without confirm=true returns preview only
    KoAkademyServer::actingAs($this->admin)->tool(ManageStudentHoldsTool::class, [
        'action' => 'override',
        'hold_id' => $holdId,
        'reason' => 'Dean approved promissory note',
        'idempotency_key' => 'hold-override-1',
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('requires_confirmation', true)->etc());
    expect(StudentHold::find($holdId)->status)->toBe(StudentHold::StatusActive);

    // Override with confirm=true commits and replays idempotently
    KoAkademyServer::actingAs($this->admin)->tool(ManageStudentHoldsTool::class, [
        'action' => 'override',
        'hold_id' => $holdId,
        'reason' => 'Dean approved promissory note',
        'confirm' => true,
        'idempotency_key' => 'hold-override-1',
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('success', true)->where('replayed', false)->etc());
    expect(StudentHold::find($holdId)->status)->toBe(StudentHold::StatusOverridden);

    KoAkademyServer::actingAs($this->admin)->tool(ManageStudentHoldsTool::class, [
        'action' => 'override',
        'hold_id' => $holdId,
        'reason' => 'Dean approved promissory note',
        'confirm' => true,
        'idempotency_key' => 'hold-override-1',
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('replayed', true)->etc());

    // 2. Grade release preview → clearance → publish
    KoAkademyServer::actingAs($this->admin)->tool(ManageGradeReleaseTool::class, [
        'action' => 'preview_publish',
        'student_id' => (string) $student->id,
        'school_year' => $schoolYear,
        'semester' => 1,
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('graded_subjects', 1)->etc());

    KoAkademyServer::actingAs($this->admin)->tool(ManageGradeReleaseTool::class, [
        'action' => 'set_clearance',
        'student_id' => (string) $student->id,
        'school_year' => $schoolYear,
        'semester' => 1,
        'is_cleared' => true,
        'idempotency_key' => 'clear-1',
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('is_cleared', true)->etc());

    KoAkademyServer::actingAs($this->admin)->tool(ManageGradeReleaseTool::class, [
        'action' => 'publish',
        'student_id' => (string) $student->id,
        'school_year' => $schoolYear,
        'semester' => 1,
        'confirm' => true,
        'idempotency_key' => 'pub-1',
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('success', true)->where('can_student_view_period', true)->etc());

    // 3. Tuition adjustment batch preview captures state_hash → commit succeeds
    $stateHash = null;
    KoAkademyServer::actingAs($this->admin)->tool(PreviewAndApplyTuitionAdjustmentBatchTool::class, [
        'action' => 'preview',
        'adjustments' => [[
            'student_id' => $student->id,
            'enrollment_id' => $enrollment->id,
            'tuition_id' => $tuition->id,
            'amount' => -1500,
            'reason' => 'Academic scholarship credit',
        ]],
    ])->assertOk()->assertStructuredContent(function ($json) use (&$stateHash): void {
        $stateHash = $json->toArray()['rows'][0]['state_hash'] ?? null;
        $json->etc();
    });
    expect($stateHash)->toBeString()->toHaveLength(64);

    KoAkademyServer::actingAs($this->admin)->tool(PreviewAndApplyTuitionAdjustmentBatchTool::class, [
        'action' => 'commit',
        'batch_key' => (string) Str::uuid(),
        'justification' => 'Approved scholarship batch',
        'confirm' => true,
        'adjustments' => [[
            'student_id' => $student->id,
            'enrollment_id' => $enrollment->id,
            'tuition_id' => $tuition->id,
            'state_hash' => $stateHash,
            'amount' => -1500,
            'reason' => 'Academic scholarship credit',
        ]],
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('success', true)->where('recorded_count', 1)->etc());

    // 4. Unified Action Queues + Help Ticket reply + Audit Logs query
    $studentUser = User::factory()->create(['role' => UserRole::Student, 'school_id' => $this->school->id]);
    $ticket = HelpTicket::query()->create([
        'user_id' => $studentUser->id,
        'subject' => 'Portal question',
        'type' => 'general',
        'priority' => 'medium',
        'status' => 'open',
        'message' => 'Need help with enrollment',
    ]);

    KoAkademyServer::actingAs($this->admin)->tool(ListAdminActionQueuesTool::class, [])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('queues.pending_enrollments.pending_count', 1)
            ->where('queues.open_help_tickets.pending_count', 1)
            ->etc());

    KoAkademyServer::actingAs($this->admin)->tool(ManageHelpTicketTool::class, [
        'action' => 'reply',
        'ticket_id' => $ticket->id,
        'message' => 'We have reviewed your enrollment record.',
        'idempotency_key' => 'ticket-reply-1',
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('success', true)->where('status', 'in_progress')->etc());

    KoAkademyServer::actingAs($this->admin)->tool(QueryAuditLogsTool::class, ['source' => 'both'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('school_id', $this->school->id)->etc());
});
