<?php

declare(strict_types=1);

namespace App\Services;

use App\Finance\FinancePaymentChargeCatalog;
use App\Models\AdminTransaction;
use App\Models\FinancialDocumentIssuance;
use App\Models\PaymentAllocation;
use App\Models\Student;
use App\Models\StudentTransaction;
use App\Models\StudentTuitionUpdateRequest;
use App\Models\Transaction;
use BackedEnum;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Resolves where each financial transaction came from (origin/channel, cashier, student/program,
 * and itemized charge allocations) for both newly tagged transactions and historical rows.
 */
final class TransactionOriginResolver
{
    public const string OriginCashierWeb = 'cashier_web';

    public const string OriginMobileAdmin = 'mobile_admin';

    public const string OriginEnrollment = 'enrollment';

    public const string OriginTuitionRequest = 'tuition_request';

    public const string OriginCampusStore = 'campus_store';

    public const string OriginBatchImport = 'batch_import';

    public const string OriginSystem = 'system';

    /**
     * @var array<string, array{label: string, channel: string}>
     */
    private const array ORIGIN_META = [
        self::OriginCashierWeb => ['label' => 'Cashier Desk', 'channel' => 'web'],
        self::OriginMobileAdmin => ['label' => 'Mobile Cashier', 'channel' => 'mobile'],
        self::OriginEnrollment => ['label' => 'Enrollment Counter', 'channel' => 'enrollment'],
        self::OriginTuitionRequest => ['label' => 'Tuition Request', 'channel' => 'student_portal'],
        self::OriginCampusStore => ['label' => 'Campus Store', 'channel' => 'pos'],
        self::OriginBatchImport => ['label' => 'Batch Import', 'channel' => 'batch'],
        self::OriginSystem => ['label' => 'Direct / System', 'channel' => 'system'],
    ];

    /**
     * @return list<array{key: string, label: string, channel: string}>
     */
    public static function originCatalog(): array
    {
        $catalog = [];
        foreach (self::ORIGIN_META as $key => $meta) {
            $catalog[] = [
                'key' => $key,
                'label' => $meta['label'],
                'channel' => $meta['channel'],
            ];
        }

        return $catalog;
    }

