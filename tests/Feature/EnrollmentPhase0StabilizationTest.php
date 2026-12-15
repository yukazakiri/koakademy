<?php

declare(strict_types=1);

use App\Data\Enrollment\EnrollmentContext;
use App\Data\Enrollment\EnrollmentSubmissionData;
use App\Enrollment\EnrollmentPolicyManager;
use App\Enrollment\EnrollmentPolicyPreset;
use App\Enrollment\EnrollmentTransitionEngine;
use App\Enrollment\EnrollmentWorkflowCoordinator;
use App\Enums\SubjectEnrolledEnum;
use App\Enums\UserRole;
use App\Features\DynamicEnrollmentPolicies;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassAttendanceSession;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentPeriod;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\ClassEnrollmentService;
use App\Services\EnrollmentPeriodService;
use App\Services\EnrollmentTransferService;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;

it('releases a cancelled student class seat even when peer students are enrolled in the same class', function (): void {
    $school = School::factory()->create();
    $course = Course::factory()->create(['school_id' => $school->id]);
    $studentA = Student::factory()->create(['school_id' => $school->id, 'course_id' => $course->id, 'academic_year' => 1]);
    $studentB = Student::factory()->create(['school_id' => $school->id, 'course_id' => $course->id, 'academic_year' => 1]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'academic_year' => 1, 'semester' => 1]);
    $class = Classes::factory()->create([
        'school_id' => $school->id,
        'subject_id' => $subject->id,
        'subject_ids' => [$subject->id],
        'course_codes' => [$course->id],
        'academic_year' => 1,
        'semester' => 1,
        'school_year' => '2035 - 2036',
    ]);

    $actor = User::factory()->create(['role' => UserRole::SuperAdmin, 'school_id' => $school->id]);
    $actor->givePermissionTo([
        Permission::findOrCreate('Update:StudentEnrollment', 'web'),
        Permission::findOrCreate('Cancel:StudentEnrollment', 'web'),
    ]);
    $this->actingAs($actor);
    Feature::for($actor)->activate(DynamicEnrollmentPolicies::class);

    $manager = app(EnrollmentPolicyManager::class);
    $policy = $manager->create([
        'name' => 'Peer seat cancel policy',
        'school_id' => $school->id,
        'configuration' => EnrollmentPolicyPreset::standard(),
    ], $actor);
    $manager->publish($policy, $policy->versions->first(), $actor);

    $coordinator = app(EnrollmentWorkflowCoordinator::class);
    $enrollmentA = $coordinator->submit(new EnrollmentSubmissionData(
        enrollmentAttributes: [
            'school_id' => $school->id,
            'student_id' => $studentA->id,
            'course_id' => $course->id,
            'semester' => 1,
            'academic_year' => 1,
            'school_year' => '2035 - 2036',
        ],
        subjects: [['subject_id' => $subject->id, 'lecture_fee' => 900, 'laboratory_fee' => 0]],
        channel: 'administrator',
        idempotencyKey: 'peer-cancel-a',
        actor: $actor,
    ));
    $enrollmentB = $coordinator->submit(new EnrollmentSubmissionData(
        enrollmentAttributes: [
            'school_id' => $school->id,
            'student_id' => $studentB->id,
            'course_id' => $course->id,
            'semester' => 1,
            'academic_year' => 1,
            'school_year' => '2035 - 2036',
        ],
        subjects: [['subject_id' => $subject->id, 'lecture_fee' => 900, 'laboratory_fee' => 0]],
        channel: 'administrator',
        idempotencyKey: 'peer-cancel-b',
        actor: $actor,
    ));

    $enrollmentA->subjectsEnrolled()->sole()->update(['class_id' => $class->id]);
    $enrollmentB->subjectsEnrolled()->sole()->update(['class_id' => $class->id]);

    $seatA = ClassEnrollment::factory()->createOne(['class_id' => $class->id, 'student_id' => $studentA->id, 'status' => true]);
    $seatB = ClassEnrollment::factory()->createOne(['class_id' => $class->id, 'student_id' => $studentB->id, 'status' => true]);

    $coordinator->cancel($enrollmentA->fresh(), $actor, 'Student A withdrew before classes.', 'cancel-peer-a');

    expect($seatA->fresh()->status)->toBeFalse()
        ->and($seatA->fresh()->enrollment_status)->toBe(ClassEnrollment::STATUS_DROPPED)
        ->and($seatB->fresh()->status)->toBeTrue()
        ->and($enrollmentA->fresh()->deduplication_key)->toBeNull();

    // Student A can now re-enroll in the same term after cancellation.
    $reenrolledA = $coordinator->submit(new EnrollmentSubmissionData(
        enrollmentAttributes: [
            'school_id' => $school->id,
            'student_id' => $studentA->id,
            'course_id' => $course->id,
            'semester' => 1,
            'academic_year' => 1,
            'school_year' => '2035 - 2036',
        ],
        subjects: [['subject_id' => $subject->id, 'lecture_fee' => 900, 'laboratory_fee' => 0]],
        channel: 'administrator',
        idempotencyKey: 'peer-reenroll-a',
        actor: $actor,
    ));

    expect($reenrolledA->id)->not->toBe($enrollmentA->id)
        ->and($reenrolledA->terminal_outcome)->toBeNull();
});

