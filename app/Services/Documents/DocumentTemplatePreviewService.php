<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Services\SchoolBrandingService;

final readonly class DocumentTemplatePreviewService
{
    private const string SAMPLE_QR_SVG = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI3MiIgaGVpZ2h0PSI3MiIgdmlld0JveD0iMCAwIDI0IDI0IiBmaWxsPSIjMTExODI3Ij48cmVjdCB4PSIyIiB5PSIyIiB3aWR0aD0iNiIgaGVpZ2h0PSI2Ii8+PHJlY3QgeD0iMTYiIHk9IjIiIHdpZHRoPSI2IiBoZWlnaHQ9IjYiLz48cmVjdCB4PSIyIiB5PSIxNiIgd2lkdGg9IjYiIGhlaWdodD0iNiIvPjxyZWN0IHg9IjEwIiB5PSIxMCIgd2lkdGg9IjQiIGhlaWdodD0iNCIvPjxyZWN0IHg9IjE2IiB5PSIxNiIgd2lkdGg9IjYiIGhlaWdodD0iNiIvPjwvc3ZnPg==';

    public function __construct(
        private DocumentTemplateRegistry $registry,
        private SchoolBrandingService $brandingService,
    ) {}

    /**
     * Render synthetic HTML preview for a document type using zero student PII.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function renderPreviewHtml(string $documentType, array $overrides = []): string
    {
        $normalizedType = array_key_exists($documentType, DocumentTemplateSettingsService::DOCUMENT_TYPES)
            ? $documentType
            : 'assessment_form';

        $providerOverride = is_string($overrides['provider'] ?? null) ? $overrides['provider'] : null;
        $templateOverride = is_string($overrides['template'] ?? null) ? $overrides['template'] : null;
        $runtimeOptions = is_array($overrides['options'] ?? null) ? $overrides['options'] : [];

        $resolved = $this->registry->resolve(
            documentType: $normalizedType,
            overrideTemplateKey: $templateOverride,
            overrideProviderKey: $providerOverride,
            runtimeOptions: $runtimeOptions,
        );

        $branding = $this->brandingService->resolve();

        $viewData = match ($normalizedType) {
            'assessment_form' => $this->assessmentViewData($resolved, $branding),
            'certificate_of_enrollment', 'registration_form', 'grade_report' => $this->registrarViewData($normalizedType, $resolved, $branding),
            'official_receipt' => $this->receiptViewData($resolved, $branding),
            'official_invoice' => $this->invoiceViewData($resolved, $branding),
        };

        return view($resolved['view'], $viewData)->render();
    }

    /**
     * @param  array<string, mixed>  $resolved
     * @param  array<string, string>  $branding
     * @return array<string, mixed>
     */
    private function assessmentViewData(array $resolved, array $branding): array
    {
        $sigConfig = is_array(data_get($resolved, 'theme.signatories')) ? data_get($resolved, 'theme.signatories') : [];

        $assessment = [
            'template' => $resolved,
            'student' => [
                'full_name' => 'DELA CRUZ, JUAN SANTOS',
                'student_id' => '2026-00142',
                'email' => 'juan.delacruz@example.edu',
                'course_code' => 'BSCS',
                'course_title' => 'Bachelor of Science in Computer Science',
                'department' => 'College of Computing Studies',
                'year_level' => 2,
                'year_level_label' => '2nd Year',
                'scholarship' => 'Academic Merit (20%)',
            ],
            'enrollment' => [
                'id' => 142,
                'document_number' => 'ASSMT-20262027-000142',
                'school_year' => '2026-2027',
                'semester' => 1,
                'semester_label' => '1st Semester',
                'status' => 'Enrolled',
                'is_official' => true,
                'copy_label' => 'Official Student Copy',
            ],
            'subjects' => [
                [
                    'code' => 'CS 201',
                    'title' => 'Data Structures & Algorithms',
                    'units' => 3,
                    'lec_units' => 2,
                    'lab_units' => 1,
                    'section' => 'BSCS-2A',
                    'instructor' => 'Prof. M. Reyes',
                    'is_modular' => false,
                    'exclude_from_tuition' => false,
                    'lecture_fee' => 1950.00,
                    'laboratory_fee' => 1200.00,
                    'modular_fee' => 0.0,
                    'schedule' => [
                        'monday' => [['time' => '8:30 AM-10:00 AM', 'section' => 'BSCS-2A', 'room' => 'CL-204', 'location' => 'Room: CL-204', 'is_online' => false]],
                        'wednesday' => [['time' => '8:30 AM-10:00 AM', 'section' => 'BSCS-2A', 'room' => 'CL-204', 'location' => 'Room: CL-204', 'is_online' => false]],
                    ],
                ],
                [
                    'code' => 'CS 202',
                    'title' => 'Object-Oriented Programming',
                    'units' => 3,
                    'lec_units' => 2,
                    'lab_units' => 1,
                    'section' => 'BSCS-2A',
                    'instructor' => 'Prof. E. Santos',
                    'is_modular' => false,
                    'exclude_from_tuition' => false,
                    'lecture_fee' => 1950.00,
                    'laboratory_fee' => 1200.00,
                    'modular_fee' => 0.0,
                    'schedule' => [
                        'tuesday' => [['time' => '10:00 AM-11:30 AM', 'section' => 'BSCS-2A', 'room' => 'Lab 102', 'location' => 'Room: Lab 102', 'is_online' => false]],
                        'thursday' => [['time' => '10:00 AM-11:30 AM', 'section' => 'BSCS-2A', 'room' => 'Lab 102', 'location' => 'Room: Lab 102', 'is_online' => false]],
                    ],
                ],
                [
                    'code' => 'MATH 201',
                    'title' => 'Discrete Mathematics',
                    'units' => 3,
                    'lec_units' => 3,
                    'lab_units' => 0,
                    'section' => 'BSCS-2A',
                    'instructor' => 'Dr. A. Mendoza',
                    'is_modular' => false,
                    'exclude_from_tuition' => false,
                    'lecture_fee' => 1950.00,
                    'laboratory_fee' => 0.00,
                    'modular_fee' => 0.0,
                    'schedule' => [
                        'monday' => [['time' => '1:00 PM-2:30 PM', 'section' => 'BSCS-2A', 'room' => 'RM-305', 'location' => 'Room: RM-305', 'is_online' => false]],
                        'wednesday' => [['time' => '1:00 PM-2:30 PM', 'section' => 'BSCS-2A', 'room' => 'RM-305', 'location' => 'Room: RM-305', 'is_online' => false]],
                    ],
                ],
            ],
            'has_sunday_schedule' => false,
            'totals' => [
                'units' => 9,
                'lec_units' => 7,
                'lab_units' => 2,
                'lecture' => 5850.00,
                'laboratory' => 2400.00,
                'modular_subjects' => 0,
                'modular_fee' => 0.0,
                'modular_fee_per_subject' => 0.0,
            ],
            'additional_fees' => [
                ['name' => 'Student Portal & LMS Fee', 'amount' => 450.00, 'is_required' => true],
            ],
            'additional_fees_total' => 450.00,
            'tuition' => [
                'total_lectures' => 4680.00,
                'total_laboratory' => 2400.00,
                'total_tuition' => 7080.00,
                'total_miscelaneous_fees' => 3200.00,
                'modular_fee' => 0.0,
                'assessment_adjustment' => 0.0,
                'adjustment_note' => null,
                'discount' => 20.0,
                'discount_name' => 'Academic Merit',
                'discount_amount' => 1170.00,
                'discount_scope' => 'lecture_only',
                'downpayment' => 3500.00,
                'overall_tuition' => 10730.00,
                'total_paid' => 3500.00,
                'total_balance' => 7230.00,
                'credit' => 0.0,
                'payment_status' => 'Partially Paid',
                'installments' => [
                    ['term' => 'Prelim', 'percentage' => 35, 'amount' => 2530.50],
                    ['term' => 'Midterm', 'percentage' => 35, 'amount' => 2530.50],
                    ['term' => 'Finals', 'percentage' => 30, 'amount' => 2169.00],
                ],
            ],
            'total_amount' => 10730.00,
            'currency_code' => $previewCurrencyCode = \App\Support\Currency::normalize(app(\App\Settings\SiteSettings::class)->getCurrency()),
            'currency_symbol' => $previewCurrencySymbol = \App\Support\Currency::symbol($previewCurrencyCode),
            'school' => [
                'name' => $branding['name'],
                'tagline' => $branding['tagline'],
                'logo' => $branding['logo'],
                'logo_embedded' => $branding['logo_embedded'],
                'contact' => $branding['phone'],
                'email' => $branding['email'],
                'address' => $branding['address'],
            ],
            'signatories' => [
                ['role' => (string) ($sigConfig['assessed_by_label'] ?? 'Assessed By'), 'name' => ''],
                ['role' => 'Student Signature', 'name' => 'DELA CRUZ, JUAN SANTOS'],
                ['role' => (string) ($sigConfig['registrar_label'] ?? 'Registrar'), 'name' => (string) ($sigConfig['registrar_name'] ?? '')],
                ['role' => (string) ($sigConfig['cashier_label'] ?? 'Cashier'), 'name' => (string) ($sigConfig['cashier_name'] ?? '')],
            ],
            'generated_at' => now()->format('M d, Y h:i A'),
            'generated_date' => now()->format('m-d-Y'),
        ];

        return [
            'assessment' => $assessment,
            'template' => $resolved,
            'school_year' => '2026-2027',
            'semester' => '1st Semester',
            'currency_code' => $previewCurrencyCode,
            'currency_symbol' => $previewCurrencySymbol,
        ];
    }

    /**
     * @param  array<string, mixed>  $resolved
     * @param  array<string, string>  $branding
     * @return array<string, mixed>
     */
    private function registrarViewData(string $documentType, array $resolved, array $branding): array
    {
        $titles = [
            'certificate_of_enrollment' => ['Certificate of Enrollment', 'Official confirmation of current enrollment', 'full_certificate', 'COR-20261208-SAMPLE001'],
            'registration_form' => ['Registration / Enrollment Form', 'Academic registration record for the selected period', 'student_copy', 'REG-20261208-SAMPLE001'],
            'grade_report' => ['Grade Report', 'Academic performance record for the selected period', 'official_record', 'GRD-20261208-SAMPLE001'],
        ];

        [$title, $subtitle, $variant, $docNumber] = $titles[$documentType];

        return [
            'data' => [
                'template' => $documentType,
                'template_config' => $resolved,
                'variant' => $variant,
                'title' => $title,
                'subtitle' => $subtitle,
                'school' => [
                    'name' => $branding['name'],
                    'logo' => $branding['logo'],
                    'logo_embedded' => $branding['logo_embedded'],
                    'contact' => $branding['phone'],
                    'email' => $branding['email'],
                    'address' => $branding['address'],
                ],
                'student' => [
                    'student_number' => '2026-00142',
                    'full_name' => 'DELA CRUZ, JUAN SANTOS',
                    'course_code' => 'BSCS',
                    'course_title' => 'Bachelor of Science in Computer Science',
                    'department' => 'CCS',
                    'year_level' => 2,
                ],
                'enrollment' => [
                    'school_year' => '2026-2027',
                    'semester' => 1,
                    'semester_label' => '1st Semester',
                    'status' => 'Officially Enrolled',
                    'subjects' => [
                        ['code' => 'CS 201', 'title' => 'Data Structures & Algorithms', 'section' => 'BSCS-2A', 'schedule' => 'Mon/Wed 08:30–10:00', 'units' => 3],
                        ['code' => 'CS 202', 'title' => 'Object-Oriented Programming', 'section' => 'BSCS-2A', 'schedule' => 'Tue/Thu 10:00–11:30', 'units' => 3],
                        ['code' => 'MATH 201', 'title' => 'Discrete Mathematics', 'section' => 'BSCS-2A', 'schedule' => 'Mon/Wed 13:00–14:30', 'units' => 3],
                    ],
                    'total_units' => 9,
                ],
                'grades' => [
                    'subjects' => [
                        ['code' => 'CS 201', 'title' => 'Data Structures & Algorithms', 'units' => 3, 'prelim' => 1.50, 'midterm' => 1.25, 'finals' => 1.25, 'average' => 1.33, 'status' => 'Verified'],
                        ['code' => 'CS 202', 'title' => 'Object-Oriented Programming', 'units' => 3, 'prelim' => 1.75, 'midterm' => 1.50, 'finals' => 1.25, 'average' => 1.50, 'status' => 'Verified'],
                        ['code' => 'MATH 201', 'title' => 'Discrete Mathematics', 'units' => 3, 'prelim' => 1.50, 'midterm' => 1.50, 'finals' => 1.50, 'average' => 1.50, 'status' => 'Verified'],
                    ],
                    'term_average' => 1.44,
                ],
                'purpose' => 'Scholarship & Institutional Verification',
                'generated_at' => now()->format('F d, Y'),
                'generated_by' => 'Office of the Registrar',
                'verification' => [
                    'document_number' => $docNumber,
                    'verification_code' => 'PREVIEW12345',
                    'verification_url' => url('/verify/registrar/sample-preview'),
                    'qr_code' => self::SAMPLE_QR_SVG,
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $resolved
     * @param  array<string, string>  $branding
     * @return array<string, mixed>
     */
    private function receiptViewData(array $resolved, array $branding): array
    {
        return [
            'financialDocument' => [
                'template' => $resolved,
                'currency' => 'PHP',
                'institution' => [
                    'name' => $branding['name'],
                    'description' => $branding['tagline'],
                    'logo' => $branding['logo_embedded'] ?: $branding['logo'],
                    'address' => $branding['address'],
                    'contact' => $branding['phone'],
                    'email' => $branding['email'],
                ],
                'student_name' => 'DELA CRUZ, JUAN SANTOS',
                'student_id' => '2026-00142',
                'date' => now()->format('F d, Y'),
                'time' => now()->format('h:i A'),
                'transaction_number' => 'TXN-2026-00841',
                'method' => 'Bank Transfer',
                'status' => 'completed',
                'cashier' => (string) (data_get($resolved, 'theme.signatories.cashier_name') ?: 'Cashier Office'),
                'amount' => 3500.00,
                'items' => [
                    'tuition_fee' => 3050.00,
                    'student_portal_fee' => 450.00,
                ],
                'document' => [
                    'label' => 'Official eReceipt',
                    'number' => 'OR-2026-000421',
                    'paper_reference' => 'OR-BOOK-10421',
                    'verification_code' => 'RCPT12345678',
                    'verification_url' => url('/finance-documents/verify/sample-preview'),
                    'qr_code' => self::SAMPLE_QR_SVG,
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $resolved
     * @param  array<string, string>  $branding
     * @return array<string, mixed>
     */
    private function invoiceViewData(array $resolved, array $branding): array
    {
        return [
            'financialDocument' => [
                'template' => $resolved,
                'currency' => 'PHP',
                'institution' => [
                    'name' => $branding['name'],
                    'description' => $branding['tagline'],
                    'logo' => $branding['logo_embedded'] ?: $branding['logo'],
                    'address' => $branding['address'],
                    'contact' => $branding['phone'],
                    'email' => $branding['email'],
                ],
                'student' => [
                    'name' => 'DELA CRUZ, JUAN SANTOS',
                    'student_id' => '2026-00142',
                ],
                'billing_period' => [
                    'semester' => 1,
                    'school_year' => '2026-2027',
                ],
                'charges' => [
                    ['label' => 'Tuition Fee (9 units)', 'amount' => 4680.00],
                    ['label' => 'Laboratory Fee', 'amount' => 2400.00],
                    ['label' => 'Miscellaneous Fee', 'amount' => 3200.00],
                    ['label' => 'Student Portal & LMS Fee', 'amount' => 450.00],
                ],
                'discount' => [
                    'percentage' => 20,
                    'name' => 'Academic Merit',
                ],
                'totals' => [
                    'assessed' => 10730.00,
                    'paid' => 3500.00,
                    'balance' => 7230.00,
                ],
                'document' => [
                    'label' => 'Official eInvoice',
                    'number' => 'INV-2026-000189',
                    'issued_at' => now()->format('F d, Y h:i A'),
                    'verification_code' => 'INV123456789',
                    'verification_url' => url('/finance-documents/verify/sample-preview'),
                    'qr_code' => self::SAMPLE_QR_SVG,
                ],
            ],
        ];
    }
}