    /**
     * Resolve origin metadata for a single transaction without issuing extra queries
     * when relations are already eager-loaded.
     *
     * @return array{key: string, label: string, channel: string, detail: string, reference_id: string|null}
     */
    public function resolveOrigin(
        Transaction $transaction,
        ?StudentTuitionUpdateRequest $linkedTuitionRequest = null,
    ): array {
        $studentTx = $transaction->relationLoaded('studentTransactions')
            ? $transaction->studentTransactions->first()
            : $transaction->studentTransactions()->first();
        $adminTx = $transaction->relationLoaded('adminTransactions')
            ? $transaction->adminTransactions->first()
            : $transaction->adminTransactions()->first();
        $allocations = $transaction->relationLoaded('paymentAllocations')
            ? $transaction->paymentAllocations
            : collect();

        if ($linkedTuitionRequest === null && $transaction->relationLoaded('tuitionUpdateRequests')) {
            $linkedTuitionRequest = $transaction->tuitionUpdateRequests->first();
        }

        $explicitType = mb_strtolower(mb_trim((string) ($transaction->transaction_type ?? '')));
        $description = mb_trim((string) ($transaction->description ?? ''));
        $descriptionLower = mb_strtolower($description);
        $adminDesc = mb_trim((string) ($adminTx?->description ?? ''));
        $adminDescLower = mb_strtolower($adminDesc);
        $cashierName = $transaction->user?->name;

        $isPureInventory = $allocations->isNotEmpty()
            && $allocations->every(static fn (PaymentAllocation $a): bool => $a->target_type === 'inventory' || $a->charge_category === 'item');

        // 1. Explicit transaction_type stamped at creation time
        if ($explicitType !== '' && isset(self::ORIGIN_META[$explicitType])) {
            $key = $explicitType;
        } elseif ($linkedTuitionRequest instanceof StudentTuitionUpdateRequest || str_starts_with($descriptionLower, 'tuition request #')) {
            // 2. Resolved student tuition update request
            $key = self::OriginTuitionRequest;
        } elseif (
            str_contains($adminDescLower, 'enrollment')
            || str_starts_with($descriptionLower, 'enrollment ')
            || str_starts_with($descriptionLower, 'downpayment for student tuition')
            || ($studentTx instanceof StudentTransaction && $studentTx->student_enrollment_id !== null && $adminDescLower !== 'cashier payment' && $allocations->isEmpty())
        ) {
            // 3. Enrollment workflow payment verification
            $key = self::OriginEnrollment;
        } elseif (str_contains($descriptionLower, 'mobile admin') || str_contains($descriptionLower, 'mobile cashier')) {
            // 4. Mobile Admin Quick Cashier
            $key = self::OriginMobileAdmin;
        } elseif ($isPureInventory) {
            // 5. Campus Store / Inventory POS sale
            $key = self::OriginCampusStore;
        } elseif (
            $adminDescLower === 'cashier payment'
            && $studentTx instanceof StudentTransaction
            && is_string($studentTx->idempotency_key)
            && mb_strlen($studentTx->idempotency_key) === 64
        ) {
            // 6. Batch cashier spreadsheet import (uses sha256 batch idempotency key)
            $key = self::OriginBatchImport;
        } elseif ($adminDescLower === 'cashier payment' || $transaction->user_id !== null) {
            // 7. Standard Web Cashier Desk
            $key = self::OriginCashierWeb;
        } else {
            // 8. Legacy or system-generated direct transaction
            $key = self::OriginSystem;
        }

        $meta = self::ORIGIN_META[$key];
        $referenceId = null;

        if ($key === self::OriginTuitionRequest) {
            if ($linkedTuitionRequest instanceof StudentTuitionUpdateRequest) {
                $referenceId = (string) $linkedTuitionRequest->id;
            } elseif (preg_match('/tuition request #(\d+)/i', $description, $matches) === 1) {
                $referenceId = $matches[1];
            }
        } elseif ($key === self::OriginEnrollment && $studentTx?->student_enrollment_id !== null) {
            $referenceId = (string) $studentTx->student_enrollment_id;
        }

        $detail = match ($key) {
            self::OriginTuitionRequest => $referenceId !== null
                ? "Verified from Student Tuition Request #{$referenceId}"
                : 'Approved from student tuition receipt request',
            self::OriginEnrollment => $adminDesc !== ''
                ? $adminDesc
                : 'Recorded during student enrollment verification',
            self::OriginMobileAdmin => $cashierName !== null
                ? "Recorded via Mobile Admin by {$cashierName}"
                : 'Recorded via Mobile Admin Quick Cashier',
            self::OriginCampusStore => $allocations->count() > 1
                ? "Campus Store POS · {$allocations->count()} items"
                : 'Campus Store / Inventory sale',
            self::OriginBatchImport => $cashierName !== null
                ? "Batch cashier upload by {$cashierName}"
                : 'Batch cashier spreadsheet import',
            self::OriginCashierWeb => $cashierName !== null
                ? "Web Cashier Desk · {$cashierName}"
                : 'Web Cashier Desk',
            default => $adminDesc !== '' ? $adminDesc : 'Direct system ledger entry',
        };

        return [
            'key' => $key,
            'label' => $meta['label'],
            'channel' => $meta['channel'],
            'detail' => $detail,
            'reference_id' => $referenceId,
        ];
    }

