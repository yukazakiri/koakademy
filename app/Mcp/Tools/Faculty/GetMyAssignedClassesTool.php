<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Faculty;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Classes;
use App\Services\ClassGradeReleaseStatusService;
use App\Services\GeneralSettingsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List classes assigned to the authenticated faculty member in the active school, including schedules, rooms, enrolled seat counts, and grade-release readiness.')]
#[IsReadOnly]
final class GetMyAssignedClassesTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?GeneralSettingsService $settings = null,
        private ?ClassGradeReleaseStatusService $gradeStatus = null,
    ) {
        $this->settings ??= app(GeneralSettingsService::class);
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

        $validated = $request->validate([
            'school_year' => ['nullable', 'string', 'regex:/^\d{4}\s?-\s?\d{4}$/'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'all_terms' => ['nullable', 'boolean'],
        ]);

        $schoolYear = GeneralSettingsService::normalizeSchoolYear(
            (string) ($validated['school_year'] ?? $this->settings->getCurrentSchoolYearString()),
        );
        $semester = (int) ($validated['semester'] ?? $this->settings->getCurrentSemester());
        $allTerms = (bool) ($validated['all_terms'] ?? false);

        $query = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->where('faculty_id', (string) $faculty->id)
            ->with(['Subject', 'Room', 'Schedule.room'])
            ->withCount(['class_enrollments as active_students_count' => fn ($q) => $q->where('status', true)]);

        if (! $allTerms) {
            $query->forAcademicPeriod($schoolYear, $semester);
        }

        $classes = $query
            ->orderByDesc('school_year')
            ->orderBy('subject_code')
            ->orderBy('section')
            ->limit(50)
            ->get()
            ->map(fn (Classes $class): array => [
                'id' => $class->id,
                'subject_code' => $class->subject_code,
                'subject_title' => $class->Subject?->title ?? $class->subject_title,
                'section' => $class->section,
                'school_year' => $class->school_year,
                'semester' => $class->semester,
                'room' => $class->Room?->name,
                'maximum_slots' => $class->maximum_slots,
                'enrolled_count' => (int) ($class->active_students_count ?? 0),
                'schedules' => $class->Schedule->map(fn ($s): array => [
                    'id' => $s->id,
                    'day_of_week' => $s->day_of_week,
                    'start_time' => $s->start_time?->format('H:i'),
                    'end_time' => $s->end_time?->format('H:i'),
                    'room' => $s->room?->name,
                    'delivery_mode' => $s->delivery_mode,
                ])->values()->all(),
                'grade_readiness' => $this->gradeStatus->summarize($class),
            ])
            ->values()
            ->all();

        return Response::structured([
            'faculty' => [
                'id' => $faculty->id,
                'faculty_id_number' => $faculty->faculty_id_number,
                'name' => $faculty->full_name,
            ],
            'academic_period' => $allTerms ? null : ['school_year' => $schoolYear, 'semester' => $semester],
            'count' => count($classes),
            'classes' => $classes,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'school_year' => $schema->string()->description('Optional school year (YYYY - YYYY). Defaults to current period.'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Optional semester (1, 2, or 3). Defaults to current period.'),
            'all_terms' => $schema->boolean()->description('Set true to list classes across all academic periods. Defaults to false.'),
        ];
    }
}
