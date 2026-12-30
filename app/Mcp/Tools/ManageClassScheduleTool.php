<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Exceptions\AmbiguousSubjectException;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Subject;
use App\Services\Ai\InstitutionEntityResolver;
use App\Services\GeneralSettingsService;
use App\Support\ScheduleDelivery;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Description('Manage class offerings and timetables: create class sections with meeting schedules, reschedule time slots, reassign rooms or instructors, or delete classes.')]
#[IsDestructive]
final class ManageClassScheduleTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?GeneralSettingsService $settings = null,
        private ?InstitutionEntityResolver $entities = null,
    ) {
        $this->settings ??= app(GeneralSettingsService::class);
        $this->entities ??= app(InstitutionEntityResolver::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['View:Classes', 'Create:Classes', 'Update:Classes', 'Delete:Classes']);
    }

    public function handle(Request $request): ResponseFactory
    {
        try {
            return $this->dispatch($request);
        } catch (AmbiguousSubjectException $exception) {
            return Response::structured(['error' => true, 'message' => $exception->getMessage()]);
        }
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create_class', 'batch_create', 'reschedule', 'assign_faculty', 'assign_room', 'delete_class', 'get'])->required()->description('Operation.'),
            'classes' => $schema->array()->description('List of class schedules to batch create.')->items(
                $schema->object(fn ($s) => [
                    'subject_code' => $s->string()->required()->description('Subject code.'),
                    'section' => $s->string()->required()->description('Section code.'),
                    'day_of_week' => $s->string()->description('Meeting day.'),
                    'start_time' => $s->string()->description('Start time (HH:MM).'),
                    'end_time' => $s->string()->description('End time (HH:MM).'),
                    'delivery_mode' => $s->string()->enum(['face_to_face', 'online', 'online_asynchronous', 'online_synchronous'])->description('Delivery type: face_to_face, online (asynchronous), or online_synchronous.'),
                    'room_id' => $s->integer()->description('Room ID.'),
                    'room_name' => $s->string()->description('Room name or number.'),
                    'faculty_id' => $s->string()->description('Faculty UUID or employee number.'),
                    'faculty_name' => $s->string()->description('Faculty name.'),
                ])
            ),
            'schedule_id' => $schema->integer()->description('Specific meeting ID to reschedule. Required to target one meeting of a mixed class.'),
            'class_id' => $schema->integer()->description('Class ID.'),
            'subject_code' => $schema->string()->description('Subject code (e.g. CS101).'),
            'section' => $schema->string()->description('Section code.'),
            'day_of_week' => $schema->string()->description('Meeting day.'),
            'start_time' => $schema->string()->description('Start time (HH:MM).'),
            'end_time' => $schema->string()->description('End time (HH:MM).'),
            'delivery_mode' => $schema->string()->enum(['face_to_face', 'online', 'online_asynchronous', 'online_synchronous'])->description('Delivery type of the meeting: face_to_face, online (asynchronous), or online_synchronous.'),
            'room_id' => $schema->integer()->description('Room ID.'),
            'room_name' => $schema->string()->description('Room name or number (e.g. "Room 501").'),
            'faculty_id' => $schema->string()->description('Faculty reference: the internal UUID or the employee/faculty ID number (e.g. 800188). Do not assume it is a numeric database key.'),
            'faculty_name' => $schema->string()->description('Faculty name, used when faculty_id is unavailable.'),
            'faculty_email' => $schema->string()->description('Faculty email, used when faculty_id is unavailable.'),
            'confirm' => $schema->boolean()->description('Required confirmation flag for destructive delete_class operations.'),
            'force' => $schema->boolean()->description('Force deletion even when students are enrolled (requires confirm=true).'),
        ];
    }

    private function dispatch(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action'));

        if ($action === 'get') {
            $user = $this->requireAdmin($request);
            $this->requirePermission($user, 'View:Classes', 'You are not permitted to view classes.');

            $classId = (int) $request->get('class_id');
            $class = Classes::query()->where('school_id', $this->school()->id)->with(['faculty', 'room', 'schedules.room', 'class_enrollments'])->find($classId);

            if (! $class instanceof Classes) {
                return Response::structured(['found' => false, 'message' => "Class #{$classId} not found."]);
            }

            return Response::structured([
                'found' => true,
                'id' => $class->id,
                'subject_code' => $class->subject_code,
                'section' => $class->section,
                'instructor' => $class->faculty?->full_name ?? 'TBA',
                'room' => $class->room?->name ?? 'TBA',
                'school_year' => $class->school_year,
                'semester' => $class->semester,
                'enrolled_count' => $class->class_enrollments->count(),
                'schedules' => $class->schedules->map(fn (Schedule $s) => [
                    'day' => $s->day_of_week,
                    'time' => "{$s->formatted_start_time} - {$s->formatted_end_time}",
                    'room' => $s->room?->name ?? 'TBA',
                ])->all(),
            ]);
        }

        $user = $this->requireAdminWrite($request);

        if (in_array($action, ['create_class', 'batch_create'], true)) {
            $this->requirePermission($user, 'Create:Classes', 'You are not permitted to create classes or timetables.');
        } elseif ($action === 'delete_class') {
            $this->requirePermission($user, 'Delete:Classes', 'You are not permitted to delete classes.');
        } else {
            $this->requirePermission($user, 'Update:Classes', 'You are not permitted to modify classes or timetables.');
        }

        return match ($action) {
            'create_class' => $this->handleCreateClass($request),
            'batch_create' => $this->handleBatchCreate($request),
            'reschedule' => $this->handleReschedule($request),
            'assign_faculty' => $this->handleAssignFaculty($request),
            'assign_room' => $this->handleAssignRoom($request),
            'delete_class' => $this->handleDeleteClass($request),
            default => Response::structured(['error' => true, 'message' => "Unsupported action '{$action}'."]),
        };
    }

    /**
     * Resolve a faculty reference supplied by a model.
     *
     * `faculty.id` is a UUID, so handing a numeric employee number straight to
     * `Faculty::find()` raises a Postgres "invalid input syntax for type uuid"
     * driver error. Resolution accepts a UUID, an employee number, an email, or
     * a name, and reports ambiguity instead of guessing.
     */
    private function resolveFaculty(mixed $identifier): Faculty
    {
        return $this->entities->faculty($identifier, $this->school());
    }

    private function resolveRoom(mixed $identifier): Room
    {
        return $this->entities->room($identifier, $this->school());
    }

    /**
     * Resolve an optional faculty reference, preferring the explicit ID over the
     * name. Returns null when neither was supplied.
     *
     * @throws \App\Services\Ai\Exceptions\EntityNotFoundException
     * @throws \App\Services\Ai\Exceptions\AmbiguousEntityException
     */
    private function resolveOptionalFaculty(mixed $identifier, ?string $name): ?Faculty
    {
        if (filled($identifier)) {
            return $this->resolveFaculty($identifier);
        }

        if (filled($name)) {
            return $this->resolveFaculty($name);
        }

        return null;
    }

    /**
     * @throws \App\Services\Ai\Exceptions\EntityNotFoundException
     * @throws \App\Services\Ai\Exceptions\AmbiguousEntityException
     */
    private function resolveOptionalRoom(mixed $identifier, ?string $name): ?Room
    {
        if (filled($identifier)) {
            return $this->resolveRoom($identifier);
        }

        if (filled($name)) {
            return $this->resolveRoom($name);
        }

        return null;
    }

    /**
     * Find the subject a class belongs to.
     *
     * A subject code is unique inside the program it belongs to, so the same
     * code can exist in more than one program of a school. A code that
     * matches several subjects cannot identify one, and picking the first
     * match would link the class to another program's subject.
     */
    private function resolveSubjectByCode(string $code): ?Subject
    {
        $code = mb_strtoupper(mb_trim($code));

        if ($code === '') {
            return null;
        }

        $matches = Subject::query()->where('code', $code)->limit(2)->get();

        if ($matches->count() > 1) {
            throw AmbiguousSubjectException::forClass($code);
        }

        return $matches->first();
    }

    private function handleCreateClass(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'subject_code' => ['required', 'string', 'max:50'],
            'section' => ['required', 'string', 'max:50'],
            'day_of_week' => ['nullable', 'string'],
            'start_time' => ['nullable', 'string'],
            'end_time' => ['nullable', 'string'],
            'delivery_mode' => ['sometimes', Rule::in(ScheduleDelivery::ACCEPTED_MODES)],
            'room_id' => ['nullable', 'integer'],
            'room_name' => ['nullable', 'string'],
            'faculty_id' => ['nullable'],
            'faculty_name' => ['nullable', 'string'],
            'maximum_slots' => ['nullable', 'integer', 'between:1,150'],
            'school_year' => ['nullable', 'string'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
        ]);

        $schoolYear = $validated['school_year'] ?? $this->settings->getCurrentSchoolYearString();
        $semester = $validated['semester'] ?? $this->settings->getCurrentSemester();
        $subject = $this->resolveSubjectByCode((string) $validated['subject_code']);
        $deliveryMode = ScheduleDelivery::canonicalize($validated['delivery_mode'] ?? Classes::DELIVERY_FACE_TO_FACE);

        $roomId = null;
        if (! ScheduleDelivery::isOnline($deliveryMode)) {
            if (filled($validated['room_id'] ?? null)) {
                $roomId = $this->resolveRoom((int) $validated['room_id'])->id;
            } elseif (filled($validated['room_name'] ?? null)) {
                $roomId = $this->resolveRoom($validated['room_name'])->id;
            }
        }

        $facultyId = $this->resolveOptionalFaculty($validated['faculty_id'] ?? null, $validated['faculty_name'] ?? null)?->id;

        $class = DB::transaction(function () use ($validated, $schoolYear, $semester, $subject, $deliveryMode, $roomId, $facultyId) {
            $newClass = Classes::query()->create([
                'subject_code' => mb_strtoupper(mb_trim($validated['subject_code'])),
                'section' => mb_trim($validated['section']),
                'subject_id' => $subject?->id,
                'school_year' => $schoolYear,
                'semester' => $semester,
                'room_id' => $roomId,
                'delivery_mode' => $deliveryMode,
                'faculty_id' => $facultyId,
                'maximum_slots' => (int) ($validated['maximum_slots'] ?? 40),
            ]);

            if (filled($validated['day_of_week'] ?? null) && filled($validated['start_time'] ?? null) && filled($validated['end_time'] ?? null)) {
                $dayOfWeek = mb_convert_case(mb_trim((string) $validated['day_of_week']), MB_CASE_TITLE);
                $startTime = Carbon::parse($validated['start_time'])->format('H:i:s');
                $endTime = Carbon::parse($validated['end_time'])->format('H:i:s');

                $this->guardScheduleConflicts($roomId, $facultyId, $dayOfWeek, $startTime, $endTime, $schoolYear, $semester, deliveryMode: $deliveryMode);

                Schedule::query()->create([
                    'class_id' => $newClass->id,
                    'day_of_week' => $dayOfWeek,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'room_id' => $roomId,
                    'delivery_mode' => $deliveryMode,
                ]);
            }

            return $newClass;
        });

        return Response::structured([
            'success' => true,
            'action' => 'create_class',
            'class' => [
                'id' => $class->id,
                'subject_code' => $class->subject_code,
                'section' => $class->section,
                'school_year' => $class->school_year,
                'semester' => $class->semester,
            ],
        ]);
    }

    private function handleBatchCreate(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'classes' => ['required', 'array', 'min:1', 'max:50'],
            'classes.*.subject_code' => ['required', 'string', 'max:50'],
            'classes.*.section' => ['required', 'string', 'max:50'],
            'classes.*.day_of_week' => ['nullable', 'string'],
            'classes.*.start_time' => ['nullable', 'string'],
            'classes.*.end_time' => ['nullable', 'string'],
            'classes.*.delivery_mode' => ['sometimes', Rule::in(ScheduleDelivery::ACCEPTED_MODES)],
            'classes.*.room_id' => ['nullable', 'integer'],
            'classes.*.room_name' => ['nullable', 'string'],
            'classes.*.faculty_id' => ['nullable'],
            'classes.*.faculty_name' => ['nullable', 'string'],
            'classes.*.maximum_slots' => ['nullable', 'integer', 'between:1,150'],
            'classes.*.school_year' => ['nullable', 'string'],
            'classes.*.semester' => ['nullable', 'integer', 'in:1,2,3'],
        ]);

        $defaultSchoolYear = $this->settings->getCurrentSchoolYearString();
        $defaultSemester = $this->settings->getCurrentSemester();

        $created = [];
        $updated = [];

        DB::transaction(function () use ($validated, $defaultSchoolYear, $defaultSemester, &$created, &$updated) {
            foreach ($validated['classes'] as $cData) {
                $schoolYear = $cData['school_year'] ?? $defaultSchoolYear;
                $semester = $cData['semester'] ?? $defaultSemester;
                $subjectCode = mb_strtoupper(mb_trim((string) $cData['subject_code']));
                $section = mb_trim((string) $cData['section']);

                $batchDeliveryMode = isset($cData['delivery_mode'])
                    ? ScheduleDelivery::canonicalize($cData['delivery_mode'])
                    : null;
                $roomId = null;
                if (! ScheduleDelivery::isOnline($batchDeliveryMode)) {
                    if (filled($cData['room_id'] ?? null)) {
                        $roomId = $this->resolveRoom((int) $cData['room_id'])->id;
                    } elseif (filled($cData['room_name'] ?? null)) {
                        $roomId = $this->resolveRoom($cData['room_name'])->id;
                    }
                }

                $facultyId = $this->resolveOptionalFaculty($cData['faculty_id'] ?? null, $cData['faculty_name'] ?? null)?->id;

                $subject = $this->resolveSubjectByCode($subjectCode);

                $class = Classes::query()
                    ->where('subject_code', $subjectCode)
                    ->where('section', $section)
                    ->where('school_year', $schoolYear)
                    ->where('semester', $semester)
                    ->first();

                if ($class instanceof Classes) {
                    $updates = array_filter([
                        'room_id' => $roomId,
                        'faculty_id' => $facultyId,
                        'maximum_slots' => $cData['maximum_slots'] ?? null,
                    ], fn ($v) => $v !== null);
                    if (! empty($updates)) {
                        $class->update($updates);
                    }
                    $updated[] = [
                        'id' => $class->id,
                        'subject_code' => $class->subject_code,
                        'section' => $class->section,
                    ];
                } else {
                    $class = Classes::query()->create([
                        'subject_code' => $subjectCode,
                        'delivery_mode' => $batchDeliveryMode ?? Classes::DELIVERY_FACE_TO_FACE,
                        'section' => $section,
                        'subject_id' => $subject?->id,
                        'school_year' => $schoolYear,
                        'semester' => $semester,
                        'room_id' => $roomId,
                        'faculty_id' => $facultyId,
                        'maximum_slots' => (int) ($cData['maximum_slots'] ?? 40),
                    ]);
                    $created[] = [
                        'id' => $class->id,
                        'subject_code' => $class->subject_code,
                        'section' => $class->section,
                    ];
                }

                if (filled($cData['day_of_week'] ?? null) && filled($cData['start_time'] ?? null) && filled($cData['end_time'] ?? null)) {
                    $dayOfWeek = mb_convert_case(mb_trim((string) $cData['day_of_week']), MB_CASE_TITLE);
                    $startTime = Carbon::parse($cData['start_time'])->format('H:i:s');
                    $endTime = Carbon::parse($cData['end_time'])->format('H:i:s');
                    $meetingDeliveryMode = ScheduleDelivery::canonicalize($batchDeliveryMode ?? $class->delivery_mode);
                    $meetingRoomId = ScheduleDelivery::isOnline($meetingDeliveryMode) ? null : $roomId;

                    $existingSlot = Schedule::query()
                        ->where('class_id', $class->id)
                        ->where('day_of_week', $dayOfWeek)
                        ->where('start_time', $startTime)
                        ->where('end_time', $endTime)
                        ->first();

                    if (! $existingSlot instanceof Schedule) {
                        $this->guardScheduleConflicts(
                            $meetingRoomId,
                            $class->faculty_id,
                            $dayOfWeek,
                            $startTime,
                            $endTime,
                            $schoolYear,
                            $semester,
                            excludeClassId: $class->id,
                            deliveryMode: $meetingDeliveryMode,
                        );

                        Schedule::query()->create([
                            'class_id' => $class->id,
                            'day_of_week' => $dayOfWeek,
                            'start_time' => $startTime,
                            'end_time' => $endTime,
                            'delivery_mode' => $meetingDeliveryMode,
                            'room_id' => $meetingRoomId,
                        ]);
                    }
                }
            }
        });

        return Response::structured([
            'success' => true,
            'action' => 'batch_create',
            'created_count' => count($created),
            'updated_count' => count($updated),
            'classes' => array_merge($created, $updated),
        ]);
    }

    private function handleReschedule(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'class_id' => ['required', 'integer'],
            'schedule_id' => ['nullable', 'integer'],
            'delivery_mode' => ['sometimes', Rule::in(ScheduleDelivery::ACCEPTED_MODES)],
            'day_of_week' => ['required', 'string'],
            'start_time' => ['required', 'string'],
            'end_time' => ['required', 'string'],
            'room_id' => ['nullable', 'integer'],
        ]);

        $class = Classes::query()->find($validated['class_id']);
        if (! $class instanceof Classes) {
            return Response::structured(['error' => true, 'message' => "Class #{$validated['class_id']} not found."]);
        }

        $dayOfWeek = mb_convert_case(mb_trim((string) $validated['day_of_week']), MB_CASE_TITLE);
        $startTime = Carbon::parse($validated['start_time'])->format('H:i:s');
        $endTime = Carbon::parse($validated['end_time'])->format('H:i:s');

        $schedule = filled($validated['schedule_id'] ?? null)
            ? $class->schedules()->find($validated['schedule_id'])
            : $class->schedules()->first();
        if (filled($validated['schedule_id'] ?? null) && ! $schedule instanceof Schedule) {
            return Response::structured(['error' => true, 'message' => 'Meeting not found for this class.']);
        }
        $deliveryMode = ScheduleDelivery::canonicalize($validated['delivery_mode'] ?? $schedule?->delivery_mode ?? $class->delivery_mode);
        if (ScheduleDelivery::isOnline($deliveryMode)) {
            $effectiveRoomId = null;
        } elseif (array_key_exists('room_id', $validated)) {
            $effectiveRoomId = filled($validated['room_id']) ? $this->resolveRoom((int) $validated['room_id'])->id : null;
        } else {
            $effectiveRoomId = $schedule instanceof Schedule ? $schedule->room_id : $class->room_id;
        }

        $this->guardScheduleConflicts($effectiveRoomId, $class->faculty_id, $dayOfWeek, $startTime, $endTime, $class->school_year, $class->semester, $schedule?->id, $class->id, $deliveryMode);

        if ($schedule instanceof Schedule) {
            $schedule->update([
                'day_of_week' => $dayOfWeek,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'room_id' => $effectiveRoomId,
                'delivery_mode' => $deliveryMode,
            ]);
        } else {
            $schedule = Schedule::query()->create([
                'class_id' => $class->id,
                'day_of_week' => $dayOfWeek,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'room_id' => $effectiveRoomId,
                'delivery_mode' => $deliveryMode,
            ]);
        }

        return Response::structured([
            'success' => true,
            'action' => 'reschedule',
            'message' => "Rescheduled {$class->subject_code} to {$dayOfWeek} {$startTime}-{$endTime}.",
            'schedule_id' => $schedule->id,
        ]);
    }

    private function handleAssignFaculty(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'class_id' => ['required', 'integer'],
            'faculty_id' => ['nullable'],
            'faculty_name' => ['nullable', 'string', 'max:120'],
            'faculty_email' => ['nullable', 'email', 'max:190'],
        ]);

        $class = Classes::query()->find($validated['class_id']);

        if (! $class instanceof Classes) {
            return Response::structured(['error' => true, 'message' => "Class #{$validated['class_id']} not found."]);
        }

        $faculty = $this->resolveOptionalFaculty(
            $validated['faculty_id'] ?? $validated['faculty_email'] ?? null,
            $validated['faculty_name'] ?? null,
        );

        if (! $faculty instanceof Faculty) {
            return Response::structured([
                'error' => true,
                'message' => 'No faculty reference supplied. Pass faculty_id (UUID or employee number), faculty_name, or faculty_email.',
            ]);
        }

        $previous = $class->faculty?->full_name;
        $class->update(['faculty_id' => $faculty->id]);

        return Response::structured([
            'success' => true,
            'action' => 'assign_faculty',
            'message' => "Assigned {$faculty->full_name} to {$class->subject_code} ({$class->section}).",
            'class_id' => $class->id,
            'instructor' => [
                'id' => $faculty->id,
                'faculty_id_number' => (string) $faculty->faculty_id_number,
                'name' => $faculty->full_name,
                'email' => $faculty->email,
            ],
            'previous_instructor' => $previous ?? 'TBA',
        ]);
    }

    private function handleAssignRoom(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'class_id' => ['required', 'integer'],
            'room_id' => ['nullable', 'integer'],
            'room_name' => ['nullable', 'string', 'max:120'],
        ]);

        $class = Classes::query()->find($validated['class_id']);

        if (! $class instanceof Classes) {
            return Response::structured(['error' => true, 'message' => "Class #{$validated['class_id']} not found."]);
        }

        if ($class->schedules()->where('delivery_mode', Classes::DELIVERY_FACE_TO_FACE)->doesntExist() && $class->isOnline()) {
            return Response::structured(['error' => true, 'message' => 'Online classes cannot be assigned a room.']);
        }

        $room = $this->resolveOptionalRoom($validated['room_id'] ?? null, $validated['room_name'] ?? null);

        if (! $room instanceof Room) {
            return Response::structured([
                'error' => true,
                'message' => 'No room reference supplied. Pass room_id or room_name.',
            ]);
        }

        DB::transaction(function () use ($class, $room): void {
            $class->update(['room_id' => $room->id]);
            Schedule::query()->where('class_id', $class->id)
                ->where('delivery_mode', Classes::DELIVERY_FACE_TO_FACE)
                ->lockForUpdate()->get()
                ->each(fn (Schedule $schedule) => $schedule->update(['room_id' => $room->id]));
        });

        return Response::structured([
            'success' => true,
            'action' => 'assign_room',
            'message' => "Assigned {$room->name} to {$class->subject_code} ({$class->section}).",
            'class_id' => $class->id,
            'room' => ['id' => $room->id, 'name' => $room->name],
        ]);
    }

    private function handleDeleteClass(Request $request): ResponseFactory
    {
        $class = Classes::query()->where('school_id', $this->school(forMutation: true)->id)->find((int) $request->get('class_id'));
        if (! $class instanceof Classes) {
            return Response::structured(['error' => true, 'message' => 'Class not found.']);
        }

        $enrolledCount = $class->class_enrollments()->count();
        $force = $this->parseBoolean($request->get('force', false));
        $confirm = $this->parseBoolean($request->get('confirm', false));

        if ($enrolledCount > 0 && ! $force) {
            return Response::structured([
                'error' => true,
                'message' => "Cannot delete class {$class->subject_code} ({$class->section}) because {$enrolledCount} student(s) are currently enrolled. Pass force=true and confirm=true to override.",
            ]);
        }

        if (! $confirm) {
            $requirement = $enrolledCount > 0 ? 'confirm=true alongside force=true' : 'confirm=true';

            return Response::structured([
                'success' => true,
                'action' => 'delete_class_preview',
                'confirmation_required' => true,
                'enrolled_count' => $enrolledCount,
                'message' => "Preview only: pass {$requirement} to delete class {$class->subject_code} ({$class->section}).",
            ]);
        }

        $classSummary = "{$class->subject_code} ({$class->section})";
        $classId = $class->id;

        DB::transaction(function () use ($class): void {
            Schedule::query()->where('class_id', $class->id)->lockForUpdate()->get()
                ->each(fn (Schedule $schedule) => $schedule->delete());
            $class->delete();
        });

        \Illuminate\Support\Facades\Log::info('mcp.class_deleted', [
            'school_id' => $this->school()->id,
            'class_id' => $classId,
            'class' => $classSummary,
            'enrolled_count' => $enrolledCount,
            'actor_id' => $this->currentCaller?->id,
        ]);

        return Response::structured([
            'success' => true,
            'action' => 'delete_class',
            'message' => "Successfully deleted class {$classSummary}.",
        ]);
    }

    private function guardScheduleConflicts(
        ?int $roomId,
        mixed $facultyId,
        string $dayOfWeek,
        string $startTime,
        string $endTime,
        string $schoolYear,
        int|string $semester,
        ?int $excludeScheduleId = null,
        ?int $excludeClassId = null,
        string $deliveryMode = Classes::DELIVERY_FACE_TO_FACE,
    ): void {
        $policy = ScheduleDelivery::policy();
        $timeConflictModes = ScheduleDelivery::timeConflictCheckedModes($policy);

        if ($roomId && ScheduleDelivery::checksRoomConflicts($deliveryMode, $policy)) {
            $roomConflict = Schedule::query()
                ->where('delivery_mode', Classes::DELIVERY_FACE_TO_FACE)
                ->where('room_id', $roomId)
                ->where('day_of_week', $dayOfWeek)
                ->when($excludeScheduleId, fn ($q) => $q->whereKeyNot($excludeScheduleId))
                ->whereHas('class', function ($q) use ($schoolYear, $semester, $excludeClassId) {
                    $q->forAcademicPeriod($schoolYear, $semester);
                    if ($excludeClassId) {
                        $q->whereKeyNot($excludeClassId);
                    }
                })
                ->where(function ($q) use ($startTime, $endTime) {
                    $q->where(fn ($sub) => $sub->where('start_time', '<=', $startTime)->where('end_time', '>', $startTime))
                        ->orWhere(fn ($sub) => $sub->where('start_time', '<', $endTime)->where('end_time', '>=', $endTime))
                        ->orWhere(fn ($sub) => $sub->where('start_time', '>=', $startTime)->where('end_time', '<=', $endTime));
                })
                ->first();

            if ($roomConflict instanceof Schedule) {
                $roomName = $roomConflict->room?->name ?? "Room #{$roomId}";
                $conflictingClass = $roomConflict->class ? "{$roomConflict->class->subject_code} ({$roomConflict->class->section})" : 'another class';
                throw new InvalidArgumentException("Room conflict detected: {$roomName} is already booked by {$conflictingClass} on {$dayOfWeek} {$roomConflict->formatted_start_time}-{$roomConflict->formatted_end_time}.");
            }
        }

        if ($facultyId && ScheduleDelivery::checksFacultyConflicts($deliveryMode, $policy)) {
            $facultyConflict = Schedule::query()
                ->whereIn('delivery_mode', $timeConflictModes)
                ->where('day_of_week', $dayOfWeek)
                ->when($excludeScheduleId, fn ($q) => $q->whereKeyNot($excludeScheduleId))
                ->whereHas('class', function ($q) use ($facultyId, $schoolYear, $semester, $excludeClassId) {
                    $q->where('faculty_id', $facultyId)->forAcademicPeriod($schoolYear, $semester);
                    if ($excludeClassId) {
                        $q->whereKeyNot($excludeClassId);
                    }
                })
                ->where(function ($q) use ($startTime, $endTime) {
                    $q->where(fn ($sub) => $sub->where('start_time', '<=', $startTime)->where('end_time', '>', $startTime))
                        ->orWhere(fn ($sub) => $sub->where('start_time', '<', $endTime)->where('end_time', '>=', $endTime))
                        ->orWhere(fn ($sub) => $sub->where('start_time', '>=', $startTime)->where('end_time', '<=', $endTime));
                })
                ->first();

            if ($facultyConflict instanceof Schedule) {
                $facultyName = $facultyConflict->class?->faculty?->full_name ?? 'Instructor';
                $conflictingClass = $facultyConflict->class ? "{$facultyConflict->class->subject_code} ({$facultyConflict->class->section})" : 'another class';
                throw new InvalidArgumentException("Faculty conflict detected: {$facultyName} is already assigned to {$conflictingClass} on {$dayOfWeek} {$facultyConflict->formatted_start_time}-{$facultyConflict->formatted_end_time}.");
            }
        }
    }
}
