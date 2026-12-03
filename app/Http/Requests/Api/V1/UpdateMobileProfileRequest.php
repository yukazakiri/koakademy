<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Models\Faculty;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class UpdateMobileProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        /** @var User|null $user */
        $user = $this->user();

        $emailRules = [
            'sometimes',
            'required',
            'string',
            'email',
            'max:255',
            Rule::unique('users', 'email')->ignore($user?->id),
        ];

        if ($user instanceof User && $user->isStudentRole()) {
            $studentId = Student::withoutSchoolScope()
                ->where('user_id', $user->id)
                ->value('id');

            if ($studentId !== null) {
                $emailRules[] = Rule::unique('students', 'email')->ignore($studentId);
            }
        }

        if ($user instanceof User && $user->isFaculty()) {
            $facultyQuery = Faculty::withoutSchoolScope();
            if (filled($user->record_id) && Str::isUuid((string) $user->record_id)) {
                $facultyQuery->where('id', (string) $user->record_id);
            } else {
                $facultyQuery->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $user->email))]);
                if ($user->school_id !== null) {
                    $facultyQuery->where(static function ($scope) use ($user): void {
                        $scope->where('school_id', $user->school_id)->orWhereNull('school_id');
                    });
                }
            }

            $facultyId = $facultyQuery->value('id');
            if ($facultyId !== null) {
                $emailRules[] = Rule::unique('faculty', 'email')->ignore($facultyId);
            }
        }

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => $emailRules,
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'nullable', 'string', 'max:100'],
            'country' => ['sometimes', 'nullable', 'string', 'max:100'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'website' => ['sometimes', 'nullable', 'url:http,https', 'max:255'],
            'first_name' => ['sometimes', 'required', 'string', 'max:255'],
            'middle_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'last_name' => ['sometimes', 'required', 'string', 'max:255'],
            'birth_date' => ['sometimes', 'nullable', 'date'],
            'gender' => ['sometimes', 'nullable', 'in:male,female,other,prefer_not_to_say'],
            'civil_status' => ['sometimes', 'nullable', 'string', 'max:50'],
            'nationality' => ['sometimes', 'nullable', 'string', 'max:100'],
            'religion' => ['sometimes', 'nullable', 'string', 'max:100'],
            'student_phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'student_address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'faculty_phone_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            'faculty_department' => ['sometimes', 'nullable', 'string', 'max:255'],
            'faculty_office_hours' => ['sometimes', 'nullable', 'string', 'max:500'],
            'faculty_biography' => ['sometimes', 'nullable', 'string', 'max:5000'],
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
