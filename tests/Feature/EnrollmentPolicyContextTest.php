<?php

declare(strict_types=1);

use App\Enrollment\EnrollmentPolicyManager;
use App\Enrollment\EnrollmentPolicyPreset;
use App\Features\DynamicEnrollmentPolicies;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use Laravel\Pennant\Feature;

it('returns only the safe server-resolved enrollment requirements for the public form', function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2035-08-01',
        'school_ending_date' => '2036-05-31',
        'semester' => 1,
    ]);
    $school = School::factory()->create();
    $course = Course::factory()->create(['school_id' => $school->id]);
    $query = [
        'student_type' => 'college',
        'course_id' => $course->id,
        'academic_year' => 1,
    ];

    $this->getJson(route('enrollment.policy-context.show', $query))
        ->assertOk()
        ->assertJsonPath('runtime', 'legacy')
        ->assertJsonMissingPath('configuration');

    $author = User::factory()->create();
    $configuration = EnrollmentPolicyPreset::standard();
    $configuration['requirements'] = [[
        'key' => 'form_138',
        'label' => 'Form 138',
        'description' => 'Upload a clear copy of every page.',
        'required' => true,
        'enforcement_step' => 'academic_verified',
    ]];
    $configuration['rules'][] = [
        'key' => 'minimum_payment',
        'handler' => 'billing.minimum_payment',
        'configuration' => ['type' => 'fixed', 'value' => 500],
    ];
    $manager = app(EnrollmentPolicyManager::class);
    $policy = $manager->create([
        'name' => 'Public requirements',
        'school_id' => $school->id,
        'configuration' => $configuration,
    ], $author);
    $manager->publish($policy, $policy->versions->first(), $author);
    Feature::activate(DynamicEnrollmentPolicies::class);

    $this->getJson(route('enrollment.policy-context.show', $query))
        ->assertOk()
        ->assertJsonPath('runtime', 'policy_v1')
        ->assertJsonPath('requirements.0.key', 'form_138')
        ->assertJsonPath('requirements.0.enforcement_step', 'academic_verified')
        ->assertJsonPath('eligibility.passed', true)
        ->assertJsonMissingPath('configuration')
        ->assertJsonMissingPath('rules')
        ->assertJsonMissingPath('workflow');
});