it('does not block terminal rejection with completion rules and blocks unauthorized rollback', function (): void {
    $school = School::factory()->create();
    $course = Course::factory()->create(['school_id' => $school->id]);
    $student = Student::factory()->create(['school_id' => $school->id, 'course_id' => $course->id, 'academic_year' => 1]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'lecture' => 3, 'laboratory' => 2]);

    $actor = User::factory()->create(['role' => UserRole::SuperAdmin, 'school_id' => $school->id]);
    $actor->givePermissionTo(Permission::findOrCreate('Update:StudentEnrollment', 'web'));
    $this->actingAs($actor);
    Feature::for($actor)->activate(DynamicEnrollmentPolicies::class);

    $config = EnrollmentPolicyPreset::standard();
    $config['rules'][] = ['key' => 'max_units', 'handler' => 'academics.maximum_assigned_units', 'configuration' => ['maximum' => 1]];
    $config['workflow']['steps'][] = [
        'key' => 'rejected',
        'label' => 'Rejected',
        'entry' => false,
        'terminal' => true,
        'status' => 'Rejected',
        'outcome' => 'rejected',
        'permission' => 'Update:StudentEnrollment',
        'actions' => [],
        'transitions' => [],
    ];
    array_unshift($config['workflow']['steps'][0]['transitions'], [
        'key' => 'reject_app',
        'label' => 'Reject application',
        'to' => 'rejected',
        'fallback' => false,
        'requires_reason' => true,
        'conditions' => [],
    ]);

    $manager = app(EnrollmentPolicyManager::class);
    $policy = $manager->create(['name' => 'Rejection test policy', 'school_id' => $school->id, 'configuration' => $config], $actor);
    $manager->publish($policy, $policy->versions->first(), $actor);

    $coordinator = app(EnrollmentWorkflowCoordinator::class);
    $enrollment = $coordinator->submit(new EnrollmentSubmissionData(
        enrollmentAttributes: [
            'school_id' => $school->id,
            'student_id' => $student->id,
            'course_id' => $course->id,
            'semester' => 1,
            'academic_year' => 1,
            'school_year' => '2035 - 2036',
        ],
        subjects: [['subject_id' => $subject->id, 'lecture_fee' => 900, 'laboratory_fee' => 0]],
        channel: 'administrator',
        idempotencyKey: 'reject-despite-unit-rule',
        actor: $actor,
    ));

    $unauthorized = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
    expect(fn () => app(EnrollmentTransitionEngine::class)->rollbackToStep($enrollment, $unauthorized, null, 'bad', 'unauth-rb'))
        ->toThrow(AuthorizationException::class);

    $result = $coordinator->transition($enrollment->fresh(), $actor, 'reject_app', ['reason' => 'Incomplete credentials'], 'reject-1');
    expect($result->successful)->toBeTrue()
        ->and($result->terminalOutcome)->toBe('rejected')
        ->and($enrollment->fresh()->deduplication_key)->toBeNull();
});

it('accepts named student parameter in EnrollmentContext and enforces API RBAC without fatal role constants', function (): void {
    GeneralSetting::factory()->create(['school_starting_date' => '2026-06-01', 'school_ending_date' => '2027-03-31', 'semester' => 1]);
    $school = School::factory()->create();
    $course = Course::factory()->create(['school_id' => $school->id]);
    $student = Student::factory()->create(['school_id' => $school->id, 'course_id' => $course->id]);

    $context = new EnrollmentContext(
        schoolId: $school->id,
        studentType: 'college',
        courseId: $course->id,
        schoolYear: '2026 - 2027',
        semester: 1,
        yearLevel: 1,
        channel: 'administrator',
        student: $student,
    );
    expect($context->student?->is($student))->toBeTrue();

    // Non-enrollment support staff (SecurityGuard) must be denied enrollment APIs and must not trigger UserRole::Accounting fatal error.
    $guard = User::factory()->create(['role' => UserRole::SecurityGuard, 'school_id' => $school->id]);
    Sanctum::actingAs($guard, ['*']);

    $this->getJson('/api/v1/admin/enrollments')->assertForbidden();
    $this->putJson('/api/v1/admin/enrollments/period', ['enforce_windows' => false])->assertForbidden();

    // AccountingOfficer is authorized on operations API.
    $accounting = User::factory()->create(['role' => UserRole::AccountingOfficer, 'school_id' => $school->id]);
    Sanctum::actingAs($accounting, ['*']);
    $this->getJson('/api/v1/admin/enrollments/period')->assertSuccessful();
});

