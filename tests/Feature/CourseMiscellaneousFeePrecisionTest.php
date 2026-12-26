<?php

declare(strict_types=1);

use App\Data\Enrollment\EnrollmentContext;
use App\Enrollment\EnrollmentPolicyResolver;
use App\Enrollment\EnrollmentTuitionService;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Services\AssessmentCalculationService;
use App\Services\AssessmentFormDataService;
use App\Services\EnrollmentTransferService;

it('pins course fees at currency precision for tuition creation and assessment previews', function (string $configuredFee, float $expectedFee, float $expectedOverall): void {
    $school = School::factory()->create();
    $course = Course::factory()->create(['school_id' => $school->id, 'miscelaneous' => $configuredFee]);
    $student = Student::factory()->create(['school_id' => $school->id, 'course_id' => $course->id]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'lecture' => 1, 'laboratory' => 0]);
    $enrollment = StudentEnrollment::withoutEvents(fn () => StudentEnrollment::factory()->create([
        'school_id' => $school->id, 'student_id' => $student->id, 'course_id' => $course->id,
        'school_year' => '2026 - 2027', 'semester' => 1, 'academic_year' => 1,
    ]));
    $enrollment->subjectsEnrolled()->create([
        'student_id' => $student->id, 'subject_id' => $subject->id, 'school_year' => $enrollment->school_year,
        'semester' => 1, 'academic_year' => 1, 'lecture_fee' => 100, 'laboratory_fee' => 0,
    ]);
    $resolver = app(EnrollmentPolicyResolver::class);
    $snapshot = $resolver->snapshot(EnrollmentContext::fromEnrollment($enrollment));
    $enrollment->update([
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
        'enrollment_policy_snapshot_id' => $snapshot->id,
    ]);
    $configuration = $snapshot->configuration['billing']['configuration'];
    $course->update(['miscelaneous' => '999.99']);

    $service = app(EnrollmentTuitionService::class);
    $context = EnrollmentContext::fromEnrollment($enrollment->fresh());
    $quote = $service->quote($context, $configuration);
    $result = $service->persist($context, $configuration, 'course-misc-precision');
    $tuition = $enrollment->studentTuition()->sole();
    $preview = app(AssessmentFormDataService::class)->build($enrollment->fresh());
    $calculation = app(AssessmentCalculationService::class)->calculateFromEnrolledSubjects($enrollment->fresh());

    expect((float) data_get($snapshot->fresh()->configuration, 'billing.configuration.course_miscellaneous_fee'))->toBe($expectedFee)
        ->and($result->successful)->toBeTrue()
        ->and($result->metadata['miscellaneous_fee'])->toBe($expectedFee)
        ->and((float) $tuition->total_miscelaneous_fees)->toBe($expectedFee)
        ->and((float) $tuition->overall_tuition)->toBe($expectedOverall)
        ->and($quote['estimate']['miscellaneous'])->toBe($expectedFee)
        ->and($quote['estimate']['overall_tuition'])->toBe($expectedOverall)
        ->and($calculation['miscellaneous'])->toBe($expectedFee)
        ->and($preview['tuition']['total_miscelaneous_fees'])->toBe($expectedFee)
        ->and($preview['tuition']['overall_tuition'])->toBe($expectedOverall)
        ->and($tuition->formatted_total_miscelaneous_fees)->toEndWith(number_format($expectedFee, 2));
})->with([
    'explicit zero' => ['0', 0.0, 100.0],
    'fractional amount' => ['125.75', 125.75, 225.75],
    'whole amount' => ['125', 125.0, 225.0],
    'one cent' => ['0.01', 0.01, 100.01],
    'rounded down to cents' => ['125.754', 125.75, 225.75],
    'rounded to cents' => ['125.755', 125.76, 225.76],
]);

it('does not derive a miscellaneous fee from curriculum-year text when course fee is unset', function (?string $curriculum): void {
    $course = Course::factory()->make(['miscelaneous' => null, 'curriculum_year' => $curriculum]);

    expect($course->getMiscellaneousFee())->toBeNull()
        ->and($course->getMiscellaneousFeeBasedOnCurriculumYear())->toBeNull();
})->with([
    'old curriculum' => ['2018 - 2019'],
    'new curriculum' => ['2024 - 2025'],
    'missing curriculum' => [null],
    'unrecognized curriculum' => ['2030 - 2031'],
]);

