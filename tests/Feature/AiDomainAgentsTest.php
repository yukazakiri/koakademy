<?php

declare(strict_types=1);

use App\Ai\Agents\AdminExecutiveAgent;
use App\Ai\Agents\BursarFinanceAgent;
use App\Ai\Agents\CampusSupportAgent;
use App\Ai\Agents\FacultyCopilotAgent;
use App\Ai\Agents\RegistrarAuditAgent;
use App\Ai\Agents\StudentAdvisorAgent;
use App\Ai\Mcp\ResilientMcpServerTool;
use App\Ai\Tools\ApplyTuitionAdjustmentBatchTool;
use App\Ai\Tools\AuditStudentProfileImportTool;
use App\Ai\Tools\BatchUpdateClearanceTool;
use App\Ai\Tools\CampusKnowledgeSearchTool;
use App\Ai\Tools\CommitSubmissionGradeTool;
use App\Ai\Tools\CreateHelpTicketTool;
use App\Ai\Tools\DetectAtRiskStudentsTool;
use App\Ai\Tools\DraftEnrollmentCartTool;
use App\Ai\Tools\DraftInterventionNoticeTool;
use App\Ai\Tools\EscalateToDepartmentTool;
use App\Ai\Tools\ExplainStatementOfAccountTool;
use App\Ai\Tools\GenerateRubricTool;
use App\Ai\Tools\GetCurriculumProgressTool;
use App\Ai\Tools\SimulateScholarshipAdjustmentTool;
use App\Ai\Tools\SubmitEnrollmentPlanTool;
use App\Ai\Tools\ValidateAdjustmentSpreadsheetTool;
use App\Mcp\Tools\GetSchoolDetailsTool;
use App\Mcp\Tools\GetStudentProfileTool;
use App\Models\Classes;
use App\Models\HelpTicket;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Ai\Tools\McpServerTool;
use Laravel\Ai\Tools\Request;

beforeEach(function (): void {
    $this->withoutVite();
    Laravel\Pennant\Feature::flushCache();
    Laravel\Pennant\Feature::activateForEveryone(App\Features\Toggles\AiStudentAdvisor::class);
    Laravel\Pennant\Feature::activateForEveryone(App\Features\Toggles\AiFacultyAssistant::class);
    Laravel\Pennant\Feature::activateForEveryone(App\Features\Toggles\AiRegistrarAuditor::class);
    Laravel\Pennant\Feature::activateForEveryone(App\Features\Toggles\AiFinanceAssistant::class);
    Laravel\Pennant\Feature::activateForEveryone(App\Features\Toggles\AiHelpDeskAssistant::class);
});

it('audits student profile import spreadsheet and flags invalid LRNs', function (): void {
    $config = App\Services\StudentConfigurationService::defaults();
    $config['external_identifier'] = App\Services\StudentConfigurationService::externalIdentifierPresets()['ph_lrn']['config'];
    $config['external_identifier']['student_types'] = ['college', 'shs'];
    app(App\Services\StudentConfigurationService::class)->update($config);

    $tool = new AuditStudentProfileImportTool;
    $result = $tool->handle(new Request([
        'profiles' => [
            [
                'first_name' => 'Juan',
                'last_name' => 'Dela Cruz',
                'lrn' => '123456789012',
                'email' => 'juan@example.com',
            ],
            [
                'first_name' => 'Maria',
                'last_name' => 'Santos',
                'lrn' => 'invalid-lrn-too-short',
                'email' => 'maria@example.com',
            ],
        ],
    ]));

    $data = json_decode((string) $result, true);

    expect($data['total_rows_audited'])->toBe(2)
        ->and($data['anomaly_count'])->toBe(1)
        ->and($data['is_ready_for_import'])->toBeFalse()
        ->and($data['anomalies'][0]['issue'])->toContain('12 numeric digits');
});

it('calculates degree progress and remaining units for student advisor and reports unavailable when uncatalogued', function (): void {
    $school = App\Models\School::factory()->create();
    app(App\Services\TenantContext::class)->setCurrentSchool($school);
    $admin = User::factory()->create(['role' => App\Enums\UserRole::Admin, 'school_id' => $school->id]);
    $this->actingAs($admin);

    $uncatalogued = Student::factory()->create(['school_id' => $school->id, 'course_id' => null]);

    $tool = new GetCurriculumProgressTool;
    $unconfigured = json_decode((string) $tool->handle(new Request([
        'student_id' => $uncatalogued->id,
    ])), true);

    expect($unconfigured['available'])->toBeFalse()
        ->and($unconfigured['status'])->toBe('unavailable')
        ->and($unconfigured['total_units_required'])->toBeNull()
        ->and($unconfigured['deficiencies'])->toBe([]);

    $course = App\Models\Course::factory()->create(['school_id' => $school->id, 'title' => 'BS Information Technology']);
    $sub1 = Subject::factory()->create(['course_id' => $course->id, 'code' => 'IT101', 'title' => 'Intro to IT', 'units' => 3, 'academic_year' => 1, 'semester' => 1]);
    $sub2 = Subject::factory()->create(['course_id' => $course->id, 'code' => 'IT102', 'title' => 'Programming 1', 'units' => 3, 'academic_year' => 1, 'semester' => 1]);

    $student = Student::factory()->create(['school_id' => $school->id, 'course_id' => $course->id]);
    $enrollment = App\Models\StudentEnrollment::factory()->create([
        'student_id' => (string) $student->id,
        'school_id' => $school->id,
        'course_id' => $course->id,
    ]);
    App\Models\SubjectEnrollment::factory()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'subject_id' => $sub1->id,
        'grade' => 90,
        'grade_outcome' => 'pass',
        'school_id' => $school->id,
    ]);

    $result = $tool->handle(new Request([
        'student_id' => $student->id,
    ]));

    $data = json_decode((string) $result, true);

    expect($data['available'])->toBeTrue()
        ->and($data['student_id'])->toBe($student->id)
        ->and($data['completed_units'])->toBe(3)
        ->and($data['remaining_units'])->toBe(3)
        ->and($data['total_units_required'])->toBe(6)
        ->and($data['progress_percentage'])->toEqual(50.0)
        ->and($data['deficiencies'])->toBe(['Programming 1']);
});

it('stages enrollment courses in student cart prior to submission', function (): void {
    $studentUser = User::factory()->create(['role' => App\Enums\UserRole::Student]);
    $student = Student::factory()->create(['user_id' => $studentUser->id]);
    $classA = Classes::factory()->create(['subject_id' => Subject::factory()->create(['units' => 3])->id]);
    $classB = Classes::factory()->create(['subject_id' => Subject::factory()->create(['units' => 3])->id]);

    $this->actingAs($studentUser);
    $tool = new DraftEnrollmentCartTool;
    $result = $tool->handle(new Request([
        'student_id' => $student->id,
        'class_ids' => [$classA->id, $classB->id],
    ]));

    $data = json_decode((string) $result, true);

    expect($data['status'])->toBe('staged_in_cart')
        ->and($data['classes_count'])->toBe(2)
        ->and($data['total_units'])->toBe(6);
});

