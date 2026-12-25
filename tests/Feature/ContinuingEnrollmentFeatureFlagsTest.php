<?php

declare(strict_types=1);

use App\Enums\StudentType;
use App\Features\DynamicEnrollmentPolicies;
use App\Features\Toggles\OnlineCollegeEnrollment;
use App\Features\Toggles\OnlineTesdaEnrollment;
use App\Models\Course;
use App\Models\EnrollmentConsentRecord;
use App\Models\EnrollmentWorkflowEvent;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Services\FeatureAccessService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;

function setOnlineEnrollmentFlags(bool $collegeEnabled, bool $tesdaEnabled, string $mode = 'enforced'): void
{
    DB::table('feature_definitions')
        ->where('key', 'online-college-enrollment')
        ->update(['mode' => $mode, 'enabled' => $collegeEnabled]);
    DB::table('feature_definitions')
        ->where('key', 'online-tesda-enrollment')
        ->update(['mode' => $mode, 'enabled' => $tesdaEnabled]);

    if ($mode === 'legacy') {
        $collegeEnabled
            ? Feature::for(null)->activate(OnlineCollegeEnrollment::class)
            : Feature::for(null)->deactivate(OnlineCollegeEnrollment::class);
        $tesdaEnabled
            ? Feature::for(null)->activate(OnlineTesdaEnrollment::class)
            : Feature::for(null)->deactivate(OnlineTesdaEnrollment::class);
    }

    app(FeatureAccessService::class)->reset();
    Feature::flushCache();
}

beforeEach(function (): void {
    setOnlineEnrollmentFlags(true, true);

    $this->school = School::factory()->create(['is_active' => true]);

    GeneralSetting::factory()->create([
        'school_id' => $this->school->id,
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);

    $this->collegeCourse = Course::factory()->create([
        'school_id' => $this->school->id,
        'curriculum_kind' => 'program',
        'lec_per_unit' => 500,
        'lab_per_unit' => 800,
        'miscelaneous' => 1000,
    ]);
    $this->collegeSubject = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->collegeCourse->id,
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 2,
        'semester' => 1,
    ]);
    $this->collegeStudent = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->collegeCourse->id,
        'student_type' => StudentType::College,
        'email' => 'college.continuing@example.com',
        'student_id' => 209961,
        'academic_year' => 1,
    ]);

    $this->tesdaCourse = Course::factory()->create([
        'school_id' => $this->school->id,
        'curriculum_kind' => 'tesda_qualification',
        'lec_per_unit' => 400,
        'lab_per_unit' => 600,
        'miscelaneous' => 500,
    ]);
    $this->tesdaSubject = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->tesdaCourse->id,
        'lecture' => 2,
        'laboratory' => 1,
        'academic_year' => 1,
        'semester' => 1,
    ]);
    $this->tesdaStudent = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->tesdaCourse->id,
        'student_type' => StudentType::TESDA,
        'email' => 'tesda.continuing@example.com',
        'student_id' => 209962,
        'academic_year' => 1,
    ]);
});

function continuingFeaturePayload(Student $student, Subject $subject, array $overrides = []): array
{
    $proofToken = app(App\Services\Enrollment\EnrollmentIdentityProofService::class)->issueActionProof(
        action: App\Services\Enrollment\EnrollmentIdentityProofService::ACTION_CONTINUING_SUBMIT,
        student: $student,
        email: (string) $student->email,
        studentNumber: (string) $student->student_id,
    );

    return [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $proofToken,
        'academic_year' => 2,
        'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
        'consent' => true,
        ...$overrides,
    ];
}

it('blocks college continuing enrollment when only TESDA is enabled and ignores client type or school overrides', function (bool $policyMode): void {
    if ($policyMode) {
        Feature::activate(DynamicEnrollmentPolicies::class);
    } else {
        Feature::deactivate(DynamicEnrollmentPolicies::class);
    }

    $otherSchool = School::factory()->create(['is_active' => true]);
    setOnlineEnrollmentFlags(collegeEnabled: false, tesdaEnabled: true);

    $this->post(
        route('enrollment.continuing.store').'?school='.$otherSchool->id,
        continuingFeaturePayload($this->collegeStudent, $this->collegeSubject, [
            'student_type' => 'tesda',
            'school_id' => $otherSchool->id,
            'school' => $otherSchool->id,
        ]),
    )->assertRedirect();

    expect((string) session('flash.error'))->toContain('College online enrollment is currently unavailable')
        ->and(StudentEnrollment::withoutSchoolScope()->count())->toBe(0)
        ->and(SubjectEnrollment::withoutSchoolScope()->count())->toBe(0)
        ->and(StudentTuition::withoutGlobalScopes()->count())->toBe(0)
        ->and(EnrollmentConsentRecord::query()->count())->toBe(0)
        ->and(EnrollmentWorkflowEvent::query()->count())->toBe(0)
        ->and(app(TenantContext::class)->getCurrentSchoolId())->toBeNull();

    // TESDA student still succeeds when only TESDA is enabled.
    $this->post(
        route('enrollment.continuing.store'),
        continuingFeaturePayload($this->tesdaStudent, $this->tesdaSubject),
    )->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    expect(StudentEnrollment::withoutSchoolScope()->where('student_id', $this->tesdaStudent->id)->count())->toBe(1);
})->with([
    'legacy workflow' => [false],
    'policy workflow' => [true],
]);

