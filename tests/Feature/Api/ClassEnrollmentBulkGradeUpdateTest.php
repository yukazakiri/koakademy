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
use Spatie\Activitylog\Models\Activity;

/**
 * The bulk grade endpoint used to run three queries per student (a lookup, an
 * update and a relation load) with no transaction and no chunking, so a class
 * of 200 students turned into 600 statements in a single request.
 */
beforeEach(function (): void {
    $this->school = School::factory()->create();
    $this->faculty = Faculty::factory()->create(['school_id' => $this->school->id]);
    $this->class = Classes::factory()->create([
        'faculty_id' => $this->faculty->id,
        'school_id' => $this->school->id,
    ]);
    $this->user = User::factory()->create([
        'role' => UserRole::Instructor,
        'email' => $this->faculty->email,
        'record_id' => $this->faculty->id,
        'faculty_id_number' => $this->faculty->faculty_id_number,
        'school_id' => $this->school->id,
    ]);
});

/**
 * @return array<string, mixed>
 */
function enrollmentState(array $overrides = []): array
{
    return array_merge([
        'prelim_grade' => null,
        'midterm_grade' => null,
        'finals_grade' => null,
        'total_average' => null,
    ], $overrides);
}

it('updates the grades of every student in one request', function (): void {
    $students = Student::factory()->count(3)->create(['school_id' => $this->school->id]);

    $enrollments = $students->map(fn (Student $student): ClassEnrollment => ClassEnrollment::factory()->create([
        'class_id' => $this->class->id,
        'student_id' => $student->id,
        'school_id' => $this->school->id,
        ...enrollmentState(),
    ]));

    $response = $this->actingAs($this->user, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => $enrollments->map(fn (ClassEnrollment $enrollment): array => [
                'enrollment_id' => $enrollment->id,
                'prelim_grade' => 80,
                'midterm_grade' => 90,
                'finals_grade' => 100,
            ])->all(),
        ]);

    $response->assertOk()
        ->assertJsonPath('data.total_updated', 3)
        ->assertJsonPath('data.total_errors', 0);

    foreach ($enrollments as $enrollment) {
        $fresh = $enrollment->fresh();

        expect((float) $fresh->prelim_grade)->toBe(80.0)
            ->and((float) $fresh->midterm_grade)->toBe(90.0)
            ->and((float) $fresh->finals_grade)->toBe(100.0)
            // 80 * 0.3 + 90 * 0.3 + 100 * 0.4
            ->and((float) $fresh->total_average)->toBe(91.0);
    }
});

it('computes the total average with the active school grading policy weights', function (): void {
    config()->set('class_grading.weights', [
        'prelim' => 0.1,
        'midterm' => 0.1,
        'finals' => 0.8,
    ]);

    $published = app(App\Services\GradingSystemService::class)->publishForSchool($this->school, [
        ...App\Services\GradingSystemService::defaults(),
        'components' => [
            ['id' => 'prelim', 'key' => 'prelim', 'label' => 'Prelim', 'weight' => 50, 'required' => true, 'sort_order' => 0],
            ['id' => 'midterm', 'key' => 'midterm', 'label' => 'Midterm', 'weight' => 25, 'required' => true, 'sort_order' => 1],
            ['id' => 'final', 'key' => 'final', 'label' => 'Final', 'weight' => 25, 'required' => true, 'sort_order' => 2],
        ],
    ], author: $this->user);

    $enrollment = ClassEnrollment::factory()->create([
        'class_id' => $this->class->id,
        'student_id' => Student::factory()->create(['school_id' => $this->school->id])->id,
        'school_id' => $this->school->id,
        ...enrollmentState(),
    ]);

    $this->actingAs($this->user, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [[
                'enrollment_id' => $enrollment->id,
                'prelim_grade' => 100,
                'midterm_grade' => 0,
                'finals_grade' => 0,
            ]],
        ])
        ->assertOk();

    $fresh = $enrollment->fresh();

    expect((float) $fresh->total_average)->toBe(50.0)
        ->and($fresh->grading_policy_version_id)->toBe($published['policy_version_id'])
        ->and($fresh->grade_outcome)->toBe('fail')
        ->and($fresh->grading_components)->toEqual([
            'prelim' => 100.0,
            'midterm' => 0.0,
            'final' => 0.0,
        ]);
});

