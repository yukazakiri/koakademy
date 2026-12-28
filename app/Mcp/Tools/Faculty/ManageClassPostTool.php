<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Faculty;

use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Enums\LatePolicy;
use App\Learning\ClassPostService;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Services\ClassPostPayloadService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Create, update, publish, or delete a class post (announcement, assignment, activity, quiz) for a class owned by the authenticated faculty member. Deleting requires confirm=true.')]
#[IsDestructive]
#[IsIdempotent]
final class ManageClassPostTool extends Tool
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

        $action = mb_strtolower((string) $request->get('action', 'create'));
        $typeValues = array_map(static fn (ClassPostType $t): string => $t->value, ClassPostType::cases());
        $publicationValues = ClassPostPublicationStatus::values();
        $latePolicyValues = LatePolicy::values();

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:create,update,delete'],
            'class_id' => ['required', 'integer', 'min:1'],
            'post_id' => ['nullable', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:255'],
            'content' => ['nullable', 'string', 'max:10000'],
            'instruction' => ['nullable', 'string', 'max:5000'],
            'type' => ['nullable', 'string', Rule::in($typeValues)],
            'publication_status' => ['nullable', 'string', Rule::in($publicationValues)],
            'published_at' => ['required_if:publication_status,scheduled', 'nullable', 'date'],
            'status' => ['nullable', 'string', 'in:backlog,in_progress,review,done,blocked,draft,published'],
            'priority' => ['nullable', 'string', 'in:low,medium,high'],
            'due_date' => ['nullable', 'date'],
            'due_at' => ['nullable', 'date'],
            'late_policy' => ['nullable', 'string', Rule::in($latePolicyValues)],
            'total_points' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'audience_mode' => ['nullable', 'string', 'in:all_students,specific_students'],
            'assigned_student_ids' => ['required_if:audience_mode,specific_students', 'nullable', 'array', 'min:1'],
            'assigned_student_ids.*' => ['integer', 'min:1'],
            'rubric' => ['nullable', 'array'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $class = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->findOrFail((int) $validated['class_id']);

        $this->assertFacultyOwnsClass($faculty, $class, $school);

        $cacheKey = "mcp:faculty_post:{$school->id}:{$faculty->id}:{$action}:{$validated['idempotency_key']}";
        if ($action !== 'delete' || (bool) ($validated['confirm'] ?? false)) {
            if (($cached = Cache::get($cacheKey)) !== null) {
                return Response::structured([...$cached, 'replayed' => true]);
            }
        }

        $classPostService = app(ClassPostService::class);

        if ($action === 'create') {
            $request->validate([
                'title' => ['required', 'string', 'min:2', 'max:255'],
                'content' => ['required', 'string', 'min:2', 'max:10000'],
                'type' => ['required', 'string', Rule::in($typeValues)],
            ]);

            $data = $validated;
            $data['title'] = mb_trim((string) $validated['title']);
            $data['content'] = mb_trim((string) $validated['content']);

            $hasLegacyPubStatus = isset($data['status']) && in_array($data['status'], [
                ClassPostPublicationStatus::Draft->value,
                ClassPostPublicationStatus::Published->value,
            ], true);

            if (! isset($data['publication_status']) && ! $hasLegacyPubStatus) {
                $data['publication_status'] = ClassPostPublicationStatus::Draft->value;
            }

            $post = $classPostService->createPost(
                class: $class,
                data: $data,
                uploadedFiles: [],
                defaultFaculty: $faculty,
            );

            $payload = [
                'success' => true,
                'action' => 'create',
                'replayed' => false,
                'post' => $this->serialize($post, $class),
            ];
            Cache::put($cacheKey, $payload, now()->addHours(24));

            return Response::structured($payload);
        }

        $request->validate(['post_id' => ['required', 'integer', 'min:1']]);
        $post = ClassPost::query()->where('class_id', $class->id)->findOrFail((int) $validated['post_id']);

        if ($action === 'update') {
            $updates = array_filter([
                'title' => isset($validated['title']) ? mb_trim((string) $validated['title']) : null,
                'content' => isset($validated['content']) ? mb_trim((string) $validated['content']) : null,
                'instruction' => $validated['instruction'] ?? null,
                'type' => $validated['type'] ?? null,
                'publication_status' => $validated['publication_status'] ?? null,
                'published_at' => $validated['published_at'] ?? null,
                'status' => $validated['status'] ?? null,
                'priority' => $validated['priority'] ?? null,
                'due_date' => $validated['due_date'] ?? null,
                'due_at' => $validated['due_at'] ?? null,
                'late_policy' => $validated['late_policy'] ?? null,
                'total_points' => $validated['total_points'] ?? null,
                'audience_mode' => $validated['audience_mode'] ?? null,
                'assigned_student_ids' => $validated['assigned_student_ids'] ?? null,
                'rubric' => $validated['rubric'] ?? null,
            ], static fn (mixed $v): bool => $v !== null);

            $updated = $classPostService->updatePost(
                class: $class,
                post: $post,
                data: $updates,
                uploadedFiles: [],
                replaceFileAttachments: false,
                attachmentsProvided: false,
            );

            $payload = [
                'success' => true,
                'action' => 'update',
                'replayed' => false,
                'post' => $this->serialize($updated, $class),
            ];
            Cache::put($cacheKey, $payload, now()->addHours(24));

            return Response::structured($payload);
        }

        if (! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'delete_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true to delete this class post.',
                'post' => $this->serialize($post, $class),
            ]);
        }

        $postSummary = $this->serialize($post, $class);
        $classPostService->deletePost($post);

        $payload = [
            'success' => true,
            'action' => 'delete',
            'replayed' => false,
            'deleted_post' => $postSummary,
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create', 'update', 'delete'])->required()->description('Operation to perform.'),
            'class_id' => $schema->integer()->min(1)->required()->description('Assigned class ID.'),
            'post_id' => $schema->integer()->min(1)->description('Class post ID (required for update or delete).'),
            'title' => $schema->string()->max(255)->description('Post title.'),
            'content' => $schema->string()->max(10000)->description('Post body.'),
            'instruction' => $schema->string()->max(5000)->description('Optional assignment instructions.'),
            'type' => $schema->string()->enum(['announcement', 'assignment', 'activity', 'quiz'])->description('Post type.'),
            'publication_status' => $schema->string()->enum(['draft', 'scheduled', 'published', 'archived'])->description('Visibility status (defaults to draft on create).'),
            'published_at' => $schema->string()->description('ISO-8601 publish datetime (required when publication_status is scheduled).'),
            'status' => $schema->string()->enum(['backlog', 'in_progress', 'review', 'done', 'blocked', 'draft', 'published'])->description('Workflow status (or legacy draft/published alias).'),
            'priority' => $schema->string()->enum(['low', 'medium', 'high'])->description('Priority level.'),
            'due_date' => $schema->string()->description('Optional due date (YYYY-MM-DD).'),
            'due_at' => $schema->string()->description('Optional due datetime (ISO-8601).'),
            'late_policy' => $schema->string()->enum(['allow', 'block', 'mark_late'])->description('Late submission policy.'),
            'total_points' => $schema->integer()->min(0)->max(1000)->description('Max points for graded work.'),
            'audience_mode' => $schema->string()->enum(['all_students', 'specific_students'])->description('Assignment audience mode.'),
            'assigned_student_ids' => $schema->array()->items($schema->integer()->min(1))->description('Class enrollment IDs when audience_mode is specific_students.'),
            'confirm' => $schema->boolean()->description('Must be true to delete a post.'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->required()->description('Unique key for safe replay.'),
        ];
    }

    /** @return array<string, mixed> */
    private function serialize(ClassPost $post, Classes $class): array
    {
        $serialized = app(ClassPostPayloadService::class)->serialize($post, true, $class);

        return [
            'id' => $serialized['id'],
            'class_id' => $serialized['class_id'],
            'title' => $serialized['title'],
            'type' => $serialized['type'],
            'publication_status' => $serialized['publication_status'],
            'published_at' => $serialized['published_at'],
            'status' => $serialized['status'],
            'priority' => $serialized['priority'],
            'due_date' => $serialized['due_date'],
            'due_at' => $serialized['due_at'],
            'late_policy' => $serialized['late_policy'],
            'total_points' => $serialized['total_points'],
        ];
    }
}
