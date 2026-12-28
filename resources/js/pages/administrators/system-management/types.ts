import type { AnalyticsConfig, AnalyticsProviderDefinition, AnalyticsProviderInstance } from "@/types/analytics";
import type { LegalNoticeEditorPayload, LegalNoticeScopeOption } from "@/types/legal-notices";
import type { StudentConfiguration, StudentIdentifierPolicy } from "@/types/student-configuration";
import type { User } from "@/types/user";

export type SystemManagementSectionKey =
    | "school"
    | "pipeline"
    | "seo"
    | "analytics"
    | "brand"
    | "socialite"
    | "integrations"
    | "mail"
    | "email_templates"
    | "newsletter"
    | "api"
    | "notifications"
    | "finance_documents"
    | "document_templates"
    | "tuition_payment_schedule"
    | "grading"
    | "identifiers"
    | "student_configuration"
    | "legal_notices"
    | "faculty_fields"
    | "pulse"
    | "observability"
    | "log_retention"
    | "ai";

export type AiProviderKey = "anthropic" | "openai" | "gemini" | "groq" | "deepseek" | "mistral" | "openrouter" | "ollama" | "openai-compatible";

export interface AiDiscoveredModel {
    id: string;
    name: string;
    context_window?: number | null;
}

export interface AiProviderAdminConfig {
    key: AiProviderKey;
    label: string;
    driver: string;
    enabled: boolean;
    configured: boolean;
    api_key_masked: string;
    base_url: string;
    default_chat_model: string;
    default_fast_model: string;
    default_embeddings_model: string;
    custom_models: string[];
    discovered_models: AiDiscoveredModel[];
    last_fetched_at: string | null;
    requires_key: boolean;
    supports_model_fetch: boolean;
    is_custom?: boolean;
}

export interface CustomAiProviderAdminConfig {
    key: string;
    label: string;
    driver: "openai-compatible";
    enabled: boolean;
    configured: boolean;
    api_key_masked: string;
    base_url: string;
    headers?: Record<string, string>;
    default_chat_model: string;
    default_fast_model: string;
    default_embeddings_model: string;
    custom_models: string[];
    discovered_models: AiDiscoveredModel[];
    last_fetched_at: string | null;
    requires_key: boolean;
    supports_model_fetch: boolean;
    is_custom: true;
}

export interface AiConfigPayload {
    enabled: boolean;
    primary_provider: string;
    fallback_provider: string;
    failover_enabled: boolean;
    request_timeout_seconds: number;
    providers: Record<AiProviderKey, AiProviderAdminConfig>;
    custom_providers?: Record<string, CustomAiProviderAdminConfig>;
}

export interface McpServerConfig {
    id: number;
    public_id: string;
    name: string;
    description: string | null;
    transport: "web" | "local";
    url: string | null;
    command: string | null;
    command_arguments: string[];
    auth_type: "none" | "bearer" | "oauth";
    /** Presence only. The stored token is never sent to the browser. */
    has_token: boolean;
    enabled_tools: string[];
    allowed_agents: string[];
    is_active: boolean;
    timeout_seconds: number;
    cache_ttl_seconds: number;
    is_usable: boolean;
    /** True when no tool is allowlisted, so the AI cannot reach it. */
    exposes_nothing: boolean;
    assigned_to_no_agent: boolean;
    last_connected_at: string | null;
    last_error: string | null;
}

export interface McpDiscoveredTool {
    name: string;
    title: string | null;
    description: string | null;
    enabled: boolean;
}

export interface GradingConfigPayload {
    name: string;
    input_type: "numeric" | "symbol";
    numeric_min: number;
    numeric_max: number;
    direction: "higher_is_better" | "lower_is_better";
    decimal_places: number;
    include_failed_in_gwa: boolean;
    gwa_formula?: "weighted_units" | "weighted_subjects" | "unweighted";
    gwa_subject_divisor_basis?: "enrolled_subjects" | "graded_subjects" | "curriculum_subjects";
    gwa_calculation_metric?: "numeric_grade" | "quality_points";
    retake_strategy?: "latest" | "highest" | "first" | "all";
    include_credited_in_gwa?: boolean;
    zero_is_dropped?: boolean;
    treat_incomplete_as?: "exclude" | "fail";
    exclude_zero_unit_subjects?: boolean;
    transferee_scale_enabled?: boolean;
    transferee_point_scale_min?: number;
    transferee_point_scale_max?: number;
    transferee_point_passing_grade?: number;
    transferee_point_direction?: "lower_is_better" | "higher_is_better";
    transferee_conversion_method?: "formula" | "table";
    excluded_keywords: string[];
    excluded_subject_ids: number[];
    bands: GradingBandPayload[];
    components: GradingComponentPayload[];
    policy_version_id?: number;
    policy_version?: number;
}

