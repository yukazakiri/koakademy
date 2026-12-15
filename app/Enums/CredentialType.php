<?php

declare(strict_types=1);

namespace App\Enums;

enum CredentialType: string
{
    case OfficialTor = 'official_tor';
    case DiplomaCopy = 'diploma_copy';
    case CertificateOfGraduation = 'certificate_of_graduation';
    case GoodMoral = 'good_moral';
    case HonorableDismissal = 'honorable_dismissal';
    case ChedCav = 'ched_cav';
    case CertificateOfEnrollment = 'certificate_of_enrollment';
    case CertificateOfGrades = 'certificate_of_grades';

    /**
     * @return list<self>
     */
    public static function orderedForStudent(bool $isGraduated): array
    {
        if ($isGraduated) {
            return [
                self::OfficialTor,
                self::DiplomaCopy,
                self::CertificateOfGraduation,
                self::GoodMoral,
                self::HonorableDismissal,
                self::ChedCav,
                self::CertificateOfGrades,
            ];
        }

        return [
            self::CertificateOfEnrollment,
            self::CertificateOfGrades,
            self::GoodMoral,
            self::OfficialTor,
            self::HonorableDismissal,
            self::ChedCav,
            self::CertificateOfGraduation,
            self::DiplomaCopy,
        ];
    }

    public function label(): string
    {
        return match ($this) {
            self::OfficialTor => 'Official Transcript of Records (TOR)',
            self::DiplomaCopy => 'Diploma / Certified True Copy',
            self::CertificateOfGraduation => 'Certificate of Graduation',
            self::GoodMoral => 'Certificate of Good Moral Character',
            self::HonorableDismissal => 'Honorable Dismissal / Transfer Credentials',
            self::ChedCav => 'CHED CAV Authentication',
            self::CertificateOfEnrollment => 'Certificate of Enrollment',
            self::CertificateOfGrades => 'Certified Copy of Grades',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::OfficialTor => 'Official TOR',
            self::DiplomaCopy => 'Diploma Copy',
            self::CertificateOfGraduation => 'Cert. of Graduation',
            self::GoodMoral => 'Good Moral',
            self::HonorableDismissal => 'Honorable Dismissal',
            self::ChedCav => 'CHED CAV',
            self::CertificateOfEnrollment => 'Cert. of Enrollment',
            self::CertificateOfGrades => 'Copy of Grades',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::OfficialTor => 'Sealed official academic transcript bearing Registrar seal for employment, board exams, or further study.',
            self::DiplomaCopy => 'Certified true copy or replacement diploma issued by the Office of the Registrar.',
            self::CertificateOfGraduation => 'Official certification confirming degree completion, program, and graduation date.',
            self::GoodMoral => 'Certification of good conduct and standing issued for employment, licensing, or transfer.',
            self::HonorableDismissal => 'Transfer credential authorizing release of official academic records to another institution.',
            self::ChedCav => 'Certification, Authentication, and Verification packet prepared for CHED / DFA apostille processing.',
            self::CertificateOfEnrollment => 'Official proof of current-term registration and enrolled academic load.',
            self::CertificateOfGrades => 'Registrar-certified grade summary for scholarship, employment, or evaluation needs.',
        };
    }

    public function estimatedTurnaround(): string
    {
        return match ($this) {
            self::OfficialTor => '5–7 business days',
            self::DiplomaCopy => '7–10 business days',
            self::CertificateOfGraduation => '2–3 business days',
            self::GoodMoral => '2–3 business days',
            self::HonorableDismissal => '5–7 business days',
            self::ChedCav => '10–15 business days',
            self::CertificateOfEnrollment => '1–2 business days',
            self::CertificateOfGrades => '2–3 business days',
        };
    }

    public function defaultPurpose(): string
    {
        return match ($this) {
            self::OfficialTor => 'Employment / Board Examination / Graduate Studies',
            self::DiplomaCopy => 'Employment / Personal Record Verification',
            self::CertificateOfGraduation => 'Employment / Pre-Employment Requirement',
            self::GoodMoral => 'Employment / Licensure / Institutional Requirement',
            self::HonorableDismissal => 'Transfer / Further Studies',
            self::ChedCav => 'CHED CAV / Overseas Employment / Apostille',
            self::CertificateOfEnrollment => 'Scholarship / Agency Verification',
            self::CertificateOfGrades => 'Scholarship / Academic Evaluation',
        };
    }

    public function isAlumniFocused(): bool
    {
        return match ($this) {
            self::OfficialTor,
            self::DiplomaCopy,
            self::CertificateOfGraduation,
            self::GoodMoral,
            self::HonorableDismissal,
            self::ChedCav => true,
            default => false,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toCatalogArray(): array
    {
        return [
            'key' => $this->value,
            'label' => $this->label(),
            'short_label' => $this->shortLabel(),
            'description' => $this->description(),
            'estimated_turnaround' => $this->estimatedTurnaround(),
            'default_purpose' => $this->defaultPurpose(),
            'alumni_focused' => $this->isAlumniFocused(),
        ];
    }
}
