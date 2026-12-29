<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Faculty;

use App\Http\Controllers\Controller;
use App\Models\ClassAttendanceSession;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\Schedule;
use App\Models\School;
use App\Models\User;
use App\Services\GradeEvaluationService;
use App\Services\GradingSystemService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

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
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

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
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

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
    public function classDetails(Request $request, int|string $classId, GradingSystemService $gradingSystem): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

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

        $school = $class->school_id ? School::query()->find($class->school_id) : null;
        $policy = $gradingSystem->getConfig($school);

        $totalEnrollments = $class->class_enrollments->count();
        $finalizedEnrollments = $class->class_enrollments
            ->filter(static fn (ClassEnrollment $e): bool => (bool) $e->is_grades_finalized)
            ->count();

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
                'is_shs' => $class->isShs(),
                'auto_average' => (bool) config('class_grading.auto_calculate_average', true),
                'grading_policy' => $policy,
                'grades_finalized' => [
                    'total' => $totalEnrollments,
                    'finalized' => $finalizedEnrollments,
                    'all_finalized' => $totalEnrollments > 0 && $finalizedEnrollments === $totalEnrollments,
                    'any_finalized' => $finalizedEnrollments > 0,
                ],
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
                        'is_finalized' => (bool) $enrollment->is_grades_finalized,
                        'is_verified' => (bool) $enrollment->is_grades_verified,
                        'symbol' => $enrollment->grade_symbol,
                        'outcome' => $enrollment->grade_outcome,
                        'quality_points' => $enrollment->grade_quality_points,
                        'components' => $enrollment->grading_components ?? (object) [],
                        'remarks' => $enrollment->remarks,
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
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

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
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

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
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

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
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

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

        $includeRecords = $request->boolean('include_records');
        $sessionsQuery = ClassAttendanceSession::query()
            ->where('class_id', $class->id)
            ->with([
                'schedule' => function ($query) use ($class): void {
                    $query->where('class_id', $class->id)
                        ->with('room');
                },
            ]);

        if ($request->filled('session_date')) {
            $sessionsQuery->whereDate('session_date', (string) $request->query('session_date'));
        }

        if ($includeRecords) {
            $sessionsQuery->with('records:id,class_attendance_session_id,class_enrollment_id,student_id,status,remarks,excuse_status,excuse_reason,excuse_attachment_path,excuse_submitted_at,excuse_reviewed_at,excuse_review_note,marked_at');
        }

        $sessions = $sessionsQuery
            ->orderByDesc('session_date')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $sessions->map(static function (ClassAttendanceSession $session) use ($includeRecords): array {
                $row = [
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
                ];

                if ($includeRecords) {
                    $row['records'] = $session->records->map(static fn ($rec): array => [
                        'id' => (int) $rec->id,
                        'enrollment_id' => (int) $rec->class_enrollment_id,
                        'student_id' => (int) $rec->student_id,
                        'status' => $rec->status instanceof \App\Enums\AttendanceStatus ? $rec->status->value : (string) $rec->status,
                        'remarks' => $rec->remarks,
                        'excuse_status' => (string) ($rec->excuse_status ?? 'none'),
                        'excuse_reason' => $rec->excuse_reason,
                        'excuse_attachment_name' => $rec->excuse_attachment_path ? basename((string) $rec->excuse_attachment_path) : null,
                        'excuse_attachment_url' => $rec->excuse_attachment_path
                            ? route('api.faculty.download-attendance-excuse-attachment', [
                                'classId' => $session->class_id,
                                'sessionId' => $session->id,
                                'recordId' => $rec->id,
                            ])
                            : null,
                        'excuse_submitted_at' => $rec->excuse_submitted_at?->toIso8601String(),
                        'excuse_reviewed_at' => $rec->excuse_reviewed_at?->toIso8601String(),
                        'excuse_review_note' => $rec->excuse_review_note,
                    ])->values()->all();
                }

                return $row;
            })->values()->toArray(),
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
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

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
            'find_or_create' => ['nullable', 'boolean'],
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

        if ((bool) ($data['find_or_create'] ?? false)) {
            $existingSession = ClassAttendanceSession::query()
                ->where('class_id', $class->id)
                ->whereDate('session_date', $sessionDate->toDateString())
                ->when($schedule instanceof Schedule, static fn ($q) => $q->where('schedule_id', $schedule->id))
                ->orderByDesc('id')
                ->first();

            if ($existingSession instanceof ClassAttendanceSession) {
                return response()->json([
                    'message' => 'Existing attendance session loaded.',
                    'existing' => true,
                    'data' => [
                        'id' => $existingSession->id,
                        'class_id' => $existingSession->class_id,
                        'session_date' => $existingSession->session_date?->toDateString(),
                        'starts_at' => $existingSession->starts_at?->format('H:i'),
                        'ends_at' => $existingSession->ends_at?->format('H:i'),
                        'topic' => $existingSession->topic,
                        'is_no_meeting' => $existingSession->is_no_meeting,
                        'is_locked' => $existingSession->is_locked,
                    ],
                ], 200);
            }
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
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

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
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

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

        [$savedRecords, $summary] = DB::transaction(function () use ($submittedRecords, $enrollmentsById, $session, $class, $faculty): array {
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
     * POST /api/faculty/classes/{classId}/attendance/sessions/{sessionId}/qr-token
     *
     * Generates a rotating HMAC-signed short-lived QR / 6-digit check-in token for live classroom roll call.
     */
    public function generateAttendanceQrToken(Request $request, int|string $classId, int|string $sessionId): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

        $faculty = $this->getAuthenticatedFaculty($request);
        if (! $faculty instanceof Faculty) {
            return response()->json(['error' => true, 'message' => 'Faculty record not found.', 'code' => 'NOT_FOUND'], 404);
        }

        $class = Classes::query()->find($classId);
        if (! $class || (string) $class->faculty_id !== (string) $faculty->id) {
            return response()->json(['error' => true, 'message' => 'Class not found or forbidden.', 'code' => 'FORBIDDEN'], 403);
        }

        $session = ClassAttendanceSession::query()->where('class_id', $class->id)->find($sessionId);
        if (! $session instanceof ClassAttendanceSession) {
            return response()->json(['error' => true, 'message' => 'Attendance session not found.', 'code' => 'NOT_FOUND'], 404);
        }
        if ($session->is_locked) {
            return response()->json(['error' => true, 'message' => 'Attendance session is locked.', 'code' => 'SESSION_LOCKED'], 403);
        }

        $ttlSeconds = max(30, min(600, (int) $request->input('ttl_seconds', 120)));
        $expiresAt = now()->addSeconds($ttlSeconds);
        $code = mb_str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        $payload = json_encode([
            'cid' => (int) $class->id,
            'sid' => (int) $session->id,
            'code' => $code,
            'exp' => $expiresAt->timestamp,
        ], JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha256', $payload, (string) config('app.key'));
        $token = mb_rtrim(strtr(base64_encode($payload), '+/', '-_'), '=').'.'.$sig;

        \Illuminate\Support\Facades\Cache::put("koakademy:att_qr:{$class->id}:{$session->id}:{$code}", $token, $expiresAt);
        \Illuminate\Support\Facades\Cache::put("koakademy:att_qr:{$class->id}:code:{$code}", $token, $expiresAt);

        return response()->json([
            'message' => 'Rotating check-in QR token generated.',
            'data' => [
                'class_id' => (int) $class->id,
                'session_id' => (int) $session->id,
                'code' => $code,
                'token' => $token,
                'qr_uri' => "koakademy://checkin?class_id={$class->id}&session_id={$session->id}&token={$token}",
                'expires_at' => $expiresAt->toIso8601String(),
                'ttl_seconds' => $ttlSeconds,
            ],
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
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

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

        $school = $class->school_id ? School::query()->find($class->school_id) : null;
        $policy = $gradingSystem->ensureConfig($school);
        $isSymbolic = ($policy['input_type'] ?? 'numeric') === 'symbol';
        $componentKeys = collect($policy['components'] ?? [])->pluck('key')->all();
        $decimalPlaces = max(0, min(4, (int) ($policy['decimal_places'] ?? 2)));

        $rules = [
            'grade_symbol' => ['nullable', 'string', 'max:32'],
            'symbol' => ['nullable', 'string', 'max:32'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ];

        if (! $isSymbolic) {
            $minRule = 'min:'.$policy['numeric_min'];
            $maxRule = 'max:'.$policy['numeric_max'];
            $rules['components'] = ['nullable', 'array'];
            $rules['components.*'] = ['nullable', 'numeric', $minRule, $maxRule];
            $rules['prelim_grade'] = ['nullable', 'numeric', $minRule, $maxRule];
            $rules['midterm_grade'] = ['nullable', 'numeric', $minRule, $maxRule];
            $rules['finals_grade'] = ['nullable', 'numeric', $minRule, $maxRule];
            $rules['average'] = ['nullable', 'numeric', $minRule, $maxRule];
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json([
                'error' => true,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $data = $validator->validated();

        $hasGradeInput = $isSymbolic
            ? ($request->exists('grade_symbol') || $request->exists('symbol'))
            : ($request->exists('components')
                || $request->exists('prelim_grade')
                || $request->exists('midterm_grade')
                || $request->exists('finals_grade')
                || $request->exists('average'));

        $result = DB::transaction(function () use (
            $enrollmentId,
            $class,
            $data,
            $request,
            $policy,
            $isSymbolic,
            $componentKeys,
            $decimalPlaces,
            $hasGradeInput,
            $gradeEvaluation,
        ): array {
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

            if ($hasGradeInput && $class->isShs()) {
                return [
                    'status' => 403,
                    'payload' => [
                        'error' => true,
                        'message' => 'Official SHS term grades are managed through LIS; use the Classwork Gradebook for formative tracking and export.',
                        'code' => 'LIS_MANAGED',
                    ],
                ];
            }

            $updates = [];
            if (array_key_exists('remarks', $data)) {
                $updates['remarks'] = $data['remarks'];
            }

            if ($hasGradeInput) {
                if ($isSymbolic) {
                    $symbolInput = $data['grade_symbol'] ?? $data['symbol'] ?? null;
                    $evaluation = $gradeEvaluation->evaluate($symbolInput, $policy);

                    $updates['prelim_grade'] = null;
                    $updates['midterm_grade'] = null;
                    $updates['finals_grade'] = null;
                    $updates['total_average'] = null;
                    $updates['grading_components'] = null;
                    $updates['grade_symbol'] = $evaluation['symbol'] ?? ($symbolInput ? mb_strtoupper(mb_trim((string) $symbolInput)) : null);
                    $updates['grade_outcome'] = $evaluation['outcome'];
                    $updates['grade_quality_points'] = $evaluation['quality_points'];
                    $updates['grading_policy_version_id'] = $policy['policy_version_id'] ?? null;
                } else {
                    $existingComponents = is_array($lockedEnrollment->grading_components)
                        ? $lockedEnrollment->grading_components
                        : [];

                    if ($existingComponents === []) {
                        if ($lockedEnrollment->prelim_grade !== null) {
                            $existingComponents['prelim'] = (float) $lockedEnrollment->prelim_grade;
                        }
                        if ($lockedEnrollment->midterm_grade !== null) {
                            $existingComponents['midterm'] = (float) $lockedEnrollment->midterm_grade;
                        }
                        if ($lockedEnrollment->finals_grade !== null) {
                            $finalKey = in_array('finals', $componentKeys, true) && ! in_array('final', $componentKeys, true) ? 'finals' : 'final';
                            $existingComponents[$finalKey] = (float) $lockedEnrollment->finals_grade;
                        }
                    }

                    $incomingComponents = is_array($data['components'] ?? null) ? $data['components'] : [];
                    $mergedScores = [];

                    foreach ($componentKeys as $key) {
                        if (array_key_exists($key, $incomingComponents)) {
                            $mergedScores[$key] = $incomingComponents[$key];
                        } elseif ($key === 'final' && array_key_exists('finals', $incomingComponents)) {
                            $mergedScores[$key] = $incomingComponents['finals'];
                        } elseif ($key === 'finals' && array_key_exists('final', $incomingComponents)) {
                            $mergedScores[$key] = $incomingComponents['final'];
                        } elseif ($key === 'prelim' && $request->exists('prelim_grade')) {
                            $mergedScores[$key] = $data['prelim_grade'] ?? null;
                        } elseif ($key === 'midterm' && $request->exists('midterm_grade')) {
                            $mergedScores[$key] = $data['midterm_grade'] ?? null;
                        } elseif (in_array($key, ['final', 'finals'], true) && $request->exists('finals_grade')) {
                            $mergedScores[$key] = $data['finals_grade'] ?? null;
                        } elseif (array_key_exists($key, $existingComponents)) {
                            $mergedScores[$key] = $existingComponents[$key];
                        } elseif ($key === 'final' && array_key_exists('finals', $existingComponents)) {
                            $mergedScores[$key] = $existingComponents['finals'];
                        } elseif ($key === 'finals' && array_key_exists('final', $existingComponents)) {
                            $mergedScores[$key] = $existingComponents['final'];
                        } elseif (in_array($key, ['final', 'finals'], true)) {
                            $mergedScores[$key] = $lockedEnrollment->finals_grade;
                        } else {
                            $mergedScores[$key] = null;
                        }
                    }

                    // Overlay explicit top-level prelim/midterm/finals even if componentKeys differs
                    $prelimValue = array_key_exists('prelim', $mergedScores)
                        ? $mergedScores['prelim']
                        : ($request->exists('prelim_grade') ? ($data['prelim_grade'] ?? null) : $lockedEnrollment->prelim_grade);
                    $midtermValue = array_key_exists('midterm', $mergedScores)
                        ? $mergedScores['midterm']
                        : ($request->exists('midterm_grade') ? ($data['midterm_grade'] ?? null) : $lockedEnrollment->midterm_grade);
                    $finalsValue = array_key_exists('final', $mergedScores)
                        ? $mergedScores['final']
                        : (array_key_exists('finals', $mergedScores)
                            ? $mergedScores['finals']
                            : ($request->exists('finals_grade') ? ($data['finals_grade'] ?? null) : $lockedEnrollment->finals_grade));

                    $evaluation = $gradeEvaluation->calculate($mergedScores, $policy);

                    if ($request->exists('average') && is_numeric($data['average'] ?? null)) {
                        $finalAverage = round((float) $data['average'], $decimalPlaces);
                        $overrideEval = $gradeEvaluation->evaluate($finalAverage, $policy);
                        $gradeSymbol = $overrideEval['symbol'];
                        $gradeOutcome = $overrideEval['outcome'];
                        $gradeQualityPoints = $overrideEval['quality_points'];
                    } else {
                        $finalAverage = $evaluation['numeric_grade'];
                        $gradeSymbol = $evaluation['symbol'];
                        $gradeOutcome = $evaluation['outcome'];
                        $gradeQualityPoints = $evaluation['quality_points'];
                    }

                    $updates['prelim_grade'] = $prelimValue;
                    $updates['midterm_grade'] = $midtermValue;
                    $updates['finals_grade'] = $finalsValue;
                    $updates['total_average'] = $finalAverage;
                    $updates['grading_components'] = $evaluation['components'];
                    $updates['grade_symbol'] = $gradeSymbol;
                    $updates['grade_outcome'] = $gradeOutcome;
                    $updates['grade_quality_points'] = $gradeQualityPoints;
                    $updates['grading_policy_version_id'] = $policy['policy_version_id'] ?? null;
                }
            }

            if ($updates !== []) {
                $lockedEnrollment->fill($updates);
                $lockedEnrollment->save();
            }

            $fresh = $lockedEnrollment->fresh() ?? $lockedEnrollment;

            return [
                'status' => 200,
                'payload' => [
                    'message' => 'Grades updated successfully.',
                    'data' => [
                        'enrollment_id' => $fresh->id,
                        'class_id' => $fresh->class_id,
                        'student_id' => $fresh->student_id,
                        'prelim_grade' => $fresh->prelim_grade,
                        'midterm_grade' => $fresh->midterm_grade,
                        'finals_grade' => $fresh->finals_grade,
                        'total_average' => $fresh->total_average,
                        'grade_symbol' => $fresh->grade_symbol,
                        'grade_outcome' => $fresh->grade_outcome,
                        'grade_quality_points' => $fresh->grade_quality_points,
                        'grading_components' => $fresh->grading_components ?? (object) [],
                        'components' => $fresh->grading_components ?? (object) [],
                        'is_finalized' => (bool) $fresh->is_grades_finalized,
                        'is_verified' => (bool) $fresh->is_grades_verified,
                        'remarks' => $fresh->remarks,
                    ],
                ],
            ];
        });

        return response()->json($result['payload'], $result['status']);
    }

    /**
     * POST /api/faculty/classes/{classId}/grades/submit
     */
    public function submitGrades(Request $request, int|string $classId): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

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

        if ($class->isShs()) {
            return response()->json([
                'error' => true,
                'message' => 'Official SHS term grades are managed through LIS; use the Classwork Gradebook for formative tracking and export.',
                'code' => 'LIS_MANAGED',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'term' => ['nullable', 'in:prelim,midterm,finals,final'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => true,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $term = $validator->validated()['term'] ?? null;
        $finalizedCount = 0;

        if ($term === null || in_array($term, ['final', 'finals'], true)) {
            $finalizedCount = DB::transaction(function () use ($class): int {
                ClassEnrollment::acquireGradeWriteLock();

                return (int) $class->class_enrollments()
                    ->whereNotNull('grading_policy_version_id')
                    ->where('is_grades_verified', false)
                    ->lockForUpdate()
                    ->update(['is_grades_finalized' => true]);
            });
        }

        $message = $term ? ucfirst((string) $term).' grades submitted successfully.' : 'Grades submitted successfully.';

        return response()->json([
            'message' => $message,
            'data' => [
                'class_id' => $class->id,
                'term' => $term,
                'finalized_count' => $finalizedCount,
            ],
        ]);
    }

    /**
     * POST /api/faculty/classes/{classId}/attendance/sessions/{sessionId}/records/{recordId}/review-excuse
     *
     * Approves or rejects a student-submitted attendance excuse slip and updates the attendance status when approved.
     */
    public function reviewAttendanceExcuse(
        Request $request,
        int|string $classId,
        int|string $sessionId,
        int|string $recordId,
    ): JsonResponse {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

        $faculty = $this->getAuthenticatedFaculty($request);
        if (! $faculty instanceof Faculty) {
            return response()->json(['error' => true, 'message' => 'Faculty record not found.'], 404);
        }

        $class = Classes::query()->find($classId);
        if (! $class || (string) $class->faculty_id !== (string) $faculty->id) {
            return response()->json(['error' => true, 'message' => 'You are not authorized to access this class.'], 403);
        }

        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:approved,rejected'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $record = \App\Models\ClassAttendanceRecord::query()
            ->where('class_id', $class->id)
            ->where('class_attendance_session_id', (int) $sessionId)
            ->with('student')
            ->find((int) $recordId);

        if (! $record instanceof \App\Models\ClassAttendanceRecord) {
            return response()->json(['error' => true, 'message' => 'Attendance record not found.'], 404);
        }

        $decision = (string) $validated['decision'];
        $record->excuse_status = $decision;
        $record->excuse_reviewed_at = now();
        $record->excuse_reviewed_by = $user->id;
        $record->excuse_review_note = isset($validated['note']) ? mb_trim((string) $validated['note']) : null;
        if ($decision === 'approved') {
            $record->status = \App\Enums\AttendanceStatus::Excused;
            if ($record->excuse_review_note) {
                $record->remarks = $record->excuse_review_note;
            }
        }
        $record->save();

        // Notify student of excuse decision
        $student = $record->student;
        $studentUser = null;
        if ($student?->user_id !== null) {
            $studentUser = User::query()->find($student->user_id);
        }
        if (! $studentUser instanceof User && $student !== null && filled($student->email)) {
            $studentUser = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $student->email))])->first();
        }
        if ($studentUser instanceof User) {
            $studentUser->notify(new \App\Notifications\LmsActivityNotification(
                title: "{$class->subject_code} · Excuse slip {$decision}",
                message: $decision === 'approved'
                    ? 'Your attendance excuse slip was approved and marked Excused.'
                    : ('Your attendance excuse slip was rejected.'.($record->excuse_review_note ? " Note: {$record->excuse_review_note}" : '')),
                activityType: 'attendance_excuse_reviewed',
                meta: ['class_id' => (int) $class->id, 'record_id' => (int) $record->id, 'decision' => $decision],
            ));
        }

        return response()->json([
            'message' => $decision === 'approved' ? 'Excuse slip approved and attendance marked Excused.' : 'Excuse slip rejected.',
            'data' => [
                'id' => (int) $record->id,
                'status' => $record->status instanceof \App\Enums\AttendanceStatus ? $record->status->value : (string) $record->status,
                'excuse_status' => $record->excuse_status,
                'excuse_reviewed_at' => $record->excuse_reviewed_at?->toIso8601String(),
                'excuse_review_note' => $record->excuse_review_note,
            ],
        ]);
    }

    /**
     * GET /api/faculty/classes/{classId}/attendance/sessions/{sessionId}/records/{recordId}/excuse-attachment
     *
     * Streams the student-uploaded attendance excuse slip proof for the assigned instructor.
     */
    public function downloadAttendanceExcuseAttachment(
        Request $request,
        int|string $classId,
        int|string $sessionId,
        int|string $recordId,
    ): StreamedResponse|JsonResponse {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()), 403);

        $faculty = $this->getAuthenticatedFaculty($request);
        if (! $faculty instanceof Faculty) {
            return response()->json(['error' => true, 'message' => 'Faculty record not found.'], 404);
        }

        $class = Classes::query()->find($classId);
        if (! $class || (string) $class->faculty_id !== (string) $faculty->id) {
            return response()->json(['error' => true, 'message' => 'You are not authorized to access this class.'], 403);
        }

        $record = \App\Models\ClassAttendanceRecord::query()
            ->where('class_id', $class->id)
            ->where('class_attendance_session_id', (int) $sessionId)
            ->find((int) $recordId);

        if (! $record instanceof \App\Models\ClassAttendanceRecord || blank($record->excuse_attachment_path)) {
            return response()->json(['error' => true, 'message' => 'Excuse attachment not found.'], 404);
        }

        $path = (string) $record->excuse_attachment_path;
        if (! Storage::disk('local')->exists($path)) {
            return response()->json(['error' => true, 'message' => 'Excuse attachment file is unavailable.'], 404);
        }

        return Storage::disk('local')->download($path, basename($path));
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

        if (! $user instanceof User || (! $user->isFaculty() && ! $user->canAccessAdminPortal())) {
            return null;
        }

        if (filled($user->email)) {
            $faculty = Faculty::query()
                ->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $user->email))])
                ->first();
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
