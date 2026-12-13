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
    convertTransfereePointToPercentage,
    formatGwa,
    gradeScaleLabel,
    gwaToneClass,
    isCollegeStudentType,
    isPassingGrade,
    isPassingOutcome,
    isSubjectFailed,
    isTransfereeDecimalGrade,
    parseNumericGrade,
    resolveDisplayedSubjectUnits,
    type ChecklistSummaryResult,
    type GradingConfig,
    type GwaItemLike,
    type GwaResult,
} from "@/lib/gwa";
import { AlertTriangle, CheckCircle2, Eye, EyeOff, FileText, Lock, Plus, ShieldAlert, Zap } from "lucide-react";
import { Fragment, useMemo, useState } from "react";
import type {
    ChecklistHistoryRecord,
    ChecklistSemesterGroup,
    ChecklistSubject,
    ChecklistYearGroup,
    GradeReleasePeriod,
    StudentDetail,
    SubjectVisibility,
} from "../types";
import { GradePublishDialog } from "./grade-release-section";

interface StudentChecklistSectionProps {
    student: StudentDetail;
    onPrintTranscript: () => void;
    onAddNonCreditedSubject: () => void;
    onSubjectClick: (subject: ChecklistSubject) => void;
    classificationBadgeVariant: (classification: string | null | undefined) => "info-light" | "success-light" | "warning-light";
    onManageReleases: () => void;
}

