export type LegalNoticeMode = "unconfigured" | "custom" | "external_url";

export interface LegalNoticeDocument {
    mode: LegalNoticeMode;
    title: string;
    version: string;
    effective_date: string | null;
    last_updated: string | null;
    external_url: string | null;
    body: string | null;
    summary: string | null;
    template_key: string | null;
    contact_name: string | null;
    contact_email: string | null;
    contact_phone: string | null;
    contact_address: string | null;
    regulator_info: string | null;
}

export interface EnrollmentConsentConfiguration {
    heading: string;
    statement: string | null;
    marketing_label: string | null;
    terms_acknowledgement_enabled: boolean;
}

export interface LegalNoticeConfigurationData {
    privacy: LegalNoticeDocument;
    terms: LegalNoticeDocument;
    enrollment_consent: EnrollmentConsentConfiguration;
}

export interface ResolvedLegalNotice {
    scope: string;
    school_id: number | null;
    institution_name: string | null;
    configuration_id: number | null;
    revision: number | null;
    multi_school_ambiguous: boolean;
    invalid_school: boolean;
    privacy: LegalNoticeDocument;
    terms: LegalNoticeDocument;
    enrollment_consent: EnrollmentConsentConfiguration;
    privacy_page_url: string;
    terms_page_url: string;
    privacy_url: string;
    privacy_external: boolean;
    terms_url: string;
    terms_external: boolean;
    notice_hash: string;
}

export interface LegalNoticeTemplateOption {
    template_key: string;
    label: string;
    disclaimer: string;
    configuration: LegalNoticeConfigurationData;
}

export interface LegalNoticeEditorPayload {
    scope_type: "installation" | "school";
    school_id: number | null;
    scope: string;
    has_override: boolean;
    inherits_installation: boolean;
    installation_fallback_summary: {
        privacy_mode: LegalNoticeMode;
        terms_mode: LegalNoticeMode;
        revision: number;
    } | null;
    revision: number | null;
    content_sha256: string | null;
    updated_at: string | null;
    updated_by: { id: number; name: string; email: string } | null;
    configuration: LegalNoticeConfigurationData;
    templates: LegalNoticeTemplateOption[];
}

export interface LegalNoticeScopeOption {
    id: number;
    name: string;
    code: string;
    country_code: string | null;
    is_active: boolean;
}
