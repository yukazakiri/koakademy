<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\GradingSystemService;

beforeEach(function (): void {
    config(['activitylog.enabled' => false]);

    $this->school = School::factory()->create();
    $this->faculty = Faculty::factory()->create(['school_id' => $this->school->id]);
    $this->class = Classes::factory()->create([
        'faculty_id' => $this->faculty->id,
        'school_id' => $this->school->id,
    ]);
    $this->facultyUser = User::factory()->create([
        'role' => UserRole::Instructor,
        'email' => $this->faculty->email,
        'record_id' => $this->faculty->id,
        'faculty_id_number' => $this->faculty->faculty_id_number,
        'school_id' => $this->school->id,
    ]);
    $this->platformAdmin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => null,
    ]);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function weightedPolicy(array $overrides = []): array
{
    return [
        ...GradingSystemService::defaults(),
        'name' => 'Weighted 20/30/50 Policy',
        'input_type' => 'numeric',
        'numeric_min' => 0,
        'numeric_max' => 100,
        'direction' => 'higher_is_better',
        'decimal_places' => 2,
        'bands' => [
            ['id' => 'a', 'label' => 'Excellent', 'min' => 92, 'max' => 100, 'symbol' => 'A', 'outcome' => 'pass', 'quality_points' => 4.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'b', 'label' => 'Good', 'min' => 80, 'max' => 91.99, 'symbol' => 'B', 'outcome' => 'pass', 'quality_points' => 3.0, 'color' => 'info', 'sort_order' => 1],
            ['id' => 'f', 'label' => 'Fail', 'min' => 0, 'max' => 79.99, 'symbol' => 'F', 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 2],
        ],
        'components' => [
            ['id' => 'prelim', 'key' => 'prelim', 'label' => 'Prelim', 'weight' => 20, 'required' => true, 'sort_order' => 0],
            ['id' => 'midterm', 'key' => 'midterm', 'label' => 'Midterm', 'weight' => 30, 'required' => true, 'sort_order' => 1],
            ['id' => 'final', 'key' => 'final', 'label' => 'Final', 'weight' => 50, 'required' => true, 'sort_order' => 2],
        ],
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pointScalePolicy(array $overrides = []): array
{
    return [
        ...GradingSystemService::defaults(),
        'name' => 'Philippine 1.0-5.0 Scale',
        'input_type' => 'numeric',
        'numeric_min' => 1.0,
        'numeric_max' => 5.0,
        'direction' => 'lower_is_better',
        'decimal_places' => 2,
        'bands' => [
            ['id' => 'excellent', 'label' => 'Superior', 'min' => 1.0, 'max' => 1.75, 'symbol' => 'S', 'outcome' => 'pass', 'quality_points' => 4.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'pass', 'label' => 'Passed', 'min' => 1.76, 'max' => 3.0, 'symbol' => 'P', 'outcome' => 'pass', 'quality_points' => 2.5, 'color' => 'info', 'sort_order' => 1],
            ['id' => 'fail', 'label' => 'Failed', 'min' => 3.01, 'max' => 5.0, 'symbol' => 'F', 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 2],
        ],
        'components' => [
            ['id' => 'prelim', 'key' => 'prelim', 'label' => 'Prelim', 'weight' => 25, 'required' => true, 'sort_order' => 0],
            ['id' => 'midterm', 'key' => 'midterm', 'label' => 'Midterm', 'weight' => 25, 'required' => true, 'sort_order' => 1],
            ['id' => 'final', 'key' => 'final', 'label' => 'Final', 'weight' => 50, 'required' => true, 'sort_order' => 2],
        ],
        ...$overrides,
    ];
}

function makeEnrollment(School $school, Classes $class, array $overrides = []): ClassEnrollment
{
    return ClassEnrollment::factory()->create([
        'class_id' => $class->id,
        'student_id' => Student::factory()->create(['school_id' => $school->id])->id,
        'school_id' => $school->id,
        'prelim_grade' => null,
        'midterm_grade' => null,
        'finals_grade' => null,
        'total_average' => null,
        'grading_policy_version_id' => null,
        'grading_components' => null,
        'grade_symbol' => null,
        'grade_outcome' => null,
        'grade_quality_points' => null,
        ...$overrides,
    ]);
}

function gradeSnapshot(ClassEnrollment $enrollment): array
{
    $fresh = $enrollment->fresh();

    return [
        'prelim_grade' => $fresh->prelim_grade === null ? null : (float) $fresh->prelim_grade,
        'midterm_grade' => $fresh->midterm_grade === null ? null : (float) $fresh->midterm_grade,
        'finals_grade' => $fresh->finals_grade === null ? null : (float) $fresh->finals_grade,
        'total_average' => $fresh->total_average === null ? null : (float) $fresh->total_average,
        'grading_policy_version_id' => $fresh->grading_policy_version_id,
        'grading_components' => $fresh->grading_components,
        'grade_symbol' => $fresh->grade_symbol,
        'grade_outcome' => $fresh->grade_outcome,
        'grade_quality_points' => $fresh->grade_quality_points === null ? null : (float) $fresh->grade_quality_points,
    ];
}

it('produces identical grades and derived fields across store, update, updateGrades, bulk, and finalize with non-default weights', function (): void {
    // Deliberately diverge global config weights from the school's active policy.
    config()->set('class_grading.weights', [
        'prelim' => 0.7,
        'midterm' => 0.2,
        'finals' => 0.1,
    ]);

    $published = app(GradingSystemService::class)->publishForSchool(
        $this->school,
        weightedPolicy(),
        author: $this->facultyUser,
    );

    $storeStudent = Student::factory()->create(['school_id' => $this->school->id]);
    $updateEnrollment = makeEnrollment($this->school, $this->class);
    $gradesEnrollment = makeEnrollment($this->school, $this->class);
    $bulkEnrollment = makeEnrollment($this->school, $this->class);
    $finalizeEnrollment = makeEnrollment($this->school, $this->class, [
        'prelim_grade' => 80,
        'midterm_grade' => 90,
        'finals_grade' => 100,
        'total_average' => null,
    ]);

    // 80 * 0.20 + 90 * 0.30 + 100 * 0.50 = 16 + 27 + 50 = 93.0 (band A, pass, 4.0)
    $expected = [
        'prelim_grade' => 80.0,
        'midterm_grade' => 90.0,
        'finals_grade' => 100.0,
        'total_average' => 93.0,
        'grading_policy_version_id' => $published['policy_version_id'],
        'grading_components' => [
            'prelim' => 80,
            'midterm' => 90,
            'final' => 100,
        ],
        'grade_symbol' => 'A',
        'grade_outcome' => 'pass',
        'grade_quality_points' => 4.0,
    ];

    $storeId = $this->actingAs($this->facultyUser, 'sanctum')
        ->postJson('/api/class-enrollments', [
            'class_id' => $this->class->id,
            'student_id' => $storeStudent->id,
            'prelim_grade' => 80,
            'midterm_grade' => 90,
            'finals_grade' => 100,
        ])
        ->assertCreated()
        ->json('data.id');

    $this->actingAs($this->facultyUser, 'sanctum')
        ->putJson("/api/class-enrollments/{$updateEnrollment->id}", [
            'prelim_grade' => 80,
            'midterm_grade' => 90,
            'finals_grade' => 100,
        ])
        ->assertOk();

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$gradesEnrollment->id}/grades", [
            'prelim_grade' => 80,
            'midterm_grade' => 90,
            'finals_grade' => 100,
        ])
        ->assertOk();

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [[
                'enrollment_id' => $bulkEnrollment->id,
                'prelim_grade' => 80,
                'midterm_grade' => 90,
                'finals_grade' => 100,
            ]],
        ])
        ->assertOk();

    $this->actingAs($this->facultyUser, 'sanctum')
        ->postJson("/api/class-enrollments/{$finalizeEnrollment->id}/finalize")
        ->assertOk();

    expect(gradeSnapshot(ClassEnrollment::findOrFail($storeId)))->toBe($expected)
        ->and(gradeSnapshot($updateEnrollment))->toBe($expected)
        ->and(gradeSnapshot($gradesEnrollment))->toBe($expected)
        ->and(gradeSnapshot($bulkEnrollment))->toBe($expected)
        ->and(gradeSnapshot($finalizeEnrollment))->toBe($expected)
        ->and($finalizeEnrollment->fresh()->is_grades_finalized)->toBeTrue();
});

