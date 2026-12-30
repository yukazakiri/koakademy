<?php

declare(strict_types=1);

namespace App\Enrollment;

use App\Data\Enrollment\ActionResult;
use App\Data\Enrollment\EnrollmentContext;
use App\Enums\PaymentMethod;
use App\Models\AdminTransaction;
use App\Models\PaymentAllocation;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Services\EnrollmentBillingService;
use App\Services\FinancialDocumentService;
use App\Services\PaymentMethodSettingsService;

final readonly class EnrollmentPaymentService
{
    public function __construct(
        private EnrollmentBillingService $billing,
        private FinancialDocumentService $financialDocuments,
        private EnrollmentMinimumPayment $minimumPayments,
    ) {}

    /** @param array<string, mixed> $configuration */
    public function record(
        EnrollmentContext $context,
        array $configuration,
        string $idempotencyKey,
    ): ActionResult {
        $enrollment = $context->enrollment;
        if (! $enrollment instanceof StudentEnrollment || ! $enrollment->exists) {
            return ActionResult::failure('Payment verification requires a persisted enrollment.');
        }

        $payload = is_array($configuration['runtime_payload'] ?? null)
            ? $configuration['runtime_payload']
            : [];
        $billing = $context->pinnedPolicyConfiguration['billing'] ?? [];
        $receiptMode = (string) ($configuration['receipt_mode'] ?? data_get($billing, 'configuration.receipt_mode', 'required'));
        if (! in_array($receiptMode, ['required', 'optional', 'none'], true)) {
            return ActionResult::failure('Receipt mode must be required, optional, or none.');
        }

        $withoutReceipt = (bool) ($payload['without_receipt'] ?? false);
        $reason = mb_trim((string) ($payload['reason'] ?? ''));
        $allowNoReceipt = $receiptMode === 'none' || (bool) ($configuration['allow_no_receipt'] ?? false);
        if ($withoutReceipt && ! $allowNoReceipt) {
            return ActionResult::failure('This policy does not authorize payment verification without a receipt.');
        }
        if (($withoutReceipt || $receiptMode === 'none') && $reason === '') {
            return ActionResult::failure('A reason is required for payment verification without a receipt.');
        }

        $minimumConfiguration = data_get($billing, 'configuration.minimum_payment', [
            'type' => data_get($billing, 'configuration.minimum_payment_type', 'none'),
            'value' => data_get($billing, 'configuration.minimum_payment_value', 0),
        ]);
        $recordTransaction = (bool) ($configuration['record_transaction'] ?? ($receiptMode !== 'none' && ! $withoutReceipt));
        if (! $recordTransaction) {
            $gate = $this->minimumPayments->evaluate($enrollment, $minimumConfiguration);
            if (! $gate->passed) {
                return ActionResult::failure($gate->message);
            }

            return ActionResult::success([
                'verified' => 'payment',
                'receipt_mode' => $receiptMode,
                'recorded_transaction' => false,
                'reason' => $reason,
            ]);
        }

        if (! $context->actor) {
            return ActionResult::failure('A verified actor is required to record an enrollment payment.');
        }

        $invoice = $payload['invoicenumber'] ?? null;
        if ($invoice !== null && ! is_string($invoice) && ! is_int($invoice)) {
            return ActionResult::failure('Invoice number must be text.');
        }
        $invoiceNumber = mb_trim((string) $invoice);
        if ($receiptMode === 'required' && $invoiceNumber === '') {
            return ActionResult::failure('Invoice number is required.');
        }

        $methodSettings = app(PaymentMethodSettingsService::class);
        $validMethods = $methodSettings->enabledValues();
        $paymentMethod = $methodSettings->resolveEnabledValue((string) ($payload['payment_method'] ?? ($validMethods[0] ?? PaymentMethod::Cash->value)));
        if ($paymentMethod === null) {
            return ActionResult::failure('The selected payment method is not supported.');
        }
        $allowedMethods = is_array($billing['allowed_payment_methods'] ?? null)
            ? $billing['allowed_payment_methods']
            : [];
        if ($allowedMethods !== [] && ! in_array($paymentMethod, $allowedMethods, true)) {
            return ActionResult::failure('The selected payment method is not allowed by this enrollment policy.');
        }

        $settlements = is_array($payload['settlements'] ?? null) ? $payload['settlements'] : [];
        foreach ($settlements as $amount) {
            if (! is_numeric($amount) || ! is_finite((float) $amount) || (float) $amount < 0) {
                return ActionResult::failure('Settlement amounts must be finite non-negative numbers.');
            }
        }
        $existingPayment = $enrollment->enrollmentTransactions()->where('idempotency_key', $idempotencyKey)->exists();
        if (! $existingPayment && ($referenceError = $methodSettings->referenceError($paymentMethod, $invoice)) !== null) {
            return ActionResult::failure($referenceError);
        }
        $gate = $this->minimumPayments->evaluate($enrollment, $minimumConfiguration,
            $existingPayment ? 0.0 : (float) ($settlements['tuition_fee'] ?? 0));
        if (! $gate->passed) {
            return ActionResult::failure($gate->message);
        }

        $separateFees = $enrollment->additionalFees()
            ->where('is_separate_transaction', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $separateInvoiceNumbers = [];
        foreach ($separateFees as $fee) {
            $field = "separate_fee_{$fee->id}_transaction";
            $value = $payload[$field] ?? null;
            if ($value !== null && ! is_string($value) && ! is_int($value)) {
                return ActionResult::failure("Transaction number for {$fee->fee_name} must be text.");
            }

            $separateInvoiceNumbers[$fee->id] = mb_trim((string) $value);
            if ($receiptMode === 'required' && $separateInvoiceNumbers[$fee->id] === '') {
                return ActionResult::failure("Transaction number is required for {$fee->fee_name}.");
            }

            $feeIdempotencyKey = hash('sha256', "{$idempotencyKey}:additional-fee:{$fee->id}");
            $existingFeePayment = $enrollment->enrollmentTransactions()->where('idempotency_key', $feeIdempotencyKey)->exists();
            if (! $existingFeePayment && ($referenceError = $methodSettings->referenceError($paymentMethod, $value)) !== null) {
                return ActionResult::failure("{$fee->fee_name}: {$referenceError}");
            }
        }

        $separateTransactions = [];
        foreach ($separateFees as $fee) {
            $feeIdempotencyKey = hash('sha256', "{$idempotencyKey}:additional-fee:{$fee->id}");
            $invoiceNumberForFee = $separateInvoiceNumbers[$fee->id];
            $link = StudentTransaction::query()
                ->where('student_enrollment_id', $enrollment->id)
                ->where('idempotency_key', $feeIdempotencyKey)
                ->with('transaction')
                ->first();
            $alreadyExists = $link instanceof StudentTransaction;
            if (! $link instanceof StudentTransaction) {
                $link = $this->createLinkedTransaction(
                    enrollment: $enrollment,
                    actor: $context->actor,
                    description: "Payment for {$fee->fee_name}",
                    adminDescription: 'Enrollment additional fee payment',
                    paymentMethod: $paymentMethod,
                    settlements: ['others' => (float) $fee->amount],
                    invoiceNumber: $invoiceNumberForFee,
                    signature: $payload['signature'] ?? null,
                    idempotencyKey: $feeIdempotencyKey,
                );
            }

            $persistedInvoiceNumber = is_string($link->transaction->invoicenumber)
                ? $link->transaction->invoicenumber
                : null;
            if ($fee->transaction_number !== $persistedInvoiceNumber) {
                $fee->update(['transaction_number' => $persistedInvoiceNumber]);
            }
            $separateTransactions[] = [
                'additional_fee_id' => $fee->id,
                'student_transaction_id' => $link->id,
                'transaction_id' => $link->transaction_id,
                'invoice_number' => $persistedInvoiceNumber,
                'already_exists' => $alreadyExists,
            ];
        }

        $studentTransaction = StudentTransaction::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        $alreadyExists = $studentTransaction instanceof StudentTransaction;
        if (! $studentTransaction instanceof StudentTransaction) {
            $studentTransaction = $this->createLinkedTransaction(
                enrollment: $enrollment,
                actor: $context->actor,
                description: (string) ($configuration['description'] ?? 'Enrollment tuition payment'),
                adminDescription: 'Enrollment tuition payment',
                paymentMethod: $paymentMethod,
                settlements: $settlements,
                invoiceNumber: $invoiceNumber,
                signature: $payload['signature'] ?? null,
                idempotencyKey: $idempotencyKey,
            );
        }

        if ($enrollment->studentTuition) {
            $this->billing->syncTuitionBalance($enrollment->studentTuition->refresh());
        }

        return ActionResult::success([
            'verified' => 'payment',
            'student_transaction_id' => $studentTransaction->id,
            'transaction_id' => $studentTransaction->transaction_id,
            'separate_transactions' => $separateTransactions,
            'separate_transaction_count' => count($separateTransactions),
            'receipt_mode' => $receiptMode,
            'recorded_transaction' => true,
            'already_exists' => $alreadyExists,
        ]);
    }

    /** @return array{transactions: int, amount: float} */
    public function linkedSummary(StudentEnrollment $enrollment): array
    {
        $links = $enrollment->enrollmentTransactions()->get(['id', 'amount']);

        return [
            'transactions' => $links->count(),
            'amount' => (float) $links->sum('amount'),
        ];
    }

    /** @return array{transactions:int, amount:float, documents_revoked:int} */
    public function reverseLinked(StudentEnrollment $enrollment, User $actor): array
    {
        $links = $enrollment->enrollmentTransactions()->lockForUpdate()->get();
        $amount = (float) $links->sum('amount');
        $transactionIds = $links->pluck('transaction_id')->filter()->unique()->values();
        // Capture identities and amounts before the ledger rows disappear.
        $previousLinks = $links->map(fn (StudentTransaction $link): array => [
            'student_transaction_id' => $link->id,
            'transaction_id' => $link->transaction_id,
            'amount' => (float) $link->amount,
            'status' => $link->status,
        ])->all();
        $deletedTransactionIds = [];
        $retainedTransactionIds = [];
        $documentsRevoked = $this->financialDocuments->revokeForTransactions(
            $transactionIds,
            'The related enrollment payment was reversed.',
        );

        $links->each->delete();
        foreach ($transactionIds as $transactionId) {
            if (StudentTransaction::query()->where('transaction_id', $transactionId)->exists()) {
                $retainedTransactionIds[] = $transactionId;

                continue;
            }
            PaymentAllocation::query()->where('transaction_id', $transactionId)->delete();
            AdminTransaction::query()->where('transaction_id', $transactionId)->delete();
            Transaction::query()->whereKey($transactionId)->delete();
            $deletedTransactionIds[] = $transactionId;
        }

        if ($enrollment->studentTuition) {
            $this->billing->syncTuitionBalance($enrollment->studentTuition->refresh());
        }
        $enrollment->additionalFees()
            ->where('is_separate_transaction', true)
            ->whereNotNull('transaction_number')
            ->update(['transaction_number' => null]);

        if ($previousLinks !== []) {
            activity('finance')->causedBy($actor)->performedOn($enrollment)->event('enrollment_payment_reversed')
                ->withChanges([
                    'old' => ['payment_links' => $previousLinks, 'linked_amount' => $amount],
                    'attributes' => [
                        'payment_links' => [],
                        'linked_amount' => 0,
                        'deleted_transaction_ids' => $deletedTransactionIds,
                        'retained_transaction_ids' => $retainedTransactionIds,
                        'documents_revoked' => $documentsRevoked,
                    ],
                ])->log('Enrollment-linked payments reversed');
        }

        return [
            'transactions' => $transactionIds->count(),
            'amount' => $amount,
            'documents_revoked' => $documentsRevoked,
        ];
    }

    /**
     * @param  array<string, mixed>  $settlements
     */
    private function createLinkedTransaction(
        StudentEnrollment $enrollment,
        User $actor,
        string $description,
        string $adminDescription,
        string $paymentMethod,
        array $settlements,
        string $invoiceNumber,
        mixed $signature,
        string $idempotencyKey,
    ): StudentTransaction {
        $transaction = Transaction::query()->create([
            'description' => $description,
            'payment_method' => $paymentMethod,
            'transaction_type' => 'enrollment',
            'settlements' => $settlements,
            'status' => 'Paid',
            'transaction_date' => now(),
            'school_year' => filled($enrollment->school_year) ? \App\Services\GeneralSettingsService::normalizeSchoolYear((string) $enrollment->school_year) : null,
            'semester' => $enrollment->semester !== null ? (int) $enrollment->semester : null,
            'academic_period_source' => Transaction::PERIOD_SOURCE_ENROLLMENT,
            'invoicenumber' => $invoiceNumber === '' ? null : $invoiceNumber,
            'signature' => $signature,
            'user_id' => $actor->id,
        ]);
        $amount = (float) collect($settlements)
            ->map(fn (mixed $value): float => (float) $value)
            ->filter(fn (float $value): bool => $value > 0)
            ->sum();

        $studentTransaction = StudentTransaction::query()->create([
            'student_id' => $enrollment->student_id,
            'student_enrollment_id' => $enrollment->id,
            'transaction_id' => $transaction->id,
            'amount' => $amount,
            'status' => $transaction->status,
            'idempotency_key' => $idempotencyKey,
        ]);
        AdminTransaction::query()->create([
            'admin_id' => $actor->id,
            'transaction_id' => $transaction->id,
            'amount' => $amount,
            'type' => 'credit',
            'description' => $adminDescription,
            'status' => $transaction->status,
        ]);

        activity('finance')->causedBy($actor)->performedOn($enrollment)->event('enrollment_payment_recorded')
            ->withProperties(['transaction_id' => $transaction->id, 'student_transaction_id' => $studentTransaction->id])
            ->withChanges(['attributes' => [
                'amount' => $amount,
                'payment_method' => $paymentMethod,
                'status' => $transaction->status,
            ]])->log('Enrollment-linked payment recorded');

        return $studentTransaction->setRelation('transaction', $transaction);
    }
}
