<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\FinancialDocumentStatus;
use App\Enums\FinancialDocumentType;
use App\Http\Controllers\Controller;
use App\Jobs\GenerateStudentSoaPdfJob;
use App\Models\FinancialDocumentIssuance;
use App\Models\StatementOfAccountIssuance;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Services\FinancialDocumentService;
use App\Services\FinancialDocumentViewDataService;
use App\Services\GeneralSettingsService;
use App\Services\StatementOfAccountService;
use App\Services\StudentFinanceAccessService;
use App\Support\PrivateExportStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;
use Spatie\LaravelPdf\Enums\Format;
use Spatie\LaravelPdf\Facades\Pdf;
use Throwable;

final class StudentFinanceDocumentApiController extends Controller
{
    public function __construct(
        private readonly StudentFinanceAccessService $studentFinanceAccess,
        private readonly StatementOfAccountService $soaService,
        private readonly GeneralSettingsService $settings,
        private readonly FinancialDocumentService $financialDocuments,
        private readonly FinancialDocumentViewDataService $financialDocumentViewData,
    ) {}

    public function issueSoa(Request $request): JsonResponse
    {
        [$user, $student, $error] = $this->resolveAuthorizedStudent($request);
        if ($error instanceof JsonResponse) {
            return $error;
        }

        $validated = $request->validate([
            'school_year' => ['required', 'string', 'max:20'],
            'semester' => ['required', 'integer', Rule::in([1, 2, 3])],
        ]);

        $schoolYear = mb_trim((string) $validated['school_year']);
        $semester = (int) $validated['semester'];

        $result = $this->soaService->issue($student, $user, $schoolYear, $semester);
        $issuance = $result['issuance'];
        $filename = mb_strtolower($issuance->document_number).'.pdf';

        try {
            GenerateStudentSoaPdfJob::dispatchSync(
                $result['view_data'],
                $filename,
                (int) $user->id,
                $issuance->id,
            );
        } catch (Throwable $throwable) {
            Log::warning('Mobile official SOA PDF generation failed.', [
                'student_id' => $student->id,
                'issuance_id' => $issuance->id,
                'exception' => $throwable->getMessage(),
            ]);

            return response()->json([
                'error' => true,
                'message' => 'Official SOA PDF could not be generated right now. Please try again later.',
                'code' => 'PDF_GENERATION_FAILED',
            ], 503);
        }

        $issuance->refresh();

        return response()->json([
            'message' => 'Your official Statement of Account is ready to download.',
            'issuance' => [
                'uuid' => $issuance->uuid,
                'document_number' => $issuance->document_number,
                'status' => $issuance->status,
                'issued_at' => $issuance->issued_at?->format('F d, Y h:i A'),
                'verification_code' => (string) ($result['view_data']['verification_code'] ?? ''),
                'verification_url' => (string) ($result['view_data']['verification_url'] ?? ''),
                'download_url' => $issuance->status === 'ready'
                    ? route('api.v1.student.finance.soa.download', ['issuance' => $issuance->uuid])
                    : null,
            ],
        ], 201);
    }

