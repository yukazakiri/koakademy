<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Faculty;

use App\Http\Controllers\ClassPostAttachmentController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreMobileClassPostRequest;
use App\Learning\ClassCommentService;
use App\Learning\ClassGradingService;
use App\Learning\ClassPostService;
use App\Learning\ClassTopicService;
use App\Learning\SubmissionGradingService;
use App\Models\ClassComment;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassGradingConfig;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\ClassTopic;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use App\Services\ClassPostPayloadService;
use App\Services\GradingSystemService;
use BackedEnum;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;

final class FacultyClassApiController extends Controller
{
    public function posts(
        Request $request,
        Classes $class,
        ClassPostPolicy $policy,
        ClassPostPayloadService $payloads,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        $posts = ClassPost::query()
            ->where('class_id', $class->id)
            ->with(['topic', 'gradingCategory'])
            ->when($request->filled('type'), static fn ($q) => $q->where('type', (string) $request->input('type')))
            ->when(
                $request->filled('publication_status'),
                static fn ($q) => $q->where('publication_status', (string) $request->input('publication_status'))
            )
            ->withCount([
                'submissions as submission_count' => static fn ($query) => $query->whereNotIn('status', ['unsubmitted', 'draft']),
                'submissions as graded_count' => static fn ($query) => $query->where(function ($sub): void {
                    $sub->whereNotNull('points')->orWhere('is_excused', true);
                }),
                'comments as comments_count',
            ])
            ->latest('id')
            ->get()
            ->map(static fn (ClassPost $post): array => [
                ...$payloads->serialize(
                    post: $post,
                    includeAudienceIds: true,
                    class: $class,
                    attachmentDownloadRoute: 'api.v1.faculty.classes.posts.attachments.download',
                ),
                'submission_count' => (int) ($post->submission_count ?? 0),
                'submissions_count' => (int) ($post->submission_count ?? 0),
                'graded_count' => (int) ($post->graded_count ?? 0),
                'comments_count' => (int) ($post->comments_count ?? 0),
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => $posts,
        ]);
    }

    public function storePost(
        StoreMobileClassPostRequest $request,
        Classes $class,
        ClassPostPolicy $policy,
        ClassPostService $classPostService,
        ClassPostPayloadService $payloads,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless(
            $user instanceof User
            && ($user->isFaculty() || $user->canAccessAdminPortal())
            && $policy->ownsClass($user, $class)
            && $policy->create($user, $class),
            403
        );

        $validated = $request->validated();
        $uploadedFiles = $request->file('attachments', []);
        unset($validated['attachments']);

        if (isset($validated['links']) && is_array($validated['links'])) {
            $validated['attachments'] = $validated['links'];
        }
        unset($validated['links']);

        $faculty = $policy->resolveAuthenticatedFaculty($user);

        $post = $classPostService->createPost(
            class: $class,
            data: $validated,
            uploadedFiles: is_array($uploadedFiles) ? $uploadedFiles : [],
            defaultFaculty: $faculty,
        );

        // Cross-section publishing: optionally publish the same post to additional faculty-owned classes
        $crossPublishedIds = [];
        $targetClassIds = $request->input('target_class_ids');
        if (is_array($targetClassIds) && $targetClassIds !== []) {
            $cleanTargetIds = array_values(array_unique(array_filter(
                array_map(intval(...), $targetClassIds),
                static fn (int $cid): bool => $cid > 0 && $cid !== (int) $class->id,
            )));
            if ($cleanTargetIds !== []) {
                $targetClasses = Classes::query()
                    ->whereIn('id', $cleanTargetIds)
                    ->get();
                $sourceAttachments = is_array($post->attachments) ? $post->attachments : [];
                foreach ($targetClasses as $targetClass) {
                    if (! $policy->ownsClass($user, $targetClass) || ! $policy->create($user, $targetClass)) {
                        continue;
                    }
                    $copyData = $validated;
                    unset($copyData['topic_id'], $copyData['grading_category_id'], $copyData['assigned_student_ids']);
                    $copyData['audience_mode'] = 'all_students';
                    $clonedFileAttachments = $classPostService->duplicateStoredFileAttachments(
                        targetClass: $targetClass,
                        sourceAttachments: $sourceAttachments,
                    );
                    try {
                        $copyPost = $classPostService->createPost(
                            class: $targetClass,
                            data: $copyData,
                            uploadedFiles: [],
                            defaultFaculty: $faculty,
                            preStoredFileAttachments: $clonedFileAttachments,
                        );
                    } catch (Throwable $e) {
                        foreach ($clonedFileAttachments as $cloned) {
                            Storage::disk('private')->delete($cloned['path']);
                        }
                        throw $e;
                    }
                    $crossPublishedIds[] = [
                        'class_id' => (int) $targetClass->id,
                        'post_id' => (int) $copyPost->id,
                    ];
                }
            }
        }

        return response()->json([
            'message' => $crossPublishedIds !== []
                ? sprintf('Class post published to this section and %d additional section(s).', count($crossPublishedIds))
                : 'Class post created successfully.',
            'data' => $payloads->serialize(
                post: $post,
                includeAudienceIds: true,
                class: $class,
                attachmentDownloadRoute: 'api.v1.faculty.classes.posts.attachments.download',
            ),
            'cross_published' => $crossPublishedIds,
        ], 201);
    }

