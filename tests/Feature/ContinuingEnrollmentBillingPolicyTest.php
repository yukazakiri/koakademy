<?php

declare(strict_types=1);

use App\Data\Enrollment\EnrollmentSubmissionData;
use App\Enrollment\EnrollmentPolicyManager;
use App\Enrollment\EnrollmentPolicyPreset;
use App\Enrollment\EnrollmentWorkflowCoordinator;
use App\Enums\UserRole;
use App\Features\DynamicEnrollmentPolicies;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\User;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    config(['activitylog.enabled' => false]);
    $this->school = School::factory()->create(['is_active' => true]);
    GeneralSetting::factory()->create([
        'school_id' => $this->school->id,
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);
    $this->admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $this->school->id]);
});

function issueBillingTestProofs($test, Student $student): array
{
    Illuminate\Support\Facades\Mail::fake();
    $sessionCookie = (string) config('session.cookie');
    $otpResponse = $test->postJson(route('enrollment.identity-proof.request'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'action' => 'continuing_lookup',
    ])->assertOk();

    $cookieValue = $otpResponse->getCookie($sessionCookie)?->getValue();
    if ($cookieValue !== null) {
        $test->withCredentials()->withCookie($sessionCookie, $cookieValue);
    }

    $otp = null;
    Illuminate\Support\Facades\Mail::assertQueued(App\Mail\EnrollmentIdentityVerificationMail::class, function (App\Mail\EnrollmentIdentityVerificationMail $mail) use (&$otp): bool {
        $otp = $mail->otp;

        return true;
    });

    $lookup = $test->postJson(route('enrollment.lookup'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'verification_code' => $otp,
    ])->assertOk()->assertJsonPath('matched', true);

    return [
        'subjects_proof' => (string) $lookup->json('subjects_proof'),
        'submit_proof' => (string) $lookup->json('submit_proof'),
    ];
}

it('keeps legacy mode quotes, persisted fees, and flash summaries aligned for normal, NSTP, and modular lab subjects', function (): void {
    Feature::deactivate(DynamicEnrollmentPolicies::class);

    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'lec_per_unit' => 500,
        'lab_per_unit' => 1000,
        'miscelaneous' => '125.75',
    ]);
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'email' => 'legacy.continuing@example.com',
        'student_id' => '209801',
        'academic_year' => 2,
    ]);
    $normal = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'CS201',
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 2,
        'semester' => 1,
    ]);
    $nstp = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'NSTP-1',
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 2,
        'semester' => 1,
    ]);
    $modularLab = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'BIO201',
        'lecture' => 3,
        'laboratory' => 1,
        'academic_year' => 2,
        'semester' => 1,
    ]);

    $proofs = issueBillingTestProofs($this, $student);
    $quoteResponse = $this->postJson(route('enrollment.subjects'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $proofs['subjects_proof'],
        'academic_year' => 2,
        'semester' => 1,
    ])->assertSuccessful();

    $quoteResponse
        ->assertJsonPath('billing.runtime', 'legacy')
        ->assertJsonPath('billing.modular_laboratory_multiplier', 1)
        ->assertJsonPath('billing.modular_fee', 2400)
        ->assertJsonPath('billing.miscellaneous_fee', 125.75)
        ->assertJsonPath('billing.miscellaneous_fee_configured', true)
        ->assertJsonPath('course.miscellaneous', 125.75)
        ->assertJsonPath('course.miscellaneous_fee_configured', true);

    $quotedSubjects = collect($quoteResponse->json('subjects'))->keyBy('id');
    expect($quotedSubjects->get($normal->id)['standard_quote'])->toEqual(['lecture_fee' => 1500, 'laboratory_fee' => 0, 'modular_fee' => 0])
        ->and($quotedSubjects->get($nstp->id)['standard_quote'])->toEqual(['lecture_fee' => 750, 'laboratory_fee' => 0, 'modular_fee' => 0])
        ->and($quotedSubjects->get($modularLab->id)['modular_quote'])->toEqual(['lecture_fee' => 2000, 'laboratory_fee' => 1000, 'modular_fee' => 2400]);

    $submit = $this->post(route('enrollment.continuing.store'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $proofs['submit_proof'],
        'academic_year' => 2,
        'semester' => 1,
        'subjects' => [
            ['subject_id' => $normal->id, 'is_modular' => false],
            ['subject_id' => $nstp->id, 'is_modular' => false],
            ['subject_id' => $modularLab->id, 'is_modular' => true],
        ],
        'consent' => true,
    ]);

    $submit->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success')
        ->assertSessionHas('flash.tuition.total_lectures', 4250.0)
        ->assertSessionHas('flash.tuition.total_laboratory', 1000.0)
        ->assertSessionHas('flash.tuition.modular_count', 1)
        ->assertSessionHas('flash.tuition.modular_fee_per_subject', 2400.0)
        ->assertSessionHas('flash.tuition.total_modular', 2400.0)
        ->assertSessionHas('flash.tuition.total_tuition', 7650.0)
        ->assertSessionHas('flash.tuition.miscellaneous', 125.75)
        ->assertSessionHas('flash.tuition.overall', 7775.75);

    $enrollment = StudentEnrollment::withoutSchoolScope()
        ->with(['subjectsEnrolled', 'studentTuition'])
        ->where('student_id', $student->id)
        ->sole();

    $persistedBySubject = $enrollment->subjectsEnrolled->keyBy('subject_id');
    expect((float) $persistedBySubject->get($normal->id)->lecture_fee)->toBe(1500.0)
        ->and((float) $persistedBySubject->get($nstp->id)->lecture_fee)->toBe(750.0)
        ->and((float) $persistedBySubject->get($modularLab->id)->lecture_fee)->toBe(2000.0)
        ->and((float) $persistedBySubject->get($modularLab->id)->laboratory_fee)->toBe(1000.0)
        ->and((float) $enrollment->studentTuition->total_lectures)->toBe(4250.0)
        ->and((float) $enrollment->studentTuition->total_laboratory)->toBe(1000.0)
        ->and((float) $enrollment->studentTuition->total_tuition)->toBe(7650.0)
        ->and((float) $enrollment->studentTuition->total_miscelaneous_fees)->toBe(125.75)
        ->and((float) $enrollment->studentTuition->overall_tuition)->toBe(7775.75);

    $flashSubjects = collect(session('flash.subjects'))->keyBy('code');
    expect((float) $flashSubjects->get('BIO201')['laboratory_fee'])->toBe(1000.0)
        ->and((float) $flashSubjects->get('BIO201')['modular_fee'])->toBe(2400.0)
        ->and((float) $flashSubjects->get('CS201')['modular_fee'])->toBe(0.0);
});

