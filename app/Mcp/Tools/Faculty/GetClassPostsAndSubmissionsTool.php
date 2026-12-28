<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Faculty;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Services\ClassPostPayloadService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List class posts (announcements, assignments, activities, quizzes) and student submission/grading status for a class owned by the authenticated faculty member.')]
#[IsReadOnly]
final class GetClassPostsAndSubmissionsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForFaculty();
    }

    public function handle(Request $request): ResponseFactory
    {
        ['faculty' => $faculty] = $this->requireFaculty($request);
        $school = $this->school();

        $validated = $request->validate([
            'class_id' => ['required', 'integer', 'min:1'],
            'post_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:30'],
        ]);

        $class = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->findOrFail((int) $validated['class_id']);

        $this->assertFacultyOwnsClass($faculty, $class, $school);

        if (isset($validated['post_id'])) {
            $post = ClassPost::query()
                ->where('class_id', $class->id)
                ->with(['submissions.student' => fn ($q) => $q->withoutSchoolScope()->select('id', 'student_id', 'first_name', 'middle_name', 'last_name', 'suffix')])
                ->findOrFail((int) $validated['post_id']);

            return Response::structured([
                'class_id' => $class->id,
                'post' => $this->serializePost($post, $class),
                'submissions' => $post->submissions->map(fn (ClassPostSubmission $s): array => [
                    'submission_id' => $s->id,
                    'student_id' => $s->student_id,
                    'student_number' => $s->student?->student_id !== null ? (string) $s->student->student_id : null,
                    'student_name' => $s->student?->full_name ?? "Student #{$s->student_id}",
                    'status' => $s->status,
                    'is_late' => (bool) $s->is_late,
                    'points' => $s->points,
                    'feedback' => $s->feedback,
                    'submitted_at' => $s->submitted_at?->toIso8601String(),
                    'graded_at' => $s->graded_at?->toIso8601String(),
                ])->values()->all(),
            ]);
        }

        $posts = ClassPost::query()
            ->where('class_id', $class->id)
            ->withCount([
                'submissions',
                'submissions as graded_submissions_count' => fn ($q) => $q->whereNotNull('graded_at'),
            ])
            ->latest('id')
            ->limit((int) ($validated['limit'] ?? 20))
            ->get()
            ->map(fn (ClassPost $p): array => [
                ...$this->serializePost($p, $class),
                'submissions_count' => (int) ($p->submissions_count ?? 0),
                'graded_submissions_count' => (int) ($p->graded_submissions_count ?? 0),
            ])
            ->values()
            ->all();

        return Response::structured([
            'class' => ['id' => $class->id, 'subject_code' => $class->subject_code, 'section' => $class->section],
            'count' => count($posts),
            'posts' => $posts,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'class_id' => $schema->integer()->min(1)->required()->description('Assigned class ID.'),
            'post_id' => $schema->integer()->min(1)->description('Optional post ID to inspect individual student submissions.'),
            'limit' => $schema->integer()->min(1)->max(30)->description('Max posts to return. Defaults to 20.'),
        ];
    }

    /** @return array<string, mixed> */
    private function serializePost(ClassPost $post, Classes $class): array
    {
        $serialized = app(ClassPostPayloadService::class)->serialize($post, true, $class);

        return [
            'id' => $serialized['id'],
            'title' => $serialized['title'],
            'type' => $serialized['type'],
            'publication_status' => $serialized['publication_status'],
            'published_at' => $serialized['published_at'],
            'status' => $serialized['status'],
            'priority' => $serialized['priority'],
            'due_date' => $serialized['due_date'],
            'due_at' => $serialized['due_at'],
            'late_policy' => $serialized['effective_late_policy'],
            'total_points' => $serialized['total_points'],
            'audience_mode' => $post->audience_mode,
            'created_at' => $post->created_at?->toIso8601String(),
        ];
    }
}
