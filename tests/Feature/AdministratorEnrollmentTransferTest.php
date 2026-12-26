<?php

declare(strict_types=1);

use App\Enrollment\EnrollmentPolicyManager;
use App\Enrollment\EnrollmentPolicyPreset;
use App\Enums\UserRole;
use App\Jobs\GenerateAssessmentPdfJob;
use App\Models\AdditionalFee;
use App\Models\AssessmentRevision;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentPolicySnapshot;
use App\Models\EnrollmentTransferLog;
use App\Models\FeeScheduleVersion;
use App\Models\GeneralSetting;
use App\Models\PaymentAllocation;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Bus;

beforeEach(function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-30',
        'semester' => 1,
    ]);
});

it('executes a tracked block section transfer across matched subjects and logs history', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $course = Course::factory()->create(['code' => 'BSIT']);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'IT101', 'lecture' => 3, 'laboratory' => 0]);

    $classA = Classes::factory()->create([
        'subject_code' => 'IT101',
        'subject_ids' => [$subject->id],
        'course_codes' => [$course->id],
        'section' => 'BSIT-1A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 35,
    ]);
    $classB = Classes::factory()->create([
        'subject_code' => 'IT101',
        'subject_ids' => [$subject->id],
        'course_codes' => [$course->id],
        'section' => 'BSIT-1B',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 35,
    ]);

    $student = Student::factory()->create(['course_id' => $course->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'class_id' => $classA->id,
        'section' => 'BSIT-1A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    ClassEnrollment::query()->create(['student_id' => $student->id, 'class_id' => $classA->id, 'status' => true]);

    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/section"), [
            'target_section' => 'BSIT-1B',
            'reason' => 'Working student moved to afternoon block.',
        ])
        ->assertOk()
        ->assertJsonPath('transfer.to_section', 'BSIT-1B')
        ->assertJsonPath('transfer.reassigned_classes_count', 1);

    expect(ClassEnrollment::query()->where('student_id', $student->id)->where('class_id', $classB->id)->exists())->toBeTrue();
    expect(ClassEnrollment::query()->where('student_id', $student->id)->where('class_id', $classA->id)->exists())->toBeFalse();
    expect(EnrollmentTransferLog::query()->where('transfer_type', EnrollmentTransferLog::TypeSectionTransfer)->count())->toBe(1);
});

it('executes a tracked program shift crediting overlapping subjects and reconciling tuition delta', function (): void {
    Bus::fake([GenerateAssessmentPdfJob::class]);
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $bsit = Course::factory()->create(['code' => 'BSIT', 'lec_per_unit' => 500, 'lab_per_unit' => 600, 'miscelaneous' => 1000]);
    $bscs = Course::factory()->create(['code' => 'BSCS', 'lec_per_unit' => 600, 'lab_per_unit' => 700, 'miscelaneous' => 1500.75]);

    // Overlapping GE subject + BSIT-only subject + BSCS-only subject
    $geIt = Subject::factory()->create(['course_id' => $bsit->id, 'code' => 'GE101', 'title' => 'Purposive Communication', 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);
    $itOnly = Subject::factory()->create(['course_id' => $bsit->id, 'code' => 'IT101', 'title' => 'Intro to IT', 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);

    $geCs = Subject::factory()->create(['course_id' => $bscs->id, 'code' => 'GE101', 'title' => 'Purposive Communication', 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);
    $csOnly = Subject::factory()->create(['course_id' => $bscs->id, 'code' => 'CS101', 'title' => 'Discrete Math', 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);

    $student = Student::factory()->create(['course_id' => $bsit->id, 'academic_year' => 1]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $bsit->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    $enrollment->resources()->create([
        'type' => 'assessment',
        'file_name' => 'assessment.pdf',
        'file_path' => 'assessments/assessment.pdf',
    ]);
    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $geIt->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'enrolled_lecture_units' => 3,
        'lecture_fee' => 1500,
    ]);
    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $itOnly->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'enrolled_lecture_units' => 3,
        'lecture_fee' => 1500,
    ]);
    $tuition = StudentTuition::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'total_lectures' => 3000,
        'total_laboratory' => 0,
        'total_tuition' => 3000,
        'total_miscelaneous_fees' => 1000,
        'overall_tuition' => 4000,
        'total_balance' => 3000, // 1000 paid
        'discount' => 0,
        'downpayment' => 1000,
        'status' => 'partially_paid',
    ]);

    $preview = $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/preview"), [
            'transfer_type' => 'program_shift',
            'target_course_id' => $bscs->id,
            'target_year_level' => 1,
            'reconcile_curriculum' => true,
        ])
        ->assertOk()
        ->json();

    expect($preview['new_tuition_total'])->toBe(5100.75)
        ->and($preview['fee_delta'])->toBe(1100.75)
        ->and($preview['already_paid'])->toBe(1000)
        ->and($preview['new_balance'])->toBe(4100.75)
        ->and($preview['requires_fee_change_approval'])->toBeTrue();

    // Without confirm_fee_change, execution is rejected with 422
    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/program"), [
            'target_course_id' => $bscs->id,
            'target_year_level' => 1,
            'reconcile_curriculum' => true,
            'reason' => 'Approved shift to BSCS.',
        ])
        ->assertUnprocessable();

    $response = $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/program"), [
            'target_course_id' => $bscs->id,
            'target_year_level' => 1,
            'reconcile_curriculum' => true,
            'confirm_fee_change' => true,
            'expected_new_tuition_total' => $preview['new_tuition_total'],
            'reason' => 'Approved shift to BSCS.',
        ])
        ->assertOk()
        ->assertJsonPath('transfer.from_course', 'BSIT')
        ->assertJsonPath('transfer.to_course', 'BSCS')
        ->assertJsonPath('transfer.credited_subjects_count', 1);

    expect($enrollment->fresh()->course_id)->toBe($bscs->id);
    expect($enrollment->fresh()->workflow_runtime)->toBe(StudentEnrollment::WorkflowRuntimeLegacy);
    expect($student->fresh()->course_id)->toBe($bscs->id);
    expect(SubjectEnrollment::query()->where('enrollment_id', $enrollment->id)->where('subject_id', $geCs->id)->exists())->toBeTrue();
    expect(SubjectEnrollment::query()->where('enrollment_id', $enrollment->id)->where('subject_id', $csOnly->id)->exists())->toBeTrue();
    expect(SubjectEnrollment::query()->where('enrollment_id', $enrollment->id)->where('subject_id', $itOnly->id)->exists())->toBeFalse();

    // 6 lecture units * 600 + 1500.75 miscellaneous; 1000 already paid.
    $tuition->refresh();
    expect((float) $tuition->total_miscelaneous_fees)->toBe(1500.75)
        ->and((float) $tuition->gross_lecture)->toBe(3600.0)
        ->and((float) $tuition->overall_tuition)->toBe((float) $preview['new_tuition_total'])
        ->and((float) $tuition->total_balance)->toBe((float) $preview['new_balance'])
        ->and($tuition->status)->toBe($preview['payment_status']);

    $log = EnrollmentTransferLog::query()->latest('id')->firstOrFail();
    expect((float) $log->previous_tuition_total)->toBe((float) $preview['previous_tuition_total'])
        ->and((float) $log->new_tuition_total)->toBe((float) $preview['new_tuition_total'])
        ->and((float) $log->fee_delta)->toBe((float) $preview['fee_delta'])
        ->and($log->details['reconcile_curriculum'])->toBeTrue()
        ->and($log->details['assessment']['new_balance'])->toBe($preview['new_balance'])
        ->and($response->json('transfer.new_tuition_total'))->toBe($preview['new_tuition_total']);

    Bus::assertDispatched(GenerateAssessmentPdfJob::class);
});

