<?php

declare(strict_types=1);

use App\Ai\Tools\InvestigateStudentEnrollmentTool as AiInvestigateStudentEnrollmentTool;
use App\Data\Enrollment\EnrollmentContext;
use App\Enrollment\EnrollmentPolicyManager;
use App\Enrollment\EnrollmentPolicyPreset;
use App\Enrollment\EnrollmentPolicyResolver;
use App\Enums\UserRole;
use App\Features\DynamicEnrollmentPolicies;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\InvestigateStudentEnrollmentTool as McpInvestigateStudentEnrollmentTool;
use App\Models\Course;
use App\Models\Department;
use App\Models\EnrollmentPolicy;
use App\Models\EnrollmentPolicySnapshot;
use App\Models\EnrollmentPolicyVersion;
use App\Models\EnrollmentRequirement;
use App\Models\EnrollmentWorkflowEvent;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentDocumentRecord;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\StudentInvestigationService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Tools\Request as AiRequest;
use Laravel\Pennant\Feature;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    config(['activitylog.enabled' => false]);
    config(['api.mcp.enabled' => true]);

    app(TenantContext::class)->clear();

    GeneralSetting::query()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
        'site_name' => 'KoAkademy Policy Overload Test',
    ]);
});

/**
 * @param  list<array{lecture: int|float|null, laboratory: int|float|null, units?: int|float|null, exclude_from_tuition?: bool, enrolled_lecture_units?: int|float|null, enrolled_laboratory_units?: int|float|null}>  $subjectSpecs
 * @return array{school: School, course: Course, student: Student, enrollment: StudentEnrollment, subjects: list<Subject>}
 */
function createStudentLoadFixture(
    array $subjectSpecs,
    ?School $school = null,
    string $schoolYear = '2026 - 2027',
    int $semester = 1,
    ?int $snapshotId = null,
    ?Course $course = null,
): array {
    $school ??= School::factory()->create(['is_active' => true]);
    if (! $course instanceof Course) {
        $department = Department::factory()->create(['school_id' => $school->id]);
        $course = Course::factory()->create([
            'department_id' => $department->id,
            'school_id' => $school->id,
        ]);
    }
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'course_id' => $course->id,
        'student_type' => 'college',
        'status' => 'enrolled',
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => (string) $student->id,
        'school_id' => $school->id,
        'course_id' => $course->id,
        'school_year' => $schoolYear,
        'semester' => $semester,
        'academic_year' => 1,
        'enrollment_policy_snapshot_id' => $snapshotId,
    ]);

    $subjects = [];
    foreach ($subjectSpecs as $index => $spec) {
        $lecture = $spec['lecture'];
        $laboratory = $spec['laboratory'];
        $units = array_key_exists('units', $spec)
            ? $spec['units']
            : (($lecture ?? 0) + ($laboratory ?? 0));

        $subject = Subject::factory()->create([
            'school_id' => $school->id,
            'course_id' => $course->id,
            'code' => sprintf('SUBJ%d-%s', $index + 1, uniqid()),
            'lecture' => is_int($lecture) ? $lecture : 0,
            'laboratory' => is_int($laboratory) ? $laboratory : 0,
            'units' => is_int($units) ? $units : 0,
            'pre_riquisite' => null,
        ]);

        // Persist non-integer or null raw DB values directly without mutating Subject::casts().
        if (! is_int($lecture) || ! is_int($laboratory) || ! is_int($units)) {
            DB::table('subject')
                ->where('id', $subject->id)
                ->update([
                    'lecture' => $lecture,
                    'laboratory' => $laboratory,
                    'units' => $units,
                ]);
            $subject->refresh();
        }

        $subjectEnrollmentAttributes = [
            'student_id' => $student->id,
            'enrollment_id' => $enrollment->id,
            'subject_id' => $subject->id,
            'school_id' => $school->id,
            'school_year' => $schoolYear,
            'semester' => $semester,
            'academic_year' => 1,
            'exclude_from_tuition' => $spec['exclude_from_tuition'] ?? false,
        ];

        if (array_key_exists('enrolled_lecture_units', $spec) && $spec['enrolled_lecture_units'] !== null) {
            $subjectEnrollmentAttributes['enrolled_lecture_units'] = $spec['enrolled_lecture_units'];
        }
        if (array_key_exists('enrolled_laboratory_units', $spec) && $spec['enrolled_laboratory_units'] !== null) {
            $subjectEnrollmentAttributes['enrolled_laboratory_units'] = $spec['enrolled_laboratory_units'];
        }

        SubjectEnrollment::factory()->create($subjectEnrollmentAttributes);

        $subjects[] = $subject;
    }

    return [
        'school' => $school,
        'course' => $course,
        'student' => $student,
        'enrollment' => $enrollment,
        'subjects' => $subjects,
    ];
}

/**
 * @param  list<array<string, mixed>>  $rules
 * @return array{policy: EnrollmentPolicy, version: EnrollmentPolicyVersion}
 */
function publishSchoolPolicyWithRules(
    ?School $school,
    array $rules,
    ?User $author = null,
    ?string $name = null,
    ?string $schoolYear = null,
    ?int $semester = null,
    bool $inherit = false,
    ?int $courseId = null,
): array {
    $author ??= User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $school?->id,
    ]);

    $configuration = $inherit
        ? [...EnrollmentPolicyPreset::standard(), 'rules' => $rules]
        : [...EnrollmentPolicyPreset::standard(), 'rules' => [...EnrollmentPolicyPreset::standard()['rules'], ...$rules]];

    $manager = app(EnrollmentPolicyManager::class);
    $policy = $manager->create([
        'name' => $name ?? ($school ? "{$school->name} Unit Policy" : 'Global Unit Policy'),
        'school_id' => $school?->id,
        'course_id' => $courseId,
        'school_year' => $schoolYear,
        'semester' => $semester,
        'inherit' => $inherit,
        'configuration' => $configuration,
    ], $author);

    $version = $manager->publish($policy, $policy->versions->firstOrFail(), $author);

    return ['policy' => $policy->fresh(), 'version' => $version];
}

