<?php

declare(strict_types=1);

use App\Enums\AttendanceStatus;
use App\Enums\ClassPostType;
use App\Enums\CredentialType;
use App\Enums\UserRole;
use App\Mcp\McpOAuth;
use App\Mcp\Prompts\Student\StudentAcademicAdvisorPrompt;
use App\Mcp\Resources\Student\StudentMySummaryResource;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\Analytics\GetCampusAnalyticsTool;
use App\Mcp\Tools\Faculty\GetMyAssignedClassesTool;
use App\Mcp\Tools\GetSchoolMetricsTool;
use App\Mcp\Tools\GetStudentProfileTool;
use App\Mcp\Tools\ManageRoomTool;
use App\Mcp\Tools\Student\GetStudentAttendanceTool;
use App\Mcp\Tools\Student\GetStudentClassPostsAndAssignmentsTool;
use App\Mcp\Tools\Student\GetStudentCredentialRequestsTool;
use App\Mcp\Tools\Student\GetStudentDashboardSummaryTool;
use App\Mcp\Tools\Student\GetStudentDocumentsStatusTool;
use App\Mcp\Tools\Student\GetStudentHoldsAndClearancesTool;
use App\Mcp\Tools\Student\GetStudentTuitionUpdateRequestsTool;
use App\Mcp\Tools\Student\ListCampusEventsTool;
use App\Mcp\Tools\Student\ListMyHelpTicketsTool;
use App\Mcp\Tools\Student\ManageMyCredentialRequestTool;
use App\Mcp\Tools\Student\ManageMyHelpTicketTool;
use App\Mcp\Tools\Student\PlanAndSubmitContinuingEnrollmentTool;
use App\Mcp\Tools\Student\ToggleCampusEventRsvpTool;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassAttendanceSession;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\Course;
use App\Models\Event;
use App\Models\GeneralSetting;
use App\Models\HelpTicket;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentCredentialRequest;
use App\Models\StudentHold;
use App\Models\User;
use App\Services\GeneralSettingsService;
use App\Services\TenantContext;

beforeEach(function (): void {
    config([
        'activitylog.enabled' => false,
        'api.mcp.enabled' => true,
        'api.mcp.write_enabled' => true,
        'api.mcp.student_self_service_enabled' => false,
    ]);

    GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'Student Privacy School',
    ]);
    GeneralSettingsService::flushGlobalSetting();

    $this->school = School::factory()->create();
    $this->course = Course::factory()->create(['school_id' => $this->school->id, 'code' => 'BSIT']);
    app(TenantContext::class)->setCurrentSchool($this->school);

    $this->studentUserA = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'email' => 'student-a@school.test',
    ]);
    $this->studentA = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'user_id' => $this->studentUserA->id,
        'course_id' => $this->course->id,
        'first_name' => 'Alice',
        'last_name' => 'Student',
        'email' => 'student-a@school.test',
    ]);

    $this->studentUserB = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'email' => 'student-b@school.test',
    ]);
    $this->studentB = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'user_id' => $this->studentUserB->id,
        'course_id' => $this->course->id,
        'first_name' => 'Bob',
        'last_name' => 'Peer',
        'email' => 'student-b@school.test',
    ]);
});

it('keeps students strictly read-only and hides admin, faculty, and opt-in self-service tools by default', function (): void {
    $token = $this->studentUserA->createToken('Student Read', ['mcp:read']);
    $this->studentUserA->withAccessToken($token->accessToken);

    KoAkademyServer::actingAs($this->studentUserA)
        ->tools()
        ->assertRegistered([
            GetStudentDashboardSummaryTool::class,
            GetStudentAttendanceTool::class,
            GetStudentClassPostsAndAssignmentsTool::class,
            GetStudentHoldsAndClearancesTool::class,
            GetStudentDocumentsStatusTool::class,
            GetStudentCredentialRequestsTool::class,
            GetStudentTuitionUpdateRequestsTool::class,
            ListCampusEventsTool::class,
            ListMyHelpTicketsTool::class,
        ])
        ->assertNotRegistered([
            GetSchoolMetricsTool::class,
            GetCampusAnalyticsTool::class,
            GetMyAssignedClassesTool::class,
            PlanAndSubmitContinuingEnrollmentTool::class,
            ManageMyCredentialRequestTool::class,
            ManageMyHelpTicketTool::class,
            ToggleCampusEventRsvpTool::class,
        ]);

    // Direct invocation of self-service tool is rejected while disabled
    KoAkademyServer::actingAs($this->studentUserA)
        ->tool(ManageMyHelpTicketTool::class, [
            'action' => 'create',
            'subject' => 'Should fail',
            'message' => 'Self service is off',
            'idempotency_key' => 'off-1',
        ])
        ->assertHasErrors(['You are not authorized to access this tool.']);

    // Student cannot read Student B's profile
    KoAkademyServer::actingAs($this->studentUserA)
        ->tool(GetStudentProfileTool::class, ['student_id' => $this->studentB->id])
        ->assertHasErrors(['own student records']);
});