it('uses the course fee directly when tuition has no pinned configuration', function (): void {
    $course = Course::factory()->create(['miscelaneous' => '125.75']);
    $student = Student::factory()->create(['course_id' => $course->id]);
    $subject = Subject::factory()->create(['course_id' => $course->id]);
    $enrollment = StudentEnrollment::withoutEvents(fn () => StudentEnrollment::factory()->create([
        'student_id' => $student->id, 'course_id' => $course->id, 'semester' => 1, 'academic_year' => 1,
    ]));
    $enrollment->subjectsEnrolled()->create([
        'student_id' => $student->id, 'subject_id' => $subject->id, 'school_year' => $enrollment->school_year,
        'semester' => 1, 'academic_year' => 1, 'lecture_fee' => 100, 'laboratory_fee' => 0,
    ]);

    $result = app(EnrollmentTuitionService::class)->persist(EnrollmentContext::fromEnrollment($enrollment), [], 'direct-course-misc');

    expect($result->successful)->toBeTrue()
        ->and((float) $enrollment->studentTuition()->sole()->overall_tuition)->toBe(225.75);
});

it('quotes the target program fee without changing the existing assessment', function (string $targetFee, float $expectedTotal, float $expectedDelta): void {
    $course = Course::factory()->create(['miscelaneous' => '100.25']);
    $target = Course::factory()->create(['miscelaneous' => $targetFee, 'lec_per_unit' => 200, 'lab_per_unit' => 0]);
    Subject::factory()->create(['course_id' => $target->id, 'academic_year' => 1, 'semester' => 1, 'lecture' => 1, 'laboratory' => 0]);
    $student = Student::factory()->create(['course_id' => $course->id]);
    $enrollment = StudentEnrollment::withoutEvents(fn () => StudentEnrollment::factory()->create([
        'student_id' => $student->id, 'course_id' => $course->id, 'semester' => 1, 'academic_year' => 1,
    ]));
    $tuition = StudentTuition::query()->create([
        'student_id' => $student->id, 'enrollment_id' => $enrollment->id, 'semester' => 1,
        'academic_year' => 1, 'school_year' => $enrollment->school_year, 'total_tuition' => 100,
        'total_miscelaneous_fees' => 100.25, 'overall_tuition' => 200.25, 'total_balance' => 200.25,
    ]);

    $quote = app(EnrollmentTransferService::class)->previewProgramShift($enrollment, $target->id);

    expect($quote['new_tuition_total'])->toBe($expectedTotal)
        ->and($quote['fee_delta'])->toBe($expectedDelta)
        ->and((float) $tuition->fresh()->total_miscelaneous_fees)->toBe(100.25)
        ->and((float) $tuition->fresh()->overall_tuition)->toBe(200.25);
})->with([
    'explicit zero' => ['0', 200.0, -0.25],
    'fractional amount' => ['125.75', 325.75, 125.5],
    'whole amount' => ['125', 325.0, 124.75],
    'rounded to cents' => ['125.755', 325.76, 125.51],
]);

it('preserves existing snapshots and tuition when new snapshots are resolved', function (): void {
    $course = Course::factory()->create(['miscelaneous' => '125.75']);
    $student = Student::factory()->create(['course_id' => $course->id]);
    $enrollment = StudentEnrollment::withoutEvents(fn () => StudentEnrollment::factory()->create([
        'student_id' => $student->id, 'course_id' => $course->id, 'semester' => 1, 'academic_year' => 1,
    ]));
    $context = EnrollmentContext::fromEnrollment($enrollment);
    $resolver = app(EnrollmentPolicyResolver::class);
    $course->update(['miscelaneous' => '125']);
    $historicalSnapshot = $resolver->snapshot($context);
    $enrollment->update([
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
        'enrollment_policy_snapshot_id' => $historicalSnapshot->id,
    ]);
    $tuition = StudentTuition::query()->create([
        'student_id' => $student->id, 'enrollment_id' => $enrollment->id, 'semester' => 1,
        'academic_year' => 1, 'school_year' => $enrollment->school_year, 'total_tuition' => 100,
        'total_miscelaneous_fees' => 125, 'overall_tuition' => 225, 'total_balance' => 225,
    ]);
    $course->update(['miscelaneous' => '125.75']);

    $newSnapshot = $resolver->snapshot($context);
    $result = app(EnrollmentTuitionService::class)->persist(EnrollmentContext::fromEnrollment($enrollment->fresh()), $newSnapshot->configuration['billing']['configuration'], 'existing-assessment');

    expect($newSnapshot->id)->not->toBe($historicalSnapshot->id)
        ->and((float) data_get($newSnapshot->configuration, 'billing.configuration.course_miscellaneous_fee'))->toBe(125.75)
        ->and((float) data_get($historicalSnapshot->fresh()->configuration, 'billing.configuration.course_miscellaneous_fee'))->toBe(125.0)
        ->and($result->metadata['already_exists'])->toBeTrue()
        ->and((float) $tuition->fresh()->total_miscelaneous_fees)->toBe(125.0)
        ->and((float) $tuition->fresh()->overall_tuition)->toBe(225.0)
        ->and($enrollment->fresh()->enrollment_policy_snapshot_id)->toBe($historicalSnapshot->id);
});

