import { AttentionQueue } from "@/components/dashboards/attention-queue";
import { KpiStrip } from "@/components/dashboards/kpi-strip";
import { QueueTable } from "@/components/dashboards/queue-table";
import { TrendCard } from "@/components/dashboards/trend-card";
import { DESK_RANGES, type DeskProps } from "@/components/dashboards/types";
import { Button } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import { Link, router, usePoll } from "@inertiajs/react";
import { ArrowUpRight, RefreshCw } from "lucide-react";
import { useRef, useState } from "react";

type DeskShellProps = Omit<DeskProps, "user" | "activity">;

const SHORTCUTS: Record<string, Array<{ label: string; href: string }>> = {
    executive: [{ label: "Departments", href: "/administrators/departments" }],
    registrar: [{ label: "Enrollment pipeline", href: "/administrators/enrollments" }],
    accounting: [
        { label: "Payments", href: "/administrators/finance/payments" },
        { label: "Finance", href: "/administrators/finance" },
    ],
    academic: [{ label: "Classes", href: "/administrators/classes" }],
    hr: [{ label: "Faculty directory", href: "/administrators/faculties" }],
    "student-affairs": [{ label: "Student records", href: "/administrators/students" }],
    "it-admin": [
        { label: "Audit logs", href: "/administrators/audit-logs" },
        { label: "Observability", href: "/administrators/system-management/observability" },
    ],
};

const LIVE_PROPS = ["kpis", "queues", "trends", "tables", "scope", "context", "generated_at"];

