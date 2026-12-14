<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\EnrollmentLoadChange;
use App\Models\StudentEnrollment;
use App\Services\EnrollmentLoadChangeService;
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

#[Description('List, preview, submit, approve, or reject student enrollment load-change (Add / Drop / Swap) requests with live unit and tuition delta calculation. Approve and reject require confirm=true and idempotency_key.')]
#[IsDestructive]
#[IsIdempotent]
final class ManageEnrollmentLoadChangeTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?EnrollmentLoadChangeService $service = null)
    {
        $this->service ??= app(EnrollmentLoadChangeService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['ViewAny:StudentEnrollment', 'Update:StudentEnrollment']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action', 'list'));

        if ($action === 'list' || $action === 'preview') {
            $user = $this->requireAdmin($request);
            $this->requirePermission($user, 'ViewAny:StudentEnrollment', 'You are not permitted to view enrollment load changes.');

            return $action === 'list' ? $this->list($request) : $this->preview($request);
        }

        $user = $this->requireAdminWrite($request);
        $this->requirePermission($user, 'Update:StudentEnrollment', 'You are not permitted to manage enrollment load changes.');
        $school = $this->school(forMutation: true);

        return match ($action) {
            'submit' => $this->submit($request, $user, $school->id),
            'approve' => $this->approve($request, $user, $school->id),
            'reject' => $this->reject($request, $user, $school->id),
            default => Response::structured(['error' => true, 'message' => "Unsupported action '{$action}'."]),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'preview', 'submit', 'approve', 'reject'])->required()->description('Operation to perform.'),
            'load_change_id' => $schema->integer()->min(1)->description('Load change request ID (for approve or reject).'),
            'enrollment_id' => $schema->integer()->min(1)->description('Student enrollment ID (for preview or submit).'),
            'change_type' => $schema->string()->enum(['add', 'drop', 'swap'])->description('Load change type (for preview or submit).'),
            'added_subject_id' => $schema->integer()->min(1)->description('Subject ID to add (for add or swap).'),
            'added_class_id' => $schema->integer()->min(1)->description('Optional class section ID to assign when adding.'),
            'dropped_subject_enrollment_id' => $schema->integer()->min(1)->description('Subject enrollment ID to drop (for drop or swap).'),
            'status' => $schema->string()->enum(['pending', 'approved', 'rejected', 'all'])->description('Filter status for list.'),
            'reason' => $schema->string()->max(1000)->description('Audit reason for submit or reject.'),
            'apply_immediately' => $schema->boolean()->description('Apply immediately on submit (default false to create pending request).'),
            'force_overload' => $schema->boolean()->description('Allow exceeding class seat capacity on approve. Default false.'),
            'confirm_grade_loss' => $schema->boolean()->description('Confirm dropping a subject with recorded grades. Default false.'),
            'confirm' => $schema->boolean()->description('Must be true to commit approve or reject.'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->description('Idempotency key for mutations.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Max rows for list.'),
        ];
    }

    private function list(Request $request): ResponseFactory
    {
        $school = $this->school();
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:pending,approved,rejected,all'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = EnrollmentLoadChange::query()
            ->whereHas('enrollment', fn ($q) => $q->withoutSchoolScope()->where('school_id', $school->id))
            ->with(['enrollment.student:id,student_id,first_name,last_name']);

        $status = (string) ($validated['status'] ?? 'pending');
        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $items = $query->latest('id')->limit((int) ($validated['limit'] ?? 25))->get()
            ->map(fn (EnrollmentLoadChange $c): array => $this->serialize($c))
            ->values()
            ->all();

        return Response::structured(['action' => 'list', 'count' => count($items), 'load_changes' => $items]);
    }

    private function preview(Request $request): ResponseFactory
    {
        $school = $this->school();
        $validated = $request->validate([
            'enrollment_id' => ['required', 'integer', 'min:1'],
            'change_type' => ['required', 'string', 'in:add,drop,swap'],
            'added_subject_id' => ['nullable', 'integer', 'min:1'],
            'dropped_subject_enrollment_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $enrollment = StudentEnrollment::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->findOrFail((int) $validated['enrollment_id']);

        return Response::structured([
            'action' => 'preview',
            'enrollment_id' => $enrollment->id,
            'impact' => $this->service->preview($enrollment, $validated),
        ]);
    }

    private function submit(Request $request, \App\Models\User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'enrollment_id' => ['required', 'integer', 'min:1'],
            'change_type' => ['required', 'string', 'in:add,drop,swap'],
            'added_subject_id' => ['nullable', 'integer', 'min:1'],
            'added_class_id' => ['nullable', 'integer', 'min:1'],
            'dropped_subject_enrollment_id' => ['nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'apply_immediately' => ['nullable', 'boolean'],
            'force_overload' => ['nullable', 'boolean'],
            'confirm_grade_loss' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $cacheKey = "mcp:load_change:submit:{$schoolId}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $enrollment = StudentEnrollment::query()
            ->withoutSchoolScope()
            ->where('school_id', $schoolId)
            ->findOrFail((int) $validated['enrollment_id']);

        $change = $this->service->submit($enrollment, [
            ...$validated,
            'apply_immediately' => (bool) ($validated['apply_immediately'] ?? false),
        ], $user);

        $payload = ['success' => true, 'action' => 'submit', 'replayed' => false, 'load_change' => $this->serialize($change)];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function approve(Request $request, \App\Models\User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'load_change_id' => ['required', 'integer', 'min:1'],
            'force_overload' => ['nullable', 'boolean'],
            'confirm_grade_loss' => ['nullable', 'boolean'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $change = $this->findSchoolChange((int) $validated['load_change_id'], $schoolId);

        if (! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'approve_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true to approve and apply this load change.',
                'load_change' => $this->serialize($change),
            ]);
        }

        $cacheKey = "mcp:load_change:approve:{$schoolId}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $approved = $this->service->approve(
            $change,
            $user,
            (bool) ($validated['force_overload'] ?? false),
            (bool) ($validated['confirm_grade_loss'] ?? false),
        );

        $payload = ['success' => true, 'action' => 'approve', 'replayed' => false, 'load_change' => $this->serialize($approved)];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function reject(Request $request, \App\Models\User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'load_change_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'confirm' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $change = $this->findSchoolChange((int) $validated['load_change_id'], $schoolId);

        if (! (bool) ($validated['confirm'] ?? false)) {
            return Response::structured([
                'action' => 'reject_preview',
                'requires_confirmation' => true,
                'message' => 'Re-run with confirm=true to reject this load change request.',
                'load_change' => $this->serialize($change),
                'proposed_reason' => mb_trim((string) $validated['reason']),
            ]);
        }

        $cacheKey = "mcp:load_change:reject:{$schoolId}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $rejected = $this->service->reject($change, $user, (string) $validated['reason']);

        $payload = ['success' => true, 'action' => 'reject', 'replayed' => false, 'load_change' => $this->serialize($rejected)];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function findSchoolChange(int $id, int $schoolId): EnrollmentLoadChange
    {
        return EnrollmentLoadChange::query()
            ->whereHas('enrollment', fn ($q) => $q->withoutSchoolScope()->where('school_id', $schoolId))
            ->with(['enrollment.student:id,student_id,first_name,last_name'])
            ->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function serialize(EnrollmentLoadChange $c): array
    {
        return [
            'id' => $c->id,
            'enrollment_id' => $c->student_enrollment_id,
            'student_name' => $c->enrollment?->student?->full_name,
            'change_type' => $c->change_type,
            'status' => $c->status,
            'units_delta' => $c->units_delta,
            'tuition_delta' => $c->tuition_delta !== null ? (float) $c->tuition_delta : null,
            'previous_tuition_total' => $c->previous_tuition_total !== null ? (float) $c->previous_tuition_total : null,
            'new_tuition_total' => $c->new_tuition_total !== null ? (float) $c->new_tuition_total : null,
            'reason' => $c->reason,
            'rejection_reason' => $c->rejection_reason,
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }
}
