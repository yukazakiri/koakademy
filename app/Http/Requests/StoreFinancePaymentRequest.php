<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Finance\FinancePaymentChargeCatalog;
use App\Models\User;
use App\Services\PaymentMethodSettingsService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreFinancePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->canAccessAdminPortal();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'payment_method' => ['required', 'string', 'max:64', app(PaymentMethodSettingsService::class)->validationRule()],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'school_year' => ['nullable', 'string', 'max:20'],
            'semester' => \App\Support\AcademicTerm::validationRules(),
            'items' => ['required', 'array', 'min:1', 'max:25'],
            'items.*.type' => ['required', 'string', Rule::in(['tuition', 'fee', 'item'])],
            'items.*.amount' => ['nullable', 'numeric', 'decimal:0,2', 'gt:0'],
            'items.*.tuition_id' => ['nullable', 'integer'],
            'items.*.fee_key' => ['nullable', 'string', Rule::in(FinancePaymentChargeCatalog::feeKeys())],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.quantity' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $paymentMethod = $this->input('payment_method');
            $methodSettings = app(PaymentMethodSettingsService::class);
            if (is_string($paymentMethod) && $methodSettings->isEnabled($paymentMethod)) {
                $referenceError = $methodSettings->referenceError($paymentMethod, $this->input('reference_number'));
                if ($referenceError !== null) {
                    $validator->errors()->add('reference_number', $referenceError);
                }
            }

            foreach ((array) $this->input('items', []) as $index => $item) {
                if (! is_array($item)) {
                    continue;
                }

                $path = "items.{$index}";

                match ($item['type'] ?? null) {
                    'tuition' => $this->requireFields($validator, $path, $item, ['tuition_id', 'amount']),
                    'fee' => $this->requireFields($validator, $path, $item, ['fee_key', 'amount']),
                    'item' => $this->requireFields($validator, $path, $item, ['id']),
                    default => null,
                };
            }
        }];
    }

    /** @param array<string, mixed> $item @param list<string> $fields */
    private function requireFields(Validator $validator, string $path, array $item, array $fields): void
    {
        foreach ($fields as $field) {
            if (! filled($item[$field] ?? null)) {
                $validator->errors()->add("{$path}.{$field}", 'This charge is incomplete.');
            }
        }
    }
}
