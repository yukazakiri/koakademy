<?php

declare(strict_types=1);

namespace App\Learning;

use App\Enums\ClassGradingScoreMode;
use App\Models\Classes;
use App\Models\ClassGradingConfig;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\ClassPostSubmissionAttempt;
use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SubmissionGradingService
{
    /**
     * @param  array<int, array<string, mixed>>|null  $rubricScores
     * @param  array<string, mixed>|null  $gradingPolicy
     */
    public function grade(
        ClassPostSubmission $submission,
        float|int|null $points,
        ?string $feedback = null,
        bool $updateFeedback = true,
        bool $isExcused = false,
        ?array $rubricScores = null,
        ?string $scoreEntryMode = null,
        ?array $gradingPolicy = null,
        ?int $expectedAttemptNumber = null,
        bool $allowUnsubmitted = false,
    ): ClassPostSubmission {
        $expectedAttemptNumber ??= max(1, (int) ($submission->attempt_number ?? 1));

        $graded = DB::transaction(function () use ($submission, $points, $feedback, $updateFeedback, $isExcused, $rubricScores, $scoreEntryMode, $gradingPolicy, $expectedAttemptNumber, $allowUnsubmitted): ClassPostSubmission {
            $classId = ClassPost::query()->whereKey($submission->class_post_id)->value('class_id');
            if ($classId === null) {
                throw ValidationException::withMessages([
                    'submission' => 'Class post could not be resolved for this submission.',
                ]);
            }
            Classes::query()->whereKey($classId)->lockForUpdate()->firstOrFail();
            $config = ClassGradingConfig::query()->where('class_id', $classId)->first();
            $scoreEntryMode = $config?->score_entry_mode?->value ?? $scoreEntryMode;
            $submission = ClassPostSubmission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();

            if ((int) ($submission->attempt_number ?? 1) !== $expectedAttemptNumber || (! $allowUnsubmitted && in_array($submission->status, ['draft', 'unsubmitted'], true))) {
                throw ValidationException::withMessages([
                    'submission' => 'This submission changed or was withdrawn. Refresh before grading.',
                ]);
            }

            $submission->loadMissing('classPost');
            $post = $submission->classPost;

            if (! $post instanceof ClassPost) {
                throw ValidationException::withMessages([
                    'submission' => 'Class post could not be resolved for this submission.',
                ]);
            }

            $normalizedRubricScores = $rubricScores !== null ? $this->normalizeRubricScores($rubricScores) : null;
            $now = now();

            $attributes = [
                'status' => 'graded',
                'graded_at' => $now,
            ];

            if ($isExcused) {
                $attributes['points'] = null;
                $attributes['is_excused'] = true;
            } else {
                if ($points === null && $normalizedRubricScores !== null && $normalizedRubricScores !== []) {
                    $points = collect($normalizedRubricScores)->sum(
                        static fn (array $item): float => (float) ($item['points'] ?? 0)
                    );
                }

                if ($points === null) {
                    throw ValidationException::withMessages([
                        'points' => 'Points are required unless the submission is marked excused.',
                    ]);
                }

                $numericPoints = round((float) $points, 4);

                if ($numericPoints < 0) {
                    throw ValidationException::withMessages([
                        'points' => 'Points must be at least 0.',
                    ]);
                }

                $effectiveMode = $scoreEntryMode ?? ClassGradingScoreMode::RawPoints->value;

                if ($effectiveMode === ClassGradingScoreMode::Percentage->value) {
                    if ($numericPoints > 100.0) {
                        throw ValidationException::withMessages([
                            'points' => 'Percentage score cannot exceed 100.',
                        ]);
                    }
                } elseif ($effectiveMode === ClassGradingScoreMode::SchoolScale->value && is_array($gradingPolicy)) {
                    if (($gradingPolicy['input_type'] ?? 'numeric') === 'numeric') {
                        $min = (float) ($gradingPolicy['numeric_min'] ?? 0);
                        $max = (float) ($gradingPolicy['numeric_max'] ?? 100);
                        if ($numericPoints < $min || $numericPoints > $max) {
                            throw ValidationException::withMessages([
                                'points' => "Score must be between {$min} and {$max}.",
                            ]);
                        }
                    }
                } elseif ($post->total_points !== null && $numericPoints > (float) $post->total_points) {
                    throw ValidationException::withMessages([
                        'points' => "Points ({$numericPoints}) cannot exceed total points ({$post->total_points}).",
                    ]);
                }

                $attributes['points'] = $numericPoints;
                $attributes['is_excused'] = false;
            }

            if ($updateFeedback) {
                $trimmed = $feedback !== null ? mb_trim($feedback) : null;
                $attributes['feedback'] = ($trimmed !== null && $trimmed !== '') ? $trimmed : null;
            }

            if ($normalizedRubricScores !== null) {
                $attributes['rubric_scores'] = $normalizedRubricScores;
            }

            $submission->forceFill($attributes)->save();

            $attemptNumber = max(1, (int) ($submission->attempt_number ?? 1));
            ClassPostSubmissionAttempt::query()->updateOrCreate(
                [
                    'submission_id' => $submission->id,
                    'attempt_number' => $attemptNumber,
                ],
                [
                    'content' => $submission->content,
                    'attachments' => $submission->attachments ?? [],
                    'status' => 'graded',
                    'is_late' => (bool) $submission->is_late,
                    'points' => $submission->points,
                    'feedback' => $submission->feedback,
                    'rubric_scores' => $submission->rubric_scores,
                    'submitted_at' => $submission->submitted_at,
                    'unsubmitted_at' => $submission->unsubmitted_at,
                    'graded_at' => $now,
                ],
            );

            return $submission->fresh('attempts') ?? $submission;
        });

        app(LmsNotificationService::class)->notifySubmissionGraded($graded);

        return $graded;
    }

    public function excuseMissingStudent(
        Classes $class,
        ClassPost $post,
        Student $student,
        ?string $feedback = null,
    ): ClassPostSubmission {
        if ((int) $post->class_id !== (int) $class->id) {
            abort(404);
        }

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
                'is_late' => false,
                'is_excused' => true,
                'submitted_at' => now(),
                'graded_at' => now(),
            ],
        );

        return $this->grade(
            submission: $submission,
            points: null,
            feedback: $feedback,
            updateFeedback: $feedback !== null,
            isExcused: true,
            allowUnsubmitted: true,
        );
    }

    /**
     * @param  array<int, mixed>  $rubricScores
     * @return list<array{criterion_index: int, title: string, points: float, max_points: float, level_title: ?string}>
     */
    private function normalizeRubricScores(array $rubricScores): array
    {
        return collect($rubricScores)
            ->filter(static fn (mixed $item): bool => is_array($item))
            ->values()
            ->map(static fn (array $item, int $idx): array => [
                'criterion_index' => (int) ($item['criterion_index'] ?? $idx),
                'title' => mb_trim((string) ($item['title'] ?? '')),
                'points' => round(max(0.0, (float) ($item['points'] ?? 0)), 4),
                'max_points' => round(max(0.0, (float) ($item['max_points'] ?? 0)), 4),
                'level_title' => isset($item['level_title']) && mb_trim((string) $item['level_title']) !== ''
                    ? mb_trim((string) $item['level_title'])
                    : null,
            ])
            ->all();
    }
}
