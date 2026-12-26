<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('avoids N+1 queries across distinct classes and verified enrollments in class enrollment API responses', function (): void {
    $school = School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::SuperAdmin, 'school_id' => $school->id]);
    $verifier = User::factory()->create(['role' => UserRole::Registrar, 'school_id' => $school->id]);
    $faculty = Faculty::query()->create([
        'id' => (string) Str::uuid(),
        'first_name' => 'Prof',
        'last_name' => 'Batch',
        'email' => 'batch-prof@example.edu',
        'password' => bcrypt('secret'),
        'status' => 'active',
        'faculty_id_number' => 'FAC-B1',
        'school_id' => $school->id,
    ]);

    $seedEnrollments = function (int $start, int $count) use ($school, $faculty, $verifier): Classes {
        $lastClass = null;
        foreach (range($start, $start + $count - 1) as $i) {
            $class = Classes::query()->create([
                'subject_code' => "CS{$i}01",
                'section' => 'A',
                'faculty_id' => $faculty->id,
                'school_year' => '2025-2026',
                'semester' => 1,
                'maximum_slots' => 40,
                'school_id' => $school->id,
            ]);
            $student = Student::factory()->create(['school_id' => $school->id]);
            ClassEnrollment::query()->create([
                'class_id' => $class->id,
                'student_id' => $student->id,
                'status' => true,
                'verified_by' => $verifier->id,
                'school_id' => $school->id,
            ]);
            $lastClass = $class;
        }

        return $lastClass;
    };

    $countQueries = function (string $url) use ($admin): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin, 'sanctum')->getJson($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    // Baseline with 2 distinct classes
    $seedEnrollments(1, 2);
    $baselineQueries = $countQueries('/api/class-enrollments?per_page=20');

    // Add 6 more distinct classes (8 total) — query count must not scale with row count
    $lastClass = $seedEnrollments(3, 6);
    $expandedQueries = $countQueries('/api/class-enrollments?per_page=20');

    expect($expandedQueries)->toBeLessThanOrEqual($baselineQueries);

    // Also verify byClass endpoint returns 200 with loaded relations
    $this->actingAs($admin, 'sanctum')
        ->getJson("/api/class-enrollments/class/{$lastClass->id}?per_page=20")
        ->assertOk()
        ->assertJsonCount(1, 'data');
});
