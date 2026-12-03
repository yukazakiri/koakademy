<?php

declare(strict_types=1);

namespace App\Http\Requests\Administrators;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

final class BulkPublishGradesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return false;
        }

        $privileged = in_array($user->role, [UserRole::Developer, UserRole::SuperAdmin, UserRole::Admin], true);
        $academicAdministrator = $user->isAdministrative() || in_array($user->role, [UserRole::Registrar, UserRole::AssistantRegistrar], true);

        return $privileged || ($academicAdministrator && $user->can('Update:Student'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'student_ids' => ['required', 'array', 'min:1'],
            'student_ids.*' => ['required', 'integer', 'distinct', 'exists:students,id'],
            'school_year' => ['nullable', 'string', 'regex:/^\d{4}\s*-\s*\d{4}$/'],
            'semester' => ['nullable', 'integer', 'between:1,3'],
            'force' => ['nullable', 'boolean'],
            'correction_reason' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'student_ids.required' => 'Select at least one student.',
            'student_ids.array' => 'Selected students must be a valid list.',
            'student_ids.min' => 'Select at least one student.',
        ];
    }
}