export function DeskShell({ desk, desks, context, scope, generated_at, kpis, queues, trends, tables }: DeskShellProps) {
    const [refreshing, setRefreshing] = useState(false);
    const [refreshFailed, setRefreshFailed] = useState(false);
    const [trendId, setTrendId] = useState(trends?.[0]?.id);
    const busy = useRef(false);
    const interval = desk.id === "it-admin" ? 30 : 60;
    const reloadOptions = () => ({
        only: LIVE_PROPS,
        onBefore: () => !busy.current,
        onStart: () => {
            busy.current = true;
            setRefreshing(true);
        },
        onSuccess: () => setRefreshFailed(false),
        onNetworkError: () => {
            setRefreshFailed(true);
            return false;
        },
        onHttpException: (response: { status: number }) => {
            if (response.status >= 500) {
                setRefreshFailed(true);
                return false;
            }
        },
        onFinish: () => {
            busy.current = false;
            setRefreshing(false);
        },
    });
    const { polling, start, stop } = usePoll(interval * 1000, reloadOptions, { mode: "rest" });

    const activeTrend = trends?.find((trend) => trend.id === trendId) ?? trends?.[0];
    const title = desk.title.endsWith("Desk") ? desk.title : desk.title + " Desk";
    const updated = generated_at ? new Date(generated_at) : null;
    const timeLabel =
        updated && Number.isFinite(updated.getTime())
            ? new Intl.DateTimeFormat(undefined, { month: "short", day: "numeric", hour: "numeric", minute: "2-digit" }).format(updated)
            : null;
    const priorities = [...queues].sort((a, b) => {
        const urgency = (severity: string) => (severity === "destructive" ? 2 : severity === "warning" ? 1 : 0);
        return Number(b.count > 0) - Number(a.count > 0) || urgency(b.severity) - urgency(a.severity) || b.count - a.count;
    });

    return (
        <div className="mx-auto flex max-w-[96rem] flex-col gap-6 px-1">
            <header className="border-border/70 bg-card flex flex-col gap-4 rounded-xl border p-4 sm:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-foreground text-2xl font-semibold tracking-tight sm:text-3xl">{title}</h1>
                        <p className="text-muted-foreground mt-1 text-sm">{desk.description}</p>
                        <p className="text-muted-foreground mt-2 text-xs">
                            {[context.school_name ?? "All campuses", scope?.name, context.period_label].filter(Boolean).join(" / ")}
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button variant="outline" size="sm" aria-pressed={polling} onClick={() => (polling ? stop() : start())}>
                            {polling ? `Live · ${interval}s` : "Auto-refresh off"}
                        </Button>
                        <Button variant="outline" size="sm" disabled={refreshing} onClick={() => router.reload(reloadOptions())}>
                            <RefreshCw className={cn("size-3.5", refreshing && "motion-safe:animate-spin")} />
                            Refresh
                        </Button>
                    </div>
                </div>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    {desks.length > 1 && (
                        <nav className="flex flex-wrap gap-1" aria-label="Dashboard desks">
                            {desks.map((option) => (
                                <Link
                                    key={option.id}
                                    href={option.url}
                                    aria-current={option.id === desk.id ? "page" : undefined}
                                    className={cn(
                                        "hover:bg-muted rounded-md px-3 py-1.5 text-sm",
                                        option.id === desk.id ? "bg-muted text-foreground font-semibold" : "text-muted-foreground",
                                    )}
                                >
                                    {option.title.replace(/ Desk$/, "")}
                                </Link>
                            ))}
                        </nav>
                    )}
                    <div aria-live="polite" className={cn("text-xs", refreshFailed ? "text-amber-700 dark:text-amber-300" : "text-muted-foreground")}>
                        {refreshing
                            ? "Refreshing…"
                            : refreshFailed
                              ? "Refresh failed. Showing the last available figures."
                              : timeLabel && `Updated ${timeLabel}`}
                    </div>
                </div>
            </header>

            <KpiStrip kpis={kpis} layout={desk.id === "executive" ? "divided" : "grid"} />

            <div className={cn("grid items-start gap-6", activeTrend && priorities.length > 0 && "xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]")}>
                {activeTrend && (
                    <div className="min-w-0 space-y-3">
                        <div className="flex flex-wrap items-end gap-3">
                            {trends && trends.length > 1 && (
                                <label className="text-muted-foreground flex flex-col gap-1 text-xs">
                                    Trend
                                    <select
                                        className="border-input bg-card text-foreground h-8 rounded-md border px-2 text-sm"
                                        value={activeTrend.id}
                                        onChange={(event) => setTrendId(event.target.value)}
                                    >
                                        {trends.map((trend) => (
                                            <option key={trend.id} value={trend.id}>
                                                {trend.title}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                            )}
                            <label className="text-muted-foreground flex flex-col gap-1 text-xs">
                                Date range
                                <select
                                    className="border-input bg-card text-foreground h-8 rounded-md border px-2 text-sm"
                                    value={context.range}
                                    onChange={(event) => {
                                        const url = new URL(window.location.href);
                                        url.searchParams.set("range", event.target.value);
                                        router.get(url.pathname + url.search, {}, { preserveScroll: true, preserveState: true });
                                    }}
                                >
                                    {DESK_RANGES.map((range) => (
                                        <option key={range.value} value={range.value}>
                                            {range.label}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        </div>
                        <TrendCard key={activeTrend.id} trend={activeTrend} />
                    </div>
                )}
                {priorities.length > 0 && (
                    <AttentionQueue
                        key={desk.id}
                        items={priorities}
                        title="Priority queues"
                        description="Open a queue to review the records behind its count."
                    />
                )}
            </div>

            {(SHORTCUTS[desk.id]?.length ?? 0) > 0 && (
                <nav aria-label="Desk shortcuts" className="flex flex-wrap gap-2">
                    {SHORTCUTS[desk.id].map(({ label, href }) => (
                        <Button key={href} variant="outline" size="sm" render={<Link href={href} />}>
                            {label}
                            <ArrowUpRight className="size-3.5" />
                        </Button>
                    ))}
                </nav>
            )}

            {tables && tables.length > 0 && (
                <div className={cn("grid gap-6", tables.length > 1 && "xl:grid-cols-2")}>
                    {tables.map((table) => (
                        <QueueTable key={table.id} table={table} />
                    ))}
                </div>
            )}
        </div>
    );
}
