<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Faculty;

use App\Learning\SubmissionGradingService;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Classes;
use App\Models\ClassPostSubmission;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Record points and feedback on a student submission for a class post owned by the authenticated faculty member. Requires confirm=true and idempotency_key.')]
#[IsIdempotent]
final class GradeAssignmentSubmissionTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForFaculty();
    }

    public function handle(Request $request): ResponseFactory
    {
        ['faculty' => $faculty] = $this->requireFacultyWrite($request);
        $school = $this->school(forMutation: true);

        $validated = $request->validate([
            'submission_id' => ['required', 'integer', 'min:1'],
            'points' => ['required', 'integer', 'min:0'],
            'feedback' => ['nullable', 'string', 'max:5000'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $submission = ClassPostSubmission::query()
            ->with(['classPost.class', 'student' => fn ($q) => $q->withoutSchoolScope()->select('id', 'student_id', 'first_name', 'last_name')])
            ->findOrFail((int) $validated['submission_id']);

        $class = $submission->classPost?->class;
        if (! $class instanceof Classes) {
            return Response::structured(['error' => true, 'message' => 'Submission class could not be resolved.']);
        }

        $this->assertFacultyOwnsClass($faculty, $class, $school);

        $maxPoints = $submission->classPost->total_points;
        if ($maxPoints !== null && (int) $validated['points'] > (int) $maxPoints) {
            return Response::structured([
                'error' => true,
                'message' => "Points ({$validated['points']}) cannot exceed post total_points ({$maxPoints}).",
            ]);
        }

        if (! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'grade_submission_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true to record this submission grade.',
                'submission_id' => $submission->id,
                'student_name' => $submission->student?->full_name,
                'post_title' => $submission->classPost->title,
                'current_points' => $submission->points,
                'proposed_points' => (int) $validated['points'],
                'max_points' => $maxPoints,
            ]);
        }

        $cacheKey = "mcp:faculty_grade_sub:{$school->id}:{$faculty->id}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        try {
            $graded = app(SubmissionGradingService::class)->grade(
                submission: $submission,
                points: (int) $validated['points'],
                feedback: $validated['feedback'] ?? null,
                updateFeedback: array_key_exists('feedback', $validated),
            );
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first() ?? $e->getMessage();

            return Response::structured([
                'error' => true,
                'message' => (string) $message,
            ]);
        }

        $payload = [
            'success' => true,
            'replayed' => false,
            'submission_id' => $graded->id,
            'student_id' => $graded->student_id,
            'points' => $graded->points,
            'feedback' => $graded->feedback,
            'status' => $graded->status,
            'graded_at' => $graded->graded_at?->toIso8601String(),
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'submission_id' => $schema->integer()->min(1)->required()->description('Student submission ID.'),
            'points' => $schema->integer()->min(0)->required()->description('Score awarded (must not exceed post total_points).'),
            'feedback' => $schema->string()->max(5000)->description('Constructive instructor feedback.'),
            'confirm' => $schema->boolean()->description('Must be true to save the grade.'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->required()->description('Unique key for safe replay.'),
        ];
    }
}