export interface GradingBandPayload {
    id: string;
    symbol: string | null;
    label: string;
    min: number | null;
    max: number | null;
    outcome: "pass" | "fail" | "incomplete" | "withdrawn" | "non_credit";
    quality_points: number | null;
    color: string;
    sort_order: number;
}

export interface GradingComponentPayload {
    id: string;
    key: string;
    label: string;
    weight: number;
    required: boolean;
    sort_order: number;
}

export interface CourseSubjectSummary {
    id: number;
    code: string;
    title: string;
    units: number;
    year_level: number;
    semester: number;
}

export interface CourseWithSubjects {
    id: number;
    code: string;
    title: string;
    subjects: CourseSubjectSummary[];
}

export interface School {
    id: number;
    name: string;
    code: string;
    country_code?: string | null;
    school_level?: string | null;
    description?: string;
    dean_name?: string;
    dean_email?: string;
    location?: string;
    phone?: string;
    email?: string;
    is_active: boolean;
}

export interface CurriculumCapability {
    id: string;
    persisted_id: number | null;
    school_level: string;
    school_level_label: string;
    curriculum_framework: string;
    framework_label: string;
    reference: string;
    is_enabled: boolean;
    is_derived: boolean;
}

export interface SeoMetadata {
    robots?: string;
    og_image?: string;
    twitter_handle?: string;
    twitter_card?: string;
    canonical_url?: string;
}

export interface GeneralSettings {
    site_name: string;
    site_description: string | null;
    google_analytics_id?: string | null;
    analytics_enabled: boolean;
    seo_title: string | null;
    seo_keywords: string | null;
    seo_metadata: SeoMetadata | null;
    theme_color: string | null;
    currency: string | null;
    support_email: string | null;
    support_phone: string | null;
    social_network: Record<string, string | null> | null;
    email_from_address: string | null;
    email_from_name: string | null;
    school_portal_url: string | null;
    school_portal_enabled: boolean;
    online_enrollment_enabled: boolean;
    school_portal_maintenance: boolean;
    school_portal_title: string | null;
    school_portal_description: string | null;
    enrollment_courses?: number[] | null;
    school_year_string?: string | null;
    semester_name?: string | null;
}

export interface EnrollmentCourseOption {
    id: number;
    code: string;
    title: string;
}

export interface SocialiteConfig {
    facebook_client_id?: string;
    facebook_client_secret?: string;
    facebook_enabled?: boolean;
    facebook_redirect_uri?: string;
    google_client_id?: string;
    google_client_secret?: string;
    google_enabled?: boolean;
    google_redirect_uri?: string;
    twitter_client_id?: string;
    twitter_client_secret?: string;
    twitter_enabled?: boolean;
    twitter_redirect_uri?: string;
    github_client_id?: string;
    github_client_secret?: string;
    github_enabled?: boolean;
    github_redirect_uri?: string;
    linkedin_client_id?: string;
    linkedin_client_secret?: string;
    linkedin_enabled?: boolean;
    linkedin_redirect_uri?: string;
}

export interface ApplicationIntegrationsConfig {
    google_calendar: {
        enabled: boolean;
        client_id: string | null;
        client_secret: string | null;
        redirect_uri: string | null;
        auto_sync: boolean;
    };
    calendar_feed: {
        enabled: boolean;
        students_enabled: boolean;
        faculty_enabled: boolean;
        title_prefix: string | null;
        rrule_weeks: number;
    };
    microsoft: {
        enabled: boolean;
        client_id: string | null;
        client_secret: string | null;
        tenant_id: string | null;
        redirect_uri: string | null;
    };
    cloud_storage: {
        google_drive_enabled: boolean;
        google_drive_api_key: string | null;
        google_drive_client_id: string | null;
        onedrive_enabled: boolean;
        onedrive_client_id: string | null;
    };
    conferencing_and_lms: {
        zoom_enabled: boolean;
        zoom_account_id: string | null;
        zoom_client_id: string | null;
        zoom_client_secret: string | null;
        canvas_enabled: boolean;
        canvas_base_url: string | null;
        canvas_client_id: string | null;
    };
}

