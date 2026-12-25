<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Administrators\BatchUpdateSchedulesRequest;
use App\Http\Requests\Administrators\StoreClassRequest;
use App\Http\Requests\UpdateScheduleRequest;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\ShsStrand;
use App\Models\ShsTrack;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\ClassCurriculumPlacementService;
use App\Services\GeneralSettingsService;
use App\Services\Scheduling\ScheduleConflictService;
use App\Services\Scheduling\SchedulingService;
use App\Services\Scheduling\TermOfferingGeneratorService;
use App\Support\ScheduleDelivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class AdministratorSchedulingAnalyticsController extends Controller
{
    public function index(
        Request $request,
        GeneralSettingsService $generalSettingsService,
        ClassCurriculumPlacementService $curriculumPlacement,
        ScheduleConflictService $conflictService,
    ): Response|\Illuminate\Http\RedirectResponse {
        return $this->renderScheduleWorkspace(
            'administrators/schedule-canvas',
            $request,
            $generalSettingsService,
            $curriculumPlacement,
            $conflictService,
        );
    }

    /**
     * Reinvented focus-first Schedule Board page (Sections / Rooms / Teachers directory + calm timetable).
     */
    public function board(
        Request $request,
        GeneralSettingsService $generalSettingsService,
        ClassCurriculumPlacementService $curriculumPlacement,
        ScheduleConflictService $conflictService,
    ): Response|\Illuminate\Http\RedirectResponse {
        return $this->renderScheduleWorkspace(
            'administrators/schedule-board',
            $request,
            $generalSettingsService,
            $curriculumPlacement,
            $conflictService,
        );
    }

    /**
     * Constraint-first Availability X-Ray page (pick a class -> see guaranteed open slots & plain-English blockers).
     */
    public function xray(
        Request $request,
        GeneralSettingsService $generalSettingsService,
        ClassCurriculumPlacementService $curriculumPlacement,
        ScheduleConflictService $conflictService,
    ): Response|\Illuminate\Http\RedirectResponse {
        return $this->renderScheduleWorkspace(
            'administrators/schedule-xray',
            $request,
            $generalSettingsService,
            $curriculumPlacement,
            $conflictService,
        );
    }

    /**
     * Concept B: Spatial Campus Floorboard (physical room cards organized by Day & Time Wave, zero vertical calendar).
     */
    public function floorboard(
        Request $request,
        GeneralSettingsService $generalSettingsService,
        ClassCurriculumPlacementService $curriculumPlacement,
        ScheduleConflictService $conflictService,
    ): Response|\Illuminate\Http\RedirectResponse {
        return $this->renderScheduleWorkspace(
            'administrators/schedule-floorboard',
            $request,
            $generalSettingsService,
            $curriculumPlacement,
            $conflictService,
        );
    }

    /**
     * Concept C: Root-Cause Triage Inbox (collapses raw conflicts into finite human decisions with 1-click keyboard fixes).
     */
    public function triage(
        Request $request,
        GeneralSettingsService $generalSettingsService,
        ClassCurriculumPlacementService $curriculumPlacement,
        ScheduleConflictService $conflictService,
    ): Response|\Illuminate\Http\RedirectResponse {
        return $this->renderScheduleWorkspace(
            'administrators/schedule-triage',
            $request,
            $generalSettingsService,
            $curriculumPlacement,
            $conflictService,
        );
    }

    /**
     * Minimalist distraction-free Weekly Schedule Canvas (zero sidebars; 3 purpose-built tabs: Rooms, Students & Sections, Teachers).
     */
    public function canvas(
        Request $request,
        GeneralSettingsService $generalSettingsService,
        ClassCurriculumPlacementService $curriculumPlacement,
        ScheduleConflictService $conflictService,
    ): Response|\Illuminate\Http\RedirectResponse {
        return $this->renderScheduleWorkspace(
            'administrators/schedule-canvas',
            $request,
            $generalSettingsService,
            $curriculumPlacement,
            $conflictService,
        );
    }

    /**
     * Search for students and return their schedules
     */
    public function searchStudents(Request $request): JsonResponse
    {
        $request->validate([
            'query' => ['required', 'string', 'min:2'],
        ]);

        $query = $request->input('query');

        $students = Student::query()
            ->where(function ($q) use ($query): void {
                $q->whereLike('first_name', "%{$query}%")
                    ->orWhereLike('last_name', "%{$query}%")
                    ->orWhereLike('student_id', "%{$query}%")
                    ->orWhereLike('lrn', "%{$query}%")
                    ->orWhereLike('email', "%{$query}%");
            })
            ->limit(20)
            ->get(['id', 'student_id', 'first_name', 'last_name', 'middle_name', 'course_id', 'academic_year']);

        return response()->json([
            'students' => $students->map(fn ($student): array => [
                'id' => $student->id,
                'student_id' => $student->student_id,
                'name' => $student->full_name,
                'course_id' => $student->course_id,
                'academic_year' => $student->academic_year,
            ]),
        ]);
    }

    /**
     * Get a student's class schedule for the current academic period
     */
    public function getStudentSchedule(Request $request, int $studentId): JsonResponse
    {
        $student = Student::query()
            ->with(['Course'])
            ->find($studentId);

        if (! $student) {
            return response()->json(['error' => 'Student not found'], 404);
        }

        $classEnrollments = $student->getCurrentClasses();

        $scheduleData = $classEnrollments->map(function ($enrollment): ?array {
            $class = $enrollment->class;
            if (! $class) {
                return null;
            }

            $class->load(['Schedule.room', 'Faculty']);

            return [
                'id' => $class->id,
                'subject_code' => $class->subject_code,
                'subject_title' => $class->subject_title,
                'section' => $class->section,
                'faculty_name' => $class->Faculty ? $class->Faculty->first_name.' '.$class->Faculty->last_name : null,
                'schedules' => $class->Schedule->map(fn ($schedule): array => [
                    'day_of_week' => $schedule->day_of_week,
                    'start_time' => $schedule->formatted_start_time,
                    'end_time' => $schedule->formatted_end_time,
                    'time_range' => $schedule->time_range,
                    'delivery_mode' => $schedule->delivery_mode,
                    'room' => $schedule->isOnline()
                        ? ScheduleDelivery::locationLabel($schedule->delivery_mode)
                        : $schedule->room?->name,
                ]),
            ];
        })->filter();

        return response()->json([
            'student' => [
                'id' => $student->id,
                'student_id' => $student->student_id,
                'name' => $student->full_name,
                'course' => $student->Course?->code,
                'academic_year' => $student->academic_year,
            ],
            'schedule' => $scheduleData->values(),
        ]);
    }

    /**
     * Update a schedule entry's day, time, or room (drag-and-drop or inspector).
     */
    public function updateSchedule(
        UpdateScheduleRequest $request,
        Schedule $schedule,
        SchedulingService $schedulingService,
        ClassCurriculumPlacementService $curriculumPlacement,
        ScheduleConflictService $conflictService,
    ): JsonResponse {
        $this->assertScheduleBelongsToTenant($schedule);

        $validated = $request->validated();
        if (isset($validated['room_id']) && $validated['room_id'] !== null) {
            $this->assertRoomBelongsToTenant((int) $validated['room_id']);
        }
        $actor = Auth::user() instanceof User ? Auth::user() : null;

        $schedule = $schedulingService->updateScheduleBlock(
            $schedule,
            $validated,
            $actor,
            $request->boolean('apply_to_pattern_group'),
        );

        $class = Classes::query()
            ->with(['Subject', 'subjects', 'Faculty', 'Room', 'Schedule.room'])
            ->withCount('ClassStudents')
            ->find($schedule->class_id);

        $conflicts = [];
        $utilization = null;
        if ($class) {
            $classSemester = $this->normalizeSemesterValue($class->semester);
            $allClasses = Classes::forAcademicPeriod((string) $class->school_year, $classSemester)
                ->with(['Subject', 'Faculty', 'Room', 'Schedule.room'])
                ->withCount('ClassStudents')
                ->get();

            $conflicts = $conflictService->detectConflictsForClasses($allClasses);
            $utilization = $conflictService->computeUtilizationSummary($allClasses, $this->activeRooms(), $conflicts);
        }

        return response()->json([
            'schedule' => [
                'id' => $schedule->id,
                'day_of_week' => $schedule->day_of_week,
                'start_time' => $schedule->formatted_start_time,
                'end_time' => $schedule->formatted_end_time,
                'time_range' => $schedule->time_range,
                'room' => $schedule->room?->name,
                'room_id' => $schedule->room_id,
                'delivery_mode' => $schedule->delivery_mode,
                'component_type' => $schedule->component_type ?? 'lecture',
                'pattern_group_id' => $schedule->pattern_group_id,
                'status' => $schedule->status ?? 'published',
            ],
            'class' => $class ? $this->formatClassForPlanner($class, $curriculumPlacement, $conflictService) : null,
            'conflicts' => $conflicts,
            'utilization' => $utilization,
        ]);
    }

    /**
     * Delete a schedule entry from the scheduling analytics page.
     */
    public function destroySchedule(
        Request $request,
        Schedule $schedule,
        SchedulingService $schedulingService,
        ClassCurriculumPlacementService $curriculumPlacement,
        ScheduleConflictService $conflictService,
    ): JsonResponse {
        $this->assertScheduleBelongsToTenant($schedule);

        $class = $schedule->class;
        $actor = Auth::user() instanceof User ? Auth::user() : null;

        $schedulingService->deleteScheduleBlock(
            $schedule,
            $actor,
            $request->boolean('delete_pattern_group'),
        );

        $allClasses = $class
            ? Classes::forAcademicPeriod((string) $class->school_year, $this->normalizeSemesterValue($class->semester))
                ->with(['Subject', 'Faculty', 'Room', 'Schedule.room'])
                ->withCount('ClassStudents')
                ->get()
            : Classes::currentAcademicPeriod()
                ->with(['Subject', 'Faculty', 'Room', 'Schedule.room'])
                ->withCount('ClassStudents')
                ->get();

        $conflicts = $conflictService->detectConflictsForClasses($allClasses);
        $utilization = $conflictService->computeUtilizationSummary($allClasses, $this->activeRooms(), $conflicts);

        $updatedClass = $class
            ? Classes::query()
                ->with(['Subject', 'subjects', 'Faculty', 'Room', 'Schedule.room'])
                ->withCount('ClassStudents')
                ->find($class->id)
            : null;

        return response()->json([
            'class' => $updatedClass ? $this->formatClassForPlanner($updatedClass, $curriculumPlacement, $conflictService) : null,
            'conflicts' => $conflicts,
            'utilization' => $utilization,
        ]);
    }

    /**
     * Create a new class (with or without initial schedule blocks) from the scheduling planner.
     */
    public function storeClass(
        StoreClassRequest $request,
        ClassCurriculumPlacementService $curriculumPlacement,
        ScheduleConflictService $conflictService,
    ): JsonResponse {
        $validated = $request->validated();

        $classification = $validated['classification'];

        /** @var array<string, mixed> $settings */
        $settings = (array) ($validated['settings'] ?? []);
        unset($validated['settings']);

        $settings = array_merge(Classes::getDefaultSettings(), $settings);
        $validated['settings'] = $settings;

        if ($classification === 'shs') {
            $validated['subject_code'] = $validated['subject_code_shs'];
            unset($validated['subject_code_shs']);

            $validated['course_codes'] = null;
            $validated['subject_ids'] = null;
            $validated['subject_id'] = null;
            $validated['academic_year'] = null;
        }

        if ($classification === 'college') {
            unset($validated['subject_code_shs'], $validated['shs_track_id'], $validated['shs_strand_id'], $validated['grade_level']);

            $validated = $curriculumPlacement->normalizeCollegeAttributes($validated);

            $subjectIds = Arr::wrap($validated['subject_ids'] ?? []);

            if ($subjectIds !== []) {
                $validated['subject_id'] = (int) $subjectIds[0];

                $codes = Subject::query()->whereIn('id', $subjectIds)->pluck('code')->filter()->unique()->values();
                $generatedCode = $codes->implode(', ');

                if (! isset($validated['subject_code']) || ! is_string($validated['subject_code']) || mb_trim($validated['subject_code']) === '') {
                    $validated['subject_code'] = $generatedCode;
                }
            }
        }

        $schedules = Arr::wrap($validated['schedules'] ?? []);
        unset($validated['schedules']);

        /** @var Classes $class */
        $class = DB::transaction(function () use ($validated, $schedules): Classes {
            $class = Classes::query()->create($validated);

            app(SchedulingService::class)->syncClassSchedules(
                $class,
                $schedules,
                Auth::user() instanceof User ? Auth::user() : null,
            );

            return $class;
        });

        $class->load(['Subject', 'subjects', 'Faculty', 'Room', 'Schedule.room']);
        $class->loadCount('ClassStudents');

        $response = $this->formatClassForPlanner($class, $curriculumPlacement, $conflictService);

        $allClasses = Classes::forAcademicPeriod((string) $class->school_year, $this->normalizeSemesterValue($class->semester))
            ->with(['Subject', 'Faculty', 'Room', 'Schedule.room'])
            ->withCount('ClassStudents')
            ->get();

        $conflicts = $conflictService->detectConflictsForClasses($allClasses);
        $utilization = $conflictService->computeUtilizationSummary($allClasses, $this->activeRooms(), $conflicts);

        return response()->json([
            'class' => $response,
            'conflicts' => $conflicts,
            'utilization' => $utilization,
        ]);
    }

    /**
     * Place one or more schedule blocks (e.g. MWF, TTh, Single) onto an existing class.
     */
    public function storeClassSchedules(
        Request $request,
        Classes $class,
        SchedulingService $schedulingService,
        ClassCurriculumPlacementService $curriculumPlacement,
        ScheduleConflictService $conflictService,
    ): JsonResponse {
        abort_unless($request->user()?->isAdministrative() ?? false, 403);

        if ($request->exists('delivery_mode')) {
            $request->merge(['delivery_mode' => ScheduleDelivery::normalizeInput($request->input('delivery_mode'))]);
        }

        if (ScheduleDelivery::isOnline($request->input('delivery_mode', $class->delivery_mode))) {
            $request->merge(['room_id' => null]);
        }

        $validated = $request->validate([
            'days' => ['required', 'array', 'min:1'],
            'days.*' => ['required', 'string', Rule::in(ScheduleDelivery::allowedDays())],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'delivery_mode' => ['sometimes', Rule::in(ScheduleDelivery::ACCEPTED_MODES)],
            'component_type' => ['nullable', 'string', Rule::in(['lecture', 'lab'])],
            'status' => ['nullable', 'string', Rule::in(['draft', 'published'])],
        ], [
            'days.*.in' => ScheduleDelivery::allowsSunday()
                ? 'Please select a valid day of the week.'
                : 'Sunday scheduling is disabled. Enable Sunday scheduling in Scheduling Rules to schedule on Sunday.',
        ]);

        if (array_key_exists('room_id', $validated) && $validated['room_id'] !== null) {
            $this->assertRoomBelongsToTenant((int) $validated['room_id']);
        }

        $actor = Auth::user() instanceof User ? Auth::user() : null;

        $schedulingService->placeSchedulePattern(
            $class,
            array_values($validated['days']),
            (string) $validated['start_time'],
            (string) $validated['end_time'],
            array_key_exists('room_id', $validated)
                ? ($validated['room_id'] !== null ? (int) $validated['room_id'] : null)
                : ($class->room_id !== null ? (int) $class->room_id : null),
            (string) ($validated['component_type'] ?? 'lecture'),
            (string) ($validated['status'] ?? 'published'),
            $actor,
            $validated['delivery_mode'] ?? $class->delivery_mode,
        );

        $class->load(['Subject', 'subjects', 'Faculty', 'Room', 'Schedule.room']);
        $class->loadCount('ClassStudents');

        $allClasses = Classes::forAcademicPeriod((string) $class->school_year, $this->normalizeSemesterValue($class->semester))
            ->with(['Subject', 'Faculty', 'Room', 'Schedule.room'])
            ->withCount('ClassStudents')
            ->get();

        $conflicts = $conflictService->detectConflictsForClasses($allClasses);
        $utilization = $conflictService->computeUtilizationSummary($allClasses, $this->activeRooms(), $conflicts);

        return response()->json([
            'class' => $this->formatClassForPlanner($class, $curriculumPlacement, $conflictService),
            'conflicts' => $conflicts,
            'utilization' => $utilization,
        ]);
    }

    /**
     * Suggest conflict-free rooms and alternative time slots for a schedule block.
     */
    public function suggestResolutions(
        Request $request,
        Schedule $schedule,
        ScheduleConflictService $conflictService,
        GeneralSettingsService $settingsService,
    ): JsonResponse {
        abort_unless($request->user()?->isAdministrative() ?? false, 403);
        $this->assertScheduleBelongsToTenant($schedule);

        $schedule->loadMissing(['class', 'room']);
        $class = $schedule->class;

        if (! $class instanceof Classes) {
            return response()->json([
                'schedule_id' => $schedule->id,
                'available_rooms' => [],
                'available_slots' => [],
                'can_convert_to_online' => false,
            ]);
        }

        $termClasses = Classes::forAcademicPeriod((string) $class->school_year, $this->normalizeSemesterValue($class->semester))
            ->with(['Subject', 'Faculty', 'Room', 'Schedule.room'])
            ->withCount('ClassStudents')
            ->get();

        $policy = $settingsService->getSchedulingConfig();
        $suggestions = $conflictService->suggestResolutions($schedule, $termClasses, $this->activeRooms(), $policy);

        return response()->json($suggestions);
    }

    /**
     * Atomically update multiple schedule blocks (swaps, multi-block shifts) and recompute conflicts.
     */
    public function batchUpdateSchedules(
        BatchUpdateSchedulesRequest $request,
        SchedulingService $schedulingService,
        ClassCurriculumPlacementService $curriculumPlacement,
        ScheduleConflictService $conflictService,
    ): JsonResponse {
        $validated = $request->validated();
        $actor = Auth::user() instanceof User ? Auth::user() : null;

        /** @var list<array<string, mixed>> $operations */
        $operations = array_values($validated['operations']);

        $this->assertBatchOperationsBelongToTenant($operations);

        $updatedSchedules = $schedulingService->batchUpdateScheduleBlocks($operations, $actor);

        $affectedClassIds = $updatedSchedules
            ->pluck('class_id')
            ->filter()
            ->unique()
            ->values();

        $updatedClasses = Classes::query()
            ->whereIn('id', $affectedClassIds)
            ->with(['Subject', 'subjects', 'Faculty', 'Room', 'Schedule.room'])
            ->withCount('ClassStudents')
            ->get();

        $referenceClass = $updatedClasses->first();

        $allClasses = $referenceClass instanceof Classes
            ? Classes::forAcademicPeriod((string) $referenceClass->school_year, $this->normalizeSemesterValue($referenceClass->semester))
                ->with(['Subject', 'Faculty', 'Room', 'Schedule.room'])
                ->withCount('ClassStudents')
                ->get()
            : Classes::currentAcademicPeriod()
                ->with(['Subject', 'Faculty', 'Room', 'Schedule.room'])
                ->withCount('ClassStudents')
                ->get();

        $conflicts = $conflictService->detectConflictsForClasses($allClasses);
        $utilization = $conflictService->computeUtilizationSummary($allClasses, $this->activeRooms(), $conflicts);

        return response()->json([
            'schedules' => $updatedSchedules->map(fn (Schedule $schedule): array => [
                'id' => $schedule->id,
                'class_id' => $schedule->class_id,
                'day_of_week' => $schedule->day_of_week,
                'start_time' => $schedule->formatted_start_time,
                'end_time' => $schedule->formatted_end_time,
                'time_range' => $schedule->time_range,
                'room' => $schedule->room?->name,
                'room_id' => $schedule->room_id,
                'delivery_mode' => $schedule->delivery_mode,
                'component_type' => $schedule->component_type ?? 'lecture',
                'pattern_group_id' => $schedule->pattern_group_id,
                'status' => $schedule->status ?? 'published',
            ])->values(),
            'classes' => $updatedClasses->map(
                fn (Classes $class): array => $this->formatClassForPlanner($class, $curriculumPlacement, $conflictService)
            )->values(),
            'conflicts' => $conflicts,
            'utilization' => $utilization,
        ]);
    }

    /**
     * Bulk-generate cohort class offerings from the curriculum for the target term.
     */
    public function generateOfferings(
        Request $request,
        TermOfferingGeneratorService $generator,
        ClassCurriculumPlacementService $curriculumPlacement,
        ScheduleConflictService $conflictService,
    ): JsonResponse {
        abort_unless($request->user()?->isAdministrative() ?? false, 403);

        if ($request->exists('delivery_mode')) {
            $request->merge(['delivery_mode' => ScheduleDelivery::normalizeInput($request->input('delivery_mode'))]);
        }

        if (ScheduleDelivery::isOnline($request->input('delivery_mode'))) {
            $request->merge(['room_id' => null]);
        }

        $validated = $request->validate([
            'classification' => ['required', Rule::in(['college', 'shs'])],
            'delivery_mode' => ['sometimes', Rule::in(ScheduleDelivery::ACCEPTED_MODES)],
            'school_year' => ['required', 'string', 'max:50'],
            'semester' => ['required', Rule::in(['1', '2', 1, 2, 'summer'])],
            'sections' => ['required', 'array', 'min:1'],
            'sections.*' => ['required', 'string', Rule::in(['A', 'B', 'C', 'D'])],
            'maximum_slots' => ['nullable', 'integer', 'min:1', 'max:500'],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'faculty_id' => ['nullable', 'string', 'exists:faculty,id'],
            'course_id' => ['required_if:classification,college', 'nullable', 'integer', 'exists:courses,id'],
            'academic_year' => ['required_if:classification,college', 'nullable', 'integer', 'min:1', 'max:4'],
            'shs_track_id' => ['nullable', 'integer'],
            'shs_strand_id' => ['required_if:classification,shs', 'nullable', 'integer', 'exists:shs_strands,id'],
            'grade_level' => ['required_if:classification,shs', 'nullable', Rule::in(['Grade 11', 'Grade 12'])],
        ]);

        $result = $generator->generateCohortOfferings($validated);

        $createdClasses = $result['created'];
        $createdClasses->load(['Subject', 'subjects', 'Faculty', 'Room', 'Schedule.room']);
        $createdClasses->loadCount('ClassStudents');

        $formattedCreated = $createdClasses->map(
            fn (Classes $class): array => $this->formatClassForPlanner($class, $curriculumPlacement, $conflictService)
        )->values();

        return response()->json([
            'created_count' => $createdClasses->count(),
            'skipped_count' => $result['skipped_count'],
            'subjects_found' => $result['subjects_found'],
            'classes' => $formattedCreated,
        ]);
    }

    /**
     * Validate and publish all draft schedules for the given academic term.
     */
    public function publishTerm(
        Request $request,
        ScheduleConflictService $conflictService,
    ): JsonResponse {
        abort_unless($request->user()?->isAdministrative() ?? false, 403);

        $validated = $request->validate([
            'school_year' => ['required', 'string', 'max:50'],
            'semester' => ['required', Rule::in(['1', '2', 1, 2, 'summer'])],
            'force' => ['nullable', 'boolean'],
        ]);

        $schoolYear = GeneralSettingsService::normalizeSchoolYear((string) $validated['school_year']);
        $semester = $this->normalizeSemesterValue($validated['semester']);

        $classes = Classes::forAcademicPeriod($schoolYear, $semester)
            ->with(['Subject', 'Faculty', 'Room', 'Schedule.room'])
            ->get();

        $conflicts = $conflictService->detectConflictsForClasses($classes);

        if ($conflicts !== [] && ! $request->boolean('force')) {
            return response()->json([
                'message' => sprintf('Cannot publish schedule while %d conflict(s) remain unresolved.', count($conflicts)),
                'conflicts' => $conflicts,
            ], 422);
        }

        $classIds = $classes->pluck('id')->all();
        $publishedCount = $classIds === []
            ? 0
            : Schedule::query()
                ->whereIn('class_id', $classIds)
                ->where('status', 'draft')
                ->update(['status' => 'published']);

        return response()->json([
            'published_count' => $publishedCount,
            'conflicts' => $conflicts,
        ]);
    }

    /**
     * Update institution-wide scheduling and online delivery conflict policy.
     */
    public function updateSchedulingPolicy(
        Request $request,
        GeneralSettingsService $settingsService,
        ScheduleConflictService $conflictService,
    ): JsonResponse {
        abort_unless($request->user()?->isAdministrative() ?? false, 403);

        $validated = $request->validate([
            'default_online_delivery_mode' => ['sometimes', Rule::in(ScheduleDelivery::ONLINE_MODES)],
            'check_room_conflicts' => ['sometimes', 'boolean'],
            'check_faculty_conflicts' => ['sometimes', 'boolean'],
            'check_student_cohort_conflicts' => ['sometimes', 'boolean'],
            'check_synchronous_online_conflicts' => ['sometimes', 'boolean'],
            'check_asynchronous_online_conflicts' => ['sometimes', 'boolean'],
            'allow_sunday_scheduling' => ['sometimes', 'boolean'],
            'operating_hours_start' => ['sometimes', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'operating_hours_end' => ['sometimes', 'regex:/^(([01]\d|2[0-3]):[0-5]\d|24:00)$/'],
            'school_year' => ['nullable', 'string', 'max:50'],
            'semester' => ['nullable', Rule::in(['1', '2', 1, 2, 'summer'])],
        ]);

        $policyInput = Arr::only($validated, array_keys(ScheduleDelivery::DEFAULT_POLICY));
        $updatedPolicy = $settingsService->updateSchedulingConfig($policyInput);

        $schoolYear = filled($validated['school_year'] ?? null)
            ? GeneralSettingsService::normalizeSchoolYear((string) $validated['school_year'])
            : $settingsService->getCurrentSchoolYearString();
        $semester = array_key_exists('semester', $validated) && filled($validated['semester'])
            ? $this->normalizeSemesterValue($validated['semester'])
            : $this->normalizeSemesterValue($settingsService->getCurrentSemester());

        $classes = Classes::forAcademicPeriod($schoolYear, $semester)
            ->with(['Subject', 'Faculty', 'Room', 'Schedule.room'])
            ->withCount('ClassStudents')
            ->get();

        $conflicts = $conflictService->detectConflictsForClasses($classes, policy: $updatedPolicy);
        $utilization = $conflictService->computeUtilizationSummary($classes, $this->activeRooms(), $conflicts, policy: $updatedPolicy);

        return response()->json([
            'scheduling_policy' => $updatedPolicy,
            'conflicts' => $conflicts,
            'utilization' => $utilization,
        ]);
    }

    private function renderScheduleWorkspace(
        string $component,
        Request $request,
        GeneralSettingsService $generalSettingsService,
        ClassCurriculumPlacementService $curriculumPlacement,
        ScheduleConflictService $conflictService,
    ): Response|\Illuminate\Http\RedirectResponse {
        $user = Auth::user();

        if (! $user instanceof User) {
            return redirect('/login');
        }

        $defaultSchoolYear = $generalSettingsService->getCurrentSchoolYearString();
        $defaultSemester = $generalSettingsService->getCurrentSemester();

        $selectedSchoolYear = is_string($request->input('school_year')) && mb_trim($request->input('school_year')) !== ''
            ? GeneralSettingsService::normalizeSchoolYear($request->input('school_year'))
            : $defaultSchoolYear;

        $requestedSemester = $request->input('semester');
        $selectedSemester = $requestedSemester !== null && $requestedSemester !== ''
            ? ($requestedSemester === 'summer' ? 'summer' : (is_numeric($requestedSemester) ? (int) $requestedSemester : 1))
            : $defaultSemester;

        // Base query for the selected academic period
        $query = ($request->filled('school_year') || $request->filled('semester'))
            ? Classes::forAcademicPeriod($selectedSchoolYear, $selectedSemester)
            : Classes::currentAcademicPeriod();

        $classes = $query
            ->with(['Subject', 'subjects', 'Faculty', 'Room', 'Schedule.room'])
            ->withCount('ClassStudents')
            ->get();

        // Get all options needed for filtering and class creation
        $allRooms = Room::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'class_code', 'capacity', 'type', 'building']);

        $allFaculty = Faculty::query()
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'department']);

        $allCourses = Course::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'title', 'curriculum_year']);

        $shsTracks = ShsTrack::query()
            ->orderBy('track_name')
            ->get(['id', 'track_name']);

        $shsStrands = ShsStrand::query()
            ->with('track:id,track_name')
            ->orderBy('strand_name')
            ->get(['id', 'strand_name', 'track_id']);

        // Process schedule data with normalized year levels and curriculum hour targets
        $scheduleData = $classes->map(
            fn (Classes $class): array => $this->formatClassForPlanner($class, $curriculumPlacement, $conflictService)
        );

        // Get available year levels from the processed data
        $availableYearLevels = $scheduleData->pluck('year_levels')
            ->flatten()
            ->unique()
            ->filter()
            ->sort(function ($a, $b): int {
                $isYearA = str_contains($a, 'Year');
                $isYearB = str_contains($b, 'Year');
                if ($isYearA && ! $isYearB) {
                    return -1;
                }
                if (! $isYearA && $isYearB) {
                    return 1;
                }

                return strnatcmp($a, $b);
            })
            ->values()
            ->toArray();

        // Get available sections from the processed data (or standard A-D)
        $availableSections = $scheduleData->pluck('section')
            ->merge(['A', 'B', 'C', 'D'])
            ->unique()
            ->filter()
            ->sort()
            ->values()
            ->toArray();

        $unscheduledCount = $scheduleData->filter(fn (array $item): bool => (bool) ($item['is_unscheduled'] ?? false))->count();
        $incompleteCount = $scheduleData->filter(
            fn (array $item): bool => ! ($item['is_unscheduled'] ?? false) && ! ($item['is_complete'] ?? true)
        )->count();
        $draftSchedulesCount = $classes->flatMap(fn (Classes $c) => $c->Schedule)
            ->filter(fn (Schedule $s): bool => ($s->status ?? 'published') === 'draft')
            ->count();

        $schedulingPolicy = $generalSettingsService->getSchedulingConfig();
        $conflicts = $conflictService->detectConflictsForClasses($classes, policy: $schedulingPolicy);
        $utilization = $conflictService->computeUtilizationSummary($classes, $allRooms, $conflicts, policy: $schedulingPolicy);

        // Get statistics
        $stats = [
            'total_classes' => $classes->count(),
            'total_students' => $classes->sum('class_students_count'),
            'unscheduled_classes_count' => $unscheduledCount,
            'incomplete_classes_count' => $incompleteCount,
            'draft_schedules_count' => $draftSchedulesCount,
            'classes_by_year_level' => $scheduleData->groupBy('grade_level')
                ->map(fn ($group): int => $group->count())
                ->toArray(),
            'classes_by_course' => $classes->groupBy('formatted_course_codes')
                ->map(fn ($group): int => $group->count())
                ->toArray(),
            'schedule_conflicts' => $conflicts,
            'utilization' => $utilization,
        ];

        $availableSchoolYears = collect($generalSettingsService->getAvailableSchoolYears())
            ->values()
            ->push($selectedSchoolYear)
            ->unique()
            ->values()
            ->all();

        $semesterLabel = match ((string) $selectedSemester) {
            '1' => '1st Semester',
            '2' => '2nd Semester',
            'summer' => 'Summer Term',
            default => "Semester {$selectedSemester}",
        };

        return Inertia::render($component, [
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->avatar_url ?? null,
                'role' => $user->role?->getLabel() ?? 'Administrator',
            ],
            'schedule_data' => $scheduleData,
            'stats' => $stats,
            'term_context' => [
                'school_year' => $selectedSchoolYear,
                'semester' => (string) $selectedSemester,
                'semester_label' => $semesterLabel,
                'available_school_years' => $availableSchoolYears,
                'available_semesters' => [
                    ['value' => '1', 'label' => '1st Semester'],
                    ['value' => '2', 'label' => '2nd Semester'],
                    ['value' => 'summer', 'label' => 'Summer'],
                ],
            ],
            'filters' => [
                'available_courses' => $allCourses->map(fn ($course): array => [
                    'id' => $course->id,
                    'code' => $course->code,
                    'title' => $course->title,
                ])->values(),
                'available_year_levels' => $availableYearLevels,
                'available_sections' => $availableSections,
                'available_rooms' => $allRooms->map(fn ($room): array => [
                    'id' => $room->id,
                    'name' => $room->name,
                    'class_code' => $room->class_code,
                    'capacity' => $room->capacity ?? 40,
                    'type' => $room->type ?? 'lecture',
                    'building' => $room->building,
                ])->values(),
                'available_faculty' => $allFaculty->map(fn ($faculty): array => [
                    'id' => $faculty->id,
                    'name' => $faculty->first_name.' '.$faculty->last_name,
                    'department' => $faculty->department,
                ])->values(),
                'current_filters' => [
                    'course' => $request->input('course'),
                    'year_level' => $request->input('year_level'),
                    'section' => $request->input('section'),
                ],
            ],
            'creation_options' => [
                'rooms' => $allRooms->map(fn ($room): array => [
                    'id' => $room->id,
                    'name' => $room->name,
                    'class_code' => $room->class_code,
                    'capacity' => $room->capacity ?? 40,
                    'type' => $room->type ?? 'lecture',
                    'building' => $room->building,
                ])->values(),
                'faculty' => $allFaculty->map(fn ($faculty): array => [
                    'id' => $faculty->id,
                    'name' => $faculty->first_name.' '.$faculty->last_name,
                    'department' => $faculty->department,
                ])->values(),
                'courses' => $allCourses->map(fn ($course): array => [
                    'id' => $course->id,
                    'code' => $course->code,
                    'title' => $course->title,
                    'curriculum_year' => $course->curriculum_year,
                ])->values(),
                'shs_tracks' => $shsTracks->map(fn ($track): array => [
                    'id' => $track->id,
                    'track_name' => $track->track_name,
                ])->values(),
                'shs_strands' => $shsStrands->map(fn ($strand): array => [
                    'id' => $strand->id,
                    'strand_name' => $strand->strand_name,
                    'track_id' => $strand->track_id,
                    'track_name' => $strand->track?->track_name,
                ])->values(),
                'sections' => ['A', 'B', 'C', 'D'],
                'delivery_modes' => ScheduleDelivery::options(),
                'scheduling_policy' => $schedulingPolicy,
                'semesters' => [
                    ['value' => '1', 'label' => '1st Semester'],
                    ['value' => '2', 'label' => '2nd Semester'],
                    ['value' => 'summer', 'label' => 'Summer'],
                ],
            ],
            'scheduling_policy' => $schedulingPolicy,
            'defaults' => [
                'semester' => (string) $selectedSemester,
                'school_year' => $selectedSchoolYear,
            ],
        ]);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Room>
     */
    private function activeRooms(): \Illuminate\Database\Eloquent\Collection
    {
        return Room::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'class_code', 'capacity', 'type', 'building']);
    }

    /**
     * Format a class model for the Schedule Planner Inertia page and JSON responses.
     *
     * @return array<string, mixed>
     */
    private function formatClassForPlanner(
        Classes $class,
        ClassCurriculumPlacementService $curriculumPlacement,
        ScheduleConflictService $conflictService,
    ): array {
        $yearLevel = null;
        $yearLevels = [];
        $courseYearLevels = [];

        if ($class->classification === 'shs') {
            $yearLevel = $class->grade_level;
            $yearLevels = filled($yearLevel) ? [$yearLevel] : [];
        } else {
            $year = (int) $class->academic_year;
            $yearLevel = $curriculumPlacement->yearLabel($year);
            $yearLevels = collect($curriculumPlacement->yearsForClass($class))
                ->whenEmpty(fn ($years) => $year > 0 ? $years->push($year) : $years)
                ->map(fn (int $curriculumYear): string => $curriculumPlacement->yearLabel($curriculumYear))
                ->values()
                ->all();
            $courseYearLevels = collect(is_array($class->course_codes) ? $class->course_codes : [])
                ->filter(fn (mixed $courseId): bool => is_numeric($courseId))
                ->mapWithKeys(fn (mixed $courseId): array => [
                    (string) ((int) $courseId) => collect($curriculumPlacement->yearsForCourse($class, (int) $courseId))
                        ->map(fn (int $curriculumYear): string => $curriculumPlacement->yearLabel($curriculumYear))
                        ->values()
                        ->all(),
                ])
                ->all();
        }

        $hours = $conflictService->calculateClassHours($class);

        $normalizedSubjectCode = collect(explode(',', (string) $class->subject_code))
            ->map(fn (string $part): string => mb_trim($part))
            ->filter()
            ->unique()
            ->implode(', ');

        return [
            'id' => $class->id,
            'subject_code' => $normalizedSubjectCode !== '' ? $normalizedSubjectCode : $class->subject_code,
            'subject_title' => $class->subject_title,
            'section' => $class->section,
            'grade_level' => $yearLevel,
            'year_levels' => $yearLevels,
            'course_year_levels' => $courseYearLevels,
            'classification' => $class->classification,
            'delivery_mode' => $class->delivery_mode,
            'delivery_summary' => $class->deliverySummary(),
            'shs_strand_id' => $class->shs_strand_id,
            'faculty_id' => $class->faculty_id,
            'faculty_name' => $class->Faculty ? $class->Faculty->first_name.' '.$class->Faculty->last_name : null,
            'room_id' => $class->room_id,
            'room_name' => $class->Room?->name,
            'maximum_slots' => $class->maximum_slots ?? 40,
            'courses' => $class->formatted_course_codes,
            'course_ids' => $class->course_codes,
            'student_count' => $class->class_students_count ?? 0,
            'lecture_hours' => $hours['lecture_hours'],
            'lab_hours' => $hours['lab_hours'],
            'required_hours' => $hours['required_hours'],
            'scheduled_hours' => $hours['scheduled_hours'],
            'is_unscheduled' => $hours['is_unscheduled'],
            'is_complete' => $hours['is_complete'],
            'schedules' => $class->Schedule->map(fn (Schedule $schedule): array => [
                'id' => $schedule->id,
                'day_of_week' => $schedule->day_of_week,
                'start_time' => $schedule->formatted_start_time,
                'end_time' => $schedule->formatted_end_time,
                'time_range' => $schedule->time_range,
                'room' => $schedule->room?->name,
                'room_id' => $schedule->room_id,
                'delivery_mode' => $schedule->delivery_mode,
                'component_type' => $schedule->component_type ?? 'lecture',
                'pattern_group_id' => $schedule->pattern_group_id,
                'status' => $schedule->status ?? 'published',
            ]),
        ];
    }

    private function assertScheduleBelongsToTenant(Schedule $schedule): void
    {
        abort_unless(
            $schedule->class_id !== null && Classes::query()->whereKey($schedule->class_id)->exists(),
            404,
        );
    }

    private function assertRoomBelongsToTenant(int $roomId, string $field = 'room_id'): void
    {
        if (! Room::query()->whereKey($roomId)->exists()) {
            throw ValidationException::withMessages([
                $field => 'The selected room does not belong to the active school.',
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $operations
     */
    private function assertBatchOperationsBelongToTenant(array $operations): void
    {
        $scheduleIds = collect($operations)
            ->pluck('schedule_id')
            ->filter(static fn (mixed $id): bool => is_numeric($id))
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($scheduleIds->isNotEmpty()) {
            $ownedCount = Schedule::query()
                ->whereIn('id', $scheduleIds)
                ->whereHas('class')
                ->count();

            abort_unless($ownedCount === $scheduleIds->count(), 404);
        }

        foreach ($operations as $index => $operation) {
            if (isset($operation['room_id']) && $operation['room_id'] !== null && $operation['room_id'] !== '') {
                $this->assertRoomBelongsToTenant((int) $operation['room_id'], "operations.{$index}.room_id");
            }
        }
    }

    private function normalizeSemesterValue(mixed $semester): int|string
    {
        if (is_string($semester) && mb_strtolower(mb_trim($semester)) === 'summer') {
            return 'summer';
        }

        return is_numeric($semester) ? (int) $semester : 1;
    }
}
