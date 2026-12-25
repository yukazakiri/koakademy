<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Analytics;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Mcp\Resources\Apps\SchedulingUtilizationApp;
use App\Models\Classes;
use App\Models\Room;
use App\Models\Schedule;
use App\Services\GeneralSettingsService;
use App\Services\Scheduling\ScheduleConflictService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Analyze campus scheduling conflicts (room, faculty, cohort-section), day-by-hour room utilization heatmap, peak hour, overcrowded sessions, unassigned rooms, and unscheduled classes. Restricted to administrators with ViewAny:Classes.')]
#[IsReadOnly]
#[RendersApp(resource: SchedulingUtilizationApp::class)]
final class GetSchedulingAnalyticsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?GeneralSettingsService $settings = null,
        private ?ScheduleConflictService $conflictService = null,
    ) {
        $this->settings ??= app(GeneralSettingsService::class);
        $this->conflictService ??= app(ScheduleConflictService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin('ViewAny:Classes');
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        $this->requirePermission($user, 'ViewAny:Classes', 'You are not permitted to view scheduling analytics.');
        $school = $this->school();

        $validated = $request->validate([
            'school_year' => ['nullable', 'string', 'regex:/^\d{4}\s?-\s?\d{4}$/'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'include_heatmap' => ['nullable', 'boolean'],
        ]);

        $schoolYear = GeneralSettingsService::normalizeSchoolYear(
            (string) ($validated['school_year'] ?? $this->settings->getCurrentSchoolYearString()),
        );
        $semester = (int) ($validated['semester'] ?? $this->settings->getCurrentSemester());
        $includeHeatmap = (bool) ($validated['include_heatmap'] ?? true);

        $classes = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->forAcademicPeriod($schoolYear, $semester)
            ->with(['Faculty', 'Room', 'Schedule.room'])
            ->withCount('ClassStudents')
            ->get();

        $rooms = Room::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'class_code', 'capacity', 'type', 'building']);

        $policy = $this->settings->getSchedulingConfig();
        $conflicts = $this->conflictService->detectConflictsForClasses($classes, policy: $policy);
        $utilization = $this->conflictService->computeUtilizationSummary($classes, $rooms, $conflicts, policy: $policy);

        $unscheduledClasses = $classes
            ->filter(fn (Classes $class): bool => $class->Schedule->isEmpty())
            ->map(fn (Classes $class): array => [
                'class_id' => $class->id,
                'subject_code' => $class->subject_code,
                'section' => $class->section,
                'faculty' => $class->Faculty?->full_name,
                'enrolled_count' => (int) ($class->class_students_count ?? 0),
            ])
            ->values()
            ->all();

        $draftSchedulesCount = $classes
            ->flatMap(fn (Classes $class) => $class->Schedule)
            ->filter(fn (Schedule $schedule): bool => ($schedule->status ?? 'published') === 'draft')
            ->count();

        if (! $includeHeatmap) {
            unset($utilization['heatmap']);
        }

        return Response::structured([
            'school' => [
                'id' => $school->id,
                'name' => $school->name,
                'code' => $school->code,
            ],
            'academic_period' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
            ],
            'summary' => [
                'total_classes' => $classes->count(),
                'total_enrolled_seats' => (int) $classes->sum('class_students_count'),
                'total_active_rooms' => $rooms->count(),
                'conflicts_count' => count($conflicts),
                'unscheduled_classes_count' => count($unscheduledClasses),
                'draft_schedules_count' => $draftSchedulesCount,
                'overcrowded_sessions_count' => (int) ($utilization['overcrowded_sessions_count'] ?? 0),
                'unassigned_room_sessions_count' => (int) ($utilization['unassigned_room_sessions_count'] ?? 0),
            ],
            'utilization' => $utilization,
            'conflicts' => array_slice($conflicts, 0, 50),
            'unscheduled_classes' => array_slice($unscheduledClasses, 0, 50),
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'school_year' => $schema->string()->description('Optional school year (YYYY - YYYY). Defaults to current period.'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Optional semester (1, 2, or 3). Defaults to current period.'),
            'include_heatmap' => $schema->boolean()->description('Include day × hour utilization grid. Defaults to true.'),
        ];
    }
}
