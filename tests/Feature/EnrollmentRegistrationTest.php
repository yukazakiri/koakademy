<?php

declare(strict_types=1);

use App\Enrollment\EnrollmentPolicyManager;
use App\Enrollment\EnrollmentPolicyPreset;
use App\Enums\StudentStatus;
use App\Enums\StudentType;
use App\Features\DynamicEnrollmentPolicies;
use App\Features\Toggles\OnlineCollegeEnrollment;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Department;
use App\Models\EnrollmentWorkflowEvent;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;

beforeEach(function () {
    app(App\Services\StudentConfigurationService::class)->update(App\Services\StudentConfigurationService::defaults(legacy: true));
    $school = School::factory()->create(['name' => 'KoAkademy']);
    app(App\Services\StudentConfigurationService::class)->update(App\Services\StudentConfigurationService::defaults(legacy: true), $school->id);
    app(App\Services\TenantContext::class)->setCurrentSchool($school);
});

it('can view enrollment page', function () {
    $response = $this->get(route('enrollment.create'));
    $response->assertStatus(200)
        ->assertInertia(fn (Assert $page) => $page->where('school_name', 'KoAkademy'));
});

it('lists metadata-based TESDA qualifications without a TESDA department', function (): void {
    $course = Course::factory()->create([
        'code' => 'CSS-NC2',
        'title' => 'Computer System Servicing NC II',
        'department_id' => null,
        'curriculum_kind' => 'tesda_qualification',
        'qualification_level' => 'NC II',
        'duration_hours' => 280,
        'is_active' => true,
    ]);

    $this->get(route('enrollment.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('courses', fn ($courses): bool => collect($courses)->contains(fn (array $item): bool => $item['id'] === $course->id
                && $item['curriculum_kind'] === 'tesda_qualification'
                && $item['qualification_level'] === 'NC II'))
        );
});

it('exposes TESDA diploma metadata to public enrollment choices', function (): void {
    $course = Course::factory()->create([
        'code' => 'DCA-DIP',
        'title' => 'Diploma in Culinary Arts',
        'department_id' => null,
        'curriculum_kind' => 'tesda_qualification',
        'tesda_program_type' => 'diploma',
        'qualification_level' => 'Diploma',
        'duration_hours' => 1200,
        'duration_years' => 1,
        'internship_hours' => 600,
        'bundled_qualifications' => ['Cookery NC II', 'Bread & Pastry Production NC II'],
        'advanced_topics' => 'Advanced culinary techniques.',
        'is_active' => true,
    ]);

    $this->get(route('enrollment.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('courses', fn ($courses): bool => collect($courses)->contains(fn (array $item): bool => $item['id'] === $course->id
                && $item['tesda_program_type'] === 'diploma'
                && $item['duration_hours'] === 1200
                && $item['internship_hours'] === 600
                && $item['bundled_qualifications'] === ['Cookery NC II', 'Bread & Pastry Production NC II']))
        );
});

it('uses the configured school name on the enrollment privacy notice', function () {
    School::factory()->inactive()->create(['name' => 'Archived School']);
    $school = School::factory()->create(['name' => 'KoAkademy Main Campus', 'is_active' => true]);
    app(App\Services\TenantContext::class)->setCurrentSchool(null);
    app(App\Services\TenantContext::class)->setCurrentSchool($school);

    $this->get(route('enrollment.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('school_name', 'KoAkademy Main Campus'));
});

it('allows tesda student registration', function () {
    // Create a TESDA course
    $course = Course::factory()->create([
        'department' => 'TESDA',
        'is_active' => true,
    ]);

    $data = [
        'first_name' => 'John',
        'last_name' => 'Doe',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2000-01-01',
        'gender' => 'male',
        'nationality' => 'Filipino',
        'address' => '123 Test St',
        'email' => 'john@example.com',
        'phone' => '09123456789',
        'civil_status' => 'Single',
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'personal_contact' => '09123456789',
            'emergency_contact_name' => 'Jane Doe',
            'emergency_contact_phone' => '09987654321',
            'emergency_contact_relationship' => 'Mother',
        ],
        'parents' => [
            'father_name' => 'Father Doe',
            'mother_name' => 'Mother Doe',
            'guardian_name' => 'Jane Doe',
            'guardian_relationship' => 'Mother',
            'guardian_contact' => '09987654321',
        ],
        'education' => [
            'elementary_school' => 'Elem School',
        ],
        'consent' => true,
        'marketing_consent' => true,
    ];

    $response = $this->post(route('enrollment.store'), $data);

    $response->assertRedirect(route('enrollment.create'));
    $response->assertSessionHas('flash.success');

    $this->assertDatabaseHas('students', [
        'first_name' => 'John',
        'last_name' => 'Doe',
        'student_type' => StudentType::TESDA,
        'status' => StudentStatus::Applicant,
        'course_id' => $course->id,
        'marketing_consent' => true,
    ]);

    $student = Student::query()->where('email', 'john@example.com')->firstOrFail();
    expect($student->privacy_consent_at)->not->toBeNull()
        ->and($student->marketing_consent_at)->not->toBeNull();
});

it('requires data privacy consent before accepting enrollment', function () {
    $course = Course::factory()->create([
        'department' => 'TESDA',
        'is_active' => true,
    ]);

    $response = $this->post(route('enrollment.store'), [
        'first_name' => 'Privacy',
        'last_name' => 'Required',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2000-01-01',
        'gender' => 'male',
        'nationality' => 'Filipino',
        'address' => '123 Test St',
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'emergency_contact_name' => 'Test Guardian',
            'emergency_contact_phone' => '09987654321',
        ],
        'parents' => [
            'guardian_name' => 'Test Guardian',
            'guardian_relationship' => 'Parent',
            'guardian_contact' => '09987654321',
        ],
        'consent' => false,
    ]);

    $response->assertSessionHasErrors('consent');
    $this->assertDatabaseMissing('students', [
        'first_name' => 'Privacy',
        'last_name' => 'Required',
    ]);
});

