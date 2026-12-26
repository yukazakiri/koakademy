<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Models\Classes;
use App\Models\Faculty;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Student;
use App\Services\GeneralSettingsService;
use App\Services\StudentScheduleService;
use App\Services\TenantContext;
use Illuminate\Database\Eloquent\Builder;

final class ComprehensiveScheduleService
{
    public function __construct(
        private readonly GeneralSettingsService $settings,
        private readonly StudentScheduleService $studentScheduleService,
    ) {}

    /**
     * Unified query across room, student, faculty, and class schedules.
     *
     * @return array<string, mixed>
     */
    public function query(
        string $targetType = 'auto',
        ?string $identifier = null,
        ?string $dayOfWeek = null,
        ?string $schoolYear = null,
        ?int $semester = null,
        bool $checkAvailability = false,
        int $limit = 20,
        ?int $classId = null,
        ?string $subjectCode = null,
        ?string $section = null,
    ): array {
        $schoolYear = $schoolYear ?: $this->settings->getCurrentSchoolYearString();
        $semester = $semester ?: $this->settings->getCurrentSemester();
        $dayOfWeek = $dayOfWeek ? mb_convert_case(mb_trim($dayOfWeek), MB_CASE_TITLE) : null;
        $identifier = $identifier ? mb_trim($identifier) : null;

        $target = mb_strtolower($targetType);
        if ($target === 'auto' || empty($target)) {
            $target = ($classId || $subjectCode || $section)
                ? 'class'
                : $this->detectTargetType($identifier);
        }

        return match ($target) {
            'room' => $this->queryRoomSchedule($identifier, $dayOfWeek, $schoolYear, $semester, $checkAvailability, $limit),
            'student' => $this->queryStudentSchedule($identifier, $schoolYear, $semester),
            'faculty', 'teacher', 'instructor' => $this->queryFacultySchedule($identifier, $dayOfWeek, $schoolYear, $semester, $limit),
            'class', 'subject' => $this->queryClassSchedule($identifier, $dayOfWeek, $schoolYear, $semester, $limit, $classId, $subjectCode, $section),
            default => $this->queryMultiTargetSchedule($identifier, $dayOfWeek, $schoolYear, $semester, $limit),
        };
    }

    /**
     * Smartly detect whether query refers to room, student, faculty, or class.
     */
    private function detectTargetType(?string $identifier): string
    {
        if (blank($identifier)) {
            return 'room';
        }

        $clean = mb_strtolower(mb_trim($identifier));

        if (str_contains($clean, 'room') || str_contains($clean, 'lab') || str_contains($clean, 'bldg') || str_contains($clean, 'avr') || str_contains($clean, 'hall')) {
            return 'room';
        }

        if (str_contains($clean, 'prof') || str_contains($clean, 'teacher') || str_contains($clean, 'instructor') || str_contains($clean, 'engr') || str_contains($clean, 'dr.')) {
            return 'faculty';
        }

        if (str_contains($clean, 'section') || str_contains($clean, 'class') || str_contains($clean, 'subject')) {
            return 'class';
        }

        if (is_numeric($identifier) && Classes::query()->where('id', (int) $identifier)->exists()) {
            return 'class';
        }

        if (Room::query()->where('name', 'like', "%{$identifier}%")->exists()) {
            return 'room';
        }

        if (Faculty::query()->where(function ($q) use ($identifier) {
            $q->where('faculty_id_number', $identifier)
                ->orWhereRaw("TRIM(CONCAT_WS(' ', first_name, last_name)) LIKE ?", ["%{$identifier}%"]);
        })->exists()) {
            return 'faculty';
        }

        if (Student::query()->where(function ($q) use ($identifier) {
            $q->where('student_id', $identifier)
                ->orWhereRaw("TRIM(CONCAT_WS(' ', first_name, last_name)) LIKE ?", ["%{$identifier}%"]);
        })->exists()) {
            return 'student';
        }

        if (Classes::query()->where(function ($q) use ($identifier, $clean) {
            $q->where('subject_code', 'like', "%{$identifier}%")
                ->orWhere('section', 'like', "%{$identifier}%")
                ->orWhereRaw("LOWER(CONCAT_WS(' ', subject_code, section)) LIKE LOWER(?)", ["%{$clean}%"]);
        })->exists()) {
            return 'class';
        }

        return 'room';
    }