    public function updatePost(
        StoreMobileClassPostRequest $request,
        Classes $class,
        ClassPost $post,
        ClassPostPolicy $policy,
        ClassPostService $classPostService,
        ClassPostPayloadService $payloads,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        if ((int) $post->class_id !== (int) $class->id) {
            abort(404);
        }

        $validated = $request->validated();
        $hasFiles = $request->hasFile('attachments');
        $uploadedFiles = $hasFiles ? $request->file('attachments', []) : [];
        $attachmentsExplicitlySent = $request->exists('attachments');
        $existingAttachmentsProvided = $request->boolean('attachments_present') || $request->exists('existing_attachments');
        unset($validated['attachments']);

        $linksProvided = array_key_exists('links', $validated);
        $incomingLinks = $linksProvided
            ? array_map(
                static fn (array $link): array => [
                    'name' => (string) ($link['name'] ?? 'Link'),
                    'url' => (string) ($link['url'] ?? ''),
                    'kind' => 'link',
                ],
                is_array($validated['links']) ? $validated['links'] : [],
            )
            : [];
        unset($validated['links']);

        if ($existingAttachmentsProvided) {
            $incomingExisting = is_array($request->input('existing_attachments'))
                ? array_values(array_filter(
                    $request->input('existing_attachments'),
                    static fn (mixed $item): bool => is_array($item),
                ))
                : [];
            $validated['attachments'] = array_values(array_merge($incomingExisting, $incomingLinks));
            $replaceFileAttachments = false;
            $attachmentsProvided = true;
        } else {
            if ($linksProvided) {
                $preservedFiles = (! $attachmentsExplicitlySent && $uploadedFiles === [])
                    ? array_values(array_filter(
                        $payloads->normalizeAttachments(
                            $post,
                            null,
                            'api.v1.faculty.classes.posts.attachments.download',
                        ),
                        static fn (array $att): bool => ($att['kind'] ?? '') === 'file',
                    ))
                    : [];

                $validated['attachments'] = array_values(array_merge($preservedFiles, $incomingLinks));
            }
            $replaceFileAttachments = $hasFiles && ! $linksProvided;
            $attachmentsProvided = $linksProvided || $attachmentsExplicitlySent;
        }

        $updated = $classPostService->updatePost(
            class: $class,
            post: $post,
            data: $validated,
            uploadedFiles: is_array($uploadedFiles) ? $uploadedFiles : [],
            replaceFileAttachments: $replaceFileAttachments,
            attachmentsProvided: $attachmentsProvided,
        );

        return response()->json([
            'message' => 'Class post updated successfully.',
            'data' => $payloads->serialize(
                post: $updated,
                includeAudienceIds: true,
                class: $class,
                attachmentDownloadRoute: 'api.v1.faculty.classes.posts.attachments.download',
            ),
        ]);
    }

    public function destroyPost(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassPostPolicy $policy,
        ClassPostService $classPostService,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        if ((int) $post->class_id !== (int) $class->id) {
            abort(404);
        }

        $classPostService->deletePost($post);

        return response()->json([
            'message' => 'Class post deleted successfully.',
        ]);
    }