it('validates and evaluates non-default 1.0-5.0 scale consistently across single, bulk, and finalize paths', function (): void {
    $published = app(GradingSystemService::class)->publishForSchool(
        $this->school,
        pointScalePolicy(),
        author: $this->facultyUser,
    );

    $single = makeEnrollment($this->school, $this->class);
    $bulk = makeEnrollment($this->school, $this->class);
    $studentForStore = Student::factory()->create(['school_id' => $this->school->id]);
    $outOfRangeStored = makeEnrollment($this->school, $this->class, [
        'prelim_grade' => 85,
        'midterm_grade' => 85,
        'finals_grade' => 85,
    ]);

    // 1.5*0.25 + 2.0*0.25 + 1.5*0.50 = 1.625 -> rounded 1.63 (band S, pass, 4.0)
    $expected = [
        'prelim_grade' => 1.5,
        'midterm_grade' => 2.0,
        'finals_grade' => 1.5,
        'total_average' => 1.63,
        'grading_policy_version_id' => $published['policy_version_id'],
        'grading_components' => [
            'prelim' => 1.5,
            'midterm' => 2,
            'final' => 1.5,
        ],
        'grade_symbol' => 'S',
        'grade_outcome' => 'pass',
        'grade_quality_points' => 4.0,
    ];

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$single->id}/grades", [
            'prelim_grade' => 1.5,
            'midterm_grade' => 2.0,
            'finals_grade' => 1.5,
        ])
        ->assertOk();

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [[
                'enrollment_id' => $bulk->id,
                'prelim_grade' => 1.5,
                'midterm_grade' => 2.0,
                'finals_grade' => 1.5,
            ]],
        ])
        ->assertOk();

    expect(gradeSnapshot($single))->toBe($expected)
        ->and(gradeSnapshot($bulk))->toBe($expected);

    // 85 is valid under 0-100 but out of range under 1.0-5.0
    $this->actingAs($this->facultyUser, 'sanctum')
        ->postJson('/api/class-enrollments', [
            'class_id' => $this->class->id,
            'student_id' => $studentForStore->id,
            'prelim_grade' => 85,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['prelim_grade'])
        ->assertJsonPath('errors.prelim_grade.0', 'The prelim grade must not be greater than 5.');

    $this->actingAs($this->facultyUser, 'sanctum')
        ->putJson("/api/class-enrollments/{$single->id}", ['prelim_grade' => 85])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['prelim_grade'])
        ->assertJsonPath('errors.prelim_grade.0', 'The prelim grade must not be greater than 5.');

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$single->id}/grades", ['midterm_grade' => 0.5])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['midterm_grade'])
        ->assertJsonPath('errors.midterm_grade.0', 'The midterm grade must be at least 1.');

    $bulkErrorResponse = $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [[
                'enrollment_id' => $bulk->id,
                'finals_grade' => 85,
            ]],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['grades.0.finals_grade']);

    expect($bulkErrorResponse->json('errors')['grades.0.finals_grade'][0] ?? null)
        ->toBe('The finals grade must not be greater than 5.');

    $this->actingAs($this->facultyUser, 'sanctum')
        ->postJson("/api/class-enrollments/{$outOfRangeStored->id}/finalize")
        ->assertStatus(422)
        ->assertJsonValidationErrors(['prelim_grade', 'midterm_grade', 'finals_grade']);

    expect($outOfRangeStored->fresh()->is_grades_finalized)->toBeFalse();
});