it('applies policy lecture/lab bases, NSTP/custom marker multipliers, modular & excluded credited flags, and discount scopes identically across preview and execution', function (string $discountScope, float $expectedDiscount, float $expectedOverall): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $school = School::factory()->create();
    $sourceCourse = Course::factory()->create(['school_id' => $school->id, 'code' => 'BSIT', 'lec_per_unit' => 400, 'lab_per_unit' => 500, 'miscelaneous' => 1000]);
    $targetCourse = Course::factory()->create(['school_id' => $school->id, 'code' => 'BSCS', 'lec_per_unit' => 500, 'lab_per_unit' => 700, 'miscelaneous' => 1200]);

    // Source subjects (overlapping modular lab, overlapping excluded modular, non-overlapping dropped)
    $srcLab = Subject::factory()->create(['course_id' => $sourceCourse->id, 'code' => 'BIO101', 'title' => 'Biology Lab', 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 2]);
    $srcExcluded = Subject::factory()->create(['course_id' => $sourceCourse->id, 'code' => 'PE101', 'title' => 'Physical Education', 'academic_year' => 1, 'semester' => 1, 'lecture' => 2, 'laboratory' => 0]);

    // Target subjects: overlapping BIO101 (modular), overlapping PE101 (excluded), plus new ROTC101 (custom marker)
    $tgtLab = Subject::factory()->create(['course_id' => $targetCourse->id, 'code' => 'BIO101', 'title' => 'Biology Lab', 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 2]);
    $tgtExcluded = Subject::factory()->create(['course_id' => $targetCourse->id, 'code' => 'PE101', 'title' => 'Physical Education', 'academic_year' => 1, 'semester' => 1, 'lecture' => 2, 'laboratory' => 0]);
    $tgtMarker = Subject::factory()->create(['course_id' => $targetCourse->id, 'code' => 'ROTC101', 'title' => 'Civic Training', 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);

    $policyConfig = EnrollmentPolicyPreset::standard();
    $policyConfig['billing']['configuration'] = [
        ...$policyConfig['billing']['configuration'],
        'lecture_fee_basis' => 'lecture_units',
        'laboratory_fee_basis' => 'lab_units',
        'nstp_code_marker' => 'ROTC',
        'nstp_lecture_multiplier' => 0.4,
        'modular_fee' => 800.0,
        'modular_laboratory_multiplier' => 0.5,
        'discount_scope' => $discountScope,
    ];
    $manager = app(EnrollmentPolicyManager::class);
    $policy = $manager->create([
        'name' => 'Target Policy '.$discountScope,
        'school_id' => $school->id,
        'course_id' => $targetCourse->id,
        'configuration' => $policyConfig,
    ], $admin);
    $manager->publish($policy, $policy->versions()->firstOrFail(), $admin);

    $oldSnapshot = EnrollmentPolicySnapshot::factory()->create([
        'configuration' => EnrollmentPolicyPreset::standard(),
    ]);

    $student = Student::factory()->create(['school_id' => $school->id, 'course_id' => $sourceCourse->id, 'academic_year' => 1]);
    $enrollment = StudentEnrollment::withoutEvents(fn () => StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'course_id' => $sourceCourse->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
        'enrollment_policy_snapshot_id' => $oldSnapshot->id,
    ]));

    // Credited modular subject + credited excluded modular subject (with stale manual fee overrides that must NOT carry over)
    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $srcLab->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'lecture_fee' => 9999,
        'laboratory_fee' => 9999,
        'is_modular' => true,
        'exclude_from_tuition' => false,
    ]);
    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $srcExcluded->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'lecture_fee' => 7777,
        'laboratory_fee' => 0,
        'is_modular' => true,
        'exclude_from_tuition' => true,
    ]);
    AdditionalFee::query()->create([
        'enrollment_id' => $enrollment->id,
        'fee_name' => 'ID Fee',
        'amount' => 250,
    ]);

    $tuition = StudentTuition::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'total_lectures' => 2000,
        'total_laboratory' => 500,
        'total_tuition' => 2500,
        'total_miscelaneous_fees' => 1000,
        'overall_tuition' => 3750,
        'total_balance' => 3750,
        'discount' => 20,
        'status' => 'Pending',
    ]);

    // Expected math:
    // BIO101 (modular, not excluded): lecture_units=3 * 500 = 1500; lab_units=2 * 700 * 0.5 (modular_lab_multiplier) = 700; modular = 800
    // PE101 (modular, excluded): contributes 0 to lecture, 0 to lab, 0 to modular!
    // ROTC101 (custom marker ROTC): lecture_units=3 * 500 * 0.4 = 600; lab = 0; modular = 0
    // Gross lecture = 2100, Gross lab = 700, Modular = 800, Misc = 1200, Additional = 250
    // lecture_only (20%): discount = 420, net lec = 1680, lab = 700, tuition = 3180, overall = 4630
    // lecture_and_laboratory (20%): discount = 420 + 140 = 560, net lec = 1680, lab = 560, tuition = 3040, overall = 4490
    $preview = $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/preview"), [
            'transfer_type' => 'program_shift',
            'target_course_id' => $targetCourse->id,
            'target_year_level' => 1,
        ])
        ->assertOk()
        ->json();

    expect((float) $preview['assessment']['gross_lecture'])->toBe(2100.0)
        ->and((float) $preview['assessment']['modular'])->toBe(800.0)
        ->and((float) $preview['assessment']['discount_amount'])->toBe($expectedDiscount)
        ->and((float) $preview['new_tuition_total'])->toBe($expectedOverall);

    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/program"), [
            'target_course_id' => $targetCourse->id,
            'target_year_level' => 1,
            'confirm_fee_change' => true,
            'expected_new_tuition_total' => $preview['new_tuition_total'],
            'reason' => 'Policy-governed shift test.',
        ])
        ->assertOk();

    $tuition->refresh();
    $enrollment->refresh();
    $creditedLabRow = SubjectEnrollment::query()->where('enrollment_id', $enrollment->id)->where('subject_id', $tgtLab->id)->firstOrFail();
    $creditedExcludedRow = SubjectEnrollment::query()->where('enrollment_id', $enrollment->id)->where('subject_id', $tgtExcluded->id)->firstOrFail();
    $addedMarkerRow = SubjectEnrollment::query()->where('enrollment_id', $enrollment->id)->where('subject_id', $tgtMarker->id)->firstOrFail();

    expect((float) $creditedLabRow->lecture_fee)->toBe(1500.0)
        ->and((float) $creditedLabRow->laboratory_fee)->toBe(700.0)
        ->and((bool) $creditedLabRow->is_modular)->toBeTrue()
        ->and((bool) $creditedLabRow->exclude_from_tuition)->toBeFalse()
        ->and((bool) $creditedExcludedRow->is_modular)->toBeTrue()
        ->and((bool) $creditedExcludedRow->exclude_from_tuition)->toBeTrue()
        ->and((float) $addedMarkerRow->lecture_fee)->toBe(600.0)
        ->and((float) $tuition->gross_lecture)->toBe(2100.0)
        ->and((float) $tuition->total_lectures)->toBe((float) $preview['assessment']['discounted_lecture'])
        ->and((float) $tuition->total_laboratory)->toBe((float) $preview['assessment']['laboratory'])
        ->and((float) $tuition->total_tuition)->toBe((float) $preview['assessment']['total_tuition'])
        ->and((float) $tuition->overall_tuition)->toBe($expectedOverall)
        ->and((float) $tuition->total_balance)->toBe((float) $preview['new_balance'])
        ->and($enrollment->enrollment_policy_snapshot_id)->not->toBe($oldSnapshot->id);

    $log = EnrollmentTransferLog::query()->latest('id')->firstOrFail();
    expect($log->details['previous_policy_snapshot_id'])->toBe($oldSnapshot->id)
        ->and($log->details['new_policy_snapshot_id'])->toBe($enrollment->enrollment_policy_snapshot_id)
        ->and((float) $log->new_tuition_total)->toBe($expectedOverall);
})->with([
    'lecture_only discount' => ['lecture_only', 420.0, 4630.0],
    'lecture_and_laboratory discount' => ['lecture_and_laboratory', 560.0, 4490.0],
]);