it('requires human approval before submitting an official enrollment plan', function (): void {
    $tool = new SubmitEnrollmentPlanTool;
    $approval = $tool->shouldRequestApproval(new Request([
        'student_id' => 1,
        'class_ids' => [101, 102],
    ]));

    expect($approval)->not->toBeNull()
        ->and($approval->reason)->toContain('2 courses');
});

it('generates multi-criteria rubric for faculty assignments', function (): void {
    $tool = new GenerateRubricTool;
    $result = $tool->handle(new Request([
        'subject_title' => 'Software Engineering 1',
        'assignment_title' => 'System Architecture Document',
        'max_points' => 100,
    ]));

    $data = json_decode((string) $result, true);

    expect($data['max_points'])->toBe(100)
        ->and($data['criteria'])->toHaveCount(3)
        ->and($data['criteria'][0]['dimension'])->toBe('Content Accuracy & Mastery');
});

it('requires human approval before committing grades to student submissions', function (): void {
    $tool = new CommitSubmissionGradeTool;
    $approval = $tool->shouldRequestApproval(new Request([
        'submission_id' => 5,
        'points' => 95,
        'feedback' => 'Great work',
    ]));

    expect($approval)->not->toBeNull()
        ->and($approval->reason)->toContain('95 points');
});

it('detects at-risk students based on missing submissions', function (): void {
    $faculty = App\Models\Faculty::factory()->create();
    $facultyUser = User::factory()->create(['role' => App\Enums\UserRole::Professor, 'record_id' => $faculty->id]);
    $class = Classes::factory()->create(['faculty_id' => $faculty->id]);
    $student = Student::factory()->create();
    $class->class_enrollments()->create([
        'student_id' => $student->id,
    ]);

    $this->actingAs($facultyUser);
    $tool = new DetectAtRiskStudentsTool;
    $result = $tool->handle(new Request([
        'class_id' => $class->id,
    ]));

    $data = json_decode((string) $result, true);

    expect($data['class_id'])->toBe($class->id)
        ->and($data['total_students'])->toBe(1);
});

it('drafts compassionate intervention notice for at-risk student', function (): void {
    $faculty = App\Models\Faculty::factory()->create();
    $facultyUser = User::factory()->create(['role' => App\Enums\UserRole::Professor, 'record_id' => $faculty->id]);
    $class = Classes::factory()->create(['faculty_id' => $faculty->id]);
    $student = Student::factory()->create([
        'first_name' => 'Carlo',
        'last_name' => 'Aquino',
    ]);
    $class->class_enrollments()->create([
        'student_id' => $student->id,
    ]);

    $this->actingAs($facultyUser);
    $tool = new DraftInterventionNoticeTool;
    $result = $tool->handle(new Request([
        'student_id' => $student->id,
        'course_title' => 'Data Structures and Algorithms',
        'reason' => 'three consecutive missed quizzes',
    ]));

    $data = json_decode((string) $result, true);

    expect($data['recipient'])->toBe('Carlo Aquino')
        ->and($data['body'])->toContain('three consecutive missed quizzes')
        ->and($data['body'])->toContain('office hours');
});

it('requires human approval before batch clearing student holds in registrar', function (): void {
    $tool = new BatchUpdateClearanceTool;
    $approval = $tool->shouldRequestApproval(new Request([
        'clearance_ids' => [1, 2, 3],
    ]));

    expect($approval)->not->toBeNull()
        ->and($approval->reason)->toContain('3 clearance records');
});

it('explains student statement of account breakdown from the billing ledger', function (): void {
    $school = App\Models\School::factory()->create();
    app(App\Services\TenantContext::class)->setCurrentSchool($school);

    Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'view_tuition_fees', 'guard_name' => 'web']);
    $staff = User::factory()->create(['role' => App\Enums\UserRole::Admin, 'school_id' => $school->id]);
    $staff->givePermissionTo('view_tuition_fees');
    $this->actingAs($staff);

    $student = Student::factory()->create([
        'first_name' => 'Maria',
        'last_name' => 'Santos',
        'student_id' => 2026099,
        'school_id' => $school->id,
        'institution_id' => $school->id,
    ]);

    $tuition = Database\Factories\StudentTuitionFactory::new()->create([
        'student_id' => $student->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'overall_tuition' => 24000.00,
        'total_tuition' => 20000.00,
        'total_lectures' => 16000.00,
        'total_laboratory' => 4000.00,
        'paid' => 9000.00,
    ]);

    $tool = new ExplainStatementOfAccountTool;
    $result = $tool->handle(new Request([
        'student' => '2026099',
    ]));

    $data = json_decode((string) $result, true);

    expect($data['student']['student_number'])->toBe('2026099')
        ->and($data['account_count'])->toBe(1)
        ->and($data['accounts'][0]['tuition_id'])->toBe($tuition->id)
        ->and($data['accounts'][0]['assessment']['total_assessed'])->toEqual(24000.0)
        ->and($data['accounts'][0]['total_paid'])->toEqual(9000.0)
        ->and($data['accounts'][0]['balance_due'])->toEqual(15000.0)
        ->and($data['totals']['balance_due'])->toEqual(15000.0)
        ->and($data['source'])->toBe('official_billing_ledger');
});

it('never invents a balance for a student without an assessment', function (): void {
    $school = App\Models\School::factory()->create();
    app(App\Services\TenantContext::class)->setCurrentSchool($school);

    Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'view_tuition_fees', 'guard_name' => 'web']);
    $staff = User::factory()->create(['role' => App\Enums\UserRole::Admin, 'school_id' => $school->id]);
    $staff->givePermissionTo('view_tuition_fees');
    $this->actingAs($staff);

    $student = Student::factory()->create([
        'first_name' => 'Juan',
        'last_name' => 'Dela Cruz',
        'student_id' => 2026100,
        'school_id' => $school->id,
        'institution_id' => $school->id,
    ]);

    $tool = new ExplainStatementOfAccountTool;
    $result = $tool->handle(new Request([
        'student' => '2026100',
    ]));

    $data = json_decode((string) $result, true);

    // The previous implementation returned a hardcoded 28500.00 assessed and
    // 15000.00 paid for every student. An unassessed student must now report
    // zeroes plus an explanation, never someone else's numbers.
    expect($data['account_count'])->toBe(0)
        ->and($data['totals']['total_assessed'])->toEqual(0.0)
        ->and($data['totals']['balance_due'])->toEqual(0.0)
        ->and($data['message'])->toContain('No tuition assessment');
});

