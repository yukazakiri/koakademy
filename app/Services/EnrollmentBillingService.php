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

        $total = 0.0;

        foreach ($records as $record) {
            $total += $this->totalPaid($record);
        }

        return round($total, 2);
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
        if (! in_array($semester, [1, 2], true)) {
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
