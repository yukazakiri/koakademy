<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;

final class StoreEnrollmentRegistrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array|string>
     */
    public function rules(): array
    {
        app(\App\Services\StudentConfigurationService::class)->resolvePublicSchool($this->integer('course_id') ?: null);
        $schoolId = app(\App\Services\TenantContext::class)->getCurrentSchoolId();
        $incomePolicy = app(\App\Services\IncomeBracketPolicyService::class);
        $incomeEnabled = $incomePolicy->isEnabled($schoolId);
        $incomeModes = $incomePolicy->allowedModes($schoolId);
        $selectedMode = (string) $this->input('income_bracket_mode', $incomePolicy->defaultMode($schoolId));
        $incomeBracketKeys = $incomePolicy->allowedKeysForMode($selectedMode, $schoolId);

        $rules = [
            'student_type' => ['required', 'in:college,tesda'],
            'department' => ['nullable', 'string', 'max:255'],
            'course_id' => [
                'required',
                'integer',
                \Illuminate\Validation\Rule::exists('courses', 'id')->where(
                    static fn ($query) => $query->where('is_active', true)
                ),
            ],
            'academic_year' => ['required_if:student_type,college', 'integer', 'in:1,2,3,4'],

            'first_name' => ['required', 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'suffix' => ['nullable', 'string', 'max:20'],

            'birth_date' => ['required', 'date', 'before:today'],
            'gender' => ['required', 'in:male,female,other,prefer_not_to_say'],
            'civil_status' => ['nullable', 'string', 'max:50'],
            'nationality' => ['required', 'string', 'max:100'],
            'religion' => ['nullable', 'string', 'max:100'],

            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:2000'],

            'contacts.personal_contact' => ['nullable', 'string', 'max:30'],
            'contacts.emergency_contact_name' => ['required', 'string', 'max:255'],
            'contacts.emergency_contact_phone' => ['required', 'string', 'max:30'],
            'contacts.emergency_contact_relationship' => ['nullable', 'string', 'max:100'],

            'parents.father_name' => ['nullable', 'string', 'max:255'],
            'parents.father_contact' => ['nullable', 'string', 'max:30'],
            'parents.mother_name' => ['nullable', 'string', 'max:255'],
            'parents.mother_contact' => ['nullable', 'string', 'max:30'],
            'parents.guardian_name' => ['required', 'string', 'max:255'],
            'parents.guardian_relationship' => ['required', 'string', 'max:100'],
            'parents.guardian_contact' => ['required', 'string', 'max:30'],
            'parents.family_address' => ['nullable', 'string', 'max:2000'],

            'education.elementary_school' => ['nullable', 'string', 'max:255'],
            'education.elementary_year_graduated' => ['nullable', 'string', 'max:50'],
            'education.high_school' => ['nullable', 'string', 'max:255'],
            'education.high_school_year_graduated' => ['nullable', 'string', 'max:50'],
            'education.senior_high_school' => ['nullable', 'string', 'max:255'],
            'education.senior_high_year_graduated' => ['nullable', 'string', 'max:50'],
            'education.vocational_school' => ['nullable', 'string', 'max:255'],
            'education.vocational_course' => ['nullable', 'string', 'max:255'],
            'education.vocational_year_graduated' => ['nullable', 'string', 'max:50'],

            // Personal info
            'personal_info.birthplace' => ['nullable', 'string', 'max:255'],
            'personal_info.citizenship' => ['nullable', 'string', 'max:100'],
            'personal_info.weight' => ['nullable', 'string', 'max:20'],
            'personal_info.height' => ['nullable', 'string', 'max:20'],
            'personal_info.current_address' => ['nullable', 'string', 'max:2000'],
            'personal_info.permanent_address' => ['nullable', 'string', 'max:2000'],

            // Additional student fields
            'ethnicity' => ['nullable', 'string', 'max:100'],
            'city_of_origin' => ['nullable', 'string', 'max:100'],
            'province_of_origin' => ['nullable', 'string', 'max:100'],
            'region_of_origin' => ['nullable', 'string', 'max:100'],
            'is_indigenous_person' => ['nullable', 'boolean'],
            'indigenous_group' => ['nullable', 'string', 'max:100'],
            'is_pwd' => ['nullable', 'boolean'],
            'pwd_type' => ['nullable', 'string', 'max:100'],
            'is_solo_parent' => ['nullable', 'boolean'],
            'is_senior_citizen' => ['nullable', 'boolean'],
            'is_magna_carta' => ['nullable', 'boolean'],
            'is_underprivileged' => ['nullable', 'boolean'],
            'is_first_generation' => ['nullable', 'boolean'],
            'income_bracket_mode' => $incomeEnabled ? ['required', 'string', 'in:'.implode(',', $incomeModes)] : ['nullable', 'string', 'max:50'],
            'use_same_parent_income' => ['nullable', 'boolean'],
            'family_income_bracket' => $incomeEnabled ? ['required_if:use_same_parent_income,true,1', 'nullable', 'string', 'in:'.implode(',', $incomeBracketKeys)] : ['nullable', 'string', 'max:100'],
            'father_income_bracket' => $incomeEnabled ? ['required_if:use_same_parent_income,false,0', 'nullable', 'string', 'in:'.implode(',', $incomeBracketKeys)] : ['nullable', 'string', 'max:100'],
            'mother_income_bracket' => $incomeEnabled ? ['required_if:use_same_parent_income,false,0', 'nullable', 'string', 'in:'.implode(',', $incomeBracketKeys)] : ['nullable', 'string', 'max:100'],
            'remarks' => ['nullable', 'string', 'max:2000'],

            // Social media
            'contacts.facebook' => ['nullable', 'string', 'max:255'],
            'contacts.twitter' => ['nullable', 'string', 'max:255'],
            'contacts.instagram' => ['nullable', 'string', 'max:255'],
            'contacts.linkedin' => ['nullable', 'string', 'max:255'],

            // Additional parent fields
            'parents.father_occupation' => ['nullable', 'string', 'max:100'],
            'parents.father_email' => ['nullable', 'email', 'max:255'],
            'parents.mother_occupation' => ['nullable', 'string', 'max:100'],
            'parents.mother_email' => ['nullable', 'email', 'max:255'],
            'parents.guardian_email' => ['nullable', 'email', 'max:255'],

            // College education (for transferees)
            'education.college_school' => ['nullable', 'string', 'max:255'],
            'education.college_course' => ['nullable', 'string', 'max:255'],
            'education.college_year_graduated' => ['nullable', 'string', 'max:50'],

            // Document uploads (optional)
            'documents' => ['nullable', 'array', 'max:20'],
            'documents.*.type' => ['required_with:documents', 'string', 'max:100'],
            'documents.*.file' => ['required_with:documents', 'file', 'mimes:jpeg,jpg,png,webp,pdf', 'max:10240'],

            'consent' => ['accepted'],
            'marketing_consent' => ['sometimes', 'boolean'],
            'legal_notice_hash' => ['nullable', 'string', 'size:64'],
        ];
        $configuration = app(\App\Services\StudentConfigurationService::class);
        $policies = $configuration->get();
        $configuration->assertRequiredFieldsSupported(['email', 'phone', 'civil_status', 'nationality', 'citizenship', 'religion', 'height', 'weight', 'birthplace', 'current_address', 'permanent_address']);
        $type = (string) $this->input('student_type');
        $rules['student_type'] = ['required', \Illuminate\Validation\Rule::in(array_intersect(['college', 'tesda'], $policies['enabled_types']))];
        if (app(\App\Services\TenantContext::class)->getCurrentSchoolId() === null && \App\Models\School::query()->where('is_active', true)->count() > 1) {
            $rules['student_type'][] = function ($attribute, $value, $fail): void {
                $fail('Choose an active school before registering. Contact the school office for its enrollment link.');
            };
        }
        $rules['academic_year'] = ['required_if:student_type,college', 'nullable', 'integer', \Illuminate\Validation\Rule::in(array_column($policies['year_levels'][$type] ?? [], 'value'))];
        foreach ($policies['fields'] as $key => $policy) {
            if (isset($rules[$key])) {
                $rules[$key] = ! $policy['visible'] ? ['exclude'] : [$policy['required'] ? 'required' : 'nullable', ...array_diff($rules[$key], ['required', 'nullable'])];
            }
            $nested = 'personal_info.'.$key;
            if (isset($rules[$nested])) {
                $rules[$nested] = ! $policy['visible'] ? ['exclude'] : [$policy['required'] ? 'required' : 'nullable', ...array_diff($rules[$nested], ['required', 'nullable'])];
            }
        }
        if (! $policies['fields']['current_address']['visible']) {
            $rules['address'] = ['exclude'];
        }
        foreach (\App\Services\StudentConfigurationService::reportingFields() as $field) {
            if (! $policies['philippine_reporting'] && isset($rules[$field])) {
                $rules[$field] = ['exclude'];
            }
        }

        if ($configuration->usesExternal($type)) {
            $rules['student_type'][] = function ($attribute, $value, $fail): void {
                $fail('This category uses an externally assigned student number. Please register through the school office.');
            };
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'student_type.required' => 'Please choose whether the applicant is a College or TESDA student.',
            'student_type.in' => 'Please choose a valid student type.',
            'academic_year.required_if' => 'Please select the applicant\'s year level (1st to 4th year).',
            'academic_year.in' => 'Please select a valid year level (1 to 4).',
            'course_id.required' => 'Please select a course/program.',
            'course_id.exists' => 'The selected course/program is invalid.',
            'birth_date.before' => 'Birth date must be a valid date in the past.',
            'contacts.emergency_contact_name.required' => 'Emergency contact name is required.',
            'contacts.emergency_contact_phone.required' => 'Emergency contact phone is required.',
            'parents.guardian_name.required' => 'Guardian name is required.',
            'parents.guardian_relationship.required' => 'Guardian relationship is required.',
            'parents.guardian_contact.required' => 'Guardian contact number is required.',
            'family_income_bracket.required_if' => 'Please select a family income range when both parents have the same income bracket.',
            'father_income_bracket.required_if' => 'Please select the father\'s income bracket.',
            'mother_income_bracket.required_if' => 'Please select the mother\'s income bracket.',
            'documents.*.file.max' => 'Each document must be no larger than 10MB.',
            'documents.*.file.mimes' => 'Documents must be JPG, PNG, WebP, or PDF files.',
            'consent.accepted' => 'You must confirm that the information is accurate and you agree to the data privacy notice.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $courseId = $this->integer('course_id');
        $course = $courseId > 0
            ? Course::withoutSchoolScope()
                ->with(['department' => fn ($query) => $query->withoutSchoolScope()])
                ->find($courseId)
            : null;

        $this->merge([
            'department' => $course?->department?->code,
        ]);

        app(\App\Services\StudentConfigurationService::class)->resolvePublicSchool($courseId > 0 ? $courseId : null);
        $schoolId = app(\App\Services\TenantContext::class)->getCurrentSchoolId();
        $incomePolicy = app(\App\Services\IncomeBracketPolicyService::class);
        if (! $this->filled('income_bracket_mode') && $incomePolicy->isEnabled($schoolId)) {
            $this->merge(['income_bracket_mode' => $incomePolicy->defaultMode($schoolId)]);
        }

        // Sanitize name fields to prevent stored XSS attacks
        $sanitizedNames = [];
        foreach (['first_name', 'middle_name', 'last_name', 'suffix'] as $field) {
            if ($this->filled($field)) {
                $sanitizedNames[$field] = strip_tags((string) $this->input($field));
            }
        }

        if ($sanitizedNames !== []) {
            $this->merge($sanitizedNames);
        }
    }

    /**
     * @return list<string>
     */
    private function incomeBracketKeysForMode(string $mode): array
    {
        $configuredModes = config('income_brackets.modes', []);

        if (! is_array($configuredModes)) {
            return [];
        }

        $modeConfig = $configuredModes[$mode] ?? $configuredModes[config('income_brackets.default_mode', 'annual')] ?? null;

        if (! is_array($modeConfig)) {
            return [];
        }

        $brackets = $modeConfig['brackets'] ?? [];

        if (! is_array($brackets)) {
            return [];
        }

        return array_keys($brackets);
    }
}
