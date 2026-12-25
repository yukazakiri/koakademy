<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentClassWaitlist;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\EnrollmentWaitlistService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\withoutVite;

beforeEach(function (): void {
    withoutVite();
    GeneralSetting::factory()->create([
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-30',
        'semester' => 1,
    ]);
});

/**
 * @return array{
 *     school: School,
 *     otherSchool: School,
 *     admin: User,
 *     courseA: Course,
 *     courseB: Course,
 *     subjectA: Subject,
 *     subjectB: Subject,
 *     student: Student,
 *     enrollment: StudentEnrollment,
 *     subjectEnrollment: SubjectEnrollment,
 *     class: Classes
 * }
 */
function makeCompatibilityFixture(?int $schoolIdOverride = null): array
{
    $school = School::factory()->create(['is_active' => true]);
    $otherSchool = School::factory()->create(['is_active' => true]);
    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $school->id,
    ]);

    $courseA = Course::factory()->create(['school_id' => $school->id, 'code' => 'BSIT']);
    $courseB = Course::factory()->create(['school_id' => $school->id, 'code' => 'BSCS']);
    $subjectA = Subject::factory()->create(['school_id' => $school->id, 'course_id' => $courseA->id, 'code' => 'IT101']);
    $subjectB = Subject::factory()->create(['school_id' => $school->id, 'course_id' => $courseB->id, 'code' => 'CS101']);

    $student = Student::factory()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'course_id' => $courseA->id,
    ]);

    $enrollmentSchoolId = $schoolIdOverride ?? $school->id;

    $enrollment = StudentEnrollment::factory()->create([
        'school_id' => $enrollmentSchoolId,
        'student_id' => $student->id,
        'course_id' => $courseA->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);

    $subjectEnrollment = SubjectEnrollment::query()->create([
        'school_id' => $enrollmentSchoolId,
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $subjectA->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);

    $class = Classes::factory()->create([
        'school_id' => $school->id,
        'subject_id' => $subjectA->id,
        'subject_code' => 'IT101',
        'subject_ids' => [$subjectA->id],
        'course_codes' => [$courseA->id],
        'section' => 'BSIT-1A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 30,
    ]);

    return compact(
        'school',
        'otherSchool',
        'admin',
        'courseA',
        'courseB',
        'subjectA',
        'subjectB',
        'student',
        'enrollment',
        'subjectEnrollment',
        'class',
    );
}

/**
 * Assert that a rejected assignment or promotion performed no writes.
 */
function expectUnchangedWaitlistState(array $fixture, ?EnrollmentClassWaitlist $waitlist = null): void
{
    expect(ClassEnrollment::withoutSchoolScope()->where('student_id', $fixture['student']->id)->exists())->toBeFalse()
        ->and($fixture['subjectEnrollment']->fresh()->class_id)->toBeNull()
        ->and($fixture['subjectEnrollment']->fresh()->section)->toBeNull();

    if ($waitlist instanceof EnrollmentClassWaitlist) {
        $fresh = EnrollmentClassWaitlist::withoutSchoolScope()->findOrFail($waitlist->id);
        expect($fresh->status)->toBe(EnrollmentClassWaitlist::StatusWaiting)
            ->and($fresh->promoted_class_id)->toBeNull()
            ->and($fresh->promoted_by)->toBeNull()
            ->and($fresh->promoted_at)->toBeNull();
    }
}

it('rejects incompatible target classes before writing across manual assign, promote, api, and class workspace', function (string $mismatch): void {
    $fixture = makeCompatibilityFixture();
    $globalAdmin = User::factory()->create(['role' => UserRole::SuperAdmin, 'school_id' => null]);
    $service = app(EnrollmentWaitlistService::class);
    $waitlist = $service->addToWaitlist($fixture['subjectEnrollment'], $fixture['admin']);

    $targetClass = match ($mismatch) {
        'wrong_subject' => Classes::factory()->create([
            'school_id' => $fixture['school']->id,
            'subject_id' => $fixture['subjectB']->id,
            'subject_code' => 'CS101',
            'subject_ids' => [$fixture['subjectB']->id],
            'course_codes' => [$fixture['courseA']->id],
            'section' => 'WRONG-SUBJ',
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'maximum_slots' => 30,
        ]),
        'same_code_different_subject_id' => Classes::factory()->create([
            'school_id' => $fixture['school']->id,
            'subject_id' => Subject::factory()->create([
                'school_id' => $fixture['school']->id,
                'course_id' => $fixture['courseB']->id,
                'code' => 'IT101',
            ])->id,
            'subject_code' => 'IT101',
            'subject_ids' => [Subject::query()->where('code', 'IT101')->where('course_id', $fixture['courseB']->id)->value('id')],
            'course_codes' => [$fixture['courseA']->id],
            'section' => 'SAME-CODE-OTHER-ID',
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'maximum_slots' => 30,
        ]),
        'wrong_program' => Classes::factory()->create([
            'school_id' => $fixture['school']->id,
            'subject_id' => $fixture['subjectA']->id,
            'subject_code' => 'IT101',
            'subject_ids' => [$fixture['subjectA']->id],
            'course_codes' => [$fixture['courseB']->id],
            'section' => 'WRONG-PROG',
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'maximum_slots' => 30,
        ]),
        'wrong_year' => Classes::factory()->create([
            'school_id' => $fixture['school']->id,
            'subject_id' => $fixture['subjectA']->id,
            'subject_code' => 'IT101',
            'subject_ids' => [$fixture['subjectA']->id],
            'course_codes' => [$fixture['courseA']->id],
            'section' => 'OLD-YEAR',
            'school_year' => '2024 - 2025',
            'semester' => 1,
            'maximum_slots' => 30,
        ]),
        'wrong_semester' => Classes::factory()->create([
            'school_id' => $fixture['school']->id,
            'subject_id' => $fixture['subjectA']->id,
            'subject_code' => 'IT101',
            'subject_ids' => [$fixture['subjectA']->id],
            'course_codes' => [$fixture['courseA']->id],
            'section' => 'WRONG-SEM',
            'school_year' => '2025 - 2026',
            'semester' => 2,
            'maximum_slots' => 30,
        ]),
        'wrong_school' => Classes::factory()->create([
            'school_id' => $fixture['otherSchool']->id,
            'subject_id' => $fixture['subjectA']->id,
            'subject_code' => 'IT101',
            'subject_ids' => [$fixture['subjectA']->id],
            'course_codes' => [$fixture['courseA']->id],
            'section' => 'OTHER-SCHOOL-SECRET',
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'maximum_slots' => 30,
        ]),
        'null_school_class' => Classes::factory()->create([
            'school_id' => null,
            'subject_id' => $fixture['subjectA']->id,
            'subject_code' => 'IT101',
            'subject_ids' => [$fixture['subjectA']->id],
            'course_codes' => [$fixture['courseA']->id],
            'section' => 'UNSCOPED-CLASS',
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'maximum_slots' => 30,
        ]),
        'soft_deleted_class' => tap(Classes::factory()->create([
            'school_id' => $fixture['school']->id,
            'subject_id' => $fixture['subjectA']->id,
            'subject_code' => 'IT101',
            'subject_ids' => [$fixture['subjectA']->id],
            'course_codes' => [$fixture['courseA']->id],
            'section' => 'ARCHIVED-CLASS',
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'maximum_slots' => 30,
        ]), fn (Classes $class) => $class->delete()),
    };

    expect(fn () => $service->assignClass($fixture['subjectEnrollment'], $targetClass, $globalAdmin))
        ->toThrow(RuntimeException::class, EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE);
    expectUnchangedWaitlistState($fixture, $waitlist);

    expect(fn () => $service->promoteWaitlist($waitlist, $globalAdmin, (int) $targetClass->id))
        ->toThrow(RuntimeException::class, EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE);
    expectUnchangedWaitlistState($fixture, $waitlist);

    expect(fn () => $service->addToWaitlist($fixture['subjectEnrollment'], $globalAdmin, (int) $targetClass->id))
        ->toThrow(RuntimeException::class, EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE);

    // Direct HTTP web assign and promote (bypassing UI options)
    $this->actingAs($fixture['admin'])
        ->post(portalUrlForAdministrators("/administrators/enrollments/waitlists/assign/{$fixture['subjectEnrollment']->id}"), [
            'class_id' => $targetClass->id,
        ])
        ->assertRedirect()
        ->assertSessionHas('flash.error', EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE);
    expectUnchangedWaitlistState($fixture, $waitlist);

    $this->actingAs($fixture['admin'])
        ->post(portalUrlForAdministrators("/administrators/enrollments/waitlists/{$waitlist->id}/promote"), [
            'class_id' => $targetClass->id,
        ])
        ->assertRedirect()
        ->assertSessionHas('flash.error', EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE);
    expectUnchangedWaitlistState($fixture, $waitlist);

    // Direct API assign and promote
    $this->actingAs($globalAdmin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/waitlists/{$fixture['subjectEnrollment']->id}/assign", [
            'class_id' => $targetClass->id,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('message', EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE);
    expectUnchangedWaitlistState($fixture, $waitlist);

    $this->actingAs($globalAdmin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/waitlists/{$waitlist->id}/promote", [
            'target_class_id' => $targetClass->id,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('message', EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE);
    expectUnchangedWaitlistState($fixture, $waitlist);

    if (! $targetClass->trashed()) {
        $workspaceResponse = $this->actingAs($globalAdmin)
            ->postJson(portalUrlForAdministrators("/administrators/classes/{$targetClass->id}/waitlist/promote"), [
                'waitlist_id' => $waitlist->id,
            ]);

        $workspaceResponse->assertUnprocessable()
            ->assertJsonPath('promoted_count', 0)
            ->assertJsonPath('message', EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE);
        expect($workspaceResponse->json('message'))->not->toContain('OTHER-SCHOOL-SECRET');
        expectUnchangedWaitlistState($fixture, $waitlist);
    }
})->with([
    'wrong_subject',
    'same_code_different_subject_id',
    'wrong_program',
    'wrong_year',
    'wrong_semester',
    'wrong_school',
    'null_school_class',
    'soft_deleted_class',
]);

it('does not leak class existence for nonexistent, soft-deleted, or cross-school ids', function (): void {
    $fixture = makeCompatibilityFixture();
    $service = app(EnrollmentWaitlistService::class);
    $waitlist = $service->addToWaitlist($fixture['subjectEnrollment'], $fixture['admin']);

    $otherSchoolClass = Classes::factory()->create([
        'school_id' => $fixture['otherSchool']->id,
        'subject_id' => $fixture['subjectA']->id,
        'subject_code' => 'IT101',
        'subject_ids' => [$fixture['subjectA']->id],
        'course_codes' => [$fixture['courseA']->id],
        'section' => 'SECRET-SEC',
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);

    foreach ([999999, $otherSchoolClass->id] as $classId) {
        $this->actingAs($fixture['admin'], 'sanctum')
            ->postJson("/api/v1/admin/enrollments/waitlists/{$fixture['subjectEnrollment']->id}/assign", [
                'class_id' => $classId,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('message', EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE);

        $this->actingAs($fixture['admin'], 'sanctum')
            ->postJson("/api/v1/admin/enrollments/waitlists/{$waitlist->id}/promote", [
                'target_class_id' => $classId,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('message', EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE);
    }

    expectUnchangedWaitlistState($fixture, $waitlist);
});

it('rejects attaching a tenantless enrollment to a school-scoped class', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $globalAdmin = User::factory()->create(['role' => UserRole::SuperAdmin, 'school_id' => null]);
    $course = Course::factory()->create(['school_id' => null, 'code' => 'BSIT']);
    $subject = Subject::factory()->create(['school_id' => null, 'course_id' => $course->id, 'code' => 'IT101']);
    $student = Student::factory()->create(['course_id' => $course->id]);

    $enrollment = StudentEnrollment::factory()->create([
        'school_id' => null,
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);
    $subjectEnrollment = SubjectEnrollment::query()->create([
        'school_id' => null,
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    $schoolClass = Classes::factory()->create([
        'school_id' => $school->id,
        'subject_id' => $subject->id,
        'subject_code' => 'IT101',
        'subject_ids' => [$subject->id],
        'course_codes' => [$course->id],
        'section' => 'SCOPED-1A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);

    $service = app(EnrollmentWaitlistService::class);
    $waitlist = $service->addToWaitlist($subjectEnrollment, $globalAdmin);

    expect(fn () => $service->promoteWaitlist($waitlist, $globalAdmin, (int) $schoolClass->id))
        ->toThrow(RuntimeException::class, EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE);

    expect(ClassEnrollment::withoutSchoolScope()->where('student_id', $student->id)->exists())->toBeFalse()
        ->and($waitlist->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting);
});

it('allows matching cross-listed classes with normalized academic periods across assignment and promotion paths', function (): void {
    $fixture = makeCompatibilityFixture();
    $service = app(EnrollmentWaitlistService::class);

    $crossListedByIds = Classes::factory()->create([
        'school_id' => $fixture['school']->id,
        'subject_id' => $fixture['subjectB']->id,
        'subject_code' => 'IT101, CS101',
        'subject_ids' => [$fixture['subjectA']->id, $fixture['subjectB']->id],
        'course_codes' => [(string) $fixture['courseB']->id, (string) $fixture['courseA']->id],
        'section' => 'XLIST-IDS',
        'school_year' => ' 2025-2026 ',
        'semester' => 1,
        'maximum_slots' => 30,
    ]);

    $crossListedByCodes = Classes::factory()->create([
        'school_id' => $fixture['school']->id,
        'subject_id' => null,
        'subject_code' => 'CS101, IT101',
        'subject_ids' => [],
        'course_codes' => [$fixture['courseB']->id, $fixture['courseA']->id],
        'section' => 'XLIST-CODES',
        'school_year' => '2025-2026',
        'semester' => 1,
        'maximum_slots' => 30,
    ]);

    $waitlistA = $service->addToWaitlist($fixture['subjectEnrollment'], $fixture['admin'], (int) $crossListedByIds->id);
    expect($waitlistA->school_id)->toBe($fixture['school']->id);

    $this->actingAs($fixture['admin'])
        ->postJson(portalUrlForAdministrators("/administrators/classes/{$crossListedByIds->id}/waitlist/promote"), [
            'waitlist_id' => $waitlistA->id,
        ])
        ->assertSuccessful()
        ->assertJsonPath('promoted_count', 1)
        ->assertJsonPath('promoted.0.promoted_class_id', $crossListedByIds->id);

    expect($waitlistA->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusPromoted)
        ->and($fixture['subjectEnrollment']->fresh()->class_id)->toBe($crossListedByIds->id)
        ->and($fixture['subjectEnrollment']->fresh()->section)->toBe('XLIST-IDS')
        ->and(ClassEnrollment::withoutSchoolScope()
            ->where('student_id', $fixture['student']->id)
            ->where('class_id', $crossListedByIds->id)
            ->where('status', true)
            ->exists())->toBeTrue();

    // Second student uses comma-separated cross-listed subject_code with normalized compact year via manual assign
    $studentB = Student::factory()->create([
        'school_id' => $fixture['school']->id,
        'institution_id' => $fixture['school']->id,
        'course_id' => $fixture['courseA']->id,
    ]);
    $enrollmentB = StudentEnrollment::factory()->create([
        'school_id' => $fixture['school']->id,
        'student_id' => $studentB->id,
        'course_id' => $fixture['courseA']->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);
    $subjectEnrollmentB = SubjectEnrollment::query()->create([
        'school_id' => $fixture['school']->id,
        'enrollment_id' => $enrollmentB->id,
        'student_id' => $studentB->id,
        'subject_id' => $fixture['subjectA']->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);

    $this->actingAs($fixture['admin'])
        ->post(portalUrlForAdministrators("/administrators/enrollments/waitlists/assign/{$subjectEnrollmentB->id}"), [
            'class_id' => $crossListedByCodes->id,
        ])
        ->assertRedirect()
        ->assertSessionHas('flash.success');

    expect($subjectEnrollmentB->fresh()->class_id)->toBe($crossListedByCodes->id)
        ->and(ClassEnrollment::withoutSchoolScope()
            ->where('student_id', $studentB->id)
            ->where('class_id', $crossListedByCodes->id)
            ->where('status', true)
            ->exists())->toBeTrue();
});

it('rejects a stored preferred class that became incompatible or inactive instead of silently attaching it', function (): void {
    $fixture = makeCompatibilityFixture();
    $service = app(EnrollmentWaitlistService::class);
    $waitlist = $service->addToWaitlist($fixture['subjectEnrollment'], $fixture['admin'], (int) $fixture['class']->id);

    // Mutate the preferred class into a prior term after the student joined the queue
    $fixture['class']->forceFill(['school_year' => '2024 - 2025'])->saveQuietly();

    expect(fn () => $service->promoteWaitlist($waitlist, $fixture['admin']))
        ->toThrow(RuntimeException::class, EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE);
    expectUnchangedWaitlistState($fixture, $waitlist);

    // Also reject when the preferred class is soft-deleted
    $fixture['class']->forceFill(['school_year' => '2025 - 2026'])->saveQuietly();
    $fixture['class']->delete();

    expect(fn () => $service->promoteWaitlist($waitlist, $fixture['admin']))
        ->toThrow(RuntimeException::class, EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE);
    expectUnchangedWaitlistState($fixture, $waitlist);
});

it('rejects stale waitlist entries and inactive enrollments before writing', function (): void {
    $fixture = makeCompatibilityFixture();
    $service = app(EnrollmentWaitlistService::class);
    $waitlist = $service->addToWaitlist($fixture['subjectEnrollment'], $fixture['admin']);

    // Cancelled waitlist entry cannot be promoted
    $service->cancelWaitlist($waitlist);
    expect(fn () => $service->promoteWaitlist($waitlist->fresh(), $fixture['admin'], (int) $fixture['class']->id))
        ->toThrow(RuntimeException::class, 'Only waiting entries can be promoted.');
    expect(ClassEnrollment::withoutSchoolScope()->where('student_id', $fixture['student']->id)->exists())->toBeFalse();

    // Abandoned parent enrollment cannot be assigned directly
    $fixture['enrollment']->forceFill(['terminal_outcome' => 'withdrawn'])->saveQuietly();
    expect(fn () => $service->assignClass($fixture['subjectEnrollment'], $fixture['class'], $fixture['admin']))
        ->toThrow(RuntimeException::class, 'no longer active');
    expect(ClassEnrollment::withoutSchoolScope()->where('student_id', $fixture['student']->id)->exists())->toBeFalse()
        ->and($fixture['subjectEnrollment']->fresh()->class_id)->toBeNull();

    // Soft-deleted parent enrollment cannot be assigned directly
    $fixture['enrollment']->forceFill(['terminal_outcome' => null])->saveQuietly();
    $fixture['enrollment']->delete();
    expect(fn () => $service->assignClass($fixture['subjectEnrollment'], $fixture['class'], $fixture['admin']))
        ->toThrow(RuntimeException::class, 'no longer active');
    expect(ClassEnrollment::withoutSchoolScope()->where('student_id', $fixture['student']->id)->exists())->toBeFalse();

    // Mismatched parent enrollment term cannot be assigned directly
    $fixture['enrollment']->restore();
    $fixture['enrollment']->forceFill(['semester' => 2])->saveQuietly();
    expect(fn () => $service->assignClass($fixture['subjectEnrollment'], $fixture['class'], $fixture['admin']))
        ->toThrow(RuntimeException::class, 'no longer matches the student enrollment term');
    expect(ClassEnrollment::withoutSchoolScope()->where('student_id', $fixture['student']->id)->exists())->toBeFalse();
});

it('never selects a cross-school class during automatic waitlist promotion', function (): void {
    $fixture = makeCompatibilityFixture();
    $globalAdmin = User::factory()->create(['role' => UserRole::SuperAdmin, 'school_id' => null]);
    $service = app(EnrollmentWaitlistService::class);
    $waitlist = $service->addToWaitlist($fixture['subjectEnrollment'], $fixture['admin']);

    // Other school has an emptier section with matching subject code and course code
    Classes::factory()->create([
        'school_id' => $fixture['otherSchool']->id,
        'subject_id' => $fixture['subjectA']->id,
        'subject_code' => 'IT101',
        'subject_ids' => [$fixture['subjectA']->id],
        'course_codes' => [$fixture['courseA']->id],
        'section' => 'OTHER-OPEN',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 50,
    ]);

    // Remove the school's own class so only the cross-school class exists
    $fixture['class']->delete();

    expect(fn () => $service->promoteWaitlist($waitlist, $globalAdmin))
        ->toThrow(RuntimeException::class, 'No open section is currently available for this subject.');
    expectUnchangedWaitlistState($fixture, $waitlist);
});

it('preserves authorized fifo overrides on compatible classes but does not record them for incompatible targets', function (): void {
    $fixture = makeCompatibilityFixture();
    $service = app(EnrollmentWaitlistService::class);
    $first = $service->addToWaitlist($fixture['subjectEnrollment'], $fixture['admin']);

    $studentB = Student::factory()->create([
        'school_id' => $fixture['school']->id,
        'institution_id' => $fixture['school']->id,
        'course_id' => $fixture['courseA']->id,
    ]);
    $enrollmentB = StudentEnrollment::factory()->create([
        'school_id' => $fixture['school']->id,
        'student_id' => $studentB->id,
        'course_id' => $fixture['courseA']->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);
    $subjectEnrollmentB = SubjectEnrollment::query()->create([
        'school_id' => $fixture['school']->id,
        'enrollment_id' => $enrollmentB->id,
        'student_id' => $studentB->id,
        'subject_id' => $fixture['subjectA']->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    $second = $service->addToWaitlist($subjectEnrollmentB, $fixture['admin']);

    $wrongTermClass = Classes::factory()->create([
        'school_id' => $fixture['school']->id,
        'subject_id' => $fixture['subjectA']->id,
        'subject_code' => 'IT101',
        'subject_ids' => [$fixture['subjectA']->id],
        'course_codes' => [$fixture['courseA']->id],
        'section' => 'OLD-TERM',
        'school_year' => '2024 - 2025',
        'semester' => 1,
        'maximum_slots' => 30,
    ]);

    expect(fn () => $service->promoteWaitlist($second, $fixture['admin'], (int) $wrongTermClass->id, false, 'Approved exception by registrar'))
        ->toThrow(RuntimeException::class, EnrollmentWaitlistService::INCOMPATIBLE_CLASS_MESSAGE);

    expect($second->fresh()->fifo_override_reason)->toBeNull()
        ->and($second->fresh()->fifo_overridden_by)->toBeNull()
        ->and($first->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting);

    $promoted = $service->promoteWaitlist($second->fresh(), $fixture['admin'], (int) $fixture['class']->id, false, 'Approved exception by registrar');
    expect($promoted->status)->toBe(EnrollmentClassWaitlist::StatusPromoted)
        ->and($promoted->fifo_override_reason)->toBe('Approved exception by registrar')
        ->and($promoted->fifo_overridden_by)->toBe($fixture['admin']->id);
});

it('rolls back class enrollment and subject enrollment atomically when updating the waitlist fails', function (): void {
    $fixture = makeCompatibilityFixture();
    $service = app(EnrollmentWaitlistService::class);
    $waitlist = $service->addToWaitlist($fixture['subjectEnrollment'], $fixture['admin']);

    DB::unprepared(<<<'SQL'
        CREATE TRIGGER fail_waitlist_promotion
        BEFORE UPDATE ON enrollment_class_waitlists
        WHEN NEW.status = 'promoted'
        BEGIN
            SELECT RAISE(ABORT, 'simulated waitlist failure');
        END;
    SQL);

    try {
        expect(fn () => $service->promoteWaitlist($waitlist, $fixture['admin'], (int) $fixture['class']->id))
            ->toThrow(QueryException::class, 'simulated waitlist failure');
    } finally {
        DB::unprepared('DROP TRIGGER IF EXISTS fail_waitlist_promotion;');
    }

    expectUnchangedWaitlistState($fixture, $waitlist);
});