it('requires a student identifier before explaining a statement of account', function (): void {
    $tool = new ExplainStatementOfAccountTool;
    $data = json_decode((string) $tool->handle(new Request([])), true);

    expect($data['error'])->toBeTrue()
        ->and($data['message'])->toContain('student number, name, or email is required');
});

it('refuses to expose one student financial records to another', function (): void {
    Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'view_tuition_fees', 'guard_name' => 'web']);
    $staff = User::factory()->create(['role' => App\Enums\UserRole::Admin]);
    $staff->givePermissionTo('view_tuition_fees');
    $this->actingAs($staff);

    $school = App\Models\School::factory()->create();
    app(App\Services\TenantContext::class)->setCurrentSchool($school);

    $victim = Student::factory()->create([
        'first_name' => 'Maria',
        'last_name' => 'Santos',
        'student_id' => 2026801,
        'school_id' => $school->id,
        'institution_id' => $school->id,
    ]);
    Database\Factories\StudentTuitionFactory::new()->create([
        'student_id' => $victim->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'overall_tuition' => 31000.00,
        'paid' => 1000.00,
    ]);

    // A student-role caller may reach this tool through BursarFinanceAgent, so
    // the self-access rule has to be enforced inside the tool itself.
    $tool = new ExplainStatementOfAccountTool;

    $this->actingAs($staff);
    $permitted = json_decode((string) $tool->handle(new Request(['student' => '2026801'])), true);
    expect($permitted['student']['student_number'])->toBe('2026801');

    // No finance permission at all.
    $unprivileged = User::factory()->create(['role' => App\Enums\UserRole::Admin]);
    $this->actingAs($unprivileged);
    $denied = json_decode((string) $tool->handle(new Request(['student' => '2026801'])), true);

    expect($denied['error'])->toBeTrue()
        ->and($denied['message'])->toContain('not permitted to view tuition');
    expect($denied)->not->toHaveKey('accounts');
});

it('validates tuition adjustment spreadsheet and catches duplicate rows', function (): void {
    $tool = new ValidateAdjustmentSpreadsheetTool;
    $result = $tool->handle(new Request([
        'rows' => [
            ['student_id' => 10, 'amount' => 1500, 'type' => 'discount', 'reason' => 'Sibling discount'],
            ['student_id' => 10, 'amount' => 1000, 'type' => 'discount', 'reason' => 'Duplicate row'],
        ],
    ]));

    $data = json_decode((string) $result, true);

    expect($data['passed'])->toBeFalse()
        ->and($data['anomaly_count'])->toBe(1)
        ->and($data['anomalies'][0]['issue'])->toContain('duplicate');
});

it('simulates scholarship discount rates accurately', function (): void {
    $tool = new SimulateScholarshipAdjustmentTool;
    $result = $tool->handle(new Request([
        'scholarship_type' => 'full',
        'base_tuition' => 20000,
    ]));

    $data = json_decode((string) $result, true);

    expect($data['discount_percentage'])->toBe(100)
        ->and((float) $data['net_tuition_due'])->toEqual(0.0);
});

it('requires human approval before applying financial adjustments to ledgers', function (): void {
    $tool = new ApplyTuitionAdjustmentBatchTool;
    $approval = $tool->shouldRequestApproval(new Request([
        'adjustments' => [
            ['student_id' => 1, 'amount' => 500, 'reason' => 'Late refund'],
        ],
        'justification' => 'Authorized by Bursar',
    ]));

    expect($approval)->not->toBeNull()
        ->and($approval->reason)->toContain('financial adjustments');
});

it('reports recorded academic period and marks unstored handbook topics as unavailable in CampusKnowledgeSearchTool', function (): void {
    $tool = new CampusKnowledgeSearchTool;
    $result = json_decode((string) $tool->handle(new Request([
        'query' => 'What is the attendance and clearance policy?',
    ])), true);

    expect($result['available'])->toBeFalse()
        ->and($result['status'])->toBe('unavailable')
        ->and($result['unavailable_topics'])->toContain('attendance', 'clearance')
        ->and($result)->toHaveKey('academic_period');
});

/**
 * Every agent the /administrators/ai page offers must be able to reach the
 * KoAkademy MCP tools.
 *
 * AdminExecutiveAgent bridged MCP tools while registrar_auditor,
 * bursar_finance and campus_support exposed built-in tools only, so 34 of the
 * 34 MCP tools were unreachable from three of the four agents on that page.
 */
it('gives every administrator page agent access to MCP tools', function (): void {
    $agents = [
        AdminExecutiveAgent::class,
        RegistrarAuditAgent::class,
        BursarFinanceAgent::class,
        CampusSupportAgent::class,
    ];

    foreach ($agents as $agent) {
        $bridged = collect((new $agent)->tools())
            ->filter(fn ($tool): bool => $tool instanceof McpServerTool)
            ->map(fn (McpServerTool $tool): string => $tool->name())
            ->values();

        expect($bridged)
            ->not->toBeEmpty(class_basename($agent).' exposes no MCP tools');
    }
});

it('gives the registrar, bursar, and campus agents the domain MCP tools they need', function (): void {
    $names = fn ($agent): array => collect($agent->tools())
        ->filter(fn ($tool): bool => $tool instanceof McpServerTool)
        ->map(fn (McpServerTool $tool): string => $tool->name())
        ->all();

    expect($names(new RegistrarAuditAgent))
        ->toContain('get-student-profile-tool', 'search-students-tool', 'get-enrollment-status-tool', 'get-course-curriculum-tool');

    expect($names(new BursarFinanceAgent))
        ->toContain('get-statement-of-account-tool', 'get-student-profile-tool');

    expect($names(new CampusSupportAgent))
        ->toContain('get-my-context-tool', 'get-school-details-tool');
});

/**
 * Campus support answers questions from students and visitors, so it is
 * deliberately not given record-level read access. It reports institutional
 * facts and schedules, and escalates anything about a specific account.
 */
it('keeps record-level tools away from the campus support agent', function (): void {
    $names = collect((new CampusSupportAgent)->tools())
        ->filter(fn ($tool): bool => $tool instanceof McpServerTool)
        ->map(fn (McpServerTool $tool): string => $tool->name())
        ->all();

    expect($names)
        ->not->toContain('get-student-profile-tool', 'search-students-tool', 'get-statement-of-account-tool', 'list-student-enrollments-tool');

    // The instructions have to say so, or the model will simply try.
    expect((string) (new CampusSupportAgent)->instructions())
        ->toContain('cannot read student profiles');
});

/**
 * The instructions drive tool routing, so every MCP tool an agent exposes has
 * to be named in the instructions under the name the model will actually see.
 * A rename that missed the prose silently costs routing accuracy.
 */