it('applies each class school policy without cross-school mixups when a global admin writes grades', function (): void {
    $otherSchool = School::factory()->create();
    $otherClass = Classes::factory()->create(['school_id' => $otherSchool->id]);

    $policyA = app(GradingSystemService::class)->publishForSchool($this->school, weightedPolicy());
    $policyB = app(GradingSystemService::class)->publishForSchool($otherSchool, pointScalePolicy());

    $enrollmentA = makeEnrollment($this->school, $this->class);
    $enrollmentB = makeEnrollment($otherSchool, $otherClass);

    $this->actingAs($this->platformAdmin, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [[
                'enrollment_id' => $enrollmentA->id,
                'prelim_grade' => 80,
                'midterm_grade' => 90,
                'finals_grade' => 100,
            ]],
        ])
        ->assertOk();

    $this->actingAs($this->platformAdmin, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$otherClass->id}/bulk-grades", [
            'grades' => [[
                'enrollment_id' => $enrollmentB->id,
                'prelim_grade' => 2.0,
                'midterm_grade' => 2.0,
                'finals_grade' => 3.0,
            ]],
        ])
        ->assertOk();

    // School B rejects School A's 0-100 score.
    $this->actingAs($this->platformAdmin, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollmentB->id}/grades", [
            'prelim_grade' => 85,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['prelim_grade']);

    expect($enrollmentA->fresh()->grading_policy_version_id)->toBe($policyA['policy_version_id'])
        ->and((float) $enrollmentA->fresh()->total_average)->toBe(93.0)
        ->and($enrollmentA->fresh()->grade_symbol)->toBe('A')
        ->and($enrollmentB->fresh()->grading_policy_version_id)->toBe($policyB['policy_version_id'])
        ->and((float) $enrollmentB->fresh()->total_average)->toBe(2.5)
        ->and($enrollmentB->fresh()->grade_symbol)->toBe('P');
});