it('handles recorded payments and overpayment credits consistently between preview and execution', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $expensive = Course::factory()->create(['code' => 'BSN', 'lec_per_unit' => 1000, 'lab_per_unit' => 0, 'miscelaneous' => 2000]);
    $cheaper = Course::factory()->create(['code' => 'BA', 'lec_per_unit' => 500, 'lab_per_unit' => 0, 'miscelaneous' => 1000]);

    $subA = Subject::factory()->create(['course_id' => $expensive->id, 'code' => 'NUR101', 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);
    Subject::factory()->create(['course_id' => $cheaper->id, 'code' => 'ART101', 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);

    $student = Student::factory()->create(['course_id' => $expensive->id, 'academic_year' => 1]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $expensive->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $subA->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'lecture_fee' => 3000,
    ]);
    $tuition = StudentTuition::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'total_lectures' => 3000,
        'total_tuition' => 3000,
        'total_miscelaneous_fees' => 2000,
        'overall_tuition' => 5000,
        'total_balance' => 1000,
        'status' => 'Downpayment',
    ]);
    $tx = Transaction::query()->create([
        'description' => 'Tuition payment',
        'payment_method' => 'Cash',
        'transaction_date' => now(),
        'user_id' => $admin->id,
        'status' => 'Paid',
        'settlements' => ['tuition_fee' => 4000],
    ]);
    $link = StudentTransaction::query()->create([
        'student_id' => $student->id,
        'student_enrollment_id' => $enrollment->id,
        'transaction_id' => $tx->id,
        'status' => 'Paid',
        'amount' => 4000,
    ]);
    PaymentAllocation::query()->create([
        'student_id' => $student->id,
        'student_enrollment_id' => $enrollment->id,
        'student_tuition_id' => $tuition->id,
        'transaction_id' => $tx->id,
        'student_transaction_id' => $link->id,
        'amount' => 4000,
        'target_type' => 'assessment',
    ]);

    // Target total: 3 * 500 + 1000 = 2500; paid = 4000 => balance = 0, credit = 1500, status = Paid
    $preview = $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/preview"), [
            'transfer_type' => 'program_shift',
            'target_course_id' => $cheaper->id,
            'target_year_level' => 1,
        ])
        ->assertOk()
        ->json();

    expect((float) $preview['new_tuition_total'])->toBe(2500.0)
        ->and((float) $preview['already_paid'])->toBe(4000.0)
        ->and((float) $preview['new_balance'])->toBe(0.0)
        ->and((float) $preview['credit'])->toBe(1500.0)
        ->and($preview['payment_status'])->toBe('Paid');

    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/program"), [
            'target_course_id' => $cheaper->id,
            'target_year_level' => 1,
            'confirm_fee_change' => true,
            'expected_new_tuition_total' => $preview['new_tuition_total'],
            'reason' => 'Shift to lower-tuition program.',
        ])
        ->assertOk();

    $tuition->refresh();
    expect((float) $tuition->overall_tuition)->toBe(2500.0)
        ->and((float) $tuition->total_balance)->toBe(0.0)
        ->and($tuition->status)->toBe('Paid');

    $log = EnrollmentTransferLog::query()->latest('id')->firstOrFail();
    expect((float) $log->details['assessment']['credit'])->toBe(1500.0)
        ->and($log->details['assessment']['payment_status'])->toBe('Paid');
});

