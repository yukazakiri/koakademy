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
use App\Services\Scheduling\SchedulingService;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-30',
        'semester' => 1,
    ]);
});

it('auto-assigns open class seats and waitlists overflow students when sections hit capacity', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $course = Course::factory()->create(['code' => 'BSIT']);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'IT101']);

    $class = Classes::factory()->create([
        'subject_code' => 'IT101',
        'subject_ids' => [$subject->id],
        'course_codes' => [$course->id],
        'section' => 'BSIT-1A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 1,
    ]);

    $s1 = Student::factory()->create(['course_id' => $course->id]);
    $s2 = Student::factory()->create(['course_id' => $course->id]);

    $e1 = StudentEnrollment::factory()->create(['student_id' => $s1->id, 'course_id' => $course->id, 'school_year' => '2025 - 2026', 'semester' => 1]);
    $e2 = StudentEnrollment::factory()->create(['student_id' => $s2->id, 'course_id' => $course->id, 'school_year' => '2025 - 2026', 'semester' => 1]);

    SubjectEnrollment::query()->create([
        'enrollment_id' => $e1->id,
        'student_id' => $s1->id,
        'subject_id' => $subject->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    SubjectEnrollment::query()->create([
        'enrollment_id' => $e2->id,
        'student_id' => $s2->id,
        'subject_id' => $subject->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/enrollments/waitlists', false)
            ->where('stats.unassigned_count', 2)
            ->where('stats.auto_assignable_count', 2),
        );

    // Run one-click auto-assign: 1st student gets the 1 open seat, 2nd is waitlisted!
    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/enrollments/waitlists/auto-assign'), [
            'waitlist_when_full' => true,
        ])
        ->assertRedirect();

    expect(ClassEnrollment::query()->where('class_id', $class->id)->count())->toBe(1);
    expect(EnrollmentClassWaitlist::query()->waiting()->count())->toBe(1);

    // Now open a 2nd section and promote the waitlisted student!
    $overflowClass = Classes::factory()->create([
        'subject_code' => 'IT101',
        'subject_ids' => [$subject->id],
        'course_codes' => [$course->id],
        'section' => 'BSIT-1B',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 30,
    ]);
    $waitlistEntry = EnrollmentClassWaitlist::query()->waiting()->firstOrFail();

    $this->actingAs($admin)
        ->post(portalUrlForAdministrators("/administrators/enrollments/waitlists/{$waitlistEntry->id}/promote"), [
            'class_id' => $overflowClass->id,
        ])
        ->assertRedirect();

    $waitlistEntry->refresh();
    expect($waitlistEntry->status)->toBe(EnrollmentClassWaitlist::StatusPromoted);
    expect($waitlistEntry->promoted_class_id)->toBe($overflowClass->id);
    expect(ClassEnrollment::query()->where('student_id', $s2->id)->where('class_id', $overflowClass->id)->exists())->toBeTrue();
});

it('blocks portal users without enrollment access from the waitlist queue, api, and mutations', function (): void {
    $fixture = makeWaitlistAccessFixture();
    $portalUser = User::factory()->create([
        'role' => UserRole::StudentAffairsOfficer,
        'school_id' => $fixture['school']->id,
    ]);

    $this->actingAs($portalUser)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists'))
        ->assertForbidden();

    $this->actingAs($portalUser, 'sanctum')
        ->getJson('/api/v1/admin/enrollments/waitlists')
        ->assertForbidden();

    foreach (waitlistWebMutations($fixture) as [$method, $path, $payload]) {
        $this->actingAs($portalUser)
            ->{$method}(portalUrlForAdministrators($path), $payload)
            ->assertForbidden();
    }

    foreach (waitlistApiMutations($fixture) as [$method, $path, $payload]) {
        $this->actingAs($portalUser, 'sanctum')
            ->{$method}($path, $payload)
            ->assertForbidden();
    }
});