    /**
     * Query Room schedules and optionally calculate open/available slots.
     */
    private function queryRoomSchedule(
        ?string $identifier,
        ?string $dayOfWeek,
        string $schoolYear,
        int $semester,
        bool $checkAvailability,
        int $limit
    ): array {
        $roomsQuery = Room::query();

        if (filled($identifier)) {
            $cleanIdentifier = str_ireplace(['room', 'rm', 'rm.', 'room:'], '', $identifier);
            $cleanIdentifier = mb_trim($cleanIdentifier);

            $roomsQuery->where(function ($q) use ($identifier, $cleanIdentifier) {
                $q->where('name', 'like', "%{$identifier}%");
                if (filled($cleanIdentifier) && $cleanIdentifier !== $identifier) {
                    $q->orWhere('name', 'like', "%{$cleanIdentifier}%");
                }
                if (is_numeric($identifier)) {
                    $q->orWhere('id', (int) $identifier);
                }
            });
        }

        $rooms = $roomsQuery->limit($limit)->get();

        if ($rooms->isEmpty()) {
            return [
                'type' => 'room',
                'query' => $identifier,
                'found' => false,
                'message' => "No classroom matching '{$identifier}' was found.",
            ];
        }

        $results = [];

        foreach ($rooms as $room) {
            $schedulesQuery = Schedule::query()
                ->where('delivery_mode', Classes::DELIVERY_FACE_TO_FACE)
                ->where('room_id', $room->id)
                ->whereHas('class', function (Builder $q) use ($schoolYear, $semester) {
                    $q->forAcademicPeriod($schoolYear, $semester);
                })
                ->with(['class.faculty', 'class.subject', 'class.class_enrollments']);

            if (filled($dayOfWeek)) {
                $schedulesQuery->where('day_of_week', $dayOfWeek);
            }

            $schedules = $schedulesQuery->get()->sortBy(function (Schedule $s) {
                $order = ['Monday' => 1, 'Tuesday' => 2, 'Wednesday' => 3, 'Thursday' => 4, 'Friday' => 5, 'Saturday' => 6, 'Sunday' => 7];
                $dayOrder = $order[$s->day_of_week] ?? 8;

                return $dayOrder * 10000 + (int) str_replace(':', '', (string) ($s->start_time?->format('Hi') ?? '0000'));
            })->values();

            $bookedSlots = $schedules->map(fn (Schedule $s): array => [
                'schedule_id' => $s->id,
                'day_of_week' => $s->day_of_week,
                'time_range' => "{$s->formatted_start_time} - {$s->formatted_end_time}",
                'start_time' => $s->formatted_start_time,
                'end_time' => $s->formatted_end_time,
                'subject_code' => $s->class?->subject_code ?? 'TBA',
                'subject_title' => $s->class?->subject?->title ?? $s->class?->subject_title ?? 'Class Section',
                'section' => $s->class?->section ?? 'N/A',
                'faculty' => $s->class?->faculty?->full_name ?? 'TBA',
                'enrolled_students' => $s->class?->class_enrollments?->count() ?? 0,
                'capacity' => $s->class?->maximum_slots ?? $room->capacity ?? 40,
            ])->all();

            $schedulingPolicy = \App\Support\ScheduleDelivery::policy();
            $operatingWindow = $this->resolveOperatingWindow($schedules, $dayOfWeek, $schedulingPolicy);
            $timezone = (string) config('app.timezone', 'UTC');

            $roomData = [
                'room_id' => $room->id,
                'name' => $room->name,
                'is_active' => (bool) $room->is_active,
                'booked_slots_count' => count($bookedSlots),
                'schedules' => $bookedSlots,
            ];

            if ($checkAvailability) {
                $computed = $this->calculateFreeWindows($schedules, $operatingWindow, (bool) $room->is_active);
                $notes = [];

                if (! $room->is_active) {
                    $notes[] = 'Room is inactive and not available for booking.';
                }
                if (! $operatingWindow['configured']) {
                    $notes[] = 'School operating hours are not explicitly configured; showing an assumed default window expanded to fit any recorded bookings.';
                }
                if (! $schedulingPolicy['check_room_conflicts']) {
                    $notes[] = 'Room conflict checking is currently disabled in scheduling settings.';
                }
                $notes[] = 'Only face-to-face class schedules are checked; non-class room reservations are not tracked in this installation, so availability is partial.';

                $roomData['availability_status'] = ! $room->is_active ? 'inactive' : 'partial';
                $roomData['available_windows'] = $computed['formatted'];
                $roomData['available_intervals'] = $computed['intervals'];
                $roomData['operating_hours'] = [
                    'start' => $operatingWindow['start'],
                    'end' => $operatingWindow['end'],
                    'configured' => $operatingWindow['configured'],
                    'source' => $operatingWindow['source'],
                ];
                $roomData['days_checked'] = $operatingWindow['days'];
                $roomData['excluded_days'] = $operatingWindow['excluded_days'];
                $roomData['booking_sources_checked'] = ['class_schedules (delivery_mode=face_to_face)'];
                $roomData['booking_sources_not_tracked'] = ['non_class_reservations'];
                $roomData['availability_notes'] = $notes;
            }

            $results[] = $roomData;
        }

        return [
            'type' => 'room',
            'academic_period' => "SY {$schoolYear} - Semester {$semester}",
            'timezone' => (string) config('app.timezone', 'UTC'),
            'day_filter' => $dayOfWeek ?? 'All Applicable Days',
            'count' => count($results),
            'rooms' => $results,
        ];
    }