/**
 * @return list<array{lecture: int, laboratory: int}>
 */
function twentyOneUnitSubjectSpecs(): array
{
    return array_fill(0, 7, ['lecture' => 3, 'laboratory' => 0]);
}

it('evaluates identical 21-unit load against each school configured maximum units policy', function (): void {
    $schoolA = School::factory()->create(['name' => 'School Alpha', 'is_active' => true]);
    $schoolB = School::factory()->create(['name' => 'School Beta', 'is_active' => true]);

    $publishedA = publishSchoolPolicyWithRules($schoolA, [[
        'key' => 'school_a_max_units',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 18],
    ]], name: 'Alpha Strict 18-Unit Cap');

    $publishedB = publishSchoolPolicyWithRules($schoolB, [[
        'key' => 'school_b_max_units',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 28],
    ]], name: 'Beta Flexible 28-Unit Cap');

    $fixtureA = createStudentLoadFixture(twentyOneUnitSubjectSpecs(), $schoolA);
    $fixtureB = createStudentLoadFixture(twentyOneUnitSubjectSpecs(), $schoolB);

    $service = new StudentInvestigationService;

    $reportA = $service->investigateEnrollment($fixtureA['student'], '2026 - 2027', 1);
    expect($reportA['status'])->toBe('warnings_found')
        ->and($reportA['warnings'])->toBe(1)
        ->and($reportA['critical_issues'])->toBe(0)
        ->and($reportA['findings'])->toHaveCount(1);

    $findingA = $reportA['findings'][0];
    expect($findingA['category'])->toBe('unit_overload')
        ->and($findingA['severity'])->toBe('warning')
        ->and($findingA['record_id'])->toBe($fixtureA['enrollment']->id)
        ->and($findingA['issue'])->toContain('21 units')
        ->and($findingA['issue'])->toContain('18 units')
        ->and($findingA['issue'])->not->toContain('26')
        ->and($findingA['evidence']['enrolled_units'])->toBe(21.0)
        ->and($findingA['evidence']['threshold'])->toBe(18.0)
        ->and($findingA['evidence']['excess_units'])->toBe(3.0)
        ->and($findingA['evidence']['overload_approval_checked'])->toBeTrue()
        ->and($findingA['evidence']['overload_approved'])->toBeFalse()
        ->and($findingA['evidence']['policy_source']['resolution_mode'])->toBe('effective_policy')
        ->and($findingA['evidence']['policy_source']['policy_id'])->toBe($publishedA['policy']->id)
        ->and($findingA['evidence']['policy_source']['policy_name'])->toBe('Alpha Strict 18-Unit Cap')
        ->and($findingA['evidence']['policy_source']['version_id'])->toBe($publishedA['version']->id)
        ->and($findingA['evidence']['policy_source']['version'])->toBe(1)
        ->and($findingA['evidence']['policy_source']['rule_key'])->toBe('school_a_max_units')
        ->and($findingA['evidence']['policy_source']['rule_handler'])->toBe('academics.maximum_assigned_units')
        ->and($findingA['evidence']['policy_source']['scope']['school'] ?? null)->toBe('School Alpha')
        ->and($reportA['unit_loads'])->toHaveCount(1)
        ->and($reportA['unit_loads'][0]['status'])->toBe('overload_violation');

    $reportB = $service->investigateEnrollment($fixtureB['student'], '2026 - 2027', 1);
    expect($reportB['status'])->toBe('clean')
        ->and($reportB['issues_detected'])->toBe(0)
        ->and($reportB['warnings'])->toBe(0)
        ->and($reportB['findings'])->toBe([])
        ->and($reportB['unit_loads'])->toHaveCount(1)
        ->and($reportB['unit_loads'][0]['status'])->toBe('within_limit')
        ->and($reportB['unit_loads'][0]['enrolled_units'])->toBe(21.0)
        ->and($reportB['unit_loads'][0]['threshold'])->toBe(28.0)
        ->and($reportB['unit_loads'][0]['policy_source']['policy_id'])->toBe($publishedB['policy']->id);
});

it('supports eligibility.unit_limit aliases, default 24 threshold, and school-year format variants', function (array $ruleConfig, float $expectedThreshold, bool $shouldViolate): void {
    $school = School::factory()->create(['is_active' => true]);
    $author = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);

    publishSchoolPolicyWithRules($school, [[
        'key' => 'legacy_unit_limit',
        'handler' => 'eligibility.unit_limit',
        'configuration' => ['fact_key' => 'unit_limit', ...$ruleConfig],
    ]], $author, name: 'Alias Policy', schoolYear: '2026-2027');

    // 25-unit load in '2026 - 2027' matching '2026-2027' policy scope
    $specs = [
        ...twentyOneUnitSubjectSpecs(),
        ['lecture' => 4, 'laboratory' => 0],
    ];
    $fixture = createStudentLoadFixture($specs, $school, schoolYear: '2026 - 2027', semester: 1);

    $report = (new StudentInvestigationService)->investigateEnrollment($fixture['student']);

    expect($report['unit_loads'][0]['threshold'])->toBe($expectedThreshold)
        ->and($report['unit_loads'][0]['rule_handler'])->toBe('eligibility.unit_limit')
        ->and($report['unit_loads'][0]['enrolled_units'])->toBe(25.0);

    if ($shouldViolate) {
        expect($report['status'])->toBe('warnings_found')
            ->and($report['findings'][0]['category'])->toBe('unit_overload')
            ->and($report['findings'][0]['evidence']['excess_units'])->toBe(round(25.0 - $expectedThreshold, 2));
    } else {
        expect($report['status'])->toBe('clean')
            ->and($report['unit_loads'][0]['status'])->toBe('within_limit');
    }
})->with([
    'maximum key' => [['maximum' => 20], 20.0, true],
    'max_units key' => [['max_units' => 26], 26.0, false],
    'default 24 when omitted' => [[], 24.0, true],
]);