it('names every MCP tool in the instructions under its exposed name', function (): void {
    $agents = [
        new AdminExecutiveAgent,
        new RegistrarAuditAgent,
        new BursarFinanceAgent,
        new CampusSupportAgent,
    ];

    $unnamed = [];

    foreach ($agents as $agent) {
        $instructions = (string) $agent->instructions();

        foreach ($agent->tools() as $tool) {
            if (! $tool instanceof McpServerTool) {
                continue;
            }

            if (! str_contains($instructions, $tool->name())) {
                $unnamed[] = class_basename($agent).': '.$tool->name();
            }
        }
    }

    // A tool the instructions never name is a tool the model is far less
    // likely to reach, so this is a routing regression, not a cosmetic one.
    expect($unnamed)->toBe([]);
});

it('does not register duplicate native and wrapped MCP tools on the same agent', function (): void {
    $agents = [
        new AdminExecutiveAgent,
        new RegistrarAuditAgent,
        new BursarFinanceAgent,
        new CampusSupportAgent,
    ];

    $duplicates = [];

    foreach ($agents as $agent) {
        $seen = [];

        foreach ($agent->tools() as $tool) {
            $exposedName = $tool instanceof McpServerTool ? $tool->name() : class_basename($tool);
            $normalized = mb_strtolower((string) preg_replace('/[^a-z0-9]/i', '', $exposedName));

            if (isset($seen[$normalized])) {
                $duplicates[] = class_basename($agent).': '.$seen[$normalized].' vs '.$exposedName;
            }

            $seen[$normalized] = $exposedName;
        }
    }

    expect($duplicates)->toBe([]);
});

/**
 * A bridged tool has to actually run, not merely appear in the array. The
 * adapter builds an MCP request from the AI request and hands back the
 * structured content.
 */
it('invokes a bridged MCP tool through the resilient wrapper', function (): void {
    $school = App\Models\School::factory()->create();
    app(App\Services\TenantContext::class)->setCurrentSchool($school);

    Spatie\Permission\Models\Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('super_admin');
    $this->actingAs($admin);

    $tool = new ResilientMcpServerTool(new GetSchoolDetailsTool);
    $data = json_decode((string) $tool->handle(new Request([])), true);

    expect($data['id'])->toBe($school->id)
        ->and($data['name'])->toBe($school->name)
        ->and($data)->toHaveKey('departments')
        ->and($data)->toHaveKey('curriculum_capabilities');
});

/**
 * An MCP tool the caller is not entitled to must degrade into a readable error
 * rather than an exception, because the AI SDK re-throws anything a tool
 * throws. Without the wrapper an authorization denial would fail the whole
 * chat turn instead of reaching the model as an explanation.
 */
it('reports an mcp access denial to the model instead of throwing', function (): void {
    $school = App\Models\School::factory()->create();
    app(App\Services\TenantContext::class)->setCurrentSchool($school);

    // A plain student account may not read another student's account record.
    $student = Student::factory()->create(['school_id' => $school->id, 'institution_id' => $school->id]);
    $user = User::factory()->create(['role' => App\Enums\UserRole::Student]);
    $this->actingAs($user);

    $tool = new ResilientMcpServerTool(new GetStudentProfileTool);
    $data = json_decode((string) $tool->handle(new Request(['student_id' => $student->id])), true);

    expect($data['error'])->toBeTrue()
        ->and($data['denied'])->toBeTrue()
        ->and($data['tool'])->toBe('get-student-profile-tool')
        ->and($data['guidance'])->toContain('do not substitute a guess');
});

/**
 * The plain SDK wrapper still throws, which is the reason the resilient
 * subclass exists. If laravel/ai ever converts tool exceptions into tool
 * output on its own, this wrapper can be retired.
 */
it('would fail the turn without the resilient wrapper, which is why it exists', function (): void {
    $school = App\Models\School::factory()->create();
    app(App\Services\TenantContext::class)->setCurrentSchool($school);

    $student = Student::factory()->create(['school_id' => $school->id, 'institution_id' => $school->id]);
    $user = User::factory()->create(['role' => App\Enums\UserRole::Student]);
    $this->actingAs($user);

    $bare = new McpServerTool(new GetStudentProfileTool);

    expect(fn (): string => $bare->handle(new Request(['student_id' => $student->id])))
        ->toThrow(AuthorizationException::class);
});

it('creates official support tickets when needed', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $tool = new CreateHelpTicketTool;
    $result = $tool->handle(new Request([
        'subject' => 'Unable to access LMS quiz',
        'type' => 'technical_issue',
        'message' => 'The quiz times out when loading from home network.',
        'priority' => 'high',
    ]));

    $data = json_decode((string) $result, true);

    expect($data['status'])->toBe('open')
        ->and(HelpTicket::query()->where('user_id', $user->id)->exists())->toBeTrue();
});

it('escalates complex inquiries to the proper department desk', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $tool = new EscalateToDepartmentTool;
    $result = $tool->handle(new Request([
        'target_department' => 'Registrar',
        'summary_of_inquiry' => 'Transfer credentials from previous university need manual evaluation.',
        'urgency' => 'high',
    ]));

    $data = json_decode((string) $result, true);

    expect($data['status'])->toBe('escalated_to_staff')
        ->and($data['target_department'])->toBe('Registrar');
});

it('supports sub-agent tool invocation on FacultyCopilotAgent', function (): void {
    FacultyCopilotAgent::fake([
        'I have analyzed the class attendance and generated the requested rubric.',
    ]);

    $agent = new FacultyCopilotAgent;
    $response = $agent->prompt('Analyze student risk in my section and generate a rubric.');

    expect((string) $response)->toContain('generated the requested rubric');
    FacultyCopilotAgent::assertPrompted('Analyze student risk in my section and generate a rubric.');
});

it('supports RegistrarAuditAgent and BursarFinanceAgent in AiChatController with role enforcement', function (): void {
    RegistrarAuditAgent::fake(['All graduation holds have been audited.']);
    BursarFinanceAgent::fake(['The tuition breakdown has been computed.']);

    $admin = User::factory()->create(['role' => App\Enums\UserRole::SuperAdmin]);
    $student = User::factory()->create(['role' => App\Enums\UserRole::Student]);

    // Admin can access Registrar Audit Agent route
    $responseA = $this->actingAs($admin)->postJson('/ai/chat', [
        'agent' => 'registrar_auditor',
        'message' => 'Check graduation clearance for student 1',
    ]);
    $responseA->assertOk();

    // Student is forbidden from accessing Registrar Audit Agent
    $forbiddenResponse = $this->actingAs($student)->postJson('/ai/chat', [
        'agent' => 'registrar_auditor',
        'message' => 'Check graduation clearance for student 1',
    ]);
    $forbiddenResponse->assertForbidden();

    // Student can access Bursar Finance Agent route
    $responseB = $this->actingAs($student)->postJson('/ai/chat', [
        'agent' => 'bursar_finance',
        'message' => 'Explain my tuition fees',
    ]);
    $responseB->assertOk();
});

