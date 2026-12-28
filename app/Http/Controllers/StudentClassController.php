<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AttendanceStatus;
use App\Learning\ClassCommentService;
use App\Learning\ClassGradingService;
use App\Learning\ClassTopicService;
use App\Learning\SubmissionService;
use App\Models\ClassComment;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use App\Services\ClassPostPayloadService;
use App\Services\GradeReleaseService;
use App\Services\GradingSystemService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

final class StudentClassController extends Controller
{
    public function show(
        Classes $class,
        ClassPostPolicy $policy,
        ClassPostPayloadService $payloads,
        SubmissionService $submissionService,
        ClassTopicService $topicService,
        ClassGradingService $classGradingService,
        GradingSystemService $gradingSystem,
    ): Response {
        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless($policy->canAccessClass($user, $class), 403);

        $student = $policy->resolveAuthenticatedStudent($user);
        abort_if(! $student instanceof Student, 404);

        $enrollment = $policy->resolveStudentEnrollment($user, (int) $class->id);
        abort_if(! $enrollment instanceof ClassEnrollment, 403);

        $class->loadMissing([
            'subject',
            'SubjectByCodeFallback',
            'ShsSubject',
            'Room',
            'schedules.room',
            'Faculty',
            'class_enrollments.student', // For people tab (classmates)
        ]);

        $primarySubject = $class->subjects->first();
        if (! $primarySubject) {
            $primarySubject = $class->isShs()
                ? $class->ShsSubject
                : ($class->subject ?: $class->SubjectByCodeFallback);
        }

        $schedule = $class->schedules
            ->sortBy(fn ($schedule) => $schedule->start_time?->format('H:i') ?? '00:00')
            ->map(function ($schedule) use ($class): array {
                $start = $schedule->formatted_start_time ?? $schedule->start_time?->format('g:i A');
                $end = $schedule->formatted_end_time ?? $schedule->end_time?->format('g:i A');

                return [
                    'id' => $schedule->id,
                    'day' => ucfirst(mb_strtolower((string) $schedule->day_of_week ?? '')),
                    'room' => $schedule->room?->name ?? $class->Room?->name ?? 'TBA',
                    'start' => $start,
                    'end' => $end,
                    'notes' => $schedule->notes ?? null,
                ];
            })
            ->values()
            ->all();

        $classData = [
            'id' => $class->id,
            'subject_code' => $primarySubject?->code ?? $class->subject_code ?? 'N/A',
            'subject_title' => $primarySubject?->title ?? 'N/A',
            'section' => $class->section ?? 'N/A',
            'school_year' => $class->school_year ?? 'N/A',
            'semester' => $class->semester ?? 'N/A',
            'room' => $class->Room?->name ?? 'TBA',
            'classification' => $class->classification ?? 'college',
            'settings' => $class->settings ?? Classes::getDefaultSettings(),
        ];

        $teacher = [
            'id' => $class->Faculty?->id,
            'name' => $class->Faculty?->full_name ?? 'TBA',
            'email' => $class->Faculty?->email,
            'department' => $class->Faculty?->department,
            'photo_url' => $class->Faculty?->getFilamentAvatarUrl(),
        ];

        $visiblePosts = ClassPost::query()
            ->where('class_id', $class->id)
            ->with(['topic', 'gradingCategory'])
            ->tap(static fn ($query) => $policy->scopeVisibleToStudent($query, $student))
            ->latest()
            ->get()
            ->filter(fn (ClassPost $post): bool => $policy->isVisibleToEnrollment($post, $enrollment))
            ->values();

        $school = $class->school_id ? School::query()->find($class->school_id) : null;
        $gradingPolicy = $gradingSystem->getConfig($school);

        // Student's own grades
        $gradeReleases = app(GradeReleaseService::class);
        $enrollment->setRelation('class', $class);
        $published = $gradeReleases->publishedClass($enrollment, $gradeReleases->releases($student), $student);
        $gradeVisibilityEnabled = (bool) ($class->settings['enable_grade_visibility'] ?? true);

        $grades = [
            'prelim' => $enrollment->prelim_grade,
            'midterm' => $enrollment->midterm_grade,
            'final' => $published['finals_grade'] ?? null,
            'average' => $published['total_average'] ?? null,
            'symbol' => $published['grade_symbol'] ?? null,
            'grade_symbol' => $published['grade_symbol'] ?? null,
            'outcome' => $published['grade_outcome'] ?? null,
            'grade_outcome' => $published['grade_outcome'] ?? null,
            'quality_points' => $published['grade_quality_points'] ?? null,
            'grade_quality_points' => $published['grade_quality_points'] ?? null,
            'components' => $published['grading_components'] ?? [],
            'final_status' => $published && ($published['total_average'] !== null || $published['grade_symbol'] !== null)
                ? 'released'
                : ($gradeReleases->hasGradeReleaseHold($student)
                    ? 'blocked_by_hold'
                    : (! $gradeReleases->canViewPeriod($student, $class->school_year, $class->semester)
                        ? 'clearance_required' : 'not_released')),
        ];

        // Student's own attendance
        $attendanceRecords = \App\Models\ClassAttendanceRecord::where('class_enrollment_id', $enrollment->id)
            ->with('session')
            ->get();

        $attendanceStats = [
            'present' => $attendanceRecords->where('status', 'present')->count(),
            'late' => $attendanceRecords->where('status', 'late')->count(),
            'absent' => $attendanceRecords->where('status', 'absent')->count(),
            'excused' => $attendanceRecords->where('status', 'excused')->count(),
        ];

        $attendanceHistory = $attendanceRecords->map(fn ($record): array => [
            'id' => $record->id,
            'date' => $record->session->session_date->toDateString(),
            'status' => $record->status instanceof AttendanceStatus ? $record->status->value : (string) $record->status,
            'remarks' => $record->remarks,
            'topic' => $record->session->topic,
        ])->sortByDesc('date')->values();

        // Classmates (People tab) - minimal info
        $classmates = $class->class_enrollments
            ->filter(static fn (ClassEnrollment $enr): bool => $enr->student !== null)
            ->map(function (ClassEnrollment $enr): array {
                $s = $enr->student;

                return [
                    'id' => $s->id,
                    'name' => $s->full_name,
                    'avatar' => $s->profile_url,
                ];
            })
            ->sortBy('name')
            ->values();

        $submissionsByPost = ClassPostSubmission::query()
            ->where('student_id', $student->id)
            ->whereIn('class_post_id', $visiblePosts->pluck('id'))
            ->with('attempts')
            ->get()
            ->keyBy('class_post_id');

        $visiblePostIds = $visiblePosts->pluck('id')->all();
        $timezone = (string) config('app.timezone', 'UTC');
        $commentsByPost = $visiblePostIds !== []
            ? ClassComment::query()
                ->where('class_id', $class->id)
                ->whereIn('class_post_id', $visiblePostIds)
                ->where(static function ($scope) use ($student): void {
                    $scope->where('visibility', 'class')
                        ->orWhere(static function ($priv) use ($student): void {
                            $priv->where('visibility', 'private')
                                ->where('student_id', $student->id);
                        });
                })
                ->with(['user', 'student'])
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->groupBy('class_post_id')
                ->map(static fn ($group) => $group->map(static function (ClassComment $comment) use ($timezone, $user): array {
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
                        'can_delete' => (int) $comment->user_id === (int) $user->id,
                        'created_at' => $comment->created_at?->copy()->timezone($timezone)->toIso8601String(),
                    ];
                })->values()->all())
                ->all()
            : [];

