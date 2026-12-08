<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\DocumentTemplateProvider;

final readonly class BuiltInDocumentTemplateProvider implements DocumentTemplateProvider
{
    public const string PROVIDER_KEY = 'koakademy_builtin';

    public const string DEFAULT_TEMPLATE = 'koakademy_assessment';

    public const string VERSION = '1.0.0';

    /** @var list<string> */
    public const array DOCUMENT_TYPES = [
        'assessment_form',
        'certificate_of_enrollment',
        'registration_form',
        'grade_report',
        'official_receipt',
        'official_invoice',
    ];

    public function key(): string
    {
        return self::PROVIDER_KEY;
    }

    public function label(): string
    {
        return 'KoAkademy Built-In Studio';
    }

    public function description(): string
    {
        return 'First-party institutional PDF layouts anchored on KoAkademy Assessment Classic with selectable formal, minimal, and compact print themes.';
    }

    public function supportedDocumentTypes(): array
    {
        return self::DOCUMENT_TYPES;
    }

    public function templates(): array
    {
        return [
            [
                'key' => 'koakademy_assessment',
                'label' => 'KoAkademy Assessment Classic',
                'description' => 'The canonical KoAkademy student assessment layout: three-column institutional header, royal-blue tabular headers, soft slate info panels, official status pills, and 2×2 signatories.',
                'is_default' => true,
                'badge' => 'Default · Assessment Style',
                'supported_types' => self::DOCUMENT_TYPES,
                'preview_palette' => [
                    'primary' => '#1e40af',
                    'accent' => '#1e3a8a',
                    'surface' => '#f3f4f6',
                    'border' => '#d1d5db',
                ],
            ],
            [
                'key' => 'classic_registrar',
                'label' => 'Classic Academic Registrar',
                'description' => 'Traditional formal registrar styling with double-rule charcoal masthead, serif document headings, subtle shaded headers, and formal certification spacing.',
                'is_default' => false,
                'badge' => 'Formal Academic',
                'supported_types' => self::DOCUMENT_TYPES,
                'preview_palette' => [
                    'primary' => '#17202a',
                    'accent' => '#334155',
                    'surface' => '#edf0f2',
                    'border' => '#b8c0c7',
                ],
            ],
            [
                'key' => 'modern_minimal',
                'label' => 'Modern Enterprise Minimal',
                'description' => 'Clean contemporary layout featuring a crisp top accent bar, airy whitespace, hairline slate dividers, and high-contrast tabular financial summaries.',
                'is_default' => false,
                'badge' => 'Modern Enterprise',
                'supported_types' => self::DOCUMENT_TYPES,
                'preview_palette' => [
                    'primary' => '#0f766e',
                    'accent' => '#115e59',
                    'surface' => '#f8fafc',
                    'border' => '#e2e8f0',
                ],
            ],
            [
                'key' => 'compact_official',
                'label' => 'Compact Official Print',
                'description' => 'High-density, ink-saving monochrome/slate print format engineered for rapid counter printing of schedules, CORs, and receipts on single pages.',
                'is_default' => false,
                'badge' => 'Compact Print',
                'supported_types' => self::DOCUMENT_TYPES,
                'preview_palette' => [
                    'primary' => '#334155',
                    'accent' => '#1e293b',
                    'surface' => '#f8fafc',
                    'border' => '#94a3b8',
                ],
            ],
        ];
    }

    public function resolve(string $documentType, ?string $templateKey = null, array $options = []): array
    {
        $catalog = [];
        foreach ($this->templates() as $definition) {
            $catalog[$definition['key']] = $definition;
        }

        $resolvedKey = is_string($templateKey) && isset($catalog[$templateKey])
            ? $templateKey
            : self::DEFAULT_TEMPLATE;

        $definition = $catalog[$resolvedKey];
        $view = match ($documentType) {
            'assessment_form' => 'pdf.assesment-form',
            'certificate_of_enrollment', 'registration_form', 'grade_report' => 'pdf.registrar-document',
            'official_receipt' => 'pdf.financial-document-receipt',
            'official_invoice' => 'pdf.financial-document-invoice',
            default => 'pdf.registrar-document',
        };

        $paperSize = $this->normalizePaperSize($options['paper_size'] ?? 'A4');
        $isLandscape = $documentType === 'assessment_form';
        $margins = $this->resolveMargins($documentType, $resolvedKey);

        $presetAccent = $definition['preview_palette']['primary'];
        $rawAccent = $options['effective_accent_color'] ?? $options['accent_color'] ?? null;
        $accentColor = $this->normalizeHexColor($rawAccent) ?? $presetAccent;

        // Preserve each alternate layout's signature palette when the user kept the default assessment blue
        // and did not explicitly enable school brand color override.
        if (
            $resolvedKey !== self::DEFAULT_TEMPLATE
            && ! (bool) ($options['use_school_brand_color'] ?? false)
            && mb_strtolower($accentColor) === '#1e40af'
        ) {
            $accentColor = $presetAccent;
        }

        $accentDark = $this->darkenHexColor($accentColor, 0.18);
        $summaryBg = $resolvedKey === 'koakademy_assessment'
            ? '#eff6ff'
            : ($resolvedKey === 'classic_registrar' ? '#f7f8f9' : '#f8fafc');
        $summaryBorder = $resolvedKey === 'koakademy_assessment'
            ? '#93c5fd'
            : $definition['preview_palette']['border'];

        $rawSignatories = is_array($options['signatories'] ?? null) ? $options['signatories'] : [];

        return [
            'provider_key' => $this->key(),
            'provider_label' => $this->label(),
            'template_key' => $resolvedKey,
            'template_label' => $definition['label'],
            'version' => self::VERSION,
            'view' => $view,
            'pdf_options' => [
                'format' => $paperSize,
                'landscape' => $isLandscape,
                'print_background' => true,
                'margin_top' => $margins['top'],
                'margin_right' => $margins['right'],
                'margin_bottom' => $margins['bottom'],
                'margin_left' => $margins['left'],
                'headless' => true,
                'no-sandbox' => true,
                'disable-dev-shm-usage' => true,
                'print-to-pdf-no-header' => true,
                'disable-gpu' => true,
                'no-first-run' => true,
                'disable-extensions' => true,
                'virtual-time-budget' => 10000,
            ],
            'theme' => [
                'accent_color' => $accentColor,
                'accent_dark' => $accentDark,
                'surface' => $definition['preview_palette']['surface'],
                'border' => $definition['preview_palette']['border'],
                'summary_bg' => $summaryBg,
                'summary_border' => $summaryBorder,
                'paper_size' => $paperSize,
                'show_logo' => (bool) ($options['show_logo'] ?? true),
                'show_qr_verification' => (bool) ($options['show_qr_verification'] ?? true),
                'show_signatories' => (bool) ($options['show_signatories'] ?? true),
                'show_document_control_number' => (bool) ($options['show_document_control_number'] ?? true),
                'footer_note' => mb_trim((string) ($options['footer_note'] ?? '')),
                'signatories' => [
                    'assessed_by_label' => mb_trim((string) ($rawSignatories['assessed_by_label'] ?? '')) ?: 'Assessed By',
                    'registrar_label' => mb_trim((string) ($rawSignatories['registrar_label'] ?? '')) ?: 'Registrar',
                    'registrar_name' => mb_trim((string) ($rawSignatories['registrar_name'] ?? '')),
                    'cashier_label' => mb_trim((string) ($rawSignatories['cashier_label'] ?? '')) ?: 'Cashier',
                    'cashier_name' => mb_trim((string) ($rawSignatories['cashier_name'] ?? '')),
                ],
            ],
        ];
    }

    /**
     * @return array{top: string, right: string, bottom: string, left: string}
     */
    private function resolveMargins(string $documentType, string $templateKey): array
    {
        if ($documentType === 'assessment_form') {
            return [
                'top' => '8mm',
                'right' => '8mm',
                'bottom' => '8mm',
                'left' => '8mm',
            ];
        }

        if ($templateKey === 'compact_official') {
            return [
                'top' => '10mm',
                'right' => '10mm',
                'bottom' => '10mm',
                'left' => '10mm',
            ];
        }

        if ($templateKey === 'koakademy_assessment') {
            return [
                'top' => '14mm',
                'right' => '12mm',
                'bottom' => '14mm',
                'left' => '12mm',
            ];
        }

        return [
            'top' => '16mm',
            'right' => '14mm',
            'bottom' => '14mm',
            'left' => '14mm',
        ];
    }

    private function normalizePaperSize(mixed $paperSize): string
    {
        $candidate = is_string($paperSize) ? mb_trim($paperSize) : 'A4';

        return in_array($candidate, ['A4', 'Letter', 'Legal'], true) ? $candidate : 'A4';
    }

    private function normalizeHexColor(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = mb_trim($value);

        return preg_match('/^#[0-9A-Fa-f]{6}$/', $trimmed) === 1 ? mb_strtolower($trimmed) : null;
    }

    private function darkenHexColor(string $hex, float $factor): string
    {
        $clean = mb_ltrim($hex, '#');
        if (mb_strlen($clean) !== 6) {
            return '#1e3a8a';
        }

        $r = max(0, (int) round(hexdec(mb_substr($clean, 0, 2)) * (1 - $factor)));
        $g = max(0, (int) round(hexdec(mb_substr($clean, 2, 2)) * (1 - $factor)));
        $b = max(0, (int) round(hexdec(mb_substr($clean, 4, 2)) * (1 - $factor)));

        return sprintf('#%02x%02x%02x', $r, $g, $b);
    }
}
