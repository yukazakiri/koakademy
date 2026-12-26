<?php

declare(strict_types=1);

namespace App\Dashboards;

use App\Dashboards\Contracts\Dashboard;
use App\Dashboards\Support\StatAggregates;
use App\Models\StudentTransaction;
use App\Models\Transaction;
use App\Models\User;

/**
 * Collections desk for the Accounting office (cashier, accounting officer, bursar).
 *
 * Mirrors the finance overview's query shapes so the numbers agree with
 * AdministratorFinanceController::index(), but adds a payment queue because collections staff
 * act on individual balances.
 */
final class AccountingDesk implements Dashboard
{
    public function id(): string
    {
        return 'accounting';
    }

    public function title(): string
    {
        return 'Accounting';
    }

    public function description(): string
    {
        return 'Collections performance, outstanding balances and today\'s payments.';
    }

    /**
     * @param  list<string>  $permissions
     */
    public function canView(User $user, array $permissions = []): bool
    {

        return array_intersect(['View:Cashier', 'view_tuition_fees', 'view_payments'], $permissions) !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function data(User $user, DashboardContext $context): array
    {
        // Reuses the shared aggregate so this desk and the original portal dashboard cannot drift
        // apart on the same figures. The school is passed through so a multi-school
        // installation cannot aggregate another school's money into this cashier's totals.
        $snapshot = app(StatAggregates::class)->financeSnapshot(
            $context->schoolYear,
            $context->semester,
            $context->school,
        );

        $collected = $snapshot['total_revenue'];
        $outstandingCount = $snapshot['outstanding_count'];
        $todayCollection = $snapshot['today_collection'];
        $todayTransactions = $snapshot['today_transactions'];
        $collectionRate = $snapshot['collection_rate'];

        return [
            'kpis' => [
                [
                    'label' => 'Collected',
                    'value' => $collected,
                    'description' => $context->periodLabel(),
                    'tone' => 'success',
                    'format' => 'currency',
                ],
                [
                    'label' => 'Outstanding',
                    'value' => $outstandingCount,
                    'description' => 'Students carrying a remaining balance.',
                    'tone' => $outstandingCount > 0 ? 'warning' : 'success',
                    'format' => 'number',
                ],
                [
                    'label' => 'Collection Rate',
                    'value' => sprintf('%.1f%%', $collectionRate),
                    'description' => 'Collected against assessed tuition.',
                    'tone' => $collectionRate >= 80 ? 'success' : 'warning',
                    'format' => 'percent',
                ],
                [
                    'label' => 'Collected Today',
                    'value' => $todayCollection,
                    'description' => sprintf('%d transaction(s) today.', $todayTransactions),
                    'tone' => 'info',
                    'format' => 'currency',
                ],
            ],
            'queues' => [
                [
                    'id' => 'outstanding-balances',
                    'title' => 'Outstanding balances',
                    'description' => 'Students with a remaining balance this term.',
                    'count' => $outstandingCount,
                    'severity' => $outstandingCount > 0 ? 'warning' : 'success',
                    'href' => '/administrators/finance/invoices',
                    'icon' => 'banknote',
                ],
            ],
            'trends' => [
                [
                    'id' => 'daily-collection',
                    'title' => 'Daily collections',
                    'description' => 'Payments received per day over the selected range.',
                    'data' => $this->dailyCollection($context),
                ],
            ],
            'tables' => [
                [
                    'id' => 'top-payers',
                    'title' => 'Top payers this term',
                    'description' => 'Students with the highest settled amounts.',
                    'columns' => [
                        ['key' => 'name', 'label' => 'Student'],
                        ['key' => 'student_id', 'label' => 'ID'],
                        ['key' => 'transactions', 'label' => 'Payments', 'align' => 'end'],
                        ['key' => 'total', 'label' => 'Paid', 'align' => 'end'],
                    ],
                    'rows' => $this->topPayers($context),
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dailyCollection(DashboardContext $context): array
    {
        // Aggregated off the transactions table directly: joining student_transactions to
        // transactions alongside a whereHas() subquery corrupts the generated select list.
        // Grouped per day in PHP rather than SQL. raw_total_amount is an accessor over the JSON
        // `settlements` column, so reading it on a grouped row that never selected
        // `settlements` reports zero for every day. Summing the accessor over the rows we
        // actually fetch keeps this driver-agnostic: SQLite json_each and MySQL JSON_TABLE
        // would both be extra, non-portable SQL for what is one array_sum.
        return Transaction::query()
            ->forCampusAcademicPeriod($context->schoolYear, $context->semester, $context->school?->id)
            ->whereBetween('transaction_date', [$context->from->toDateTimeString(), $context->to->toDateTimeString()])
            ->orderBy('transaction_date')
            ->get()
            ->groupBy(fn (Transaction $transaction): string => $transaction->transaction_date?->format('Y-m-d') ?? 'unknown')
            ->map(function ($transactions, string $day): array {
                $dayTransactions = $transactions instanceof \Illuminate\Support\Collection
                    ? $transactions
                    : collect($transactions);

                return [
                    'date' => $day,
                    'label' => date('M j', strtotime($day)),
                    'total' => (float) $dayTransactions->sum(
                        fn (Transaction $transaction): float => $transaction->raw_total_amount,
                    ),
                    'transactions' => $dayTransactions->count(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function topPayers(DashboardContext $context): array
    {
        $schoolYear = $context->schoolYear;
        $semester = $context->semester;
        $schoolId = $context->school?->id;
        $variants = \App\Models\Concerns\HasAcademicPeriodScope::schoolYearVariants($schoolYear);

        /** @var array<int, array{total: float, tx_ids: array<int|string, true>}> $buckets */
        $buckets = [];
        $record = static function (int $studentId, int|string $txKey, float $amount) use (&$buckets): void {
            if (! isset($buckets[$studentId])) {
                $buckets[$studentId] = ['total' => 0.0, 'tx_ids' => []];
            }
            $buckets[$studentId]['total'] += $amount;
            $buckets[$studentId]['tx_ids'][$txKey] = true;
        };

        $linkedRows = StudentTransaction::query()
            ->whereHas('enrollment', static function ($enrollment) use ($schoolYear, $semester, $schoolId): void {
                $enrollment->withoutSchoolScope()->withTrashed()
                    ->forAcademicPeriod($schoolYear, $semester)
                    ->when($schoolId !== null, static fn ($q) => $q->where('school_id', $schoolId));
            })
            ->get(['id', 'student_id', 'transaction_id', 'amount']);

        foreach ($linkedRows as $row) {
            if ($row->student_id !== null) {
                $record((int) $row->student_id, $row->transaction_id ?? "st:{$row->id}", (float) $row->amount);
            }
        }

        $allocatedRows = \App\Models\PaymentAllocation::query()
            ->whereHas('studentTransaction', static fn ($q) => $q->whereNull('student_enrollment_id'))
            ->where(static function ($target) use ($schoolYear, $semester, $variants, $schoolId): void {
                $target->whereHas('enrollment', static function ($enrollment) use ($schoolYear, $semester, $schoolId): void {
                    $enrollment->withoutSchoolScope()->withTrashed()
                        ->forAcademicPeriod($schoolYear, $semester)
                        ->when($schoolId !== null, static fn ($q) => $q->where('school_id', $schoolId));
                })->orWhere(static function ($tuitionBranch) use ($variants, $semester, $schoolId): void {
                    $tuitionBranch->whereNull('student_enrollment_id')
                        ->whereHas('tuition', static function ($tuition) use ($variants, $semester, $schoolId): void {
                            $tuition->withTrashed()
                                ->whereIn('school_year', $variants)
                                ->where('semester', $semester)
                                ->when($schoolId !== null, static fn ($q) => $q->whereHas('student', static fn ($s) => $s->withoutSchoolScope()->where('school_id', $schoolId)));
                        });
                });
            })
            ->get(['id', 'student_id', 'transaction_id', 'amount']);

        foreach ($allocatedRows as $alloc) {
            if ($alloc->student_id !== null) {
                $record((int) $alloc->student_id, $alloc->transaction_id ?? "pa:{$alloc->id}", (float) $alloc->amount);
            }
        }

        $fallbackRows = StudentTransaction::query()
            ->whereNull('student_enrollment_id')
            ->whereHas('transaction', static function ($query) use ($schoolYear, $semester, $schoolId): void {
                $query->forCampusAcademicPeriod($schoolYear, $semester, $schoolId)
                    ->whereDoesntHave('paymentAllocations', static fn ($pa) => $pa->where(static function ($linked): void {
                        $linked->whereNotNull('student_enrollment_id')->orWhereNotNull('student_tuition_id');
                    }));
            })
            ->get(['id', 'student_id', 'transaction_id', 'amount']);

        foreach ($fallbackRows as $row) {
            if ($row->student_id !== null) {
                $record((int) $row->student_id, $row->transaction_id ?? "st:{$row->id}", (float) $row->amount);
            }
        }

        $topStudentIds = collect($buckets)
            ->sortByDesc('total')
            ->take(8);

        $students = \App\Models\Student::withoutSchoolScope()
            ->whereIn('id', $topStudentIds->keys()->all())
            ->get()
            ->keyBy('id');

        return $topStudentIds
            ->map(static function (array $entry, int $studentId) use ($students): array {
                $student = $students->get($studentId);

                return [
                    'name' => $student?->fullname ?? 'Unknown student',
                    'student_id' => $student?->student_id ?? '—',
                    'transactions' => count($entry['tx_ids']),
                    'total' => round($entry['total'], 2),
                ];
            })
            ->values()
            ->all();
    }
}
