<?php

declare(strict_types=1);

use App\Data\Enrollment\EnrollmentContext;
use App\Enrollment\EnrollmentPolicyManager;
use App\Enrollment\EnrollmentPolicyPreset;
use App\Enrollment\EnrollmentPolicyResolver;
use App\Enrollment\EnrollmentWorkflowCoordinator;
use App\Enrollment\Exceptions\EnrollmentTransitionException;
use App\Enrollment\Rules\ConfiguredEnrollmentRuleHandler;
use App\Enums\EnrollStat;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Finance\RecordFinancePayment;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentPolicySnapshot;
use App\Models\EnrollmentRequirement;
use App\Models\Faculty;
use App\Models\GeneralSetting;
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
use App\Services\Scheduling\TermOfferingGeneratorService;
use App\Services\StudentScheduleService;
use App\Services\TenantContext;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);
});

it('fixes Subject::lectureFee calculation to use lec_per_unit instead of lab_per_unit', function (): void {
    $course = Course::factory()->create([
        'lec_per_unit' => 500,
        'lab_per_unit' => 1200,
    ]);
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'lecture' => 3,
        'laboratory' => 1,
        'units' => 4,
    ]);

    expect((float) $subject->lecture_fee)->toBe(1500.0);
});

it('matches school year format variants in EnrollmentPolicyResolver and preserves explicit rate overrides', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $course = Course::factory()->create([
        'school_id' => $school->id,
        'lec_per_unit' => 400,
        'lab_per_unit' => 750,
    ]);

    $configuration = EnrollmentPolicyPreset::standard();
    $configuration['billing']['configuration']['course_lecture_rate_per_unit'] = 999.0;
    $configuration['billing']['configuration']['course_laboratory_rate_per_unit'] = 1555.0;

    $author = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $manager = app(EnrollmentPolicyManager::class);
    $policy = $manager->create([
        'school_id' => $school->id,
        'name' => 'SY 2026-2027 Rate Override Policy',
        'course_id' => $course->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'configuration' => $configuration,
    ], $author);
    $manager->publish($policy, $policy->versions->firstOrFail(), $author);

    $resolved = app(EnrollmentPolicyResolver::class)->resolve(new EnrollmentContext(
        schoolId: $school->id,
        studentType: null,
        courseId: $course->id,
        schoolYear: '2026 - 2027',
        semester: 1,
    ));

    expect($resolved->sourceVersionIds)->toContain($policy->fresh()->active_version_id)
        ->and((float) data_get($resolved->configuration, 'billing.configuration.course_lecture_rate_per_unit'))->toBe(999.0)
        ->and((float) data_get($resolved->configuration, 'billing.configuration.course_laboratory_rate_per_unit'))->toBe(1555.0);
});

it('evaluates configured eligibility rules against server records when caller facts are omitted', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $course = Course::factory()->create(['school_id' => $school->id]);
    $student = Student::factory()->create(['school_id' => $school->id, 'course_id' => $course->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    StudentHold::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'hold_type' => 'finance',
        'title' => 'Finance Hold',
        'reason' => 'Unpaid library fine',
        'status' => StudentHold::StatusActive,
        'blocks_enrollment' => true,
        'placed_at' => now(),
    ]);

    $priorEnrollment = StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
    ]);

    StudentTuition::query()->create([
        'enrollment_id' => $priorEnrollment->id,
        'student_id' => $student->id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'academic_year' => 1,
        'overall_tuition' => 5000,
        'total_balance' => 1500,
        'status' => 'partially_paid',
    ]);

    $subject = Subject::factory()->create(['course_id' => $course->id, 'lecture' => 24, 'laboratory' => 0, 'units' => 24]);
    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 1,
        'enrolled_lecture_units' => 24,
        'enrolled_laboratory_units' => 0,
    ]);

    $context = EnrollmentContext::fromEnrollment($enrollment->fresh());

    $clearanceRule = new ConfiguredEnrollmentRuleHandler('eligibility.clearance', 'Clearance', 'eligibility');
    expect($clearanceRule->evaluate($context, [])->passed)->toBeFalse();

    $balanceRule = new ConfiguredEnrollmentRuleHandler('eligibility.outstanding_balance', 'Balance', 'eligibility');
    expect($balanceRule->evaluate($context, ['max_balance' => 500])->passed)->toBeFalse();

    $unitRule = new ConfiguredEnrollmentRuleHandler('eligibility.unit_limit', 'Unit limit', 'eligibility');
    expect($unitRule->evaluate($context, ['max_units' => 21])->passed)->toBeFalse();
});

