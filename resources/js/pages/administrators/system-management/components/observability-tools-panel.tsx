import {
    resetObservabilityTools,
    testObservabilityTool,
    toggleTrailRecording,
    updateObservabilityTools,
} from "@/actions/App/Http/Controllers/AdministratorSystemManagementController";
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from "@/components/ui/accordion";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from "@/components/ui/alert-dialog";
import { Badge } from "@/components/ui/badge";
import { Button, buttonVariants } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Separator } from "@/components/ui/separator";
import { Switch } from "@/components/ui/switch";
import { cn } from "@/lib/utils";
import { Link, router, useForm } from "@inertiajs/react";
import axios from "axios";
import {
    Activity,
    AlertTriangle,
    BarChart3,
    Beaker,
    Bell,
    CheckCircle2,
    Clock,
    Cloud,
    ExternalLink,
    Gauge,
    Info,
    Layers,
    Loader2,
    PackageCheck,
    PackageX,
    Pause,
    Play,
    Plug,
    RefreshCw,
    RotateCcw,
    Save,
    SlidersHorizontal,
    Sparkles,
    Trash2,
    Undo2,
    Wifi,
    WifiOff,
    XCircle,
} from "lucide-react";
import { useEffect, useId, useMemo, useState } from "react";
import { toast } from "sonner";

import type {
    LaraowlToolConfig,
    LaralyzeAlertsConfig,
    LaralyzeRecordersConfig,
    LaralyzeToolConfig,
    NightwatchToolConfig,
    ObservabilityToolMeta,
    ObservabilityToolsPayload,
    PulseToolConfig,
    SimpleStatsToolConfig,
    SystemManagementPageProps,
    TelescopeToolConfig,
    TrailToolConfig,
} from "../types";

interface ObservabilityToolsFormData {
    tools: {
        laralyze: LaralyzeToolConfig;
        pulse: PulseToolConfig;
        trail: TrailToolConfig;
        telescope: TelescopeToolConfig;
        nightwatch: NightwatchToolConfig;
        laraowl: LaraowlToolConfig;
        simplestats: SimpleStatsToolConfig;
    };
}

type ProbeableToolKey = "nightwatch" | "laraowl" | "simplestats";

interface ProbeResult {
    ok: boolean;
    message: string;
}

const DEFAULT_LARALYZE_RECORDERS: LaralyzeRecordersConfig = {
    requests: true,
    queries: true,
    database: true,
    exceptions: true,
    jobs: true,
    scheduled_tasks: true,
    commands: true,
    cache: true,
    outgoing_requests: true,
    mail: true,
    notifications: true,
    logs: true,
    users: true,
    servers: true,
    visits: true,
};

const DEFAULT_LARALYZE_ALERTS: LaralyzeAlertsConfig = {
    mail: "",
    has_slack_webhook: false,
    slack_webhook_masked: "",
    slack_webhook: "",
    clear_slack_webhook: false,
    has_discord_webhook: false,
    discord_webhook_masked: "",
    discord_webhook: "",
    clear_discord_webhook: false,
    every: 60,
    rules_exceptions: true,
    rules_error_rate: 5,
    rules_failed_jobs: 10,
};

const LARALYZE_RECORDER_SPECS: Array<{
    key: keyof LaralyzeRecordersConfig;
    label: string;
    hint: string;
    highVolume?: boolean;
}> = [
    { key: "requests", label: "HTTP Requests", hint: "Route throughput, status codes, and latency percentiles." },
    { key: "queries", label: "SQL Queries", hint: "Slow query timings, counts, and N+1 detection.", highVolume: true },
    { key: "database", label: "Database Health", hint: "Connection pools, long-running transactions, and table sizes." },
    { key: "exceptions", label: "Exceptions", hint: "Grouped unhandled exceptions and occurrences." },
    { key: "jobs", label: "Queue Jobs", hint: "Queued job throughput, retries, and failures." },
    { key: "scheduled_tasks", label: "Scheduled Tasks", hint: "Cron runs, durations, and failed ticks." },
    { key: "commands", label: "Artisan Commands", hint: "CLI command invocations and exit codes." },
    { key: "cache", label: "Cache Events", hint: "Cache hit/miss ratios by normalized key group.", highVolume: true },
    { key: "outgoing_requests", label: "Outgoing HTTP", hint: "External API latency and error rates." },
    { key: "mail", label: "Outgoing Mail", hint: "Mail delivery volume and send timings." },
    { key: "notifications", label: "Notifications", hint: "Channel dispatch counts and failures." },
    { key: "logs", label: "Application Logs", hint: "Structured log level counts and searchable entries." },
    { key: "users", label: "Active Users", hint: "Per-user request counts and slow request attribution." },
    { key: "servers", label: "Server Metrics", hint: "CPU, memory, and disk usage via scheduler." },
    { key: "visits", label: "Page Visits", hint: "Pageviews, audience, and bot traffic breakdown.", highVolume: true },
];

function ToggleRow({
    label,
    description,
    checked,
    disabled,
    badge,
    onCheckedChange,
}: {
    label: string;
    description: string;
    checked: boolean;
    disabled?: boolean;
    badge?: string;
    onCheckedChange: (checked: boolean) => void;
}) {
    const id = useId();
    const labelId = `${id}-label`;
    const descriptionId = `${id}-description`;

    return (
        <div className="bg-background flex min-h-11 items-center justify-between gap-3 rounded-lg border px-3 py-2.5">
            <div className="min-w-0 space-y-0.5">
                <div className="flex flex-wrap items-center gap-1.5">
                    <p id={labelId} className="text-sm font-medium">
                        {label}
                    </p>
                    {badge && (
                        <Badge variant="outline" className="h-4 px-1.5 text-[10px] font-normal">
                            {badge}
                        </Badge>
                    )}
                </div>
                <p id={descriptionId} className="text-muted-foreground text-xs">
                    {description}
                </p>
            </div>
            <Switch
                checked={checked}
                disabled={disabled}
                aria-labelledby={labelId}
                aria-describedby={descriptionId}
                onCheckedChange={onCheckedChange}
            />
        </div>
    );
}

function RateInput({
    id,
    label,
    description,
    value,
    disabled,
    onChange,
}: {
    id: string;
    label: string;
    description: string;
    value: number;
    disabled?: boolean;
    onChange: (value: number) => void;
}) {
    return (
        <div className="space-y-2">
            <Label htmlFor={id} className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                {label}
            </Label>
            <Input
                id={id}
                type="number"
                min={0}
                max={1}
                step={0.05}
                value={value}
                disabled={disabled}
                onChange={(event) => {
                    const parsed = Number(event.target.value);
                    onChange(Number.isFinite(parsed) ? Math.min(1, Math.max(0, parsed)) : 0);
                }}
                className="bg-background tabular-nums"
            />
            <p className="text-muted-foreground text-[11px] leading-tight">{description}</p>
        </div>
    );
}

function IntInput({
    id,
    label,
    description,
    value,
    min,
    max,
    step = 1,
    disabled,
    error,
    onChange,
}: {
    id: string;
    label: string;
    description: string;
    value: number;
    min: number;
    max: number;
    step?: number;
    disabled?: boolean;
    error?: string;
    onChange: (value: number) => void;
}) {
    return (
        <div className="space-y-2">
            <Label htmlFor={id} className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                {label}
            </Label>
            <Input
                id={id}
                type="number"
                min={min}
                max={max}
                step={step}
                value={value}
                disabled={disabled}
                onChange={(event) => {
                    const parsed = Number.parseInt(event.target.value, 10);
                    onChange(Number.isFinite(parsed) ? Math.min(max, Math.max(min, parsed)) : min);
                }}
                className="bg-background tabular-nums"
            />
            {error && <p className="text-destructive text-xs">{error}</p>}
            <p className="text-muted-foreground text-[11px] leading-tight">{description}</p>
        </div>
    );
}

function TokenField({
    id,
    label,
    placeholder,
    value,
    hasToken,
    tokenMasked,
    clearToken,
    error,
    disabled,
    savedLabel = "Saved",
    onChangeValue,
    onToggleClear,
}: {
    id: string;
    label: string;
    placeholder: string;
    value: string;
    hasToken: boolean;
    tokenMasked: string;
    clearToken: boolean;
    error?: string;
    disabled?: boolean;
    savedLabel?: string;
    onChangeValue: (val: string) => void;
    onToggleClear: (clear: boolean) => void;
}) {
    return (
        <div className="space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Label htmlFor={id} className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                    {label}
                </Label>
                {hasToken && !clearToken && (
                    <span className="text-muted-foreground font-mono text-[11px]">
                        {savedLabel}: {tokenMasked}
                    </span>
                )}
                {clearToken && <span className="text-destructive text-[11px] font-medium">Will be cleared on save</span>}
            </div>
            <div className="flex gap-2">
                <Input
                    id={id}
                    type="password"
                    autoComplete="new-password"
                    value={value}
                    disabled={disabled || clearToken}
                    onChange={(event) => onChangeValue(event.target.value)}
                    className="bg-background font-mono text-xs"
                    placeholder={hasToken && !clearToken ? "Leave blank to keep existing secret" : placeholder}
                />
                {hasToken && (
                    <Button
                        type="button"
                        variant={clearToken ? "secondary" : "outline"}
                        size="sm"
                        disabled={disabled}
                        onClick={() => onToggleClear(!clearToken)}
                        className="shrink-0 active:scale-[0.96] transition-transform"
                    >
                        <Trash2 className="mr-1.5 size-3.5" />
                        {clearToken ? "Keep" : "Clear"}
                    </Button>
                )}
            </div>
            {error && <p className="text-destructive text-xs">{error}</p>}
        </div>
    );
}