it('selects the most restrictive threshold when multiple valid unit-limit rules exist', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $author = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);

    $config = EnrollmentPolicyPreset::standard();
    $config['rules'][] = [
        'key' => 'general_cap',
        'handler' => 'eligibility.unit_limit',
        'configuration' => ['fact_key' => 'unit_limit', 'max_units' => 24],
    ];
    $config['rules'][] = [
        'key' => 'strict_cap',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 19],
    ];

    publishSchoolPolicyWithRules($school, [
        $config['rules'][2],
        $config['rules'][3],
    ], $author);

    $fixture = createStudentLoadFixture(twentyOneUnitSubjectSpecs(), $school);
    $report = (new StudentInvestigationService)->investigateEnrollment($fixture['student']);

    expect($report['status'])->toBe('warnings_found')
        ->and($report['findings'][0]['evidence']['threshold'])->toBe(19.0)
        ->and($report['findings'][0]['evidence']['policy_source']['rule_key'])->toBe('strict_cap')
        ->and($report['findings'][0]['evidence']['policy_source']['rule_handler'])->toBe('academics.maximum_assigned_units');
});

it('reports unit load without asserting a violation when no unit-limit rule or active published policy resolves', function (string $scenario): void {
    $school = School::factory()->create(['is_active' => true]);
    $department = Department::factory()->create(['school_id' => $school->id]);
    $course = Course::factory()->create(['department_id' => $department->id, 'school_id' => $school->id]);
    $author = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $snapshotId = null;

    if ($scenario === 'standard_preset_without_rule') {
        publishSchoolPolicyWithRules($school, [], $author, name: 'Standard No-Limit Policy');
    } elseif ($scenario === 'child_disables_inherited_rule') {
        publishSchoolPolicyWithRules($school, [[
            'key' => 'school_unit_cap',
            'handler' => 'academics.maximum_assigned_units',
            'configuration' => ['maximum' => 15],
        ]], $author, name: 'School 15-Unit Cap');

        publishSchoolPolicyWithRules($school, [[
            'key' => 'school_unit_cap',
            'handler' => 'academics.maximum_assigned_units',
            'enabled' => false,
            'configuration' => ['maximum' => 15],
        ]], $author, name: 'Program Disables Cap', inherit: true, courseId: $course->id);
    } elseif ($scenario === 'snapshot_disabled_rule') {
        $snapshot = EnrollmentPolicySnapshot::query()->create([
            'schema_version' => 1,
            'checksum' => hash('sha256', 'disabled-snapshot-rule-'.uniqid()),
            'configuration' => [
                'schema_version' => 1,
                'rules' => [[
                    'key' => 'max_units',
                    'handler' => 'academics.maximum_assigned_units',
                    'enabled' => false,
                    'configuration' => ['maximum' => 15],
                ]],
            ],
            'source_version_ids' => [],
        ]);
        $snapshotId = $snapshot->id;
    } elseif ($scenario === 'policy_disabled') {
        $published = publishSchoolPolicyWithRules($school, [[
            'key' => 'max_units',
            'handler' => 'academics.maximum_assigned_units',
            'configuration' => ['maximum' => 15],
        ]], $author);
        $published['policy']->update(['is_enabled' => false]);
    } elseif ($scenario === 'draft_only_no_active_version') {
        $manager = app(EnrollmentPolicyManager::class);
        $config = EnrollmentPolicyPreset::standard();
        $config['rules'][] = [
            'key' => 'max_units',
            'handler' => 'academics.maximum_assigned_units',
            'configuration' => ['maximum' => 15],
        ];
        $manager->create([
            'name' => 'Draft Only Policy',
            'school_id' => $school->id,
            'configuration' => $config,
        ], $author);
    } elseif ($scenario === 'non_published_active_version') {
        $config = EnrollmentPolicyPreset::standard();
        $config['rules'][] = [
            'key' => 'max_units',
            'handler' => 'academics.maximum_assigned_units',
            'configuration' => ['maximum' => 15],
        ];
        $policy = EnrollmentPolicy::query()->create([
            'name' => 'Archived Active Version Policy',
            'scope_key' => EnrollmentPolicy::scopeKey(['school_id' => $school->id]),
            'school_id' => $school->id,
            'is_enabled' => true,
            'created_by' => $author->id,
        ]);
        $archivedVersion = $policy->versions()->create([
            'version' => 1,
            'state' => EnrollmentPolicyVersion::Archived,
            'schema_version' => 1,
            'configuration' => $config,
            'checksum' => hash('sha256', json_encode($config)),
            'created_by' => $author->id,
        ]);
        $policy->update(['active_version_id' => $archivedVersion->id]);
    } elseif ($scenario === 'no_active_policy_at_all') {
        EnrollmentPolicy::query()->update(['is_enabled' => false]);
    }

    $fixture = createStudentLoadFixture(twentyOneUnitSubjectSpecs(), $school, course: $course, snapshotId: $snapshotId);
    $report = (new StudentInvestigationService)->investigateEnrollment($fixture['student']);

    expect($report['status'])->toBe('clean')
        ->and($report['issues_detected'])->toBe(0)
        ->and($report['warnings'])->toBe(0)
        ->and($report['findings'])->toBe([])
        ->and($report['summary'])->toStartWith('No enrollment discrepancies or policy violations found.')
        ->and($report['unit_loads'])->toHaveCount(1)
        ->and($report['unit_loads'][0]['enrolled_units'])->toBe(21.0)
        ->and($report['unit_loads'][0]['threshold'])->toBeNull()
        ->and($report['unit_loads'][0]['rule_enabled'])->toBeFalse()
        ->and($report['unit_loads'][0]['status'])->toBe('no_rule_resolved');

    if ($scenario === 'no_active_policy_at_all') {
        expect($report['unit_loads'][0]['policy_source']['resolution_mode'])->toBe('none');
    }
})->with([
    'standard preset without unit limit rule' => 'standard_preset_without_rule',
    'child policy disables inherited unit limit rule' => 'child_disables_inherited_rule',
    'pinned snapshot has disabled unit limit rule' => 'snapshot_disabled_rule',
    'school policy is disabled' => 'policy_disabled',
    'school policy is draft only (active_version_id null)' => 'draft_only_no_active_version',
    'school policy active version is archived (non-published)' => 'non_published_active_version',
    'no active published policy at all' => 'no_active_policy_at_all',
]);

