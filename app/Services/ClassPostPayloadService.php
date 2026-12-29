<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Learning\SubmissionService;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\ClassPostSubmissionAttempt;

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

        $topicTitle = $post->topic_id !== null
            ? ($post->relationLoaded('topic') ? $post->topic?->title : $post->topic()->value('title'))
            : null;
        $categoryLabel = $post->grading_category_id !== null
            ? ($post->relationLoaded('gradingCategory') ? $post->gradingCategory?->label : $post->gradingCategory()->value('label'))
            : null;

        return [
            'id' => $post->id,
            'class_id' => $post->class_id,
            'topic_id' => $post->topic_id !== null ? (int) $post->topic_id : null,
            'topic_title' => $topicTitle,
            'title' => $post->title,
            'content' => $post->content,
            'instruction' => $post->instruction,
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
            'allow_unsubmit' => (bool) ($post->allow_unsubmit ?? true),
            'is_overdue' => $effectiveDueAt !== null && now()->greaterThan($effectiveDueAt),
            'can_submit' => $submissionService->isSubmittable($post),
            'progress_percent' => $post->progress_percent ?? 0,
            'total_points' => $post->total_points,
            'grading_category_id' => $post->grading_category_id !== null ? (int) $post->grading_category_id : null,
            'grading_category_label' => $categoryLabel,
            'term_period_key' => $post->term_period_key,
            'assigned_faculty_id' => $post->assigned_faculty_id,
            'attachments' => $this->normalizeAttachments($post, null, $attachmentDownloadRoute),
            'rubric' => $this->normalizeRubric($post->rubric ?? []),
            'audience_mode' => $post->audience_mode ?? 'all_students',
            'assigned_student_ids' => $includeAudienceIds ? ($post->assigned_student_ids ?? []) : [],
            'quiz_questions' => $this->normalizeQuizQuestionsForViewer(
                is_array($post->quiz_questions) ? $post->quiz_questions : [],
                includeAnswers: $includeAudienceIds,
            ),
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

        return $this->normalizeSubmissionAttachmentsFromArray(
            $items,
            (int) $submission->class_post_id,
            $classId,
            $downloadRouteName,
        );
    }

    /**
     * @param  array<int, mixed>  $items
     * @return list<array{name: string, path: ?string, url: string, kind: string}>
     */
    public function normalizeSubmissionAttachmentsFromArray(
        array $items,
        int $classPostId,
        int $classId,
        string $downloadRouteName = 'classes.posts.submissions.attachments.download',
    ): array {
        $normalized = [];

        foreach ($items as $attachment) {
            if (is_string($attachment)) {
                $path = mb_trim($attachment);
                if ($path === '') {
                    continue;
                }

                $filename = basename($path);
                $url = $filename !== ''
                    ? route($downloadRouteName, ['class' => $classId, 'post' => $classPostId, 'file' => $filename])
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
                ? route($downloadRouteName, ['class' => $classId, 'post' => $classPostId, 'file' => $filename])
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
        $submission->loadMissing('attempts');

        return [
            'id' => $submission->id,
            'content' => $submission->content,
            'status' => $submission->status,
            'attempt_number' => (int) ($submission->attempt_number ?? 1),
            'is_late' => (bool) $submission->is_late,
            'is_excused' => (bool) ($submission->is_excused ?? false),
            'points' => $submission->points,
            'feedback' => $submission->feedback,
            'rubric_scores' => $submission->rubric_scores,
            'quiz_answers' => $submission->quiz_answers,
            'submitted_at' => $submission->submitted_at?->copy()->timezone($timezone)->toIso8601String(),
            'unsubmitted_at' => $submission->unsubmitted_at?->copy()->timezone($timezone)->toIso8601String(),
            'graded_at' => $submission->graded_at?->copy()->timezone($timezone)->toIso8601String(),
            'attachments' => $this->normalizeSubmissionAttachments($submission, $classId, $downloadRouteName),
            'attempts' => $submission->attempts->map(fn (ClassPostSubmissionAttempt $attempt): array => [
                'id' => $attempt->id,
                'attempt_number' => (int) $attempt->attempt_number,
                'content' => $attempt->content,
                'status' => $attempt->status,
                'is_late' => (bool) $attempt->is_late,
                'points' => $attempt->points,
                'feedback' => $attempt->feedback,
                'rubric_scores' => $attempt->rubric_scores,
                'submitted_at' => $attempt->submitted_at?->copy()->timezone($timezone)->toIso8601String(),
                'unsubmitted_at' => $attempt->unsubmitted_at?->copy()->timezone($timezone)->toIso8601String(),
                'graded_at' => $attempt->graded_at?->copy()->timezone($timezone)->toIso8601String(),
                'attachments' => $this->normalizeSubmissionAttachmentsFromArray(
                    is_array($attempt->attachments) ? $attempt->attachments : [],
                    (int) $submission->class_post_id,
                    $classId,
                    $downloadRouteName,
                ),
            ])->values()->all(),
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

    /**
     * @param  array<int, mixed>  $questions
     * @return list<array<string, mixed>>
     */
    private function normalizeQuizQuestionsForViewer(array $questions, bool $includeAnswers): array
    {
        $out = [];
        foreach (array_values($questions) as $idx => $q) {
            if (! is_array($q)) {
                continue;
            }
            $row = [
                'id' => (string) ($q['id'] ?? ('q'.($idx + 1))),
                'kind' => (string) ($q['kind'] ?? 'multiple_choice'),
                'prompt' => (string) ($q['prompt'] ?? ''),
                'choices' => array_values(array_map(strval(...), is_array($q['choices'] ?? null) ? $q['choices'] : [])),
                'points' => max(1, (int) ($q['points'] ?? 1)),
            ];
            if ($includeAnswers) {
                $row['correct_answer'] = (string) ($q['correct_answer'] ?? '');
            }
            $out[] = $row;
        }

        return $out;
    }
}
