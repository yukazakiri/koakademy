<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\ClassPostAttachmentController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreAssignmentSubmissionRequest;
use App\Learning\ClassCommentService;
use App\Learning\ClassGradingService;
use App\Learning\ClassTopicService;
use App\Learning\SubmissionService;
use App\Models\ClassComment;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\Student;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use App\Services\ClassPostPayloadService;
use App\Services\GeneralSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class StudentClassApiController extends Controller
{
    public function index(
        Request $request,
        ClassPostPolicy $policy,
        ClassPostPayloadService $payloads,
        SubmissionService $submissionService,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);

        $student = $policy->resolveAuthenticatedStudent($user);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $enrollmentsQuery = ClassEnrollment::query()
            ->where('student_id', $student->id)
            ->where(static function ($statusQuery): void {
                $statusQuery->whereNull('status')
                    ->orWhere('status', true);
            })
            ->where(static function ($enrollmentStatusQuery): void {
                $enrollmentStatusQuery->whereNull('enrollment_status')
                    ->orWhereNotIn('enrollment_status', [
                        ClassEnrollment::STATUS_DROPPED,
                        ClassEnrollment::STATUS_WITHDRAWN,
                    ]);
            })
            ->whereHas('class', function ($classQuery) use ($request, $student): void {
                if ($request->filled('school_year') || $request->filled('semester')) {
                    if ($request->filled('school_year')) {
                        $classQuery->whereIn(
                            'school_year',
                            GeneralSettingsService::schoolYearVariants((string) $request->input('school_year'))
                        );
                    }

                    if ($request->filled('semester')) {
                        $classQuery->where('semester', (int) $request->input('semester'));
                    }

                    return;
                }

                if ($request->boolean('all')) {
                    return;
                }

                $period = $student->getCurrentAcademicPeriod();
                $classQuery->whereIn('school_year', $period['school_year_variants'])
                    ->where('semester', $period['semester']);
            })
            ->with([
                'class.subject',
                'class.subjectByCode',
                'class.subjectByCodeFallback',
                'class.shsSubject',
                'class.faculty',
                'class.room',
            ]);

        $enrollments = $enrollmentsQuery->get()
            ->filter(static fn (ClassEnrollment $enrollment): bool => $policy->canAccessClass($user, $enrollment->class))
            ->values();

        if ($enrollments->isEmpty()) {
            return response()->json([
                'data' => [],
                'due_soon' => [],
            ]);
        }

        $enrollmentByClassId = $enrollments->keyBy('class_id');
        $classIds = $enrollmentByClassId->keys()->map(static fn (mixed $id): int => (int) $id)->values()->all();

        $visiblePosts = ClassPost::query()
            ->whereIn('class_id', $classIds)
            ->tap(static fn ($query) => $policy->scopeVisibleToStudent($query, $student))
            ->latest('id')
            ->get()
            ->filter(function (ClassPost $post) use ($enrollmentByClassId, $policy): bool {
                /** @var ClassEnrollment|null $enrollment */
                $enrollment = $enrollmentByClassId->get($post->class_id);

                return $enrollment instanceof ClassEnrollment && $policy->isVisibleToEnrollment($post, $enrollment);
            })
            ->values();

        $submittedPostIds = $visiblePosts->isNotEmpty()
            ? ClassPostSubmission::query()
                ->where('student_id', $student->id)
                ->whereIn('class_post_id', $visiblePosts->pluck('id'))
                ->whereNotIn('status', ['unsubmitted', 'draft'])
                ->pluck('class_post_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all()
            : [];

        $postsByClass = $visiblePosts->groupBy('class_id');
        $timezone = (string) config('app.timezone', 'UTC');
        $dueSoonItems = [];

        $classesData = $enrollments->map(function (ClassEnrollment $enrollment) use (
            $postsByClass,
            $submittedPostIds,
            $submissionService,
            $timezone,
            &$dueSoonItems,
        ): array {
            /** @var Classes $class */
            $class = $enrollment->class;
            $subject = $this->resolvePrimarySubject($class);
            $subjectCode = (string) ($subject?->code ?? $class->subject_code ?? 'N/A');
            $subjectTitle = (string) ($subject?->title ?? $class->subject_code ?? 'Untitled Subject');
            $section = (string) ($class->section ?? 'N/A');

            $classPosts = $postsByClass->get($class->id, collect());

            $pendingPosts = $classPosts->filter(
                static fn (ClassPost $post): bool => $submissionService->isSubmittable($post)
                    && ! in_array((int) $post->id, $submittedPostIds, true)
            );

            $earliestDueAt = null;
            foreach ($pendingPosts as $post) {
                $effectiveDueAt = $submissionService->resolveEffectiveDueAt($post);
                if ($effectiveDueAt === null) {
                    continue;
                }

                if ($earliestDueAt === null || $effectiveDueAt->lt($earliestDueAt)) {
                    $earliestDueAt = $effectiveDueAt;
                }

                $dueSoonItems[] = [
                    'sort_ts' => $effectiveDueAt->getTimestamp(),
                    'payload' => [
                        'post_id' => $post->id,
                        'class_id' => $class->id,
                        'subject_code' => $subjectCode,
                        'section' => $section,
                        'title' => $post->title,
                        'type' => $post->type?->value ?? (string) $post->type,
                        'due_date' => $post->due_date?->toDateString() ?? $effectiveDueAt->copy()->timezone($timezone)->toDateString(),
                        'due_at' => $effectiveDueAt->copy()->timezone($timezone)->toIso8601String(),
                        'late_policy' => $submissionService->resolveEffectiveLatePolicy($post, $class),
                        'total_points' => $post->total_points,
                        'is_overdue' => now()->greaterThan($effectiveDueAt),
                    ],
                ];
            }

            return [
                'id' => $class->id,
                'subject_code' => $subjectCode,
                'subject_title' => $subjectTitle,
                'section' => $section,
                'school_year' => $class->school_year,
                'semester' => $class->semester,
                'instructor' => $class->faculty?->full_name ?? 'TBA',
                'room' => $class->room?->name ?? 'TBA',
                'posts_count' => $classPosts->count(),
                'pending_assignments_count' => $pendingPosts->count(),
                'next_due_at' => $earliestDueAt?->copy()->timezone($timezone)->toIso8601String(),
                'allow_late_submissions' => (bool) ($class->settings['allow_late_submissions'] ?? false),
            ];
        })->values()->all();

        usort($dueSoonItems, static fn (array $a, array $b): int => $a['sort_ts'] <=> $b['sort_ts']);
        $dueSoon = array_slice(
            array_map(static fn (array $item): array => $item['payload'], $dueSoonItems),
            0,
            10,
        );

        return response()->json([
            'data' => $classesData,
            'due_soon' => $dueSoon,
        ]);
    }

    public function show(
        Request $request,
        Classes $class,
        ClassPostPolicy $policy,
        ClassPostPayloadService $payloads,
        SubmissionService $submissionService,
        ClassTopicService $topicService,
        ClassGradingService $classGradingService,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);
        abort_unless($policy->canAccessClass($user, $class), 403);

        $student = $policy->resolveAuthenticatedStudent($user);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $enrollment = $policy->resolveStudentEnrollment($user, (int) $class->id);
        abort_if(! $enrollment instanceof ClassEnrollment, 403);

        $class->loadMissing([
            'subject',
            'subjectByCode',
            'subjectByCodeFallback',
            'shsSubject',
            'faculty',
            'room',
        ]);

        $subject = $this->resolvePrimarySubject($class);

        $postsQuery = ClassPost::query()
            ->where('class_id', $class->id)
            ->with(['topic', 'gradingCategory'])
            ->tap(static fn ($query) => $policy->scopeVisibleToStudent($query, $student))
            ->when(
                $request->filled('type'),
                static fn ($query) => $query->where('type', (string) $request->input('type'))
            )
            ->latest('id');

        $visiblePosts = $postsQuery->get()
            ->filter(static fn (ClassPost $post): bool => $policy->isVisibleToEnrollment($post, $enrollment))
            ->values();

        $visiblePostIds = $visiblePosts->pluck('id')->all();

        $submissionsByPost = $visiblePostIds !== []
            ? ClassPostSubmission::query()
                ->where('student_id', $student->id)
                ->whereIn('class_post_id', $visiblePostIds)
                ->with('attempts')
                ->get()
                ->keyBy('class_post_id')
            : collect();

        $commentCountsByPost = $visiblePostIds !== []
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
                ->selectRaw('class_post_id, COUNT(*) as aggregate_count')
                ->groupBy('class_post_id')
                ->pluck('aggregate_count', 'class_post_id')
            : collect();

        $serializedPosts = $visiblePosts->map(function (ClassPost $post) use (
            $payloads,
            $submissionService,
            $submissionsByPost,
            $commentCountsByPost,
            $class,
        ): array {
            $serialized = $payloads->serialize(
                post: $post,
                includeAudienceIds: false,
                class: $class,
                attachmentDownloadRoute: 'api.v1.student.classes.posts.attachments.download',
            );

            if ($submissionService->isSubmittable($post)) {
                $submission = $submissionsByPost->get($post->id);
                $serialized['my_submission'] = $submission instanceof ClassPostSubmission
                    ? $payloads->serializeSubmission(
                        $submission,
                        (int) $class->id,
                        'api.v1.student.classes.posts.submissions.attachments.download',
                    )
                    : null;
            }

            $serialized['comments_count'] = (int) ($commentCountsByPost->get($post->id) ?? 0);

            return $serialized;
        })->values()->all();

        $gradeVisibilityEnabled = (bool) ($class->settings['enable_grade_visibility'] ?? true);
        $classworkGrades = null;
        if ($gradeVisibilityEnabled) {
            $rawClasswork = $classGradingService->studentClassworkGrades($class, $student);
            $visibleItems = collect($rawClasswork['items'] ?? [])
                ->filter(static fn (array $item): bool => in_array((int) $item['post_id'], $visiblePostIds, true))
                ->map(static fn (array $item): array => [
                    'post_id' => $item['post_id'],
                    'title' => $item['title'],
                    'type' => $item['type'],
                    'category_label' => $item['grading_category_label'] ?? null,
                    'grading_category_id' => $item['grading_category_id'] ?? null,
                    'term_period_key' => $item['term_period_key'] ?? null,
                    'points' => $item['points'],
                    'total_points' => $item['total_points'],
                    'percentage' => $item['percentage'],
                    'status' => $item['status'],
                    'is_excused' => (bool) ($item['is_excused'] ?? false),
                    'is_late' => (bool) ($item['is_late'] ?? false),
                ])
                ->values();

            $itemsByCatId = $visibleItems->groupBy('grading_category_id');
            $categories = collect($rawClasswork['categories'] ?? [])->map(static function (array $cat) use ($itemsByCatId): array {
                $catItems = $itemsByCatId->get((int) $cat['id'], collect());
                $gradedCount = $catItems->filter(static fn (array $i): bool => $i['points'] !== null || $i['is_excused'])->count();

                return [
                    'key' => $cat['key'],
                    'label' => $cat['label'],
                    'weight' => $cat['weight'],
                    'percentage' => $cat['average_percentage'],
                    'graded_count' => $gradedCount,
                    'total_count' => $catItems->count(),
                ];
            })->values()->all();

            $proposedDisplay = $rawClasswork['proposed_symbol']
                ?? ($rawClasswork['proposed_grade'] !== null ? (string) $rawClasswork['proposed_grade'] : null);

            $classworkGrades = [
                'enabled' => true,
                'overall_percentage' => $rawClasswork['overall_percentage'] ?? null,
                'proposed_grade' => $proposedDisplay,
                'categories' => $categories,
                'items' => $visibleItems->all(),
            ];
        }

        return response()->json([
            'data' => [
                'class' => [
                    'id' => $class->id,
                    'subject_code' => (string) ($subject?->code ?? $class->subject_code ?? 'N/A'),
                    'subject_title' => (string) ($subject?->title ?? $class->subject_code ?? 'Untitled Subject'),
                    'section' => (string) ($class->section ?? 'N/A'),
                    'school_year' => $class->school_year,
                    'semester' => $class->semester,
                    'instructor' => $class->faculty?->full_name ?? 'TBA',
                    'room' => $class->room?->name ?? 'TBA',
                    'allow_late_submissions' => (bool) ($class->settings['allow_late_submissions'] ?? false),
                ],
                'topics' => $topicService->listForClass($class),
                'posts' => $serializedPosts,
                'classwork_grades' => $classworkGrades,
            ],
        ]);
    }

    public function submit(
        StoreAssignmentSubmissionRequest $request,
        Classes $class,
        ClassPost $post,
        ClassPostPolicy $policy,
        SubmissionService $submissionService,
        ClassPostPayloadService $payloads,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);
        abort_unless($policy->canAccessClass($user, $class), 403);

        if ((int) $post->class_id !== (int) $class->id) {
            abort(404);
        }

        abort_unless($policy->isPostVisibleToStudent($user, $post), 403);

        $student = $policy->resolveAuthenticatedStudent($user);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $validated = $request->validated();
        $uploadedFiles = array_merge(
            is_array($request->file('attachments')) ? $request->file('attachments') : [],
            is_array($request->file('files')) ? $request->file('files') : [],
        );

        $submission = $submissionService->submit(
            class: $class,
            post: $post,
            student: $student,
            content: $validated['content'] ?? null,
            uploadedFiles: $uploadedFiles,
            downloadRoute: 'api.v1.student.classes.posts.submissions.attachments.download',
        );

        return response()->json([
            'message' => 'Assignment submitted successfully.',
            'data' => $payloads->serializeSubmission(
                $submission,
                (int) $class->id,
                'api.v1.student.classes.posts.submissions.attachments.download',
            ),
        ], 201);
    }

    public function unsubmit(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassPostPolicy $policy,
        SubmissionService $submissionService,
        ClassPostPayloadService $payloads,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);
        abort_unless($policy->canAccessClass($user, $class), 403);

        if ((int) $post->class_id !== (int) $class->id) {
            abort(404);
        }

        abort_unless($policy->isPostVisibleToStudent($user, $post), 403);

        $student = $policy->resolveAuthenticatedStudent($user);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $submission = $submissionService->unsubmit($class, $post, $student);

        return response()->json([
            'message' => 'Submission retracted successfully.',
            'data' => $payloads->serializeSubmission(
                $submission,
                (int) $class->id,
                'api.v1.student.classes.posts.submissions.attachments.download',
            ),
        ]);
    }

    public function comments(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassPostPolicy $policy,
        ClassCommentService $commentService,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);
        abort_unless($policy->canAccessClass($user, $class), 403);

        return response()->json([
            'data' => $commentService->listForPost($class, $post, $user, $policy),
        ]);
    }

    public function storeComment(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassPostPolicy $policy,
        ClassCommentService $commentService,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);
        abort_unless($policy->canAccessClass($user, $class), 403);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'visibility' => ['nullable', 'string', 'in:class,private'],
        ]);

        $comment = $commentService->create($class, $post, $user, $policy, $validated);

        return response()->json([
            'message' => 'Comment posted successfully.',
            'data' => $comment,
        ], 201);
    }

    public function destroyComment(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassComment $comment,
        ClassPostPolicy $policy,
        ClassCommentService $commentService,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);
        abort_unless($policy->canAccessClass($user, $class), 403);

        $commentService->delete($class, $post, $comment, $user, $policy);

        return response()->json([
            'message' => 'Comment deleted successfully.',
        ]);
    }

    public function downloadPostAttachment(Request $request, Classes $class, string $file): StreamedResponse|JsonResponse
    {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);

        return app(ClassPostAttachmentController::class)->downloadPostAttachment($request, $class, $file);
    }

    public function downloadSubmissionAttachment(
        Request $request,
        Classes $class,
        ClassPost $post,
        string $file,
    ): StreamedResponse|JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);

        return app(ClassPostAttachmentController::class)->downloadSubmissionAttachment($request, $class, $post, $file);
    }

    private function ensureClassroomEnabled(): ?JsonResponse
    {
        if ((bool) config('mobile.lms_classroom_enabled', true)) {
            return null;
        }

        return response()->json([
            'error' => true,
            'message' => 'Classroom feature is currently disabled.',
            'code' => 'CAPABILITY_DISABLED',
        ], 403);
    }

    private function resolvePrimarySubject(Classes $class): mixed
    {
        return $class->isShs()
            ? $class->shsSubject
            : ($class->subject ?? $class->subjectByCode ?? $class->subjectByCodeFallback);
    }
}
