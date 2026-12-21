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
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\withoutVite;

beforeEach(function (): void {
    withoutVite();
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

    $e1 = StudentEnrollment::factory()->create(['student_id' => $s1->id, 'course_id' => $course->id, 'school_year' => '2025 - 2026', 'semester' => 1, 'school_id' => null]);
    $e2 = StudentEnrollment::factory()->create(['student_id' => $s2->id, 'course_id' => $course->id, 'school_year' => '2025 - 2026', 'semester' => 1, 'school_id' => null]);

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
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'scope' => 'term',
            'confirm_entire_term' => true,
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

it('filters unassigned subject enrollments in the query beyond the first 400 rows and paginates deterministically', function (): void {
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
        'maximum_slots' => 1000,
    ]);

    $student = Student::factory()->create(['course_id' => $course->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'school_id' => null,
    ]);

    $now = now();
    DB::table('class_enrollments')->insert([
        'class_id' => $class->id,
        'student_id' => $student->id,
        'status' => true,
        'enrollment_status' => 'enrolled',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $rows = [];
    for ($i = 0; $i < 400; $i++) {
        $rows[] = [
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'class_id' => $class->id,
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'academic_year' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    for ($i = 0; $i < 3; $i++) {
        $rows[] = [
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'class_id' => null,
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'academic_year' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('subject_enrollments')->insert($chunk);
    }

    $expectedIds = SubjectEnrollment::query()
        ->whereNull('class_id')
        ->orderBy('id')
        ->pluck('id')
        ->map(static fn ($id): int => (int) $id)
        ->all();

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists?per_page=2&unassigned_page=1'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/enrollments/waitlists', false)
            ->where('stats.unassigned_count', 3)
            ->where('stats.auto_assignable_count', 3)
            ->where('unassigned_pagination.total', 3)
            ->where('unassigned_pagination.current_page', 1)
            ->where('unassigned_pagination.last_page', 2)
            ->where('unassigned.0.subject_enrollment_id', $expectedIds[0])
            ->where('unassigned.1.subject_enrollment_id', $expectedIds[1])
            ->has('unassigned', 2)
        );

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists?per_page=2&unassigned_page=99'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/enrollments/waitlists', false)
            ->where('stats.unassigned_count', 3)
            ->where('unassigned_pagination.total', 3)
            ->where('unassigned_pagination.current_page', 2)
            ->where('unassigned.0.subject_enrollment_id', $expectedIds[2])
            ->has('unassigned', 1)
        );
});

it('keeps prior-term roster links out of current-term assignment and counts only visible student programs', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $oldCourse = Course::factory()->create(['code' => 'BSIT']);
    $openCourse = Course::factory()->create(['code' => 'BSCS']);
    $subject = Subject::factory()->create(['course_id' => $oldCourse->id, 'code' => 'IT101']);
    $student = Student::factory()->create(['course_id' => $oldCourse->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => null,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'school_id' => null,
    ]);
    $movedSection = Classes::factory()->create([
        'subject_code' => 'IT101',
        'subject_ids' => [$subject->id],
        'school_year' => '2025-2026',
        'semester' => 2,
    ]);
    $openSection = Classes::factory()->create([
        'subject_code' => 'IT101',
        'subject_ids' => [$subject->id],
        'course_codes' => [$openCourse->id],
        'school_year' => '2025-2026',
        'semester' => 1,
        'maximum_slots' => 20,
    ]);
    ClassEnrollment::factory()->create([
        'class_id' => $movedSection->id,
        'student_id' => $student->id,
        'status' => true,
    ]);
    $subjectEnrollment = SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'class_id' => $movedSection->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    DB::table('students')->where('id', $student->id)->update(['deleted_at' => now()]);

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('unassigned.0.subject_enrollment_id', $subjectEnrollment->id)
            ->where('unassigned.0.open_classes.0.id', $openSection->id)
            ->where('stats.unassigned_count', 1)
            ->where('stats.auto_assignable_count', 1)
        );
    // The same roster entry must count once its compact-spelling class
    // moves to the subject enrollment's current academic term.
    $movedSection->update(['semester' => 1]);

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('unassigned', 0)
            ->where('unassigned_pagination.total', 0)
            ->where('stats.auto_assignable_count', 0)
        );
});

