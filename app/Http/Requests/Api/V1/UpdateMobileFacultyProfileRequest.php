<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateMobileFacultyProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User|null $user */
        $user = $this->user();

        return $user instanceof User && $user->isFaculty();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['sometimes', 'required', 'string', 'max:255'],
            'middle_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'last_name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => [
                'sometimes',
                'required',
                'string',
                'email',
                'max:255',
            ],
            'phone_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            'department' => ['sometimes', 'nullable', 'string', 'max:255'],
            'office_hours' => ['sometimes', 'nullable', 'string', 'max:500'],
            'birth_date' => ['sometimes', 'nullable', 'date'],
            'address_line1' => ['sometimes', 'nullable', 'string', 'max:255'],
            'biography' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'education' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'courses_taught' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'gender' => ['sometimes', 'nullable', 'in:male,female,other,prefer_not_to_say'],
            'age' => ['sometimes', 'nullable', 'integer', 'min:18', 'max:100'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->exists('email') && is_string($this->input('email'))) {
            $normalizedEmail = mb_strtolower(mb_trim($this->input('email')));
            $merge['email'] = $normalizedEmail !== '' ? $normalizedEmail : null;
        }

        if ($this->exists('gender')) {
            $gender = $this->input('gender');
            if ($gender === null || $gender === '') {
                $merge['gender'] = null;
            } else {
                $normalized = str_replace([' ', '-'], '_', mb_strtolower(mb_trim((string) $gender)));
                $merge['gender'] = match ($normalized) {
                    'male', 'female', 'other', 'prefer_not_to_say' => $normalized,
                    default => (string) $gender,
                };
            }
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }
}
