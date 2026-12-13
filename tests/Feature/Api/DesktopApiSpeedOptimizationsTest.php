<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Classes;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\User;
use App\Modules\ModuleManifestRepository;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->school = School::factory()->create();
    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);

    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
    ]);
});

it('serves unified scout search results on /api/v1/admin/search and blocks non-admin users', function (): void {
    config(['scout.driver' => 'database']);

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'student_id' => 2026991,
        'first_name' => 'Katarina',
        'last_name' => 'Velasquez',
        'email' => 'katarina.velasquez@school.edu',
    ]);

    $nonAdmin = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
    ]);

    $this->actingAs($nonAdmin, 'sanctum')
        ->getJson('/api/v1/admin/search?q=Velasquez')
        ->assertForbidden();

    $response = $this->actingAs($this->admin, 'sanctum')
        ->withHeader('X-KoAkademy-School', (string) $this->school->id)
        ->getJson('/api/v1/admin/search?q=Velasquez')
        ->assertSuccessful();

    $response->assertJsonPath('meta.query', 'Velasquez')
        ->assertJsonPath('meta.type', 'all')
        ->assertJsonPath('data.students.0.id', $student->id)
        ->assertJsonPath('data.students.0.student_id', $student->student_id);
});

it('filters classes and room schedules to the current academic term when term=current is requested', function (): void {
    $room = Room::query()->create([
        'school_id' => $this->school->id,
        'name' => 'Speed Lab 101',
        'building' => 'Main',
        'type' => 'Lab',
        'capacity' => 40,
        'is_active' => true,
    ]);

    $currentClass = Classes::query()->create([
        'school_id' => $this->school->id,
        'subject_code' => 'CS 401',
        'section' => 'BSCS-4A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'room_id' => $room->id,
        'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
        'maximum_slots' => 40,
    ]);

    $oldClass = Classes::query()->create([
        'school_id' => $this->school->id,
        'subject_code' => 'CS 101',
        'section' => 'BSCS-1A',
        'school_year' => '2024 - 2025',
        'semester' => 2,
        'room_id' => $room->id,
        'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
        'maximum_slots' => 40,
    ]);

    Schedule::query()->create([
        'class_id' => $currentClass->id,
        'room_id' => $room->id,
        'day_of_week' => 'Monday',
        'start_time' => '09:00',
        'end_time' => '10:30',
        'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
        'status' => 'active',
    ]);

    Schedule::query()->create([
        'class_id' => $oldClass->id,
        'room_id' => $room->id,
        'day_of_week' => 'Tuesday',
        'start_time' => '09:00',
        'end_time' => '10:30',
        'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
        'status' => 'active',
    ]);

    $classesResponse = $this->actingAs($this->admin, 'sanctum')
        ->withHeader('X-KoAkademy-School', (string) $this->school->id)
        ->getJson('/api/v1/admin/classes?term=current')
        ->assertSuccessful();

    $classIds = collect($classesResponse->json('data'))->pluck('id')->all();
    expect($classIds)->toContain((string) $currentClass->id)
        ->not->toContain((string) $oldClass->id);

    $schedulesResponse = $this->actingAs($this->admin, 'sanctum')
        ->withHeader('X-KoAkademy-School', (string) $this->school->id)
        ->getJson('/api/v1/admin/records/room-schedules?term=current')
        ->assertSuccessful();

    $schedulesResponse->assertJsonPath('data.term_scope', 'current');
    $scheduleClassIds = collect($schedulesResponse->json('data.schedules'))->pluck('class_id')->all();
    expect($scheduleClassIds)->toContain((string) $currentClass->id)
        ->not->toContain((string) $oldClass->id);
});

it('allows accounting officers on enrollment finance endpoints and batches tuition balance queries', function (): void {
    $accountingOfficer = User::factory()->create([
        'role' => UserRole::AccountingOfficer,
        'school_id' => $this->school->id,
    ]);

    $course = Course::factory()->create([
        'school_id' => $this->school->id,
    ]);

    for ($i = 1; $i <= 12; $i++) {
        $student = Student::factory()->create([
            'school_id' => $this->school->id,
            'course_id' => $course->id,
        ]);

        $enrollment = StudentEnrollment::query()->create([
            'school_id' => $this->school->id,
            'student_id' => $student->id,
            'course_id' => $course->id,
            'school_year' => '2026 - 2027',
            'semester' => 1,
            'academic_year' => 1,
            'status' => 'Pending',
            'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
        ]);

        StudentTuition::query()->create([
            'student_id' => $student->id,
            'enrollment_id' => $enrollment->id,
            'school_year' => '2026 - 2027',
            'semester' => 1,
            'academic_year' => 1,
            'overall_tuition' => 25000,
            'total_tuition' => 20000,
            'total_balance' => 25000,
            'paid' => 0,
            'status' => 'Pending',
        ]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    $response = $this->actingAs($accountingOfficer, 'sanctum')
        ->withHeader('X-KoAkademy-School', (string) $this->school->id)
        ->getJson('/api/v1/admin/enrollments')
        ->assertSuccessful();

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $response->assertJsonPath('analytics.active_count', 12)
        ->assertJsonPath('analytics.unpaid_count', 12);

    // Without batching, 12 enrollments execute 60+ billing queries alone; batched stays constant O(1).
    expect(count($queries))->toBeLessThan(35);

    // Directly exercise requireFinanceOrAdmin (previously crashed on undefined UserRole::Accounting).
    $firstEnrollmentId = (int) $response->json('data.0.id');
    $this->actingAs($accountingOfficer, 'sanctum')
        ->withHeader('X-KoAkademy-School', (string) $this->school->id)
        ->postJson("/api/v1/admin/enrollments/{$firstEnrollmentId}/recalculate-balance")
        ->assertSuccessful();
});

it('fast-paths core app controllers in ModuleManifestRepository without scanning modules', function (): void {
    $repository = app(ModuleManifestRepository::class);

    expect($repository->owningFile(app_path('Http/Controllers/Api/V1/AdminPortalController.php')))
        ->toBeNull();
});
