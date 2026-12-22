<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class MobileChallengeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'challenge_id' => ['required', 'string', 'size:64'],
            'method' => ['nullable', 'string', Rule::in(['authenticator', 'recovery_code', 'email', 'passkey'])],
            'code' => ['nullable', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'string', 'max:100'],
            'credential' => ['nullable', 'array'],
            'passkey' => ['nullable', 'string', 'max:16384'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }
}
