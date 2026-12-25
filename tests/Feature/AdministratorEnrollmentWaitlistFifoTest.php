<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentClassWaitlist;
use App\Models\GeneralSetting;
use App\Models\Schedule;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\EnrollmentWaitlistService;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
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
    $course = Course::factory()->create(['code' => 'BSIT', 'miscelaneous' => 0]);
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

it('prevents direct and bulk waitlist assignment from bypassing an earlier entry', function (): void {
    $scenario = makeWaitlistScenario(2);
    $service = app(EnrollmentWaitlistService::class);
    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);

    expect(fn () => $service->assignClass(
        $scenario['entries'][1]['subject_enrollment'],
        $scenario['class'],
        $scenario['admin'],
    ))->toThrow(RuntimeException::class, 'ahead of this student');

    $this->actingAs($scenario['admin'])
        ->post(portalUrlForAdministrators("/administrators/enrollments/waitlists/assign/{$second->subject_enrollment_id}"), [
            'class_id' => $scenario['class']->id,
        ])
        ->assertRedirect()
        ->assertSessionHas('flash.error', fn (string $message): bool => str_contains($message, 'ahead of this student'));

    $summary = $service->bulkAutoAssign(
        $scenario['admin'],
        [(int) $scenario['entries'][1]['subject_enrollment']->id],
        false,
        '2025 - 2026',
        1,
    );

    expect($summary['assigned_count'])->toBe(0)
        ->and($first->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting)
        ->and($second->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting)
        ->and(ClassEnrollment::query()->where('student_id', $second->student_id)->exists())->toBeFalse();
});

it('blocks a later waiting student from being assigned through enrollment management', function (): void {
    $scenario = makeWaitlistScenario(2);
    $service = app(EnrollmentWaitlistService::class);
    $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);
    $enrollment = $scenario['entries'][1]['enrollment'];
    $subjectEnrollment = $scenario['entries'][1]['subject_enrollment'];

    $this->actingAs($scenario['admin'])
        ->patch(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/subjects/{$subjectEnrollment->id}/section"), [
            'class_id' => $scenario['class']->id,
        ])
        ->assertRedirect()
        ->assertSessionHas('flash.error', fn (string $message): bool => str_contains($message, 'ahead of this student'));

    $this->actingAs($scenario['admin'])
        ->post(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/enroll-class"), [
            'class_id' => $scenario['class']->id,
        ])
        ->assertRedirect()
        ->assertSessionHas('flash.error', fn (string $message): bool => str_contains($message, 'ahead of this student'));

    expect($second->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting)
        ->and($subjectEnrollment->fresh()->class_id)->toBeNull()
        ->and(ClassEnrollment::query()->where('student_id', $second->student_id)->exists())->toBeFalse();
});

it('blocks an unqueued student from being assigned through enrollment management', function (): void {
    $scenario = makeWaitlistScenario(2);
    $service = app(EnrollmentWaitlistService::class);
    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $enrollment = $scenario['entries'][1]['enrollment'];
    $subjectEnrollment = $scenario['entries'][1]['subject_enrollment'];

    $this->actingAs($scenario['admin'])
        ->patch(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/subjects/{$subjectEnrollment->id}/section"), [
            'class_id' => $scenario['class']->id,
        ])
        ->assertRedirect()
        ->assertSessionHas('flash.error', fn (string $message): bool => str_contains($message, 'ahead of this student'));

    $this->actingAs($scenario['admin'])
        ->post(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/enroll-class"), [
            'class_id' => $scenario['class']->id,
        ])
        ->assertRedirect()
        ->assertSessionHas('flash.error', fn (string $message): bool => str_contains($message, 'ahead of this student'));

    expect($first->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting)
        ->and($subjectEnrollment->fresh()->class_id)->toBeNull()
        ->and(ClassEnrollment::query()->where('student_id', $enrollment->student_id)->exists())->toBeFalse();

    $service->promoteWaitlist($first, $scenario['admin'], $scenario['class']->id);
    $this->actingAs($scenario['admin'])
        ->post(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/enroll-class"), [
            'class_id' => $scenario['class']->id,
        ])
        ->assertRedirect();

    expect(ClassEnrollment::query()->where('student_id', $enrollment->student_id)->where('status', true)->exists())->toBeTrue();
});

