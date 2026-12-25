<?php

declare(strict_types=1);

namespace App\Http\Requests\Administrators;

use App\Services\PaymentMethodSettingsService;
use Illuminate\Foundation\Http\FormRequest;

final class RecordAndResolveStudentTuitionUpdatePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage_tuition_fees') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'string', 'max:64', app(PaymentMethodSettingsService::class)->validationRule()],
            'reference_number' => ['required', 'string', 'max:255'],
            'resolution_note' => ['required', 'string', 'min:5', 'max:2000'],
        ];
    }
}