it('preserves legacy assessment_adjustment and freezes revision-locked assessments without mutating miscellaneous fees', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $bsit = Course::factory()->create(['code' => 'BSIT', 'lec_per_unit' => 500, 'lab_per_unit' => 0, 'miscelaneous' => 1000]);
    $bscs = Course::factory()->create(['code' => 'BSCS', 'lec_per_unit' => 600, 'lab_per_unit' => 0, 'miscelaneous' => 1800]);
    Subject::factory()->create(['course_id' => $bscs->id, 'code' => 'CS101', 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);

    // 1. Legacy additive assessment_adjustment (no active revision)
    $studentLegacy = Student::factory()->create(['course_id' => $bsit->id, 'academic_year' => 1]);
    $enrLegacy = StudentEnrollment::factory()->create([
        'student_id' => $studentLegacy->id,
        'course_id' => $bsit->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    $tuitionLegacy = StudentTuition::query()->create([
        'enrollment_id' => $enrLegacy->id,
        'student_id' => $studentLegacy->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'total_lectures' => 1500,
        'total_tuition' => 1500,
        'total_miscelaneous_fees' => 1000,
        'assessment_adjustment' => -300,
        'overall_tuition' => 2200,
        'total_balance' => 2200,
        'status' => 'Pending',
    ]);

    // Recalculated base = 1800 + 1800 = 3600; with legacy adjustment -300 => 3300
    $legacyPreview = $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrLegacy->id}/transfers/preview"), [
            'transfer_type' => 'program_shift',
            'target_course_id' => $bscs->id,
            'target_year_level' => 1,
        ])
        ->assertOk()
        ->json();

    expect((float) $legacyPreview['assessment']['calculated_total'])->toBe(3600.0)
        ->and((float) $legacyPreview['assessment']['assessment_adjustment'])->toBe(-300.0)
        ->and((float) $legacyPreview['new_tuition_total'])->toBe(3300.0);

    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrLegacy->id}/transfers/program"), [
            'target_course_id' => $bscs->id,
            'target_year_level' => 1,
            'confirm_fee_change' => true,
            'reason' => 'Shift preserving legacy adjustment.',
        ])
        ->assertOk();

    $tuitionLegacy->refresh();
    expect((float) $tuitionLegacy->overall_tuition)->toBe(3300.0)
        ->and((float) $tuitionLegacy->assessment_adjustment)->toBe(-300.0)
        ->and((float) $tuitionLegacy->total_miscelaneous_fees)->toBe(1800.0);

    // 2. Revision-frozen assessment
    $studentFrozen = Student::factory()->create(['course_id' => $bsit->id, 'academic_year' => 1]);
    $enrFrozen = StudentEnrollment::factory()->create([
        'student_id' => $studentFrozen->id,
        'course_id' => $bsit->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    $tuitionFrozen = StudentTuition::query()->create([
        'enrollment_id' => $enrFrozen->id,
        'student_id' => $studentFrozen->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'gross_lecture' => 1500,
        'total_lectures' => 1500,
        'total_tuition' => 1500,
        'total_miscelaneous_fees' => 1000,
        'overall_tuition' => 2500,
        'total_balance' => 2500,
        'status' => 'Pending',
    ]);
    $revision = AssessmentRevision::query()->create([
        'student_tuition_id' => $tuitionFrozen->id,
        'student_enrollment_id' => $enrFrozen->id,
        'overall_tuition' => 2500.0,
        'fingerprint' => 'frozen-shift-fp',
    ]);
    $tuitionFrozen->forceFill(['active_revision_id' => $revision->id])->save();

    $frozenPreview = $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrFrozen->id}/transfers/preview"), [
            'transfer_type' => 'program_shift',
            'target_course_id' => $bscs->id,
            'target_year_level' => 1,
        ])
        ->assertOk()
        ->json();

    expect($frozenPreview['is_revision_frozen'])->toBeTrue()
        ->and($frozenPreview['needs_finance_review'])->toBeTrue()
        ->and($frozenPreview['requires_fee_change_approval'])->toBeFalse()
        ->and((float) $frozenPreview['new_tuition_total'])->toBe(2500.0)
        ->and((float) $frozenPreview['assessment']['miscellaneous'])->toBe(1000.0);

    // Overall override is rejected while revision is frozen
    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrFrozen->id}/transfers/program"), [
            'target_course_id' => $bscs->id,
            'target_year_level' => 1,
            'approved_overall_total' => 3000,
            'reason' => 'Attempt override while frozen.',
        ])
        ->assertUnprocessable();

    // Executing without confirm_fee_change succeeds because frozen tuition does not change
    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrFrozen->id}/transfers/program"), [
            'target_course_id' => $bscs->id,
            'target_year_level' => 1,
            'reason' => 'Shift with frozen Finance revision.',
        ])
        ->assertOk();

    $tuitionFrozen->refresh();
    expect((float) $tuitionFrozen->overall_tuition)->toBe(2500.0)
        ->and((float) $tuitionFrozen->total_miscelaneous_fees)->toBe(1000.0)
        ->and((bool) $tuitionFrozen->needs_finance_review)->toBeTrue();
});

