import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { formatPolicyGrade } from "@/lib/gwa";
import type { GradingConfigPayload } from "@/pages/administrators/system-management/types";
import type { ClassGradingSetup, ClassworkGradebookData } from "@/types/class-detail-types";
import { ArrowRightLeft, BookOpenCheck, Download, Info, Lock, Search, Settings2 } from "lucide-react";
import { useMemo, useState } from "react";
import { toast } from "sonner";

interface ClassworkGradebookPanelProps {
    classId: number;
    isShs?: boolean;
    gradingPolicy?: GradingConfigPayload;
    setup?: ClassGradingSetup | null;
    gradebook?: ClassworkGradebookData | null;
    onOpenSetup?: () => void;
    onOpenSyncModal?: (termPeriodKey: string) => void;
}

export function ClassworkGradebookPanel({
    classId,
    isShs = false,
    gradingPolicy,
    setup,
    gradebook,
    onOpenSetup,
    onOpenSyncModal,
}: ClassworkGradebookPanelProps) {
    const [searchQuery, setSearchQuery] = useState("");
    const [termFilter, setTermFilter] = useState<string>("all");
    const [categoryFilter, setCategoryFilter] = useState<string>("all");
    const isSymbolic = gradingPolicy?.input_type === "symbol";

    const categories = useMemo(
        () => gradebook?.config?.categories ?? setup?.categories ?? [],
        [gradebook?.config?.categories, setup?.categories],
    );

    const termComponents = useMemo(
        () =>
            gradingPolicy?.components?.length
                ? [...gradingPolicy.components].sort((a, b) => a.sort_order - b.sort_order)
                : [
                      { id: "prelim", key: "prelim", label: "Prelim", weight: 30, required: true, sort_order: 0 },
                      { id: "midterm", key: "midterm", label: "Midterm", weight: 30, required: true, sort_order: 1 },
                      { id: "final", key: "final", label: "Final", weight: 40, required: true, sort_order: 2 },
                  ],
        [gradingPolicy?.components],
    );

    const posts = useMemo(() => {
        const list = gradebook?.posts ?? [];
        return list.filter((post) => {
            if (termFilter !== "all" && post.term_period_key !== termFilter) return false;
            if (categoryFilter !== "all" && String(post.grading_category_id ?? "") !== categoryFilter && post.grading_category_key !== categoryFilter) {
                return false;
            }
            return true;
        });
    }, [gradebook?.posts, termFilter, categoryFilter]);

    const rows = useMemo(() => {
        const list = gradebook?.rows ?? [];
        const q = searchQuery.trim().toLowerCase();
        if (!q) return list;
        return list.filter((r) => r.student_name.toLowerCase().includes(q) || r.student_id.toLowerCase().includes(q));
    }, [gradebook?.rows, searchQuery]);

    const defaultSyncTermKey = useMemo(() => {
        if (termFilter !== "all") return termFilter;
        if (gradingPolicy?.input_type === "symbol") return "overall";
        return termComponents[0]?.key ?? "midterm";
    }, [gradingPolicy?.input_type, termComponents, termFilter]);

    const handleExportCsv = () => {
        if (!gradebook || rows.length === 0) return;
        const headers = [
            "student_id",
            "student_name",
            ...posts.map((p) => `${p.title} (${p.total_points ?? "Ungraded"})`),
            ...categories.map((c) => `${c.label} (${c.weight}%)`),
            "overall_pct",
            "proposed_grade",
        ];
        const csvLines = [headers.map((h) => `"${String(h).replace(/"/g, '""')}"`).join(",")];

        for (const row of rows) {
            const postCols = posts.map((p) => {
                const cell = row.cells[String(p.id)];
                if (!cell) return "";
                if (cell.is_excused) return "Excused";
                if (cell.is_missing) return "Missing";
                return cell.points ?? "";
            });
            const catCols = categories.map((c) => {
                const avg = row.category_averages[c.key];
                return avg == null ? "" : `${avg.toFixed(1)}%`;
            });
            const proposed = isSymbolic
                ? (row.proposed_symbol ?? "")
                : row.proposed_grade != null
                  ? formatPolicyGrade(row.proposed_grade, gradingPolicy)
                  : "";
            const line = [
                row.student_id,
                row.student_name,
                ...postCols,
                ...catCols,
                row.overall_percentage != null ? `${row.overall_percentage.toFixed(1)}%` : "",
                proposed,
            ].map((cell) => `"${String(cell ?? "").replace(/"/g, '""')}"`);
            csvLines.push(line.join(","));
        }

        const blob = new Blob([csvLines.join("\n")], { type: "text/csv;charset=utf-8;" });
        const url = URL.createObjectURL(blob);
        const a = document.createElement("a");
        a.href = url;
        a.download = `classwork-gradebook-class-${classId}.csv`;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
        toast.success("Classwork gradebook exported");
    };

    return (
        <div className="space-y-4">
            {isShs && (
                <Alert>
                    <Info className="size-4" />
                    <AlertTitle>SHS Classwork Gradebook Active · Official Grades Managed via LIS</AlertTitle>
                    <AlertDescription>
                        Use this Classwork Gradebook to track Written Work, Performance Tasks, and Quarterly Assessments, compute transmuted
                        averages, and export CSV summaries. Official SHS term grade submission remains managed through LIS.
                    </AlertDescription>
                </Alert>
            )}

            <Card>
                <CardHeader className="bg-muted/20 gap-4 border-b sm:flex-row sm:items-start sm:justify-between">
                    <div className="space-y-1">
                        <CardTitle className="flex flex-wrap items-center gap-2">
                            <BookOpenCheck className="size-5" />
                            Classwork Gradebook Matrix
                            <Badge variant="secondary" className="text-xs">
                                {posts.length} item{posts.length === 1 ? "" : "s"}
                            </Badge>
                        </CardTitle>
                        <CardDescription>
                            Live scores across assignments, activities, and quizzes grouped by your per-class grading weights.
                        </CardDescription>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {onOpenSetup && (
                            <Button type="button" variant="outline" size="sm" onClick={onOpenSetup} className="gap-1.5">
                                <Settings2 className="size-4" /> Grading Setup
                            </Button>
                        )}
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={handleExportCsv}
                            disabled={!gradebook || rows.length === 0}
                            className="gap-1.5"
                        >
                            <Download className="size-4" /> Export CSV
                        </Button>
                        {!isShs && onOpenSyncModal && (
                            <Button
                                type="button"
                                size="sm"
                                onClick={() => onOpenSyncModal(defaultSyncTermKey)}
                                disabled={!gradebook || rows.length === 0}
                                className="gap-1.5"
                            >
                                <ArrowRightLeft className="size-4" /> Sync to Official Sheet
                            </Button>
                        )}
                    </div>
                </CardHeader>

                <CardContent className="space-y-4 pt-5">
                    <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                        <div className="flex flex-wrap items-center gap-2">
                            {categories.map((cat) => (
                                <Badge key={cat.key} variant="outline" className="text-xs">
                                    {cat.label} · {cat.weight}%
                                </Badge>
                            ))}
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            <Select value={termFilter} onValueChange={setTermFilter}>
                                <SelectTrigger className="w-[150px]">
                                    <SelectValue placeholder="All terms" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All terms</SelectItem>
                                    {termComponents.map((comp) => (
                                        <SelectItem key={comp.key} value={comp.key}>
                                            {comp.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>

                            <Select value={categoryFilter} onValueChange={setCategoryFilter}>
                                <SelectTrigger className="w-[170px]">
                                    <SelectValue placeholder="All categories" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All categories</SelectItem>
                                    {categories.map((cat) => (
                                        <SelectItem key={cat.key} value={String(cat.id ?? cat.key)}>
                                            {cat.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>

                            <div className="relative w-full sm:w-56">
                                <Search className="text-muted-foreground absolute top-2.5 left-3 size-4" />
                                <Input
                                    value={searchQuery}
                                    onChange={(e) => setSearchQuery(e.target.value)}
                                    placeholder="Search student..."
                                    className="pl-9"
                                />
                            </div>
                        </div>
                    </div>

                    {!gradebook || rows.length === 0 ? (
                        <div className="rounded-lg border border-dashed px-6 py-10 text-center">
                            <p className="text-sm font-medium">No classwork gradebook data yet</p>
                            <p className="text-muted-foreground mt-1 text-xs">
                                Create assignments, activities, or quizzes and tag them with a grading category to populate this matrix.
                            </p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto rounded-lg border">
                            <table className="w-full min-w-[780px] text-xs sm:text-sm">
                                <thead className="bg-muted/50">
                                    <tr>
                                        <th className="bg-muted/50 sticky left-0 z-10 px-3 py-2.5 text-left font-medium">Student</th>
                                        {posts.map((post) => (
                                            <th key={post.id} className="min-w-[110px] px-3 py-2.5 text-center font-medium">
                                                <div className="truncate max-w-[140px]" title={post.title}>
                                                    {post.title}
                                                </div>
                                                <div className="text-muted-foreground text-[11px] font-normal">
                                                    {post.total_points != null ? `/ ${post.total_points} pts` : "Ungraded"}
                                                    {post.grading_category_label ? ` · ${post.grading_category_label}` : ""}
                                                </div>
                                            </th>
                                        ))}
                                        {categories.map((cat) => (
                                            <th key={cat.key} className="bg-muted/30 min-w-[95px] px-3 py-2.5 text-center font-medium">
                                                <div>{cat.label}</div>
                                                <div className="text-muted-foreground text-[11px] font-normal">{cat.weight}%</div>
                                            </th>
                                        ))}
                                        <th className="bg-primary/5 min-w-[100px] px-3 py-2.5 text-center font-semibold">Overall %</th>
                                        <th className="bg-primary/5 min-w-[115px] px-3 py-2.5 text-center font-semibold">Proposed Grade</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.map((row) => (
                                        <tr key={row.enrollment_id} className="border-t">
                                            <td className="bg-card sticky left-0 z-10 px-3 py-2.5">
                                                <div className="flex items-center gap-1.5 font-medium">
                                                    <span>{row.student_name}</span>
                                                    {(row.is_finalized || row.is_verified) && (
                                                        <Lock className="size-3 text-emerald-600" aria-label="Locked" />
                                                    )}
                                                </div>
                                                <div className="text-muted-foreground text-[11px]">{row.student_id}</div>
                                            </td>
                                            {posts.map((post) => {
                                                const cell = row.cells[String(post.id)];
                                                return (
                                                    <td key={post.id} className="px-3 py-2.5 text-center tabular-nums">
                                                        {!cell ? (
                                                            <span className="text-muted-foreground">—</span>
                                                        ) : cell.is_excused ? (
                                                            <Badge variant="outline" className="text-[10px]">
                                                                Excused
                                                            </Badge>
                                                        ) : cell.points !== null && cell.points !== undefined ? (
                                                            <span className="font-medium">
                                                                {cell.points}
                                                                {cell.is_late ? (
                                                                    <span className="ml-1 text-[10px] text-amber-600">(Late)</span>
                                                                ) : null}
                                                            </span>
                                                        ) : cell.is_missing ? (
                                                            <Badge variant="outline" className="border-destructive/40 text-destructive text-[10px]">
                                                                Missing
                                                            </Badge>
                                                        ) : cell.status === "submitted" ? (
                                                            <Badge variant="secondary" className="text-[10px]">
                                                                Turned in
                                                            </Badge>
                                                        ) : (
                                                            <span className="text-muted-foreground">—</span>
                                                        )}
                                                    </td>
                                                );
                                            })}
                                            {categories.map((cat) => {
                                                const avg = row.category_averages[cat.key];
                                                return (
                                                    <td key={cat.key} className="bg-muted/15 px-3 py-2.5 text-center font-mono text-xs tabular-nums">
                                                        {avg != null ? `${avg.toFixed(1)}%` : "—"}
                                                    </td>
                                                );
                                            })}
                                            <td className="bg-primary/5 px-3 py-2.5 text-center font-mono font-semibold tabular-nums">
                                                {row.transmuted_percentage != null
                                                    ? `${row.transmuted_percentage.toFixed(1)}%`
                                                    : row.overall_percentage != null
                                                      ? `${row.overall_percentage.toFixed(1)}%`
                                                      : "—"}
                                            </td>
                                            <td className="bg-primary/5 px-3 py-2.5 text-center font-mono font-semibold tabular-nums">
                                                {isSymbolic && row.proposed_symbol ? (
                                                    <Badge variant={row.proposed_outcome === "fail" ? "destructive" : "default"}>
                                                        {row.proposed_symbol}
                                                    </Badge>
                                                ) : !isSymbolic && row.proposed_grade != null ? (
                                                    <span
                                                        className={
                                                            row.proposed_outcome === "fail"
                                                                ? "text-destructive"
                                                                : "text-emerald-700 dark:text-emerald-400"
                                                        }
                                                    >
                                                        {formatPolicyGrade(row.proposed_grade, gradingPolicy)}
                                                    </span>
                                                ) : (
                                                    "—"
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </CardContent>
            </Card>
        </div>
    );
}