    public function downloadSoa(Request $request, StatementOfAccountIssuance $issuance): Response|JsonResponse
    {
        [, $student, $error] = $this->resolveAuthorizedStudent($request);
        if ($error instanceof JsonResponse) {
            return $error;
        }

        abort_unless((int) $issuance->student_id === (int) $student->id, 403, 'You can only download your own Statement of Account.');

        if (
            $issuance->status !== 'ready'
            || ! is_string($issuance->disk)
            || $issuance->disk === ''
            || ! is_string($issuance->pdf_path)
            || $issuance->pdf_path === ''
            || ! Storage::disk($issuance->disk)->exists($issuance->pdf_path)
        ) {
            return response()->json([
                'error' => true,
                'message' => 'Official Statement of Account PDF is not ready yet.',
                'code' => 'SOA_NOT_READY',
            ], 404);
        }

        $bytes = Storage::disk($issuance->disk)->get($issuance->pdf_path);
        if (
            is_string($issuance->pdf_checksum)
            && $issuance->pdf_checksum !== ''
            && ! hash_equals($issuance->pdf_checksum, hash('sha256', $bytes))
        ) {
            return response()->json([
                'error' => true,
                'message' => 'Stored Statement of Account failed integrity verification.',
                'code' => 'INTEGRITY_ERROR',
            ], 409);
        }

        $downloadName = mb_strtolower($issuance->document_number).'.pdf';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$downloadName.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Document-Number' => $issuance->document_number,
        ]);
    }

    public function downloadAssessment(Request $request): Response|JsonResponse
    {
        [, $student, $error] = $this->resolveAuthorizedStudent($request);
        if ($error instanceof JsonResponse) {
            return $error;
        }

        $enrollmentId = $request->integer('enrollment_id');
        if ($enrollmentId > 0) {
            $enrollment = StudentEnrollment::withoutSchoolScope()->find($enrollmentId);
            if (! $enrollment instanceof StudentEnrollment) {
                return response()->json([
                    'error' => true,
                    'message' => 'Enrollment record not found.',
                    'code' => 'NOT_FOUND',
                ], 404);
            }
            abort_unless((int) $enrollment->student_id === (int) $student->id, 403, 'You can only download your own assessment form.');
        } else {
            $schoolYear = mb_trim((string) $request->input('school_year', $this->settings->getCurrentSchoolYearString()));
            $semester = (int) $request->input('semester', $this->settings->getCurrentSemester());

            $enrollment = StudentEnrollment::withoutSchoolScope()
                ->where('student_id', $student->id)
                ->where('school_year', $schoolYear)
                ->where('semester', $semester)
                ->latest('id')
                ->first();

            if (! $enrollment instanceof StudentEnrollment) {
                return response()->json([
                    'error' => true,
                    'message' => 'No enrollment record found for the selected term.',
                    'code' => 'ASSESSMENT_NOT_FOUND',
                ], 404);
            }
        }

        $resource = $enrollment->resources()
            ->where('type', 'assessment')
            ->latest('id')
            ->first();

        if ($resource === null || ! is_string($resource->file_path) || $resource->file_path === '') {
            return response()->json([
                'error' => true,
                'message' => 'Official Assessment Form PDF is not yet available for this term.',
                'code' => 'ASSESSMENT_NOT_FOUND',
            ], 404);
        }

        $disk = PrivateExportStorage::locate(
            $resource->file_path,
            PrivateExportStorage::candidateDisks(is_string($resource->disk) ? $resource->disk : null),
        );

        if ($disk === null) {
            return response()->json([
                'error' => true,
                'message' => 'Official Assessment Form PDF is not yet available for this term.',
                'code' => 'ASSESSMENT_NOT_FOUND',
            ], 404);
        }

        if ($disk === 'public' && PrivateExportStorage::relocateFromPublicDisk($resource->file_path)) {
            $disk = PrivateExportStorage::disk();
        }

        $contents = Storage::disk($disk)->get($resource->file_path);
        $mimeType = Storage::disk($disk)->mimeType($resource->file_path) ?: 'application/pdf';
        $downloadName = sprintf('Assessment_Form_%d.pdf', $enrollment->id);

        return response($contents, 200, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'attachment; filename="'.$downloadName.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function downloadReceipt(Request $request, Transaction $transaction): Response|JsonResponse
    {
        [, $student, $error] = $this->resolveAuthorizedStudent($request);
        if ($error instanceof JsonResponse) {
            return $error;
        }

        $studentTransaction = StudentTransaction::query()
            ->where('student_id', $student->id)
            ->where('transaction_id', $transaction->id)
            ->latest('id')
            ->first();

        abort_unless($studentTransaction instanceof StudentTransaction, 403, 'You can only download receipts for your own payments.');

        $issuance = FinancialDocumentIssuance::query()
            ->where('type', FinancialDocumentType::Receipt->value)
            ->where('transaction_id', $transaction->id)
            ->first();

        if (! $issuance instanceof FinancialDocumentIssuance) {
            $issuance = $this->financialDocuments->issueReceipt($studentTransaction, autoDeliver: false);
        }

        if (! $issuance instanceof FinancialDocumentIssuance || $issuance->status === FinancialDocumentStatus::Revoked) {
            return response()->json([
                'error' => true,
                'message' => 'Official eReceipt is not available for this payment.',
                'code' => 'RECEIPT_UNAVAILABLE',
            ], 404);
        }

        try {
            $pdfBytes = $this->ensureReceiptPdfBytes($issuance);
        } catch (Throwable $throwable) {
            Log::warning('Mobile official eReceipt PDF generation failed.', [
                'student_id' => $student->id,
                'transaction_id' => $transaction->id,
                'issuance_id' => $issuance->id,
                'exception' => $throwable->getMessage(),
            ]);

            return response()->json([
                'error' => true,
                'message' => 'Official eReceipt PDF could not be generated right now. Please try again later.',
                'code' => 'PDF_GENERATION_FAILED',
            ], 503);
        }

        $downloadName = mb_strtolower($issuance->document_number).'.pdf';

        return response($pdfBytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$downloadName.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Document-Number' => $issuance->document_number,
        ]);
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
                is_string($issuance->pdf_checksum)
                && $issuance->pdf_checksum !== ''
                && hash_equals($issuance->pdf_checksum, hash('sha256', $pdfBytes))
            ) {
                return $pdfBytes;
            }
        }

        $document = $this->financialDocumentViewData->build($issuance);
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

    /**
     * @return array{0: User|null, 1: Student|null, 2: JsonResponse|null}
     */
    private function resolveAuthorizedStudent(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403, 'Student access is required.');

        if (! $this->studentFinanceAccess->isEnabledForUser($user)) {
            return [$user, null, $this->studentFinanceAccess->disabledResponse()];
        }

        $email = mb_strtolower(mb_trim((string) $user->email));
        $student = Student::withoutSchoolScope()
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

        if (! $student instanceof Student) {
            return [$user, null, response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404)];
        }

        return [$user, $student, null];
    }
}
