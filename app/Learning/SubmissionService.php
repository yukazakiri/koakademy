<?php

declare(strict_types=1);

namespace App\Learning;

use App\Enums\ClassPostType;
use App\Enums\LatePolicy;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\Student;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

final class SubmissionService
{
    private const array SUBMITTABLE_TYPES = [
        ClassPostType::Assignment->value,
        ClassPostType::Activity->value,
        ClassPostType::Quiz->value,
    ];

    public function isSubmittable(ClassPost $post): bool
    {
        $type = $post->type instanceof ClassPostType ? $post->type->value : (string) $post->type;

        return in_array($type, self::SUBMITTABLE_TYPES, true);
    }

    public function resolveEffectiveLatePolicy(ClassPost $post, Classes $class): string
    {
        if (is_string($post->late_policy) && in_array($post->late_policy, LatePolicy::values(), true)) {
            return $post->late_policy;
        }

        if ((bool) ($class->settings['allow_late_submissions'] ?? false)) {
            return LatePolicy::MarkLate->value;
        }

        return LatePolicy::Block->value;
    }

    public function resolveEffectiveDueAt(ClassPost $post): ?CarbonInterface
    {
        if ($post->due_at !== null) {
            return $post->due_at;
        }

        if ($post->due_date !== null) {
            $timezone = (string) config('app.timezone', 'UTC');

            return Carbon::parse($post->due_date->toDateString(), $timezone)->endOfDay();
        }

        return null;
    }

    /**
     * @param  array<int, UploadedFile>  $uploadedFiles
     */
    public function submit(
        Classes $class,
        ClassPost $post,
        Student $student,
        ?string $content,
        array $uploadedFiles = [],
        string $downloadRoute = 'classes.posts.submissions.attachments.download',
    ): ClassPostSubmission {
        if ((int) $post->class_id !== (int) $class->id) {
            abort(404);
        }

        if (! $this->isSubmittable($post)) {
            throw ValidationException::withMessages([
                'post' => 'This post does not accept submissions.',
            ]);
        }

        $alreadySubmitted = ClassPostSubmission::query()
            ->where('class_post_id', $post->id)
            ->where('student_id', $student->id)
            ->exists();

        if ($alreadySubmitted) {
            throw ValidationException::withMessages([
                'submission' => 'You have already submitted this assignment.',
            ]);
        }

        $trimmed = $content !== null ? mb_trim($content) : null;
        $normalizedContent = ($trimmed !== null && $trimmed !== '') ? $trimmed : null;

        $files = array_values(array_filter(
            $uploadedFiles,
            static fn (mixed $file): bool => $file instanceof UploadedFile,
        ));

        if ($normalizedContent === null && $files === []) {
            throw ValidationException::withMessages([
                'content' => 'Please provide a written response or attach at least one file.',
            ]);
        }

        $isLate = false;
        $dueAt = $this->resolveEffectiveDueAt($post);

        if ($dueAt !== null && now()->greaterThan($dueAt)) {
            $policy = $this->resolveEffectiveLatePolicy($post, $class);

            if ($policy === LatePolicy::Block->value) {
                throw ValidationException::withMessages([
                    'due_at' => 'The submission deadline for this assignment has passed.',
                ]);
            }

            $isLate = $policy === LatePolicy::MarkLate->value;
        }

        $storedPaths = [];
        $attachments = [];

        try {
            foreach ($files as $file) {
                $path = $file->store('class-post-submissions', 'private');
                if (! is_string($path) || $path === '') {
                    continue;
                }

                $storedPaths[] = $path;
                $filename = basename($path);

                $attachments[] = [
                    'name' => $file->getClientOriginalName() ?: $file->hashName(),
                    'path' => $path,
                    'url' => route($downloadRoute, [
                        'class' => $class->id,
                        'post' => $post->id,
                        'file' => $filename,
                    ]),
                    'kind' => 'file',
                ];
            }

            return DB::transaction(fn (): ClassPostSubmission => ClassPostSubmission::query()->create([
                'class_post_id' => $post->id,
                'student_id' => $student->id,
                'content' => $normalizedContent,
                'attachments' => $attachments,
                'status' => 'submitted',
                'is_late' => $isLate,
                'submitted_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            $this->deleteStoredPaths($storedPaths);

            throw ValidationException::withMessages([
                'submission' => 'You have already submitted this assignment.',
            ]);
        } catch (QueryException $e) {
            $this->deleteStoredPaths($storedPaths);

            if ($this->isUniqueConstraintViolation($e)) {
                throw ValidationException::withMessages([
                    'submission' => 'You have already submitted this assignment.',
                ]);
            }

            throw $e;
        } catch (Throwable $e) {
            $this->deleteStoredPaths($storedPaths);

            throw $e;
        }
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

        return in_array($sqlState, ['23000', '23505'], true);
    }

    /**
     * @param  list<string>  $paths
     */
    private function deleteStoredPaths(array $paths): void
    {
        foreach ($paths as $path) {
            if ($path !== '' && ! str_contains($path, '..')) {
                Storage::disk('private')->delete($path);
                Storage::disk('public')->delete($path);
            }
        }
    }
}
