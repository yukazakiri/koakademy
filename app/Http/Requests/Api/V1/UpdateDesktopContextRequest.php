<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateDesktopContextRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->canAccessAdminPortal();
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'school_id' => ['sometimes', 'nullable', 'integer', 'exists:schools,id'],
            'semester' => \App\Support\AcademicTerm::validationRules(required: true, sometimes: true),
            'school_year_start' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
        ];
    }
}