it('sanitizes credit cards and SSNs via SanitizePromptMiddleware', function (): void {
    $middleware = new App\Ai\Middleware\SanitizePromptMiddleware;
    $agent = new StudentAdvisorAgent;
    $step = new Laravel\Ai\PendingStep(
        number: 0,
        isFinalStep: true,
        provider: 'openai',
        model: 'test-model',
        instructions: null,
        messages: [new Laravel\Ai\Messages\UserMessage('My card is 4111 2222 3333 4444 and ssn is 123-45-6789')],
        tools: [],
        schema: null,
        options: null,
    );

    $middleware->handle($step, function ($nextStep) {
        $content = $nextStep->messages[0]->content;

        expect($content)->toContain('[REDACTED_PAYMENT_CARD]')
            ->and($content)->toContain('[REDACTED_IDENTIFIER]')
            ->and($content)->not->toContain('4111 2222 3333 4444')
            ->and($content)->not->toContain('123-45-6789');

        return new class
        {
            public function then(Closure $cb)
            {
                return $this;
            }
        };
    });
});

it('queries institutional analytics metrics across categories', function (): void {
    $tool = new App\Ai\Tools\QueryCampusAnalyticsTool;

    $overview = $tool->handle(new Request(['category' => 'overview']));
    $overviewData = json_decode((string) $overview, true);

    expect($overviewData)->toHaveKey('headline_metrics')
        ->and($overviewData['headline_metrics'])->toHaveKey('total_student_population');

    $finance = $tool->handle(new Request(['category' => 'finance']));
    $financeData = json_decode((string) $finance, true);

    expect($financeData)->toHaveKey('collection_efficiency_percent')
        ->and($financeData)->toHaveKey('assessed_tuition')
        ->and($financeData)->toHaveKey('collected_payments')
        ->and($financeData)->toHaveKey('outstanding_balance')
        // Metrics that cannot be derived from recorded data must be reported as
        // unavailable rather than filled with a plausible placeholder.
        ->and($overviewData['unavailable'])->toHaveKey('retention_rate_percent');
});

it('formats interactive visual analytics chart artifacts', function (): void {
    $tool = new App\Ai\Tools\GenerateAnalyticsChartTool;
    $result = $tool->handle(new Request([
        'chart_type' => 'bar',
        'title' => 'Enrollment by Department',
        'description' => 'Student distribution across academic colleges',
        'data' => [
            ['label' => 'Computer Studies', 'value' => 320],
            ['label' => 'Business', 'value' => 210],
        ],
        'metric_unit' => 'students',
    ]));

    $data = json_decode((string) $result, true);

    expect($data['_type'])->toBe('chart_artifact')
        ->and($data['chart_type'])->toBe('bar')
        ->and($data['data'])->toHaveCount(2)
        ->and($data['data'][0]['value'])->toBe(320);
});

it('generates downloadable administrative documents and stores them in cache', function (): void {
    $tool = new App\Ai\Tools\GenerateAdministrativeDocumentTool;
    $result = $tool->handle(new Request([
        'title' => 'Semester End Clearance Memo',
        'format' => 'pdf',
        'document_category' => 'clearance_memo',
        'content_markdown' => "# Official Circular\nAll students must complete clearance before enrollment.",
        'summary' => 'Directives on library and accounting hold settlements.',
    ]));

    $data = json_decode((string) $result, true);

    expect($data['_type'])->toBe('document_artifact')
        ->and($data['format'])->toBe('pdf')
        ->and($data)->toHaveKey('document_id')
        ->and($data['download_url'])->toContain('/ai/download-document/');

    // Assert it is stored in cache
    expect(Illuminate\Support\Facades\Cache::has("ai:doc:{$data['document_id']}"))->toBeTrue();

    // Tolerates uppercase format, custom category, and content alias
    $flexibleResult = $tool->handle(new Request([
        'title' => 'Formal PDF Memo',
        'format' => 'PDF',
        'document_category' => 'formal_pdf_memo',
        'content' => "# Policy Directives\nAcademic period alignment complete.",
    ]));
    $flexibleData = json_decode((string) $flexibleResult, true);

    expect($flexibleData['_type'])->toBe('document_artifact')
        ->and($flexibleData['format'])->toBe('pdf')
        ->and($flexibleData['filename'])->toBe('Formal_PDF_Memo.pdf')
        ->and($flexibleData)->toHaveKey('document_id');
});

it('allows admin to stream chat, fetch KPI summaries, and download documents via AdministratorAiController', function (): void {
    AdminExecutiveAgent::fake([
        'Here is the executive report on campus operations.',
    ]);

    $admin = User::factory()->create(['role' => App\Enums\UserRole::SuperAdmin]);

    // 1. Chat endpoint
    $chatRes = $this->actingAs($admin)->postJson('/administrators/ai/chat', [
        'agent' => 'admin_executive',
        'message' => 'Summarize campus operations',
    ]);
    $chatRes->assertOk();

    // 2. Analytics KPI summary
    $summaryRes = $this->actingAs($admin)->getJson('/administrators/ai/analytics-summary');
    $summaryRes->assertOk()
        ->assertJsonStructure(['academic_period', 'kpis', 'quick_prompts']);

    // 3. Document download endpoint
    $tool = new App\Ai\Tools\GenerateAdministrativeDocumentTool;
    $docJson = json_decode((string) $tool->handle(new Request([
        'title' => 'Executive Summary',
        'format' => 'csv',
        'document_category' => 'enrollment_report',
        'content_markdown' => "Metric,Count\nEnrolled,450\nRetention,95%",
    ])), true);

    $downloadRes = $this->actingAs($admin)->get("/administrators/ai/download-document/{$docJson['document_id']}");
    $downloadRes->assertOk();
    expect($downloadRes->headers->get('content-type'))->toContain('text/csv');

    $generalDownloadRes = $this->actingAs($admin)->get("/ai/download-document/{$docJson['document_id']}");
    $generalDownloadRes->assertOk();
    expect($generalDownloadRes->headers->get('content-type'))->toContain('text/csv');

    // 4. On-the-fly export endpoint
    $exportRes = $this->actingAs($admin)->post('/administrators/ai/export-document', [
        'title' => 'Live Memo',
        'format' => 'markdown',
        'content' => '# Official Memo',
    ]);
    $exportRes->assertOk();
    expect($exportRes->headers->get('content-type'))->toContain('text/markdown');
});

