<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

final class StoreAssignmentSubmissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isStudentRole() === true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $maxKb = (int) config('api.max_upload_kb', 51200);
        $fileRules = ['file', 'max:'.$maxKb, 'mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,rtf,jpg,jpeg,png,gif,zip,rar'];

        return [
            'content' => ['nullable', 'string', 'max:50000'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => $fileRules,
            'files' => ['nullable', 'array', 'max:10'],
            'files.*' => $fileRules,
        ];
    }
}
