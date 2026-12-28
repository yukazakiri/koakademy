<?php

declare(strict_types=1);

namespace App\Learning;

use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use Illuminate\Validation\ValidationException;

final class SubmissionGradingService
{
    public function grade(
        ClassPostSubmission $submission,
        int $points,
        ?string $feedback = null,
        bool $updateFeedback = true,
    ): ClassPostSubmission {
        $submission->loadMissing('classPost');
        $post = $submission->classPost;

        if (! $post instanceof ClassPost) {
            throw ValidationException::withMessages([
                'submission' => 'Class post could not be resolved for this submission.',
            ]);
        }

        if ($points < 0) {
            throw ValidationException::withMessages([
                'points' => 'Points must be at least 0.',
            ]);
        }

        if ($post->total_points !== null && $points > (int) $post->total_points) {
            throw ValidationException::withMessages([
                'points' => "Points ({$points}) cannot exceed total points ({$post->total_points}).",
            ]);
        }

        $attributes = [
            'points' => $points,
            'status' => 'graded',
            'graded_at' => now(),
        ];

        if ($updateFeedback) {
            $trimmed = $feedback !== null ? mb_trim($feedback) : null;
            $attributes['feedback'] = ($trimmed !== null && $trimmed !== '') ? $trimmed : null;
        }

        $submission->forceFill($attributes)->save();

        return $submission->fresh() ?? $submission;
    }
}
