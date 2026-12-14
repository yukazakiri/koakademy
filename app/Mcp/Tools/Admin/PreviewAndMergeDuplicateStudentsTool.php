<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Student;
use App\Services\StudentDataTransferService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Detect duplicate student identity clusters (exact email or name + birth date) in the active school, preview merging a duplicate source profile into a target canonical profile, or commit the merge with confirm=true, reason, and idempotency_key.')]
#[IsDestructive]
#[IsIdempotent]
final class PreviewAndMergeDuplicateStudentsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?StudentDataTransferService $transfer = null)
    {
        $this->transfer ??= app(StudentDataTransferService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['ViewAny:Student', 'Update:Student']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action', 'list_clusters'));

        if ($action === 'list_clusters' || $action === 'preview') {
            $user = $this->requireAdmin($request);
            $this->requirePermission($user, 'ViewAny:Student', 'You are not permitted to inspect duplicate student clusters.');

            return $action === 'list_clusters' ? $this->listClusters($request) : $this->preview($request);
        }

        $user = $this->requireAdminWrite($request);
        $this->requirePermission($user, 'Update:Student', 'You are not permitted to merge student records.');
        $this->requirePermission($user, 'Delete:Student', 'Merging duplicate students requires Delete:Student permission.');

        if ($action !== 'commit') {
            return Response::structured(['error' => true, 'message' => "Unsupported action '{$action}'."]);
        }

        return $this->commit($request, $user);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list_clusters', 'preview', 'commit'])->required()->description('Operation to perform.'),
            'source_student_id' => $schema->string()->description('Duplicate source student ID to merge FROM (required for preview and commit).'),
            'target_student_id' => $schema->string()->description('Canonical target student ID to merge INTO (required for preview and commit).'),
            'soft_delete_source' => $schema->boolean()->description('Soft-delete the duplicate source student after transferring records. Defaults to true.'),
            'reason' => $schema->string()->min(5)->max(1000)->description('Mandatory audit reason for commit.'),
            'confirm' => $schema->boolean()->description('Must be true to execute action="commit".'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->description('Idempotency key for commit.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Max clusters to return for list_clusters.'),
        ];
    }

    private function listClusters(Request $request): ResponseFactory
    {
        $school = $this->school();
        $validated = $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:50']]);
        $limit = (int) ($validated['limit'] ?? 25);

        $duplicateEmails = Student::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->whereNotNull('email')
            ->whereRaw("TRIM(email) != ''")
            ->selectRaw('LOWER(TRIM(email)) as norm_email')
            ->groupByRaw('LOWER(TRIM(email))')
            ->havingRaw('COUNT(*) > 1')
            ->limit($limit)
            ->pluck('norm_email')
            ->all();

        $clusters = [];
        if ($duplicateEmails !== []) {
            $students = Student::query()
                ->withoutSchoolScope()
                ->where('school_id', $school->id)
                ->whereIn(DB::raw('LOWER(TRIM(email))'), $duplicateEmails)
                ->withCount(['studentEnrollments', 'classEnrollments'])
                ->orderBy('id')
                ->get();

            foreach ($students->groupBy(fn (Student $s): string => mb_strtolower(mb_trim((string) $s->email))) as $email => $group) {
                if ($group->count() < 2) {
                    continue;
                }
                $clusters[] = [
                    'match_type' => 'email',
                    'match_value' => $email,
                    'students' => $group->map(fn (Student $s): array => [
                        'id' => $s->id,
                        'student_number' => $s->student_id,
                        'name' => $s->full_name,
                        'email' => $s->email,
                        'status' => $s->status?->value ?? (string) $s->status,
                        'enrollments_count' => $s->student_enrollments_count,
                        'class_enrollments_count' => $s->class_enrollments_count,
                    ])->values()->all(),
                ];
            }
        }

        return Response::structured([
            'action' => 'list_clusters',
            'school_id' => $school->id,
            'clusters_count' => count($clusters),
            'clusters' => array_slice($clusters, 0, $limit),
        ]);
    }

    private function preview(Request $request): ResponseFactory
    {
        $school = $this->school();
        $validated = $request->validate([
            'source_student_id' => ['required'],
            'target_student_id' => ['required'],
        ]);

        $source = $this->resolveSchoolStudent($validated['source_student_id'], false, $school);
        $target = $this->resolveSchoolStudent($validated['target_student_id'], false, $school);

        if (! $source instanceof Student || ! $target instanceof Student) {
            throw new ModelNotFoundException('Both source and target students must belong to the active school.');
        }

        return Response::structured([
            'action' => 'preview',
            'requires_confirmation' => true,
            'source' => ['id' => $source->id, 'student_number' => $source->student_id, 'name' => $source->full_name],
            'target' => ['id' => $target->id, 'student_number' => $target->student_id, 'name' => $target->full_name],
            'plan' => $this->transfer->preview($source, $target),
        ]);
    }

    private function commit(Request $request, \App\Models\User $user): ResponseFactory
    {
        $school = $this->school(forMutation: true);
        $validated = $request->validate([
            'source_student_id' => ['required'],
            'target_student_id' => ['required'],
            'soft_delete_source' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        if (! (bool) ($validated['confirm'] ?? false)) {
            return $this->preview($request);
        }

        $cacheKey = "mcp:student_merge:{$school->id}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $source = $this->resolveSchoolStudent($validated['source_student_id'], false, $school);
        $target = $this->resolveSchoolStudent($validated['target_student_id'], false, $school);

        if (! $source instanceof Student || ! $target instanceof Student) {
            throw new ModelNotFoundException('Both source and target students must belong to the active school.');
        }

        $result = $this->transfer->transfer($source, $target, $user, [
            'reason' => mb_trim((string) $validated['reason']),
            'soft_delete_source' => (bool) ($validated['soft_delete_source'] ?? true),
        ]);

        $payload = [
            'success' => true,
            'action' => 'commit',
            'replayed' => false,
            'source_student_id' => $source->id,
            'target_student_id' => $target->id,
            'result' => $result,
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }
}
