<?php

declare(strict_types=1);

use App\Enums\EnrollStat;
use App\Enums\StudentStatus;
use App\Enums\SubjectEnrolledEnum;
use App\Enums\UserRole;
use App\Models\Classes;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\Room;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

function seedContinuingEnrollmentContext(array $settingOverrides = []): array
{
    $school = School::query()->firstOrCreate(
        ['code' => 'REENROLL-MAIN'],
        ['name' => 'KoAkademy Main Campus', 'is_active' => true],
    );

    GeneralSetting::query()->delete();
    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
        'online_enrollment_enabled' => true,
        ...$settingOverrides,
    ]);

    $course = Course::query()->firstOrCreate(
        ['code' => 'BSIT-CE'],
        [
            'title' => 'Bachelor of Science in Information Technology',
            'department' => 'IT',
            'school_id' => $school->id,
            'lec_per_unit' => 600,
            'lab_per_unit' => 900,
            'miscelaneous' => 3500,
        ],
    );

    $user = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $user->id,
        'student_id' => (string) random_int(20251001, 20259999),
        'first_name' => 'Diego',
        'last_name' => 'Navarro',
        'birth_date' => '2004-06-12',
        'gender' => 'Male',
        'status' => StudentStatus::Enrolled->value,
        'email' => $user->email,
        'course_id' => $course->id,
        'academic_year' => 2,
    ]);

    $passedSubject = Subject::withoutSchoolScope()->firstOrCreate(
        ['school_id' => $school->id, 'course_id' => $course->id, 'code' => 'IT-101'],
        [
            'classification' => SubjectEnrolledEnum::INTERNAL,
            'title' => 'Introduction to Computing',
            'units' => 3,
            'lecture' => 2,
            'laboratory' => 1,
            'academic_year' => 1,
            'semester' => 1,
        ],
    );

    $eligibleSubject = Subject::withoutSchoolScope()->firstOrCreate(
        ['school_id' => $school->id, 'course_id' => $course->id, 'code' => 'IT-201'],
        [
            'classification' => SubjectEnrolledEnum::INTERNAL,
            'title' => 'Data Structures and Algorithms',
            'units' => 3,
            'lecture' => 2,
            'laboratory' => 1,
            'pre_riquisite' => ['IT-101'],
            'academic_year' => 2,
            'semester' => 1,
        ],
    );

    $lockedSubject = Subject::withoutSchoolScope()->firstOrCreate(
        ['school_id' => $school->id, 'course_id' => $course->id, 'code' => 'IT-301'],
        [
            'classification' => SubjectEnrolledEnum::INTERNAL,
            'title' => 'Software Engineering',
            'units' => 3,
            'lecture' => 3,
            'laboratory' => 0,
            'pre_riquisite' => ['IT-201'],
            'academic_year' => 3,
            'semester' => 1,
        ],
    );

    // Past enrollment with passed IT-101
    $pastEnrollment = StudentEnrollment::withoutGlobalScopes()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'status' => EnrollStat::Enrolled->value,
    ]);

    SubjectEnrollment::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'enrollment_id' => $pastEnrollment->id,
        'subject_id' => $passedSubject->id,
        'academic_year' => 1,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'grade' => 1.50,
        'grade_outcome' => 'pass',
    ]);

    $room = Room::query()->firstOrCreate(
        ['name' => 'Lab 101'],
        ['class_code' => 'L101', 'capacity' => 35, 'school_id' => $school->id],
    );

    Classes::query()->create([
        'subject_code' => 'IT-201',
        'section' => 'IT-2A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => '2',
        'room_id' => $room->id,
        'school_id' => $school->id,
        'subject_id' => $eligibleSubject->id,
        'course_codes' => [(string) $course->id],
    ]);

    return compact('school', 'course', 'user', 'student', 'passedSubject', 'eligibleSubject', 'lockedSubject');
}

it('returns filtered continuing enrollment options with prerequisites and open-class flags', function (): void {
    $ctx = seedContinuingEnrollmentContext();
    $ctx['course']->update(['miscelaneous' => '125.75']);
    Sanctum::actingAs($ctx['user'], ['mobile:read']);

    $response = $this->getJson('/api/v1/student/enrollment/options')->assertOk()
        ->assertJsonPath('data.miscellaneous_fee', 125.75);

    $subjects = collect($response->json('data.subjects'));
    expect($response->json('data.can_submit'))->toBeTrue()
        ->and($subjects->pluck('code')->all())->toBe(['IT-201', 'IT-301'])
        ->and($subjects->firstWhere('code', 'IT-201')['prerequisites_met'])->toBeTrue()
        ->and($subjects->firstWhere('code', 'IT-201')['has_open_class'])->toBeTrue()
        ->and($subjects->firstWhere('code', 'IT-201')['recommended'])->toBeTrue()
        ->and($subjects->firstWhere('code', 'IT-301')['prerequisites_met'])->toBeFalse()
        ->and($subjects->firstWhere('code', 'IT-301')['missing_prerequisites'])->toBe(['IT-201'])
        ->and($response->json('data.recommended_subject_ids'))->toBe([$ctx['eligibleSubject']->id]);
});