it('blocks out-of-order waitlist assignment through the enrollment management API', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $scenario = makeWaitlistScenario(2);
    $scenario['admin']->forceFill(['school_id' => $school->id])->save();
    $scenario['admin']->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
    $scenario['subject']->update(['school_id' => $school->id]);
    $scenario['class']->update(['school_id' => $school->id]);
    foreach ($scenario['entries'] as $entry) {
        $entry['student']->update(['school_id' => $school->id]);
        $entry['enrollment']->update(['school_id' => $school->id]);
        $entry['subject_enrollment']->update(['school_id' => $school->id]);
    }

    $service = app(EnrollmentWaitlistService::class);
    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);
    $first->forceFill(['school_id' => $school->id])->save();
    $second->forceFill(['school_id' => $school->id])->save();
    $enrollment = $scenario['entries'][1]['enrollment'];
    $subjectEnrollment = $scenario['entries'][1]['subject_enrollment'];

    $this->actingAs($scenario['admin'], 'sanctum')
        ->patchJson("/api/v1/admin/enrollments/{$enrollment->id}/subjects/{$subjectEnrollment->id}/section", [
            'class_id' => $scenario['class']->id,
        ])
        ->assertUnprocessable()
        ->assertJsonFragment(['error' => true]);

    expect($second->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting)
        ->and(ClassEnrollment::query()->where('student_id', $second->student_id)->exists())->toBeFalse();
});

it('does not bypass the queue when retrying automatic class enrollment', function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-30',
        'semester' => 1,
    ]);
    $scenario = makeWaitlistScenario(2);
    $scenario['class']->update(['course_codes' => [$scenario['course']->id]]);
    $service = app(EnrollmentWaitlistService::class);
    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);
    $student = $scenario['entries'][1]['student'];
    $enrollment = $scenario['entries'][1]['enrollment'];

    $result = $student->autoEnrollInClasses($enrollment->id);

    expect($result['status'])->toBe('incomplete')
        ->and($result['unresolved_count'])->toBe(1)
        ->and($result['waitlist_handoffs'])->toBe([[
            'subject_enrollment_id' => $scenario['entries'][1]['subject_enrollment']->id,
            'subject_code' => 'IT101',
            'status' => 'waitlist_promotion_required',
        ]])
        ->and($first->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting)
        ->and($second->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting)
        ->and(ClassEnrollment::query()->where('student_id', $student->id)->exists())->toBeFalse();

    $service->cancelWaitlist($first);
    $scenario['class']->update(['course_codes' => []]);
    $result = $student->autoEnrollInClasses($enrollment->id, true);

    expect($result['waitlist_handoffs'])->toHaveCount(1)
        ->and($second->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting)
        ->and(ClassEnrollment::query()->where('student_id', $student->id)->exists())->toBeFalse();
});