it('applies school-scoped dynamic billing policy rules when student.school_id is null and ignores tampered client fees', function (): void {
    Feature::activate(DynamicEnrollmentPolicies::class);

    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'lec_per_unit' => 500,
        'lab_per_unit' => 1000,
        'miscelaneous' => '3500',
    ]);
    $student = Student::factory()->create([
        'school_id' => null,
        'course_id' => $course->id,
        'email' => 'dynamic.nullschool@example.com',
        'student_id' => '209802',
        'academic_year' => 2,
    ]);
    $civic = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'CIVIC-101',
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 2,
        'semester' => 1,
    ]);
    $labSubject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'CHEM-201',
        'lecture' => 3,
        'laboratory' => 2,
        'academic_year' => 2,
        'semester' => 1,
    ]);

    $configuration = EnrollmentPolicyPreset::standard();
    $configuration['billing']['configuration'] = [
        ...$configuration['billing']['configuration'],
        'lecture_fee_basis' => 'lecture_units',
        'laboratory_fee_basis' => 'lab_units',
        'nstp_code_marker' => 'CIVIC',
        'nstp_lecture_multiplier' => 0.25,
        'modular_laboratory_multiplier' => 0.5,
        'modular_fee' => 750.5,
        'course_lecture_rate_per_unit' => 400,
        'course_laboratory_rate_per_unit' => 600,
        'miscellaneous_fee_override' => 210.25,
    ];

    $manager = app(EnrollmentPolicyManager::class);
    $policy = $manager->create([
        'name' => 'School continuing billing policy',
        'school_id' => $this->school->id,
        'configuration' => $configuration,
    ], $this->admin);
    $manager->publish($policy, $policy->versions()->firstOrFail(), $this->admin);

    $proofs = issueBillingTestProofs($this, $student);
    $quote = $this->postJson(route('enrollment.subjects'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $proofs['subjects_proof'],
        'academic_year' => 2,
        'semester' => 1,
    ])->assertSuccessful();

    $quote
        ->assertJsonPath('billing.runtime', 'policy_v1')
        ->assertJsonPath('billing.lecture_fee_basis', 'lecture_units')
        ->assertJsonPath('billing.laboratory_fee_basis', 'lab_units')
        ->assertJsonPath('billing.nstp_code_marker', 'CIVIC')
        ->assertJsonPath('billing.nstp_lecture_multiplier', 0.25)
        ->assertJsonPath('billing.modular_laboratory_multiplier', 0.5)
        ->assertJsonPath('billing.modular_fee', 750.5)
        ->assertJsonPath('billing.miscellaneous_fee', 210.25)
        ->assertJsonPath('billing.miscellaneous_fee_configured', true)
        ->assertJsonPath('course.lec_per_unit', 400)
        ->assertJsonPath('course.lab_per_unit', 600)
        ->assertJsonPath('course.miscellaneous', 210.25);

    $quotedSubjects = collect($quote->json('subjects'))->keyBy('id');
    // CIVIC-101: 3 lec * 400 * 0.25 = 300
    // CHEM-201 modular: 3 lec * 400 = 1200; 2 lab * 600 * 0.5 = 600; modular = 750.5
    expect($quotedSubjects->get($civic->id)['standard_quote'])->toEqual(['lecture_fee' => 300, 'laboratory_fee' => 0, 'modular_fee' => 0])
        ->and($quotedSubjects->get($labSubject->id)['modular_quote'])->toEqual(['lecture_fee' => 1200, 'laboratory_fee' => 600, 'modular_fee' => 750.5]);

    // Submit with tampered fees to verify client-supplied amounts are completely ignored.
    $submit = $this->post(route('enrollment.continuing.store'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $proofs['submit_proof'],
        'academic_year' => 2,
        'semester' => 1,
        'subjects' => [
            ['subject_id' => $civic->id, 'is_modular' => false, 'lecture_fee' => 1, 'laboratory_fee' => 1],
            ['subject_id' => $labSubject->id, 'is_modular' => true, 'lecture_fee' => 2, 'laboratory_fee' => 2],
        ],
        'consent' => true,
    ]);

    $submit->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success')
        ->assertSessionHas('flash.tuition.total_lectures', 1500.0)
        ->assertSessionHas('flash.tuition.total_laboratory', 600.0)
        ->assertSessionHas('flash.tuition.modular_count', 1)
        ->assertSessionHas('flash.tuition.modular_fee_per_subject', 750.5)
        ->assertSessionHas('flash.tuition.total_modular', 750.5)
        ->assertSessionHas('flash.tuition.total_tuition', 2850.5)
        ->assertSessionHas('flash.tuition.miscellaneous', 210.25)
        ->assertSessionHas('flash.tuition.overall', 3060.75);

    $enrollment = StudentEnrollment::withoutSchoolScope()
        ->with(['subjectsEnrolled', 'studentTuition', 'policySnapshot'])
        ->where('student_id', $student->id)
        ->sole();

    expect($enrollment->workflow_runtime)->toBe(StudentEnrollment::WorkflowRuntimePolicyV1)
        ->and($enrollment->school_id)->toBe($this->school->id)
        ->and($enrollment->policySnapshot)->not->toBeNull();

    $persisted = $enrollment->subjectsEnrolled->keyBy('subject_id');
    expect((float) $persisted->get($civic->id)->lecture_fee)->toBe(300.0)
        ->and((float) $persisted->get($labSubject->id)->lecture_fee)->toBe(1200.0)
        ->and((float) $persisted->get($labSubject->id)->laboratory_fee)->toBe(600.0)
        ->and((float) $enrollment->studentTuition->total_tuition)->toBe(2850.5)
        ->and((float) $enrollment->studentTuition->overall_tuition)->toBe(3060.75);
});