it('submits continuing student re-enrollment, creates pending enrollment and transitions portal to in_progress', function (): void {
    $ctx = seedContinuingEnrollmentContext();
    $ctx['course']->update(['miscelaneous' => '125.75']);
    Sanctum::actingAs($ctx['user'], ['mobile:read', 'mobile:write']);

    $submit = $this->postJson('/api/v1/student/enrollment/submit', [
        'subject_ids' => [$ctx['eligibleSubject']->id],
        'academic_year' => 2,
        'remarks' => 'Morning schedule preferred if available.',
    ])->assertCreated();

    $enrollmentId = (int) $submit->json('data.enrollment_id');
    expect($enrollmentId)->toBeGreaterThan(0)
        ->and($submit->json('data.subjects_count'))->toBe(1)
        ->and($submit->json('data.total_units'))->toBe(3)
        ->and($submit->json('data.enrollment_status.state'))->toBe('in_progress')
        ->and($submit->json('data.enrollment_status.journey.current_step'))->toBe(2);

    $enrollment = StudentEnrollment::withoutGlobalScopes()->with(['subjectsEnrolled', 'studentTuition'])->find($enrollmentId);
    expect($enrollment)->not->toBeNull()
        ->and($enrollment->subjectsEnrolled)->toHaveCount(1)
        ->and($enrollment->remarks)->toBe('Morning schedule preferred if available.')
        ->and($enrollment->studentTuition)->not->toBeNull()
        ->and((float) $enrollment->studentTuition->total_miscelaneous_fees)->toBe(125.75);

    // Portal immediately reflects in_progress state
    $this->getJson('/api/v1/student/portal')
        ->assertOk()
        ->assertJsonPath('data.enrollment_state', 'in_progress')
        ->assertJsonPath('data.enrollment_status.can_self_enroll', false);

    // Duplicate submission is rejected
    $this->postJson('/api/v1/student/enrollment/submit', [
        'subject_ids' => [$ctx['eligibleSubject']->id],
    ])->assertUnprocessable();
});

it('rejects unmet prerequisites, already-passed subjects, blocking holds, and disabled online enrollment', function (): void {
    $ctx = seedContinuingEnrollmentContext();
    Sanctum::actingAs($ctx['user'], ['mobile:read', 'mobile:write']);

    // Unmet prerequisite
    $this->postJson('/api/v1/student/enrollment/submit', [
        'subject_ids' => [$ctx['lockedSubject']->id],
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'ENROLLMENT_REJECTED');

    // Already passed subject
    $this->postJson('/api/v1/student/enrollment/submit', [
        'subject_ids' => [$ctx['passedSubject']->id],
    ])->assertUnprocessable();

    // Blocking hold
    StudentHold::query()->create([
        'school_id' => $ctx['school']->id,
        'student_id' => $ctx['student']->id,
        'office' => 'registrar',
        'hold_type' => 'document',
        'severity' => StudentHold::SeverityBlocking,
        'blocks_enrollment' => true,
        'title' => 'Registrar Clearance Hold',
        'reason' => 'Submit Form 137.',
        'status' => StudentHold::StatusActive,
        'placed_at' => now(),
    ]);

    $this->postJson('/api/v1/student/enrollment/submit', [
        'subject_ids' => [$ctx['eligibleSubject']->id],
    ])->assertUnprocessable();
});

it('rejects continuing enrollment when online enrollment is disabled', function (): void {
    $ctxDisabled = seedContinuingEnrollmentContext(['online_enrollment_enabled' => false]);
    Sanctum::actingAs($ctxDisabled['user'], ['mobile:read', 'mobile:write']);

    $this->postJson('/api/v1/student/enrollment/submit', [
        'subject_ids' => [$ctxDisabled['eligibleSubject']->id],
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'ENROLLMENT_REJECTED');
});

it('rejects non-student users on continuing enrollment endpoints', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    Sanctum::actingAs($admin, ['mobile:read', 'mobile:write']);

    $this->getJson('/api/v1/student/enrollment/options')->assertForbidden();
    $this->postJson('/api/v1/student/enrollment/submit', [
        'subject_ids' => [1],
    ])->assertForbidden();
});
