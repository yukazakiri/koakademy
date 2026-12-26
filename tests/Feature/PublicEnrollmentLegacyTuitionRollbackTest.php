<?php

declare(strict_types=1);

use App\Exceptions\LegacyTuitionCreationException;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Department;
use App\Models\EnrollmentConsentRecord;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Services\StudentConfigurationService;
use App\Services\StudentContinuingEnrollmentService;
use App\Services\TenantContext;

beforeEach(function (): void {
    $this->school = School::factory()->create(['name' => 'Rollback Test School']);
    app(TenantContext::class)->setCurrentSchool($this->school);
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true));
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $this->school->id);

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
});

function applicantSubmissionPayload(Course $course, array $overrides = []): array
{
    return [
        'first_name' => 'Rollback',
        'last_name' => 'Applicant',
        'email' => 'rollback.applicant@example.com',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2001-05-10',
        'gender' => 'female',
        'nationality' => 'Filipino',
        'address' => '123 Rollback St',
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
        ...$overrides,
    ];
}

it('rolls back public applicant enrollment, subjects, and class rows when legacy tuition creation fails before insertion', function (): void {
    // Missing miscellaneous fee triggers ValidationException inside LegacyEnrollmentWorkflowAdapter::createStudentTuition before insert
    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'department' => 'TESDA',
        'is_active' => true,
        'lec_per_unit' => 500,
        'lab_per_unit' => 1000,
        'miscelaneous' => null,
    ]);

    $subject = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'code' => 'RB-101',
        'academic_year' => 1,
        'semester' => 1,
    ]);

    Classes::factory()->create([
        'school_id' => $this->school->id,
        'subject_id' => $subject->id,
        'subject_ids' => [$subject->id],
        'subject_code' => 'RB-101',
        'academic_year' => 1,
        'semester' => 1,
        'school_year' => '2035 - 2036',
        'course_codes' => [$course->id],
        'maximum_slots' => 40,
    ]);

    $this->post(route('enrollment.store'), applicantSubmissionPayload($course))
        ->assertRedirect()
        ->assertSessionHas('flash.error')
        ->assertSessionMissing('flash.success');

    expect(Student::withoutSchoolScope()->where('email', 'rollback.applicant@example.com')->count())->toBe(0)
        ->and(StudentEnrollment::withoutSchoolScope()->count())->toBe(0)
        ->and(SubjectEnrollment::withoutSchoolScope()->count())->toBe(0)
        ->and(ClassEnrollment::withoutSchoolScope()->count())->toBe(0)
        ->and(StudentTuition::query()->count())->toBe(0)
        ->and(EnrollmentConsentRecord::query()->count())->toBe(0);
});

it('rolls back public applicant enrollment and inserted tuition when balance synchronization fails', function (): void {
    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'department' => 'TESDA',
        'is_active' => true,
        'lec_per_unit' => 500,
        'lab_per_unit' => 1000,
        'miscelaneous' => 3500,
    ]);

    $subject = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'code' => 'RB-SYNC',
        'academic_year' => 1,
        'semester' => 1,
    ]);

    Classes::factory()->create([
        'school_id' => $this->school->id,
        'subject_id' => $subject->id,
        'subject_ids' => [$subject->id],
        'subject_code' => 'RB-SYNC',
        'academic_year' => 1,
        'semester' => 1,
        'school_year' => '2035 - 2036',
        'course_codes' => [$course->id],
        'maximum_slots' => 40,
    ]);

    $shouldFailSync = true;
    StudentTuition::created(static function () use (&$shouldFailSync): void {
        if ($shouldFailSync) {
            throw new RuntimeException('Simulated balance sync outage');
        }
    });

    $this->post(route('enrollment.store'), applicantSubmissionPayload($course, ['email' => 'rollback.sync@example.com']))
        ->assertRedirect()
        ->assertSessionHas('flash.error')
        ->assertSessionMissing('flash.success');
    $shouldFailSync = false;

    expect(Student::withoutSchoolScope()->where('email', 'rollback.sync@example.com')->count())->toBe(0)
        ->and(StudentEnrollment::withoutSchoolScope()->count())->toBe(0)
        ->and(SubjectEnrollment::withoutSchoolScope()->count())->toBe(0)
        ->and(ClassEnrollment::withoutSchoolScope()->count())->toBe(0)
        ->and(StudentTuition::query()->count())->toBe(0);
});

it('preserves intentionally unassessed applicant workflows when no subjects are auto-assigned', function (): void {
    // Course with no subjects for year 1 sem 1 (and even unconfigured misc fee) still commits student + unassessed enrollment
    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'department' => 'TESDA',
        'is_active' => true,
        'miscelaneous' => null,
    ]);

    $this->post(route('enrollment.store'), applicantSubmissionPayload($course, ['email' => 'unassessed.applicant@example.com']))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    $student = Student::withoutSchoolScope()->where('email', 'unassessed.applicant@example.com')->first();
    expect($student)->not->toBeNull()
        ->and(StudentEnrollment::withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(1)
        ->and(SubjectEnrollment::withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(0)
        ->and(StudentTuition::query()->where('student_id', $student->id)->count())->toBe(0);
});