export interface MailConfig {
    driver: string;
    email_from_address: string;
    email_from_name: string;
    delivery_mode: "log" | "external";
    managed_by: "deployment";
}

export interface SentryConfig {
    enabled: boolean;
    dsn: string;
    environment: string;
    release: string;
    sample_rate: number;
    traces_sample_rate: number;
    profiles_sample_rate: number | null;
    send_default_pii: boolean;
    enable_logs: boolean;
    frontend_enabled: boolean;
    frontend_dsn: string;
    frontend_script: string;
    frontend_traces_sample_rate: number;
    frontend_replays_session_sample_rate: number;
    frontend_replays_on_error_sample_rate: number;
}

export type ErrorReportingProviderKey = "sentry" | "flare" | "bugsnag" | "honeybadger";

export interface SimpleErrorReportingProviderConfig {
    enabled: boolean;
    api_key: string;
    environment: string;
    release: string;
}

export interface ErrorReportingProviderMeta {
    key: ErrorReportingProviderKey;
    label: string;
    description: string;
    package: string;
    docs_url: string;
    install_command: string;
    installed: boolean;
}

export interface ErrorReportingConfig {
    providers: {
        sentry: SentryConfig;
        flare: SimpleErrorReportingProviderConfig;
        bugsnag: SimpleErrorReportingProviderConfig;
        honeybadger: SimpleErrorReportingProviderConfig;
    };
    meta: Record<ErrorReportingProviderKey, ErrorReportingProviderMeta>;
}

export type ObservabilityToolKey = "laralyze" | "pulse" | "trail" | "horizon" | "telescope" | "nightwatch" | "laraowl" | "simplestats";

export interface ObservabilityToolMeta {
    key: ObservabilityToolKey;
    label: string;
    category: "self_hosted" | "external" | "dev_only";
    description: string;
    package: string;
    installed: boolean;
    configurable: boolean;
    requires_token: boolean;
    dashboard_url: string | null;
    in_app_url: string | null;
    can_access_dashboard: boolean;
    restart_note: string | null;
}

export interface LaralyzeRecordersConfig {
    requests: boolean;
    queries: boolean;
    database: boolean;
    exceptions: boolean;
    jobs: boolean;
    scheduled_tasks: boolean;
    commands: boolean;
    cache: boolean;
    outgoing_requests: boolean;
    mail: boolean;
    notifications: boolean;
    logs: boolean;
    users: boolean;
    servers: boolean;
    visits: boolean;
}

export interface LaralyzeAlertsConfig {
    mail: string;
    has_slack_webhook: boolean;
    slack_webhook_masked: string;
    slack_webhook: string;
    clear_slack_webhook: boolean;
    has_discord_webhook: boolean;
    discord_webhook_masked: string;
    discord_webhook: string;
    clear_discord_webhook: boolean;
    every: number;
    rules_exceptions: boolean;
    rules_error_rate: number;
    rules_failed_jobs: number;
}

export interface LaralyzeToolConfig {
    enabled: boolean;
    retention: number;
    requests_sample_rate: number;
    slow_request_threshold: number;
    traces_enabled: boolean;
    traces_sample_rate: number;
    ai_recorder_enabled: boolean;
    assistant_enabled: boolean;
    recorders: LaralyzeRecordersConfig;
    alerts: LaralyzeAlertsConfig;
}

export interface PulseToolConfig {
    enabled: boolean;
    user_requests_sample_rate: number;
    slow_requests_sample_rate: number;
    slow_queries_sample_rate: number;
    cache_interactions_sample_rate: number;
}

export interface TrailToolConfig {
    enabled: boolean;
    dashboard_enabled: boolean;
    sampling: number;
    retention: number;
    capture_enabled: boolean;
    capture_system_prompt: boolean;
}

export interface TelescopeToolConfig {
    enabled: boolean;
}

export interface HorizonToolConfig {
    enabled: boolean;
}

