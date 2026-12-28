export interface ScheduleEntry {
    id: number | string;
    day: string;
    room: string;
    start: string;
    end: string;
    start_24h?: string | null;
    end_24h?: string | null;
    notes?: string | null;
}

export interface StudentEntry {
    id: number | string;
    student_db_id: number | string | null;
    student_id: string;
    name: string;
    email?: string | null;
    status: string;
    is_grades_finalized?: boolean;
    is_grades_verified?: boolean;
    grades: {
        prelim?: number | null;
        midterm?: number | null;
        final?: number | null;
        average?: number | null;
        symbol?: string | null;
        outcome?: string | null;
        quality_points?: number | null;
        components?: Record<string, number | null>;
    };
}

export interface TeacherEntry {
    id: string | null;
    name: string;
    email?: string | null;
    department?: string | null;
    photo_url?: string | null;
}

export interface QuickAction {
    label: string;
    description: string;
    icon: string;
    href: string;
}

export interface MetricCard {
    label: string;
    value: string | number;
    meta?: string | null;
    icon: string;
}

export interface ClassPostAttachment {
    name: string;
    url: string;
    kind: "link" | "file";
}

export type AssignmentAudienceMode = "all_students" | "specific_students";

export interface AssignmentRubricLevel {
    title: string;
    description?: string | null;
}

export interface AssignmentRubricCriterion {
    title: string;
    description?: string | null;
    points: number;
    levels: AssignmentRubricLevel[];
}

export interface AssignmentStructure {
    instruction?: string | null;
    audience_mode: AssignmentAudienceMode;
    assigned_student_ids: Array<number | string>;
    rubric: AssignmentRubricCriterion[];
}

export interface RubricScoreEntry {
    criterion_index: number;
    title: string;
    points: number;
    max_points: number;
    level_title?: string | null;
}

export interface SubmissionAttemptEntry {
    id?: number;
    attempt_number: number;
    content?: string | null;
    attachments: ClassPostAttachment[];
    status: string;
    is_late?: boolean;
    points?: number | null;
    feedback?: string | null;
    rubric_scores?: RubricScoreEntry[] | null;
    submitted_at?: string | null;
    unsubmitted_at?: string | null;
    graded_at?: string | null;
}

export interface ClassCommentEntry {
    id: number;
    class_id?: number;
    class_post_id?: number;
    user_id: number;
    author_name: string;
    author_avatar?: string | null;
    author_role?: string | null;
    student_id?: number | null;
    student_name?: string | null;
    visibility: "class" | "private";
    body: string;
    can_delete?: boolean;
    created_at?: string | null;
}

export interface ClassTopicEntry {
    id: number;
    class_id?: number;
    title: string;
    description?: string | null;
    sort_order: number;
    is_collapsed?: boolean;
}

export interface ClassGradingCategoryEntry {
    id?: number;
    key: string;
    label: string;
    weight: number;
    drop_lowest_count: number;
    sort_order: number;
}

export interface ClassGradingSetup {
    preset_key: "deped_shs" | "college_standard" | "custom" | string | null;
    score_entry_mode: "raw_points" | "percentage" | "school_scale";
    transmutation_enabled: boolean;
    drop_lowest_enabled: boolean;
    treat_missing_as_zero: boolean;
    allow_excused: boolean;
    categories: ClassGradingCategoryEntry[];
}

export interface ClassworkGradebookCell {
    post_id: number;
    submission_id?: number | null;
    status: string;
    points?: number | null;
    percentage?: number | null;
    is_late?: boolean;
    is_excused?: boolean;
    is_missing?: boolean;
}

export interface ClassworkGradebookRow {
    enrollment_id: number | string;
    student_db_id?: number | string | null;
    student_id: string;
    student_name: string;
    is_finalized?: boolean;
    is_verified?: boolean;
    cells: Record<string, ClassworkGradebookCell>;
    category_averages: Record<string, number | null>;
    overall_percentage: number | null;
    transmuted_percentage: number | null;
    proposed_grade: number | null;
    proposed_symbol: string | null;
    proposed_outcome: string | null;
}

export interface ClassworkGradebookData {
    config: ClassGradingSetup;
    posts: Array<{
        id: number;
        title: string;
        type: string;
        total_points: number | null;
        due_date?: string | null;
        due_at?: string | null;
        grading_category_id?: number | null;
        grading_category_key?: string | null;
        grading_category_label?: string | null;
        term_period_key?: string | null;
    }>;
    rows: ClassworkGradebookRow[];
}

export interface SyncPreviewRow {
    enrollment_id: number | string;
    student_id: string;
    student_name: string;
    current_term_score: number | string | null;
    proposed_term_score: number | null;
    proposed_symbol: string | null;
    proposed_outcome: string | null;
    delta: number | null;
    is_finalized: boolean;
    is_verified: boolean;
    will_update: boolean;
    skip_reason: string | null;
}

export interface SyncPreviewResponse {
    term_period_key: string;
    term_label: string;
    is_shs: boolean;
    can_sync: boolean;
    rows: SyncPreviewRow[];
    summary: {
        total: number;
        will_update: number;
        skipped_locked: number;
        unchanged: number;
    };
}

