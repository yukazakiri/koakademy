<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UploadStudentDocumentRequest;
use App\Models\DocumentLocation;
use App\Models\Student;
use App\Models\StudentDocumentRecord;
use App\Models\User;
use App\Services\StudentDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class StudentDocumentApiController extends Controller
{
    public function __construct(
        private readonly StudentDocumentService $documentService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403, 'Student access is required.');

        $student = $this->resolveStudent($user);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        return response()->json([
            'data' => $this->buildPayload($student),
        ]);
    }

    public function store(UploadStudentDocumentRequest $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403, 'Student access is required.');

        $student = $this->resolveStudent($user);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $validated = $request->validated();
        $documentType = (string) $validated['document_type'];
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422, 'Please select a valid document file to upload.');

        $this->documentService->uploadFixed(
            student: $student,
            documentKey: $documentType,
            file: $file,
            actor: $user,
            autoVerify: false,
        );

        /** @var Student $freshStudent */
        $freshStudent = $this->resolveStudent($user) ?? $student;
        $payload = $this->buildPayload($freshStudent);

        $uploadedDocument = null;
        foreach ($payload['documents'] as $doc) {
            if ($doc['key'] === $documentType) {
                $uploadedDocument = $doc;
                break;
            }
        }

        $label = is_array($uploadedDocument) && is_string($uploadedDocument['label'] ?? null)
            ? $uploadedDocument['label']
            : $this->documentService->labelFor($documentType, $freshStudent->student_type?->value, $freshStudent->school_id);

        return response()->json([
            'message' => "{$label} uploaded and submitted for registrar review.",
            'uploaded_document' => $uploadedDocument,
            'data' => $payload,
        ], 201);
    }

    public function destroy(Request $request, string $documentType): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403, 'Student access is required.');

        $student = $this->resolveStudent($user);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        if (! in_array($documentType, DocumentLocation::DOCUMENT_FIELDS, true)) {
            return response()->json([
                'error' => true,
                'message' => 'Invalid document type.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $record = Schema::hasTable('student_document_records')
            ? StudentDocumentRecord::withoutSchoolScope()
                ->where('student_id', $student->id)
                ->where('document_key', $documentType)
                ->first()
            : null;

        if ($record instanceof StudentDocumentRecord && in_array($record->status, StudentDocumentRecord::COMPLIANT_STATUSES, true)) {
            return response()->json([
                'error' => true,
                'message' => 'Verified or registrar-approved documents cannot be deleted. Please contact the registrar if you need changes.',
                'code' => 'DOCUMENT_LOCKED',
            ], 403);
        }

        $legacyPath = $student->DocumentLocation?->getAttribute($documentType);
        $hasFile = filled($record?->file_path) || (is_string($legacyPath) && mb_trim($legacyPath) !== '');

        if (! $hasFile) {
            return response()->json([
                'error' => true,
                'message' => 'No uploaded document exists for this slot.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $this->documentService->removeFixed($student, $documentType, $user);

        /** @var Student $freshStudent */
        $freshStudent = $this->resolveStudent($user) ?? $student;
        $label = $this->documentService->labelFor($documentType, $freshStudent->student_type?->value, $freshStudent->school_id);

        return response()->json([
            'message' => "{$label} removed from your records.",
            'data' => $this->buildPayload($freshStudent),
        ]);
    }

    public function download(Request $request, string $documentType): StreamedResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403, 'Student access is required.');

        $student = $this->resolveStudent($user);
        abort_unless($student instanceof Student, 404, 'Student record not found.');

        if (! in_array($documentType, DocumentLocation::DOCUMENT_FIELDS, true)) {
            abort(404, 'Invalid document type.');
        }

        $resolved = $this->documentService->resolveFixedFile($student, $documentType);
        abort_if($resolved === null, 404, 'Document not found.');

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ];

        if ($request->boolean('preview')) {
            return Storage::disk($resolved['disk'])->response($resolved['path'], $resolved['filename'], $headers);
        }

        return Storage::disk($resolved['disk'])->download($resolved['path'], $resolved['filename'], $headers);
    }

    /**
     * @return array{
     *     student: array<string, mixed>,
     *     summary: array<string, mixed>,
     *     documents: list<array<string, mixed>>
     * }
     */
    private function buildPayload(Student $student): array
    {
        $dossier = $this->documentService->dossierFor($student, forStudentPortal: true);
        $rawSlots = is_array($dossier['slots'] ?? null) ? $dossier['slots'] : [];
        $rawSummary = is_array($dossier['summary'] ?? null) ? $dossier['summary'] : [];

        $documents = [];
        $uploadedCount = 0;

        foreach ($rawSlots as $slot) {
            if (! is_array($slot)) {
                continue;
            }

            $key = (string) ($slot['key'] ?? '');
            if ($key === '') {
                continue;
            }

            $hasFile = (bool) ($slot['has_file'] ?? false);
            $status = (string) ($slot['status'] ?? StudentDocumentRecord::StatusMissing);
            $fileRevision = is_string($slot['file_revision'] ?? null) && $slot['file_revision'] !== ''
                ? $slot['file_revision']
                : null;

            if ($hasFile) {
                $uploadedCount++;
            }

            $downloadUrl = null;
            $previewUrl = null;
            if ($hasFile) {
                $downloadUrl = route('api.v1.student.documents.file', ['documentType' => $key]);
                $previewParams = ['documentType' => $key, 'preview' => 1];
                if ($fileRevision !== null) {
                    $previewParams['v'] = $fileRevision;
                }
                $previewUrl = route('api.v1.student.documents.file', $previewParams);
            }

            $documents[] = [
                'key' => $key,
                'label' => (string) ($slot['label'] ?? $key),
                'short_label' => (string) ($slot['short_label'] ?? $slot['label'] ?? $key),
                'description' => (string) ($slot['description'] ?? ''),
                'accepted' => (string) ($slot['accepted'] ?? 'PDF, JPG, PNG, or WebP up to 5 MB'),
                'required' => (bool) ($slot['required'] ?? false),
                'image_only' => (bool) ($slot['image_only'] ?? false),
                'status' => $status,
                'is_compliant' => (bool) ($slot['is_compliant'] ?? false),
                'has_file' => $hasFile,
                'can_delete' => $hasFile && ! in_array($status, StudentDocumentRecord::COMPLIANT_STATUSES, true),
                'file_revision' => $fileRevision,
                'file_name' => $slot['file_name'] ?? null,
                'mime_type' => $slot['mime_type'] ?? null,
                'file_size' => isset($slot['file_size']) ? (int) $slot['file_size'] : null,
                'uploaded_at' => $slot['uploaded_at'] ?? null,
                'uploaded_at_label' => $slot['uploaded_at_label'] ?? null,
                'verified_at' => $slot['verified_at'] ?? null,
                'verified_at_label' => $slot['verified_at_label'] ?? null,
                'verifier_name' => $slot['verifier_name'] ?? null,
                'rejection_reason' => $slot['rejection_reason'] ?? null,
                'waiver_reason' => $slot['waiver_reason'] ?? null,
                'notes' => $slot['notes'] ?? null,
                'expires_at' => $slot['expires_at'] ?? null,
                'download_url' => $downloadUrl,
                'preview_url' => $previewUrl,
            ];
        }

        $courseLabel = $student->Course?->title
            ?? $student->Course?->code
            ?? $student->shsStrand?->strand_name;

        return [
            'student' => [
                'id' => $student->id,
                'student_id' => $student->student_id,
                'full_name' => $student->full_name,
                'course' => $courseLabel,
                'academic_year' => $student->academic_year,
            ],
            'summary' => [
                'total_slots' => count($documents),
                'total_required' => (int) ($rawSummary['total_required'] ?? 0),
                'uploaded_count' => $uploadedCount,
                'compliant_count' => (int) ($rawSummary['compliant_count'] ?? 0),
                'verified_count' => (int) ($rawSummary['verified_count'] ?? 0),
                'physical_count' => (int) ($rawSummary['physical_count'] ?? 0),
                'waived_count' => (int) ($rawSummary['waived_count'] ?? 0),
                'pending_review_count' => (int) ($rawSummary['pending_review_count'] ?? 0),
                'rejected_count' => (int) ($rawSummary['rejected_count'] ?? 0),
                'missing_count' => (int) ($rawSummary['missing_count'] ?? 0),
                'compliance_percent' => (int) ($rawSummary['compliance_percent'] ?? 0),
                'is_complete' => (bool) ($rawSummary['is_complete'] ?? false),
            ],
            'documents' => $documents,
        ];
    }

    private function resolveStudent(User $user): ?Student
    {
        $email = mb_strtolower(mb_trim((string) $user->email));

        return Student::withoutSchoolScope()
            ->with([
                'Course' => static fn ($query) => $query->withoutSchoolScope(),
                'shsStrand',
                'DocumentLocation',
            ])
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
