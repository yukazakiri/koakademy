<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Learning\SubmissionService;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;

final class ClassPostPayloadService
{
    /**
     * @return array<string, mixed>
     */
    public function serialize(
        ClassPost $post,
        bool $includeAudienceIds = true,
        ?Classes $class = null,
        string $attachmentDownloadRoute = 'classes.posts.attachments.download',
    ): array {
        $postType = $post->type instanceof ClassPostType ? $post->type->value : (string) $post->type;
        $timezone = (string) config('app.timezone', 'UTC');

        $publicationStatus = is_string($post->publication_status) && $post->publication_status !== ''
            ? $post->publication_status
            : ($post->status === ClassPostPublicationStatus::Draft->value
                ? ClassPostPublicationStatus::Draft->value
                : ClassPostPublicationStatus::Published->value);

        $workflowStatus = is_string($post->status)
            && ! in_array($post->status, ClassPostPublicationStatus::values(), true)
            && $post->status !== ''
            ? $post->status
            : 'backlog';

        $submissionService = app(SubmissionService::class);
        $resolvedClass = $class ?? ($post->relationLoaded('class') ? $post->getRelation('class') : null);
        $effectiveDueAt = $submissionService->resolveEffectiveDueAt($post);
        $effectiveLatePolicy = $resolvedClass instanceof Classes
            ? $submissionService->resolveEffectiveLatePolicy($post, $resolvedClass)
            : ($post->late_policy ?? 'block');

        return [
            'id' => $post->id,
            'class_id' => $post->class_id,
            'title' => $post->title,
            'content' => $post->content,
            'type' => $postType,
            'publication_status' => $publicationStatus,
            'published_at' => $post->published_at?->copy()->timezone($timezone)->toIso8601String(),
            'status' => $workflowStatus,
            'priority' => $post->priority ?? 'medium',
            'start_date' => $post->start_date?->toDateString(),
            'due_date' => $post->due_date?->toDateString(),
            'due_at' => $effectiveDueAt?->copy()->timezone($timezone)->toIso8601String(),
            'late_policy' => $post->late_policy,
            'effective_late_policy' => $effectiveLatePolicy,
            'is_overdue' => $effectiveDueAt !== null && now()->greaterThan($effectiveDueAt),
            'can_submit' => $submissionService->isSubmittable($post),
            'progress_percent' => $post->progress_percent ?? 0,
            'total_points' => $post->total_points,
            'assigned_faculty_id' => $post->assigned_faculty_id,
            'attachments' => $this->normalizeAttachments($post, null, $attachmentDownloadRoute),
            'assignment' => $postType === ClassPostType::Assignment->value ? [
                'instruction' => $post->instruction,
                'audience_mode' => $post->audience_mode ?? 'all_students',
                'assigned_student_ids' => $includeAudienceIds ? ($post->assigned_student_ids ?? []) : [],
                'rubric' => $this->normalizeRubric($post->rubric ?? []),
            ] : null,
            'created_at' => format_timestamp($post->created_at),
        ];
    }

    /**
     * @param  array<int, mixed>|null  $rawAttachments
     * @return list<array{name: string, path: ?string, url: string, kind: string}>
     */
    public function normalizeAttachments(
        ClassPost $post,
        ?array $rawAttachments = null,
        string $downloadRouteName = 'classes.posts.attachments.download',
    ): array {
        $items = $rawAttachments ?? (is_array($post->attachments) ? $post->attachments : []);
        $normalized = [];

        foreach ($items as $attachment) {
            if (is_string($attachment)) {
                $path = mb_trim($attachment);
                if ($path === '') {
                    continue;
                }

                $filename = basename($path);
                $url = ($post->class_id && $filename !== '')
                    ? route($downloadRouteName, ['class' => $post->class_id, 'file' => $filename])
                    : $path;

                $normalized[] = [
                    'name' => $filename !== '' ? $filename : 'Attachment',
                    'path' => $path,
                    'url' => $url,
                    'kind' => 'file',
                ];

                continue;
            }

            if (! is_array($attachment)) {
                continue;
            }

            $rawPath = is_string($attachment['path'] ?? null) && $attachment['path'] !== ''
                ? $attachment['path']
                : null;
            $rawUrl = is_string($attachment['url'] ?? null) ? $attachment['url'] : '';
            $kind = is_string($attachment['kind'] ?? null) && $attachment['kind'] !== ''
                ? $attachment['kind']
                : ($rawPath !== null ? 'file' : 'link');

            if ($kind === 'file') {
                $filename = basename((string) ($rawPath ?? parse_url($rawUrl, PHP_URL_PATH) ?? ''));
                $path = $rawPath ?? ($filename !== '' ? "class-post-attachments/{$filename}" : null);
                $url = ($post->class_id && $filename !== '')
                    ? route($downloadRouteName, ['class' => $post->class_id, 'file' => $filename])
                    : $rawUrl;
                $name = is_string($attachment['name'] ?? null) && $attachment['name'] !== ''
                    ? $attachment['name']
                    : ($filename !== '' ? $filename : 'Attachment');

                $normalized[] = [
                    'name' => $name,
                    'path' => $path,
                    'url' => $url,
                    'kind' => 'file',
                ];

                continue;
            }

            $name = is_string($attachment['name'] ?? null) && $attachment['name'] !== ''
                ? $attachment['name']
                : (basename((string) ($rawUrl !== '' ? $rawUrl : 'Attachment')) ?: 'Attachment');

            $normalized[] = [
                'name' => $name,
                'path' => null,
                'url' => $rawUrl,
                'kind' => 'link',
            ];
        }

        return $normalized;
    }