it('reports a waitlist handoff through both enrollment retry screens and the REST endpoint', function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-30',
        'semester' => 1,
    ]);
    $school = School::factory()->create(['is_active' => true]);
    $scenario = makeWaitlistScenario(1);
    $admin = $scenario['admin'];
    $admin->forceFill(['school_id' => $school->id])->save();
    $admin->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
    $scenario['subject']->update(['school_id' => $school->id]);
    $scenario['class']->update(['school_id' => $school->id, 'course_codes' => [$scenario['course']->id]]);
    $entry = $scenario['entries'][0];
    foreach ($entry as $record) {
        $record->update(['school_id' => $school->id]);
    }

    $service = app(EnrollmentWaitlistService::class);
    $waitlist = $service->addToWaitlist($entry['subject_enrollment'], $admin);
    $waitlist->forceFill(['school_id' => $school->id])->save();
    $enrollmentId = $entry['enrollment']->id;
    $studentId = $entry['student']->id;

    $this->actingAs($admin)
        ->post(portalUrlForAdministrators("/administrators/students/{$studentId}/retry-enrollment"), [
            'enrollment_id' => $enrollmentId,
            'force_enrollment' => true,
        ])
        ->assertRedirect()
        ->assertSessionHas('enrollment_retry.status', 'incomplete')
        ->assertSessionHas('enrollment_retry.waitlist_handoffs.0.subject_code', 'IT101')
        ->assertSessionMissing('success');

    $this->post(portalUrlForAdministrators("/administrators/enrollments/{$enrollmentId}/retry-enrollment"))
        ->assertRedirect()
        ->assertSessionHas('flash.warning', fn (string $message): bool => str_contains($message, 'IT101'))
        ->assertSessionMissing('flash.success');

    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/retry-class-enrollment", ['force_overload' => true])
        ->assertOk()
        ->assertJsonStructure(['message', 'data'])
        ->assertJsonPath('retry_result.status', 'incomplete')
        ->assertJsonPath('retry_result.waitlist_handoffs.0.subject_enrollment_id', $entry['subject_enrollment']->id)
        ->assertJsonPath('retry_result.waitlist_handoffs.0.status', 'waitlist_promotion_required');

    expect($waitlist->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting)
        ->and(ClassEnrollment::query()->where('student_id', $studentId)->exists())->toBeFalse();

    $service->promoteWaitlist($waitlist, $admin, $scenario['class']->id);

    $this->postJson("/api/v1/admin/enrollments/{$enrollmentId}/retry-class-enrollment")
        ->assertOk()
        ->assertJsonPath('message', 'Class auto-enrollment retry completed.')
        ->assertJsonPath('retry_result.status', 'completed')
        ->assertJsonPath('retry_result.waitlist_handoffs', []);
});

it('retries a historical enrollment only in its own term, independent of the current queue', function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-30',
        'semester' => 2,
    ]);
    $school = School::factory()->create(['is_active' => true]);
    $scenario = makeWaitlistScenario(2);
    $admin = $scenario['admin'];
    $admin->forceFill(['school_id' => $school->id])->save();
    $admin->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
    $scenario['subject']->update(['school_id' => $school->id]);
    $currentClass = $scenario['class'];
    $currentClass->update([
        'school_id' => $school->id,
        'course_codes' => [$scenario['course']->id],
        'school_year' => '2026 - 2027',
        'semester' => 2,
    ]);
    $historical = $scenario['entries'][0];
    $current = $scenario['entries'][1];
    foreach ([...array_values($historical), ...array_values($current)] as $record) {
        $record->update(['school_id' => $school->id]);
    }
    foreach ([$current['enrollment'], $current['subject_enrollment']] as $record) {
        $record->update(['school_year' => '2026 - 2027', 'semester' => 2]);
    }
    $currentWaiter = app(EnrollmentWaitlistService::class)->addToWaitlist($current['subject_enrollment'], $admin);
    $currentWaiter->forceFill(['school_id' => $school->id])->save();

    $studentId = $historical['student']->id;
    $enrollmentId = $historical['enrollment']->id;
    $url = "/api/v1/admin/enrollments/{$enrollmentId}/retry-class-enrollment";
    $this->actingAs($admin, 'sanctum')
        ->postJson($url, ['force_overload' => true])
        ->assertOk()
        ->assertJsonPath('retry_result.status', 'incomplete')
        ->assertJsonPath('retry_result.waitlist_handoffs', []);

    expect(ClassEnrollment::query()->where('student_id', $studentId)->exists())->toBeFalse();

    $historicalClass = Classes::factory()->create([
        'school_id' => $school->id,
        'subject_code' => $scenario['subject']->code,
        'subject_ids' => [$scenario['subject']->id],
        'course_codes' => [$scenario['course']->id],
        'section' => 'BSIT-HIST',
        'school_year' => '2025-2026',
        'semester' => 1,
        'maximum_slots' => 30,
    ]);
    $this->postJson($url)
        ->assertOk()
        ->assertJsonPath('retry_result.status', 'completed')
        ->assertJsonPath('retry_result.waitlist_handoffs', []);

    expect(ClassEnrollment::query()->where('student_id', $studentId)->pluck('class_id')->all())
        ->toBe([$historicalClass->id])
        ->and($currentWaiter->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting);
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