it('handles partial updates, zero grades, and cleared components identically on single and bulk endpoints', function (): void {
    $published = app(GradingSystemService::class)->publishForSchool(
        $this->school,
        weightedPolicy(),
        author: $this->facultyUser,
    );

    $single = makeEnrollment($this->school, $this->class);
    $bulk = makeEnrollment($this->school, $this->class);

    // 1. Partial: prelim only -> incomplete, total_average null
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$single->id}/grades", ['prelim_grade' => 0])
        ->assertOk();
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [['enrollment_id' => $bulk->id, 'prelim_grade' => 0]],
        ])
        ->assertOk();

    expect(gradeSnapshot($single))->toBe(gradeSnapshot($bulk))
        ->and((float) $single->fresh()->prelim_grade)->toBe(0.0)
        ->and($single->fresh()->total_average)->toBeNull()
        ->and($single->fresh()->grade_outcome)->toBe('incomplete')
        ->and($single->fresh()->grading_policy_version_id)->toBe($published['policy_version_id']);

    // 2. Complete with zero prelim preserved: 0*0.2 + 80*0.3 + 100*0.5 = 74.0 (band F, fail, 0.0)
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$single->id}/grades", ['midterm_grade' => 80, 'finals_grade' => 100])
        ->assertOk();
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [['enrollment_id' => $bulk->id, 'midterm_grade' => 80, 'finals_grade' => 100]],
        ])
        ->assertOk();

    expect(gradeSnapshot($single))->toBe(gradeSnapshot($bulk))
        ->and((float) $single->fresh()->total_average)->toBe(74.0)
        ->and($single->fresh()->grade_symbol)->toBe('F')
        ->and($single->fresh()->grade_outcome)->toBe('fail')
        ->and((float) $single->fresh()->grade_quality_points)->toBe(0.0);

    // 3. Partial update prelim only preserves midterm=80, finals=100: 100*0.2 + 80*0.3 + 100*0.5 = 94.0 (band A)
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$single->id}/grades", ['prelim_grade' => 100])
        ->assertOk();
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [['enrollment_id' => $bulk->id, 'prelim_grade' => 100]],
        ])
        ->assertOk();

    expect(gradeSnapshot($single))->toBe(gradeSnapshot($bulk))
        ->and((float) $single->fresh()->total_average)->toBe(94.0)
        ->and($single->fresh()->grade_symbol)->toBe('A');

    // 4. Clear one required component with explicit null -> clears derived fields identically
    $this->actingAs($this->facultyUser, 'sanctum')
        ->putJson("/api/class-enrollments/{$single->id}", ['finals_grade' => null])
        ->assertOk();
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [['enrollment_id' => $bulk->id, 'finals_grade' => null]],
        ])
        ->assertOk();

    expect(gradeSnapshot($single))->toBe(gradeSnapshot($bulk))
        ->and($single->fresh()->finals_grade)->toBeNull()
        ->and($single->fresh()->total_average)->toBeNull()
        ->and($single->fresh()->grade_symbol)->toBeNull()
        ->and($single->fresh()->grade_outcome)->toBe('incomplete')
        ->and($single->fresh()->grade_quality_points)->toBeNull();

    // 5. Clear all components -> all null / incomplete
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$single->id}/grades", [
            'prelim_grade' => null,
            'midterm_grade' => null,
            'finals_grade' => null,
        ])
        ->assertOk();
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [[
                'enrollment_id' => $bulk->id,
                'prelim_grade' => null,
                'midterm_grade' => null,
                'finals_grade' => null,
            ]],
        ])
        ->assertOk();

    expect(gradeSnapshot($single))->toBe(gradeSnapshot($bulk))
        ->and($single->fresh()->total_average)->toBeNull()
        ->and($single->fresh()->grading_components)->toBe([
            'prelim' => null,
            'midterm' => null,
            'final' => null,
        ]);
});

