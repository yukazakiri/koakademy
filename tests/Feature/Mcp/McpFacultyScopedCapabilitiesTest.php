<?php

declare(strict_types=1);

use App\Enums\AttendanceStatus;
use App\Enums\ClassPostType;
use App\Enums\UserRole;
use App\Mcp\Prompts\Faculty\FacultyAtRiskInterventionPrompt;
use App\Mcp\Prompts\Faculty\FacultyGradingWorkflowPrompt;
use App\Mcp\Resources\Faculty\FacultyMyClassesResource;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\Analytics\GetCampusAnalyticsTool;
use App\Mcp\Tools\Faculty\EncodeAndSubmitClassGradesTool;
use App\Mcp\Tools\Faculty\GetClassAttendanceSummaryTool;
use App\Mcp\Tools\Faculty\GetClassGradesOverviewTool;
use App\Mcp\Tools\Faculty\GetClassPostsAndSubmissionsTool;
use App\Mcp\Tools\Faculty\GetClassRosterTool;
use App\Mcp\Tools\Faculty\GetFacultyAtRiskStudentsTool;
use App\Mcp\Tools\Faculty\GetFacultyDeadlinesTool;
use App\Mcp\Tools\Faculty\GetMyAssignedClassesTool;
use App\Mcp\Tools\Faculty\GradeAssignmentSubmissionTool;
use App\Mcp\Tools\Faculty\ManageClassPostTool;
use App\Mcp\Tools\Faculty\RecordClassAttendanceSessionTool;
use App\Mcp\Tools\GetSchoolMetricsTool;
use App\Mcp\Tools\Student\GetStudentDashboardSummaryTool;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassAttendanceSession;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\FacultyDeadline;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\TenantContext;

beforeEach(function (): void {
    config(['activitylog.enabled' => false, 'api.mcp.enabled' => true, 'api.mcp.write_enabled' => true]);

    GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'Faculty Scope School',
    ]);

    $this->school = School::factory()->create();
    $this->schoolYear = now()->year.' - '.(now()->year + 1);
    app(TenantContext::class)->setCurrentSchool($this->school);

    $this->facultyUserA = User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $this->school->id,
        'email' => 'faculty-a@school.test',
    ]);
    $this->facultyA = Faculty::factory()->create([
        'school_id' => $this->school->id,
        'email' => 'faculty-a@school.test',
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
    ]);
    $this->facultyUserA->createToken('Faculty A', ['mcp:read', 'mcp:write']);

    $this->facultyB = Faculty::factory()->create([
        'school_id' => $this->school->id,
        'email' => 'faculty-b@school.test',
        'first_name' => 'Alan',
        'last_name' => 'Turing',
    ]);

    $this->course = Course::factory()->create(['school_id' => $this->school->id, 'code' => 'BSCS']);
    $this->subjectA = Subject::factory()->create(['school_id' => $this->school->id, 'course_id' => $this->course->id, 'code' => 'CS101']);
    $this->subjectB = Subject::factory()->create(['school_id' => $this->school->id, 'course_id' => $this->course->id, 'code' => 'CS102']);

    $this->classA = Classes::factory()->create([
        'school_id' => $this->school->id,
        'faculty_id' => (string) $this->facultyA->id,
        'subject_id' => $this->subjectA->id,
        'subject_code' => 'CS101',
        'section' => 'A',
        'school_year' => $this->schoolYear,
        'semester' => 1,
    ]);

    $this->classB = Classes::factory()->create([
        'school_id' => $this->school->id,
        'faculty_id' => (string) $this->facultyB->id,
        'subject_id' => $this->subjectB->id,
        'subject_code' => 'CS102',
        'section' => 'B',
        'school_year' => $this->schoolYear,
        'semester' => 1,
    ]);

    $this->studentInA = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'address' => '123 Private Home St',
        'religion' => 'Confidential',
        'family_income_bracket' => 'low_income',
        'is_pwd' => true,
    ]);
    $this->ceA = ClassEnrollment::query()->create([
        'school_id' => $this->school->id,
        'class_id' => $this->classA->id,
        'student_id' => $this->studentInA->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
    ]);
    SubjectEnrollment::factory()->create([
        'school_id' => $this->school->id,
        'student_id' => $this->studentInA->id,
        'subject_id' => $this->subjectA->id,
        'class_id' => $this->classA->id,
        'school_year' => $this->schoolYear,
        'semester' => 1,
    ]);
});