it('preserves explicit zero billing settings and empty NSTP marker across quote and submit', function (): void {
    Feature::activate(DynamicEnrollmentPolicies::class);

    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'lec_per_unit' => 500,
        'lab_per_unit' => 1000,
        'miscelaneous' => '3500',
    ]);
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'email' => 'zero.policy@example.com',
        'student_id' => '209803',
        'academic_year' => 1,
    ]);
    $nstpLab = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'NSTP-101',
        'lecture' => 3,
        'laboratory' => 1,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $configuration = EnrollmentPolicyPreset::standard();
    $configuration['billing']['configuration'] = [
        ...$configuration['billing']['configuration'],
        'course_lecture_rate_per_unit' => 0,
        'course_laboratory_rate_per_unit' => 0,
        'nstp_code_marker' => '',
        'nstp_lecture_multiplier' => 0,
        'modular_laboratory_multiplier' => 0,
        'modular_fee' => 0,
        'miscellaneous_fee_override' => 0,
    ];

    $manager = app(EnrollmentPolicyManager::class);
    $policy = $manager->create([
        'name' => 'Full scholarship zero-fee policy',
        'school_id' => $this->school->id,
        'configuration' => $configuration,
    ], $this->admin);
    $manager->publish($policy, $policy->versions()->firstOrFail(), $this->admin);

    $proofsV1 = issueBillingTestProofs($this, $student);
    $this->postJson(route('enrollment.subjects'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $proofsV1['subjects_proof'],
    ])->assertSuccessful()
        ->assertJsonPath('course.lec_per_unit', 0)
        ->assertJsonPath('course.lab_per_unit', 0)
        ->assertJsonPath('course.miscellaneous', 0)
        ->assertJsonPath('course.miscellaneous_fee_configured', true)
        ->assertJsonPath('billing.nstp_code_marker', '')
        ->assertJsonPath('billing.nstp_lecture_multiplier', 0)
        ->assertJsonPath('billing.modular_laboratory_multiplier', 0)
        ->assertJsonPath('billing.modular_fee', 0)
        ->assertJsonPath('billing.miscellaneous_fee', 0)
        ->assertJsonPath('subjects.0.modular_quote.lecture_fee', 0)
        ->assertJsonPath('subjects.0.modular_quote.laboratory_fee', 0)
        ->assertJsonPath('subjects.0.modular_quote.modular_fee', 0);

    // Also verify empty nstp_code_marker disables NSTP discount when lecture rate is non-zero.
    $nonZeroLectureConfig = $configuration;
    $nonZeroLectureConfig['billing']['configuration']['course_lecture_rate_per_unit'] = 250;
    $v2 = $manager->saveDraft($policy, $nonZeroLectureConfig, 'Non-zero lecture rate with disabled NSTP marker', $this->admin);
    $manager->publish($policy, $v2, $this->admin);

    $proofsV2 = issueBillingTestProofs($this, $student);
    $this->postJson(route('enrollment.subjects'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $proofsV2['subjects_proof'],
    ])->assertSuccessful()
        ->assertJsonPath('billing.nstp_code_marker', '')
        ->assertJsonPath('subjects.0.modular_quote.lecture_fee', 1000)
        ->assertJsonPath('subjects.0.modular_quote.laboratory_fee', 0)
        ->assertJsonPath('subjects.0.modular_quote.modular_fee', 0);

    $this->post(route('enrollment.continuing.store'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $proofsV2['submit_proof'],
        'academic_year' => 1,
        'semester' => 1,
        'subjects' => [
            ['subject_id' => $nstpLab->id, 'is_modular' => true],
        ],
        'consent' => true,
    ])->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.tuition.total_lectures', 1000.0)
        ->assertSessionHas('flash.tuition.total_laboratory', 0.0)
        ->assertSessionHas('flash.tuition.modular_count', 1)
        ->assertSessionHas('flash.tuition.modular_fee_per_subject', 0.0)
        ->assertSessionHas('flash.tuition.total_modular', 0.0)
        ->assertSessionHas('flash.tuition.total_tuition', 1000.0)
        ->assertSessionHas('flash.tuition.miscellaneous', 0.0)
        ->assertSessionHas('flash.tuition.overall', 1000.0);

    $enrollment = StudentEnrollment::withoutSchoolScope()->with(['subjectsEnrolled', 'studentTuition'])->where('student_id', $student->id)->sole();
    expect((float) $enrollment->subjectsEnrolled->sole()->lecture_fee)->toBe(1000.0)
        ->and((float) $enrollment->subjectsEnrolled->sole()->laboratory_fee)->toBe(0.0)
        ->and((float) $enrollment->studentTuition->overall_tuition)->toBe(1000.0);
});