export interface NightwatchToolConfig {
    enabled: boolean;
    has_token: boolean;
    token_masked: string;
    token: string;
    clear_token: boolean;
    requests_sample_rate: number;
    commands_sample_rate: number;
    exceptions_sample_rate: number;
    scheduled_tasks_sample_rate: number;
    capture_request_payload: boolean;
    capture_exception_source_code: boolean;
    ingest_uri: string;
}

export interface LaraowlToolConfig {
    enabled: boolean;
    server_url: string;
    has_token: boolean;
    token_masked: string;
    token: string;
    clear_token: boolean;
    requests_sample_rate: number;
    commands_sample_rate: number;
    exceptions_sample_rate: number;
    tasks_sample_rate: number;
    capture_payload: boolean;
}

export interface SimpleStatsToolConfig {
    enabled: boolean;
    api_url: string;
    has_token: boolean;
    token_masked: string;
    api_token: string;
    clear_token: boolean;
    beacon_enabled: boolean;
    log_errors: boolean;
}

export interface ObservabilityDiagnostics {
    runtime: {
        app_env: string;
        routes_cached: boolean;
        config_cached: boolean;
        snapshot_active: boolean;
    };
    laralyze: {
        storage_driver: string;
        tables_ready: boolean;
        row_count: number | null;
        ingest_backlog: number | null;
    };
    pulse: {
        storage_driver: string;
        ingest_driver: string;
        tables_ready: boolean;
        row_count: number | null;
        redis_reachable: boolean | null;
    };
    trail: {
        tables_ready: boolean;
        row_count: number | null;
        paused: boolean;
        local_cache_warning: string | null;
    };
    horizon: {
        installed: boolean;
        redis_reachable: boolean | null;
    };
    nightwatch: {
        ingest_uri: string;
        agent_reachable: boolean | null;
    };
}

export interface ObservabilityToolsPayload {
    tools: {
        laralyze: LaralyzeToolConfig;
        pulse: PulseToolConfig;
        trail: TrailToolConfig;
        horizon: HorizonToolConfig;
        telescope: TelescopeToolConfig;
        nightwatch: NightwatchToolConfig;
        laraowl: LaraowlToolConfig;
        simplestats: SimpleStatsToolConfig;
    };
    meta: Record<ObservabilityToolKey, ObservabilityToolMeta>;
    diagnostics?: ObservabilityDiagnostics;
    has_saved_overrides?: boolean;
}

export type NewsletterProviderName = "sequenzy" | "brevo" | "mailchimp";

export interface NewsletterConfig {
    enabled: boolean;
    provider: NewsletterProviderName;
    providers: {
        sequenzy: { configured: boolean };
        brevo: { configured: boolean; list_id: string };
        mailchimp: { configured: boolean; server_prefix: string; audience_id: string };
    };
}

export interface FinanceDocumentSettings {
    automatic_receipts_enabled: boolean;
    require_paper_or_reference: boolean;
    manual_invoices_enabled: boolean;
    mail_delivery_available: boolean;
}

export type DocumentTemplateTypeKey =
    | "assessment_form"
    | "certificate_of_enrollment"
    | "registration_form"
    | "grade_report"
    | "official_receipt"
    | "official_invoice";

export interface DocumentTemplateDefinition {
    key: string;
    label: string;
    description: string;
    is_default: boolean;
    badge: string;
    supported_types: string[];
    preview_palette: {
        primary: string;
        accent: string;
        surface: string;
        border: string;
    };
}

export interface DocumentTemplateProviderDefinition {
    key: string;
    label: string;
    description: string;
    supported_document_types: string[];
    templates: DocumentTemplateDefinition[];
}

export interface DocumentTemplateTypeMeta {
    key: DocumentTemplateTypeKey;
    label: string;
    description: string;
    default_orientation: "landscape" | "portrait";
}

export interface DocumentTemplateSettings {
    provider: string;
    default_template: string;
    document_templates: Record<DocumentTemplateTypeKey, string | null>;
    options: {
        paper_size: "A4" | "Letter" | "Legal";
        accent_color: string;
        effective_accent_color?: string;
        use_school_brand_color: boolean;
        show_logo: boolean;
        show_qr_verification: boolean;
        show_signatories: boolean;
        show_document_control_number: boolean;
        footer_note: string;
        signatories: {
            assessed_by_label: string;
            registrar_label: string;
            registrar_name: string;
            cashier_label: string;
            cashier_name: string;
        };
    };
    revision: number;
    updated_at: string | null;
    updated_by: { id: number; name: string; email: string } | null;
}

