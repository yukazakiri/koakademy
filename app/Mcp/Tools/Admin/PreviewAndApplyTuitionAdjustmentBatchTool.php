<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\TuitionAdjustment;
use App\Services\TuitionAdjustmentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Preview and commit atomic tuition adjustment batches with optimistic state_hash locking and idempotent batch_key replay. Always run action="preview" first to capture authoritative state_hash values before committing with action="commit" and confirm=true. Restricted to finance administrators with manage_tuition_fees.')]
#[IsDestructive]
#[IsIdempotent]
final class PreviewAndApplyTuitionAdjustmentBatchTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?TuitionAdjustmentService $service = null)
    {
        $this->service ??= app(TuitionAdjustmentService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin('manage_tuition_fees');
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action', 'preview'));

        if ($action === 'preview') {
            $user = $this->requireAdmin($request);
            $this->requirePermission($user, 'manage_tuition_fees', 'You are not permitted to manage tuition fee adjustments.');

            return $this->preview($request);
        }

        $user = $this->requireAdminWrite($request);
        $this->requirePermission($user, 'manage_tuition_fees', 'You are not permitted to commit tuition fee adjustments.');

        if ($action !== 'commit') {
            return Response::structured(['error' => true, 'message' => "Unsupported action '{$action}'. Use 'preview' or 'commit'."]);
        }

        return $this->commit($request, $user);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['preview', 'commit'])->required()->description('"preview" computes deltas and live state_hash locks without modifying records. "commit" applies the batch atomically.'),
            'batch_key' => $schema->string()->description('Stable UUID required for commit (reuse on retry for idempotency).'),
            'justification' => $schema->string()->min(3)->max(1000)->description('Batch-level justification required for commit.'),
            'confirm' => $schema->boolean()->description('Must be true for action="commit".'),
            'adjustments' => $schema->array()->items(
                $schema->object(fn ($s) => [
                    'student_id' => $s->integer()->min(1)->required(),
                    'enrollment_id' => $s->integer()->min(1)->required(),
                    'tuition_id' => $s->integer()->min(1)->required(),
                    'amount' => $s->number()->required()->description('Signed fee delta (positive increases fees, negative reduces fees).'),
                    'reason' => $s->string()->min(3)->max(1000)->required(),
                    'state_hash' => $s->string()->description('Authoritative 64-char SHA-256 state_hash returned by action="preview" (required for commit).'),
                ])
            )->required()->description('1 to 50 tuition adjustment rows.'),
        ];
    }

    private function preview(Request $request): ResponseFactory
    {
        $school = $this->school();
        $validated = $request->validate([
            'adjustments' => ['required', 'array', 'min:1', 'max:50'],
            'adjustments.*.student_id' => ['required', 'integer', 'min:1'],
            'adjustments.*.enrollment_id' => ['required', 'integer', 'min:1'],
            'adjustments.*.tuition_id' => ['required', 'integer', 'min:1', 'distinct'],
            'adjustments.*.amount' => ['required', 'numeric', 'not_in:0'],
            'adjustments.*.reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        $rows = [];
        $totalDelta = 0.0;
        foreach ($validated['adjustments'] as $index => $adj) {
            [$enrollment, $tuition] = $this->findScopedAccount(
                $school->id,
                (int) $adj['student_id'],
                (int) $adj['enrollment_id'],
                (int) $adj['tuition_id'],
                $index,
            );
            $current = $this->service->serialize($enrollment);
            $beforeTotal = round((float) $current['total_fees'], 2);
            $delta = round((float) $adj['amount'], 2);
            $afterTotal = round($beforeTotal + $delta, 2);
            $paid = round((float) $current['paid'], 2);
            $totalDelta = round($totalDelta + $delta, 2);

            $rows[] = [
                'student_id' => $enrollment->student_id,
                'enrollment_id' => $enrollment->id,
                'tuition_id' => $tuition->id,
                'state_hash' => $current['state_hash'],
                'before_total_fees' => $beforeTotal,
                'delta' => $delta,
                'after_total_fees' => $afterTotal,
                'paid' => $paid,
                'after_balance' => round($afterTotal - $paid, 2),
                'valid' => $afterTotal >= 0.0,
                'error' => $afterTotal < 0.0 ? 'Adjusted total fees cannot be negative.' : null,
                'reason' => mb_trim((string) $adj['reason']),
            ];
        }

        return Response::structured([
            'action' => 'preview',
            'requires_confirmation' => true,
            'school_id' => $school->id,
            'rows_count' => count($rows),
            'net_fee_delta' => $totalDelta,
            'rows' => $rows,
        ]);
    }

    private function commit(Request $request, \App\Models\User $user): ResponseFactory
    {
        $school = $this->school(forMutation: true);
        $validated = $request->validate([
            'batch_key' => ['required', 'uuid'],
            'justification' => ['required', 'string', 'min:3', 'max:1000'],
            'confirm' => ['nullable', 'boolean'],
            'adjustments' => ['required', 'array', 'min:1', 'max:50'],
            'adjustments.*.student_id' => ['required', 'integer', 'min:1'],
            'adjustments.*.enrollment_id' => ['required', 'integer', 'min:1'],
            'adjustments.*.tuition_id' => ['required', 'integer', 'min:1', 'distinct'],
            'adjustments.*.state_hash' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]+$/'],
            'adjustments.*.amount' => ['required', 'numeric', 'not_in:0'],
            'adjustments.*.reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        if (! (bool) ($validated['confirm'] ?? false)) {
            return $this->preview($request);
        }

        $batchKey = 'mcp_'.mb_substr(hash('sha256', $school->id.'|'.$user->id.'|'.$validated['batch_key']), 0, 32);

        $result = DB::transaction(function () use ($validated, $user, $school, $batchKey): array {
            $rows = [];
            foreach ($validated['adjustments'] as $index => $adj) {
                [$enrollment, $tuition] = $this->findScopedAccount(
                    $school->id,
                    (int) $adj['student_id'],
                    (int) $adj['enrollment_id'],
                    (int) $adj['tuition_id'],
                    $index,
                    lock: true,
                );

                $clientRowId = (string) $tuition->id;
                $existing = TuitionAdjustment::query()
                    ->where('idempotency_key', hash('sha256', $batchKey.'|'.$clientRowId))
                    ->first();

                $current = $existing?->before_snapshot ?? $this->service->serialize($enrollment);
                $total = round((float) $current['total_fees'] + (float) $adj['amount'], 2);

                if ($total < 0.0) {
                    throw ValidationException::withMessages(["adjustments.{$index}.amount" => 'Adjusted total fees cannot be negative.']);
                }

                if ($existing && (abs((float) $existing->after_snapshot['total_fees'] - $total) > 0.009 || $existing->reason !== mb_trim((string) $adj['reason']))) {
                    throw ValidationException::withMessages(['batch_key' => 'This batch key was already used with different adjustment values.']);
                }

                $rows[] = [
                    'client_row_id' => $clientRowId,
                    'enrollment_id' => $enrollment->id,
                    'tuition_id' => $tuition->id,
                    'state_hash' => $adj['state_hash'],
                    'total_fees' => $total,
                    'opening_paid' => (float) $current['paid'],
                    'balance' => round($total - (float) $current['paid'], 2),
                    'reason' => mb_trim((string) $adj['reason']),
                ];
            }

            $applied = $this->service->applyBatch($user, $batchKey, mb_trim((string) $validated['justification']), $rows, 'mcp_bursar_adjustment');
            foreach ($applied['rows'] as $row) {
                if ($row['status'] === 'rejected') {
                    throw ValidationException::withMessages(['adjustments' => 'No adjustments were committed: '.$row['message']]);
                }
            }

            return $applied;
        }, 3);

        return Response::structured([
            'success' => true,
            'action' => 'commit',
            'batch_key' => $validated['batch_key'],
            'recorded_count' => count(array_filter($result['rows'], static fn (array $r): bool => $r['status'] === 'recorded')),
            'duplicate_count' => count(array_filter($result['rows'], static fn (array $r): bool => $r['status'] === 'duplicate')),
            ...$result,
        ]);
    }

    /** @return array{0: StudentEnrollment, 1: StudentTuition} */
    private function findScopedAccount(int $schoolId, int $studentId, int $enrollmentId, int $tuitionId, int $index, bool $lock = false): array
    {
        $enrollmentQuery = StudentEnrollment::query()
            ->withoutSchoolScope()
            ->where('school_id', $schoolId)
            ->where('student_id', $studentId)
            ->whereHas('student', fn ($q) => $q->withoutSchoolScope()->where('school_id', $schoolId));

        if ($lock) {
            $enrollmentQuery->lockForUpdate();
        }

        $enrollment = $enrollmentQuery->find($enrollmentId);

        $tuitionQuery = StudentTuition::query()
            ->where('enrollment_id', $enrollmentId)
            ->where('student_id', $studentId);

        if ($lock) {
            $tuitionQuery->lockForUpdate();
        }

        $tuition = $enrollment instanceof StudentEnrollment ? $tuitionQuery->find($tuitionId) : null;

        if (! $enrollment instanceof StudentEnrollment || ! $tuition instanceof StudentTuition) {
            throw ValidationException::withMessages(["adjustments.{$index}" => 'The student tuition account is unavailable in the active school.']);
        }

        $enrollment->setRelation('studentTuition', $tuition);
        $tuition->setRelation('enrollment', $enrollment);

        return [$enrollment, $tuition];
    }
}
