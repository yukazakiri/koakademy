<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Features\DynamicEnrollmentPolicies;
use App\Models\Course;
use App\Models\EnrollmentConsentRecord;
use App\Models\EnrollmentWorkflowEvent;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\TenantContext;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    $this->school = School::factory()->create(['is_active' => true]);

    GeneralSetting::factory()->create([
        'school_id' => $this->school->id,
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
        'more_configs' => [
            'enrollment_pipeline' => [
                'steps' => [
                    [
                        'key' => 'pending',
                        'status' => 'Pending',
                        'label' => 'Pending',
                        'color' => 'amber',
                        'allowed_roles' => ['student'],
                        'action_type' => 'standard',
                    ],
                    [
                        'key' => 'cashier_verification',
                        'status' => 'Verified By Cashier',
                        'label' => 'Enrolled',
                        'color' => 'green',
                        'allowed_roles' => ['cashier'],
                        'action_type' => 'cashier_verification',
                    ],
                ],
                'entry_step_key' => 'pending',
                'completion_step_key' => 'cashier_verification',
            ],
        ],
    ]);

    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);

    $this->course = Course::factory()->create([
        'school_id' => $this->school->id,
        'lec_per_unit' => 500,
        'lab_per_unit' => 800,
        'miscelaneous' => 1000,
    ]);

    $this->subject = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->course->id,
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 2,
        'semester' => 1,
    ]);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->course->id,
        'email' => 'hold.student@example.com',
        'student_id' => 209950,
        'academic_year' => 1,
        'privacy_consent_at' => null,
    ]);
});

function continuingPayload(Subject $subject, array $overrides = []): array
{
    $student = Student::withoutSchoolScope()->where('email', 'hold.student@example.com')->firstOrFail();
    $proofToken = app(App\Services\Enrollment\EnrollmentIdentityProofService::class)->issueActionProof(
        action: App\Services\Enrollment\EnrollmentIdentityProofService::ACTION_CONTINUING_SUBMIT,
        student: $student,
        email: (string) $student->email,
        studentNumber: (string) $student->student_id,
    );

    return [
        'email' => 'hold.student@example.com',
        'student_id' => '209950',
        'proof_token' => $proofToken,
        'academic_year' => 2,
        'subjects' => [
            [
                'subject_id' => $subject->id,
                'is_modular' => false,
            ],
        ],
        'consent' => true,
        ...$overrides,
    ];
}

function createHold(Student $student, User $placedBy, array $overrides = []): StudentHold
{
    return StudentHold::withoutSchoolScope()->create([
        'school_id' => $student->school_id,
        'student_id' => $student->id,
        'office' => 'accounting',
        'hold_type' => 'balance',
        'severity' => StudentHold::SeverityBlocking,
        'title' => 'Unpaid Prior Term Tuition',
        'reason' => 'Confidential ledger balance of PHP 18,500.00.',
        'blocks_enrollment' => true,
        'blocks_add_drop' => false,
        'blocks_grade_release' => false,
        'status' => StudentHold::StatusActive,
        'placed_by' => $placedBy->id,
        'placed_at' => now(),
        ...$overrides,
    ]);
}

it('blocks public continuing enrollment on active blocking holds without disclosing details or creating records', function (bool $policyMode): void {
    if ($policyMode) {
        Feature::activate(DynamicEnrollmentPolicies::class);
    } else {
        Feature::deactivate(DynamicEnrollmentPolicies::class);
    }

    $hold = createHold($this->student, $this->admin);

    $response = $this->post(route('enrollment.continuing.store'), continuingPayload($this->subject));

    $response->assertRedirect();
    $error = (string) session('flash.error');
    expect($error)->toContain('active clearance/account hold')
        ->and($error)->not->toContain('Unpaid Prior Term Tuition')
        ->and($error)->not->toContain('Confidential ledger balance')
        ->and($error)->not->toContain('accounting')
        ->and($error)->not->toContain('Accounting');

    expect(StudentEnrollment::withoutSchoolScope()->count())->toBe(0)
        ->and(SubjectEnrollment::withoutSchoolScope()->count())->toBe(0)
        ->and(StudentTuition::withoutGlobalScopes()->count())->toBe(0)
        ->and(EnrollmentConsentRecord::query()->count())->toBe(0)
        ->and(EnrollmentWorkflowEvent::query()->count())->toBe(0)
        ->and($this->admin->notifications()->count())->toBe(0)
        ->and($this->student->fresh()->privacy_consent_at)->toBeNull()
        ->and($hold->fresh()->status)->toBe(StudentHold::StatusActive);
})->with([
    'legacy workflow' => [false],
    'policy workflow' => [true],
]);