export interface DocumentTemplateAuditEntry {
    id: number;
    event: string;
    description: string;
    revision: number | null;
    reason: string | null;
    changed_keys: string[];
    old: Record<string, unknown>;
    attributes: Record<string, unknown>;
    ip_address: string | null;
    causer: { id: number; name: string; email: string } | null;
    created_at: string | null;
    created_at_human: string;
}

export interface TuitionPaymentScheduleInstallment {
    key: string;
    label: string;
    percentage: number;
    rounded: boolean;
    is_remainder: boolean;
}

export interface TuitionPaymentScheduleProfile {
    enabled: boolean;
    installments?: TuitionPaymentScheduleInstallment[];
    percentages: Record<string, number>;
    rounding_increment: number;
    rounding_mode: "nearest" | "down" | "up";
    rounded_terms: string[];
    remainder_term: string;
}

export interface TuitionPaymentScheduleSettings {
    profiles: Record<"college" | "shs" | "tesda" | "dhrt", TuitionPaymentScheduleProfile>;
}

export interface RegistrarReportingSettings {
    maximum_year_level: number;
}

export type EnrollmentPipelineActionType = "standard" | "department_verification" | "cashier_verification";
export type EnrollmentPipelineStepAction = "advance_status" | "department_verification" | "cashier_verification";

export interface EnrollmentPipelineStep {
    key: string;
    status: string;
    label: string;
    color: string;
    allowed_roles: string[];
    action_type: EnrollmentPipelineActionType;
    actions?: EnrollmentPipelineStepAction[];
    next_step_key?: string | null;
}

export interface EnrollmentPipelineSettings {
    submitted_label: string;
    entry_step_key?: string;
    completion_step_key?: string;
    steps: EnrollmentPipelineStep[];
    automation?: {
        auto_create_student_enrollment: boolean;
        auto_assign_subjects: boolean;
        default_new_applicant_to_first_year: boolean;
    };
}

export type EnrollmentStatMetric = "total_records" | "active_records" | "trashed_records" | "status_count" | "paid_count";

export interface EnrollmentStatsCard {
    key: string;
    label: string;
    metric: EnrollmentStatMetric;
    statuses: string[];
    color: string;
}

export interface EnrollmentStatsSettings {
    cards: EnrollmentStatsCard[];
}

export interface PulseData {
    servers: {
        servers: Record<
            string,
            {
                name: string;
                cpu_current: number;
                memory_current: number;
                memory_total: number;
                storage: Array<{ directory: string; total: number; used: number }>;
                updated_at: string;
            }
        >;
    };
    usage: {
        userRequestCounts: Array<{
            key: string;
            user: { name: string; email: string; avatar?: string };
            count: number;
        }>;
    };
    slow_requests: {
        slowRequests: Array<{
            uri: string;
            method: string;
            action: string;
            count: string;
            slowest: string;
            threshold: number;
        }>;
    };
    queues: {
        queues: Array<{
            queue: string;
            size: number;
            failed: number;
        }>;
    };
    cache: {
        allCacheInteractions: {
            hits: string;
            misses: string;
        };
    };
    slow_queries: {
        slowQueries: Array<{
            sql: string;
            count: number;
            slowest: number;
            threshold: number;
        }>;
    };
    exceptions: {
        exceptions: Array<{
            class: string;
            message: string;
            count: number;
            latest: string;
        }>;
    };
    slow_jobs: {
        slowJobs: Array<{
            job: string;
            count: number;
            slowest: number;
            threshold: number;
        }>;
    };
}

export interface BrandingSettings {
    app_name: string | null;
    app_short_name: string | null;
    organization_name: string | null;
    organization_short_name: string | null;
    organization_address: string | null;
    support_email: string | null;
    support_phone: string | null;
    tagline: string | null;
    copyright_text: string | null;
    theme_color: string | null;
    currency: string | null;
    auth_layout: "card" | "split" | "minimal" | null;
    default_country_code: string | null;
    logo: string | null;
    favicon: string | null;
}

