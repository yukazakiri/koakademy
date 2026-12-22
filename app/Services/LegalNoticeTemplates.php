<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Built-in legal notice defaults and strictly opt-in example templates.
 *
 * The application never publishes jurisdiction-specific legal statements or a
 * project support address by default. Example templates must be explicitly
 * loaded, reviewed with qualified legal counsel, populated with real contact
 * details and dates, and saved by an authorized operator.
 */
final class LegalNoticeTemplates
{
    public const string PHILIPPINES_TEMPLATE_KEY = 'philippines_dpa_example';

    public const string PHILIPPINES_TEMPLATE_LABEL = 'Philippine Example Template (RA 10173) — requires legal review before publishing';

    /**
     * Safe, jurisdiction-neutral unconfigured defaults.
     *
     * @return array<string, mixed>
     */
    public static function unconfiguredDefaults(): array
    {
        return [
            'privacy' => [
                'mode' => 'unconfigured',
                'title' => 'Privacy Notice',
                'version' => 'unconfigured',
                'effective_date' => null,
                'last_updated' => null,
                'external_url' => null,
                'body' => null,
                'summary' => null,
                'template_key' => null,
                'contact_name' => null,
                'contact_email' => null,
                'contact_phone' => null,
                'contact_address' => null,
                'regulator_info' => null,
            ],
            'terms' => [
                'mode' => 'unconfigured',
                'title' => 'Terms of Service',
                'version' => 'unconfigured',
                'effective_date' => null,
                'last_updated' => null,
                'external_url' => null,
                'body' => null,
                'summary' => null,
                'template_key' => null,
                'contact_name' => null,
                'contact_email' => null,
                'contact_phone' => null,
                'contact_address' => null,
                'regulator_info' => null,
            ],
            'enrollment_consent' => [
                'heading' => 'Privacy Notice & Enrollment Consent',
                'statement' => null,
                'marketing_label' => null,
                'terms_acknowledgement_enabled' => false,
            ],
        ];
    }

    /**
     * Opt-in Philippine example template retained strictly as an editable draft.
     * Never auto-applied based on country_code or installation defaults.
     *
     * @return array<string, mixed>
     */
    public static function philippinesTemplate(): array
    {
        return [
            'template_key' => self::PHILIPPINES_TEMPLATE_KEY,
            'label' => self::PHILIPPINES_TEMPLATE_LABEL,
            'disclaimer' => 'Example template only. Replace every bracketed placeholder with your institution\'s reviewed legal text, effective date, version, and contact details before publishing. Legal sufficiency remains the operator\'s responsibility.',
            'configuration' => [
                'privacy' => [
                    'mode' => 'custom',
                    'title' => 'Privacy Policy',
                    'version' => 'draft-ph-1',
                    'effective_date' => null,
                    'last_updated' => null,
                    'external_url' => null,
                    'body' => self::philippinesPrivacyBody(),
                    'summary' => 'Example notice referencing the Philippine Data Privacy Act of 2012 (Republic Act No. 10173). Review and adapt with legal counsel before publishing.',
                    'template_key' => self::PHILIPPINES_TEMPLATE_KEY,
                    'contact_name' => 'Data Protection Officer',
                    'contact_email' => '',
                    'contact_phone' => '',
                    'contact_address' => '',
                    'regulator_info' => "National Privacy Commission (NPC)\n3rd Floor, Core G, GSIS Headquarters Building\nFinancial Center, Pasay City 1308, Philippines\nWebsite: https://privacy.gov.ph\nEmail: info@privacy.gov.ph\n(Verify current regulator contact details before publishing.)",
                ],
                'terms' => [
                    'mode' => 'custom',
                    'title' => 'Terms of Service',
                    'version' => 'draft-ph-1',
                    'effective_date' => null,
                    'last_updated' => null,
                    'external_url' => null,
                    'body' => self::philippinesTermsBody(),
                    'summary' => 'Example institutional portal terms for Philippine schools. Review section details, governing location, and legal counsel guidance before publishing.',
                    'template_key' => self::PHILIPPINES_TEMPLATE_KEY,
                    'contact_name' => 'IT Department / Registrar',
                    'contact_email' => '',
                    'contact_phone' => '',
                    'contact_address' => '',
                    'regulator_info' => '',
                ],
                'enrollment_consent' => [
                    'heading' => 'Data Privacy Notice',
                    'statement' => '[Institution Name] respects your right to data privacy under the Philippine Data Privacy Act of 2012 (Republic Act No. 10173) and its Implementing Rules and Regulations. Personal information you submit through this enrollment form will be collected, processed, and stored solely for admissions, enrollment, academic records, and lawful institutional reporting in accordance with our published Privacy Policy.',
                    'marketing_label' => 'I consent to receive optional announcements, updates, and newsletters from [Institution Name] in accordance with the published Privacy Policy.',
                    'terms_acknowledgement_enabled' => false,
                ],
            ],
        ];
    }