it('pins the active policy version at submit time and isolates existing enrollments from later versions and course mutations', function (): void {
    Feature::activate(DynamicEnrollmentPolicies::class);

    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'lec_per_unit' => 500,
        'lab_per_unit' => 1000,
        'miscelaneous' => '100',
    ]);
    $firstStudent = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'email' => 'version.first@example.com',
        'student_id' => '209804',
        'academic_year' => 2,
    ]);
    $secondStudent = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'email' => 'version.second@example.com',
        'student_id' => '209805',
        'academic_year' => 2,
    ]);
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'LAB-201',
        'lecture' => 3,
        'laboratory' => 1,
        'academic_year' => 2,
        'semester' => 1,
    ]);

    $manager = app(EnrollmentPolicyManager::class);

    // v1: modular lab multiplier = 1.0, modular fee = 1000
    $v1Config = EnrollmentPolicyPreset::standard();
    $v1Config['billing']['configuration']['modular_laboratory_multiplier'] = 1.0;
    $v1Config['billing']['configuration']['modular_fee'] = 1000;
    $policy = $manager->create([
        'name' => 'Versioned pricing policy',
        'school_id' => $this->school->id,
        'configuration' => $v1Config,
    ], $this->admin);
    $manager->publish($policy, $policy->versions()->firstOrFail(), $this->admin);

    // Quote under v1
    $firstProofs = issueBillingTestProofs($this, $firstStudent);
    $this->postJson(route('enrollment.subjects'), [
        'email' => $firstStudent->email,
        'student_id' => (string) $firstStudent->student_id,
        'proof_token' => $firstProofs['subjects_proof'],
    ])->assertSuccessful()
        ->assertJsonPath('billing.modular_fee', 1000)
        ->assertJsonPath('subjects.0.modular_quote.laboratory_fee', 1000);

    // Publish v2 BEFORE submit: modular lab multiplier = 0.5, modular fee = 600
    $v2Config = $v1Config;
    $v2Config['billing']['configuration']['modular_laboratory_multiplier'] = 0.5;
    $v2Config['billing']['configuration']['modular_fee'] = 600;
    $v2 = $manager->saveDraft($policy, $v2Config, 'Version 2 pricing', $this->admin);
    $manager->publish($policy, $v2, $this->admin);

    // Submit pins v2 (not stale v1 quote!)
    $this->post(route('enrollment.continuing.store'), [
        'email' => $firstStudent->email,
        'student_id' => (string) $firstStudent->student_id,
        'proof_token' => $firstProofs['submit_proof'],
        'academic_year' => 2,
        'semester' => 1,
        'subjects' => [
            ['subject_id' => $subject->id, 'is_modular' => true],
        ],
        'consent' => true,
    ])->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.tuition.total_lectures', 2000.0)
        ->assertSessionHas('flash.tuition.total_laboratory', 500.0)
        ->assertSessionHas('flash.tuition.modular_fee_per_subject', 600.0)
        ->assertSessionHas('flash.tuition.total_modular', 600.0)
        ->assertSessionHas('flash.tuition.total_tuition', 3100.0)
        ->assertSessionHas('flash.tuition.overall', 3200.0);

    $firstEnrollment = StudentEnrollment::withoutSchoolScope()
        ->with(['subjectsEnrolled', 'studentTuition', 'policySnapshot'])
        ->where('student_id', $firstStudent->id)
        ->sole();

    // Publish v3 AND mutate course rates
    $v3Config = $v1Config;
    $v3Config['billing']['configuration']['modular_laboratory_multiplier'] = 0.25;
    $v3Config['billing']['configuration']['modular_fee'] = 300;
    $v3 = $manager->saveDraft($policy, $v3Config, 'Version 3 pricing', $this->admin);
    $manager->publish($policy, $v3, $this->admin);
    $course->update(['lec_per_unit' => 800, 'lab_per_unit' => 2000, 'miscelaneous' => '500']);

    // Second student submits under v3 + mutated course rates
    $secondProofs = issueBillingTestProofs($this, $secondStudent);
    $this->post(route('enrollment.continuing.store'), [
        'email' => $secondStudent->email,
        'student_id' => (string) $secondStudent->student_id,
        'proof_token' => $secondProofs['submit_proof'],
        'academic_year' => 2,
        'semester' => 1,
        'subjects' => [
            ['subject_id' => $subject->id, 'is_modular' => true],
        ],
        'consent' => true,
    ])->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.tuition.total_lectures', 3200.0)
        ->assertSessionHas('flash.tuition.total_laboratory', 500.0)
        ->assertSessionHas('flash.tuition.modular_fee_per_subject', 300.0)
        ->assertSessionHas('flash.tuition.total_modular', 300.0)
        ->assertSessionHas('flash.tuition.total_tuition', 4000.0)
        ->assertSessionHas('flash.tuition.miscellaneous', 500.0)
        ->assertSessionHas('flash.tuition.overall', 4500.0);

    $secondEnrollment = StudentEnrollment::withoutSchoolScope()
        ->with(['subjectsEnrolled', 'studentTuition', 'policySnapshot'])
        ->where('student_id', $secondStudent->id)
        ->sole();

    // First enrollment remains untouched on v2 snapshot
    $firstEnrollment->refresh()->load(['subjectsEnrolled', 'studentTuition', 'policySnapshot']);
    expect(data_get($firstEnrollment->policySnapshot->configuration, 'billing.configuration.modular_fee'))->toBe(600)
        ->and((float) data_get($firstEnrollment->policySnapshot->configuration, 'billing.configuration.course_lecture_rate_per_unit'))->toBe(500.0)
        ->and((float) $firstEnrollment->subjectsEnrolled->sole()->lecture_fee)->toBe(2000.0)
        ->and((float) $firstEnrollment->subjectsEnrolled->sole()->laboratory_fee)->toBe(500.0)
        ->and((float) $firstEnrollment->studentTuition->overall_tuition)->toBe(3200.0)
        ->and(data_get($secondEnrollment->policySnapshot->configuration, 'billing.configuration.modular_fee'))->toBe(300)
        ->and((float) $secondEnrollment->studentTuition->overall_tuition)->toBe(4500.0);
});

