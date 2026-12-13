<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RegistrarDocumentIssuance;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Documents\DocumentTemplateRegistry;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

final class RegistrarDocumentIssuanceService
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     issuance: RegistrarDocumentIssuance,
     *     document_number: string,
     *     verification_code: string,
     *     verification_url: string,
     *     qr_code: string
     * }
     */
    public function issue(
        Student $student,
        ?StudentEnrollment $enrollment,
        ?User $actor,
        string $template,
        string $variant,
        array $payload,
        ?string $purpose = null,
    ): array {
        $uuid = (string) Str::uuid();
        $token = Str::random(48);
        $prefix = match ($template) {
            'certificate_of_enrollment' => 'COR',
            'registration_form' => 'REG',
            'grade_report' => 'GRD',
            default => 'DOC',
        };
        $hex = mb_strtoupper(mb_substr(str_replace('-', '', $uuid), 0, 10));
        $documentNumber = sprintf('%s-%s-%s', $prefix, now()->format('Ymd'), $hex);

        $resolvedTemplate = is_array($payload['template_config'] ?? null)
            ? $payload['template_config']
            : app(DocumentTemplateRegistry::class)->resolve($template);

        $snapshot = [
            'document_number' => $documentNumber,
            'template' => $template,
            'variant' => $variant,
            'template_provider' => (string) ($resolvedTemplate['provider_key'] ?? 'koakademy_builtin'),
            'template_key' => (string) ($resolvedTemplate['template_key'] ?? 'koakademy_assessment'),
            'template_version' => (string) ($resolvedTemplate['version'] ?? '1.0.0'),
            'template_revision' => (int) ($resolvedTemplate['revision'] ?? 1),
            'purpose' => $purpose,
            'school' => [
                'name' => (string) data_get($payload, 'school.name', ''),
            ],
            'student' => [
                'id' => $student->id,
                'student_number' => (string) data_get($payload, 'student.student_number', $student->student_id ?? ''),
                'full_name' => (string) data_get($payload, 'student.full_name', $student->full_name ?? ''),
                'course_code' => (string) data_get($payload, 'student.course_code', ''),
                'year_level' => data_get($payload, 'student.year_level'),
            ],
            'enrollment' => [
                'id' => $enrollment?->id,
                'school_year' => (string) data_get($payload, 'enrollment.school_year', ''),
                'semester' => data_get($payload, 'enrollment.semester'),
                'semester_label' => (string) data_get($payload, 'enrollment.semester_label', ''),
                'status' => (string) data_get($payload, 'enrollment.status', ''),
                'total_units' => (float) data_get($payload, 'enrollment.total_units', 0),
                'subjects_count' => count((array) data_get($payload, 'enrollment.subjects', [])),
            ],
        ];

        $signature = $this->signSnapshot($snapshot);

        $issuance = RegistrarDocumentIssuance::query()->create([
            'uuid' => $uuid,
            'school_id' => $enrollment?->school_id ?? $student->school_id,
            'student_id' => $student->id,
            'student_enrollment_id' => $enrollment?->id,
            'issued_by' => $actor?->id,
            'template' => $template,
            'variant' => $variant,
            'document_number' => $documentNumber,
            'verification_token_hash' => hash('sha256', $token),
            'integrity_signature' => $signature,
            'snapshot' => $snapshot,
            'purpose' => $purpose,
            'issued_at' => now(),
        ]);

        $verificationUrl = URL::route('registrar-documents.verify', ['token' => $token]);

        if (function_exists('activity')) {
            $logger = activity('document_issuance')
                ->performedOn($issuance)
                ->event('issued')
                ->withProperties([
                    'school_id' => $issuance->school_id,
                    'student_id' => $issuance->student_id,
                    'student_enrollment_id' => $issuance->student_enrollment_id,
                    'document_number' => $documentNumber,
                    'document_type' => $template,
                    'variant' => $variant,
                    'template_provider' => $snapshot['template_provider'],
                    'template_key' => $snapshot['template_key'],
                    'template_version' => $snapshot['template_version'],
                    'template_revision' => $snapshot['template_revision'],
                    'purpose' => $purpose,
                ]);

            if ($actor instanceof User) {
                $logger->causedBy($actor);
            }

            $logger->log("Issued {$template} document {$documentNumber}");
        }

        return [
            'issuance' => $issuance,
            'document_number' => $documentNumber,
            'verification_code' => mb_strtoupper(mb_substr(str_replace('-', '', $uuid), 0, 12)),
            'verification_url' => $verificationUrl,
            'qr_code' => $this->generateQrDataUri($verificationUrl),
        ];
    }

    public function hasValidIntegrity(RegistrarDocumentIssuance $issuance): bool
    {
        $snapshot = is_array($issuance->snapshot) ? $issuance->snapshot : [];
        $canonical = $this->canonicalJson($snapshot);
        $stored = (string) $issuance->integrity_signature;

        foreach ($this->signingKeys() as $key) {
            if (hash_equals(hash_hmac('sha256', $canonical, $key), $stored)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function signSnapshot(array $snapshot): string
    {
        $canonical = $this->canonicalJson($snapshot);
        $key = (string) config('app.key', '');

        return hash_hmac('sha256', $canonical, $key);
    }

    /**
     * @return list<string>
     */
    private function signingKeys(): array
    {
        $keys = [(string) config('app.key', '')];
        $previous = config('app.previous_keys', []);
        if (is_array($previous)) {
            foreach ($previous as $k) {
                if (is_string($k) && $k !== '') {
                    $keys[] = $k;
                }
            }
        }

        return array_values(array_filter(array_unique($keys), static fn (string $k): bool => $k !== ''));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function canonicalJson(array $data): string
    {
        $sorted = $this->recursiveKeySort($data);

        return (string) json_encode($sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function recursiveKeySort(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->recursiveKeySort($value);
            }
        }

        return $data;
    }

    private function generateQrDataUri(string $url): string
    {
        try {
            $result = (new Builder(
                writer: new PngWriter,
                data: $url,
                encoding: new Encoding('UTF-8'),
                errorCorrectionLevel: ErrorCorrectionLevel::Medium,
                size: 240,
                margin: 4,
            ))->build();

            return 'data:image/png;base64,'.base64_encode($result->getString());
        } catch (Throwable) {
            return '';
        }
    }
}