it('clears total average when all optional components are cleared', function (): void {
    app(GradingSystemService::class)->publishForSchool($this->school, weightedPolicy([
        'components' => [
            ['id' => 'prelim', 'key' => 'prelim', 'label' => 'Prelim', 'weight' => 20, 'required' => false, 'sort_order' => 0],
            ['id' => 'midterm', 'key' => 'midterm', 'label' => 'Midterm', 'weight' => 30, 'required' => false, 'sort_order' => 1],
            ['id' => 'final', 'key' => 'final', 'label' => 'Final', 'weight' => 50, 'required' => false, 'sort_order' => 2],
        ],
    ]), author: $this->facultyUser);

    $enrollment = makeEnrollment($this->school, $this->class, [
        'prelim_grade' => 90,
        'midterm_grade' => 90,
        'finals_grade' => 90,
        'total_average' => 90,
        'grade_symbol' => 'B',
        'grade_outcome' => 'pass',
        'grade_quality_points' => 3.0,
    ]);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}/grades", [
            'prelim_grade' => null,
            'midterm_grade' => null,
            'finals_grade' => null,
        ])
        ->assertOk();

    $fresh = $enrollment->fresh();
    expect($fresh->total_average)->toBeNull()
        ->and($fresh->grade_symbol)->toBeNull()
        ->and($fresh->grade_outcome)->toBe('incomplete')
        ->and($fresh->grade_quality_points)->toBeNull();
});

it('rejects direct total_average overrides on store, update, updateGrades, and bulk endpoints', function (): void {
    app(GradingSystemService::class)->publishForSchool(
        $this->school,
        weightedPolicy(),
        author: $this->facultyUser,
    );

    $studentForStore = Student::factory()->create(['school_id' => $this->school->id]);
    $enrollment = makeEnrollment($this->school, $this->class, [
        'prelim_grade' => 80,
        'midterm_grade' => 80,
        'finals_grade' => 80,
        'total_average' => 80,
        'grade_symbol' => 'B',
        'grade_outcome' => 'pass',
        'grade_quality_points' => 3.0,
    ]);
    $before = gradeSnapshot($enrollment);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->postJson('/api/class-enrollments', [
            'class_id' => $this->class->id,
            'student_id' => $studentForStore->id,
            'total_average' => 95,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['total_average']);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->putJson("/api/class-enrollments/{$enrollment->id}", [
            'total_average' => 99,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['total_average']);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}/grades", [
            'total_average' => 99,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['total_average']);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}/grades", [
            'total_average' => null,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['total_average']);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}/grades", [
            'prelim_grade' => 95,
            'midterm_grade' => 95,
            'finals_grade' => 95,
            'total_average' => 50,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['total_average']);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [[
                'enrollment_id' => $enrollment->id,
                'prelim_grade' => 95,
                'midterm_grade' => 95,
                'finals_grade' => 95,
                'total_average' => 50,
            ]],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['grades.0.total_average']);

    expect(gradeSnapshot($enrollment))->toBe($before);
});

it('recomputes stale total_average and derived fields during finalizeGrades using the active school policy', function (): void {
    config()->set('class_grading.weights', [
        'prelim' => 0.8,
        'midterm' => 0.1,
        'finals' => 0.1,
    ]);

    $published = app(GradingSystemService::class)->publishForSchool(
        $this->school,
        weightedPolicy(),
        author: $this->facultyUser,
    );

    $enrollment = makeEnrollment($this->school, $this->class, [
        'prelim_grade' => 80,
        'midterm_grade' => 90,
        'finals_grade' => 100,
        'total_average' => 50.0,
        'grade_symbol' => 'F',
        'grade_outcome' => 'fail',
        'grade_quality_points' => 0.0,
    ]);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->postJson("/api/class-enrollments/{$enrollment->id}/finalize")
        ->assertOk();

    $fresh = $enrollment->fresh();
    expect($fresh->is_grades_finalized)->toBeTrue()
        ->and((float) $fresh->total_average)->toBe(93.0)
        ->and($fresh->grade_symbol)->toBe('A')
        ->and($fresh->grade_outcome)->toBe('pass')
        ->and((float) $fresh->grade_quality_points)->toBe(4.0)
        ->and($fresh->grading_policy_version_id)->toBe($published['policy_version_id'])
        ->and($fresh->grading_components)->toEqual([
            'prelim' => 80,
            'midterm' => 90,
            'final' => 100,
        ]);
});

