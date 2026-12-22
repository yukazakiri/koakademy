<?php

declare(strict_types=1);

namespace App\Support;

final class SystemManagementPermissions
{
    /**
     * @return array<string, array{view: string, update: string|null}>
     */
    public static function definitions(): array
    {
        return [
            'school' => [
                'view' => 'View:SystemManagementSchool',
                'update' => 'Update:SystemManagementSchool',
            ],
            'pipeline' => [
                'view' => 'View:SystemManagementEnrollmentPipeline',
                'update' => 'Update:SystemManagementEnrollmentPipeline',
            ],
            'seo' => [
                'view' => 'View:SystemManagementSeo',
                'update' => 'Update:SystemManagementSeo',
            ],
            'analytics' => [
                'view' => 'View:SystemManagementAnalytics',
                'update' => 'Update:SystemManagementAnalytics',
            ],
            'brand' => [
                'view' => 'View:SystemManagementBrand',
                'update' => 'Update:SystemManagementBrand',
            ],
            'socialite' => [
                'view' => 'View:SystemManagementSocialite',
                'update' => 'Update:SystemManagementSocialite',
            ],
            'mail' => [
                'view' => 'View:SystemManagementMail',
                'update' => null,
            ],
            'email_templates' => [
                'view' => 'View:SystemManagementEmailTemplates',
                'update' => 'Update:SystemManagementEmailTemplates',
            ],
            'newsletter' => [
                'view' => 'View:SystemManagementNewsletter',
                'update' => 'Update:SystemManagementNewsletter',
            ],
            'api' => [
                'view' => 'View:SystemManagementApi',
                'update' => 'Update:SystemManagementApi',
            ],
            'notifications' => [
                'view' => 'View:SystemManagementNotifications',
                'update' => 'Update:SystemManagementNotifications',
            ],
            'finance_documents' => [
                'view' => 'View:SystemManagementFinanceDocuments',
                'update' => 'Update:SystemManagementFinanceDocuments',
            ],
            'document_templates' => [
                'view' => 'View:SystemManagementDocumentTemplates',
                'update' => 'Update:SystemManagementDocumentTemplates',
            ],
            'tuition_payment_schedule' => [
                'view' => 'View:SystemManagementTuitionPaymentSchedule',
                'update' => 'Update:SystemManagementTuitionPaymentSchedule',
            ],
            'grading' => [
                'view' => 'View:SystemManagementGrading',
                'update' => 'Update:SystemManagementGrading',
            ],
            'identifiers' => [
                'view' => 'View:SystemManagementIdentifiers',
                'update' => 'Update:SystemManagementIdentifiers',
            ],
            'student_configuration' => [
                'view' => 'View:SystemManagementStudentConfiguration',
                'update' => 'Update:SystemManagementStudentConfiguration',
            ],
            'legal_notices' => [
                'view' => 'View:SystemManagementLegalNotices',
                'update' => 'Update:SystemManagementLegalNotices',
            ],
            'faculty_fields' => [
                'view' => 'View:SystemManagementFacultyFields',
                'update' => 'Update:SystemManagementFacultyFields',
            ],
            'pulse' => [
                'view' => 'View:SystemManagementPulse',
                'update' => null,
            ],
            'observability' => [
                'view' => 'View:SystemManagementObservability',
                'update' => 'Update:SystemManagementObservability',
            ],
            'log_retention' => [
                'view' => 'View:SystemManagementLogRetention',
                'update' => 'Update:SystemManagementLogRetention',
            ],
            'ai' => [
                'view' => 'View:SystemManagementAi',
                'update' => 'Update:SystemManagementAi',
            ],
            'integrations' => [
                'view' => 'View:SystemManagementIntegrations',
                'update' => 'Update:SystemManagementIntegrations',
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function sectionKeys(): array
    {
        return array_keys(self::definitions());
    }

    public static function viewPermission(string $section): string
    {
        return self::definitions()[$section]['view'];
    }

    public static function updatePermission(string $section): ?string
    {
        return self::definitions()[$section]['update'];
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return collect(self::definitions())
            ->flatMap(fn (array $definition): array => array_filter([$definition['view'], $definition['update']]))
            ->values()
            ->all();
    }
}