it('strips subject fee overrides for continuing submissions while preserving them for administrator submissions', function (): void {
    Feature::activate(DynamicEnrollmentPolicies::class);

    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'lec_per_unit' => 500,
        'lab_per_unit' => 1000,
        'miscelaneous' => '100',
    ]);
    $continuingStudent = Student::factory()->create(['school_id' => $this->school->id, 'course_id' => $course->id]);
    $adminStudent = Student::factory()->create(['school_id' => $this->school->id, 'course_id' => $course->id]);
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'CS301',
        'lecture' => 3,
        'laboratory' => 1,
        'academic_year' => 3,
        'semester' => 1,
    ]);

    $configuration = EnrollmentPolicyPreset::standard();
    $configuration['billing']['configuration']['modular_laboratory_multiplier'] = 0.5;
    $configuration['billing']['configuration']['modular_fee'] = 700;
    $manager = app(EnrollmentPolicyManager::class);
    $policy = $manager->create([
        'name' => 'Channel defense-in-depth policy',
        'school_id' => $this->school->id,
        'configuration' => $configuration,
    ], $this->admin);
    $manager->publish($policy, $policy->versions()->firstOrFail(), $this->admin);

    $coordinator = app(EnrollmentWorkflowCoordinator::class);

    $continuingEnrollment = $coordinator->submit(new EnrollmentSubmissionData(
        enrollmentAttributes: [
            'school_id' => $this->school->id,
            'student_id' => $continuingStudent->id,
            'course_id' => $course->id,
            'semester' => 1,
            'academic_year' => 3,
            'school_year' => '2026 - 2027',
        ],
        subjects: [[
            'subject_id' => $subject->id,
            'is_modular' => true,
            'lecture_fee' => 1,
            'laboratory_fee' => 1,
        ]],
        channel: 'continuing',
        idempotencyKey: 'defense-in-depth-continuing',
    ));

    $adminEnrollment = $coordinator->submit(new EnrollmentSubmissionData(
        enrollmentAttributes: [
            'school_id' => $this->school->id,
            'student_id' => $adminStudent->id,
            'course_id' => $course->id,
            'semester' => 1,
            'academic_year' => 3,
            'school_year' => '2026 - 2027',
        ],
        subjects: [[
            'subject_id' => $subject->id,
            'is_modular' => true,
            'lecture_fee' => 123,
            'laboratory_fee' => 456,
        ]],
        channel: 'administrator',
        idempotencyKey: 'defense-in-depth-admin',
        actor: $this->admin,
    ));

    $continuingSubject = $continuingEnrollment->subjectsEnrolled()->sole();
    $adminSubject = $adminEnrollment->subjectsEnrolled()->sole();

    expect((float) $continuingSubject->lecture_fee)->toBe(2000.0)
        ->and((float) $continuingSubject->laboratory_fee)->toBe(500.0)
        ->and((float) $continuingEnrollment->studentTuition->total_tuition)->toBe(3200.0)
        ->and((float) $adminSubject->lecture_fee)->toBe(123.0)
        ->and((float) $adminSubject->laboratory_fee)->toBe(456.0)
        ->and((float) $adminEnrollment->studentTuition->total_tuition)->toBe(1279.0);
});