it('rejects numeric grade writes under a symbolic policy while allowing non-grade enrollment updates', function (): void {
    app(GradingSystemService::class)->publishForSchool($this->school, [
        ...GradingSystemService::defaults(),
        'name' => 'Symbolic Policy',
        'input_type' => 'symbol',
        'bands' => [
            ['id' => 'pass', 'symbol' => 'PASS', 'label' => 'Pass', 'min' => null, 'max' => null, 'outcome' => 'pass', 'quality_points' => null, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'symbol' => 'FAIL', 'label' => 'Fail', 'min' => null, 'max' => null, 'outcome' => 'fail', 'quality_points' => null, 'color' => 'destructive', 'sort_order' => 1],
        ],
        'components' => [],
    ], author: $this->facultyUser);

    $enrollment = makeEnrollment($this->school, $this->class);
    $studentForStore = Student::factory()->create(['school_id' => $this->school->id]);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->postJson('/api/class-enrollments', [
            'class_id' => $this->class->id,
            'student_id' => $studentForStore->id,
            'prelim_grade' => 85,
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Symbolic grading policies require a final symbol workflow.');

    $this->actingAs($this->facultyUser, 'sanctum')
        ->putJson("/api/class-enrollments/{$enrollment->id}", ['prelim_grade' => 85])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Symbolic grading policies require a final symbol workflow.');

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}/grades", ['prelim_grade' => 85])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Symbolic grading policies require a final symbol workflow.');

    $this->actingAs($this->facultyUser, 'sanctum')
        ->postJson("/api/class-enrollments/{$enrollment->id}/finalize")
        ->assertStatus(422)
        ->assertJsonPath('message', 'Symbolic grading policies require a final symbol workflow.');

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [['enrollment_id' => $enrollment->id, 'prelim_grade' => 85]],
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Symbolic grading policies require a final symbol workflow.');

    // Non-grade metadata update remains allowed.
    $this->actingAs($this->facultyUser, 'sanctum')
        ->putJson("/api/class-enrollments/{$enrollment->id}", ['remarks' => 'Note allowed'])
        ->assertOk();

    expect($enrollment->fresh()->remarks)->toBe('Note allowed');
});

it('rejects the entire bulk batch atomically when one row violates active policy bounds', function (): void {
    app(GradingSystemService::class)->publishForSchool(
        $this->school,
        pointScalePolicy(),
        author: $this->facultyUser,
    );

    $first = makeEnrollment($this->school, $this->class);
    $second = makeEnrollment($this->school, $this->class);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [
                [
                    'enrollment_id' => $first->id,
                    'prelim_grade' => 1.5,
                    'midterm_grade' => 2.0,
                    'finals_grade' => 1.75,
                ],
                [
                    'enrollment_id' => $second->id,
                    'prelim_grade' => 90,
                    'midterm_grade' => 90,
                    'finals_grade' => 90,
                ],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['grades.1.prelim_grade', 'grades.1.midterm_grade', 'grades.1.finals_grade']);

    expect($first->fresh()->prelim_grade)->toBeNull()
        ->and($first->fresh()->total_average)->toBeNull()
        ->and($second->fresh()->prelim_grade)->toBeNull();
});

it('evaluates custom grading_components consistently across single and bulk endpoints', function (): void {
    $published = app(GradingSystemService::class)->publishForSchool($this->school, [
        ...GradingSystemService::defaults(),
        'name' => 'Custom 0-20 Policy',
        'input_type' => 'numeric',
        'numeric_min' => 0,
        'numeric_max' => 20,
        'decimal_places' => 1,
        'bands' => [
            ['id' => 'pass', 'label' => 'Pass', 'min' => 10, 'max' => 20, 'symbol' => 'P', 'outcome' => 'pass', 'quality_points' => 2.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Fail', 'min' => 0, 'max' => 9.99, 'symbol' => 'F', 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 1],
        ],
        'components' => [
            ['id' => 'coursework', 'key' => 'coursework', 'label' => 'Coursework', 'weight' => 40, 'required' => true, 'sort_order' => 0],
            ['id' => 'exam', 'key' => 'exam', 'label' => 'Exam', 'weight' => 60, 'required' => true, 'sort_order' => 1],
        ],
    ], author: $this->facultyUser);

    $single = makeEnrollment($this->school, $this->class);
    $bulk = makeEnrollment($this->school, $this->class);

    // 15*0.4 + 10*0.6 = 12.0 (band P, pass, 2.0)
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$single->id}/grades", [
            'grading_components' => ['coursework' => 15, 'exam' => 10],
        ])
        ->assertOk();

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [[
                'enrollment_id' => $bulk->id,
                'grading_components' => ['coursework' => 15, 'exam' => 10],
            ]],
        ])
        ->assertOk();

    expect(gradeSnapshot($single))->toBe(gradeSnapshot($bulk))
        ->and((float) $single->fresh()->total_average)->toBe(12.0)
        ->and($single->fresh()->grade_symbol)->toBe('P')
        ->and($single->fresh()->grade_outcome)->toBe('pass')
        ->and($single->fresh()->grading_policy_version_id)->toBe($published['policy_version_id'])
        ->and($single->fresh()->grading_components)->toEqual(['coursework' => 15, 'exam' => 10]);
});