it('resolves policy v1 to v2 changes without mutating snapshots, retains workflow step when missing, and falls back to re-materialized snapshot when no published policy matches', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $school = School::factory()->create();
    $courseA = Course::factory()->create(['school_id' => $school->id, 'code' => 'BSA', 'lec_per_unit' => 500, 'lab_per_unit' => 0, 'miscelaneous' => 1000]);
    $courseB = Course::factory()->create(['school_id' => $school->id, 'code' => 'BSB', 'lec_per_unit' => 700, 'lab_per_unit' => 0, 'miscelaneous' => 1500]);
    Subject::factory()->create(['course_id' => $courseB->id, 'code' => 'B101', 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);

    // 1. Policy v1 -> v2 with workflow step missing in target policy
    $oldConfig = EnrollmentPolicyPreset::standard();
    $oldConfig['billing']['configuration']['course_lecture_rate_per_unit'] = 500.0;
    $oldConfig['billing']['configuration']['course_miscellaneous_fee'] = 1000.0;
    $oldConfig['workflow']['steps'][] = [
        'key' => 'custom_legacy_step',
        'label' => 'Custom Legacy Step',
        'status' => 'For Review',
        'entry' => false,
        'terminal' => true,
        'outcome' => 'completed',
        'actions' => [],
        'transitions' => [],
    ];
    $oldSnapshot = EnrollmentPolicySnapshot::factory()->create(['configuration' => $oldConfig]);
    $oldChecksum = $oldSnapshot->checksum;
    $oldSnapshotConfigBefore = $oldSnapshot->configuration;

    $manager = app(EnrollmentPolicyManager::class);
    $v1Config = EnrollmentPolicyPreset::standard();
    $v1Config['billing']['configuration']['miscellaneous_fee_override'] = 1400.0;
    $policy = $manager->create([
        'name' => 'Course B Policy',
        'school_id' => $school->id,
        'course_id' => $courseB->id,
        'configuration' => $v1Config,
    ], $admin);
    $manager->publish($policy, $policy->versions()->firstOrFail(), $admin);

    // Publish v2 with updated miscellaneous_fee_override
    $v2Config = EnrollmentPolicyPreset::standard();
    $v2Config['billing']['configuration']['miscellaneous_fee_override'] = 2200.0;
    $v2 = $manager->saveDraft($policy, $v2Config, 'v2 fee update', $admin);
    $manager->publish($policy, $v2, $admin);

    $student1 = Student::factory()->create(['school_id' => $school->id, 'course_id' => $courseA->id, 'academic_year' => 1]);
    $enr1 = StudentEnrollment::withoutEvents(fn () => StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $student1->id,
        'course_id' => $courseA->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
        'enrollment_policy_snapshot_id' => $oldSnapshot->id,
        'current_step_key' => 'custom_legacy_step',
    ]));
    $tuition1 = StudentTuition::query()->create([
        'enrollment_id' => $enr1->id,
        'student_id' => $student1->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'overall_tuition' => 2500,
        'total_balance' => 2500,
        'total_miscelaneous_fees' => 1000,
    ]);

    // 3 * 700 + 2200 (from v2 override) = 4300
    $preview1 = $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enr1->id}/transfers/preview"), [
            'transfer_type' => 'program_shift',
            'target_course_id' => $courseB->id,
            'target_year_level' => 1,
        ])
        ->assertOk()
        ->json();

    expect((float) $preview1['new_tuition_total'])->toBe(4300.0);

    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enr1->id}/transfers/program"), [
            'target_course_id' => $courseB->id,
            'target_year_level' => 1,
            'confirm_fee_change' => true,
            'reason' => 'Shift picking up v2 policy.',
        ])
        ->assertOk();

    $enr1->refresh();
    $oldSnapshot->refresh();
    $newSnapshot = $enr1->policySnapshot;
    expect($oldSnapshot->checksum)->toBe($oldChecksum)
        ->and($oldSnapshot->configuration)->toBe($oldSnapshotConfigBefore)
        ->and($newSnapshot->id)->not->toBe($oldSnapshot->id)
        ->and(collect(data_get($newSnapshot->configuration, 'workflow.steps', []))->contains('key', 'custom_legacy_step'))->toBeTrue()
        ->and((float) $tuition1->fresh()->overall_tuition)->toBe(4300.0);

    // 2. Fallback re-materialization when NO published policy matches target context
    App\Models\EnrollmentPolicy::query()->update(['is_enabled' => false]);
    $schoolNoPolicy = School::factory()->create();
    $srcNoPol = Course::factory()->create(['school_id' => $schoolNoPolicy->id, 'code' => 'NP1', 'lec_per_unit' => 400, 'lab_per_unit' => 0, 'miscelaneous' => 900]);
    $tgtNoPol = Course::factory()->create(['school_id' => $schoolNoPolicy->id, 'code' => 'NP2', 'lec_per_unit' => 800, 'lab_per_unit' => 0, 'miscelaneous' => 1600]);
    Subject::factory()->create(['course_id' => $tgtNoPol->id, 'code' => 'NSTP201', 'academic_year' => 1, 'semester' => 1, 'lecture' => 2, 'laboratory' => 0]);

    $fallbackBaseConfig = EnrollmentPolicyPreset::standard();
    $fallbackBaseConfig['billing']['configuration']['course_lecture_rate_per_unit'] = 400.0;
    $fallbackBaseConfig['billing']['configuration']['course_miscellaneous_fee'] = 900.0;
    $fallbackBaseConfig['billing']['configuration']['nstp_lecture_multiplier'] = 0.25;
    $fallbackBaseSnapshot = EnrollmentPolicySnapshot::factory()->create(['configuration' => $fallbackBaseConfig]);

    $student2 = Student::factory()->create(['school_id' => $schoolNoPolicy->id, 'course_id' => $srcNoPol->id, 'academic_year' => 1]);
    $enr2 = StudentEnrollment::withoutEvents(fn () => StudentEnrollment::factory()->create([
        'school_id' => $schoolNoPolicy->id,
        'student_id' => $student2->id,
        'course_id' => $srcNoPol->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
        'enrollment_policy_snapshot_id' => $fallbackBaseSnapshot->id,
    ]));
    $tuition2 = StudentTuition::query()->create([
        'enrollment_id' => $enr2->id,
        'student_id' => $student2->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'overall_tuition' => 1700,
        'total_balance' => 1700,
        'total_miscelaneous_fees' => 900,
    ]);

    // Old pinned rates (400 / 900) must be cleared and re-materialized to target course rates (800 / 1600)
    // while preserving the snapshot's nstp_lecture_multiplier (0.25): 2 * 800 * 0.25 = 400 + 1600 = 2000
    $preview2 = $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enr2->id}/transfers/preview"), [
            'transfer_type' => 'program_shift',
            'target_course_id' => $tgtNoPol->id,
            'target_year_level' => 1,
        ])
        ->assertOk()
        ->json();

    expect((float) $preview2['new_tuition_total'])->toBe(2000.0)
        ->and($preview2['policy']['resolved_from_published_policy'])->toBeFalse()
        ->and((float) $preview2['policy']['nstp_lecture_multiplier'])->toBe(0.25);

    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enr2->id}/transfers/program"), [
            'target_course_id' => $tgtNoPol->id,
            'target_year_level' => 1,
            'confirm_fee_change' => true,
            'reason' => 'Fallback re-materialization test.',
        ])
        ->assertOk();

    $enr2->refresh();
    expect((float) $tuition2->fresh()->overall_tuition)->toBe(2000.0)
        ->and($enr2->enrollment_policy_snapshot_id)->not->toBe($fallbackBaseSnapshot->id)
        ->and((float) data_get($enr2->policySnapshot->configuration, 'billing.configuration.course_lecture_rate_per_unit'))->toBe(800.0)
        ->and((float) data_get($enr2->policySnapshot->configuration, 'billing.configuration.nstp_lecture_multiplier'))->toBe(0.25)
        ->and((float) data_get($fallbackBaseSnapshot->fresh()->configuration, 'billing.configuration.course_lecture_rate_per_unit'))->toBe(400.0);
});

