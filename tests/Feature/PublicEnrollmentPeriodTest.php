<?php

declare(strict_types=1);

use App\Enrollment\EnrollmentPolicyManager;
use App\Enrollment\EnrollmentPolicyPreset;
use App\Enums\StudentType;
use App\Features\DynamicEnrollmentPolicies;
use App\Features\Toggles\OnlineCollegeEnrollment;
use App\Mail\EnrollmentIdentityVerificationMail;
use App\Models\AdditionalFee;
use App\Models\Course;
use App\Models\Department;
use App\Models\EnrollmentPeriod;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\User;
use App\Services\FeatureAccessService;
use App\Services\GeneralSettingsService;
use App\Services\StudentConfigurationService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true));
    $this->school = School::factory()->create(['name' => 'Window Test School']);
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $this->school->id);
    app(TenantContext::class)->setCurrentSchool($this->school);

    $settings = GeneralSetting::factory()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
        'more_configs' => [
            'enrollment_pipeline' => [
                'automation' => [
                    'auto_create_student_enrollment' => true,
                    'auto_assign_subjects' => true,
                    'default_new_applicant_to_first_year' => true,
                ],
            ],
        ],
    ]);
    app(GeneralSettingsService::class)->replaceGlobalSettings($settings);

    DB::table('feature_definitions')->where('key', OnlineCollegeEnrollment::class)->update([
        'mode' => 'enforced',
        'enabled' => true,
    ]);
    app(FeatureAccessService::class)->reset();
    Feature::flushCache();
});

function publicApplicantPayload(Course $course, array $overrides = []): array
{
    return [
        'first_name' => 'Hana',
        'last_name' => 'Sato',
        'email' => 'hana.sato@example.com',
        'student_type' => 'college',
        'course_id' => $course->id,
        'birth_date' => '2005-04-12',
        'gender' => 'female',
        'nationality' => 'Filipino',
        'address' => '123 Campus Rd',
        'department' => 'IT',
        'academic_year' => 1,
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'emergency_contact_name' => 'Ken Sato',
            'emergency_contact_phone' => '09171234567',
            'emergency_contact_relationship' => 'Father',
        ],
        'parents' => [
            'guardian_name' => 'Ken Sato',
            'guardian_relationship' => 'Father',
            'guardian_contact' => '09171234567',
        ],
        'consent' => true,
        ...$overrides,
    ];
}

function issuePublicContinuingProof($test, Student $student): string
{
    Mail::fake();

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
    Mail::assertQueued(EnrollmentIdentityVerificationMail::class, function (EnrollmentIdentityVerificationMail $mail) use (&$otp): bool {
        $otp = $mail->otp;

        return true;
    });

    $lookup = $test->postJson(route('enrollment.lookup'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'verification_code' => $otp,
    ])->assertOk()->assertJsonPath('matched', true);

    return (string) $lookup->json('submit_proof');
}

it('blocks public new-applicant and continuing submissions when window is upcoming or manually closed and ignores override_window', function (array $periodAttrs): void {
    $department = Department::factory()->create(['school_id' => $this->school->id, 'code' => 'IT']);
    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'department_id' => $department->id,
        'lec_per_unit' => 500,
        'miscelaneous' => 1000,
        'is_active' => true,
    ]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'student_type' => StudentType::College,
        'email' => 'existing.window@example.com',
        'student_id' => '20260001',
    ]);

    EnrollmentPeriod::query()->create([
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'enforce_windows' => true,
        ...$periodAttrs,
    ]);

    $this->post(route('enrollment.store'), publicApplicantPayload($course, ['override_window' => true]))
        ->assertRedirect()
        ->assertSessionHas('flash.error');

    expect(Student::query()->where('email', 'hana.sato@example.com')->exists())->toBeFalse();

    $this->post(route('enrollment.continuing.store'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => issuePublicContinuingProof($this, $student),
        'academic_year' => 1,
        'semester' => 1,
        'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
        'consent' => true,
        'override_window' => true,
    ])->assertRedirect()->assertSessionHas('flash.error');

    expect(StudentEnrollment::query()->where('student_id', $student->id)->exists())->toBeFalse();
})->with([
    'before opening' => [[
        'regular_starts_at' => now()->addDays(3),
        'regular_ends_at' => now()->addDays(10),
    ]],
    'manually closed' => [[
        'is_manually_closed' => true,
    ]],
    'after late window' => [[
        'regular_starts_at' => now()->subDays(20),
        'regular_ends_at' => now()->subDays(10),
        'late_starts_at' => now()->subDays(10),
        'late_ends_at' => now()->subDay(),
    ]],
]);