it('serves self-scoped student reads and filters draft posts, private peer posts, and peer submissions', function (): void {
    $token = $this->studentUserA->createToken('Student Read', ['mcp:read']);
    $this->studentUserA->withAccessToken($token->accessToken);

    $class = Classes::factory()->create([
        'school_id' => $this->school->id,
        'subject_code' => 'IT101',
        'section' => 'A',
        'school_year' => now()->year.' - '.(now()->year + 1),
        'semester' => 1,
    ]);
    $ceA = ClassEnrollment::query()->create([
        'school_id' => $this->school->id,
        'class_id' => $class->id,
        'student_id' => $this->studentA->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
    ]);
    $ceB = ClassEnrollment::query()->create([
        'school_id' => $this->school->id,
        'class_id' => $class->id,
        'student_id' => $this->studentB->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
    ]);

    // Attendance for A and B
    $session = ClassAttendanceSession::query()->create(['class_id' => $class->id, 'session_date' => now()->toDateString()]);
    ClassAttendanceRecord::query()->create([
        'class_attendance_session_id' => $session->id,
        'class_enrollment_id' => $ceA->id,
        'class_id' => $class->id,
        'student_id' => $this->studentA->id,
        'status' => AttendanceStatus::Present,
    ]);
    ClassAttendanceRecord::query()->create([
        'class_attendance_session_id' => $session->id,
        'class_enrollment_id' => $ceB->id,
        'class_id' => $class->id,
        'student_id' => $this->studentB->id,
        'status' => AttendanceStatus::Absent,
    ]);

    // Posts: 1 visible published, 1 draft (MUST be hidden), 1 addressed only to Student B (MUST be hidden)
    $publicPost = ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Public Assignment',
        'content' => 'Visible to all',
        'type' => ClassPostType::Assignment,
        'status' => 'published',
        'audience_mode' => 'all_students',
    ]);
    ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Secret Draft',
        'content' => 'Not published yet',
        'type' => ClassPostType::Announcement,
        'status' => 'draft',
        'audience_mode' => 'all_students',
    ]);
    ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Private For Bob Only',
        'content' => 'Only Bob should see this',
        'type' => ClassPostType::Assignment,
        'status' => 'published',
        'audience_mode' => 'specific_students',
        'assigned_student_ids' => [$this->studentB->id],
    ]);

    // Peer submission by B MUST NOT appear in A's post response
    ClassPostSubmission::query()->create([
        'class_post_id' => $publicPost->id,
        'student_id' => $this->studentB->id,
        'content' => 'Bob secret submission',
        'status' => 'submitted',
        'submitted_at' => now(),
    ]);

    StudentHold::query()->create([
        'student_id' => $this->studentA->id,
        'office' => 'library',
        'hold_type' => 'overdue_book',
        'severity' => 'warning',
        'title' => 'Overdue Library Book',
        'reason' => 'Return textbook',
        'status' => StudentHold::StatusActive,
        'placed_at' => now(),
    ]);

    HelpTicket::query()->create([
        'user_id' => $this->studentUserB->id,
        'subject' => 'Bob Private Ticket',
        'type' => 'general',
        'priority' => 'low',
        'status' => 'open',
        'message' => 'Not visible to Alice',
    ]);

    KoAkademyServer::actingAs($this->studentUserA)->tool(GetStudentDashboardSummaryTool::class, [])->assertOk();
    KoAkademyServer::actingAs($this->studentUserA)->tool(GetStudentAttendanceTool::class, [])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('totals.present', 1)->where('totals.absent', 0)->etc());

    KoAkademyServer::actingAs($this->studentUserA)
        ->tool(GetStudentClassPostsAndAssignmentsTool::class, [])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('count', 1)
            ->where('posts.0.title', 'Public Assignment')
            ->where('posts.0.my_submission', null)
            ->etc())
        ->assertDontSee(['Secret Draft', 'Private For Bob Only', 'Bob secret submission']);

    KoAkademyServer::actingAs($this->studentUserA)->tool(GetStudentHoldsAndClearancesTool::class, [])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('active_holds_count', 1)->etc());

    KoAkademyServer::actingAs($this->studentUserA)->tool(GetStudentDocumentsStatusTool::class, [])->assertOk();
    KoAkademyServer::actingAs($this->studentUserA)->tool(GetStudentCredentialRequestsTool::class, [])->assertOk();
    KoAkademyServer::actingAs($this->studentUserA)->tool(ListMyHelpTicketsTool::class, [])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('count', 0)->etc());

    KoAkademyServer::actingAs($this->studentUserA)->resource(StudentMySummaryResource::class)->assertOk()->assertSee('Alice');
    KoAkademyServer::actingAs($this->studentUserA)->prompt(StudentAcademicAdvisorPrompt::class)->assertOk();
});

