<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\RegistrarDocumentIssuance;
use App\Services\RegistrarDocumentIssuanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class RegistrarDocumentVerificationController extends Controller
{
    public function __invoke(
        Request $request,
        string $token,
        RegistrarDocumentIssuanceService $service,
    ): JsonResponse|View {
        $issuance = RegistrarDocumentIssuance::query()
            ->where('verification_token_hash', hash('sha256', $token))
            ->first();

        if (! $issuance) {
            $payload = ['status' => 'invalid', 'document' => null];

            return $request->expectsJson()
                ? response()->json($payload, 404)
                : view('verify.registrar-document', $payload);
        }

        $integrityValid = $service->hasValidIntegrity($issuance);
        $status = $integrityValid
            ? ($issuance->revoked_at !== null ? 'revoked' : 'valid')
            : 'integrity_failed';
        $snapshot = is_array($issuance->snapshot) ? $issuance->snapshot : [];

        $document = [
            'document_number' => $issuance->document_number,
            'template' => $issuance->template,
            'variant' => $issuance->variant,
            'school' => (string) data_get($snapshot, 'school.name', ''),
            'student' => $this->maskName((string) data_get($snapshot, 'student.full_name', '')),
            'student_number' => $this->maskNumber((string) data_get($snapshot, 'student.student_number', '')),
            'course_code' => (string) data_get($snapshot, 'student.course_code', ''),
            'school_year' => (string) data_get($snapshot, 'enrollment.school_year', ''),
            'semester_label' => (string) data_get($snapshot, 'enrollment.semester_label', ''),
            'enrollment_status' => (string) data_get($snapshot, 'enrollment.status', ''),
            'total_units' => (float) data_get($snapshot, 'enrollment.total_units', 0),
            'issued_at' => $issuance->issued_at?->format('F d, Y h:i A'),
        ];

        $payload = ['status' => $status, 'document' => $document];

        return $request->expectsJson()
            ? response()->json($payload)
            : view('verify.registrar-document', $payload);
    }

    private function maskName(string $name): string
    {
        return collect(preg_split('/\s+/', mb_trim($name)) ?: [])
            ->filter(static fn (string $part): bool => $part !== '')
            ->map(static fn (string $part): string => mb_substr($part, 0, 1).str_repeat('*', max(2, mb_strlen($part) - 1)))
            ->implode(' ');
    }

    private function maskNumber(string $number): string
    {
        if (mb_strlen($number) <= 4) {
            return str_repeat('*', mb_strlen($number));
        }

        return mb_substr($number, 0, 2).str_repeat('*', mb_strlen($number) - 4).mb_substr($number, -2);
    }
}
