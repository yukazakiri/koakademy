<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentClassWaitlist;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\EnrollmentWaitlistService;
use Illuminate\Database\UniqueConstraintViolationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * @return array{
 *     admin: User,
 *     course: Course,
 *     subject: Subject,
 *     class: Classes,
 *     entries: list<array{student: Student, enrollment: StudentEnrollment, subject_enrollment: SubjectEnrollment}>
 * }
 */
function makeWaitlistScenario(int $studentCount = 2): array
{
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $course = Course::factory()->create(['code' => 'BSIT']);
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'IT101',
    ]);

    $class = Classes::factory()->create([
        'subject_code' => 'IT101',
        'subject_ids' => [$subject->id],
        'course_codes' => [(string) $course->id],
        'section' => 'BSIT-1A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 30,
    ]);

    $entries = [];

    for ($index = 0; $index < $studentCount; $index++) {
        $student = Student::factory()->create(['course_id' => $course->id]);
        $enrollment = StudentEnrollment::factory()->create([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'school_id' => null,
        ]);

        $subjectEnrollment = SubjectEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'academic_year' => 1,
            'school_id' => null,
        ]);

        $entries[] = [
            'student' => $student,
            'enrollment' => $enrollment,
            'subject_enrollment' => $subjectEnrollment,
        ];
    }

    return [
        'admin' => $admin,
        'course' => $course,
        'subject' => $subject,
        'class' => $class,
        'entries' => $entries,
    ];
}

it('blocks promoting a later waitlist entry while an earlier eligible entry is waiting', function (): void {
    $scenario = makeWaitlistScenario(2);
    $service = app(EnrollmentWaitlistService::class);

    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);

    expect($first->position)->toBe(1)
        ->and($second->position)->toBe(2);

    expect(fn () => $service->promoteWaitlist($second->fresh(), $scenario['admin'], (int) $scenario['class']->id))
        ->toThrow(RuntimeException::class, 'ahead of this student');

    expect($second->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting);

    $service->promoteWaitlist($first->fresh(), $scenario['admin'], (int) $scenario['class']->id);
    $service->promoteWaitlist($second->fresh(), $scenario['admin'], (int) $scenario['class']->id);

    expect($first->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusPromoted)
        ->and($second->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusPromoted);
});

it('does not let cancelled or abandoned earlier entries block FIFO promotion', function (): void {
    $scenario = makeWaitlistScenario(3);
    $service = app(EnrollmentWaitlistService::class);

    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);
    $third = $service->addToWaitlist($scenario['entries'][2]['subject_enrollment'], $scenario['admin']);

    $service->cancelWaitlist($first);

    $abandonedEnrollment = $scenario['entries'][1]['enrollment'];
    $abandonedEnrollment->forceFill(['terminal_outcome' => 'withdrawn'])->save();

    $service->promoteWaitlist($third->fresh(), $scenario['admin'], (int) $scenario['class']->id);

    expect($first->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusCancelled)
        ->and($second->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting)
        ->and($third->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusPromoted);
});

it('keeps historical positions when an entry is cancelled and re-added', function (): void {
    $scenario = makeWaitlistScenario(2);
    $service = app(EnrollmentWaitlistService::class);

    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $service->cancelWaitlist($first);

    $readded = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $idempotent = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $secondStudent = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);

    expect($first->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusCancelled)
        ->and($first->fresh()->position)->toBe(1)
        ->and($readded->position)->toBe(2)
        ->and($idempotent->id)->toBe($readded->id)
        ->and($secondStudent->position)->toBe(3)
        ->and(EnrollmentClassWaitlist::query()->waiting()->count())->toBe(2);

    expect(fn () => EnrollmentClassWaitlist::query()->create([
        'student_enrollment_id' => $scenario['entries'][0]['enrollment']->id,
        'student_id' => $scenario['entries'][0]['student']->id,
        'subject_enrollment_id' => $scenario['entries'][0]['subject_enrollment']->id,
        'subject_id' => $scenario['subject']->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'position' => 99,
        'status' => EnrollmentClassWaitlist::StatusWaiting,
        'added_by' => $scenario['admin']->id,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('requires an authorized reason before overriding FIFO order', function (): void {
    $scenario = makeWaitlistScenario(2);
    $service = app(EnrollmentWaitlistService::class);
    $cashier = User::factory()->create(['role' => UserRole::Cashier]);

    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);

    expect(fn () => $service->promoteWaitlist(
        $second->fresh(),
        $scenario['admin'],
        (int) $scenario['class']->id,
    ))->toThrow(RuntimeException::class, 'ahead of this student');

    expect(fn () => $service->promoteWaitlist(
        $second->fresh(),
        $cashier,
        (int) $scenario['class']->id,
        false,
        'Registrar approved an exception',
    ))->toThrow(RuntimeException::class, 'not authorized');

    $promoted = $service->promoteWaitlist(
        $second->fresh(),
        $scenario['admin'],
        (int) $scenario['class']->id,
        false,
        'Registrar approved an exception',
    );

    expect($promoted->status)->toBe(EnrollmentClassWaitlist::StatusPromoted)
        ->and($promoted->fifo_override_reason)->toBe('Registrar approved an exception')
        ->and($promoted->fifo_overridden_by)->toBe($scenario['admin']->id)
        ->and($promoted->fifo_overridden_at)->not->toBeNull()
        ->and($first->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting);
});

it('records an authorized override through the web endpoint and rejects unauthorized overrides', function (): void {
    $scenario = makeWaitlistScenario(2);
    $service = app(EnrollmentWaitlistService::class);
    $cashier = User::factory()->create(['role' => UserRole::Cashier]);

    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);

    $this->actingAs($cashier)
        ->post(portalUrlForAdministrators("/administrators/enrollments/waitlists/{$second->id}/promote"), [
            'class_id' => $scenario['class']->id,
            'fifo_override_reason' => 'Registrar approved an exception',
        ])
        ->assertForbidden();

    expect($second->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting);

    Permission::firstOrCreate(['name' => 'Update:StudentEnrollment', 'guard_name' => 'web']);
    $cashier->givePermissionTo('Update:StudentEnrollment');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $cashier->refresh();

    $this->actingAs($cashier)
        ->post(portalUrlForAdministrators("/administrators/enrollments/waitlists/{$second->id}/promote"), [
            'class_id' => $scenario['class']->id,
            'fifo_override_reason' => 'Registrar approved an exception',
        ])
        ->assertRedirect();

    $second->refresh();

    expect($second->status)->toBe(EnrollmentClassWaitlist::StatusPromoted)
        ->and($second->fifo_override_reason)->toBe('Registrar approved an exception')
        ->and($second->fifo_overridden_by)->toBe($cashier->id)
        ->and($first->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting);
});
