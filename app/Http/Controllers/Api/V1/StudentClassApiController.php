<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\ClassPostAttachmentController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreAssignmentSubmissionRequest;
use App\Learning\ClassCommentService;
use App\Learning\ClassGradingService;
use App\Learning\ClassTopicService;
use App\Learning\LmsNotificationService;
use App\Learning\SubmissionService;
use App\Models\ClassComment;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use App\Services\ClassPostPayloadService;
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
                            StudentEnrollment::schoolYearVariants((string) $request->input('school_year'))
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

    /**
     * GET /api/v1/student/classes/{class}/attendance
     *
     * Session-by-session student attendance history & summary for a specific class.
     */
    public function attendance(Request $request, Classes $class, ClassPostPolicy $policy): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);
        abort_unless($policy->canAccessClass($user, $class), 403);

        $student = $policy->resolveAuthenticatedStudent($user);
        if (! $student instanceof Student) {
            return response()->json(['error' => true, 'message' => 'Student record not found.'], 404);
        }

        $enrollment = $policy->resolveStudentEnrollment($user, (int) $class->id);
        if (! $enrollment instanceof ClassEnrollment) {
            return response()->json(['error' => true, 'message' => 'You are not actively enrolled in this class.'], 403);
        }

        $sessions = \App\Models\ClassAttendanceSession::query()
            ->where('class_id', $class->id)
            ->orderByDesc('session_date')
            ->orderByDesc('id')
            ->get();

        $recordsBySession = \App\Models\ClassAttendanceRecord::query()
            ->where('class_id', $class->id)
            ->where('student_id', $student->id)
            ->get()
            ->keyBy('class_attendance_session_id');

        $present = 0;
        $late = 0;
        $absent = 0;
        $excused = 0;
        $rows = [];

        foreach ($sessions as $session) {
            if ($session->is_no_meeting) {
                $rows[] = [
                    'session_id' => (int) $session->id,
                    'session_date' => $session->session_date?->toDateString(),
                    'starts_at' => $session->starts_at?->format('H:i'),
                    'ends_at' => $session->ends_at?->format('H:i'),
                    'topic' => $session->topic,
                    'is_no_meeting' => true,
                    'no_meeting_reason' => $session->no_meeting_reason,
                    'status' => 'no_meeting',
                    'remarks' => $session->no_meeting_reason,
                ];

                continue;
            }

            $record = $recordsBySession->get($session->id);
            $status = $record
                ? ($record->status instanceof \App\Enums\AttendanceStatus ? $record->status->value : (string) $record->status)
                : 'unmarked';

            match ($status) {
                'present' => $present++,
                'late' => $late++,
                'absent' => $absent++,
                'excused' => $excused++,
                default => null,
            };

            $rows[] = [
                'record_id' => $record?->id !== null ? (int) $record->id : null,
                'session_id' => (int) $session->id,
                'session_date' => $session->session_date?->toDateString(),
                'starts_at' => $session->starts_at?->format('H:i'),
                'ends_at' => $session->ends_at?->format('H:i'),
                'topic' => $session->topic,
                'is_no_meeting' => false,
                'status' => $status,
                'remarks' => $record?->remarks,
                'excuse_status' => (string) ($record?->excuse_status ?? 'none'),
                'excuse_reason' => $record?->excuse_reason,
                'excuse_attachment_name' => $record?->excuse_attachment_path ? basename((string) $record->excuse_attachment_path) : null,
                'excuse_submitted_at' => $record?->excuse_submitted_at?->toIso8601String(),
                'excuse_reviewed_at' => $record?->excuse_reviewed_at?->toIso8601String(),
                'excuse_review_note' => $record?->excuse_review_note,
                'marked_at' => $record?->marked_at?->toIso8601String(),
            ];
        }

        $counted = $present + $late + $absent + $excused;
        $percent = $counted > 0 ? (int) round((($present + $late + $excused) / $counted) * 100) : null;

        return response()->json([
            'data' => [
                'class_id' => (int) $class->id,
                'subject_code' => (string) $class->subject_code,
                'section' => (string) $class->section,
                'summary' => [
                    'present' => $present,
                    'late' => $late,
                    'absent' => $absent,
                    'excused' => $excused,
                    'total_sessions' => $counted,
                    'attendance_percent' => $percent,
                ],
                'sessions' => $rows,
            ],
        ]);
    }

    /**
     * POST /api/v1/student/classes/{class}/attendance/check-in
     *
     * Verifies a rotating QR token or 6-digit code from the instructor and marks student attendance.
     */
    public function qrCheckIn(Request $request, Classes $class, ClassPostPolicy $policy): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);
        abort_unless($policy->canAccessClass($user, $class), 403);

        $student = $policy->resolveAuthenticatedStudent($user);
        if (! $student instanceof Student) {
            return response()->json(['error' => true, 'message' => 'Student record not found.'], 404);
        }

        $validated = $request->validate([
            'token' => ['nullable', 'string', 'max:512', 'required_without:code'],
            'code' => ['nullable', 'string', 'size:6', 'required_without:token'],
            'session_id' => ['nullable', 'integer'],
        ]);

        $rawToken = isset($validated['token']) ? mb_trim((string) $validated['token']) : '';
        if ($rawToken === '' && isset($validated['code'])) {
            $cleanCode = mb_trim((string) $validated['code']);
            $cached = isset($validated['session_id'])
                ? \Illuminate\Support\Facades\Cache::get("koakademy:att_qr:{$class->id}:{$validated['session_id']}:{$cleanCode}")
                : null;
            if (! is_string($cached) || $cached === '') {
                $cached = \Illuminate\Support\Facades\Cache::get("koakademy:att_qr:{$class->id}:code:{$cleanCode}");
            }
            if (is_string($cached)) {
                $rawToken = $cached;
            }
        }

        $parts = explode('.', $rawToken, 2);
        if (count($parts) !== 2) {
            return response()->json(['error' => true, 'message' => 'Invalid or expired check-in code.'], 422);
        }

        $decodedJson = base64_decode(strtr($parts[0], '-_', '+/'), true);
        if (! is_string($decodedJson)) {
            return response()->json(['error' => true, 'message' => 'Invalid check-in token.'], 422);
        }

        $expectedSig = hash_hmac('sha256', $decodedJson, (string) config('app.key'));
        if (! hash_equals($expectedSig, $parts[1])) {
            return response()->json(['error' => true, 'message' => 'Invalid check-in token signature.'], 422);
        }

        $claims = json_decode($decodedJson, true);
        if (! is_array($claims) || (int) ($claims['cid'] ?? 0) !== (int) $class->id || (int) ($claims['exp'] ?? 0) < now()->timestamp) {
            return response()->json(['error' => true, 'message' => 'Check-in code has expired. Ask your instructor to refresh the QR code.'], 422);
        }

        $session = \App\Models\ClassAttendanceSession::query()
            ->where('class_id', $class->id)
            ->find((int) ($claims['sid'] ?? 0));
        if (! $session instanceof \App\Models\ClassAttendanceSession || $session->is_locked) {
            return response()->json(['error' => true, 'message' => 'Attendance session is no longer open for check-in.'], 403);
        }

        $enrollment = $policy->resolveStudentEnrollment($user, (int) $class->id);
        if (! $enrollment instanceof ClassEnrollment) {
            return response()->json(['error' => true, 'message' => 'You are not actively enrolled in this class.'], 403);
        }

        $existingRecord = \App\Models\ClassAttendanceRecord::query()
            ->where('class_attendance_session_id', $session->id)
            ->where('class_enrollment_id', $enrollment->id)
            ->first();

        if ($existingRecord instanceof \App\Models\ClassAttendanceRecord) {
            $existingStatus = $existingRecord->status instanceof \App\Enums\AttendanceStatus
                ? $existingRecord->status->value
                : (string) $existingRecord->status;
            if (in_array($existingStatus, ['present', 'excused'], true)) {
                return response()->json([
                    'message' => $existingStatus === 'excused'
                        ? 'Already marked Excused for this session.'
                        : 'Already checked in (Present) for this session.',
                    'data' => [
                        'session_id' => (int) $session->id,
                        'status' => $existingStatus,
                        'already_checked_in' => true,
                        'marked_at' => $existingRecord->marked_at?->toIso8601String(),
                    ],
                ]);
            }
        }

        $status = 'present';
        if ($session->starts_at !== null && $session->session_date !== null) {
            $sessionStart = \Illuminate\Support\Carbon::parse($session->session_date->toDateString().' '.$session->starts_at->format('H:i'));
            if (now()->greaterThan($sessionStart->copy()->addMinutes(15))) {
                $status = 'late';
            }
        }

        $record = \App\Models\ClassAttendanceRecord::query()->updateOrCreate(
            [
                'class_attendance_session_id' => $session->id,
                'class_enrollment_id' => $enrollment->id,
            ],
            [
                'class_id' => $class->id,
                'student_id' => $student->id,
                'status' => $status,
                'remarks' => 'Checked in via QR code',
                'marked_at' => now(),
            ],
        );

        return response()->json([
            'message' => $status === 'late' ? 'Checked in (marked Late).' : 'Checked in (marked Present).',
            'data' => [
                'session_id' => (int) $session->id,
                'status' => $status,
                'marked_at' => $record->marked_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * POST /api/v1/student/classes/{class}/attendance/{session}/excuse
     *
     * Allows a student to submit an attendance excuse slip (reason + optional PDF/image proof)
     * for instructor review.
     */
    public function submitExcuseSlip(
        Request $request,
        Classes $class,
        \App\Models\ClassAttendanceSession $session,
        ClassPostPolicy $policy,
    ): JsonResponse {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);
        abort_unless($policy->canAccessClass($user, $class), 403);
        abort_unless((int) $session->class_id === (int) $class->id, 404);

        $student = $policy->resolveAuthenticatedStudent($user);
        if (! $student instanceof Student) {
            return response()->json(['error' => true, 'message' => 'Student record not found.'], 404);
        }

        $enrollment = $policy->resolveStudentEnrollment($user, (int) $class->id);
        if (! $enrollment instanceof ClassEnrollment) {
            return response()->json(['error' => true, 'message' => 'You are not actively enrolled in this class.'], 403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'attachment' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx'],
        ]);

        $attachmentPath = null;
        if ($request->hasFile('attachment')) {
            $attachmentPath = $request->file('attachment')->store("attendance-excuses/class-{$class->id}", 'local');
        }

        $record = \App\Models\ClassAttendanceRecord::query()->firstOrNew([
            'class_attendance_session_id' => $session->id,
            'class_enrollment_id' => $enrollment->id,
        ]);

        if ($record->exists && $record->excuse_status === 'approved') {
            return response()->json([
                'error' => true,
                'message' => 'Your excuse slip for this session has already been approved.',
                'code' => 'EXCUSE_ALREADY_APPROVED',
            ], 422);
        }

        if (! $record->exists) {
            $record->class_id = $class->id;
            $record->student_id = $student->id;
            $record->status = \App\Enums\AttendanceStatus::Absent;
        }

        $record->excuse_reason = mb_trim((string) $validated['reason']);
        if ($attachmentPath !== null) {
            $record->excuse_attachment_path = $attachmentPath;
        }
        $record->excuse_status = 'pending';
        $record->excuse_submitted_at = now();
        $record->excuse_reviewed_at = null;
        $record->excuse_reviewed_by = null;
        $record->excuse_review_note = null;
        $record->save();

        // Notify instructor via LMS realtime + push notification channel
        $facultyUser = app(LmsNotificationService::class)->resolveFacultyUser($class);
        if ($facultyUser instanceof User) {
            $facultyUser->notify(new \App\Notifications\LmsActivityNotification(
                title: "{$class->subject_code} · Excuse slip submitted",
                message: mb_trim("{$student->full_name} submitted an excuse slip for {$session->session_date?->toDateString()}."),
                activityType: 'attendance_excuse_submitted',
                actionUrl: "/faculty/classes/{$class->id}",
                meta: ['class_id' => (int) $class->id, 'session_id' => (int) $session->id, 'record_id' => (int) $record->id],
            ));
        }

        return response()->json([
            'message' => 'Excuse slip submitted for instructor review.',
            'data' => [
                'record_id' => (int) $record->id,
                'session_id' => (int) $session->id,
                'excuse_status' => $record->excuse_status,
                'excuse_reason' => $record->excuse_reason,
                'excuse_attachment_name' => $record->excuse_attachment_path ? basename((string) $record->excuse_attachment_path) : null,
                'excuse_submitted_at' => $record->excuse_submitted_at?->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * POST /api/v1/student/classes/{class}/posts/{post}/quiz-attempt
     *
     * Auto-grades an interactive quiz post using stored question keys, persists the
     * graded submission, and returns an item-by-item breakdown immediately.
     */
    public function submitQuizAttempt(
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
        abort_unless((int) $post->class_id === (int) $class->id, 404);
        abort_unless($policy->isPostVisibleToStudent($user, $post), 403);

        $questions = is_array($post->quiz_questions) ? $post->quiz_questions : [];
        if ($questions === []) {
            return response()->json([
                'error' => true,
                'message' => 'This post does not have interactive auto-graded quiz questions.',
                'code' => 'NO_QUIZ_QUESTIONS',
            ], 422);
        }

        $student = $policy->resolveAuthenticatedStudent($user);
        if (! $student instanceof Student) {
            return response()->json(['error' => true, 'message' => 'Student record not found.'], 404);
        }

        $existing = ClassPostSubmission::query()
            ->where('class_post_id', $post->id)
            ->where('student_id', $student->id)
            ->first();

        if ($existing instanceof ClassPostSubmission && ! in_array($existing->status, ['unsubmitted', 'draft'], true)) {
            return response()->json([
                'error' => true,
                'message' => 'You have already submitted this quiz.',
                'code' => 'ALREADY_SUBMITTED',
            ], 422);
        }

        $effectiveDueAt = $submissionService->resolveEffectiveDueAt($post);
        $isLate = false;
        if ($effectiveDueAt !== null && now()->greaterThan($effectiveDueAt)) {
            $latePolicy = $submissionService->resolveEffectiveLatePolicy($post, $class);
            if ($latePolicy === \App\Enums\LatePolicy::Block->value) {
                return response()->json([
                    'error' => true,
                    'message' => 'The submission deadline for this quiz has passed.',
                    'code' => 'DEADLINE_PASSED',
                ], 422);
            }
            $isLate = $latePolicy === \App\Enums\LatePolicy::MarkLate->value;
        }

        $validated = $request->validate([
            'answers' => ['required', 'array'],
        ]);

        /** @var array<string, mixed> $submittedAnswers */
        $submittedAnswers = $validated['answers'];
        $earnedPoints = 0;
        $maxPoints = 0;
        $correctCount = 0;
        $breakdown = [];

        foreach (array_values($questions) as $idx => $question) {
            if (! is_array($question)) {
                continue;
            }
            $qId = (string) ($question['id'] ?? ('q'.($idx + 1)));
            $pts = max(1, (int) ($question['points'] ?? 1));
            $maxPoints += $pts;
            $expected = mb_strtolower(mb_trim((string) ($question['correct_answer'] ?? '')));
            $rawGiven = $submittedAnswers[$qId] ?? ($submittedAnswers[(string) $idx] ?? '');
            $given = mb_trim((string) $rawGiven);
            $isCorrect = $expected !== '' && mb_strtolower($given) === $expected;
            if ($isCorrect) {
                $earnedPoints += $pts;
                $correctCount++;
            }
            $breakdown[] = [
                'id' => $qId,
                'given' => $given,
                'expected' => (string) ($question['correct_answer'] ?? ''),
                'correct' => $isCorrect,
                'points_earned' => $isCorrect ? $pts : 0,
                'points_possible' => $pts,
            ];
        }

        $submission = ClassPostSubmission::query()->updateOrCreate(
            [
                'class_post_id' => $post->id,
                'student_id' => $student->id,
            ],
            [
                'content' => "Auto-graded quiz attempt: {$correctCount}/".count($breakdown)." correct ({$earnedPoints}/{$maxPoints} pts).",
                'quiz_answers' => $breakdown,
                'points' => $earnedPoints,
                'feedback' => "Auto-graded: {$earnedPoints} / {$maxPoints} points ({$correctCount} of ".count($breakdown).' correct).',
                'status' => 'graded',
                'attempt_number' => ($existing?->attempt_number ?? 0) + 1,
                'is_late' => $isLate,
                'submitted_at' => now(),
                'graded_at' => now(),
            ],
        );

        return response()->json([
            'message' => "Quiz graded: {$earnedPoints}/{$maxPoints} points.",
            'data' => [
                'earned_points' => $earnedPoints,
                'max_points' => $maxPoints,
                'correct_count' => $correctCount,
                'total_questions' => count($breakdown),
                'percent' => $maxPoints > 0 ? (int) round(($earnedPoints / $maxPoints) * 100) : 0,
                'breakdown' => $breakdown,
                'submission' => $payloads->serializeSubmission($submission, (int) $class->id, 'api.v1.student.classes.posts.submissions.attachments.download'),
            ],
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