it('clears the stored total average and derived fields when a required grade is cleared', function (): void {
    $enrollment = ClassEnrollment::factory()->create([
        'class_id' => $this->class->id,
        'student_id' => Student::factory()->create(['school_id' => $this->school->id])->id,
        'school_id' => $this->school->id,
        ...enrollmentState([
            'prelim_grade' => 80,
            'midterm_grade' => 90,
            'finals_grade' => 100,
            'total_average' => 91,
            'grade_symbol' => 'A',
            'grade_outcome' => 'pass',
            'grade_quality_points' => 4.0,
        ]),
    ]);

    $this->actingAs($this->user, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [[
                'enrollment_id' => $enrollment->id,
                'prelim_grade' => null,
            ]],
        ])
        ->assertOk();

    $fresh = $enrollment->fresh();

    expect($fresh->prelim_grade)->toBeNull()
        ->and($fresh->total_average)->toBeNull()
        ->and($fresh->grade_symbol)->toBeNull()
        ->and($fresh->grade_outcome)->toBe('incomplete')
        ->and($fresh->grade_quality_points)->toBeNull()
        ->and($fresh->grading_policy_version_id)->not->toBeNull()
        ->and($fresh->grading_components)->toEqual([
            'prelim' => null,
            'midterm' => 90.0,
            'final' => 100.0,
        ]);
});

it('reports enrollments that belong to another class as errors', function (): void {
    $otherClass = Classes::factory()->create(['school_id' => $this->school->id]);

    $enrollment = ClassEnrollment::factory()->create([
        'class_id' => $otherClass->id,
        'student_id' => Student::factory()->create(['school_id' => $this->school->id])->id,
        'school_id' => $this->school->id,
        ...enrollmentState(),
    ]);

    $response = $this->actingAs($this->user, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [[
                'enrollment_id' => $enrollment->id,
                'prelim_grade' => 80,
                'midterm_grade' => 90,
                'finals_grade' => 100,
            ]],
        ]);

    $response->assertOk()
        ->assertJsonPath('data.total_updated', 0)
        ->assertJsonPath('data.total_errors', 1)
        ->assertJsonPath('data.errors.0.enrollment_id', $enrollment->id);

    expect($enrollment->fresh()->prelim_grade)->toBeNull();
});

it('keeps the audit trail of a bulk grade update', function (): void {
    activity()->enableLogging();
    Activity::query()->delete();

    $enrollment = ClassEnrollment::factory()->create([
        'class_id' => $this->class->id,
        'student_id' => Student::factory()->create(['school_id' => $this->school->id])->id,
        'school_id' => $this->school->id,
        ...enrollmentState(),
    ]);

    $this->actingAs($this->user, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [[
                'enrollment_id' => $enrollment->id,
                'prelim_grade' => 80,
                'midterm_grade' => 90,
                'finals_grade' => 100,
            ]],
        ])
        ->assertOk();

    $activity = Activity::query()
        ->where('log_name', 'class_enrollments')
        ->where('event', 'updated')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->subject_type)->toBe(ClassEnrollment::class)
        ->and($activity->subject_id)->toBe($enrollment->id)
        ->and($activity->attribute_changes->get('attributes'))->toHaveKey('prelim_grade')
        ->and($activity->attribute_changes->get('old'))->toHaveKey('prelim_grade');
});

it('writes every grade with a single statement', function (): void {
    $students = Student::factory()->count(25)->create(['school_id' => $this->school->id]);

    $enrollments = $students->map(fn (Student $student): ClassEnrollment => ClassEnrollment::factory()->create([
        'class_id' => $this->class->id,
        'student_id' => $student->id,
        'school_id' => $this->school->id,
        ...enrollmentState(),
    ]));

    $payload = [
        'grades' => $enrollments->map(fn (ClassEnrollment $enrollment): array => [
            'enrollment_id' => $enrollment->id,
            'prelim_grade' => 80,
            'midterm_grade' => 90,
            'finals_grade' => 100,
        ])->all(),
    ];

    $statements = [];

    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $this->actingAs($this->user, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", $payload)
        ->assertOk()
        ->assertJsonPath('data.total_updated', 25);

    $upserts = array_filter(
        $statements,
        static fn (string $sql): bool => str_contains($sql, 'on conflict')
    );

    $perStudentUpdates = array_filter(
        $statements,
        static fn (string $sql): bool => str_starts_with(mb_strtolower(mb_trim($sql)), 'update "class_enrollments"')
    );

    expect($upserts)->toHaveCount(1)
        ->and($perStudentUpdates)->toHaveCount(0);
});