it('paginates the full waitlist queue beyond 250 entries with accurate status counts', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $course = Course::factory()->create(['code' => 'BSIT']);
    $subject = Subject::factory()->create(['course_id' => $course->id, 'code' => 'IT101']);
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
    ]);

    $now = now();
    $rows = [];
    for ($position = 1; $position <= 260; $position++) {

        $queuedSubjectEnrollment = SubjectEnrollment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'academic_year' => 1,
        ]);
        $rows[] = [
            'student_enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'subject_enrollment_id' => $queuedSubjectEnrollment->id,
            'subject_id' => $subject->id,
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'position' => $position,
            'status' => EnrollmentClassWaitlist::StatusWaiting,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    for ($position = 1; $position <= 2; $position++) {
        $rows[] = [
            'student_enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'subject_enrollment_id' => $subjectEnrollment->id,
            'subject_id' => $subject->id,
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'position' => $position,
            'status' => EnrollmentClassWaitlist::StatusPromoted,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('enrollment_class_waitlists')->insert($chunk);
    }

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists?per_page=25&waitlist_page=1'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/enrollments/waitlists', false)
            ->where('stats.waiting_count', 260)
            ->where('stats.promoted_count', 2)
            ->where('waitlists_pagination.total', 262)
            ->where('waitlists_pagination.current_page', 1)
            ->where('waitlists_pagination.last_page', 11)
            ->where('waitlists.0.position', 1)
            ->has('waitlists', 25)
        );

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists?per_page=25&waitlist_page=99'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/enrollments/waitlists', false)
            ->where('stats.waiting_count', 260)
            ->where('waitlists_pagination.total', 262)
            ->where('waitlists_pagination.current_page', 11)
            ->where('waitlists.9.position', 260)
            ->where('waitlists.9.status', EnrollmentClassWaitlist::StatusWaiting)
            ->where('waitlists.10.status', EnrollmentClassWaitlist::StatusPromoted)
            ->has('waitlists', 12)
        );
});