it('returns the fractional fee to public continuing-enrollment clients', function (): void {
    Illuminate\Support\Facades\Mail::fake();
    GeneralSetting::factory()->create(['school_starting_date' => '2026-06-01', 'school_ending_date' => '2027-03-31', 'semester' => 1]);
    $course = Course::factory()->create(['miscelaneous' => '125.75']);
    $student = Student::factory()->create(['course_id' => $course->id, 'email' => 'fractional@example.com', 'student_id' => '209901']);

    $sessionCookie = (string) config('session.cookie');
    $otpResponse = $this->postJson(route('enrollment.identity-proof.request'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'action' => 'continuing_lookup',
    ])->assertOk();

    $cookieValue = $otpResponse->getCookie($sessionCookie)?->getValue();
    if ($cookieValue !== null) {
        $this->withCredentials()->withCookie($sessionCookie, $cookieValue);
    }

    $otp = null;
    Illuminate\Support\Facades\Mail::assertQueued(App\Mail\EnrollmentIdentityVerificationMail::class, function (App\Mail\EnrollmentIdentityVerificationMail $mail) use (&$otp): bool {
        $otp = $mail->otp;

        return true;
    });

    $lookup = $this->postJson(route('enrollment.lookup'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'verification_code' => $otp,
    ])->assertOk();

    $this->postJson(route('enrollment.subjects'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $lookup->json('subjects_proof'),
    ])
        ->assertSuccessful()
        ->assertJsonPath('course.miscellaneous', 125.75)
        ->assertJsonPath('course.miscellaneous_fee_configured', true);
});

it('leaves course_miscellaneous_fee null in policy snapshots and fails explicitly when unconfigured across schools', function (): void {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $unsetCourseA = Course::factory()->create(['school_id' => $schoolA->id, 'miscelaneous' => null, 'curriculum_year' => '2024 - 2025']);
    $unsetCourseB = Course::factory()->create(['school_id' => $schoolB->id, 'miscelaneous' => null, 'curriculum_year' => '2018 - 2019']);
    $studentA = Student::factory()->create(['school_id' => $schoolA->id, 'course_id' => $unsetCourseA->id]);
    $subjectA = Subject::factory()->create(['course_id' => $unsetCourseA->id, 'lecture' => 3, 'laboratory' => 0]);
    $enrollmentA = StudentEnrollment::withoutEvents(fn () => StudentEnrollment::factory()->create([
        'school_id' => $schoolA->id, 'student_id' => $studentA->id, 'course_id' => $unsetCourseA->id,
        'school_year' => '2026 - 2027', 'semester' => 1, 'academic_year' => 1,
    ]));
    $enrollmentA->subjectsEnrolled()->create([
        'student_id' => $studentA->id, 'subject_id' => $subjectA->id, 'school_year' => $enrollmentA->school_year,
        'semester' => 1, 'academic_year' => 1, 'lecture_fee' => 300, 'laboratory_fee' => 0,
    ]);

    $actor = App\Models\User::factory()->create(['role' => App\Enums\UserRole::Admin]);
    $policyB = App\Enrollment\EnrollmentPolicyPreset::standard();
    $policyB['billing']['configuration']['miscellaneous_fee_fallback'] = 950.5;
    $manager = app(App\Enrollment\EnrollmentPolicyManager::class);
    $createdB = $manager->create(['name' => 'School B fallback', 'school_id' => $schoolB->id, 'configuration' => $policyB], $actor);
    $manager->publish($createdB, $createdB->versions()->firstOrFail(), $actor);

    $resolver = app(EnrollmentPolicyResolver::class);
    $snapshotA = $resolver->snapshot(EnrollmentContext::fromEnrollment($enrollmentA));
    $snapshotB = $resolver->snapshot(new EnrollmentContext(
        schoolId: $schoolB->id,
        studentType: null,
        courseId: $unsetCourseB->id,
        schoolYear: '2026 - 2027',
        semester: 1,
    ));

    expect(data_get($snapshotA->configuration, 'billing.configuration.course_miscellaneous_fee'))->toBeNull()
        ->and((float) data_get($snapshotB->configuration, 'billing.configuration.course_miscellaneous_fee'))->toBe(950.5);

    $tuitionService = app(EnrollmentTuitionService::class);
    $persistResult = $tuitionService->persist(EnrollmentContext::fromEnrollment($enrollmentA), $snapshotA->configuration['billing']['configuration'], 'unset-misc');
    $quoteResult = $tuitionService->quote(EnrollmentContext::fromEnrollment($enrollmentA), $snapshotA->configuration['billing']['configuration']);

    expect($persistResult->successful)->toBeFalse()
        ->and($persistResult->message)->toContain('Miscellaneous fee is not configured')
        ->and($enrollmentA->studentTuition()->exists())->toBeFalse()
        ->and($quoteResult['estimate_available'])->toBeFalse()
        ->and($quoteResult['miscellaneous_fee_configured'])->toBeFalse()
        ->and($quoteResult['missing_configuration'])->toBe(['miscellaneous_fee']);
});