function DashboardLinkButton({
    meta,
    savedEnabled,
    pendingChange,
    label = "Open Dashboard",
}: {
    meta?: ObservabilityToolMeta;
    savedEnabled: boolean;
    pendingChange?: boolean;
    label?: string;
}) {
    if (!meta?.installed || !meta.dashboard_url || !meta.can_access_dashboard) {
        return null;
    }

    if (!savedEnabled) {
        return (
            <Button
                type="button"
                variant="outline"
                size="sm"
                disabled
                title={pendingChange ? "Save your changes first to activate this dashboard" : "Enable and save to access dashboard"}
            >
                {label}
                <ExternalLink className="ml-1.5 size-3.5" />
            </Button>
        );
    }

    return (
        <a
            href={meta.dashboard_url}
            target="_blank"
            rel="noreferrer"
            className={cn(buttonVariants({ variant: "outline", size: "sm" }), "active:scale-[0.96] transition-transform")}
        >
            {label}
            <ExternalLink className="ml-1.5 size-3.5" />
        </a>
    );
}

function DiagnosticPill({
    ok,
    label,
    neutral = false,
}: {
    ok?: boolean | null;
    label: string;
    neutral?: boolean;
}) {
    const toneClass = neutral
        ? "border-border/60 bg-muted/40 text-muted-foreground"
        : ok
          ? "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300"
          : "border-amber-500/30 bg-amber-500/10 text-amber-800 dark:text-amber-300";

    return (
        <span className={cn("inline-flex items-center gap-1.5 rounded-md border px-2 py-0.5 text-[11px] font-medium tabular-nums", toneClass)}>
            {!neutral && (
                <span className={cn("size-1.5 rounded-full", ok ? "bg-emerald-500" : "bg-amber-500")} aria-hidden="true" />
            )}
            {label}
        </span>
    );
}

function ProbeFeedback({ result }: { result?: ProbeResult | null }) {
    if (!result) {
        return null;
    }

    return (
        <div
            role="status"
            className={cn(
                "flex items-start gap-2 rounded-lg border px-3 py-2 text-xs",
                result.ok
                    ? "border-emerald-500/30 bg-emerald-500/5 text-emerald-800 dark:text-emerald-200"
                    : "border-destructive/30 bg-destructive/5 text-destructive",
            )}
        >
            {result.ok ? <CheckCircle2 className="mt-0.5 size-3.5 shrink-0" /> : <XCircle className="mt-0.5 size-3.5 shrink-0" />}
            <span>{result.message}</span>
        </div>
    );
}

const defaultTools = (payload?: ObservabilityToolsPayload): ObservabilityToolsFormData => ({
    tools: {
        laralyze: {
            enabled: payload?.tools.laralyze?.enabled ?? false,
            retention: payload?.tools.laralyze?.retention ?? 30,
            requests_sample_rate: payload?.tools.laralyze?.requests_sample_rate ?? 1,
            slow_request_threshold: payload?.tools.laralyze?.slow_request_threshold ?? 1000,
            traces_enabled: payload?.tools.laralyze?.traces_enabled ?? true,
            traces_sample_rate: payload?.tools.laralyze?.traces_sample_rate ?? 0.1,
            ai_recorder_enabled: payload?.tools.laralyze?.ai_recorder_enabled ?? true,
            assistant_enabled: payload?.tools.laralyze?.assistant_enabled ?? false,
            recorders: {
                ...DEFAULT_LARALYZE_RECORDERS,
                ...(payload?.tools.laralyze?.recorders ?? {}),
            },
            alerts: {
                ...DEFAULT_LARALYZE_ALERTS,
                ...(payload?.tools.laralyze?.alerts ?? {}),
            },
        },
        pulse: payload?.tools.pulse ?? {
            enabled: false,
            user_requests_sample_rate: 0.1,
            slow_requests_sample_rate: 0.1,
            slow_queries_sample_rate: 0.1,
            cache_interactions_sample_rate: 0.05,
        },
        trail: payload?.tools.trail ?? {
            enabled: true,
            dashboard_enabled: true,
            sampling: 1,
            retention: 14,
            capture_enabled: true,
            capture_system_prompt: true,
        },
        telescope: payload?.tools.telescope ?? {
            enabled: false,
        },
        nightwatch: payload?.tools.nightwatch ?? {
            enabled: false,
            has_token: false,
            token_masked: "",
            token: "",
            clear_token: false,
            requests_sample_rate: 0,
            commands_sample_rate: 0,
            exceptions_sample_rate: 0,
            scheduled_tasks_sample_rate: 0,
            capture_request_payload: false,
            capture_exception_source_code: true,
            ingest_uri: "127.0.0.1:2407",
        },
        laraowl: payload?.tools.laraowl ?? {
            enabled: false,
            server_url: "https://laraowl.test",
            has_token: false,
            token_masked: "",
            token: "",
            clear_token: false,
            requests_sample_rate: 1,
            commands_sample_rate: 1,
            exceptions_sample_rate: 1,
            tasks_sample_rate: 1,
            capture_payload: false,
        },
        simplestats: payload?.tools.simplestats ?? {
            enabled: false,
            api_url: "https://simplestats.io/api/v1/",
            has_token: false,
            token_masked: "",
            api_token: "",
            clear_token: false,
            beacon_enabled: false,
            log_errors: false,
        },
    },
});

