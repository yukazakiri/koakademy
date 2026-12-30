<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Models\AssessmentExport;
use App\Models\Classes;
use App\Models\FinancialDocumentIssuance;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class SensitiveAccess
{
    /**
     * Explicitly reviewed HTTP endpoints. Do not infer sensitivity from route
     * substrings or persist a user's query, document contents or search term.
     *
     * @var array<string, array{0: string, 1?: string, 2?: class-string<Model>}>
     */
    private const array ROUTES = [
        'administrators.students.show' => ['student_profile_viewed', 'student', Student::class],
        'administrators.students.edit' => ['student_profile_viewed', 'student', Student::class],
        'administrators.students.current-enrollment' => ['student_enrollment_viewed', 'student', Student::class],
        'administrators.enrollments.applicants.show' => ['student_profile_viewed', 'student', Student::class],
        'administrators.students.documents.index' => ['student_documents_viewed', 'student', Student::class],
        'administrators.students.documents.dossier' => ['student_documents_viewed', 'student', Student::class],
        'administrators.students.documents.fixed.show' => ['student_document_response', 'student', Student::class],
        'administrators.students.documents.dynamic.show' => ['student_document_response', 'student', Student::class],
        'administrators.students.documents.export-zip' => ['student_documents_export_response', 'student', Student::class],
        'administrators.students.signature.show' => ['student_signature_viewed', 'student', Student::class],
        'administrators.students.tuition.soa' => ['statement_of_account_response', 'student', Student::class],
        'administrators.finance.api.student-transactions' => ['student_finance_viewed', 'student', Student::class],
        'administrators.finance.documents.download' => ['financial_document_response', 'issuance', FinancialDocumentIssuance::class],
        'administrators.enrollments.assessment-download' => ['enrollment_assessment_response', 'enrollment', StudentEnrollment::class],
        'administrators.classes.export-student-list' => ['class_list_export_response', 'class', Classes::class],
        'administrators.registrar.analytics.export' => ['registrar_report_export_response'],
        'administrators.registrar.reports.regulatory.export' => ['regulatory_report_export_response'],
        'administrators.registrar.reports.ched.export' => ['regulatory_report_export_response'],
        'administrators.registrar.documents.pdf' => ['registrar_document_response'],
        'api.v1.admin.records.students.show' => ['student_profile_viewed', 'student', Student::class],
        'api.v1.admin.records.students.payment-assessments.index' => ['student_finance_viewed', 'student', Student::class],
        'api.v1.admin.records.students.cashier-context' => ['student_finance_viewed', 'student', Student::class],
        'api.v1.admin.students.tor' => ['transcript_response', 'student', Student::class],
        'api.v1.admin.students.soa' => ['statement_of_account_response', 'student', Student::class],
        'api.v1.admin.students.documents.dossier' => ['student_documents_viewed', 'student', Student::class],
        'api.v1.admin.students.documents.fixed.file' => ['student_document_response', 'student', Student::class],
        'api.v1.admin.students.documents.dynamic.show' => ['student_document_response', 'student', Student::class],
        'api.v1.admin.students.documents.export-zip' => ['student_documents_export_response', 'student', Student::class],
        'api.v1.admin.students.id-card.signature.show' => ['student_signature_viewed', 'student', Student::class],
        'api.v1.admin.reports.regulatory.export' => ['regulatory_report_export_requested'],
        'api.v1.admin.reports.exports.download' => ['regulatory_report_export_response', 'assessmentExport', AssessmentExport::class],
        'api.v1.admin.reports.financial-audit' => ['financial_report_viewed'],
        'api.v1.admin.reports.academic-census' => ['academic_report_viewed'],
        'api.v1.admin.reports.consolidated' => ['academic_report_viewed'],
    ];

    /** @param array<string, int|string> $metadata */
    public static function record(User $actor, string $event, ?Model $subject = null, array $metadata = []): void
    {
        try {
            $logger = activity('sensitive-access')->causedBy($actor)->event($event)
                ->withProperties(['action' => $event, ...$metadata]);
            if ($subject !== null) {
                $logger->performedOn($subject);
            }
            $logger->log('Sensitive record access response');
        } catch (Throwable $exception) {
            // The HTTP response may already have been sent. Alert operations
            // without leaking the underlying query, record contents or error.
            Log::warning('sensitive_access.audit_failed', ['exception_type' => $exception::class]);
        }
    }

    public static function recordHttp(Request $request, Response $response): void
    {
        $route = $request->route()?->getName();
        $rule = is_string($route) ? (self::ROUTES[$route] ?? null) : null;
        if ($rule === null || $response->getStatusCode() < 200 || $response->getStatusCode() >= 300 || $request->isMethod('HEAD')) {
            return;
        }

        try {
            $actor = $request->user();
            if (! $actor instanceof User) {
                return;
            }

            $subject = null;
            $metadata = ['http_status' => $response->getStatusCode()];
            if (isset($rule[1], $rule[2])) {
                $parameter = $request->route($rule[1]);
                $class = $rule[2];
                if ($parameter instanceof $class) {
                    $subject = $parameter;
                } elseif (is_int($parameter) || (is_string($parameter) && ctype_digit($parameter))) {
                    // Resolve only allowlisted internal identifiers using the
                    // current authorized scope, never a raw search argument.
                    $subject = $class::query()->find($parameter);
                }

                if ($subject instanceof FinancialDocumentIssuance) {
                    $metadata['financial_document_id'] = (int) $subject->getKey();
                    $subject = $subject->student;
                }
            }
            self::record($actor, $rule[0], $subject, $metadata);
        } catch (Throwable $exception) {
            Log::warning('sensitive_access.resolve_failed', ['exception_type' => $exception::class]);
        }
    }
}
