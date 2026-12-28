import { Badge } from "@/components/ui/badge";
import { Card } from "@/components/ui/card";
import { Progress } from "@/components/ui/progress";
import { useGradingConfig } from "@/hooks/use-grading-config";
import { formatClassDate, formatSubmissionScore } from "@/lib/classroom";
import {
    computeAcademicStanding,
    computeScaleProgress,
    formatPolicyGrade,
    getPassingThresholdDescription,
    gradeOutcomeStatusLabel,
    type GradingConfig,
} from "@/lib/gwa";
import type { GradingConfigPayload } from "@/pages/administrators/system-management/types";
import type { StudentClassworkGradesSummary } from "@/types/class-detail-types";
import { Award, BookCheck, ClipboardList, GraduationCap } from "lucide-react";
import { useMemo } from "react";

interface StudentGradesTabProps {
    grades: {
        prelim?: number | null;
        midterm?: number | null;
        final?: number | null;
        average?: number | null;
        symbol?: string | null;
        grade_symbol?: string | null;
        outcome?: string | null;
        grade_outcome?: string | null;
        quality_points?: number | null;
        grade_quality_points?: number | null;
        components?: Record<string, number | null>;
        final_status?: "released" | "clearance_required" | "not_released" | "blocked_by_hold";
    };
    gradingPolicy?: GradingConfigPayload;
    classworkGrades?: StudentClassworkGradesSummary | null;
}