it('blocks terminal completion when a required requirement with null enforcement_step_key is unverified', function (): void {
    $course = Course::factory()->create();
    $student = Student::factory()->create(['course_id' => $course->id]);
    $configuration = EnrollmentPolicyPreset::standard();
    $snapshot = EnrollmentPolicySnapshot::factory()->create(['configuration' => $configuration]);
    $actor = User::factory()->create(['role' => UserRole::SuperAdmin]);

    $enrollment = StudentEnrollment::withoutEvents(fn () => StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
        'enrollment_policy_snapshot_id' => $snapshot->id,
        'current_step_key' => 'academic_verified',
        'status' => EnrollStat::VerifiedByDeptHead->value,
    ]));

    EnrollmentRequirement::query()->create([
        'student_enrollment_id' => $enrollment->id,
        'enrollment_policy_snapshot_id' => $snapshot->id,
        'requirement_key' => 'medical_certificate',
        'label' => 'Medical Certificate',
        'enforcement_step_key' => null,
        'is_required' => true,
        'status' => EnrollmentRequirement::Pending,
    ]);

    expect(fn () => app(EnrollmentWorkflowCoordinator::class)->verifyPayment($enrollment, $actor, [
        'or_number' => 'OR-2026-001',
        'payment_amount' => 1000,
    ]))->toThrow(EnrollmentTransitionException::class, 'Medical Certificate');
});

it('rolls back non-terminal policy_v1 academic verification via undoAcademicVerification', function (): void {
    $course = Course::factory()->create();
    $student = Student::factory()->create(['course_id' => $course->id]);
    $configuration = EnrollmentPolicyPreset::standard();
    $snapshot = EnrollmentPolicySnapshot::factory()->create(['configuration' => $configuration]);
    $actor = User::factory()->create(['role' => UserRole::SuperAdmin]);

    $enrollment = StudentEnrollment::withoutEvents(fn () => StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
        'enrollment_policy_snapshot_id' => $snapshot->id,
        'current_step_key' => 'academic_verified',
        'status' => EnrollStat::VerifiedByDeptHead->value,
    ]));

    $result = app(EnrollmentWorkflowCoordinator::class)->undoAcademicVerification(
        $enrollment,
        $actor,
        'Incorrect subject load assessment',
    );
    $rolledBack = $enrollment->fresh();

    expect($result->successful)->toBeTrue()
        ->and($rolledBack?->current_step_key)->toBe('submitted')
        ->and($rolledBack?->status)->toBe(EnrollStat::Pending->value);
});

it('blocks finance payment against cancelled enrollments and disallowed policy payment methods', function (): void {
    $course = Course::factory()->create();
    $student = Student::factory()->create(['course_id' => $course->id]);
    $actor = User::factory()->create(['role' => UserRole::Cashier]);

    $configuration = EnrollmentPolicyPreset::standard();
    $configuration['billing']['allowed_payment_methods'] = ['cash'];
    $snapshot = EnrollmentPolicySnapshot::factory()->create(['configuration' => $configuration]);

    $activeEnrollment = StudentEnrollment::withoutEvents(fn () => StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
        'enrollment_policy_snapshot_id' => $snapshot->id,
        'status' => EnrollStat::VerifiedByDeptHead->value,
    ]));

    $activeTuition = StudentTuition::query()->create([
        'enrollment_id' => $activeEnrollment->id,
        'student_id' => $student->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 1,
        'overall_tuition' => 5000,
        'total_balance' => 5000,
        'status' => 'unpaid',
    ]);

    expect(fn () => app(RecordFinancePayment::class)->record($actor, [
        'student_id' => $student->id,
        'payment_method' => PaymentMethod::GCash->value,
        'reference_number' => 'GCASH-POLICY-GUARD',
        'items' => [[
            'type' => 'tuition',
            'tuition_id' => $activeTuition->id,
            'amount' => 1000,
        ]],
    ]))->toThrow(ValidationException::class);

    $activeEnrollment->forceFill(['terminal_outcome' => 'cancelled', 'status' => 'Cancelled'])->save();

    expect(fn () => app(RecordFinancePayment::class)->record($actor, [
        'student_id' => $student->id,
        'payment_method' => PaymentMethod::Cash->value,
        'items' => [[
            'type' => 'tuition',
            'tuition_id' => $activeTuition->id,
            'amount' => 1000,
        ]],
    ]))->toThrow(ValidationException::class);
});

