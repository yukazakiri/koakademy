<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\User;

beforeEach(function (): void {
    $this->schoolA = School::factory()->create(['code' => 'SCH-A']);
    $this->schoolB = School::factory()->create(['code' => 'SCH-B']);

    $this->adminA = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->schoolA->id,
    ]);

    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
    ]);
});

it('forbids non-admin users from accessing /api/v1/admin/sync/delta', function (): void {
    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->schoolA->id,
    ]);

    $this->actingAs($studentUser, 'sanctum')
        ->withHeader('X-KoAkademy-School', (string) $this->schoolA->id)
        ->getJson('/api/v1/admin/sync/delta')
        ->assertForbidden();
});

it('performs tenant-scoped full hydrate, incremental delta sync with soft deletes, and 304 ETag hits', function (): void {
    $courseA = Course::factory()->create(['school_id' => $this->schoolA->id, 'code' => 'BSCS', 'title' => 'BS Computer Science']);
    $courseB = Course::factory()->create(['school_id' => $this->schoolB->id, 'code' => 'BSBA', 'title' => 'BS Business Admin']);

    $studentA = Student::factory()->create([
        'school_id' => $this->schoolA->id,
        'course_id' => $courseA->id,
        'student_id' => 2026101,
        'first_name' => 'Elena',
        'last_name' => 'Marquez',
    ]);
    $studentB = Student::factory()->create([
        'school_id' => $this->schoolB->id,
        'course_id' => $courseB->id,
        'student_id' => 2026999,
        'first_name' => 'TenantB',
        'last_name' => 'Hidden',
    ]);

    $enrollmentA = StudentEnrollment::query()->create([
        'school_id' => $this->schoolA->id,
        'student_id' => $studentA->id,
        'course_id' => $courseA->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 2,
        'status' => 'Enrolled',
    ]);
    StudentTuition::query()->create([
        'student_id' => $studentA->id,
        'enrollment_id' => $enrollmentA->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 2,
        'overall_tuition' => 30000,
        'total_tuition' => 25000,
        'total_balance' => 15000,
        'paid' => 15000,
        'status' => 'Downpayment',
    ]);

    $classA = Classes::query()->create([
        'school_id' => $this->schoolA->id,
        'subject_code' => 'CS 201',
        'section' => 'BSCS-2A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
        'maximum_slots' => 40,
    ]);

    $facultyA = Faculty::query()->create([
        'school_id' => $this->schoolA->id,
        'faculty_id_number' => 'FAC-100',
        'first_name' => 'Rafael',
        'last_name' => 'Navarro',
        'email' => 'r.navarro@school.edu',
        'password' => bcrypt('password'),
        'department' => 'CS',
        'position' => 'Instructor',
        'status' => 'active',
    ]);

    // 1. Full hydrate scoped strictly to School A
    $full = $this->actingAs($this->adminA, 'sanctum')
        ->withHeader('X-KoAkademy-School', (string) $this->schoolA->id)
        ->getJson('/api/v1/admin/sync/delta')
        ->assertSuccessful();

    $full->assertJsonPath('meta.mode', 'full')
        ->assertJsonPath('meta.school_id', $this->schoolA->id)
        ->assertJsonPath('data.students.upserts.0.id', (string) $studentA->id)
        ->assertJsonPath('data.enrollments.upserts.0.balance', 15000)
        ->assertJsonPath('data.classes.upserts.0.id', (string) $classA->id)
        ->assertJsonPath('data.faculty.upserts.0.id', (string) $facultyA->id)
        ->assertJsonPath('data.courses.upserts.0.code', 'BSCS');

    expect(collect($full->json('data.students.upserts'))->pluck('id')->all())
        ->not->toContain((string) $studentB->id);

    $etag = $full->headers->get('ETag');
    expect($etag)->not->toBeNull();

    // 2. Conditional GET with matching ETag returns 304 Not Modified
    $this->actingAs($this->adminA, 'sanctum')
        ->withHeaders([
            'X-KoAkademy-School' => (string) $this->schoolA->id,
            'If-None-Match' => (string) $etag,
        ])
        ->getJson('/api/v1/admin/sync/delta')
        ->assertStatus(304);

    // 3. Advance clock past the 1s overlap window, create a new student, soft-delete original student
    $cursor = now()->utc()->addSeconds(5)->toIso8601String();
    $this->travel(10)->seconds();

    $studentA2 = Student::factory()->create([
        'school_id' => $this->schoolA->id,
        'course_id' => $courseA->id,
        'student_id' => 2026102,
        'first_name' => 'Marco',
        'last_name' => 'Reyes',
    ]);
    $studentA->delete();

    $delta = $this->actingAs($this->adminA, 'sanctum')
        ->withHeader('X-KoAkademy-School', (string) $this->schoolA->id)
        ->getJson('/api/v1/admin/sync/delta?entities=students&since='.urlencode($cursor))
        ->assertSuccessful();

    $delta->assertJsonPath('meta.mode', 'delta');
    expect(collect($delta->json('data.students.upserts'))->pluck('id')->all())
        ->toBe([(string) $studentA2->id]);
    expect($delta->json('data.students.deleted_ids'))
        ->toBe([(string) $studentA->id]);
});

it('serves conditional 304 ETag responses on read-heavy options and schedule endpoints', function (): void {
    foreach (['/api/v1/admin/students/options', '/api/v1/admin/enrollments/options', '/api/v1/admin/records/room-schedules?term=current'] as $endpoint) {
        $first = $this->actingAs($this->adminA, 'sanctum')
            ->withHeader('X-KoAkademy-School', (string) $this->schoolA->id)
            ->getJson($endpoint)
            ->assertSuccessful();

        $etag = $first->headers->get('ETag');
        expect($etag)->not->toBeNull();

        $this->actingAs($this->adminA, 'sanctum')
            ->withHeaders([
                'X-KoAkademy-School' => (string) $this->schoolA->id,
                'If-None-Match' => (string) $etag,
            ])
            ->getJson($endpoint)
            ->assertStatus(304);
    }
});
