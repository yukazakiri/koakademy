import { ClassPostEntry } from "@/types/class-detail-types";

export const classPostTypeMeta: Record<string, { label: string; tone: string }> = {
    announcement: { label: "Announcement", tone: "bg-blue-500/10 text-blue-700 dark:text-blue-300" },
    quiz: { label: "Quiz", tone: "bg-rose-500/10 text-rose-700 dark:text-rose-300" },
    assignment: { label: "Assignment", tone: "bg-amber-500/10 text-amber-700 dark:text-amber-300" },
    activity: { label: "Activity", tone: "bg-emerald-500/10 text-emerald-700 dark:text-emerald-300" },
};

export const classPostStatusLabels: Record<string, string> = {
    backlog: "Assigned",
    in_progress: "Assigned",
    review: "Turned in",
    blocked: "Missing",
    done: "Graded",
    draft: "Draft",
    scheduled: "Scheduled",
    published: "Published",
    archived: "Archived",
};

export function isSubmittablePost(post: Pick<ClassPostEntry, "type" | "can_submit">): boolean {
    if (post.can_submit !== undefined) {
        return Boolean(post.can_submit);
    }
    return ["assignment", "activity", "quiz"].includes(post.type);
}

export function parseClassDate(value?: string | null): Date | null {
    if (!value) return null;

    const ymd = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
    if (ymd) {
        return new Date(Number(ymd[1]), Number(ymd[2]) - 1, Number(ymd[3]));
    }

    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? null : date;
}

export function formatClassDate(value?: string | null, includeTime = false): string {
    const date = parseClassDate(value);
    if (!date) return "";

    return new Intl.DateTimeFormat(undefined, includeTime ? { dateStyle: "medium", timeStyle: "short" } : { dateStyle: "medium" }).format(date);
}

export function getEffectiveDueTimestamp(post: Pick<ClassPostEntry, "due_at" | "due_date">): number | null {
    if (post.due_at) {
        const dt = parseClassDate(post.due_at);
        if (dt) return dt.getTime();
    }
    if (post.due_date) {
        const d = parseClassDate(post.due_date);
        if (d) {
            if (/^\d{4}-\d{2}-\d{2}$/.test(post.due_date)) {
                d.setHours(23, 59, 59, 999);
            }
            return d.getTime();
        }
    }
    return null;
}

export function isClassPostOverdue(post: ClassPostEntry, nowMs = Date.now()): boolean {
    const sub = post.my_submission;
    const isActivelySubmitted = Boolean(sub && sub.status !== "unsubmitted" && sub.status !== "draft");
    if (isActivelySubmitted) return false;

    if (post.is_overdue !== undefined) {
        return Boolean(post.is_overdue);
    }

    const dueMs = getEffectiveDueTimestamp(post);
    if (dueMs === null) return false;
    return dueMs < nowMs;
}

export type StudentWorkStatus = "Assigned" | "Turned in" | "Graded" | "Missing" | "Late" | "Excused";

export function getStudentWorkStatus(post: ClassPostEntry): {
    label: StudentWorkStatus;
    tone: "default" | "success" | "warning" | "destructive" | "secondary";
} {
    const sub = post.my_submission;
    if (sub?.is_excused) {
        return { label: "Excused", tone: "secondary" };
    }
    if (sub && (sub.status === "graded" || sub.status === "returned" || sub.points !== null && sub.points !== undefined)) {
        return { label: "Graded", tone: "success" };
    }
    if (sub && sub.status === "submitted") {
        if (sub.is_late) {
            return { label: "Late", tone: "warning" };
        }
        return { label: "Turned in", tone: "default" };
    }
    if (isClassPostOverdue(post)) {
        return { label: "Missing", tone: "destructive" };
    }
    return { label: "Assigned", tone: "secondary" };
}

export function formatScoreNumber(value: number): string {
    if (Number.isInteger(value)) return String(value);
    return Number(value.toFixed(2)).toString();
}

export function formatSubmissionScore(points: number | null | undefined, totalPoints: number | null | undefined): string {
    if (points === null || points === undefined) {
        return "Graded";
    }
    if (totalPoints === null || totalPoints === undefined || totalPoints <= 0) {
        return `${formatScoreNumber(points)} pts · Graded (no point cap)`;
    }
    const pct = Math.round((points / totalPoints) * 100);
    return `${formatScoreNumber(points)} / ${formatScoreNumber(totalPoints)} · ${pct}%`;
}

export function canStudentUnsubmit(post: ClassPostEntry, nowMs = Date.now()): boolean {
    const sub = post.my_submission;
    if (!sub || sub.status !== "submitted") return false;
    if (post.allow_unsubmit === false) return false;
    const effectiveLatePolicy = post.effective_late_policy ?? post.late_policy ?? "block";
    if (effectiveLatePolicy === "block") {
        const dueMs = getEffectiveDueTimestamp(post);
        if (dueMs !== null ? dueMs < nowMs : Boolean(post.is_overdue)) {
            return false;
        }
    }
    return true;
}

export function canStudentSubmit(post: ClassPostEntry, nowMs = Date.now()): boolean {
    if (!isSubmittablePost(post)) return false;
    const sub = post.my_submission;
    if (sub && (sub.status === "submitted" || sub.status === "graded" || sub.status === "returned" || sub.is_excused)) {
        return false;
    }
    const effectiveLatePolicy = post.effective_late_policy ?? post.late_policy ?? "block";
    if (effectiveLatePolicy === "block" && isClassPostOverdue(post, nowMs)) {
        return false;
    }
    return true;
}