        $classPosts = $visiblePosts
            ->map(function (ClassPost $post) use ($payloads, $submissionService, $submissionsByPost, $commentsByPost, $class): array {
                $serialized = $payloads->serialize($post, includeAudienceIds: false, class: $class);

                if ($submissionService->isSubmittable($post)) {
                    $submission = $submissionsByPost->get($post->id);
                    $serialized['my_submission'] = $submission instanceof ClassPostSubmission
                        ? $payloads->serializeSubmission($submission, (int) $class->id)
                        : null;
                }

                $serialized['comments'] = $commentsByPost[$post->id] ?? [];

                return $serialized;
            })
            ->values();

        $topics = $topicService->listForClass($class);
        $classworkGrades = $gradeVisibilityEnabled
            ? $this->formatStudentWebClassworkGrades(
                $classGradingService->studentClassworkGrades($class, $student),
                $visiblePosts,
                $submissionsByPost,
            )
            : null;

        $onlineResourcesModuleEnabled = class_exists(\Modules\OnlineResources\Services\OnlineResourceService::class)
            && app(\App\Modules\ModuleAccessService::class)->isAvailable('OnlineResources');

        $onlineResources = $onlineResourcesModuleEnabled
            ? app(\Modules\OnlineResources\Services\OnlineResourceService::class)->serializedForOwner(
                owner: $class,
                onlyActive: true,
                includeAdminMeta: false,
                viewer: $user,
            )
            : [];

