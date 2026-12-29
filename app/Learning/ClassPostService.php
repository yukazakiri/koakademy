<?php

declare(strict_types=1);

namespace App\Learning;

use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Enums\LatePolicy;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\Faculty;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

final class ClassPostService
{
    private const array WORKFLOW_STATUSES = [
        'backlog',
        'in_progress',
        'review',
        'done',
        'blocked',
    ];

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, UploadedFile>  $uploadedFiles
     * @param  list<array{name: string, path: string, url: string, kind: string}>  $preStoredFileAttachments
     */
    public function createPost(
        Classes $class,
        array $data,
        array $uploadedFiles = [],
        ?Faculty $defaultFaculty = null,
        array $preStoredFileAttachments = [],
    ): ClassPost {
        [$publicationStatus, $workflowStatus, $publishedAt] = $this->resolvePublicationAndWorkflow(
            $data,
            defaultPublicationStatus: ClassPostPublicationStatus::Published->value,
        );

        [$dueAt, $dueDate] = $this->resolveDueSchedule($data);

        $latePolicy = isset($data['late_policy']) && in_array($data['late_policy'], LatePolicy::values(), true)
            ? (string) $data['late_policy']
            : null;

        $progressPercent = $workflowStatus === 'done'
            ? 100
            : (int) ($data['progress_percent'] ?? 0);

        $assignedFacultyId = array_key_exists('assigned_faculty_id', $data)
            ? $data['assigned_faculty_id']
            : $defaultFaculty?->id;

        $assignmentPayload = $this->extractAssignmentPayload($class, $data);

        $linkAttachments = $this->extractIncomingLinkAttachments($data['attachments'] ?? []);
        $fileAttachments = array_merge(
            $this->storeUploadedFiles($class, $uploadedFiles),
            $preStoredFileAttachments,
        );

        $post = ClassPost::query()->create([
            'class_id' => $class->id,
            'topic_id' => isset($data['topic_id']) && is_numeric($data['topic_id']) ? (int) $data['topic_id'] : null,
            'title' => (string) $data['title'],
            'content' => $data['content'] ?? null,
            'instruction' => $assignmentPayload['instruction'],
            'type' => $data['type'],
            'publication_status' => $publicationStatus,
            'published_at' => $publishedAt,
            'status' => $workflowStatus,
            'priority' => $data['priority'] ?? 'medium',
            'start_date' => $data['start_date'] ?? null,
            'due_date' => $dueDate,
            'due_at' => $dueAt,
            'late_policy' => $latePolicy,
            'allow_unsubmit' => array_key_exists('allow_unsubmit', $data) ? (bool) $data['allow_unsubmit'] : true,
            'progress_percent' => $progressPercent,
            'total_points' => $data['total_points'] ?? null,
            'grading_category_id' => isset($data['grading_category_id']) && is_numeric($data['grading_category_id']) ? (int) $data['grading_category_id'] : null,
            'term_period_key' => isset($data['term_period_key']) && mb_trim((string) $data['term_period_key']) !== '' ? mb_trim((string) $data['term_period_key']) : null,
            'audience_mode' => $assignmentPayload['audience_mode'],
            'assigned_student_ids' => $assignmentPayload['assigned_student_ids'],
            'rubric' => $assignmentPayload['rubric'],
            'quiz_questions' => $this->normalizeQuizQuestions($data['quiz_questions'] ?? null),
            'assigned_faculty_id' => $assignedFacultyId,
            'attachments' => array_values(array_merge($linkAttachments, $fileAttachments)),
        ]);

        if ($publicationStatus === ClassPostPublicationStatus::Published->value) {
            app(LmsNotificationService::class)->notifyPostPublished($class, $post);
        }

        return $post;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, UploadedFile>  $uploadedFiles
     */
    public function updatePost(
        Classes $class,
        ClassPost $post,
        array $data,
        array $uploadedFiles = [],
        bool $replaceFileAttachments = false,
        bool $attachmentsProvided = false,
    ): ClassPost {
        $existingPubStatus = is_string($post->publication_status) && in_array($post->publication_status, ClassPostPublicationStatus::values(), true)
            ? $post->publication_status
            : ClassPostPublicationStatus::Published->value;
        $existingWorkflowStatus = is_string($post->status) && in_array($post->status, self::WORKFLOW_STATUSES, true)
            ? $post->status
            : 'backlog';

        [$publicationStatus, $workflowStatus, $publishedAt] = $this->resolvePublicationAndWorkflow(
            $data,
            defaultPublicationStatus: $existingPubStatus,
            defaultWorkflowStatus: $existingWorkflowStatus,
            existingPublishedAt: $post->published_at,
        );

        $attributes = [
            'class_id' => $class->id,
            'publication_status' => $publicationStatus,
            'published_at' => $publishedAt,
            'status' => $workflowStatus,
        ];

        if (array_key_exists('title', $data)) {
            $attributes['title'] = (string) $data['title'];
        }
        if (array_key_exists('content', $data)) {
            $attributes['content'] = $data['content'];
        }
        if (array_key_exists('type', $data)) {
            $attributes['type'] = $data['type'];
        }
        if (array_key_exists('priority', $data)) {
            $attributes['priority'] = $data['priority'] ?? 'medium';
        }
        if (array_key_exists('start_date', $data)) {
            $attributes['start_date'] = $data['start_date'];
        }
        if (array_key_exists('due_at', $data) || array_key_exists('due_date', $data)) {
            [$dueAt, $dueDate] = $this->resolveDueSchedule($data);
            $attributes['due_at'] = $dueAt;
            $attributes['due_date'] = $dueDate;
        }
        if (array_key_exists('late_policy', $data)) {
            $attributes['late_policy'] = is_string($data['late_policy']) && in_array($data['late_policy'], LatePolicy::values(), true)
                ? $data['late_policy']
                : null;
        }
        if (array_key_exists('progress_percent', $data)) {
            $attributes['progress_percent'] = (int) ($data['progress_percent'] ?? 0);
        }
        if ($workflowStatus === 'done') {
            $attributes['progress_percent'] = 100;
        }
        if (array_key_exists('total_points', $data)) {
            $attributes['total_points'] = $data['total_points'];
        }
        if (array_key_exists('topic_id', $data)) {
            $attributes['topic_id'] = isset($data['topic_id']) && is_numeric($data['topic_id']) ? (int) $data['topic_id'] : null;
        }
        if (array_key_exists('grading_category_id', $data)) {
            $attributes['grading_category_id'] = isset($data['grading_category_id']) && is_numeric($data['grading_category_id']) ? (int) $data['grading_category_id'] : null;
        }
        if (array_key_exists('term_period_key', $data)) {
            $trimmedTerm = isset($data['term_period_key']) ? mb_trim((string) $data['term_period_key']) : '';
            $attributes['term_period_key'] = $trimmedTerm !== '' ? $trimmedTerm : null;
        }
        if (array_key_exists('allow_unsubmit', $data)) {
            $attributes['allow_unsubmit'] = (bool) $data['allow_unsubmit'];
        }
        if (array_key_exists('assigned_faculty_id', $data)) {
            $attributes['assigned_faculty_id'] = $data['assigned_faculty_id'];
        }
        if (array_key_exists('quiz_questions', $data)) {
            $attributes['quiz_questions'] = $this->normalizeQuizQuestions($data['quiz_questions']);
        }

        $effectiveType = $data['type'] ?? ($post->type instanceof ClassPostType ? $post->type->value : (string) $post->type);
        $hasAssignmentFields = array_key_exists('type', $data)
            || array_key_exists('instruction', $data)
            || array_key_exists('audience_mode', $data)
            || array_key_exists('assigned_student_ids', $data)
            || array_key_exists('rubric', $data);

        if ($hasAssignmentFields) {
            $assignmentInput = [
                'type' => $effectiveType,
                'instruction' => array_key_exists('instruction', $data) ? $data['instruction'] : $post->instruction,
                'audience_mode' => array_key_exists('audience_mode', $data) ? $data['audience_mode'] : ($post->audience_mode ?? 'all_students'),
                'assigned_student_ids' => array_key_exists('assigned_student_ids', $data) ? $data['assigned_student_ids'] : ($post->assigned_student_ids ?? []),
                'rubric' => array_key_exists('rubric', $data) ? $data['rubric'] : ($post->rubric ?? []),
            ];

            $assignmentPayload = $this->extractAssignmentPayload($class, $assignmentInput);
            $attributes['instruction'] = $assignmentPayload['instruction'];
            $attributes['audience_mode'] = $assignmentPayload['audience_mode'];
            $attributes['assigned_student_ids'] = $assignmentPayload['assigned_student_ids'];
            $attributes['rubric'] = $assignmentPayload['rubric'];
        }

        $pathsToDeleteAfterCommit = [];

        if ($replaceFileAttachments && $uploadedFiles !== []) {
            $pathsToDeleteAfterCommit = $this->extractFilePaths($post->attachments ?? []);
            $attributes['attachments'] = $this->storeUploadedFiles($class, $uploadedFiles);
        } elseif ($attachmentsProvided || $uploadedFiles !== []) {
            [$mergedAttachments, $removedPaths] = $this->reconcileStructuredAttachments(
                $class,
                $post->attachments ?? [],
                is_array($data['attachments'] ?? null) ? $data['attachments'] : [],
                $uploadedFiles,
            );
            $pathsToDeleteAfterCommit = $removedPaths;
            $attributes['attachments'] = $mergedAttachments;
        }

        DB::transaction(function () use ($post, $attributes): void {
            $post->update($attributes);
        });

        foreach ($pathsToDeleteAfterCommit as $path) {
            $this->deleteStoredPath($path);
        }

        $fresh = $post->fresh() ?? $post;

        if ($existingPubStatus !== ClassPostPublicationStatus::Published->value && $publicationStatus === ClassPostPublicationStatus::Published->value) {
            app(LmsNotificationService::class)->notifyPostPublished($class, $fresh);
        }

        return $fresh;
    }

    /**
     * Independently duplicate stored file attachments onto private storage for another class section.
     *
     * @param  array<int, mixed>  $sourceAttachments
     * @return list<array{name: string, path: string, url: string, kind: string}>
     */
    public function duplicateStoredFileAttachments(Classes $targetClass, array $sourceAttachments): array
    {
        $duplicated = [];

        try {
            foreach ($sourceAttachments as $attachment) {
                if (is_array($attachment) && ($attachment['kind'] ?? null) === 'link') {
                    continue;
                }

                $sourcePath = $this->resolveStoredPathFromAttachment($attachment);
                if (
                    $sourcePath === ''
                    || str_contains($sourcePath, '..')
                    || str_contains($sourcePath, "\0")
                    || str_starts_with($sourcePath, '/')
                    || str_starts_with($sourcePath, '\\')
                ) {
                    continue;
                }

                $sourceDisk = null;
                if (Storage::disk('private')->exists($sourcePath)) {
                    $sourceDisk = 'private';
                } elseif (Storage::disk('public')->exists($sourcePath)) {
                    $sourceDisk = 'public';
                } elseif (Storage::disk((string) config('filesystems.default'))->exists($sourcePath)) {
                    $sourceDisk = (string) config('filesystems.default');
                }

                if ($sourceDisk === null) {
                    continue;
                }

                $originalName = is_array($attachment) && is_string($attachment['name'] ?? null) && $attachment['name'] !== ''
                    ? $attachment['name']
                    : basename($sourcePath);

                $extension = pathinfo($sourcePath, PATHINFO_EXTENSION);
                if ($extension === '') {
                    $extension = pathinfo($originalName, PATHINFO_EXTENSION);
                }
                $safeExt = preg_replace('/[^a-zA-Z0-9]/', '', (string) $extension) ?? '';
                $newFilename = Str::random(40).($safeExt !== '' ? '.'.mb_strtolower($safeExt) : '');
                $newPath = "class-post-attachments/{$newFilename}";

                if ($sourceDisk === 'private') {
                    $copied = Storage::disk('private')->copy($sourcePath, $newPath);
                } else {
                    $stream = Storage::disk($sourceDisk)->readStream($sourcePath);
                    if (is_resource($stream)) {
                        try {
                            $copied = Storage::disk('private')->writeStream($newPath, $stream);
                        } finally {
                            if (is_resource($stream)) {
                                fclose($stream);
                            }
                        }
                    } else {
                        $contents = Storage::disk($sourceDisk)->get($sourcePath);
                        $copied = $contents !== null && Storage::disk('private')->put($newPath, $contents);
                    }
                }

                if (! $copied) {
                    continue;
                }

                $duplicated[] = [
                    'name' => $originalName,
                    'path' => $newPath,
                    'url' => route('classes.posts.attachments.download', [
                        'class' => $targetClass->id,
                        'file' => $newFilename,
                    ]),
                    'kind' => 'file',
                ];
            }
        } catch (Throwable $e) {
            foreach ($duplicated as $item) {
                Storage::disk('private')->delete($item['path']);
            }
            throw $e;
        }

        return $duplicated;
    }

    /**
     * @param  array<int, UploadedFile>  $uploadedFiles
     * @return list<array{name: string, path: string, url: string, kind: string}>
     */
    public function appendAttachments(ClassPost $post, array $uploadedFiles): array
    {
        $class = $post->class()->first() ?? Classes::query()->findOrFail($post->class_id);
        $newAttachments = $this->storeUploadedFiles($class, $uploadedFiles);

        $existing = is_array($post->attachments) ? array_values($post->attachments) : [];

        DB::transaction(function () use ($post, $existing, $newAttachments): void {
            $post->attachments = array_values(array_merge($existing, $newAttachments));
            $post->save();
        });

        return $newAttachments;
    }

    public function deleteAttachmentByIndex(ClassPost $post, int $index): ClassPost
    {
        $attachments = is_array($post->attachments) ? array_values($post->attachments) : [];

        if (! array_key_exists($index, $attachments)) {
            throw new NotFoundHttpException('Attachment not found');
        }

        $removed = $attachments[$index];
        $removedPath = $this->resolveStoredPathFromAttachment($removed);

        array_splice($attachments, $index, 1);

        DB::transaction(function () use ($post, $attachments): void {
            $post->attachments = array_values($attachments);
            $post->save();
        });

        if ($removedPath !== '') {
            $this->deleteStoredPath($removedPath);
        }

        return $post->fresh() ?? $post;
    }

    public function updateWorkflowStatus(ClassPost $post, string $workflowStatus): ClassPost
    {
        if (! in_array($workflowStatus, self::WORKFLOW_STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => 'The selected workflow status is invalid.',
            ]);
        }

        $post->update([
            'status' => $workflowStatus,
            'progress_percent' => $workflowStatus === 'done' ? 100 : $post->progress_percent,
        ]);

        return $post->fresh() ?? $post;
    }

