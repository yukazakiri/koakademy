<?php

declare(strict_types=1);

namespace App\Learning;

use App\Enums\ClassPostType;
use App\Enums\LatePolicy;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\ClassPostSubmissionAttempt;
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

            $submission = DB::transaction(function () use ($post, $student, $normalizedContent, $attachments, $isLate): ClassPostSubmission {
                $existing = ClassPostSubmission::query()
                    ->where('class_post_id', $post->id)
                    ->where('student_id', $student->id)
                    ->lockForUpdate()
                    ->first();

                if ($existing instanceof ClassPostSubmission && ! in_array($existing->status, ['unsubmitted', 'draft'], true)) {
                    throw ValidationException::withMessages([
                        'submission' => 'You have already submitted this assignment.',
                    ]);
                }
                $now = now();

                if ($existing instanceof ClassPostSubmission) {
                    $maxRecordedAttempt = (int) ClassPostSubmissionAttempt::query()
                        ->where('submission_id', $existing->id)
                        ->max('attempt_number');

                    $nextAttempt = $existing->status === 'unsubmitted'
                        ? max((int) ($existing->attempt_number ?? 1), $maxRecordedAttempt) + 1
                        : max(1, (int) ($existing->attempt_number ?? 1));

                    $existing->forceFill([
                        'content' => $normalizedContent,
                        'attachments' => $attachments,
                        'status' => 'submitted',
                        'attempt_number' => $nextAttempt,
                        'is_late' => $isLate,
                        'is_excused' => false,
                        'points' => null,
                        'feedback' => null,
                        'rubric_scores' => null,
                        'submitted_at' => $now,
                        'unsubmitted_at' => null,
                        'graded_at' => null,
                    ])->save();

                    ClassPostSubmissionAttempt::query()->updateOrCreate(
                        [
                            'submission_id' => $existing->id,
                            'attempt_number' => $nextAttempt,
                        ],
                        [
                            'content' => $normalizedContent,
                            'attachments' => $attachments,
                            'status' => 'submitted',
                            'is_late' => $isLate,
                            'points' => null,
                            'feedback' => null,
                            'rubric_scores' => null,
                            'submitted_at' => $now,
                            'unsubmitted_at' => null,
                            'graded_at' => null,
                        ],
                    );

                    return $existing->fresh('attempts') ?? $existing;
                }

                $submission = ClassPostSubmission::query()->create([
                    'class_post_id' => $post->id,
                    'student_id' => $student->id,
                    'content' => $normalizedContent,
                    'attachments' => $attachments,
                    'status' => 'submitted',
                    'attempt_number' => 1,
                    'is_late' => $isLate,
                    'is_excused' => false,
                    'submitted_at' => $now,
                ]);

                ClassPostSubmissionAttempt::query()->create([
                    'submission_id' => $submission->id,
                    'attempt_number' => 1,
                    'content' => $normalizedContent,
                    'attachments' => $attachments,
                    'status' => 'submitted',
                    'is_late' => $isLate,
                    'submitted_at' => $now,
                ]);

                return $submission->fresh('attempts') ?? $submission;
            });

            app(LmsNotificationService::class)->notifySubmissionReceived($class, $post, $student, $submission);

            return $submission;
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

    public function unsubmit(
        Classes $class,
        ClassPost $post,
        Student $student,
    ): ClassPostSubmission {
        if ((int) $post->class_id !== (int) $class->id) {
            abort(404);
        }

        if (! (bool) ($post->allow_unsubmit ?? true)) {
            throw ValidationException::withMessages([
                'submission' => 'Unsubmitting is disabled for this assignment.',
            ]);
        }

        return DB::transaction(function () use ($class, $post, $student): ClassPostSubmission {
            $submission = ClassPostSubmission::query()
                ->where('class_post_id', $post->id)
                ->where('student_id', $student->id)
                ->lockForUpdate()
                ->first();

            if (! $submission instanceof ClassPostSubmission || $submission->status !== 'submitted') {
                throw ValidationException::withMessages([
                    'submission' => 'Only ungraded submitted work can be unsubmitted.',
                ]);
            }

            $dueAt = $this->resolveEffectiveDueAt($post);
            $isPastDue = $dueAt !== null && now()->greaterThan($dueAt);
            $effectiveLatePolicy = $this->resolveEffectiveLatePolicy($post, $class);

            if ($isPastDue && $effectiveLatePolicy === LatePolicy::Block->value) {
                throw ValidationException::withMessages([
                    'due_at' => 'The due date has passed and late changes are blocked.',
                ]);
            }

            $now = now();
            $attemptNumber = max(1, (int) ($submission->attempt_number ?? 1));

            $submission->forceFill([
                'status' => 'unsubmitted',
                'unsubmitted_at' => $now,
            ])->save();

            ClassPostSubmissionAttempt::query()->updateOrCreate(
                [
                    'submission_id' => $submission->id,
                    'attempt_number' => $attemptNumber,
                ],
                [
                    'content' => $submission->content,
                    'attachments' => $submission->attachments ?? [],
                    'status' => 'unsubmitted',
                    'is_late' => (bool) $submission->is_late,
                    'submitted_at' => $submission->submitted_at,
                    'unsubmitted_at' => $now,
                ],
            );

            return $submission->fresh('attempts') ?? $submission;
        });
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
