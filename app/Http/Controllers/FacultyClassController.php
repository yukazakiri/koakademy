<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AttendanceStatus;
use App\Http\Requests\StoreAttendanceSessionRequest;
use App\Http\Requests\StoreClassPostRequest;
use App\Http\Requests\UpdateAttendanceRecordsRequest;
use App\Http\Requests\UpdateAttendanceSessionRequest;
use App\Http\Requests\UpdateClassSchedulesRequest;
use App\Jobs\GenerateAttendancePdfJob;
use App\Jobs\GenerateStudentListPdfJob;
use App\Learning\ClassCommentService;
use App\Learning\ClassGradingService;
use App\Learning\ClassPostService;
use App\Learning\ClassTopicService;
use App\Learning\SubmissionGradingService;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassAttendanceSession;
use App\Models\ClassComment;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassGradingConfig;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\ClassTopic;
use App\Models\Faculty;
use App\Models\Room;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use App\Services\ClassPostPayloadService;
use App\Services\GradeEvaluationService;
use App\Services\GradingSystemService;
use App\Services\TenantContext;
use BackedEnum;
use Carbon\Carbon;
use Exception;
use Filament\Actions\Action;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class FacultyClassController extends Controller
{
    public function show(
        Classes $class,
        GradingSystemService $gradingSystem,
        ClassTopicService $topicService,
        ClassGradingService $classGradingService,
    ): Response {
        $user = Auth::user();

        if (! $user) {
            abort(403);
        }

        $faculty = $this->assertFacultyOwnsClass($class);

        // Optimized eager loading with nested relationships
        $class->loadMissing([
            'Room',
            'schedules.room',
            'class_enrollments.student',
        ]);

        // Resolve subject efficiently - check classification first
        $primarySubject = null;
        if ($class->classification === 'shs') {
            $primarySubject = $class->ShsSubject;
        } else {
            $primarySubject = $class->subject ?: $class->SubjectByCodeFallback;
        }

        // Try subjects attribute only if no primary subject found
        if (! $primarySubject) {
            $primarySubject = $class->subjects->first();
        }

        $schedule = $class->schedules
            ->sortBy(fn ($schedule) => $schedule->start_time?->format('H:i') ?? '00:00')
            ->map(function ($schedule): array {
                $start = $schedule->formatted_start_time ?? $schedule->start_time?->format('g:i A');
                $end = $schedule->formatted_end_time ?? $schedule->end_time?->format('g:i A');

                return [
                    'id' => $schedule->id,
                    'day' => ucfirst(mb_strtolower((string) $schedule->day_of_week ?? '')),
                    'room' => $schedule->isOnline() ? 'Online' : ($schedule->room?->name ?? 'TBA'),
                    'delivery_mode' => $schedule->delivery_mode,
                    'start' => $start,
                    'end' => $end,
                    'start_24h' => $schedule->start_time?->format('H:i'),
                    'end_24h' => $schedule->end_time?->format('H:i'),
                    'notes' => $schedule->notes ?? null,
                ];
            })
            ->values()
            ->all();

        $students = $class->class_enrollments
            ->map(function ($enrollment): array {
                $student = $enrollment->student;
                $nameSegments = collect([
                    $student?->first_name,
                    $student?->middle_name,
                    $student?->last_name,
                ])
                    ->filter()
                    ->implode(' ');

                $displayName = $student?->full_name
                    ?? $nameSegments
                    ?? $student?->name
                    ?? 'Student #'.$enrollment->student_id;

                return [
                    'id' => $enrollment->id,
                    'student_db_id' => $student?->id ?? null,
                    'student_id' => $student?->student_type === \App\Enums\StudentType::SeniorHighSchool
                        ? ($student?->lrn ?? 'N/A')
                        : ($student?->student_id !== null ? (string) $student->student_id : 'N/A'),
                    'name' => $displayName,
                    'email' => $student?->email,
                    'status' => $enrollment->status ? 'Active' : 'Inactive',
                    'is_grades_finalized' => (bool) $enrollment->is_grades_finalized,
                    'is_grades_verified' => (bool) $enrollment->is_grades_verified,
                    'grades' => [
                        'prelim' => $enrollment->prelim_grade,
                        'midterm' => $enrollment->midterm_grade,
                        'final' => $enrollment->finals_grade,
                        'average' => $enrollment->total_average,
                        'symbol' => $enrollment->grade_symbol,
                        'outcome' => $enrollment->grade_outcome,
                        'quality_points' => $enrollment->grade_quality_points,
                        'components' => $enrollment->grading_components ?? [],
                    ],
                ];
            })
            ->values()
            ->all();

        $totalEnrollmentsCount = $class->class_enrollments->count();
        $finalizedEnrollmentsCount = $class->class_enrollments
            ->filter(fn ($enrollment): bool => (bool) $enrollment->is_grades_finalized)
            ->count();
        $verifiedEnrollmentsCount = $class->class_enrollments
            ->filter(fn ($enrollment): bool => (bool) $enrollment->is_grades_verified)
            ->count();

        $gradesFinalized = [
            'total' => $totalEnrollmentsCount,
            'finalized' => $finalizedEnrollmentsCount,
            'verified' => $verifiedEnrollmentsCount,
            'all_finalized' => $totalEnrollmentsCount > 0 && $finalizedEnrollmentsCount === $totalEnrollmentsCount,
            'any_finalized' => $finalizedEnrollmentsCount > 0,
        ];

        $classData = [
            'id' => $class->id,
            'subject_code' => $primarySubject?->code ?? $class->subject_code ?? 'N/A',
            'subject_title' => $primarySubject?->title ?? 'N/A',
            'section' => $class->section ?? 'N/A',
            'school_year' => $class->school_year ?? 'N/A',
            'semester' => $class->semester ?? 'N/A',
            'start_date' => $class->start_date?->toDateString(),
            'room' => $class->Room?->name ?? 'TBA',
            'classification' => $class->classification ?? 'college',
            'course_codes' => $class->formatted_course_codes ?? null,
            'maximum_slots' => $class->maximum_slots,
            'students_count' => $class->class_enrollments->count(),
            'schedules' => $class->schedules->map(fn ($schedule): array => [
                'id' => $schedule->id,
                'day_of_week' => $schedule->day_of_week,
                'start_time' => $schedule->start_time?->format('H:i'),
                'end_time' => $schedule->end_time?->format('H:i'),
                'room_id' => $schedule->room_id,
                'delivery_mode' => $schedule->delivery_mode,
            ]),
            'settings' => $class->settings ?? Classes::getDefaultSettings(),
        ];

        $metrics = [
            [
                'label' => 'Enrolled Students',
                'value' => $classData['students_count'],
                'meta' => $classData['maximum_slots'] ? sprintf('of %s slots', $classData['maximum_slots']) : null,
                'icon' => 'users',
            ],
            [
                'label' => 'Sessions / Week',
                'value' => count($schedule),
                'meta' => 'Scheduled meetings',
                'icon' => 'calendar',
            ],
            [
                'label' => 'Class Type',
                'value' => ucfirst((string) $classData['classification']),
                'meta' => $class->isShs() ? 'Senior High' : 'College',
                'icon' => 'bookmark',
            ],
            [
                'label' => 'Room Assignment',
                'value' => $classData['room'],
                'meta' => 'Primary room',
                'icon' => 'map',
            ],
        ];

        $quickActions = [
            [
                'label' => 'Edit Class Details',
                'description' => 'Update subject info, section, or schedules.',
                'icon' => 'edit',
                'href' => '#',
            ],
            [
                'label' => 'Manage Students',
                'description' => 'Add or remove enrolled students.',
                'icon' => 'users',
                'href' => '#',
            ],
            [
                'label' => 'Class Settings',
                'description' => 'Attendance rules, grading policies, and more.',
                'icon' => 'settings',
                'href' => '#',
            ],
            [
                'label' => 'Post Announcement',
                'description' => 'Share reminders or upload resources.',
                'icon' => 'megaphone',
                'href' => '#',
            ],
        ];

        $teacher = [
            'id' => $faculty->id,
            'name' => $faculty->full_name ?? 'TBA',
            'email' => $faculty->email,
            'department' => $faculty->department,
            'photo_url' => $faculty->getFilamentAvatarUrl(),
        ];

        $payloads = app(ClassPostPayloadService::class);

        $rawPosts = ClassPost::where('class_id', $class->id)
            ->with(['topic', 'gradingCategory'])
            ->withCount([
                'submissions as submission_count' => static fn ($query) => $query->whereNotIn('status', ['unsubmitted', 'draft']),
                'submissions as graded_count' => static fn ($query) => $query->where(function ($sub): void {
                    $sub->whereNotNull('points')->orWhere('is_excused', true);
                }),
            ])
            ->latest()
            ->get();

        $commentsByPostId = $this->loadCommentsGroupedByPost($class, $rawPosts->pluck('id')->all(), $user, isFacultyOrAdmin: true);

        $classPosts = $rawPosts->map(fn (ClassPost $post): array => [
            ...$payloads->serialize($post, class: $class),
            'submission_count' => (int) ($post->submission_count ?? 0),
            'graded_count' => (int) ($post->graded_count ?? 0),
            'comments' => $commentsByPostId[$post->id] ?? [],
        ]);

        $attendance = $this->buildAttendancePayload($class);

        // Cache rooms list since it rarely changes
        $schoolId = app(TenantContext::class)->getCurrentSchoolId() ?? 0;
        $rooms = cache()->remember("rooms_list:{$schoolId}", 300, fn () => Room::query()
            ->select(['id', 'name'])
            ->orderBy('name')
            ->get()
            ->map(fn ($room): array => [
                'id' => $room->id,
                'name' => $room->name,
            ]));

        $onlineResourcesModuleEnabled = class_exists(\Modules\OnlineResources\Services\OnlineResourceService::class)
            && app(\App\Modules\ModuleAccessService::class)->isAvailable('OnlineResources');

        $onlineResources = [];
        $onlineResourcesHub = null;
        $onlineResourcesHubSettings = null;
        $onlineResourcesHeaderMeta = null;
        $copyableClasses = [];

        if ($onlineResourcesModuleEnabled) {
            $onlineResourceService = app(\Modules\OnlineResources\Services\OnlineResourceService::class);
            $onlineResources = $onlineResourceService->serializedForOwner(
                owner: $class,
                onlyActive: false,
                includeAdminMeta: true,
            );

            if (class_exists(\Modules\OnlineResources\Services\OnlineResourceThemeService::class)) {
                $themeService = app(\Modules\OnlineResources\Services\OnlineResourceThemeService::class);
                $scopeRegistry = app(\Modules\OnlineResources\Services\OnlineResourceScopeRegistry::class);
                $qrService = app(\Modules\OnlineResources\Services\OnlineResourceQrService::class);

                $onlineResourcesHeaderMeta = $scopeRegistry->forModel($class)->resolveHeaderMeta($class);
                $onlineResourcesHubSettings = $themeService->serializeHubSetting(
                    owner: $class,
                    setting: $themeService->forOwner($class),
                    headerMeta: $onlineResourcesHeaderMeta,
                    schoolFallback: $themeService->schoolFallbackForOwner($class),
                );
                $onlineResourcesHub = [
                    'url' => $qrService->classHubUrl($class),
                    'qr_svg_url' => route('faculty.classes.resources.hub.qr.svg', ['class' => $class->id]),
                    'qr_png_url' => route('faculty.classes.resources.hub.qr.png', ['class' => $class->id]),
                    'sheet_pdf_url' => route('faculty.classes.resources.sheet.pdf', ['class' => $class->id]),
                ];
            }

            $copyableClassIds = \Modules\OnlineResources\Models\OnlineResourceCategory::withoutGlobalScopes()
                ->where('school_id', $class->school_id)
                ->where('owner_type', 'class')
                ->where('owner_id', '!=', $class->id)
                ->distinct()
                ->pluck('owner_id');

            $copyableClasses = $copyableClassIds->isNotEmpty()
                ? Classes::withoutGlobalScopes()
                    ->with(['subject', 'SubjectByCodeFallback', 'ShsSubject'])
                    ->where('school_id', $class->school_id)
                    ->where('faculty_id', $faculty->id)
                    ->whereIn('id', $copyableClassIds)
                    ->orderByDesc('id')
                    ->get()
                    ->map(function (Classes $other): array {
                        $subj = $other->isShs()
                            ? $other->ShsSubject
                            : ($other->subject ?: $other->SubjectByCodeFallback);
                        $code = $subj?->code ?? $other->subject_code ?? 'Class';

                        return [
                            'id' => $other->id,
                            'label' => mb_trim($code.($other->section ? " • {$other->section}" : '')),
                            'term' => mb_trim(($other->school_year ?? '').($other->semester ? " · Sem {$other->semester}" : '')),
                        ];
                    })
                    ->values()
                    ->all()
                : [];
        }

        $school = $class->school_id ? School::query()->find($class->school_id) : null;
        $policy = $gradingSystem->getConfig($school);
        $topics = $topicService->listForClass($class);
        $classGradingSetup = $classGradingService->getSetup($class);
        $classworkGradebook = $this->formatWebGradebook($classGradingService->buildGradebook($class));

        return Inertia::render('faculty/classes/show', [
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->avatar_url ?? null,
                'role' => $user->role?->getLabel() ?? 'User',
            ],
            'current_faculty' => [
                'id' => $faculty->id,
                'name' => $faculty->full_name ?? $faculty->name ?? 'Faculty',
                'email' => $faculty->email,
            ],
            'classData' => $classData,
            'is_shs' => $class->isShs(),
            'metrics' => $metrics,
            'schedule' => $schedule,
            'students' => $students,
            'teacher' => $teacher,
            'quick_actions' => $quickActions,
            'posts' => $classPosts,
            'topics' => $topics,
            'auto_average' => true,
            'grading_policy' => $policy,
            'gradesFinalized' => $gradesFinalized,
            'class_grading_setup' => $classGradingSetup,
            'classwork_gradebook' => $classworkGradebook,
            'attendance' => $attendance,
            'rooms' => $rooms,
            'online_resources_module_enabled' => $onlineResourcesModuleEnabled,
            'online_resources' => $onlineResources,
            'online_resources_hub' => $onlineResourcesHub,
            'online_resources_hub_settings' => $onlineResourcesHubSettings,
            'online_resources_header_meta' => $onlineResourcesHeaderMeta,
            'copyable_classes' => $copyableClasses,
            'flash' => session('flash'),
        ]);
    }

    public function getQuickActionData(
        Classes $class,
        GradingSystemService $gradingSystem,
        ClassTopicService $topicService,
        ClassGradingService $classGradingService,
    ): JsonResponse {
        $user = Auth::user();

        if (! $user) {
            abort(403);
        }

        $this->assertFacultyOwnsClass($class);

        $class->loadMissing([
            'class_enrollments.student',
            'attendanceSessions',
            'schedules.room',
        ]);

        // Prepare Students Data
        $students = $class->class_enrollments
            ->map(function ($enrollment): array {
                $student = $enrollment->student;
                $nameSegments = collect([
                    $student?->first_name,
                    $student?->middle_name,
                    $student?->last_name,
                ])
                    ->filter()
                    ->implode(' ');

                $displayName = $student?->full_name
                    ?? $nameSegments
                    ?? $student?->name
                    ?? 'Student #'.$enrollment->student_id;

                return [
                    'id' => $enrollment->id,
                    'student_db_id' => $student?->id ?? null,
                    'student_id' => $student?->student_type === \App\Enums\StudentType::SeniorHighSchool
                        ? ($student?->lrn ?? 'N/A')
                        : ($student?->student_id !== null ? (string) $student->student_id : 'N/A'),
                    'name' => $displayName,
                    'is_grades_finalized' => (bool) $enrollment->is_grades_finalized,
                    'is_grades_verified' => (bool) $enrollment->is_grades_verified,
                    'grades' => [
                        'prelim' => $enrollment->prelim_grade,
                        'midterm' => $enrollment->midterm_grade,
                        'final' => $enrollment->finals_grade,
                        'average' => $enrollment->total_average,
                        'symbol' => $enrollment->grade_symbol,
                        'outcome' => $enrollment->grade_outcome,
                        'quality_points' => $enrollment->grade_quality_points,
                        'components' => $enrollment->grading_components ?? [],
                    ],
                ];
            })
            ->values()
            ->all();

        $totalEnrollmentsCount = $class->class_enrollments->count();
        $finalizedEnrollmentsCount = $class->class_enrollments
            ->filter(fn ($enrollment): bool => (bool) $enrollment->is_grades_finalized)
            ->count();
        $verifiedEnrollmentsCount = $class->class_enrollments
            ->filter(fn ($enrollment): bool => (bool) $enrollment->is_grades_verified)
            ->count();

        // Prepare Attendance Data
        $attendance = $this->buildAttendancePayload($class);

        // Prepare Schedule Data
        $schedule = $class->schedules->map(fn ($schedule): array => [
            'id' => $schedule->id,
            'day_of_week' => $schedule->day_of_week,
            'start_time' => $schedule->start_time?->format('H:i'),
            'end_time' => $schedule->end_time?->format('H:i'),
            'room' => $schedule->isOnline() ? 'Online' : ($schedule->room?->name ?? 'TBA'),
            'delivery_mode' => $schedule->delivery_mode,
        ]);

        $school = $class->school_id ? School::query()->find($class->school_id) : null;

        return response()->json([
            'students' => $students,
            'attendance' => $attendance,
            'schedule' => $schedule,
            'is_shs' => $class->isShs(),
            'topics' => $topicService->listForClass($class),
            'auto_average' => (bool) config('class_grading.auto_calculate_average', true),
            'grading_policy' => $gradingSystem->getConfig($school),
            'class_grading_setup' => $classGradingService->getSetup($class),
            'classwork_gradebook' => $this->formatWebGradebook($classGradingService->buildGradebook($class)),
            'gradesFinalized' => [
                'total' => $totalEnrollmentsCount,
                'finalized' => $finalizedEnrollmentsCount,
                'verified' => $verifiedEnrollmentsCount,
                'all_finalized' => $totalEnrollmentsCount > 0 && $finalizedEnrollmentsCount === $totalEnrollmentsCount,
                'any_finalized' => $finalizedEnrollmentsCount > 0,
            ],
        ]);
    }

    public function storePost(StoreClassPostRequest $request, Classes $class, ClassPostService $classPostService): RedirectResponse
    {
        $faculty = $this->assertFacultyOwnsClass($class);

        try {
            $classPostService->createPost(
                class: $class,
                data: $request->validated(),
                uploadedFiles: $request->file('files', []),
                defaultFaculty: $faculty,
            );

            return redirect()
                ->back()
                ->with('flash', [
                    'success' => 'Post shared with the class.',
                ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Exception $e) {
            \Illuminate\Support\Facades\Log::error('Failed to create class post', [
                'class_id' => $class->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return redirect()
                ->back()
                ->withErrors(['error' => 'Unable to create post. Please try again later.']);
        }
    }

    public function updateGrades(Request $request, Classes $class, GradingSystemService $gradingSystem, GradeEvaluationService $gradeEvaluation): RedirectResponse|JsonResponse
    {
        $this->assertFacultyOwnsClass($class);

        if ($class->isShs()) {
            return $this->shsBlockedResponse($request);
        }

        $school = $class->school_id ? School::query()->find($class->school_id) : null;
        $policy = $gradingSystem->ensureConfig($school);
        $isSymbolic = ($policy['input_type'] ?? 'numeric') === 'symbol';
        $componentKeys = collect($policy['components'])->pluck('key')->all();
        $decimalPlaces = max(0, min(4, (int) ($policy['decimal_places'] ?? 2)));

        $rules = [
            'grades' => ['required', 'array'],
            'grades.*.enrollment_id' => ['required', 'exists:class_enrollments,id'],
            'grades.*.symbol' => ['nullable', 'string', 'max:32'],
            'grades.*.components' => ['nullable', 'array'],
            'grades.*.prelim' => ['nullable', 'numeric'],
            'grades.*.midterm' => ['nullable', 'numeric'],
            'grades.*.final' => ['nullable', 'numeric'],
            'grades.*.finals' => ['nullable', 'numeric'],
            'grades.*.average' => ['nullable', 'numeric'],
        ];

        if (! $isSymbolic) {
            $minRule = 'min:'.((float) $policy['numeric_min']);
            $maxRule = 'max:'.((float) $policy['numeric_max']);
            $rules['grades.*.components.*'] = ['nullable', 'numeric', $minRule, $maxRule];
            $rules['grades.*.prelim'] = ['nullable', 'numeric', $minRule, $maxRule];
            $rules['grades.*.midterm'] = ['nullable', 'numeric', $minRule, $maxRule];
            $rules['grades.*.final'] = ['nullable', 'numeric', $minRule, $maxRule];
            $rules['grades.*.finals'] = ['nullable', 'numeric', $minRule, $maxRule];
            $rules['grades.*.average'] = ['nullable', 'numeric', $minRule, $maxRule];
        }

        $validated = $request->validate($rules);

        $enrollmentIds = collect($validated['grades'])
            ->pluck('enrollment_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $updatedCount = 0;
        $skippedLocked = 0;

        DB::transaction(function () use (
            $class,
            $validated,
            $enrollmentIds,
            $policy,
            $isSymbolic,
            $componentKeys,
            $decimalPlaces,
            $gradeEvaluation,
            &$updatedCount,
            &$skippedLocked,
        ): void {
            ClassEnrollment::acquireGradeWriteLock();

            $enrollments = ClassEnrollment::query()
                ->where('class_id', $class->id)
                ->whereIn('id', $enrollmentIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($validated['grades'] as $gradeData) {
                /** @var ClassEnrollment|null $enrollment */
                $enrollment = $enrollments->get((int) $gradeData['enrollment_id']);
                if (! $enrollment instanceof ClassEnrollment) {
                    continue;
                }

                if ($enrollment->isGradeLocked()) {
                    $skippedLocked++;

                    continue;
                }

                $updatedCount++;

                if ($isSymbolic) {
                    $symbol = $gradeData['symbol'] ?? null;
                    if ($symbol === null && isset($gradeData['components']['symbol'])) {
                        $symbol = (string) $gradeData['components']['symbol'];
                    }

                    $evaluation = $gradeEvaluation->evaluate($symbol, $policy);

                    $enrollment->update([
                        'prelim_grade' => null,
                        'midterm_grade' => null,
                        'finals_grade' => null,
                        'total_average' => null,
                        'grading_components' => null,
                        'grade_symbol' => $evaluation['symbol'] ?? ($symbol ? mb_strtoupper(mb_trim($symbol)) : null),
                        'grade_outcome' => $evaluation['outcome'],
                        'grade_quality_points' => $evaluation['quality_points'],
                        'grading_policy_version_id' => $policy['policy_version_id'] ?? null,
                    ]);

                    continue;
                }

                $incomingComponents = is_array($gradeData['components'] ?? null) ? $gradeData['components'] : [];
                $scores = collect($componentKeys)->mapWithKeys(function (string $key) use ($gradeData, $incomingComponents): array {
                    $value = $incomingComponents[$key] ?? $gradeData[$key] ?? null;
                    if ($value === null && $key === 'final') {
                        $value = $incomingComponents['finals'] ?? $gradeData['finals'] ?? null;
                    } elseif ($value === null && $key === 'finals') {
                        $value = $incomingComponents['final'] ?? $gradeData['final'] ?? null;
                    }

                    return [$key => $value];
                })->all();

                $evaluation = $gradeEvaluation->calculate($scores, $policy);
                $hasManualAverage = array_key_exists('average', $gradeData) && is_numeric($gradeData['average']);

                if ($hasManualAverage) {
                    $finalAverage = round((float) $gradeData['average'], $decimalPlaces);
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

                $prelimValue = $scores['prelim'] ?? $incomingComponents['prelim'] ?? $gradeData['prelim'] ?? null;
                $midtermValue = $scores['midterm'] ?? $incomingComponents['midterm'] ?? $gradeData['midterm'] ?? null;
                $finalsValue = $scores['final'] ?? $scores['finals'] ?? $incomingComponents['final'] ?? $incomingComponents['finals'] ?? $gradeData['final'] ?? $gradeData['finals'] ?? null;

                $enrollment->update([
                    'prelim_grade' => $prelimValue,
                    'midterm_grade' => $midtermValue,
                    'finals_grade' => $finalsValue,
                    'total_average' => $finalAverage,
                    'grading_components' => $evaluation['components'],
                    'grade_symbol' => $gradeSymbol,
                    'grade_outcome' => $gradeOutcome,
                    'grade_quality_points' => $gradeQualityPoints,
                    'grading_policy_version_id' => $policy['policy_version_id'] ?? null,
                ]);
            }
        });

        if ($updatedCount === 0 && $skippedLocked > 0) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => true,
                    'code' => 'GRADES_FINALIZED',
                    'message' => 'Grades have already been finalized or verified and cannot be edited.',
                ], 403);
            }

            return redirect()->back()->with('flash', [
                'error' => 'Grades have already been finalized and cannot be edited.',
            ]);
        }

        $message = $skippedLocked > 0
            ? sprintf('Grades updated (%d locked record%s skipped).', $skippedLocked, $skippedLocked === 1 ? '' : 's')
            : 'Grades updated successfully.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return redirect()->back()->with('flash', [
            'success' => $message,
        ]);
    }

    public function submitGrades(Request $request, Classes $class): RedirectResponse|JsonResponse
    {
        $this->assertFacultyOwnsClass($class);

        if ($class->isShs()) {
            return $this->shsBlockedResponse($request);
        }

        $validated = $request->validate([
            'term' => ['nullable', 'in:prelim,midterm,finals,final'],
        ]);

        $term = $validated['term'] ?? null;

        if ($term === null || in_array($term, ['final', 'finals'], true)) {
            app(\App\Services\Audit\AuditedGradeFinalization::class)->finalize($class, excludeVerified: false);
        }

        $message = $term ? ucfirst((string) $term).' grades submitted successfully.' : 'Grades submitted successfully.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return redirect()->back()->with('flash', [
            'success' => $message,
        ]);
    }

    public function updatePost(StoreClassPostRequest $request, Classes $class, ClassPost $post, ClassPostService $classPostService): RedirectResponse
    {
        $this->assertFacultyOwnsClass($class);

        if ($post->class_id !== $class->id) {
            abort(404);
        }

        try {
            $classPostService->updatePost(
                class: $class,
                post: $post,
                data: $request->validated(),
                uploadedFiles: $request->file('files', []),
                replaceFileAttachments: false,
                attachmentsProvided: $request->boolean('attachments_present') || $request->exists('attachments'),
            );

            return redirect()
                ->back()
                ->with('flash', [
                    'success' => 'Post updated.',
                ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Exception $e) {
            \Illuminate\Support\Facades\Log::error('Failed to update class post', [
                'post_id' => $post->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()
                ->back()
                ->withErrors(['error' => 'Unable to update post. Please try again later.']);
        }
    }

    public function destroyPost(Classes $class, ClassPost $post, ClassPostService $classPostService): RedirectResponse
    {
        $this->assertFacultyOwnsClass($class);

        if ($post->class_id !== $class->id) {
            abort(404);
        }

        try {
            $classPostService->deletePost($post);

            return redirect()
                ->back()
                ->with('flash', [
                    'success' => 'Post deleted.',
                ]);
        } catch (Exception $e) {
            \Illuminate\Support\Facades\Log::error('Failed to delete class post', [
                'post_id' => $post->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()
                ->back()
                ->withErrors(['error' => 'Unable to delete post.']);
        }
    }

    public function getSubmissions(Classes $class, ClassPost $post, ClassPostPayloadService $payloads): JsonResponse
    {
        $this->assertFacultyOwnsClass($class);

        if ($post->class_id !== $class->id) {
            abort(404);
        }

        $enrollments = ClassEnrollment::query()
            ->where('class_id', $class->id)
            ->with('student')
            ->tap(static fn ($q) => ClassEnrollment::applyActiveSeatFilter($q))
            ->get();

        $enrollmentByStudentId = $enrollments->keyBy('student_id');

        $submissions = $post->submissions()
            ->with(['student', 'attempts'])
            ->whereNotIn('status', ['unsubmitted', 'draft'])
            ->get()
            ->map(function (ClassPostSubmission $submission) use ($class, $payloads, $enrollmentByStudentId): array {
                $student = $submission->student;
                $serialized = $payloads->serializeSubmission($submission, (int) $class->id);
                $enrollment = $enrollmentByStudentId->get($submission->student_id);

                return [
                    ...$serialized,
                    'student_db_id' => $student?->id ?? $submission->student_id,
                    'enrollment_id' => $enrollment?->id,
                    'student_name' => $student?->full_name ?? 'Unknown',
                    'student_id' => $student?->student_type === \App\Enums\StudentType::SeniorHighSchool
                        ? ($student?->lrn ?? 'N/A')
                        : ($student?->student_id !== null ? (string) $student->student_id : 'N/A'),
                ];
            })
            ->values();

        $activeStudentIds = $submissions->pluck('student_db_id')->filter()->map(static fn (mixed $id): int => (int) $id)->all();
        $assignedIds = collect($post->assigned_student_ids ?? [])
            ->filter(static fn (mixed $id): bool => is_numeric($id))
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $missingStudents = $enrollments
            ->filter(function (ClassEnrollment $enrollment) use ($post, $assignedIds, $activeStudentIds): bool {
                if ($post->audience_mode === 'specific_students' && ! in_array((int) $enrollment->id, $assignedIds, true)) {
                    return false;
                }

                return $enrollment->student !== null && ! in_array((int) $enrollment->student_id, $activeStudentIds, true);
            })
            ->map(function (ClassEnrollment $enrollment): array {
                $student = $enrollment->student;

                return [
                    'enrollment_id' => (int) $enrollment->id,
                    'student_db_id' => (int) $enrollment->student_id,
                    'student_id' => $student?->student_type === \App\Enums\StudentType::SeniorHighSchool
                        ? ($student?->lrn ?? 'N/A')
                        : ($student?->student_id !== null ? (string) $student->student_id : 'N/A'),
                    'student_name' => $student?->full_name ?? "Student #{$enrollment->student_id}",
                    'email' => $student?->email,
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'submissions' => $submissions->all(),
            'missing_students' => $missingStudents,
            'submission_count' => $submissions->count(),
            'graded_count' => $submissions->filter(static fn (array $s): bool => $s['points'] !== null || ($s['is_excused'] ?? false))->count(),
        ]);
    }

    public function updatePostStatus(Request $request, Classes $class, ClassPost $post, ClassPostService $classPostService): RedirectResponse
    {
        $this->assertFacultyOwnsClass($class);

        if ($post->class_id !== $class->id) {
            abort(404);
        }

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:backlog,in_progress,review,done,blocked'],
        ]);

        $classPostService->updateWorkflowStatus($post, (string) $validated['status']);

        return redirect()
            ->back()
            ->with('flash', [
                'success' => 'Assignment status updated.',
            ]);
    }

    public function gradeSubmission(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassPostSubmission $submission,
        SubmissionGradingService $gradingService,
        GradingSystemService $gradingSystem,
    ): RedirectResponse|JsonResponse {
        $this->assertFacultyOwnsClass($class);

        if ($post->class_id !== $class->id || $submission->class_post_id !== $post->id) {
            abort(404);
        }

        $validated = $request->validate([
            'points' => ['nullable', 'numeric', 'min:0'],
            'attempt_number' => ['nullable', 'integer', 'min:1'],
            'feedback' => ['nullable', 'string', 'max:5000'],
            'is_excused' => ['nullable', 'boolean'],
            'rubric_scores' => ['nullable', 'array'],
            'rubric_scores.*.criterion_index' => ['nullable', 'integer', 'min:0'],
            'rubric_scores.*.title' => ['nullable', 'string', 'max:255'],
            'rubric_scores.*.points' => ['required_with:rubric_scores', 'numeric', 'min:0'],
            'rubric_scores.*.max_points' => ['nullable', 'numeric', 'min:0'],
            'rubric_scores.*.level_title' => ['nullable', 'string', 'max:255'],
        ]);

        $isExcused = (bool) ($validated['is_excused'] ?? false);
        $config = ClassGradingConfig::query()->where('class_id', $class->id)->first();
        $scoreEntryMode = $config?->score_entry_mode instanceof BackedEnum
            ? (string) $config->score_entry_mode->value
            : ($config?->score_entry_mode ?? null);
        $school = $class->school_id ? School::query()->find($class->school_id) : null;
        $policy = $gradingSystem->getConfig($school);

        $graded = $gradingService->grade(
            submission: $submission,
            points: $isExcused ? null : (isset($validated['points']) ? (float) $validated['points'] : null),
            feedback: $validated['feedback'] ?? null,
            updateFeedback: array_key_exists('feedback', $validated),
            isExcused: $isExcused,
            rubricScores: $validated['rubric_scores'] ?? null,
            scoreEntryMode: $scoreEntryMode,
            expectedAttemptNumber: isset($validated['attempt_number']) ? (int) $validated['attempt_number'] : null,
            gradingPolicy: $policy,
        );

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $isExcused ? 'Submission marked excused.' : 'Submission graded.',
                'data' => app(ClassPostPayloadService::class)->serializeSubmission($graded, (int) $class->id),
            ]);
        }

        return redirect()
            ->back()
            ->with('flash', [
                'success' => $isExcused ? 'Submission marked excused.' : 'Submission graded.',
            ]);
    }

    public function excuseSubmission(
        Request $request,
        Classes $class,
        ClassPost $post,
        SubmissionGradingService $gradingService,
        GradingSystemService $gradingSystem,
    ): RedirectResponse|JsonResponse {
        $this->assertFacultyOwnsClass($class);

        if ((int) $post->class_id !== (int) $class->id) {
            abort(404);
        }

        $validated = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'is_excused' => ['nullable', 'boolean'],
            'points' => ['nullable', 'numeric', 'min:0'],
            'feedback' => ['nullable', 'string', 'max:5000'],
        ]);

        $studentId = (int) $validated['student_id'];
        $enrollment = ClassEnrollment::query()
            ->where('class_id', $class->id)
            ->where('student_id', $studentId)
            ->tap(static fn ($q) => ClassEnrollment::applyActiveSeatFilter($q))
            ->first();

        if (! $enrollment instanceof ClassEnrollment) {
            throw ValidationException::withMessages([
                'student_id' => 'Student is not actively enrolled in this class.',
            ]);
        }

        if (! app(ClassPostPolicy::class)->isVisibleToEnrollment($post, $enrollment)) {
            throw ValidationException::withMessages([
                'student_id' => 'This classwork is not assigned to the selected student.',
            ]);
        }

        $student = Student::query()->findOrFail($studentId);
        $isExcused = array_key_exists('is_excused', $validated) ? (bool) $validated['is_excused'] : true;
        $feedback = $validated['feedback'] ?? null;

        $submission = DB::transaction(function () use ($isExcused, $gradingService, $class, $post, $student, $feedback, $validated, $gradingSystem): ClassPostSubmission {
            Classes::query()->whereKey($class->id)->lockForUpdate()->firstOrFail();

            if ($isExcused) {
                $submission = $gradingService->excuseMissingStudent($class, $post, $student, $feedback);
            } else {
                $points = isset($validated['points']) ? (float) $validated['points'] : 0.0;
                $submission = ClassPostSubmission::query()->firstOrCreate(
                    [
                        'class_post_id' => $post->id,
                        'student_id' => $student->id,
                    ],
                    [
                        'content' => null,
                        'attachments' => [],
                        'status' => 'graded',
                        'attempt_number' => 1,
                        'is_late' => true,
                        'is_excused' => false,
                        'submitted_at' => now(),
                        'graded_at' => now(),
                    ],
                );

                $config = ClassGradingConfig::query()->where('class_id', $class->id)->first();
                $scoreEntryMode = $config?->score_entry_mode instanceof BackedEnum
                    ? (string) $config->score_entry_mode->value
                    : ($config?->score_entry_mode ?? null);
                $school = $class->school_id ? School::query()->find($class->school_id) : null;

                $submission = $gradingService->grade(
                    submission: $submission,
                    points: $points,
                    feedback: $feedback,
                    updateFeedback: $feedback !== null,
                    isExcused: false,
                    scoreEntryMode: $scoreEntryMode,
                    gradingPolicy: $gradingSystem->getConfig($school),
                    allowUnsubmitted: true,
                );
            }

            return $submission;
        });

        $message = $isExcused ? 'Student marked excused.' : 'Score recorded.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'data' => app(ClassPostPayloadService::class)->serializeSubmission($submission, (int) $class->id),
            ]);
        }

        return redirect()->back()->with('flash', ['success' => $message]);
    }

    public function storeTopic(Request $request, Classes $class, ClassTopicService $topicService): RedirectResponse|JsonResponse
    {
        $this->assertFacultyOwnsClass($class);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_collapsed' => ['nullable', 'boolean'],
        ]);

        $topic = $topicService->create($class, $validated);
        $payload = [
            'id' => (int) $topic->id,
            'class_id' => (int) $topic->class_id,
            'title' => (string) $topic->title,
            'description' => $topic->description,
            'sort_order' => (int) $topic->sort_order,
            'is_collapsed' => (bool) $topic->is_collapsed,
        ];

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Topic created.',
                'data' => $payload,
                'topic' => $payload,
            ], 201);
        }

        return redirect()->back()->with('flash', ['success' => 'Topic created.']);
    }

    public function updateTopic(Request $request, Classes $class, ClassTopic $topic, ClassTopicService $topicService): RedirectResponse|JsonResponse
    {
        $this->assertFacultyOwnsClass($class);

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_collapsed' => ['nullable', 'boolean'],
        ]);

        $updated = $topicService->update($class, $topic, $validated);
        $payload = [
            'id' => (int) $updated->id,
            'class_id' => (int) $updated->class_id,
            'title' => (string) $updated->title,
            'description' => $updated->description,
            'sort_order' => (int) $updated->sort_order,
            'is_collapsed' => (bool) $updated->is_collapsed,
        ];

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Topic updated.', 'data' => $payload]);
        }

        return redirect()->back()->with('flash', ['success' => 'Topic updated.']);
    }

    public function destroyTopic(Request $request, Classes $class, ClassTopic $topic, ClassTopicService $topicService): RedirectResponse|JsonResponse
    {
        $this->assertFacultyOwnsClass($class);

        $topicService->delete($class, $topic);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Topic deleted.']);
        }

        return redirect()->back()->with('flash', ['success' => 'Topic deleted.']);
    }

    public function reorderTopics(Request $request, Classes $class, ClassTopicService $topicService): RedirectResponse|JsonResponse
    {
        $this->assertFacultyOwnsClass($class);

        $validated = $request->validate([
            'topic_ids' => ['required', 'array'],
            'topic_ids.*' => ['integer'],
        ]);

        $topics = $topicService->reorder($class, $validated['topic_ids']);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Topics reordered.', 'data' => $topics]);
        }

        return redirect()->back()->with('flash', ['success' => 'Topics reordered.']);
    }

    public function storeComment(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassPostPolicy $postPolicy,
        ClassCommentService $commentService,
    ): RedirectResponse|JsonResponse {
        $this->assertFacultyOwnsClass($class);

        /** @var User $user */
        $user = Auth::user();

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'visibility' => ['nullable', 'string', 'in:class,private'],
            'student_id' => ['nullable', 'integer'],
        ]);

        $comment = $commentService->create($class, $post, $user, $postPolicy, $validated);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Comment posted.', 'data' => $comment], 201);
        }

        return redirect()->back()->with('flash', ['success' => 'Comment posted.']);
    }

    public function destroyComment(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassComment $comment,
        ClassPostPolicy $postPolicy,
        ClassCommentService $commentService,
    ): RedirectResponse|JsonResponse {
        $this->assertFacultyOwnsClass($class);

        /** @var User $user */
        $user = Auth::user();
        $commentService->delete($class, $post, $comment, $user, $postPolicy);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Comment deleted.']);
        }

        return redirect()->back()->with('flash', ['success' => 'Comment removed.']);
    }

    public function getClassGradingSetup(Classes $class, ClassGradingService $classGradingService): JsonResponse
    {
        $this->assertFacultyOwnsClass($class);

        $setup = $classGradingService->getSetup($class);

        return response()->json([
            'data' => $setup,
            'setup' => $setup,
        ]);
    }

    public function updateClassGradingSetup(
        Request $request,
        Classes $class,
        ClassGradingService $classGradingService,
    ): RedirectResponse|JsonResponse {
        $this->assertFacultyOwnsClass($class);

        $validated = $request->validate([
            'preset_key' => ['nullable', 'string', 'in:deped_shs,college_standard,custom'],
            'score_entry_mode' => ['nullable', 'string', 'in:raw_points,percentage,school_scale'],
            'transmutation_enabled' => ['nullable', 'boolean'],
            'transmutation_table' => ['nullable', 'array'],
            'drop_lowest_enabled' => ['nullable', 'boolean'],
            'treat_missing_as_zero' => ['nullable', 'boolean'],
            'allow_excused' => ['nullable', 'boolean'],
            'categories' => ['required', 'array', 'min:1'],
            'categories.*.id' => ['nullable', 'integer'],
            'categories.*.key' => ['nullable', 'string', 'max:50'],
            'categories.*.label' => ['required', 'string', 'max:100'],
            'categories.*.weight' => ['required', 'numeric', 'min:0', 'max:100'],
            'categories.*.drop_lowest_count' => ['nullable', 'integer', 'min:0', 'max:20'],
            'categories.*.sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        /** @var User|null $actor */
        $actor = Auth::user();
        $setup = $classGradingService->updateSetup($class, $validated, $actor);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Class grading setup saved.',
                'data' => $setup,
                'setup' => $setup,
            ]);
        }

        return redirect()->back()->with('flash', ['success' => 'Class grading setup saved.']);
    }

    public function previewSyncFromClasswork(
        Request $request,
        Classes $class,
        ClassGradingService $classGradingService,
    ): JsonResponse {
        $this->assertFacultyOwnsClass($class);

        $termPeriodKey = (string) $request->query('term_period_key', 'final');
        $preview = $classGradingService->previewSync($class, $termPeriodKey);

        return response()->json(['data' => $preview]);
    }

    public function syncFromClasswork(
        Request $request,
        Classes $class,
        ClassGradingService $classGradingService,
    ): RedirectResponse|JsonResponse {
        $this->assertFacultyOwnsClass($class);

        if ($class->isShs()) {
            return $this->shsBlockedResponse($request);
        }

        $validated = $request->validate([
            'term_period_key' => ['required', 'string', 'max:40'],
            'enrollment_ids' => ['nullable', 'array'],
            'enrollment_ids.*' => ['integer'],
        ]);

        /** @var User|null $actor */
        $actor = Auth::user();

        try {
            $result = $classGradingService->syncToOfficial(
                class: $class,
                termPeriodKey: (string) $validated['term_period_key'],
                enrollmentIds: $validated['enrollment_ids'] ?? null,
                actor: $actor,
            );
        } catch (AccessDeniedHttpException $e) {
            return $this->shsBlockedResponse($request, $e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Proposed classwork grades synced to official sheet.',
                'data' => $result,
            ]);
        }

        return redirect()->back()->with('flash', ['success' => 'Proposed classwork grades synced to official sheet.']);
    }

    public function storeAttendanceSession(StoreAttendanceSessionRequest $request, Classes $class): RedirectResponse
    {
        $faculty = $this->assertFacultyOwnsClass($class);

        $data = $request->validated();

        $scheduleModel = $class->schedules()->whereKey($data['schedule_id'])->first();

        if (! $scheduleModel) {
            throw ValidationException::withMessages([
                'schedule_id' => 'The selected schedule is not part of this class.',
            ]);
        }

        $sessionDate = Carbon::parse($data['session_date']);
        $expectedDay = ucfirst(mb_strtolower((string) $scheduleModel->day_of_week ?? ''));
        $selectedDay = $sessionDate->format('l');

        if ($expectedDay !== $selectedDay) {
            throw ValidationException::withMessages([
                'session_date' => sprintf('Selected date must fall on %s to match the schedule.', $expectedDay),
            ]);
        }

        if ($class->start_date && $sessionDate->lt($class->start_date)) {
            throw ValidationException::withMessages([
                'session_date' => 'Date must be on or after the class start date.',
            ]);
        }

        $session = $class->attendanceSessions()->create([
            'schedule_id' => $scheduleModel->id,
            'session_date' => $sessionDate->toDateString(),
            'starts_at' => $scheduleModel->start_time,
            'ends_at' => $scheduleModel->end_time,
            'topic' => $data['topic'] ?? null,
            'notes' => $data['notes'] ?? null,
            'taken_by' => $faculty->id,
            'is_no_meeting' => (bool) ($data['is_no_meeting'] ?? false),
            'no_meeting_reason' => $data['no_meeting_reason'] ?? null,
            'summary' => $this->emptyStatusSummary(),
        ]);

        $defaultStatus = AttendanceStatus::tryFrom($data['default_status'] ?? '') ?? AttendanceStatus::Present;
        $shouldPrefill = array_key_exists('mark_all', $data) ? (bool) $data['mark_all'] : true;

        if ($session->is_no_meeting) {
            return redirect()
                ->back()
                ->with('flash', [
                    'success' => 'Marked as no meeting for this schedule.',
                ]);
        }

        $records = $class->class_enrollments()
            ->with('student')
            ->get()
            ->map(function (ClassEnrollment $enrollment) use ($class, $faculty, $session, $defaultStatus, $shouldPrefill): array {
                $initialStatus = $shouldPrefill ? $defaultStatus : AttendanceStatus::Absent;

                return [
                    'class_attendance_session_id' => $session->id,
                    'class_enrollment_id' => $enrollment->id,
                    'class_id' => $class->id,
                    'student_id' => $enrollment->student?->id,
                    'status' => $initialStatus->value,
                    'marked_by' => $faculty->id,
                    'marked_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            })
            ->all();

        if ($records !== []) {
            DB::transaction(function () use ($records): void {
                foreach ($records as $record) {
                    (new ClassAttendanceRecord)->forceFill($record)->save();
                }
            });
        }

        $this->updateSessionSummary($session->fresh(['records']));

        return redirect()
            ->back()
            ->with('flash', [
                'success' => 'Attendance session created.',
            ]);
    }

    public function updateAttendanceSession(UpdateAttendanceSessionRequest $request, Classes $class, ClassAttendanceSession $session): RedirectResponse
    {
        $this->assertFacultyOwnsClass($class);
        $this->assertSessionBelongsToClass($class, $session);

        $data = $request->validated();

        $session->fill([
            'topic' => $data['topic'] ?? $session->topic,
            'notes' => $data['notes'] ?? $session->notes,
            'starts_at' => $data['starts_at'] ?? $session->starts_at,
            'ends_at' => $data['ends_at'] ?? $session->ends_at,
        ]);

        if (array_key_exists('lock_session', $data)) {
            $session->is_locked = (bool) $data['lock_session'];
            $session->locked_at = $session->is_locked ? now() : null;
        }

        $session->save();

        return redirect()
            ->back()
            ->with('flash', [
                'success' => 'Attendance session updated.',
            ]);
    }

    public function updateAttendanceRecords(UpdateAttendanceRecordsRequest $request, Classes $class, ClassAttendanceSession $session): RedirectResponse
    {
        $faculty = $this->assertFacultyOwnsClass($class);
        $this->assertSessionBelongsToClass($class, $session);

        if ($session->is_locked) {
            return redirect()
                ->back()
                ->with('flash', [
                    'error' => 'Attendance session is locked.',
                ]);
        }

        $payload = collect($request->validated()['records'])
            ->keyBy('class_enrollment_id');

        $records = $session->records()
            ->whereIn('class_enrollment_id', $payload->keys())
            ->get();

        foreach ($records as $record) {
            $attributes = $payload->get($record->class_enrollment_id);

            $record->fill([
                'status' => $attributes['status'],
                'remarks' => $attributes['remarks'] ?? $record->remarks,
                'marked_at' => now(),
                'marked_by' => $faculty->id,
            ])->save();
        }

        $this->updateSessionSummary($session->fresh(['records']));

        return redirect()
            ->back()
            ->with('flash', [
                'success' => 'Attendance updated.',
            ]);
    }

    public function destroyAttendanceSession(Classes $class, ClassAttendanceSession $session): RedirectResponse
    {
        $this->assertFacultyOwnsClass($class);
        $this->assertSessionBelongsToClass($class, $session);

        DB::transaction(function () use ($session): void {
            $session->records()->get()->each(fn (ClassAttendanceRecord $record) => $record->delete());
            $session->delete();
        });

        return redirect()
            ->back()
            ->with('flash', [
                'success' => 'Attendance session removed.',
            ]);
    }

    public function updateSettings(Request $request, Classes $class): RedirectResponse
    {
        $user = Auth::user();

        if (! $user instanceof User || ! $user->isFaculty()) {
            abort(403);
        }

        /** @var Faculty|null $faculty */
        $faculty = Faculty::where('email', $user->email)->first();

        if (! $faculty || $class->faculty_id !== $faculty->id) {
            abort(403);
        }

        $data = $request->validate([
            'accent_color' => ['required', 'string', 'max:50'],
            'background_color' => ['required', 'string', 'max:50'],
            'banner_image' => ['nullable', 'string', 'max:500'],
            'enable_announcements' => ['required', 'boolean'],
            'enable_grade_visibility' => ['required', 'boolean'],
            'enable_attendance_tracking' => ['required', 'boolean'],
            'enable_online_resources' => ['sometimes', 'boolean'],
            'allow_late_submissions' => ['required', 'boolean'],
            'enable_discussion_board' => ['required', 'boolean'],
            'notify_students_on_schedule_changes' => ['required', 'boolean'],
            'start_date' => ['nullable', 'date'],
        ]);

        $class->settings = array_merge(
            $class->settings ?? Classes::getDefaultSettings(),
            $data,
        );

        if ($request->filled('start_date')) {
            $class->start_date = Carbon::parse($request->input('start_date'))->toDateString();
        }

        $class->save();

        return redirect()
            ->back()
            ->with('flash', [
                'success' => 'Class settings updated.',
                'class_settings' => $class->settings,
            ]);
    }

    public function updateSchedules(UpdateClassSchedulesRequest $request, Classes $class): RedirectResponse
    {
        $this->assertFacultyOwnsClass($class);

        $validated = $request->validated();

        /** @var array<int, array<string, mixed>> $incoming */
        $incoming = $validated['schedules'] ?? [];

        $notificationService = app(\App\Services\ClassScheduleChangeNotificationService::class);
        $oldSnapshot = $notificationService->snapshot($class);

        $existingSchedules = $class->schedules()->withTrashed()->get()->keyBy('id');
        $keptIds = [];

        foreach ($incoming as $scheduleData) {
            $scheduleId = $scheduleData['id'] ?? null;

            if ($scheduleId !== null) {
                $schedule = $existingSchedules->get((int) $scheduleId);

                if (! $schedule) {
                    throw ValidationException::withMessages([
                        'schedules' => 'One or more schedules could not be found for this class.',
                    ]);
                }

                $schedule->forceFill([
                    'day_of_week' => $scheduleData['day_of_week'],
                    'start_time' => $scheduleData['start_time'],
                    'end_time' => $scheduleData['end_time'],
                    'room_id' => isset($scheduleData['room_id']) ? (int) $scheduleData['room_id'] : null,
                    'delivery_mode' => $scheduleData['delivery_mode'],
                ]);

                if (method_exists($schedule, 'restore') && method_exists($schedule, 'trashed') && $schedule->trashed()) {
                    $schedule->restore();
                }

                $schedule->save();
                $keptIds[] = $schedule->id;

                continue;
            }

            $newSchedule = $class->schedules()->create([
                'day_of_week' => $scheduleData['day_of_week'],
                'start_time' => $scheduleData['start_time'],
                'end_time' => $scheduleData['end_time'],
                'room_id' => isset($scheduleData['room_id']) ? (int) $scheduleData['room_id'] : null,
                'delivery_mode' => $scheduleData['delivery_mode'],
            ]);

            $keptIds[] = $newSchedule->id;
        }

        $class->schedules()
            ->whereNotIn('id', $keptIds)
            ->get()->each(fn (\App\Models\Schedule $schedule) => $schedule->delete());

        $class->unsetRelation('schedules');
        $class->unsetRelation('Schedule');
        $notificationService->notifyIfChanged(
            $class,
            $oldSnapshot,
            Auth::user() instanceof User ? Auth::user() : null
        );

        return redirect()
            ->back()
            ->with('flash', [
                'success' => 'Schedules updated.',
            ]);
    }

    public function searchStudents(Request $request, Classes $class): JsonResponse
    {
        $this->assertFacultyOwnsClass($class);

        $query = $request->input('query');
        if (! $query || mb_strlen((string) $query) < 2) {
            return response()->json(['students' => []]);
        }

        // Search students by name or ID
        // Filter by student type to match class classification
        $classificationMap = [
            'college' => \App\Enums\StudentType::College,
            'shs' => \App\Enums\StudentType::SeniorHighSchool, // Assuming 'shs' maps to SeniorHighSchool
        ];

        $targetType = $classificationMap[$class->classification] ?? null;

        $students = Student::query()
            ->where(function ($q) use ($query): void {
                $q->where('first_name', 'like', "%{$query}%")
                    ->orWhere('last_name', 'like', "%{$query}%")
                    ->orWhere('lrn', 'like', "%{$query}%")
                    ->orWhere('student_id', 'like', "%{$query}%")
                    ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$query}%"]);
            })
            ->when($targetType, function ($q) use ($targetType): void {
                $q->where('student_type', $targetType->value);
            })
            ->limit(10)
            ->get();

        // Get current academic period settings
        $settings = app(\App\Services\GeneralSettingsService::class);
        $schoolYear = $settings->getCurrentSchoolYearString();
        $semester = $settings->getCurrentSemester();

        $results = $students->map(function ($student) use ($class, $schoolYear, $semester): array {
            // Check if already in this class
            $inThisClass = $class->class_enrollments()
                ->where('student_id', $student->id)
                ->exists();

            // Check if in another section of the same subject
            $otherSection = ClassEnrollment::query()
                ->where('student_id', $student->id)
                ->where('class_id', '!=', $class->id)
                ->whereHas('class', function ($q) use ($class, $schoolYear, $semester): void {
                    $q->where('subject_code', $class->subject_code)
                        ->where('school_year', $schoolYear)
                        ->where('semester', $semester);
                })
                ->with('class')
                ->first();

            // Check if has subject enrollment
            $hasSubjectEnrollment = \App\Models\SubjectEnrollment::query()
                ->where('student_id', $student->id)
                ->where('school_year', $schoolYear)
                ->where('semester', $semester)
                ->where(function ($q) use ($class): void {
                    $q->whereHas('subject', function ($sq) use ($class): void {
                        $sq->where('code', $class->subject_code);
                    })
                        ->orWhere('external_subject_code', $class->subject_code);
                })
                ->exists();

            // Get current enrolled subjects
            $currentSubjects = \App\Models\SubjectEnrollment::query()
                ->where('student_id', $student->id)
                ->where('school_year', $schoolYear)
                ->where('semester', $semester)
                ->with('subject')
                ->get()
                ->map(fn ($se): array => [
                    'code' => $se->subject ? $se->subject->code : $se->external_subject_code,
                    'title' => $se->subject ? $se->subject->title : $se->external_subject_title,
                ]);

            return [
                'id' => $student->id,
                'name' => $student->full_name,
                'student_id' => $student->student_id,
                'email' => $student->email,
                'avatar' => $student->profile_url,
                'status' => [
                    'in_this_class' => $inThisClass,
                    'in_other_section' => $otherSection ? $otherSection->class->section : null,
                    'has_subject_enrollment' => $hasSubjectEnrollment,
                ],
                'current_subjects' => $currentSubjects,
            ];
        });

        return response()->json(['students' => $results]);
    }

    public function storeStudent(Request $request, Classes $class): RedirectResponse
    {
        $this->assertFacultyOwnsClass($class);

        $validated = $request->validate([
            'student_id' => ['required', 'exists:students,id'],
        ]);

        $student = Student::findOrFail($validated['student_id']);

        // Prevent duplicates in THIS class
        $exists = $class->class_enrollments()
            ->where('student_id', $student->id)
            ->exists();

        if ($exists) {
            return redirect()->back()->with('flash', [
                'error' => 'Student is already enrolled in this class.',
            ]);
        }

        // Create enrollment
        $class->class_enrollments()->create([
            'student_id' => $student->id,
            'status' => true,
        ]);

        return redirect()->back()->with('flash', [
            'success' => "Student {$student->full_name} added to the class successfully.",
        ]);
    }

    /**
     * Get available SHS strands for dropdown selection.
     */
    public function getShsStrands(Classes $class): JsonResponse
    {
        $this->assertFacultyOwnsClass($class);

        $strands = \App\Models\ShsStrand::query()
            ->with('track')
            ->get()
            ->map(fn ($strand): array => [
                'id' => $strand->id,
                'name' => $strand->strand_name,
                'track' => $strand->track?->track_name ?? 'N/A',
            ]);

        return response()->json(['strands' => $strands]);
    }

    /**
     * Create a new SHS student and optionally enroll in the class.
     */
    public function storeSHSStudent(Request $request, Classes $class): RedirectResponse
    {
        $this->assertFacultyOwnsClass($class);

        // Validate this is an SHS class
        if ($class->classification !== 'shs') {
            return redirect()->back()->with('flash', [
                'error' => 'This class is not an SHS class.',
            ]);
        }

        $validated = $request->validate([
            'lrn' => ['required', 'string', 'max:20', 'unique:shs_students,student_lrn'],
            'last_name' => ['required', 'string', 'max:100'],
            'first_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'birth_date' => ['required', 'date', 'before_or_equal:today'],
            'gender' => ['required', 'in:male,female,other,prefer_not_to_say'],
            'contact' => ['nullable', 'string', 'max:20'],
            'strand_id' => ['required', 'exists:shs_strands,id'],
            'grade_level' => ['required', 'in:11,12'],
            'enroll_in_class' => ['boolean'],
        ]);

        DB::beginTransaction();

        try {
            $studentId = app(\App\Services\IdentifierGenerator::class)->assignForNewStudent([
                'student_type' => \App\Enums\StudentType::SeniorHighSchool->value,
                'academic_year' => $validated['grade_level'],
                'lrn' => $validated['lrn'],
            ]);
            if (! app(\App\Services\StudentConfigurationService::class)->externalFor(\App\Enums\StudentType::SeniorHighSchool->value)['enabled']) {
                throw ValidationException::withMessages(['lrn' => 'This school does not collect an SHS LRN through this form. Create the student using the administrator form.']);
            }
            // Get the strand to find its track
            $strand = \App\Models\ShsStrand::findOrFail($validated['strand_id']);

            // Create the SHS student record
            $shsStudent = \App\Models\ShsStudent::create([
                'student_lrn' => $validated['lrn'],
                'fullname' => mb_trim("{$validated['last_name']}, {$validated['first_name']} ".($validated['middle_name'] ?? '')),
                'student_contact' => $validated['contact'] ?? null,
                'strand_id' => $validated['strand_id'],
                'track_id' => $strand->track_id,
                'grade_level' => $validated['grade_level'],
                'gender' => $validated['gender'],
                'civil_status' => 'Single', // Default value
                'nationality' => 'Filipino', // Default value
            ]);

            // Also create a record in the main students table for class enrollment compatibility
            $student = Student::create([
                'student_id' => $studentId,
                'lrn' => $validated['lrn'],
                'student_type' => \App\Enums\StudentType::SeniorHighSchool->value,
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'middle_name' => $validated['middle_name'] ?? null,
                'phone' => $validated['contact'] ?? null,
                'shs_strand_id' => $validated['strand_id'],
                'shs_track_id' => $strand->track_id,
                'academic_year' => $validated['grade_level'],
                'status' => \App\Enums\StudentStatus::Enrolled->value,
                'gender' => $validated['gender'],
                'civil_status' => 'Single',
                'nationality' => 'Filipino',
            ]);

            // Optionally enroll in the class
            if ($validated['enroll_in_class'] ?? true) {
                $enrollment = ClassEnrollment::withTrashed()->updateOrCreate([
                    'class_id' => $class->id,
                    'student_id' => $student->id,
                ], [
                    'status' => true,
                ]);

                if ($enrollment->trashed()) {
                    $enrollment->restore();

                    $enrollment->forceFill([
                        'status' => true,
                    ])->save();
                }
            }

            DB::commit();

            return redirect()->back()->with('flash', [
                'success' => "SHS student {$student->full_name} created and enrolled successfully.",
            ]);
        } catch (ValidationException $e) {
            DB::rollBack();

            throw $e;
        } catch (Exception $e) {
            DB::rollBack();

            return redirect()->back()->with('flash', [
                'error' => 'Failed to create student: '.$e->getMessage(),
            ]);
        }
    }

    public function removeStudent(Classes $class, Student $student): RedirectResponse
    {
        $this->assertFacultyOwnsClass($class);

        $enrollment = $class->class_enrollments()
            ->where('student_id', $student->id)
            ->first();

        if ($enrollment) {
            $enrollment->delete();

            return redirect()->back()->with('flash', [
                'success' => "Student {$student->full_name} removed from the class.",
            ]);
        }

        return redirect()->back()->with('flash', [
            'error' => 'Student is not enrolled in this class.',
        ]);
    }

    public function requestMove(Request $request, Classes $class, Student $student): RedirectResponse
    {
        $this->assertFacultyOwnsClass($class);
        // Logic to request move (Notifications)
        // For now, we'll implementing finding the target class based on section?
        // User said: "request the faculty who handles Section B to move that student from A to B"
        // So we need to know WHICH class is "Section B".
        // I'll assume we pass a target_class_id or we find it.
        // Let's validate target_class_id from request.

        $validated = $request->validate([
            'target_class_id' => ['required', 'exists:classes,id'],
        ]);

        $targetClass = Classes::findOrFail($validated['target_class_id']);

        if ($targetClass->subject_code !== $class->subject_code) {
            return redirect()->back()->with('flash', ['error' => 'Target class must be the same subject.']);
        }

        $isEnrolled = ClassEnrollment::query()
            ->where('class_id', $class->id)
            ->where('student_id', $student->id)
            ->exists();

        if (! $isEnrolled) {
            return redirect()->back()->with('flash', ['error' => 'Student is not enrolled in the source class.']);
        }

        $transferToken = Str::random(40);
        \Illuminate\Support\Facades\Cache::put(
            "class_transfer:{$transferToken}",
            [
                'source_class_id' => (string) $class->id,
                'target_class_id' => (string) $targetClass->id,
                'student_id' => (string) $student->id,
                'requested_by_faculty_id' => (string) $class->faculty_id,
            ],
            now()->addDays(7),
        );

        $acceptUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'faculty.classes.students.move.accept',
            now()->addDays(7),
            [
                'class' => $class->id,
                'student' => $student->id,
                'target_class' => $targetClass->id,
                'token' => $transferToken,
            ],
        );

        // Send Notification to Target Faculty's portal User account (falling back to Faculty if none exists)
        $targetRecipient = User::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $targetClass->faculty->email))])
            ->first() ?? $targetClass->faculty;

        \Filament\Notifications\Notification::make()
            ->title('Student Transfer Request')
            ->body("Faculty {$class->faculty->full_name} requests to transfer student {$student->full_name} from {$class->section} to your section {$targetClass->section}.")
            ->actions([
                Action::make('accept')
                    ->button()
                    ->url($acceptUrl, shouldOpenInNewTab: false)
                    ->postToUrl()
                    ->markAsRead(),
                Action::make('decline')
                    ->color('danger')
                    ->close(),
            ])
            ->sendToDatabase($targetRecipient);

        return redirect()->back()->with('flash', [
            'success' => 'Transfer request sent to '.$targetClass->faculty->full_name,
        ]);
    }

    public function acceptMove(Request $request, Classes $class, Student $student, Classes $targetClass): RedirectResponse
    {
        // Verified Faculty Logic: Ensure the CURRENT user is the TARGET faculty
        $currentFaculty = $this->resolveFacultyOrAbort();
        if ((string) $targetClass->faculty_id !== (string) $currentFaculty->id) {
            abort(403, 'You are not authorized to accept this transfer.');
        }

        // Require a valid signed transfer request originated by the source faculty
        if (! $request->hasValidSignature()) {
            abort(403, 'Invalid or expired transfer request.');
        }

        $token = (string) ($request->input('token') ?? $request->query('token', ''));
        if ($token === '') {
            abort(403, 'Missing transfer request token.');
        }

        $pending = \Illuminate\Support\Facades\Cache::pull("class_transfer:{$token}");

        if (
            ! is_array($pending)
            || ($pending['source_class_id'] ?? null) !== (string) $class->id
            || ($pending['target_class_id'] ?? null) !== (string) $targetClass->id
            || ($pending['student_id'] ?? null) !== (string) $student->id
            || ($pending['requested_by_faculty_id'] ?? null) !== (string) $class->faculty_id
        ) {
            abort(403, 'This transfer request is invalid, expired, or has already been processed.');
        }

        // Move the student
        // 1. Find source enrollment
        $sourceEnrollment = ClassEnrollment::where('class_id', $class->id)
            ->where('student_id', $student->id)
            ->first();

        if (! $sourceEnrollment) {
            return redirect()->route('faculty.classes.show', $targetClass)->with('flash', ['error' => 'Student is no longer in the source class.']);
        }

        // 2. Update to new class
        $sourceEnrollment->update([
            'class_id' => $targetClass->id,
        ]);

        // 3. Notify Source Faculty's portal User account
        $sourceRecipient = User::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $class->faculty->email))])
            ->first() ?? $class->faculty;

        \Filament\Notifications\Notification::make()
            ->title('Transfer Accepted')
            ->body("Your request to transfer {$student->full_name} to {$targetClass->section} has been accepted.")
            ->success()
            ->sendToDatabase($sourceRecipient);

        return redirect()->route('faculty.classes.show', $targetClass)->with('flash', [
            'success' => "Student {$student->full_name} transferred successfully.",
        ]);
    }

    public function getRelatedSections(Classes $class)
    {
        $query = Classes::query()
            ->where('id', '!=', $class->id)
            ->where('school_year', $class->school_year)
            ->where('semester', $class->semester);

        if ($class->subject_id) {
            $query->where('subject_id', $class->subject_id);
        } else {
            $query->where('subject_code', $class->subject_code);
        }

        $sections = $query->with(['Faculty', 'Schedule.Room'])
            ->get()
            ->map(function ($section): array {
                $schedule = $section->Schedule->map(function ($s): string {
                    $room = $s->Room ? $s->Room->name : 'TBA';

                    return "{$s->day_of_week} {$s->start_time}-{$s->end_time} ($room)";
                })->join(', ');

                return [
                    'id' => $section->id,
                    'section' => $section->section,
                    'faculty_name' => $section->Faculty ? $section->Faculty->full_name : 'N/A',
                    'schedule' => $schedule ?: 'TBA',
                ];
            });

        return response()->json([
            'sections' => $sections,
        ]);
    }

    /**
     * Export attendance data as Excel (CSV) or PDF.
     */
    public function exportAttendance(Request $request, Classes $class): \Symfony\Component\HttpFoundation\Response
    {
        $this->assertFacultyOwnsClass($class);

        $format = $request->query('format', 'excel');

        // Load class with attendance data
        $class->loadMissing([
            'attendanceSessions.records.student',
            'class_enrollments.student',
            'subject',
            'SubjectByCodeFallback',
            'ShsSubject',
        ]);

        $primarySubject = $class->subjects->first();
        if (! $primarySubject) {
            $primarySubject = $class->isShs()
                ? $class->ShsSubject
                : ($class->subject ?: $class->SubjectByCodeFallback);
        }

        $sessions = $class->attendanceSessions->sortBy('session_date');
        $enrollments = $class->class_enrollments;

        // Build student attendance matrix
        $studentData = [];
        foreach ($enrollments as $enrollment) {
            $student = $enrollment->student;
            $studentName = $student?->full_name ?? $student?->name ?? 'Student #'.$enrollment->student_id;
            $studentId = $student?->student_id ?? 'N/A';

            $studentData[$enrollment->id] = [
                'name' => $studentName,
                'student_id' => $studentId,
                'attendance' => [],
                'summary' => ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0],
            ];
        }

        // Fill attendance data
        foreach ($sessions as $session) {
            foreach ($session->records as $record) {
                if (isset($studentData[$record->class_enrollment_id])) {
                    $status = $record->status?->value ?? $record->status ?? 'absent';
                    $studentData[$record->class_enrollment_id]['attendance'][$session->id] = $status;
                    $studentData[$record->class_enrollment_id]['summary'][$status] =
                        ($studentData[$record->class_enrollment_id]['summary'][$status] ?? 0) + 1;
                }
            }
        }

        $subjectCode = $primarySubject?->code ?? $class->subject_code ?? 'N/A';
        $section = $class->section ?? 'N/A';
        $fileName = sprintf('attendance-%s-%s-%s', Str::slug($subjectCode), Str::slug($section), now()->format('Y-m-d'));

        if ($format === 'pdf') {
            GenerateAttendancePdfJob::dispatch($class->id, (int) Auth::id());

            $message = 'Attendance PDF export started. You will receive a notification once the file is ready.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $message,
                ], 202);
            }

            return redirect()->back()->with('success', $message);
        }

        // Default: Excel/CSV format
        return $this->generateAttendanceCsv($sessions, $studentData, $fileName);
    }

    /**
     * Export student list as Excel (CSV) or PDF.
     */
    public function exportStudentList(Request $request, Classes $class)
    {
        $this->assertFacultyOwnsClass($class);

        $format = $request->query('format', 'excel');

        if ($format === 'pdf') {
            GenerateStudentListPdfJob::dispatch($class, (int) Auth::id());

            return response()->json([
                'message' => 'PDF export started',
            ], 202);
        }

        // Default: Excel/CSV format
        $students = $class->class_enrollments()
            ->with(['student.course'])
            ->where('status', true)
            ->get()
            ->sortBy(fn ($enrollment): string => $enrollment->student->last_name.' '.$enrollment->student->first_name);

        $fileName = sprintf(
            'student-list-%s-%s-%s.csv',
            Str::slug($class->subject_code ?? 'class'),
            Str::slug($class->section ?? 'section'),
            now()->format('Y-m-d')
        );

        $headers = ['Student Name', 'Student ID', 'Email', 'Course', 'Year Level', 'Status'];

        $rows = [];
        $rows[] = $headers;

        foreach ($students as $enrollment) {
            $student = $enrollment->student;
            $rows[] = [
                $student->full_name,
                $student->student_type === \App\Enums\StudentType::SeniorHighSchool
                    ? ($student->lrn ?? 'N/A')
                    : ($student->student_id ?? 'N/A'),
                $student->email,
                $student->course?->code ?? 'N/A',
                $student->year_level ?? 'N/A',
                $enrollment->status ? 'Active' : 'Dropped',
            ];
        }

        $output = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($output, $row, escape: '\\');
        }
        rewind($output);
        $csv = stream_get_contents($output);
        fclose($output);

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="'.$fileName.'"',
        ]);
    }

    /**
     * Generate and download student list PDF immediately (no queue).
     */
    public function downloadStudentListPdf(Request $request, Classes $class): \Symfony\Component\HttpFoundation\Response
    {
        $this->assertFacultyOwnsClass($class);

        GenerateStudentListPdfJob::dispatch($class, (int) Auth::id());

        $message = 'Student list PDF export started. You will receive a notification once the file is ready.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
            ], 202);
        }

        return redirect()->back()->with('success', $message);
    }

    /**
     * @return array{
     *     sessions: array<int, array<string, mixed>>,
     *     summary: array<string, mixed>,
     *     calendar_events: array<int, array<string, mixed>>
     * }
     */
    private function buildAttendancePayload(Classes $class): array
    {
        $defaultSummary = $this->emptyStatusSummary();

        // 1. Fetch lightweight session headers for full calendar history, and eager-load
        //    per-student records only for the bounded recent window (top 10 sessions).
        $sessions = $class->attendanceSessions()
            ->with(['faculty'])
            ->latestFirst()
            ->get();

        $recentSessionIds = $sessions->take(10)->pluck('id')->all();
        if ($recentSessionIds !== []) {
            $loadedRecords = ClassAttendanceRecord::query()
                ->whereIn('class_attendance_session_id', $recentSessionIds)
                ->with(['enrollment.student'])
                ->get()
                ->groupBy('class_attendance_session_id');

            foreach ($sessions as $session) {
                if (in_array($session->id, $recentSessionIds, true)) {
                    $session->setRelation('records', $loadedRecords->get($session->id, collect()));
                } else {
                    $session->setRelation('records', collect());
                }
            }
        } else {
            foreach ($sessions as $session) {
                $session->setRelation('records', collect());
            }
        }

        $formattedSessions = $sessions->map(function (ClassAttendanceSession $session) use ($defaultSummary): array {
            $records = $session->records
                ->map(function (ClassAttendanceRecord $record): array {
                    $student = $record->enrollment?->student;
                    $nameSegments = collect([
                        $student?->first_name,
                        $student?->middle_name,
                        $student?->last_name,
                    ])
                        ->filter()
                        ->implode(' ');

                    $displayName = $student?->full_name
                        ?? ($nameSegments !== '' ? $nameSegments : null)
                        ?? $student?->name
                        ?? 'Student';

                    return [
                        'id' => $record->id,
                        'class_enrollment_id' => $record->class_enrollment_id,
                        'student_id' => $record->student_id,
                        'status' => $record->status instanceof AttendanceStatus ? $record->status->value : (string) $record->status,
                        'remarks' => $record->remarks,
                        'student' => [
                            'id' => $student?->id,
                            'name' => $displayName,
                            'student_number' => $student?->student_id ?? 'N/A',
                            'email' => $student?->email,
                        ],
                    ];
                })
                ->values();

            $counts = $records
                ->groupBy('status')
                ->map(fn ($group): int => $group->count())
                ->all();

            return [
                'id' => $session->id,
                'session_date' => $session->session_date?->toDateString(),
                'starts_at' => $session->starts_at?->format('H:i'),
                'ends_at' => $session->ends_at?->format('H:i'),
                'schedule_id' => $session->schedule_id,
                'topic' => $session->topic,
                'notes' => $session->notes,
                'taken_by' => $session->faculty?->full_name,
                'taken_at' => format_timestamp($session->created_at),
                'is_locked' => $session->is_locked,
                'locked_at' => format_timestamp($session->locked_at),
                'is_no_meeting' => $session->is_no_meeting,
                'no_meeting_reason' => $session->no_meeting_reason,
                'status_counts' => array_merge($defaultSummary, $session->summary ?? $counts),
                'records' => $records,
            ];
        })->values();

        $overallCounts = ClassAttendanceRecord::forClass($class)
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $lastSession = $sessions->first();

        // 2. Generate Calendar Events (Expected vs Actual)
        $calendarEvents = [];

        // Determine Date Range
        // Start: Class start date OR (if null) 1 month ago (as a fallback safety)
        $startDate = $class->start_date
            ? $class->start_date->copy()
            : Carbon::now()->subMonth();

        $endDate = Carbon::now(); // Up to today

        // Get Schedule Days (lower case day names)
        $scheduleDays = $class->schedules->pluck('day_of_week')
            ->map(fn ($day): string => mb_strtolower((string) $day))
            ->unique()
            ->all();

        // Map Sessions by Date for easy lookup
        $sessionsByDate = $sessions->keyBy(fn ($s) => $s->session_date->toDateString());

        // Iterator
        $currentDate = $startDate->copy();

        while ($currentDate->lte($endDate)) {
            $dateString = $currentDate->toDateString();
            $dayOfWeek = mb_strtolower((string) $currentDate->format('l'));

            // Check if this date SHOULD have a class (based on schedule)
            if (in_array($dayOfWeek, $scheduleDays)) {
                // Check if a session exists
                if ($sessionsByDate->has($dateString)) {
                    /** @var ClassAttendanceSession $session */
                    $session = $sessionsByDate->get($dateString);

                    if ($session->is_no_meeting) {
                        // Orange: No Meeting
                        $calendarEvents[] = [
                            'date' => $dateString,
                            'type' => 'no-meeting',
                            'reason' => $session->no_meeting_reason ?? 'Reason not specified',
                            'session_id' => $session->id,
                        ];
                    } else {
                        // Green: Recorded
                        $counts = $session->records->groupBy('status')->map->count();
                        $present = $counts['present'] ?? 0;
                        $late = $counts['late'] ?? 0;
                        $absent = $counts['absent'] ?? 0;

                        $calendarEvents[] = [
                            'date' => $dateString,
                            'type' => 'recorded',
                            'stats' => [
                                'present' => $present,
                                'late' => $late,
                                'absent' => $absent,
                            ],
                            'session_id' => $session->id,
                        ];
                    }
                } else {
                    // Red: Missing (No session recorded for a scheduled day)
                    // Only if it's in the past (not today, unless today's class time is over? -> keep simple: include today)
                    $calendarEvents[] = [
                        'date' => $dateString,
                        'type' => 'missing',
                    ];
                }
            }

            $currentDate->addDay();
        }

        // Add "Future" events? User didn't strictly ask for it, but "birds eye view" implies checking schedule.
        // For now, let's stick to the requested: Missing (Red), Recorded (Green), No Meeting (Orange).

        return [
            'sessions' => $formattedSessions->all(), // Return all sessions to be safe, or limit if payload is too heavy
            'summary' => [
                'by_status' => array_merge($defaultSummary, $overallCounts),
                'total_sessions' => $class->attendanceSessions()->count(),
                'last_taken_at' => $lastSession?->session_date?->toDateString(),
            ],
            'calendar_events' => $calendarEvents,
        ];
    }

    private function updateSessionSummary(ClassAttendanceSession $session): void
    {
        $summary = $session->records()
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $session->forceFill([
            'summary' => array_merge($this->emptyStatusSummary(), $summary),
        ])->saveQuietly();
    }

    /**
     * @return array<string, int>
     */
    private function emptyStatusSummary(): array
    {
        return collect(AttendanceStatus::cases())
            ->mapWithKeys(static fn (AttendanceStatus $status): array => [$status->value => 0])
            ->all();
    }

    private function assertSessionBelongsToClass(Classes $class, ClassAttendanceSession $session): void
    {
        if ($session->class_id !== $class->id) {
            abort(404);
        }
    }

    private function resolveFacultyOrAbort(): Faculty
    {
        $user = Auth::user();

        if (! $user instanceof User || ! $user->isFaculty()) {
            abort(403);
        }

        // Cache faculty lookup per request to avoid duplicate queries
        $schoolId = app(TenantContext::class)->getCurrentSchoolId() ?? $user->school_id ?? 0;
        $cacheKey = "faculty_resolved:{$schoolId}:".hash('sha256', mb_strtolower($user->email));

        /** @var Faculty|null $faculty */
        $faculty = cache()->remember($cacheKey, 60, fn () => Faculty::where('email', $user->email)->first());

        if (! $faculty) {
            abort(403);
        }

        return $faculty;
    }

    private function assertFacultyOwnsClass(Classes $class): Faculty
    {
        $faculty = $this->resolveFacultyOrAbort();

        if ($class->faculty_id !== $faculty->id) {
            abort(403);
        }

        return $faculty;
    }

    private function shsBlockedResponse(
        Request $request,
        string $message = 'Official SHS term grades are managed through LIS; use the Classwork Gradebook for formative tracking and export.',
    ): JsonResponse|RedirectResponse {
        if ($request->expectsJson()) {
            return response()->json([
                'error' => true,
                'code' => 'LIS_MANAGED',
                'message' => $message,
            ], 403);
        }

        abort(403, $message);
    }

    /**
     * @param  array<int, int>  $postIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function loadCommentsGroupedByPost(
        Classes $class,
        array $postIds,
        User $viewer,
        bool $isFacultyOrAdmin,
    ): array {
        if ($postIds === []) {
            return [];
        }

        $timezone = (string) config('app.timezone', 'UTC');

        return ClassComment::query()
            ->where('class_id', $class->id)
            ->whereIn('class_post_id', $postIds)
            ->with(['user', 'student'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->groupBy('class_post_id')
            ->map(static fn ($group) => $group->map(static function (ClassComment $comment) use ($timezone, $viewer, $isFacultyOrAdmin): array {
                $author = $comment->user;

                return [
                    'id' => (int) $comment->id,
                    'class_id' => (int) $comment->class_id,
                    'class_post_id' => (int) $comment->class_post_id,
                    'user_id' => (int) $comment->user_id,
                    'author_name' => $author?->name ?? 'User',
                    'author_avatar' => $author?->avatar_url ?? null,
                    'author_role' => $author?->role?->value ?? ($author?->role ?? 'user'),
                    'student_id' => $comment->student_id !== null ? (int) $comment->student_id : null,
                    'student_name' => $comment->student?->full_name,
                    'visibility' => (string) $comment->visibility,
                    'body' => (string) $comment->body,
                    'can_delete' => $isFacultyOrAdmin || (int) $comment->user_id === (int) $viewer->id,
                    'created_at' => $comment->created_at?->copy()->timezone($timezone)->toIso8601String(),
                ];
            })->values()->all())
            ->all();
    }

    /**
     * Format ClassGradingService::buildGradebook() into M2's ClassworkGradebookData shape.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function formatWebGradebook(array $raw): array
    {
        $setup = $raw['setup'] ?? [];
        $categories = collect($setup['categories'] ?? []);
        $categoriesById = $categories->keyBy('id');

        $posts = collect($raw['posts'] ?? [])->map(static function (array $post) use ($categoriesById): array {
            $category = $post['grading_category_id'] !== null
                ? $categoriesById->get((int) $post['grading_category_id'])
                : null;

            return [
                'id' => $post['id'],
                'title' => $post['title'],
                'type' => $post['type'],
                'total_points' => $post['total_points'],
                'due_date' => isset($post['due_at']) && is_string($post['due_at']) ? mb_substr($post['due_at'], 0, 10) : null,
                'due_at' => $post['due_at'] ?? null,
                'grading_category_id' => $post['grading_category_id'],
                'grading_category_key' => $category['key'] ?? null,
                'grading_category_label' => $category['label'] ?? null,
                'term_period_key' => $post['term_period_key'] ?? null,
            ];
        })->values()->all();

        $rows = collect($raw['students'] ?? [])->map(static function (array $studentRow) use ($categoriesById): array {
            $cells = [];
            foreach (($studentRow['cells'] ?? []) as $postId => $cell) {
                $cells[(string) $postId] = [
                    'post_id' => (int) $postId,
                    'submission_id' => $cell['submission_id'] ?? null,
                    'status' => $cell['status'] ?? 'assigned',
                    'points' => $cell['points'] ?? null,
                    'percentage' => $cell['percentage'] ?? null,
                    'is_late' => (bool) ($cell['is_late'] ?? false),
                    'is_excused' => (bool) ($cell['is_excused'] ?? false),
                    'is_missing' => ($cell['status'] ?? '') === 'missing',
                ];
            }

            $categoryAveragesByKey = [];
            foreach (($studentRow['category_averages'] ?? []) as $catId => $avg) {
                $cat = $categoriesById->get((int) $catId);
                $key = $cat['key'] ?? (string) $catId;
                $categoryAveragesByKey[$key] = $avg;
            }

            return [
                'enrollment_id' => $studentRow['enrollment_id'],
                'student_db_id' => $studentRow['student_id'],
                'student_id' => $studentRow['student_number'] ?? (string) $studentRow['student_id'],
                'student_name' => $studentRow['student_name'],
                'is_finalized' => (bool) ($studentRow['is_finalized'] ?? false),
                'is_verified' => (bool) ($studentRow['is_verified'] ?? false),
                'cells' => $cells,
                'category_averages' => $categoryAveragesByKey,
                'overall_percentage' => $studentRow['overall_percentage'] ?? null,
                'transmuted_percentage' => $studentRow['transmuted_percentage'] ?? null,
                'proposed_grade' => $studentRow['proposed_grade'] ?? null,
                'proposed_symbol' => $studentRow['proposed_symbol'] ?? null,
                'proposed_outcome' => $studentRow['proposed_outcome'] ?? null,
            ];
        })->values()->all();

        return [
            'config' => $setup,
            'posts' => $posts,
            'rows' => $rows,
        ];
    }

    /**
     * Generate CSV for attendance export.
     */
    private function generateAttendanceCsv($sessions, array $studentData, string $fileName): \Symfony\Component\HttpFoundation\Response
    {
        $headers = ['Student Name', 'Student ID'];
        foreach ($sessions as $session) {
            $headers[] = $session->session_date?->format('M d') ?? 'N/A';
        }
        $headers[] = 'Present';
        $headers[] = 'Late';
        $headers[] = 'Absent';
        $headers[] = 'Excused';

        $rows = [];
        $rows[] = $headers;

        foreach ($studentData as $data) {
            $row = [$data['name'], $data['student_id']];
            foreach ($sessions as $session) {
                $status = $data['attendance'][$session->id] ?? '-';
                $row[] = mb_strtoupper(mb_substr($status, 0, 1)); // P, L, A, E or -
            }
            $row[] = $data['summary']['present'];
            $row[] = $data['summary']['late'];
            $row[] = $data['summary']['absent'];
            $row[] = $data['summary']['excused'];
            $rows[] = $row;
        }

        $output = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($output, $row, escape: '\\');
        }
        rewind($output);
        $csv = stream_get_contents($output);
        fclose($output);

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="'.$fileName.'.csv"',
        ]);
    }
}
