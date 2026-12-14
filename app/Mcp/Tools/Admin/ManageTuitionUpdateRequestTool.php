<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Student;
use App\Models\StudentTuitionUpdateRequest;
use App\Services\StudentTuitionUpdateRequestService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('List, claim, preview, resolve, or reject student tuition update requests in the active school. Restricted to finance administrators. Resolve and reject require confirm=true, resolution_note, and idempotency_key.')]
#[IsDestructive]
#[IsIdempotent]
final class ManageTuitionUpdateRequestTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?StudentTuitionUpdateRequestService $service = null)
    {
        $this->service ??= app(StudentTuitionUpdateRequestService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['View:Cashier', 'view_tuition_fees', 'manage_tuition_fees', 'view_payments']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action', 'list'));

        if ($action === 'list' || $action === 'preview') {
            $user = $this->requireAdmin($request);
            $this->requireAnyPermission(
                $user,
                ['View:Cashier', 'view_tuition_fees', 'manage_tuition_fees', 'view_payments'],
                'You are not permitted to view tuition update requests.'
            );

            return $action === 'list' ? $this->list($request) : $this->preview($request);
        }

        $user = $this->requireAdminWrite($request);
        $this->requireAnyPermission(
            $user,
            ['manage_tuition_fees', 'Update:Cashier', 'View:Cashier'],
            'You are not permitted to process tuition update requests.'
        );
        $school = $this->school(forMutation: true);

        return match ($action) {
            'claim' => $this->claim($request, $user, $school->id),
            'resolve' => $this->resolve($request, $user, $school->id),
            'reject' => $this->reject($request, $user, $school->id),
            default => Response::structured(['error' => true, 'message' => "Unsupported action '{$action}'."]),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'preview', 'claim', 'resolve', 'reject'])->required()->description('Operation to perform.'),
            'request_id' => $schema->integer()->min(1)->description('Tuition update request ID (required for preview, claim, resolve, reject).'),
            'status' => $schema->string()->enum(['pending', 'in_review', 'resolved', 'rejected', 'all'])->description('Filter status for list.'),
            'resolution_note' => $schema->string()->max(1000)->description('Required note explaining the resolution or rejection.'),
            'confirm' => $schema->boolean()->description('Must be true to commit resolve or reject.'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->description('Idempotency key for mutations.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Max rows for list.'),
        ];
    }

    private function list(Request $request): ResponseFactory
    {
        $school = $this->school();
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:pending,in_review,resolved,rejected,all'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $schoolStudentIds = Student::query()->withoutSchoolScope()->where('school_id', $school->id)->select('id');
        $query = StudentTuitionUpdateRequest::query()
            ->whereIn('student_id', $schoolStudentIds)
            ->with(['student:id,student_id,first_name,last_name', 'reviewer:id,name']);

        $status = (string) ($validated['status'] ?? 'pending');
        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $items = $query->latest('id')->limit((int) ($validated['limit'] ?? 25))->get()
            ->map(fn (StudentTuitionUpdateRequest $r): array => $this->serialize($r))
            ->values()
            ->all();

        return Response::structured([
            'action' => 'list',
            'count' => count($items),
            'requests' => $items,
        ]);
    }

    private function preview(Request $request): ResponseFactory
    {
        $validated = $request->validate(['request_id' => ['required', 'integer', 'min:1']]);
        $item = $this->findSchoolRequest((int) $validated['request_id'], $this->school()->id);

        return Response::structured([
            'action' => 'preview',
            'request' => $this->serialize($item),
        ]);
    }

    private function claim(Request $request, \App\Models\User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'request_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $cacheKey = "mcp:tuition_req:claim:{$schoolId}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $item = $this->findSchoolRequest((int) $validated['request_id'], $schoolId);
        $updated = $this->service->claim($item, $user);

        $payload = ['success' => true, 'action' => 'claim', 'replayed' => false, 'request' => $this->serialize($updated)];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function resolve(Request $request, \App\Models\User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'request_id' => ['required', 'integer', 'min:1'],
            'resolution_note' => ['required', 'string', 'min:3', 'max:1000'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $item = $this->findSchoolRequest((int) $validated['request_id'], $schoolId);

        if (! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'resolve_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true to resolve this tuition update request.',
                'request' => $this->serialize($item),
                'proposed_note' => mb_trim((string) $validated['resolution_note']),
            ]);
        }

        $cacheKey = "mcp:tuition_req:resolve:{$schoolId}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $updated = $this->service->resolve($item, $user, (string) $validated['resolution_note']);

        $payload = ['success' => true, 'action' => 'resolve', 'replayed' => false, 'request' => $this->serialize($updated)];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function reject(Request $request, \App\Models\User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'request_id' => ['required', 'integer', 'min:1'],
            'resolution_note' => ['required', 'string', 'min:3', 'max:1000'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $item = $this->findSchoolRequest((int) $validated['request_id'], $schoolId);

        if (! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'reject_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true to reject this tuition update request.',
                'request' => $this->serialize($item),
                'proposed_note' => mb_trim((string) $validated['resolution_note']),
            ]);
        }

        $cacheKey = "mcp:tuition_req:reject:{$schoolId}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $updated = $this->service->reject($item, $user, (string) $validated['resolution_note']);

        $payload = ['success' => true, 'action' => 'reject', 'replayed' => false, 'request' => $this->serialize($updated)];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function findSchoolRequest(int $id, int $schoolId): StudentTuitionUpdateRequest
    {
        $schoolStudentIds = Student::query()->withoutSchoolScope()->where('school_id', $schoolId)->select('id');

        return StudentTuitionUpdateRequest::query()
            ->whereIn('student_id', $schoolStudentIds)
            ->with(['student:id,student_id,first_name,last_name', 'reviewer:id,name', 'tuition'])
            ->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function serialize(StudentTuitionUpdateRequest $r): array
    {
        return [
            'id' => $r->id,
            'student_id' => $r->student_id,
            'student_number' => $r->student?->student_id,
            'student_name' => $r->student?->full_name,
            'school_year' => $r->school_year,
            'semester' => $r->semester,
            'concern_type' => $r->concern_type,
            'status' => $r->status,
            'amount' => $r->amount !== null ? (float) $r->amount : null,
            'receipt_number' => $r->receipt_number,
            'details' => $r->details,
            'resolution_note' => $r->resolution_note,
            'reviewed_by' => $r->reviewer?->name,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }
}