it('treats deleted, missing, and already-assigned earlier enrollments as ineligible', function (): void {
    $scenario = makeWaitlistScenario(4);
    $service = app(EnrollmentWaitlistService::class);
    $entries = collect($scenario['entries'])->map(
        fn (array $item) => $service->addToWaitlist($item['subject_enrollment'], $scenario['admin']),
    );
    $scenario['entries'][0]['enrollment']->delete();
    $scenario['entries'][1]['subject_enrollment']->deleteQuietly();
    $scenario['entries'][2]['subject_enrollment']->forceFill(['class_id' => $scenario['class']->id])->saveQuietly();
    ClassEnrollment::query()->create([
        'student_id' => $scenario['entries'][2]['student']->id,
        'class_id' => $scenario['class']->id,
        'status' => true,
    ]);

    $promoted = $service->promoteWaitlist($entries[3], $scenario['admin'], $scenario['class']->id);

    expect($promoted->status)->toBe(EnrollmentClassWaitlist::StatusPromoted);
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

it('rejects duplicate waiting positions in the same queue', function (): void {
    $scenario = makeWaitlistScenario(2);
    $service = app(EnrollmentWaitlistService::class);
    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);

    expect(fn () => EnrollmentClassWaitlist::query()->create([
        'student_enrollment_id' => $scenario['entries'][1]['enrollment']->id,
        'student_id' => $scenario['entries'][1]['student']->id,
        'subject_enrollment_id' => $scenario['entries'][1]['subject_enrollment']->id,
        'subject_id' => $scenario['subject']->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'position' => $first->position,
        'status' => EnrollmentClassWaitlist::StatusWaiting,
        'added_by' => $scenario['admin']->id,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('repairs legacy duplicate entries without assigning a historical position', function (): void {
    config(['app.maintenance.waitlist_writers_drained' => true]);
    $scenario = makeWaitlistScenario(2);
    $service = app(EnrollmentWaitlistService::class);
    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);
    $migration = require database_path('migrations/2026_12_16_000001_enforce_fifo_waitlist_queue_integrity.php');

    $migration->down();
    DB::table('enrollment_class_waitlists')->where('id', $second->id)->update(['position' => 1]);
    $duplicateId = DB::table('enrollment_class_waitlists')->insertGetId([
        'student_enrollment_id' => $second->student_enrollment_id,
        'student_id' => $second->student_id,
        'subject_enrollment_id' => $second->subject_enrollment_id,
        'subject_id' => $second->subject_id,
        'school_year' => $second->school_year,
        'semester' => $second->semester,
        'position' => 2,
        'status' => EnrollmentClassWaitlist::StatusWaiting,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $migration->up();

    expect($first->fresh()->position)->toBe(1)
        ->and($second->fresh()->position)->toBe(3)
        ->and(EnrollmentClassWaitlist::query()->findOrFail($duplicateId)->status)->toBe(EnrollmentClassWaitlist::StatusCancelled)
        ->and(EnrollmentClassWaitlist::query()->findOrFail($duplicateId)->position)->toBe(2);
});

it('requires an authorized reason before overriding FIFO order', function (): void {
    $scenario = makeWaitlistScenario(2);
    $service = app(EnrollmentWaitlistService::class);
    $cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $scenario['class']->school_id]);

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

it('leaves the override audit empty if the assignment fails', function (): void {
    $scenario = makeWaitlistScenario(2);
    $service = app(EnrollmentWaitlistService::class);
    $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);

    $scenario['class']->update(['maximum_slots' => 1]);
    $other = Student::factory()->create(['course_id' => $scenario['course']->id]);
    ClassEnrollment::query()->create(['class_id' => $scenario['class']->id, 'student_id' => $other->id, 'status' => true]);

    expect(fn () => $service->promoteWaitlist(
        $second,
        $scenario['admin'],
        $scenario['class']->id,
        false,
        'Registrar approved an exception',
    ))->toThrow(RuntimeException::class, 'full capacity');

    expect($second->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting)
        ->and($second->fresh()->fifo_override_reason)->toBeNull()
        ->and($second->fresh()->fifo_overridden_by)->toBeNull();
});

it('records an authorized override through the web endpoint and rejects unauthorized overrides', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $scenario = makeWaitlistScenario(2);
    $scenario['admin']->forceFill(['school_id' => $school->id])->save();
    $scenario['course']->update(['school_id' => $school->id]);
    $scenario['subject']->update(['school_id' => $school->id]);
    $scenario['class']->update(['school_id' => $school->id]);
    foreach ($scenario['entries'] as $entry) {
        $entry['student']->update(['school_id' => $school->id]);
        $entry['enrollment']->update(['school_id' => $school->id]);
        $entry['subject_enrollment']->update(['school_id' => $school->id]);
    }
    $service = app(EnrollmentWaitlistService::class);
    $cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $school->id]);

    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);
    $first->forceFill(['school_id' => $school->id])->save();
    $second->forceFill(['school_id' => $school->id])->save();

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

it('puts equivalent school year spellings in the same queue', function (): void {
    $scenario = makeWaitlistScenario();
    $service = app(EnrollmentWaitlistService::class);
    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $subjectEnrollment = $scenario['entries'][1]['subject_enrollment'];
    $subjectEnrollment->forceFill(['school_year' => '2025-2026'])->saveQuietly();
    $second = $service->addToWaitlist($subjectEnrollment, $scenario['admin']);

    expect($first->school_year)->toBe('2025 - 2026')
        ->and($second->school_year)->toBe($first->school_year)
        ->and($second->position)->toBe(2);
});

it('does not queue a subject already present on the active class roster', function (): void {
    $scenario = makeWaitlistScenario();
    $row = $scenario['entries'][0]['subject_enrollment'];
    ClassEnrollment::query()->create([
        'student_id' => $row->student_id,
        'class_id' => $scenario['class']->id,
        'status' => true,
    ]);

    expect($row->fresh()->class_id)->toBeNull();
    expect(fn () => app(EnrollmentWaitlistService::class)->addToWaitlist($row, $scenario['admin']))
        ->toThrow(RuntimeException::class, 'already has an active class section');
});

it('assigns waiting batch candidates by queue position rather than enrollment ID', function (): void {
    $scenario = makeWaitlistScenario();
    $service = app(EnrollmentWaitlistService::class);
    $first = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);

    $summary = $service->bulkAutoAssign(
        $scenario['admin'],
        [(int) $first->subject_enrollment_id, (int) $second->subject_enrollment_id],
        false,
        '2025 - 2026',
        1,
    );

    expect($summary['assigned_count'])->toBe(2)
        ->and($first->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusPromoted)
        ->and($second->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusPromoted);
});

it('reports an existing queue entry without adding it again', function (): void {
    $scenario = makeWaitlistScenario();
    $service = app(EnrollmentWaitlistService::class);
    $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);

    $summary = $service->bulkAutoAssign($scenario['admin'], [(int) $second->subject_enrollment_id], true, '2025 - 2026', 1);

    expect($summary['assigned_count'])->toBe(0)
        ->and($summary['waitlisted_count'])->toBe(0)
        ->and($summary['already_waiting_count'])->toBe(1);
});

it('checks the destination term and cancels the prior term queue entry on an enrollment edit', function (): void {
    $scenario = makeWaitlistScenario();
    $service = app(EnrollmentWaitlistService::class);
    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);
    $enrollment = $scenario['entries'][1]['enrollment'];

    DB::transaction(fn () => $service->prepareEnrollmentEditQueues($enrollment, [[
        'subject_id' => $scenario['subject']->id,
        'class_id' => $scenario['class']->id,
    ]], 2));

    expect($first->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting)
        ->and($second->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusCancelled);
});

it('rolls back a failed SQLite queue migration before positions can change', function (): void {
    config(['app.maintenance.waitlist_writers_drained' => true]);
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('SQLite migration transaction regression.');
    }

    $scenario = makeWaitlistScenario(3);
    $service = app(EnrollmentWaitlistService::class);
    $rows = collect($scenario['entries'])
        ->map(fn (array $entry): EnrollmentClassWaitlist => $service->addToWaitlist($entry['subject_enrollment'], $scenario['admin']));
    $migration = require database_path('migrations/2026_12_16_000001_enforce_fifo_waitlist_queue_integrity.php');
    $migration->down();

    DB::table('enrollment_class_waitlists')->whereIn('id', $rows->pluck('id'))->update(['position' => 1]);
    DB::unprepared(sprintf(
        "CREATE TRIGGER waitlist_test_fail BEFORE UPDATE OF position ON enrollment_class_waitlists
         WHEN OLD.id = %d BEGIN SELECT RAISE(ABORT, 'synthetic migration error'); END",
        $rows[2]->id,
    ));

    try {
        expect(fn () => $migration->up())->toThrow(QueryException::class, 'synthetic migration error');
        expect($rows->map(fn (EnrollmentClassWaitlist $row): int => $row->fresh()->position)->all())->toBe([1, 1, 1]);
    } finally {
        DB::unprepared('DROP TRIGGER IF EXISTS waitlist_test_fail');
        $migration->up();
    }
});

