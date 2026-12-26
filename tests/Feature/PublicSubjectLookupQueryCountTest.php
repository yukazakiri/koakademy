<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\StudentType;
use App\Models\Classes;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use Illuminate\Support\Facades\DB;

it('filters candidate classes in the database, batches subject_ids lookups, and preserves matching semantics', function (): void {
    $school = School::factory()->create();
    $otherSchool = School::factory()->create();

    GeneralSetting::firstOrCreateGlobal()->update([
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-31',
        'semester' => 1,
    ]);

    $course = Course::factory()->create(['school_id' => $school->id, 'is_active' => true]);
    $otherCourse = Course::factory()->create(['school_id' => $school->id, 'is_active' => true]);

    $student = Student::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'student_id' => '2025-00123',
        'email' => 'lookup-batch@example.edu',
        'student_type' => StudentType::College,
        'status' => StudentStatus::Enrolled,
    ]);

    $subjects = collect(range(1, 10))->map(fn (int $i): Subject => Subject::query()->create([
        'course_id' => $course->id,
        'code' => "CS{$i}01",
        'title' => "Computer Science {$i}",
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 1,
        'semester' => 1,
        'classification' => 'internal',
        'units' => 3,
    ]));

    $schoolYear = app(App\Services\GeneralSettingsService::class)->getCurrentSchoolYearString();

    // Baseline: 1 matching class (integer course_codes + subject_ids) + noise classes
    Classes::query()->create([
        'school_id' => $school->id,
        'subject_code' => 'LEGACY1, LEGACY2',
        'subject_ids' => [$subjects[0]->id],
        'course_codes' => [$course->id],
        'section' => 'A',
        'school_year' => $schoolYear,
        'semester' => 1,
        'maximum_slots' => 40,
    ]);
    // Different course in same period — should not be matched
    Classes::query()->create([
        'school_id' => $school->id,
        'subject_code' => $subjects[9]->code,
        'subject_ids' => [$subjects[9]->id],
        'course_codes' => [$otherCourse->id],
        'section' => 'X',
        'school_year' => $schoolYear,
        'semester' => 1,
        'maximum_slots' => 40,
    ]);
    // Different school in same period — should not leak
    Classes::query()->create([
        'school_id' => $otherSchool->id,
        'subject_code' => $subjects[8]->code,
        'subject_ids' => [$subjects[8]->id],
        'course_codes' => [(string) $course->id],
        'section' => 'Z',
        'school_year' => $schoolYear,
        'semester' => 1,
        'maximum_slots' => 40,
    ]);

    // Legacy subject codes matching comma-separated subject_code
    Subject::query()->create([
        'course_id' => $course->id,
        'code' => 'LEGACY2',
        'title' => 'Legacy Subject 2',
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 1,
        'semester' => 1,
        'classification' => 'internal',
        'units' => 3,
    ]);

    $runLookup = function () use ($student): array {
        $proofToken = app(App\Services\Enrollment\EnrollmentIdentityProofService::class)->issueActionProof(
            action: App\Services\Enrollment\EnrollmentIdentityProofService::ACTION_CONTINUING_SUBJECTS,
            student: $student,
            email: (string) $student->email,
            studentNumber: (string) $student->student_id,
        );
        DB::flushQueryLog();
        DB::enableQueryLog();
        $res = $this->postJson('/enrollment/subjects', [
            'email' => $student->email,
            'student_id' => $student->student_id,
            'proof_token' => $proofToken,
        ])->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$queries, collect($res->json('subjects'))];
    };

    [$baselineQueries, $baselineSubjects] = $runLookup();

    // Add 6 more matching classes with distinct subject_ids (mixed string/int course_codes)
    foreach (range(1, 6) as $idx) {
        Classes::query()->create([
            'school_id' => $school->id,
            'subject_ids' => [$subjects[$idx]->id],
            'course_codes' => [(string) $course->id],
            'section' => "S{$idx}",
            'school_year' => $schoolYear,
            'semester' => 1,
            'maximum_slots' => 40,
        ]);
    }

    [$expandedQueries, $expandedSubjects] = $runLookup();

    // Query count must remain constant (batched Subject::whereIn instead of N+1 per class)
    expect($expandedQueries)->toBeLessThanOrEqual($baselineQueries);

    $openCodes = $expandedSubjects->where('has_classes', true)->pluck('code')->all();
    expect($openCodes)->toContain('CS101', 'CS201', 'CS701', 'LEGACY2')
        ->not->toContain('CS901', 'CS1001');

    // Baseline should have had CS101 and LEGACY2 open
    expect($baselineSubjects->where('has_classes', true)->pluck('code')->all())
        ->toContain('CS101', 'LEGACY2');
});