it('commits public applicant enrollment, subjects, classes, and tuition when assessment succeeds', function (): void {
    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'department' => 'TESDA',
        'is_active' => true,
        'lec_per_unit' => 500,
        'lab_per_unit' => 1000,
        'miscelaneous' => 3500,
    ]);

    $subject = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'code' => 'OK-101',
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    Classes::factory()->create([
        'school_id' => $this->school->id,
        'subject_id' => $subject->id,
        'subject_ids' => [$subject->id],
        'subject_code' => 'OK-101',
        'academic_year' => 1,
        'semester' => 1,
        'school_year' => '2035 - 2036',
        'course_codes' => [$course->id],
        'maximum_slots' => 40,
    ]);

    $this->post(route('enrollment.store'), applicantSubmissionPayload($course, ['email' => 'happy.applicant@example.com']))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    $student = Student::withoutSchoolScope()->where('email', 'happy.applicant@example.com')->firstOrFail();
    expect(StudentEnrollment::withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(1)
        ->and(SubjectEnrollment::withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(1)
        ->and(ClassEnrollment::withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(1)
        ->and(StudentTuition::query()->where('student_id', $student->id)->count())->toBe(1);
});

it('rolls back public continuing enrollment on failure before tuition insert and during balance sync, while allowing successful submissions', function (): void {
    $department = Department::factory()->forSchool($this->school)->create();
    $unconfiguredCourse = Course::factory()->create([
        'school_id' => $this->school->id,
        'department_id' => $department->id,
        'is_active' => true,
        'miscelaneous' => null,
    ]);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $unconfiguredCourse->id,
        'email' => 'continuing.rb@example.com',
        'student_id' => '2026-5001',
        'academic_year' => 1,
    ]);

    $subject = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $unconfiguredCourse->id,
        'academic_year' => 2,
        'semester' => 1,
    ]);

    $continuingPayload = [
        'email' => 'continuing.rb@example.com',
        'student_id' => '2026-5001',
        'academic_year' => 2,
        'subjects' => [
            [
                'subject_id' => $subject->id,
                'is_modular' => false,
                'lecture_fee' => 1500,
                'laboratory_fee' => 0,
                'enrolled_lecture_units' => 3,
                'enrolled_laboratory_units' => 0,
            ],
        ],
        'consent' => true,
    ];

    $issueProof = function () use ($student): string {
        Illuminate\Support\Facades\Mail::fake();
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
        ])->assertOk()->assertJsonPath('matched', true);

        return (string) $lookup->json('submit_proof');
    };

    // 1. Failure before tuition insert -> rolls back enrollment & subjects
    $this->post(route('enrollment.continuing.store'), [...$continuingPayload, 'proof_token' => $issueProof()])
        ->assertRedirect()
        ->assertSessionHas('flash.error')
        ->assertSessionMissing('flash.success');

    expect(StudentEnrollment::withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(0)
        ->and(SubjectEnrollment::withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(0)
        ->and(StudentTuition::query()->where('student_id', $student->id)->count())->toBe(0);

    // 2. Failure during post-insert balance sync (after StudentTuition::create) -> rolls back enrollment, subjects, and tuition
    $unconfiguredCourse->update(['miscelaneous' => 3500]);

    $failContinuingSync = true;
    StudentTuition::created(static function () use (&$failContinuingSync): void {
        if ($failContinuingSync) {
            throw new RuntimeException('Simulated continuing sync failure');
        }
    });

    $this->post(route('enrollment.continuing.store'), [...$continuingPayload, 'proof_token' => $issueProof()])
        ->assertRedirect()
        ->assertSessionHas('flash.error')
        ->assertSessionMissing('flash.success');
    $failContinuingSync = false;

    expect(StudentEnrollment::withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(0)
        ->and(SubjectEnrollment::withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(0)
        ->and(StudentTuition::query()->where('student_id', $student->id)->count())->toBe(0);

    // 3. Without failure -> happy path succeeds
    $this->post(route('enrollment.continuing.store'), [...$continuingPayload, 'proof_token' => $issueProof()])
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    expect(StudentEnrollment::withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(1)
        ->and(SubjectEnrollment::withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(1)
        ->and(StudentTuition::query()->where('student_id', $student->id)->count())->toBe(1);
});

it('rolls back portal continuing enrollment when legacy tuition creation returns null', function (): void {
    GeneralSetting::query()->update(['online_enrollment_enabled' => true]);

    $department = Department::factory()->forSchool($this->school)->create();
    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'department_id' => $department->id,
        'is_active' => true,
        'miscelaneous' => null,
    ]);

    $actor = App\Models\User::factory()->create(['school_id' => $this->school->id]);
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'user_id' => $actor->id,
        'email' => 'portal.rb@example.com',
        'student_id' => '2026-5002',
        'academic_year' => 1,
        'status' => App\Enums\StudentStatus::Enrolled->value,
    ]);

    $subject = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $course->id,
        'lecture' => 3,
        'laboratory' => 0,
        'units' => 3,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    expect(fn () => app(StudentContinuingEnrollmentService::class)->submit(
        student: $student,
        actor: $actor,
        subjectIds: [$subject->id],
        academicYear: 1,
    ))->toThrow(LegacyTuitionCreationException::class);

    expect(StudentEnrollment::withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(0)
        ->and(SubjectEnrollment::withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(0)
        ->and(StudentTuition::query()->where('student_id', $student->id)->count())->toBe(0);
});