it('preserves mid-term grades and migrates attendance records during block section transfer', function (): void {
    GeneralSetting::factory()->create(['school_starting_date' => '2026-06-01', 'school_ending_date' => '2027-03-31', 'semester' => 1]);
    $school = School::factory()->create();
    $course = Course::factory()->create(['school_id' => $school->id]);
    $student = Student::factory()->create(['school_id' => $school->id, 'course_id' => $course->id, 'academic_year' => 1]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'CS101', 'academic_year' => 1, 'semester' => 1]);
    $actor = User::factory()->create(['role' => UserRole::Registrar, 'school_id' => $school->id]);

    $classA = Classes::factory()->create([
        'school_id' => $school->id,
        'subject_id' => $subject->id,
        'subject_ids' => [$subject->id],
        'subject_code' => 'CS101',
        'course_codes' => [$course->id],
        'section' => '1A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'maximum_slots' => 40,
    ]);
    $classB = Classes::factory()->create([
        'school_id' => $school->id,
        'subject_id' => $subject->id,
        'subject_ids' => [$subject->id],
        'subject_code' => 'CS101',
        'course_codes' => [$course->id],
        'section' => '1B',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'maximum_slots' => 40,
    ]);

    $enrollment = StudentEnrollment::factory()->legacyWorkflow()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    SubjectEnrollment::factory()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'class_id' => $classA->id,
        'section' => '1A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    $seat = ClassEnrollment::factory()->createOne([
        'student_id' => $student->id,
        'class_id' => $classA->id,
        'status' => true,
        'prelim_grade' => 91.5,
        'midterm_grade' => 89.0,
    ]);
    $session = ClassAttendanceSession::query()->create([
        'class_id' => $classA->id,
        'session_date' => '2026-09-10',
    ]);
    $attendance = ClassAttendanceRecord::query()->create([
        'class_attendance_session_id' => $session->id,
        'class_id' => $classA->id,
        'class_enrollment_id' => $seat->id,
        'student_id' => $student->id,
        'status' => 'present',
    ]);

    app(EnrollmentTransferService::class)->executeSectionTransfer($enrollment, '1B', 'Schedule adjustment', $actor);

    $migratedSeat = ClassEnrollment::query()->where('student_id', $student->id)->where('class_id', $classB->id)->first();
    expect($migratedSeat)->not->toBeNull()
        ->and((float) $migratedSeat->prelim_grade)->toBe(91.5)
        ->and((float) $migratedSeat->midterm_grade)->toBe(89.0)
        ->and($migratedSeat->enrollment_status)->toBe(ClassEnrollment::STATUS_ENROLLED)
        ->and((int) $attendance->fresh()->class_id)->toBe($classB->id);
});

it('formats Summer semester, Subject classifications, ClassEnrollment reactivation, and upcoming add/drop correctly', function (): void {
    $tuition = new StudentTuition(['semester' => 3]);
    expect($tuition->formatted_semester)->toBe('Summer');

    $credited = new Subject(['classification' => SubjectEnrolledEnum::CREDITED]);
    $internal = new Subject(['classification' => SubjectEnrolledEnum::INTERNAL]);
    expect($credited->isCredited())->toBeTrue()
        ->and($internal->isInternal())->toBeTrue();

    $student = Student::factory()->create();
    $class = Classes::factory()->create();
    $ce = ClassEnrollment::factory()->createOne([
        'student_id' => $student->id,
        'class_id' => $class->id,
        'status' => false,
        'enrollment_status' => ClassEnrollment::STATUS_DROPPED,
    ]);
    $reactivated = app(ClassEnrollmentService::class)->enrollOnce((int) $student->id, (int) $class->id, ['status' => true]);
    expect($reactivated->id)->toBe($ce->id)
        ->and($reactivated->status)->toBeTrue()
        ->and($reactivated->enrollment_status)->toBe(ClassEnrollment::STATUS_ENROLLED);

    $school = School::factory()->create();
    GeneralSetting::factory()->create(['school_starting_date' => '2026-06-01', 'school_ending_date' => '2027-03-31', 'semester' => 1]);
    EnrollmentPeriod::query()->create([
        'school_id' => $school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'regular_starts_at' => now()->addDays(10),
        'regular_ends_at' => now()->addDays(20),
        'add_drop_deadline_at' => now()->addDays(30),
        'enforce_windows' => true,
        'is_manually_closed' => false,
    ]);
    app(App\Services\TenantContext::class)->setApiSchool($school);
    $desc = app(EnrollmentPeriodService::class)->describe('2026 - 2027', 1);
    expect($desc['phase'])->toBe('upcoming')
        ->and($desc['add_drop_open'])->toBeFalse();
});

it('blocks read-only View:StudentEnrollment users from creating student holds', function (): void {
    $school = School::factory()->create();
    $student = Student::factory()->create(['school_id' => $school->id]);
    $viewer = User::factory()->create(['role' => UserRole::AdministrativeAssistant, 'school_id' => $school->id]);
    $viewer->givePermissionTo(Permission::findOrCreate('View:StudentEnrollment', 'web'));

    $this->actingAs($viewer)
        ->postJson(portalUrlForAdministrators('/administrators/enrollments/holds'), [
            'student_id' => $student->id,
            'office' => 'registrar',
            'severity' => StudentHold::SeverityBlocking,
            'title' => 'Unauthorized Hold',
            'reason' => 'Should be rejected for read-only viewer.',
        ])
        ->assertForbidden();
});
