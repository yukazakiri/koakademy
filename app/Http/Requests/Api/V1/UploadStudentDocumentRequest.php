<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Models\DocumentLocation;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentDocumentService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UploadStudentDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->isStudentRole();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var User|null $user */
        $user = $this->user();
        $student = $user instanceof User ? $this->resolveStudent($user) : null;

        $documentService = app(StudentDocumentService::class);
        $checklist = $documentService->checklistFor(
            studentType: $student?->student_type?->value,
            schoolId: $student?->school_id ?? $user?->school_id,
            forStudentPortal: true,
        );

        $slotsByKey = [];
        foreach ($checklist as $slot) {
            if (in_array($slot['key'], DocumentLocation::DOCUMENT_FIELDS, true)) {
                $slotsByKey[$slot['key']] = $slot;
            }
        }

        $allowedTypes = array_keys($slotsByKey);
        if ($allowedTypes === []) {
            $allowedTypes = DocumentLocation::DOCUMENT_FIELDS;
        }

        $requestedType = is_string($this->input('document_type'))
            ? mb_trim($this->input('document_type'))
            : '';

        $isImageOnly = (bool) (
            $slotsByKey[$requestedType]['image_only']
            ?? StudentDocumentService::SLOT_CATALOG[$requestedType]['image_only']
            ?? false
        );

        return [
            'document_type' => ['required', 'string', Rule::in($allowedTypes)],
            'file' => $isImageOnly
                ? ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120']
                : ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $requestedType = is_string($this->input('document_type'))
            ? mb_trim($this->input('document_type'))
            : '';
        $isImageOnly = (bool) (StudentDocumentService::SLOT_CATALOG[$requestedType]['image_only'] ?? false);

        return [
            'document_type.required' => 'Please select which document slot you are uploading to.',
            'document_type.in' => 'The selected document type is not part of your active document checklist.',
            'file.required' => 'Please select a document file to upload.',
            'file.image' => 'This document slot requires a clear JPG, PNG, or WebP image.',
            'file.mimes' => $isImageOnly
                ? 'This document slot accepts JPG, PNG, or WebP images only.'
                : 'Documents must be uploaded as PDF, JPG, PNG, or WebP files.',
            'file.max' => 'Uploaded documents must be 5 MB or smaller.',
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('document_type'))) {
            $this->merge([
                'document_type' => mb_trim($this->input('document_type')),
            ]);
        }
    }

    private function resolveStudent(User $user): ?Student
    {
        $email = mb_strtolower(mb_trim((string) $user->email));

        return Student::withoutSchoolScope()
            ->where(static function ($scope) use ($user, $email): void {
                $scope->where('user_id', $user->id);

                if ($email !== '') {
                    $scope->orWhere(static function ($unclaimed) use ($user, $email): void {
                        $unclaimed->whereNull('user_id')
                            ->whereRaw('LOWER(email) = ?', [$email]);

                        if ($user->school_id !== null) {
                            $unclaimed->where(static function ($schoolScope) use ($user): void {
                                $schoolScope->where('school_id', $user->school_id)
                                    ->orWhereNull('school_id');
                            });
                        }
                    });
                }
            })
            ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$user->id])
            ->first();
    }
}