        return Inertia::render('student/classes/show', [
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->avatar_url ?? null,
                'role' => $user->role?->getLabel() ?? 'Student',
            ],
            'classData' => $classData,
            'teacher' => $teacher,
            'posts' => $classPosts,
            'topics' => $topics,
            'schedule' => $schedule,
            'grading_policy' => $gradingPolicy,
            'classwork_grades' => $classworkGrades,
            'my_grades' => $grades,
            'my_attendance' => [
                'stats' => $attendanceStats,
                'history' => $attendanceHistory,
            ],
            'classmates' => $classmates,
            'online_resources_module_enabled' => $onlineResourcesModuleEnabled,
            'online_resources' => $onlineResources,
            'flash' => session('flash'),
        ]);
    }

    public function storeSubmission(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassPostPolicy $policy,
        SubmissionService $submissionService,
    ): RedirectResponse {
        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless($policy->canAccessClass($user, $class), 403);

        $student = $policy->resolveAuthenticatedStudent($user);
        abort_if(! $student instanceof Student, 404);

        $enrollment = $policy->resolveStudentEnrollment($user, (int) $class->id);
        abort_if(! $enrollment instanceof ClassEnrollment, 403);

        if ((int) $post->class_id !== (int) $class->id || ! $policy->isVisibleToEnrollment($post, $enrollment)) {
            abort(404);
        }

        $fileRules = [
            'file',
            'max:51200',
            'mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,rtf,jpg,jpeg,png,gif,zip,rar',
        ];

        $validated = $request->validate([
            'content' => ['nullable', 'string', 'max:50000'],
            'files' => ['nullable', 'array', 'max:10'],
            'files.*' => $fileRules,
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => $fileRules,
        ]);

        $uploadedFiles = array_merge(
            $request->file('files', []),
            $request->file('attachments', []),
        );

        $submissionService->submit(
            class: $class,
            post: $post,
            student: $student,
            content: $validated['content'] ?? null,
            uploadedFiles: $uploadedFiles,
        );

        return redirect()
            ->back()
            ->with('flash', [
                'success' => 'Assignment submitted successfully.',
            ]);
    }

    public function unsubmitSubmission(
        Classes $class,
        ClassPost $post,
        ClassPostPolicy $policy,
        SubmissionService $submissionService,
    ): RedirectResponse {
        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless($policy->canAccessClass($user, $class), 403);

        $student = $policy->resolveAuthenticatedStudent($user);
        abort_if(! $student instanceof Student, 404);

        $enrollment = $policy->resolveStudentEnrollment($user, (int) $class->id);
        abort_if(! $enrollment instanceof ClassEnrollment, 403);

        if ((int) $post->class_id !== (int) $class->id || ! $policy->isVisibleToEnrollment($post, $enrollment)) {
            abort(404);
        }

        $submissionService->unsubmit($class, $post, $student);

        return redirect()
            ->back()
            ->with('flash', [
                'success' => 'Submission retracted. You can edit and resubmit.',
            ]);
    }

    public function storeComment(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassPostPolicy $policy,
        ClassCommentService $commentService,
    ): RedirectResponse|JsonResponse {
        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless($policy->canAccessClass($user, $class), 403);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'visibility' => ['nullable', 'string', 'in:class,private'],
        ]);

        $comment = $commentService->create($class, $post, $user, $policy, $validated);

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
        ClassPostPolicy $policy,
        ClassCommentService $commentService,
    ): RedirectResponse|JsonResponse {
        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user instanceof User, 401);
        abort_unless($policy->canAccessClass($user, $class), 403);

        $commentService->delete($class, $post, $comment, $user, $policy);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Comment deleted.']);
        }

        return redirect()->back()->with('flash', ['success' => 'Comment removed.']);
    }

    /**
     * Format ClassGradingService::studentClassworkGrades() for M2 StudentGradesTab.
     *
     * @param  array<string, mixed>  $raw
     * @param  \Illuminate\Support\Collection<int, ClassPost>  $visiblePosts
     * @param  \Illuminate\Support\Collection<int, ClassPostSubmission>  $submissionsByPost
     * @return array<string, mixed>
     */
    private function formatStudentWebClassworkGrades(
        array $raw,
        \Illuminate\Support\Collection $visiblePosts,
        \Illuminate\Support\Collection $submissionsByPost,
    ): array {
        $postsById = $visiblePosts->keyBy('id');
        $timezone = (string) config('app.timezone', 'UTC');

        $items = collect($raw['items'] ?? [])
            ->filter(static fn (array $item): bool => $postsById->has((int) $item['post_id']))
            ->map(static function (array $item) use ($postsById, $submissionsByPost, $timezone): array {
                /** @var ClassPost|null $post */
                $post = $postsById->get((int) $item['post_id']);
                /** @var ClassPostSubmission|null $sub */
                $sub = $submissionsByPost->get((int) $item['post_id']);

                return [
                    'post_id' => $item['post_id'],
                    'title' => $item['title'],
                    'type' => $item['type'],
                    'category_label' => $item['grading_category_label'] ?? null,
                    'term_period_key' => $item['term_period_key'] ?? null,
                    'due_date' => $post?->due_date?->toDateString(),
                    'due_at' => $post?->due_at?->copy()->timezone($timezone)->toIso8601String(),
                    'total_points' => $item['total_points'],
                    'points' => $item['points'],
                    'percentage' => $item['percentage'],
                    'status' => $item['status'],
                    'is_late' => (bool) ($item['is_late'] ?? false),
                    'is_excused' => (bool) ($item['is_excused'] ?? false),
                    'is_missing' => ($item['status'] ?? '') === 'missing',
                    'feedback' => $sub?->feedback,
                    'graded_at' => $sub?->graded_at?->copy()->timezone($timezone)->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        $categoryAverages = collect($raw['categories'] ?? [])->map(static fn (array $cat): array => [
            'key' => $cat['key'],
            'label' => $cat['label'],
            'weight' => $cat['weight'],
            'average_percentage' => $cat['average_percentage'],
        ])->values()->all();

        return [
            'items' => $items,
            'category_averages' => $categoryAverages,
            'transmutation_enabled' => (bool) ($raw['transmutation_enabled'] ?? false),
            'overall_percentage' => $raw['overall_percentage'] ?? null,
            'transmuted_percentage' => $raw['transmuted_percentage'] ?? null,
            'proposed_grade' => $raw['proposed_grade'] ?? null,
            'proposed_symbol' => $raw['proposed_symbol'] ?? null,
            'proposed_outcome' => $raw['proposed_outcome'] ?? null,
        ];
    }
}