export interface StudentClassworkScoreItem {
    post_id: number;
    title: string;
    type: string;
    category_label?: string | null;
    term_period_key?: string | null;
    due_date?: string | null;
    due_at?: string | null;
    total_points: number | null;
    points: number | null;
    percentage: number | null;
    status: string;
    is_late?: boolean;
    is_excused?: boolean;
    is_missing?: boolean;
    feedback?: string | null;
    graded_at?: string | null;
}

export interface StudentClassworkGradesSummary {
    items: StudentClassworkScoreItem[];
    category_averages?: Array<{
        key: string;
        label: string;
        weight: number;
        average_percentage: number | null;
    }>;
    overall_percentage?: number | null;
    transmuted_percentage?: number | null;
    transmutation_enabled?: boolean;
    proposed_grade?: number | null;
    proposed_symbol?: string | null;
    proposed_outcome?: string | null;
}

export interface MissingSubmissionStudent {
    enrollment_id: number | string;
    student_db_id: number | string;
    student_id: string;
    student_name: string;
    email?: string | null;
}

export interface ClassPostSubmissionEntry {
    id: number;
    student_db_id?: number | string | null;
    enrollment_id?: number | string | null;
    student_name: string;
    student_id: string;
    content?: string | null;
    attachments: ClassPostAttachment[];
    points?: number | null;
    feedback?: string | null;
    is_late?: boolean;
    is_excused?: boolean;
    attempt_number?: number;
    rubric_scores?: RubricScoreEntry[] | null;
    attempts?: SubmissionAttemptEntry[];
    status: string;
    submitted_at?: string | null;
    unsubmitted_at?: string | null;
    graded_at?: string | null;
}

export interface ClassPostEntry {
    id: number;
    class_id?: number;
    title: string;
    content?: string | null;
    instruction?: string | null;
    rubric?: AssignmentRubricCriterion[];
    audience_mode?: AssignmentAudienceMode;
    assigned_student_ids?: Array<number | string>;
    type: string;
    publication_status?: "draft" | "scheduled" | "published" | "archived" | string;
    published_at?: string | null;
    status?: string | null;
    priority?: string | null;
    start_date?: string | null;
    due_date?: string | null;
    due_at?: string | null;
    late_policy?: "allow" | "mark_late" | "block" | string | null;
    effective_late_policy?: "allow" | "mark_late" | "block" | string | null;
    is_overdue?: boolean;
    can_submit?: boolean;
    allow_unsubmit?: boolean;
    topic_id?: number | null;
    topic_title?: string | null;
    grading_category_id?: number | null;
    grading_category_label?: string | null;
    term_period_key?: string | null;
    progress_percent?: number | null;
    total_points?: number | null;
    assigned_faculty_id?: string | null;
    attachments: ClassPostAttachment[];
    assignment?: AssignmentStructure | null;
    submission_count?: number;
    graded_count?: number;
    comments?: ClassCommentEntry[];
    my_submission?: {
        id: number;
        content?: string | null;
        attachments?: ClassPostAttachment[];
        points?: number | null;
        feedback?: string | null;
        is_late?: boolean;
        is_excused?: boolean;
        attempt_number?: number;
        rubric_scores?: RubricScoreEntry[] | null;
        attempts?: SubmissionAttemptEntry[];
        status: string;
        submitted_at?: string | null;
        unsubmitted_at?: string | null;
        graded_at?: string | null;
    } | null;
    created_at?: string | null;
}

export type AttendanceStatus = "present" | "late" | "absent" | "excused";

export interface AttendanceRecordEntry {
    id: number;
    class_enrollment_id: number;
    student_id: number | string | null;
    status: AttendanceStatus;
    remarks?: string | null;
    student: {
        id: number | string | null;
        name: string;
        student_number: string;
        email?: string | null;
    };
}

export interface AttendanceSessionEntry {
    id: number;
    session_date?: string | null;
    starts_at?: string | null;
    ends_at?: string | null;
    schedule_id?: number | string | null;
    topic?: string | null;
    notes?: string | null;
    taken_by?: string | null;
    taken_at?: string | null;
    is_locked: boolean;
    locked_at?: string | null;
    is_no_meeting?: boolean;
    no_meeting_reason?: string | null;
    status_counts: Record<AttendanceStatus, number>;
    records: AttendanceRecordEntry[];
}

export interface LinkPreview {
    host: string;
    href: string;
}

export interface CalendarEvent {
    date: string;
    type: "recorded" | "no-meeting" | "missing";
    session_id?: number;
    reason?: string;
    stats?: {
        present: number;
        late: number;
        absent: number;
    };
}

export interface AttendanceOverview {
    sessions: AttendanceSessionEntry[];
    calendar_events?: CalendarEvent[];
    summary: {
        by_status: Record<AttendanceStatus, number>;
        total_sessions: number;
        last_taken_at?: string | null;
    };
}

export type ClassTab = "stream" | "classwork" | "resources" | "attendance" | "people" | "grades";

export interface ClassSettings {
    accent_color: string | null;
    background_color: string | null;
    banner_image: string | null;
    enable_announcements: boolean;
    enable_grade_visibility: boolean;
    enable_attendance_tracking: boolean;
    enable_performance_analytics: boolean;
    allow_late_submissions: boolean;
    enable_discussion_board: boolean;
    enable_online_resources?: boolean;
    notify_students_on_schedule_changes: boolean;
    start_date: string | null;
}
