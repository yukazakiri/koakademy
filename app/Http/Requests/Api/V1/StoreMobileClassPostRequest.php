<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Enums\LatePolicy;
use App\Models\Classes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

final class StoreMobileClassPostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isFaculty() === true || $this->user()?->canAccessAdminPortal() === true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $isUpdate = $this->route('post') !== null;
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
            'title' => [$isUpdate ? 'sometimes' : 'required', 'string', 'max:255'],
            'content' => ['nullable', 'string'],
            'instruction' => ['nullable', 'string'],
            'type' => [$isUpdate ? 'sometimes' : 'required', new Enum(ClassPostType::class)],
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
            'total_points' => ['nullable', 'integer', 'min:0'],
            'grading_category_id' => ['nullable', 'integer', $categoryExistsRule],
            'term_period_key' => ['nullable', 'string', 'max:40'],
            'audience_mode' => ['nullable', 'string', Rule::in(['all_students', 'specific_students'])],
            'assigned_student_ids' => ['required_if:audience_mode,specific_students', 'nullable', 'array', 'min:1'],
            'assigned_student_ids.*' => ['integer', 'distinct', 'exists:class_enrollments,id'],
            'rubric' => ['nullable', 'array'],
            'quiz_questions' => ['nullable', 'array', 'max:100'],
            'quiz_questions.*.id' => ['nullable', 'string', 'max:40'],
            'quiz_questions.*.kind' => ['nullable', 'string', Rule::in(['multiple_choice', 'true_false', 'short_answer'])],
            'quiz_questions.*.prompt' => ['required_with:quiz_questions', 'string', 'max:1000'],
            'quiz_questions.*.choices' => ['nullable', 'array', 'max:10'],
            'quiz_questions.*.choices.*' => ['string', 'max:400'],
            'quiz_questions.*.correct_answer' => ['required_with:quiz_questions', 'string', 'max:400'],
            'quiz_questions.*.points' => ['nullable', 'integer', 'min:1', 'max:100'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['file', 'max:'.(int) config('api.max_upload_kb', 51200), 'mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,rtf,jpg,jpeg,png,gif,zip,rar'],
            'links' => ['nullable', 'array', 'max:10'],
            'links.*.name' => ['required_with:links', 'string', 'max:255'],
            'links.*.url' => ['required_with:links', 'url'],
            'target_class_ids' => ['nullable', 'array', 'max:20'],
            'target_class_ids.*' => ['integer', 'distinct'],
        ];
    }
}