it('isolates opt-in student self-service actions behind mcp_student_self_service_enabled and mcp:student-action scope', function (): void {
    app(GeneralSettingsService::class)->updateApiManagementConfig([
        'mcp_enabled' => true,
        'mcp_write_enabled' => true,
        'mcp_student_self_service_enabled' => true,
    ]);
    config(['api.mcp.student_self_service_enabled' => true]);

    // Token with ONLY mcp:read + forged mcp:write CANNOT run student self-service OR staff writes
    $wrongToken = $this->studentUserA->createToken('Student Wrong', ['mcp:read', 'mcp:write']);
    $this->studentUserA->withAccessToken($wrongToken->accessToken);

    KoAkademyServer::actingAs($this->studentUserA)
        ->tool(ManageMyHelpTicketTool::class, [
            'action' => 'create',
            'subject' => 'No student-action scope',
            'message' => 'Should be denied',
            'idempotency_key' => 'wrong-scope-1',
        ])
        ->assertHasErrors(['You are not authorized to access this tool.']);

    // Token with explicit mcp:student-action CAN execute safe self-service actions
    $actionToken = $this->studentUserA->createToken('Student Self Service', ['mcp:read', McpOAuth::STUDENT_ACTION]);
    $this->studentUserA->withAccessToken($actionToken->accessToken);

    KoAkademyServer::actingAs($this->studentUserA)
        ->tools()
        ->assertRegistered([
            PlanAndSubmitContinuingEnrollmentTool::class,
            ManageMyCredentialRequestTool::class,
            ManageMyHelpTicketTool::class,
            ToggleCampusEventRsvpTool::class,
        ]);

    // 1. Create help ticket
    KoAkademyServer::actingAs($this->studentUserA)
        ->tool(ManageMyHelpTicketTool::class, [
            'action' => 'create',
            'subject' => 'ID Replacement Inquiry',
            'message' => 'How do I request a new student ID?',
            'idempotency_key' => 'stu-ticket-1',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('success', true)->where('ticket.status', 'open')->etc());

    // 2. Event RSVP
    $event = Event::query()->create([
        'title' => 'Tech Orientation',
        'type' => 'academic',
        'category' => 'general',
        'location' => 'Main Hall',
        'start_datetime' => now()->addDays(3),
        'end_datetime' => now()->addDays(3)->addHours(2),
        'status' => 'published',
        'visibility' => 'public',
        'requires_rsvp' => true,
        'created_by' => $this->studentUserA->id,
    ]);

    KoAkademyServer::actingAs($this->studentUserA)
        ->tool(ToggleCampusEventRsvpTool::class, [
            'event_id' => $event->id,
            'response' => 'attending',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('success', true)->where('response', 'attending')->etc());

    // 3. Credential request preview → confirm
    KoAkademyServer::actingAs($this->studentUserA)
        ->tool(ManageMyCredentialRequestTool::class, [
            'action' => 'submit',
            'credential_type' => CredentialType::CertificateOfEnrollment->value,
            'purpose' => 'Scholarship application',
            'confirm' => true,
            'idempotency_key' => 'stu-cred-1',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('success', true)->etc());
    expect(StudentCredentialRequest::query()->where('student_id', $this->studentA->id)->count())->toBe(1);

    // 4. Student with mcp:student-action STILL CANNOT invoke any staff admin write tool
    KoAkademyServer::actingAs($this->studentUserA)
        ->tool(ManageRoomTool::class, ['action' => 'create', 'name' => 'Illegal Student Room'])
        ->assertHasErrors();
});
