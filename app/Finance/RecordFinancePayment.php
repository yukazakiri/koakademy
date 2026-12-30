<?php

declare(strict_types=1);

namespace App\Finance;

use App\Models\AdminTransaction;
use App\Models\PaymentAllocation;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\Transaction;
use App\Models\User;
use App\Services\EnrollmentBillingService;
use App\Services\PaymentMethodSettingsService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\InventoryStockMovement;

final readonly class RecordFinancePayment
{
    public function __construct(private EnrollmentBillingService $billing) {}

    /**
     * Record one receipt. A batch caller invokes this once per row, so a rejected row
     * rolls back independently while other rows can still be recorded.
     *
     * @param  array<string, mixed>  $payload
     */
    public function record(User $cashier, array $payload, ?string $idempotencyKey = null): RecordedFinancePayment
    {
        try {
            return DB::transaction(fn (): RecordedFinancePayment => $this->recordWithinTransaction(
                cashier: $cashier,
                payload: $payload,
                idempotencyKey: $idempotencyKey,
            ));
        } catch (QueryException $exception) {
            if ($idempotencyKey !== null) {
                $existing = $this->existingPayment($idempotencyKey);
                if ($existing instanceof StudentTransaction) {
                    return new RecordedFinancePayment($existing->transaction, true);
                }
            }

            throw $exception;
        }
    }

    /** @param array<string, mixed> $payload */
    private function recordWithinTransaction(User $cashier, array $payload, ?string $idempotencyKey): RecordedFinancePayment
    {
        if ($idempotencyKey !== null) {
            $existing = StudentTransaction::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->with('transaction')
                ->first();
            if ($existing instanceof StudentTransaction) {
                return new RecordedFinancePayment($existing->transaction, true);
            }
        }

        $student = Student::query()->lockForUpdate()->find($payload['student_id'] ?? null);
        if (! $student instanceof Student) {
            $this->fail('student_id', 'The selected student no longer exists.');
        }

        $methodSettings = app(PaymentMethodSettingsService::class);
        $paymentMethod = mb_trim((string) ($payload['payment_method'] ?? ''));
        if ($paymentMethod === '' || ! $methodSettings->isEnabled($paymentMethod)) {
            $this->fail('payment_method', 'Choose a supported payment method.');
        }

        $reference = $payload['reference_number'] ?? null;
        if (($referenceError = $methodSettings->referenceError($paymentMethod, $reference)) !== null) {
            $this->fail('reference_number', $referenceError);
        }
        $reference = mb_trim((string) $reference);

        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        if ($items === []) {
            $this->fail('items', 'Add at least one charge.');
        }

        $tuitionIds = collect($items)
            ->filter(fn (mixed $item): bool => is_array($item) && ($item['type'] ?? null) === 'tuition')
            ->pluck('tuition_id')
            ->filter(fn (mixed $id): bool => is_numeric($id))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();
        $tuitions = StudentTuition::query()
            ->whereIn('id', $tuitionIds)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
        $enrollmentIds = $tuitions
            ->pluck('enrollment_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();
        $enrollments = StudentEnrollment::query()
            ->with('policySnapshot')
            ->whereIn('id', $enrollmentIds)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $productIds = collect($items)
            ->filter(fn (mixed $item): bool => is_array($item) && ($item['type'] ?? null) === 'item')
            ->pluck('id')
            ->filter(fn (mixed $id): bool => is_numeric($id))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();
        $products = InventoryProduct::query()
            ->whereIn('id', $productIds)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $settlements = array_fill_keys(FinancePaymentChargeCatalog::feeKeys(), 0.0);
        $settlements['tuition_fee'] = 0.0;
        $lineLabels = [];
        $tuitionAmounts = [];
        $stockDeductions = [];

        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                $this->fail("items.{$index}", 'This charge is invalid.');
            }

            $type = (string) ($item['type'] ?? '');
            if ($type === 'tuition') {
                $tuitionId = (int) ($item['tuition_id'] ?? 0);
                $tuition = $tuitions->get($tuitionId);
                if (! $tuition instanceof StudentTuition) {
                    $this->fail("items.{$index}.tuition_id", 'The selected tuition balance no longer exists.');
                }
                if ((int) $tuition->student_id !== $student->id) {
                    $this->fail("items.{$index}.tuition_id", 'The selected tuition balance does not belong to this student.');
                }

                $enrollment = $tuition->enrollment_id ? $enrollments->get($tuition->enrollment_id) : null;
                if ($tuition->enrollment_id && ! $enrollment instanceof StudentEnrollment) {
                    $this->fail("items.{$index}.tuition_id", 'The selected tuition enrollment is unavailable.');
                }
                if ($enrollment instanceof StudentEnrollment && (int) $enrollment->student_id !== $student->id) {
                    $this->fail("items.{$index}.tuition_id", 'The selected tuition enrollment does not belong to this student.');
                }
                if ($enrollment instanceof StudentEnrollment && in_array(mb_strtolower((string) ($enrollment->terminal_outcome ?? '')), ['cancelled', 'rejected'], true)) {
                    $this->fail("items.{$index}.tuition_id", 'Payments cannot be recorded against a cancelled or rejected enrollment.');
                }
                if ($enrollment instanceof StudentEnrollment && $enrollment->workflow_runtime === StudentEnrollment::WorkflowRuntimePolicyV1) {
                    $allowedMethods = data_get($enrollment->policySnapshot?->configuration, 'billing.allowed_payment_methods', []);
                    if (is_array($allowedMethods) && $allowedMethods !== [] && ! in_array($paymentMethod, $allowedMethods, true)) {
                        $this->fail('payment_method', 'The selected payment method is not allowed by this enrollment policy.');
                    }
                }

                $amount = $this->money($item['amount'] ?? null, "items.{$index}.amount");
                $tuitionAmounts[$tuitionId] = ($tuitionAmounts[$tuitionId] ?? 0.0) + $amount;
                $settlements['tuition_fee'] += $amount;
                $lineLabels[] = "Tuition: {$tuition->school_year} / Semester {$tuition->semester}";

                continue;
            }

            if ($type === 'fee') {
                $feeKey = (string) ($item['fee_key'] ?? '');
                if (! FinancePaymentChargeCatalog::hasFee($feeKey)) {
                    $this->fail("items.{$index}.fee_key", 'Choose a supported fee.');
                }

                $amount = $this->money($item['amount'] ?? null, "items.{$index}.amount");
                $settlements[$feeKey] += $amount;
                $lineLabels[] = FinancePaymentChargeCatalog::labelFor($feeKey) ?? 'Fee';

                continue;
            }

            if ($type === 'item') {
                $productId = (int) ($item['id'] ?? 0);
                $product = $products->get($productId);
                if (! $product instanceof InventoryProduct || ! $product->is_active) {
                    $this->fail("items.{$index}.id", 'The selected inventory item is unavailable.');
                }

                $quantity = (int) ($item['quantity'] ?? 1);
                if ($quantity < 1 || $quantity > 100) {
                    $this->fail("items.{$index}.quantity", 'Choose a valid item quantity.');
                }
                if ((float) $product->price <= 0.0) {
                    $this->fail("items.{$index}.id", 'The selected inventory item does not have a payable price.');
                }

                $stockDeductions[$productId] = ($stockDeductions[$productId] ?? 0) + $quantity;
                $settlements['others'] += round((float) $product->price * $quantity, 2);
                $lineLabels[] = $quantity > 1 ? "{$product->name} × {$quantity}" : $product->name;

                continue;
            }

            $this->fail("items.{$index}.type", 'Choose a supported charge type.');
        }

        foreach ($tuitionAmounts as $tuitionId => $amount) {
            $tuition = $tuitions->get($tuitionId);
            if (! $tuition instanceof StudentTuition || $amount > $this->billing->balanceDue($tuition) + 0.00001) {
                $this->fail('items', 'A tuition payment cannot exceed its current balance.');
            }

        }

        foreach ($stockDeductions as $productId => $quantity) {
            $product = $products->get($productId);
            if ($product instanceof InventoryProduct && $product->track_stock && $product->stock_quantity < $quantity) {
                $this->fail('items', "{$product->name} does not have enough stock.");
            }
        }

        $settlements = collect($settlements)
            ->map(fn (float $amount): float => round($amount, 2))
            ->all();
        $total = round(array_sum($settlements), 2);
        if ($total <= 0.0) {
            $this->fail('items', 'The payment total must be greater than zero.');
        }

        $explicitSource = is_string($payload['source'] ?? null) && mb_trim($payload['source']) !== ''
            ? mb_trim($payload['source'])
            : (is_string($payload['transaction_type'] ?? null) && mb_trim($payload['transaction_type']) !== ''
                ? mb_trim($payload['transaction_type'])
                : null);
        $allInventoryItems = collect($items)->every(
            static fn (mixed $item): bool => is_array($item) && ($item['type'] ?? null) === 'item',
        );
        $resolvedTransactionType = $explicitSource ?? ($allInventoryItems ? 'campus_store' : 'cashier_web');

        $tuitionPeriods = $tuitions
            ->map(static fn ($tuition): ?array => ($tuition->school_year !== null && $tuition->semester !== null)
                ? [
                    'school_year' => \App\Services\GeneralSettingsService::normalizeSchoolYear((string) $tuition->school_year),
                    'semester' => (int) $tuition->semester,
                ]
                : null)
            ->filter()
            ->unique(static fn (array $period): string => $period['school_year'].'|'.$period['semester'])
            ->values();

        $txSchoolYear = null;
        $txSemester = null;
        $txPeriodSource = null;

        if ($tuitionPeriods->count() === 1) {
            $onlyPeriod = $tuitionPeriods->first();
            $txSchoolYear = $onlyPeriod['school_year'];
            $txSemester = $onlyPeriod['semester'];
            $txPeriodSource = Transaction::PERIOD_SOURCE_ALLOCATION;
        } elseif ($tuitionPeriods->count() > 1) {
            $txPeriodSource = Transaction::PERIOD_SOURCE_ALLOCATION;
        } elseif (filled($payload['school_year'] ?? null) && isset($payload['semester']) && \App\Support\AcademicTerm::isSupported((int) $payload['semester'])) {
            $txSchoolYear = \App\Services\GeneralSettingsService::normalizeSchoolYear((string) $payload['school_year']);
            $txSemester = (int) $payload['semester'];
            $txPeriodSource = Transaction::PERIOD_SOURCE_EXPLICIT;
        }

        $transaction = Transaction::query()->create([
            'description' => filled($payload['remarks'] ?? null)
                ? Str::limit((string) $payload['remarks'], 2000)
                : Str::limit('Payment for '.implode(', ', array_unique($lineLabels)), 2000),
            'payment_method' => $paymentMethod,
            'transaction_type' => $resolvedTransactionType,
            'status' => 'paid',
            'transaction_date' => now(),
            'school_year' => $txSchoolYear,
            'semester' => $txSemester,
            'academic_period_source' => $txPeriodSource,
            'settlements' => $settlements,
            'invoicenumber' => $reference !== '' ? $reference : null,
            'user_id' => $cashier->id,
            'receipt_email_recipient' => $student->email ?: null,
        ]);

        $primaryEnrollmentId = count($tuitionAmounts) === 1 && abs($total - array_sum($tuitionAmounts)) < 0.00001
            ? $tuitions->get((int) array_key_first($tuitionAmounts))?->enrollment_id
            : null;
        $studentTx = StudentTransaction::query()->create([
            'student_id' => $student->id,
            'student_enrollment_id' => $primaryEnrollmentId,
            'transaction_id' => $transaction->id,
            'amount' => $total,
            'status' => 'paid',
            'idempotency_key' => $idempotencyKey,
        ]);
        AdminTransaction::query()->create([
            'admin_id' => $cashier->id,
            'transaction_id' => $transaction->id,
            'amount' => $total,
            'type' => 'credit',
            'description' => 'Cashier payment',
            'status' => 'paid',
        ]);

        foreach ($items as $item) {
            $type = (string) ($item['type'] ?? '');
            if ($type === 'tuition') {
                $tuitionId = (int) ($item['tuition_id'] ?? 0);
                $tuition = $tuitions->get($tuitionId);
                $amount = round((float) ($item['amount'] ?? 0), 2);
                if ($tuition instanceof StudentTuition && $amount > 0) {
                    PaymentAllocation::query()->create([
                        'transaction_id' => $transaction->id,
                        'student_transaction_id' => $studentTx->id,
                        'student_id' => $student->id,
                        'student_enrollment_id' => $tuition->enrollment_id,
                        'student_tuition_id' => $tuition->id,
                        'charge_category' => 'tuition',
                        'target_type' => 'assessment',
                        'amount' => $amount,
                        'notes' => "Tuition: {$tuition->school_year} / Semester {$tuition->semester}",
                    ]);
                }
            } elseif ($type === 'fee') {
                $feeKey = (string) ($item['fee_key'] ?? '');
                $amount = round((float) ($item['amount'] ?? 0), 2);
                if ($amount > 0) {
                    PaymentAllocation::query()->create([
                        'transaction_id' => $transaction->id,
                        'student_transaction_id' => $studentTx->id,
                        'student_id' => $student->id,
                        'student_enrollment_id' => null,
                        'student_tuition_id' => null,
                        'charge_category' => $feeKey,
                        'target_type' => 'fee',
                        'amount' => $amount,
                        'notes' => FinancePaymentChargeCatalog::labelFor($feeKey) ?? 'Fee',
                    ]);
                }
            } elseif ($type === 'item') {
                $productId = (int) ($item['id'] ?? 0);
                $product = $products->get($productId);
                $quantity = (int) ($item['quantity'] ?? 1);
                $amount = round((float) ($product?->price ?? 0) * $quantity, 2);
                if ($amount > 0) {
                    PaymentAllocation::query()->create([
                        'transaction_id' => $transaction->id,
                        'student_transaction_id' => $studentTx->id,
                        'student_id' => $student->id,
                        'student_enrollment_id' => null,
                        'student_tuition_id' => null,
                        'charge_category' => 'item',
                        'target_type' => 'inventory',
                        'amount' => $amount,
                        'notes' => $product?->name ?? 'Inventory Item',
                    ]);
                }
            }
        }

        foreach ($tuitionAmounts as $tuitionId => $amount) {
            $tuition = $tuitions->get($tuitionId);
            if (! $tuition instanceof StudentTuition) {
                continue;
            }

            // Adjusted accounts keep the audited opening paid amount immutable.
            // Newly verified cashier payments are added by EnrollmentBillingService
            // from the stored verified-payment baseline.
            if ($tuition->paid_transaction_baseline === null) {
                $tuition->paid = round((float) $tuition->paid + $amount, 2);
                $tuition->save();
            }
            $this->billing->syncTuitionBalance($tuition);
        }

        foreach ($stockDeductions as $productId => $quantity) {
            $product = $products->get($productId);
            if (! $product instanceof InventoryProduct || ! $product->track_stock) {
                continue;
            }

            $previousStock = (int) $product->stock_quantity;
            $newStock = $previousStock - $quantity;
            $product->forceFill(['stock_quantity' => $newStock])->save();
            InventoryStockMovement::query()->create([
                'product_id' => $product->id,
                'type' => 'out',
                'quantity' => $quantity,
                'previous_stock' => $previousStock,
                'new_stock' => $newStock,
                'reference' => "Payment #{$transaction->transaction_number}",
                'reason' => 'Cashier payment',
                'user_id' => $cashier->id,
                'movement_date' => now(),
            ]);
        }

        activity('finance')->performedOn($student)->causedBy($cashier)->event('payment_recorded')
            ->withProperties(['transaction_id' => $transaction->id, 'student_transaction_id' => $studentTx->id])
            ->withChanges(['attributes' => ['amount' => $total, 'payment_method' => $paymentMethod, 'status' => 'paid']])
            ->log('Cashier payment recorded');

        return new RecordedFinancePayment($transaction, false);
    }

    private function existingPayment(string $idempotencyKey): ?StudentTransaction
    {
        return StudentTransaction::query()
            ->where('idempotency_key', $idempotencyKey)
            ->with('transaction')
            ->first();
    }

    private function money(mixed $amount, string $field): float
    {
        if (! is_numeric($amount) || (float) $amount <= 0.0) {
            $this->fail($field, 'Enter a positive amount with no more than two decimal places.');
        }

        return round((float) $amount, 2);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
