import { ClassCommentsSection } from "@/components/class/class-comments-section";
import { FilePreview } from "@/components/class/file-preview";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Separator } from "@/components/ui/separator";
import { Sheet, SheetContent, SheetHeader, SheetTitle } from "@/components/ui/sheet";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Textarea } from "@/components/ui/textarea";
import { classPostTypeMeta, formatClassDate, formatSubmissionScore } from "@/lib/classroom";
import type { GradingConfigPayload } from "@/pages/administrators/system-management/types";
import type {
    ClassGradingSetup,
    ClassPostEntry,
    ClassPostSubmissionEntry,
    MissingSubmissionStudent,
    RubricScoreEntry,
    StudentEntry,
} from "@/types/class-detail-types";
import { router } from "@inertiajs/react";
import {
    IconArrowLeft,
    IconArrowRight,
    IconCheck,
    IconClipboardList,
    IconClock,
    IconFileUpload,
    IconHistory,
    IconSchool,
    IconUserOff,
    IconX,
} from "@tabler/icons-react";
import axios from "axios";
import { useCallback, useEffect, useMemo, useState } from "react";
import { toast } from "sonner";

interface SubmissionViewerSheetProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    classId: number;
    post: ClassPostEntry | null;
    students?: StudentEntry[];
    scoreEntryMode?: ClassGradingSetup["score_entry_mode"];
    gradingPolicy?: GradingConfigPayload;
}

