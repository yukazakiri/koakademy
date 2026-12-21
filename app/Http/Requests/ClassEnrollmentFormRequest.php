<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\User;
use App\Services\GradingSystemService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

final class ClassEnrollmentFormRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool True if authorized, false otherwise.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && (
            $user->can('Update:ClassEnrollment')
            || $user->can('Create:ClassEnrollment')
            || in_array($user->role, [
                UserRole::Developer,
                UserRole::SuperAdmin,
                UserRole::Admin,
                UserRole::Registrar,
                UserRole::AssistantRegistrar,
            ], true)
            || $user->role?->isFaculty()
        );
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array|string>
     */
    public function rules(): array
    {
        $isUpdate = $this->route('id') !== null;
        $policy = app(GradingSystemService::class)->getConfig();
        $min = (float) ($policy['numeric_min'] ?? 0);
        $max = (float) ($policy['numeric_max'] ?? 100);

        return [
            'class_id' => [
                $isUpdate ? 'sometimes' : 'required',
                'exists:classes,id',
            ],
            'student_id' => [
                $isUpdate ? 'sometimes' : 'required',
                'exists:students,id',
            ],
            'completion_date' => [
                'nullable',
                'date',
            ],
            'enrollment_status' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in(ClassEnrollment::ENROLLMENT_STATUSES),
            ],
            'status' => [
                'sometimes',
                'nullable',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && in_array($value, ClassEnrollment::ENROLLMENT_STATUSES, true)) {
                        return;
                    }

                    if (ClassEnrollment::parseLegacyStatusBoolean($value) !== null) {
                        return;
                    }

                    $fail(sprintf(
                        'The selected %s is invalid. Must be one of: %s, or a boolean.',
                        $attribute,
                        implode(', ', ClassEnrollment::ENROLLMENT_STATUSES),
                    ));
                },
            ],
            'status_reason' => [
                'sometimes',
                'nullable',
                'string',
                'max:500',
            ],
            'remarks' => [
                'nullable',
                'string',
            ],
            'prelim_grade' => ['nullable', 'numeric', 'min:'.$min, 'max:'.$max],
            'midterm_grade' => ['nullable', 'numeric', 'min:'.$min, 'max:'.$max],
            'finals_grade' => ['nullable', 'numeric', 'min:'.$min, 'max:'.$max],
            'total_average' => [
                'nullable',
                'numeric',
                'min:'.$min,
                'max:'.$max,
            ],
            'grading_components' => ['nullable', 'array'],
            'grading_components.*' => ['nullable', 'numeric', 'min:'.$min, 'max:'.$max],
        ];
    }

    /**
     * Validate cross-field agreement between enrollment_status and legacy status.
     *
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['status', 'enrollment_status'])) {
                    return;
                }

                try {
                    ClassEnrollment::resolveStatusAttributes(
                        enrollmentStatusInput: $this->input('enrollment_status'),
                        hasEnrollmentStatus: $this->has('enrollment_status'),
                        statusInput: $this->input('status'),
                        hasStatus: $this->has('status'),
                    );
                } catch (InvalidArgumentException $exception) {
                    $validator->errors()->add('enrollment_status', $exception->getMessage());
                }
            },
        ];
    }

    /**
     * Get custom messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'class_id.required' => 'The class ID is required.',
            'class_id.exists' => 'The selected class is invalid.',
            'student_id.required' => 'The student ID is required.',
            'student_id.exists' => 'The selected student is invalid.',
            'completion_date.date' => 'The completion date must be a valid date.',
            'enrollment_status.in' => sprintf(
                'The selected enrollment status is invalid. Must be one of: %s.',
                implode(', ', ClassEnrollment::ENROLLMENT_STATUSES),
            ),
            'prelim_grade.numeric' => 'The prelim grade must be a number.',
            'prelim_grade.min' => 'The prelim grade must be at least 0.',
            'prelim_grade.max' => 'The prelim grade must not be greater than 100.',
            'midterm_grade.numeric' => 'The midterm grade must be a number.',
            'midterm_grade.min' => 'The midterm grade must be at least 0.',
            'midterm_grade.max' => 'The midterm grade must not be greater than 100.',
            'finals_grade.numeric' => 'The finals grade must be a number.',
            'finals_grade.min' => 'The finals grade must be at least 0.',
            'finals_grade.max' => 'The finals grade must not be greater than 100.',
            'total_average.numeric' => 'The total average must be a number.',
            'total_average.min' => 'The total average must be at least 0.',
            'total_average.max' => 'The total average must not be greater than 100.',
        ];
    }

    /**
     * Get custom attributes for validator errors.
     */
    public function attributes(): array
    {
        return [
            'class_id' => 'class ID',
            'student_id' => 'student ID',
            'prelim_grade' => 'preliminary grade',
            'midterm_grade' => 'midterm grade',
            'finals_grade' => 'finals grade',
            'total_average' => 'total average',
        ];
    }
}
