<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionAcademicPeriodReconciliationService;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Override;

final class ReconcileTransactionAcademicPeriods extends Command
{
    #[Override]
    protected $signature = 'finance:reconcile-transaction-periods
        {--apply : Apply unambiguous period attributions and flag ambiguous rows for manual review without assigning them}
        {--transaction= : Manually reconcile a single transaction ID}
        {--school-year= : Explicit school year (YYYY - YYYY) for manual reconciliation}
        {--semester= : Explicit semester (1, 2, or 3) for manual reconciliation}
        {--note= : Audit note for manual reconciliation}
        {--actor= : User ID recorded as the reconciling actor}
        {--json : Output machine-readable JSON}';

    #[Override]
    protected $description = 'Audit or reconcile historical unattributed transactions to explicit academic periods without guessing overlapping terms.';

    public function handle(TransactionAcademicPeriodReconciliationService $service): int
    {
        $txId = $this->option('transaction');
        if ($txId !== null && $txId !== '') {
            return $this->handleManual($service, (string) $txId);
        }

        $apply = (bool) $this->option('apply');
        $actor = $this->resolveActor();
        $result = $service->reconcile(apply: $apply, actor: $actor);

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            '%s %d unattributed transaction(s): %d unambiguous, %d ambiguous (already attributed: %d).',
            $apply ? 'Reconciled' : 'Dry-run inspected',
            $result['scanned'],
            count($result['reconciled']),
            count($result['ambiguous']),
            $result['already_attributed'],
        ));

        if ($result['ambiguous'] !== []) {
            $this->warn('Ambiguous transactions were NOT assigned to any term and require manual review:');
            $this->table(
                ['Transaction ID', 'Reason'],
                array_map(static fn (array $row): array => [(string) $row['transaction_id'], (string) $row['reason']], $result['ambiguous']),
            );
        }

        return self::SUCCESS;
    }

    private function handleManual(TransactionAcademicPeriodReconciliationService $service, string $txId): int
    {
        if (! ctype_digit($txId)) {
            $this->error('The --transaction option must be a positive integer ID.');

            return self::FAILURE;
        }

        $transaction = Transaction::query()->find((int) $txId);
        if (! $transaction instanceof Transaction) {
            $this->error("Transaction #{$txId} not found.");

            return self::FAILURE;
        }

        $actor = $this->resolveActor();
        if (! $actor instanceof User) {
            $this->error('A valid --actor user ID is required for manual reconciliation.');

            return self::FAILURE;
        }

        $schoolYear = (string) ($this->option('school-year') ?? '');
        $semester = (int) ($this->option('semester') ?? 0);
        $note = (string) ($this->option('note') ?? '');

        try {
            $updated = $service->assignExplicitPeriod($transaction, $schoolYear, $semester, $actor, $note);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Transaction #%d manually reconciled to %s, Semester %d.',
            $updated->id,
            $updated->school_year,
            $updated->semester,
        ));

        return self::SUCCESS;
    }

    private function resolveActor(): ?User
    {
        $actorOption = $this->option('actor');
        if ($actorOption === null || $actorOption === '') {
            return null;
        }

        return ctype_digit((string) $actorOption)
            ? User::query()->find((int) $actorOption)
            : null;
    }
}