it('finalizes custom grading_components without requiring legacy term columns and rejects missing custom components', function (): void {
    app(GradingSystemService::class)->publishForSchool($this->school, [
        ...GradingSystemService::defaults(),
        'name' => 'Custom 0-20 Policy',
        'input_type' => 'numeric',
        'numeric_min' => 0,
        'numeric_max' => 20,
        'decimal_places' => 1,
        'bands' => [
            ['id' => 'pass', 'label' => 'Pass', 'min' => 10, 'max' => 20, 'symbol' => 'P', 'outcome' => 'pass', 'quality_points' => 2.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Fail', 'min' => 0, 'max' => 9.99, 'symbol' => 'F', 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 1],
        ],
        'components' => [
            ['id' => 'coursework', 'key' => 'coursework', 'label' => 'Coursework', 'weight' => 40, 'required' => true, 'sort_order' => 0],
            ['id' => 'exam', 'key' => 'exam', 'label' => 'Exam', 'weight' => 60, 'required' => true, 'sort_order' => 1],
        ],
    ], author: $this->facultyUser);

    $complete = makeEnrollment($this->school, $this->class);
    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$complete->id}/grades", [
            'grading_components' => ['coursework' => 15, 'exam' => 10],
        ])
        ->assertOk();

    $this->actingAs($this->facultyUser, 'sanctum')
        ->postJson("/api/class-enrollments/{$complete->id}/finalize")
        ->assertOk();

    expect($complete->fresh()->is_grades_finalized)->toBeTrue()
        ->and((float) $complete->fresh()->total_average)->toBe(12.0);

    $incomplete = makeEnrollment($this->school, $this->class, [
        'prelim_grade' => 15,
        'midterm_grade' => 15,
        'finals_grade' => 15,
        'grading_components' => ['coursework' => 15],
    ]);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->postJson("/api/class-enrollments/{$incomplete->id}/finalize")
        ->assertStatus(422);

    expect($incomplete->fresh()->is_grades_finalized)->toBeFalse();
});

it('rejects duplicate enrollment_id entries in bulk grade updates', function (): void {
    $enrollment = makeEnrollment($this->school, $this->class);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [
                ['enrollment_id' => $enrollment->id, 'prelim_grade' => 88],
                ['enrollment_id' => $enrollment->id, 'midterm_grade' => 92],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['grades.0.enrollment_id', 'grades.1.enrollment_id']);

    expect($enrollment->fresh()->prelim_grade)->toBeNull()
        ->and($enrollment->fresh()->midterm_grade)->toBeNull();
});

