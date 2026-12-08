<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\AssessmentFormPdfRenderer;
use App\Models\StudentEnrollment;
use App\Services\Documents\DocumentTemplateRegistry;

final readonly class LaravelAssessmentFormPdfRenderer implements AssessmentFormPdfRenderer
{
    public function __construct(
        private AssessmentFormDataService $formData,
        private PdfGenerationService $pdfs,
        private ?DocumentTemplateRegistry $templates = null,
    ) {}

    public function render(StudentEnrollment $enrollment, string $outputPath): void
    {
        $registry = $this->templates ?? app(DocumentTemplateRegistry::class);
        $resolved = $registry->resolve('assessment_form');
        $viewData = $this->formData->buildViewData($enrollment);

        $viewData['template'] = $resolved;
        if (isset($viewData['assessment']) && is_array($viewData['assessment'])) {
            $viewData['assessment']['template'] = $resolved;
            $viewData['assessment']['signatories'] = $this->applySignatoryConfig(
                $viewData['assessment']['signatories'] ?? [],
                is_array($resolved['theme']['signatories'] ?? null) ? $resolved['theme']['signatories'] : [],
                (string) data_get($viewData, 'assessment.student.full_name', ''),
            );
        }

        $this->pdfs->generatePdfFromView(
            $resolved['view'],
            $viewData,
            $outputPath,
            $resolved['pdf_options'],
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $existing
     * @param  array<string, mixed>  $signatoryConfig
     * @return list<array<string, mixed>>
     */
    private function applySignatoryConfig(array $existing, array $signatoryConfig, string $studentName): array
    {
        if ($signatoryConfig === []) {
            return array_values($existing);
        }

        return [
            [
                'role' => (string) ($signatoryConfig['assessed_by_label'] ?? 'Assessed By'),
                'subtitle' => 'Department Head / Adviser',
                'name' => '',
            ],
            [
                'role' => 'Student Signature',
                'subtitle' => 'Conforme',
                'name' => $studentName,
            ],
            [
                'role' => (string) ($signatoryConfig['registrar_label'] ?? 'Registrar'),
                'subtitle' => 'Enrollment Validated',
                'name' => (string) ($signatoryConfig['registrar_name'] ?? ''),
            ],
            [
                'role' => (string) ($signatoryConfig['cashier_label'] ?? 'Cashier'),
                'subtitle' => 'Payment Verified',
                'name' => (string) ($signatoryConfig['cashier_name'] ?? ''),
            ],
        ];
    }
}