it('reconciles old split-year queues in arrival order before indexing', function (): void {
    config(['app.maintenance.waitlist_writers_drained' => true]);
    $scenario = makeWaitlistScenario();
    $service = app(EnrollmentWaitlistService::class);
    $first = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $migration = require database_path('migrations/2026_12_16_000001_enforce_fifo_waitlist_queue_integrity.php');

    $migration->down();
    DB::table('enrollment_class_waitlists')->where('id', $first->id)->update(['created_at' => now()->subMinute()]);
    DB::table('enrollment_class_waitlists')->where('id', $second->id)->update([
        'school_year' => '2025-2026',
        'position' => 1,
        'created_at' => now(),
    ]);
    $migration->up();

    expect($first->fresh()->position)->toBe(1)
        ->and($second->fresh()->school_year)->toBe('2025 - 2026')
        ->and($second->fresh()->position)->toBe(2);
});

it('ignores a prior entry whose student already has the active subject roster seat', function (): void {
    $scenario = makeWaitlistScenario();
    $service = app(EnrollmentWaitlistService::class);
    $first = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $second = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);
    ClassEnrollment::query()->create([
        'student_id' => $first->student_id,
        'class_id' => $scenario['class']->id,
        'status' => true,
    ]);

    $updated = $service->promoteWaitlist($second, $scenario['admin'], (int) $scenario['class']->id);

    expect($updated->status)->toBe(EnrollmentClassWaitlist::StatusPromoted);
});

