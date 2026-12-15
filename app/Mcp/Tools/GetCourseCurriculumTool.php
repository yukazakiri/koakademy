<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Course;
use App\Models\Subject;
use App\Services\CurriculumCapabilityResolver;
use BackedEnum;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get the complete curriculum of an academic program or course broken down by year level and semester with lecture/lab units, prerequisite codes, and credit types.')]
#[IsReadOnly]
final class GetCourseCurriculumTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?CurriculumCapabilityResolver $resolver = null)
    {
        $this->resolver ??= app(CurriculumCapabilityResolver::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForPersonas(admin: true, faculty: true, student: true, adminAnyPermission: 'View:Course');
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);

        if (! $user->isStudentRole() && ! $user->isFaculty()) {
            if (! $user->isMcpAdmin()) {
                throw new AuthorizationException('You are not permitted to view course curriculum details.');
            }

            $this->requirePermission($user, 'View:Course', 'You are not permitted to view course curriculum details.');
        }

        $validated = $request->validate([
            'course_id' => ['required_without:course_code', 'nullable', 'integer', 'min:1'],
            'course_code' => ['required_without:course_id', 'nullable', 'string', 'max:50'],
            'year_level' => ['nullable', 'integer', 'between:1,6'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
        ]);

        $school = $this->school();
        $courseQuery = Course::query()
            ->withoutSchoolScope()
            ->with('department')
            ->where('school_id', $school->id);

        if (isset($validated['course_id'])) {
            $course = $courseQuery->findOrFail((int) $validated['course_id']);
        } else {
            $normalizedCode = mb_strtoupper(mb_trim((string) $validated['course_code']));
            $course = $courseQuery->whereRaw('UPPER(TRIM(code)) = ?', [$normalizedCode])->firstOrFail();
        }

        $codeById = Subject::query()
            ->withoutSchoolScope()
            ->where('course_id', $course->id)
            ->pluck('code', 'id')
            ->mapWithKeys(static fn ($code, $id): array => [(int) $id => (string) $code])
            ->all();

        $subjectsQuery = Subject::query()
            ->withoutSchoolScope()
            ->where('course_id', $course->id)
            ->when(isset($validated['year_level']), fn ($q) => $q->where('academic_year', (int) $validated['year_level']))
            ->when(isset($validated['semester']), fn ($q) => $q->where('semester', (int) $validated['semester']))
            ->orderBy('academic_year')
            ->orderBy('semester')
            ->orderBy('code');

        $subjects = $subjectsQuery->get()->map(function (Subject $subject) use ($codeById): array {
            $rawPrerequisites = is_array($subject->pre_riquisite) ? $subject->pre_riquisite : [];
            $prerequisiteCodes = [];

            foreach ($rawPrerequisites as $entry) {
                if ((is_int($entry) || (is_string($entry) && ctype_digit($entry))) && isset($codeById[(int) $entry])) {
                    $prerequisiteCodes[] = $codeById[(int) $entry];
                } elseif (is_string($entry) && mb_trim($entry) !== '') {
                    $prerequisiteCodes[] = mb_trim($entry);
                }
            }

            return [
                'id' => $subject->id,
                'code' => $subject->code,
                'title' => $subject->title,
                'units' => $subject->units,
                'lecture_hours' => $subject->lecture,
                'laboratory_hours' => $subject->laboratory,
                'academic_year' => $subject->academic_year,
                'semester' => $subject->semester,
                'prerequisites' => $rawPrerequisites,
                'prerequisite_codes' => $prerequisiteCodes,
                'classification' => $subject->classification instanceof BackedEnum ? $subject->classification->value : $subject->classification,
                'is_credited' => (bool) $subject->is_credited,
                'group' => $subject->group,
            ];
        })->values()->all();

        return Response::structured([
            'course' => [
                'id' => $course->id,
                'code' => $course->code,
                'title' => $course->title,
                'department_id' => $course->department_id,
                'department' => $course->department?->name,
                'curriculum_kind' => $this->resolver->kindForCourse($course),
                'curriculum_year' => $course->curriculum_year,
                'year_level' => $course->year_level,
                'total_units' => $course->units,
                'lec_per_unit' => $course->lec_per_unit,
                'lab_per_unit' => $course->lab_per_unit,
                'miscellaneous' => $course->miscelaneous ?? $course->miscellaneous,
                'is_active' => (bool) $course->is_active,
            ],
            'filters' => [
                'year_level' => $validated['year_level'] ?? null,
                'semester' => $validated['semester'] ?? null,
            ],
            'subjects_count' => count($subjects),
            'subjects' => $subjects,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'course_id' => $schema->integer()->min(1)->description('The course / program ID (required if course_code is omitted).'),
            'course_code' => $schema->string()->description('The course / program code in the active school (e.g. BSIT; required if course_id is omitted).'),
            'year_level' => $schema->integer()->min(1)->max(6)->description('Optional filter by academic year level (e.g. 1, 2, 3, 4).'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Optional filter by semester (1, 2, or 3 for summer).'),
        ];
    }
}