it('rejects retained out-of-range scores on partial updates before recalculating', function (): void {
    app(GradingSystemService::class)->publishForSchool($this->school, pointScalePolicy(), author: $this->facultyUser);

    $enrollment = makeEnrollment($this->school, $this->class, [
        'prelim_grade' => 2.0,
        'midterm_grade' => 90.0,
        'finals_grade' => 2.0,
    ]);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}/grades", [
            'prelim_grade' => 1.5,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['midterm_grade']);

    $this->actingAs($this->facultyUser, 'sanctum')
        ->patchJson("/api/class-enrollments/class/{$this->class->id}/bulk-grades", [
            'grades' => [[
                'enrollment_id' => $enrollment->id,
                'prelim_grade' => 1.5,
            ]],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['grades.0.midterm_grade']);

    expect((float) $enrollment->fresh()->prelim_grade)->toBe(2.0);
});

it('ignores submitted class_id bounds on PATCH update-grades requests', function (): void {
    app(GradingSystemService::class)->publishForSchool($this->school, pointScalePolicy(), author: $this->facultyUser);

    $otherSchool = School::factory()->create();
    $otherFaculty = Faculty::factory()->create(['school_id' => $otherSchool->id]);
    $otherClass = Classes::factory()->create([
        'faculty_id' => $otherFaculty->id,
        'school_id' => $otherSchool->id,
    ]);
    app(GradingSystemService::class)->publishForSchool($otherSchool, weightedPolicy(), author: $this->platformAdmin);

    $enrollment = makeEnrollment($this->school, $this->class);

    $this->actingAs($this->platformAdmin, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}/grades", [
            'class_id' => $otherClass->id,
            'prelim_grade' => 85,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['prelim_grade']);

    expect($enrollment->fresh()->prelim_grade)->toBeNull();
});

it('re-evaluates derived grade fields when moving an enrollment to a class in another school', function (): void {
    app(GradingSystemService::class)->publishForSchool($this->school, weightedPolicy([
        'name' => 'Source Weighted',
        'components' => [
            ['id' => 'prelim', 'key' => 'prelim', 'label' => 'Prelim', 'weight' => 100, 'required' => true, 'sort_order' => 0],
            ['id' => 'midterm', 'key' => 'midterm', 'label' => 'Midterm', 'weight' => 0, 'required' => false, 'sort_order' => 1],
            ['id' => 'final', 'key' => 'final', 'label' => 'Final', 'weight' => 0, 'required' => false, 'sort_order' => 2],
        ],
    ]), author: $this->platformAdmin);

    $destSchool = School::factory()->create();
    $destFaculty = Faculty::factory()->create(['school_id' => $destSchool->id]);
    $destClass = Classes::factory()->create([
        'faculty_id' => $destFaculty->id,
        'school_id' => $destSchool->id,
    ]);
    $destPolicy = app(GradingSystemService::class)->publishForSchool($destSchool, weightedPolicy([
        'name' => 'Dest Weighted',
        'components' => [
            ['id' => 'prelim', 'key' => 'prelim', 'label' => 'Prelim', 'weight' => 50, 'required' => true, 'sort_order' => 0],
            ['id' => 'midterm', 'key' => 'midterm', 'label' => 'Midterm', 'weight' => 50, 'required' => true, 'sort_order' => 1],
            ['id' => 'final', 'key' => 'final', 'label' => 'Final', 'weight' => 0, 'required' => false, 'sort_order' => 2],
        ],
    ]), author: $this->platformAdmin);

    $enrollment = makeEnrollment($this->school, $this->class);
    $this->actingAs($this->platformAdmin, 'sanctum')
        ->patchJson("/api/class-enrollments/{$enrollment->id}/grades", [
            'prelim_grade' => 90,
            'midterm_grade' => 70,
        ])
        ->assertOk();

    expect((float) $enrollment->fresh()->total_average)->toBe(90.0);

    $this->actingAs($this->platformAdmin, 'sanctum')
        ->putJson("/api/class-enrollments/{$enrollment->id}", [
            'class_id' => $destClass->id,
        ])
        ->assertOk();

    expect($enrollment->fresh()->class_id)->toBe($destClass->id)
        ->and($enrollment->fresh()->grading_policy_version_id)->toBe($destPolicy['policy_version_id'])
        ->and((float) $enrollment->fresh()->total_average)->toBe(80.0);
});
