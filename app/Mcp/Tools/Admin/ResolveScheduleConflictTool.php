<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Classes;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\User;
use App\Services\GeneralSettingsService;
use App\Services\Scheduling\ScheduleConflictService;
use App\Services\Scheduling\SchedulingService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Suggest conflict-free replacement rooms or time slots for a conflicting schedule block, apply single or atomic batch schedule resolutions (apply, batch_apply), or preview and publish draft schedules for a term (publish_term) with confirm=true and idempotency_key.')]
#[IsIdempotent]
final class ResolveScheduleConflictTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?ScheduleConflictService $conflictService = null,
        private ?SchedulingService $schedulingService = null,
        private ?GeneralSettingsService $settings = null,
    ) {
        $this->conflictService ??= app(ScheduleConflictService::class);
        $this->schedulingService ??= app(SchedulingService::class);
        $this->settings ??= app(GeneralSettingsService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['ViewAny:Classes', 'Update:Classes']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action', 'suggest'));

        if ($action === 'suggest') {
            $user = $this->requireAdmin($request);
            $this->requirePermission($user, 'ViewAny:Classes', 'You are not permitted to inspect scheduling conflicts.');
            $school = $this->school();

            $validated = $request->validate(['schedule_id' => ['required', 'integer', 'min:1']]);
            $schedule = $this->findSchoolSchedule((int) $validated['schedule_id'], $school->id);
            $class = $schedule->class;

            $termClasses = Classes::query()
                ->withoutSchoolScope()
                ->where('school_id', $school->id)
                ->forAcademicPeriod((string) $class->school_year, (int) $class->semester)
                ->with(['Faculty', 'Schedule.room'])
                ->withCount('ClassStudents')
                ->get();

            $rooms = Room::query()
                ->withoutSchoolScope()
                ->where('school_id', $school->id)
                ->where('is_active', true)
                ->orderBy('name')
                ->get();

            return Response::structured([
                'action' => 'suggest',
                'schedule' => [
                    'id' => $schedule->id,
                    'class_id' => $class->id,
                    'subject_code' => $class->subject_code,
                    'section' => $class->section,
                    'day_of_week' => $schedule->day_of_week,
                    'start_time' => $schedule->start_time?->format('H:i'),
                    'end_time' => $schedule->end_time?->format('H:i'),
                    'room_id' => $schedule->room_id,
                    'room_name' => $schedule->room?->name,
                    'delivery_mode' => $schedule->delivery_mode,
                ],
                'suggestions' => $this->conflictService->suggestResolutions(
                    $schedule,
                    $termClasses,
                    $rooms,
                    $this->settings->getSchedulingConfig(),
                ),
            ]);
        }

        $user = $this->requireAdminWrite($request);
        $this->requirePermission($user, 'Update:Classes', 'You are not permitted to modify class schedules.');

        if (! in_array($action, ['apply', 'batch_apply', 'publish_term'], true)) {
            return Response::structured(['error' => true, 'message' => "Unsupported action '{$action}'."]);
        }

        $school = $this->school(forMutation: true);

        return match ($action) {
            'apply' => $this->applySingle($request, $user, $school->id),
            'batch_apply' => $this->batchApply($request, $user, $school->id),
            'publish_term' => $this->publishTerm($request, $user, $school->id),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['suggest', 'apply', 'batch_apply', 'publish_term'])->required()->description('"suggest" proposes conflict-free rooms/slots; "apply" commits one update; "batch_apply" atomically updates multiple schedule blocks; "publish_term" promotes draft schedules for a term to published.'),
            'schedule_id' => $schema->integer()->min(1)->description('Schedule block ID (required for suggest and apply).'),
            'day_of_week' => $schema->string()->enum(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'])->description('New day of week for apply.'),
            'start_time' => $schema->string()->description('New 24-hour start time (HH:MM) for apply.'),
            'end_time' => $schema->string()->description('New 24-hour end time (HH:MM) for apply.'),
            'room_id' => $schema->integer()->min(1)->description('Replacement room ID in the active school for apply.'),
            'delivery_mode' => $schema->string()->description('Optional replacement delivery mode (e.g. face_to_face, online_synchronous).'),
            'operations' => $schema->array()->items(
                $schema->object(fn ($op) => [
                    'schedule_id' => $op->integer()->min(1)->required()->description('Schedule block ID in the active school.'),
                    'day_of_week' => $op->string()->enum(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'])->description('Replacement day of week.'),
                    'start_time' => $op->string()->description('Replacement start time (HH:MM).'),
                    'end_time' => $op->string()->description('Replacement end time (HH:MM).'),
                    'room_id' => $op->integer()->min(1)->description('Replacement room ID in the active school.'),
                    'delivery_mode' => $op->string()->description('Replacement delivery mode.'),
                ])
            )->description('List of schedule block updates for action="batch_apply" (1 to 50 items).'),
            'school_year' => $schema->string()->description('Academic year (YYYY - YYYY) for action="publish_term". Defaults to current period.'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Semester (1, 2, or 3) for action="publish_term". Defaults to current period.'),
            'class_ids' => $schema->array()->items($schema->integer()->min(1))->description('Optional subset of class IDs in the active school to publish during action="publish_term".'),
            'notify_enrolled' => $schema->boolean()->description('Notify enrolled students when publishing draft schedules. Defaults to true.'),
            'confirm' => $schema->boolean()->description('Must be true to commit apply, batch_apply, or publish_term.'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->description('Idempotency key for confirmed mutations.'),
        ];
    }

    private function applySingle(Request $request, User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'schedule_id' => ['required', 'integer', 'min:1'],
            'day_of_week' => ['nullable', 'string', 'in:Monday,Tuesday,Wednesday,Thursday,Friday,Saturday,Sunday'],
            'start_time' => ['nullable', 'string', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'end_time' => ['nullable', 'string', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'room_id' => ['nullable', 'integer', 'min:1'],
            'delivery_mode' => ['nullable', 'string', 'max:40'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'min:1', 'max:96'],
        ]);

        $schedule = $this->findSchoolSchedule((int) $validated['schedule_id'], $schoolId);

        if (isset($validated['room_id']) && ! $this->roomBelongsToSchool((int) $validated['room_id'], $schoolId)) {
            return Response::structured(['error' => true, 'message' => 'Target room does not belong to the active school.']);
        }

        $attributes = array_filter([
            'day_of_week' => $validated['day_of_week'] ?? null,
            'start_time' => $validated['start_time'] ?? null,
            'end_time' => $validated['end_time'] ?? null,
            'room_id' => $validated['room_id'] ?? null,
            'delivery_mode' => $validated['delivery_mode'] ?? null,
        ], static fn (mixed $v): bool => $v !== null);

        if (! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'apply_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true and an idempotency_key to update this schedule block.',
                'schedule_id' => $schedule->id,
                'current' => [
                    'day_of_week' => $schedule->day_of_week,
                    'start_time' => $schedule->start_time?->format('H:i'),
                    'end_time' => $schedule->end_time?->format('H:i'),
                    'room_id' => $schedule->room_id,
                    'delivery_mode' => $schedule->delivery_mode,
                ],
                'proposed' => $attributes,
            ]);
        }

        $confirmValidated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $cacheKey = "mcp:schedule_resolve:{$schoolId}:{$confirmValidated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $updated = $this->schedulingService->updateScheduleBlock($schedule, $attributes, $user);

        $payload = [
            'success' => true,
            'action' => 'apply',
            'replayed' => false,
            'schedule' => [
                'id' => $updated->id,
                'class_id' => $updated->class_id,
                'day_of_week' => $updated->day_of_week,
                'start_time' => $updated->start_time?->format('H:i'),
                'end_time' => $updated->end_time?->format('H:i'),
                'room_id' => $updated->room_id,
                'delivery_mode' => $updated->delivery_mode,
            ],
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function batchApply(Request $request, User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'operations' => ['required', 'array', 'min:1', 'max:50'],
            'operations.*.schedule_id' => ['required', 'integer', 'min:1'],
            'operations.*.day_of_week' => ['nullable', 'string', 'in:Monday,Tuesday,Wednesday,Thursday,Friday,Saturday,Sunday'],
            'operations.*.start_time' => ['nullable', 'string', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'operations.*.end_time' => ['nullable', 'string', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'operations.*.room_id' => ['nullable', 'integer', 'min:1'],
            'operations.*.delivery_mode' => ['nullable', 'string', 'max:40'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'min:1', 'max:96'],
        ]);

        $previewItems = [];
        $sanitizedOperations = [];
        $affectedClassIds = [];

        foreach ($validated['operations'] as $operation) {
            $schedule = $this->findSchoolSchedule((int) $operation['schedule_id'], $schoolId);

            if (isset($operation['room_id']) && ! $this->roomBelongsToSchool((int) $operation['room_id'], $schoolId)) {
                return Response::structured([
                    'error' => true,
                    'message' => "Target room #{$operation['room_id']} does not belong to the active school.",
                ]);
            }

            $proposed = array_filter([
                'day_of_week' => $operation['day_of_week'] ?? null,
                'start_time' => $operation['start_time'] ?? null,
                'end_time' => $operation['end_time'] ?? null,
                'room_id' => isset($operation['room_id']) ? (int) $operation['room_id'] : null,
                'delivery_mode' => $operation['delivery_mode'] ?? null,
            ], static fn (mixed $v): bool => $v !== null);

            $sanitizedOperations[] = ['schedule_id' => $schedule->id, ...$proposed];
            $affectedClassIds[] = (int) $schedule->class_id;

            $previewItems[] = [
                'schedule_id' => $schedule->id,
                'class_id' => $schedule->class_id,
                'subject_code' => $schedule->class?->subject_code,
                'section' => $schedule->class?->section,
                'current' => [
                    'day_of_week' => $schedule->day_of_week,
                    'start_time' => $schedule->start_time?->format('H:i'),
                    'end_time' => $schedule->end_time?->format('H:i'),
                    'room_id' => $schedule->room_id,
                    'delivery_mode' => $schedule->delivery_mode,
                ],
                'proposed' => $proposed,
            ];
        }

        if (! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'batch_apply_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true and an idempotency_key to atomically apply these schedule updates.',
                'operations_count' => count($previewItems),
                'affected_class_ids' => array_values(array_unique($affectedClassIds)),
                'operations' => $previewItems,
            ]);
        }

        $confirmValidated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $cacheKey = "mcp:schedule_batch_apply:{$schoolId}:{$confirmValidated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $updated = $this->schedulingService->batchUpdateScheduleBlocks($sanitizedOperations, $user);

        $payload = [
            'success' => true,
            'action' => 'batch_apply',
            'replayed' => false,
            'updated_count' => $updated->count(),
            'schedules' => $updated->map(fn (Schedule $s): array => [
                'id' => $s->id,
                'class_id' => $s->class_id,
                'day_of_week' => $s->day_of_week,
                'start_time' => $s->start_time?->format('H:i'),
                'end_time' => $s->end_time?->format('H:i'),
                'room_id' => $s->room_id,
                'delivery_mode' => $s->delivery_mode,
            ])->values()->all(),
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function publishTerm(Request $request, User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'school_year' => ['nullable', 'string', 'regex:/^\d{4}\s?-\s?\d{4}$/'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'class_ids' => ['nullable', 'array', 'max:200'],
            'class_ids.*' => ['integer', 'min:1'],
            'notify_enrolled' => ['nullable', 'boolean'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'min:1', 'max:96'],
        ]);

        $schoolYear = GeneralSettingsService::normalizeSchoolYear(
            (string) ($validated['school_year'] ?? $this->settings->getCurrentSchoolYearString()),
        );
        $semester = (int) ($validated['semester'] ?? $this->settings->getCurrentSemester());
        $requestedClassIds = isset($validated['class_ids'])
            ? array_values(array_unique(array_map('intval', $validated['class_ids'])))
            : null;

        $termQuery = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $schoolId)
            ->forAcademicPeriod($schoolYear, $semester);

        if ($requestedClassIds !== null) {
            $termQuery->whereIn('id', $requestedClassIds);
        }

        $termClasses = $termQuery
            ->with(['Faculty', 'Schedule.room', 'schedules'])
            ->orderBy('id')
            ->get();

        if ($requestedClassIds !== null && $termClasses->count() !== count($requestedClassIds)) {
            return Response::structured([
                'error' => true,
                'message' => 'One or more requested class_ids were not found in the active school for this academic period.',
            ]);
        }

        $draftClasses = $termClasses
            ->filter(fn (Classes $class): bool => $class->schedules->contains(
                fn (Schedule $schedule): bool => ($schedule->status ?? 'published') === 'draft'
            ))
            ->values();

        $draftBlocksCount = $draftClasses->sum(
            fn (Classes $class): int => $class->schedules->where('status', 'draft')->count()
        );

        $conflicts = $this->conflictService->detectConflictsForClasses(
            $termClasses,
            policy: $this->settings->getSchedulingConfig(),
        );

        if (! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'publish_term_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true and an idempotency_key to publish all draft schedule blocks for this term.',
                'academic_period' => ['school_year' => $schoolYear, 'semester' => $semester],
                'classes_with_drafts_count' => $draftClasses->count(),
                'draft_blocks_count' => $draftBlocksCount,
                'conflicts_count' => count($conflicts),
                'classes' => $draftClasses->map(fn (Classes $class): array => [
                    'class_id' => $class->id,
                    'subject_code' => $class->subject_code,
                    'section' => $class->section,
                    'draft_blocks' => $class->schedules->where('status', 'draft')->count(),
                ])->values()->all(),
            ]);
        }

        $confirmValidated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $cacheKey = "mcp:schedule_publish_term:{$schoolId}:{$confirmValidated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $notifyEnrolled = (bool) ($validated['notify_enrolled'] ?? true);

        [$classesPublished, $blocksPublished] = DB::transaction(function () use ($draftClasses, $user, $notifyEnrolled): array {
            $publishedClasses = 0;
            $publishedBlocks = 0;

            foreach ($draftClasses as $class) {
                $count = $this->schedulingService->publishDraftSchedules($class, $user, $notifyEnrolled);
                if ($count > 0) {
                    $publishedClasses++;
                    $publishedBlocks += $count;
                }
            }

            return [$publishedClasses, $publishedBlocks];
        });

        $payload = [
            'success' => true,
            'action' => 'publish_term',
            'replayed' => false,
            'academic_period' => ['school_year' => $schoolYear, 'semester' => $semester],
            'classes_published' => $classesPublished,
            'blocks_published' => $blocksPublished,
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function roomBelongsToSchool(int $roomId, int $schoolId): bool
    {
        return Room::query()
            ->withoutSchoolScope()
            ->where('school_id', $schoolId)
            ->whereKey($roomId)
            ->exists();
    }

    private function findSchoolSchedule(int $scheduleId, int $schoolId): Schedule
    {
        return Schedule::query()
            ->whereHas('class', fn ($q) => $q->withoutSchoolScope()->where('school_id', $schoolId))
            ->with(['class', 'room'])
            ->findOrFail($scheduleId);
    }
}