it('records missing_rule_threshold without fabricating a limit when an enabled rule has invalid or missing maximum', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $snapshot = EnrollmentPolicySnapshot::query()->create([
        'schema_version' => 1,
        'checksum' => hash('sha256', 'missing-threshold-snapshot-'.uniqid()),
        'configuration' => [
            'schema_version' => 1,
            'rules' => [[
                'key' => 'broken_unit_cap',
                'handler' => 'academics.maximum_assigned_units',
                'enabled' => true,
                'configuration' => ['maximum' => null],
            ]],
        ],
        'source_version_ids' => [],
    ]);

    $fixture = createStudentLoadFixture(twentyOneUnitSubjectSpecs(), $school, snapshotId: $snapshot->id);
    $report = (new StudentInvestigationService)->investigateEnrollment($fixture['student']);

    expect($report['status'])->toBe('clean')
        ->and($report['findings'])->toBe([])
        ->and($report['unit_loads'][0]['status'])->toBe('no_rule_resolved')
        ->and($report['unit_loads'][0]['rule_enabled'])->toBeTrue()
        ->and($report['unit_loads'][0]['threshold'])->toBeNull()
        ->and($report['unit_loads'][0]['enrolled_units'])->toBe(21.0)
        ->and(collect($report['unit_loads'][0]['missing_unit_data'])->pluck('reason')->all())
        ->toContain('missing_rule_threshold');
});

it('audits historical enrollments against their pinned policy snapshot even after later policy updates', function (): void {
    $school = School::factory()->create(['name' => 'Historical Policy School', 'is_active' => true]);
    $author = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $manager = app(EnrollmentPolicyManager::class);

    // Scenario A: v1 max=21 pinned on enrollment, then v2 relaxes max=24 (and later removes rule)
    $publishedV1 = publishSchoolPolicyWithRules($school, [[
        'key' => 'term_unit_cap',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 21],
    ]], $author, name: 'Historical School Policy');

    $snapshotV1 = app(EnrollmentPolicyResolver::class)->snapshot(new EnrollmentContext(
        schoolId: $school->id,
        studentType: 'college',
        courseId: null,
        schoolYear: '2026 - 2027',
        semester: 1,
    ));

    // 22-unit enrollment pinned to v1 (max 21)
    $twentyTwoUnits = [
        ...twentyOneUnitSubjectSpecs(),
        ['lecture' => 1, 'laboratory' => 0],
    ];
    $fixtureA = createStudentLoadFixture($twentyTwoUnits, $school, snapshotId: $snapshotV1->id);

    // Later publish v2 relaxing max to 24
    $v2Config = EnrollmentPolicyPreset::standard();
    $v2Config['rules'][] = [
        'key' => 'term_unit_cap',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 24],
    ];
    $draftV2 = $manager->saveDraft($publishedV1['policy'], $v2Config, 'Relax cap to 24', $author);
    $manager->publish($publishedV1['policy'], $draftV2, $author);

    // Even if DynamicEnrollmentPolicies feature is inactive, pinned snapshot still governs
    Feature::deactivate(DynamicEnrollmentPolicies::class);

    $service = new StudentInvestigationService;
    $reportA = $service->investigateEnrollment($fixtureA['student']);

    expect($reportA['status'])->toBe('warnings_found')
        ->and($reportA['findings'])->toHaveCount(1)
        ->and($reportA['findings'][0]['category'])->toBe('unit_overload')
        ->and($reportA['findings'][0]['evidence']['threshold'])->toBe(21.0)
        ->and($reportA['findings'][0]['evidence']['excess_units'])->toBe(1.0)
        ->and($reportA['findings'][0]['evidence']['policy_source']['resolution_mode'])->toBe('pinned_snapshot')
        ->and($reportA['findings'][0]['evidence']['policy_source']['snapshot_id'])->toBe($snapshotV1->id)
        ->and($reportA['findings'][0]['evidence']['policy_source']['version'])->toBe(1);

    // Scenario B: v2 (max 24) pinned on a new enrollment with 21 units, then v3 tightens active policy to 18
    $snapshotV2 = app(EnrollmentPolicyResolver::class)->snapshot(new EnrollmentContext(
        schoolId: $school->id,
        studentType: 'college',
        courseId: null,
        schoolYear: '2026 - 2027',
        semester: 1,
    ));
    $fixtureB = createStudentLoadFixture(twentyOneUnitSubjectSpecs(), $school, snapshotId: $snapshotV2->id);

    $v3Config = EnrollmentPolicyPreset::standard();
    $v3Config['rules'][] = [
        'key' => 'term_unit_cap',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 18],
    ];
    $draftV3 = $manager->saveDraft($publishedV1['policy'], $v3Config, 'Tighten cap to 18', $author);
    $manager->publish($publishedV1['policy'], $draftV3, $author);

    $reportB = $service->investigateEnrollment($fixtureB['student']);

    expect($reportB['status'])->toBe('clean')
        ->and($reportB['findings'])->toBe([])
        ->and($reportB['unit_loads'][0]['status'])->toBe('within_limit')
        ->and($reportB['unit_loads'][0]['threshold'])->toBe(24.0)
        ->and($reportB['unit_loads'][0]['policy_source']['resolution_mode'])->toBe('pinned_snapshot')
        ->and($reportB['unit_loads'][0]['policy_source']['version'])->toBe(2);
});