it('surfaces missing miscellaneous fee in batch preview, transfer quote, and public continuing subjects', function (): void {
    GeneralSetting::factory()->create(['school_starting_date' => '2026-06-01', 'school_ending_date' => '2027-03-31', 'semester' => 1]);
    $actor = App\Models\User::factory()->create(['role' => App\Enums\UserRole::Admin]);
    $course = Course::factory()->create(['miscelaneous' => null, 'curriculum_year' => '2024 - 2025', 'lec_per_unit' => 200, 'lab_per_unit' => 0]);
    $target = Course::factory()->create(['miscelaneous' => null, 'curriculum_year' => '2018 - 2019', 'lec_per_unit' => 250, 'lab_per_unit' => 0]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);
    Subject::factory()->create(['course_id' => $target->id, 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);
    $student = Student::factory()->create(['course_id' => $course->id, 'email' => 'unset@example.com', 'student_id' => '209902']);
    $enrollment = StudentEnrollment::withoutEvents(fn () => StudentEnrollment::factory()->create([
        'student_id' => $student->id, 'course_id' => $course->id, 'semester' => 1, 'academic_year' => 1,
    ]));

    $batchService = app(App\Services\BatchCohortEnrollmentService::class);
    $preview = $batchService->preview($course->id, 1, 1, 1, '2026 - 2027');
    expect($preview['course']['miscellaneous_fee'])->toBeNull()
        ->and($preview['course']['miscellaneous_fee_configured'])->toBeFalse()
        ->and($preview['estimated_tuition_per_student'])->toBeNull()
        ->and($preview['missing_configuration'])->toBe(['miscellaneous_fee']);

    expect(fn () => $batchService->execute([
        'course_id' => $course->id,
        'target_year_level' => 1,
        'target_semester' => 1,
        'school_year' => '2026 - 2027',
        'subject_ids' => [$subject->id],
        'student_ids' => [$student->id],
        'override_window' => true,
    ], $actor))->toThrow(RuntimeException::class, 'Miscellaneous fee is not configured');

    $quote = app(EnrollmentTransferService::class)->previewProgramShift($enrollment, $target->id);
    expect($quote['target_miscellaneous_fee'])->toBeNull()
        ->and($quote['miscellaneous_fee_configured'])->toBeFalse()
        ->and($quote['missing_configuration'])->toBe(['target_course_miscellaneous_fee'])
        ->and($quote['new_tuition_total'])->toBeNull()
        ->and($quote['fee_delta'])->toBeNull();

    $subjectsProof = app(App\Services\Enrollment\EnrollmentIdentityProofService::class)->issueActionProof(
        action: App\Services\Enrollment\EnrollmentIdentityProofService::ACTION_CONTINUING_SUBJECTS,
        student: $student,
        email: (string) $student->email,
        studentNumber: (string) $student->student_id,
    );

    $this->postJson(route('enrollment.subjects'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $subjectsProof,
    ])
        ->assertSuccessful()
        ->assertJsonPath('course.miscellaneous', null)
        ->assertJsonPath('course.miscellaneous_fee_configured', false);
});