it('exposes only faculty-scoped tools, resources, and prompts to faculty and hides admin and student tools', function (): void {
    KoAkademyServer::actingAs($this->facultyUserA)
        ->tools()
        ->assertRegistered([
            GetMyAssignedClassesTool::class,
            GetClassRosterTool::class,
            GetClassAttendanceSummaryTool::class,
            GetClassGradesOverviewTool::class,
            GetFacultyAtRiskStudentsTool::class,
            GetClassPostsAndSubmissionsTool::class,
            GetFacultyDeadlinesTool::class,
            RecordClassAttendanceSessionTool::class,
            ManageClassPostTool::class,
            GradeAssignmentSubmissionTool::class,
            EncodeAndSubmitClassGradesTool::class,
        ])
        ->assertNotRegistered([
            GetSchoolMetricsTool::class,
            GetCampusAnalyticsTool::class,
            GetStudentDashboardSummaryTool::class,
        ]);

    KoAkademyServer::actingAs($this->facultyUserA)->resource(FacultyMyClassesResource::class)->assertOk()->assertSee('CS101');
    KoAkademyServer::actingAs($this->facultyUserA)->prompt(FacultyAtRiskInterventionPrompt::class)->assertOk();
    KoAkademyServer::actingAs($this->facultyUserA)->prompt(FacultyGradingWorkflowPrompt::class, ['class_id' => (string) $this->classA->id])->assertOk();
});

it('strictly blocks cross-faculty class access while returning scoped roster PII and at-risk alerts for owned classes', function (): void {
    // Roster returns academic info ONLY (no address, religion, income, equity)
    KoAkademyServer::actingAs($this->facultyUserA)
        ->tool(GetClassRosterTool::class, ['class_id' => $this->classA->id])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('roster.0.name', fn (string $name): bool => str_contains($name, 'Grace'))
            ->missing('roster.0.address')
            ->missing('roster.0.religion')
            ->missing('roster.0.family_income_bracket')
            ->missing('roster.0.is_pwd')
            ->etc())
        ->assertDontSee(['123 Private Home St', 'Confidential', 'low_income']);

    // Cross-faculty reads and writes are strictly denied
    KoAkademyServer::actingAs($this->facultyUserA)->tool(GetClassRosterTool::class, ['class_id' => $this->classB->id])->assertHasErrors(['assigned to you']);
    KoAkademyServer::actingAs($this->facultyUserA)->tool(GetClassAttendanceSummaryTool::class, ['class_id' => $this->classB->id])->assertHasErrors(['assigned to you']);
    KoAkademyServer::actingAs($this->facultyUserA)->tool(GetClassGradesOverviewTool::class, ['class_id' => $this->classB->id])->assertHasErrors(['assigned to you']);
    KoAkademyServer::actingAs($this->facultyUserA)->tool(RecordClassAttendanceSessionTool::class, [
        'class_id' => $this->classB->id,
        'session_date' => now()->toDateString(),
        'idempotency_key' => 'hijack-att-1',
    ])->assertHasErrors(['assigned to you']);

    // At-risk detection triggers at >= 3 absences
    foreach ([1, 2, 3] as $daysAgo) {
        $sess = ClassAttendanceSession::query()->create([
            'class_id' => $this->classA->id,
            'session_date' => now()->subDays($daysAgo)->toDateString(),
            'taken_by' => (string) $this->facultyA->id,
        ]);
        ClassAttendanceRecord::query()->create([
            'class_attendance_session_id' => $sess->id,
            'class_enrollment_id' => $this->ceA->id,
            'class_id' => $this->classA->id,
            'student_id' => $this->studentInA->id,
            'status' => AttendanceStatus::Absent,
        ]);
    }

    KoAkademyServer::actingAs($this->facultyUserA)
        ->tool(GetFacultyAtRiskStudentsTool::class, [])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('alerts_count', 1)
            ->where('alerts.0.student_id', $this->studentInA->id)
            ->where('alerts.0.absences', 3)
            ->etc());

    FacultyDeadline::query()->create([
        'title' => 'Submit Final Grades',
        'due_date' => now()->addDays(5),
        'priority' => 'high',
        'type' => 'grading',
        'faculty_id' => (string) $this->facultyA->id,
        'class_id' => $this->classA->id,
        'is_active' => true,
    ]);
    KoAkademyServer::actingAs($this->facultyUserA)
        ->tool(GetFacultyDeadlinesTool::class, [])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('count', 1)->etc());
});