it('attributes multi-layer pinned snapshots to the highest-precedence layer defining the winning rule', function (): void {
    $school = School::factory()->create(['name' => 'Layered Campus', 'is_active' => true]);
    $department = Department::factory()->create(['school_id' => $school->id]);
    $course = Course::factory()->create([
        'department_id' => $department->id,
        'school_id' => $school->id,
        'code' => 'BSCS',
        'title' => 'BS Computer Science',
    ]);
    $author = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);

    $schoolPublished = publishSchoolPolicyWithRules($school, [[
        'key' => 'term_unit_cap',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 24],
    ]], $author, name: 'Campus Baseline Policy', inherit: true);

    $coursePublished = publishSchoolPolicyWithRules($school, [[
        'key' => 'term_unit_cap',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 18],
    ]], $author, name: 'Program Override Policy', inherit: true, courseId: $course->id);

    $snapshot = app(EnrollmentPolicyResolver::class)->snapshot(new EnrollmentContext(
        schoolId: $school->id,
        studentType: 'college',
        courseId: $course->id,
        schoolYear: '2026 - 2027',
        semester: 1,
    ));

    $fixture = createStudentLoadFixture(twentyOneUnitSubjectSpecs(), $school, course: $course, snapshotId: $snapshot->id);
    $report = (new StudentInvestigationService)->investigateEnrollment($fixture['student']);

    $source = $report['findings'][0]['evidence']['policy_source'];
    expect($source['resolution_mode'])->toBe('pinned_snapshot')
        ->and($source['source_version_ids'])->toContain($schoolPublished['version']->id, $coursePublished['version']->id)
        ->and($source['policy_id'])->toBe($coursePublished['policy']->id)
        ->and($source['policy_name'])->toBe('Program Override Policy')
        ->and($source['version_id'])->toBe($coursePublished['version']->id)
        ->and($source['version'])->toBe(1)
        ->and($source['scope']['school'] ?? null)->toBe('Layered Campus')
        ->and($source['scope']['program'] ?? null)->toBe('BS Computer Science');
});

it('suppresses unit_overload violation when an authorized overload approval or rule override exists', function (string $approvalSource): void {
    $school = School::factory()->create(['is_active' => true]);
    $author = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    publishSchoolPolicyWithRules($school, [[
        'key' => 'max_units',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 18],
    ]], $author);

    $fixture = createStudentLoadFixture(twentyOneUnitSubjectSpecs(), $school);
    $enrollment = $fixture['enrollment'];
    $student = $fixture['student'];

    $expectedSource = match ($approvalSource) {
        'requirement_verified' => (function () use ($enrollment, $author): string {
            EnrollmentRequirement::query()->create([
                'student_enrollment_id' => $enrollment->id,
                'requirement_key' => 'dean_overload_permit',
                'label' => 'Dean Unit Overload Permit',
                'status' => EnrollmentRequirement::Verified,
                'verified_by' => $author->id,
                'verified_at' => now(),
            ]);

            return 'enrollment_requirement';
        })(),
        'requirement_waived' => (function () use ($enrollment, $author): string {
            EnrollmentRequirement::query()->create([
                'student_enrollment_id' => $enrollment->id,
                'requirement_key' => 'unit_overload_waiver',
                'label' => 'Unit Overload Waiver',
                'status' => EnrollmentRequirement::Waived,
                'waived_by' => $author->id,
                'waived_at' => now(),
                'waiver_reason' => 'Graduating student final term',
            ]);

            return 'enrollment_requirement';
        })(),
        'workflow_event_type' => (function () use ($enrollment, $author): string {
            EnrollmentWorkflowEvent::query()->create([
                'student_enrollment_id' => $enrollment->id,
                'actor_id' => $author->id,
                'event_type' => 'unit_overload_approved',
                'reason' => 'Approved by Dean',
            ]);

            return 'workflow_event';
        })(),
        'workflow_event_override_flag' => (function () use ($enrollment, $author): string {
            EnrollmentWorkflowEvent::query()->create([
                'student_enrollment_id' => $enrollment->id,
                'actor_id' => $author->id,
                'event_type' => 'transition_succeeded',
                'reason' => 'Override applied',
                'result' => ['override_unit_overload' => true],
            ]);

            return 'workflow_event';
        })(),
        'activity_log_event' => (function () use ($enrollment, $author): string {
            Activity::query()->create([
                'log_name' => 'enrollment',
                'description' => 'Dean approved overload',
                'subject_type' => $enrollment->getMorphClass(),
                'subject_id' => $enrollment->id,
                'causer_type' => $author->getMorphClass(),
                'causer_id' => $author->id,
                'event' => 'unit_overload_approved',
                'properties' => ['approved_units' => 21],
            ]);

            return 'activity_log';
        })(),
        'activity_log_property_override' => (function () use ($enrollment, $author): string {
            Activity::query()->create([
                'log_name' => 'enrollment',
                'description' => 'Rule override recorded in activity properties',
                'subject_type' => $enrollment->getMorphClass(),
                'subject_id' => $enrollment->id,
                'causer_type' => $author->getMorphClass(),
                'causer_id' => $author->id,
                'event' => 'updated',
                'properties' => ['override_unit_overload' => true],
            ]);

            return 'activity_log';
        })(),
        'student_document_verified' => (function () use ($student, $school, $author): string {
            StudentDocumentRecord::query()->create([
                'school_id' => $school->id,
                'student_id' => $student->id,
                'document_key' => 'dean_overload_permit',
                'status' => StudentDocumentRecord::StatusVerified,
                'verified_by' => $author->id,
                'verified_at' => now(),
            ]);

            return 'student_document_record';
        })(),
        'student_document_physical_null_school' => (function () use ($student, $author): string {
            StudentDocumentRecord::query()->create([
                'school_id' => null,
                'student_id' => $student->id,
                'document_key' => 'unit_overload_permit',
                'status' => StudentDocumentRecord::StatusPhysicalOnFile,
                'verified_by' => $author->id,
                'verified_at' => now(),
            ]);

            return 'student_document_record';
        })(),
    };

    if (Schema::hasTable('student_document_records')) {
        // Ensure TenantContext unset still detects compliant StudentDocumentRecord via withoutSchoolScope().
        app(TenantContext::class)->clear();
    }

    $report = (new StudentInvestigationService)->investigateEnrollment($student);

    expect($report['status'])->toBe('clean')
        ->and($report['issues_detected'])->toBe(0)
        ->and($report['findings'])->toBe([])
        ->and($report['unit_loads'][0]['status'])->toBe('overload_approved')
        ->and($report['unit_loads'][0]['enrolled_units'])->toBe(21.0)
        ->and($report['unit_loads'][0]['threshold'])->toBe(18.0)
        ->and($report['unit_loads'][0]['overload_approval_checked'])->toBeTrue()
        ->and($report['unit_loads'][0]['overload_approved'])->toBeTrue()
        ->and($report['unit_loads'][0]['overload_approvals'])->not->toBeEmpty()
        ->and($report['unit_loads'][0]['overload_approvals'][0]['source'])->toBe($expectedSource);
})->with([
    'verified EnrollmentRequirement' => 'requirement_verified',
    'waived EnrollmentRequirement' => 'requirement_waived',
    'EnrollmentWorkflowEvent unit_overload_approved' => 'workflow_event_type',
    'EnrollmentWorkflowEvent result override_unit_overload' => 'workflow_event_override_flag',
    'Spatie Activity unit_overload_approved' => 'activity_log_event',
    'Spatie Activity Collection properties override_unit_overload' => 'activity_log_property_override',
    'compliant StudentDocumentRecord verified' => 'student_document_verified',
    'compliant StudentDocumentRecord physical_on_file with null school' => 'student_document_physical_null_school',
]);