    public function deletePost(ClassPost $post, bool $force = false): void
    {
        if ($force) {
            $paths = $this->extractFilePaths($post->attachments ?? []);

            DB::transaction(function () use ($post): void {
                $post->forceDelete();
            });

            foreach ($paths as $path) {
                $this->deleteStoredPath($path);
            }

            return;
        }

        $post->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: string, 2: ?Carbon}
     */
    private function resolvePublicationAndWorkflow(
        array $data,
        string $defaultPublicationStatus,
        string $defaultWorkflowStatus = 'backlog',
        ?Carbon $existingPublishedAt = null,
    ): array {
        $pubValues = ClassPostPublicationStatus::values();
        $rawPub = $data['publication_status'] ?? null;
        $rawStatus = $data['status'] ?? null;

        if (is_string($rawPub) && in_array($rawPub, $pubValues, true)) {
            $publicationStatus = $rawPub;
        } elseif (is_string($rawStatus) && in_array($rawStatus, $pubValues, true)) {
            $publicationStatus = $rawStatus;
        } else {
            $publicationStatus = $defaultPublicationStatus;
        }

        if (is_string($rawStatus) && in_array($rawStatus, self::WORKFLOW_STATUSES, true)) {
            $workflowStatus = $rawStatus;
        } else {
            $workflowStatus = $defaultWorkflowStatus;
        }

        $publishedAt = $existingPublishedAt;
        if (array_key_exists('published_at', $data)) {
            $publishedAt = filled($data['published_at'])
                ? Carbon::parse((string) $data['published_at'])
                : null;
        }

        if ($publicationStatus === ClassPostPublicationStatus::Scheduled->value && $publishedAt === null) {
            throw ValidationException::withMessages([
                'published_at' => 'A publish date and time is required when publication status is scheduled.',
            ]);
        }

        if ($publicationStatus === ClassPostPublicationStatus::Published->value && $publishedAt === null) {
            $publishedAt = now();
        }

        return [$publicationStatus, $workflowStatus, $publishedAt];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: ?Carbon, 1: ?string}
     */
    private function resolveDueSchedule(array $data): array
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $rawDueAt = $data['due_at'] ?? null;
        $rawDueDate = $data['due_date'] ?? null;

