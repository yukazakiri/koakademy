<?php

declare(strict_types=1);

use App\Models\Course;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use Filament\Support\Services\RelationshipJoiner;

it('preserves school filtering and relationship sorting after Filament joins a course', function (): void {
    $school = School::factory()->create();
    $otherSchool = School::factory()->create();

    $firstCourse = Course::factory()->create(['school_id' => $school->id, 'code' => 'JOIN-A']);
    $lastCourse = Course::factory()->create(['school_id' => $school->id, 'code' => 'JOIN-Z']);
    $foreignCourse = Course::factory()->create(['school_id' => $otherSchool->id, 'code' => 'JOIN-B']);

    $last = StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'course_id' => $lastCourse->id,
        'student_id' => Student::factory()->create(['school_id' => $school->id, 'course_id' => $lastCourse->id])->id,
    ]);
    $first = StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'course_id' => $firstCourse->id,
        'student_id' => Student::factory()->create(['school_id' => $school->id, 'course_id' => $firstCourse->id])->id,
    ]);
    StudentEnrollment::factory()->create([
        'school_id' => $otherSchool->id,
        'course_id' => $foreignCourse->id,
        'student_id' => Student::factory()->create(['school_id' => $otherSchool->id, 'course_id' => $foreignCourse->id])->id,
    ]);

    $query = StudentEnrollment::query()->forSchool($school);
    $joins = app(RelationshipJoiner::class)->getLeftJoinsForRelationship($query, 'course');

    expect($joins)->toHaveCount(1)
        ->and($joins[0]->type)->toBe('left')
        ->and((clone $query)->count())->toBe(2)
        ->and((clone $query)->orderBy('courses.code')->pluck('student_enrollment.id')->all())
        ->toBe([$first->id, $last->id])
        ->and((clone $query)->orderByDesc('courses.code')->pluck('student_enrollment.id')->all())
        ->toBe([$last->id, $first->id]);
});