it('executes faculty attendance, class post, submission grading, and grade encoding workflows and locks verified grades', function (): void {
    // 1. Record attendance session
    KoAkademyServer::actingAs($this->facultyUserA)
        ->tool(RecordClassAttendanceSessionTool::class, [
            'class_id' => $this->classA->id,
            'session_date' => now()->toDateString(),
            'topic' => 'Algorithms Intro',
            'records' => [['student_id' => $this->studentInA->id, 'status' => 'present']],
            'idempotency_key' => 'fac-att-1',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('success', true)->where('marked_count', 1)->etc());

    // 2. Create class post and grade a submission
    $postRes = KoAkademyServer::actingAs($this->facultyUserA)
        ->tool(ManageClassPostTool::class, [
            'action' => 'create',
            'class_id' => $this->classA->id,
            'title' => 'Lab 1',
            'content' => 'Implement sorting',
            'type' => ClassPostType::Assignment->value,
            'status' => 'published',
            'total_points' => 100,
            'idempotency_key' => 'fac-post-1',
        ])
        ->assertOk();
    $postId = ClassPost::query()->where('class_id', $this->classA->id)->value('id');

    $sub = ClassPostSubmission::query()->create([
        'class_post_id' => $postId,
        'student_id' => $this->studentInA->id,
        'content' => 'My solution',
        'status' => 'submitted',
        'submitted_at' => now(),
    ]);

    KoAkademyServer::actingAs($this->facultyUserA)
        ->tool(GradeAssignmentSubmissionTool::class, [
            'submission_id' => $sub->id,
            'points' => 95,
            'feedback' => 'Great work!',
            'confirm' => true,
            'idempotency_key' => 'fac-sub-1',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('success', true)->where('points', 95)->etc());

    // 3. Encode draft grades → submit final grades → lock after registrar verification
    KoAkademyServer::actingAs($this->facultyUserA)
        ->tool(EncodeAndSubmitClassGradesTool::class, [
            'action' => 'save_draft',
            'class_id' => $this->classA->id,
            'entries' => [[
                'student_id' => $this->studentInA->id,
                'prelim_grade' => 90,
                'midterm_grade' => 92,
                'finals_grade' => 94,
            ]],
            'idempotency_key' => 'fac-grade-draft-1',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('success', true)->where('finalized', false)->etc());

    KoAkademyServer::actingAs($this->facultyUserA)
        ->tool(EncodeAndSubmitClassGradesTool::class, [
            'action' => 'submit_final',
            'class_id' => $this->classA->id,
            'confirm' => true,
            'idempotency_key' => 'fac-grade-final-1',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('success', true)->where('finalized', true)->etc());

    expect((bool) $this->ceA->fresh()->is_grades_finalized)->toBeTrue();

    // Once verified by registrar, faculty cannot alter grades
    $this->ceA->forceFill(['is_grades_verified' => true])->save();
    KoAkademyServer::actingAs($this->facultyUserA)
        ->tool(EncodeAndSubmitClassGradesTool::class, [
            'action' => 'save_draft',
            'class_id' => $this->classA->id,
            'entries' => [['student_id' => $this->studentInA->id, 'finals_grade' => 99]],
            'idempotency_key' => 'fac-grade-tamper-1',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('error', true)->etc());
});
