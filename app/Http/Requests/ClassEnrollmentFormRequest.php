<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\School;
use App\Models\User;
use App\Services\GradingSystemService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

final class ClassEnrollmentFormRequest extends FormRequest
{
    /** @var array<string, mixed>|null */
    private ?array $resolvedPolicy = null;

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
        $policy = $this->policy();
        $isNumericPolicy = ($policy['input_type'] ?? 'numeric') === 'numeric';
        $min = (float) ($policy['numeric_min'] ?? 0);
        $max = (float) ($policy['numeric_max'] ?? 100);
        $gradeRules = $isNumericPolicy
            ? ['nullable', 'numeric', 'min:'.$min, 'max:'.$max]
            : ['nullable', 'numeric'];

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
            'prelim_grade' => $gradeRules,
            'midterm_grade' => $gradeRules,
            'finals_grade' => $gradeRules,
            'total_average' => $gradeRules,
            'grading_components' => ['nullable', 'array'],
            'grading_components.*' => $gradeRules,
        ];
    }

    /**
     * Reject direct overrides of computed total_average values and validate
     * cross-field agreement between enrollment_status and legacy status.
     *
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (
                    array_key_exists('total_average', $this->all())
                    && ! $validator->errors()->has('total_average')
                ) {
                    $validator->errors()->add(
                        'total_average',
                        'The total average is computed from the grade components under the active grading policy and cannot be set directly.',
                    );
                }
            },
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
        $policy = $this->policy();
        $min = (float) ($policy['numeric_min'] ?? 0);
        $max = (float) ($policy['numeric_max'] ?? 100);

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
            'prelim_grade.min' => "The prelim grade must be at least {$min}.",
            'prelim_grade.max' => "The prelim grade must not be greater than {$max}.",
            'midterm_grade.numeric' => 'The midterm grade must be a number.',
            'midterm_grade.min' => "The midterm grade must be at least {$min}.",
            'midterm_grade.max' => "The midterm grade must not be greater than {$max}.",
            'finals_grade.numeric' => 'The finals grade must be a number.',
            'finals_grade.min' => "The finals grade must be at least {$min}.",
            'finals_grade.max' => "The finals grade must not be greater than {$max}.",
            'total_average.numeric' => 'The total average must be a number.',
            'total_average.min' => "The total average must be at least {$min}.",
            'total_average.max' => "The total average must not be greater than {$max}.",
            'grading_components.*.numeric' => 'Each grading component must be a number.',
            'grading_components.*.min' => "Each grading component must be at least {$min}.",
            'grading_components.*.max' => "Each grading component must not be greater than {$max}.",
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

    /**
     * @return array<string, mixed>
     */
    private function policy(): array
    {
        if ($this->resolvedPolicy !== null) {
            return $this->resolvedPolicy;
        }

        return $this->resolvedPolicy = app(GradingSystemService::class)->getConfig($this->resolvePolicySchool());
    }

    private function resolvePolicySchool(): ?School
    {
        $routeId = $this->route('id');

        if ($routeId !== null && is_numeric($routeId)) {
            $enrollment = ClassEnrollment::query()
                ->with(['school', 'class.school'])
                ->find((int) $routeId);

            if (
                ! $this->routeIs('*.update-grades')
                && $this->filled('class_id')
                && is_numeric($this->input('class_id'))
                && (int) $this->input('class_id') !== (int) $enrollment?->class_id
            ) {
                $destinationClass = Classes::query()->with('school')->find((int) $this->input('class_id'));
                if ($destinationClass?->school instanceof School) {
                    return $destinationClass->school;
                }
            }

            return $enrollment?->class?->school ?? $enrollment?->school;
        }

        if ($this->filled('class_id') && is_numeric($this->input('class_id'))) {
            return Classes::query()->with('school')->find((int) $this->input('class_id'))?->school;
        }

        return null;
    }
}