it('overlays active and explicit FeeScheduleVersion and rejects mismatched course schedules', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $source = Course::factory()->create(['code' => 'BSIT', 'lec_per_unit' => 500, 'lab_per_unit' => 500, 'miscelaneous' => 1000]);
    $target = Course::factory()->create(['code' => 'BSCS', 'lec_per_unit' => 500, 'lab_per_unit' => 500, 'miscelaneous' => 1000]);
    $other = Course::factory()->create(['code' => 'BSBA', 'lec_per_unit' => 400, 'lab_per_unit' => 400, 'miscelaneous' => 800]);
    Subject::factory()->create(['course_id' => $target->id, 'code' => 'CS201', 'academic_year' => 2, 'semester' => 1, 'lecture' => 3, 'laboratory' => 1]);

    // General year (null) v2 + exact year 2 v1 + exact year 2 v2 (should win!)
    FeeScheduleVersion::query()->create([
        'course_id' => $target->id, 'school_year' => '2025 - 2026', 'semester' => 1, 'academic_year' => null,
        'version' => 2, 'lecture_rate_per_unit' => 600, 'laboratory_rate_per_unit' => 800, 'miscellaneous_fee' => 1100, 'is_active' => true,
    ]);
    $v1Exact = FeeScheduleVersion::query()->create([
        'course_id' => $target->id, 'school_year' => '2025 - 2026', 'semester' => 1, 'academic_year' => 2,
        'version' => 1, 'lecture_rate_per_unit' => 650, 'laboratory_rate_per_unit' => 900, 'miscellaneous_fee' => 1200, 'is_active' => true,
    ]);
    $v2Exact = FeeScheduleVersion::query()->create([
        'course_id' => $target->id, 'school_year' => '2025 - 2026', 'semester' => 1, 'academic_year' => 2,
        'version' => 2, 'lecture_rate_per_unit' => 750, 'laboratory_rate_per_unit' => 1200, 'miscellaneous_fee' => 1400, 'is_active' => true,
    ]);
    $otherSchedule = FeeScheduleVersion::query()->create([
        'course_id' => $other->id, 'school_year' => '2025 - 2026', 'semester' => 1, 'academic_year' => 2,
        'version' => 1, 'lecture_rate_per_unit' => 300, 'laboratory_rate_per_unit' => 300, 'miscellaneous_fee' => 500, 'is_active' => true,
    ]);

    $student = Student::factory()->create(['course_id' => $source->id, 'academic_year' => 2]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id, 'course_id' => $source->id, 'school_year' => '2025 - 2026', 'semester' => 1, 'academic_year' => 2,
    ]);
    $tuition = StudentTuition::query()->create([
        'enrollment_id' => $enrollment->id, 'student_id' => $student->id, 'school_year' => '2025 - 2026', 'semester' => 1,
        'academic_year' => 2, 'overall_tuition' => 2500, 'total_balance' => 2500, 'total_miscelaneous_fees' => 1000,
    ]);

    // Auto-resolved active schedule should pick v2Exact:
    // Legacy defaults: combined_units => (3+1)*750 = 3000; flat_subject => 1200; misc = 1400 => 5600
    $autoPreview = $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/preview"), [
            'transfer_type' => 'program_shift',
            'target_course_id' => $target->id,
            'target_year_level' => 2,
        ])
        ->assertOk()
        ->json();

    expect($autoPreview['policy']['fee_schedule_version_id'])->toBe($v2Exact->id)
        ->and((float) $autoPreview['new_tuition_total'])->toBe(5600.0);

    // Mismatched course schedule is rejected with 422
    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/preview"), [
            'transfer_type' => 'program_shift',
            'target_course_id' => $target->id,
            'target_year_level' => 2,
            'fee_schedule_version_id' => $otherSchedule->id,
        ])
        ->assertUnprocessable();

    // Explicit v1Exact: (3+1)*650 + 900 + 1200 = 4700
    $explicitPreview = $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/preview"), [
            'transfer_type' => 'program_shift',
            'target_course_id' => $target->id,
            'target_year_level' => 2,
            'fee_schedule_version_id' => $v1Exact->id,
        ])
        ->assertOk()
        ->json();

    expect((float) $explicitPreview['new_tuition_total'])->toBe(4700.0);

    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/program"), [
            'target_course_id' => $target->id,
            'target_year_level' => 2,
            'fee_schedule_version_id' => $v1Exact->id,
            'confirm_fee_change' => true,
            'expected_new_tuition_total' => 4700.0,
            'reason' => 'Shift using explicit v1 fee schedule.',
        ])
        ->assertOk();

    expect((float) $tuition->fresh()->overall_tuition)->toBe(4700.0);
});