    /**
     * @return list<array{name: string, path: ?string, url: string, kind: string}>
     */
    public function normalizeSubmissionAttachments(
        ClassPostSubmission $submission,
        int $classId,
        string $downloadRouteName = 'classes.posts.submissions.attachments.download',
    ): array {
        $items = is_array($submission->attachments) ? $submission->attachments : [];
        $normalized = [];

        foreach ($items as $attachment) {
            if (is_string($attachment)) {
                $path = mb_trim($attachment);
                if ($path === '') {
                    continue;
                }

                $filename = basename($path);
                $url = $filename !== ''
                    ? route($downloadRouteName, ['class' => $classId, 'post' => $submission->class_post_id, 'file' => $filename])
                    : $path;

                $normalized[] = [
                    'name' => $filename !== '' ? $filename : 'Attachment',
                    'path' => $path,
                    'url' => $url,
                    'kind' => 'file',
                ];

                continue;
            }

            if (! is_array($attachment)) {
                continue;
            }

            $rawPath = is_string($attachment['path'] ?? null) && $attachment['path'] !== ''
                ? $attachment['path']
                : null;
            $rawUrl = is_string($attachment['url'] ?? null) ? $attachment['url'] : '';
            $filename = basename((string) ($rawPath ?? parse_url($rawUrl, PHP_URL_PATH) ?? ''));
            $path = $rawPath ?? ($filename !== '' ? "class-post-submissions/{$filename}" : null);
            $url = $filename !== ''
                ? route($downloadRouteName, ['class' => $classId, 'post' => $submission->class_post_id, 'file' => $filename])
                : $rawUrl;
            $name = is_string($attachment['name'] ?? null) && $attachment['name'] !== ''
                ? $attachment['name']
                : ($filename !== '' ? $filename : 'Attachment');

            $normalized[] = [
                'name' => $name,
                'path' => $path,
                'url' => $url,
                'kind' => 'file',
            ];
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeSubmission(
        ClassPostSubmission $submission,
        int $classId,
        string $downloadRouteName = 'classes.posts.submissions.attachments.download',
    ): array {
        $timezone = (string) config('app.timezone', 'UTC');

        return [
            'id' => $submission->id,
            'content' => $submission->content,
            'status' => $submission->status,
            'is_late' => (bool) $submission->is_late,
            'points' => $submission->points,
            'feedback' => $submission->feedback,
            'submitted_at' => $submission->submitted_at?->copy()->timezone($timezone)->toIso8601String(),
            'graded_at' => $submission->graded_at?->copy()->timezone($timezone)->toIso8601String(),
            'attachments' => $this->normalizeSubmissionAttachments($submission, $classId, $downloadRouteName),
        ];
    }

    /**
     * @param  array<int, mixed>  $rubric
     * @return array<int, array<string, mixed>>
     */
    private function normalizeRubric(array $rubric): array
    {
        return collect($rubric)
            ->filter(static fn (mixed $criterion): bool => is_array($criterion))
            ->map(static fn (array $criterion): array => [
                'title' => (string) ($criterion['title'] ?? ''),
                'description' => isset($criterion['description']) ? (string) $criterion['description'] : null,
                'points' => (int) ($criterion['points'] ?? 0),
                'levels' => collect($criterion['levels'] ?? [])
                    ->filter(static fn (mixed $level): bool => is_array($level))
                    ->map(static fn (array $level): array => [
                        'title' => (string) ($level['title'] ?? ''),
                        'description' => isset($level['description']) ? (string) $level['description'] : null,
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }
}