export function StudentGradesTab({ grades, gradingPolicy, classworkGrades }: StudentGradesTabProps) {
    const sharedPolicy = useGradingConfig();
    const policy = useMemo<GradingConfig>(
        () => (gradingPolicy ? { ...sharedPolicy, ...gradingPolicy } : sharedPolicy),
        [gradingPolicy, sharedPolicy],
    );

    const isSymbolic = policy.input_type === "symbol";
    const symbol = grades.symbol ?? grades.grade_symbol ?? null;
    const outcome = grades.outcome ?? grades.grade_outcome ?? null;
    const qualityPoints = grades.quality_points ?? grades.grade_quality_points ?? null;
    const average = grades.average ?? null;

    const terms = useMemo(() => {
        const policyComponents =
            policy.components?.length > 0
                ? [...policy.components].sort((a, b) => a.sort_order - b.sort_order)
                : [
                      { id: "prelim", key: "prelim", label: "Prelim", weight: 30, required: true, sort_order: 0 },
                      { id: "midterm", key: "midterm", label: "Midterm", weight: 30, required: true, sort_order: 1 },
                      { id: "final", key: "final", label: "Final", weight: 40, required: true, sort_order: 2 },
                  ];

        const componentMap = grades.components ?? {};
        return policyComponents.map((comp) => {
            let value: number | null | undefined = componentMap[comp.key];
            if (value === undefined) {
                if (comp.key === "prelim") value = grades.prelim;
                else if (comp.key === "midterm") value = grades.midterm;
                else if (comp.key === "final" || comp.key === "finals") value = grades.final;
            }
            return {
                key: comp.key,
                label: comp.label,
                weight: comp.weight,
                value: value ?? null,
            };
        });
    }, [grades.components, grades.final, grades.midterm, grades.prelim, policy.components]);

    const available = terms.filter((term) => term.value !== null && term.value !== undefined);
    const hasOverallGrade = isSymbolic ? Boolean(symbol) : average !== null && average !== undefined;
    const progressValue = useMemo(() => computeScaleProgress(average, symbol, policy), [average, policy, symbol]);
    const standing = useMemo(() => computeAcademicStanding(average, symbol, policy), [average, policy, symbol]);

    const standingBadgeClass =
        standing.tone === "emerald"
            ? "border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300"
            : standing.tone === "blue"
              ? "border-blue-500/40 bg-blue-500/10 text-blue-700 dark:text-blue-300"
              : standing.tone === "amber"
                ? "border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300"
                : standing.tone === "rose"
                  ? "border-rose-500/40 bg-rose-500/10 text-rose-700 dark:text-rose-300"
                  : "";

    const finalStatus =
        grades.final_status === "clearance_required"
            ? "Clearance is required to view final grades for this semester."
            : grades.final_status === "blocked_by_hold"
              ? "An active grade-release hold is currently preventing final grade visibility."
              : "Final grades have not yet been released.";

    const classworkItems = classworkGrades?.items ?? [];
    const categoryAverages = classworkGrades?.category_averages ?? [];

    return (
        <div className="space-y-4">
            <div className="grid gap-4 lg:grid-cols-[300px_1fr]">
                <Card className="border-border/70 flex flex-col justify-between rounded-lg p-5 shadow-sm">
                    <div className="space-y-4">
                        <div className="flex items-start justify-between gap-2">
                            <div className="flex items-center gap-3">
                                <div className="bg-primary/10 text-primary flex size-11 shrink-0 items-center justify-center rounded-md">
                                    <GraduationCap className="size-5" />
                                </div>
                                <div>
                                    <p className="text-muted-foreground text-xs">{isSymbolic ? "Current grade" : "Current average"}</p>
                                    <p className="font-mono text-2xl font-semibold tabular-nums">
                                        {isSymbolic
                                            ? symbol || "Not available"
                                            : average !== null && average !== undefined
                                              ? formatPolicyGrade(average, policy)
                                              : "Not available"}
                                    </p>
                                </div>
                            </div>
                            {hasOverallGrade && (
                                <Badge variant="outline" className={standingBadgeClass}>
                                    {standing.label}
                                </Badge>
                            )}
                        </div>

                        {hasOverallGrade && (
                            <div className="space-y-1.5">
                                <Progress value={progressValue} className="h-2" />
                                <div className="text-muted-foreground flex flex-wrap items-center justify-between gap-1 text-[11px]">
                                    <span>
                                        {isSymbolic
                                            ? policy.name
                                            : `Scale ${policy.numeric_min}–${policy.numeric_max} (${policy.direction === "lower_is_better" ? "lower is better" : "higher is better"})`}
                                    </span>
                                    <span>{getPassingThresholdDescription(policy)}</span>
                                </div>
                            </div>
                        )}
                    </div>

                    {(outcome || qualityPoints != null) && (
                        <div className="mt-4 flex flex-wrap gap-1.5 border-t pt-3">
                            {outcome && <Badge variant="outline">{gradeOutcomeStatusLabel(outcome, outcome)}</Badge>}
                            {qualityPoints != null && <Badge variant="outline">Quality pts: {qualityPoints}</Badge>}
                        </div>
                    )}
                </Card>

                <Card className="border-border/70 overflow-hidden rounded-lg shadow-sm">
                    <div className="border-border/70 flex items-center justify-between gap-2 border-b px-4 py-3">
                        <div className="flex items-center gap-2">
                            <BookCheck className="text-primary size-4" />
                            <h2 className="text-sm font-semibold">Official term grades</h2>
                        </div>
                        <span className="text-muted-foreground text-xs">{policy.name}</span>
                    </div>

                    {isSymbolic ? (
                        hasOverallGrade ? (
                            <div className="flex flex-wrap items-center justify-between gap-4 px-5 py-6">
                                <div>
                                    <p className="text-muted-foreground text-xs uppercase">Recorded Grade Symbol</p>
                                    <p className="mt-1 font-mono text-3xl font-bold">{symbol}</p>
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {outcome && <Badge variant="outline">{gradeOutcomeStatusLabel(outcome, outcome)}</Badge>}
                                    {qualityPoints != null && <Badge variant="secondary">{qualityPoints} quality points</Badge>}
                                </div>
                            </div>
                        ) : (
                            <div className="text-muted-foreground flex min-h-40 flex-col items-center justify-center px-6 text-center text-sm">
                                <Award className="mb-3 size-7" />
                                Your instructor has not published grades yet.
                            </div>
                        )
                    ) : available.length > 0 ? (
                        <div
                            className="grid divide-y sm:divide-x sm:divide-y-0"
                            style={{ gridTemplateColumns: `repeat(${Math.min(Math.max(terms.length, 1), 4)}, minmax(0, 1fr))` }}
                        >
                            {terms.map((term) => (
                                <div key={term.key} className="flex items-center justify-between px-4 py-4 sm:block sm:text-center">
                                    <p className="text-muted-foreground text-sm">
                                        {term.label} <span className="text-xs">({term.weight}%)</span>
                                    </p>
                                    <p className="mt-1 font-mono text-xl font-semibold tabular-nums">
                                        {term.value !== null ? formatPolicyGrade(term.value, policy) : "—"}
                                    </p>
                                </div>
                            ))}
                        </div>
                    ) : (
                        <div className="text-muted-foreground flex min-h-40 flex-col items-center justify-center px-6 text-center text-sm">
                            <Award className="mb-3 size-7" />
                            Your instructor has not published grades yet.
                        </div>
                    )}

                    {grades.final_status && grades.final_status !== "released" && (
                        <p className="text-muted-foreground border-t px-4 py-3 text-xs">{finalStatus}</p>
                    )}
                </Card>
            </div>

            {classworkGrades && (
                <Card className="border-border/70 overflow-hidden rounded-lg shadow-sm">
                    <div className="border-border/70 flex flex-wrap items-center justify-between gap-2 border-b px-4 py-3">
                        <div className="flex items-center gap-2">
                            <ClipboardList className="text-primary size-4" />
                            <h2 className="text-sm font-semibold">Classwork scores</h2>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            {classworkGrades.overall_percentage != null && (
                                <Badge variant="secondary" className="font-mono text-xs">
                                    {classworkGrades.transmutation_enabled ? "Classwork Avg (Raw):" : "Classwork Avg:"}{" "}
                                    {classworkGrades.overall_percentage.toFixed(1)}%
                                </Badge>
                            )}
                            {classworkGrades.transmutation_enabled && classworkGrades.transmuted_percentage != null && (
                                <Badge variant="secondary" className="font-mono text-xs">
                                    Transmuted: {classworkGrades.transmuted_percentage.toFixed(1)}%
                                </Badge>
                            )}
                            {(isSymbolic ? classworkGrades.proposed_symbol : classworkGrades.proposed_grade != null) && (
                                <Badge variant="outline" className="font-mono text-xs">
                                    Estimated standing:{" "}
                                    {isSymbolic
                                        ? classworkGrades.proposed_symbol
                                        : formatPolicyGrade(classworkGrades.proposed_grade, policy)}
                                </Badge>
                            )}
                        </div>
                    </div>

                    {categoryAverages.length > 0 && (
                        <div className="bg-muted/20 flex flex-wrap gap-2 border-b px-4 py-2.5">
                            {categoryAverages.map((cat) => (
                                <Badge key={cat.key} variant="outline" className="text-xs font-normal">
                                    {cat.label} ({cat.weight}%):{" "}
                                    <span className="ml-1 font-mono font-semibold">
                                        {cat.average_percentage != null ? `${cat.average_percentage.toFixed(1)}%` : "—"}
                                    </span>
                                </Badge>
                            ))}
                        </div>
                    )}

                    {classworkItems.length === 0 ? (
                        <div className="text-muted-foreground px-4 py-8 text-center text-sm">
                            No graded or assigned classwork items recorded yet.
                        </div>
                    ) : (
                        <div className="divide-y">
                            {classworkItems.map((item) => (
                                <div key={item.post_id} className="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                                    <div className="min-w-0 space-y-1">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <span className="text-sm font-medium">{item.title}</span>
                                            <Badge variant="secondary" className="text-[10px] capitalize">
                                                {item.type}
                                            </Badge>
                                            {item.category_label && (
                                                <Badge variant="outline" className="text-[10px]">
                                                    {item.category_label}
                                                </Badge>
                                            )}
                                            {item.is_excused && (
                                                <Badge variant="outline" className="text-[10px]">
                                                    Excused
                                                </Badge>
                                            )}
                                            {item.is_missing && (
                                                <Badge variant="destructive" className="text-[10px]">
                                                    Missing
                                                </Badge>
                                            )}
                                            {item.is_late && (
                                                <Badge variant="outline" className="border-amber-500/40 text-[10px] text-amber-700">
                                                    Late
                                                </Badge>
                                            )}
                                        </div>
                                        {(item.due_at || item.due_date) && (
                                            <p className="text-muted-foreground text-xs">
                                                Due {formatClassDate(item.due_at ?? item.due_date, Boolean(item.due_at))}
                                            </p>
                                        )}
                                        {item.feedback && (
                                            <p className="bg-muted/40 rounded border px-2.5 py-1 text-xs">
                                                <span className="font-semibold">Feedback:</span> {item.feedback}
                                            </p>
                                        )}
                                    </div>

                                    <div className="shrink-0 text-left sm:text-right">
                                        {item.is_excused ? (
                                            <span className="text-muted-foreground text-xs font-medium">Excused</span>
                                        ) : item.points != null ? (
                                            <span className="font-mono text-sm font-semibold text-emerald-700 dark:text-emerald-400">
                                                {formatSubmissionScore(item.points, item.total_points)}
                                            </span>
                                        ) : item.is_missing ? (
                                            <span className="text-destructive text-xs font-medium">Missing</span>
                                        ) : item.status === "submitted" ? (
                                            <span className="text-primary text-xs font-medium">Turned in (pending grade)</span>
                                        ) : (
                                            <span className="text-muted-foreground text-xs">
                                                {item.total_points != null ? `Assigned · ${item.total_points} pts` : "Assigned · Ungraded"}
                                            </span>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </Card>
            )}
        </div>
    );
}