    /**
     * Query Student schedule including timetable conflicts.
     */
    private function queryStudentSchedule(?string $identifier, string $schoolYear, int $semester): array
    {
        if (blank($identifier)) {
            return [
                'type' => 'student',
                'found' => false,
                'message' => 'Please provide a student name, student number, or student ID.',
            ];
        }

        $schoolId = app(TenantContext::class)->getCurrentSchoolId();
        $studentQuery = Student::query();

        if ($schoolId !== null) {
            $studentQuery->where(function (Builder $scope) use ($schoolId): void {
                $scope->where('school_id', $schoolId)
                    ->orWhere(function (Builder $legacy) use ($schoolId): void {
                        $legacy->whereNull('school_id')
                            ->where('institution_id', $schoolId);
                    });
            });
        }

        $studentQuery->where(function (Builder $query) use ($identifier): void {
            if (is_numeric($identifier)) {
                $query->where('id', (int) $identifier)
                    ->orWhere('student_id', $identifier);
            } else {
                $term = '%'.addcslashes($identifier, '%_\\').'%';
                $query->where('student_id', 'like', $term)
                    ->orWhere('email', 'like', $term)
                    ->orWhere('first_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term)
                    ->orWhereRaw("TRIM(CONCAT_WS(' ', first_name, middle_name, last_name, suffix)) LIKE ?", [$term]);
            }
        });

        $student = $studentQuery->first();

        if (! $student instanceof Student) {
            return [
                'type' => 'student',
                'query' => $identifier,
                'found' => false,
                'message' => "Student '{$identifier}' was not found in records.",
            ];
        }

        $scheduleData = $this->studentScheduleService->build($student, $schoolYear, $semester);

        return [
            'type' => 'student',
            'student' => [
                'id' => $student->id,
                'student_number' => (string) $student->student_id,
                'name' => $student->full_name,
                'email' => $student->email,
                'program' => $student->Course?->code ?? $student->student_type,
                'year_level' => $student->academic_year,
                'status' => $student->status,
            ],
            'academic_period' => "SY {$schoolYear} - Semester {$semester}",
            'enrolled_classes_count' => count($scheduleData['classes']),
            'has_conflicts' => ! empty($scheduleData['conflicts']),
            'conflicts_count' => count($scheduleData['conflicts']),
            'conflicts' => $scheduleData['conflicts'],
            'classes' => $scheduleData['classes'],
        ];
    }

    /**
     * Query Faculty teacher schedules.
     */
    private function queryFacultySchedule(
        ?string $identifier,
        ?string $dayOfWeek,
        string $schoolYear,
        int $semester,
        int $limit
    ): array {
        $facultyQuery = Faculty::query()->with([
            'classes' => fn ($q) => $q->forAcademicPeriod($schoolYear, $semester)->with(['schedules.room', 'room', 'subject', 'class_enrollments']),
        ]);

        if (filled($identifier)) {
            $cleanName = str_ireplace(['prof.', 'prof', 'dr.', 'dr', 'teacher', 'instructor', 'engr.', 'engr'], '', $identifier);
            $cleanName = mb_trim($cleanName);

            $facultyQuery->where(function ($q) use ($identifier, $cleanName) {
                $q->where('faculty_id_number', 'like', "%{$identifier}%")
                    ->orWhere('email', 'like', "%{$identifier}%")
                    ->orWhere('first_name', 'like', "%{$identifier}%")
                    ->orWhere('last_name', 'like', "%{$identifier}%")
                    ->orWhereRaw("TRIM(CONCAT_WS(' ', first_name, last_name)) LIKE ?", ["%{$identifier}%"]);

                if (filled($cleanName) && $cleanName !== $identifier) {
                    $q->orWhereRaw("TRIM(CONCAT_WS(' ', first_name, last_name)) LIKE ?", ["%{$cleanName}%"]);
                }
            });
        }

        $facultyMembers = $facultyQuery->limit($limit)->get();

        if ($facultyMembers->isEmpty()) {
            return [
                'type' => 'faculty',
                'query' => $identifier,
                'found' => false,
                'message' => "No faculty or instructor matching '{$identifier}' was found.",
            ];
        }

        $results = [];

        foreach ($facultyMembers as $faculty) {
            $classes = $faculty->classes;
            $allSchedules = [];

            foreach ($classes as $class) {
                foreach ($class->schedules as $sched) {
                    if (filled($dayOfWeek) && mb_strtolower((string) $sched->day_of_week) !== mb_strtolower($dayOfWeek)) {
                        continue;
                    }

                    $allSchedules[] = [
                        'schedule_id' => $sched->id,
                        'day_of_week' => $sched->day_of_week,
                        'time_range' => "{$sched->formatted_start_time} - {$sched->formatted_end_time}",
                        'start_time' => $sched->formatted_start_time,
                        'end_time' => $sched->formatted_end_time,
                        'subject_code' => $class->subject_code,
                        'subject_title' => $class->subject?->title ?? $class->subject_title ?? 'Class',
                        'section' => $class->section,
                        'room' => $sched->room?->name ?? $class->room?->name ?? 'TBA',
                        'enrolled_students' => $class->class_enrollments?->count() ?? 0,
                    ];
                }
            }

            usort($allSchedules, function ($a, $b) {
                $order = ['Monday' => 1, 'Tuesday' => 2, 'Wednesday' => 3, 'Thursday' => 4, 'Friday' => 5, 'Saturday' => 6, 'Sunday' => 7];
                $dayA = $order[$a['day_of_week']] ?? 8;
                $dayB = $order[$b['day_of_week']] ?? 8;

                return $dayA <=> $dayB ?: strcmp((string) $a['start_time'], (string) $b['start_time']);
            });

            $results[] = [
                'faculty_id' => $faculty->id,
                'faculty_id_number' => $faculty->faculty_id_number,
                'name' => $faculty->full_name,
                'email' => $faculty->email,
                'department' => $faculty->department,
                'total_assigned_classes' => $classes->count(),
                'weekly_schedules_count' => count($allSchedules),
                'schedules' => $allSchedules,
            ];
        }

        return [
            'type' => 'faculty',
            'academic_period' => "SY {$schoolYear} - Semester {$semester}",
            'day_filter' => $dayOfWeek ?? 'All Days',
            'count' => count($results),
            'faculty' => $results,
        ];
    }

    /**
     * Query Classes and sections by code or section.
     */
    private function queryClassSchedule(
        ?string $identifier,
        ?string $dayOfWeek,
        string $schoolYear,
        int $semester,
        int $limit,
        ?int $classId = null,
        ?string $subjectCode = null,
        ?string $section = null,
    ): array {
        $buildQuery = function (bool $withPeriod) use ($identifier, $classId, $subjectCode, $section, $schoolYear, $semester): Builder {
            $query = Classes::query()
                ->with(['faculty', 'room', 'schedules.room', 'class_enrollments', 'subject']);

            if ($withPeriod) {
                $query->forAcademicPeriod($schoolYear, $semester);
            }

            if ($classId) {
                return $query->where('id', $classId);
            }

            if (filled($subjectCode) && filled($section)) {
                return $query->where(function (Builder $q) use ($subjectCode, $section): void {
                    $q->where('subject_code', 'like', "%{$subjectCode}%")
                        ->where('section', 'like', "%{$section}%");
                });
            }

            if (filled($subjectCode)) {
                return $query->where('subject_code', 'like', "%{$subjectCode}%");
            }

            if (filled($section) && blank($identifier)) {
                return $query->where('section', 'like', "%{$section}%");
            }

            if (filled($identifier)) {
                $clean = mb_trim(preg_replace('/\s+/', ' ', str_ireplace(['section', 'sec.', 'sec', 'class', 'class:'], '', (string) $identifier)));

                return $query->where(function (Builder $q) use ($identifier, $clean): void {
                    if (is_numeric($identifier)) {
                        $q->orWhere('id', (int) $identifier);
                    }

                    $q->orWhere('subject_code', 'like', "%{$identifier}%")
                        ->orWhere('section', 'like', "%{$identifier}%")
                        ->orWhereRaw("LOWER(CONCAT_WS(' ', subject_code, section)) LIKE LOWER(?)", ["%{$clean}%"])
                        ->orWhereRaw("LOWER(REPLACE(CONCAT_WS(' ', subject_code, section), '-', ' ')) LIKE LOWER(?)", ['%'.str_replace('-', ' ', $clean).'%'])
                        ->orWhereHas('subject', function (Builder $sq) use ($identifier, $clean): void {
                            $sq->where('title', 'like', "%{$identifier}%")
                                ->orWhere('code', 'like', "%{$identifier}%")
                                ->orWhere('title', 'like', "%{$clean}%");
                        });

                    $parts = explode(' ', $clean);
                    if (count($parts) >= 2) {
                        $last = array_pop($parts);
                        $first = implode(' ', $parts);
                        $q->orWhere(function (Builder $sub) use ($first, $last): void {
                            $sub->where('subject_code', 'like', "%{$first}%")
                                ->where('section', 'like', "%{$last}%");
                        });
                        $q->orWhere(function (Builder $sub) use ($first, $last): void {
                            $firstClean = str_replace(['-', ' '], '', $first);
                            $sub->whereRaw("REPLACE(REPLACE(subject_code, '-', ''), ' ', '') LIKE ?", ["%{$firstClean}%"])
                                ->where('section', 'like', "%{$last}%");
                        });
                    }
                });
            }

            return $query;
        };

        $classesQuery = $buildQuery(true);
        $classes = $classesQuery->limit($limit)->get();

        // Fallback: If no records match in the requested period, search across all periods
        if ($classes->isEmpty()) {
            $classes = $buildQuery(false)->limit($limit)->get();
        }

        $mappedClasses = $classes->map(function (Classes $class) use ($dayOfWeek): array {
            $schedules = $class->schedules;
            if ($schedules->isEmpty() && $class->schedule_id) {
                $singleSchedule = Schedule::find($class->schedule_id);
                if ($singleSchedule instanceof Schedule) {
                    $schedules = collect([$singleSchedule]);
                }
            }

            $mappedSchedules = $schedules->when(filled($dayOfWeek), function ($collection) use ($dayOfWeek) {
                return $collection->filter(fn ($s) => mb_strtolower((string) $s->day_of_week) === mb_strtolower((string) $dayOfWeek));
            })->map(fn (Schedule $s): array => [
                'id' => $s->id,
                'day_of_week' => $s->day_of_week,
                'time_range' => "{$s->formatted_start_time} - {$s->formatted_end_time}",
                'start_time' => $s->formatted_start_time,
                'end_time' => $s->formatted_end_time,
                'room' => $s->room?->name ?? $class->room?->name ?? 'TBA',
            ])->values()->all();

            return [
                'class_id' => $class->id,
                'subject_code' => $class->subject_code,
                'subject_title' => $class->subject?->title ?? $class->subject_title ?? 'Class',
                'section' => $class->section,
                'school_year' => $class->school_year,
                'semester' => $class->semester,
                'faculty' => $class->faculty?->full_name ?? 'TBA',
                'room' => $class->room?->name ?? 'TBA',
                'enrolled' => $class->class_enrollments->count(),
                'max_slots' => $class->maximum_slots,
                'has_schedules' => ! empty($mappedSchedules),
                'schedules_count' => count($mappedSchedules),
                'schedules' => $mappedSchedules,
            ];
        })->values()->all();

        return [
            'type' => 'class',
            'academic_period' => "SY {$schoolYear} - Semester {$semester}",
            'count' => count($mappedClasses),
            'classes' => $mappedClasses,
        ];
    }

    private function queryMultiTargetSchedule(
        ?string $identifier,
        ?string $dayOfWeek,
        string $schoolYear,
        int $semester,
        int $limit
    ): array {
        return [
            'type' => 'multi',
            'rooms' => $this->queryRoomSchedule($identifier, $dayOfWeek, $schoolYear, $semester, false, 5),
            'faculty' => $this->queryFacultySchedule($identifier, $dayOfWeek, $schoolYear, $semester, 5),
            'classes' => $this->queryClassSchedule($identifier, $dayOfWeek, $schoolYear, $semester, 5),
        ];
    }

    /**
     * Resolve applicable days and operating hours for room availability checks.
     *
     * @param  \Illuminate\Support\Collection<int, Schedule>  $schedules
     * @param  array<string, mixed>  $schedulingPolicy
     * @return array{start: string, end: string, start_minutes: int, end_minutes: int, configured: bool, source: string, days: list<string>, excluded_days: list<string>}
     */
    private function resolveOperatingWindow($schedules, ?string $dayOfWeek, array $schedulingPolicy): array
    {
        $savedConfig = data_get($this->settings->getGlobalSettingsModel()?->more_configs, 'scheduling', []);
        $savedStart = is_array($savedConfig) ? $this->parseTimeMinutes($savedConfig['operating_hours_start'] ?? null) : null;
        $savedEnd = is_array($savedConfig) ? $this->parseTimeMinutes($savedConfig['operating_hours_end'] ?? null) : null;

        if ($savedStart !== null && $savedEnd !== null && $savedStart < $savedEnd) {
            $configured = true;
            $source = 'school_scheduling_settings';
            $startMinutes = $savedStart;
            $endMinutes = $savedEnd;
        } else {
            $configured = false;
            $source = 'assumed_default_window_not_configured';
            $startMinutes = 7 * 60;
            $endMinutes = 20 * 60;

            foreach ($schedules as $schedule) {
                $bookingStart = $this->parseTimeMinutes($schedule->start_time?->format('H:i'));
                $bookingEnd = $this->parseTimeMinutes($schedule->end_time?->format('H:i'));
                if ($bookingStart !== null && $bookingStart < $startMinutes) {
                    $startMinutes = $bookingStart;
                }
                if ($bookingEnd !== null && $bookingEnd > $endMinutes) {
                    $endMinutes = $bookingEnd;
                }
            }
        }

        if ($dayOfWeek !== null) {
            $days = [$dayOfWeek];
            $excludedDays = [];
        } else {
            $allowedDays = \App\Support\ScheduleDelivery::allowedDays($schedulingPolicy);
            $bookedDays = $schedules
                ->pluck('day_of_week')
                ->filter(fn (mixed $day): bool => is_string($day) && mb_trim($day) !== '')
                ->map(fn (string $day): string => mb_convert_case(mb_trim($day), MB_CASE_TITLE))
                ->unique()
                ->values()
                ->all();

            $days = array_values(array_filter(
                \App\Support\ScheduleDelivery::ALL_DAYS,
                fn (string $day): bool => in_array($day, $allowedDays, true) || in_array($day, $bookedDays, true),
            ));
            $excludedDays = array_values(array_diff(\App\Support\ScheduleDelivery::ALL_DAYS, $days));
        }

        return [
            'start' => $this->formatMinutes24($startMinutes),
            'end' => $this->formatMinutes24($endMinutes),
            'start_minutes' => $startMinutes,
            'end_minutes' => $endMinutes,
            'configured' => $configured,
            'source' => $source,
            'days' => $days,
            'excluded_days' => $excludedDays,
        ];
    }

    /**
     * Compute real open windows for classroom schedules by subtracting merged booked intervals.
     *
     * @param  \Illuminate\Support\Collection<int, Schedule>  $schedules
     * @param  array{start: string, end: string, start_minutes: int, end_minutes: int, configured: bool, source: string, days: list<string>, excluded_days: list<string>}  $operatingWindow
     * @return array{formatted: array<string, list<string>>, intervals: array<string, list<array{start: string, end: string}>>}
     */
    private function calculateFreeWindows($schedules, array $operatingWindow, bool $isActive): array
    {
        $formatted = [];
        $intervals = [];

        foreach ($operatingWindow['days'] as $day) {
            if (! $isActive) {
                $formatted[$day] = [];
                $intervals[$day] = [];

                continue;
            }

            $bookedRanges = $schedules
                ->filter(fn (Schedule $s): bool => mb_strtolower((string) $s->day_of_week) === mb_strtolower($day))
                ->map(function (Schedule $s): ?array {
                    $start = $this->parseTimeMinutes($s->start_time?->format('H:i'));
                    $end = $this->parseTimeMinutes($s->end_time?->format('H:i'));

                    return ($start !== null && $end !== null && $start < $end) ? [$start, $end] : null;
                })
                ->filter()
                ->sortBy(fn (array $range): int => $range[0])
                ->values()
                ->all();

            // Merge overlapping and adjacent intervals.
            $merged = [];
            foreach ($bookedRanges as [$start, $end]) {
                if ($merged === [] || $start > $merged[count($merged) - 1][1]) {
                    $merged[] = [$start, $end];
                } else {
                    $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $end);
                }
            }

            $cursor = $operatingWindow['start_minutes'];
            $limit = $operatingWindow['end_minutes'];
            $dayFormatted = [];
            $dayIntervals = [];

            foreach ($merged as [$start, $end]) {
                if ($end <= $cursor) {
                    continue;
                }
                if ($start >= $limit) {
                    break;
                }
                if ($start > $cursor) {
                    $dayFormatted[] = $this->formatMinutes12($cursor).' - '.$this->formatMinutes12($start);
                    $dayIntervals[] = [
                        'start' => $this->formatMinutes24($cursor),
                        'end' => $this->formatMinutes24($start),
                    ];
                }
                $cursor = max($cursor, $end);
            }

            if ($cursor < $limit) {
                $dayFormatted[] = $this->formatMinutes12($cursor).' - '.$this->formatMinutes12($limit);
                $dayIntervals[] = [
                    'start' => $this->formatMinutes24($cursor),
                    'end' => $this->formatMinutes24($limit),
                ];
            }

            $formatted[$day] = $dayFormatted;
            $intervals[$day] = $dayIntervals;
        }

        return [
            'formatted' => $formatted,
            'intervals' => $intervals,
        ];
    }

    private function parseTimeMinutes(mixed $value): ?int
    {
        if (! is_string($value) || ! preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', mb_trim($value), $matches)) {
            return null;
        }

        $hours = (int) $matches[1];
        $minutes = (int) $matches[2];
        if ($hours < 0 || $hours > 24 || $minutes < 0 || $minutes > 59 || ($hours === 24 && $minutes > 0)) {
            return null;
        }

        return ($hours * 60) + $minutes;
    }

    private function formatMinutes24(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    private function formatMinutes12(int $minutes): string
    {
        $hours24 = intdiv($minutes, 60);
        $mins = $minutes % 60;
        $period = $hours24 >= 12 && $hours24 < 24 ? 'PM' : 'AM';
        $hours12 = $hours24 % 12;
        if ($hours12 === 0) {
            $hours12 = 12;
        }

        return sprintf('%02d:%02d %s', $hours12, $mins, $period);
    }
}