    /**
     * Extract structured charge line items from payment_allocations (preferred)
     * or fall back to the transaction's settlements JSON column.
     *
     * @return list<array{key: string, label: string, target_type: string, amount: float, notes: string}>
     */
    public function resolveChargeItems(Transaction $transaction): array
    {
        $items = [];

        if ($transaction->relationLoaded('paymentAllocations') && $transaction->paymentAllocations->isNotEmpty()) {
            foreach ($transaction->paymentAllocations as $allocation) {
                $amount = round((float) $allocation->amount, 2);
                if ($amount <= 0.0) {
                    continue;
                }
                $rawCategory = (string) ($allocation->charge_category ?: 'tuition');
                $targetType = (string) ($allocation->target_type ?: 'assessment');
                $key = match (true) {
                    $targetType === 'inventory' || $rawCategory === 'item' => 'inventory',
                    $rawCategory === 'tuition' => 'tuition_fee',
                    default => $rawCategory,
                };

                $items[] = [
                    'key' => $key,
                    'label' => $this->categoryLabel($key),
                    'target_type' => $targetType,
                    'amount' => $amount,
                    'notes' => mb_trim((string) ($allocation->notes ?? '')),
                ];
            }

            if ($items !== []) {
                return $items;
            }
        }

        $settlements = $transaction->settlements;
        if (is_string($settlements)) {
            $settlements = json_decode($settlements, true);
        }

        if (is_array($settlements)) {
            foreach ($settlements as $feeKey => $value) {
                $amount = round((float) $value, 2);
                if ($amount <= 0.0) {
                    continue;
                }
                $normalizedKey = (string) $feeKey;
                $items[] = [
                    'key' => $normalizedKey,
                    'label' => $this->categoryLabel($normalizedKey),
                    'target_type' => $normalizedKey === 'tuition_fee' ? 'assessment' : 'fee',
                    'amount' => $amount,
                    'notes' => '',
                ];
            }
        }

        if ($items === []) {
            $fallbackAmount = $this->resolveAmount($transaction);
            if ($fallbackAmount > 0.0) {
                $items[] = [
                    'key' => 'tuition_fee',
                    'label' => 'Tuition Fee',
                    'target_type' => 'assessment',
                    'amount' => $fallbackAmount,
                    'notes' => '',
                ];
            }
        }

        return $items;
    }

    public function resolveAmount(Transaction $transaction): float
    {
        $rawTotal = round((float) $transaction->raw_total_amount, 2);
        if ($rawTotal > 0.0) {
            return $rawTotal;
        }

        $studentTx = $transaction->relationLoaded('studentTransactions')
            ? $transaction->studentTransactions->first()
            : $transaction->studentTransactions()->first();

        if ($studentTx instanceof StudentTransaction && (float) $studentTx->amount > 0.0) {
            return round((float) $studentTx->amount, 2);
        }

        $adminTx = $transaction->relationLoaded('adminTransactions')
            ? $transaction->adminTransactions->first()
            : $transaction->adminTransactions()->first();

        return $adminTx instanceof AdminTransaction ? round((float) $adminTx->amount, 2) : 0.0;
    }

    public function categoryLabel(string $key): string
    {
        return match ($key) {
            'tuition_fee', 'tuition' => 'Tuition Fee',
            'inventory', 'item' => 'Campus Store',
            default => FinancePaymentChargeCatalog::labelFor($key) ?? Str::headline($key),
        };
    }

    public function normalizePaymentMethod(mixed $raw): string
    {
        if ($raw instanceof BackedEnum) {
            return (string) $raw->value;
        }
        $trimmed = mb_trim((string) ($raw ?? ''));

        return $trimmed !== '' ? $trimmed : 'Cash';
    }