export function SubmissionViewerSheet({
    open,
    onOpenChange,
    classId,
    post,
    students = [],
    scoreEntryMode = "raw_points",
    gradingPolicy,
}: SubmissionViewerSheetProps) {
    const [submissions, setSubmissions] = useState<ClassPostSubmissionEntry[]>([]);
    const [missingStudents, setMissingStudents] = useState<MissingSubmissionStudent[]>([]);
    const [loading, setLoading] = useState(false);
    const [activeSubTab, setActiveSubTab] = useState<"submitted" | "missing">("submitted");
    const [gradingId, setGradingId] = useState<number | null>(null);
    const [gradePoints, setGradePoints] = useState<string>("");
    const [gradeFeedback, setGradeFeedback] = useState<string>("");
    const [gradeExcused, setGradeExcused] = useState(false);
    const [rubricScores, setRubricScores] = useState<RubricScoreEntry[]>([]);
    const [savingGrade, setSavingGrade] = useState(false);
    const [excusingKey, setExcusingKey] = useState<string | null>(null);

    const loadSubmissions = useCallback(() => {
        if (!open || !post) return;
        setLoading(true);
        axios
            .get(`/faculty/classes/${classId}/posts/${post.id}/submissions`)
            .then((response) => {
                const loaded: ClassPostSubmissionEntry[] = response.data.submissions ?? [];
                setSubmissions(loaded);
                if (Array.isArray(response.data.missing_students)) {
                    setMissingStudents(response.data.missing_students);
                } else if (students.length > 0) {
                    const submittedStudentIds = new Set(loaded.map((s) => String(s.student_id)));
                    setMissingStudents(
                        students
                            .filter((st) => !submittedStudentIds.has(String(st.student_id)))
                            .map((st) => ({
                                enrollment_id: st.id,
                                student_db_id: st.student_db_id ?? st.id,
                                student_id: st.student_id,
                                student_name: st.name,
                                email: st.email,
                            })),
                    );
                } else {
                    setMissingStudents([]);
                }
            })
            .catch(() => {
                toast.error("Failed to load submissions");
            })
            .finally(() => {
                setLoading(false);
            });
    }, [open, post, classId, students]);

    useEffect(() => {
        if (open && post) {
            setGradingId(null);
            setActiveSubTab("submitted");
            loadSubmissions();
        }
    }, [open, post, loadSubmissions]);

    const rubricCriteria = useMemo(() => post?.rubric ?? post?.assignment?.rubric ?? [], [post?.rubric, post?.assignment?.rubric]);

    const handleStartGrading = useCallback(
        (submission: ClassPostSubmissionEntry) => {
            setGradingId(submission.id);
            setGradePoints(submission.points != null ? String(submission.points) : "");
            setGradeFeedback(submission.feedback ?? "");
            setGradeExcused(Boolean(submission.is_excused));
            if (Array.isArray(submission.rubric_scores) && submission.rubric_scores.length > 0) {
                setRubricScores(submission.rubric_scores);
            } else {
                setRubricScores(
                    rubricCriteria.map((c, idx) => ({
                        criterion_index: idx,
                        title: c.title,
                        points: 0,
                        max_points: c.points,
                        level_title: null,
                    })),
                );
            }
        },
        [rubricCriteria],
    );

    const activeGradingIndex = useMemo(
        () => (gradingId !== null ? submissions.findIndex((s) => s.id === gradingId) : -1),
        [gradingId, submissions],
    );

    const handleStepStudent = (delta: -1 | 1) => {
        if (submissions.length === 0) return;
        const targetIdx = activeGradingIndex === -1 ? 0 : activeGradingIndex + delta;
        if (targetIdx < 0 || targetIdx >= submissions.length) return;
        handleStartGrading(submissions[targetIdx]);
    };

    const handleSelectRubricLevel = (criterionIdx: number, levelTitle: string, pointsEarned: number) => {
        setRubricScores((prev) => {
            const next = [...prev];
            const criterion = rubricCriteria[criterionIdx];
            const existingIdx = next.findIndex((r) => r.criterion_index === criterionIdx);
            const entry: RubricScoreEntry = {
                criterion_index: criterionIdx,
                title: criterion?.title ?? `Criterion ${criterionIdx + 1}`,
                points: pointsEarned,
                max_points: criterion?.points ?? pointsEarned,
                level_title: levelTitle,
            };
            if (existingIdx >= 0) {
                next[existingIdx] = entry;
            } else {
                next.push(entry);
            }
            const summed = next.reduce((acc, item) => acc + (Number(item.points) || 0), 0);
            const maxPoints = rubricCriteria.reduce((acc, item) => acc + item.points, 0);
            const percentage = maxPoints > 0 ? (summed / maxPoints) * 100 : 0;
            let score = scoreEntryMode === "raw_points" ? summed : percentage;
            if (scoreEntryMode === "school_scale" && gradingPolicy?.input_type === "numeric") {
                const { numeric_min: min, numeric_max: max, direction, decimal_places: precision } = gradingPolicy;
                const lowerBetter = direction === "lower_is_better";
                const passingBounds = gradingPolicy.bands
                    .filter((band) => band.outcome === "pass" && band.min != null && band.max != null)
                    .map((band) => Number(lowerBetter ? band.max : band.min));
                const passing = passingBounds.length > 0
                    ? lowerBetter ? Math.max(...passingBounds) : Math.min(...passingBounds)
                    : lowerBetter ? max - 0.5 * (max - min) : min + 0.75 * (max - min);
                if (lowerBetter) {
                    score = percentage >= 75
                        ? passing - ((percentage - 75) / 25) * (passing - min)
                        : passing + ((75 - percentage) / 75) * (max - passing);
                } else {
                    score = percentage >= 75
                        ? passing + ((percentage - 75) / 25) * (max - passing)
                        : passing - ((75 - percentage) / 75) * (passing - min);
                }
                score = Number(score.toFixed(Math.max(0, Math.min(4, precision))));
            } else {
                score = Number(score.toFixed(4));
            }
            setGradePoints(String(score));
            setGradeExcused(false);
            return next;
        });
    };

    const handleSubmitGrade = (submissionId: number) => {
        if (!post || savingGrade) return;

        let pointsToSend: number | null = null;
        if (!gradeExcused) {
            if (gradePoints.trim() !== "") {
                const parsed = Number(gradePoints);
                if (Number.isNaN(parsed) || parsed < 0) {
                    toast.error("Enter a valid numeric score.");
                    return;
                }
                if (scoreEntryMode === "percentage" || (scoreEntryMode === "school_scale" && gradingPolicy?.input_type === "symbol")) {
                    if (parsed > 100) {
                        toast.error("Percentage score cannot exceed 100.");
                        return;
                    }
                } else if (scoreEntryMode === "school_scale" && gradingPolicy && gradingPolicy.input_type === "numeric") {
                    const minVal = Number(gradingPolicy.numeric_min ?? 0);
                    const maxVal = Number(gradingPolicy.numeric_max ?? 100);
                    if (parsed < minVal || parsed > maxVal) {
                        toast.error(`Score must be between ${minVal} and ${maxVal}.`);
                        return;
                    }
                } else if (post.total_points != null && parsed > post.total_points) {
                    toast.error(`Points cannot exceed ${post.total_points}.`);
                    return;
                }
                pointsToSend = parsed;
            } else if (scoreEntryMode !== "raw_points" || post.total_points != null) {
                toast.error("Enter a score or mark this submission as excused.");
                return;
            }
        }

        const payload: Record<string, unknown> = {
            points: pointsToSend,
            feedback: gradeFeedback.trim() || null,
            is_excused: gradeExcused,
            attempt_number: submissions.find((submission) => submission.id === submissionId)?.attempt_number ?? 1,
        };
        if (rubricCriteria.length > 0 && !gradeExcused) {
            payload.rubric_scores = rubricScores;
        }

        setSavingGrade(true);
        router.post(`/faculty/classes/${classId}/posts/${post.id}/submissions/${submissionId}/grade`, payload as never, {
            preserveScroll: true,
            onSuccess: () => {
                toast.success(gradeExcused ? "Marked as excused." : "Grade & feedback saved.");
                setGradingId(null);
                setSubmissions((prev) =>
                    prev.map((s) =>
                        s.id === submissionId
                            ? {
                                  ...s,
                                  points: pointsToSend,
                                  feedback: gradeFeedback.trim() || null,
                                  is_excused: gradeExcused,
                                  rubric_scores: rubricCriteria.length > 0 && !gradeExcused ? rubricScores : s.rubric_scores,
                                  status: "graded",
                              }
                            : s,
                    ),
                );
            },
            onError: () => toast.error("Failed to save grade."),
            onFinish: () => setSavingGrade(false),
        });
    };

    const handleMissingAction = async (student: MissingSubmissionStudent, mode: "excuse" | "zero") => {
        if (!post) return;
        const key = `${student.student_db_id}-${mode}`;
        setExcusingKey(key);
        try {
            await axios.post(`/faculty/classes/${classId}/posts/${post.id}/submissions/excuse`, {
                student_id: student.student_db_id,
                enrollment_id: student.enrollment_id,
                is_excused: mode === "excuse",
                points: mode === "zero" ? 0 : null,
            });
            toast.success(mode === "excuse" ? `${student.student_name} marked excused.` : `Assigned 0 to ${student.student_name}.`);
            loadSubmissions();
            router.reload({ only: ["posts", "classwork_gradebook"] });
        } catch {
            toast.error("Could not update student status.");
        } finally {
            setExcusingKey(null);
        }
    };

    const handleCancelGrading = () => {
        setGradingId(null);
        setGradePoints("");
        setGradeFeedback("");
        setGradeExcused(false);
    };

    const submittedCount = submissions.length;
    const gradedCount = submissions.filter((s) => s.status === "graded" || s.is_excused).length;
    const missingCount = missingStudents.length;
    const typeLabel = post ? (classPostTypeMeta[post.type]?.label ?? "Work") : "Work";

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent side="right" className="flex w-full flex-col gap-0 p-0 sm:w-[680px]">
                <SheetHeader className="shrink-0 space-y-3 border-b px-6 pt-6 pb-4">
                    <div className="flex items-start justify-between gap-3 pr-8">
                        <div className="min-w-0 flex-1">
                            <SheetTitle className="text-lg font-semibold">{typeLabel} Submissions</SheetTitle>
                            <p className="text-muted-foreground mt-1 truncate text-sm">{post?.title}</p>
                        </div>
                        <Badge variant="secondary" className="shrink-0">
                            {post?.total_points != null ? `${post.total_points} pts` : "Ungraded"}
                        </Badge>
                    </div>

                    <div className="grid grid-cols-3 gap-2 pt-1">
                        <div className="bg-muted/50 flex items-center gap-2 rounded-lg border px-3 py-2">
                            <IconFileUpload className="text-primary size-4 shrink-0" />
                            <div>
                                <p className="text-lg leading-none font-semibold">{submittedCount}</p>
                                <p className="text-muted-foreground text-xs">Submitted</p>
                            </div>
                        </div>
                        <div className="bg-muted/50 flex items-center gap-2 rounded-lg border px-3 py-2">
                            <IconSchool className="size-4 shrink-0 text-emerald-600" />
                            <div>
                                <p className="text-lg leading-none font-semibold">{gradedCount}</p>
                                <p className="text-muted-foreground text-xs">Graded</p>
                            </div>
                        </div>
                        <div className="bg-muted/50 flex items-center gap-2 rounded-lg border px-3 py-2">
                            <IconUserOff className="size-4 shrink-0 text-amber-600" />
                            <div>
                                <p className="text-lg leading-none font-semibold">{missingCount}</p>
                                <p className="text-muted-foreground text-xs">Not Submitted</p>
                            </div>
                        </div>
                    </div>

                    {gradingId !== null && submissions.length > 1 && (
                        <div className="bg-muted/40 flex items-center justify-between rounded-md border px-3 py-2 text-xs">
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="h-7 gap-1 px-2"
                                disabled={activeGradingIndex <= 0}
                                onClick={() => handleStepStudent(-1)}
                            >
                                <IconArrowLeft className="size-3.5" />
                                Previous
                            </Button>
                            <span className="font-medium">
                                Student {activeGradingIndex + 1} of {submissions.length}
                            </span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="h-7 gap-1 px-2"
                                disabled={activeGradingIndex >= submissions.length - 1}
                                onClick={() => handleStepStudent(1)}
                            >
                                Next
                                <IconArrowRight className="size-3.5" />
                            </Button>
                        </div>
                    )}
                </SheetHeader>

                <Tabs
                    value={activeSubTab}
                    onValueChange={(v) => setActiveSubTab(v as "submitted" | "missing")}
                    className="flex min-h-0 flex-1 flex-col overflow-hidden"
                >
                    <div className="shrink-0 border-b px-6 py-2.5">
                        <TabsList className="flex w-full gap-1 p-1">
                            <TabsTrigger value="submitted" className="px-3 text-xs sm:text-sm">
                                Submitted ({submittedCount})
                            </TabsTrigger>
                            <TabsTrigger value="missing" className="px-3 text-xs sm:text-sm">
                                Missing / Not Submitted ({missingCount})
                            </TabsTrigger>
                        </TabsList>
                    </div>

                    <div className="min-h-0 flex-1 overflow-y-auto">
                        <TabsContent value="submitted" className="m-0 space-y-3 p-6 pb-10">
                            {loading ? (
                                <div className="flex flex-col items-center justify-center gap-3 py-16">
                                    <div className="border-primary h-8 w-8 animate-spin rounded-full border-b-2" />
                                    <p className="text-muted-foreground text-sm">Loading submissions...</p>
                                </div>
                            ) : submissions.length === 0 ? (
                                <div className="flex flex-col items-center justify-center gap-3 py-16 text-center">
                                    <div className="bg-muted flex size-16 items-center justify-center rounded-full">
                                        <IconClipboardList className="text-muted-foreground size-8" />
                                    </div>
                                    <div>
                                        <p className="text-lg font-medium">No submissions yet</p>
                                        <p className="text-muted-foreground mt-1 max-w-xs text-sm">
                                            Students haven't turned in anything for this work yet.
                                        </p>
                                    </div>
                                </div>
                            ) : (
                                submissions.map((submission) => {
                                    const isEditingThis = gradingId === submission.id;
                                    const attempts = submission.attempts ?? [];

                                    return (
                                        <div key={submission.id} className="bg-card rounded-xl border p-4 shadow-sm transition-shadow hover:shadow-md">
                                            <div className="flex items-start justify-between gap-3">
                                                <div className="flex items-center gap-3">
                                                    <div className="bg-primary/10 text-primary flex size-10 shrink-0 items-center justify-center rounded-full font-semibold">
                                                        {submission.student_name.charAt(0).toUpperCase()}
                                                    </div>
                                                    <div>
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <p className="text-sm font-semibold">{submission.student_name}</p>
                                                            {submission.is_excused ? (
                                                                <Badge variant="outline" className="h-5 text-[10px]">
                                                                    Excused
                                                                </Badge>
                                                            ) : submission.status === "graded" ? (
                                                                <Badge variant="default" className="h-5 text-[10px]">
                                                                    Graded
                                                                </Badge>
                                                            ) : (
                                                                <Badge variant="secondary" className="h-5 text-[10px]">
                                                                    Turned in
                                                                </Badge>
                                                            )}
                                                            {submission.is_late && (
                                                                <Badge
                                                                    variant="outline"
                                                                    className="h-5 border-amber-500/40 bg-amber-500/10 text-[10px] text-amber-700"
                                                                >
                                                                    Late
                                                                </Badge>
                                                            )}
                                                            {submission.attempt_number && submission.attempt_number > 1 && (
                                                                <Badge variant="outline" className="h-5 text-[10px]">
                                                                    Attempt #{submission.attempt_number}
                                                                </Badge>
                                                            )}
                                                        </div>
                                                        <p className="text-muted-foreground text-xs">{submission.student_id}</p>
                                                    </div>
                                                </div>

                                                {!isEditingThis && (submission.points != null || submission.is_excused) && (
                                                    <Badge variant="outline" className="shrink-0 text-xs font-semibold">
                                                        {submission.is_excused
                                                            ? "Excused"
                                                            : formatSubmissionScore(submission.points, post?.total_points)}
                                                    </Badge>
                                                )}
                                            </div>

                                            {submission.submitted_at && (
                                                <div className="text-muted-foreground mt-2 flex items-center gap-1 text-xs">
                                                    <IconClock className="size-3" />
                                                    Submitted {formatClassDate(submission.submitted_at, true)}
                                                </div>
                                            )}

                                            {submission.content && (
                                                <div className="bg-muted/40 mt-3 rounded-lg px-3 py-2">
                                                    <p className="text-sm whitespace-pre-wrap">{submission.content}</p>
                                                </div>
                                            )}

                                            {submission.attachments.length > 0 && (
                                                <div className="mt-3 space-y-2">
                                                    {submission.attachments.map((attachment, index) => (
                                                        <FilePreview
                                                            key={`submission-${submission.id}-${index}`}
                                                            name={attachment.name}
                                                            url={attachment.url}
                                                            kind={attachment.kind}
                                                        />
                                                    ))}
                                                </div>
                                            )}

                                            {!isEditingThis && submission.feedback && (
                                                <div className="bg-muted/30 mt-3 rounded-md border px-3 py-2 text-xs">
                                                    <span className="font-semibold">Feedback:</span> {submission.feedback}
                                                </div>
                                            )}

                                            {attempts.length > 1 && (
                                                <div className="bg-muted/20 mt-3 space-y-1 rounded-md border p-2.5 text-xs">
                                                    <div className="flex items-center gap-1 font-semibold">
                                                        <IconHistory className="size-3.5" />
                                                        Attempt History ({attempts.length})
                                                    </div>
                                                    {attempts.map((att) => (
                                                        <div key={att.attempt_number} className="flex justify-between text-[11px]">
                                                            <span>
                                                                Attempt #{att.attempt_number} ({att.status}
                                                                {att.is_late ? ", late" : ""})
                                                            </span>
                                                            <span className="text-muted-foreground">
                                                                {att.points != null
                                                                    ? formatSubmissionScore(att.points, post?.total_points)
                                                                    : formatClassDate(att.submitted_at, true)}
                                                            </span>
                                                        </div>
                                                    ))}
                                                </div>
                                            )}

                                            <Separator className="my-3" />

                                            {isEditingThis ? (
                                                <div className="space-y-4">
                                                    {rubricCriteria.length > 0 && (
                                                        <div className="bg-muted/20 space-y-2.5 rounded-lg border p-3">
                                                            <p className="text-xs font-semibold">Rubric Click-to-Score</p>
                                                            {rubricCriteria.map((criterion, cIdx) => {
                                                                const currentScore =
                                                                    rubricScores.find((r) => r.criterion_index === cIdx)?.points ?? 0;
                                                                const levelCount = Math.max(1, criterion.levels.length);
                                                                return (
                                                                    <div key={cIdx} className="space-y-1.5 border-t pt-2 first:border-t-0 first:pt-0">
                                                                        <div className="flex items-center justify-between text-xs">
                                                                            <span className="font-medium">{criterion.title}</span>
                                                                            <span className="text-muted-foreground font-mono">
                                                                                {currentScore} / {criterion.points}
                                                                            </span>
                                                                        </div>
                                                                        <div className="flex flex-wrap gap-1.5">
                                                                            {criterion.levels.map((level, lIdx) => {
                                                                                const pts =
                                                                                    levelCount === 1
                                                                                        ? criterion.points
                                                                                        : Math.round(
                                                                                              ((levelCount - lIdx) / levelCount) * criterion.points,
                                                                                          );
                                                                                const selected =
                                                                                    rubricScores.find((r) => r.criterion_index === cIdx)
                                                                                        ?.level_title === level.title;
                                                                                return (
                                                                                    <Button
                                                                                        key={lIdx}
                                                                                        type="button"
                                                                                        size="sm"
                                                                                        variant={selected ? "default" : "outline"}
                                                                                        className="h-7 text-xs"
                                                                                        onClick={() =>
                                                                                            handleSelectRubricLevel(cIdx, level.title, pts)
                                                                                        }
                                                                                    >
                                                                                        {level.title} ({pts} pts)
                                                                                    </Button>
                                                                                );
                                                                            })}
                                                                        </div>
                                                                    </div>
                                                                );
                                                            })}
                                                        </div>
                                                    )}

                                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                                        <div className="flex items-center gap-2">
                                                            <Input
                                                                type="number"
                                                                min={
                                                                    scoreEntryMode === "school_scale" && gradingPolicy?.input_type === "numeric"
                                                                        ? gradingPolicy.numeric_min
                                                                        : 0
                                                                }
                                                                max={
                                                                    scoreEntryMode === "percentage"
                                                                        ? 100
                                                                        : scoreEntryMode === "school_scale" && gradingPolicy?.input_type === "numeric"
                                                                          ? gradingPolicy.numeric_max
                                                                          : (post?.total_points ?? undefined)
                                                                }
                                                                step="any"
                                                                disabled={gradeExcused}
                                                                value={gradeExcused ? "" : gradePoints}
                                                                onChange={(e) => setGradePoints(e.target.value)}
                                                                placeholder={
                                                                    gradeExcused
                                                                        ? "Excused"
                                                                        : scoreEntryMode === "percentage"
                                                                          ? "0–100%"
                                                                          : scoreEntryMode === "school_scale"
                                                                            ? "Scale score"
                                                                            : "Points"
                                                                }
                                                                className="w-28"
                                                            />
                                                            <span className="text-muted-foreground text-sm">
                                                                {scoreEntryMode === "percentage"
                                                                    ? "% (0–100)"
                                                                    : scoreEntryMode === "school_scale" && gradingPolicy?.input_type === "numeric"
                                                                      ? `(${gradingPolicy.numeric_min}–${gradingPolicy.numeric_max} scale)`
                                                                      : post?.total_points != null
                                                                        ? `/ ${post.total_points}`
                                                                        : "(no point cap)"}
                                                            </span>
                                                        </div>
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant={gradeExcused ? "secondary" : "outline"}
                                                            onClick={() => setGradeExcused((v) => !v)}
                                                        >
                                                            {gradeExcused ? "Excused (Active)" : "Mark Excused"}
                                                        </Button>
                                                    </div>

                                                    <div className="space-y-1.5">
                                                        <Label className="text-xs">Feedback</Label>
                                                        <Textarea
                                                            value={gradeFeedback}
                                                            onChange={(e) => setGradeFeedback(e.target.value)}
                                                            placeholder="Write constructive feedback for this student..."
                                                            rows={3}
                                                            className="resize-none text-sm"
                                                        />
                                                    </div>

                                                    <div className="flex items-center gap-2 pt-1">
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            disabled={savingGrade}
                                                            onClick={() => handleSubmitGrade(submission.id)}
                                                        >
                                                            <IconCheck className="mr-1 size-4" />
                                                            {savingGrade ? "Saving..." : "Save Grade"}
                                                        </Button>
                                                        <Button type="button" variant="ghost" size="sm" onClick={handleCancelGrading}>
                                                            <IconX className="mr-1 size-4" />
                                                            Cancel
                                                        </Button>
                                                    </div>

                                                    {post && submission.student_db_id && (
                                                        <div className="border-t pt-3">
                                                            <ClassCommentsSection
                                                                classId={classId}
                                                                postId={post.id}
                                                                viewer="faculty"
                                                                comments={post.comments ?? []}
                                                                visibilityMode="private"
                                                                targetStudentId={submission.student_db_id}
                                                                targetStudentName={submission.student_name}
                                                                compact
                                                            />
                                                        </div>
                                                    )}
                                                </div>
                                            ) : (
                                                <Button
                                                    type="button"
                                                    variant={submission.status === "graded" || submission.is_excused ? "outline" : "default"}
                                                    size="sm"
                                                    onClick={() => handleStartGrading(submission)}
                                                >
                                                    <IconSchool className="mr-1 size-4" />
                                                    {submission.status === "graded" || submission.is_excused
                                                        ? "Update Grade & Feedback"
                                                        : "Grade Submission"}
                                                </Button>
                                            )}
                                        </div>
                                    );
                                })
                            )}
                        </TabsContent>

                        <TabsContent value="missing" className="m-0 space-y-3 p-6 pb-10">
                            {loading ? (
                                <div className="flex flex-col items-center justify-center gap-3 py-16">
                                    <div className="border-primary h-8 w-8 animate-spin rounded-full border-b-2" />
                                    <p className="text-muted-foreground text-sm">Checking roster...</p>
                                </div>
                            ) : missingStudents.length === 0 ? (
                                <div className="rounded-lg border border-dashed px-6 py-12 text-center">
                                    <p className="text-sm font-medium">Everyone has submitted!</p>
                                    <p className="text-muted-foreground mt-1 text-xs">No missing or unsubmitted students remain.</p>
                                </div>
                            ) : (
                                missingStudents.map((student) => (
                                    <div
                                        key={`${student.enrollment_id}-${student.student_db_id}`}
                                        className="bg-card flex flex-wrap items-center justify-between gap-3 rounded-xl border p-4"
                                    >
                                        <div>
                                            <p className="text-sm font-semibold">{student.student_name}</p>
                                            <p className="text-muted-foreground text-xs">{student.student_id}</p>
                                        </div>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                disabled={excusingKey !== null}
                                                onClick={() => handleMissingAction(student, "excuse")}
                                            >
                                                {excusingKey === `${student.student_db_id}-excuse` ? "Updating..." : "Mark Excused"}
                                            </Button>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="secondary"
                                                disabled={excusingKey !== null}
                                                onClick={() => handleMissingAction(student, "zero")}
                                            >
                                                {excusingKey === `${student.student_db_id}-zero` ? "Assigning..." : "Assign 0"}
                                            </Button>
                                        </div>
                                    </div>
                                ))
                            )}
                        </TabsContent>
                    </div>
                </Tabs>
            </SheetContent>
        </Sheet>
    );
}