it('applies search and program filters to both queues and their totals', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $courseA = Course::factory()->create(['code' => 'BSIT']);
    $courseB = Course::factory()->create(['code' => 'BSCS']);
    $subjectA = Subject::factory()->create(['course_id' => $courseA->id, 'code' => 'IT101', 'title' => 'Web Systems']);
    $subjectB = Subject::factory()->create(['course_id' => $courseB->id, 'code' => 'CS101', 'title' => 'Algorithms']);

    Classes::factory()->create([
        'subject_code' => 'IT101',
        'subject_ids' => [$subjectA->id],
        'course_codes' => [$courseA->id],
        'section' => 'BSIT-1A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 10,
    ]);
    Classes::factory()->create([
        'subject_code' => 'CS101',
        'subject_ids' => [$subjectB->id],
        'course_codes' => [$courseB->id],
        'section' => 'BSCS-1A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 10,
    ]);

    $studentA = Student::factory()->create([
        'course_id' => $courseA->id,
        'first_name' => 'Alice',
        'last_name' => 'Searchable',
    ]);
    $studentB = Student::factory()->create([
        'course_id' => $courseB->id,
        'first_name' => 'Bob',
        'last_name' => 'Different',
    ]);
    $enrollmentA = StudentEnrollment::factory()->create([
        'student_id' => $studentA->id,
        'course_id' => $courseA->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'school_id' => null,
    ]);
    $enrollmentB = StudentEnrollment::factory()->create([
        'student_id' => $studentB->id,
        'course_id' => $courseB->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'school_id' => null,
    ]);
    $subjectEnrollmentA = SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollmentA->id,
        'student_id' => $studentA->id,
        'subject_id' => $subjectA->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    $subjectEnrollmentB = SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollmentB->id,
        'student_id' => $studentB->id,
        'subject_id' => $subjectB->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);

    $waitlistA = EnrollmentClassWaitlist::query()->create([
        'student_enrollment_id' => $enrollmentA->id,
        'student_id' => $studentA->id,
        'subject_enrollment_id' => $subjectEnrollmentA->id,
        'subject_id' => $subjectA->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'position' => 1,
        'status' => EnrollmentClassWaitlist::StatusWaiting,
    ]);
    $waitlistB = EnrollmentClassWaitlist::query()->create([
        'student_enrollment_id' => $enrollmentB->id,
        'student_id' => $studentB->id,
        'subject_enrollment_id' => $subjectEnrollmentB->id,
        'subject_id' => $subjectB->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'position' => 1,
        'status' => EnrollmentClassWaitlist::StatusWaiting,
    ]);

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists?search=Searchable'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/enrollments/waitlists', false)
            ->where('stats.unassigned_count', 1)
            ->where('stats.auto_assignable_count', 1)
            ->where('stats.waiting_count', 1)
            ->where('unassigned_pagination.total', 1)
            ->where('unassigned.0.subject_enrollment_id', $subjectEnrollmentA->id)
            ->where('waitlists_pagination.total', 1)
            ->where('waitlists.0.id', $waitlistA->id)
        );

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists?search=CS101'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/enrollments/waitlists', false)
            ->where('stats.unassigned_count', 1)
            ->where('unassigned_pagination.total', 1)
            ->where('unassigned.0.subject_enrollment_id', $subjectEnrollmentB->id)
            ->where('waitlists_pagination.total', 1)
            ->where('waitlists.0.id', $waitlistB->id)
        );

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists?course_id='.$courseA->id))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/enrollments/waitlists', false)
            ->where('stats.unassigned_count', 1)
            ->where('stats.auto_assignable_count', 1)
            ->where('stats.waiting_count', 1)
            ->where('unassigned_pagination.total', 1)
            ->where('unassigned.0.subject_enrollment_id', $subjectEnrollmentA->id)
            ->where('waitlists_pagination.total', 1)
            ->where('waitlists.0.id', $waitlistA->id)
        );
});

it('requires explicit confirmation before auto-assigning the entire term', function (): void {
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
        'maximum_slots' => 10,
    ]);

    foreach (['Alice', 'Bob'] as $firstName) {
        $student = Student::factory()->create(['course_id' => $course->id, 'first_name' => $firstName]);
        $enrollment = StudentEnrollment::factory()->create([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'school_id' => null,
        ]);
        SubjectEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'academic_year' => 1,
        ]);
    }

    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/enrollments/waitlists/auto-assign'), [
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'waitlist_when_full' => true,
        ])
        ->assertRedirect();

    expect(ClassEnrollment::query()->where('class_id', $class->id)->count())->toBe(0);

    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/enrollments/waitlists/auto-assign'), [
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'scope' => 'filtered',
            'waitlist_when_full' => true,
        ])
        ->assertRedirect();

    expect(ClassEnrollment::query()->where('class_id', $class->id)->count())->toBe(0);

    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/enrollments/waitlists/auto-assign'), [
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'scope' => 'term',
            'confirm_entire_term' => true,
            'waitlist_when_full' => true,
        ])
        ->assertRedirect();

    expect(ClassEnrollment::query()->where('class_id', $class->id)->count())->toBe(2);
});