it('allows a read-only enrollment viewer to inspect the queue but not mutate it', function (): void {
    $fixture = makeWaitlistAccessFixture();
    $viewer = User::factory()->create([
        'role' => UserRole::StudentAffairsOfficer,
        'school_id' => $fixture['school']->id,
    ]);
    Permission::firstOrCreate(['name' => 'View:StudentEnrollment', 'guard_name' => 'web']);
    $viewer->givePermissionTo('View:StudentEnrollment');

    $this->actingAs($viewer)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/enrollments/waitlists', false)
            ->where('waitlists.0.id', $fixture['waitlist']->id)
            ->where('waitlists.0.student_name', $fixture['student']->full_name),
        );

    $this->actingAs($viewer, 'sanctum')
        ->getJson('/api/v1/admin/enrollments/waitlists')
        ->assertOk()
        ->assertJsonPath('data.waitlists.0.id', $fixture['waitlist']->id)
        ->assertJsonPath('data.waitlists.0.student_name', $fixture['student']->full_name);

    foreach (waitlistWebMutations($fixture) as [$method, $path, $payload]) {
        $this->actingAs($viewer)
            ->{$method}(portalUrlForAdministrators($path), $payload)
            ->assertForbidden();
    }

    foreach (waitlistApiMutations($fixture) as [$method, $path, $payload]) {
        $this->actingAs($viewer, 'sanctum')
            ->{$method}($path, $payload)
            ->assertForbidden();
    }
});

it('allows an authorized registrar to view and mutate the waitlist queue', function (): void {
    $fixture = makeWaitlistAccessFixture();
    $registrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $fixture['school']->id,
    ]);

    $this->actingAs($registrar)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists'))
        ->assertOk();

    $this->actingAs($registrar, 'sanctum')
        ->getJson('/api/v1/admin/enrollments/waitlists')
        ->assertOk()
        ->assertJsonPath('data.waitlists.0.id', $fixture['waitlist']->id);

    $this->actingAs($registrar)
        ->delete(portalUrlForAdministrators("/administrators/enrollments/waitlists/{$fixture['waitlist']->id}"))
        ->assertRedirect();

    expect($fixture['waitlist']->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusCancelled);

    $this->actingAs($registrar, 'sanctum')
        ->postJson('/api/v1/admin/enrollments/waitlists', [
            'subject_enrollment_id' => $fixture['subjectEnrollment']->id,
            'notes' => 'Registrar re-add',
        ])
        ->assertCreated()
        ->assertJsonPath('data.status', EnrollmentClassWaitlist::StatusWaiting);

    expect(
        EnrollmentClassWaitlist::query()
            ->waiting()
            ->where('subject_enrollment_id', $fixture['subjectEnrollment']->id)
            ->exists(),
    )->toBeTrue();
});

it('allows a mutation-only user to manage the queue without viewing it', function (): void {
    $fixture = makeWaitlistAccessFixture();
    $mutator = User::factory()->create([
        'role' => UserRole::StudentAffairsOfficer,
        'school_id' => $fixture['school']->id,
    ]);
    Permission::firstOrCreate(['name' => 'Update:StudentEnrollment', 'guard_name' => 'web']);
    $mutator->givePermissionTo('Update:StudentEnrollment');

    $this->actingAs($mutator)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists'))
        ->assertForbidden();

    $this->actingAs($mutator, 'sanctum')
        ->getJson('/api/v1/admin/enrollments/waitlists')
        ->assertForbidden();

    $this->actingAs($mutator)
        ->delete(portalUrlForAdministrators("/administrators/enrollments/waitlists/{$fixture['waitlist']->id}"))
        ->assertRedirect();

    expect($fixture['waitlist']->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusCancelled);

    $this->actingAs($mutator, 'sanctum')
        ->postJson('/api/v1/admin/enrollments/waitlists', [
            'subject_enrollment_id' => $fixture['subjectEnrollment']->id,
            'notes' => 'Mutation-only add',
        ])
        ->assertCreated();

    expect(
        EnrollmentClassWaitlist::query()
            ->waiting()
            ->where('subject_enrollment_id', $fixture['subjectEnrollment']->id)
            ->exists(),
    )->toBeTrue();
});

