<?php

declare(strict_types=1);

namespace App\Services;

use App\Enrollment\EnrollmentDiscountCalculation;
use App\Enrollment\EnrollmentFeeCalculator;
use App\Enrollment\EnrollmentFeePolicy;
use App\Models\PaymentAllocation;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\Transaction;
use Illuminate\Http\Request;

final class EnrollmentBillingService
{
    private const string REQUEST_CACHE_KEY = '_enrollment_billing_verified_paid';

    private static ?int $registeredDispatcherId = null;

    /** @var array<string, float> */
    private array $localVerifiedPaidCache = [];

    public function __construct(private readonly EnrollmentFeeCalculator $feeCalculator = new EnrollmentFeeCalculator, private readonly EnrollmentFeePolicy $feePolicy = new EnrollmentFeePolicy) {}

    public static function flushCache(): void
    {
        if (app()->bound('request')) {
            $request = app('request');
            if ($request instanceof Request) {
                $request->attributes->remove(self::REQUEST_CACHE_KEY);
            }
        }
    }

    public function toSummaryArray(StudentTuition $tuition, float $additionalFeesTotal = 0.0): array
    {
        $totalPaid = $this->totalPaid($tuition);
        $position = $this->accountPosition($tuition, $totalPaid);

        return [
            'id' => $tuition->id,
            'total_tuition' => (float) $tuition->total_tuition,
            'total_lectures' => (float) $tuition->total_lectures,
            'total_laboratory' => (float) $tuition->total_laboratory,
            'total_miscelaneous_fees' => (float) $tuition->total_miscelaneous_fees,
            'additional_fees_total' => $additionalFeesTotal,
            'discount' => (int) $tuition->discount,
            'downpayment' => (float) $tuition->downpayment,
            'required_downpayment' => (float) $tuition->downpayment,
            'overall_tuition' => (float) $tuition->overall_tuition,
            'total_balance' => $position['balance_due'],
            ...$position,
            'total_paid' => $totalPaid,
            'status' => $this->paymentStatus($tuition, $totalPaid),
        ];
    }

    /**
     * Sum `totalPaid()` across many tuition records.
     *
     * Reports that aggregate tuition must not read the `student_tuition.paid`
     * column: `syncTuitionBalance()` only writes `total_balance` and `status`,
     * so that column goes stale as soon as a payment is made through the
     * allocation flow. Summing it understates collections and inflates the
     * outstanding balance and the collection efficiency ratio.
     *
     * Apply the same receipt and allocation precedence as `totalPaid()` to
     * every record, including accounts with legacy enrollment receipts.
     *
     * @param  iterable<int, StudentTuition>  $tuition
     */
    public function aggregatePaid(iterable $tuition): float
    {
        $records = [];

        foreach ($tuition as $record) {
            $records[] = $record;
        }

        if ($records === []) {
            return 0.0;
        }

        $this->primeVerifiedPaid($records);

        $total = 0.0;

        foreach ($records as $record) {
            $total += $this->totalPaid($record);
        }

        return round($total, 2);
    }

