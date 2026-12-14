<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Faculty;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Services\ClassGradeReleaseStatusService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Inspect per-student grades, finalization/verification state, and grade-release readiness for a class owned by the authenticated faculty member.')]
#[IsReadOnly]
final class GetClassGradesOverviewTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?ClassGradeReleaseStatusService $gradeStatus = null)
    {
        $this->gradeStatus ??= app(ClassGradeReleaseStatusService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForFaculty();
    }

    public function handle(Request $request): ResponseFactory
    {
        ['faculty' => $faculty] = $this->requireFaculty($request);
        $school = $this->school();

        $validated = $request->validate(['class_id' => ['required', 'integer', 'min:1']]);

        $class = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->findOrFail((int) $validated['class_id']);

        $this->assertFacultyOwnsClass($faculty, $class, $school);

        $enrollments = ClassEnrollment::query()
            ->withoutSchoolScope()
            ->where('class_id', $class->id)
            ->where('status', true)
            ->with(['student' => fn ($q) => $q->withoutSchoolScope()->select('id', 'student_id', 'first_name', 'middle_name', 'last_name', 'suffix')])
            ->orderBy('id')
            ->get();

        $rows = $enrollments->map(fn (ClassEnrollment $ce): array => [
            'class_enrollment_id' => $ce->id,
            'student_id' => $ce->student_id,
            'student_number' => $ce->student?->student_id !== null ? (string) $ce->student->student_id : null,
            'name' => $ce->student?->full_name ?? "Student #{$ce->student_id}",
            'prelim_grade' => $ce->prelim_grade,
            'midterm_grade' => $ce->midterm_grade,
            'finals_grade' => $ce->finals_grade,
            'total_average' => $ce->total_average,
            'grade_symbol' => $ce->grade_symbol,
            'grade_outcome' => $ce->grade_outcome,
            'remarks' => $ce->remarks,
            'is_grades_finalized' => (bool) $ce->is_grades_finalized,
            'is_grades_verified' => (bool) $ce->is_grades_verified,
        ])->values()->all();

        return Response::structured([
            'class' => [
                'id' => $class->id,
                'subject_code' => $class->subject_code,
                'section' => $class->section,
                'school_year' => $class->school_year,
                'semester' => $class->semester,
            ],
            'readiness' => $this->gradeStatus->summarize($class),
            'count' => count($rows),
            'grades' => $rows,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'class_id' => $schema->integer()->min(1)->required()->description('Assigned class ID.'),
        ];
    }
}
