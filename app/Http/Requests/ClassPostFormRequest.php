<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Enums\LatePolicy;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use App\Services\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

final class ClassPostFormRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user instanceof User) {
            return false;
        }

        $policy = app(ClassPostPolicy::class);

        $postId = $this->route('id');
        if ($postId !== null) {
            $postQuery = ClassPost::query()->with('class');
            $policy->scopeToAccessibleSchool($postQuery, $user);
            $post = $postQuery->find($postId);

            if (! $post instanceof ClassPost) {
                return true;
            }

            if (! $policy->update($user, $post)) {
                return false;
            }
        }

        $classId = $this->input('class_id');
        if (! is_numeric($classId)) {
            return true;
        }

        $class = Classes::find((int) $classId);
        if (! $class) {
            return true;
        }

        return $policy->create($user, $class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array|string>
     */
    public function rules(): array
    {
        $isUpdate = $this->route('id') !== null;
        $user = $this->user();
        $policy = app(ClassPostPolicy::class);
        $classExistsRule = Rule::exists('classes', 'id')->whereNull('deleted_at');

        if (! $user instanceof User || ! $policy->hasGlobalPlatformAccess($user)) {
            $currentSchoolId = app()->bound(TenantContext::class)
                ? app(TenantContext::class)->getCurrentSchoolId()
                : null;

            if ($currentSchoolId === null) {
                $classExistsRule->where(static fn ($query) => $query->whereRaw('0 = 1'));
            } else {
                $classExistsRule->where('school_id', $currentSchoolId);
            }
        }

        $classId = is_numeric($this->input('class_id')) ? (int) $this->input('class_id') : null;
        if ($classId === null && $isUpdate) {
            $postId = $this->route('id');
            $resolvedClassId = $postId !== null ? ClassPost::query()->whereKey($postId)->value('class_id') : null;
            $classId = $resolvedClassId !== null ? (int) $resolvedClassId : null;
        }

        $topicExistsRule = Rule::exists('class_topics', 'id')->whereNull('deleted_at');
        $categoryExistsRule = Rule::exists('class_grading_categories', 'id');

        if ($classId !== null) {
            $topicExistsRule->where('class_id', $classId);
            $categoryExistsRule->where('class_id', $classId);
        } else {
            $topicExistsRule->where(static fn ($query) => $query->whereRaw('0 = 1'));
            $categoryExistsRule->where(static fn ($query) => $query->whereRaw('0 = 1'));
        }

        $dueDateRules = ['nullable', 'date'];
        if ($this->filled('start_date')) {
            $dueDateRules[] = 'after_or_equal:start_date';
        }

        return [
            'class_id' => [
                $isUpdate ? 'sometimes' : 'required',
                $classExistsRule,
            ],
            'topic_id' => [
                'nullable',
                'integer',
                $topicExistsRule,
            ],
            'title' => [
                $this->isMethod('patch') ? 'sometimes' : 'required',
                'string',
                'max:255',
            ],
            'content' => [
                'nullable',
                'string',
            ],
            'instruction' => [
                'nullable',
                'string',
            ],
            'type' => [
                $isUpdate ? 'sometimes' : 'required',
                new Enum(ClassPostType::class),
            ],
            'publication_status' => [
                'nullable',
                'string',
                Rule::in(ClassPostPublicationStatus::values()),
            ],
            'published_at' => [
                'required_if:publication_status,scheduled',
                'nullable',
                'date',
            ],
            'status' => [
                'nullable',
                'string',
                Rule::in(['backlog', 'in_progress', 'review', 'done', 'blocked', 'draft', 'published']),
            ],
            'priority' => [
                'nullable',
                'string',
                Rule::in(['low', 'medium', 'high']),
            ],
            'start_date' => [
                'nullable',
                'date',
            ],
            'due_date' => $dueDateRules,
            'due_at' => [
                'nullable',
                'date',
            ],
            'late_policy' => [
                'nullable',
                'string',
                Rule::in(LatePolicy::values()),
            ],
            'allow_unsubmit' => [
                'nullable',
                'boolean',
            ],
            'progress_percent' => [
                'nullable',
                'integer',
                'min:0',
                'max:100',
            ],
            'total_points' => [
                'nullable',
                'integer',
                'min:0',
            ],
            'grading_category_id' => [
                'nullable',
                'integer',
                $categoryExistsRule,
            ],
            'term_period_key' => [
                'nullable',
                'string',
                'max:40',
            ],
            'audience_mode' => [
                'nullable',
                'string',
                Rule::in(['all_students', 'specific_students']),
            ],
            'assigned_student_ids' => [
                'required_if:audience_mode,specific_students',
                'nullable',
                'array',
                'min:1',
            ],
            'assigned_student_ids.*' => [
                'integer',
                'distinct',
                'exists:class_enrollments,id',
            ],
            'rubric' => [
                'nullable',
                'array',
            ],
            'attachments' => [
                'nullable',
                'array',
                'max:10',
            ],
            'attachments.*' => [
                'nullable',
                'file',
                'max:10240', // 10MB
                'mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,rtf,jpg,jpeg,png,gif,zip,rar',
            ],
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
            'title.required' => 'The title is required.',
            'title.max' => 'The title must not be greater than 255 characters.',
            'type.required' => 'The post type is required.',
            'type.Enum' => 'The selected post type is invalid.',
            'attachments.array' => 'Attachments must be an array.',
            'attachments.max' => 'You can upload a maximum of 10 attachments.',
            'attachments.*.file' => 'Each attachment must be a valid file.',
            'attachments.*.max' => 'Each attachment must not be greater than 10MB.',
            'attachments.*.mimes' => 'Each attachment must be a file of type: pdf, doc, docx, xls, xlsx, ppt, pptx, txt, rtf, jpg, jpeg, png, gif, zip, or rar.',
        ];
    }

    /**
     * Get custom attributes for validator errors.
     */
    public function attributes(): array
    {
        return [
            'class_id' => 'class ID',
            'attachments.*' => 'attachment',
        ];
    }
}