it('processes uploaded images, spreadsheets, and documents for AI consumption', function (): void {
    $processor = app(App\Services\Ai\AiAttachmentProcessor::class);

    // 1. Uploaded CSV spreadsheet
    $csvFile = Illuminate\Http\UploadedFile::fake()->createWithContent('grades.csv', "Student,Score\nJuan,95\nMaria,98");
    $resultCsv = $processor->process([$csvFile], 'Analyze this grade list');

    expect($resultCsv['enrichedPrompt'])->toContain('Juan')
        ->and($resultCsv['enrichedPrompt'])->toContain('Score')
        ->and($resultCsv['attachments'])->toBeEmpty();

    // 2. Uploaded image
    $imageFile = Illuminate\Http\UploadedFile::fake()->image('campus_map.png', 400, 300);
    $resultImg = $processor->process([$imageFile], 'What is in this image?');

    expect($resultImg['attachments'])->toHaveCount(1)
        ->and($resultImg['attachments'][0])->toBeInstanceOf(Laravel\Ai\Files\Image::class);
});

it('accepts file attachments on the administrative ai chat endpoint', function (): void {
    AdminExecutiveAgent::fake([
        'I have parsed the attached spreadsheet and generated your report.',
    ]);

    $admin = User::factory()->create(['role' => App\Enums\UserRole::SuperAdmin]);
    $sheetFile = Illuminate\Http\UploadedFile::fake()->createWithContent('enrollment.csv', "Department,Count\nCCS,400\nCBA,300");

    $response = $this->actingAs($admin)->post('/administrators/ai/chat', [
        'agent' => 'admin_executive',
        'message' => 'Analyze the attached enrollment numbers',
        'attachments' => [$sheetFile],
    ]);

    $response->assertOk();
});

it('accepts custom model selection and streams response with diagnostics', function (): void {
    AdminExecutiveAgent::fake([
        'Responding with custom model.',
    ]);

    $admin = User::factory()->create(['role' => App\Enums\UserRole::SuperAdmin]);

    $response = $this->actingAs($admin)->post('/administrators/ai/chat', [
        'agent' => 'admin_executive',
        'message' => 'Hello from custom model',
        'model' => 'vllm-cluster:meta-llama/Llama-3.3-70B-Instruct',
    ]);

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('text/event-stream');
});

it('surfaces error diagnostics with provider context when AI streaming fails', function (): void {
    config(['ai.security.allowed_private_hosts' => ['127.0.0.1']]);

    $admin = User::factory()->create(['role' => App\Enums\UserRole::SuperAdmin]);

    // Force an unconfigured/invalid provider to test error reporting
    config(['ai.default' => 'unreachable_custom_provider']);
    config(['ai.providers.unreachable_custom_provider' => [
        'driver' => 'openai-compatible',
        'url' => 'http://127.0.0.1:9999/v1',
        'key' => 'bad-key',
        'models' => ['text' => ['default' => 'invalid-model']],
    ]]);

    $response = $this->actingAs($admin)->post('/administrators/ai/chat', [
        'agent' => 'admin_executive',
        'message' => 'Test error handling',
        'provider' => 'unreachable_custom_provider',
    ]);

    $response->assertOk();
    $content = $response->streamedContent();

    expect($content)->toContain('"type":"error"')
        ->and($content)->toContain('unreachable_custom_provider');
});

it('filters out unconfigured providers from model options in analyticsSummary', function (): void {
    $service = app(App\Services\Ai\AiSettingsService::class);

    // Save with OpenAI configured (has key), and custom vllm configured, but Anthropic has no key
    $service->merge([
        'enabled' => true,
        'primary_provider' => 'anthropic',
        'providers' => [
            'anthropic' => ['enabled' => true, 'api_key' => ''],
            'openai' => ['enabled' => true, 'api_key' => 'sk-valid-key', 'default_chat_model' => 'gpt-4o'],
        ],
        'custom_providers' => [
            'campus_vllm' => [
                'key' => 'campus_vllm',
                'label' => 'Campus GPU Cluster',
                'enabled' => true,
                'base_url' => 'http://192.168.1.50:8000/v1',
                'default_chat_model' => 'llama-3.3-70b',
            ],
            'disabled_custom' => [
                'key' => 'disabled_custom',
                'label' => 'Disabled Cluster',
                'enabled' => false,
                'base_url' => 'http://192.168.1.60:8000/v1',
                'default_chat_model' => 'llama-old',
            ],
        ],
    ]);

    $admin = User::factory()->create(['role' => App\Enums\UserRole::SuperAdmin]);
    $response = $this->actingAs($admin)->getJson('/administrators/ai/analytics-summary');

    $response->assertOk();
    $data = $response->json();

    $models = $data['models'];
    $modelIds = array_column($models, 'id');
    $providers = array_unique(array_column($models, 'provider'));

    // Anthropic should NOT be in models because it has no key!
    expect($providers)->not->toContain('anthropic')
        // Disabled custom provider should NOT be in models!
        ->and($providers)->not->toContain('disabled_custom')
        // Configured providers should be present and grouped!
        ->and($modelIds)->toContain('openai:gpt-4o')
        ->and($modelIds)->toContain('campus_vllm:llama-3.3-70b')
        ->and($models[0])->toHaveKey('provider_name');
});

it('automatically falls back to configured custom provider on general ai chat endpoint', function (): void {
    config(['ai.security.allowed_private_hosts' => ['localhost']]);

    StudentAdvisorAgent::fake([
        'Responding from custom provider fallback.',
    ]);

    $service = app(App\Services\Ai\AiSettingsService::class);
    $service->merge([
        'enabled' => true,
        'primary_provider' => 'anthropic',
        'providers' => [
            'anthropic' => ['enabled' => true, 'api_key' => ''],
        ],
        'custom_providers' => [
            'local_vllm' => [
                'key' => 'local_vllm',
                'label' => 'Local vLLM',
                'enabled' => true,
                'base_url' => 'http://localhost:8000/v1',
                'default_chat_model' => 'qwen-2.5',
            ],
        ],
    ]);

    $student = User::factory()->create(['role' => App\Enums\UserRole::Student]);

    $response = $this->actingAs($student)->post('/ai/chat', [
        'agent' => 'student_advisor',
        'message' => 'Hello advisor',
    ]);

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('text/event-stream');
});