        if (filled($rawDueAt)) {
            $dueAt = Carbon::parse((string) $rawDueAt, $timezone);
            $dueDate = filled($rawDueDate)
                ? Carbon::parse((string) $rawDueDate, $timezone)->toDateString()
                : $dueAt->copy()->timezone($timezone)->toDateString();

            return [$dueAt, $dueDate];
        }

        if (filled($rawDueDate)) {
            $dueDate = Carbon::parse((string) $rawDueDate, $timezone)->toDateString();
            $dueAt = Carbon::parse($dueDate, $timezone)->endOfDay();

            return [$dueAt, $dueDate];
        }

        return [null, null];
    }

    /**
     * @param  array<int, UploadedFile>  $uploadedFiles
     * @return list<array{name: string, path: string, url: string, kind: string}>
     */
    private function storeUploadedFiles(Classes $class, array $uploadedFiles): array
    {
        $stored = [];

        foreach ($uploadedFiles as $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $path = $file->store('class-post-attachments', 'private');
            $filename = basename($path);

            $stored[] = [
                'name' => $file->getClientOriginalName() ?: $file->hashName(),
                'path' => $path,
                'url' => route('classes.posts.attachments.download', [
                    'class' => $class->id,
                    'file' => $filename,
                ]),
                'kind' => 'file',
            ];
        }

        return $stored;
    }

    /**
     * @return list<array{name: string, path: null, url: string, kind: string}>
     */
    private function extractIncomingLinkAttachments(mixed $rawAttachments): array
    {
        if (! is_array($rawAttachments)) {
            return [];
        }

        $links = [];
        foreach ($rawAttachments as $item) {
            if (! is_array($item) || empty($item['url'])) {
                continue;
            }

            $links[] = [
                'name' => (string) ($item['name'] ?? basename((string) $item['url']) ?: 'Attachment'),
                'path' => null,
                'url' => (string) $item['url'],
                'kind' => 'link',
            ];
        }

        return $links;
    }

    /**
     * @param  array<int, mixed>  $existingAttachments
     * @param  array<int, mixed>  $incomingAttachments
     * @param  array<int, UploadedFile>  $uploadedFiles
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function reconcileStructuredAttachments(
        Classes $class,
        array $existingAttachments,
        array $incomingAttachments,
        array $uploadedFiles,
    ): array {
        $existingByPath = [];
        $existingByUrl = [];
        $existingByBasename = [];

        foreach ($existingAttachments as $existing) {
            $path = $this->resolveStoredPathFromAttachment($existing);
            if ($path !== '') {
                $existingByPath[$path] = $path;
                $existingByBasename[basename($path)] = $path;
            }
            if (is_array($existing) && ! empty($existing['url'])) {
                $existingByUrl[(string) $existing['url']] = $path;
                $urlBasename = basename((string) (parse_url((string) $existing['url'], PHP_URL_PATH) ?? ''));
                if ($urlBasename !== '' && $path !== '') {
                    $existingByBasename[$urlBasename] = $path;
                }
            }
        }

        $keptItems = [];
        $keptPaths = [];

        foreach ($incomingAttachments as $item) {
            if (! is_array($item)) {
                continue;
            }

            $kind = (string) ($item['kind'] ?? 'link');
            $url = (string) ($item['url'] ?? '');
            $name = (string) ($item['name'] ?? 'Attachment');

            if ($kind === 'file') {
                $incomingPath = is_string($item['path'] ?? null) ? mb_trim($item['path']) : '';
                $resolvedPath = '';

                if ($incomingPath !== '' && ! str_contains($incomingPath, '..') && isset($existingByPath[$incomingPath])) {
                    $resolvedPath = $existingByPath[$incomingPath];
                } elseif ($url !== '' && isset($existingByUrl[$url])) {
                    $resolvedPath = $existingByUrl[$url];
                } else {
                    $urlBasename = basename((string) (parse_url($url, PHP_URL_PATH) ?? ''));
                    if ($urlBasename !== '' && ! str_contains($urlBasename, '..') && isset($existingByBasename[$urlBasename])) {
                        $resolvedPath = $existingByBasename[$urlBasename];
                    }
                }

                if ($resolvedPath === '' || str_contains($resolvedPath, '..')) {
                    continue;
                }

                $keptPaths[] = $resolvedPath;

                $filename = basename($resolvedPath);
                $canonicalUrl = route('classes.posts.attachments.download', ['class' => $class->id, 'file' => $filename]);

                $keptItems[] = [
                    'name' => $name,
                    'path' => $resolvedPath,
                    'url' => $canonicalUrl,
                    'kind' => 'file',
                ];
            } else {
                $keptItems[] = [
                    'name' => $name,
                    'path' => null,
                    'url' => $url,
                    'kind' => 'link',
                ];
            }
        }

        $removedPaths = array_values(array_diff(array_values($existingByPath), $keptPaths));
        $newFileAttachments = $this->storeUploadedFiles($class, $uploadedFiles);

        return [
            array_values(array_merge($keptItems, $newFileAttachments)),
            $removedPaths,
        ];
    }

    /**
     * @param  array<int, mixed>  $attachments
     * @return list<string>
     */
    private function extractFilePaths(array $attachments): array
    {
        $paths = [];
        foreach ($attachments as $attachment) {
            $path = $this->resolveStoredPathFromAttachment($attachment);
            if ($path !== '') {
                $paths[] = $path;
            }
        }

        return array_values(array_unique($paths));
    }

    private function resolveStoredPathFromAttachment(mixed $attachment): string
    {
        if (is_string($attachment)) {
            return $attachment;
        }

        if (! is_array($attachment)) {
            return '';
        }

        if (is_string($attachment['path'] ?? null) && $attachment['path'] !== '') {
            return $attachment['path'];
        }

        if (($attachment['kind'] ?? null) === 'file' && is_string($attachment['url'] ?? null) && $attachment['url'] !== '') {
            $filename = basename((string) (parse_url($attachment['url'], PHP_URL_PATH) ?? ''));

            return $filename !== '' ? "class-post-attachments/{$filename}" : '';
        }

        return '';
    }

    private function deleteStoredPath(string $path): void
    {
        if ($path === '' || str_contains($path, '..')) {
            return;
        }

        Storage::disk('private')->delete($path);
        Storage::disk('public')->delete($path);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{instruction: ?string, audience_mode: string, assigned_student_ids: list<int>, rubric: list<array<string, mixed>>}
     */
    private function extractAssignmentPayload(Classes $class, array $data): array
    {
        $type = $data['type'] instanceof ClassPostType ? $data['type']->value : (string) ($data['type'] ?? '');

        if ($type !== ClassPostType::Assignment->value) {
            return [
                'instruction' => isset($data['instruction']) && $data['instruction'] !== '' ? (string) $data['instruction'] : null,
                'audience_mode' => 'all_students',
                'assigned_student_ids' => [],
                'rubric' => $this->normalizeRubric(is_array($data['rubric'] ?? null) ? $data['rubric'] : []),
            ];
        }

        $audienceMode = (string) ($data['audience_mode'] ?? 'all_students');
        $requestedEnrollmentIds = is_array($data['assigned_student_ids'] ?? null)
            ? $data['assigned_student_ids']
            : [];

        $assignedStudentIds = $this->resolveClassEnrollmentIds($class, $requestedEnrollmentIds);

        if ($audienceMode === 'specific_students' && $assignedStudentIds === []) {
            throw ValidationException::withMessages([
                'assigned_student_ids' => 'Select at least one enrolled student for this assignment.',
            ]);
        }

        return [
            'instruction' => isset($data['instruction']) ? (string) $data['instruction'] : null,
            'audience_mode' => $audienceMode,
            'assigned_student_ids' => $audienceMode === 'specific_students' ? $assignedStudentIds : [],
            'rubric' => $this->normalizeRubric(is_array($data['rubric'] ?? null) ? $data['rubric'] : []),
        ];
    }

    /**
     * @param  array<int, mixed>  $rubric
     * @return list<array<string, mixed>>
     */
    private function normalizeRubric(array $rubric): array
    {
        return collect($rubric)
            ->filter(static fn (mixed $criterion): bool => is_array($criterion))
            ->map(static function (array $criterion): array {
                $levels = collect($criterion['levels'] ?? [])
                    ->filter(static fn (mixed $level): bool => is_array($level))
                    ->map(static fn (array $level): array => [
                        'title' => (string) ($level['title'] ?? ''),
                        'description' => isset($level['description']) ? (string) $level['description'] : null,
                    ])
                    ->values()
                    ->all();

                return [
                    'title' => (string) ($criterion['title'] ?? ''),
                    'description' => isset($criterion['description']) ? (string) $criterion['description'] : null,
                    'points' => (int) ($criterion['points'] ?? 0),
                    'levels' => $levels,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<int, mixed>  $requestedEnrollmentIds
     * @return list<int>
     */
    private function resolveClassEnrollmentIds(Classes $class, array $requestedEnrollmentIds): array
    {
        $normalizedIds = collect($requestedEnrollmentIds)
            ->map(static fn (mixed $id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($normalizedIds === []) {
            return [];
        }

        return ClassEnrollment::query()
            ->where('class_id', $class->id)
            ->whereIn('id', $normalizedIds)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function normalizeQuizQuestions(mixed $raw): ?array
    {
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $normalized = [];
        foreach (array_values($raw) as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }
            $prompt = mb_trim((string) ($item['prompt'] ?? $item['question'] ?? ''));
            if ($prompt === '') {
                continue;
            }
            $kind = mb_strtolower(mb_trim((string) ($item['kind'] ?? 'multiple_choice')));
            if (! in_array($kind, ['multiple_choice', 'true_false', 'short_answer'], true)) {
                $kind = 'multiple_choice';
            }
            $choices = [];
            if ($kind === 'true_false') {
                $choices = ['True', 'False'];
            } elseif (is_array($item['choices'] ?? null)) {
                $choices = array_values(array_filter(
                    array_map(static fn (mixed $c): string => mb_trim((string) $c), $item['choices']),
                    static fn (string $c): bool => $c !== '',
                ));
            }
            $points = max(1, (int) ($item['points'] ?? 1));
            $correctAnswer = mb_trim((string) ($item['correct_answer'] ?? ''));
            $normalized[] = [
                'id' => mb_trim((string) ($item['id'] ?? '')) !== '' ? mb_trim((string) $item['id']) : 'q'.($idx + 1),
                'kind' => $kind,
                'prompt' => $prompt,
                'choices' => $choices,
                'correct_answer' => $correctAnswer,
                'points' => $points,
            ];
        }

        return $normalized !== [] ? $normalized : null;
    }
}