it('prevents college student registration', function () {
    Feature::deactivateForEveryone(OnlineCollegeEnrollment::class);

    // Create a non-TESDA course
    $department = Department::factory()->create(['code' => 'IT']);
    $course = Course::factory()->create([
        'department' => 'IT',
        'department_id' => $department->id,
        'is_active' => true,
    ]);

    $data = [
        'first_name' => 'Jane',
        'last_name' => 'Smith',
        'student_type' => 'college', // Attempt college registration
        'course_id' => $course->id,
        'birth_date' => '2001-01-01',
        'gender' => 'female',
        'nationality' => 'Filipino',
        'address' => '456 Test Ave',
        'department' => 'IT',
        'academic_year' => 1,
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'emergency_contact_name' => 'John Smith',
            'emergency_contact_phone' => '09111111111',
            'emergency_contact_relationship' => 'Father',
        ],
        'parents' => [
            'guardian_name' => 'John Smith',
            'guardian_relationship' => 'Father',
            'guardian_contact' => '09111111111',
        ],
        'consent' => true,
    ];

    $response = $this->post(route('enrollment.store'), $data);

    $response->assertRedirect();
    $response->assertSessionHas('flash.error', 'College online registration is currently unavailable.');

    $this->assertDatabaseMissing('students', [
        'first_name' => 'Jane',
        'last_name' => 'Smith',
    ]);
});

it('validates tesda course mismatch', function () {
    // Create a non-TESDA course
    $course = Course::factory()->create([
        'department' => 'IT',
        'is_active' => true,
    ]);

    $data = [
        'first_name' => 'Bob',
        'last_name' => 'Builder',
        'student_type' => 'tesda',
        'course_id' => $course->id, // Mismatch: TESDA student, IT course
        'birth_date' => '1999-01-01',
        'gender' => 'male',
        'nationality' => 'Filipino',
        'address' => '789 Test Rd',
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'emergency_contact_name' => 'Alice Builder',
            'emergency_contact_phone' => '09222222222',
            'emergency_contact_relationship' => 'Wife',
        ],
        'parents' => [
            'guardian_name' => 'Alice Builder',
            'guardian_relationship' => 'Wife',
            'guardian_contact' => '09222222222',
        ],
        'consent' => true,
    ];

    $response = $this->post(route('enrollment.store'), $data);

    $response->assertRedirect();
    $response->assertSessionHas('flash.error', 'TESDA applicants must select a TESDA course/program.');

    $this->assertDatabaseMissing('students', [
        'first_name' => 'Bob',
        'last_name' => 'Builder',
    ]);
});

it('auto creates student enrollment for new applicants when pipeline automation is enabled', function () {
    $course = Course::factory()->create([
        'department' => 'TESDA',
        'is_active' => true,
    ]);

    GeneralSetting::query()->updateOrCreate(
        ['site_name' => 'KoAkademy'],
        [
            'semester' => 1,
            'more_configs' => [
                'enrollment_pipeline' => [
                    'submitted_label' => 'Submitted',
                    'steps' => [
                        ['key' => 'pending', 'status' => 'Pending', 'label' => 'Pending', 'color' => 'yellow', 'allowed_roles' => [], 'action_type' => 'standard'],
                    ],
                    'entry_step_key' => 'pending',
                    'completion_step_key' => 'pending',
                    'automation' => [
                        'auto_create_student_enrollment' => true,
                        'auto_assign_subjects' => false,
                        'default_new_applicant_to_first_year' => true,
                    ],
                ],
            ],
        ],
    );

    $response = $this->post(route('enrollment.store'), [
        'first_name' => 'Auto',
        'last_name' => 'Applicant',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2000-01-01',
        'gender' => 'male',
        'nationality' => 'Filipino',
        'address' => '123 Test St',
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
    ]);

    $response->assertRedirect(route('enrollment.create'));

    $student = Student::query()->where('first_name', 'Auto')->where('last_name', 'Applicant')->first();
    expect($student)->not->toBeNull();

    $this->assertDatabaseHas('student_enrollment', [
        'student_id' => $student?->id,
        'course_id' => $course->id,
    ]);
});

it('lets the resolved policy strategy control public curriculum assignment', function (
    string $assignmentStrategy,
    bool $legacyAutoAssignSubjects,
    int $expectedSubjects,
): void {
    $school = School::factory()->create(['is_active' => true]);
    app(App\Services\StudentConfigurationService::class)->update(App\Services\StudentConfigurationService::defaults(legacy: true), $school->id);
    app(App\Services\TenantContext::class)->setCurrentSchool($school);
    $course = Course::factory()->create([
        'school_id' => $school->id,
        'department' => 'TESDA',
        'is_active' => true,
    ]);
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'academic_year' => 1,
        'semester' => 1,
    ]);
    Classes::factory()->create([
        'school_id' => $school->id,
        'subject_id' => $subject->id,
        'subject_ids' => [$subject->id],
        'subject_code' => $subject->code,
        'academic_year' => 1,
        'semester' => 1,
        'school_year' => '2035 - 2036',
        'course_codes' => [$course->id],
        'maximum_slots' => 40,
    ]);
    GeneralSetting::query()->updateOrCreate(
        ['site_name' => 'KoAkademy'],
        [
            'semester' => 1,
            'school_starting_date' => '2035-08-01',
            'school_ending_date' => '2036-05-31',
            'more_configs' => [
                'enrollment_pipeline' => [
                    'automation' => [
                        'auto_create_student_enrollment' => true,
                        'auto_assign_subjects' => $legacyAutoAssignSubjects,
                        'default_new_applicant_to_first_year' => true,
                    ],
                ],
            ],
        ],
    );
    $author = User::factory()->create();
    $configuration = EnrollmentPolicyPreset::standard();
    $configuration['assignment']['strategy'] = $assignmentStrategy;
    $manager = app(EnrollmentPolicyManager::class);
    $policy = $manager->create([
        'name' => 'Public policy assignment',
        'school_id' => $school->id,
        'configuration' => $configuration,
    ], $author);
    $manager->publish($policy, $policy->versions->first(), $author);
    Feature::activate(DynamicEnrollmentPolicies::class);

    $response = $this->post(route('enrollment.store'), [
        'first_name' => 'Manual',
        'last_name' => 'Policy',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2000-01-01',
        'gender' => 'male',
        'nationality' => 'Filipino',
        'address' => '123 Policy Street',
        'academic_year' => 1,
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'emergency_contact_name' => 'Policy Guardian',
            'emergency_contact_phone' => '09987654321',
        ],
        'parents' => [
            'guardian_name' => 'Policy Guardian',
            'guardian_relationship' => 'Parent',
            'guardian_contact' => '09987654321',
        ],
        'consent' => true,
    ]);

    $response->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');
    $student = Student::query()->where('first_name', 'Manual')->where('last_name', 'Policy')->sole();
    $enrollment = StudentEnrollment::query()->where('student_id', $student->id)->sole();
    $initialized = EnrollmentWorkflowEvent::query()
        ->where('student_enrollment_id', $enrollment->id)
        ->where('event_type', 'initialized')
        ->sole();

    expect($enrollment->workflow_runtime)->toBe(StudentEnrollment::WorkflowRuntimePolicyV1)
        ->and($enrollment->subjectsEnrolled()->count())->toBe($expectedSubjects)
        ->and(ClassEnrollment::query()->where('student_id', $student->id)->count())->toBe(0)
        ->and(data_get($initialized->result, 'actions.0.metadata.source'))->toBe(
            $assignmentStrategy === 'assignment.manual' ? 'runtime_payload' : 'curriculum',
        )
        ->and(data_get($initialized->result, 'actions.0.metadata.skipped'))->toBe(
            $assignmentStrategy === 'assignment.manual' ? true : null,
        );
})->with([
    'manual ignores enabled legacy automation' => ['assignment.manual', true, 0],
    'automatic ignores disabled legacy automation' => ['assignment.curriculum_automatic', false, 1],
]);