    /**
     * Catalog of opt-in example templates exposed to authorized operators.
     *
     * @return list<array<string, mixed>>
     */
    public static function availableTemplates(): array
    {
        return [
            self::philippinesTemplate(),
        ];
    }

    private static function philippinesPrivacyBody(): string
    {
        return <<<'MARKDOWN'
> **Review Required:** This is an opt-in Philippine example draft referencing Republic Act No. 10173 (Data Privacy Act of 2012). Replace every bracketed placeholder and have qualified legal counsel review this statement before publishing.

## 1. Introduction

[Institution Name] ("[Short Name]", "we", "us", or "our") is committed to protecting the privacy and security of personal information entrusted to us. This Privacy Policy describes how we collect, use, disclose, retain, and protect personal data through [Portal / System Name] in accordance with the Philippine Data Privacy Act of 2012 (Republic Act No. 10173) and its Implementing Rules and Regulations.

## 2. Information We Collect

### 2.1 Faculty and Staff Information
- Full name, employee ID, and faculty identification number
- Contact information (email address, phone number, address)
- Employment details (department, position, hire date, employment status)
- Academic credentials and qualifications
- Teaching assignments, schedules, and access audit logs

### 2.2 Administrator Information
- Full name and employee identification
- Contact information and assigned office or department
- Role, permissions, and system activity logs

### 2.3 Student and Applicant Information
- Full name, student or applicant ID, and enrollment details
- Academic records, grades, and attendance records
- Contact, guardian/emergency contact, and submitted supporting documents

### 2.4 Technical Data
- IP address, browser type, device details, and login timestamps
- Session data and system actions required for security and troubleshooting

## 3. Lawful Basis for Processing

Depending on the context and applicable provisions of Republic Act No. 10173, we process personal information based on:
- **Consent:** When explicitly provided (for example, enrollment privacy consent or optional communications)
- **Contractual Necessity:** To administer enrollment, employment, and educational services
- **Legal Obligation:** To comply with applicable education regulations and statutory reporting
- **Legitimate Interests:** To maintain system security, institutional administration, and service quality

## 4. How We Use Your Information

- Processing applications, enrollments, and academic records
- Managing faculty assignments, schedules, and institutional operations
- Communicating academic, administrative, and security notices
- Preparing statutory reports and supporting accreditation reviews
- Securing the portal against unauthorized access and misuse

## 5. Data Sharing and Disclosure

We share personal information only when authorized or required by law, including with:
- Applicable government agencies and education regulators (for example, CHED, DepEd, or TESDA, as applicable to [Institution Name])
- Accrediting bodies for institutional accreditation reviews
- Authorized service providers bound by confidentiality and data processing agreements
- Legal authorities when compelled by valid court order or legal process

We do not sell personal information for third-party marketing.

## 6. Data Security

[Short Name] implements organizational, physical, and technical safeguards appropriate to the risks involved, such as access controls, authentication, encryption in transit, security reviews, and incident response procedures.

## 7. Data Retention

Personal information is retained only as long as necessary for the stated purposes or as required by applicable law and [Institution Name]'s approved records retention schedule. Replace this paragraph with your institution's reviewed retention periods for academic, employment, enrollment, and audit log records.

## 8. Your Rights as a Data Subject

Under Republic Act No. 10173, you may have rights including:
- Right to be informed
- Right to access
- Right to rectification / correction
- Right to erasure or blocking (subject to legal retention requirements)
- Right to object
- Right to data portability
- Right to damages and to file a complaint with the National Privacy Commission

## 9. Exercising Your Rights

Please submit written privacy requests to our Data Protection Officer using the contact details listed on this page. [Insert your institution's reviewed verification steps and response timeframe.]

## 10. Cookies and Essential Storage

The portal uses essential session cookies and browser storage required for authentication, preferences, and security. Optional analytics or tracking tools are governed by your institution's configuration and applicable disclosures.

## 11. Minors and Student Data

Where applicants or students are minors, [Institution Name] processes their personal data with parent or legal guardian involvement in accordance with applicable privacy laws and institutional policies.

## 12. Personal Data Breach Notification

In the event of a personal data breach meeting statutory notification thresholds, [Short Name] will notify the National Privacy Commission and affected data subjects in accordance with applicable timelines and rules (including NPC Circulars).

## 13. Changes to This Privacy Policy

[Short Name] may revise this Privacy Policy to reflect updated practices or legal obligations. Material updates will be posted with a revised version and effective date.

## 14. Acknowledgment

By using [Portal / System Name] and submitting required consent forms, you acknowledge that you have been provided with this Privacy Policy describing how [Institution Name] processes personal information.
MARKDOWN;
    }

    private static function philippinesTermsBody(): string
    {
        return <<<'MARKDOWN'
> **Review Required:** This is an opt-in Philippine example draft. Replace every bracketed placeholder (including your registered city/region) and have qualified legal counsel review these terms before publishing.

## 1. Acceptance of Terms

By accessing or using [Portal / System Name] operated by [Institution Name] ("[Short Name]"), you agree to comply with these Terms of Service and applicable institutional policies.

## 2. Eligibility and Account Responsibility

Users are responsible for maintaining the confidentiality of their login credentials, keeping account information accurate, and promptly reporting any suspected unauthorized account access.

## 3. Authorized Use and Institutional Data

All academic records, financial records, and institutional materials made available through the portal must be accessed and used solely for authorized educational, administrative, or operational purposes.

## 4. Prohibited Activities

Users must not:
- Share login credentials with unauthorized individuals
- Use the portal for unlawful purposes or in breach of institutional policy
- Attempt to bypass authentication, authorization, or security controls
- Copy, distribute, or modify protected content without permission
- Introduce malware or malicious code into the system
- Use unauthorized automated scraping or scripting tools
- Access personal or institutional records unrelated to assigned duties

## 5. Intellectual Property and Software Licensing

Institutional content, branding, trademarks, and academic materials published by [Short Name] remain the property of [Institution Name] or their respective licensors. The underlying open-source software platform remains licensed under its applicable software license, and nothing in these Terms transfers ownership of third-party or open-source software.

## 6. System Availability and Maintenance

While [Short Name] aims to maintain reliable portal access, availability may be temporarily interrupted for scheduled maintenance, security updates, technical incidents, or force majeure events.

## 7. Suspension and Termination

Subject to applicable institutional policies, due process requirements, and law, [Short Name] may suspend or revoke portal access when necessary to protect system security, address material violations of these Terms, or reflect changes in enrollment or employment status. Users may request account closure or discontinue optional portal use by contacting the office listed on this page, subject to statutory record retention obligations.

## 8. Compliance and Incident Reporting

Users must promptly report any suspected personal data breach, security vulnerability, or policy violation to the institution's designated IT or Data Protection contact.

## 9. Governing Law

These Terms shall be governed by and construed in accordance with the laws of the Republic of the Philippines. Venue for disputes, where permitted by law, shall be the appropriate courts of [City / Region — e.g., your institution's registered location].

## 10. Changes to These Terms

[Short Name] may update these Terms from time to time. Updated versions will be published with a new version identifier and effective date.

## 11. Acknowledgment

By continuing to use [Portal / System Name], you acknowledge that you have read these Terms of Service and applicable policies of [Institution Name].
MARKDOWN;
    }
}