export function ObservabilityToolsPanel({
    observabilityTools,
    canUpdate,
}: {
    observabilityTools?: ObservabilityToolsPayload;
    canUpdate: boolean;
}) {
    const meta = observabilityTools?.meta;
    const diagnostics = observabilityTools?.diagnostics;
    const savedState = useMemo(() => defaultTools(observabilityTools), [observabilityTools]);
    const savedTools = savedState.tools;

    const form = useForm<ObservabilityToolsFormData>(savedState);
    const tools = form.data.tools;
    const errors = form.errors as Record<string, string | undefined>;

    const [refreshingDiagnostics, setRefreshingDiagnostics] = useState(false);
    const [resetting, setResetting] = useState(false);
    const [togglingTrail, setTogglingTrail] = useState(false);
    const [trailPausedOverride, setTrailPausedOverride] = useState<boolean | null>(null);
    const [trailCacheWarning, setTrailCacheWarning] = useState<string | null>(null);
    const [testingTool, setTestingTool] = useState<ProbeableToolKey | null>(null);
    const [probeResults, setProbeResults] = useState<Partial<Record<ProbeableToolKey, ProbeResult>>>({});

    const controlsDisabled = !canUpdate || form.processing || resetting;

    // Re-sync form defaults when server props refresh externally, without clobbering an active draft.
    const savedSignature = JSON.stringify(savedState);
    useEffect(() => {
        if (!form.isDirty && !form.processing) {
            form.setData(savedState);
            form.setDefaults(savedState);
        }
    }, [savedSignature]);

    // Retire temporary local Trail pause feedback whenever fresh diagnostics arrive from the server.
    useEffect(() => {
        setTrailPausedOverride(null);
        setTrailCacheWarning(null);
    }, [diagnostics]);

    const trailPaused = trailPausedOverride ?? Boolean(diagnostics?.trail.paused);
    const effectiveTrailCacheWarning = trailCacheWarning ?? diagnostics?.trail.local_cache_warning ?? null;

    const setTool = <K extends keyof ObservabilityToolsFormData["tools"]>(
        key: K,
        patch: Partial<ObservabilityToolsFormData["tools"][K]>,
    ) => {
        form.setData((prev) => ({
            ...prev,
            tools: {
                ...prev.tools,
                [key]: { ...prev.tools[key], ...patch },
            },
        }));
    };

    const setLaralyzeRecorder = (recorderKey: keyof LaralyzeRecordersConfig, enabled: boolean) => {
        form.setData((prev) => ({
            ...prev,
            tools: {
                ...prev.tools,
                laralyze: {
                    ...prev.tools.laralyze,
                    recorders: {
                        ...prev.tools.laralyze.recorders,
                        [recorderKey]: enabled,
                    },
                },
            },
        }));
    };

    const setLaralyzeAlerts = (patch: Partial<LaralyzeAlertsConfig>) => {
        form.setData((prev) => ({
            ...prev,
            tools: {
                ...prev.tools,
                laralyze: {
                    ...prev.tools.laralyze,
                    alerts: {
                        ...prev.tools.laralyze.alerts,
                        ...patch,
                    },
                },
            },
        }));
    };

    const saveTools = () => {
        form.put(updateObservabilityTools.url(), {
            preserveScroll: true,
            onSuccess: (page) => {
                const nextSaved = defaultTools((page.props as Partial<SystemManagementPageProps>).observability_tools);
                form.setDefaults(nextSaved);
                form.setData(nextSaved);
                toast.success("Observability tools configuration updated successfully.");
            },
            onError: (validationErrors) => {
                const errorMap = validationErrors as Record<string, string | undefined>;
                toast.error(errorMap.observability_tools ?? "Please review the highlighted observability configuration errors.");
            },
        });
    };

    const discardChanges = () => {
        form.setDefaults(savedState);
        form.setData(savedState);
        form.clearErrors();
        toast.info("Unsaved observability changes discarded.");
    };

    const refreshDiagnostics = () => {
        router.reload({
            only: ["observability_tools"],
            onStart: () => setRefreshingDiagnostics(true),
            onSuccess: () => {
                setTrailPausedOverride(null);
                setTrailCacheWarning(null);
            },
            onFinish: () => setRefreshingDiagnostics(false),
        });
    };

    const handleResetToDefaults = () => {
        router.delete(resetObservabilityTools.url(), {
            preserveScroll: true,
            onStart: () => setResetting(true),
            onFinish: () => setResetting(false),
            onSuccess: (page) => {
                const nextSaved = defaultTools((page.props as Partial<SystemManagementPageProps>).observability_tools);
                form.setDefaults(nextSaved);
                form.setData(nextSaved);
                form.clearErrors();
                setProbeResults({});
                toast.success("Observability tools reset to deployment (.env) defaults.");
            },
            onError: (validationErrors) => {
                const errorMap = validationErrors as Record<string, string | undefined>;
                toast.error(errorMap.observability_tools ?? "Failed to reset observability tools.");
            },
        });
    };

    const handleToggleTrailPause = async () => {
        const action = trailPaused ? "resume" : "pause";
        setTogglingTrail(true);
        try {
            const response = await axios.post(toggleTrailRecording.url(), { action });
            setTrailPausedOverride(Boolean(response.data.paused));
            setTrailCacheWarning(response.data.warning ?? null);
            toast.success(response.data.message ?? (action === "pause" ? "Trail paused." : "Trail resumed."));
            router.reload({ only: ["observability_tools"] });
        } catch (error) {
            if (axios.isAxiosError(error)) {
                toast.error(error.response?.data?.message ?? "Failed to update Trail recording state.");
            } else {
                toast.error("Failed to update Trail recording state.");
            }
        } finally {
            setTogglingTrail(false);
        }
    };

    const handleTestConnection = async (tool: ProbeableToolKey) => {
        setTestingTool(tool);
        const candidate =
            tool === "nightwatch"
                ? {
                      token: tools.nightwatch.token,
                      clear_token: tools.nightwatch.clear_token,
                      ingest_uri: tools.nightwatch.ingest_uri,
                  }
                : tool === "laraowl"
                  ? {
                        token: tools.laraowl.token,
                        clear_token: tools.laraowl.clear_token,
                        server_url: tools.laraowl.server_url,
                    }
                  : {
                        api_token: tools.simplestats.api_token,
                        clear_token: tools.simplestats.clear_token,
                        api_url: tools.simplestats.api_url,
                    };

        try {
            const response = await axios.post(testObservabilityTool.url(), { tool, candidate });
            const message = response.data.message ?? "Connection succeeded.";
            setProbeResults((prev) => ({ ...prev, [tool]: { ok: true, message } }));
            toast.success(message);
        } catch (error) {
            const message = axios.isAxiosError(error)
                ? (error.response?.data?.message ?? "Connection test failed.")
                : "Connection test failed.";
            setProbeResults((prev) => ({ ...prev, [tool]: { ok: false, message } }));
            toast.error(message);
        } finally {
            setTestingTool(null);
        }
    };

    // Saved counts drive live status; draft counts drive overlap warnings.
    const savedEnabledCount = [
        savedTools.laralyze.enabled,
        savedTools.pulse.enabled,
        savedTools.trail.enabled,
        meta?.telescope?.installed ? savedTools.telescope.enabled : false,
        savedTools.nightwatch.enabled,
        savedTools.laraowl.enabled,
        savedTools.simplestats.enabled,
    ].filter(Boolean).length;

    const overlappingApmNames = [
        tools.laralyze.enabled ? "Laralyze" : null,
        tools.pulse.enabled ? "Laravel Pulse" : null,
        tools.nightwatch.enabled ? "Laravel Nightwatch" : null,
        tools.laraowl.enabled ? "LaraOwl" : null,
        meta?.telescope?.installed && tools.telescope.enabled ? "Laravel Telescope" : null,
    ].filter((name): name is string => name !== null);

    const hasAiTracerOverlap = tools.trail.enabled && tools.laralyze.enabled && tools.laralyze.ai_recorder_enabled;
    const telescopeInProduction =
        diagnostics?.runtime.app_env === "production" && Boolean(meta?.telescope?.installed) && tools.telescope.enabled;

    const enabledLaralyzeRecorderCount = Object.values(tools.laralyze.recorders).filter(Boolean).length;
    const configuredLaralyzeAlertChannels = [
        tools.laralyze.alerts.mail.trim() !== "",
        (tools.laralyze.alerts.has_slack_webhook && !tools.laralyze.alerts.clear_slack_webhook) ||
            tools.laralyze.alerts.slack_webhook.trim() !== "",
        (tools.laralyze.alerts.has_discord_webhook && !tools.laralyze.alerts.clear_discord_webhook) ||
            tools.laralyze.alerts.discord_webhook.trim() !== "",
    ].filter(Boolean).length;

    const laralyzePendingToggle = tools.laralyze.enabled !== savedTools.laralyze.enabled;
    const pulsePendingToggle = tools.pulse.enabled !== savedTools.pulse.enabled;
    const trailPendingToggle =
        tools.trail.enabled !== savedTools.trail.enabled || tools.trail.dashboard_enabled !== savedTools.trail.dashboard_enabled;
    const telescopePendingToggle = tools.telescope.enabled !== savedTools.telescope.enabled;

    // Quick Dashboard Access always reflects LIVE SAVED state so links never 404 before saving.
    const quickLaunchers = [
        {
            key: "laralyze",
            label: "Laralyze",
            subtitle: "Requests, SQL, AI & traces",
            icon: BarChart3,
            enabled: savedTools.laralyze.enabled,
            pending: laralyzePendingToggle,
            href: meta?.laralyze?.dashboard_url,
            accessible: Boolean(meta?.laralyze?.can_access_dashboard && savedTools.laralyze.enabled),
            external: true,
        },
        {
            key: "pulse",
            label: "Laravel Pulse",
            subtitle: "Live metrics & queues",
            icon: Activity,
            enabled: savedTools.pulse.enabled,
            pending: pulsePendingToggle,
            href: meta?.pulse?.dashboard_url,
            accessible: Boolean(meta?.pulse?.can_access_dashboard && savedTools.pulse.enabled),
            external: true,
        },
        {
            key: "trail",
            label: "Trail",
            subtitle: trailPaused ? "AI agent traces (paused)" : "AI agent traces & costs",
            icon: Sparkles,
            enabled: savedTools.trail.enabled && savedTools.trail.dashboard_enabled,
            pending: trailPendingToggle,
            href: meta?.trail?.dashboard_url,
            accessible: Boolean(meta?.trail?.can_access_dashboard && savedTools.trail.enabled && savedTools.trail.dashboard_enabled),
            external: true,
        },
        {
            key: "horizon",
            label: "Horizon",
            subtitle: "Redis queue supervisors",
            icon: Layers,
            enabled: Boolean(meta?.horizon?.installed),
            pending: false,
            href: meta?.horizon?.dashboard_url,
            accessible: Boolean(meta?.horizon?.can_access_dashboard),
            external: true,
        },
        ...(meta?.telescope?.installed
            ? [
                  {
                      key: "telescope",
                      label: "Telescope",
                      subtitle: "Dev debugger",
                      icon: Beaker,
                      enabled: savedTools.telescope.enabled,
                      pending: telescopePendingToggle,
                      href: meta.telescope.dashboard_url,
                      accessible: Boolean(meta.telescope.can_access_dashboard && savedTools.telescope.enabled),
                      external: true,
                  },
              ]
            : []),
        {
            key: "log_retention",
            label: "Logs & Retention",
            subtitle: "Purge & cleanup schedules",
            icon: Clock,
            enabled: true,
            pending: false,
            href: "/administrators/system-management/log-retention",
            accessible: true,
            external: false,
        },
    ];

    return (
        <div className="space-y-6 pb-8">
            {/* Top Action Bar */}
            <div className="bg-card/70 flex flex-col gap-4 rounded-2xl border p-4 shadow-sm backdrop-blur-sm sm:flex-row sm:items-center sm:justify-between">
                <div className="flex items-center gap-3">
                    <div className="bg-primary/10 text-primary rounded-xl p-2.5">
                        <Gauge className="h-5 w-5" />
                    </div>
                    <div>
                        <div className="flex flex-wrap items-center gap-2">
                            <p className="font-medium">Observability & APM Tools</p>
                            <Badge variant={savedEnabledCount > 0 ? "default" : "secondary"} className="tabular-nums">
                                {savedEnabledCount > 0 ? `${savedEnabledCount} active` : "All paused"}
                            </Badge>
                            {form.isDirty && (
                                <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-amber-800 dark:text-amber-300">
                                    Unsaved changes
                                </Badge>
                            )}
                        </div>
                        <p className="text-muted-foreground text-sm">
                            Open monitoring dashboards directly and control which self-hosted or external telemetry tools are enabled.
                        </p>
                    </div>
                </div>
                <div className="flex flex-wrap items-center gap-2 sm:shrink-0">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={refreshDiagnostics}
                        disabled={refreshingDiagnostics}
                        className="active:scale-[0.96] transition-transform"
                    >
                        {refreshingDiagnostics ? <Loader2 className="mr-1.5 size-3.5 animate-spin" /> : <RefreshCw className="mr-1.5 size-3.5" />}
                        Refresh Health
                    </Button>

                    {canUpdate && observabilityTools?.has_saved_overrides && (
                        <AlertDialog>
                            <AlertDialogTrigger asChild>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={resetting || form.processing}
                                    className="active:scale-[0.96] transition-transform"
                                >
                                    {resetting ? <Loader2 className="mr-1.5 size-3.5 animate-spin" /> : <RotateCcw className="mr-1.5 size-3.5" />}
                                    Reset to .env
                                </Button>
                            </AlertDialogTrigger>
                            <AlertDialogContent>
                                <AlertDialogHeader>
                                    <AlertDialogTitle>Reset observability overrides to .env defaults?</AlertDialogTitle>
                                    <AlertDialogDescription>
                                        This clears all database-saved observability toggles, sample rates, alert webhooks, and encrypted tokens,
                                        reverting immediately to your deployment <code className="bg-muted rounded px-1 font-mono text-xs">.env</code>{" "}
                                        configuration.
                                    </AlertDialogDescription>
                                </AlertDialogHeader>
                                <AlertDialogFooter>
                                    <AlertDialogCancel>Cancel</AlertDialogCancel>
                                    <AlertDialogAction onClick={handleResetToDefaults}>Reset to Defaults</AlertDialogAction>
                                </AlertDialogFooter>
                            </AlertDialogContent>
                        </AlertDialog>
                    )}

                    <Button
                        type="button"
                        onClick={saveTools}
                        disabled={controlsDisabled || !form.isDirty}
                        className="w-full shrink-0 active:scale-[0.96] transition-transform sm:w-auto"
                    >
                        {form.processing ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Save className="mr-2 h-4 w-4" />}
                        Save Tools Configuration
                    </Button>
                </div>
            </div>

            {errors.observability_tools && (
                <Alert variant="destructive">
                    <AlertTriangle className="size-4" />
                    <AlertTitle>Runtime snapshot operation failed</AlertTitle>
                    <AlertDescription className="text-xs">{errors.observability_tools}</AlertDescription>
                </Alert>
            )}

            {/* Route Cache Advisory */}
            {diagnostics?.runtime.routes_cached && (
                <Alert className="border-amber-500/35 bg-amber-500/5 text-amber-950 dark:text-amber-200">
                    <AlertTriangle className="size-4 text-amber-600 dark:text-amber-400" />
                    <AlertTitle>Route cache is active</AlertTitle>
                    <AlertDescription className="text-xs">
                        Laravel routes are currently cached. Saving a dashboard toggle automatically attempts to clear the route cache; if your
                        filesystem is read-only, run <code className="bg-muted rounded px-1 py-0.5 font-mono text-[11px]">php artisan route:cache</code>{" "}
                        during deployment so toggled dashboards register cleanly.
                    </AlertDescription>
                </Alert>
            )}

            {/* Overlap & Performance Overhead Advisory */}
            {(overlappingApmNames.length >= 2 || telescopeInProduction) && (
                <Alert className="border-amber-500/40 bg-amber-500/5 text-amber-950 dark:text-amber-200">
                    <AlertTriangle className="size-4 text-amber-600 dark:text-amber-400" />
                    <AlertTitle>
                        {telescopeInProduction
                            ? "Telescope enabled in production & overlapping APM stack"
                            : "Overlapping APM recorders enabled"}
                    </AlertTitle>
                    <AlertDescription className="space-y-1 text-xs">
                        {overlappingApmNames.length >= 2 && (
                            <p>
                                You currently have <strong className="font-semibold">{overlappingApmNames.join(" + ")}</strong> enabled together.
                                Running multiple full-stack APM tools hooks every HTTP request, SQL query, and cache event multiple times, multiplying
                                database/Redis write overhead. For lean performance, keep{" "}
                                <strong className="font-semibold">one APM tool</strong> plus one dedicated error reporter (such as Sentry).
                            </p>
                        )}
                        {telescopeInProduction && (
                            <p className="font-medium">
                                Laravel Telescope is intended for local development and can grow database tables rapidly in production.
                            </p>
                        )}
                        {hasAiTracerOverlap && (
                            <p className="text-muted-foreground">
                                Note: both Trail and Laralyze&apos;s AI recorder are active — Trail captures full prompts &amp; tool spans while
                                Laralyze tracks aggregate token metrics. Disable Laralyze&apos;s AI recorder if you only want Trail.
                            </p>
                        )}
                    </AlertDescription>
                </Alert>
            )}

            {/* Quick Dashboard Access Strip (strictly reflects SAVED state) */}
            <Card>
                <CardHeader className="pb-3">
                    <CardTitle className="text-base">Quick Dashboard Access</CardTitle>
                    <CardDescription>
                        Reflects the live saved configuration. Toggle changes marked <span className="font-medium">Unsaved</span> take effect as soon
                        as you save.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {quickLaunchers.map((item) => {
                            const Icon = item.icon;
                            const inner = (
                                <div className="flex items-center justify-between gap-3">
                                    <div className="flex min-w-0 items-center gap-2.5">
                                        <span className="bg-muted flex size-8 shrink-0 items-center justify-center rounded-lg">
                                            <Icon className="size-4" />
                                        </span>
                                        <div className="min-w-0">
                                            <p className="truncate text-sm font-medium">{item.label}</p>
                                            <p className="text-muted-foreground truncate text-xs">{item.subtitle}</p>
                                        </div>
                                    </div>
                                    <div className="flex shrink-0 items-center gap-1.5">
                                        {item.pending && (
                                            <Badge
                                                variant="outline"
                                                className="border-amber-500/40 bg-amber-500/10 text-[10px] text-amber-800 dark:text-amber-300"
                                            >
                                                Unsaved
                                            </Badge>
                                        )}
                                        <Badge variant={item.enabled ? "default" : "secondary"} className="text-[10px]">
                                            {item.enabled ? "On" : "Off"}
                                        </Badge>
                                        {item.accessible && <ExternalLink className="text-muted-foreground size-3.5" />}
                                    </div>
                                </div>
                            );

                            if (!item.accessible || !item.href) {
                                return (
                                    <div key={item.key} className="bg-muted/30 rounded-xl border p-3 opacity-70">
                                        {inner}
                                    </div>
                                );
                            }

                            if (!item.external) {
                                return (
                                    <Link
                                        key={item.key}
                                        href={item.href}
                                        className="bg-background hover:border-primary/40 hover:bg-accent/40 block rounded-xl border p-3 transition-colors"
                                    >
                                        {inner}
                                    </Link>
                                );
                            }

                            return (
                                <a
                                    key={item.key}
                                    href={item.href}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="bg-background hover:border-primary/40 hover:bg-accent/40 block rounded-xl border p-3 transition-colors"
                                >
                                    {inner}
                                </a>
                            );
                        })}
                    </div>
                </CardContent>
            </Card>

            {/* Section 1: Self-Hosted Observability Dashboards */}
            <div className="space-y-4">
                <div>
                    <h3 className="text-sm font-semibold tracking-tight">Self-Hosted Dashboards & Tracers</h3>
                    <p className="text-muted-foreground text-xs">
                        Run entirely inside your own infrastructure with no third-party data sharing.
                    </p>
                </div>

                {/* Laralyze */}
                <Card>
                    <CardHeader>
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="space-y-1.5">
                                <CardTitle className="flex items-center gap-2">
                                    <BarChart3 className="size-4" />
                                    {meta?.laralyze?.label ?? "Laralyze"}
                                </CardTitle>
                                <CardDescription>{meta?.laralyze?.description}</CardDescription>
                                {diagnostics?.laralyze && (
                                    <div className="flex flex-wrap items-center gap-1.5 pt-1">
                                        <DiagnosticPill
                                            ok={diagnostics.laralyze.storage_driver === "clickhouse" || diagnostics.laralyze.tables_ready}
                                            label={
                                                diagnostics.laralyze.storage_driver === "clickhouse"
                                                    ? "ClickHouse driver"
                                                    : diagnostics.laralyze.tables_ready
                                                      ? "Tables ready"
                                                      : "Migrations missing"
                                            }
                                        />
                                        {diagnostics.laralyze.row_count !== null && (
                                            <DiagnosticPill neutral label={`${diagnostics.laralyze.row_count.toLocaleString()} stored rows`} />
                                        )}
                                        {Boolean(diagnostics.laralyze.ingest_backlog) && (
                                            <DiagnosticPill
                                                ok={false}
                                                label={`${diagnostics.laralyze.ingest_backlog?.toLocaleString()} ingest pending`}
                                            />
                                        )}
                                    </div>
                                )}
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                {laralyzePendingToggle && (
                                    <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-amber-800 dark:text-amber-300">
                                        Unsaved
                                    </Badge>
                                )}
                                <Badge variant={tools.laralyze.enabled ? "default" : "secondary"}>
                                    {tools.laralyze.enabled ? "Enabled" : "Disabled"}
                                </Badge>
                                <DashboardLinkButton
                                    meta={meta?.laralyze}
                                    savedEnabled={savedTools.laralyze.enabled}
                                    pendingChange={laralyzePendingToggle}
                                />
                            </div>
                        </div>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="grid gap-3 sm:grid-cols-2">
                            <ToggleRow
                                label="Enable Laralyze recording"
                                description="Master switch for all Laralyze recorders and dashboard telemetry."
                                checked={tools.laralyze.enabled}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("laralyze", { enabled: checked })}
                            />
                            <ToggleRow
                                label="Enable request traces"
                                description="Capture detailed execution spans for sampled and slow requests."
                                checked={tools.laralyze.traces_enabled}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("laralyze", { traces_enabled: checked })}
                            />
                            <ToggleRow
                                label="Record AI SDK calls"
                                description="Track token counts, estimated cost, and latency per agent."
                                checked={tools.laralyze.ai_recorder_enabled}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("laralyze", { ai_recorder_enabled: checked })}
                            />
                            <ToggleRow
                                label="Enable Ask AI assistant"
                                description="Allow querying recorded exceptions and slow queries with your configured AI provider."
                                checked={tools.laralyze.assistant_enabled}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("laralyze", { assistant_enabled: checked })}
                            />
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <IntInput
                                id="laralyze_retention"
                                label="Retention (days)"
                                description="Days to retain recorded metrics."
                                value={tools.laralyze.retention}
                                min={1}
                                max={365}
                                disabled={controlsDisabled}
                                onChange={(retention) => setTool("laralyze", { retention })}
                            />
                            <IntInput
                                id="laralyze_threshold"
                                label="Slow request (ms)"
                                description="Threshold for flagging slow requests."
                                value={tools.laralyze.slow_request_threshold}
                                min={100}
                                max={60000}
                                step={100}
                                disabled={controlsDisabled}
                                onChange={(slow_request_threshold) => setTool("laralyze", { slow_request_threshold })}
                            />
                            <RateInput
                                id="laralyze_req_rate"
                                label="Request sample rate"
                                description="Fraction of web requests recorded (0–1)."
                                value={tools.laralyze.requests_sample_rate}
                                disabled={controlsDisabled}
                                onChange={(requests_sample_rate) => setTool("laralyze", { requests_sample_rate })}
                            />
                            <RateInput
                                id="laralyze_trace_rate"
                                label="Trace sample rate"
                                description="Fraction of full traces kept (0–1)."
                                value={tools.laralyze.traces_sample_rate}
                                disabled={controlsDisabled}
                                onChange={(traces_sample_rate) => setTool("laralyze", { traces_sample_rate })}
                            />
                        </div>

                        {/* Granular Recorders & Alert Channels Accordion */}
                        <Accordion type="single" collapsible className="rounded-xl border px-4">
                            <AccordionItem value="laralyze-advanced" className="border-0">
                                <AccordionTrigger className="py-3.5 text-left hover:no-underline">
                                    <span className="flex flex-col gap-0.5">
                                        <span className="flex items-center gap-2 text-sm font-medium">
                                            <SlidersHorizontal className="text-muted-foreground size-3.5" />
                                            Advanced: Granular Recorders &amp; Alert Channels
                                        </span>
                                        <span className="text-muted-foreground text-xs font-normal tabular-nums">
                                            {enabledLaralyzeRecorderCount}/{LARALYZE_RECORDER_SPECS.length} recorders enabled ·{" "}
                                            {configuredLaralyzeAlertChannels}{" "}
                                            {configuredLaralyzeAlertChannels === 1 ? "alert channel" : "alert channels"} configured
                                        </span>
                                    </span>
                                </AccordionTrigger>
                                <AccordionContent className="space-y-5 pb-4">
                                    {/* Per-Recorder Controls */}
                                    <div className="space-y-3">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div>
                                                <p className="text-xs font-semibold tracking-wider uppercase">Individual Recorders</p>
                                                <p className="text-muted-foreground text-xs">
                                                    Disable noisy recorders (Queries, Cache, Visits) independently without turning off Laralyze.
                                                </p>
                                            </div>
                                            {canUpdate && (
                                                <div className="flex items-center gap-2">
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={controlsDisabled}
                                                        className="h-7 text-xs"
                                                        onClick={() =>
                                                            form.setData((prev) => ({
                                                                ...prev,
                                                                tools: {
                                                                    ...prev.tools,
                                                                    laralyze: {
                                                                        ...prev.tools.laralyze,
                                                                        recorders: {
                                                                            ...prev.tools.laralyze.recorders,
                                                                            queries: false,
                                                                            cache: false,
                                                                            visits: false,
                                                                        },
                                                                    },
                                                                },
                                                            }))
                                                        }
                                                    >
                                                        Disable high-volume
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={controlsDisabled}
                                                        className="h-7 text-xs"
                                                        onClick={() =>
                                                            setTool("laralyze", {
                                                                recorders: { ...DEFAULT_LARALYZE_RECORDERS },
                                                            })
                                                        }
                                                    >
                                                        Enable all
                                                    </Button>
                                                </div>
                                            )}
                                        </div>

                                        <div className="grid gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
                                            {LARALYZE_RECORDER_SPECS.map((spec) => (
                                                <ToggleRow
                                                    key={spec.key}
                                                    label={spec.label}
                                                    description={spec.hint}
                                                    badge={spec.highVolume ? "High volume" : undefined}
                                                    checked={tools.laralyze.recorders[spec.key]}
                                                    disabled={controlsDisabled}
                                                    onCheckedChange={(checked) => setLaralyzeRecorder(spec.key, checked)}
                                                />
                                            ))}
                                        </div>
                                    </div>

                                    <Separator />

                                    {/* Alert Channels & Thresholds */}
                                    <div className="space-y-4">
                                        <div className="flex items-center gap-2">
                                            <Bell className="text-muted-foreground size-4" />
                                            <div>
                                                <p className="text-xs font-semibold tracking-wider uppercase">Alert Channels &amp; Rules</p>
                                                <p className="text-muted-foreground text-xs">
                                                    Evaluated every minute by the scheduler. Leave all channels empty to silence alerts. Webhooks are
                                                    encrypted at rest.
                                                </p>
                                            </div>
                                        </div>

                                        <div className="space-y-2">
                                            <Label
                                                htmlFor="laralyze_alert_mail"
                                                className="text-muted-foreground text-xs font-semibold tracking-wider uppercase"
                                            >
                                                Alert Email Recipients
                                            </Label>
                                            <Input
                                                id="laralyze_alert_mail"
                                                value={tools.laralyze.alerts.mail}
                                                disabled={controlsDisabled}
                                                onChange={(event) => setLaralyzeAlerts({ mail: event.target.value })}
                                                className="bg-background font-mono text-xs"
                                                placeholder="ops@school.edu, admin@school.edu"
                                            />
                                            {errors["tools.laralyze.alerts.mail"] && (
                                                <p className="text-destructive text-xs">{errors["tools.laralyze.alerts.mail"]}</p>
                                            )}
                                            <p className="text-muted-foreground text-[11px] leading-tight">
                                                Comma-separated addresses that receive Laralyze alert emails.
                                            </p>
                                        </div>

                                        <div className="grid gap-4 sm:grid-cols-2">
                                            <TokenField
                                                id="laralyze_alert_slack"
                                                label="Slack Incoming Webhook URL"
                                                placeholder="https://hooks.slack.com/services/..."
                                                value={tools.laralyze.alerts.slack_webhook}
                                                hasToken={tools.laralyze.alerts.has_slack_webhook}
                                                tokenMasked={tools.laralyze.alerts.slack_webhook_masked}
                                                clearToken={tools.laralyze.alerts.clear_slack_webhook}
                                                error={errors["tools.laralyze.alerts.slack_webhook"]}
                                                disabled={controlsDisabled}
                                                savedLabel="Configured"
                                                onChangeValue={(slack_webhook) => setLaralyzeAlerts({ slack_webhook })}
                                                onToggleClear={(clear_slack_webhook) =>
                                                    setLaralyzeAlerts(
                                                        clear_slack_webhook
                                                            ? { clear_slack_webhook: true, slack_webhook: "" }
                                                            : { clear_slack_webhook: false },
                                                    )
                                                }
                                            />
                                            <TokenField
                                                id="laralyze_alert_discord"
                                                label="Discord Webhook URL"
                                                placeholder="https://discord.com/api/webhooks/..."
                                                value={tools.laralyze.alerts.discord_webhook}
                                                hasToken={tools.laralyze.alerts.has_discord_webhook}
                                                tokenMasked={tools.laralyze.alerts.discord_webhook_masked}
                                                clearToken={tools.laralyze.alerts.clear_discord_webhook}
                                                error={errors["tools.laralyze.alerts.discord_webhook"]}
                                                disabled={controlsDisabled}
                                                savedLabel="Configured"
                                                onChangeValue={(discord_webhook) => setLaralyzeAlerts({ discord_webhook })}
                                                onToggleClear={(clear_discord_webhook) =>
                                                    setLaralyzeAlerts(
                                                        clear_discord_webhook
                                                            ? { clear_discord_webhook: true, discord_webhook: "" }
                                                            : { clear_discord_webhook: false },
                                                    )
                                                }
                                            />
                                        </div>

                                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                            <div className="sm:col-span-2 lg:col-span-1">
                                                <ToggleRow
                                                    label="Exception alerts"
                                                    description="Alert on new or regressed exceptions."
                                                    checked={tools.laralyze.alerts.rules_exceptions}
                                                    disabled={controlsDisabled}
                                                    onCheckedChange={(rules_exceptions) => setLaralyzeAlerts({ rules_exceptions })}
                                                />
                                            </div>
                                            <IntInput
                                                id="laralyze_alert_every"
                                                label="Cooldown (minutes)"
                                                description="Minimum interval between repeated alerts."
                                                value={tools.laralyze.alerts.every}
                                                min={1}
                                                max={1440}
                                                disabled={controlsDisabled}
                                                error={errors["tools.laralyze.alerts.every"]}
                                                onChange={(every) => setLaralyzeAlerts({ every })}
                                            />
                                            <IntInput
                                                id="laralyze_alert_error_rate"
                                                label="5xx Error Rate (%)"
                                                description="5xx % over last 5 min to trigger alert."
                                                value={tools.laralyze.alerts.rules_error_rate}
                                                min={1}
                                                max={100}
                                                disabled={controlsDisabled}
                                                error={errors["tools.laralyze.alerts.rules_error_rate"]}
                                                onChange={(rules_error_rate) => setLaralyzeAlerts({ rules_error_rate })}
                                            />
                                            <IntInput
                                                id="laralyze_alert_failed_jobs"
                                                label="Failed Jobs Threshold"
                                                description="Failed jobs over last 5 min to trigger alert."
                                                value={tools.laralyze.alerts.rules_failed_jobs}
                                                min={1}
                                                max={10000}
                                                disabled={controlsDisabled}
                                                error={errors["tools.laralyze.alerts.rules_failed_jobs"]}
                                                onChange={(rules_failed_jobs) => setLaralyzeAlerts({ rules_failed_jobs })}
                                            />
                                        </div>
                                    </div>
                                </AccordionContent>
                            </AccordionItem>
                        </Accordion>
                    </CardContent>
                </Card>

                {/* Laravel Pulse */}
                <Card>
                    <CardHeader>
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="space-y-1.5">
                                <CardTitle className="flex items-center gap-2">
                                    <Activity className="size-4" />
                                    {meta?.pulse?.label ?? "Laravel Pulse"}
                                </CardTitle>
                                <CardDescription>{meta?.pulse?.description}</CardDescription>
                                {diagnostics?.pulse && (
                                    <div className="flex flex-wrap items-center gap-1.5 pt-1">
                                        <DiagnosticPill
                                            ok={diagnostics.pulse.tables_ready}
                                            label={diagnostics.pulse.tables_ready ? "Tables ready" : "Tables missing"}
                                        />
                                        {diagnostics.pulse.row_count !== null && (
                                            <DiagnosticPill neutral label={`${diagnostics.pulse.row_count.toLocaleString()} stored rows`} />
                                        )}
                                        <DiagnosticPill neutral label={`Ingest: ${diagnostics.pulse.ingest_driver}`} />
                                        {diagnostics.pulse.redis_reachable !== null && (
                                            <DiagnosticPill
                                                ok={diagnostics.pulse.redis_reachable}
                                                label={diagnostics.pulse.redis_reachable ? "Redis reachable" : "Redis unreachable"}
                                            />
                                        )}
                                    </div>
                                )}
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                {pulsePendingToggle && (
                                    <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-amber-800 dark:text-amber-300">
                                        Unsaved
                                    </Badge>
                                )}
                                <Badge variant={tools.pulse.enabled ? "default" : "secondary"}>
                                    {tools.pulse.enabled ? "Enabled" : "Disabled"}
                                </Badge>
                                {meta?.pulse?.in_app_url && (
                                    <Link href={meta.pulse.in_app_url} className={buttonVariants({ variant: "outline", size: "sm" })}>
                                        In-App Health View
                                    </Link>
                                )}
                                <DashboardLinkButton
                                    meta={meta?.pulse}
                                    savedEnabled={savedTools.pulse.enabled}
                                    pendingChange={pulsePendingToggle}
                                    label="Open Pulse"
                                />
                            </div>
                        </div>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <ToggleRow
                            label="Enable Laravel Pulse recording"
                            description="Master switch for Pulse recorders. Disable to eliminate per-request ingest writes."
                            checked={tools.pulse.enabled}
                            disabled={controlsDisabled}
                            onCheckedChange={(checked) => setTool("pulse", { enabled: checked })}
                        />
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <RateInput
                                id="pulse_user_requests"
                                label="User requests rate"
                                description="Sample rate for per-user request counts."
                                value={tools.pulse.user_requests_sample_rate}
                                disabled={controlsDisabled}
                                onChange={(user_requests_sample_rate) => setTool("pulse", { user_requests_sample_rate })}
                            />
                            <RateInput
                                id="pulse_slow_requests"
                                label="Slow requests rate"
                                description="Sample rate for slow HTTP routes."
                                value={tools.pulse.slow_requests_sample_rate}
                                disabled={controlsDisabled}
                                onChange={(slow_requests_sample_rate) => setTool("pulse", { slow_requests_sample_rate })}
                            />
                            <RateInput
                                id="pulse_slow_queries"
                                label="Slow queries rate"
                                description="Sample rate for slow SQL queries."
                                value={tools.pulse.slow_queries_sample_rate}
                                disabled={controlsDisabled}
                                onChange={(slow_queries_sample_rate) => setTool("pulse", { slow_queries_sample_rate })}
                            />
                            <RateInput
                                id="pulse_cache"
                                label="Cache interactions rate"
                                description="Sample rate for cache hit/miss tracking."
                                value={tools.pulse.cache_interactions_sample_rate}
                                disabled={controlsDisabled}
                                onChange={(cache_interactions_sample_rate) => setTool("pulse", { cache_interactions_sample_rate })}
                            />
                        </div>
                    </CardContent>
                </Card>

                {/* Trail */}
                <Card>
                    <CardHeader>
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="space-y-1.5">
                                <CardTitle className="flex items-center gap-2">
                                    <Sparkles className="size-4" />
                                    {meta?.trail?.label ?? "Trail (AI Agent Tracing)"}
                                </CardTitle>
                                <CardDescription>{meta?.trail?.description}</CardDescription>
                                {diagnostics?.trail && (
                                    <div className="flex flex-wrap items-center gap-1.5 pt-1">
                                        <DiagnosticPill
                                            ok={diagnostics.trail.tables_ready}
                                            label={diagnostics.trail.tables_ready ? "Tables ready" : "Tables missing"}
                                        />
                                        {diagnostics.trail.row_count !== null && (
                                            <DiagnosticPill neutral label={`${diagnostics.trail.row_count.toLocaleString()} traces`} />
                                        )}
                                        <DiagnosticPill
                                            ok={!trailPaused}
                                            label={trailPaused ? "Recording paused (cache flag)" : "Recording active"}
                                        />
                                    </div>
                                )}
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                {trailPendingToggle && (
                                    <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-amber-800 dark:text-amber-300">
                                        Unsaved
                                    </Badge>
                                )}
                                <Badge variant={tools.trail.enabled ? (trailPaused ? "outline" : "default") : "secondary"}>
                                    {!tools.trail.enabled ? "Disabled" : trailPaused ? "Paused" : "Enabled"}
                                </Badge>
                                {canUpdate && meta?.trail?.installed && (
                                    <Button
                                        type="button"
                                        variant={trailPaused ? "default" : "outline"}
                                        size="sm"
                                        disabled={togglingTrail}
                                        onClick={handleToggleTrailPause}
                                        className="active:scale-[0.96] transition-transform"
                                    >
                                        {togglingTrail ? (
                                            <Loader2 className="mr-1.5 size-3.5 animate-spin" />
                                        ) : trailPaused ? (
                                            <Play className="mr-1.5 size-3.5" />
                                        ) : (
                                            <Pause className="mr-1.5 size-3.5" />
                                        )}
                                        {trailPaused ? "Resume Trail" : "Pause Trail"}
                                    </Button>
                                )}
                                <DashboardLinkButton
                                    meta={meta?.trail}
                                    savedEnabled={savedTools.trail.enabled && savedTools.trail.dashboard_enabled}
                                    pendingChange={trailPendingToggle}
                                    label="Open Trail"
                                />
                            </div>
                        </div>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        {effectiveTrailCacheWarning && (
                            <Alert className="border-amber-500/35 bg-amber-500/5">
                                <AlertTriangle className="size-4 text-amber-600 dark:text-amber-400" />
                                <AlertTitle className="text-xs font-semibold">Single-process cache driver detected</AlertTitle>
                                <AlertDescription className="text-xs">{effectiveTrailCacheWarning}</AlertDescription>
                            </Alert>
                        )}
                        <div className="grid gap-3 sm:grid-cols-2">
                            <ToggleRow
                                label="Enable Trail tracing"
                                description="Record AI agent runs, spans, token counts, and tool calls."
                                checked={tools.trail.enabled}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("trail", { enabled: checked })}
                            />
                            <ToggleRow
                                label="Expose Trail dashboard"
                                description="Serve the /trail UI for authorized SuperAdmin and Developer users."
                                checked={tools.trail.dashboard_enabled}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("trail", { dashboard_enabled: checked })}
                            />
                            <ToggleRow
                                label="Capture prompts & outputs"
                                description="Store redacted prompt messages and tool payloads alongside timings."
                                checked={tools.trail.capture_enabled}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("trail", { capture_enabled: checked })}
                            />
                            <ToggleRow
                                label="Capture system prompts"
                                description="Include agent system instructions in stored trace spans."
                                checked={tools.trail.capture_system_prompt}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("trail", { capture_system_prompt: checked })}
                            />
                        </div>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <RateInput
                                id="trail_sampling"
                                label="Trace sample rate"
                                description="Fraction of top-level AI runs recorded (0–1)."
                                value={tools.trail.sampling}
                                disabled={controlsDisabled}
                                onChange={(sampling) => setTool("trail", { sampling })}
                            />
                            <IntInput
                                id="trail_retention"
                                label="Retention (days)"
                                description="Days kept before trail:prune removes old traces."
                                value={tools.trail.retention}
                                min={1}
                                max={365}
                                disabled={controlsDisabled}
                                onChange={(retention) => setTool("trail", { retention })}
                            />
                        </div>
                    </CardContent>
                </Card>

                {/* Horizon + Telescope side by side */}
                <div className="grid gap-4 md:grid-cols-2">
                    <Card>
                        <CardHeader>
                            <div className="flex items-start justify-between gap-3">
                                <div className="space-y-1.5">
                                    <CardTitle className="flex items-center gap-2 text-base">
                                        <Layers className="size-4" />
                                        {meta?.horizon?.label ?? "Laravel Horizon"}
                                    </CardTitle>
                                    <CardDescription>{meta?.horizon?.description}</CardDescription>
                                    {diagnostics?.horizon && diagnostics.horizon.redis_reachable !== null && (
                                        <div className="pt-1">
                                            <DiagnosticPill
                                                ok={diagnostics.horizon.redis_reachable}
                                                label={diagnostics.horizon.redis_reachable ? "Redis reachable" : "Redis unreachable"}
                                            />
                                        </div>
                                    )}
                                </div>
                                <Badge variant={meta?.horizon?.installed ? "default" : "outline"}>
                                    {meta?.horizon?.installed ? "Installed" : "Not installed"}
                                </Badge>
                            </div>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            <p className="text-muted-foreground text-xs">{meta?.horizon?.restart_note}</p>
                            <DashboardLinkButton meta={meta?.horizon} savedEnabled={Boolean(meta?.horizon?.installed)} label="Open Horizon" />
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <div className="flex items-start justify-between gap-3">
                                <div>
                                    <CardTitle className="flex items-center gap-2 text-base">
                                        <Beaker className="size-4" />
                                        {meta?.telescope?.label ?? "Laravel Telescope"}
                                    </CardTitle>
                                    <CardDescription className="mt-1">{meta?.telescope?.description}</CardDescription>
                                </div>
                                <div className="flex items-center gap-1.5">
                                    {telescopePendingToggle && (
                                        <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-amber-800 dark:text-amber-300">
                                            Unsaved
                                        </Badge>
                                    )}
                                    <Badge variant={meta?.telescope?.installed ? (tools.telescope.enabled ? "default" : "secondary") : "outline"}>
                                        {meta?.telescope?.installed ? (tools.telescope.enabled ? "Enabled" : "Disabled") : "Dev-only"}
                                    </Badge>
                                </div>
                            </div>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            {meta?.telescope?.installed ? (
                                <>
                                    <ToggleRow
                                        label="Enable Telescope watchers"
                                        description="Record local requests, queries, and jobs while developing."
                                        checked={tools.telescope.enabled}
                                        disabled={controlsDisabled}
                                        onCheckedChange={(checked) => setTool("telescope", { enabled: checked })}
                                    />
                                    <DashboardLinkButton
                                        meta={meta.telescope}
                                        savedEnabled={savedTools.telescope.enabled}
                                        pendingChange={telescopePendingToggle}
                                        label="Open Telescope"
                                    />
                                </>
                            ) : (
                                <p className="text-muted-foreground text-xs">{meta?.telescope?.restart_note}</p>
                            )}
                        </CardContent>
                    </Card>
                </div>
            </div>

            {/* Section 2: External / Opt-in Telemetry & Analytics */}
            <div className="space-y-4">
                <div>
                    <h3 className="text-sm font-semibold tracking-tight">External Telemetry &amp; Server-Side Analytics (Opt-In)</h3>
                    <p className="text-muted-foreground text-xs">
                        Disabled by default for self-hosted privacy. Tokens are encrypted at rest and verified against SSRF protections before probing.
                    </p>
                </div>

                {/* Laravel Nightwatch */}
                <Card>
                    <CardHeader>
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="space-y-1.5">
                                <CardTitle className="flex items-center gap-2">
                                    <Cloud className="size-4" />
                                    {meta?.nightwatch?.label ?? "Laravel Nightwatch"}
                                </CardTitle>
                                <CardDescription>{meta?.nightwatch?.description}</CardDescription>
                                {diagnostics?.nightwatch && diagnostics.nightwatch.agent_reachable !== null && (
                                    <div className="flex flex-wrap items-center gap-1.5 pt-1">
                                        <span
                                            className={cn(
                                                "inline-flex items-center gap-1.5 rounded-md border px-2 py-0.5 text-[11px] font-medium",
                                                diagnostics.nightwatch.agent_reachable
                                                    ? "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300"
                                                    : "border-border/60 bg-muted/40 text-muted-foreground",
                                            )}
                                        >
                                            {diagnostics.nightwatch.agent_reachable ? (
                                                <Wifi className="size-3" />
                                            ) : (
                                                <WifiOff className="size-3" />
                                            )}
                                            {diagnostics.nightwatch.agent_reachable
                                                ? `Agent reachable (${diagnostics.nightwatch.ingest_uri})`
                                                : `Agent offline (${diagnostics.nightwatch.ingest_uri})`}
                                        </span>
                                    </div>
                                )}
                            </div>
                            <div className="flex items-center gap-2">
                                <Badge variant={tools.nightwatch.enabled ? "default" : "secondary"}>
                                    {tools.nightwatch.enabled ? "Enabled" : "Disabled"}
                                </Badge>
                                <Badge variant="outline">
                                    {meta?.nightwatch?.installed ? (
                                        <span className="inline-flex items-center gap-1">
                                            <PackageCheck className="size-3" /> Installed
                                        </span>
                                    ) : (
                                        <span className="inline-flex items-center gap-1">
                                            <PackageX className="size-3" /> Missing
                                        </span>
                                    )}
                                </Badge>
                            </div>
                        </div>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="grid gap-3 sm:grid-cols-3">
                            <ToggleRow
                                label="Enable Nightwatch"
                                description="Forward telemetry to the local Nightwatch agent."
                                checked={tools.nightwatch.enabled}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("nightwatch", { enabled: checked })}
                            />
                            <ToggleRow
                                label="Capture request payload"
                                description="Attach redacted request bodies to traces."
                                checked={tools.nightwatch.capture_request_payload}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("nightwatch", { capture_request_payload: checked })}
                            />
                            <ToggleRow
                                label="Capture exception source"
                                description="Include surrounding PHP source snippets on errors."
                                checked={tools.nightwatch.capture_exception_source_code}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("nightwatch", { capture_exception_source_code: checked })}
                            />
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <TokenField
                                id="nightwatch_token"
                                label="Nightwatch Token"
                                placeholder="Paste NIGHTWATCH_TOKEN"
                                value={tools.nightwatch.token}
                                hasToken={tools.nightwatch.has_token}
                                tokenMasked={tools.nightwatch.token_masked}
                                clearToken={tools.nightwatch.clear_token}
                                error={errors["tools.nightwatch.token"]}
                                disabled={controlsDisabled}
                                onChangeValue={(token) => setTool("nightwatch", { token })}
                                onToggleClear={(clear_token) =>
                                    setTool("nightwatch", clear_token ? { clear_token: true, token: "" } : { clear_token: false })
                                }
                            />
                            <div className="space-y-2">
                                <Label htmlFor="nightwatch_ingest_uri" className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                                    Agent Ingest URI (host:port)
                                </Label>
                                <Input
                                    id="nightwatch_ingest_uri"
                                    value={tools.nightwatch.ingest_uri}
                                    disabled={controlsDisabled}
                                    onChange={(event) => setTool("nightwatch", { ingest_uri: event.target.value })}
                                    className="bg-background font-mono text-xs"
                                    placeholder="127.0.0.1:2407"
                                />
                                {errors["tools.nightwatch.ingest_uri"] && (
                                    <p className="text-destructive text-xs">{errors["tools.nightwatch.ingest_uri"]}</p>
                                )}
                            </div>
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <RateInput
                                id="nw_req_rate"
                                label="Requests rate"
                                description="HTTP request sample rate."
                                value={tools.nightwatch.requests_sample_rate}
                                disabled={controlsDisabled}
                                onChange={(requests_sample_rate) => setTool("nightwatch", { requests_sample_rate })}
                            />
                            <RateInput
                                id="nw_cmd_rate"
                                label="Commands rate"
                                description="Artisan command sample rate."
                                value={tools.nightwatch.commands_sample_rate}
                                disabled={controlsDisabled}
                                onChange={(commands_sample_rate) => setTool("nightwatch", { commands_sample_rate })}
                            />
                            <RateInput
                                id="nw_exc_rate"
                                label="Exceptions rate"
                                description="Exception capture sample rate."
                                value={tools.nightwatch.exceptions_sample_rate}
                                disabled={controlsDisabled}
                                onChange={(exceptions_sample_rate) => setTool("nightwatch", { exceptions_sample_rate })}
                            />
                            <RateInput
                                id="nw_task_rate"
                                label="Scheduled tasks rate"
                                description="Scheduler run sample rate."
                                value={tools.nightwatch.scheduled_tasks_sample_rate}
                                disabled={controlsDisabled}
                                onChange={(scheduled_tasks_sample_rate) => setTool("nightwatch", { scheduled_tasks_sample_rate })}
                            />
                        </div>

                        {canUpdate && (
                            <div className="space-y-2.5 pt-1">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={
                                        controlsDisabled ||
                                        testingTool !== null ||
                                        (!tools.nightwatch.has_token && tools.nightwatch.token.trim() === "") ||
                                        tools.nightwatch.clear_token
                                    }
                                    onClick={() => handleTestConnection("nightwatch")}
                                    className="active:scale-[0.96] transition-transform"
                                >
                                    {testingTool === "nightwatch" ? (
                                        <Loader2 className="mr-1.5 size-3.5 animate-spin" />
                                    ) : (
                                        <Plug className="mr-1.5 size-3.5" />
                                    )}
                                    Test Agent Connection
                                </Button>
                                <ProbeFeedback result={probeResults.nightwatch} />
                            </div>
                        )}
                    </CardContent>
                </Card>

                {/* LaraOwl */}
                <Card>
                    <CardHeader>
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <CardTitle className="flex items-center gap-2">
                                    <Cloud className="size-4" />
                                    {meta?.laraowl?.label ?? "LaraOwl"}
                                </CardTitle>
                                <CardDescription className="mt-1">{meta?.laraowl?.description}</CardDescription>
                            </div>
                            <Badge variant={tools.laraowl.enabled ? "default" : "secondary"}>
                                {tools.laraowl.enabled ? "Enabled" : "Disabled"}
                            </Badge>
                        </div>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="grid gap-3 sm:grid-cols-2">
                            <ToggleRow
                                label="Enable LaraOwl client"
                                description="Send request, exception, and task telemetry to your LaraOwl server."
                                checked={tools.laraowl.enabled}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("laraowl", { enabled: checked })}
                            />
                            <ToggleRow
                                label="Capture request payload"
                                description="Include redacted request input payloads."
                                checked={tools.laraowl.capture_payload}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("laraowl", { capture_payload: checked })}
                            />
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="laraowl_server_url" className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                                    Server URL
                                </Label>
                                <Input
                                    id="laraowl_server_url"
                                    value={tools.laraowl.server_url}
                                    disabled={controlsDisabled}
                                    onChange={(event) => setTool("laraowl", { server_url: event.target.value })}
                                    className="bg-background font-mono text-xs"
                                    placeholder="https://laraowl.example.com"
                                />
                                {errors["tools.laraowl.server_url"] && (
                                    <p className="text-destructive text-xs">{errors["tools.laraowl.server_url"]}</p>
                                )}
                            </div>
                            <TokenField
                                id="laraowl_token"
                                label="Application Token"
                                placeholder="Paste LARAOWL_TOKEN"
                                value={tools.laraowl.token}
                                hasToken={tools.laraowl.has_token}
                                tokenMasked={tools.laraowl.token_masked}
                                clearToken={tools.laraowl.clear_token}
                                error={errors["tools.laraowl.token"]}
                                disabled={controlsDisabled}
                                onChangeValue={(token) => setTool("laraowl", { token })}
                                onToggleClear={(clear_token) =>
                                    setTool("laraowl", clear_token ? { clear_token: true, token: "" } : { clear_token: false })
                                }
                            />
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <RateInput
                                id="lo_req_rate"
                                label="Requests rate"
                                description="HTTP request sample rate."
                                value={tools.laraowl.requests_sample_rate}
                                disabled={controlsDisabled}
                                onChange={(requests_sample_rate) => setTool("laraowl", { requests_sample_rate })}
                            />
                            <RateInput
                                id="lo_cmd_rate"
                                label="Commands rate"
                                description="Artisan command sample rate."
                                value={tools.laraowl.commands_sample_rate}
                                disabled={controlsDisabled}
                                onChange={(commands_sample_rate) => setTool("laraowl", { commands_sample_rate })}
                            />
                            <RateInput
                                id="lo_exc_rate"
                                label="Exceptions rate"
                                description="Exception sample rate."
                                value={tools.laraowl.exceptions_sample_rate}
                                disabled={controlsDisabled}
                                onChange={(exceptions_sample_rate) => setTool("laraowl", { exceptions_sample_rate })}
                            />
                            <RateInput
                                id="lo_task_rate"
                                label="Tasks rate"
                                description="Scheduled task sample rate."
                                value={tools.laraowl.tasks_sample_rate}
                                disabled={controlsDisabled}
                                onChange={(tasks_sample_rate) => setTool("laraowl", { tasks_sample_rate })}
                            />
                        </div>

                        {canUpdate && (
                            <div className="space-y-2.5 pt-1">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={
                                        controlsDisabled ||
                                        testingTool !== null ||
                                        tools.laraowl.server_url.trim() === "" ||
                                        (!tools.laraowl.has_token && tools.laraowl.token.trim() === "") ||
                                        tools.laraowl.clear_token
                                    }
                                    onClick={() => handleTestConnection("laraowl")}
                                    className="active:scale-[0.96] transition-transform"
                                >
                                    {testingTool === "laraowl" ? (
                                        <Loader2 className="mr-1.5 size-3.5 animate-spin" />
                                    ) : (
                                        <Plug className="mr-1.5 size-3.5" />
                                    )}
                                    Test Connection
                                </Button>
                                <ProbeFeedback result={probeResults.laraowl} />
                            </div>
                        )}
                    </CardContent>
                </Card>

                {/* SimpleStats */}
                <Card>
                    <CardHeader>
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <CardTitle className="flex items-center gap-2">
                                    <BarChart3 className="size-4" />
                                    {meta?.simplestats?.label ?? "SimpleStats"}
                                </CardTitle>
                                <CardDescription className="mt-1">{meta?.simplestats?.description}</CardDescription>
                            </div>
                            <Badge variant={tools.simplestats.enabled ? "default" : "secondary"}>
                                {tools.simplestats.enabled ? "Enabled" : "Disabled"}
                            </Badge>
                        </div>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="grid gap-3 sm:grid-cols-3">
                            <ToggleRow
                                label="Enable SimpleStats"
                                description="Report visits and registrations to SimpleStats."
                                checked={tools.simplestats.enabled}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("simplestats", { enabled: checked })}
                            />
                            <ToggleRow
                                label="Enable JS beacon"
                                description="Track client-side page visits via beacon endpoint."
                                checked={tools.simplestats.beacon_enabled}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("simplestats", { beacon_enabled: checked })}
                            />
                            <ToggleRow
                                label="Log API errors"
                                description="Write SimpleStats API failures to application logs."
                                checked={tools.simplestats.log_errors}
                                disabled={controlsDisabled}
                                onCheckedChange={(checked) => setTool("simplestats", { log_errors: checked })}
                            />
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="simplestats_api_url" className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                                    API URL
                                </Label>
                                <Input
                                    id="simplestats_api_url"
                                    value={tools.simplestats.api_url}
                                    disabled={controlsDisabled}
                                    onChange={(event) => setTool("simplestats", { api_url: event.target.value })}
                                    className="bg-background font-mono text-xs"
                                    placeholder="https://simplestats.io/api/v1/"
                                />
                                {errors["tools.simplestats.api_url"] && (
                                    <p className="text-destructive text-xs">{errors["tools.simplestats.api_url"]}</p>
                                )}
                            </div>
                            <TokenField
                                id="simplestats_api_token"
                                label="API Token"
                                placeholder="Paste SIMPLESTATS_API_TOKEN"
                                value={tools.simplestats.api_token}
                                hasToken={tools.simplestats.has_token}
                                tokenMasked={tools.simplestats.token_masked}
                                clearToken={tools.simplestats.clear_token}
                                error={errors["tools.simplestats.api_token"]}
                                disabled={controlsDisabled}
                                onChangeValue={(api_token) => setTool("simplestats", { api_token })}
                                onToggleClear={(clear_token) =>
                                    setTool("simplestats", clear_token ? { clear_token: true, api_token: "" } : { clear_token: false })
                                }
                            />
                        </div>

                        {canUpdate && (
                            <div className="space-y-2.5 pt-1">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={
                                        controlsDisabled ||
                                        testingTool !== null ||
                                        tools.simplestats.api_url.trim() === "" ||
                                        (!tools.simplestats.has_token && tools.simplestats.api_token.trim() === "") ||
                                        tools.simplestats.clear_token
                                    }
                                    onClick={() => handleTestConnection("simplestats")}
                                    className="active:scale-[0.96] transition-transform"
                                >
                                    {testingTool === "simplestats" ? (
                                        <Loader2 className="mr-1.5 size-3.5 animate-spin" />
                                    ) : (
                                        <Plug className="mr-1.5 size-3.5" />
                                    )}
                                    Test Connection
                                </Button>
                                <ProbeFeedback result={probeResults.simplestats} />
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>

            <Alert>
                <Info className="size-4" />
                <AlertTitle>Runtime &amp; Worker Notes</AlertTitle>
                <AlertDescription>
                    Saved settings are written to an encrypted runtime snapshot and applied before service providers boot, overriding{" "}
                    <code className="bg-muted rounded px-1 py-0.5 font-mono text-[11px]">.env</code> defaults automatically on the next request. For
                    long-running queue workers, Horizon, or the Nightwatch agent, restart the worker container/process after changing sample rates or
                    tokens.
                    {canUpdate ? "" : " Your role currently has read-only access to this section."}
                </AlertDescription>
            </Alert>

            {/* Sticky Floating Bottom Save Bar */}
            {canUpdate && form.isDirty && (
                <div
                    role="region"
                    aria-label="Unsaved observability changes"
                    className="bg-card/95 border-border/80 sticky bottom-4 z-30 flex flex-col gap-3 rounded-2xl border p-3.5 shadow-lg backdrop-blur-md sm:flex-row sm:items-center sm:justify-between"
                >
                    <div className="flex items-center gap-2.5">
                        <span className="flex size-2.5 shrink-0 rounded-full bg-amber-500" aria-hidden="true" />
                        <div className="text-sm">
                            <p className="font-medium">Unsaved observability changes</p>
                            <p className="text-muted-foreground text-xs">
                                Save to update the runtime snapshot and apply changes to upcoming requests.
                            </p>
                        </div>
                    </div>
                    <div className="flex items-center justify-end gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={form.processing || resetting}
                            onClick={discardChanges}
                            className="active:scale-[0.96] transition-transform"
                        >
                            <Undo2 className="mr-1.5 size-3.5" />
                            Discard
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            disabled={form.processing || resetting}
                            onClick={saveTools}
                            className="active:scale-[0.96] transition-transform"
                        >
                            {form.processing ? <Loader2 className="mr-1.5 size-3.5 animate-spin" /> : <Save className="mr-1.5 size-3.5" />}
                            Save Tools Configuration
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}