it('retrieves enrolled students in a class via GetClassEnrollmentsTool', function (): void {
    $this->actingAs(User::factory()->create(['role' => App\Enums\UserRole::Admin]));

    $class = Classes::factory()->create([
        'subject_code' => 'CS101',
        'section' => '1A',
        'school_year' => '2026-2027',
        'semester' => 1,
    ]);

    $student = Student::factory()->create([
        'first_name' => 'Maria',
        'last_name' => 'Clara',
        'student_id' => 2026123,
    ]);

    App\Models\ClassEnrollment::create([
        'class_id' => $class->id,
        'student_id' => $student->id,
        'status' => 'enrolled',
        'school_id' => $class->school_id,
    ]);

    $tool = new App\Ai\Tools\GetClassEnrollmentsTool;
    $result = $tool->handle(new Request(['subject_code' => 'CS101', 'section' => '1A']));
    $data = json_decode((string) $result, true);

    expect($data)->toHaveKey('students')
        ->and($data['students'])->toHaveCount(1)
        ->and($data['students'][0]['name'])->toBe('Maria Clara')
        ->and((int) $data['students'][0]['student_number'])->toBe(2026123)
        ->and($data['enrolled_count'])->toBe(1);
});

it('retrieves enrolled students across sections prioritizing active academic period via GetClassEnrollmentsTool', function (): void {
    $this->actingAs(User::factory()->create(['role' => App\Enums\UserRole::Admin]));

    // Old inactive class with 0 enrollments
    Classes::factory()->create([
        'subject_code' => 'GE-1',
        'section' => 'A',
        'school_year' => '2024-2025',
        'semester' => 1,
    ]);

    // Active current academic period classes
    $classA = Classes::factory()->create([
        'subject_code' => 'GE-1',
        'section' => 'A',
        'school_year' => '2026-2027',
        'semester' => 1,
    ]);
    $classB = Classes::factory()->create([
        'subject_code' => 'GE-1',
        'section' => 'B',
        'school_year' => '2026-2027',
        'semester' => 1,
    ]);

    $studentA = Student::factory()->create([
        'first_name' => 'Juan',
        'last_name' => 'Luna',
        'student_id' => 2026001,
    ]);
    $studentB = Student::factory()->create([
        'first_name' => 'Andres',
        'last_name' => 'Bonifacio',
        'student_id' => 2026002,
    ]);

    App\Models\ClassEnrollment::create([
        'class_id' => $classA->id,
        'student_id' => $studentA->id,
        'status' => 'enrolled',
        'school_id' => $classA->school_id,
    ]);
    App\Models\ClassEnrollment::create([
        'class_id' => $classB->id,
        'student_id' => $studentB->id,
        'status' => 'enrolled',
        'school_id' => $classB->school_id,
    ]);

    $tool = new App\Ai\Tools\GetClassEnrollmentsTool;

    // 1. Querying only subject code (lowercase 'ge-1') finds current period classes and aggregates both sections
    $resAll = $tool->handle(new Request(['subject_code' => 'ge-1']));
    $dataAll = json_decode((string) $resAll, true);

    expect($dataAll)->toHaveKey('students')
        ->and($dataAll['enrolled_count'])->toBe(2)
        ->and($dataAll['total_sections'])->toBe(2)
        ->and($dataAll['students'])->toHaveCount(2)
        ->and($dataAll['students'][0]['section'])->toBe('A')
        ->and($dataAll['students'][1]['section'])->toBe('B');

    // 2. Querying with space ('GE 1') and specific section 'a' (case-insensitive)
    $resSection = $tool->handle(new Request(['subject_code' => 'GE 1', 'section' => 'a']));
    $dataSection = json_decode((string) $resSection, true);

    expect($dataSection)->toHaveKey('students')
        ->and($dataSection['enrolled_count'])->toBe(1)
        ->and($dataSection['section'])->toBe('A')
        ->and($dataSection['students'][0]['name'])->toBe('Juan Luna');
});

it('searches class schedules via LookupClassSchedulesTool', function (): void {
    Classes::factory()->create([
        'subject_code' => 'MATH101',
        'section' => 'SEC-M',
    ]);

    $tool = new App\Ai\Tools\LookupClassSchedulesTool;
    $result = $tool->handle(new Request(['subject_code' => 'MATH101']));
    $data = json_decode((string) $result, true);

    expect($data)->toHaveKey('classes')
        ->and($data['count'])->toBeGreaterThanOrEqual(1)
        ->and($data['classes'][0]['subject_code'])->toContain('MATH101');
});

it('searches class schedules by faculty name via LookupClassSchedulesTool', function (): void {
    $faculty = App\Models\Faculty::factory()->create([
        'first_name' => 'Severino',
        'last_name' => 'Reyes',
    ]);
    $class = Classes::factory()->create([
        'faculty_id' => $faculty->id,
        'subject_code' => 'LIT101',
        'section' => 'SEC-L',
    ]);

    $tool = new App\Ai\Tools\LookupClassSchedulesTool;

    // Case-insensitive query (lowercase)
    $resultLower = $tool->handle(new Request(['query' => 'severino']));
    $dataLower = json_decode((string) $resultLower, true);

    // Full name query
    $resultFull = $tool->handle(new Request(['query' => 'severino reyes']));
    $dataFull = json_decode((string) $resultFull, true);

    expect($dataLower)->toHaveKey('classes')
        ->and($dataLower['count'])->toBeGreaterThanOrEqual(1)
        ->and($dataLower['classes'][0]['faculty'])->toContain('Severino')
        ->and($dataFull)->toHaveKey('classes')
        ->and($dataFull['count'])->toBeGreaterThanOrEqual(1)
        ->and($dataFull['classes'][0]['faculty'])->toContain('Severino');
});

it('searches student directory via SearchStudentsTool', function (): void {
    $student = Student::factory()->create([
        'first_name' => 'Crisostomo',
        'middle_name' => 'Diaz',
        'last_name' => 'Ibarra',
        'student_id' => 2026999,
    ]);

    // The directory is permission-gated, so the caller must be authorized.
    $admin = User::factory()->create();
    Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'View:Student', 'guard_name' => 'web']);
    $admin->givePermissionTo('View:Student');
    Illuminate\Support\Facades\Auth::login($admin);

    $tool = new App\Ai\Tools\SearchStudentsTool;
    $result = $tool->handle(new Request(['query' => 'Crisostomo']));
    $data = json_decode((string) $result, true);

    // Results are ordered by surname, and other fixture students may share the
    // given name, so assert on the located record rather than the first row.
    $match = collect($data['students'])->firstWhere('student_number', '2026999');

    expect($data)->toHaveKey('students')
        ->and($data['total_matched'])->toBeGreaterThanOrEqual(1)
        ->and($match)->not->toBeNull()
        ->and($match['name'])->toBe($student->full_name)
        ->and($match['name'])->toContain('Ibarra');
});