it('hides draft and cancelled schedules from student portal schedule view', function (): void {
    $course = Course::factory()->create();
    $student = Student::factory()->create(['course_id' => $course->id]);
    $room = Room::factory()->create(['name' => 'Room 101']);

    $class = Classes::factory()->create([
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'room_id' => $room->id,
    ]);

    Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $room->id,
        'day_of_week' => 'Monday',
        'start_time' => '08:00:00',
        'end_time' => '09:30:00',
        'status' => 'published',
    ]);
    Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $room->id,
        'day_of_week' => 'Tuesday',
        'start_time' => '08:00:00',
        'end_time' => '09:30:00',
        'status' => 'draft',
    ]);
    Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $room->id,
        'day_of_week' => 'Wednesday',
        'start_time' => '08:00:00',
        'end_time' => '09:30:00',
        'status' => 'cancelled',
    ]);

    ClassEnrollment::factory()->create([
        'student_id' => $student->id,
        'class_id' => $class->id,
        'status' => true,
    ]);

    $result = app(StudentScheduleService::class)->build($student, '2026 - 2027', 1);

    expect($result['classes'])->toHaveCount(1)
        ->and($result['classes'][0]['schedules'])->toHaveCount(1)
        ->and($result['classes'][0]['schedules'][0]['day_of_week'])->toBe('Monday');
});

it('enforces cross-tenant isolation on scheduling analytics and scopes mobile API conflicts by term and school', function (): void {
    $schoolA = School::factory()->create(['code' => 'SCHA', 'is_active' => true]);
    $schoolB = School::factory()->create(['code' => 'SCHB', 'is_active' => true]);

    $adminA = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $schoolA->id]);
    $roomA = Room::factory()->create(['school_id' => $schoolA->id, 'name' => 'Room A1']);
    $roomB = Room::factory()->create(['school_id' => $schoolB->id, 'name' => 'Room B1']);
    $faculty = Faculty::factory()->create();

    $classB = Classes::factory()->create([
        'school_id' => $schoolB->id,
        'room_id' => $roomB->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    $foreignSchedule = Schedule::factory()->create([
        'class_id' => $classB->id,
        'room_id' => $roomB->id,
        'day_of_week' => 'Monday',
        'start_time' => '09:00:00',
        'end_time' => '10:30:00',
        'status' => 'published',
    ]);

    app(TenantContext::class)->setCurrentSchool($schoolA);

    $this->actingAs($adminA)
        ->patchJson(route('administrators.scheduling-analytics.schedules.update', $foreignSchedule->id), [
            'day_of_week' => 'Tuesday',
            'start_time' => '10:00',
            'end_time' => '11:30',
        ])
        ->assertNotFound();

    // Mobile API: prior-term booking in same room/faculty must NOT false-positive conflict with current term
    $priorClassA = Classes::factory()->create([
        'school_id' => $schoolA->id,
        'room_id' => $roomA->id,
        'faculty_id' => $faculty->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);
    Schedule::factory()->create([
        'class_id' => $priorClassA->id,
        'room_id' => $roomA->id,
        'day_of_week' => 'Monday',
        'start_time' => '09:00:00',
        'end_time' => '10:30:00',
        'status' => 'published',
    ]);

    $currentClassA = Classes::factory()->create([
        'school_id' => $schoolA->id,
        'room_id' => $roomA->id,
        'faculty_id' => $faculty->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    Sanctum::actingAs($adminA, ['*']);
    $this->postJson('/api/v1/admin/records/schedules', [
        'class_id' => $currentClassA->id,
        'day_of_week' => 'Monday',
        'start_time' => '09:00',
        'end_time' => '10:30',
        'room_id' => $roomA->id,
        'delivery_mode' => 'face_to_face',
    ])->assertCreated();

    // Mobile API: cross-tenant schedule mutation returns 404
    $this->deleteJson("/api/v1/admin/records/schedules/{$foreignSchedule->id}")
        ->assertNotFound();
});

it('generates separate offerings for shared subject codes across distinct courses and returns an Eloquent Collection when empty', function (): void {
    $courseA = Course::factory()->create(['code' => 'BSCS']);
    $courseB = Course::factory()->create(['code' => 'BSIT']);
    $emptyCourse = Course::factory()->create(['code' => 'EMPTY']);

    Subject::factory()->create([
        'course_id' => $courseA->id,
        'code' => 'GE101',
        'academic_year' => 1,
        'semester' => 1,
    ]);
    Subject::factory()->create([
        'course_id' => $courseB->id,
        'code' => 'GE101',
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $generator = app(TermOfferingGeneratorService::class);

    $empty = $generator->generateCohortOfferings([
        'classification' => 'college',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'course_id' => $emptyCourse->id,
        'academic_year' => 1,
        'sections' => ['A'],
    ]);
    expect($empty['created'])->toBeInstanceOf(Illuminate\Database\Eloquent\Collection::class);

    $first = $generator->generateCohortOfferings([
        'classification' => 'college',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'course_id' => $courseA->id,
        'academic_year' => 1,
        'sections' => ['A'],
    ]);
    $second = $generator->generateCohortOfferings([
        'classification' => 'college',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'course_id' => $courseB->id,
        'academic_year' => 1,
        'sections' => ['A'],
    ]);

    expect($first['created'])->toHaveCount(1)
        ->and($second['created'])->toHaveCount(1);
});
