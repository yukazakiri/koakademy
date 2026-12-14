<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Faculty;

use App\Enums\ClassPostType;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Classes;
use App\Models\ClassPost;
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

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:create,update,delete'],
            'class_id' => ['required', 'integer', 'min:1'],
            'post_id' => ['nullable', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:255'],
            'content' => ['nullable', 'string', 'max:10000'],
            'instruction' => ['nullable', 'string', 'max:5000'],
            'type' => ['nullable', 'string', Rule::in($typeValues)],
            'status' => ['nullable', 'string', 'in:draft,published'],
            'priority' => ['nullable', 'string', 'in:low,medium,high'],
            'due_date' => ['nullable', 'date'],
            'total_points' => ['nullable', 'integer', 'min:0', 'max:1000'],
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

        if ($action === 'create') {
            $request->validate([
                'title' => ['required', 'string', 'min:2', 'max:255'],
                'content' => ['required', 'string', 'min:2', 'max:10000'],
                'type' => ['required', 'string', Rule::in($typeValues)],
            ]);

            $post = ClassPost::query()->create([
                'class_id' => $class->id,
                'title' => mb_trim((string) $validated['title']),
                'content' => mb_trim((string) $validated['content']),
                'instruction' => $validated['instruction'] ?? null,
                'type' => $validated['type'],
                'status' => $validated['status'] ?? 'draft',
                'priority' => $validated['priority'] ?? 'medium',
                'due_date' => $validated['due_date'] ?? null,
                'total_points' => $validated['total_points'] ?? null,
                'audience_mode' => 'all_students',
                'assigned_faculty_id' => (string) $faculty->id,
            ]);

            $payload = [
                'success' => true,
                'action' => 'create',
                'replayed' => false,
                'post' => $this->serialize($post),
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
                'status' => $validated['status'] ?? null,
                'priority' => $validated['priority'] ?? null,
                'due_date' => $validated['due_date'] ?? null,
                'total_points' => $validated['total_points'] ?? null,
            ], static fn (mixed $v): bool => $v !== null);

            $post->fill($updates)->save();

            $payload = [
                'success' => true,
                'action' => 'update',
                'replayed' => false,
                'post' => $this->serialize($post->fresh() ?? $post),
            ];
            Cache::put($cacheKey, $payload, now()->addHours(24));

            return Response::structured($payload);
        }

        if (! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'delete_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true to delete this class post.',
                'post' => $this->serialize($post),
            ]);
        }

        $postSummary = $this->serialize($post);
        $post->delete();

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
            'status' => $schema->string()->enum(['draft', 'published'])->description('Visibility status (defaults to draft on create).'),
            'priority' => $schema->string()->enum(['low', 'medium', 'high'])->description('Priority level.'),
            'due_date' => $schema->string()->description('Optional due date (YYYY-MM-DD).'),
            'total_points' => $schema->integer()->min(0)->max(1000)->description('Max points for graded work.'),
            'confirm' => $schema->boolean()->description('Must be true to delete a post.'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->required()->description('Unique key for safe replay.'),
        ];
    }

    /** @return array<string, mixed> */
    private function serialize(ClassPost $post): array
    {
        return [
            'id' => $post->id,
            'class_id' => $post->class_id,
            'title' => $post->title,
            'type' => $post->type?->value ?? (string) $post->type,
            'status' => $post->status,
            'priority' => $post->priority,
            'due_date' => $post->due_date?->toDateString(),
            'total_points' => $post->total_points,
        ];
    }
}