type VisibilityFilter = "all" | "needs_publish" | "awaiting_clearance" | "missing_grade" | "visible";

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
        return subjects.flatMap((s) => {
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

interface GwaSummaryProps {
    label: string;
    result: GwaResult;
    summary: ChecklistSummaryResult;
    isCollege: boolean;
    className?: string;
}

function GwaSummary({ label, result, summary, isCollege, className }: GwaSummaryProps) {
    const gradingConfig = useGradingConfig();
    return (
        <div className={`bg-muted/30 flex flex-wrap items-center gap-x-4 gap-y-1 rounded-md border px-3 py-2 text-sm ${className ?? ""}`}>
            <span className="font-semibold">{label}</span>
            <span className="flex items-baseline gap-1">
                <span className="text-muted-foreground text-xs uppercase">GWA</span>
                <span className={`font-mono text-base font-bold ${gwaToneClass(result, gradingConfig)}`}>{formatGwa(result, gradingConfig)}</span>
                {gradeScaleLabel(result.scale, gradingConfig) && (
                    <span className="text-muted-foreground text-xs">({gradeScaleLabel(result.scale, gradingConfig)})</span>
                )}
            </span>
            <span className="text-muted-foreground text-xs">
                {summary.gradedSubjects}/{summary.totalSubjects} subjects graded
            </span>
            <span className="text-muted-foreground text-xs">
                {result.divisorType === "subjects" && !isCollege
                    ? `${result.divisor} enrolled subjects`
                    : `${summary.earnedUnits}/${summary.totalUnits} units earned`}
            </span>
            {result.excludedCount > 0 && (
                <span className="text-muted-foreground text-xs">({result.excludedCount} excl. from GWA)</span>
            )}
        </div>
    );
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
    const [publishing, setPublishing] = useState<{ period: GradeReleasePeriod; force: boolean } | null>(null);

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

        for (const subject of allSubjects) {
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
        };
    }, [student.checklist]);

    const releasePeriodsWithSubjects = useMemo(
        () => (student.grade_release_periods ?? []).filter((period) => period.total > 0),
        [student.grade_release_periods],
    );

    const overallGwa = useMemo(
        () => computeGwa(flattenSubjectsForGwa(effectiveChecklist.flatMap(collectYearSubjects), gradingConfig), { config: gradingConfig }),
        [effectiveChecklist, gradingConfig],
    );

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
                    <Button type="button" variant="outline" onClick={onManageReleases}>
                        Grade releases &amp; clearance
                    </Button>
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

            {/* Quick Grade Release & Force Publish Bar right inside Checklist */}
            {student.can_view_grade_release && releasePeriodsWithSubjects.length > 0 && (
                <Card>
                    <CardHeader className="py-3">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <CardTitle className="text-sm font-semibold">
                                    {(student.grade_release_settings?.require_publish ?? true)
                                        ? "Student Grade Visibility & Quick Publish"
                                        : "Student Grade Visibility (Direct Mode)"}
                                </CardTitle>
                                <p className="text-muted-foreground text-xs">
                                    {(student.grade_release_settings?.require_publish ?? true)
                                        ? (student.grade_release_settings?.allow_partial_publish ?? true)
                                            ? "Publish completed semesters or force publish semesters that have at least one admin-entered grade."
                                            : "Publish completed semesters once every enrolled subject has an admin-entered grade."
                                        : "Manual publishing is turned off in System Settings — admin-entered grades are visible to the student directly once clearance is approved."}
                                </p>
                            </div>
                            <div className="flex flex-wrap items-center gap-1.5 text-xs">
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
                                {visibilityStats.missingGrade > 0 && (
                                    <Badge variant="secondary" className="text-xs">
                                        {visibilityStats.missingGrade} missing grade
                                    </Badge>
                                )}
                            </div>
                        </div>
                    </CardHeader>
                    <CardContent className="space-y-2 pt-0 pb-3">
                        {releasePeriodsWithSubjects.map((period) => {
                            const isDirectMode = period.direct_visibility ?? !(student.grade_release_settings?.require_publish ?? true);
                            const allowsPartialPublish = period.allow_partial_publish ?? (student.grade_release_settings?.allow_partial_publish ?? true);
                            const graded = period.graded ?? Math.max(0, period.total - period.missing);
                            const blocked = period.clearance_required && !period.clearance?.is_cleared;
                            const canPublish = !isDirectMode && period.total > 0 && period.missing === 0 && (!period.published_at || period.has_changes);
                            const canForcePublish =
                                !isDirectMode &&
                                allowsPartialPublish &&
                                (period.can_force_publish ??
                                    (period.total > 0 && period.missing > 0 && graded > 0 && (!period.published_at || period.has_changes)));
                            const publishedGraded = period.published_graded_count ?? (isDirectMode || period.published_at ? graded : 0);

                            return (
                                <div
                                    key={`${period.school_year}-${period.semester}`}
                                    className="bg-muted/30 flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2 text-xs"
                                >
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-semibold">
                                            {period.school_year} · {getSemesterLabel(period.semester)}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {graded}/{period.total} admin grades
                                        </span>
                                        {isDirectMode ? (
                                            graded === 0 ? (
                                                <Badge variant="secondary" className="gap-1 text-[11px]">
                                                    <EyeOff className="h-3 w-3" />
                                                    No grades yet
                                                </Badge>
                                            ) : period.blocked_by_hold ? (
                                                <Badge variant="destructive" className="gap-1 text-[11px]">
                                                    <ShieldAlert className="h-3 w-3" />
                                                    Blocked by hold
                                                </Badge>
                                            ) : blocked ? (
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
                                            period.blocked_by_hold ? (
                                                <Badge variant="destructive" className="gap-1 text-[11px]">
                                                    <ShieldAlert className="h-3 w-3" />
                                                    Posted · Blocked by hold
                                                </Badge>
                                            ) : blocked ? (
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
                                                Draft
                                            </Badge>
                                        )}
                                        {!isDirectMode && period.published_at && period.has_changes && (
                                            <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-[11px] text-amber-800 dark:text-amber-300">
                                                Unpublished changes
                                            </Badge>
                                        )}
                                    </div>

                                    <div className="flex flex-wrap items-center gap-1.5">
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
                                        {blocked && student.can_manage_grade_clearance && (
                                            <Button type="button" size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={onManageReleases}>
                                                Clearance →
                                            </Button>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                    </CardContent>
                </Card>
            )}

            <GwaSummary
                label={viewMode === "student" ? "Student-Visible Overall GWA" : "Overall GWA"}
                result={overallGwa}
                summary={overallSummary}
                isCollege={isCollege}
            />

            {/* Visibility Quick Filter Chips */}
            <div className="flex flex-wrap items-center gap-1.5">
                {(
                    [
                        { key: "all", label: "All subjects" },
                        { key: "needs_publish", label: `Needs publish (${visibilityStats.needsPublish})` },
                        { key: "awaiting_clearance", label: `Awaiting clearance (${visibilityStats.awaitingClearance})` },
                        { key: "missing_grade", label: `Missing grade (${visibilityStats.missingGrade})` },
                        { key: "visible", label: `Visible to student (${visibilityStats.visible})` },
                    ] as const
                ).map((chip) => (
                    <Button
                        key={chip.key}
                        type="button"
                        size="sm"
                        variant={visibilityFilter === chip.key ? "default" : "outline"}
                        className="h-7 rounded-full px-3 text-xs"
                        onClick={() => setVisibilityFilter(chip.key)}
                    >
                        {chip.label}
                    </Button>
                ))}
            </div>

            <Tabs defaultValue={String(effectiveChecklist[0]?.year)} className="w-full">
                <TabsList className="flex h-auto w-full flex-wrap justify-start">
                    {effectiveChecklist.map((yearGroup) => (
                        <TabsTrigger key={yearGroup.year} value={String(yearGroup.year)}>
                            {getYearLabel(yearGroup.year)}
                        </TabsTrigger>
                    ))}
                </TabsList>

                {effectiveChecklist.map((yearGroup, yearIndex) => {
                    const yearResult = yearGwaMap.get(yearGroup.year);
                    const yearSummary = yearSummaryMap.get(yearGroup.year);
                    const liveYearGroup = student.checklist[yearIndex];
                    return (
                        <TabsContent key={yearGroup.year} value={String(yearGroup.year)}>
                            <div className="space-y-6">
                                {yearResult && yearSummary && (
                                    <GwaSummary
                                        label={`${viewMode === "student" ? "Student-Visible " : ""}${getYearLabel(yearGroup.year)} GWA`}
                                        result={yearResult}
                                        summary={yearSummary}
                                        isCollege={isCollege}
                                    />
                                )}
                                {yearGroup.semesters.map((semesterGroup, semIndex) => {
                                    const semesterKey = `${yearGroup.year}-${semesterGroup.semester}`;
                                    const semesterResult = semesterGwaMap.get(semesterKey);
                                    const semesterSummary = semesterSummaryMap.get(semesterKey);
                                    const liveSemesterSubjects = liveYearGroup?.semesters[semIndex]?.subjects ?? semesterGroup.subjects;
                                    const filteredPairs = semesterGroup.subjects
                                        .map((subject, idx) => ({ displaySubject: subject, liveSubject: liveSemesterSubjects[idx] ?? subject }))
                                        .filter(({ liveSubject }) => matchesFilter(liveSubject));

                                    return (
                                        <Card key={semesterGroup.semester}>
                                            <CardHeader className="bg-muted/50 py-3">
                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                    <CardTitle className="text-base">{getSemesterLabel(semesterGroup.semester)}</CardTitle>
                                                    {semesterResult && semesterSummary && (
                                                        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                                                            <span className="flex items-baseline gap-1">
                                                                <span className="text-muted-foreground text-xs uppercase">GWA</span>
                                                                <span
                                                                    className={`font-mono text-sm font-bold ${gwaToneClass(semesterResult, gradingConfig)}`}
                                                                >
                                                                    {formatGwa(semesterResult, gradingConfig)}
                                                                </span>
                                                                {gradeScaleLabel(semesterResult.scale, gradingConfig) && (
                                                                    <span className="text-muted-foreground text-xs">
                                                                        ({gradeScaleLabel(semesterResult.scale, gradingConfig)})
                                                                    </span>
                                                                )}
                                                            </span>
                                                            <span className="text-muted-foreground text-xs">
                                                                {semesterSummary.gradedSubjects}/{semesterSummary.totalSubjects} subjects
                                                            </span>
                                                            <span className="text-muted-foreground text-xs">
                                                                {semesterResult.divisorType === "subjects" && !isCollege
                                                                    ? `${semesterResult.divisor} enrolled subjects`
                                                                    : `${semesterSummary.earnedUnits}/${semesterSummary.totalUnits} units earned`}
                                                            </span>
                                                            {semesterResult.excludedCount > 0 && (
                                                                <span className="text-muted-foreground text-xs">
                                                                    ({semesterResult.excludedCount} excl. from GWA)
                                                                </span>
                                                            )}
                                                        </div>
                                                    )}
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
                                                            {viewMode === "admin" && <TableHead>Student View</TableHead>}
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

                                                                return (
                                                                    <Fragment key={`${subject.id}-${subjectIndex}`}>
                                                                        <TableRow
                                                                            className="hover:bg-muted/50 cursor-pointer transition-colors"
                                                                            onClick={() => onSubjectClick(liveSubject)}
                                                                        >
                                                                            <TableCell className="font-medium">{subject.code}</TableCell>
                                                                            <TableCell>
                                                                                <div className="flex flex-col">
                                                                                    <span>{subject.title}</span>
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
                                                                                <ReuiBadge
                                                                                    variant={classificationBadgeVariant(subject.classification)}
                                                                                    size="sm"
                                                                                    radius="full"
                                                                                    className="capitalize"
                                                                                >
                                                                                    {(subject.classification || "internal").replace("_", " ")}
                                                                                </ReuiBadge>
                                                                            </TableCell>
                                                                            <TableCell>
                                                                                <Badge variant={badgeInfo.variant} className={badgeInfo.className}>
                                                                                    {badgeInfo.label}
                                                                                </Badge>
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
                                                                                            <ReuiBadge
                                                                                                variant={classificationBadgeVariant(
                                                                                                    history.classification,
                                                                                                )}
                                                                                                size="xs"
                                                                                                radius="full"
                                                                                                className="capitalize"
                                                                                            >
                                                                                                {(history.classification || "internal").replace(
                                                                                                    "_",
                                                                                                    " ",
                                                                                                )}
                                                                                            </ReuiBadge>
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

            <GradePublishDialog
                studentId={student.id}
                period={publishing?.period ?? null}
                force={publishing?.force ?? false}
                onClose={() => setPublishing(null)}
            />
        </div>
    );
}
