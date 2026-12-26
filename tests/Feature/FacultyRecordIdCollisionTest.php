<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Faculty;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\FacultySignupService;
use App\Services\StudentConfigurationService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

it('does not block faculty signup when a student user shares the same numeric record_id', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $school->id);

    $faculty = Faculty::query()->create([
        'id' => (string) Str::uuid(),
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada-faculty@example.edu',
        'password' => bcrypt('secret'),
        'status' => 'active',
        'faculty_id_number' => 'FAC-1001',
        'school_id' => $school->id,
    ]);

    // Create a colliding student user carrying the same record_id string
    $student = Student::factory()->create(['school_id' => $school->id]);
    User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
        'record_id' => (string) $faculty->id,
        'email' => 'colliding-student@example.edu',
        'faculty_id_number' => null,
    ]);

    $service = app(FacultySignupService::class);
    $resolved = $service->resolveForSignup('ada-faculty@example.edu', 'FAC-1001');
    expect($resolved->id)->toBe($faculty->id);

    // Once genuinely claimed by a faculty-backed account, duplicate signup must be rejected
    User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $school->id,
        'record_id' => (string) $faculty->id,
        'faculty_id_number' => 'FAC-1001',
        'email' => 'claimed-ada@example.edu',
    ]);

    expect(fn () => $service->resolveForSignup('ada-faculty@example.edu', 'FAC-1001'))
        ->toThrow(ValidationException::class);
});