it('rejects promotion into a class that no longer matches the requested subject', function (): void {
    $scenario = makeWaitlistScenario();
    $service = app(EnrollmentWaitlistService::class);
    $entry = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);
    $scenario['class']->forceFill(['subject_code' => 'DIFFERENT-SUBJECT', 'subject_ids' => []])->saveQuietly();

    expect(fn () => $service->promoteWaitlist($entry, $scenario['admin'], (int) $scenario['class']->id))
        ->toThrow(RuntimeException::class, 'no longer matches')
        ->and($entry->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting);
});

it('implicitly selects a compact-year section for a canonical waitlist entry', function (): void {
    $scenario = makeWaitlistScenario();
    $scenario['class']->forceFill(['school_year' => '2025-2026'])->saveQuietly();
    $service = app(EnrollmentWaitlistService::class);
    $entry = $service->addToWaitlist($scenario['entries'][0]['subject_enrollment'], $scenario['admin']);

    expect($entry->school_year)->toBe('2025 - 2026')
        ->and($service->promoteWaitlist($entry, $scenario['admin'])->promoted_class_id)
        ->toBe($scenario['class']->id);
});

it('does not write a roster seat when the class is in another term', function (): void {
    $scenario = makeWaitlistScenario();
    $record = $scenario['entries'][0];
    $scenario['class']->forceFill(['semester' => 2])->saveQuietly();
    $enrollment = $record['enrollment'];

    $this->actingAs($scenario['admin'])
        ->post(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/enroll-class"), [
            'class_id' => $scenario['class']->id,
        ])
        ->assertRedirect()
        ->assertSessionHas('flash.error', 'The class term does not match this enrollment term.');

    expect(ClassEnrollment::query()->where('student_id', $record['student']->id)->exists())->toBeFalse()
        ->and($record['subject_enrollment']->fresh()->class_id)->toBeNull();
});