    /**
     * Serialize a Transaction into a rich mobile API summary row.
     *
     * @return array<string, mixed>
     */
    public function serializeRow(
        Transaction $transaction,
        ?StudentTuitionUpdateRequest $linkedTuitionRequest = null,
    ): array {
        $studentTx = $transaction->relationLoaded('studentTransactions')
            ? $transaction->studentTransactions->first()
            : null;
        $student = $studentTx?->student;
        $enrollment = $studentTx?->enrollment;
        $origin = $this->resolveOrigin($transaction, $linkedTuitionRequest);
        $chargeItems = $this->resolveChargeItems($transaction);
        $amount = $this->resolveAmount($transaction);
        $method = $this->normalizePaymentMethod($transaction->payment_method);

        $dominant = collect($chargeItems)->sortByDesc('amount')->first();
        $primaryCategory = is_array($dominant) ? (string) $dominant['key'] : 'tuition_fee';
        $primaryCategoryLabel = is_array($dominant) ? (string) $dominant['label'] : 'Tuition Fee';

        $txDate = $transaction->transaction_date ?? $transaction->created_at ?? Carbon::now();
        $receiptIssuance = $transaction->relationLoaded('financialDocuments')
            ? $transaction->financialDocuments->first()
            : null;

        $academicPeriod = '';
        if ($enrollment !== null && filled($enrollment->school_year)) {
            $academicPeriod = "{$enrollment->school_year} · Sem ".(int) ($enrollment->semester ?? 1);
        } else {
            $period = $transaction->academic_period;
            if (is_array($period) && ! empty($period['school_year'])) {
                $academicPeriod = "{$period['school_year']} · Sem ".(int) ($period['semester'] ?? 1);
            }
        }

        $programCode = (string) ($student?->Course?->code ?? '');
        $programTitle = (string) ($student?->Course?->title ?? $programCode);
        $yearInt = (int) ($student?->academic_year ?? 0);
        $yearLabel = match ($yearInt) {
            1 => '1st Year',
            2 => '2nd Year',
            3 => '3rd Year',
            4 => '4th Year',
            5 => '5th Year',
            11 => 'Grade 11',
            12 => 'Grade 12',
            default => $yearInt > 0 ? "Year {$yearInt}" : '',
        };

        $statusRaw = (string) ($studentTx?->status ?: $transaction->status ?: 'Paid');
        $statusLabel = Str::headline($statusRaw);

        return [
            'id' => (string) $transaction->id,
            'student_transaction_id' => $studentTx ? (string) $studentTx->id : '',
            'transaction_number' => (string) ($transaction->transaction_number ?: 'TX-'.$transaction->id),
            'receipt_number' => (string) ($transaction->invoicenumber ?: $transaction->transaction_number ?: 'OR-'.$transaction->id),
            'reference_number' => (string) ($transaction->invoicenumber ?? ''),
            'student_db_id' => $student instanceof Student ? (string) $student->id : '',
            'student_id' => (string) ($student?->student_id ?? ($studentTx ? (string) $studentTx->student_id : '—')),
            'student_name' => (string) ($student?->full_name ?? 'Walk-in / Unlinked'),
            'student_program' => $programCode !== '' ? $programCode : 'General',
            'student_program_title' => $programTitle !== '' ? $programTitle : ($programCode !== '' ? $programCode : 'General'),
            'student_year_level' => $yearLabel,
            'amount' => $amount,
            'payment_method' => $method,
            'status' => $statusLabel,
            'status_key' => mb_strtolower($statusRaw),
            'origin_key' => $origin['key'],
            'origin_label' => $origin['label'],
            'origin_channel' => $origin['channel'],
            'origin_detail' => $origin['detail'],
            'origin_reference_id' => $origin['reference_id'],
            'cashier_name' => (string) ($transaction->user?->name ?? 'System'),
            'cashier_role' => (string) ($transaction->user?->role?->getLabel() ?? ($transaction->user ? 'Staff' : 'Automated')),
            'primary_category' => $primaryCategory,
            'primary_category_label' => $primaryCategoryLabel,
            'description' => mb_trim((string) ($transaction->description ?? '')),
            'charge_items' => $chargeItems,
            'academic_period' => $academicPeriod,
            'receipt_email_status' => (string) ($receiptIssuance instanceof FinancialDocumentIssuance
                ? $receiptIssuance->status->value
                : ($transaction->receipt_email_status ?? '')),
            'official_document_number' => $receiptIssuance instanceof FinancialDocumentIssuance
                ? (string) $receiptIssuance->document_number
                : '',
            'paid_at' => $txDate->format('M j, Y · g:i A'),
            'paid_at_iso' => $txDate->toIso8601String(),
            'relative_time' => $txDate->diffForHumans(),
        ];
    }
}