it('automatically applies late fee on public new-applicant and continuing enrollments in legacy runtime', function (): void {
    Feature::for(null)->deactivate(DynamicEnrollmentPolicies::class);
    Feature::flushCache();

    $department = Department::factory()->create(['school_id' => $this->school->id, 'code' => 'CS']);
    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'department_id' => $department->id,
        'lec_per_unit' => 500,
        'lab_per_unit' => 0,
        'miscelaneous' => 1000,
        'is_active' => true,
    ]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);

    EnrollmentPeriod::query()->create([
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'regular_starts_at' => now()->subDays(10),
        'regular_ends_at' => now()->subDays(2),
        'late_starts_at' => now()->subDays(2),
        'late_ends_at' => now()->addDays(5),
        'auto_apply_late_fee' => true,
        'late_fee_amount' => 350.00,
        'late_fee_label' => 'Late Enrollment Surcharge',
        'enforce_windows' => true,
    ]);

    $this->post(route('enrollment.store'), publicApplicantPayload($course, ['department' => 'CS']))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    $applicant = Student::query()->where('email', 'hana.sato@example.com')->firstOrFail();
    $applicantEnrollment = StudentEnrollment::query()->where('student_id', $applicant->id)->firstOrFail();
    $applicantFee = AdditionalFee::query()->where('enrollment_id', $applicantEnrollment->id)->firstOrFail();
    $applicantTuition = StudentTuition::query()->where('enrollment_id', $applicantEnrollment->id)->firstOrFail();

    expect($applicantFee->fee_name)->toBe('Late Enrollment Surcharge')
        ->and((float) $applicantFee->amount)->toBe(350.0)
        ->and((float) $applicantTuition->overall_tuition)->toBe(2850.0);

    $returning = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'student_type' => StudentType::College,
        'email' => 'late.continuing@example.com',
        'student_id' => '20260002',
    ]);

    $this->post(route('enrollment.continuing.store'), [
        'email' => $returning->email,
        'student_id' => (string) $returning->student_id,
        'proof_token' => issuePublicContinuingProof($this, $returning),
        'academic_year' => 1,
        'semester' => 1,
        'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
        'consent' => true,
    ])->assertRedirect(route('enrollment.create'))->assertSessionHas('flash.success');

    $continuingEnrollment = StudentEnrollment::query()->where('student_id', $returning->id)->firstOrFail();
    $continuingFee = AdditionalFee::query()->where('enrollment_id', $continuingEnrollment->id)->firstOrFail();
    $continuingTuition = StudentTuition::query()->where('enrollment_id', $continuingEnrollment->id)->firstOrFail();

    expect($continuingFee->fee_name)->toBe('Late Enrollment Surcharge')
        ->and((float) $continuingFee->amount)->toBe(350.0)
        ->and((float) $continuingTuition->overall_tuition)->toBe(2850.0);
});

it('applies late fee under dynamic enrollment policies and isolates windows per school', function (): void {
    $actor = User::factory()->create();
    $otherSchool = School::factory()->create(['name' => 'Closed School']);
    EnrollmentPeriod::query()->create([
        'school_id' => $otherSchool->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'enforce_windows' => true,
        'is_manually_closed' => true,
    ]);
    EnrollmentPeriod::query()->create([
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'regular_starts_at' => now()->subDays(10),
        'regular_ends_at' => now()->subDay(),
        'late_starts_at' => now()->subDay(),
        'late_ends_at' => now()->addDays(4),
        'auto_apply_late_fee' => true,
        'late_fee_amount' => 500.00,
        'late_fee_label' => 'Late Policy Fee',
        'enforce_windows' => true,
    ]);

    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'lec_per_unit' => 500,
        'lab_per_unit' => 0,
        'miscelaneous' => 1000,
        'is_active' => true,
    ]);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'academic_year' => 1, 'semester' => 1, 'lecture' => 3, 'laboratory' => 0]);

    $manager = app(EnrollmentPolicyManager::class);
    $policy = $manager->create([
        'name' => 'Public late fee policy',
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'configuration' => EnrollmentPolicyPreset::standard(),
    ], $actor);
    $manager->publish($policy, $policy->versions()->firstOrFail(), $actor);

    Feature::activate(DynamicEnrollmentPolicies::class);
    Feature::flushCache();

    // Ensure closed school period does not affect this open school's continuing student
    app(TenantContext::class)->setCurrentSchool($this->school);

    $returning = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'student_type' => StudentType::College,
        'email' => 'policy.late@example.com',
        'student_id' => '20260003',
    ]);

    $this->from(route('enrollment.create'))->post(route('enrollment.continuing.store'), [
        'email' => $returning->email,
        'student_id' => (string) $returning->student_id,
        'proof_token' => issuePublicContinuingProof($this, $returning),
        'academic_year' => 1,
        'semester' => 1,
        'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
        'consent' => true,
    ])->assertRedirect(route('enrollment.create'))->assertSessionHas('flash.success');

    $enrollment = StudentEnrollment::query()->where('student_id', $returning->id)->firstOrFail();
    $fee = AdditionalFee::query()->where('enrollment_id', $enrollment->id)->firstOrFail();
    $tuition = StudentTuition::query()->where('enrollment_id', $enrollment->id)->firstOrFail();

    expect($enrollment->workflow_runtime)->toBe(StudentEnrollment::WorkflowRuntimePolicyV1)
        ->and($fee->fee_name)->toBe('Late Policy Fee')
        ->and((float) $fee->amount)->toBe(500.0)
        ->and((float) $tuition->overall_tuition)->toBe(3000.0);

    // Also verify new applicant for this open school succeeds even when TenantContext points to the closed school
    app(TenantContext::class)->setCurrentSchool($otherSchool);
    $department = Department::factory()->create(['school_id' => $this->school->id, 'code' => 'EN']);
    $course->update(['department_id' => $department->id]);
    $this->post(route('enrollment.store'), publicApplicantPayload($course, [
        'email' => 'open.school@example.com',
        'first_name' => 'Ren',
        'last_name' => 'Kato',
        'department' => 'EN',
    ]))->assertRedirect(route('enrollment.create'))->assertSessionHas('flash.success');
});