it('enforces stale preview guard, approved overrides, allow_overall_override policy gate, missing misc block, and reconcile_curriculum = false', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $school = School::factory()->create();
    $source = Course::factory()->create(['school_id' => $school->id, 'code' => 'SRC', 'lec_per_unit' => 500, 'lab_per_unit' => 0, 'miscelaneous' => 1000]);
    $targetMissingMisc = Course::factory()->create(['school_id' => $school->id, 'code' => 'NOMISC', 'lec_per_unit' => 600, 'lab_per_unit' => 0, 'miscelaneous' => null]);
    $targetNoOverride = Course::factory()->create(['school_id' => $school->id, 'code' => 'STRICT', 'lec_per_unit' => 600, 'lab_per_unit' => 0, 'miscelaneous' => 1200]);

    Subject::factory()->create(['course_id' => $targetMissingMisc->id, 'code' => 'NM101', 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);
    Subject::factory()->create(['course_id' => $targetNoOverride->id, 'code' => 'ST101', 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);
    $srcSubject = Subject::factory()->create(['course_id' => $source->id, 'code' => 'SRC101', 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);

    // Publish policy with allow_overall_override = false on $targetNoOverride
    $strictConfig = EnrollmentPolicyPreset::standard();
    $strictConfig['billing']['configuration']['allow_overall_override'] = false;
    $manager = app(EnrollmentPolicyManager::class);
    $strictPolicy = $manager->create([
        'name' => 'Strict No Override',
        'school_id' => $school->id,
        'course_id' => $targetNoOverride->id,
        'configuration' => $strictConfig,
    ], $admin);
    $manager->publish($strictPolicy, $strictPolicy->versions()->firstOrFail(), $admin);

    $snapshot = EnrollmentPolicySnapshot::factory()->create(['configuration' => EnrollmentPolicyPreset::standard()]);
    $student = Student::factory()->create(['school_id' => $school->id, 'course_id' => $source->id, 'academic_year' => 1]);
    $enrollment = StudentEnrollment::withoutEvents(fn () => StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'course_id' => $source->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
        'enrollment_policy_snapshot_id' => $snapshot->id,
    ]));
    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id, 'student_id' => $student->id, 'subject_id' => $srcSubject->id,
        'school_year' => '2025 - 2026', 'semester' => 1, 'academic_year' => 1, 'lecture_fee' => 1500,
    ]);
    $tuition = StudentTuition::query()->create([
        'enrollment_id' => $enrollment->id, 'student_id' => $student->id, 'school_year' => '2025 - 2026', 'semester' => 1,
        'academic_year' => 1, 'total_lectures' => 1500, 'total_tuition' => 1500, 'total_miscelaneous_fees' => 1000,
        'overall_tuition' => 2500, 'total_balance' => 2500, 'status' => 'Pending',
    ]);

    // 1. Missing misc blocks execution with 422 when reconcile_curriculum = true and tuition exists
    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/program"), [
            'target_course_id' => $targetMissingMisc->id,
            'target_year_level' => 1,
            'confirm_fee_change' => true,
            'reason' => 'Should fail without misc fee.',
        ])
        ->assertUnprocessable();

    // 2. allow_overall_override = false rejects approved_overall_total with 422
    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/preview"), [
            'transfer_type' => 'program_shift',
            'target_course_id' => $targetNoOverride->id,
            'target_year_level' => 1,
            'approved_overall_total' => 2000,
        ])
        ->assertUnprocessable();

    // 3. Stale preview guard rejects mismatched expected_new_tuition_total with 422
    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/program"), [
            'target_course_id' => $targetNoOverride->id,
            'target_year_level' => 1,
            'confirm_fee_change' => true,
            'expected_new_tuition_total' => 9999.99,
            'reason' => 'Stale preview test.',
        ])
        ->assertUnprocessable();

    // 4. reconcile_curriculum = false leaves subjects, tuition, and snapshot untouched without requiring confirm_fee_change
    $noReconcilePreview = $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/preview"), [
            'transfer_type' => 'program_shift',
            'target_course_id' => $targetMissingMisc->id,
            'target_year_level' => 1,
            'reconcile_curriculum' => false,
        ])
        ->assertOk()
        ->json();

    expect($noReconcilePreview['reconcile_curriculum'])->toBeFalse()
        ->and($noReconcilePreview['requires_fee_change_approval'])->toBeFalse()
        ->and((float) $noReconcilePreview['new_tuition_total'])->toBe(2500.0)
        ->and((float) $noReconcilePreview['fee_delta'])->toBe(0.0);

    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/program"), [
            'target_course_id' => $targetMissingMisc->id,
            'target_year_level' => 1,
            'reconcile_curriculum' => false,
            'reason' => 'Course code update without curriculum reconciliation.',
        ])
        ->assertOk();

    expect($enrollment->fresh()->course_id)->toBe($targetMissingMisc->id)
        ->and($enrollment->fresh()->enrollment_policy_snapshot_id)->toBe($snapshot->id)
        ->and(SubjectEnrollment::query()->where('enrollment_id', $enrollment->id)->where('subject_id', $srcSubject->id)->exists())->toBeTrue()
        ->and((float) $tuition->fresh()->overall_tuition)->toBe(2500.0);

    // 5. Shift back to $source with approved_miscellaneous_fee + approved_overall_total (no confirm_fee_change needed because approved_overall_total is explicit!)
    $overridePreview = $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/preview"), [
            'transfer_type' => 'program_shift',
            'target_course_id' => $source->id,
            'target_year_level' => 1,
            'approved_miscellaneous_fee' => 500.0,
            'approved_overall_total' => 1800.0,
        ])
        ->assertOk()
        ->json();

    expect((float) $overridePreview['assessment']['miscellaneous'])->toBe(500.0)
        ->and((float) $overridePreview['assessment']['calculated_total'])->toBe(2000.0)
        ->and((float) $overridePreview['assessment']['assessment_adjustment'])->toBe(-200.0)
        ->and((float) $overridePreview['new_tuition_total'])->toBe(1800.0);

    $this->actingAs($admin)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/transfers/program"), [
            'target_course_id' => $source->id,
            'target_year_level' => 1,
            'approved_miscellaneous_fee' => 500.0,
            'approved_overall_total' => 1800.0,
            'expected_new_tuition_total' => 1800.0,
            'reason' => 'Approved misc and overall override shift.',
        ])
        ->assertOk();

    $tuition->refresh();
    expect((float) $tuition->total_miscelaneous_fees)->toBe(500.0)
        ->and((float) $tuition->overall_tuition)->toBe(1800.0)
        ->and((float) $tuition->assessment_adjustment)->toBe(-200.0);
});
