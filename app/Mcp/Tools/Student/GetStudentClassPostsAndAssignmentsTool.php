<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Student;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\ClassEnrollment;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Policies\ClassPostPolicy;
use App\Services\ClassPostPayloadService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List published class announcements, assignments, activities, and quizzes visible to the authenticated student across their enrolled classes, alongside their own submission status. Never exposes draft posts, private posts for other students, or peer submissions.')]
#[IsReadOnly]
final class GetStudentClassPostsAndAssignmentsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?ClassPostPolicy $policy = null)
    {
        $this->policy ??= app(ClassPostPolicy::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForStudent();
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);
        if (! $user->isStudentRole()) {
            throw new AuthorizationException('This tool is restricted to students.');
        }

        $student = $this->resolveStudentForCaller($user);
        $school = $this->school();

        $validated = $request->validate([
            'class_id' => ['nullable', 'integer', 'min:1'],
            'type' => ['nullable', 'string', 'in:announcement,assignment,activity,quiz'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $enrollments = ClassEnrollment::query()
            ->withoutSchoolScope()
            ->where('student_id', $student->id)
            ->where('status', true)
            ->whereHas('class', fn ($q) => $q->withoutSchoolScope()->where('school_id', $school->id))
            ->when(isset($validated['class_id']), fn ($q) => $q->where('class_id', (int) $validated['class_id']))
            ->with('class:id,subject_code,section,settings')
            ->get()
            ->keyBy('class_id');

        if ($enrollments->isEmpty()) {
            return Response::structured(['count' => 0, 'posts' => []]);
        }

        $payloads = app(ClassPostPayloadService::class);

        $posts = ClassPost::query()
            ->whereIn('class_id', $enrollments->keys())
            ->when(filled($validated['type'] ?? null), fn ($q) => $q->where('type', (string) $validated['type']))
            ->with([
                'class:id,subject_code,section,settings',
                'submissions' => fn ($q) => $q->where('student_id', $student->id),
            ])
            ->latest('id')
            ->get()
            ->filter(function (ClassPost $post) use ($enrollments): bool {
                /** @var ClassEnrollment|null $enrollment */
                $enrollment = $enrollments->get($post->class_id);

                return $enrollment instanceof ClassEnrollment && $this->policy->isVisibleToEnrollment($post, $enrollment);
            })
            ->take((int) ($validated['limit'] ?? 25))
            ->map(function (ClassPost $post) use ($payloads): array {
                $serialized = $payloads->serialize($post, includeAudienceIds: false, class: $post->class);

                /** @var ClassPostSubmission|null $mySub */
                $mySub = $post->submissions->first();

                return [
                    'id' => $post->id,
                    'class_id' => $post->class_id,
                    'subject_code' => $post->class?->subject_code,
                    'section' => $post->class?->section,
                    'title' => $post->title,
                    'type' => $serialized['type'],
                    'publication_status' => $serialized['publication_status'],
                    'published_at' => $serialized['published_at'],
                    'content' => $post->content,
                    'instruction' => $post->instruction,
                    'priority' => $post->priority,
                    'due_date' => $serialized['due_date'],
                    'due_at' => $serialized['due_at'],
                    'late_policy' => $serialized['late_policy'],
                    'effective_late_policy' => $serialized['effective_late_policy'],
                    'is_overdue' => $serialized['is_overdue'],
                    'can_submit' => $serialized['can_submit'],
                    'total_points' => $post->total_points,
                    'my_submission' => $mySub instanceof ClassPostSubmission ? [
                        'id' => $mySub->id,
                        'content' => $mySub->content,
                        'status' => $mySub->status,
                        'is_late' => (bool) $mySub->is_late,
                        'points' => $mySub->points,
                        'feedback' => $mySub->feedback,
                        'submitted_at' => $mySub->submitted_at?->toIso8601String(),
                        'graded_at' => $mySub->graded_at?->toIso8601String(),
                    ] : null,
                ];
            })
            ->values()
            ->all();

        return Response::structured([
            'student_id' => $student->id,
            'count' => count($posts),
            'posts' => $posts,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'class_id' => $schema->integer()->min(1)->description('Optional enrolled class ID filter.'),
            'type' => $schema->string()->enum(['announcement', 'assignment', 'activity', 'quiz'])->description('Optional post type filter.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Max visible posts to return. Defaults to 25.'),
        ];
    }
}
