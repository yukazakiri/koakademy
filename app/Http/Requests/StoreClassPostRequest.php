<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Enums\LatePolicy;
use App\Models\Classes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreClassPostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $routeClass = $this->route('class');
        $classId = $routeClass instanceof Classes
            ? (int) $routeClass->id
            : (is_numeric($routeClass) ? (int) $routeClass : null);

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
            'topic_id' => ['nullable', 'integer', $topicExistsRule],
            'title' => ['required', 'string', 'max:255'],
            'content' => ['nullable', 'string'],
            'instruction' => ['nullable', 'string'],
            'type' => ['required', Rule::enum(ClassPostType::class)],
            'publication_status' => ['nullable', 'string', Rule::in(ClassPostPublicationStatus::values())],
            'published_at' => ['required_if:publication_status,scheduled', 'nullable', 'date'],
            'status' => ['nullable', 'string', Rule::in(['backlog', 'in_progress', 'review', 'done', 'blocked'])],
            'priority' => ['nullable', 'string', Rule::in(['low', 'medium', 'high'])],
            'start_date' => ['nullable', 'date'],
            'due_date' => $dueDateRules,
            'due_at' => ['nullable', 'date'],
            'late_policy' => ['nullable', 'string', Rule::in(LatePolicy::values())],
            'allow_unsubmit' => ['nullable', 'boolean'],
            'progress_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'total_points' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'grading_category_id' => ['nullable', 'integer', $categoryExistsRule],
            'term_period_key' => ['nullable', 'string', 'max:40'],
            'assigned_faculty_id' => ['nullable', 'string', 'exists:faculty,id'],
            'audience_mode' => [
                'nullable',
                Rule::in(['all_students', 'specific_students']),
            ],
            'assigned_student_ids' => [
                Rule::requiredIf($this->input('audience_mode') === 'specific_students'),
                'nullable',
                'array',
                'min:1',
            ],
            'assigned_student_ids.*' => ['integer', 'distinct', 'exists:class_enrollments,id'],
            'rubric' => ['nullable', 'array'],
            'rubric.*.title' => ['required_with:rubric', 'string', 'max:255'],
            'rubric.*.description' => ['nullable', 'string'],
            'rubric.*.points' => ['required_with:rubric', 'integer', 'min:0'],
            'rubric.*.levels' => ['required_with:rubric', 'array', 'min:1'],
            'rubric.*.levels.*.title' => ['required_with:rubric.*.levels', 'string', 'max:255'],
            'rubric.*.levels.*.description' => ['nullable', 'string'],
            'attachments' => ['nullable', 'array'],
            'attachments.*.name' => ['required_with:attachments', 'string', 'max:255'],
            'attachments.*.url' => ['required_with:attachments', 'url'],
            'attachments.*.kind' => ['nullable', 'string', Rule::in(['file', 'link'])],
            'attachments.*.path' => ['nullable', 'string', 'max:500'],
            'files' => ['nullable', 'array'],
            'files.*' => [
                'file',
                'max:51200', // 50MB to match PHP upload_max_filesize
                'mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,rtf,jpg,jpeg,png,gif,zip,rar',
            ],
        ];
    }
}