it('blocks public continuing enrollment even when override parameters are supplied by an authenticated admin', function (): void {
    $hold = createHold($this->student, $this->admin);
    Feature::for($this->admin)->activate(App\Features\Toggles\OnlineCollegeEnrollment::class);

    $response = $this->actingAs($this->admin)->post(
        route('enrollment.continuing.store'),
        continuingPayload($this->subject, [
            'override_holds' => true,
            'override_holds_reason' => 'Attempted bypass via public endpoint',
        ]),
    );

    $response->assertForbidden();
    expect(StudentEnrollment::withoutSchoolScope()->count())->toBe(0)
        ->and($hold->fresh()->status)->toBe(StudentHold::StatusActive)
        ->and($hold->fresh()->overridden_by)->toBeNull();
});

it('still blocks public continuing enrollment when an active blocking hold has a null school_id under tenant context', function (): void {
    $hold = createHold($this->student, $this->admin, [
        'school_id' => null,
    ]);

    app(TenantContext::class)->setCurrentSchool($this->school);

    $response = $this->post(route('enrollment.continuing.store'), continuingPayload($this->subject));

    $response->assertRedirect();
    expect((string) session('flash.error'))->toContain('active clearance/account hold')
        ->and(StudentEnrollment::withoutSchoolScope()->count())->toBe(0)
        ->and($hold->fresh()->status)->toBe(StudentHold::StatusActive);
});

it('allows public continuing enrollment for expired, released, warning, and non-enrollment-blocking holds', function (string $scenario): void {
    match ($scenario) {
        'expired' => createHold($this->student, $this->admin, [
            'expires_at' => now()->subMinute(),
        ]),
        'released' => createHold($this->student, $this->admin, [
            'status' => StudentHold::StatusReleased,
            'released_by' => $this->admin->id,
            'released_at' => now()->subMinute(),
        ]),
        'warning' => createHold($this->student, $this->admin, [
            'severity' => StudentHold::SeverityWarning,
        ]),
        'non_enrollment' => createHold($this->student, $this->admin, [
            'blocks_enrollment' => false,
            'blocks_grade_release' => true,
        ]),
    };

    $response = $this->post(route('enrollment.continuing.store'), continuingPayload($this->subject));

    $response->assertRedirect(route('enrollment.create'));
    $response->assertSessionHas('flash.success');
    expect(StudentEnrollment::withoutSchoolScope()->where('student_id', $this->student->id)->count())->toBe(1);
})->with([
    'expired',
    'released',
    'warning',
    'non_enrollment',
]);

it('preserves audited staff override workflow for active blocking holds in legacy and policy workflows', function (bool $policyMode): void {
    if ($policyMode) {
        Feature::activate(DynamicEnrollmentPolicies::class);
    } else {
        Feature::deactivate(DynamicEnrollmentPolicies::class);
    }

    $hold = createHold($this->student, $this->admin, [
        'school_id' => null,
    ]);

    $payload = [
        'student_id' => $this->student->id,
        'semester' => 1,
        'academic_year' => 2,
        'subjects' => [[
            'subject_id' => $this->subject->id,
            'class_id' => null,
            'is_modular' => false,
            'exclude_from_tuition' => false,
            'lecture_fee' => 1500,
            'laboratory_fee' => 0,
            'enrolled_lecture_units' => 3,
            'enrolled_laboratory_units' => 0,
        ]],
        'discount' => 0,
        'miscellaneous_fee' => 1000,
        'downpayment' => 0,
    ];

    $this->actingAs($this->admin)
        ->post(portalUrlForAdministrators('/administrators/enrollments'), $payload)
        ->assertRedirect();

    expect(StudentEnrollment::withoutSchoolScope()->count())->toBe(0)
        ->and($hold->fresh()->status)->toBe(StudentHold::StatusActive);

    $this->actingAs($this->admin)
        ->post(portalUrlForAdministrators('/administrators/enrollments'), [
            ...$payload,
            'override_holds' => true,
            'override_holds_reason' => 'Approved promissory note #PN-2026-104',
        ])
        ->assertRedirect();

    expect(StudentEnrollment::withoutSchoolScope()->count())->toBe(1)
        ->and($hold->fresh()->status)->toBe(StudentHold::StatusOverridden)
        ->and($hold->fresh()->overridden_by)->toBe($this->admin->id)
        ->and($hold->fresh()->override_reason)->toBe('Approved promissory note #PN-2026-104');
})->with([
    'legacy workflow' => [false],
    'policy workflow' => [true],
]);
