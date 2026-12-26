<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Str;

it('computes accurate grade distribution and passing rate from scalar numeric averages', function (): void {
    $school = School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::SuperAdmin, 'school_id' => $school->id]);
    $faculty = Faculty::query()->create([
        'id' => (string) Str::uuid(),
        'first_name' => 'Prof',
        'last_name' => 'Stats',
        'email' => 'stats-prof@example.edu',
        'password' => bcrypt('secret'),
        'status' => 'active',
        'faculty_id_number' => 'FAC-ST1',
        'school_id' => $school->id,
    ]);
    $class = Classes::query()->create([
        'subject_code' => 'MATH101',
        'section' => 'A',
        'faculty_id' => $faculty->id,
        'school_year' => '2025-2026',
        'semester' => 1,
        'maximum_slots' => 40,
        'school_id' => $school->id,
    ]);

    foreach ([95.0, 80.0, 60.0] as $score) {
        $student = Student::factory()->create(['school_id' => $school->id]);
        ClassEnrollment::query()->create([
            'class_id' => $class->id,
            'student_id' => $student->id,
            'status' => true,
            'total_average' => $score,
            'school_id' => $school->id,
        ]);
    }

    $response = $this->actingAs($admin, 'sanctum')
        ->getJson("/api/class-enrollments/class/{$class->id}/statistics")
        ->assertOk();

    $response
        ->assertJsonPath('data.total_students', 3)
        ->assertJsonPath('data.grade_distribution.A (93-100)', 1)
        ->assertJsonPath('data.grade_distribution.B (85-92)', 0)
        ->assertJsonPath('data.grade_distribution.C (77-84)', 1)
        ->assertJsonPath('data.grade_distribution.D (70-76)', 0)
        ->assertJsonPath('data.grade_distribution.F (Below 70)', 1)
        ->assertJsonPath('data.passing_rate', 66.67);
});