export interface PusherConfig {
    app_id: string;
    key: string;
    secret: string;
    cluster: string;
}

export interface SmsConfig {
    provider: string;
    api_key: string;
    sender_id: string;
}

export interface NotificationChannelConfig {
    enabled_channels: string[];
    pusher: PusherConfig;
    sms: SmsConfig;
}

export type ThirdPartyServicesConfig = Record<string, Record<string, string | null>>;

export interface ApiManagementConfig {
    public_api_enabled: boolean;
    public_settings_enabled: boolean;
    public_settings_fields: string[];
    mcp_enabled?: boolean;
    mcp_write_enabled?: boolean;
}

export interface MobilePasskeyWhiteLabelApp {
    label: string;
    package_name: string;
    sha256_fingerprints: string[];
    enabled: boolean;
}

export interface MobilePasskeysDiagnostics {
    is_enabled: boolean;
    relying_party_id: string;
    app_url: string;
    is_https: boolean;
    assetlinks_url: string;
    android_origins: string[];
    assetlinks_preview: Array<{
        relation: string[];
        target: {
            namespace: string;
            package_name: string;
            sha256_cert_fingerprints: string[];
        };
    }>;
    warnings: string[];
}

export interface MobilePasskeysConfig {
    mode: "auto" | "enabled" | "disabled";
    include_official_app: boolean;
    official_extra_sha256: string[];
    white_label_apps: MobilePasskeyWhiteLabelApp[];
    env_official_package: string;
    env_official_sha256: string[];
    env_white_label_package: string;
    env_white_label_sha256: string[];
    env_passkeys_enabled: boolean | null;
    diagnostics: MobilePasskeysDiagnostics;
}

export interface StudentTypePrefixes {
    college: string;
    tesda: string;
    dhrt: string;
    shs: string;
}

export interface IdSequenceConfig extends StudentIdentifierPolicy {
    preview_error?: string;
    key: "student" | "staff";
    label: string;
    start_number: number;
    next_number: number;
    increment_by: number;
    padding: number | null;
    preview: string;
    prefix_mode?: "none" | "static" | "year" | "by_type";
    prefix_value?: string | null;
    enforce_prefix?: boolean;
    enforce_length?: boolean;
    exact_length?: number | null;
    min_length?: number | null;
    max_length?: number | null;
    type_prefixes?: StudentTypePrefixes;
    type_previews?: Record<string, string>;
    counter_scope: "shared" | "by_type";
    type_next_numbers?: Record<string, number>;
}

export type FacultyFieldType = "text" | "date" | "number" | "select";

export interface FacultyFieldDefinition {
    id: number;
    key: string;
    label: string;
    field_type: FacultyFieldType;
    is_required: boolean;
    is_sensitive: boolean;
    help_text: string | null;
    options: string[];
    source_header_aliases: string[];
    display_order: number;
    is_active: boolean;
}

export interface PublicApiFieldDefinition {
    label: string;
    description: string;
    input: string;
    editable: boolean;
}

export interface SocialNetworkSettings {
    facebook?: string | null;
    instagram?: string | null;
    twitter?: string | null;
    linkedin?: string | null;
    youtube?: string | null;
    tiktok?: string | null;
    [key: string]: string | null | undefined;
}

export interface SystemManagementSectionAccess {
    can_view: boolean;
    can_update: boolean;
    view_permission: string;
    update_permission: string | null;
}

export interface SystemManagementAccess {
    active_section: SystemManagementSectionKey | null;
    sections: Record<SystemManagementSectionKey, SystemManagementSectionAccess>;
}

export type SanityConfig = Record<string, unknown>;

export type PushNotificationCategoryKey = "suspension" | "announcement" | "event" | "reminder" | "emergency" | "custom";
export type PushNotificationAudienceKey = "all" | "students" | "faculty" | "admins";

export interface PushNotificationCategoryDefinition {
    key: PushNotificationCategoryKey;
    label: string;
    description: string;
    default_channel: "ko_announcements" | "ko_classes";
    default_urgent: boolean;
}

export interface PushNotificationAudienceStat {
    label: string;
    users: number;
    devices: number;
}

