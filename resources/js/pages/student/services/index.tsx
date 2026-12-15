import StudentLayout from "@/components/student/student-layout";
import { Badge } from "@/components/reui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Tabs, TabsList, TabsPanel, TabsTab } from "@/components/ui/tabs";
import { Textarea } from "@/components/ui/textarea";
import { cn } from "@/lib/utils";
import type { User } from "@/types/user";
import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    AlertCircle,
    Award,
    Briefcase,
    Calendar,
    CheckCircle2,
    Clock,
    CreditCard,
    FileBadge,
    FileCheck2,
    FileText,
    GraduationCap,
    HelpCircle,
    IdCard,
    Loader2,
    MapPin,
    Plus,
    Receipt,
    ShieldCheck,
    Users,
    XCircle,
} from "lucide-react";
import { useEffect, useState } from "react";
import { toast } from "sonner";

type CatalogItem = {
    key: string;
    label: string;
    short_label: string;
    description: string;
    estimated_turnaround: string;
    default_purpose: string;
    alumni_focused: boolean;
};

type ReleaseMethodOption = {
    value: string;
    label: string;
    description: string;
};

type ClearanceInfo = {
    status: "cleared" | "balance_due" | "hold_active";
    label: string;
    is_cleared: boolean;
    unpaid_balance: number;
    unpaid_balance_formatted: string | null;
    active_holds_count: number;
    currency: string;
};

type HistoryEntry = {
    status: string;
    label: string;
    actor_name?: string;
    note?: string;
    at?: string;
};

type CredentialRequestItem = {
    id: number;
    reference_number: string;
    credential_type: string;
    credential_label: string;
    credential_short_label: string;
    estimated_turnaround: string;
    copies: number;
    purpose: string;
    release_method: string;
    release_method_label: string;
    student_notes: string | null;
    status: "pending" | "in_review" | "processing" | "ready_for_pickup" | "released" | "rejected" | "cancelled";
    status_label: string;
    is_open: boolean;
    can_cancel: boolean;
    clearance_status: string;
    unpaid_balance_formatted: string | null;
    fee_amount_formatted: string | null;
    or_number: string | null;
    registrar_notes: string | null;
    pickup_instructions: string | null;
    reviewer_name: string | null;
    expected_release_label: string | null;
    created_at_label: string;
    history: HistoryEntry[];
};

type AlumniProfile = {
    year_graduated: number | null;
    graduation_date: string | null;
    graduation_date_label: string | null;
    graduation_school_year: string | null;
    graduation_term_label: string | null;
    honors_received: string | null;
    employment_status: string | null;
    employment_status_label: string | null;
    employer_name: string | null;
    employment_date: string | null;
    employed_by_institution: boolean;
    unpaid_balance_total: number;
    unpaid_balance_formatted: string | null;
    is_financially_cleared: boolean;
    active_holds_count: number;
};

type CampusEvent = {
    id: number;
    title: string;
    description: string;
    category: string;
    location: string;
    date_label: string;
    time_label: string;
    requires_rsvp: boolean;
    rsvp_status: string | null;
    is_attending: boolean;
    attendees_count: number;
    max_attendees: number | null;
};

type EmploymentOption = {
    value: string;
    label: string;
    description: string;
    is_employed: boolean;
};

interface StudentServicesPageProps {
    user: User;
    student: {
        id: number;
        student_id: string | number | null;
        full_name: string;
        program: string | null;
        is_graduated: boolean;
    } | null;
    alumni: AlumniProfile | null;
    clearance: ClearanceInfo;
    catalog: CatalogItem[];
    release_methods: ReleaseMethodOption[];
    summary: {
        total: number;
        open: number;
        ready_for_pickup: number;
        released: number;
    };
    credential_requests: CredentialRequestItem[];
    events: CampusEvent[];
    employment_statuses: EmploymentOption[];
    initial_tab?: string;
}

const statusBadgeVariant: Record<
    CredentialRequestItem["status"],
    "warning-light" | "info-light" | "primary-light" | "success-light" | "destructive-light" | "outline"
> = {
    pending: "warning-light",
    in_review: "info-light",
    processing: "primary-light",
    ready_for_pickup: "success-light",
    released: "success-light",
    rejected: "destructive-light",
    cancelled: "outline",
};

const PIPELINE_STEPS: Array<{ key: CredentialRequestItem["status"]; label: string }> = [
    { key: "pending", label: "Submitted" },
    { key: "in_review", label: "Reviewing" },
    { key: "processing", label: "Processing" },
    { key: "ready_for_pickup", label: "Ready" },
    { key: "released", label: "Released" },
];

function stepIndexFor(status: CredentialRequestItem["status"]): number {
    return PIPELINE_STEPS.findIndex((s) => s.key === status);
}

