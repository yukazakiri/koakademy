<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Faculty;

use App\Http\Controllers\Controller;
use App\Models\ClassAttendanceSession;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\Schedule;
use App\Models\User;
use App\Services\GradeEvaluationService;
use App\Services\GradingSystemService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class FacultyController extends Controller
{
    /**
     * GET /api/faculty/profile
     *
     * Returns the authenticated faculty member's profile details.
     */
    public function profile(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isFaculty(), 403);

        $faculty = $this->getAuthenticatedFaculty($request);

        if (! $faculty instanceof Faculty) {
            return response()->json([
                'error' => true,
                'message' => 'Faculty record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        return response()->json([
            'data' => [
                'id' => $faculty->id,
                'faculty_id_number' => $faculty->faculty_id_number,
                'first_name' => $faculty->first_name,
                'last_name' => $faculty->last_name,
                'middle_name' => $faculty->middle_name,
                'full_name' => $faculty->full_name,
                'email' => $faculty->email,
                'phone_number' => $faculty->phone_number,
                'department' => $faculty->department,
                'office_hours' => $faculty->office_hours,
                'biography' => $faculty->biography,
                'education' => $faculty->education,
                'photo_url' => $faculty->photo_url,
                'status' => $faculty->status,
                'gender' => $faculty->gender,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role?->value,
                    'avatar_url' => $user->avatar_url,
                ],
            ],
        ]);
    }

    /**
     * PUT /api/faculty/profile
     *
     * Updates the authenticated faculty member's profile.
     */
    public function updateProfile(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isFaculty(), 403);

        $faculty = $this->getAuthenticatedFaculty($request);

        if (! $faculty instanceof Faculty) {
            return response()->json([
                'error' => true,
                'message' => 'Faculty record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'phone_number' => ['nullable', 'string', 'max:20'],
            'biography' => ['nullable', 'string', 'max:2000'],
            'office_hours' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => true,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $faculty->fill($validator->validated());
        $faculty->save();

        return response()->json([
            'message' => 'Profile updated successfully.',
            'data' => [
                'id' => $faculty->id,
                'faculty_id_number' => $faculty->faculty_id_number,
                'full_name' => $faculty->full_name,
                'email' => $faculty->email,
                'phone_number' => $faculty->phone_number,
                'biography' => $faculty->biography,
                'office_hours' => $faculty->office_hours,
            ],
        ]);
    }

    /**
     * GET /api/faculty/classes
     *
     * Returns all classes assigned to the authenticated faculty member.
     */
    public function classes(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isFaculty(), 403);

        $faculty = $this->getAuthenticatedFaculty($request);

        if (! $faculty instanceof Faculty) {
            return response()->json([
                'error' => true,
                'message' => 'Faculty record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $query = Classes::query()
            ->where('faculty_id', $faculty->id)
            ->with([
                'Subject:id,code,title',
                'Room:id,name,class_code',
                'schedules' => function ($q): void {
                    $q->select('id', 'class_id', 'day_of_week', 'start_time', 'end_time', 'room_id', 'delivery_mode')
                        ->with('room:id,name,class_code')
                        ->orderBy('day_of_week')
                        ->orderBy('start_time');
                },
            ])
            ->withCount('class_enrollments');

        // Allow filtering by school_year and semester
        if ($request->filled('school_year')) {
            $query->where('school_year', $request->input('school_year'));
        }

        if ($request->filled('semester')) {
            $query->where('semester', (int) $request->input('semester'));
        }

        $classes = $query->orderBy('school_year', 'desc')->orderBy('semester', 'desc')->get();

        return response()->json([
            'data' => $classes->map(fn (Classes $class): array => [
                'id' => $class->id,
                'subject_code' => $class->subject_code,
                'subject_title' => $class->Subject?->title ?? $class->subject_code,
                'section' => $class->section,
                'academic_year' => $class->academic_year,
                'school_year' => $class->school_year,
                'semester' => $class->semester,
                'classification' => $class->classification,
                'maximum_slots' => $class->maximum_slots,
                'enrolled_count' => $class->class_enrollments_count,
                'room' => $class->Room ? [
                    'id' => $class->Room->id,
                    'name' => $class->Room->name,
                    'code' => $class->Room->class_code,
                ] : null,
                'schedules' => $class->schedules->map(fn ($schedule): array => [
                    'id' => $schedule->id,
                    'delivery_mode' => $schedule->delivery_mode,
                    'day_of_week' => $schedule->day_of_week,
                    'start_time' => $schedule->start_time?->format('H:i'),
                    'end_time' => $schedule->end_time?->format('H:i'),
                    'time_range' => $schedule->start_time && $schedule->end_time
                        ? $schedule->start_time->format('H:i').' - '.$schedule->end_time->format('H:i')
                        : null,
                    'room' => $schedule->room ? [
                        'id' => $schedule->room->id,
                        'name' => $schedule->room->name,
                        'code' => $schedule->room->class_code,
                    ] : null,
                ])->values()->toArray(),
            ])->values()->toArray(),
            'meta' => [
                'faculty_id' => $faculty->id,
                'faculty_name' => $faculty->full_name,
                'total_classes' => $classes->count(),
            ],
        ]);
    }

    /**
     * GET /api/faculty/classes/{classId}
     *
     * Returns detailed information about a specific class (must belong to the authenticated faculty).
     */
    public function classDetails(Request $request, int|string $classId): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isFaculty(), 403);

        $faculty = $this->getAuthenticatedFaculty($request);

        if (! $faculty instanceof Faculty) {
            return response()->json([
                'error' => true,
                'message' => 'Faculty record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $class = Classes::query()->find($classId);

        if (! $class) {
            return response()->json([
                'error' => true,
                'message' => 'Class not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        if ((string) $class->faculty_id !== (string) $faculty->id) {
            return response()->json([
                'error' => true,
                'message' => 'You are not authorized to access this class.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $class->load([
            'Subject:id,code,title',
            'Room:id,name,class_code',
            'schedules.room:id,name,class_code',
            'class_enrollments' => function ($q): void {
                $q->with('student:id,student_id,first_name,last_name,middle_name,email,course_id')
                    ->with('student.Course:id,code,title');
            },
        ]);
        $class->loadCount('class_enrollments');

        return response()->json([
            'data' => [
                'id' => $class->id,
                'subject_code' => $class->subject_code,
                'subject_title' => $class->Subject?->title ?? $class->subject_code,
                'section' => $class->section,
                'academic_year' => $class->academic_year,
                'school_year' => $class->school_year,
                'semester' => $class->semester,
                'classification' => $class->classification,
                'maximum_slots' => $class->maximum_slots,
                'enrolled_count' => $class->class_enrollments_count,
                'room' => $class->Room ? [
                    'id' => $class->Room->id,
                    'name' => $class->Room->name,
                    'code' => $class->Room->class_code,
                ] : null,
                'schedules' => $class->schedules->map(fn ($schedule): array => [
                    'id' => $schedule->id,
                    'delivery_mode' => $schedule->delivery_mode,
                    'day_of_week' => $schedule->day_of_week,
                    'start_time' => $schedule->start_time?->format('H:i'),
                    'end_time' => $schedule->end_time?->format('H:i'),
                    'time_range' => $schedule->start_time && $schedule->end_time
                        ? $schedule->start_time->format('H:i').' - '.$schedule->end_time->format('H:i')
                        : null,
                    'room' => $schedule->room ? [
                        'id' => $schedule->room->id,
                        'name' => $schedule->room->name,
                        'code' => $schedule->room->class_code,
                    ] : null,
                ])->values()->toArray(),
                'students' => $class->class_enrollments->map(fn (ClassEnrollment $enrollment): array => [
                    'enrollment_id' => $enrollment->id,
                    'student_id' => $enrollment->student?->student_id,
                    'full_name' => $enrollment->student ? mb_trim("{$enrollment->student->last_name}, {$enrollment->student->first_name} {$enrollment->student->middle_name}") : null,
                    'email' => $enrollment->student?->email,
                    'course' => $enrollment->student?->Course ? [
                        'code' => $enrollment->student->Course->code,
                        'title' => $enrollment->student->Course->title,
                    ] : null,
                    'grades' => [
                        'prelim' => $enrollment->prelim_grade,
                        'midterm' => $enrollment->midterm_grade,
                        'finals' => $enrollment->finals_grade,
                        'total_average' => $enrollment->total_average,
                        'is_finalized' => $enrollment->is_grades_finalized,
                    ],
                ])->values()->toArray(),
            ],
        ]);
    }

    /**
     * GET /api/faculty/schedules
     *
     * Returns all schedules grouped by day for the authenticated faculty member.
     */
    public function schedules(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isFaculty(), 403);

        $faculty = $this->getAuthenticatedFaculty($request);

        if (! $faculty instanceof Faculty) {
            return response()->json([
                'error' => true,
                'message' => 'Faculty record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $query = Classes::query()
            ->where('faculty_id', $faculty->id)
            ->with([
                'Subject:id,code,title',
                'Room:id,name,class_code',
                'schedules' => function ($q): void {
                    $q->select('id', 'class_id', 'day_of_week', 'start_time', 'end_time', 'room_id', 'delivery_mode')
                        ->with('room:id,name,class_code')
                        ->orderBy('day_of_week')
                        ->orderBy('start_time');
                },
            ]);

        if ($request->filled('school_year')) {
            $query->where('school_year', $request->input('school_year'));
        }

        if ($request->filled('semester')) {
            $query->where('semester', (int) $request->input('semester'));
        }

        $classes = $query->get();

        // Organize by day
        $daysOfWeek = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $organized = [];

        foreach ($daysOfWeek as $day) {
            $dayClasses = [];

            foreach ($classes as $class) {
                $daySchedules = $class->schedules->where('day_of_week', $day);

                foreach ($daySchedules as $schedule) {
                    $dayClasses[] = [
                        'class_id' => $class->id,
                        'section' => $class->section,
                        'subject_code' => $class->subject_code,
                        'subject_title' => $class->Subject?->title ?? $class->subject_code,
                        'school_year' => $class->school_year,
                        'semester' => $class->semester,
                        'schedule' => [
                            'id' => $schedule->id,
                            'delivery_mode' => $schedule->delivery_mode,
                            'start_time' => $schedule->start_time?->format('H:i'),
                            'end_time' => $schedule->end_time?->format('H:i'),
                            'time_range' => $schedule->start_time && $schedule->end_time
                                ? $schedule->start_time->format('H:i').' - '.$schedule->end_time->format('H:i')
                                : null,
                            'room' => $schedule->room ? [
                                'id' => $schedule->room->id,
                                'name' => $schedule->room->name,
                                'code' => $schedule->room->class_code,
                            ] : null,
                        ],
                    ];
                }
            }

            usort($dayClasses, fn (array $a, array $b): int => strcmp($a['schedule']['start_time'] ?? '', $b['schedule']['start_time'] ?? ''));
            $organized[mb_strtolower($day)] = $dayClasses;
        }

        return response()->json([
            'data' => [
                'faculty' => [
                    'id' => $faculty->id,
                    'faculty_id_number' => $faculty->faculty_id_number,
                    'full_name' => $faculty->full_name,
                ],
                'organized_schedules' => $organized,
                'total_classes' => $classes->count(),
                'total_scheduled_classes' => $classes->filter(fn ($c) => $c->schedules->isNotEmpty())->count(),
            ],
        ]);
    }

    /**
     * GET /api/faculty/students
     *
     * Returns all unique students enrolled across all of the faculty member's classes.
     */
    public function students(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isFaculty(), 403);

        $faculty = $this->getAuthenticatedFaculty($request);

        if (! $faculty instanceof Faculty) {
            return response()->json([
                'error' => true,
                'message' => 'Faculty record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $classIds = Classes::query()
            ->where('faculty_id', $faculty->id)
            ->pluck('id');

        if ($classIds->isEmpty()) {
            return response()->json([
                'data' => [],
                'meta' => ['total_students' => 0, 'total_classes' => 0],
            ]);
        }

        $enrollments = ClassEnrollment::query()
            ->whereIn('class_id', $classIds)
            ->with([
                'student:id,student_id,first_name,last_name,middle_name,email,course_id',
                'student.Course:id,code,title',
                'class:id,subject_code,section,school_year,semester',
            ])
            ->when($request->filled('filter.search'), function ($q) use ($request): void {
                $search = $request->input('filter.search');
                $q->whereHas('student', function ($sq) use ($search): void {
                    $sq->whereLike('first_name', "%{$search}%")
                        ->orWhereLike('last_name', "%{$search}%")
                        ->orWhereLike('email', "%{$search}%");
                });
            })
            ->get();

        // Group by student, collect their class enrollments
        $studentMap = [];
        foreach ($enrollments as $enrollment) {
            if (! $enrollment->student) {
                continue;
            }
            $sid = $enrollment->student->id;
            if (! isset($studentMap[$sid])) {
                $studentMap[$sid] = [
                    'id' => $enrollment->student->id,
                    'student_id' => $enrollment->student->student_id,
                    'full_name' => mb_trim("{$enrollment->student->last_name}, {$enrollment->student->first_name} {$enrollment->student->middle_name}"),
                    'first_name' => $enrollment->student->first_name,
                    'last_name' => $enrollment->student->last_name,
                    'email' => $enrollment->student->email,
                    'course' => $enrollment->student->Course ? [
                        'code' => $enrollment->student->Course->code,
                        'title' => $enrollment->student->Course->title,
                    ] : null,
                    'enrolled_classes' => [],
                ];
            }
            $studentMap[$sid]['enrolled_classes'][] = [
                'class_id' => $enrollment->class_id,
                'subject_code' => $enrollment->class?->subject_code,
                'section' => $enrollment->class?->section,
                'school_year' => $enrollment->class?->school_year,
                'semester' => $enrollment->class?->semester,
                'grades' => [
                    'prelim' => $enrollment->prelim_grade,
                    'midterm' => $enrollment->midterm_grade,
                    'finals' => $enrollment->finals_grade,
                    'total_average' => $enrollment->total_average,
                    'is_finalized' => $enrollment->is_grades_finalized,
                ],
            ];
        }

        $students = array_values($studentMap);

        return response()->json([
            'data' => $students,
            'meta' => [
                'total_students' => count($students),
                'total_classes' => $classIds->count(),
            ],
        ]);
    }

    /**
     * GET /api/faculty/classes/{classId}/students
     *
     * Returns all students enrolled in a specific class.
     */
    public function classStudents(Request $request, int|string $classId): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isFaculty(), 403);

        $faculty = $this->getAuthenticatedFaculty($request);

        if (! $faculty instanceof Faculty) {
            return response()->json([
                'error' => true,
                'message' => 'Faculty record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $class = Classes::query()->find($classId);

        if (! $class) {
            return response()->json([
                'error' => true,
                'message' => 'Class not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        if ((string) $class->faculty_id !== (string) $faculty->id) {
            return response()->json([
                'error' => true,
                'message' => 'You are not authorized to access this class.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $enrollments = ClassEnrollment::query()
            ->where('class_id', $classId)
            ->with([
                'student:id,student_id,first_name,last_name,middle_name,email,course_id,year_level',
                'student.Course:id,code,title',
            ])
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $enrollments->map(fn (ClassEnrollment $enrollment): array => [
                'enrollment_id' => $enrollment->id,
                'student_id' => $enrollment->student?->student_id,
                'full_name' => $enrollment->student
                    ? mb_trim("{$enrollment->student->last_name}, {$enrollment->student->first_name} {$enrollment->student->middle_name}")
                    : null,
                'first_name' => $enrollment->student?->first_name,
                'last_name' => $enrollment->student?->last_name,
                'email' => $enrollment->student?->email,
                'year_level' => $enrollment->student?->year_level ?? null,
                'course' => $enrollment->student?->Course ? [
                    'code' => $enrollment->student->Course->code,
                    'title' => $enrollment->student->Course->title,
                ] : null,
                'grades' => [
                    'prelim' => $enrollment->prelim_grade,
                    'midterm' => $enrollment->midterm_grade,
                    'finals' => $enrollment->finals_grade,
                    'total_average' => $enrollment->total_average,
                    'is_finalized' => $enrollment->is_grades_finalized,
                ],
            ])->values()->toArray(),
            'meta' => [
                'class_id' => $class->id,
                'subject_code' => $class->subject_code,
                'section' => $class->section,
                'total_enrolled' => $enrollments->count(),
            ],
        ]);
    }

    /**
     * GET /api/faculty/classes/{classId}/attendance/sessions
     *
     * Returns all attendance sessions for a specific class.
     */
    public function attendanceSessions(Request $request, int|string $classId): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isFaculty(), 403);

        $faculty = $this->getAuthenticatedFaculty($request);

        if (! $faculty instanceof Faculty) {
            return response()->json([
                'error' => true,
                'message' => 'Faculty record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $class = Classes::query()->find($classId);

        if (! $class) {
            return response()->json([
                'error' => true,
                'message' => 'Class not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        if ((string) $class->faculty_id !== (string) $faculty->id) {
            return response()->json([
                'error' => true,
                'message' => 'You are not authorized to access this class.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $sessions = ClassAttendanceSession::query()
            ->where('class_id', $class->id)
            ->with([
                'schedule' => function ($query) use ($class): void {
                    $query->where('class_id', $class->id)
                        ->with('room');
                },
            ])
            ->orderByDesc('session_date')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $sessions->map(fn (ClassAttendanceSession $session): array => [
                'id' => $session->id,
                'session_date' => $session->session_date?->toDateString(),
                'starts_at' => $session->starts_at?->format('H:i'),
                'ends_at' => $session->ends_at?->format('H:i'),
                'topic' => $session->topic,
                'notes' => $session->notes,
                'is_locked' => $session->is_locked,
                'locked_at' => $session->locked_at?->toIso8601String(),
                'is_no_meeting' => $session->is_no_meeting,
                'no_meeting_reason' => $session->no_meeting_reason,
                'summary' => $session->summary,
                'schedule' => $session->schedule ? [
                    'id' => $session->schedule->id,
                    'day_of_week' => $session->schedule->day_of_week,
                    'start_time' => $session->schedule->start_time?->format('H:i'),
                    'end_time' => $session->schedule->end_time?->format('H:i'),
                    'room' => $session->schedule->room ? [
                        'name' => $session->schedule->room->name,
                        'code' => $session->schedule->room->class_code,
                    ] : null,
                ] : null,
            ])->values()->toArray(),
            'meta' => [
                'class_id' => $class->id,
                'total_sessions' => $sessions->count(),
            ],
        ]);
    }

    /**
     * POST /api/faculty/classes/{classId}/attendance/sessions
     *
     * Creates a new attendance session for a specific class.
     */
    public function storeAttendanceSession(Request $request, int|string $classId): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isFaculty(), 403);

        $faculty = $this->getAuthenticatedFaculty($request);

        if (! $faculty instanceof Faculty) {
            return response()->json([
                'error' => true,
                'message' => 'Faculty record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $class = Classes::query()->find($classId);

        if (! $class) {
            return response()->json([
                'error' => true,
                'message' => 'Class not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        if ((string) $class->faculty_id !== (string) $faculty->id) {
            return response()->json([
                'error' => true,
                'message' => 'You are not authorized to access this class.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'session_date' => ['required', 'date'],
            'starts_at' => ['nullable', 'date_format:H:i'],
            'ends_at' => ['nullable', 'date_format:H:i'],
            'schedule_id' => ['nullable', 'integer'],
            'topic' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_no_meeting' => ['boolean'],
            'no_meeting_reason' => ['nullable', 'string', 'max:500', 'required_if:is_no_meeting,true'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => true,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $data = $validator->validated();
        $sessionDate = Carbon::parse($data['session_date']);
        $schedule = null;

        if (array_key_exists('schedule_id', $data) && $data['schedule_id'] !== null) {
            $schedule = $class->schedules()->whereKey($data['schedule_id'])->first();

            if (! $schedule instanceof Schedule) {
                return response()->json([
                    'error' => true,
                    'message' => 'Validation failed.',
                    'errors' => [
                        'schedule_id' => ['The selected schedule is not part of this class.'],
                    ],
                    'code' => 'VALIDATION_ERROR',
                ], 422);
            }
        }

        $dateError = $this->validateAttendanceSessionDate($class, $schedule, $sessionDate);
        if ($dateError instanceof JsonResponse) {
            return $dateError;
        }

        $session = ClassAttendanceSession::create([
            'class_id' => $class->id,
            'schedule_id' => $schedule?->id,
            'session_date' => $sessionDate->toDateString(),
            'starts_at' => $data['starts_at'] ?? null,
            'ends_at' => $data['ends_at'] ?? null,
            'taken_by' => $faculty->id,
            'topic' => $data['topic'] ?? null,
            'notes' => $data['notes'] ?? null,
            'is_no_meeting' => (bool) ($data['is_no_meeting'] ?? false),
            'no_meeting_reason' => $data['no_meeting_reason'] ?? null,
        ]);

        return response()->json([
            'message' => 'Attendance session created successfully.',
            'data' => [
                'id' => $session->id,
                'class_id' => $session->class_id,
                'session_date' => $session->session_date?->toDateString(),
                'starts_at' => $session->starts_at?->format('H:i'),
                'ends_at' => $session->ends_at?->format('H:i'),
                'topic' => $session->topic,
                'is_no_meeting' => $session->is_no_meeting,
            ],
        ], 201);
    }

    /**
     * PUT /api/faculty/classes/{classId}/attendance/sessions/{sessionId}
     *
     * Updates an existing attendance session.
     */
    public function updateAttendanceSession(Request $request, int|string $classId, int|string $sessionId): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isFaculty(), 403);

        $faculty = $this->getAuthenticatedFaculty($request);

        if (! $faculty instanceof Faculty) {
            return response()->json([
                'error' => true,
                'message' => 'Faculty record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $class = Classes::query()->find($classId);

        if (! $class) {
            return response()->json([
                'error' => true,
                'message' => 'Class not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        if ((string) $class->faculty_id !== (string) $faculty->id) {
            return response()->json([
                'error' => true,
                'message' => 'You are not authorized to access this class.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $session = ClassAttendanceSession::query()->find($sessionId);

        if (! $session) {
            return response()->json([
                'error' => true,
                'message' => 'Attendance session not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        if ((int) $session->class_id !== (int) $classId) {
            return response()->json([
                'error' => true,
                'message' => 'Attendance session does not belong to this class.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        if ($session->is_locked) {
            return response()->json([
                'error' => true,
                'message' => 'This attendance session is locked and cannot be modified.',
                'code' => 'SESSION_LOCKED',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'session_date' => ['sometimes', 'date'],
            'starts_at' => ['nullable', 'date_format:H:i'],
            'ends_at' => ['nullable', 'date_format:H:i'],
            'topic' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_no_meeting' => ['boolean'],
            'no_meeting_reason' => ['nullable', 'string', 'max:500'],
            'is_locked' => ['boolean'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => true,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $data = $validator->validated();

        if (array_key_exists('session_date', $data)) {
            $sessionDate = Carbon::parse($data['session_date']);
            $schedule = $session->schedule_id !== null
                ? $class->schedules()->whereKey($session->schedule_id)->first()
                : null;

            $dateError = $this->validateAttendanceSessionDate($class, $schedule, $sessionDate);
            if ($dateError instanceof JsonResponse) {
                return $dateError;
            }

            $data['session_date'] = $sessionDate->toDateString();
        }

        $session->fill($data);
        if ($request->boolean('is_locked') && ! $session->locked_at) {
            $session->locked_at = now();
        }
        $session->save();

        return response()->json([
            'message' => 'Attendance session updated successfully.',
            'data' => [
                'id' => $session->id,
                'session_date' => $session->session_date?->toDateString(),
                'starts_at' => $session->starts_at?->format('H:i'),
                'ends_at' => $session->ends_at?->format('H:i'),
                'topic' => $session->topic,
                'notes' => $session->notes,
                'is_locked' => $session->is_locked,
                'is_no_meeting' => $session->is_no_meeting,
            ],
        ]);
    }

    /**
     * POST /api/faculty/classes/{classId}/attendance/sessions/{sessionId}/records
     *
     * Bulk submit attendance records for all students in a session.
     *
     * Expected payload:
     * { "records": [ { "enrollment_id": 1, "status": "present", "remarks": "..." }, ... ] }
     */
    public function updateAttendanceRecords(Request $request, int|string $classId, int|string $sessionId): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isFaculty(), 403);

        $faculty = $this->getAuthenticatedFaculty($request);

        if (! $faculty instanceof Faculty) {
            return response()->json([
                'error' => true,
                'message' => 'Faculty record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $class = Classes::query()->find($classId);

        if (! $class) {
            return response()->json([
                'error' => true,
                'message' => 'Class not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        if ((string) $class->faculty_id !== (string) $faculty->id) {
            return response()->json([
                'error' => true,
                'message' => 'You are not authorized to access this class.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $session = ClassAttendanceSession::query()->find($sessionId);

        if (! $session) {
            return response()->json([
                'error' => true,
                'message' => 'Attendance session not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        if ((int) $session->class_id !== (int) $classId) {
            return response()->json([
                'error' => true,
                'message' => 'Attendance session does not belong to this class.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        if ($session->is_locked) {
            return response()->json([
                'error' => true,
                'message' => 'This attendance session is locked and cannot be modified.',
                'code' => 'SESSION_LOCKED',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'records' => ['required', 'array', 'min:1', 'max:500'],
            'records.*.enrollment_id' => ['required', 'integer', 'exists:class_enrollments,id'],
            'records.*.status' => ['required', 'string', 'in:present,late,absent,excused'],
            'records.*.remarks' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => true,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $submittedRecords = $request->input('records');
        $enrollmentIds = collect($submittedRecords)
            ->pluck('enrollment_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        $enrollmentsById = ClassEnrollment::query()
            ->whereIn('id', $enrollmentIds->all())
            ->where('class_id', $class->id)
            ->get()
            ->keyBy('id');

        $invalidIds = $enrollmentIds
            ->reject(static fn (int $id): bool => $enrollmentsById->has($id))
            ->values()
            ->all();

        if ($invalidIds !== []) {
            return response()->json([
                'error' => true,
                'message' => 'One or more enrollment IDs do not belong to this class.',
                'errors' => ['invalid_enrollment_ids' => $invalidIds],
                'code' => 'INVALID_CLASS_ENROLLMENT',
            ], 422);
        }

        [$savedRecords, $summary] = \Illuminate\Support\Facades\DB::transaction(function () use ($submittedRecords, $enrollmentsById, $session, $class, $faculty): array {
            $saved = [];

            foreach ($submittedRecords as $recordData) {
                $enrollment = $enrollmentsById->get((int) $recordData['enrollment_id']);
                if (! $enrollment instanceof ClassEnrollment) {
                    continue;
                }

                $record = \App\Models\ClassAttendanceRecord::updateOrCreate(
                    [
                        'class_attendance_session_id' => $session->id,
                        'class_enrollment_id' => $enrollment->id,
                    ],
                    [
                        'class_id' => $class->id,
                        'student_id' => $enrollment->student_id,
                        'status' => $recordData['status'],
                        'remarks' => $recordData['remarks'] ?? null,
                        'marked_by' => $faculty->id,
                        'marked_at' => now(),
                    ]
                );

                $saved[] = [
                    'id' => $record->id,
                    'enrollment_id' => $enrollment->id,
                    'status' => $record->status instanceof \App\Enums\AttendanceStatus ? $record->status->value : $record->status,
                    'remarks' => $record->remarks,
                ];
            }

            $statusCounts = \App\Models\ClassAttendanceRecord::query()
                ->where('class_attendance_session_id', $session->id)
                ->selectRaw('status, COUNT(*) as aggregate_count')
                ->groupBy('status')
                ->pluck('aggregate_count', 'status');

            $computedSummary = [
                'present' => (int) ($statusCounts[\App\Enums\AttendanceStatus::Present->value] ?? 0),
                'late' => (int) ($statusCounts[\App\Enums\AttendanceStatus::Late->value] ?? 0),
                'absent' => (int) ($statusCounts[\App\Enums\AttendanceStatus::Absent->value] ?? 0),
                'excused' => (int) ($statusCounts[\App\Enums\AttendanceStatus::Excused->value] ?? 0),
            ];
            $computedSummary['total'] = array_sum($computedSummary);

            $session->forceFill([
                'summary' => $computedSummary,
            ])->save();

            return [$saved, $computedSummary];
        });

        return response()->json([
            'message' => 'Attendance records saved successfully.',
            'data' => $savedRecords,
            'summary' => $summary,
            'meta' => ['saved_count' => count($savedRecords)],
        ]);
    }

    /**
     * PATCH /api/faculty/classes/{classId}/enrollments/{enrollmentId}/grades
     *
     * Update grades for a specific student enrollment in a class.
     */
    public function updateGrades(Request $request, int|string $classId, int|string $enrollmentId, GradingSystemService $gradingSystem, GradeEvaluationService $gradeEvaluation): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isFaculty(), 403);

        $faculty = $this->getAuthenticatedFaculty($request);

        if (! $faculty instanceof Faculty) {
            return response()->json([
                'error' => true,
                'message' => 'Faculty record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $class = Classes::query()->find($classId);

        if (! $class) {
            return response()->json([
                'error' => true,
                'message' => 'Class not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        if ((string) $class->faculty_id !== (string) $faculty->id) {
            return response()->json([
                'error' => true,
                'message' => 'You are not authorized to access this class.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $enrollment = ClassEnrollment::query()->find($enrollmentId);

        if (! $enrollment) {
            return response()->json([
                'error' => true,
                'message' => 'Enrollment not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        if ((int) $enrollment->class_id !== (int) $class->id) {
            return response()->json([
                'error' => true,
                'message' => 'Enrollment does not belong to this class.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        if (($lockError = $enrollment->gradeLockError()) !== null) {
            return response()->json([
                'error' => true,
                ...$lockError,
            ], 403);
        }

        $policy = $gradingSystem->ensureConfig();
        if ($policy['input_type'] !== 'numeric') {
            return response()->json([
                'error' => true,
                'message' => 'Symbolic grading policies require a final symbol workflow.',
                'code' => 'SYMBOLIC_POLICY',
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'prelim_grade' => ['nullable', 'numeric', 'min:'.$policy['numeric_min'], 'max:'.$policy['numeric_max']],
            'midterm_grade' => ['nullable', 'numeric', 'min:'.$policy['numeric_min'], 'max:'.$policy['numeric_max']],
            'finals_grade' => ['nullable', 'numeric', 'min:'.$policy['numeric_min'], 'max:'.$policy['numeric_max']],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => true,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $data = $validator->validated();

        $result = DB::transaction(function () use ($enrollmentId, $class, $data, $policy, $gradeEvaluation): array {
            ClassEnrollment::acquireGradeWriteLock();

            $lockedEnrollment = ClassEnrollment::query()
                ->whereKey($enrollmentId)
                ->lockForUpdate()
                ->first();

            if (! $lockedEnrollment) {
                return [
                    'status' => 404,
                    'payload' => [
                        'error' => true,
                        'message' => 'Enrollment not found.',
                        'code' => 'NOT_FOUND',
                    ],
                ];
            }

            if ((int) $lockedEnrollment->class_id !== (int) $class->id) {
                return [
                    'status' => 403,
                    'payload' => [
                        'error' => true,
                        'message' => 'Enrollment does not belong to this class.',
                        'code' => 'FORBIDDEN',
                    ],
                ];
            }

            if (($lockError = $lockedEnrollment->gradeLockError()) !== null) {
                return [
                    'status' => 403,
                    'payload' => [
                        'error' => true,
                        ...$lockError,
                    ],
                ];
            }

            $evaluation = $gradeEvaluation->calculate([
                'prelim' => $data['prelim_grade'] ?? $lockedEnrollment->prelim_grade,
                'midterm' => $data['midterm_grade'] ?? $lockedEnrollment->midterm_grade,
                'final' => $data['finals_grade'] ?? $lockedEnrollment->finals_grade,
            ], $policy);
            $data['total_average'] = $evaluation['numeric_grade'];
            $data['grading_components'] = $evaluation['components'];
            $data['grade_symbol'] = $evaluation['symbol'];
            $data['grade_outcome'] = $evaluation['outcome'];
            $data['grade_quality_points'] = $evaluation['quality_points'];
            $data['grading_policy_version_id'] = $policy['policy_version_id'] ?? null;

            $lockedEnrollment->fill($data);
            $lockedEnrollment->save();

            return [
                'status' => 200,
                'payload' => [
                    'message' => 'Grades updated successfully.',
                    'data' => [
                        'enrollment_id' => $lockedEnrollment->id,
                        'class_id' => $lockedEnrollment->class_id,
                        'student_id' => $lockedEnrollment->student_id,
                        'prelim_grade' => $lockedEnrollment->prelim_grade,
                        'midterm_grade' => $lockedEnrollment->midterm_grade,
                        'finals_grade' => $lockedEnrollment->finals_grade,
                        'total_average' => $lockedEnrollment->total_average,
                        'is_finalized' => $lockedEnrollment->is_grades_finalized,
                        'remarks' => $lockedEnrollment->remarks,
                    ],
                ],
            ];
        });

        return response()->json($result['payload'], $result['status']);
    }

    /**
     * Validate that an attendance session date matches the class start date and linked schedule day.
     */
    private function validateAttendanceSessionDate(Classes $class, ?Schedule $schedule, Carbon $sessionDate): ?JsonResponse
    {
        if ($schedule instanceof Schedule) {
            $expectedDay = ucfirst(mb_strtolower(mb_trim((string) $schedule->day_of_week)));
            $selectedDay = $sessionDate->format('l');
            $selectedShortDay = $sessionDate->format('D');

            if ($expectedDay !== $selectedDay && $expectedDay !== $selectedShortDay) {
                $message = $expectedDay !== ''
                    ? sprintf('Selected date must fall on %s to match the schedule.', $expectedDay)
                    : 'Selected date does not match the schedule day.';

                return response()->json([
                    'error' => true,
                    'message' => 'Validation failed.',
                    'errors' => [
                        'session_date' => [$message],
                    ],
                    'code' => 'VALIDATION_ERROR',
                ], 422);
            }
        }

        if ($class->start_date && $sessionDate->toDateString() < $class->start_date->toDateString()) {
            return response()->json([
                'error' => true,
                'message' => 'Validation failed.',
                'errors' => [
                    'session_date' => ['Date must be on or after the class start date.'],
                ],
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        return null;
    }

    /**
     * Get the authenticated faculty member's record.
     */
    private function getAuthenticatedFaculty(Request $request): ?Faculty
    {
        /** @var User|null $user */
        $user = $request->user();

        if (! $user instanceof User || ! $user->isFaculty()) {
            return null;
        }

        if (filled($user->email)) {
            $faculty = Faculty::query()->where('email', $user->email)->first();
            if ($faculty instanceof Faculty) {
                return $faculty;
            }
        }

        if (filled($user->record_id)) {
            $faculty = Faculty::query()->find($user->record_id);
            if ($faculty instanceof Faculty && (empty($faculty->email) || strcasecmp((string) $faculty->email, (string) $user->email) === 0)) {
                return $faculty;
            }
        }

        if (filled($user->faculty_id_number)) {
            $faculty = Faculty::query()->where('faculty_id_number', $user->faculty_id_number)->first();
            if ($faculty instanceof Faculty && (empty($faculty->email) || strcasecmp((string) $faculty->email, (string) $user->email) === 0)) {
                return $faculty;
            }
        }

        return null;
    }
}
