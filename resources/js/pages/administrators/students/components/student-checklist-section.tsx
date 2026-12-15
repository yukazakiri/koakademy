import { retryNotifications } from "@/actions/App/Http/Controllers/AdministratorGradeReleaseController";
import { GwaBreakdownButton } from "@/components/gwa-breakdown-dialog";
import { Badge, Badge as ReuiBadge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { useGradingConfig } from "@/hooks/use-grading-config";
import { resolveGradeStatusBadge } from "@/lib/grade-status";
import {
    computeChecklistSummary,
    computeGwa,
    computeGwaBreakdown,
    convertTransfereePointToPercentage,
    formatGwa,
    getGwaExclusionMatch,
    gwaToneClass,
    isCollegeStudentType,
    isPassingGrade,
    isPassingOutcome,
    isSubjectFailed,
    isTransfereeDecimalGrade,
    parseNumericGrade,
    resolveDisplayedSubjectUnits,
    type GradingConfig,
} from "@/lib/gwa";
import { useForm } from "@inertiajs/react";
import { AlertTriangle, CheckCircle2, ChevronDown, ChevronUp, Eye, EyeOff, FileText, History, Info, Lock, Plus, RotateCcw, Settings2, ShieldAlert, Zap } from "lucide-react";
import { Fragment, useMemo, useState } from "react";
import { toast } from "sonner";
import type {
    ChecklistHistoryRecord,
    ChecklistSemesterGroup,
    ChecklistSubject,
    ChecklistYearGroup,
    GradeReleasePeriod,
    StudentDetail,
    SubjectVisibility,
} from "../types";
import { GradeClearanceDialog, GradePublishDialog, GradeUnpublishDialog } from "./grade-release-section";

interface StudentChecklistSectionProps {
    student: StudentDetail;
    onPrintTranscript: () => void;
    onAddNonCreditedSubject: () => void;
    onSubjectClick: (subject: ChecklistSubject) => void;
    classificationBadgeVariant: (classification: string | null | undefined) => "info-light" | "success-light" | "warning-light";
    onManageReleases: () => void;
}

type VisibilityFilter = "all" | "needs_publish" | "awaiting_clearance" | "missing_grade" | "visible" | "excluded";

function hasDisplayGrade(value: number | string | null | undefined): value is number | string {
    return value !== null && value !== undefined && value !== "" && value !== "-";
}

function getYearLabel(year: number): string {
    if (year === 1) {
        return "1st Year";
    }

    if (year === 2) {
        return "2nd Year";
    }

    if (year === 3) {
        return "3rd Year";
    }

    if (year === 4) {
        return "4th Year";
    }

    if (year === 11 || year === 12) {
        return `Grade ${year}`;
    }

    return `${year}th Year`;
}

function getSemesterLabel(semester: number): string {
    if (semester === 1) {
        return "1st Semester";
    }

    if (semester === 2) {
        return "2nd Semester";
    }

    if (semester === 3) {
        return "Summer";
    }

    return `Semester ${semester}`;
}

function collectYearSubjects(yearGroup: ChecklistYearGroup): ChecklistSubject[] {
    return yearGroup.semesters.flatMap((sem: ChecklistSemesterGroup) => sem.subjects);
}

function gradePasses(grade: number | string | null, config: GradingConfig, outcome?: string | null, classification?: string | null): boolean {
    if (outcome) {
        return isPassingOutcome(outcome);
    }

    if (!hasDisplayGrade(grade)) {
        return false;
    }

    return isPassingGrade(grade, config, classification);
}

function toStudentPreviewSubject(subject: ChecklistSubject): ChecklistSubject {
    const vis = subject.visibility;
    const studentGrade = vis?.is_visible_to_student ? (vis.student_grade_symbol ?? vis.student_grade ?? null) : null;
    const studentOutcome = vis?.is_visible_to_student ? (vis.student_grade_outcome ?? null) : null;
    const studentStatus = !subject.is_enrolled
        ? "Not Completed"
        : hasDisplayGrade(studentGrade)
          ? subject.status
          : "In Progress";

    return {
        ...subject,
        grade: studentGrade,
        grade_symbol: vis?.is_visible_to_student ? (vis.student_grade_symbol ?? null) : null,
        grade_outcome: studentOutcome,
        remarks: vis?.is_visible_to_student ? (vis.student_remarks ?? null) : null,
        status: studentStatus,
        history: (subject.history ?? []).map((h) => {
            const hVis = h.visibility;
            const hGrade = hVis?.is_visible_to_student ? (hVis.student_grade_symbol ?? hVis.student_grade ?? null) : null;
            return {
                ...h,
                grade: hGrade,
                grade_symbol: hVis?.is_visible_to_student ? (hVis.student_grade_symbol ?? null) : null,
                grade_outcome: hVis?.is_visible_to_student ? (hVis.student_grade_outcome ?? null) : null,
                remarks: hVis?.is_visible_to_student ? (hVis.student_remarks ?? null) : null,
            };
        }),
    };
}

function flattenSubjectsForGwa(subjects: ChecklistSubject[], config: GradingConfig): GwaItemLike[] {
    if (config.retake_strategy === "all") {
        return subjects.flatMap<GwaItemLike>((s) => {
            if (s.history && s.history.length > 1) {
                return s.history.map((h) => ({
                    id: h.id,
                    subject_id: s.id,
                    code: s.code,
                    title: s.title,
                    units: s.units,
                    grade: h.grade,
                    grade_symbol: h.grade_symbol,
                    grade_outcome: h.grade_outcome,
                    grade_quality_points: h.grade_quality_points,
                    enrollment_id: h.enrollment_id ?? h.id,
                    is_enrolled: true,
                    classification: h.classification ?? s.classification,
                }));
            }
            return [s];
        });
    }
    return subjects;
}

function VisibilityBadge({ visibility, isEnrolled }: { visibility?: SubjectVisibility | null; isEnrolled?: boolean }) {
    if (!isEnrolled || !visibility) {
        return <span className="text-muted-foreground/50 text-xs">—</span>;
    }

    switch (visibility.state) {
        case "visible":
            return (
                <Badge
                    variant="outline"
                    title={visibility.reason}
                    className="gap-1 border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300"
                >
                    <Eye className="h-3 w-3" />
                    Visible
                </Badge>
            );
        case "modified":
            return (
                <Badge
                    variant="outline"
                    title={visibility.reason}
                    className="gap-1 border-amber-500/40 bg-amber-500/15 text-amber-800 dark:text-amber-300"
                >
                    <AlertTriangle className="h-3 w-3" />
                    Sees {visibility.student_grade ?? "old"}
                </Badge>
            );
        case "blocked_by_hold":
            return (
                <Badge variant="destructive" title={visibility.reason} className="gap-1">
                    <ShieldAlert className="h-3 w-3" />
                    Blocked by hold
                </Badge>
            );
        case "awaiting_clearance":
            return (
                <Badge
                    variant="outline"
                    title={visibility.reason}
                    className="gap-1 border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300"
                >
                    <Lock className="h-3 w-3" />
                    Awaiting clearance
                </Badge>
            );
        case "draft":
            return (
                <Badge
                    variant="secondary"
                    title={visibility.reason}
                    className="gap-1 text-slate-700 dark:text-slate-300"
                >
                    <EyeOff className="h-3 w-3" />
                    Draft · Hidden
                </Badge>
            );
        default:
            return (
                <Badge variant="outline" title={visibility.reason} className="text-muted-foreground gap-1 text-[11px]">
                    Not graded
                </Badge>
            );
    }
}

function formatMissingGradesSummary(items: string[]): { shortText: string; fullText: string } {
    const cleaned = items
        .map((item) => item.replace(/^Subject:\s*/i, "").trim())
        .filter((item) => item.length > 0);
    const fullText = cleaned.join(", ");
    const shown = cleaned.slice(0, 5).join(", ");
    const overflow = cleaned.length > 5 ? ` +${cleaned.length - 5} more` : "";
    return {
        shortText: `Missing (${cleaned.length}): ${shown}${overflow}`,
        fullText,
    };
}

export function StudentChecklistSection({
    student,
    onPrintTranscript,
    onAddNonCreditedSubject,
    onSubjectClick,
    classificationBadgeVariant,
    onManageReleases,
}: StudentChecklistSectionProps) {
    const gradingConfig = useGradingConfig();
    const isCollege = isCollegeStudentType(student.type);
    const [viewMode, setViewMode] = useState<"admin" | "student">("admin");
    const [visibilityFilter, setVisibilityFilter] = useState<VisibilityFilter>("all");
    const [selectedYear, setSelectedYear] = useState<string>(() => String(student.checklist[0]?.year ?? ""));
    const [releaseDrawerOpen, setReleaseDrawerOpen] = useState(false);
    const [inlineMathOpen, setInlineMathOpen] = useState(false);
    const [publishing, setPublishing] = useState<{ period: GradeReleasePeriod; force: boolean } | null>(null);
    const [clearing, setClearing] = useState<GradeReleasePeriod | null>(null);
    const [unpublishing, setUnpublishing] = useState<GradeReleasePeriod | null>(null);
    const retryForm = useForm({ school_year: "", semester: 1 });
    const requiresPublish = student.grade_release_settings?.require_publish ?? true;
    const requiresClearance = student.grade_release_settings?.require_clearance ?? student.grade_release_clearance_required;
    const allowsPartialPublish = student.grade_release_settings?.allow_partial_publish ?? true;
    const enforcesGradeHolds = student.grade_release_settings?.enforce_grade_holds ?? true;
    const gradeBlockingHolds = enforcesGradeHolds ? (student.active_holds ?? []).filter((hold) => hold.blocks_grade_release) : [];

    const effectiveChecklist = useMemo(() => {
        if (viewMode === "admin") {
            return student.checklist;
        }

        return student.checklist.map((yearGroup) => ({
            ...yearGroup,
            semesters: yearGroup.semesters.map((semesterGroup) => ({
                ...semesterGroup,
                subjects: semesterGroup.subjects.map(toStudentPreviewSubject),
            })),
        }));
    }, [student.checklist, viewMode]);

    const visibilityStats = useMemo(() => {
        const allSubjects = student.checklist.flatMap(collectYearSubjects);
        let visible = 0;
        let draft = 0;
        let modified = 0;
        let awaitingClearance = 0;
        let missingGrade = 0;
        let excludedPolicy = 0;

        for (const subject of allSubjects) {
            if (getGwaExclusionMatch(subject, gradingConfig)) {
                excludedPolicy++;
            }
            if (!subject.is_enrolled || !subject.visibility) {
                continue;
            }
            switch (subject.visibility.state) {
                case "visible":
                    visible++;
                    break;
                case "draft":
                    draft++;
                    break;
                case "modified":
                    modified++;
                    break;
                case "blocked_by_hold":
                case "awaiting_clearance":
                    awaitingClearance++;
                    break;
                case "no_grade":
                    missingGrade++;
                    break;
            }
        }

        return {
            visible,
            draft,
            modified,
            needsPublish: draft + modified,
            awaitingClearance,
            missingGrade,
            excludedPolicy,
        };
    }, [student.checklist, gradingConfig]);

    const releasePeriodsWithSubjects = useMemo(
        () => (student.grade_release_periods ?? []).filter((period) => period.total > 0),
        [student.grade_release_periods],
    );

    const overallGwaItems = useMemo(
        () => flattenSubjectsForGwa(effectiveChecklist.flatMap(collectYearSubjects), gradingConfig),
        [effectiveChecklist, gradingConfig],
    );

    const overallBreakdown = useMemo(
        () => computeGwaBreakdown(overallGwaItems, { config: gradingConfig }),
        [overallGwaItems, gradingConfig],
    );
    const overallGwa = overallBreakdown.result;

    const matchReleasePeriodForSemester = (liveSubjects: ChecklistSubject[], semester: number): GradeReleasePeriod | null => {
        if (releasePeriodsWithSubjects.length === 0) return null;
        const counts = new Map<string, number>();
        for (const subj of liveSubjects) {
            if (subj.is_enrolled && subj.school_year) {
                const key = subj.school_year.trim();
                counts.set(key, (counts.get(key) ?? 0) + 1);
            }
        }
        let dominantSy: string | null = null;
        let maxCount = 0;
        for (const [sy, count] of counts.entries()) {
            if (count > maxCount) {
                dominantSy = sy;
                maxCount = count;
            }
        }
        if (dominantSy) {
            const exact = releasePeriodsWithSubjects.find(
                (p) => p.semester === semester && p.school_year.trim().toLowerCase() === dominantSy!.toLowerCase(),
            );
            if (exact) return exact;
        }
        const semMatches = releasePeriodsWithSubjects.filter((p) => p.semester === semester);
        return semMatches.length === 1 ? semMatches[0] : null;
    };

    const overallSummary = useMemo(
        () => computeChecklistSummary(effectiveChecklist.flatMap(collectYearSubjects), { config: gradingConfig }),
        [effectiveChecklist, gradingConfig],
    );

    const yearGwaMap = useMemo(() => {
        const map = new Map<number, GwaResult>();
        for (const yearGroup of effectiveChecklist) {
            map.set(yearGroup.year, computeGwa(flattenSubjectsForGwa(collectYearSubjects(yearGroup), gradingConfig), { config: gradingConfig }));
        }
        return map;
    }, [effectiveChecklist, gradingConfig]);

    const yearSummaryMap = useMemo(() => {
        const map = new Map<number, ChecklistSummaryResult>();
        for (const yearGroup of effectiveChecklist) {
            map.set(yearGroup.year, computeChecklistSummary(collectYearSubjects(yearGroup), { config: gradingConfig }));
        }
        return map;
    }, [effectiveChecklist, gradingConfig]);

    const semesterGwaMap = useMemo(() => {
        const map = new Map<string, GwaResult>();
        for (const yearGroup of effectiveChecklist) {
            for (const semesterGroup of yearGroup.semesters) {
                map.set(
                    `${yearGroup.year}-${semesterGroup.semester}`,
                    computeGwa(flattenSubjectsForGwa(semesterGroup.subjects, gradingConfig), { config: gradingConfig }),
                );
            }
        }
        return map;
    }, [effectiveChecklist, gradingConfig]);

    const semesterSummaryMap = useMemo(() => {
        const map = new Map<string, ChecklistSummaryResult>();
        for (const yearGroup of effectiveChecklist) {
            for (const semesterGroup of yearGroup.semesters) {
                map.set(
                    `${yearGroup.year}-${semesterGroup.semester}`,
                    computeChecklistSummary(semesterGroup.subjects, { config: gradingConfig }),
                );
            }
        }
        return map;
    }, [effectiveChecklist, gradingConfig]);

    const matchesFilter = (subject: ChecklistSubject): boolean => {
        if (visibilityFilter === "all") {
            return true;
        }
        if (visibilityFilter === "excluded") {
            return Boolean(getGwaExclusionMatch(subject, gradingConfig));
        }
        if (!subject.is_enrolled || !subject.visibility) {
            return false;
        }
        if (visibilityFilter === "needs_publish") {
            return subject.visibility.state === "draft" || subject.visibility.state === "modified";
        }
        if (visibilityFilter === "awaiting_clearance") {
            return subject.visibility.state === "awaiting_clearance" || subject.visibility.state === "blocked_by_hold";
        }
        if (visibilityFilter === "missing_grade") {
            return subject.visibility.state === "no_grade";
        }
        if (visibilityFilter === "visible") {
            return subject.visibility.state === "visible";
        }
        return true;
    };

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-4">
                <div className="flex flex-wrap items-center gap-3">
                    <h3 className="text-lg font-bold">Checklist</h3>
                    <div className="bg-muted inline-flex items-center rounded-lg border p-0.5 text-xs">
                        <button
                            type="button"
                            onClick={() => setViewMode("admin")}
                            className={`rounded-md px-2.5 py-1 font-medium transition-colors ${
                                viewMode === "admin" ? "bg-background text-foreground shadow-xs" : "text-muted-foreground hover:text-foreground"
                            }`}
                        >
                            Admin View (Live)
                        </button>
                        <button
                            type="button"
                            onClick={() => setViewMode("student")}
                            className={`inline-flex items-center gap-1 rounded-md px-2.5 py-1 font-medium transition-colors ${
                                viewMode === "student" ? "bg-background text-foreground shadow-xs" : "text-muted-foreground hover:text-foreground"
                            }`}
                        >
                            <Eye className="h-3.5 w-3.5" />
                            Student View Preview
                        </button>
                    </div>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <a
                        href="/administrators/system-management/grading"
                        className="hover:bg-muted inline-flex h-9 items-center gap-2 rounded-md border px-3 text-sm font-medium transition-colors"
                    >
                        <Settings2 className="h-4 w-4" />
                        Grading &amp; Release Policy
                    </a>
                    <Button type="button" variant="outline" className="gap-2" onClick={onPrintTranscript}>
                        <FileText className="h-4 w-4" />
                        Transcript of Records
                    </Button>
                    <Button type="button" variant="outline" className="gap-2" onClick={onAddNonCreditedSubject}>
                        <Plus className="h-4 w-4" />
                        Add Non-Credited Subject
                    </Button>
                </div>
            </div>

            {viewMode === "student" && (
                <div className="rounded-lg border border-blue-500/30 bg-blue-500/10 px-4 py-3 text-sm text-blue-900 dark:text-blue-200">
                    <div className="flex items-center gap-2 font-semibold">
                        <Eye className="h-4 w-4 shrink-0" />
                        <span>Previewing what {student.name} currently sees on the Student Portal</span>
                    </div>
                    <p className="mt-0.5 text-xs opacity-90">
                        Draft grades, unpublished edits, ungraded subjects, and uncleared semesters are hidden or show their previously published
                        values. Click any row to edit its live admin record.
                    </p>
                </div>
            )}

            {/* Fluent Action Deck: Single Calm Action InfoBar + Collapsible Term Release & Clearance Drawer */}
            {student.can_view_grade_release && releasePeriodsWithSubjects.length > 0 && (() => {
                const pendingTermsCount = releasePeriodsWithSubjects.filter(
                    (p) => p.has_changes || !p.published_at || (p.clearance_required && !p.clearance?.is_cleared),
                ).length;

                let bannerTone = "border-emerald-500/30 bg-emerald-500/10 text-emerald-900 dark:text-emerald-200";
                let bannerTitle = `All ${visibilityStats.visible} recorded grade${visibilityStats.visible === 1 ? " is" : "s are"} live on the Student Portal`;
                let bannerBody = "Switch to Student View Preview above anytime to verify the portal view, or manage terms in the drawer.";
                let toggleLabel = `Manage Terms (${releasePeriodsWithSubjects.length})`;
                let BannerIcon = CheckCircle2;

                if (gradeBlockingHolds.length > 0) {
                    bannerTone = "border-rose-500/35 bg-rose-500/10 text-rose-900 dark:text-rose-200";
                    bannerTitle = `Action needed: ${gradeBlockingHolds.length} active blocking hold${gradeBlockingHolds.length === 1 ? "" : "s"} hiding student grades`;
                    bannerBody = `${gradeBlockingHolds.map((h) => `${h.title} (${h.office_label})`).join(" · ")}. Release the hold in Active Holds on the right sidebar.`;
                    toggleLabel = `Review Terms (${releasePeriodsWithSubjects.length})`;
                    BannerIcon = ShieldAlert;
                } else if (visibilityStats.needsPublish > 0) {
                    bannerTone = "border-amber-500/35 bg-amber-500/10 text-amber-900 dark:text-amber-200";
                    bannerTitle = `Action needed: ${visibilityStats.needsPublish} saved grade${visibilityStats.needsPublish === 1 ? " is" : "s are"} still hidden drafts across ${Math.max(1, pendingTermsCount)} term${pendingTermsCount === 1 ? "" : "s"}`;
                    bannerBody = `${requiresPublish ? "Manual Publish is ON" : "Direct Visibility is ON"} · ${requiresClearance ? "Clearance Required" : "Clearance Optional"}. Publish or clear terms inside the drawer — or switch to Direct Mode in Grading & Release Policy.`;
                    toggleLabel = `Review & Publish (${visibilityStats.needsPublish})`;
                    BannerIcon = Info;
                } else if (visibilityStats.awaitingClearance > 0) {
                    bannerTone = "border-amber-500/35 bg-amber-500/10 text-amber-900 dark:text-amber-200";
                    bannerTitle = `Action needed: ${visibilityStats.awaitingClearance} posted grade${visibilityStats.awaitingClearance === 1 ? " is" : "s are"} waiting on semester clearance`;
                    bannerBody = "Grades are posted, but hidden until clearance is approved. Open the drawer or approve right on the semester header.";
                    toggleLabel = `Review & Clear (${visibilityStats.awaitingClearance})`;
                    BannerIcon = Lock;
                } else if (visibilityStats.visible === 0) {
                    bannerTone = "border-sky-500/30 bg-sky-500/10 text-sky-900 dark:text-sky-200";
                    bannerTitle = "No grades recorded yet — click any subject row below to post a grade";
                    bannerBody = !requiresPublish
                        ? requiresClearance
                            ? "Direct visibility is active — posted grades appear to the student once semester clearance is approved."
                            : "Direct visibility is active — grades you post appear immediately on the Student Portal."
                        : requiresClearance
                          ? "Manual Publish ON · Clearance Required — saved grades start as hidden drafts until published and cleared."
                          : "Manual Publish ON — saved grades start as hidden drafts until published.";
                    toggleLabel = `Terms & Clearance (${releasePeriodsWithSubjects.length})`;
                    BannerIcon = Info;
                }

                return (
                    <div className="space-y-2">
                        <div className={`flex flex-wrap items-center justify-between gap-3 rounded-lg border px-3.5 py-2.5 text-xs ${bannerTone}`}>
                            <div className="flex min-w-0 flex-1 items-start gap-2.5">
                                <BannerIcon className="mt-0.5 h-4 w-4 shrink-0" />
                                <div className="space-y-0.5">
                                    <p className="font-semibold">{bannerTitle}</p>
                                    <p className="opacity-90">{bannerBody}</p>
                                </div>
                            </div>
                            <Button
                                type="button"
                                size="sm"
                                className="h-8 gap-1.5 text-xs font-semibold"
                                onClick={() => setReleaseDrawerOpen((open) => !open)}
                            >
                                {toggleLabel}
                                {releaseDrawerOpen ? <ChevronUp className="h-3.5 w-3.5" /> : <ChevronDown className="h-3.5 w-3.5" />}
                            </Button>
                        </div>

                        {releaseDrawerOpen && (
                            <Card className="border-primary/35">
                                <CardHeader className="py-3">
                                    <div className="flex flex-wrap items-start justify-between gap-2">
                                        <div className="space-y-0.5">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <CardTitle className="text-sm font-semibold">Term Publishing &amp; Clearance Queue</CardTitle>
                                                <Badge variant="outline" className="text-[11px]">
                                                    {requiresPublish ? "Manual publish ON" : "Direct visibility"}
                                                </Badge>
                                                <Badge variant="outline" className="text-[11px]">
                                                    {requiresClearance ? "Clearance required" : "Clearance optional"}
                                                </Badge>
                                            </div>
                                            <p className="text-muted-foreground text-xs">
                                                Term publishing, clearance, and retraction actions. Every change is logged to the Audit Trail.
                                            </p>
                                        </div>
                                        <div className="flex flex-wrap items-center gap-1.5 text-xs">
                                            <a
                                                href={`/administrators/audit-logs?subject_type=${encodeURIComponent("App\\Models\\Student")}&subject_id=${student.id}&range=all`}
                                                className="hover:bg-muted inline-flex h-6 items-center gap-1 rounded-md border px-2 text-[11px] font-medium"
                                            >
                                                <History className="h-3 w-3" />
                                                Audit Log
                                            </a>
                                            <Badge variant="outline" className="gap-1 border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300">
                                                <CheckCircle2 className="h-3 w-3" />
                                                {visibilityStats.visible} visible
                                            </Badge>
                                            {visibilityStats.needsPublish > 0 && (
                                                <Badge variant="outline" className="gap-1 border-amber-500/40 bg-amber-500/10 text-amber-800 dark:text-amber-300">
                                                    <EyeOff className="h-3 w-3" />
                                                    {visibilityStats.needsPublish} unpublished
                                                </Badge>
                                            )}
                                            {visibilityStats.awaitingClearance > 0 && (
                                                <Badge variant="outline" className="gap-1 border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300">
                                                    <Lock className="h-3 w-3" />
                                                    {visibilityStats.awaitingClearance} blocked / clearance
                                                </Badge>
                                            )}
                                        </div>
                                    </div>
                                </CardHeader>
                                <CardContent className="space-y-2.5 pt-0 pb-3">

                        {releasePeriodsWithSubjects.map((period) => {
                            const isDirectMode = period.direct_visibility ?? !requiresPublish;
                            const periodAllowsPartial = period.allow_partial_publish ?? allowsPartialPublish;
                            const graded = period.graded ?? Math.max(0, period.total - period.missing);
                            const blockedByHold = Boolean(period.blocked_by_hold);
                            const blockedByClearance = period.clearance_required && !period.clearance?.is_cleared;
                            const blocked = blockedByHold || blockedByClearance;
                            const canPublish = !isDirectMode && period.total > 0 && period.missing === 0 && (!period.published_at || period.has_changes);
                            const canForcePublish =
                                !isDirectMode &&
                                periodAllowsPartial &&
                                (period.can_force_publish ??
                                    (period.total > 0 && period.missing > 0 && graded > 0 && (!period.published_at || period.has_changes)));
                            const publishedGraded = period.published_graded_count ?? (isDirectMode || period.published_at ? graded : 0);
                            const hasFailedNotification = Boolean(
                                period.published_at &&
                                    period.notification_status &&
                                    [period.notification_status.mail, period.notification_status.database].some(
                                        (status) => status === "failed" || status === "unavailable",
                                    ),
                            );

                            return (
                                <div
                                    key={`${period.school_year}-${period.semester}`}
                                    className="bg-muted/30 flex flex-col gap-2 rounded-md border px-3 py-2.5 text-xs"
                                >
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-semibold">
                                                {period.school_year} · {getSemesterLabel(period.semester)}
                                            </span>
                                            {period.is_current && (
                                                <Badge variant="outline" className="text-[10px]">
                                                    Current
                                                </Badge>
                                            )}
                                            <span className="text-muted-foreground">
                                                {graded}/{period.total} admin grades
                                            </span>
                                            {isDirectMode ? (
                                                graded === 0 ? (
                                                    <Badge variant="secondary" className="gap-1 text-[11px]">
                                                        <EyeOff className="h-3 w-3" />
                                                        No grades yet
                                                    </Badge>
                                                ) : blockedByHold ? (
                                                    <Badge variant="destructive" className="gap-1 text-[11px]">
                                                        <ShieldAlert className="h-3 w-3" />
                                                        Blocked by hold
                                                    </Badge>
                                                ) : blockedByClearance ? (
                                                    <Badge
                                                        variant="outline"
                                                        className="gap-1 border-amber-500/30 bg-amber-500/10 text-[11px] text-amber-700 dark:text-amber-300"
                                                    >
                                                        <Lock className="h-3 w-3" />
                                                        Needs clearance ({graded}/{period.total} ready)
                                                    </Badge>
                                                ) : (
                                                    <Badge
                                                        variant="outline"
                                                        className="gap-1 border-emerald-500/30 bg-emerald-500/10 text-[11px] text-emerald-700 dark:text-emerald-300"
                                                    >
                                                        <Eye className="h-3 w-3" />
                                                        Student sees {graded}/{period.total} directly
                                                    </Badge>
                                                )
                                            ) : period.published_at ? (
                                                blockedByHold ? (
                                                    <Badge variant="destructive" className="gap-1 text-[11px]">
                                                        <ShieldAlert className="h-3 w-3" />
                                                        Posted · Blocked by hold
                                                    </Badge>
                                                ) : blockedByClearance ? (
                                                    <Badge
                                                        variant="outline"
                                                        className="gap-1 border-amber-500/30 bg-amber-500/10 text-[11px] text-amber-700 dark:text-amber-300"
                                                    >
                                                        <Lock className="h-3 w-3" />
                                                        Posted · Needs clearance
                                                    </Badge>
                                                ) : (
                                                    <Badge
                                                        variant="outline"
                                                        className="gap-1 border-emerald-500/30 bg-emerald-500/10 text-[11px] text-emerald-700 dark:text-emerald-300"
                                                    >
                                                        <Eye className="h-3 w-3" />
                                                        Student sees {publishedGraded}/{period.total}
                                                    </Badge>
                                                )
                                            ) : (
                                                <Badge variant="secondary" className="gap-1 text-[11px]">
                                                    <EyeOff className="h-3 w-3" />
                                                    Draft · Hidden
                                                </Badge>
                                            )}
                                            {period.clearance_required && (
                                                <Badge
                                                    variant={period.clearance?.is_cleared ? "outline" : "secondary"}
                                                    className={
                                                        period.clearance?.is_cleared
                                                            ? "border-emerald-500/30 bg-emerald-500/10 text-[11px] text-emerald-700 dark:text-emerald-300"
                                                            : "text-[11px]"
                                                    }
                                                >
                                                    {period.clearance?.is_cleared ? "Cleared" : "Not cleared"}
                                                </Badge>
                                            )}
                                            {period.is_partial_release && (
                                                <Badge variant="outline" className="border-amber-500/40 text-[11px] text-amber-700 dark:text-amber-300">
                                                    Partial
                                                </Badge>
                                            )}
                                            {!isDirectMode && period.published_at && period.has_changes && (
                                                <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-[11px] text-amber-800 dark:text-amber-300">
                                                    Unpublished changes
                                                </Badge>
                                            )}
                                        </div>

                                        <div className="flex flex-wrap items-center gap-1.5">
                                            {student.can_manage_grade_clearance && (period.clearance_required || period.clearance) && (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant={blockedByClearance ? "default" : "outline"}
                                                    className="h-7 gap-1 px-2.5 text-xs"
                                                    onClick={() => setClearing(period)}
                                                >
                                                    <Lock className="h-3 w-3" />
                                                    {period.clearance?.is_cleared ? "Clearance" : "Approve clearance"}
                                                </Button>
                                            )}
                                            {student.can_publish_grades && canPublish && (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    className="h-7 px-2.5 text-xs"
                                                    onClick={() => setPublishing({ period, force: false })}
                                                >
                                                    {period.published_at ? "Publish changes" : "Publish grades"}
                                                </Button>
                                            )}
                                            {student.can_publish_grades && canForcePublish && (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-7 gap-1 border-amber-500/50 px-2.5 text-xs text-amber-800 hover:bg-amber-500/10 dark:text-amber-300"
                                                    onClick={() => setPublishing({ period, force: true })}
                                                >
                                                    <Zap className="h-3 w-3" />
                                                    Force publish ({graded}/{period.total})
                                                </Button>
                                            )}
                                            {!isDirectMode && student.can_publish_grades && period.published_at && (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    className="text-destructive border-destructive/40 hover:bg-destructive/10 h-7 gap-1 px-2 text-xs"
                                                    onClick={() => setUnpublishing(period)}
                                                >
                                                    <RotateCcw className="h-3 w-3" />
                                                    Unpublish
                                                </Button>
                                            )}
                                            {student.can_publish_grades && hasFailedNotification && (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    className="h-7 px-2 text-xs"
                                                    disabled={retryForm.processing || blocked}
                                                    onClick={() => {
                                                        retryForm.transform(() => ({ school_year: period.school_year, semester: period.semester }));
                                                        retryForm.post(retryNotifications.url(student.id), {
                                                            preserveScroll: true,
                                                            onSuccess: () => toast.success("Notification retry processed."),
                                                            onError: () => toast.error("Notification retry failed."),
                                                        });
                                                    }}
                                                >
                                                    Retry notify
                                                </Button>
                                            )}
                                        </div>
                                    </div>

                                    {(period.missing_items.length > 0 || (period.pending_changes?.length ?? 0) > 0 || period.events.length > 0) && (
                                        <div className="text-muted-foreground flex flex-wrap items-center justify-between gap-2 border-t pt-1.5 text-[11px]">
                                            <div className="flex flex-wrap items-center gap-x-3 gap-y-0.5">
                                                {period.missing_items.length > 0 && (() => {
                                                    const missingSummary = formatMissingGradesSummary(period.missing_items);
                                                    return (
                                                        <span title={`Subjects missing grades: ${missingSummary.fullText}`}>
                                                            {missingSummary.shortText}
                                                        </span>
                                                    );
                                                })()}
                                                {(period.pending_changes?.length ?? 0) > 0 && (
                                                    <span className="text-amber-700 dark:text-amber-300">
                                                        {period.pending_changes!.length} pending grade change
                                                        {period.pending_changes!.length === 1 ? "" : "s"} waiting for republish
                                                    </span>
                                                )}
                                            </div>
                                            {period.events.length > 0 && (
                                                <details className="w-full">
                                                    <summary className="cursor-pointer font-medium">
                                                        Activity ({period.events.length})
                                                    </summary>
                                                    <ul className="mt-1 space-y-0.5 pl-1">
                                                        {period.events.slice(0, 5).map((event) => (
                                                            <li key={event.id}>
                                                                {event.event === "published"
                                                                    ? event.forced
                                                                        ? `Force-published (rev ${event.revision})`
                                                                        : `Published (rev ${event.revision})`
                                                                    : event.event === "unpublished"
                                                                      ? `Retracted (rev ${event.revision})`
                                                                      : event.event === "clearance_granted"
                                                                        ? "Clearance granted"
                                                                        : "Clearance revoked"}
                                                                {event.actor ? ` by ${event.actor}` : ""}
                                                                {event.at ? ` · ${new Date(event.at).toLocaleString()}` : ""}
                                                                {event.reason ? ` — ${event.reason}` : ""}
                                                            </li>
                                                        ))}
                                                    </ul>
                                                </details>
                                            )}
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                                </CardContent>
                            </Card>
                        )}
                    </div>
                );
            })()}

            {/* Fluent Action Deck: 3-Tile Visual KPI Ribbon (Overall GWA + Progress Ring + Portal Visibility Filter) */}
            {(() => {
                const counted = overallBreakdown.includedRows.length;
                const exclCount = overallGwa.excludedCount;
                const gwaTotal = counted + exclCount;
                const countedPct = gwaTotal > 0 ? Math.round((counted / gwaTotal) * 100) : 0;
                const exclPct = gwaTotal > 0 ? 100 - countedPct : 0;
                const progressPct = overallSummary.totalSubjects > 0
                    ? Math.min(100, Math.round((overallSummary.gradedSubjects / overallSummary.totalSubjects) * 100))
                    : 0;
                const ringDash = (progressPct / 100) * 87.96;
                const totalVis =
                    visibilityStats.visible +
                    visibilityStats.needsPublish +
                    visibilityStats.awaitingClearance +
                    visibilityStats.missingGrade;
                const livePct = totalVis > 0 ? (visibilityStats.visible / totalVis) * 100 : 0;
                const draftPct = totalVis > 0 ? (visibilityStats.needsPublish / totalVis) * 100 : 0;
                const blockedPct = totalVis > 0 ? (visibilityStats.awaitingClearance / totalVis) * 100 : 0;
                const missPct = totalVis > 0 ? Math.max(0, 100 - livePct - draftPct - blockedPct) : 100;

                return (
                    <div className="space-y-2.5">
                        <div className="grid grid-cols-1 gap-3 lg:grid-cols-3">
                            {/* Tile 1: Overall GWA + Visual Contribution Bar + Inline Inspect Math */}
                            <Card className="p-3.5">
                                <div className="flex flex-col justify-between gap-2.5">
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="text-muted-foreground text-[11px] font-semibold tracking-wider uppercase">
                                            {viewMode === "student" ? "Student-Visible GWA" : "Overall GWA"}
                                        </span>
                                        <div className="flex items-center gap-1">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                className="h-6 gap-1 px-2 text-[11px]"
                                                onClick={() => setInlineMathOpen((o) => !o)}
                                            >
                                                Inspect Math
                                                {inlineMathOpen ? <ChevronUp className="h-3 w-3" /> : <ChevronDown className="h-3 w-3" />}
                                            </Button>
                                            <GwaBreakdownButton
                                                title={viewMode === "student" ? "Student-Visible Overall GWA" : "Overall GWA"}
                                                items={overallGwaItems}
                                                config={gradingConfig}
                                                isAdmin
                                                compact
                                            />
                                        </div>
                                    </div>
                                    <div className="flex items-baseline gap-2">
                                        <span className={`font-mono text-2xl font-bold leading-none ${gwaToneClass(overallGwa, gradingConfig)}`}>
                                            {formatGwa(overallGwa, gradingConfig)}
                                        </span>
                                        <span className="text-muted-foreground text-xs">
                                            {exclCount > 0 ? `${counted} counted · ${exclCount} policy excl.` : `${counted} counted`}
                                        </span>
                                    </div>
                                    <div
                                        className="bg-muted flex h-1.5 w-full overflow-hidden rounded-full"
                                        title={
                                            exclCount > 0
                                                ? `${counted} subjects counted in GWA · ${exclCount} excluded by configured school policy`
                                                : `${counted} subjects counted in GWA`
                                        }
                                    >
                                        {countedPct > 0 && <div className="bg-emerald-500 h-full" style={{ width: `${countedPct}%` }} />}
                                        {exclPct > 0 && <div className="bg-amber-500/80 h-full" style={{ width: `${exclPct}%` }} />}
                                    </div>
                                </div>
                            </Card>

                            {/* Tile 2: Curriculum Progress with Circular Progress Ring */}
                            <Card className="p-3.5">
                                <div className="flex flex-col justify-between gap-2">
                                    <div className="flex items-center justify-between">
                                        <span className="text-muted-foreground text-[11px] font-semibold tracking-wider uppercase">
                                            Curriculum Progress
                                        </span>
                                        <span className="text-muted-foreground font-mono text-xs font-semibold">{progressPct}%</span>
                                    </div>
                                    <div className="flex items-center gap-3">
                                        <svg width="38" height="38" viewBox="0 0 36 36" className="shrink-0" aria-hidden="true">
                                            <circle cx="18" cy="18" r="14" fill="none" className="stroke-muted" strokeWidth="4" />
                                            <circle
                                                cx="18"
                                                cy="18"
                                                r="14"
                                                fill="none"
                                                className="stroke-primary transition-all"
                                                strokeWidth="4"
                                                strokeDasharray={`${ringDash} 88`}
                                                strokeLinecap="round"
                                                transform="rotate(-90 18 18)"
                                            />
                                        </svg>
                                        <div className="min-w-0">
                                            <div className="font-mono text-sm font-bold">
                                                {overallSummary.gradedSubjects} / {overallSummary.totalSubjects} subj
                                            </div>
                                            <div className="text-muted-foreground text-xs">
                                                {overallSummary.earnedUnits} / {overallSummary.totalUnits} units earned
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </Card>

                            {/* Tile 3: Portal Visibility Bar + Interactive Quick Filter Chips */}
                            <Card className="p-3.5">
                                <div className="flex flex-col justify-between gap-2">
                                    <span className="text-muted-foreground text-[11px] font-semibold tracking-wider uppercase">
                                        Portal Visibility Filter
                                    </span>
                                    <div className="bg-muted flex h-1.5 w-full gap-0.5 overflow-hidden rounded-full">
                                        {livePct > 0 && <div className="bg-emerald-500 h-full" style={{ width: `${livePct}%` }} />}
                                        {draftPct > 0 && <div className="bg-amber-500 h-full" style={{ width: `${draftPct}%` }} />}
                                        {blockedPct > 0 && <div className="bg-rose-500 h-full" style={{ width: `${blockedPct}%` }} />}
                                        {missPct > 0 && <div className="bg-muted-foreground/30 h-full" style={{ width: `${missPct}%` }} />}
                                    </div>
                                    <div className="flex flex-wrap items-center gap-1">
                                        {(
                                            [
                                                { key: "all", label: "All", show: true },
                                                {
                                                    key: "visible",
                                                    label: `${visibilityStats.visible} Live`,
                                                    show: visibilityStats.visible > 0 || visibilityFilter === "visible",
                                                },
                                                {
                                                    key: "needs_publish",
                                                    label: `${visibilityStats.needsPublish} Draft`,
                                                    show: visibilityStats.needsPublish > 0 || visibilityFilter === "needs_publish",
                                                },
                                                {
                                                    key: "awaiting_clearance",
                                                    label: `${visibilityStats.awaitingClearance} Blocked`,
                                                    show: visibilityStats.awaitingClearance > 0 || visibilityFilter === "awaiting_clearance",
                                                },
                                                {
                                                    key: "missing_grade",
                                                    label: `${visibilityStats.missingGrade} Missing`,
                                                    show: visibilityStats.missingGrade > 0 || visibilityFilter === "missing_grade",
                                                },
                                                {
                                                    key: "excluded",
                                                    label: `${visibilityStats.excludedPolicy} Excl.`,
                                                    show: visibilityStats.excludedPolicy > 0 || visibilityFilter === "excluded",
                                                },
                                            ] as const
                                        )
                                            .filter((chip) => chip.show)
                                            .map((chip) => (
                                                <Button
                                                    key={chip.key}
                                                    type="button"
                                                    size="sm"
                                                    variant={visibilityFilter === chip.key ? "default" : "outline"}
                                                    className="h-6 rounded-full px-2.5 text-[11px]"
                                                    onClick={() => setVisibilityFilter(chip.key)}
                                                >
                                                    {chip.label}
                                                </Button>
                                            ))}
                                    </div>
                                </div>
                            </Card>
                        </div>

                        {/* Collapsible Inline GWA Math Strip */}
                        {inlineMathOpen && (
                            <Card className="border-primary/35 p-3.5">
                                <div className="space-y-2">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <span className="font-mono text-xs font-semibold">
                                            {overallBreakdown.rawGwa !== null
                                                ? `${Number(overallBreakdown.weightedSum.toFixed(4))} ÷ ${overallBreakdown.divisorLabel} = ${overallBreakdown.rawGwa.toFixed(4)} → ${formatGwa(overallGwa, gradingConfig)}`
                                                : "No GWA-eligible subjects have a recorded numeric grade yet."}
                                        </span>
                                        <div className="flex items-center gap-1.5">
                                            <GwaBreakdownButton
                                                title={viewMode === "student" ? "Student-Visible Overall GWA" : "Overall GWA"}
                                                items={overallGwaItems}
                                                config={gradingConfig}
                                                isAdmin
                                            />
                                            <a
                                                href="/administrators/system-management/grading"
                                                className="hover:bg-muted inline-flex h-7 items-center rounded-md border px-2.5 text-xs font-medium"
                                            >
                                                Edit Policy
                                            </a>
                                        </div>
                                    </div>
                                    {overallBreakdown.excludedKeywords.length > 0 && (
                                        <div className="rounded-md border border-amber-500/35 bg-amber-500/10 px-2.5 py-1.5 text-xs text-amber-900 dark:text-amber-200">
                                            Configured School Policy (NOT hardcoded): subjects matching{" "}
                                            <strong>{overallBreakdown.excludedKeywords.map((k: string) => `"${k}"`).join(", ")}</strong> are
                                            excluded from GWA.
                                        </div>
                                    )}
                                    {overallBreakdown.includedRows.length > 0 && (
                                        <p className="text-muted-foreground text-xs">
                                            Top weights:{" "}
                                            {[...overallBreakdown.includedRows]
                                                .sort((a, b) => (b.contribution ?? 0) - (a.contribution ?? 0))
                                                .slice(0, 3)
                                                .map((r) => `${r.code} (${r.effectiveScore ?? 0}×${r.weightUsed}=${Number((r.contribution ?? 0).toFixed(2))})`)
                                                .join(" · ")}
                                        </p>
                                    )}
                                </div>
                            </Card>
                        )}
                    </div>
                );
            })()}

            {(() => {
                const activeYearValue = effectiveChecklist.some((yg) => String(yg.year) === selectedYear)
                    ? selectedYear
                    : String(effectiveChecklist[0]?.year ?? "");
                const activeYearGroup = effectiveChecklist.find((yg) => String(yg.year) === activeYearValue) ?? effectiveChecklist[0];
                const activeYearResult = activeYearGroup ? yearGwaMap.get(activeYearGroup.year) : undefined;
                const activeYearSummary = activeYearGroup ? yearSummaryMap.get(activeYearGroup.year) : undefined;
                const activeYearGwaItems = activeYearGroup
                    ? flattenSubjectsForGwa(collectYearSubjects(activeYearGroup), gradingConfig)
                    : [];

                return (
                    <Tabs value={activeYearValue} onValueChange={setSelectedYear} className="w-full">
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b pb-2">
                            <TabsList className="flex h-auto flex-wrap justify-start">
                                {effectiveChecklist.map((yearGroup) => (
                                    <TabsTrigger key={yearGroup.year} value={String(yearGroup.year)}>
                                        {getYearLabel(yearGroup.year)}
                                    </TabsTrigger>
                                ))}
                            </TabsList>

                            {activeYearGroup && activeYearResult && activeYearSummary && (
                                <div className="flex flex-wrap items-center gap-2 text-xs">
                                    <span className="flex items-baseline gap-1">
                                        <span className="text-muted-foreground font-medium">
                                            {getYearLabel(activeYearGroup.year)} GWA
                                        </span>
                                        <span className={`font-mono text-sm font-bold ${gwaToneClass(activeYearResult, gradingConfig)}`}>
                                            {formatGwa(activeYearResult, gradingConfig)}
                                        </span>
                                    </span>
                                    <span className="text-muted-foreground">
                                        {activeYearSummary.gradedSubjects}/{activeYearSummary.totalSubjects} subj ·{" "}
                                        {activeYearResult.divisorType === "subjects" && !isCollege
                                            ? `${activeYearResult.divisor} enrolled`
                                            : `${activeYearSummary.earnedUnits}/${activeYearSummary.totalUnits}u`}
                                    </span>
                                    {activeYearResult.excludedCount > 0 && (
                                        <span className="font-medium text-amber-700 dark:text-amber-300">
                                            {activeYearResult.excludedCount} excl.
                                        </span>
                                    )}
                                    <GwaBreakdownButton
                                        title={`${viewMode === "student" ? "Student-Visible " : ""}${getYearLabel(activeYearGroup.year)} GWA`}
                                        items={activeYearGwaItems}
                                        config={gradingConfig}
                                        isAdmin
                                        compact
                                    />
                                </div>
                            )}
                        </div>

                {effectiveChecklist.map((yearGroup, yearIndex) => {
                    const liveYearGroup = student.checklist[yearIndex];
                    return (
                        <TabsContent key={yearGroup.year} value={String(yearGroup.year)} className="mt-3">
                            <div className="space-y-4">
                                {yearGroup.semesters.map((semesterGroup, semIndex) => {
                                    const semesterKey = `${yearGroup.year}-${semesterGroup.semester}`;
                                    const semesterResult = semesterGwaMap.get(semesterKey);
                                    const semesterSummary = semesterSummaryMap.get(semesterKey);
                                    const semesterGwaItems = flattenSubjectsForGwa(semesterGroup.subjects, gradingConfig);
                                    const liveSemesterSubjects = liveYearGroup?.semesters[semIndex]?.subjects ?? semesterGroup.subjects;
                                    const filteredPairs = semesterGroup.subjects
                                        .map((subject, idx) => ({ displaySubject: subject, liveSubject: liveSemesterSubjects[idx] ?? subject }))
                                        .filter(({ liveSubject }) => matchesFilter(liveSubject));
                                    const matchedPeriod = matchReleasePeriodForSemester(liveSemesterSubjects, semesterGroup.semester);
                                    const semNeedsPublish = liveSemesterSubjects.filter(
                                        (s) => s.is_enrolled && (s.visibility?.state === "draft" || s.visibility?.state === "modified"),
                                    ).length;
                                    const semPeriodDirect = matchedPeriod ? (matchedPeriod.direct_visibility ?? !requiresPublish) : false;
                                    const semPeriodAllowsPartial = matchedPeriod ? (matchedPeriod.allow_partial_publish ?? allowsPartialPublish) : false;
                                    const semGraded = matchedPeriod ? (matchedPeriod.graded ?? Math.max(0, matchedPeriod.total - matchedPeriod.missing)) : 0;
                                    const semCanPublish = Boolean(
                                        matchedPeriod &&
                                            !semPeriodDirect &&
                                            matchedPeriod.total > 0 &&
                                            matchedPeriod.missing === 0 &&
                                            (!matchedPeriod.published_at || matchedPeriod.has_changes),
                                    );
                                    const semCanForcePublish = Boolean(
                                        matchedPeriod &&
                                            !semPeriodDirect &&
                                            semPeriodAllowsPartial &&
                                            (matchedPeriod.can_force_publish ??
                                                (matchedPeriod.total > 0 &&
                                                    matchedPeriod.missing > 0 &&
                                                    semGraded > 0 &&
                                                    (!matchedPeriod.published_at || matchedPeriod.has_changes))),
                                    );

                                    return (
                                        <Card key={semesterGroup.semester}>
                                            <CardHeader className="bg-muted/50 py-3">
                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <CardTitle className="text-base">{getSemesterLabel(semesterGroup.semester)}</CardTitle>
                                                        {semesterResult && semesterSummary && (
                                                            <>
                                                                <span className="flex items-baseline gap-1 text-sm">
                                                                    <span className="text-muted-foreground text-xs uppercase">GWA</span>
                                                                    <span
                                                                        className={`font-mono text-sm font-bold ${gwaToneClass(semesterResult, gradingConfig)}`}
                                                                    >
                                                                        {formatGwa(semesterResult, gradingConfig)}
                                                                    </span>
                                                                </span>
                                                                <span className="text-muted-foreground text-xs">
                                                                    {semesterSummary.gradedSubjects}/{semesterSummary.totalSubjects} subj ·{" "}
                                                                    {semesterResult.divisorType === "subjects" && !isCollege
                                                                        ? `${semesterResult.divisor} enrolled`
                                                                        : `${semesterSummary.earnedUnits}/${semesterSummary.totalUnits}u`}
                                                                </span>
                                                            </>
                                                        )}
                                                        {semNeedsPublish > 0 && (
                                                            <Badge
                                                                variant="outline"
                                                                className="border-amber-500/40 bg-amber-500/10 text-[10px] text-amber-800 dark:text-amber-300"
                                                            >
                                                                {semNeedsPublish} unpublished
                                                            </Badge>
                                                        )}
                                                        {semesterResult && semesterResult.excludedCount > 0 && (
                                                            <Badge
                                                                variant="outline"
                                                                className="border-amber-500/35 bg-amber-500/10 text-[10px] text-amber-800 dark:text-amber-300"
                                                            >
                                                                {semesterResult.excludedCount} excl. GWA
                                                            </Badge>
                                                        )}
                                                    </div>

                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        {matchedPeriod && student.can_publish_grades && (semCanPublish || semCanForcePublish) && (
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                className="h-7 px-2.5 text-xs"
                                                                onClick={() =>
                                                                    setPublishing({ period: matchedPeriod, force: !semCanPublish && semCanForcePublish })
                                                                }
                                                            >
                                                                {!semCanPublish && semCanForcePublish
                                                                    ? `Force Publish (${semGraded}/${matchedPeriod.total})`
                                                                    : matchedPeriod.published_at
                                                                      ? "Publish Changes"
                                                                      : "Publish Sem"}
                                                            </Button>
                                                        )}
                                                        {matchedPeriod && student.can_manage_grade_clearance && matchedPeriod.clearance_required && (
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant={matchedPeriod.clearance?.is_cleared ? "outline" : "default"}
                                                                className="h-7 px-2.5 text-xs"
                                                                onClick={() => setClearing(matchedPeriod)}
                                                            >
                                                                {matchedPeriod.clearance?.is_cleared ? "Clearance ✓" : "Approve Clearance"}
                                                            </Button>
                                                        )}
                                                        {semesterResult && semesterSummary && (
                                                            <GwaBreakdownButton
                                                                title={`${viewMode === "student" ? "Student-Visible " : ""}${getYearLabel(yearGroup.year)} · ${getSemesterLabel(semesterGroup.semester)} GWA`}
                                                                items={semesterGwaItems}
                                                                config={gradingConfig}
                                                                isAdmin
                                                                compact
                                                            />
                                                        )}
                                                    </div>
                                                </div>
                                            </CardHeader>
                                            <CardContent className="p-0">
                                                <Table>
                                                    <TableHeader>
                                                        <TableRow>
                                                            <TableHead>Code</TableHead>
                                                            <TableHead>Title</TableHead>
                                                            <TableHead className="text-right">Units</TableHead>
                                                            <TableHead>Classification</TableHead>
                                                            <TableHead>Status</TableHead>
                                                            <TableHead>{viewMode === "student" ? "Student Grade" : "Admin Grade"}</TableHead>
                                                            {viewMode === "admin" && <TableHead>Student Sees</TableHead>}
                                                        </TableRow>
                                                    </TableHeader>
                                                    <TableBody>
                                                        {filteredPairs.length === 0 ? (
                                                            <TableRow>
                                                                <TableCell
                                                                    colSpan={viewMode === "admin" ? 7 : 6}
                                                                    className="text-muted-foreground py-6 text-center text-sm"
                                                                >
                                                                    No subjects match the current filter in this semester.
                                                                </TableCell>
                                                            </TableRow>
                                                        ) : (
                                                            filteredPairs.map(({ displaySubject: subject, liveSubject }, subjectIndex) => {
                                                                const hasHistory = subject.history && subject.history.length > 1;
                                                                const badgeInfo = resolveGradeStatusBadge(subject, gradingConfig);
                                                                const displayedUnits = resolveDisplayedSubjectUnits(subject, gradingConfig, isCollege);
                                                                const failedForUnits = isCollege && isSubjectFailed(subject, gradingConfig);
                                                                const gwaExclusion = getGwaExclusionMatch(subject, gradingConfig);
                                                                const railClass = !liveSubject.is_enrolled || !liveSubject.visibility
                                                                    ? "border-l-border"
                                                                    : liveSubject.visibility.state === "visible"
                                                                      ? "border-l-emerald-500"
                                                                      : liveSubject.visibility.state === "draft" ||
                                                                          liveSubject.visibility.state === "modified"
                                                                        ? "border-l-amber-500"
                                                                        : liveSubject.visibility.state === "blocked_by_hold" ||
                                                                            liveSubject.visibility.state === "awaiting_clearance"
                                                                          ? "border-l-rose-500"
                                                                          : "border-l-border";

                                                                return (
                                                                    <Fragment key={`${subject.id}-${subjectIndex}`}>
                                                                        <TableRow
                                                                            className={`hover:bg-muted/50 cursor-pointer border-l-4 transition-colors ${railClass}`}
                                                                            onClick={() => onSubjectClick(liveSubject)}
                                                                        >
                                                                            <TableCell className="font-medium">{subject.code}</TableCell>
                                                                            <TableCell>
                                                                                <div className="flex flex-col">
                                                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                                                        <span>{subject.title}</span>
                                                                                        {gwaExclusion && (
                                                                                            <Badge
                                                                                                variant="outline"
                                                                                                title={gwaExclusion.reason}
                                                                                                className="border-amber-500/40 bg-amber-500/10 px-1.5 py-0 text-[10px] font-medium text-amber-800 dark:text-amber-300"
                                                                                            >
                                                                                                {gwaExclusion.shortLabel}
                                                                                            </Badge>
                                                                                        )}
                                                                                    </div>
                                                                                    {subject.is_enrolled && subject.school_year && (
                                                                                        <span className="text-muted-foreground text-[11px]">
                                                                                            SY {subject.school_year} · Sem {subject.semester}
                                                                                        </span>
                                                                                    )}
                                                                                </div>
                                                                            </TableCell>
                                                                            <TableCell
                                                                                className={`text-right tabular-nums ${failedForUnits ? "text-destructive font-medium" : ""}`}
                                                                                title={
                                                                                    failedForUnits
                                                                                        ? `0 units earned (${subject.units} curriculum units) — failed`
                                                                                        : undefined
                                                                                }
                                                                            >
                                                                                {displayedUnits}
                                                                            </TableCell>
                                                                            <TableCell>
                                                                                {!subject.classification || subject.classification === "internal" ? (
                                                                                    <span className="text-muted-foreground text-xs">Internal</span>
                                                                                ) : (
                                                                                    <ReuiBadge
                                                                                        variant={classificationBadgeVariant(subject.classification)}
                                                                                        size="sm"
                                                                                        radius="full"
                                                                                        className="capitalize"
                                                                                    >
                                                                                        {subject.classification.replace("_", " ")}
                                                                                    </ReuiBadge>
                                                                                )}
                                                                            </TableCell>
                                                                            <TableCell>
                                                                                {badgeInfo.label === "Passed" ? (
                                                                                    <span className="text-xs font-medium text-emerald-700 dark:text-emerald-400">
                                                                                        Passed
                                                                                    </span>
                                                                                ) : (
                                                                                    <Badge variant={badgeInfo.variant} className={badgeInfo.className}>
                                                                                        {badgeInfo.label}
                                                                                    </Badge>
                                                                                )}
                                                                                {hasHistory && (
                                                                                    <Badge
                                                                                        variant="outline"
                                                                                        className="text-muted-foreground ml-2 text-[10px] uppercase"
                                                                                    >
                                                                                        {subject.history.length - 1} Retakes
                                                                                    </Badge>
                                                                                )}
                                                                            </TableCell>
                                                                            <TableCell>
                                                                                {hasDisplayGrade(subject.grade) ? (
                                                                                    <div className="flex flex-col">
                                                                                        <span
                                                                                            className={`font-mono font-bold ${
                                                                                                gradePasses(
                                                                                                    subject.grade,
                                                                                                    gradingConfig,
                                                                                                    subject.grade_outcome,
                                                                                                    subject.classification,
                                                                                                )
                                                                                                    ? "text-green-600"
                                                                                                    : "text-destructive"
                                                                                            }`}
                                                                                        >
                                                                                            {subject.grade}
                                                                                        </span>
                                                                                        {parseNumericGrade(subject.grade) !== null &&
                                                                                            isTransfereeDecimalGrade(
                                                                                                subject.grade,
                                                                                                gradingConfig,
                                                                                                subject.classification,
                                                                                            ) && (
                                                                                                <span className="text-muted-foreground text-[10px]">
                                                                                                    Eq:{" "}
                                                                                                    {
                                                                                                        convertTransfereePointToPercentage(
                                                                                                            parseNumericGrade(subject.grade)!,
                                                                                                            gradingConfig,
                                                                                                        ).equivalent
                                                                                                    }
                                                                                                    %
                                                                                                </span>
                                                                                            )}
                                                                                    </div>
                                                                                ) : (
                                                                                    <span className="text-muted-foreground/40">—</span>
                                                                                )}
                                                                            </TableCell>
                                                                            {viewMode === "admin" && (
                                                                                <TableCell>
                                                                                    <VisibilityBadge
                                                                                        visibility={liveSubject.visibility}
                                                                                        isEnrolled={liveSubject.is_enrolled}
                                                                                    />
                                                                                </TableCell>
                                                                            )}
                                                                        </TableRow>

                                                                        {hasHistory &&
                                                                            subject.history.map((history: ChecklistHistoryRecord, historyIndex) => {
                                                                                if (history.id === subject.enrollment_id) {
                                                                                    return null;
                                                                                }

                                                                                const liveHistory =
                                                                                    liveSubject.history?.[historyIndex] ?? history;
                                                                                const zeroIsDropped = gradingConfig.zero_is_dropped ?? false;
                                                                                const historyNumeric = parseNumericGrade(history.grade);
                                                                                const isDropped =
                                                                                    history.grade_outcome === "withdrawn" ||
                                                                                    history.grade_outcome === "dropped" ||
                                                                                    (zeroIsDropped && historyNumeric === 0);
                                                                                const isPassed =
                                                                                    !isDropped &&
                                                                                    (history.grade_outcome
                                                                                        ? isPassingOutcome(history.grade_outcome)
                                                                                        : gradePasses(
                                                                                              history.grade,
                                                                                              gradingConfig,
                                                                                              null,
                                                                                              history.classification,
                                                                                          ));

                                                                                const historyUnitItem = {
                                                                                    units: subject.units,
                                                                                    grade: history.grade,
                                                                                    grade_symbol: history.grade_symbol,
                                                                                    grade_outcome: history.grade_outcome,
                                                                                    classification: history.classification ?? subject.classification,
                                                                                };
                                                                                const historyDisplayedUnits = resolveDisplayedSubjectUnits(
                                                                                    historyUnitItem,
                                                                                    gradingConfig,
                                                                                    isCollege,
                                                                                );
                                                                                const historyFailedForUnits =
                                                                                    isCollege && isSubjectFailed(historyUnitItem, gradingConfig);

                                                                                return (
                                                                                    <TableRow
                                                                                        key={`history-${subjectIndex}-${historyIndex}`}
                                                                                        className="bg-muted/10 hover:bg-muted/30 cursor-pointer border-t-0"
                                                                                        onClick={(event) => {
                                                                                            event.stopPropagation();
                                                                                            onSubjectClick(liveSubject);
                                                                                        }}
                                                                                    >
                                                                                        <TableCell className="text-muted-foreground flex items-center gap-2 pl-6">
                                                                                            <div className="bg-border h-1.5 w-1.5 rounded-full" />
                                                                                            {subject.code}
                                                                                        </TableCell>
                                                                                        <TableCell className="text-muted-foreground text-sm italic">
                                                                                            <span className="bg-background mr-2 rounded border px-1.5 py-0.5 text-xs font-semibold">
                                                                                                Take {subject.history.length - historyIndex}
                                                                                            </span>
                                                                                            {subject.title} - SY {history.school_year} (Sem{" "}
                                                                                            {history.semester})
                                                                                        </TableCell>
                                                                                        <TableCell
                                                                                            className={`text-right tabular-nums ${
                                                                                                historyFailedForUnits
                                                                                                    ? "text-destructive/70"
                                                                                                    : "text-muted-foreground"
                                                                                            }`}
                                                                                            title={
                                                                                                historyFailedForUnits
                                                                                                    ? `0 units earned (${subject.units} curriculum units) — failed`
                                                                                                    : undefined
                                                                                            }
                                                                                        >
                                                                                            {historyDisplayedUnits}
                                                                                        </TableCell>
                                                                                        <TableCell>
                                                                                            {!history.classification || history.classification === "internal" ? (
                                                                                                <span className="text-muted-foreground text-xs">
                                                                                                    Internal
                                                                                                </span>
                                                                                            ) : (
                                                                                                <ReuiBadge
                                                                                                    variant={classificationBadgeVariant(
                                                                                                        history.classification,
                                                                                                    )}
                                                                                                    size="xs"
                                                                                                    radius="full"
                                                                                                    className="capitalize"
                                                                                                >
                                                                                                    {history.classification.replace("_", " ")}
                                                                                                </ReuiBadge>
                                                                                            )}
                                                                                        </TableCell>
                                                                                        <TableCell>
                                                                                            <span className="text-muted-foreground text-xs underline decoration-dotted underline-offset-2">
                                                                                                {history.remarks || "No remarks"}
                                                                                            </span>
                                                                                        </TableCell>
                                                                                        <TableCell>
                                                                                            {hasDisplayGrade(history.grade) ? (
                                                                                                <div className="flex flex-col">
                                                                                                    <span
                                                                                                        className={`font-mono text-sm ${
                                                                                                            isPassed
                                                                                                                ? "text-green-600/70"
                                                                                                                : "text-destructive/70"
                                                                                                        }`}
                                                                                                    >
                                                                                                        {history.grade}
                                                                                                    </span>
                                                                                                    {historyNumeric !== null &&
                                                                                                        isTransfereeDecimalGrade(
                                                                                                            history.grade,
                                                                                                            gradingConfig,
                                                                                                            history.classification,
                                                                                                        ) && (
                                                                                                            <span className="text-muted-foreground text-[10px]">
                                                                                                                Eq:{" "}
                                                                                                                {
                                                                                                                    convertTransfereePointToPercentage(
                                                                                                                        historyNumeric,
                                                                                                                        gradingConfig,
                                                                                                                    ).equivalent
                                                                                                                }
                                                                                                                %
                                                                                                            </span>
                                                                                                        )}
                                                                                                </div>
                                                                                            ) : (
                                                                                                <span className="text-muted-foreground">-</span>
                                                                                            )}
                                                                                        </TableCell>
                                                                                        {viewMode === "admin" && (
                                                                                            <TableCell>
                                                                                                <VisibilityBadge
                                                                                                    visibility={liveHistory.visibility}
                                                                                                    isEnrolled
                                                                                                />
                                                                                            </TableCell>
                                                                                        )}
                                                                                    </TableRow>
                                                                                );
                                                                            })}
                                                                    </Fragment>
                                                                );
                                                            })
                                                        )}
                                                    </TableBody>
                                                </Table>
                                            </CardContent>
                                        </Card>
                                    );
                                })}
                            </div>
                        </TabsContent>
                    );
                })}
                    </Tabs>
                );
            })()}

            <GradePublishDialog
                studentId={student.id}
                period={publishing?.period ?? null}
                force={publishing?.force ?? false}
                onClose={() => setPublishing(null)}
            />

            <GradeClearanceDialog studentId={student.id} period={clearing} onClose={() => setClearing(null)} />

            <GradeUnpublishDialog studentId={student.id} period={unpublishing} onClose={() => setUnpublishing(null)} />
        </div>
    );
}
