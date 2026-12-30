<?php

declare(strict_types=1);

namespace App\Enrollment;

use App\Data\Enrollment\EnrollmentContext;
use App\Data\Enrollment\EnrollmentSubmissionData;
use App\Data\Enrollment\TransitionResult;
use App\Enrollment\Exceptions\EnrollmentTransitionException;
use App\Enums\UserRole;
use App\Models\EnrollmentWorkflowEvent;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class EnrollmentTransitionEngine
{
    public function __construct(
        private EnrollmentPolicyResolver $resolver,
        private EnrollmentPolicyRegistry $registry,
        private EnrollmentRequirementService $requirements,
        private EnrollmentPaymentService $payments,
        private EnrollmentActionPayloadValidator $payloadValidator,
        private EnrollmentStudentSynchronizationService $studentSynchronization,
    ) {}

    public function initialize(StudentEnrollment $enrollment, EnrollmentSubmissionData $submission): TransitionResult
    {
        $idempotencyKey = $this->scopedIdempotencyKey('initialize', $enrollment, $submission->idempotencyKey);
        $this->ensurePolicyRuntime($enrollment);

        return DB::transaction(function () use ($enrollment, $submission, $idempotencyKey): TransitionResult {
            $locked = StudentEnrollment::query()->lockForUpdate()->findOrFail($enrollment->id);
            $this->ensurePolicyRuntime($locked);

            $existing = EnrollmentWorkflowEvent::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return new TransitionResult(
                    true,
                    null,
                    $existing->to_step_key,
                    $existing->terminal_outcome,
                    $existing->result['actions'] ?? [],
                    'This enrollment initialization was already processed.',
                );
            }

            $snapshot = $locked->policySnapshot()->firstOrFail();
            $entry = collect(data_get($snapshot->configuration, 'workflow.steps', []))->firstWhere('entry', true);
            if (! is_array($entry)) {
                throw new EnrollmentTransitionException('The pinned enrollment policy has no entry step.');
            }

            $this->requirements->materialize($locked, $snapshot, $submission->requirementEvidence);

            $locked->forceFill([
                'current_step_key' => (string) $entry['key'],
                'status' => (string) ($entry['status'] ?? $locked->status),
                'terminal_outcome' => ($entry['terminal'] ?? false) ? ($entry['outcome'] ?? null) : null,
            ])->save();

            $context = EnrollmentContext::fromEnrollment(
                $locked,
                $submission->channel,
                $submission->actor,
                $submission->facts,
            );
            $actionPayloads = [];
            foreach ($entry['actions'] ?? [] as $index => $action) {
                $actionPayloads[(string) ($action['key'] ?? $index)] = $submission->payloadForAction(
                    (string) ($action['key'] ?? $index),
                    (string) ($action['handler'] ?? ''),
                );
            }
            $actionResults = $this->executeActions($entry['actions'] ?? [], $context, $actionPayloads, $idempotencyKey);
            $isTerminalCompletion = ($entry['terminal'] ?? false) === true
                && in_array(mb_strtolower((string) ($entry['outcome'] ?? '')), ['completed', 'enrolled'], true);
            if ($isTerminalCompletion) {
                $this->assertCompletionRules($snapshot->configuration['rules'] ?? [], $context);
            }

            EnrollmentWorkflowEvent::query()->create([
                'student_enrollment_id' => $locked->id,
                'enrollment_policy_snapshot_id' => $snapshot->id,
                'actor_id' => $submission->actor?->id,
                'event_type' => 'initialized',
                'to_step_key' => $entry['key'],
                'status' => $locked->status,
                'terminal_outcome' => $locked->terminal_outcome,
                'idempotency_key' => $idempotencyKey,
                'result' => ['channel' => $submission->channel, 'actions' => $actionResults],
            ]);

            return new TransitionResult(true, null, (string) $entry['key'], $locked->terminal_outcome, $actionResults);
        }, 3);
    }

    /** @param array<string, mixed> $payload */
    public function transition(StudentEnrollment $enrollment, User $actor, ?string $transitionKey, array $payload, string $idempotencyKey, ?string $actionHandler = null): TransitionResult
    {
        $idempotencyKey = $this->scopedIdempotencyKey('transition', $enrollment, $idempotencyKey);
        $this->ensurePolicyRuntime($enrollment);
        $existing = EnrollmentWorkflowEvent::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return new TransitionResult(
                successful: $existing->event_type === 'transition_succeeded',
                fromStepKey: $existing->from_step_key,
                toStepKey: $existing->to_step_key,
                terminalOutcome: $existing->terminal_outcome,
                actions: $existing->result['actions'] ?? [],
                message: 'This transition attempt was already processed.',
            );
        }

        try {
            return DB::transaction(function () use ($enrollment, $actor, $transitionKey, $payload, $idempotencyKey, $actionHandler): TransitionResult {
                $locked = StudentEnrollment::query()->lockForUpdate()->findOrFail($enrollment->id);
                $this->ensurePolicyRuntime($locked);
                $existing = EnrollmentWorkflowEvent::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return new TransitionResult(
                        $existing->event_type === 'transition_succeeded',
                        $existing->from_step_key,
                        $existing->to_step_key,
                        $existing->terminal_outcome,
                        $existing->result['actions'] ?? [],
                        'This transition attempt was already processed.',
                    );
                }
                if (! $locked->enrollment_policy_snapshot_id) {
                    $context = EnrollmentContext::fromEnrollment($locked, actor: $actor);
                    $snapshot = $this->resolver->snapshot($context);
                    $locked->enrollment_policy_snapshot_id = $snapshot->id;
                } else {
                    $snapshot = $locked->policySnapshot()->firstOrFail();
                }
                $context = EnrollmentContext::fromEnrollment($locked, actor: $actor);

                $steps = collect(data_get($snapshot->configuration, 'workflow.steps', []))->keyBy('key');
                $current = $locked->current_step_key
                    ? $steps->get($locked->current_step_key)
                    : $steps->firstWhere('entry', true);

                if (! is_array($current)) {
                    throw new EnrollmentTransitionException('The enrollment has no valid current workflow step.');
                }
                // A cancellation can land on a non-terminal step when the pinned policy has no
                // cancellation stage, so the outcome column is the authoritative terminal guard.
                if ($locked->terminal_outcome !== null || ($current['terminal'] ?? false) === true) {
                    throw new EnrollmentTransitionException('Terminal enrollments must be reopened before another transition.');
                }

                $permission = $current['permission'] ?? null;
                if (is_string($permission) && $permission !== '' && ! $actor->can($permission)) {
                    throw new AuthorizationException('You are not allowed to transition this enrollment step.');
                }

                $candidates = $current['transitions'] ?? [];
                if ($actionHandler !== null) {
                    $candidates = array_values(array_filter($candidates, function (array $transition) use ($steps, $actionHandler): bool {
                        $target = $steps->get($transition['to'] ?? '');

                        return is_array($target) && collect($target['actions'] ?? [])->contains(
                            fn (array $action): bool => ($action['handler'] ?? null) === $actionHandler,
                        );
                    }));
                }
                $selected = $this->selectTransition($candidates, $context, $transitionKey);
                $target = $steps->get($selected['to']);
                if (! is_array($target)) {
                    throw new EnrollmentTransitionException('The selected transition target is unavailable.');
                }

                $reason = mb_trim((string) ($payload['reason'] ?? ''));
                if (($selected['requires_reason'] ?? false) === true && $reason === '') {
                    throw new EnrollmentTransitionException('A reason is required for this enrollment transition.');
                }

                // Compatibility endpoints submit one action payload. Resolve its keys only
                // after selecting an eligible destination under the enrollment row lock.
                if ($actionHandler !== null) {
                    $runtimePayload = $payload;
                    $payload = [];
                    foreach ($target['actions'] ?? [] as $index => $action) {
                        if (($action['handler'] ?? null) === $actionHandler) {
                            $payload[(string) ($action['key'] ?? $index)] = $runtimePayload;
                        }
                    }
                }

                $isTerminalCompletion = ($target['terminal'] ?? false) === true
                    && in_array(mb_strtolower((string) ($target['outcome'] ?? '')), ['completed', 'enrolled'], true);
                $this->requirements->assertSatisfiedForStep($locked, (string) $target['key'], $isTerminalCompletion);

                $locked->current_step_key = (string) $target['key'];
                $locked->status = (string) ($target['status'] ?? $locked->status);
                $locked->terminal_outcome = ($target['terminal'] ?? false) ? ($target['outcome'] ?? $locked->terminal_outcome) : null;
                if (in_array(mb_strtolower((string) ($locked->terminal_outcome ?? '')), ['cancelled', 'rejected'], true)) {
                    $locked->deduplication_key = null;
                }
                $locked->save();

                $context = EnrollmentContext::fromEnrollment($locked, actor: $actor);

                $actionResults = $this->executeActions($target['actions'] ?? [], $context, $payload, $idempotencyKey);
                if ($isTerminalCompletion) {
                    $this->assertCompletionRules($snapshot->configuration['rules'] ?? [], $context);
                }

                $notifications = is_array($snapshot->configuration['notifications'] ?? null)
                    ? $snapshot->configuration['notifications']
                    : [];
                foreach ($notifications as $index => $notification) {
                    if (! is_array($notification)) {
                        continue;
                    }
                    if (($notification['enabled'] ?? true) === false) {
                        continue;
                    }
                    if (! in_array($notification['event'] ?? null, ['any_transition', $target['key'], $target['outcome'] ?? null], true)) {
                        continue;
                    }
                    if (! in_array($notification['channel'] ?? 'mail', ['mail', 'database'], true)) {
                        throw new EnrollmentTransitionException('Enrollment notifications support email and student inbox only.');
                    }

                    $template = (string) ($notification['template'] ?? (($target['terminal'] ?? false) ? 'assessment' : 'status_update'));

                    $result = $this->registry->action('enrollment.notify')->execute(
                        $context,
                        ['notification' => $template, 'channel' => $notification['channel'] ?? 'mail'],
                        "{$idempotencyKey}:notification:{$index}",
                    );
                    $actionResults[] = ['key' => 'enrollment.notify', 'successful' => $result->successful, 'message' => $result->message, 'metadata' => $result->metadata];
                    if (! $result->successful) {
                        throw new EnrollmentTransitionException($result->message);
                    }
                }

                EnrollmentWorkflowEvent::query()->create([
                    'student_enrollment_id' => $locked->id,
                    'enrollment_policy_snapshot_id' => $snapshot->id,
                    'actor_id' => $actor->id,
                    'event_type' => 'transition_succeeded',
                    'from_step_key' => $current['key'],
                    'to_step_key' => $target['key'],
                    'status' => $locked->status,
                    'terminal_outcome' => $locked->terminal_outcome,
                    'idempotency_key' => $idempotencyKey,
                    'reason' => $reason === '' ? null : $reason,
                    'result' => ['transition_key' => $selected['key'] ?? null, 'actions' => $actionResults],
                ]);

                return new TransitionResult(true, $current['key'], $target['key'], $locked->terminal_outcome, $actionResults);
            }, 3);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            EnrollmentWorkflowEvent::query()->firstOrCreate(
                ['idempotency_key' => $idempotencyKey],
                [
                    'student_enrollment_id' => $enrollment->id,
                    'enrollment_policy_snapshot_id' => $enrollment->enrollment_policy_snapshot_id,
                    'actor_id' => $actor->id,
                    'event_type' => 'transition_failed',
                    'from_step_key' => $enrollment->current_step_key,
                    'reason' => $exception->getMessage(),
                    'result' => ['exception' => $exception::class],
                ],
            );

            throw $exception;
        }
    }

    public function reopen(
        StudentEnrollment $enrollment,
        User $actor,
        ?string $targetStepKey,
        string $reason,
        string $idempotencyKey,
    ): TransitionResult {
        $idempotencyKey = $this->scopedIdempotencyKey('reopen', $enrollment, $idempotencyKey);
        $this->ensurePolicyRuntime($enrollment);
        if (! $actor->can('Reopen:StudentEnrollment') && ! $actor->hasRole('super_admin')) {
            throw new AuthorizationException('You are not allowed to reopen enrollment workflows.');
        }

        $existing = EnrollmentWorkflowEvent::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return new TransitionResult(true, $existing->from_step_key, $existing->to_step_key, $existing->terminal_outcome, message: 'This reopen attempt was already processed.');
        }

        return DB::transaction(function () use ($enrollment, $actor, $targetStepKey, $reason, $idempotencyKey): TransitionResult {
            $locked = StudentEnrollment::query()->lockForUpdate()->findOrFail($enrollment->id);
            $this->ensurePolicyRuntime($locked);
            $existing = EnrollmentWorkflowEvent::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return new TransitionResult(true, $existing->from_step_key, $existing->to_step_key, $existing->terminal_outcome, message: 'This reopen attempt was already processed.');
            }
            if ($locked->terminal_outcome === null) {
                throw new EnrollmentTransitionException('Only a terminal enrollment can be reopened.');
            }

            $cancellation = EnrollmentWorkflowEvent::query()->where('student_enrollment_id', $locked->id)
                ->where('event_type', 'cancelled')->latest('id')->first();
            if ($locked->terminal_outcome === 'cancelled' && data_get($cancellation?->result, 'from_terminal_outcome') === 'completed') {
                if ($targetStepKey !== null) {
                    throw new EnrollmentTransitionException('Undo this cancellation before reopening a completed verification.');
                }
                $restoredDedupKey = $this->resolveAvailableDeduplicationKey($locked);
                $locked->forceFill([
                    'terminal_outcome' => 'completed',
                    'status' => data_get($cancellation->result, 'from_status', $locked->status),
                    'current_step_key' => $cancellation->from_step_key,
                    ...($restoredDedupKey !== null ? ['deduplication_key' => $restoredDedupKey] : []),
                ])->save();
                EnrollmentWorkflowEvent::query()->create([
                    'student_enrollment_id' => $locked->id, 'enrollment_policy_snapshot_id' => $locked->enrollment_policy_snapshot_id,
                    'actor_id' => $actor->id, 'event_type' => 'reopened', 'from_step_key' => $cancellation->to_step_key,
                    'to_step_key' => $locked->current_step_key, 'status' => $locked->status, 'terminal_outcome' => 'completed',
                    'idempotency_key' => $idempotencyKey, 'reason' => $reason,
                    'result' => ['cancellation_event_id' => $cancellation->id, 'payment_reversal' => ['skipped' => true],
                        'seats_restored' => false],
                ]);

                return new TransitionResult(true, $cancellation->to_step_key, $locked->current_step_key, 'completed', message: 'Cancellation undone; cashier verification and payments retained. Reassign released class seats separately.');
            }

            $snapshot = $locked->policySnapshot()->firstOrFail();
            $steps = collect(data_get($snapshot->configuration, 'workflow.steps', []));
            $target = $targetStepKey === null
                ? $steps->firstWhere('entry', true)
                : $steps->firstWhere('key', $targetStepKey);
            if (! is_array($target) || ($target['terminal'] ?? false) === true) {
                throw new EnrollmentTransitionException('Reopen target must be a non-terminal step from the pinned snapshot.');
            }

            $fromStepKey = $locked->current_step_key;
            $studentStateReversal = $this->reverseStudentSynchronization($locked, (string) $fromStepKey);
            $reversal = $this->reversePaymentsForReopen($locked, $actor);
            $restoredDedupKey = $this->resolveAvailableDeduplicationKey($locked);
            $locked->update([
                'current_step_key' => $target['key'],
                'terminal_outcome' => null,
                'status' => $target['status'] ?? $locked->status,
                ...($restoredDedupKey !== null ? ['deduplication_key' => $restoredDedupKey] : []),
            ]);
            EnrollmentWorkflowEvent::query()->create([
                'student_enrollment_id' => $locked->id,
                'enrollment_policy_snapshot_id' => $snapshot->id,
                'actor_id' => $actor->id,
                'event_type' => 'reopened',
                'from_step_key' => $fromStepKey,
                'to_step_key' => $target['key'],
                'status' => $locked->status,
                'idempotency_key' => $idempotencyKey,
                'reason' => $reason,
                'result' => [
                    'payment_reversal' => $reversal,
                    'student_state_reversal' => $studentStateReversal,
                ],
            ]);

            return new TransitionResult(true, $fromStepKey, $target['key'], null, message: 'Enrollment reopened.');
        }, 3);
    }

    /**
     * Roll back a non-terminal policy enrollment to an earlier non-terminal step (e.g. undoing academic verification).
     */
    public function rollbackToStep(
        StudentEnrollment $enrollment,
        User $actor,
        ?string $targetStepKey,
        string $reason,
        string $idempotencyKey,
    ): TransitionResult {
        $idempotencyKey = $this->scopedIdempotencyKey('rollback', $enrollment, $idempotencyKey);
        $this->ensurePolicyRuntime($enrollment);
        if (
            ! $actor->can('Update:StudentEnrollment')
            && ! $actor->can('Reopen:StudentEnrollment')
            && ! $actor->hasRole('super_admin')
            && ! $actor->isAdministrative()
            && $actor->role !== UserRole::SuperAdmin
            && $actor->role !== UserRole::Developer
        ) {
            throw new AuthorizationException('You are not allowed to roll back enrollment workflow steps.');
        }

        $existing = EnrollmentWorkflowEvent::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return new TransitionResult(
                true,
                $existing->from_step_key,
                $existing->to_step_key,
                $existing->terminal_outcome,
                message: 'This step rollback was already processed.',
            );
        }

        return DB::transaction(function () use ($enrollment, $actor, $targetStepKey, $reason, $idempotencyKey): TransitionResult {
            $locked = StudentEnrollment::query()->lockForUpdate()->findOrFail($enrollment->id);
            $this->ensurePolicyRuntime($locked);

            $existing = EnrollmentWorkflowEvent::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return new TransitionResult(
                    true,
                    $existing->from_step_key,
                    $existing->to_step_key,
                    $existing->terminal_outcome,
                    message: 'This step rollback was already processed.',
                );
            }

            if ($locked->terminal_outcome !== null) {
                throw new EnrollmentTransitionException('Terminal enrollments must be reopened rather than rolled back.');
            }

            $snapshot = $locked->policySnapshot()->firstOrFail();
            $steps = collect(data_get($snapshot->configuration, 'workflow.steps', []));
            $fromStepKey = (string) ($locked->current_step_key ?? '');

            $target = null;
            if ($targetStepKey !== null && $targetStepKey !== '') {
                $target = $steps->firstWhere('key', $targetStepKey);
                if (is_array($target) && ! $this->stepReaches($steps, (string) $target['key'], $fromStepKey)) {
                    throw new EnrollmentTransitionException('Rollback target must be an earlier workflow step than the current step.');
                }
            } else {
                $previousEvent = EnrollmentWorkflowEvent::query()
                    ->where('student_enrollment_id', $locked->id)
                    ->where('event_type', 'transition_succeeded')
                    ->where('to_step_key', $fromStepKey)
                    ->latest('id')
                    ->first();

                if ($previousEvent?->from_step_key) {
                    $target = $steps->firstWhere('key', $previousEvent->from_step_key);
                }

                $target ??= $steps->firstWhere('entry', true);
            }

            if (! is_array($target) || ($target['terminal'] ?? false) === true) {
                throw new EnrollmentTransitionException('Rollback target must be a valid non-terminal workflow step.');
            }

            if ((string) $target['key'] === $fromStepKey) {
                throw new EnrollmentTransitionException('Enrollment is already at the earliest workflow step.');
            }

            $locked->forceFill([
                'current_step_key' => (string) $target['key'],
                'status' => (string) ($target['status'] ?? $locked->status),
                'terminal_outcome' => null,
            ])->save();

            EnrollmentWorkflowEvent::query()->create([
                'student_enrollment_id' => $locked->id,
                'enrollment_policy_snapshot_id' => $snapshot->id,
                'actor_id' => $actor->id,
                'event_type' => 'step_reverted',
                'from_step_key' => $fromStepKey,
                'to_step_key' => (string) $target['key'],
                'status' => $locked->status,
                'idempotency_key' => $idempotencyKey,
                'reason' => $reason,
                'result' => ['reverted_from' => $fromStepKey, 'reverted_to' => (string) $target['key']],
            ]);

            return new TransitionResult(
                true,
                $fromStepKey,
                (string) $target['key'],
                null,
                message: 'Enrollment reverted to previous workflow step.',
            );
        }, 3);
    }

    /** @return array<int, array<string, mixed>> */
    public function availableTransitions(StudentEnrollment $enrollment, User $actor): array
    {
        if ($enrollment->workflow_runtime !== StudentEnrollment::WorkflowRuntimePolicyV1 || $enrollment->terminal_outcome !== null) {
            return [];
        }

        $enrollment->loadMissing('policySnapshot');
        $current = collect(data_get($enrollment->policySnapshot?->configuration, 'workflow.steps', []))
            ->firstWhere('key', $enrollment->current_step_key);
        if (! is_array($current) || ($current['terminal'] ?? false) === true) {
            return [];
        }
        $permission = $current['permission'] ?? null;
        if (is_string($permission) && $permission !== '' && ! $actor->can($permission)) {
            return [];
        }

        $context = EnrollmentContext::fromEnrollment($enrollment, actor: $actor);

        return array_values(array_filter($current['transitions'] ?? [], fn (array $transition): bool => ($transition['fallback'] ?? false) === true || $this->conditionsPass($transition['conditions'] ?? [], $context)));
    }

    /** @return array<string, mixed> */
    private function reversePaymentsForReopen(StudentEnrollment $enrollment, User $actor): array
    {
        $terminalEvent = EnrollmentWorkflowEvent::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->whereIn('event_type', ['cancelled', 'transition_succeeded', 'reopened'])
            ->latest('id')
            ->first();

        // An administrative cancellation promises that recorded payments stay in place for a
        // separate refund, so undoing that cancellation must not delete them. Reopening a
        // transition-completed enrollment still reverses everything that transition recorded.
        if ($terminalEvent?->event_type === 'cancelled') {
            return [
                'skipped' => true,
                'reason' => 'Cancellation left recorded payments in place; reopening does not reverse them.',
                ...$this->payments->linkedSummary($enrollment),
            ];
        }

        return $this->payments->reverseLinked($enrollment, $actor);
    }

    /** @return array<string, mixed> */
    private function reverseStudentSynchronization(StudentEnrollment $enrollment, string $terminalStepKey): array
    {
        $terminalEvent = EnrollmentWorkflowEvent::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->where('event_type', 'transition_succeeded')
            ->where('to_step_key', $terminalStepKey)
            ->latest('id')
            ->first();
        $actions = is_array($terminalEvent?->result['actions'] ?? null)
            ? $terminalEvent->result['actions']
            : [];
        $synchronizations = collect($actions)
            ->filter(fn (mixed $action): bool => is_array($action) && ($action['key'] ?? null) === 'enrollment.sync_student')
            ->reverse()
            ->values();
        if ($synchronizations->isEmpty()) {
            return ['restored' => false, 'skipped' => true];
        }

        $reversals = [];
        foreach ($synchronizations as $synchronization) {
            $metadata = $synchronization['metadata'] ?? null;
            if (! is_array($metadata)) {
                throw new EnrollmentTransitionException('Student synchronization cannot be safely reversed because its audit snapshot is unavailable.');
            }
            $reversals[] = $this->studentSynchronization->reverse($enrollment, $metadata);
        }

        return ['restored' => true, 'actions' => $reversals];
    }

    /** @param array<int, array<string, mixed>> $transitions @return array<string, mixed> */
    private function selectTransition(array $transitions, EnrollmentContext $context, ?string $requestedKey): array
    {
        foreach ($transitions as $transition) {
            if ($requestedKey !== null && ($transition['key'] ?? null) !== $requestedKey) {
                continue;
            }

            if (($transition['fallback'] ?? false) === true || $this->conditionsPass($transition['conditions'] ?? [], $context)) {
                return $transition;
            }
        }

        throw new EnrollmentTransitionException('No transition is available for the current enrollment context.');
    }

    /** @param array<int, array<string, mixed>> $rules */
    private function assertCompletionRules(array $rules, EnrollmentContext $context): void
    {
        foreach ($rules as $rule) {
            $handler = (string) ($rule['handler'] ?? '');
            if (! EnrollmentRuleTiming::appliesAtCompletion($handler)) {
                continue;
            }

            $result = $this->registry->rule($handler)->evaluate($context, $rule['configuration'] ?? []);
            if (! $result->passed) {
                throw new EnrollmentTransitionException($result->message);
            }
        }
    }

    /** @param array<int, array<string, mixed>> $conditions */
    private function conditionsPass(array $conditions, EnrollmentContext $context): bool
    {
        foreach ($conditions as $condition) {
            $result = $this->registry->rule((string) $condition['handler'])
                ->evaluate($context, $condition['configuration'] ?? []);
            if (! $result->passed) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, array<string, mixed>>  $actions
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    private function executeActions(
        array $actions,
        EnrollmentContext $context,
        array $payload,
        string $idempotencyKey,
    ): array {
        $results = [];

        foreach ($actions as $index => $action) {
            $actionKey = (string) ($action['handler'] ?? '');
            $handler = $this->registry->action($actionKey);
            $runtimePayload = $payload[$action['key'] ?? $index] ?? [];
            $this->payloadValidator->validate(
                $runtimePayload,
                $handler->payloadSchema(),
                (string) ($action['key'] ?? $index),
            );
            $result = $handler->execute(
                $context,
                [
                    ...($action['configuration'] ?? []),
                    'runtime_payload' => $runtimePayload,
                ],
                "{$idempotencyKey}:{$index}",
            );
            $results[] = [
                'key' => $actionKey,
                'successful' => $result->successful,
                'message' => $result->message,
                'metadata' => $result->metadata,
            ];

            if (! $result->successful) {
                throw new EnrollmentTransitionException($result->message);
            }
        }

        return $results;
    }

    private function ensurePolicyRuntime(StudentEnrollment $enrollment): void
    {
        if ($enrollment->workflow_runtime !== StudentEnrollment::WorkflowRuntimePolicyV1) {
            throw new EnrollmentTransitionException('Legacy enrollments must use the legacy compatibility workflow.');
        }
    }

    private function scopedIdempotencyKey(string $operation, StudentEnrollment $enrollment, string $key): string
    {
        return hash('sha256', "{$operation}:{$enrollment->getKey()}:{$key}");
    }

    /**
     * Recompute the enrollment's normalized deduplication key on reopen when no other active record holds it.
     */
    private function resolveAvailableDeduplicationKey(StudentEnrollment $enrollment): ?string
    {
        if ($enrollment->deduplication_key !== null) {
            return null;
        }

        $normalizedSchoolYear = preg_replace('/\s+/', '', mb_trim((string) $enrollment->school_year)) ?? (string) $enrollment->school_year;
        $candidate = hash('sha256', implode('|', [
            (string) $enrollment->student_id,
            (string) $enrollment->school_id,
            $normalizedSchoolYear,
            (string) $enrollment->semester,
        ]));

        $taken = StudentEnrollment::withTrashed()
            ->where('deduplication_key', $candidate)
            ->whereKeyNot($enrollment->getKey())
            ->exists();

        return $taken ? null : $candidate;
    }

    /**
     * Determine whether $destinationKey is reachable from $originKey via forward workflow edges.
     *
     * @param  \Illuminate\Support\Collection<int, mixed>  $steps
     */
    private function stepReaches(\Illuminate\Support\Collection $steps, string $originKey, string $destinationKey): bool
    {
        if ($originKey === '' || $destinationKey === '' || $originKey === $destinationKey) {
            return false;
        }

        $byKey = $steps->filter(static fn (mixed $step): bool => is_array($step))->keyBy('key');
        $visited = [];
        $queue = [$originKey];

        while ($queue !== []) {
            $current = array_shift($queue);
            if (isset($visited[$current])) {
                continue;
            }
            $visited[$current] = true;

            $step = $byKey->get($current);
            if (! is_array($step)) {
                continue;
            }

            foreach ($step['transitions'] ?? [] as $transition) {
                $next = (string) ($transition['to'] ?? '');
                if ($next === $destinationKey) {
                    return true;
                }
                if ($next !== '' && ! isset($visited[$next])) {
                    $queue[] = $next;
                }
            }
        }

        return false;
    }
}
