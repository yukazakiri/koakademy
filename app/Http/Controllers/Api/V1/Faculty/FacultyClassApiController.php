<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Faculty;

use App\Http\Controllers\ClassPostAttachmentController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreMobileClassPostRequest;
use App\Learning\ClassPostService;
use App\Learning\SubmissionGradingService;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use App\Services\ClassPostPayloadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
        abort_unless($user instanceof User && $user->isFaculty() && $policy->ownsClass($user, $class), 403);

        $posts = ClassPost::query()
            ->where('class_id', $class->id)
            ->when($request->filled('type'), static fn ($q) => $q->where('type', (string) $request->input('type')))
            ->when(
                $request->filled('publication_status'),
                static fn ($q) => $q->where('publication_status', (string) $request->input('publication_status'))
            )
            ->withCount([
                'submissions as submission_count',
                'submissions as graded_count' => static fn ($query) => $query->whereNotNull('points'),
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
                'graded_count' => (int) ($post->graded_count ?? 0),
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
            && $user->isFaculty()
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

        return response()->json([
            'message' => 'Class post created successfully.',
            'data' => $payloads->serialize(
                post: $post,
                includeAudienceIds: true,
                class: $class,
                attachmentDownloadRoute: 'api.v1.faculty.classes.posts.attachments.download',
            ),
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
        abort_unless($user instanceof User && $user->isFaculty() && $policy->ownsClass($user, $class), 403);

        if ((int) $post->class_id !== (int) $class->id) {
            abort(404);
        }

        $validated = $request->validated();
        $hasFiles = $request->hasFile('attachments');
        $uploadedFiles = $hasFiles ? $request->file('attachments', []) : [];
        $attachmentsExplicitlySent = $request->exists('attachments');
        unset($validated['attachments']);

        $linksProvided = array_key_exists('links', $validated);
        if ($linksProvided) {
            $incomingLinks = array_map(
                static fn (array $link): array => [
                    'name' => (string) ($link['name'] ?? 'Link'),
                    'url' => (string) ($link['url'] ?? ''),
                    'kind' => 'link',
                ],
                is_array($validated['links']) ? $validated['links'] : [],
            );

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
        unset($validated['links']);

        $updated = $classPostService->updatePost(
            class: $class,
            post: $post,
            data: $validated,
            uploadedFiles: is_array($uploadedFiles) ? $uploadedFiles : [],
            replaceFileAttachments: $hasFiles && ! $linksProvided,
            attachmentsProvided: $linksProvided || $attachmentsExplicitlySent,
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
        abort_unless($user instanceof User && $user->isFaculty() && $policy->ownsClass($user, $class), 403);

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
        abort_unless($user instanceof User && $user->isFaculty() && $policy->ownsClass($user, $class), 403);

        if ((int) $post->class_id !== (int) $class->id) {
            abort(404);
        }

        $submissions = $post->submissions()
            ->with(['student'])
            ->latest('submitted_at')
            ->get()
            ->map(function (ClassPostSubmission $submission) use ($class, $payloads): array {
                $student = $submission->student;
                $serialized = $payloads->serializeSubmission(
                    $submission,
                    (int) $class->id,
                    'api.v1.faculty.classes.posts.submissions.attachments.download',
                );

                return [
                    ...$serialized,
                    'student_id' => $submission->student_id,
                    'student_number' => $student?->student_id !== null ? (string) $student->student_id : null,
                    'student_name' => $student?->full_name ?? "Student #{$submission->student_id}",
                ];
            })
            ->values();

        return response()->json([
            'data' => $submissions->all(),
            'meta' => [
                'post_id' => $post->id,
                'total_points' => $post->total_points,
                'submission_count' => $submissions->count(),
                'graded_count' => $submissions->whereNotNull('points')->count(),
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
    ): JsonResponse {
        if ($disabled = $this->ensureClassroomEnabled()) {
            return $disabled;
        }

        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isFaculty() && $policy->ownsClass($user, $class), 403);

        if ((int) $post->class_id !== (int) $class->id || (int) $submission->class_post_id !== (int) $post->id) {
            abort(404);
        }

        $validated = $request->validate([
            'points' => ['required', 'integer', 'min:0'],
            'feedback' => ['nullable', 'string', 'max:5000'],
        ]);

        $graded = $gradingService->grade(
            submission: $submission,
            points: (int) $validated['points'],
            feedback: $validated['feedback'] ?? null,
            updateFeedback: array_key_exists('feedback', $validated),
        );

        return response()->json([
            'message' => 'Submission graded successfully.',
            'data' => $payloads->serializeSubmission(
                $graded,
                (int) $class->id,
                'api.v1.faculty.classes.posts.submissions.attachments.download',
            ),
        ]);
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
        abort_unless($user instanceof User && $user->isFaculty() && $policy->ownsClass($user, $class), 403);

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
        abort_unless($user instanceof User && $user->isFaculty() && $policy->ownsClass($user, $class), 403);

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