    public function submissions(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassPostPolicy $policy,
        ClassPostPayloadService $payloads,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        if ((int) $post->class_id !== (int) $class->id) {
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
            ->latest('submitted_at')
            ->get()
            ->map(function (ClassPostSubmission $submission) use ($class, $payloads, $enrollmentByStudentId): array {
                $student = $submission->student;
                $serialized = $payloads->serializeSubmission(
                    $submission,
                    (int) $class->id,
                    'api.v1.faculty.classes.posts.submissions.attachments.download',
                );
                $enrollment = $enrollmentByStudentId->get($submission->student_id);

                return [
                    ...$serialized,
                    'student_id' => $submission->student_id,
                    'enrollment_id' => $enrollment?->id,
                    'student_number' => $student?->student_id !== null ? (string) $student->student_id : null,
                    'student_name' => $student?->full_name ?? "Student #{$submission->student_id}",
                ];
            })
            ->values();

        $activeStudentIds = $submissions->pluck('student_id')->filter()->map(static fn (mixed $id): int => (int) $id)->all();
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
                    'student_id' => (int) $enrollment->student_id,
                    'enrollment_id' => (int) $enrollment->id,
                    'student_number' => $student?->student_id !== null ? (string) $student->student_id : '',
                    'student_name' => $student?->full_name ?? "Student #{$enrollment->student_id}",
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'data' => $submissions->all(),
            'missing_students' => $missingStudents,
            'meta' => [
                'post_id' => $post->id,
                'total_points' => $post->total_points,
                'submission_count' => $submissions->count(),
                'graded_count' => $submissions->filter(static fn (array $s): bool => $s['points'] !== null || ($s['is_excused'] ?? false))->count(),
                'missing_students' => $missingStudents,
            ],
        ]);
    }

    public function gradeSubmission(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassPostSubmission $submission,
        ClassPostPolicy $policy,
        SubmissionGradingService $gradingService,
        ClassPostPayloadService $payloads,
        GradingSystemService $gradingSystem,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        if ((int) $post->class_id !== (int) $class->id || (int) $submission->class_post_id !== (int) $post->id) {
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

        $graded = $gradingService->grade(
            submission: $submission,
            points: $isExcused ? null : (isset($validated['points']) ? (float) $validated['points'] : null),
            feedback: $validated['feedback'] ?? null,
            updateFeedback: array_key_exists('feedback', $validated),
            isExcused: $isExcused,
            rubricScores: $validated['rubric_scores'] ?? null,
            scoreEntryMode: $scoreEntryMode,
            expectedAttemptNumber: isset($validated['attempt_number']) ? (int) $validated['attempt_number'] : null,
            gradingPolicy: $gradingSystem->getConfig($school),
        );

        $graded->loadMissing('student');
        $student = $graded->student;

        return response()->json([
            'message' => $isExcused ? 'Submission marked excused.' : 'Submission graded successfully.',
            'data' => [
                ...$payloads->serializeSubmission(
                    $graded,
                    (int) $class->id,
                    'api.v1.faculty.classes.posts.submissions.attachments.download',
                ),
                'student_id' => $graded->student_id,
                'student_number' => $student?->student_id !== null ? (string) $student->student_id : null,
                'student_name' => $student?->full_name ?? "Student #{$graded->student_id}",
            ],
        ]);
    }

    public function excuseSubmission(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassPostPolicy $policy,
        SubmissionGradingService $gradingService,
        ClassPostPayloadService $payloads,
        GradingSystemService $gradingSystem,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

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

        if (! $policy->isVisibleToEnrollment($post, $enrollment)) {
            throw ValidationException::withMessages([
                'student_id' => 'This classwork is not assigned to the selected student.',
            ]);
        }

        $student = Student::query()->findOrFail($studentId);
        $isExcused = array_key_exists('is_excused', $validated) ? (bool) $validated['is_excused'] : true;
        $feedback = $validated['feedback'] ?? null;

        $graded = DB::transaction(function () use ($isExcused, $gradingService, $class, $post, $student, $feedback, $validated, $gradingSystem): ClassPostSubmission {
            Classes::query()->whereKey($class->id)->lockForUpdate()->firstOrFail();

            if ($isExcused) {
                $graded = $gradingService->excuseMissingStudent($class, $post, $student, $feedback);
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

                $graded = $gradingService->grade(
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

            return $graded;
        });

        return response()->json([
            'message' => $isExcused ? 'Student marked excused.' : 'Score recorded successfully.',
            'data' => [
                ...$payloads->serializeSubmission(
                    $graded,
                    (int) $class->id,
                    'api.v1.faculty.classes.posts.submissions.attachments.download',
                ),
                'student_id' => $graded->student_id,
                'student_number' => $student->student_id !== null ? (string) $student->student_id : null,
                'student_name' => $student->full_name ?? "Student #{$graded->student_id}",
            ],
        ]);
    }

    public function topics(Request $request, Classes $class, ClassPostPolicy $policy, ClassTopicService $topicService): JsonResponse
    {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        return response()->json([
            'data' => $topicService->listForClass($class),
        ]);
    }

    public function storeTopic(Request $request, Classes $class, ClassPostPolicy $policy, ClassTopicService $topicService): JsonResponse
    {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_collapsed' => ['nullable', 'boolean'],
        ]);

        $topic = $topicService->create($class, $validated);

        return response()->json([
            'message' => 'Topic created successfully.',
            'data' => [
                'id' => (int) $topic->id,
                'class_id' => (int) $topic->class_id,
                'title' => (string) $topic->title,
                'description' => $topic->description,
                'sort_order' => (int) $topic->sort_order,
                'is_collapsed' => (bool) $topic->is_collapsed,
            ],
        ], 201);
    }

    public function updateTopic(
        Request $request,
        Classes $class,
        ClassTopic $topic,
        ClassPostPolicy $policy,
        ClassTopicService $topicService,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_collapsed' => ['nullable', 'boolean'],
        ]);

        $updated = $topicService->update($class, $topic, $validated);

        return response()->json([
            'message' => 'Topic updated successfully.',
            'data' => [
                'id' => (int) $updated->id,
                'class_id' => (int) $updated->class_id,
                'title' => (string) $updated->title,
                'description' => $updated->description,
                'sort_order' => (int) $updated->sort_order,
                'is_collapsed' => (bool) $updated->is_collapsed,
            ],
        ]);
    }

    public function destroyTopic(
        Request $request,
        Classes $class,
        ClassTopic $topic,
        ClassPostPolicy $policy,
        ClassTopicService $topicService,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        $topicService->delete($class, $topic);

        return response()->json([
            'message' => 'Topic deleted successfully.',
        ]);
    }

    public function reorderTopics(Request $request, Classes $class, ClassPostPolicy $policy, ClassTopicService $topicService): JsonResponse
    {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        $validated = $request->validate([
            'topic_ids' => ['required', 'array'],
            'topic_ids.*' => ['integer'],
        ]);

        return response()->json([
            'message' => 'Topics reordered successfully.',
            'data' => $topicService->reorder($class, $validated['topic_ids']),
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
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        $studentId = $request->filled('student_id') ? (int) $request->query('student_id') : null;

        return response()->json([
            'data' => $commentService->listForPost($class, $post, $user, $policy, $studentId),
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
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'visibility' => ['nullable', 'string', 'in:class,private'],
            'student_id' => ['nullable', 'integer'],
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
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        $commentService->delete($class, $post, $comment, $user, $policy);

        return response()->json([
            'message' => 'Comment deleted successfully.',
        ]);
    }

    public function gradingSetup(Request $request, Classes $class, ClassPostPolicy $policy, ClassGradingService $classGradingService): JsonResponse
    {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        return response()->json([
            'data' => $classGradingService->getSetup($class),
        ]);
    }

    public function updateGradingSetup(
        Request $request,
        Classes $class,
        ClassPostPolicy $policy,
        ClassGradingService $classGradingService,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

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

        return response()->json([
            'message' => 'Class grading setup saved.',
            'data' => $classGradingService->updateSetup($class, $validated, $user),
        ]);
    }

    public function classworkGradebook(
        Request $request,
        Classes $class,
        ClassPostPolicy $policy,
        ClassGradingService $classGradingService,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        $termPeriodKey = $request->filled('term_period_key') ? (string) $request->query('term_period_key') : null;
        $raw = $classGradingService->buildGradebook($class, $termPeriodKey);
        $setup = $raw['setup'] ?? [];
        $categoriesById = collect($setup['categories'] ?? [])->keyBy('id');

        $posts = collect($raw['posts'] ?? [])->map(static function (array $post) use ($class, $categoriesById): array {
            $category = $post['grading_category_id'] !== null
                ? $categoriesById->get((int) $post['grading_category_id'])
                : null;

            return [
                ...$post,
                'class_id' => (int) $class->id,
                'grading_category_label' => $category['label'] ?? null,
            ];
        })->values()->all();

        $students = collect($raw['students'] ?? [])->map(static function (array $row) use ($categoriesById): array {
            $categoryAveragesByKey = [];
            foreach (($row['category_averages'] ?? []) as $catId => $avg) {
                $cat = $categoriesById->get((int) $catId);
                $key = $cat['key'] ?? (string) $catId;
                $categoryAveragesByKey[$key] = $avg;
            }

            $proposedNumeric = $row['proposed_grade'];
            $proposedDisplay = $row['proposed_symbol']
                ?? ($proposedNumeric !== null ? (string) $proposedNumeric : null);

            return [
                ...$row,
                'category_averages' => $categoryAveragesByKey,
                'proposed_numeric' => $proposedNumeric,
                'proposed_grade' => $proposedDisplay,
            ];
        })->values()->all();

        return response()->json([
            'data' => [
                'class_id' => (int) $class->id,
                'config' => $setup,
                'grading_policy' => $raw['grading_policy'] ?? null,
                'is_shs' => (bool) ($raw['is_shs'] ?? false),
                'term_period_key' => $raw['term_period_key'] ?? null,
                'posts' => $posts,
                'students' => $students,
            ],
        ]);
    }

    public function previewSync(
        Request $request,
        Classes $class,
        ClassPostPolicy $policy,
        ClassGradingService $classGradingService,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        $termPeriodKey = (string) $request->query('term_period_key', 'final');

        return response()->json([
            'data' => $classGradingService->previewSync($class, $termPeriodKey),
        ]);
    }

    public function syncFromClasswork(
        Request $request,
        Classes $class,
        ClassPostPolicy $policy,
        ClassGradingService $classGradingService,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        if ($class->isShs()) {
            return response()->json([
                'error' => true,
                'code' => 'LIS_MANAGED',
                'message' => 'Official SHS term grades are managed through LIS; use the Classwork Gradebook for formative tracking and export.',
            ], 403);
        }

        $validated = $request->validate([
            'term_period_key' => ['required', 'string', 'max:40'],
            'enrollment_ids' => ['nullable', 'array'],
            'enrollment_ids.*' => ['integer'],
        ]);

        try {
            $result = $classGradingService->syncToOfficial(
                class: $class,
                termPeriodKey: (string) $validated['term_period_key'],
                enrollmentIds: $validated['enrollment_ids'] ?? null,
                actor: $user,
            );
        } catch (AccessDeniedHttpException $e) {
            return response()->json([
                'error' => true,
                'code' => 'LIS_MANAGED',
                'message' => $e->getMessage(),
            ], 403);
        }

        return response()->json([
            'message' => 'Proposed classwork grades synced to official sheet.',
            'data' => $result,
        ]);
    }

    /**
     * POST /api/v1/faculty/classes/{class}/posts/{post}/submissions/bulk-action
     *
     * SpeedGrader bulk actions: excuse_missing, apply_default_score, nudge_unsubmitted, apply_late_penalty.
     */
    public function bulkSubmissionAction(
        Request $request,
        Classes $class,
        ClassPost $post,
        ClassPostPolicy $policy,
        SubmissionGradingService $gradingService,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);
        abort_unless((int) $post->class_id === (int) $class->id, 404);

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:excuse_missing,apply_default_score,default_score_missing,nudge_unsubmitted,apply_late_penalty'],
            'default_score' => ['nullable', 'numeric', 'min:0'],
            'penalty_percent' => ['nullable', 'numeric', 'min:1', 'max:100'],
            'feedback' => ['nullable', 'string', 'max:1000'],
            'student_ids' => ['nullable', 'array'],
            'student_ids.*' => ['integer'],
        ]);

        $rawAction = (string) $validated['action'];
        $action = $rawAction === 'default_score_missing' ? 'apply_default_score' : $rawAction;
        $feedback = isset($validated['feedback']) ? mb_trim((string) $validated['feedback']) : null;

        $enrollmentQuery = ClassEnrollment::query()
            ->where('class_id', $class->id)
            ->where(static function ($q): void {
                $q->whereNull('status')->orWhere('status', true);
            })
            ->where(static function ($q): void {
                $q->whereNull('enrollment_status')
                    ->orWhereNotIn('enrollment_status', [
                        ClassEnrollment::STATUS_DROPPED,
                        ClassEnrollment::STATUS_WITHDRAWN,
                    ]);
            })
            ->when(
                ! empty($validated['student_ids']),
                static fn ($q) => $q->whereIn('student_id', array_map(intval(...), $validated['student_ids'])),
            );

        if ($post->audience_mode === 'specific_students' && is_array($post->assigned_student_ids) && $post->assigned_student_ids !== []) {
            $enrollmentQuery->whereIn('id', array_map(intval(...), $post->assigned_student_ids));
        }

        $enrolledStudents = $enrollmentQuery
            ->with('student')
            ->get()
            ->pluck('student')
            ->filter(static fn (mixed $s): bool => $s instanceof Student)
            ->values();

        $existingByStudent = ClassPostSubmission::query()
            ->where('class_post_id', $post->id)
            ->get()
            ->keyBy('student_id');

        $affected = 0;

        if ($action === 'excuse_missing') {
            foreach ($enrolledStudents as $student) {
                $existing = $existingByStudent->get($student->id);
                if ($existing instanceof ClassPostSubmission && in_array($existing->status, ['submitted', 'graded'], true)) {
                    continue;
                }
                $gradingService->excuseMissingStudent($class, $post, $student, $feedback ?: 'Excused by instructor');
                $affected++;
            }
        } elseif ($action === 'apply_default_score') {
            $score = isset($validated['default_score']) ? (float) $validated['default_score'] : 0.0;
            foreach ($enrolledStudents as $student) {
                $existing = $existingByStudent->get($student->id);
                if ($existing instanceof ClassPostSubmission && ($existing->points !== null || $existing->is_excused)) {
                    continue;
                }
                $sub = $existing instanceof ClassPostSubmission
                    ? $existing
                    : ClassPostSubmission::query()->create([
                        'class_post_id' => $post->id,
                        'student_id' => $student->id,
                        'status' => 'submitted',
                        'attempt_number' => 1,
                        'is_late' => false,
                        'is_excused' => false,
                        'submitted_at' => now(),
                    ]);
                $gradingService->grade(
                    submission: $sub,
                    points: $score,
                    feedback: $feedback ?: 'Default score applied',
                    updateFeedback: true,
                    isExcused: false,
                );
                $affected++;
            }
        } elseif ($action === 'apply_late_penalty') {
            $penaltyPct = (float) ($validated['penalty_percent'] ?? 10.0);
            foreach ($enrolledStudents as $student) {
                $sub = $existingByStudent->get($student->id);
                if (! $sub instanceof ClassPostSubmission || ! $sub->is_late || $sub->is_excused || $sub->points === null) {
                    continue;
                }
                $deducted = round(max(0.0, (float) $sub->points * (1.0 - ($penaltyPct / 100.0))), 2);
                $note = $feedback ?: "Late penalty (-{$penaltyPct}%) applied";
                $mergedFeedback = filled($sub->feedback) ? "{$sub->feedback} · {$note}" : $note;
                $gradingService->grade(
                    submission: $sub,
                    points: $deducted,
                    feedback: $mergedFeedback,
                    updateFeedback: true,
                    isExcused: false,
                );
                $affected++;
            }
        } elseif ($action === 'nudge_unsubmitted') {
            $courseLabel = mb_trim((string) ($class->subject_code ?? "Class #{$class->id}"));
            foreach ($enrolledStudents as $student) {
                $existing = $existingByStudent->get($student->id);
                if ($existing instanceof ClassPostSubmission && (in_array($existing->status, ['submitted', 'graded'], true) || $existing->is_excused)) {
                    continue;
                }
                $studentUser = $student->user_id !== null
                    ? User::query()->whereNull('suspended_at')->find($student->user_id)
                    : (filled($student->email)
                        ? User::query()->whereNull('suspended_at')->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $student->email))])->first()
                        : null);
                if (! $studentUser instanceof User) {
                    continue;
                }
                $studentUser->notify(new \App\Notifications\LmsActivityNotification(
                    title: "{$courseLabel} · Reminder: {$post->title}",
                    message: $feedback ?: 'Your instructor sent a reminder to submit this activity.',
                    activityType: 'lms_deadline_reminder',
                    actionUrl: "/student/classes/{$class->id}",
                    meta: ['class_id' => (int) $class->id, 'post_id' => (int) $post->id],
                    channelId: 'ko_academic',
                    category: 'lms',
                ));
                $affected++;
            }
        }

        return response()->json([
            'message' => "Bulk action '{$action}' applied to {$affected} student(s).",
            'data' => [
                'action' => $action,
                'affected_count' => $affected,
            ],
        ]);
    }

    /**
     * POST /api/v1/faculty/classes/{class}/clone-blueprint
     *
     * Clones topics and draft class posts (including rubrics and quiz questions) from a source class owned by the faculty.
     */
    public function cloneBlueprint(
        Request $request,
        Classes $class,
        ClassPostPolicy $policy,
        ClassPostService $classPostService,
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        $validated = $request->validate([
            'source_class_id' => ['required', 'integer', 'exists:classes,id'],
            'include_posts' => ['nullable', 'boolean'],
            'include_topics' => ['nullable', 'boolean'],
        ]);

        $sourceClass = Classes::query()->findOrFail((int) $validated['source_class_id']);
        abort_unless($policy->ownsClass($user, $sourceClass), 403, 'You can only clone blueprints from classes assigned to you.');
        if ((int) $sourceClass->id === (int) $class->id) {
            return response()->json([
                'error' => true,
                'message' => 'Select a different target section to clone a class blueprint.',
            ], 422);
        }

        $topicMap = [];
        $topicsCloned = 0;
        if ((bool) ($validated['include_topics'] ?? true)) {
            $sourceTopics = ClassTopic::query()->where('class_id', $sourceClass->id)->orderBy('sort_order')->get();
            foreach ($sourceTopics as $topic) {
                $created = ClassTopic::query()->create([
                    'class_id' => $class->id,
                    'title' => $topic->title,
                    'description' => $topic->description,
                    'sort_order' => $topic->sort_order,
                ]);
                $topicMap[$topic->id] = $created->id;
                $topicsCloned++;
            }
        }

        $postsCloned = 0;
        if ((bool) ($validated['include_posts'] ?? true)) {
            $faculty = $policy->resolveAuthenticatedFaculty($user);
            $sourcePosts = ClassPost::query()->where('class_id', $sourceClass->id)->orderBy('id')->get();
            foreach ($sourcePosts as $srcPost) {
                $classPostService->createPost(
                    class: $class,
                    data: [
                        'title' => $srcPost->title,
                        'content' => $srcPost->content,
                        'instruction' => $srcPost->instruction,
                        'type' => $srcPost->type instanceof BackedEnum ? $srcPost->type->value : (string) $srcPost->type,
                        'publication_status' => 'draft',
                        'total_points' => $srcPost->total_points,
                        'topic_id' => $srcPost->topic_id !== null ? ($topicMap[$srcPost->topic_id] ?? null) : null,
                        'rubric' => $srcPost->rubric ?? [],
                        'quiz_questions' => $srcPost->quiz_questions ?? null,
                        'allow_unsubmit' => (bool) ($srcPost->allow_unsubmit ?? true),
                    ],
                    uploadedFiles: [],
                    defaultFaculty: $faculty,
                );
                $postsCloned++;
            }
        }

        return response()->json([
            'message' => "Cloned {$topicsCloned} topic(s) and {$postsCloned} draft post(s) into {$class->subject_code}.",
            'data' => [
                'topics_cloned' => $topicsCloned,
                'posts_cloned' => $postsCloned,
            ],
        ], 201);
    }

    public function downloadPostAttachment(
        Request $request,
        Classes $class,
        string $file,
        ClassPostPolicy $policy,
    ): StreamedResponse|JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

        return app(ClassPostAttachmentController::class)->downloadPostAttachment($request, $class, $file);
    }

    public function downloadSubmissionAttachment(
        Request $request,
        Classes $class,
        ClassPost $post,
        string $file,
        ClassPostPolicy $policy,
    ): StreamedResponse|JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && ($user->isFaculty() || $user->canAccessAdminPortal()) && $policy->ownsClass($user, $class), 403);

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
}
