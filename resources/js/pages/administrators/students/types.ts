import type { User } from "@/types/user";
import type { ActiveHoldSummary, DocumentDossier, IdentifierPolicy, SchoolProfile, StudentConfiguration } from "./shared-types";

export interface Branding {
    organizationName: string;
    currency: string;
}

export interface StudentOptions {
    school_years: { value: string; label: string }[];
    statuses: { value: string; label: string }[];
    classifications: string[];
    credited_subjects: { value: number; label: string }[];
    school_names: string[];
    id_changes: { value: number; label: string }[];
    enrollment_ids: { value: number; label: string }[];
    previous_period: { academic_year: string; semester: number };
    courses: { value: number; label: string }[];
    student_configuration?: StudentConfiguration;
    identifier_policy?: IdentifierPolicy;
    school_profile?: SchoolProfile;
}

export interface EnrolledClassSchedule {
    day: string;
    start_time: string;
    end_time: string;
    room: string;
}

export interface EnrolledClass {
    class_id: number;
    subject_code: string;
    subject_title: string;
    units: number;
    section: string;
    faculty: string;
    color: string;
    schedules: EnrolledClassSchedule[];
}

export interface SubjectVisibility {
    state: "visible" | "modified" | "blocked_by_hold" | "awaiting_clearance" | "draft" | "no_grade";
    is_visible_to_student: boolean;
    student_grade: number | string | null;
    student_grade_symbol: string | null;
    student_grade_outcome: string | null;
    student_remarks: string | null;
    reason: string;
    period_school_year: string | null;
    period_semester: number | null;
    is_legacy_baseline: boolean;
}

export interface ChecklistHistoryRecord {
    id: number;
    enrollment_id?: number | null;
    grade: number | string | null;
    grade_symbol?: string | null;
    grade_outcome?: string | null;
    grade_quality_points?: number | null;
    remarks: string | null;
    classification: string | null;
    school_name: string | null;
    external_subject_code: string | null;
    external_subject_title: string | null;
    external_subject_units: number | string | null;
    school_year: string | null;
    semester: number | string | null;
    academic_year: number | string | null;
    credited_subject_id?: number | null;
    visibility?: SubjectVisibility | null;
}

export interface ChecklistSubject {
    id: number;
    routeSubjectId?: number;
    enrollment_id?: number | null;
    is_enrolled?: boolean;
    code: string;
    title: string;
    units: number;
    classification: string | null;
    status: string;
    grade: number | string | null;
    grade_symbol?: string | null;
    grade_outcome?: string | null;
    grade_quality_points?: number | null;
    remarks: string | null;
    visibility?: SubjectVisibility | null;
    history: ChecklistHistoryRecord[];
    isStandaloneNonCredited?: boolean;
    academic_year?: number | string | null;
    school_year?: string | null;
    semester?: number | string | null;
    school_name?: string | null;
    external_subject_code?: string | null;
    external_subject_title?: string | null;
    external_subject_units?: number | string | null;
    credited_subject_id?: number | null;
}

export interface ChecklistSemesterGroup {
    semester: number;
    subjects: ChecklistSubject[];
}

export interface ChecklistYearGroup {
    year: number;
    semesters: ChecklistSemesterGroup[];
}

export interface GradeReleasePendingChange {
    subject_enrollment_id: number;
    label: string;
    old_grade: string | null;
    new_grade: string | null;
    change_type: "added" | "changed" | "removed";
}

export interface GradeReleaseSettings {
    require_clearance: boolean;
    require_publish: boolean;
    allow_partial_publish: boolean;
    enforce_grade_holds: boolean;
}