    /**
     * Batch-populate the per-request verified-paid memoization cache for a set of
     * tuition records so callers iterating over an entire semester pay O(1) queries
     * instead of O(N) per-tuition allocation/transaction lookups.
     *
     * @param  iterable<int, StudentTuition>  $tuitions
     */
    public function primeVerifiedPaid(iterable $tuitions): void
    {
        $pending = [];

        foreach ($tuitions as $tuition) {
            if (! $tuition instanceof StudentTuition) {
                continue;
            }

            $cacheKey = $this->verifiedPaidCacheKey($tuition);
            if ($cacheKey === null || $this->getMemoizedVerifiedPaid($cacheKey) !== null) {
                continue;
            }

            $pending[$cacheKey] = $tuition;
        }

        if ($pending === []) {
            return;
        }

        $paidStatuses = ['Paid', 'Completed', 'paid', 'completed'];

        foreach (array_chunk($pending, 500, true) as $chunk) {
            $tuitionIds = array_values(array_unique(array_map(
                static fn (StudentTuition $t): int => (int) $t->getKey(),
                $chunk,
            )));

            $tuitionIdsWithAllocations = PaymentAllocation::query()
                ->whereIn('student_tuition_id', $tuitionIds)
                ->where('target_type', 'assessment')
                ->distinct()
                ->pluck('student_tuition_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();
            $hasAllocationsLookup = array_fill_keys($tuitionIdsWithAllocations, true);

            $allocatedPaidByTuition = $tuitionIdsWithAllocations !== []
                ? PaymentAllocation::query()
                    ->whereIn('student_tuition_id', $tuitionIdsWithAllocations)
                    ->where('target_type', 'assessment')
                    ->whereHas('transaction', static fn ($query) => $query->whereIn('status', $paidStatuses))
                    ->selectRaw('student_tuition_id, SUM(amount) as total_amount')
                    ->groupBy('student_tuition_id')
                    ->pluck('total_amount', 'student_tuition_id')
                    ->all()
                : [];

            $enrollmentIds = array_values(array_unique(array_filter(array_map(
                static fn (StudentTuition $t): int => (int) ($t->enrollment_id ?? 0),
                $chunk,
            ), static fn (int $id): bool => $id > 0)));

            $studentTransactionsByEnrollment = $enrollmentIds !== []
                ? StudentTransaction::query()
                    ->whereIn('student_enrollment_id', $enrollmentIds)
                    ->whereIn('status', $paidStatuses)
                    ->with('transaction')
                    ->get()
                    ->groupBy('student_enrollment_id')
                : collect();

            $candidateTxIds = $tuitionIdsWithAllocations !== []
                ? $studentTransactionsByEnrollment
                    ->flatten(1)
                    ->pluck('transaction_id')
                    ->filter()
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->unique()
                    ->values()
                    ->all()
                : [];

            $allocatedTxLookup = $candidateTxIds !== []
                ? array_fill_keys(
                    PaymentAllocation::query()
                        ->whereIn('transaction_id', $candidateTxIds)
                        ->distinct()
                        ->pluck('transaction_id')
                        ->map(static fn (mixed $id): int => (int) $id)
                        ->all(),
                    true,
                )
                : [];

            $missingEnrollmentIds = [];
            foreach ($chunk as $tuition) {
                $tid = (int) $tuition->getKey();
                if (isset($hasAllocationsLookup[$tid])) {
                    continue;
                }
                if ($tuition->enrollment_id && ! $tuition->relationLoaded('enrollment')) {
                    $missingEnrollmentIds[] = (int) $tuition->enrollment_id;
                }
            }
            $missingEnrollmentIds = array_values(array_unique($missingEnrollmentIds));

            $enrollmentsById = $missingEnrollmentIds !== []
                ? StudentEnrollment::query()
                    ->whereIn('id', $missingEnrollmentIds)
                    ->get(['id', 'student_id', 'workflow_runtime'])
                    ->keyBy('id')
                : collect();

            /** @var array<string, list<array{cache_key: string, tuition: StudentTuition, student_id: int}>> $legacyByPeriod */
            $legacyByPeriod = [];

            foreach ($chunk as $cacheKey => $tuition) {
                $tid = (int) $tuition->getKey();
                $enrollmentId = $tuition->enrollment_id ? (int) $tuition->enrollment_id : null;

                if (isset($hasAllocationsLookup[$tid])) {
                    $allocatedPaid = (float) ($allocatedPaidByTuition[$tid] ?? 0.0);
                    $legacyPaid = 0.0;

                    if ($enrollmentId !== null) {
                        foreach ($studentTransactionsByEnrollment->get($enrollmentId, collect()) as $link) {
                            if (! $link instanceof StudentTransaction) {
                                continue;
                            }
                            $tx = $link->transaction;
                            if (! $tx instanceof Transaction || ! in_array($tx->status, $paidStatuses, true)) {
                                continue;
                            }
                            if (isset($allocatedTxLookup[(int) $link->transaction_id])) {
                                continue;
                            }
                            $legacyPaid += $this->tuitionPaymentFromSettlements($tx, $tuition);
                        }
                    }

                    $this->rememberVerifiedPaid($cacheKey, round($allocatedPaid + $legacyPaid, 2));

                    continue;
                }

                $enrollment = $tuition->relationLoaded('enrollment')
                    ? $tuition->enrollment
                    : ($enrollmentId !== null ? $enrollmentsById->get($enrollmentId) : null);

                if ($enrollment instanceof StudentEnrollment) {
                    $linkedPayments = $enrollment->relationLoaded('enrollmentTransactions')
                        ? $enrollment->enrollmentTransactions
                        : $studentTransactionsByEnrollment->get($enrollment->id, collect());

                    if ($linkedPayments->isNotEmpty()) {
                        $linkedPaid = (float) $linkedPayments->sum(fn (StudentTransaction $link): float => $link->transaction && in_array($link->transaction->status, $paidStatuses, true)
                            ? $this->tuitionPaymentFromSettlements($link->transaction, $tuition)
                            : 0.0);

                        $this->rememberVerifiedPaid($cacheKey, $linkedPaid);

                        continue;
                    }

                    if ($enrollment->workflow_runtime === StudentEnrollment::WorkflowRuntimePolicyV1) {
                        $this->rememberVerifiedPaid($cacheKey, 0.0);

                        continue;
                    }
                }

                // Legacy non-policy tuition without allocations or linked enrollment transactions:
                // batch by academic period + student_id instead of running 4 queries per student.
                $studentId = (int) ($tuition->student_id ?: ($enrollment?->student_id ?? 0));
                $schoolYear = $this->normalizeSchoolYear($tuition->school_year);
                $semester = (int) $tuition->semester;
                if ($studentId <= 0 || $schoolYear === null || ! in_array($semester, [1, 2, 3], true)) {
                    $this->rememberVerifiedPaid($cacheKey, 0.0);

                    continue;
                }

                $periodKey = "{$schoolYear}|{$semester}";
                $legacyByPeriod[$periodKey][] = [
                    'cache_key' => $cacheKey,
                    'tuition' => $tuition,
                    'student_id' => $studentId,
                ];
            }

            foreach ($legacyByPeriod as $periodKey => $items) {
                [$schoolYear, $semesterRaw] = explode('|', $periodKey, 2);
                $semester = (int) $semesterRaw;
                $studentIds = array_values(array_unique(array_column($items, 'student_id')));

                $txByStudent = Transaction::query()
                    ->join('student_transactions', 'transactions.id', '=', 'student_transactions.transaction_id')
                    ->whereIn('student_transactions.student_id', $studentIds)
                    ->whereNull('student_transactions.student_enrollment_id')
                    ->whereDoesntHave('paymentAllocations', static fn ($alloc) => $alloc->where('target_type', 'assessment'))
                    ->forAcademicPeriod($schoolYear, $semester)
                    ->whereIn('transactions.status', $paidStatuses)
                    ->select('transactions.*', 'student_transactions.student_id as pivot_student_id')
                    ->get()
                    ->groupBy('pivot_student_id');

                foreach ($items as $item) {
                    $studentTransactions = $txByStudent->get($item['student_id'], collect());
                    $paid = (float) $studentTransactions->sum(
                        fn (Transaction $transaction): float => $this->tuitionPaymentFromSettlements($transaction, $item['tuition']),
                    );
                    $this->rememberVerifiedPaid($item['cache_key'], $paid);
                }
            }
        }
    }

    public function totalPaid(StudentTuition $tuition): float
    {
        return $this->combinePaid(
            (float) ($tuition->getRawOriginal('paid') ?? 0),
            $this->verifiedPaid($tuition),
            $tuition->getRawOriginal('paid_transaction_baseline') === null
                ? null
                : (float) $tuition->getRawOriginal('paid_transaction_baseline'),
        );
    }

    public function verifiedPaid(StudentTuition $tuition): float
    {
        $cacheKey = $this->verifiedPaidCacheKey($tuition);

        if ($cacheKey !== null) {
            $cached = $this->getMemoizedVerifiedPaid($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        $verifiedPaid = $this->computeVerifiedPaid($tuition);

        if ($cacheKey !== null) {
            $this->rememberVerifiedPaid($cacheKey, $verifiedPaid);
        }

        return $verifiedPaid;
    }

    public function signedBalance(StudentTuition $tuition, ?float $totalPaid = null): float
    {
        return round((float) $tuition->overall_tuition - ($totalPaid ?? $this->totalPaid($tuition)), 2);
    }

    /** @return array{signed_balance: float, balance_due: float, credit: float} */
    public function accountPosition(StudentTuition $tuition, ?float $totalPaid = null): array
    {
        $signed = $this->signedBalance($tuition, $totalPaid);

        return [
            'signed_balance' => $signed,
            'balance_due' => max(0, $signed),
            'credit' => max(0, -$signed),
        ];
    }

    public function balanceDue(StudentTuition $tuition, ?float $totalPaid = null): float
    {
        return $this->accountPosition($tuition, $totalPaid)['balance_due'];
    }

    public function paymentStatus(StudentTuition $tuition, ?float $totalPaid = null): string
    {
        $paid = $totalPaid ?? $this->totalPaid($tuition);
        $balanceDue = $this->balanceDue($tuition, $paid);

        if ($balanceDue <= 0.0) {
            return 'Paid';
        }

        return $paid > 0.0 ? 'Downpayment' : 'Pending';
    }

    public function syncTuitionBalance(StudentTuition $tuition, ?float $requiredDownpayment = null): StudentTuition
    {
        $this->forgetMemoizedPaid($tuition);

        $totalPaid = $this->totalPaid($tuition);

        $tuition->forceFill([
            'total_balance' => $this->balanceDue($tuition, $totalPaid),
            'status' => $this->paymentStatus($tuition, $totalPaid),
        ]);

        if ($requiredDownpayment !== null) {
            $tuition->downpayment = $requiredDownpayment;
        }

        if ($tuition->isDirty()) {
            $tuition->save();
        }

        $refreshed = $tuition->refresh();
        $this->forgetMemoizedPaid($refreshed);

        return $refreshed;
    }

    public function recalculateEnrollmentTuition(StudentEnrollment $enrollment): ?StudentTuition
    {
        $existingTuition = StudentTuition::query()
            ->where('enrollment_id', $enrollment->id)
            ->first();

        if (! $existingTuition instanceof StudentTuition) {
            return null;
        }

        $enrollment->loadMissing(['subjectsEnrolled.subject.course', 'additionalFees', 'course']);
        $configuration = $this->feePolicy->forEnrollment($enrollment);
        $totalLecture = 0.0;
        $totalLaboratory = 0.0;
        $totalModularFee = 0.0;
        foreach ($enrollment->subjectsEnrolled as $subjectEnrollment) {
            if ($subjectEnrollment->exclude_from_tuition || ! $subjectEnrollment->subject) {
                continue;
            }
            $fees = $this->feeCalculator->subject($subjectEnrollment->subject->toArray(), $configuration, (bool) $subjectEnrollment->is_modular, $subjectEnrollment->toArray());
            $totalLecture += $fees['lecture_fee'];
            $totalLaboratory += $fees['laboratory_fee'];
            $totalModularFee += $fees['modular_fee'];
        }

        $discount = (int) $existingTuition->discount;
        $discounted = (new EnrollmentDiscountCalculation)->calculate($totalLecture, $totalLaboratory, $discount, (string) ($configuration['discount_scope'] ?? 'lecture_only'));
        $discountedLecture = $discounted['lecture'];
        $totalLaboratory = $discounted['laboratory'];
        $totalTuition = $discountedLecture + $totalLaboratory + $totalModularFee;
        $miscellaneous = (float) $existingTuition->total_miscelaneous_fees;
        $additionalFeesTotal = (float) $enrollment->additionalFees->sum('amount');
        $overallTotal = $totalTuition + $miscellaneous + $additionalFeesTotal;

        $existingTuition->forceFill([
            'total_tuition' => $totalTuition,
            'total_lectures' => $discountedLecture,
            'total_laboratory' => $totalLaboratory,
            'overall_tuition' => $overallTotal,
        ])->save();

        return $this->syncTuitionBalance($existingTuition, (float) $existingTuition->downpayment);
    }

    private function computeVerifiedPaid(StudentTuition $tuition): float
    {
        $hasAllocations = PaymentAllocation::query()
            ->where('student_tuition_id', $tuition->id)
            ->where('target_type', 'assessment')
            ->exists();

        if ($hasAllocations) {
            $allocatedPaid = PaymentAllocation::query()
                ->where('student_tuition_id', $tuition->id)
                ->where('target_type', 'assessment')
                ->whereHas('transaction', fn ($query) => $query->whereIn('status', ['Paid', 'Completed', 'paid', 'completed']))
                ->sum('amount');

            $legacyPaid = $tuition->enrollment_id
                ? StudentTransaction::query()
                    ->where('student_enrollment_id', $tuition->enrollment_id)
                    ->whereIn('status', ['Paid', 'Completed', 'paid', 'completed'])
                    ->whereHas('transaction', fn ($query) => $query->whereIn('status', ['Paid', 'Completed', 'paid', 'completed']))
                    ->whereNotIn('transaction_id', PaymentAllocation::query()->select('transaction_id'))
                    ->with('transaction')
                    ->get()
                    ->sum(fn (StudentTransaction $link): float => $this->tuitionPaymentFromSettlements($link->transaction, $tuition))
                : 0.0;

            return round((float) $allocatedPaid + $legacyPaid, 2);
        }

        $enrollment = $tuition->relationLoaded('enrollment')
            ? $tuition->enrollment
            : $tuition->enrollment()->first();
        if ($enrollment instanceof StudentEnrollment) {
            $linkedPayments = $enrollment->relationLoaded('enrollmentTransactions')
                ? $enrollment->enrollmentTransactions
                : StudentTransaction::query()
                    ->where('student_enrollment_id', $enrollment->id)
                    ->whereIn('status', ['Paid', 'Completed', 'paid', 'completed'])
                    ->with('transaction')->get();
            if ($linkedPayments->isNotEmpty()) {
                // The linked legacy receipts are evidence only when not allocated to a specific charge.
                $allocatedIds = PaymentAllocation::query()
                    ->whereIn('transaction_id', $linkedPayments->pluck('transaction_id'))
                    ->where('target_type', 'assessment')
                    ->distinct()
                    ->pluck('transaction_id');
                $legacyPayments = $linkedPayments->whereNotIn('transaction_id', $allocatedIds);
                $linkedPaid = $legacyPayments->sum(fn (StudentTransaction $link): float => $link->transaction && in_array($link->transaction->status, ['Paid', 'Completed', 'paid', 'completed'], true)
                        ? $this->tuitionPaymentFromSettlements($link->transaction, $tuition)
                        : 0.0
                );

                return (float) $linkedPaid;
            }
            if ($enrollment->workflow_runtime === StudentEnrollment::WorkflowRuntimePolicyV1) {
                return 0.0;
            }
        }

        $student = $this->resolveStudent($tuition);
        if (! $student instanceof Student) {
            return 0.0;
        }

        $schoolYear = $this->normalizeSchoolYear($tuition->school_year);
        if ($schoolYear === null) {
            return 0.0;
        }

        $semester = (int) $tuition->semester;
        if (! in_array($semester, [1, 2, 3], true)) {
            return 0.0;
        }

        $transactionPaid = (float) $student->Transaction()
            ->forAcademicPeriod($schoolYear, $semester)
            // Date inference must not credit a receipt allocated to a different assessment.
            ->whereDoesntHave('paymentAllocations', fn ($query) => $query->where('target_type', 'assessment'))
            ->whereIn('transactions.status', ['Paid', 'Completed', 'paid', 'completed'])
            ->get()
            ->sum(fn (Transaction $transaction): float => $this->tuitionPaymentFromSettlements($transaction, $tuition));

        return $transactionPaid;
    }

    /**
     * Combine the opening column with verified payments.
     *
     * The baseline is the verified total already folded into `paid` when the
     * record was migrated, so only payments above it are added; without a
     * baseline the column is simply the floor.
     */
    private function combinePaid(float $openingPaid, float $verifiedPaid, ?float $verifiedBaseline): float
    {
        if ($verifiedBaseline !== null) {
            return round(
                max($openingPaid, $verifiedBaseline) + max(0, $verifiedPaid - $verifiedBaseline),
                2,
            );
        }

        return max($openingPaid, $verifiedPaid);
    }

    private function tuitionPaymentFromSettlements(Transaction $transaction, ?StudentTuition $tuition = null): float
    {
        $settlements = $transaction->settlements;

        if (is_string($settlements)) {
            $settlements = json_decode($settlements, true);
        }

        if (! is_array($settlements)) {
            return 0.0;
        }

        $paid = (float) ($settlements['tuition_fee'] ?? 0);

        if ($tuition instanceof StudentTuition) {
            $enrollment = $tuition->relationLoaded('enrollment')
                ? $tuition->enrollment
                : $tuition->enrollment()->first();

            if ($enrollment instanceof StudentEnrollment) {
                $additionalFees = $enrollment->relationLoaded('additionalFees')
                    ? $enrollment->additionalFees
                    : $enrollment->additionalFees()->get();

                $isAdditionalFeePayment = $additionalFees->contains(function ($fee) use ($transaction): bool {
                    return (! empty($fee->transaction_number) && $fee->transaction_number === $transaction->invoicenumber)
                        || $transaction->description === "Payment for {$fee->fee_name}";
                });

                if ($isAdditionalFeePayment) {
                    $paid += (float) ($settlements['others'] ?? 0);
                }
            }
        }

        return $paid;
    }

    private function resolveStudent(StudentTuition $tuition): ?Student
    {
        if ($tuition->relationLoaded('student') && $tuition->student instanceof Student) {
            return $tuition->student;
        }

        if ($tuition->student_id) {
            $student = Student::query()->find($tuition->student_id);
            if ($student instanceof Student) {
                return $student;
            }
        }

        if ($tuition->relationLoaded('enrollment') && $tuition->enrollment?->student instanceof Student) {
            return $tuition->enrollment->student;
        }

        return $tuition->enrollment?->student;
    }

    private function normalizeSchoolYear(mixed $schoolYear): ?string
    {
        if (! is_string($schoolYear) || $schoolYear === '') {
            return null;
        }

        $normalized = str_replace(' ', '', $schoolYear);

        if (preg_match('/^(\d{4})-(\d{4})$/', $normalized) !== 1) {
            return null;
        }

        return $normalized;
    }

    private function verifiedPaidCacheKey(StudentTuition $tuition): ?string
    {
        $id = $tuition->getKey();
        if ($id === null) {
            return null;
        }

        $updatedAt = $tuition->getRawOriginal('updated_at');

        return implode('|', [
            (string) $id,
            (string) ($updatedAt ?? ''),
            (string) ($tuition->enrollment_id ?? ''),
            (string) ($tuition->student_id ?? ''),
            (string) ($tuition->school_year ?? ''),
            (string) ($tuition->semester ?? ''),
        ]);
    }

    private function getMemoizedVerifiedPaid(string $cacheKey): ?float
    {
        if (app()->bound('request')) {
            $request = app('request');
            if ($request instanceof Request) {
                $cache = $request->attributes->get(self::REQUEST_CACHE_KEY);
                if (is_array($cache) && array_key_exists($cacheKey, $cache)) {
                    return (float) $cache[$cacheKey];
                }

                return null;
            }
        }

        return array_key_exists($cacheKey, $this->localVerifiedPaidCache)
            ? $this->localVerifiedPaidCache[$cacheKey]
            : null;
    }

    private function rememberVerifiedPaid(string $cacheKey, float $amount): void
    {
        $this->ensureCacheInvalidationListenersRegistered();

        if (app()->bound('request')) {
            $request = app('request');
            if ($request instanceof Request) {
                $cache = $request->attributes->get(self::REQUEST_CACHE_KEY);
                $cache = is_array($cache) ? $cache : [];
                $cache[$cacheKey] = $amount;
                $request->attributes->set(self::REQUEST_CACHE_KEY, $cache);

                return;
            }
        }

        $this->localVerifiedPaidCache[$cacheKey] = $amount;
    }

    private function forgetMemoizedPaid(StudentTuition $tuition): void
    {
        $idPrefix = $tuition->getKey() !== null ? $tuition->getKey().'|' : null;

        if ($idPrefix === null) {
            self::flushCache();
            $this->localVerifiedPaidCache = [];

            return;
        }

        if (app()->bound('request')) {
            $request = app('request');
            if ($request instanceof Request) {
                $cache = $request->attributes->get(self::REQUEST_CACHE_KEY);
                if (is_array($cache)) {
                    foreach (array_keys($cache) as $key) {
                        if (str_starts_with((string) $key, $idPrefix)) {
                            unset($cache[$key]);
                        }
                    }
                    $request->attributes->set(self::REQUEST_CACHE_KEY, $cache);
                }
            }
        }

        foreach (array_keys($this->localVerifiedPaidCache) as $key) {
            if (str_starts_with($key, $idPrefix)) {
                unset($this->localVerifiedPaidCache[$key]);
            }
        }
    }

    private function ensureCacheInvalidationListenersRegistered(): void
    {
        $dispatcher = StudentTuition::getEventDispatcher();

        if ($dispatcher === null) {
            return;
        }

        $dispatcherId = spl_object_id($dispatcher);

        if (self::$registeredDispatcherId === $dispatcherId) {
            return;
        }

        self::$registeredDispatcherId = $dispatcherId;

        $flush = static function (): void {
            self::flushCache();
        };

        foreach ([PaymentAllocation::class, StudentTransaction::class, Transaction::class, StudentTuition::class] as $modelClass) {
            $modelClass::saved($flush);
            $modelClass::deleted($flush);

            if (method_exists($modelClass, 'restored')) {
                $modelClass::restored($flush);
            }

            if (method_exists($modelClass, 'forceDeleted')) {
                $modelClass::forceDeleted($flush);
            }
        }
    }
}