it('scopes bulk auto-assign to the active search or program filter', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $courseA = Course::factory()->create(['code' => 'BSIT']);
    $courseB = Course::factory()->create(['code' => 'BSCS']);
    $subjectA = Subject::factory()->create(['course_id' => $courseA->id, 'code' => 'IT101']);
    $subjectB = Subject::factory()->create(['course_id' => $courseB->id, 'code' => 'CS101']);

    $classA = Classes::factory()->create([
        'subject_code' => 'IT101',
        'subject_ids' => [$subjectA->id],
        'course_codes' => [$courseA->id],
        'section' => 'BSIT-1A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 10,
    ]);
    $classB = Classes::factory()->create([
        'subject_code' => 'CS101',
        'subject_ids' => [$subjectB->id],
        'course_codes' => [$courseB->id],
        'section' => 'BSCS-1A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 10,
    ]);

    $makeUnassigned = function (Course $course, Subject $subject, string $firstName): array {
        $student = Student::factory()->create(['course_id' => $course->id, 'first_name' => $firstName]);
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
        ]);

        return [$student, $enrollment, $subjectEnrollment];
    };

    [$alice, , $aliceEnrollment] = $makeUnassigned($courseA, $subjectA, 'Alice');
    [$carol, , $carolEnrollment] = $makeUnassigned($courseA, $subjectA, 'Carol');
    [$bob, , $bobEnrollment] = $makeUnassigned($courseB, $subjectB, 'Bob');

    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/enrollments/waitlists/auto-assign'), [
            'school_year' => '2025 - 2026',
            'semester' => 2,
            'scope' => 'filtered',
            'search' => 'Alice',
        ])
        ->assertSessionHasErrors('school_year');

    expect(ClassEnrollment::query()->whereIn('class_id', [$classA->id, $classB->id])->exists())->toBeFalse();

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/enrollments/waitlists?'.http_build_query(['search' => 'IT_01'])))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('unassigned', 0)
            ->where('stats.unassigned_count', 0)
            ->where('unassigned_pagination.total', 0)
        );

    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/enrollments/waitlists/auto-assign'), [
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'scope' => 'filtered',
            'search' => 'Alice',
            'waitlist_when_full' => false,
        ])
        ->assertRedirect();

    expect(ClassEnrollment::query()->where('student_id', $alice->id)->where('class_id', $classA->id)->exists())->toBeTrue();
    expect(ClassEnrollment::query()->where('student_id', $carol->id)->exists())->toBeFalse();
    expect(ClassEnrollment::query()->where('student_id', $bob->id)->exists())->toBeFalse();
    expect($carolEnrollment->fresh()->class_id)->toBeNull();
    expect($bobEnrollment->fresh()->class_id)->toBeNull();

    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/enrollments/waitlists/auto-assign'), [
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'scope' => 'filtered',
            'course_id' => $courseA->id,
            'waitlist_when_full' => false,
        ])
        ->assertRedirect();

    expect(ClassEnrollment::query()->where('student_id', $carol->id)->where('class_id', $classA->id)->exists())->toBeTrue();
    expect(ClassEnrollment::query()->where('student_id', $bob->id)->where('class_id', $classB->id)->exists())->toBeFalse();
    expect($aliceEnrollment->fresh()->class_id)->toBe($classA->id);
    expect($bobEnrollment->fresh()->class_id)->toBeNull();
});

it('scopes bulk auto-assign to selected subject enrollments', function (): void {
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
        'maximum_slots' => 10,
    ]);

    $students = [];
    $subjectEnrollments = [];
    foreach (['Alice', 'Bob'] as $firstName) {
        $student = Student::factory()->create(['course_id' => $course->id, 'first_name' => $firstName]);
        $enrollment = StudentEnrollment::factory()->create([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'school_id' => null,
        ]);
        $students[] = $student;
        $subjectEnrollments[] = SubjectEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'academic_year' => 1,
        ]);
    }

    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/enrollments/waitlists/auto-assign'), [
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'scope' => 'selected',
            'subject_enrollment_ids' => [$subjectEnrollments[0]->id],
            'waitlist_when_full' => false,
        ])
        ->assertRedirect();

    expect(ClassEnrollment::query()->where('student_id', $students[0]->id)->where('class_id', $class->id)->exists())->toBeTrue();
    expect(ClassEnrollment::query()->where('student_id', $students[1]->id)->exists())->toBeFalse();
    expect($subjectEnrollments[1]->fresh()->class_id)->toBeNull();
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