export interface GradeReleasePeriod {
    school_year: string;
    semester: number;
    is_current: boolean;
    direct_visibility?: boolean;
    allow_partial_publish?: boolean;
    clearance_required: boolean;
    blocked_by_hold?: boolean;
    clearance: { is_cleared: boolean; remarks: string | null; cleared_by: string | null; cleared_at: string | null } | null;
    total: number;
    graded?: number;
    missing: number;
    missing_items: string[];
    published_at: string | null;
    revision: number | null;
    needs_correction_reason: boolean;
    has_changes: boolean;
    pending_changes?: GradeReleasePendingChange[];
    is_legacy_baseline?: boolean;
    is_partial_release?: boolean;
    published_graded_count?: number;
    student_can_view?: boolean;
    can_force_publish?: boolean;
    notification_status: { mail: string; database: string; warnings: string[] } | null;
    events: Array<{
        id: number;
        event: string;
        actor: string | null;
        at: string | null;
        revision: number | null;
        reason: string | null;
        forced?: boolean;
        graded_count?: number | null;
        total_count?: number | null;
    }>;
}

export type StudentDetail = {
    year_level_options?: Array<{ value: number; label: string }>;
    id: number;
    student_id: number | string | null;
    lrn?: string | null;
    name: string;
    first_name: string | null;
    middle_name: string | null;
    last_name: string | null;
    email: string | null;
    phone: string | null;
    gender: string | null;
    birth_date: string | null;
    type: string | null;
    status: string | null;
    graduation_school_year: string | null;
    graduation_semester: number | null;
    year_graduated?: number | null;
    graduation_date?: string | null;
    honors_received?: string | null;
    employment_status?: string | null;
    employment_status_label?: string | null;
    employer_name?: string | null;
    employment_date?: string | null;
    employed_by_institution?: boolean;
    academic_year: string;
    academic_year_value: number | null;
    custom_fields?: { key: string; label: string; value: string | number | null }[];
    course: { id?: number; code: string | null; title: string | null };
    portal_account?: {
        id: number;
        name?: string;
        email: string;
        is_linked?: boolean;
        email_verified?: boolean;
        suspended?: boolean;
        email_mismatch?: boolean;
    } | null;
    active_holds?: ActiveHoldSummary[];
    profile_completion?: {
        percentage?: number;
        completed?: number;
        total?: number;
        missing_fields?: string[];
    } | null;
    dossier?: DocumentDossier;
    export_zip_url?: string | null;
    created_at: string | null;
    updated_at: string | null;
    deleted_at: string | null;
    is_trashed: boolean;
    contacts: any;
    parents: any;
    education: any;
    personal_info: any;
    documents: any;
    signature_url: string | null;
    grade_release_periods: GradeReleasePeriod[];
    grade_release_clearance_required: boolean;
    grade_release_settings?: GradeReleaseSettings;
    can_manage_grade_clearance: boolean;
    can_publish_grades: boolean;
    can_view_grade_release: boolean;
    tuition: any;
    current_school_year: string;
    current_semester: number;
    current_enrollment_id?: number | null;
    current_enrollment_url?: string | null;
    current_enrollment?: {
        id: number;
        status?: string | null;
        school_year?: string | null;
        semester?: number | null;
    } | null;
    current_enrolled_classes: EnrolledClass[];
    checklist: ChecklistYearGroup[];
    non_credited_subjects: Array<{
        id: number;
        grade: number | null;
        remarks: string | null;
        school_name: string | null;
        external_subject_code: string | null;
        external_subject_title: string | null;
        external_subject_units: number | null;
        academic_year: number | null;
        school_year: string | null;
        semester: number | null;
        linked_subject: {
            id: number;
            code: string;
            title: string;
        } | null;
    }>;
    filament: {
        view_url: string;
        edit_url: string;
    };
};

export type PrintOption = "subjects" | "schedule" | "both" | "checklist_completed" | "checklist_full" | "transcript";

export interface SubjectEnrollmentFormData {
    enrollment_record_id: number | null;
    is_new_record: boolean;
    grade: string;
    remarks: string;
    classification: string;
    school_name: string;
    external_subject_code: string;
    external_subject_title: string;
    external_subject_units: string;
    credited_subject_id: string;
    academic_year: string;
    school_year: string;
    semester: string;
}

export interface StudentShowProps {
    user: User;
    student: StudentDetail;
    options: StudentOptions;
}