it('ignores a signed-in user personal term preference and uses the system default term across preview, document validation, and snapshot creation', function (): void {
    Illuminate\Support\Facades\Storage::fake('private');

    GeneralSetting::factory()->create([
        'school_starting_date' => '2035-08-01',
        'school_ending_date' => '2036-05-31',
        'semester' => 1,
    ]);

    $school = School::factory()->create(['name' => 'Term Isolation School']);
    app(App\Services\TenantContext::class)->setCurrentSchool($school);
    app(App\Services\StudentConfigurationService::class)->update(
        App\Services\StudentConfigurationService::defaults(legacy: true),
        $school->id,
    );

    $department = App\Models\Department::factory()->create(['school_id' => $school->id, 'code' => 'TESDA']);
    $course = Course::factory()->create([
        'school_id' => $school->id,
        'department_id' => $department->id,
        'department' => 'TESDA',
        'curriculum_kind' => 'tesda_qualification',
        'is_active' => true,
        'miscelaneous' => 3500,
    ]);

    $author = User::factory()->create(['school_id' => $school->id]);
    $manager = app(EnrollmentPolicyManager::class);

    // System term policy: 2035 - 2036, Semester 1 -> requires system_term_doc
    $systemConfig = EnrollmentPolicyPreset::standard();
    $systemConfig['requirements'] = [[
        'key' => 'system_term_doc',
        'label' => 'System Term Certificate',
        'required' => true,
        'enforcement_step' => 'submitted',
    ]];
    $systemPolicy = $manager->create([
        'name' => 'System Term 2035-2036 Sem 1 Policy',
        'school_id' => $school->id,
        'school_year' => '2035 - 2036',
        'semester' => 1,
        'channel' => 'public',
        'configuration' => $systemConfig,
    ], $author);
    $systemVersion = $systemPolicy->versions->first();
    $manager->publish($systemPolicy, $systemVersion, $author);

    // Personal term policy: 2036 - 2037, Semester 2 -> requires personal_term_doc
    $personalConfig = EnrollmentPolicyPreset::standard();
    $personalConfig['requirements'] = [[
        'key' => 'personal_term_doc',
        'label' => 'Personal Term Certificate',
        'required' => true,
        'enforcement_step' => 'submitted',
    ]];
    $personalPolicy = $manager->create([
        'name' => 'Personal Term 2036-2037 Sem 2 Policy',
        'school_id' => $school->id,
        'school_year' => '2036 - 2037',
        'semester' => 2,
        'channel' => 'public',
        'configuration' => $personalConfig,
    ], $author);
    $manager->publish($personalPolicy, $personalPolicy->versions->first(), $author);

    Feature::activate(DynamicEnrollmentPolicies::class);

    // Signed-in staff member whose personal term preference differs from system default
    $staff = User::factory()->create(['role' => 'admin', 'school_id' => $school->id]);
    Feature::for(null)->activate(App\Features\Toggles\OnlineTesdaEnrollment::class);
    Feature::for($staff)->activate(App\Features\Toggles\OnlineTesdaEnrollment::class);
    App\Models\UserSetting::query()->create([
        'user_id' => $staff->id,
        'school_year_start' => 2036,
        'semester' => 2,
    ]);

    $query = [
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'academic_year' => 1,
    ];

    // 1. Signed-in staff preview must resolve system term (2035 - 2036, Sem 1), NOT personal term
    $this->actingAs($staff)
        ->getJson(route('enrollment.policy-context.show', $query))
        ->assertOk()
        ->assertJsonPath('runtime', 'policy_v1')
        ->assertJsonPath('term.school_year', '2035 - 2036')
        ->assertJsonPath('term.semester', 1)
        ->assertJsonPath('requirements.0.key', 'system_term_doc');

    $baseSubmission = [
        'first_name' => 'StaffTested',
        'last_name' => 'Applicant',
        'email' => 'staff.tested@example.com',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2002-05-10',
        'gender' => 'female',
        'nationality' => 'Filipino',
        'address' => '123 System Term St',
        'academic_year' => 1,
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'emergency_contact_name' => 'Jane Doe',
            'emergency_contact_phone' => '09987654321',
        ],
        'parents' => [
            'guardian_name' => 'Jane Doe',
            'guardian_relationship' => 'Mother',
            'guardian_contact' => '09987654321',
        ],
        'consent' => true,
    ];

    // 2. Submitting personal-term document type is rejected under system term policy
    $this->actingAs($staff)
        ->post(route('enrollment.store'), [
            ...$baseSubmission,
            'documents' => [
                [
                    'type' => 'personal_term_doc',
                    'file' => Illuminate\Http\UploadedFile::fake()->create('personal.pdf', 50, 'application/pdf'),
                ],
            ],
        ])
        ->assertSessionHasErrors('documents');

    // 3. Submitting system-term document type succeeds and pins the system-term policy snapshot
    $this->actingAs($staff)
        ->post(route('enrollment.store'), [
            ...$baseSubmission,
            'documents' => [
                [
                    'type' => 'system_term_doc',
                    'file' => Illuminate\Http\UploadedFile::fake()->create('system.pdf', 50, 'application/pdf'),
                ],
            ],
        ])
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHasNoErrors();

    $student = App\Models\Student::withoutSchoolScope()->where('email', 'staff.tested@example.com')->firstOrFail();
    $enrollment = App\Models\StudentEnrollment::withoutSchoolScope()
        ->with('policySnapshot')
        ->where('student_id', $student->id)
        ->firstOrFail();

    expect($enrollment->school_year)->toBe('2035 - 2036')
        ->and((int) $enrollment->semester)->toBe(1)
        ->and($enrollment->policySnapshot)->not->toBeNull()
        ->and(collect($enrollment->policySnapshot->configuration['requirements'] ?? [])->pluck('key')->all())
        ->toContain('system_term_doc')
        ->not->toContain('personal_term_doc');

    // 4. Guest user gets the exact same preview, validation, and pinned snapshot
    auth()->logout();

    $this->getJson(route('enrollment.policy-context.show', $query))
        ->assertOk()
        ->assertJsonPath('term.school_year', '2035 - 2036')
        ->assertJsonPath('term.semester', 1)
        ->assertJsonPath('requirements.0.key', 'system_term_doc');

    $this->post(route('enrollment.store'), [
        ...$baseSubmission,
        'first_name' => 'GuestTested',
        'email' => 'guest.tested@example.com',
        'documents' => [
            [
                'type' => 'system_term_doc',
                'file' => Illuminate\Http\UploadedFile::fake()->create('guest-system.pdf', 50, 'application/pdf'),
            ],
        ],
    ])
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHasNoErrors();

    $guestStudent = App\Models\Student::withoutSchoolScope()->where('email', 'guest.tested@example.com')->firstOrFail();
    $guestEnrollment = App\Models\StudentEnrollment::withoutSchoolScope()
        ->with('policySnapshot')
        ->where('student_id', $guestStudent->id)
        ->firstOrFail();

    expect($guestEnrollment->school_year)->toBe('2035 - 2036')
        ->and((int) $guestEnrollment->semester)->toBe(1)
        ->and($guestEnrollment->enrollment_policy_snapshot_id)->toBe($enrollment->enrollment_policy_snapshot_id);
});