it('redacts class workspace and dossier waitlist data without enrollment view access', function (): void {
    $fixture = makeWaitlistAccessFixture();

    Permission::firstOrCreate(['name' => 'ViewAny:Classes', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'Update:Classes', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'View:StudentEnrollment', 'guard_name' => 'web']);

    $withoutEnrollmentAccess = User::factory()->create([
        'role' => UserRole::StudentAffairsOfficer,
        'school_id' => $fixture['school']->id,
    ]);
    $withoutEnrollmentAccess->givePermissionTo('ViewAny:Classes');

    $this->actingAs($withoutEnrollmentAccess)
        ->getJson(route('administrators.classes.workspace.parallel-sections', $fixture['class']))
        ->assertOk()
        ->assertJsonPath('can_manage_waitlist', false)
        ->assertJsonCount(0, 'waitlist');

    $this->actingAs($withoutEnrollmentAccess)
        ->get(portalUrlForAdministrators("/administrators/classes/{$fixture['class']->id}"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/classes/show', false)
            ->where('dossier.waitlist', [])
            ->where('dossier.health.seats.waitlisted', 0),
        );

    $withEnrollmentAccess = User::factory()->create([
        'role' => UserRole::StudentAffairsOfficer,
        'school_id' => $fixture['school']->id,
    ]);
    $withEnrollmentAccess->givePermissionTo(['ViewAny:Classes', 'View:StudentEnrollment']);

    $this->actingAs($withEnrollmentAccess)
        ->getJson(route('administrators.classes.workspace.parallel-sections', $fixture['class']))
        ->assertOk()
        ->assertJsonCount(1, 'waitlist')
        ->assertJsonPath('waitlist.0.id', $fixture['waitlist']->id)
        ->assertJsonPath('waitlist.0.student_name', $fixture['student']->full_name);

    $this->actingAs($withEnrollmentAccess)
        ->get(portalUrlForAdministrators("/administrators/classes/{$fixture['class']->id}"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/classes/show', false)
            ->where('dossier.waitlist.0.id', $fixture['waitlist']->id)
            ->where('dossier.health.seats.waitlisted', 1),
        );

    $viewOnlyClassManager = User::factory()->create([
        'role' => UserRole::StudentAffairsOfficer,
        'school_id' => $fixture['school']->id,
    ]);
    $viewOnlyClassManager->givePermissionTo(['ViewAny:Classes', 'Update:Classes', 'View:StudentEnrollment']);

    $this->actingAs($viewOnlyClassManager)
        ->getJson(route('administrators.classes.workspace.parallel-sections', $fixture['class']))
        ->assertOk()
        ->assertJsonCount(1, 'waitlist')
        ->assertJsonPath('can_manage_waitlist', false);

    $this->actingAs($viewOnlyClassManager)
        ->postJson(route('administrators.classes.workspace.waitlist.promote', $fixture['class']), [
            'waitlist_id' => $fixture['waitlist']->id,
        ])
        ->assertForbidden();
});

it('offers waitlist promotions only to class managers with waitlist management access', function (): void {
    $fixture = makeWaitlistAccessFixture();

    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $fixture['school']->id,
    ]);

    $this->actingAs($admin)
        ->getJson(route('administrators.classes.workspace.parallel-sections', $fixture['class']))
        ->assertOk()
        ->assertJsonPath('can_manage_waitlist', true)
        ->assertJsonCount(1, 'waitlist');
});

