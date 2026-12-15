<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Mcp\McpOAuth;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

final class ApiKeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'abilities' => ['nullable', 'array', 'min:1'],
            'abilities.*' => ['string', 'in:read,write,mcp:read,mcp:write,'.McpOAuth::STUDENT_ACTION],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'A name for the API key is required.',
            'name.max' => 'The API key name cannot exceed 255 characters.',
            'abilities.*.in' => 'Abilities must be one of: read, write, mcp:read, mcp:write, or mcp:student-action.',
            'abilities.min' => 'At least one ability is required.',
            'expires_at.after' => 'The expiration date must be in the future.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $abilities = $this->input('abilities');

            if (! is_array($abilities)) {
                return;
            }

            $user = $this->user();
            $hasMcpRead = in_array('mcp:read', $abilities, true);
            $hasMcpWriteAbility = in_array('mcp:write', $abilities, true);
            $hasStudentActionAbility = in_array(McpOAuth::STUDENT_ACTION, $abilities, true);

            if ($hasMcpWriteAbility && ! $hasMcpRead) {
                $validator->errors()->add('abilities', 'The "mcp:write" ability requires "mcp:read".');
            }

            if ($hasMcpWriteAbility && (! $user instanceof User || ! McpOAuth::userMayWrite($user))) {
                $validator->errors()->add('abilities', 'The "mcp:write" ability is available for staff and administrative accounts only.');
            }

            if ($hasStudentActionAbility && ! $hasMcpRead) {
                $validator->errors()->add('abilities', 'The "mcp:student-action" ability requires "mcp:read".');
            }

            if ($hasStudentActionAbility && (! $user instanceof User || ! McpOAuth::studentActionGrantable($user))) {
                $validator->errors()->add('abilities', 'The "mcp:student-action" ability is available only for eligible student accounts when student self-service is enabled.');
            }
        });
    }
}