it('blocks TESDA continuing enrollment when only college is enabled and ignores client type overrides', function (bool $policyMode): void {
    if ($policyMode) {
        Feature::activate(DynamicEnrollmentPolicies::class);
    } else {
        Feature::deactivate(DynamicEnrollmentPolicies::class);
    }

    setOnlineEnrollmentFlags(collegeEnabled: true, tesdaEnabled: false);

    $this->post(
        route('enrollment.continuing.store'),
        continuingFeaturePayload($this->tesdaStudent, $this->tesdaSubject, [
            'student_type' => 'college',
        ]),
    )->assertRedirect();

    expect((string) session('flash.error'))->toContain('TESDA online enrollment is currently unavailable')
        ->and(StudentEnrollment::withoutSchoolScope()->count())->toBe(0)
        ->and(StudentTuition::withoutGlobalScopes()->count())->toBe(0);

    // College student still succeeds when only college is enabled.
    $this->post(
        route('enrollment.continuing.store'),
        continuingFeaturePayload($this->collegeStudent, $this->collegeSubject),
    )->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    expect(StudentEnrollment::withoutSchoolScope()->where('student_id', $this->collegeStudent->id)->count())->toBe(1);
})->with([
    'legacy workflow' => [false],
    'policy workflow' => [true],
]);

it('enforces per-type flags in legacy pennant mode as well', function (): void {
    setOnlineEnrollmentFlags(collegeEnabled: false, tesdaEnabled: true, mode: 'legacy');

    $this->post(
        route('enrollment.continuing.store'),
        continuingFeaturePayload($this->collegeStudent, $this->collegeSubject),
    )->assertRedirect();

    expect((string) session('flash.error'))->toContain('College online enrollment is currently unavailable')
        ->and(StudentEnrollment::withoutSchoolScope()->count())->toBe(0);

    $this->post(
        route('enrollment.continuing.store'),
        continuingFeaturePayload($this->tesdaStudent, $this->tesdaSubject),
    )->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');
});

it('blocks both college and TESDA continuing enrollment when both flags are disabled', function (bool $policyMode): void {
    if ($policyMode) {
        Feature::activate(DynamicEnrollmentPolicies::class);
    } else {
        Feature::deactivate(DynamicEnrollmentPolicies::class);
    }

    setOnlineEnrollmentFlags(collegeEnabled: false, tesdaEnabled: false);

    $this->post(
        route('enrollment.continuing.store'),
        continuingFeaturePayload($this->collegeStudent, $this->collegeSubject),
    )->assertRedirect();
    expect((string) session('flash.error'))->toContain('Online enrollment is currently unavailable');

    $this->post(
        route('enrollment.continuing.store'),
        continuingFeaturePayload($this->tesdaStudent, $this->tesdaSubject),
    )->assertRedirect();
    expect((string) session('flash.error'))->toContain('Online enrollment is currently unavailable');

    expect(StudentEnrollment::withoutSchoolScope()->count())->toBe(0);
})->with([
    'legacy workflow' => [false],
    'policy workflow' => [true],
]);

it('allows both college and TESDA continuing enrollment when both flags are enabled', function (bool $policyMode): void {
    if ($policyMode) {
        Feature::activate(DynamicEnrollmentPolicies::class);
    } else {
        Feature::deactivate(DynamicEnrollmentPolicies::class);
    }

    setOnlineEnrollmentFlags(collegeEnabled: true, tesdaEnabled: true);

    $this->post(
        route('enrollment.continuing.store'),
        continuingFeaturePayload($this->collegeStudent, $this->collegeSubject),
    )->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    $this->post(
        route('enrollment.continuing.store'),
        continuingFeaturePayload($this->tesdaStudent, $this->tesdaSubject),
    )->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    expect(StudentEnrollment::withoutSchoolScope()->count())->toBe(2);
})->with([
    'legacy workflow' => [false],
    'policy workflow' => [true],
]);
