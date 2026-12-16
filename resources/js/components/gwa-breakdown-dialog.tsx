import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { useGradingConfig } from "@/hooks/use-grading-config";
import { computeGwaBreakdown, gwaToneClass, type GradingConfig, type GwaBreakdown, type GwaItemLike } from "@/lib/gwa";
import { cn } from "@/lib/utils";
import { Ban, Calculator, CheckCircle2, Clock, Info, Settings2 } from "lucide-react";
import { useMemo, useState } from "react";

function formatNumber(value: number, maxDecimals = 2): string {
    return new Intl.NumberFormat("en-US", {
        minimumFractionDigits: 0,
        maximumFractionDigits: maxDecimals,
    }).format(value);
}

export function GwaBreakdownDialog({
    open,
    onOpenChange,
    title,
    subtitle,
    breakdown,
    config,
    isAdmin = false,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    subtitle?: string;
    breakdown: GwaBreakdown;
    config?: Partial<GradingConfig> | null;
    isAdmin?: boolean;
}) {
    const sharedConfig = useGradingConfig();
    const resolvedConfig = config ? { ...sharedConfig, ...config } : sharedConfig;
    const isUnweighted = breakdown.formula === "unweighted";
    const hasExcluded = breakdown.excludedPolicyRows.length > 0 || breakdown.excludedStatusRows.length > 0;
    const totalIncludedUnits = breakdown.includedRows.reduce((sum, row) => sum + row.units, 0);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="flex max-h-[88vh] flex-col gap-0 overflow-hidden p-0 sm:max-w-3xl">
                <DialogHeader className="border-b px-6 py-4">
                    <div className="flex flex-wrap items-start justify-between gap-3 pr-6">
                        <div className="space-y-1">
                            <DialogTitle className="flex items-center gap-2 text-base">
                                <Calculator className="text-primary h-4 w-4 shrink-0" />
                                <span>{title} — Calculation Breakdown</span>
                            </DialogTitle>
                            <DialogDescription className="text-xs">
                                {subtitle ??
                                    `Computed using ${breakdown.policyName}${breakdown.policyVersion ? ` (v${breakdown.policyVersion})` : ""}. Every subject below shows whether it was counted or excluded and why.`}
                            </DialogDescription>
                        </div>
                        {isAdmin && (
                            <a
                                href="/administrators/system-management/grading"
                                className="text-primary hover:bg-primary/10 inline-flex items-center gap-1.5 rounded-md border px-2.5 py-1.5 text-xs font-medium transition-colors"
                            >
                                <Settings2 className="h-3.5 w-3.5" />
                                Configure Grading Policy
                            </a>
                        )}
                    </div>
                </DialogHeader>

                <div className="flex-1 space-y-5 overflow-y-auto px-6 py-4">
                    {/* 1. Live Calculation Equation */}
                    <div className="bg-muted/35 rounded-xl border p-4">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div className="space-y-1">
                                <p className="text-muted-foreground text-[11px] font-semibold tracking-wider uppercase">
                                    {breakdown.formulaLabel}
                                </p>
                                <p className="font-mono text-xs text-slate-600 dark:text-slate-300">{breakdown.formulaExpression}</p>
                            </div>
                            <div className="text-right">
                                <p className="text-muted-foreground text-[11px] font-semibold tracking-wider uppercase">Computed GWA</p>
                                <p
                                    className={cn(
                                        "font-mono text-2xl font-bold tabular-nums",
                                        gwaToneClass(breakdown.result, resolvedConfig),
                                    )}
                                >
                                    {breakdown.formattedGwa}
                                </p>
                            </div>
                        </div>

                        <div className="bg-background mt-3 rounded-lg border px-3.5 py-2.5 font-mono text-xs">
                            {breakdown.rawGwa !== null ? (
                                <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                    <span className="font-semibold text-slate-900 dark:text-slate-100">
                                        {formatNumber(breakdown.weightedSum, 4)}
                                    </span>
                                    <span className="text-muted-foreground">÷</span>
                                    <span className="font-semibold text-slate-900 dark:text-slate-100">{breakdown.divisorLabel}</span>
                                    <span className="text-muted-foreground">=</span>
                                    <span className="text-muted-foreground">{breakdown.rawGwa.toFixed(4)}</span>
                                    <span className="text-muted-foreground">→</span>
                                    <span className={cn("font-bold", gwaToneClass(breakdown.result, resolvedConfig))}>
                                        {breakdown.formattedGwa}
                                    </span>
                                    <span className="text-muted-foreground font-sans text-[11px]">
                                        ({resolvedConfig.decimal_places} decimal{resolvedConfig.decimal_places === 1 ? "" : "s"})
                                    </span>
                                </div>
                            ) : (
                                <span className="text-muted-foreground font-sans">
                                    No GWA-eligible subjects have a recorded numeric grade in this scope yet.
                                </span>
                            )}
                        </div>

                        {breakdown.excludedKeywords.length > 0 && (
                            <div className="mt-3 flex items-start gap-2 rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-xs text-amber-900 dark:text-amber-200">
                                <Info className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                <p>
                                    Subjects matching{" "}
                                    <strong>{breakdown.excludedKeywords.map((kw) => `"${kw}"`).join(", ")}</strong> are excluded by your school&apos;s{" "}
                                    <strong>Grading Policy</strong> configuration (this is configurable, not hardcoded).
                                    {isAdmin && (
                                        <>
                                            {" "}
                                            You can add or remove excluded keywords anytime in{" "}
                                            <a
                                                href="/administrators/system-management/grading"
                                                className="font-semibold underline underline-offset-2"
                                            >
                                                System Management → Grading Policy
                                            </a>
                                            .
                                        </>
                                    )}
                                </p>
                            </div>
                        )}
                    </div>

                    {/* 2. Included Subjects Table */}
                    <div className="space-y-2">
                        <div className="flex items-center justify-between">
                            <h4 className="flex items-center gap-1.5 text-sm font-semibold">
                                <CheckCircle2 className="h-4 w-4 text-emerald-600 dark:text-emerald-400" />
                                Included in GWA ({breakdown.includedRows.length})
                            </h4>
                            <span className="text-muted-foreground text-xs">
                                {totalIncludedUnits} unit{totalIncludedUnits === 1 ? "" : "s"} counted
                            </span>
                        </div>

                        {breakdown.includedRows.length > 0 ? (
                            <div className="overflow-x-auto rounded-lg border">
                                <Table>
                                    <TableHeader className="bg-muted/40">
                                        <TableRow>
                                            <TableHead className="w-[105px]">Code</TableHead>
                                            <TableHead>Subject</TableHead>
                                            <TableHead className="w-[70px] text-right">Units</TableHead>
                                            <TableHead className="w-[120px] text-right">Grade Used</TableHead>
                                            <TableHead className="w-[130px] text-right">
                                                {isUnweighted ? "Points" : "Grade × Units"}
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {breakdown.includedRows.map((row) => (
                                            <TableRow key={row.key}>
                                                <TableCell className="font-mono text-xs font-medium">{row.code}</TableCell>
                                                <TableCell className="text-xs">
                                                    <div className="font-medium">{row.title}</div>
                                                    {row.scoreNote && (
                                                        <div className="text-muted-foreground text-[11px]">{row.scoreNote}</div>
                                                    )}
                                                </TableCell>
                                                <TableCell className="text-right font-mono text-xs tabular-nums">{row.units}</TableCell>
                                                <TableCell className="text-right font-mono text-xs font-semibold tabular-nums">
                                                    {row.effectiveScore !== null ? formatNumber(row.effectiveScore, 2) : "—"}
                                                    {row.rawGrade &&
                                                        row.effectiveScore !== null &&
                                                        row.rawGrade !== String(row.effectiveScore) && (
                                                            <span className="text-muted-foreground ml-1 font-normal">({row.rawGrade})</span>
                                                        )}
                                                </TableCell>
                                                <TableCell className="text-right font-mono text-xs font-semibold tabular-nums">
                                                    {row.contribution !== null ? formatNumber(row.contribution, 2) : "—"}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                    <TableFooter>
                                        <TableRow>
                                            <TableCell colSpan={2} className="text-xs font-semibold">
                                                Total counted ({breakdown.includedRows.length} subject
                                                {breakdown.includedRows.length === 1 ? "" : "s"})
                                            </TableCell>
                                            <TableCell className="text-right font-mono text-xs font-bold tabular-nums">
                                                {formatNumber(totalIncludedUnits, 2)}
                                            </TableCell>
                                            <TableCell className="text-muted-foreground text-right text-[11px]">
                                                ÷ {breakdown.divisorLabel}
                                            </TableCell>
                                            <TableCell className="text-right font-mono text-xs font-bold tabular-nums">
                                                {formatNumber(breakdown.weightedSum, 2)}
                                            </TableCell>
                                        </TableRow>
                                    </TableFooter>
                                </Table>
                            </div>
                        ) : (
                            <p className="text-muted-foreground rounded-lg border border-dashed px-4 py-3 text-xs">
                                No subjects have contributed to this GWA yet.
                            </p>
                        )}
                    </div>

                    {/* 3. Excluded Subjects (Policy Exemptions & Grade Statuses) */}
                    {hasExcluded && (
                        <div className="space-y-2">
                            <h4 className="flex items-center gap-1.5 text-sm font-semibold">
                                <Ban className="h-4 w-4 text-amber-600 dark:text-amber-400" />
                                Excluded from GWA ({breakdown.excludedPolicyRows.length + breakdown.excludedStatusRows.length})
                            </h4>
                            <div className="divide-y rounded-lg border">
                                {[...breakdown.excludedPolicyRows, ...breakdown.excludedStatusRows].map((row) => (
                                    <div key={row.key} className="flex flex-wrap items-start justify-between gap-2 px-3.5 py-2.5 text-xs">
                                        <div className="min-w-0 flex-1 space-y-0.5">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="font-mono font-semibold">{row.code}</span>
                                                <span className="font-medium">{row.title}</span>
                                                <span className="text-muted-foreground">({row.units}u)</span>
                                                {row.rawGrade && (
                                                    <span className="text-muted-foreground font-mono">Grade: {row.rawGrade}</span>
                                                )}
                                            </div>
                                            <p className="text-muted-foreground text-[11px]">{row.reason}</p>
                                        </div>
                                        <Badge
                                            variant="outline"
                                            className={cn(
                                                "shrink-0 text-[11px]",
                                                row.category === "excluded_policy"
                                                    ? "border-amber-500/40 bg-amber-500/10 text-amber-800 dark:text-amber-300"
                                                    : "text-muted-foreground",
                                            )}
                                        >
                                            {row.badgeLabel}
                                        </Badge>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* 4. Pending / Ungraded Subjects */}
                    {breakdown.pendingRows.length > 0 && (
                        <details className="rounded-lg border px-3.5 py-2.5 text-xs">
                            <summary className="flex cursor-pointer items-center gap-1.5 font-semibold">
                                <Clock className="text-muted-foreground h-3.5 w-3.5" />
                                Not yet graded / pending ({breakdown.pendingRows.length})
                            </summary>
                            <div className="mt-2.5 divide-y border-t pt-2">
                                {breakdown.pendingRows.map((row) => (
                                    <div key={row.key} className="flex items-center justify-between gap-2 py-1.5">
                                        <div className="min-w-0">
                                            <span className="font-mono font-medium">{row.code}</span>
                                            <span className="text-muted-foreground ml-2">{row.title}</span>
                                            <span className="text-muted-foreground ml-1.5">({row.units}u)</span>
                                        </div>
                                        <span className="text-muted-foreground shrink-0 text-[11px]">{row.badgeLabel}</span>
                                    </div>
                                ))}
                            </div>
                        </details>
                    )}

                    {/* 5. Active Policy Rules Reference */}
                    <div className="space-y-2">
                        <h4 className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                            Active School Grading Policy Rules
                        </h4>
                        <div className="grid gap-2 sm:grid-cols-2">
                            {breakdown.activeRules.map((rule) => (
                                <div key={rule.label} className="bg-muted/25 rounded-lg border px-3 py-2 text-xs">
                                    <p className="text-muted-foreground text-[11px]">{rule.label}</p>
                                    <p
                                        className={cn(
                                            "mt-0.5 font-medium",
                                            rule.tone === "amber" && "text-amber-800 dark:text-amber-300",
                                        )}
                                    >
                                        {rule.value}
                                    </p>
                                </div>
                            ))}
                        </div>
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}

export function GwaBreakdownButton({
    title,
    subtitle,
    items,
    config,
    isAdmin = false,
    compact = false,
    label,
    className,
}: {
    title: string;
    subtitle?: string;
    items: GwaItemLike[];
    config?: Partial<GradingConfig> | null;
    isAdmin?: boolean;
    compact?: boolean;
    label?: string;
    className?: string;
}) {
    const sharedConfig = useGradingConfig();
    const resolvedConfig = config ? { ...sharedConfig, ...config } : sharedConfig;
    const [open, setOpen] = useState(false);

    const breakdown = useMemo(
        () => (open ? computeGwaBreakdown(items, { config: resolvedConfig }) : null),
        [open, items, resolvedConfig],
    );

    return (
        <>
            <Button
                type="button"
                variant="ghost"
                size="sm"
                onClick={(event) => {
                    event.stopPropagation();
                    setOpen(true);
                }}
                className={cn(
                    compact ? "h-6 gap-1 px-2 text-[11px]" : "h-7 gap-1.5 px-2.5 text-xs",
                    "text-primary hover:bg-primary/10 hover:text-primary",
                    className,
                )}
            >
                <Calculator className={compact ? "h-3 w-3" : "h-3.5 w-3.5"} />
                <span>{label ?? (compact ? "Breakdown" : "How it's calculated")}</span>
            </Button>

            {open && breakdown && (
                <GwaBreakdownDialog
                    open={open}
                    onOpenChange={setOpen}
                    title={title}
                    subtitle={subtitle}
                    breakdown={breakdown}
                    config={resolvedConfig}
                    isAdmin={isAdmin}
                />
            )}
        </>
    );
}