it('aligns effective year level and department-derived school across preview, validation, and enrollment creation', function (): void {
    Illuminate\Support\Facades\Storage::fake('private');

    GeneralSetting::factory()->create([
        'school_starting_date' => '2035-08-01',
        'school_ending_date' => '2036-05-31',
        'semester' => 1,
        'more_configs' => [
            'enrollment_pipeline' => [
                'automation' => [
                    'default_new_applicant_to_first_year' => true,
                ],
            ],
        ],
    ]);

    $school = School::factory()->create(['name' => 'Dept School']);
    app(App\Services\TenantContext::class)->setCurrentSchool($school);
    app(App\Services\StudentConfigurationService::class)->update(
        App\Services\StudentConfigurationService::defaults(legacy: true),
        $school->id,
    );

    $department = App\Models\Department::factory()->create(['school_id' => $school->id, 'code' => 'TESDA']);
    // Course has null school_id, inheriting school from department
    $course = Course::factory()->create([
        'school_id' => null,
        'department_id' => $department->id,
        'department' => 'TESDA',
        'curriculum_kind' => 'tesda_qualification',
        'is_active' => true,
        'miscelaneous' => 3500,
    ]);

    $author = User::factory()->create(['school_id' => $school->id]);
    $manager = app(EnrollmentPolicyManager::class);

    $yearConfig = EnrollmentPolicyPreset::standard();
    $yearConfig['requirements'] = [[
        'key' => 'freshman_doc',
        'label' => 'Freshman Credential',
        'required' => true,
        'enforcement_step' => 'submitted',
    ]];
    $policy = $manager->create([
        'name' => 'Dept School Policy',
        'school_id' => $school->id,
        'school_year' => '2035 - 2036',
        'semester' => 1,
        'configuration' => $yearConfig,
    ], $author);
    $manager->publish($policy, $policy->versions->first(), $author);

    Feature::activate(DynamicEnrollmentPolicies::class);

    // Even when submitting academic_year=3, default_new_applicant_to_first_year=true resolves year_level=1 consistently
    $this->getJson(route('enrollment.policy-context.show', [
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'academic_year' => 3,
    ]))
        ->assertOk()
        ->assertJsonPath('term.year_level', 1)
        ->assertJsonPath('requirements.0.key', 'freshman_doc');

    $this->post(route('enrollment.store'), [
        'first_name' => 'YearAlign',
        'last_name' => 'Applicant',
        'email' => 'year.align@example.com',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2002-09-01',
        'gender' => 'male',
        'nationality' => 'Filipino',
        'address' => '789 Year St',
        'academic_year' => 3,
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'emergency_contact_name' => 'Jane Doe',
            'emergency_contact_phone' => '09987654321',
        ],
        'parents' => [
            'guardian_name' => 'Jane Doe',
            'guardian_relationship' => 'Mother',
            'guardian_contact' => '09987654321',
        ],
        'documents' => [
            [
                'type' => 'freshman_doc',
                'file' => Illuminate\Http\UploadedFile::fake()->create('freshman.pdf', 50, 'application/pdf'),
            ],
        ],
        'consent' => true,
    ])
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHasNoErrors();

    $student = App\Models\Student::withoutSchoolScope()->where('email', 'year.align@example.com')->firstOrFail();
    $enrollment = App\Models\StudentEnrollment::withoutSchoolScope()
        ->with('policySnapshot')
        ->where('student_id', $student->id)
        ->firstOrFail();

    expect((int) $enrollment->academic_year)->toBe(1)
        ->and((int) $enrollment->school_id)->toBe($school->id)
        ->and(collect($enrollment->policySnapshot->configuration['requirements'] ?? [])->pluck('key')->all())
        ->toContain('freshman_doc');
});