export interface PushNotificationTemplateItem {
    id: number;
    slug: string;
    name: string;
    category: PushNotificationCategoryKey;
    title: string;
    body: string;
    default_audience: PushNotificationAudienceKey;
    channel: "ko_announcements" | "ko_classes";
    is_urgent: boolean;
    is_system: boolean;
    updated_at: string | null;
}

export interface PushNotificationCampaignItem {
    id: number;
    template_id: number | null;
    category: PushNotificationCategoryKey;
    title: string;
    body: string;
    audience: PushNotificationAudienceKey;
    audience_label: string;
    channel: string;
    is_urgent: boolean;
    publish_announcement: boolean;
    announcement_id: number | null;
    target_users_count: number;
    in_app_sent_count: number;
    push_devices_targeted: number;
    push_sent_count: number;
    push_failed_count: number;
    status: string;
    sent_by_name: string;
    sent_at: string | null;
    sent_at_human: string;
}

export interface PushNotificationOverview {
    fcm_configured: boolean;
    fcm_enabled: boolean;
    fcm_project_id: string;
    daily_briefing_hour: number;
    default_lead_minutes: number;
    audience_stats: Record<PushNotificationAudienceKey, PushNotificationAudienceStat>;
    categories: PushNotificationCategoryDefinition[];
    templates: PushNotificationTemplateItem[];
    recent_campaigns: PushNotificationCampaignItem[];
}

export interface SystemManagementPageProps {
    student_configuration: StudentConfiguration;
    user: User;
    general_settings: GeneralSettings;
    active_school: School | null;
    schools: School[];
    curriculum_capabilities?: CurriculumCapability[];
    sanity_config: SanityConfig;
    socialite_config: SocialiteConfig;
    mail_config: MailConfig;
    newsletter_config: NewsletterConfig;
    ai_config?: AiConfigPayload;
    mcp_servers?: McpServerConfig[];
    trail_dashboard_url?: string | null;
    analytics: AnalyticsConfig;
    /** Every provider Koakademy knows how to render, for the dynamic UI. */
    analytics_catalog: AnalyticsProviderDefinition[];
    /** The rows currently saved for this installation. */
    analytics_providers: AnalyticsProviderInstance[];
    sentry: SentryConfig;
    error_reporting: ErrorReportingConfig;
    observability_tools?: ObservabilityToolsPayload;
    branding: BrandingSettings;
    enrollment_pipeline: EnrollmentPipelineSettings;
    enrollment_stats: EnrollmentStatsSettings;
    api_management: ApiManagementConfig;
    mobile_passkeys?: MobilePasskeysConfig | null;
    grading_config: GradingConfigPayload;
    grade_release_clearance_required: boolean;
    grade_release_settings?: {
        require_clearance: boolean;
        require_publish: boolean;
        allow_partial_publish: boolean;
        enforce_grade_holds: boolean;
    };
    id_sequences: {
        student: IdSequenceConfig;
        staff: IdSequenceConfig;
    };
    courses_with_subjects: CourseWithSubjects[];
    available_enrollment_courses?: EnrollmentCourseOption[];
    public_api_url: string;
    mcp_server_url?: string;
    public_api_fields: Record<string, PublicApiFieldDefinition>;
    available_roles: string[];
    notification_channels: NotificationChannelConfig;
    push_notifications?: PushNotificationOverview;
    finance_document_settings: FinanceDocumentSettings;
    document_template_settings?: DocumentTemplateSettings;
    document_template_providers?: DocumentTemplateProviderDefinition[];
    document_template_types?: DocumentTemplateTypeMeta[];
    document_template_audit_logs?: DocumentTemplateAuditEntry[];
    tuition_payment_schedule_settings: TuitionPaymentScheduleSettings;
    application_integrations?: ApplicationIntegrationsConfig;
    third_party_services: ThirdPartyServicesConfig;
    access: SystemManagementAccess;
    system_semester?: number | null;
    system_school_year_start?: number | null;
    system_school_year_end?: number | null;
    system_school_starting_date?: string | null;
    system_school_ending_date?: string | null;
    available_semesters?: Record<number, string>;
    available_school_years?: Record<number, string>;
    registrar_reporting: RegistrarReportingSettings;
    legal_notices_editor?: LegalNoticeEditorPayload;
    legal_notice_scopes?: {
        can_manage_installation: boolean;
        schools: LegalNoticeScopeOption[];
    };
    [key: string]: unknown;
}