export default function StudentServicesPage({
    user,
    student,
    alumni,
    clearance,
    catalog,
    release_methods,
    summary,
    credential_requests,
    events,
    employment_statuses,
    initial_tab = "credentials",
}: StudentServicesPageProps) {
    const pageProps = usePage<{ status?: string | null; flash?: { status?: string; error?: string } }>().props;
    const isGraduated = Boolean(student?.is_graduated);

    const validTabs = isGraduated ? ["credentials", "career", "events"] : ["credentials", "events"];
    const resolvedInitialTab = validTabs.includes(initial_tab) ? initial_tab : "credentials";
    const [activeTab, setActiveTab] = useState<string>(resolvedInitialTab);

    const [requestDialogOpen, setRequestDialogOpen] = useState(false);
    const [selectedCatalog, setSelectedCatalog] = useState<CatalogItem | null>(catalog[0] ?? null);
    const [detailRequest, setDetailRequest] = useState<CredentialRequestItem | null>(null);
    const [rsvpBusyId, setRsvpBusyId] = useState<number | null>(null);
    const [cancellingId, setCancellingId] = useState<number | null>(null);

    const credentialForm = useForm({
        credential_type: catalog[0]?.key ?? "official_tor",
        copies: 1,
        purpose: catalog[0]?.default_purpose ?? "",
        release_method: release_methods[0]?.value ?? "campus_pickup",
        student_notes: "",
    });

    const careerForm = useForm({
        employment_status:
            alumni?.employment_status && alumni.employment_status !== "not_applicable"
                ? alumni.employment_status
                : "employed",
        employer_name: alumni?.employer_name ?? "",
        employment_date: alumni?.employment_date ?? "",
        employed_by_institution: Boolean(alumni?.employed_by_institution),
    });

    useEffect(() => {
        const msg = pageProps.status ?? pageProps.flash?.status;
        if (msg) {
            toast.success(msg);
        }
        if (pageProps.flash?.error) {
            toast.error(pageProps.flash.error);
        }
    }, [pageProps.status, pageProps.flash?.status, pageProps.flash?.error]);

    const openRequestFor = (item: CatalogItem) => {
        setSelectedCatalog(item);
        credentialForm.clearErrors();
        credentialForm.setData({
            credential_type: item.key,
            copies: 1,
            purpose: item.default_purpose,
            release_method: release_methods[0]?.value ?? "campus_pickup",
            student_notes: "",
        });
        setRequestDialogOpen(true);
    };

    const submitCredentialRequest = (e: React.FormEvent) => {
        e.preventDefault();
        credentialForm.post("/student/services/credentials", {
            preserveScroll: true,
            onSuccess: () => {
                setRequestDialogOpen(false);
                credentialForm.reset("student_notes");
            },
        });
    };

    const cancelRequest = (item: CredentialRequestItem) => {
        setCancellingId(item.id);
        router.delete(`/student/services/credentials/${item.id}`, {
            preserveScroll: true,
            onFinish: () => {
                setCancellingId(null);
                setDetailRequest(null);
            },
        });
    };

    const submitCareerProfile = (e: React.FormEvent) => {
        e.preventDefault();
        careerForm.patch("/student/services/career", {
            preserveScroll: true,
        });
    };

    const toggleRsvp = (event: CampusEvent) => {
        setRsvpBusyId(event.id);
        router.post(
            `/student/services/events/${event.id}/rsvp`,
            { response: event.is_attending ? "not_attending" : "attending" },
            {
                preserveScroll: true,
                onFinish: () => setRsvpBusyId(null),
            },
        );
    };

    const selectedEmploymentOption = employment_statuses.find((o) => o.value === careerForm.data.employment_status);
    const isUnemployedSelected = careerForm.data.employment_status === "unemployed";

    return (
        <StudentLayout user={user}>
            <Head title={isGraduated ? "Alumni & Registrar Services" : "Registrar Services & Events"} />

            <div className="mx-auto flex w-full max-w-6xl flex-col gap-6 p-4 pb-24 sm:p-6 md:pb-8">
                {/* Header Hero */}
                <Card className="border-border/60 overflow-hidden shadow-xs">
                    <CardContent className="flex flex-col gap-5 p-5 sm:p-6">
                        <div className="flex flex-col justify-between gap-4 md:flex-row md:items-start">
                            <div className="space-y-2">
                                <div className="flex flex-wrap items-center gap-2">
                                    <Badge variant={isGraduated ? "primary-light" : "outline"} className="gap-1.5">
                                        {isGraduated ? <GraduationCap className="size-3.5" /> : <FileBadge className="size-3.5" />}
                                        {isGraduated
                                            ? alumni?.year_graduated
                                                ? `Alumni · Class of ${alumni.year_graduated}`
                                                : "Alumni Services"
                                            : "Student & Registrar Services"}
                                    </Badge>
                                    <Badge
                                        variant={clearance.is_cleared ? "success-light" : "warning-light"}
                                        className="gap-1.5"
                                    >
                                        {clearance.is_cleared ? (
                                            <ShieldCheck className="size-3.5" />
                                        ) : (
                                            <AlertCircle className="size-3.5" />
                                        )}
                                        {clearance.label}
                                    </Badge>
                                    {summary.ready_for_pickup > 0 && (
                                        <Badge variant="success-light" className="gap-1.5">
                                            <CheckCircle2 className="size-3.5" />
                                            {summary.ready_for_pickup} Ready for Pickup
                                        </Badge>
                                    )}
                                </div>

                                <h1 className="text-foreground text-2xl font-bold tracking-tight sm:text-3xl">
                                    {isGraduated ? "Alumni & Registrar Services" : "Registrar Services & Events"}
                                </h1>
                                <p className="text-muted-foreground max-w-2xl text-sm leading-relaxed">
                                    {isGraduated
                                        ? "Request official academic credentials, keep your graduate tracer profile up to date, and RSVP for campus & alumni events."
                                        : "Request official Registrar certifications, track processing status in real time, and RSVP for upcoming campus events."}
                                </p>
                                {isGraduated && (alumni?.graduation_term_label || alumni?.honors_received) && (
                                    <div className="text-muted-foreground flex flex-wrap items-center gap-x-4 gap-y-1 pt-1 text-xs">
                                        {student?.program && (
                                            <span className="text-foreground font-medium">{student.program}</span>
                                        )}
                                        {alumni.graduation_term_label && <span>{alumni.graduation_term_label}</span>}
                                        {alumni.honors_received && (
                                            <span className="inline-flex items-center gap-1 font-medium text-amber-600 dark:text-amber-400">
                                                <Award className="size-3.5" />
                                                {alumni.honors_received}
                                            </span>
                                        )}
                                    </div>
                                )}
                            </div>

                            {/* Quick Navigation Shortcuts */}
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    render={<Link href="/student/documents" />}
                                    nativeButton={false}
                                    variant="outline"
                                    size="sm"
                                    className="gap-1.5"
                                >
                                    <FileText className="size-4" />
                                    Documents Vault
                                </Button>
                                <Button
                                    render={<Link href="/student/tuition" />}
                                    nativeButton={false}
                                    variant="outline"
                                    size="sm"
                                    className="gap-1.5"
                                >
                                    <Receipt className="size-4" />
                                    Finance &amp; SOAs
                                </Button>
                                <Button
                                    render={<Link href="/student/id-card/view" />}
                                    nativeButton={false}
                                    variant="outline"
                                    size="sm"
                                    className="gap-1.5"
                                >
                                    <IdCard className="size-4" />
                                    {isGraduated ? "Alumni Pass" : "Digital ID"}
                                </Button>
                                <Button
                                    render={<Link href="/student/help" />}
                                    nativeButton={false}
                                    variant="outline"
                                    size="sm"
                                    className="gap-1.5"
                                >
                                    <HelpCircle className="size-4" />
                                    Help Desk
                                </Button>
                            </div>
                        </div>

                        {!clearance.is_cleared && (
                            <div className="flex flex-col justify-between gap-3 rounded-xl border border-amber-500/30 bg-amber-500/8 px-4 py-3 text-sm sm:flex-row sm:items-center">
                                <div className="flex items-start gap-2.5">
                                    <AlertCircle className="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400" />
                                    <div className="space-y-0.5">
                                        <p className="font-medium text-amber-900 dark:text-amber-200">
                                            Financial or office clearance needed before final release
                                        </p>
                                        <p className="text-xs text-amber-800/80 dark:text-amber-300/80">
                                            You may still submit credential requests now. Settle{" "}
                                            {clearance.unpaid_balance_formatted
                                                ? `your ${clearance.unpaid_balance_formatted} remaining balance`
                                                : "any active holds"}{" "}
                                            before claiming documents at the Registrar counter.
                                        </p>
                                    </div>
                                </div>
                                <Button
                                    render={<Link href="/student/tuition" />}
                                    nativeButton={false}
                                    size="sm"
                                    variant="outline"
                                    className="shrink-0"
                                >
                                    Review Finance
                                </Button>
                            </div>
                        )}
                    </CardContent>
                </Card>

                {/* Main Service Tabs */}
                <Tabs value={activeTab} onValueChange={(value) => setActiveTab(String(value))} className="space-y-5">
                    <TabsList
                        className={cn(
                            "grid w-full sm:flex sm:w-fit",
                            isGraduated ? "grid-cols-3" : "grid-cols-2",
                        )}
                    >
                        <TabsTab value="credentials" className="gap-1.5 text-xs sm:text-sm">
                            <FileCheck2 className="size-3.5 shrink-0 sm:size-4" />
                            <span className="sm:hidden">Credentials</span>
                            <span className="hidden sm:inline">Official Credentials</span>
                            {summary.open > 0 && (
                                <Badge variant="primary-light" size="xs" className="ml-0.5">
                                    {summary.open}
                                </Badge>
                            )}
                        </TabsTab>
                        {isGraduated && (
                            <TabsTab value="career" className="gap-1.5 text-xs sm:text-sm">
                                <Briefcase className="size-3.5 shrink-0 sm:size-4" />
                                <span className="sm:hidden">Career</span>
                                <span className="hidden sm:inline">Career &amp; Tracer</span>
                            </TabsTab>
                        )}
                        <TabsTab value="events" className="gap-1.5 text-xs sm:text-sm">
                            <Calendar className="size-3.5 shrink-0 sm:size-4" />
                            <span className="sm:hidden">Events</span>
                            <span className="hidden sm:inline">Campus &amp; Alumni Events</span>
                            {events.length > 0 && (
                                <Badge variant="outline" size="xs" className="ml-0.5">
                                    {events.length}
                                </Badge>
                            )}
                        </TabsTab>
                    </TabsList>

                    {/* TAB 1: OFFICIAL REGISTRAR CREDENTIALS */}
                    <TabsPanel value="credentials" className="space-y-6">
                        <div className="flex flex-col gap-6">
                        {/* Request Catalog (moves below active tracker when user already has requests) */}
                        <section className={cn("space-y-3", credential_requests.length > 0 && "order-2")}>
                            <div className="flex flex-col justify-between gap-2 sm:flex-row sm:items-end">
                                <div>
                                    <h2 className="text-base font-semibold tracking-tight">Request an Official Credential</h2>
                                    <p className="text-muted-foreground text-xs">
                                        Select a Registrar document below to submit an official processing request.
                                    </p>
                                </div>
                            </div>

                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                {catalog.map((item) => (
                                    <Card
                                        key={item.key}
                                        className="border-border/60 hover:border-primary/40 flex flex-col justify-between transition-colors"
                                    >
                                        <CardHeader className="pb-2">
                                            <div className="flex items-start justify-between gap-2">
                                                <CardTitle className="text-sm font-semibold leading-snug">
                                                    {item.label}
                                                </CardTitle>
                                            </div>
                                            <CardDescription className="text-xs leading-relaxed">
                                                {item.description}
                                            </CardDescription>
                                        </CardHeader>
                                        <CardContent className="flex items-center justify-between gap-2 pt-2">
                                            <span className="text-muted-foreground inline-flex items-center gap-1 text-[11px]">
                                                <Clock className="size-3.5" />
                                                {item.estimated_turnaround}
                                            </span>
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                disabled={!student}
                                                onClick={() => openRequestFor(item)}
                                                className="gap-1"
                                            >
                                                <Plus className="size-3.5" />
                                                Request
                                            </Button>
                                        </CardContent>
                                    </Card>
                                ))}
                            </div>
                        </section>

                        {/* My Credential Requests Tracker (prioritized on top whenever requests exist) */}
                        <section className={cn("space-y-3", credential_requests.length > 0 && "order-1")}>
                            <div className="flex items-center justify-between">
                                <div>
                                    <h2 className="text-base font-semibold tracking-tight">My Credential Requests</h2>
                                    <p className="text-muted-foreground text-xs">
                                        Track live processing updates, Registrar pickup notes, and reference numbers.
                                    </p>
                                </div>
                                <Badge variant="outline" className="tabular-nums">
                                    {summary.total} {summary.total === 1 ? "request" : "requests"}
                                </Badge>
                            </div>

                            {credential_requests.length === 0 ? (
                                <Card className="border-dashed">
                                    <CardContent className="flex flex-col items-center justify-center gap-2 py-10 text-center">
                                        <FileBadge className="text-muted-foreground/60 size-8" />
                                        <p className="text-sm font-medium">No credential requests yet</p>
                                        <p className="text-muted-foreground max-w-sm text-xs">
                                            Choose any official document above to submit a request directly to the Office of the Registrar.
                                        </p>
                                    </CardContent>
                                </Card>
                            ) : (
                                <div className="space-y-3">
                                    {credential_requests.map((req) => {
                                        const activeStep = stepIndexFor(req.status);
                                        const isTerminalFailure = req.status === "rejected" || req.status === "cancelled";

                                        return (
                                            <Card key={req.id} className="border-border/60">
                                                <CardContent className="space-y-4 p-4 sm:p-5">
                                                    <div className="flex flex-col justify-between gap-3 sm:flex-row sm:items-start">
                                                        <div className="space-y-1">
                                                            <div className="flex flex-wrap items-center gap-2">
                                                                <span className="bg-muted text-foreground rounded px-2 py-0.5 font-mono text-xs font-semibold">
                                                                    {req.reference_number}
                                                                </span>
                                                                <Badge variant={statusBadgeVariant[req.status]}>
                                                                    {req.status_label}
                                                                </Badge>
                                                                <span className="text-muted-foreground text-xs">
                                                                    {req.copies} {req.copies === 1 ? "copy" : "copies"} · {req.release_method_label}
                                                                </span>
                                                            </div>
                                                            <h3 className="text-foreground text-base font-semibold">
                                                                {req.credential_label}
                                                            </h3>
                                                            <p className="text-muted-foreground text-xs">
                                                                Purpose: {req.purpose} · Requested {req.created_at_label}
                                                            </p>
                                                        </div>

                                                        <div className="flex shrink-0 flex-wrap items-center gap-2">
                                                            <Button
                                                                size="sm"
                                                                variant="outline"
                                                                onClick={() => setDetailRequest(req)}
                                                            >
                                                                Details
                                                            </Button>
                                                            {req.can_cancel && (
                                                                <Button
                                                                    size="sm"
                                                                    variant="ghost"
                                                                    disabled={cancellingId === req.id}
                                                                    onClick={() => cancelRequest(req)}
                                                                    className="text-destructive hover:text-destructive"
                                                                >
                                                                    {cancellingId === req.id ? (
                                                                        <Loader2 className="size-3.5 animate-spin" />
                                                                    ) : (
                                                                        "Cancel"
                                                                    )}
                                                                </Button>
                                                            )}
                                                        </div>
                                                    </div>

                                                    {/* Progress Pipeline */}
                                                    {!isTerminalFailure && (
                                                        <div className="grid grid-cols-5 gap-1.5">
                                                            {PIPELINE_STEPS.map((step, index) => {
                                                                const completed = activeStep >= index;
                                                                const current = activeStep === index;
                                                                return (
                                                                    <div key={step.key} className="space-y-1">
                                                                        <div
                                                                            className={cn(
                                                                                "h-1.5 rounded-full transition-colors",
                                                                                completed
                                                                                    ? "bg-primary"
                                                                                    : "bg-muted",
                                                                            )}
                                                                        />
                                                                        <p
                                                                            className={cn(
                                                                                "truncate text-[11px]",
                                                                                current
                                                                                    ? "text-foreground font-semibold"
                                                                                    : completed
                                                                                      ? "text-muted-foreground font-medium"
                                                                                      : "text-muted-foreground/60",
                                                                            )}
                                                                        >
                                                                            {step.label}
                                                                        </p>
                                                                    </div>
                                                                );
                                                            })}
                                                        </div>
                                                    )}

                                                    {/* Registrar Notes / Pickup Instructions / Fee */}
                                                    {(req.pickup_instructions || req.registrar_notes || req.fee_amount_formatted || req.expected_release_label) && (
                                                        <div className="bg-muted/40 border-border/50 space-y-1.5 rounded-lg border px-3.5 py-2.5 text-xs">
                                                            <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                                                                {req.expected_release_label && (
                                                                    <span className="inline-flex items-center gap-1 font-medium">
                                                                        <Calendar className="size-3.5 text-primary" />
                                                                        Est. Release: {req.expected_release_label}
                                                                    </span>
                                                                )}
                                                                {req.fee_amount_formatted && (
                                                                    <span className="inline-flex items-center gap-1 font-medium">
                                                                        <CreditCard className="size-3.5 text-primary" />
                                                                        Fee: {req.fee_amount_formatted}
                                                                        {req.or_number ? ` (OR #${req.or_number})` : ""}
                                                                    </span>
                                                                )}
                                                            </div>
                                                            {req.pickup_instructions && (
                                                                <p className="text-foreground font-medium">
                                                                    Pickup instructions: {req.pickup_instructions}
                                                                </p>
                                                            )}
                                                            {req.registrar_notes && (
                                                                <p className="text-muted-foreground">
                                                                    Registrar note: {req.registrar_notes}
                                                                </p>
                                                            )}
                                                        </div>
                                                    )}
                                                </CardContent>
                                            </Card>
                                        );
                                    })}
                                </div>
                            )}
                        </section>
                        </div>
                    </TabsPanel>

                    {/* TAB 2: GRADUATE CAREER & TRACER PROFILE */}
                    {isGraduated && (
                        <TabsPanel value="career" className="space-y-4">
                            <Card className="border-border/60">
                                <CardHeader>
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div>
                                            <CardTitle className="text-lg">Graduate Career &amp; Tracer Profile</CardTitle>
                                            <CardDescription>
                                                Keep your employment and further-study status updated for institutional accreditation and alumni engagement.
                                            </CardDescription>
                                        </div>
                                        {alumni?.employment_status_label && (
                                            <Badge variant="primary-light">{alumni.employment_status_label}</Badge>
                                        )}
                                    </div>
                                </CardHeader>
                                <CardContent>
                                    <form onSubmit={submitCareerProfile} className="space-y-4">
                                        <div className="grid gap-4 sm:grid-cols-2">
                                            <div className="space-y-1.5">
                                                <Label htmlFor="employment_status">Current Career Status</Label>
                                                <Select
                                                    value={careerForm.data.employment_status}
                                                    onValueChange={(value) => careerForm.setData("employment_status", value)}
                                                >
                                                    <SelectTrigger id="employment_status">
                                                        <SelectValue placeholder="Select employment status" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {employment_statuses.map((opt) => (
                                                            <SelectItem key={opt.value} value={opt.value}>
                                                                {opt.label}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                                {selectedEmploymentOption && (
                                                    <p className="text-muted-foreground text-xs">
                                                        {selectedEmploymentOption.description}
                                                    </p>
                                                )}
                                                {careerForm.errors.employment_status && (
                                                    <p className="text-destructive text-xs">{careerForm.errors.employment_status}</p>
                                                )}
                                            </div>

                                            {!isUnemployedSelected && (
                                                <div className="space-y-1.5">
                                                    <Label htmlFor="employment_date">
                                                        {careerForm.data.employment_status === "further_study"
                                                            ? "Program Start Date"
                                                            : "Employment Start Date"}
                                                    </Label>
                                                    <Input
                                                        id="employment_date"
                                                        type="date"
                                                        max={new Date().toISOString().split("T")[0]}
                                                        value={careerForm.data.employment_date}
                                                        onChange={(e) => careerForm.setData("employment_date", e.target.value)}
                                                    />
                                                    {careerForm.errors.employment_date && (
                                                        <p className="text-destructive text-xs">{careerForm.errors.employment_date}</p>
                                                    )}
                                                </div>
                                            )}
                                        </div>

                                        {!isUnemployedSelected && (
                                            <div className="space-y-1.5">
                                                <Label htmlFor="employer_name">
                                                    {careerForm.data.employment_status === "further_study"
                                                        ? "University / Graduate School / Training Institution"
                                                        : "Employer / Company / Business Name"}
                                                </Label>
                                                <Input
                                                    id="employer_name"
                                                    value={careerForm.data.employer_name}
                                                    onChange={(e) => careerForm.setData("employer_name", e.target.value)}
                                                    placeholder="e.g. Acme Technologies Inc."
                                                />
                                                {careerForm.errors.employer_name && (
                                                    <p className="text-destructive text-xs">{careerForm.errors.employer_name}</p>
                                                )}
                                            </div>
                                        )}

                                        {selectedEmploymentOption?.is_employed && (
                                            <label className="border-border/60 flex cursor-pointer items-center gap-3 rounded-lg border p-3 text-sm">
                                                <input
                                                    type="checkbox"
                                                    className="accent-primary size-4 rounded"
                                                    checked={careerForm.data.employed_by_institution}
                                                    onChange={(e) =>
                                                        careerForm.setData("employed_by_institution", e.target.checked)
                                                    }
                                                />
                                                <div>
                                                    <p className="font-medium">Employed by our institution</p>
                                                    <p className="text-muted-foreground text-xs">
                                                        Check this if you currently work on campus as faculty or staff.
                                                    </p>
                                                </div>
                                            </label>
                                        )}

                                        <div className="flex items-center justify-end gap-2 pt-2">
                                            <Button type="submit" disabled={careerForm.processing}>
                                                {careerForm.processing && <Loader2 className="mr-1.5 size-4 animate-spin" />}
                                                Save Career Profile
                                            </Button>
                                        </div>
                                    </form>
                                </CardContent>
                            </Card>
                        </TabsPanel>
                    )}

                    {/* TAB 3: CAMPUS & ALUMNI EVENTS */}
                    <TabsPanel value="events" className="space-y-4">
                        {events.length === 0 ? (
                            <Card className="border-dashed">
                                <CardContent className="flex flex-col items-center justify-center gap-2 py-12 text-center">
                                    <Calendar className="text-muted-foreground/60 size-8" />
                                    <p className="text-sm font-medium">No upcoming campus or alumni events</p>
                                    <p className="text-muted-foreground max-w-sm text-xs">
                                        When upcoming homecomings, career fairs, or campus gatherings are posted, you can RSVP here.
                                    </p>
                                </CardContent>
                            </Card>
                        ) : (
                            <div className="grid gap-4 md:grid-cols-2">
                                {events.map((event) => {
                                    const isFull =
                                        event.max_attendees !== null &&
                                        event.attendees_count >= event.max_attendees &&
                                        !event.is_attending;

                                    return (
                                        <Card key={event.id} className="border-border/60 flex flex-col justify-between">
                                            <CardHeader className="pb-3">
                                                <div className="flex items-center justify-between gap-2">
                                                    <Badge variant="outline">{event.category}</Badge>
                                                    {event.is_attending && (
                                                        <Badge variant="success-light" className="gap-1">
                                                            <CheckCircle2 className="size-3" />
                                                            Going
                                                        </Badge>
                                                    )}
                                                </div>
                                                <CardTitle className="pt-1 text-base leading-snug">{event.title}</CardTitle>
                                                {event.description && (
                                                    <CardDescription className="line-clamp-3 text-xs leading-relaxed">
                                                        {event.description}
                                                    </CardDescription>
                                                )}
                                            </CardHeader>
                                            <CardContent className="space-y-4">
                                                <div className="text-muted-foreground space-y-1.5 text-xs">
                                                    <div className="flex items-center gap-2">
                                                        <Calendar className="size-3.5 shrink-0" />
                                                        <span>
                                                            {event.date_label} · {event.time_label}
                                                        </span>
                                                    </div>
                                                    <div className="flex items-center gap-2">
                                                        <MapPin className="size-3.5 shrink-0" />
                                                        <span>{event.location}</span>
                                                    </div>
                                                    <div className="flex items-center gap-2">
                                                        <Users className="size-3.5 shrink-0" />
                                                        <span>
                                                            {event.attendees_count} attending
                                                            {event.max_attendees ? ` / ${event.max_attendees} seats` : ""}
                                                        </span>
                                                    </div>
                                                </div>

                                                <div className="flex justify-end">
                                                    <Button
                                                        size="sm"
                                                        variant={event.is_attending ? "outline" : "default"}
                                                        disabled={rsvpBusyId === event.id || isFull}
                                                        onClick={() => toggleRsvp(event)}
                                                        className="gap-1.5"
                                                    >
                                                        {rsvpBusyId === event.id ? (
                                                            <Loader2 className="size-3.5 animate-spin" />
                                                        ) : event.is_attending ? (
                                                            <XCircle className="size-3.5" />
                                                        ) : (
                                                            <CheckCircle2 className="size-3.5" />
                                                        )}
                                                        {isFull
                                                            ? "Event Full"
                                                            : event.is_attending
                                                              ? "Cancel RSVP"
                                                              : "RSVP to Event"}
                                                    </Button>
                                                </div>
                                            </CardContent>
                                        </Card>
                                    );
                                })}
                            </div>
                        )}
                    </TabsPanel>
                </Tabs>
            </div>

            {/* New Credential Request Dialog */}
            <Dialog open={requestDialogOpen} onOpenChange={setRequestDialogOpen}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader className="text-left">
                        <DialogTitle>Request {selectedCatalog?.short_label ?? "Official Credential"}</DialogTitle>
                        <DialogDescription>
                            {selectedCatalog?.description ?? "Submit an official processing request to the Office of the Registrar."}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitCredentialRequest} className="space-y-4">
                        <div className="grid gap-3 sm:grid-cols-3">
                            <div className="space-y-1.5 sm:col-span-2">
                                <Label htmlFor="credential_type">Credential</Label>
                                <Select
                                    value={credentialForm.data.credential_type}
                                    onValueChange={(value) => {
                                        const found = catalog.find((c) => c.key === value) ?? null;
                                        setSelectedCatalog(found);
                                        credentialForm.setData("credential_type", value);
                                        if (found && !credentialForm.data.purpose) {
                                            credentialForm.setData("purpose", found.default_purpose);
                                        }
                                    }}
                                >
                                    <SelectTrigger id="credential_type">
                                        <SelectValue placeholder="Choose credential" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {catalog.map((c) => (
                                            <SelectItem key={c.key} value={c.key}>
                                                {c.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="copies">Copies</Label>
                                <Input
                                    id="copies"
                                    type="number"
                                    min={1}
                                    max={10}
                                    value={credentialForm.data.copies}
                                    onChange={(e) =>
                                        credentialForm.setData("copies", Math.max(1, Math.min(10, Number(e.target.value) || 1)))
                                    }
                                />
                            </div>
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="purpose">Purpose</Label>
                            <Input
                                id="purpose"
                                required
                                value={credentialForm.data.purpose}
                                onChange={(e) => credentialForm.setData("purpose", e.target.value)}
                                placeholder="e.g. Employment, PRC Board Exam, Graduate School"
                            />
                            {credentialForm.errors.purpose && (
                                <p className="text-destructive text-xs">{credentialForm.errors.purpose}</p>
                            )}
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="release_method">Preferred Release Method</Label>
                            <Select
                                value={credentialForm.data.release_method}
                                onValueChange={(value) => credentialForm.setData("release_method", value)}
                            >
                                <SelectTrigger id="release_method">
                                    <SelectValue placeholder="Select release method" />
                                </SelectTrigger>
                                <SelectContent>
                                    {release_methods.map((method) => (
                                        <SelectItem key={method.value} value={method.value}>
                                            {method.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="student_notes">Additional Instructions (Optional)</Label>
                            <Textarea
                                id="student_notes"
                                rows={3}
                                value={credentialForm.data.student_notes}
                                onChange={(e) => credentialForm.setData("student_notes", e.target.value)}
                                placeholder="Special remarks, sealed envelope request, authorized representative name, or mailing address..."
                            />
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setRequestDialogOpen(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={credentialForm.processing}>
                                {credentialForm.processing && <Loader2 className="mr-1.5 size-4 animate-spin" />}
                                Submit Request
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Request Detail & Timeline Dialog */}
            <Dialog open={Boolean(detailRequest)} onOpenChange={(open) => !open && setDetailRequest(null)}>
                <DialogContent className="sm:max-w-lg">
                    {detailRequest && (
                        <>
                            <DialogHeader className="text-left">
                                <div className="flex items-center gap-2">
                                    <span className="bg-muted rounded px-2 py-0.5 font-mono text-xs font-semibold">
                                        {detailRequest.reference_number}
                                    </span>
                                    <Badge variant={statusBadgeVariant[detailRequest.status]}>
                                        {detailRequest.status_label}
                                    </Badge>
                                </div>
                                <DialogTitle className="pt-1">{detailRequest.credential_label}</DialogTitle>
                                <DialogDescription>
                                    {detailRequest.copies} {detailRequest.copies === 1 ? "copy" : "copies"} ·{" "}
                                    {detailRequest.release_method_label}
                                </DialogDescription>
                            </DialogHeader>

                            <div className="space-y-3 text-sm">
                                <div className="grid grid-cols-2 gap-3 rounded-lg border p-3 text-xs">
                                    <div>
                                        <p className="text-muted-foreground">Purpose</p>
                                        <p className="font-medium">{detailRequest.purpose}</p>
                                    </div>
                                    <div>
                                        <p className="text-muted-foreground">Turnaround</p>
                                        <p className="font-medium">{detailRequest.estimated_turnaround}</p>
                                    </div>
                                    {detailRequest.expected_release_label && (
                                        <div>
                                            <p className="text-muted-foreground">Expected Release</p>
                                            <p className="font-medium">{detailRequest.expected_release_label}</p>
                                        </div>
                                    )}
                                    {detailRequest.fee_amount_formatted && (
                                        <div>
                                            <p className="text-muted-foreground">Assessed Fee / OR</p>
                                            <p className="font-medium">
                                                {detailRequest.fee_amount_formatted}
                                                {detailRequest.or_number ? ` · OR #${detailRequest.or_number}` : ""}
                                            </p>
                                        </div>
                                    )}
                                </div>

                                {detailRequest.student_notes && (
                                    <div className="space-y-1 text-xs">
                                        <p className="text-muted-foreground font-medium">Your Notes</p>
                                        <p className="bg-muted/40 rounded-lg p-2.5">{detailRequest.student_notes}</p>
                                    </div>
                                )}

                                {detailRequest.pickup_instructions && (
                                    <div className="space-y-1 text-xs">
                                        <p className="font-medium text-emerald-700 dark:text-emerald-300">Pickup Instructions</p>
                                        <p className="rounded-lg border border-emerald-500/30 bg-emerald-500/8 p-2.5">
                                            {detailRequest.pickup_instructions}
                                        </p>
                                    </div>
                                )}

                                {detailRequest.registrar_notes && (
                                    <div className="space-y-1 text-xs">
                                        <p className="text-muted-foreground font-medium">Registrar Notes</p>
                                        <p className="bg-muted/40 rounded-lg p-2.5">{detailRequest.registrar_notes}</p>
                                    </div>
                                )}

                                {detailRequest.history.length > 0 && (
                                    <div className="space-y-2 pt-1">
                                        <p className="text-muted-foreground text-xs font-semibold uppercase tracking-wide">
                                            Activity Timeline
                                        </p>
                                        <div className="space-y-2 border-l pl-3">
                                            {detailRequest.history.map((entry, idx) => (
                                                <div key={idx} className="text-xs">
                                                    <p className="font-medium">
                                                        {entry.label}
                                                        {entry.actor_name ? (
                                                            <span className="text-muted-foreground font-normal"> · {entry.actor_name}</span>
                                                        ) : null}
                                                    </p>
                                                    {entry.note && <p className="text-muted-foreground">{entry.note}</p>}
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}
                            </div>

                            <DialogFooter>
                                {detailRequest.can_cancel && (
                                    <Button
                                        variant="destructive"
                                        size="sm"
                                        disabled={cancellingId === detailRequest.id}
                                        onClick={() => cancelRequest(detailRequest)}
                                    >
                                        Cancel Request
                                    </Button>
                                )}
                                <Button variant="outline" size="sm" onClick={() => setDetailRequest(null)}>
                                    Close
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </StudentLayout>
    );
}