it('still emits unit_overload warning for pending, denied, string-false, or class-capacity overload records', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $author = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    publishSchoolPolicyWithRules($school, [[
        'key' => 'max_units',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 18],
    ]], $author);

    $fixture = createStudentLoadFixture(twentyOneUnitSubjectSpecs(), $school);
    $enrollment = $fixture['enrollment'];
    $student = $fixture['student'];

    // Pending unit overload requirement
    $pendingReq = EnrollmentRequirement::query()->create([
        'student_enrollment_id' => $enrollment->id,
        'requirement_key' => 'dean_overload_permit',
        'label' => 'Dean Overload Permit',
        'status' => EnrollmentRequirement::Pending,
    ]);

    // Class-capacity overload and negative/string-false workflow events
    EnrollmentWorkflowEvent::query()->create([
        'student_enrollment_id' => $enrollment->id,
        'actor_id' => $author->id,
        'event_type' => 'class_overload_approved',
        'reason' => 'Allowed extra seat in classroom section',
    ]);
    EnrollmentWorkflowEvent::query()->create([
        'student_enrollment_id' => $enrollment->id,
        'actor_id' => $author->id,
        'event_type' => 'force_overload',
        'reason' => 'Section capacity override',
    ]);
    EnrollmentWorkflowEvent::query()->create([
        'student_enrollment_id' => $enrollment->id,
        'actor_id' => $author->id,
        'event_type' => 'unit_overload_denied',
        'reason' => 'Overload request declined',
    ]);
    EnrollmentWorkflowEvent::query()->create([
        'student_enrollment_id' => $enrollment->id,
        'actor_id' => $author->id,
        'event_type' => 'transition_evaluated',
        'result' => ['override_unit_overload' => 'false'],
    ]);

    // Class-capacity overload and string-false activity entries
    Activity::query()->create([
        'log_name' => 'enrollment',
        'description' => 'Seat capacity override',
        'subject_type' => $enrollment->getMorphClass(),
        'subject_id' => $enrollment->id,
        'causer_id' => $author->id,
        'event' => 'class_overload_approved',
        'properties' => ['override_unit_overload' => 'false'],
    ]);

    // Pending-review StudentDocumentRecord
    StudentDocumentRecord::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'document_key' => 'dean_overload_permit',
        'status' => StudentDocumentRecord::StatusPendingReview,
    ]);

    $report = (new StudentInvestigationService)->investigateEnrollment($student);

    expect($report['status'])->toBe('warnings_found')
        ->and($report['findings'])->toHaveCount(1);

    $finding = $report['findings'][0];
    expect($finding['category'])->toBe('unit_overload')
        ->and($finding['evidence']['overload_approval_checked'])->toBeTrue()
        ->and($finding['evidence']['overload_approved'])->toBeFalse()
        ->and($finding['evidence']['overload_approvals'])->toBe([])
        ->and($finding['evidence']['pending_overload_requirements'])->toHaveCount(1)
        ->and($finding['evidence']['pending_overload_requirements'][0]['requirement_id'])->toBe($pendingReq->id)
        ->and($finding['evidence']['pending_overload_requirements'][0]['status'])->toBe(EnrollmentRequirement::Pending)
        ->and($report['unit_loads'][0]['status'])->toBe('overload_violation');
});

it('handles non-integer fractional policy thresholds and fractional subject units persisted in SQLite', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $author = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);

    // 1. Fractional policy threshold: 18.5 vs 18.5 (within limit) and 19.0 (exceeds by 0.5)
    publishSchoolPolicyWithRules($school, [[
        'key' => 'fractional_cap',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 18.5],
    ]], $author);

    $atLimit = createStudentLoadFixture([
        ['lecture' => 15, 'laboratory' => 0],
        ['lecture' => 2, 'laboratory' => 1.5],
    ], $school);

    $overLimit = createStudentLoadFixture([
        ['lecture' => 15, 'laboratory' => 0],
        ['lecture' => 2.5, 'laboratory' => 1.5],
    ], $school);

    $service = new StudentInvestigationService;
    $atLimitReport = $service->investigateEnrollment($atLimit['student']);
    $overLimitReport = $service->investigateEnrollment($overLimit['student']);

    expect($atLimitReport['status'])->toBe('clean')
        ->and($atLimitReport['unit_loads'][0]['enrolled_units'])->toBe(18.5)
        ->and($atLimitReport['unit_loads'][0]['threshold'])->toBe(18.5)
        ->and($atLimitReport['unit_loads'][0]['status'])->toBe('within_limit');

    expect($overLimitReport['status'])->toBe('warnings_found')
        ->and($overLimitReport['findings'][0]['evidence']['enrolled_units'])->toBe(19.0)
        ->and($overLimitReport['findings'][0]['evidence']['threshold'])->toBe(18.5)
        ->and($overLimitReport['findings'][0]['evidence']['excess_units'])->toBe(0.5);

    // 2. Fractional subject units in SQLite (1.5 + 3.0 = 4.5) against 4.0 and 4.5 thresholds
    $schoolSmall = School::factory()->create(['is_active' => true]);
    $publishedSmall = publishSchoolPolicyWithRules($schoolSmall, [[
        'key' => 'small_cap',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 4.0],
    ]], $author);

    $smallFixture = createStudentLoadFixture([
        ['lecture' => 1.5, 'laboratory' => 0.0],
        ['lecture' => 2.0, 'laboratory' => 1.0],
    ], $schoolSmall);

    $smallOver = $service->investigateEnrollment($smallFixture['student']);
    expect($smallOver['status'])->toBe('warnings_found')
        ->and($smallOver['findings'][0]['evidence']['enrolled_units'])->toBe(4.5)
        ->and($smallOver['findings'][0]['evidence']['threshold'])->toBe(4.0)
        ->and($smallOver['findings'][0]['evidence']['excess_units'])->toBe(0.5);

    // Update policy to 4.5 -> exact equality passes
    $newConfig = EnrollmentPolicyPreset::standard();
    $newConfig['rules'][] = [
        'key' => 'small_cap',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 4.5],
    ];
    $manager = app(EnrollmentPolicyManager::class);
    $draft = $manager->saveDraft($publishedSmall['policy'], $newConfig, 'Raise cap to 4.5', $author);
    $manager->publish($publishedSmall['policy'], $draft, $author);

    $smallExact = $service->investigateEnrollment($smallFixture['student']);
    expect($smallExact['status'])->toBe('clean')
        ->and($smallExact['unit_loads'][0]['enrolled_units'])->toBe(4.5)
        ->and($smallExact['unit_loads'][0]['threshold'])->toBe(4.5)
        ->and($smallExact['unit_loads'][0]['status'])->toBe('within_limit');
});

