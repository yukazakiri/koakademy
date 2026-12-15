<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Faculty;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get the enrolled student roster for a class owned by the authenticated faculty member. Returns academic roster details only (no sensitive personal, address, income, or equity fields).')]
#[IsReadOnly]
final class GetClassRosterTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForFaculty();
    }

    public function handle(Request $request): ResponseFactory
    {
        ['faculty' => $faculty] = $this->requireFaculty($request);
        $school = $this->school();

        $validated = $request->validate([
            'class_id' => ['required', 'integer', 'min:1'],
            'include_inactive' => ['nullable', 'boolean'],
        ]);

        $class = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->findOrFail((int) $validated['class_id']);

        $this->assertFacultyOwnsClass($faculty, $class, $school);

        $query = ClassEnrollment::query()
            ->withoutSchoolScope()
            ->where('class_id', $class->id)
            ->with(['student' => fn ($q) => $q->withoutSchoolScope()->with('Course:id,code')]);

        if (! (bool) ($validated['include_inactive'] ?? false)) {
            $query->where('status', true);
        }

        $roster = $query->orderBy('id')->get()->map(fn (ClassEnrollment $ce): array => [
            'class_enrollment_id' => $ce->id,
            'student_id' => $ce->student_id,
            'student_number' => $ce->student?->student_id !== null ? (string) $ce->student->student_id : null,
            'name' => $ce->student?->full_name ?? "Student #{$ce->student_id}",
            'email' => $ce->student?->email,
            'course' => $ce->student?->Course?->code,
            'year_level' => $ce->student?->academic_year,
            'enrollment_status' => $ce->enrollment_status ?? ($ce->status ? 'enrolled' : 'dropped'),
            'is_active' => (bool) $ce->status,
        ])->values()->all();

        return Response::structured([
            'class' => [
                'id' => $class->id,
                'subject_code' => $class->subject_code,
                'section' => $class->section,
                'school_year' => $class->school_year,
                'semester' => $class->semester,
            ],
            'count' => count($roster),
            'roster' => $roster,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'class_id' => $schema->integer()->min(1)->required()->description('Assigned class ID.'),
            'include_inactive' => $schema->boolean()->description('Include dropped/withdrawn enrollments. Defaults to false.'),
        ];
    }
}