it('retrieves class grades sheet via GetClassGradesTool', function (): void {
    $this->actingAs(User::factory()->create(['role' => App\Enums\UserRole::Admin]));

    $class = Classes::factory()->create([
        'subject_code' => 'CS102',
        'section' => '1B',
    ]);

    $student = Student::factory()->create([
        'first_name' => 'Basilio',
        'last_name' => 'Alvarez',
        'student_id' => 2026456,
    ]);

    App\Models\ClassEnrollment::create([
        'class_id' => $class->id,
        'student_id' => $student->id,
        'status' => 'enrolled',
        'prelim_grade' => 1.5,
        'midterm_grade' => 1.75,
        'finals_grade' => 1.25,
        'remarks' => 'Passed',
        'school_id' => $class->school_id,
    ]);

    $tool = new App\Ai\Tools\GetClassGradesTool;
    $result = $tool->handle(new Request(['subject_code' => 'CS102', 'section' => '1B']));
    $data = json_decode((string) $result, true);

    expect($data)->toHaveKey('grade_sheet')
        ->and($data['total_students'])->toBe(1)
        ->and($data['passed_count'])->toBe(1)
        ->and($data['grade_sheet'][0]['name'])->toBe('Basilio Alvarez')
        ->and($data['grade_sheet'][0]['finals'])->toBe(1.25);
});

it('retrieves class attendance breakdown via GetClassAttendanceSummaryTool', function (): void {
    $this->actingAs(User::factory()->create(['role' => App\Enums\UserRole::Admin]));

    $class = Classes::factory()->create([
        'subject_code' => 'ENG101',
        'section' => 'SEC-A',
    ]);

    $student = Student::factory()->create([
        'first_name' => 'Isagani',
        'last_name' => 'Valenzuela',
        'student_id' => 2026789,
    ]);

    $enrollment = App\Models\ClassEnrollment::create([
        'class_id' => $class->id,
        'student_id' => $student->id,
        'status' => 'enrolled',
        'school_id' => $class->school_id,
    ]);

    $session = App\Models\ClassAttendanceSession::create([
        'class_id' => $class->id,
        'session_date' => now()->toDateString(),
        'is_no_meeting' => false,
    ]);

    App\Models\ClassAttendanceRecord::create([
        'class_attendance_session_id' => $session->id,
        'class_enrollment_id' => $enrollment->id,
        'class_id' => $class->id,
        'student_id' => $student->id,
        'status' => App\Enums\AttendanceStatus::Present,
    ]);

    $tool = new App\Ai\Tools\GetClassAttendanceSummaryTool;
    $result = $tool->handle(new Request(['subject_code' => 'ENG101', 'section' => 'SEC-A']));
    $data = json_decode((string) $result, true);

    expect($data)->toHaveKey('students')
        ->and($data['total_sessions_conducted'])->toBe(1)
        ->and($data['students'][0]['present'])->toBe(1)
        ->and($data['students'][0]['name'])->toBe('Isagani Valenzuela');
});

it('retrieves faculty teaching load via GetFacultyAssignedClassesTool', function (): void {
    $faculty = App\Models\Faculty::factory()->create([
        'first_name' => 'Juan',
        'last_name' => 'Luna',
    ]);
    $admin = User::factory()->create(['role' => App\Enums\UserRole::Admin]);
    $permission = Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'ViewAny:Faculty', 'guard_name' => 'web']);
    $admin->givePermissionTo($permission);
    $this->actingAs($admin);

    Classes::factory()->create([
        'faculty_id' => $faculty->id,
        'subject_code' => 'ART101',
        'section' => '1C',
    ]);

    $tool = new App\Ai\Tools\GetFacultyAssignedClassesTool;
    $result = $tool->handle(new Request(['faculty_name' => 'Luna']));
    $data = json_decode((string) $result, true);

    expect($data)->toHaveKey('assigned_classes')
        ->and($data['total_classes'])->toBe(1)
        ->and($data['faculty_name'])->toContain('Luna')
        ->and($data['assigned_classes'][0]['subject_code'])->toBe('ART101');
});

it('checks classroom availability via LookupRoomAvailabilityTool', function (): void {
    $room = App\Models\Room::factory()->create([
        'name' => 'Room 302',
    ]);

    $tool = new App\Ai\Tools\LookupRoomAvailabilityTool;
    $result = $tool->handle(new Request(['room_name' => 'Room 302']));
    $data = json_decode((string) $result, true);

    expect($data)->toHaveKey('rooms')
        ->and($data['count'])->toBeGreaterThanOrEqual(1)
        ->and($data['rooms'][0]['name'])->toBe('Room 302');
});

it('scopes class roster tools to the acting faculty teaching assignments', function (): void {
    $ownerFaculty = App\Models\Faculty::factory()->create();
    $otherFaculty = App\Models\Faculty::factory()->create();

    $ownerClass = Classes::factory()->create([
        'subject_code' => 'CS201',
        'section' => '1A',
        'faculty_id' => $ownerFaculty->id,
    ]);

    $otherClass = Classes::factory()->create([
        'subject_code' => 'CS202',
        'section' => '1B',
        'faculty_id' => $otherFaculty->id,
    ]);

    $owner = User::factory()->create([
        'role' => App\Enums\UserRole::Professor,
        'record_id' => $ownerFaculty->id,
    ]);

    $tool = new App\Ai\Tools\GetClassEnrollmentsTool;

    // Faculty can read their own class.
    $this->actingAs($owner);
    $own = json_decode((string) $tool->handle(new Request(['class_id' => $ownerClass->id])), true);
    expect($own['class_id'])->toBe($ownerClass->id);

    // Faculty cannot read a class taught by someone else.
    $foreign = (string) $tool->handle(new Request(['class_id' => $otherClass->id]));
    expect($foreign)->toContain('does not belong to your teaching assignments');

    // Administrative roles keep oversight of every class.
    $this->actingAs(User::factory()->create(['role' => App\Enums\UserRole::Admin]));
    $admin = json_decode((string) $tool->handle(new Request(['class_id' => $otherClass->id])), true);
    expect($admin['class_id'])->toBe($otherClass->id);
});

it('denies class roster tools to unauthenticated callers', function (): void {
    $class = Classes::factory()->create([
        'subject_code' => 'CS301',
        'section' => '1C',
    ]);

    $tool = new App\Ai\Tools\GetClassEnrollmentsTool;
    $result = json_decode((string) $tool->handle(new Request(['class_id' => $class->id])), true);

    expect($result)->toHaveKey('error')
        ->and($result['error'])->toBeTrue()
        ->and($result['message'])->toBe('Authentication is required.');
});

it('denies class roster tools to faculty without a linked faculty record', function (): void {
    $this->actingAs(User::factory()->create(['role' => App\Enums\UserRole::Professor]));

    $class = Classes::factory()->create([
        'subject_code' => 'CS302',
        'section' => '1D',
    ]);

    $tool = new App\Ai\Tools\GetClassEnrollmentsTool;
    $result = json_decode((string) $tool->handle(new Request(['class_id' => $class->id])), true);

    expect($result)->toHaveKey('error')
        ->and($result['error'])->toBeTrue()
        ->and($result['message'])->toBe('Faculty record not found for this account.');
});
