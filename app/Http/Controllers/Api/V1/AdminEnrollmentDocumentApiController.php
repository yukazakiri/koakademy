<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\FinancialDocumentStatus;
use App\Enums\FinancialDocumentType;
use App\Enums\UserRole;
use App\Http\Controllers\AdministratorRegistrarDocumentController;
use App\Http\Controllers\Controller;
use App\Jobs\GenerateAssessmentPdfJob;
use App\Models\DocumentLocation;
use App\Models\EnrollmentRequirement;
use App\Models\FinancialDocumentIssuance;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\User;
use App\Services\AssessmentPdfDownloadService;
use App\Services\Documents\DocumentTemplateRegistry;
use App\Services\EnrollmentPipelineService;
use App\Services\FinancialDocumentService;
use App\Services\FinancialDocumentViewDataService;
use App\Services\GeneralSettingsService;
use App\Services\PdfGenerationService;
use App\Services\RegistrarDocumentIssuanceService;
use App\Services\StudentDocumentService;
use App\Support\PrivateExportStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\LaravelPdf\Enums\Format;
use Spatie\LaravelPdf\Facades\Pdf;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class AdminEnrollmentDocumentApiController extends Controller
{
    public function __construct(
        private readonly AssessmentPdfDownloadService $assessmentPdfDownloadService,
        private readonly GeneralSettingsService $generalSettingsService,
        private readonly EnrollmentPipelineService $enrollmentPipelineService,
        private readonly PdfGenerationService $pdfGenerationService,
        private readonly RegistrarDocumentIssuanceService $registrarDocumentIssuanceService,
        private readonly FinancialDocumentService $financialDocumentService,
        private readonly FinancialDocumentViewDataService $financialDocumentViewDataService,
        private readonly StudentDocumentService $studentDocumentService,
    ) {}

    public function assessment(Request $request, StudentEnrollment $enrollment): Response|JsonResponse
    {
        $actor = $this->requireEnrollmentStaff($request);
        if (! $actor instanceof User) {
            return $this->forbidden();
        }
        if (! $this->canAccessSchool($actor, $enrollment->school_id)) {
            return $this->forbidden('You do not have access to this school enrollment.');
        }

        $resourceId = $request->filled('resource') && is_numeric($request->input('resource'))
            ? (int) $request->input('resource')
            : null;

        $response = $this->assessmentPdfDownloadService->download($enrollment, $resourceId);
        $resolvedTemplate = app(DocumentTemplateRegistry::class)->resolve('assessment_form');

        if (! $response->headers->has('X-Document-Template')) {
            $response->headers->set('X-Document-Template', $resolvedTemplate['header_value']);
        }

        if ($request->string('disposition')->toString() === 'inline' || $request->boolean('preview')) {
            $currentDisposition = (string) $response->headers->get('Content-Disposition', 'attachment; filename="assessment.pdf"');
            $response->headers->set('Content-Disposition', preg_replace('/^attachment/i', 'inline', $currentDisposition) ?: $currentDisposition);
        }

        if (function_exists('activity')) {
            activity('document_issuance')
                ->causedBy($actor)
                ->performedOn($enrollment)
                ->event('downloaded')
                ->withProperties([
                    'school_id' => $enrollment->school_id,
                    'student_id' => $enrollment->student_id,
                    'student_enrollment_id' => $enrollment->id,
                    'document_type' => 'assessment_form',
                    'template_provider' => $resolvedTemplate['provider_key'],
                    'template_key' => $resolvedTemplate['template_key'],
                    'template_revision' => $resolvedTemplate['revision'],
                    'disposition' => $request->boolean('preview') || $request->string('disposition')->toString() === 'inline' ? 'inline' : 'attachment',
                ])
                ->log('Downloaded enrollment assessment PDF');
        }

        return $response;
    }

    public function regenerateAssessment(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $actor = $this->requireEnrollmentStaff($request);
        if (! $actor instanceof User) {
            return $this->forbidden();
        }
        if (! $this->canAccessSchool($actor, $enrollment->school_id)) {
            return $this->forbidden('You do not have access to this school enrollment.');
        }

        $resolvedTemplate = app(DocumentTemplateRegistry::class)->resolve('assessment_form');

        GenerateAssessmentPdfJob::dispatch($enrollment, uniqid('pdf_', true), true, true);

        if (function_exists('activity')) {
            activity('document_issuance')
                ->causedBy($actor)
                ->performedOn($enrollment)
                ->event('regenerated')
                ->withProperties([
                    'school_id' => $enrollment->school_id,
                    'student_id' => $enrollment->student_id,
                    'student_enrollment_id' => $enrollment->id,
                    'document_type' => 'assessment_form',
                    'template_provider' => $resolvedTemplate['provider_key'],
                    'template_key' => $resolvedTemplate['template_key'],
                    'template_revision' => $resolvedTemplate['revision'],
                ])
                ->log('Queued enrollment assessment PDF regeneration');
        }

        return response()->json([
            'message' => 'Assessment PDF regeneration has been queued.',
            'template' => $resolvedTemplate['header_value'],
        ], 202);
    }

    public function cor(Request $request, StudentEnrollment $enrollment): BinaryFileResponse|JsonResponse
    {
        return $this->streamRegistrarDocument($request, $enrollment, 'certificate_of_enrollment', 'full_certificate', ['full_certificate', 'verification_letter', 'units_certificate']);
    }

    public function registrationForm(Request $request, StudentEnrollment $enrollment): BinaryFileResponse|JsonResponse
    {
        return $this->streamRegistrarDocument($request, $enrollment, 'registration_form', 'student_copy', ['student_copy', 'adviser_copy', 'receipt_copy']);
    }

    public function gradeReport(Request $request, StudentEnrollment $enrollment): BinaryFileResponse|JsonResponse
    {
        return $this->streamRegistrarDocument($request, $enrollment, 'grade_report', 'official_record', ['official_record', 'transcript_style', 'grade_slip']);
    }

    public function receipt(Request $request, StudentEnrollment $enrollment, int $transactionId): Response|JsonResponse
    {
        $actor = $this->requireEnrollmentStaff($request);
        if (! $actor instanceof User) {
            return $this->forbidden();
        }
        if (! $this->canAccessSchool($actor, $enrollment->school_id)) {
            return $this->forbidden('You do not have access to this school enrollment.');
        }

        $tuitionId = $enrollment->studentTuition()->value('id');
        $studentTransaction = StudentTransaction::query()
            ->where('student_id', $enrollment->student_id)
            ->where(function ($query) use ($transactionId): void {
                $query->where('id', $transactionId)
                    ->orWhere('transaction_id', $transactionId);
            })
            ->where(function ($scope) use ($enrollment, $tuitionId): void {
                $scope->where('student_enrollment_id', $enrollment->id);
                if ($tuitionId !== null) {
                    $scope->orWhereHas('transaction.paymentAllocations', static function ($alloc) use ($tuitionId): void {
                        $alloc->where('target_type', 'assessment')
                            ->where('student_tuition_id', $tuitionId);
                    });
                }
                $scope->orWhere(function ($legacy) use ($enrollment): void {
                    $legacy->whereNull('student_enrollment_id')
                        ->whereHas('transaction', static function ($tx) use ($enrollment): void {
                            $tx->forAcademicPeriod((string) $enrollment->school_year, (int) $enrollment->semester);
                        });
                });
            })
            ->latest('id')
            ->first();

        if (! $studentTransaction instanceof StudentTransaction) {
            return response()->json([
                'error' => true,
                'message' => 'Payment transaction not found for this enrollment.',
            ], 404);
        }

        $issuance = FinancialDocumentIssuance::query()
            ->where('type', FinancialDocumentType::Receipt->value)
            ->where('transaction_id', $studentTransaction->transaction_id)
            ->first();

        if (! $issuance instanceof FinancialDocumentIssuance) {
            $issuance = $this->financialDocumentService->issueReceipt($studentTransaction, autoDeliver: false);
        }

        if (! $issuance instanceof FinancialDocumentIssuance || $issuance->status === FinancialDocumentStatus::Revoked) {
            return response()->json([
                'error' => true,
                'message' => 'Official eReceipt is not available for this payment.',
            ], 404);
        }

        try {
            $pdfBytes = $this->ensureReceiptPdfBytes($issuance);
        } catch (Throwable $throwable) {
            return response()->json([
                'error' => true,
                'message' => 'Official eReceipt PDF could not be generated right now: '.$throwable->getMessage(),
            ], 503);
        }

        $resolvedTemplate = app(DocumentTemplateRegistry::class)->resolve('official_receipt');

        $filename = mb_strtolower($issuance->document_number).'.pdf';
        $disposition = ($request->string('disposition')->toString() === 'inline' || $request->boolean('preview'))
            ? 'inline'
            : 'attachment';

        if (function_exists('activity')) {
            activity('document_issuance')
                ->causedBy($actor)
                ->performedOn($issuance)
                ->event('downloaded')
                ->withProperties([
                    'school_id' => $enrollment->school_id,
                    'student_id' => $enrollment->student_id,
                    'student_enrollment_id' => $enrollment->id,
                    'document_number' => $issuance->document_number,
                    'document_type' => 'official_receipt',
                    'template_provider' => $resolvedTemplate['provider_key'],
                    'template_key' => $resolvedTemplate['template_key'],
                    'template_revision' => $resolvedTemplate['revision'],
                ])
                ->log("Downloaded official eReceipt {$issuance->document_number}");
        }

        return response($pdfBytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Document-Number' => $issuance->document_number,
            'X-Document-Template' => $resolvedTemplate['header_value'],
        ]);
    }

    public function requirementDocument(
        Request $request,
        StudentEnrollment $enrollment,
        EnrollmentRequirement $requirement,
    ): StreamedResponse|JsonResponse {
        $actor = $this->requireEnrollmentStaff($request);
        if (! $actor instanceof User) {
            return $this->forbidden();
        }
        if (! $this->canAccessSchool($actor, $enrollment->school_id)) {
            return $this->forbidden('You do not have access to this school enrollment.');
        }
        if ((int) $requirement->student_enrollment_id !== (int) $enrollment->id) {
            return response()->json(['error' => true, 'message' => 'Requirement does not belong to this enrollment.'], 404);
        }

        $rawPath = (string) ($requirement->evidence_path ?? '');
        if ($rawPath === '') {
            return response()->json(['error' => true, 'message' => 'No document has been uploaded for this requirement.'], 404);
        }

        $disk = PrivateExportStorage::locate($rawPath, PrivateExportStorage::candidateDisks());
        if ($disk === null) {
            return response()->json(['error' => true, 'message' => 'Requirement document file could not be found.'], 404);
        }

        $path = $rawPath;
        if ($disk === 'public') {
            $relocated = PrivateExportStorage::relocateFromPublicDisk($path);
            if ($relocated !== null) {
                $disk = PrivateExportStorage::disk();
                $path = $relocated;
            }
        }

        $filename = basename($path);
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ];

        return $request->boolean('preview')
            ? Storage::disk($disk)->response($path, $filename, $headers)
            : Storage::disk($disk)->download($path, $filename, $headers);
    }

    public function studentFixedDocument(
        Request $request,
        Student $student,
        string $documentType,
    ): StreamedResponse|JsonResponse {
        $actor = $this->requireEnrollmentStaff($request);
        if (! $actor instanceof User) {
            return $this->forbidden();
        }
        if (! $this->canAccessSchool($actor, $student->school_id)) {
            return $this->forbidden('You do not have access to this student record.');
        }
        if (! in_array($documentType, DocumentLocation::DOCUMENT_FIELDS, true)) {
            return response()->json(['error' => true, 'message' => 'Invalid document type.'], 422);
        }

        $resolved = $this->studentDocumentService->resolveFixedFile($student, $documentType);
        if ($resolved === null) {
            return response()->json(['error' => true, 'message' => 'Document file not found for this student.'], 404);
        }

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ];

        return $request->boolean('preview')
            ? Storage::disk($resolved['disk'])->response($resolved['path'], $resolved['filename'], $headers)
            : Storage::disk($resolved['disk'])->download($resolved['path'], $resolved['filename'], $headers);
    }

    public function studentDocumentsZip(Request $request, Student $student): BinaryFileResponse|JsonResponse
    {
        $actor = $this->requireEnrollmentStaff($request);
        if (! $actor instanceof User) {
            return $this->forbidden();
        }
        if (! $this->canAccessSchool($actor, $student->school_id)) {
            return $this->forbidden('You do not have access to this student record.');
        }

        $tempPath = $this->studentDocumentService->createDossierZip($student);
        if ($tempPath === null) {
            return response()->json(['error' => true, 'message' => 'This student has no uploaded documents to export.'], 404);
        }

        $slug = Str::slug((string) ($student->student_id ?: $student->id));

        return response()->download($tempPath, "student-documents-{$slug}.zip", [
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend(true);
    }

    /**
     * @param  list<string>  $allowedVariants
     */
    private function streamRegistrarDocument(
        Request $request,
        StudentEnrollment $enrollment,
        string $template,
        string $defaultVariant,
        array $allowedVariants,
    ): BinaryFileResponse|JsonResponse {
        $actor = $this->requireEnrollmentStaff($request);
        if (! $actor instanceof User) {
            return $this->forbidden();
        }
        if (! $this->canAccessSchool($actor, $enrollment->school_id)) {
            return $this->forbidden('You do not have access to this school enrollment.');
        }

        $variant = mb_trim((string) ($request->query('variant') ?: $defaultVariant));
        if (! in_array($variant, $allowedVariants, true)) {
            return response()->json([
                'error' => true,
                'message' => 'Invalid document variant requested.',
            ], 422);
        }

        $purpose = $request->filled('purpose') ? mb_substr((string) $request->query('purpose'), 0, 160) : null;

        try {
            $webController = app(AdministratorRegistrarDocumentController::class);
            $payload = $webController->buildDocumentPayload(
                [
                    'template' => $template,
                    'variant' => $variant,
                    'student_id' => (int) $enrollment->student_id,
                    'enrollment_id' => (int) $enrollment->id,
                    'purpose' => $purpose,
                ],
                $this->generalSettingsService,
                $this->enrollmentPipelineService,
                $actor,
            );
        } catch (ValidationException $e) {
            return response()->json([
                'error' => true,
                'message' => collect($e->errors())->flatten()->first() ?? 'Document cannot be generated for this enrollment.',
                'errors' => $e->errors(),
            ], 422);
        }

        $resolvedTemplate = app(DocumentTemplateRegistry::class)->resolve($template);
        $payload['template_config'] = $resolvedTemplate;

        $student = Student::query()->findOrFail($enrollment->student_id);
        $verification = $this->registrarDocumentIssuanceService->issue(
            student: $student,
            enrollment: $enrollment,
            actor: $actor,
            template: $template,
            variant: $variant,
            payload: $payload,
            purpose: $purpose,
        );
        $payload['verification'] = [
            'document_number' => $verification['document_number'],
            'verification_code' => $verification['verification_code'],
            'verification_url' => $verification['verification_url'],
            'qr_code' => $verification['qr_code'],
        ];

        $temporaryPath = tempnam(sys_get_temp_dir(), 'registrar_api_doc_');
        if ($temporaryPath === false) {
            throw new RuntimeException('Unable to create temporary registrar document file.');
        }

        $this->pdfGenerationService->generatePdfFromView(
            $resolvedTemplate['view'],
            ['data' => $payload],
            $temporaryPath,
            $resolvedTemplate['pdf_options'],
        );

        $studentNumber = Str::slug((string) data_get($payload, 'student.student_number', 'student'));
        $filename = sprintf('%s-%s-%s.pdf', mb_strtolower($verification['document_number']), $variant, $studentNumber);
        $disposition = ($request->string('disposition')->toString() === 'inline' || $request->boolean('preview'))
            ? 'inline'
            : 'attachment';

        return response()->file($temporaryPath, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Document-Number' => $verification['document_number'],
            'X-Document-Template' => $resolvedTemplate['header_value'],
        ])->deleteFileAfterSend(true);
    }

    private function ensureReceiptPdfBytes(FinancialDocumentIssuance $issuance): string
    {
        if (
            is_string($issuance->disk)
            && $issuance->disk !== ''
            && is_string($issuance->pdf_path)
            && $issuance->pdf_path !== ''
            && Storage::disk($issuance->disk)->exists($issuance->pdf_path)
        ) {
            $pdfBytes = Storage::disk($issuance->disk)->get($issuance->pdf_path);
            if (
                is_string($pdfBytes)
                && is_string($issuance->pdf_checksum)
                && $issuance->pdf_checksum !== ''
                && hash_equals($issuance->pdf_checksum, hash('sha256', $pdfBytes))
            ) {
                return $pdfBytes;
            }
        }

        $document = $this->financialDocumentViewDataService->build($issuance);
        $formatName = (string) data_get($document, 'template.pdf_options.format', 'A4');
        $format = Format::tryFrom($formatName) ?? Format::A4;
        $pdfBytes = base64_decode(
            Pdf::view((string) data_get($document, 'template.view', 'pdf.financial-document-receipt'), ['financialDocument' => $document])
                ->format($format)
                ->base64(),
            true,
        );

        if ($pdfBytes === false || $pdfBytes === '') {
            throw new RuntimeException('Unable to render official eReceipt PDF.');
        }

        $disk = 'private';
        $path = sprintf('financial-documents/%s/%s.pdf', $issuance->type->value, $issuance->uuid);

        if (Storage::disk($disk)->put($path, $pdfBytes)) {
            $issuance->update([
                'disk' => $disk,
                'pdf_path' => $path,
                'pdf_checksum' => hash('sha256', $pdfBytes),
            ]);
        }

        return $pdfBytes;
    }

    private function requireEnrollmentStaff(Request $request): ?User
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->canAccessAdminPortal()) {
            return null;
        }

        if ($user->role?->isAdministrative() ?? false) {
            return $user;
        }

        $allowed = [
            UserRole::Developer->value,
            UserRole::SuperAdmin->value,
            UserRole::Admin->value,
            UserRole::Registrar->value,
            UserRole::AssistantRegistrar->value,
            UserRole::Cashier->value,
            UserRole::AccountingOfficer->value,
            UserRole::BursarOfficer->value,
            UserRole::Dean->value,
            UserRole::DepartmentHead->value,
        ];

        $roleValue = $user->role instanceof UserRole ? $user->role->value : (string) $user->role;

        return in_array($roleValue, $allowed, true) ? $user : null;
    }

    private function canAccessSchool(User $actor, mixed $schoolId): bool
    {
        if (
            $actor->hasRole(['super_admin', 'developer'])
            || $actor->role === UserRole::SuperAdmin
            || $actor->role === UserRole::Developer
            || $schoolId === null
            || $actor->school_id === null
        ) {
            return true;
        }

        return (int) $actor->school_id === (int) $schoolId;
    }

    private function forbidden(string $message = 'Administrator access required.'): JsonResponse
    {
        return response()->json(['error' => true, 'message' => $message], 403);
    }
}