it('uses authoritative curriculum units including tuition-excluded subjects and reports external or missing subject records cleanly', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    publishSchoolPolicyWithRules($school, [[
        'key' => 'max_units',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 6],
    ]]);

    // Curriculum lecture+lab (3+2 = 5) supersedes stale subject.units (1) and tampered enrolled_* (0),
    // and exclude_from_tuition=true subject (3 units) is still counted -> total 8 > 6.
    $fixture = createStudentLoadFixture([
        [
            'lecture' => 3,
            'laboratory' => 2,
            'units' => 1,
            'enrolled_lecture_units' => 0,
            'enrolled_laboratory_units' => 0,
            'exclude_from_tuition' => false,
        ],
        [
            'lecture' => 3,
            'laboratory' => 0,
            'units' => 3,
            'exclude_from_tuition' => true,
        ],
    ], $school);

    // Add an unlinked external subject (3 units)
    SubjectEnrollment::factory()->create([
        'student_id' => $fixture['student']->id,
        'enrollment_id' => $fixture['enrollment']->id,
        'subject_id' => null,
        'school_id' => $school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'external_subject_code' => 'EXT-301',
        'external_subject_units' => 3,
    ]);

    // Add a broken subject_id reference -> missing_subject_record
    if (DB::getDriverName() === 'sqlite') {
        DB::statement('PRAGMA defer_foreign_keys = ON');
    }
    DB::table('subject_enrollments')->insert([
        'student_id' => $fixture['student']->id,
        'enrollment_id' => $fixture['enrollment']->id,
        'subject_id' => 99999999,
        'school_id' => $school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 1,
        'enrolled_lecture_units' => 2,
        'enrolled_laboratory_units' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $report = (new StudentInvestigationService)->investigateEnrollment($fixture['student']);

    expect($report['status'])->toBe('warnings_found')
        ->and($report['findings'])->toHaveCount(1);

    $evidence = $report['findings'][0]['evidence'];
    $reasons = collect($evidence['missing_unit_data'])->pluck('reason')->all();

    // 5 (curriculum lec+lab) + 3 (tuition-excluded) + 3 (external) + 2 (missing subject fallback) = 13.0
    expect($evidence['enrolled_units'])->toBe(13.0)
        ->and($evidence['threshold'])->toBe(6.0)
        ->and($evidence['excess_units'])->toBe(7.0)
        ->and($reasons)->toContain('unlinked_external_subject', 'missing_subject_record');
});

it('surfaces policy-driven overload findings and unit_loads end-to-end through both AI and MCP tools', function (): void {
    Permission::firstOrCreate(['name' => 'View:StudentEnrollment', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

    $schoolA = School::factory()->create(['name' => 'Tool School A', 'is_active' => true]);
    $schoolB = School::factory()->create(['name' => 'Tool School B', 'is_active' => true]);

    $publishedA = publishSchoolPolicyWithRules($schoolA, [[
        'key' => 'tool_cap_a',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 18],
    ]], name: 'Tool School A Cap');

    $publishedB = publishSchoolPolicyWithRules($schoolB, [[
        'key' => 'tool_cap_b',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 25],
    ]], name: 'Tool School B Cap');

    $fixtureA = createStudentLoadFixture(twentyOneUnitSubjectSpecs(), $schoolA);
    $fixtureB = createStudentLoadFixture(twentyOneUnitSubjectSpecs(), $schoolB);

    $adminA = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $schoolA->id]);
    $adminA->assignRole('super_admin');
    $adminA->givePermissionTo('View:StudentEnrollment');

    app(TenantContext::class)->setCurrentSchool($schoolA);
    $this->actingAs($adminA);

    // 1. Native AI tool on School A (overload violation)
    $aiTool = new AiInvestigateStudentEnrollmentTool;
    $aiResultA = json_decode((string) $aiTool->handle(new AiRequest([
        'student_id' => (string) $fixtureA['student']->id,
    ])), true);

    expect($aiResultA['status'])->toBe('warnings_found')
        ->and($aiResultA['findings'][0]['category'])->toBe('unit_overload')
        ->and($aiResultA['findings'][0]['evidence']['threshold'])->toBe(18)
        ->and($aiResultA['findings'][0]['evidence']['policy_source']['policy_id'])->toBe($publishedA['policy']->id)
        ->and($aiResultA['unit_loads'][0]['status'])->toBe('overload_violation');

    // 2. MCP server tool on School A (overload violation)
    $mcpResponseA = KoAkademyServer::actingAs($adminA)
        ->tool(McpInvestigateStudentEnrollmentTool::class, [
            'student_id' => (string) $fixtureA['student']->id,
        ]);

    $mcpResponseA->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('status', 'warnings_found')
            ->where('findings.0.category', 'unit_overload')
            ->where('findings.0.evidence.threshold', 18)
            ->where('findings.0.evidence.excess_units', 3)
            ->where('findings.0.evidence.policy_source.policy_id', $publishedA['policy']->id)
            ->where('unit_loads.0.status', 'overload_violation')
            ->etc());

    // 3. Switch to School B (21 <= 25 -> clean & within_limit via both AI and MCP tools)
    $adminB = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $schoolB->id]);
    $adminB->assignRole('super_admin');
    $adminB->givePermissionTo('View:StudentEnrollment');

    app(TenantContext::class)->setCurrentSchool($schoolB);
    $this->actingAs($adminB);

    $aiResultB = json_decode((string) $aiTool->handle(new AiRequest([
        'student_id' => (string) $fixtureB['student']->id,
    ])), true);

    expect($aiResultB['status'])->toBe('clean')
        ->and($aiResultB['findings'])->toBe([])
        ->and($aiResultB['unit_loads'][0]['status'])->toBe('within_limit')
        ->and($aiResultB['unit_loads'][0]['threshold'])->toBe(25)
        ->and($aiResultB['unit_loads'][0]['policy_source']['policy_id'])->toBe($publishedB['policy']->id);

    $mcpResponseB = KoAkademyServer::actingAs($adminB)
        ->tool(McpInvestigateStudentEnrollmentTool::class, [
            'student_id' => (string) $fixtureB['student']->id,
        ]);

    $mcpResponseB->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('status', 'clean')
            ->where('issues_detected', 0)
            ->where('unit_loads.0.status', 'within_limit')
            ->where('unit_loads.0.threshold', 25)
            ->where('unit_loads.0.policy_source.policy_id', $publishedB['policy']->id)
            ->etc());
});