it('redacts waitlist counts on the class list and both schedule-summary responses', function (bool $canViewWaitlist): void {
    $fixture = makeWaitlistAccessFixture();
    $class = $fixture['class'];
    $expectedCount = $canViewWaitlist ? 1 : 0;

    foreach (['ViewAny:Classes', 'Update:Classes', 'View:StudentEnrollment'] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $viewer = User::factory()->create([
        'role' => UserRole::StudentAffairsOfficer,
        'school_id' => $fixture['school']->id,
    ]);
    $viewer->givePermissionTo(['ViewAny:Classes', 'Update:Classes']);

    if ($canViewWaitlist) {
        $viewer->givePermissionTo('View:StudentEnrollment');
    }

    $this->actingAs($viewer)
        ->get(route('administrators.classes.index', ['search' => $class->subject_code]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/classes/index', false)
            ->where('classes.data.0.id', $class->id)
            ->where('classes.data.0.waitlist_count', $expectedCount),
        );

    $this->getJson(route('administrators.classes.workspace.show', $class))
        ->assertOk()
        ->assertJsonPath('schedule_summary.waitlist_count', $expectedCount);

    $this->patchJson(route('administrators.classes.workspace.schedule.update', $class), [
        'schedules' => [],
        'schedule_revision' => app(SchedulingService::class)->revision($class),
        'schedule_status' => 'draft',
        'notify_enrolled' => false,
    ])->assertOk()
        ->assertJsonPath('schedule_summary.waitlist_count', $expectedCount);
})->with([false, true]);

/**
 * @return array{
 *     school: School,
 *     course: Course,
 *     subject: Subject,
 *     class: Classes,
 *     student: Student,
 *     studentEnrollment: StudentEnrollment,
 *     subjectEnrollment: SubjectEnrollment,
 *     waitlist: EnrollmentClassWaitlist
 * }
 */
function makeWaitlistAccessFixture(): array
{
    $school = School::factory()->create(['is_active' => true]);
    $course = Course::factory()->create(['school_id' => $school->id, 'code' => 'BSIT']);
    $subject = Subject::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'code' => 'IT101',
    ]);

    $class = Classes::factory()->create([
        'school_id' => $school->id,
        'subject_code' => 'IT101',
        'subject_ids' => [$subject->id],
        'course_codes' => [$course->id],
        'section' => 'BSIT-1A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 30,
    ]);

    $student = Student::factory()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'course_id' => $course->id,
        'first_name' => 'Waitlisted',
        'last_name' => 'Student',
    ]);

    $studentEnrollment = StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);

    $subjectEnrollment = SubjectEnrollment::query()->create([
        'school_id' => $school->id,
        'enrollment_id' => $studentEnrollment->id,
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);

    $waitlist = EnrollmentClassWaitlist::query()->create([
        'school_id' => $school->id,
        'student_enrollment_id' => $studentEnrollment->id,
        'student_id' => $student->id,
        'subject_enrollment_id' => $subjectEnrollment->id,
        'subject_id' => $subject->id,
        'preferred_class_id' => $class->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'position' => 1,
        'status' => EnrollmentClassWaitlist::StatusWaiting,
    ]);

    return compact(
        'school',
        'course',
        'subject',
        'class',
        'student',
        'studentEnrollment',
        'subjectEnrollment',
        'waitlist',
    );
}

/**
 * @param  array<string, mixed>  $fixture
 * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
 */
function waitlistWebMutations(array $fixture): array
{
    $subjectEnrollmentId = (int) $fixture['subjectEnrollment']->id;
    $waitlistId = (int) $fixture['waitlist']->id;
    $classId = (int) $fixture['class']->id;

    return [
        ['post', '/administrators/enrollments/waitlists', ['subject_enrollment_id' => $subjectEnrollmentId]],
        ['post', '/administrators/enrollments/waitlists/auto-assign', []],
        ['post', "/administrators/enrollments/waitlists/assign/{$subjectEnrollmentId}", ['class_id' => $classId]],
        ['post', "/administrators/enrollments/waitlists/{$waitlistId}/promote", ['class_id' => $classId]],
        ['delete', "/administrators/enrollments/waitlists/{$waitlistId}", []],
    ];
}

/**
 * @param  array<string, mixed>  $fixture
 * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
 */
function waitlistApiMutations(array $fixture): array
{
    $subjectEnrollmentId = (int) $fixture['subjectEnrollment']->id;
    $waitlistId = (int) $fixture['waitlist']->id;
    $classId = (int) $fixture['class']->id;

    return [
        ['postJson', '/api/v1/admin/enrollments/waitlists', ['subject_enrollment_id' => $subjectEnrollmentId]],
        ['postJson', '/api/v1/admin/enrollments/waitlists/auto-assign', []],
        ['postJson', "/api/v1/admin/enrollments/waitlists/{$subjectEnrollmentId}/assign", ['class_id' => $classId]],
        ['postJson', "/api/v1/admin/enrollments/waitlists/{$waitlistId}/promote", ['class_id' => $classId]],
        ['deleteJson', "/api/v1/admin/enrollments/waitlists/{$waitlistId}", []],
    ];
}