it('auto assigns first year subjects and open classes when enabled', function () {
    $course = Course::factory()->create([
        'department' => 'TESDA',
        'is_active' => true,
    ]);

    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $settings = GeneralSetting::query()->updateOrCreate(
        ['site_name' => 'KoAkademy'],
        [
            'semester' => 1,
            'school_starting_date' => now()->startOfYear()->toDateString(),
            'school_ending_date' => now()->startOfYear()->addYear()->toDateString(),
            'more_configs' => [
                'enrollment_pipeline' => [
                    'submitted_label' => 'Submitted',
                    'steps' => [
                        ['key' => 'pending', 'status' => 'Pending', 'label' => 'Pending', 'color' => 'yellow', 'allowed_roles' => [], 'action_type' => 'standard'],
                    ],
                    'entry_step_key' => 'pending',
                    'completion_step_key' => 'pending',
                    'automation' => [
                        'auto_create_student_enrollment' => true,
                        'auto_assign_subjects' => true,
                        'default_new_applicant_to_first_year' => true,
                    ],
                ],
            ],
        ],
    );

    $schoolYear = $settings->getSchoolYearString();

    $class = Classes::factory()->create([
        'school_id' => $course->school_id,
        'subject_id' => $subject->id,
        'subject_ids' => [$subject->id],
        'subject_code' => $subject->code,
        'academic_year' => 1,
        'semester' => 1,
        'school_year' => $schoolYear,
        'course_codes' => [$course->id],
        'maximum_slots' => 40,
    ]);

    $response = $this->post(route('enrollment.store'), [
        'first_name' => 'Assign',
        'last_name' => 'Subjects',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2000-01-01',
        'gender' => 'male',
        'nationality' => 'Filipino',
        'address' => '123 Test St',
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
        'consent' => true,
    ]);

    $response->assertRedirect(route('enrollment.create'));

    $student = Student::query()->where('first_name', 'Assign')->where('last_name', 'Subjects')->first();
    expect($student)->not->toBeNull();

    $enrollment = StudentEnrollment::query()->where('student_id', $student?->id)->first();
    expect($enrollment)->not->toBeNull();
    expect($enrollment?->academic_year)->toBe(1);

    $this->assertDatabaseHas('subject_enrollments', [
        'enrollment_id' => $enrollment?->id,
        'subject_id' => $subject->id,
        'student_id' => $student?->id,
        'class_id' => $class->id,
    ]);

    $this->assertDatabaseHas('class_enrollments', [
        'student_id' => $student?->id,
        'class_id' => $class->id,
    ]);
});

it('saves continuing enrollment using first school when no active school exists', function () {
    GeneralSetting::query()->create([
        'site_name' => 'KoAkademy',
        'school_starting_date' => now()->startOfYear()->toDateString(),
        'school_ending_date' => now()->endOfYear()->toDateString(),
        'semester' => 1,
    ]);

    app(App\Services\TenantContext::class)->setCurrentSchool(null);
    DB::table('student_configurations')->whereNotNull('school_id')->delete();
    DB::table('schools')->delete();

    $firstSchool = School::factory()->inactive()->create();
    School::factory()->inactive()->create();

    $department = Department::factory()->forSchool($firstSchool)->create();
    $course = Course::factory()->create([
        'school_id' => $firstSchool->id,
        'department_id' => $department->id,
        'is_active' => true,
    ]);

    $student = Student::factory()->create([
        'course_id' => $course->id,
        'email' => 'returning.student@example.com',
        'student_id' => 200123,
        'academic_year' => 1,
    ]);

    $student->update([
        'school_id' => null,
        'institution_id' => null,
    ]);

    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'academic_year' => 2,
        'semester' => 1,
    ]);

    Spatie\Permission\Models\Permission::firstOrCreate([
        'name' => 'View:StudentEnrollment',
        'guard_name' => 'web',
    ]);

    $admin = User::factory()->create([
        'role' => 'admin',
        'school_id' => $firstSchool->id,
    ]);
    $admin->givePermissionTo('View:StudentEnrollment');

    $superAdmin = User::factory()->create([
        'role' => 'super_admin',
        'school_id' => null,
    ]);

    Illuminate\Support\Facades\Mail::fake();
    $sessionCookie = (string) config('session.cookie');
    $otpResponse = $this->postJson(route('enrollment.identity-proof.request'), [
        'email' => 'returning.student@example.com',
        'student_id' => '200123',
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
        'email' => 'returning.student@example.com',
        'student_id' => '200123',
        'verification_code' => $otp,
    ])->assertOk()->assertJsonPath('matched', true);

    $response = $this->post(route('enrollment.continuing.store'), [
        'email' => 'returning.student@example.com',
        'student_id' => '200123',
        'proof_token' => $lookup->json('submit_proof'),
        'academic_year' => 2,
        'subjects' => [
            [
                'subject_id' => $subject->id,
                'is_modular' => false,
                'lecture_fee' => 1200,
                'laboratory_fee' => 300,
                'enrolled_lecture_units' => 3,
                'enrolled_laboratory_units' => 1,
            ],
        ],
        'consent' => true,
        'marketing_consent' => true,
    ]);

    $response->assertRedirect(route('enrollment.create'));
    $response->assertSessionHas('flash.success');

    $student->refresh();
    expect($student->privacy_consent_at)->not->toBeNull()
        ->and($student->marketing_consent)->toBeTrue()
        ->and($student->marketing_consent_at)->not->toBeNull();

    $enrollment = StudentEnrollment::query()
        ->withoutSchoolScope()
        ->where('student_id', $student->id)
        ->latest('id')
        ->first();

    expect($enrollment)->not->toBeNull();
    expect($enrollment?->school_id)->not->toBeNull();
    $this->assertDatabaseHas('schools', [
        'id' => $enrollment?->school_id,
    ]);

    $this->assertDatabaseHas('subject_enrollments', [
        'enrollment_id' => $enrollment?->id,
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'school_id' => $enrollment?->school_id,
    ]);

    // Verify admin notifications were created
    $this->assertDatabaseHas('notifications', [
        'notifiable_type' => User::class,
        'notifiable_id' => $admin->id,
        'type' => 'Filament\Notifications\DatabaseNotification',
    ]);

    $this->assertDatabaseHas('notifications', [
        'notifiable_type' => User::class,
        'notifiable_id' => $superAdmin->id,
        'type' => 'Filament\Notifications\DatabaseNotification',
    ]);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function enrollmentRegistrationPayload(Course $course, array $overrides = []): array
{
    return array_merge([
        'first_name' => 'Maria',
        'last_name' => 'Santos',
        'student_type' => 'college',
        'course_id' => $course->id,
        'academic_year' => 1,
        'birth_date' => '2004-05-15',
        'gender' => 'female',
        'nationality' => 'Filipino',
        'address' => '123 Campus Ave',
        'email' => 'maria.santos@example.com',
        'phone' => '09171234567',
        'civil_status' => 'Single',
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'personal_contact' => '09171234567',
            'emergency_contact_name' => 'Elena Santos',
            'emergency_contact_phone' => '09179876543',
            'emergency_contact_relationship' => 'Mother',
        ],
        'parents' => [
            'guardian_name' => 'Elena Santos',
            'guardian_relationship' => 'Mother',
            'guardian_contact' => '09179876543',
        ],
        'consent' => true,
    ], $overrides);
}