it('rejects an old-term promotion and replaces a stale queue entry when the student rejoins', function (): void {
    $scenario = makeWaitlistScenario();
    $record = $scenario['entries'][0];
    $service = app(EnrollmentWaitlistService::class);
    $oldEntry = $service->addToWaitlist($record['subject_enrollment'], $scenario['admin']);

    $record['enrollment']->forceFill(['semester' => 2])->saveQuietly();
    $record['subject_enrollment']->forceFill(['semester' => 2])->saveQuietly();
    $scenario['class']->forceFill(['semester' => 2])->saveQuietly();

    expect(fn () => $service->promoteWaitlist($oldEntry, $scenario['admin'], (int) $scenario['class']->id))
        ->toThrow(RuntimeException::class, 'no longer matches the current enrollment term')
        ->and(ClassEnrollment::query()->where('student_id', $record['student']->id)->exists())->toBeFalse();

    $newEntry = $service->addToWaitlist($record['subject_enrollment'], $scenario['admin']);
    expect($newEntry->semester)->toBe(2)
        ->and($newEntry->id)->not->toBe($oldEntry->id)
        ->and($oldEntry->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusCancelled);
});

it('does not let an obsolete waiting row block another student in that term', function (): void {
    $scenario = makeWaitlistScenario();
    $service = app(EnrollmentWaitlistService::class);
    $earlier = $scenario['entries'][0];
    $service->addToWaitlist($earlier['subject_enrollment'], $scenario['admin']);
    $later = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $scenario['admin']);

    $earlier['enrollment']->forceFill(['semester' => 2])->saveQuietly();
    $earlier['subject_enrollment']->forceFill(['semester' => 2])->saveQuietly();

    expect($service->promoteWaitlist($later, $scenario['admin'])->status)->toBe(EnrollmentClassWaitlist::StatusPromoted);
});

it('does not retry a nested queue transaction after a concurrency error', function (): void {
    $service = app(EnrollmentWaitlistService::class);
    $method = new ReflectionMethod($service, 'runQueueTransaction');
    $calls = 0;

    expect(function () use ($method, $service, &$calls): void {
        DB::transaction(function () use ($method, $service, &$calls): void {
            $method->invoke($service, function () use (&$calls): never {
                $calls++;
                throw new QueryException('sqlite', 'select 1', [], new PDOException('database is locked'));
            });
        });
    })->toThrow(Exception::class, 'database is locked');
    expect($calls)->toBe(1);
});

it('detects a conflicting active roster stored with a compact school year', function (): void {
    $scenario = makeWaitlistScenario(1);
    $record = $scenario['entries'][0];
    $service = app(EnrollmentWaitlistService::class);
    $first = $service->addToWaitlist($record['subject_enrollment'], $scenario['admin']);
    $other = Classes::factory()->create([
        'subject_code' => 'MA101',
        'school_year' => '2025-2026',
        'semester' => 1,
    ]);

    ClassEnrollment::query()->create([
        'class_id' => $other->id,
        'student_id' => $record['student']->id,
        'status' => true,
    ]);

    foreach ([$scenario['class'], $other] as $class) {
        Schedule::query()->create([
            'class_id' => $class->id,
            'day_of_week' => 'Monday',
            'start_time' => '09:00:00',
            'end_time' => '10:30:00',
            'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
            'component_type' => 'lecture',
            'status' => 'published',
        ]);
    }

    expect(fn () => $service->promoteWaitlist($first, $scenario['admin'], $scenario['class']->id))
        ->toThrow(RuntimeException::class, 'conflicts with');

    expect($first->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting)
        ->and($record['subject_enrollment']->fresh()->class_id)->toBeNull();
});