it('does not silently drop student enrollments or subject enrollments with null school_id or mismatched TenantContext during unit-load audits', function (): void {
    Permission::firstOrCreate(['name' => 'View:StudentEnrollment', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

    $schoolA = School::factory()->create(['name' => 'Tenant Scope School A', 'is_active' => true]);
    $schoolB = School::factory()->create(['name' => 'Tenant Scope School B', 'is_active' => true]);

    $publishedA = publishSchoolPolicyWithRules($schoolA, [[
        'key' => 'school_a_cap',
        'handler' => 'academics.maximum_assigned_units',
        'configuration' => ['maximum' => 18],
    ]], name: 'School A 18-Unit Cap');

    $fixtureA = createStudentLoadFixture(twentyOneUnitSubjectSpecs(), $schoolA);
    $studentA = $fixtureA['student'];
    $enrollmentA = $fixtureA['enrollment'];

    // Simulate legacy SubjectEnrollment rows with nullable school_id = null under an active TenantContext.
    DB::table('subject_enrollments')
        ->where('enrollment_id', $enrollmentA->id)
        ->update(['school_id' => null]);

    $adminA = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $schoolA->id]);
    $adminA->assignRole('super_admin');
    $adminA->givePermissionTo('View:StudentEnrollment');

    app(TenantContext::class)->setCurrentSchool($schoolA);
    $this->actingAs($adminA);

    // 1. AI & MCP tools under active TenantContext(School A) must still count SubjectEnrollments with school_id = null.
    $aiResult = json_decode((string) (new AiInvestigateStudentEnrollmentTool)->handle(new AiRequest([
        'student_id' => (string) $studentA->id,
    ])), true);

    expect($aiResult['status'])->toBe('warnings_found')
        ->and($aiResult['findings'])->toHaveCount(1)
        ->and($aiResult['findings'][0]['category'])->toBe('unit_overload')
        ->and($aiResult['findings'][0]['evidence']['enrolled_units'])->toBe(21)
        ->and($aiResult['unit_loads'][0]['enrolled_units'])->toBe(21)
        ->and($aiResult['unit_loads'][0]['status'])->toBe('overload_violation');

    $mcpResponse = KoAkademyServer::actingAs($adminA)
        ->tool(McpInvestigateStudentEnrollmentTool::class, [
            'student_id' => (string) $studentA->id,
        ]);

    $mcpResponse->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('status', 'warnings_found')
            ->where('findings.0.category', 'unit_overload')
            ->where('unit_loads.0.enrolled_units', 21)
            ->where('unit_loads.0.status', 'overload_violation')
            ->where('unit_loads.0.policy_source.policy_id', $publishedA['policy']->id)
            ->etc());

    // 2. Direct service investigation with Student(School A) when TenantContext points to School B must still audit Student A.
    app(TenantContext::class)->setCurrentSchool($schoolB);
    $directReport = (new StudentInvestigationService)->investigateEnrollment($studentA);

    expect($directReport['scope']['total_enrollments_audited'])->toBe(1)
        ->and($directReport['status'])->toBe('warnings_found')
        ->and($directReport['findings'])->toHaveCount(1)
        ->and($directReport['findings'][0]['category'])->toBe('unit_overload')
        ->and($directReport['unit_loads'][0]['enrolled_units'])->toBe(21.0)
        ->and($directReport['unit_loads'][0]['threshold'])->toBe(18.0);

    // 3. StudentEnrollment with school_id = null (falling back to student->school_id) must still be audited under active TenantContext(School A).
    DB::table('student_enrollment')
        ->where('id', $enrollmentA->id)
        ->update(['school_id' => null]);

    app(TenantContext::class)->setCurrentSchool($schoolA);
    $nullEnrollmentSchoolReport = (new StudentInvestigationService)->investigateEnrollment($studentA);

    expect($nullEnrollmentSchoolReport['scope']['total_enrollments_audited'])->toBe(1)
        ->and($nullEnrollmentSchoolReport['status'])->toBe('warnings_found')
        ->and($nullEnrollmentSchoolReport['findings'])->toHaveCount(1)
        ->and($nullEnrollmentSchoolReport['unit_loads'][0]['enrolled_units'])->toBe(21.0);
});
