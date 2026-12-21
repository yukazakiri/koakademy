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

it('retains the existing curriculum-year fallback for an absent course fee', function (string $curriculum, float $expected): void {
    $course = Course::factory()->make(['miscelaneous' => null, 'curriculum_year' => $curriculum]);

    expect($course->getMiscellaneousFee())->toBe($expected);
})->with([
    'old curriculum' => ['2018 - 2019', 3500.0],
    'new curriculum' => ['2024 - 2025', 3700.0],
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
    GeneralSetting::factory()->create(['school_starting_date' => '2026-06-01', 'school_ending_date' => '2027-03-31', 'semester' => 1]);
    $course = Course::factory()->create(['miscelaneous' => '125.75']);
    $student = Student::factory()->create(['course_id' => $course->id, 'email' => 'fractional@example.com', 'student_id' => '209901']);

    $this->postJson(route('enrollment.subjects'), ['email' => $student->email, 'student_id' => (string) $student->student_id])
        ->assertSuccessful()
        ->assertJsonPath('course.miscellaneous', 125.75);
});