it('keeps active seats during web and API enrollment edits and repeated assignment requests', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $scenario = makeWaitlistScenario();
    $admin = $scenario['admin'];
    $admin->forceFill(['school_id' => $school->id])->save();
    $admin->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
    $scenario['course']->update(['school_id' => $school->id]);
    $scenario['subject']->update(['school_id' => $school->id]);
    $class = $scenario['class'];
    $class->update(['school_id' => $school->id]);
    foreach ($scenario['entries'] as $record) {
        $record['student']->update(['school_id' => $school->id]);
        $record['enrollment']->update(['school_id' => $school->id]);
        $record['subject_enrollment']->update(['school_id' => $school->id]);
    }

    $service = app(EnrollmentWaitlistService::class);
    $owner = $scenario['entries'][0];
    $enrollment = $owner['enrollment'];
    $subjectEnrollment = $owner['subject_enrollment'];
    $service->assignClass($subjectEnrollment, $class, $admin);
    ClassEnrollment::withoutSchoolScope()->where('student_id', $owner['student']->id)
        ->where('class_id', $class->id)->update(['school_id' => $school->id]);
    $waiting = $service->addToWaitlist($scenario['entries'][1]['subject_enrollment'], $admin);
    $waiting->forceFill(['school_id' => $school->id])->saveQuietly();
    $payload = [
        'student_id' => $owner['student']->id,
        'semester' => 1,
        'academic_year' => 1,
        'remarks' => 'Verified by registrar',
        'subjects' => [[
            'subject_id' => $scenario['subject']->id,
            'class_id' => $class->id,
            'lecture_fee' => 0,
            'laboratory_fee' => 0,
            'enrolled_lecture_units' => 3,
            'enrolled_laboratory_units' => 0,
        ]],
    ];

    $web = portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}");
    $api = "/api/v1/admin/enrollments/{$enrollment->id}";
    $this->actingAs($admin)
        ->put($web, $payload)
        ->assertRedirect();
    expect(session('flash.error'))->toBeNull();
    expect($enrollment->fresh()->remarks)->toBe('Verified by registrar');

    $this->patch($web."/subjects/{$subjectEnrollment->id}/section", ['class_id' => $class->id])
        ->assertSessionHas('flash.success', 'Student is already enrolled in this section.');
    $this->post($web.'/enroll-class', ['class_id' => $class->id])
        ->assertSessionHas('flash.warning', 'Student is already enrolled in this class.');

    $this->actingAs($admin, 'sanctum')
        ->putJson($api, [...$payload, 'remarks' => 'Verified through API'])
        ->assertSuccessful();
    $this->patchJson($api."/subjects/{$subjectEnrollment->id}/section", ['class_id' => $class->id])
        ->assertSuccessful()
        ->assertJsonPath('message', 'Student is already enrolled in this section.');
    expect($enrollment->fresh()->remarks)->toBe('Verified through API')
        ->and($waiting->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting);

    ClassEnrollment::query()->where('student_id', $owner['student']->id)
        ->where('class_id', $class->id)->update(['status' => false]);
    $this->putJson($api, $payload)
        ->assertUnprocessable()
        ->assertJsonFragment(['error' => true]);

    expect($subjectEnrollment->fresh()->class_id)->toBe($class->id)
        ->and($waiting->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusWaiting);
});

it('refuses to change an existing enrollment database without maintenance acknowledgement', function (): void {
    makeWaitlistScenario(1);
    $migration = require database_path('migrations/2026_12_16_000001_enforce_fifo_waitlist_queue_integrity.php');
    $migration->down();

    try {
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'requires a maintenance window')
            ->and(Schema::hasColumn('enrollment_class_waitlists', 'fifo_override_reason'))->toBeFalse();
    } finally {
        config(['app.maintenance.waitlist_writers_drained' => true]);
        $migration->up();
    }
});

it('requires both maintenance acknowledgements before running migrations', function (): void {
    $this->artisan('enrollment:apply-waitlist-maintenance', ['--confirm-writers-drained' => true])
        ->assertExitCode(1);
    $this->artisan('enrollment:apply-waitlist-maintenance', ['--confirm-backup-verified' => true])
        ->assertExitCode(1);

    expect(config('app.maintenance.waitlist_writers_drained'))->not->toBeTrue();
});

it('clears the one-run acknowledgement after the locked migration command returns', function (): void {
    $this->artisan('enrollment:apply-waitlist-maintenance', [
        '--confirm-writers-drained' => true,
        '--confirm-backup-verified' => true,
    ])->assertExitCode(0);

    expect(config('app.maintenance.waitlist_writers_drained'))->not->toBeTrue();
});