it('allows single-department college enrollment end to end when department is omitted or blank', function (array $departmentPayload, string $email): void {
    Feature::activateForEveryone(OnlineCollegeEnrollment::class);

    $schoolId = app(App\Services\TenantContext::class)->getCurrentSchoolId();
    $department = Department::factory()->forSchool($schoolId)->create([
        'code' => 'CCS',
        'name' => 'College of Computer Studies',
        'is_active' => true,
    ]);
    $course = Course::factory()->create([
        'school_id' => $schoolId,
        'code' => 'BSIT',
        'title' => 'Bachelor of Science in Information Technology',
        'department_id' => $department->id,
        'curriculum_kind' => 'program',
        'is_active' => true,
    ]);

    $this->get(route('enrollment.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('college_enrollment_enabled', true)
            ->where('departments', fn ($departments): bool => collect($departments)->pluck('code')->all() === ['CCS'])
            ->where('courses', fn ($courses): bool => collect($courses)->contains(fn (array $item): bool => $item['id'] === $course->id
                && $item['department'] === 'CCS'
                && $item['curriculum_kind'] === 'program'))
        );

    $response = $this->post(
        route('enrollment.store'),
        enrollmentRegistrationPayload($course, array_merge($departmentPayload, ['email' => $email])),
    );

    $response->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success')
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('students', [
        'email' => $email,
        'student_type' => StudentType::College,
        'status' => StudentStatus::Applicant,
        'course_id' => $course->id,
    ]);
})->with([
    'omitted department' => [[], 'single.omitted@example.com'],
    'blank department' => [['department' => ''], 'single.blank@example.com'],
]);

it('allows multi-department college enrollment with All Departments selected and ignores unrelated department filters', function (): void {
    Feature::activateForEveryone(OnlineCollegeEnrollment::class);

    $schoolId = app(App\Services\TenantContext::class)->getCurrentSchoolId();
    $ccs = Department::factory()->forSchool($schoolId)->create([
        'code' => 'CCS',
        'name' => 'College of Computer Studies',
        'is_active' => true,
    ]);
    $cba = Department::factory()->forSchool($schoolId)->create([
        'code' => 'CBA',
        'name' => 'College of Business Administration',
        'is_active' => true,
    ]);
    $ccsCourse = Course::factory()->create([
        'school_id' => $schoolId,
        'code' => 'BSIT',
        'title' => 'Bachelor of Science in Information Technology',
        'department_id' => $ccs->id,
        'curriculum_kind' => 'program',
        'is_active' => true,
    ]);
    $cbaCourse = Course::factory()->create([
        'school_id' => $schoolId,
        'code' => 'BSBA',
        'title' => 'Bachelor of Science in Business Administration',
        'department_id' => $cba->id,
        'curriculum_kind' => 'program',
        'is_active' => true,
    ]);

    $this->get(route('enrollment.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('departments', fn ($departments): bool => collect($departments)->pluck('code')->sort()->values()->all() === ['CBA', 'CCS'])
            ->where('courses', fn ($courses): bool => collect($courses)->pluck('id')->contains($ccsCourse->id)
                && collect($courses)->pluck('id')->contains($cbaCourse->id))
        );

    $allDepartmentsResponse = $this->post(
        route('enrollment.store'),
        enrollmentRegistrationPayload($ccsCourse, [
            'first_name' => 'AllDept',
            'last_name' => 'Applicant',
            'email' => 'all.departments@example.com',
            'department' => '',
        ]),
    );

    $allDepartmentsResponse->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success')
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('students', [
        'email' => 'all.departments@example.com',
        'student_type' => StudentType::College,
        'status' => StudentStatus::Applicant,
        'course_id' => $ccsCourse->id,
    ]);

    $unrelatedFilterResponse = $this->post(
        route('enrollment.store'),
        enrollmentRegistrationPayload($ccsCourse, [
            'first_name' => 'UnrelatedFilter',
            'last_name' => 'Applicant',
            'email' => 'unrelated.filter@example.com',
            'department' => 'CBA',
        ]),
    );

    $unrelatedFilterResponse->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success')
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('students', [
        'email' => 'unrelated.filter@example.com',
        'student_type' => StudentType::College,
        'status' => StudentStatus::Applicant,
        'course_id' => $ccsCourse->id,
    ]);
});

it('allows departmentless college program enrollment end to end', function (string $curriculumKind, string $email): void {
    Feature::activateForEveryone(OnlineCollegeEnrollment::class);

    $schoolId = app(App\Services\TenantContext::class)->getCurrentSchoolId();
    $course = Course::factory()->create([
        'school_id' => $schoolId,
        'code' => $curriculumKind === 'legacy' ? 'GEN-LEGACY' : 'GEN-PROG',
        'title' => 'Bachelor of General Studies',
        'department_id' => null,
        'curriculum_kind' => $curriculumKind,
        'is_active' => true,
    ]);

    $this->get(route('enrollment.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('college_enrollment_enabled', true)
            ->where('courses', fn ($courses): bool => collect($courses)->contains(fn (array $item): bool => $item['id'] === $course->id
                && $item['department'] === null
                && $item['curriculum_kind'] === 'program'))
        );

    $response = $this->post(
        route('enrollment.store'),
        enrollmentRegistrationPayload($course, [
            'first_name' => 'Departmentless',
            'last_name' => 'College',
            'email' => $email,
        ]),
    );

    $response->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success')
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('students', [
        'email' => $email,
        'student_type' => StudentType::College,
        'status' => StudentStatus::Applicant,
        'course_id' => $course->id,
    ]);
})->with([
    'explicit program kind' => ['program', 'departmentless.program@example.com'],
    'legacy kind' => ['legacy', 'departmentless.legacy@example.com'],
]);

it('allows metadata-based TESDA qualification enrollment without a TESDA department row', function (array $departmentPayload, string $email): void {
    $course = Course::factory()->create([
        'code' => 'EIM-NC2',
        'title' => 'Electrical Installation and Maintenance NC II',
        'department_id' => null,
        'curriculum_kind' => 'tesda_qualification',
        'qualification_level' => 'NC II',
        'duration_hours' => 196,
        'is_active' => true,
    ]);

    expect(Department::query()->whereRaw('UPPER(TRIM(code)) = ?', ['TESDA'])->exists())->toBeFalse();

    $this->get(route('enrollment.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('courses', fn ($courses): bool => collect($courses)->contains(fn (array $item): bool => $item['id'] === $course->id
                && $item['department'] === null
                && $item['curriculum_kind'] === 'tesda_qualification'))
        );

    $payload = enrollmentRegistrationPayload($course, array_merge([
        'first_name' => 'Tesda',
        'last_name' => 'Metadata',
        'student_type' => 'tesda',
        'email' => $email,
    ], $departmentPayload));
    unset($payload['academic_year']);

    $response = $this->post(route('enrollment.store'), $payload);

    $response->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success')
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('students', [
        'email' => $email,
        'student_type' => StudentType::TESDA,
        'status' => StudentStatus::Applicant,
        'course_id' => $course->id,
    ]);
})->with([
    'omitted department' => [[], 'tesda.metadata.omitted@example.com'],
    'TESDA department value' => [['department' => 'TESDA'], 'tesda.metadata.code@example.com'],
]);

it('calculates legacy auto-assigned applicant fees with shared fee rules for normal, NSTP, and lab-only subjects without doubling multipliers', function () {
    $school = app(App\Services\TenantContext::class)->getCurrentSchool();

    $course = Course::factory()->create([
        'school_id' => $school?->id,
        'department' => 'TESDA',
        'is_active' => true,
        'lec_per_unit' => 500,
        'lab_per_unit' => 1000,
        'miscelaneous' => 3500,
    ]);

    $normalSubject = Subject::factory()->create([
        'school_id' => $school?->id,
        'course_id' => $course->id,
        'code' => 'IT-101',
        'lecture' => 3,
        'laboratory' => 1,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $nstpSubject = Subject::factory()->create([
        'school_id' => $school?->id,
        'course_id' => $course->id,
        'code' => 'NSTP-1',
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $labOnlySubject = Subject::factory()->create([
        'school_id' => $school?->id,
        'course_id' => $course->id,
        'code' => 'LAB-101',
        'lecture' => 0,
        'laboratory' => 2,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    GeneralSetting::query()->updateOrCreate(
        ['site_name' => 'KoAkademy'],
        [
            'semester' => 1,
            'school_starting_date' => '2035-08-01',
            'school_ending_date' => '2036-05-31',
            'more_configs' => [
                'enrollment_pipeline' => [
                    'submitted_label' => 'Submitted',
                    'steps' => [
                        ['key' => 'pending', 'status' => 'Pending', 'label' => 'Pending', 'color' => 'yellow', 'allowed_roles' => [], 'action_type' => 'standard'],
                    ],
                    'entry_step_key' => 'pending',
                    'completion_step_key' => 'pending',
                    'automation' => [
                        'auto_create_student_enrollment' => true,
                        'auto_assign_subjects' => true,
                        'default_new_applicant_to_first_year' => true,
                    ],
                ],
            ],
        ],
    );

    $this->post(route('enrollment.store'), [
        'first_name' => 'Shared',
        'last_name' => 'FeeRules',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2001-05-10',
        'gender' => 'female',
        'nationality' => 'Filipino',
        'address' => '123 Fee St',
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
    ])->assertRedirect(route('enrollment.create'));

    $student = Student::withoutSchoolScope()->where('first_name', 'Shared')->where('last_name', 'FeeRules')->firstOrFail();
    $enrollment = StudentEnrollment::withoutSchoolScope()
        ->with(['subjectsEnrolled.subject', 'studentTuition', 'course'])
        ->where('student_id', $student->id)
        ->firstOrFail();

    expect($enrollment->workflow_runtime)->toBe(StudentEnrollment::WorkflowRuntimeLegacy);

    $bySubject = $enrollment->subjectsEnrolled->keyBy('subject_id');
    expect((float) $bySubject[$normalSubject->id]->lecture_fee)->toBe(2000.0)
        ->and((float) $bySubject[$normalSubject->id]->laboratory_fee)->toBe(1000.0)
        ->and((float) $bySubject[$nstpSubject->id]->lecture_fee)->toBe(750.0)
        ->and((float) $bySubject[$nstpSubject->id]->laboratory_fee)->toBe(0.0)
        ->and((float) $bySubject[$labOnlySubject->id]->lecture_fee)->toBe(0.0)
        ->and((float) $bySubject[$labOnlySubject->id]->laboratory_fee)->toBe(1000.0);

    $tuition = $enrollment->studentTuition;
    expect($tuition)->not->toBeNull()
        ->and((float) $tuition->total_lectures)->toBe(2750.0)
        ->and((float) $tuition->total_laboratory)->toBe(2000.0)
        ->and((float) $tuition->total_tuition)->toBe(4750.0)
        ->and((float) $tuition->total_miscelaneous_fees)->toBe(3500.0)
        ->and((float) $tuition->overall_tuition)->toBe(8250.0);

    // Recalculating twice must preserve persisted NSTP fees without applying 0.5x again
    $billingService = app(App\Services\EnrollmentBillingService::class);
    $billingService->recalculateEnrollmentTuition($enrollment->fresh());
    $billingService->recalculateEnrollmentTuition($enrollment->fresh());
    $tuition->refresh();

    expect((float) $tuition->total_lectures)->toBe(2750.0)
        ->and((float) $tuition->total_laboratory)->toBe(2000.0)
        ->and((float) $tuition->overall_tuition)->toBe(8250.0);

    // Assessment services and admin summary agree on per-subject fees and totals
    $assessment = app(App\Services\AssessmentFormDataService::class)->build($enrollment->fresh());
    expect((float) $assessment['totals']['lecture'])->toBe(2750.0)
        ->and((float) $assessment['totals']['laboratory'])->toBe(2000.0)
        ->and((float) $assessment['tuition']['total_lectures'])->toBe(2750.0)
        ->and((float) $assessment['tuition']['total_laboratory'])->toBe(2000.0)
        ->and((float) $assessment['tuition']['overall_tuition'])->toBe(8250.0);

    $admin = User::factory()->create(['role' => 'super_admin', 'school_id' => $school?->id]);
    $summaryResponse = $this->actingAs($admin)
        ->getJson(route('administrators.enrollments.summary', ['enrollment' => $enrollment->id]))
        ->assertOk();

    $summarySubjects = collect($summaryResponse->json('subjects'))->keyBy('code');
    expect((float) $summarySubjects['IT-101']['lecture_fee'])->toBe(2000.0)
        ->and((float) $summarySubjects['IT-101']['lab_fee'])->toBe(1000.0)
        ->and((float) $summarySubjects['NSTP-1']['lecture_fee'])->toBe(750.0)
        ->and((float) $summarySubjects['NSTP-1']['lab_fee'])->toBe(0.0)
        ->and((float) $summarySubjects['LAB-101']['lecture_fee'])->toBe(0.0)
        ->and((float) $summarySubjects['LAB-101']['lab_fee'])->toBe(1000.0);
});

it('preserves explicit zero rates and zero-unit subjects during legacy applicant auto-assignment', function () {
    $school = app(App\Services\TenantContext::class)->getCurrentSchool();

    $course = Course::factory()->create([
        'school_id' => $school?->id,
        'department' => 'TESDA',
        'is_active' => true,
        'lec_per_unit' => 0,
        'lab_per_unit' => 0,
        'miscelaneous' => 0,
    ]);

    Subject::factory()->create([
        'school_id' => $school?->id,
        'course_id' => $course->id,
        'code' => 'NSTP-1',
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    Subject::factory()->create([
        'school_id' => $school?->id,
        'course_id' => $course->id,
        'code' => 'LAB-ZERO',
        'lecture' => 0,
        'laboratory' => 2,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    Subject::factory()->create([
        'school_id' => $school?->id,
        'course_id' => $course->id,
        'code' => 'ZERO-001',
        'lecture' => 0,
        'laboratory' => 0,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    GeneralSetting::query()->updateOrCreate(
        ['site_name' => 'KoAkademy'],
        [
            'semester' => 1,
            'school_starting_date' => '2035-08-01',
            'school_ending_date' => '2036-05-31',
            'more_configs' => [
                'enrollment_pipeline' => [
                    'submitted_label' => 'Submitted',
                    'steps' => [
                        ['key' => 'pending', 'status' => 'Pending', 'label' => 'Pending', 'color' => 'yellow', 'allowed_roles' => [], 'action_type' => 'standard'],
                    ],
                    'entry_step_key' => 'pending',
                    'completion_step_key' => 'pending',
                    'automation' => [
                        'auto_create_student_enrollment' => true,
                        'auto_assign_subjects' => true,
                        'default_new_applicant_to_first_year' => true,
                    ],
                ],
            ],
        ],
    );

    $this->post(route('enrollment.store'), [
        'first_name' => 'Zero',
        'last_name' => 'Rates',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2001-08-20',
        'gender' => 'male',
        'nationality' => 'Filipino',
        'address' => '456 Zero St',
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
    ])->assertRedirect(route('enrollment.create'));

    $student = Student::withoutSchoolScope()->where('first_name', 'Zero')->where('last_name', 'Rates')->firstOrFail();
    $enrollment = StudentEnrollment::withoutSchoolScope()
        ->with(['subjectsEnrolled', 'studentTuition'])
        ->where('student_id', $student->id)
        ->firstOrFail();

    expect($enrollment->subjectsEnrolled)->toHaveCount(3);
    foreach ($enrollment->subjectsEnrolled as $se) {
        expect((float) $se->lecture_fee)->toBe(0.0)
            ->and((float) $se->laboratory_fee)->toBe(0.0);
    }

    expect($enrollment->studentTuition)->not->toBeNull()
        ->and((float) $enrollment->studentTuition->total_lectures)->toBe(0.0)
        ->and((float) $enrollment->studentTuition->total_laboratory)->toBe(0.0)
        ->and((float) $enrollment->studentTuition->total_tuition)->toBe(0.0)
        ->and((float) $enrollment->studentTuition->total_miscelaneous_fees)->toBe(0.0)
        ->and((float) $enrollment->studentTuition->overall_tuition)->toBe(0.0);
});

it('leaves legacy auto-assigned subjects unassigned when only old-year or wrong-semester classes exist', function () {
    $school = School::factory()->create();
    app(App\Services\TenantContext::class)->setCurrentSchool($school);
    $cfg = app(App\Services\StudentConfigurationService::class)->get($school->id);
    $cfg['enabled_types'] = array_values(array_unique([...($cfg['enabled_types'] ?? []), 'tesda']));
    app(App\Services\StudentConfigurationService::class)->update($cfg, $school->id);

    $course = Course::factory()->create([
        'school_id' => $school->id,
        'department' => 'TESDA',
        'is_active' => true,
        'miscelaneous' => 3500,
    ]);

    $subject = Subject::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'code' => 'CS10',
        'academic_year' => 1,
        'semester' => 1,
    ]);

    GeneralSetting::query()->updateOrCreate(
        ['site_name' => 'KoAkademy'],
        [
            'semester' => 1,
            'school_starting_date' => '2035-08-01',
            'school_ending_date' => '2036-05-31',
            'more_configs' => [
                'enrollment_pipeline' => [
                    'submitted_label' => 'Submitted',
                    'steps' => [
                        ['key' => 'pending', 'status' => 'Pending', 'label' => 'Pending', 'color' => 'yellow', 'allowed_roles' => [], 'action_type' => 'standard'],
                    ],
                    'entry_step_key' => 'pending',
                    'completion_step_key' => 'pending',
                    'automation' => [
                        'auto_create_student_enrollment' => true,
                        'auto_assign_subjects' => true,
                        'default_new_applicant_to_first_year' => true,
                    ],
                ],
            ],
        ],
    );

    // Old school year open class
    Classes::factory()->create([
        'school_id' => $school->id,
        'subject_id' => $subject->id,
        'subject_ids' => [$subject->id],
        'subject_code' => 'CS10',
        'academic_year' => 1,
        'semester' => 1,
        'school_year' => '2034 - 2035',
        'course_codes' => [$course->id],
        'maximum_slots' => 40,
    ]);

    // Wrong semester open class
    Classes::factory()->create([
        'school_id' => $school->id,
        'subject_id' => $subject->id,
        'subject_ids' => [$subject->id],
        'subject_code' => 'CS10',
        'academic_year' => 1,
        'semester' => 2,
        'school_year' => '2035 - 2036',
        'course_codes' => [$course->id],
        'maximum_slots' => 40,
    ]);

    $this->post(route('enrollment.store'), [
        'first_name' => 'NoOld',
        'last_name' => 'TermClass',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2002-01-15',
        'gender' => 'female',
        'nationality' => 'Filipino',
        'address' => '123 Term St',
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
    ])->assertRedirect(route('enrollment.create'));

    $student = Student::withoutSchoolScope()->where('first_name', 'NoOld')->where('last_name', 'TermClass')->firstOrFail();
    $enrollment = StudentEnrollment::withoutSchoolScope()->where('student_id', $student->id)->firstOrFail();

    $this->assertDatabaseHas('subject_enrollments', [
        'enrollment_id' => $enrollment->id,
        'subject_id' => $subject->id,
        'student_id' => $student->id,
        'class_id' => null,
    ]);
    expect(ClassEnrollment::withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(0);
});

it('matches exact subject identity and parsed subject codes without substring leaks like CS10 matching CS101', function () {
    $school = School::factory()->create();
    app(App\Services\TenantContext::class)->setCurrentSchool($school);
    $cfg = app(App\Services\StudentConfigurationService::class)->get($school->id);
    $cfg['enabled_types'] = array_values(array_unique([...($cfg['enabled_types'] ?? []), 'tesda']));
    app(App\Services\StudentConfigurationService::class)->update($cfg, $school->id);

    $course = Course::factory()->create([
        'school_id' => $school->id,
        'department' => 'TESDA',
        'is_active' => true,
        'miscelaneous' => 3500,
    ]);

    $cs10 = Subject::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'code' => 'CS10',
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $cs101 = Subject::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'code' => 'CS101',
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $math10 = Subject::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'code' => 'MATH10',
        'academic_year' => 1,
        'semester' => 1,
    ]);

    GeneralSetting::query()->updateOrCreate(
        ['site_name' => 'KoAkademy'],
        [
            'semester' => 1,
            'school_starting_date' => '2035-08-01',
            'school_ending_date' => '2036-05-31',
            'more_configs' => [
                'enrollment_pipeline' => [
                    'submitted_label' => 'Submitted',
                    'steps' => [
                        ['key' => 'pending', 'status' => 'Pending', 'label' => 'Pending', 'color' => 'yellow', 'allowed_roles' => [], 'action_type' => 'standard'],
                    ],
                    'entry_step_key' => 'pending',
                    'completion_step_key' => 'pending',
                    'automation' => [
                        'auto_create_student_enrollment' => true,
                        'auto_assign_subjects' => true,
                        'default_new_applicant_to_first_year' => true,
                    ],
                ],
            ],
        ],
    );

    // CS101 class MUST NOT match CS10 (no substring LIKE leakage)
    $cs101Class = Classes::factory()->create([
        'school_id' => $school->id,
        'subject_id' => $cs101->id,
        'subject_ids' => null,
        'subject_code' => 'CS101',
        'academic_year' => 1,
        'semester' => 1,
        'school_year' => '2035 - 2036',
        'course_codes' => [$course->id],
        'maximum_slots' => 40,
    ]);

    // Legacy comma-separated multi-code class with compact school year matches MATH10 exactly (not MATH1)
    $multiCodeClass = Classes::factory()->create([
        'school_id' => $school->id,
        'subject_id' => null,
        'subject_ids' => null,
        'subject_code' => 'ENG10, MATH10',
        'academic_year' => 1,
        'semester' => 1,
        'school_year' => '2035-2036',
        'course_codes' => [$course->id],
        'maximum_slots' => 40,
    ]);

    $this->post(route('enrollment.store'), [
        'first_name' => 'Exact',
        'last_name' => 'CodeMatch',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2002-02-20',
        'gender' => 'male',
        'nationality' => 'Filipino',
        'address' => '456 Code St',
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
    ])->assertRedirect(route('enrollment.create'));

    $student = Student::withoutSchoolScope()->where('first_name', 'Exact')->where('last_name', 'CodeMatch')->firstOrFail();
    $enrollment = StudentEnrollment::withoutSchoolScope()->where('student_id', $student->id)->firstOrFail();

    // CS10 must stay unassigned (must not match CS101)
    $this->assertDatabaseHas('subject_enrollments', [
        'enrollment_id' => $enrollment->id,
        'subject_id' => $cs10->id,
        'class_id' => null,
    ]);

    // CS101 matches CS101 class
    $this->assertDatabaseHas('subject_enrollments', [
        'enrollment_id' => $enrollment->id,
        'subject_id' => $cs101->id,
        'class_id' => $cs101Class->id,
    ]);

    // MATH10 matches comma-separated multi-code class with compact school year
    $this->assertDatabaseHas('subject_enrollments', [
        'enrollment_id' => $enrollment->id,
        'subject_id' => $math10->id,
        'class_id' => $multiCodeClass->id,
    ]);
});

it('isolates legacy applicant class assignment by school, program, and open capacity across multiple candidates', function () {
    $schoolA = School::factory()->create(['code' => 'SCHA']);
    $schoolB = School::factory()->create(['code' => 'SCHB']);
    app(App\Services\TenantContext::class)->setCurrentSchool($schoolA);
    app(App\Services\StudentConfigurationService::class)->update(App\Services\StudentConfigurationService::defaults(legacy: true), $schoolA->id);
    app(App\Services\StudentConfigurationService::class)->update(App\Services\StudentConfigurationService::defaults(legacy: true), $schoolB->id);

    $programA = Course::factory()->create([
        'school_id' => $schoolA->id,
        'department' => 'TESDA',
        'is_active' => true,
        'miscelaneous' => 3500,
    ]);
    $programB = Course::factory()->create([
        'school_id' => $schoolA->id,
        'department' => 'TESDA',
        'is_active' => true,
        'miscelaneous' => 3500,
    ]);

    $subjectA = Subject::factory()->create([
        'school_id' => $schoolA->id,
        'course_id' => $programA->id,
        'code' => 'PROG101',
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $unassignedSubject = Subject::factory()->create([
        'school_id' => $schoolA->id,
        'course_id' => $programA->id,
        'code' => 'ONLYOTHER',
        'academic_year' => 1,
        'semester' => 1,
    ]);

    GeneralSetting::query()->updateOrCreate(
        ['site_name' => 'KoAkademy'],
        [
            'semester' => 1,
            'school_starting_date' => '2035-08-01',
            'school_ending_date' => '2036-05-31',
            'more_configs' => [
                'enrollment_pipeline' => [
                    'submitted_label' => 'Submitted',
                    'steps' => [
                        ['key' => 'pending', 'status' => 'Pending', 'label' => 'Pending', 'color' => 'yellow', 'allowed_roles' => [], 'action_type' => 'standard'],
                    ],
                    'entry_step_key' => 'pending',
                    'completion_step_key' => 'pending',
                    'automation' => [
                        'auto_create_student_enrollment' => true,
                        'auto_assign_subjects' => true,
                        'default_new_applicant_to_first_year' => true,
                    ],
                ],
            ],
        ],
    );

    // 1. Different school class (must never match School A)
    Classes::factory()->create([
        'school_id' => $schoolB->id,
        'subject_id' => $subjectA->id,
        'subject_ids' => [$subjectA->id],
        'subject_code' => 'PROG101',
        'academic_year' => 1,
        'semester' => 1,
        'school_year' => '2035 - 2036',
        'course_codes' => [$programA->id],
        'maximum_slots' => 40,
    ]);

    // 2. Wrong program class for PROG101 & ONLYOTHER (must never fall back to another program)
    Classes::factory()->create([
        'school_id' => $schoolA->id,
        'subject_id' => $subjectA->id,
        'subject_ids' => [$subjectA->id],
        'subject_code' => 'PROG101',
        'academic_year' => 1,
        'semester' => 1,
        'school_year' => '2035 - 2036',
        'course_codes' => [$programB->id],
        'maximum_slots' => 40,
    ]);
    Classes::factory()->create([
        'school_id' => $schoolA->id,
        'subject_id' => $unassignedSubject->id,
        'subject_ids' => [$unassignedSubject->id],
        'subject_code' => 'ONLYOTHER',
        'academic_year' => 1,
        'semester' => 1,
        'school_year' => '2035 - 2036',
        'course_codes' => [$programB->id],
        'maximum_slots' => 40,
    ]);

    // 3. Full class for Program A
    $fullClass = Classes::factory()->create([
        'school_id' => $schoolA->id,
        'subject_id' => $subjectA->id,
        'subject_ids' => [$subjectA->id],
        'subject_code' => 'PROG101',
        'academic_year' => 1,
        'semester' => 1,
        'school_year' => '2035 - 2036',
        'course_codes' => [$programA->id],
        'maximum_slots' => 1,
    ]);
    $existingStudent = Student::factory()->create(['school_id' => $schoolA->id, 'course_id' => $programA->id]);
    ClassEnrollment::query()->create([
        'school_id' => $schoolA->id,
        'student_id' => $existingStudent->id,
        'class_id' => $fullClass->id,
        'status' => true,
    ]);

    // 4. Open multi-program class including Program A
    $openEligibleClass = Classes::factory()->create([
        'school_id' => $schoolA->id,
        'subject_id' => $subjectA->id,
        'subject_ids' => [$subjectA->id],
        'subject_code' => 'PROG101',
        'section' => 'SEC-OPEN',
        'academic_year' => 1,
        'semester' => 1,
        'school_year' => '2035 - 2036',
        'course_codes' => [$programB->id, $programA->id],
        'maximum_slots' => 10,
    ]);

    $this->post(route('enrollment.store'), [
        'first_name' => 'Scoped',
        'last_name' => 'Candidate',
        'student_type' => 'tesda',
        'course_id' => $programA->id,
        'birth_date' => '2002-03-25',
        'gender' => 'female',
        'nationality' => 'Filipino',
        'address' => '789 Scope St',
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
    ])->assertRedirect(route('enrollment.create'));

    $student = Student::withoutSchoolScope()->where('first_name', 'Scoped')->where('last_name', 'Candidate')->firstOrFail();
    $enrollment = StudentEnrollment::withoutSchoolScope()->where('student_id', $student->id)->firstOrFail();

    // Picks open eligible class (skips other school, wrong program, full class)
    $this->assertDatabaseHas('subject_enrollments', [
        'enrollment_id' => $enrollment->id,
        'subject_id' => $subjectA->id,
        'class_id' => $openEligibleClass->id,
        'section' => 'SEC-OPEN',
    ]);

    // Leaves ONLYOTHER unassigned instead of falling back to Program B
    $this->assertDatabaseHas('subject_enrollments', [
        'enrollment_id' => $enrollment->id,
        'subject_id' => $unassignedSubject->id,
        'class_id' => null,
    ]);
});
