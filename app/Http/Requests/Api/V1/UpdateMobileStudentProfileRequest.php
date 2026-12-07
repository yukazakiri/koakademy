<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Models\Student;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateMobileStudentProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User|null $user */
        $user = $this->user();

        return $user instanceof User && $user->isStudentRole();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        /** @var User|null $user */
        $user = $this->user();
        $studentId = $user instanceof User
            ? Student::withoutSchoolScope()->where('user_id', $user->id)->value('id')
            : null;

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
                Rule::unique('users', 'email')->ignore($user?->id),
                Rule::unique('students', 'email')->ignore($studentId),
                static function (string $attribute, mixed $value, Closure $fail) use ($studentId): void {
                    if (! is_string($value) || mb_trim($value) === '') {
                        return;
                    }
                    $exists = Student::withoutSchoolScope()
                        ->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim($value))])
                        ->when($studentId !== null, static fn ($q) => $q->where('id', '!=', $studentId))
                        ->exists();
                    if ($exists) {
                        $fail('The email has already been taken.');
                    }
                },
            ],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'civil_status' => ['sometimes', 'nullable', 'string', 'max:50'],
            'nationality' => ['sometimes', 'nullable', 'string', 'max:100'],
            'religion' => ['sometimes', 'nullable', 'string', 'max:100'],
            'emergency_contact' => ['sometimes', 'nullable', 'string', 'max:255'],
            'birth_date' => ['sometimes', 'nullable', 'date'],
            'gender' => ['sometimes', 'nullable', 'in:male,female,other,prefer_not_to_say'],

            // Flat contact fields (mobile client format)
            'emergency_contact_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'emergency_contact_phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'emergency_contact_relationship' => ['sometimes', 'nullable', 'string', 'max:255'],
            'personal_contact' => ['sometimes', 'nullable', 'string', 'max:20'],
            'facebook' => ['sometimes', 'nullable', 'string', 'max:255'],
            'twitter' => ['sometimes', 'nullable', 'string', 'max:255'],
            'instagram' => ['sometimes', 'nullable', 'string', 'max:255'],
            'linkedin' => ['sometimes', 'nullable', 'string', 'max:255'],

            // Nested contact fields (API / web compatibility format)
            'contacts' => ['sometimes', 'array'],
            'contacts.emergency_contact_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contacts.emergency_contact_phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'contacts.emergency_contact_relationship' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contacts.personal_contact' => ['sometimes', 'nullable', 'string', 'max:20'],
            'contacts.facebook' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contacts.twitter' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contacts.instagram' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contacts.linkedin' => ['sometimes', 'nullable', 'string', 'max:255'],

            // Flat parent fields (mobile client format)
            'father_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'father_occupation' => ['sometimes', 'nullable', 'string', 'max:100'],
            'father_contact' => ['sometimes', 'nullable', 'string', 'max:30'],
            'father_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'mother_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mother_occupation' => ['sometimes', 'nullable', 'string', 'max:100'],
            'mother_contact' => ['sometimes', 'nullable', 'string', 'max:30'],
            'mother_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'guardian_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'guardian_relationship' => ['sometimes', 'nullable', 'string', 'max:100'],
            'guardian_contact' => ['sometimes', 'nullable', 'string', 'max:30'],
            'guardian_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'family_address' => ['sometimes', 'nullable', 'string', 'max:2000'],

            // Nested parent fields (API / web compatibility format)
            'parents' => ['sometimes', 'array'],
            'parents.father_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'parents.father_occupation' => ['sometimes', 'nullable', 'string', 'max:100'],
            'parents.father_contact' => ['sometimes', 'nullable', 'string', 'max:30'],
            'parents.father_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'parents.mother_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'parents.mother_occupation' => ['sometimes', 'nullable', 'string', 'max:100'],
            'parents.mother_contact' => ['sometimes', 'nullable', 'string', 'max:30'],
            'parents.mother_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'parents.guardian_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'parents.guardian_relationship' => ['sometimes', 'nullable', 'string', 'max:100'],
            'parents.guardian_contact' => ['sometimes', 'nullable', 'string', 'max:30'],
            'parents.guardian_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'parents.family_address' => ['sometimes', 'nullable', 'string', 'max:2000'],

            // Flat education fields (mobile client format)
            'elementary_school' => ['sometimes', 'nullable', 'string', 'max:255'],
            'elementary_year_graduated' => ['sometimes', 'nullable', 'string', 'max:20'],
            'high_school' => ['sometimes', 'nullable', 'string', 'max:255'],
            'high_school_year_graduated' => ['sometimes', 'nullable', 'string', 'max:20'],
            'senior_high_school' => ['sometimes', 'nullable', 'string', 'max:255'],
            'senior_high_year_graduated' => ['sometimes', 'nullable', 'string', 'max:20'],
            'college_school' => ['sometimes', 'nullable', 'string', 'max:255'],
            'college_course' => ['sometimes', 'nullable', 'string', 'max:255'],
            'college_year_graduated' => ['sometimes', 'nullable', 'string', 'max:20'],
            'vocational_school' => ['sometimes', 'nullable', 'string', 'max:255'],
            'vocational_course' => ['sometimes', 'nullable', 'string', 'max:255'],
            'vocational_year_graduated' => ['sometimes', 'nullable', 'string', 'max:20'],

            // Nested education fields (API / web compatibility format)
            'education' => ['sometimes', 'array'],
            'education.elementary_school' => ['sometimes', 'nullable', 'string', 'max:255'],
            'education.elementary_year_graduated' => ['sometimes', 'nullable', 'string', 'max:20'],
            'education.high_school' => ['sometimes', 'nullable', 'string', 'max:255'],
            'education.high_school_year_graduated' => ['sometimes', 'nullable', 'string', 'max:20'],
            'education.senior_high_school' => ['sometimes', 'nullable', 'string', 'max:255'],
            'education.senior_high_year_graduated' => ['sometimes', 'nullable', 'string', 'max:20'],
            'education.college_school' => ['sometimes', 'nullable', 'string', 'max:255'],
            'education.college_course' => ['sometimes', 'nullable', 'string', 'max:255'],
            'education.college_year_graduated' => ['sometimes', 'nullable', 'string', 'max:20'],
            'education.vocational_school' => ['sometimes', 'nullable', 'string', 'max:255'],
            'education.vocational_course' => ['sometimes', 'nullable', 'string', 'max:255'],
            'education.vocational_year_graduated' => ['sometimes', 'nullable', 'string', 'max:20'],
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
            $merge['gender'] = $this->normalizeGender($this->input('gender'));
        }

        $yearFields = [
            'elementary_year_graduated',
            'high_school_year_graduated',
            'senior_high_year_graduated',
            'college_year_graduated',
            'vocational_year_graduated',
        ];

        foreach ($yearFields as $field) {
            if ($this->exists($field)) {
                $value = $this->input($field);
                if (is_int($value) || is_float($value)) {
                    $merge[$field] = (string) $value;
                }
            }
        }

        $education = $this->input('education');
        if (is_array($education)) {
            $educationChanged = false;
            foreach ($yearFields as $field) {
                if (array_key_exists($field, $education) && (is_int($education[$field]) || is_float($education[$field]))) {
                    $education[$field] = (string) $education[$field];
                    $educationChanged = true;
                }
            }
            if ($educationChanged) {
                $merge['education'] = $education;
            }
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    private function normalizeGender(mixed $gender): ?string
    {
        if ($gender === null || $gender === '') {
            return null;
        }

        $normalized = str_replace([' ', '-'], '_', mb_strtolower(mb_trim((string) $gender)));

        return match ($normalized) {
            'male', 'female', 'other', 'prefer_not_to_say' => $normalized,
            default => (string) $gender,
        };
    }
}
