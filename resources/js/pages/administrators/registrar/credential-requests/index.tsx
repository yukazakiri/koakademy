import AdminLayout from "@/components/administrators/admin-layout";
import { Badge } from "@/components/reui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent } from "@/components/ui/card";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import type { User } from "@/types/user";
import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    AlertCircle,
    Calendar,
    CheckCircle2,
    Clock,
    CreditCard,
    FileBadge,
    GraduationCap,
    Loader2,
    RotateCcw,
    Search,
    ShieldCheck,
    SlidersHorizontal,
    UserRound,
} from "lucide-react";
import { useEffect, useState } from "react";
import { toast } from "sonner";

type CatalogItem = {
    key: string;
    label: string;
    short_label: string;
};

type StatusOption = {
    value: string;
    label: string;
};

type HistoryEntry = {
    status: string;
    label: string;
    actor_name?: string;
    note?: string;
    at?: string;
};

type AdminCredentialRequestRow = {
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
    clearance_status: "cleared" | "balance_due" | "hold_active" | string;
    unpaid_balance_formatted: string | null;
    active_holds_snapshot: number;
    fee_amount: number | null;
    fee_amount_formatted: string | null;
    or_number: string | null;
    registrar_notes: string | null;
    pickup_instructions: string | null;
    reviewer_name: string | null;
    expected_release_at: string | null;
    expected_release_label: string | null;
    created_at_label: string;
    history: HistoryEntry[];
    student: {
        id: number;
        student_number: string;
        name: string;
        email: string | null;
        program: string | null;
        status: string;
        is_graduated: boolean;
        year_graduated: number | null;
    } | null;
};

interface Props {
    user: User;
    currency: string;
    requests: {
        data: AdminCredentialRequestRow[];
        links: Array<{ url: string | null; label: string; active: boolean }>;
        total: number;
    };
    summary: {
        total: number;
        open: number;
        pending: number;
        in_review: number;
        processing: number;
        ready_for_pickup: number;
        released: number;
        rejected: number;
    };
    filters: {
        search?: string;
        status?: string;
        credential_type?: string;
        clearance?: string;
    };
    catalog: CatalogItem[];
    statuses: StatusOption[];
    staff_statuses: StatusOption[];
}

const statusBadgeVariant: Record<
    AdminCredentialRequestRow["status"],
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

export default function AdministratorCredentialRequestsIndex({
    user,
    currency,
    requests,
    summary,
    filters,
    catalog,
    statuses,
    staff_statuses,
}: Props) {
    const pageProps = usePage<{ status?: string | null; flash?: { status?: string; error?: string } }>().props;
    const [search, setSearch] = useState(String(filters.search ?? ""));
    const [selectedRequest, setSelectedRequest] = useState<AdminCredentialRequestRow | null>(null);

    const manageForm = useForm({
        status: "in_review",
        fee_amount: "",
        or_number: "",
        expected_release_at: "",
        pickup_instructions: "",
        registrar_notes: "",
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

    function applyFilter(key: string, value: string) {
        const nextQuery = {
            ...filters,
            search: search || undefined,
            [key]: value === "all" ? undefined : value,
        };
        router.get("/administrators/document-requests", nextQuery, {
            preserveState: true,
            replace: true,
        });
    }

    function submitSearch(e: React.FormEvent) {
        e.preventDefault();
        router.get(
            "/administrators/document-requests",
            { ...filters, search: search || undefined },
            { preserveState: true, replace: true },
        );
    }

    function resetFilters() {
        setSearch("");
        router.get("/administrators/document-requests", {}, { preserveState: true, replace: true });
    }

    function openManageDialog(row: AdminCredentialRequestRow) {
        setSelectedRequest(row);
        manageForm.clearErrors();
        const defaultNextStatus =
            row.status === "pending"
                ? "processing"
                : row.status === "in_review"
                  ? "processing"
                  : row.status === "processing"
                    ? "ready_for_pickup"
                    : row.status === "ready_for_pickup"
                      ? "released"
                      : row.status === "cancelled"
                        ? "pending"
                        : row.status;

        manageForm.setData({
            status: defaultNextStatus,
            fee_amount: row.fee_amount !== null ? String(row.fee_amount) : "",
            or_number: row.or_number ?? "",
            expected_release_at: row.expected_release_at ?? "",
            pickup_instructions: row.pickup_instructions ?? "",
            registrar_notes: row.registrar_notes ?? "",
        });
    }

    function submitUpdate(e: React.FormEvent) {
        e.preventDefault();
        if (!selectedRequest) return;

        manageForm.patch(`/administrators/document-requests/${selectedRequest.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                setSelectedRequest(null);
            },
        });
    }

    const hasActiveFilters = Boolean(filters.search || filters.status || filters.credential_type || filters.clearance);

    return (
        <AdminLayout user={user} title="Document Requests">
            <Head title="Registrar · Document & Credential Requests" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6">
                {/* Page Header */}
                <header className="flex flex-col justify-between gap-4 border-b pb-5 md:flex-row md:items-end">
                    <div className="space-y-1">
                        <Badge variant="primary-light" className="gap-1.5 tracking-wider uppercase">
                            <FileBadge className="size-3.5" />
                            Office of the Registrar
                        </Badge>
                        <h1 className="text-2xl font-bold tracking-tight sm:text-3xl">Document &amp; Credential Requests</h1>
                        <p className="text-muted-foreground max-w-3xl text-sm">
                            Review, process, and release official student and alumni credential requests (TOR, Diploma, Good Moral,
                            Graduation Certificates, and CHED CAV). Status updates automatically notify the student on Web and Mobile.
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            render={<Link href="/administrators/students?status=graduated" />}
                            nativeButton={false}
                            variant="outline"
                            size="sm"
                            className="gap-1.5"
                        >
                            <GraduationCap className="size-4" />
                            Alumni &amp; Tracer Directory
                        </Button>
                    </div>
                </header>

                {/* Clickable KPI Filter Row */}
                <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <button
                        type="button"
                        onClick={() => applyFilter("status", filters.status === "pending" ? "all" : "pending")}
                        className="text-left focus:outline-none"
                    >
                        <Card
                            className={`hover:border-primary/45 h-full p-4 transition-colors ${
                                filters.status === "pending" ? "border-primary ring-primary/20 ring-2" : ""
                            }`}
                        >
                            <div className="flex items-center justify-between">
                                <span className="text-muted-foreground text-xs font-medium">Pending Review</span>
                                <Badge variant="warning-light">New</Badge>
                            </div>
                            <p className="mt-2 text-2xl font-bold tabular-nums">{summary.pending}</p>
                            <p className="text-muted-foreground mt-0.5 text-xs">Awaiting Registrar intake</p>
                        </Card>
                    </button>

                    <button
                        type="button"
                        onClick={() => applyFilter("status", filters.status === "processing" ? "all" : "processing")}
                        className="text-left focus:outline-none"
                    >
                        <Card
                            className={`hover:border-primary/45 h-full p-4 transition-colors ${
                                filters.status === "processing" ? "border-primary ring-primary/20 ring-2" : ""
                            }`}
                        >
                            <div className="flex items-center justify-between">
                                <span className="text-muted-foreground text-xs font-medium">In Processing</span>
                                <Badge variant="primary-light">Active</Badge>
                            </div>
                            <p className="mt-2 text-2xl font-bold tabular-nums">{summary.in_review + summary.processing}</p>
                            <p className="text-muted-foreground mt-0.5 text-xs">Being prepared &amp; verified</p>
                        </Card>
                    </button>

                    <button
                        type="button"
                        onClick={() => applyFilter("status", filters.status === "ready_for_pickup" ? "all" : "ready_for_pickup")}
                        className="text-left focus:outline-none"
                    >
                        <Card
                            className={`hover:border-primary/45 h-full p-4 transition-colors ${
                                filters.status === "ready_for_pickup" ? "border-primary ring-primary/20 ring-2" : ""
                            }`}
                        >
                            <div className="flex items-center justify-between">
                                <span className="text-muted-foreground text-xs font-medium">Ready for Pickup</span>
                                <Badge variant="success-light">Ready</Badge>
                            </div>
                            <p className="mt-2 text-2xl font-bold tabular-nums">{summary.ready_for_pickup}</p>
                            <p className="text-muted-foreground mt-0.5 text-xs">Waiting for student claim</p>
                        </Card>
                    </button>

                    <button
                        type="button"
                        onClick={() => applyFilter("status", filters.status === "released" ? "all" : "released")}
                        className="text-left focus:outline-none"
                    >
                        <Card
                            className={`hover:border-primary/45 h-full p-4 transition-colors ${
                                filters.status === "released" ? "border-primary ring-primary/20 ring-2" : ""
                            }`}
                        >
                            <div className="flex items-center justify-between">
                                <span className="text-muted-foreground text-xs font-medium">Released</span>
                                <Badge variant="outline">{summary.total} total</Badge>
                            </div>
                            <p className="mt-2 text-2xl font-bold tabular-nums">{summary.released}</p>
                            <p className="text-muted-foreground mt-0.5 text-xs">Completed &amp; claimed</p>
                        </Card>
                    </button>
                </div>

                {/* Filters Toolbar */}
                <Card className="p-4">
                    <div className="flex flex-col gap-3 xl:flex-row xl:items-center xl:justify-between">
                        <form onSubmit={submitSearch} className="flex min-w-0 flex-1 items-center gap-2">
                            <div className="relative min-w-0 flex-1">
                                <Search className="text-muted-foreground absolute top-1/2 left-2.5 size-4 -translate-y-1/2" />
                                <Input
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Search reference #, student, ID, or OR #..."
                                    className="pl-8"
                                />
                            </div>
                            <Button type="submit" variant="secondary" size="sm">
                                Search
                            </Button>
                        </form>

                        <div className="flex flex-wrap items-center gap-2">
                            <Select value={filters.status ?? "all"} onValueChange={(v) => applyFilter("status", v)}>
                                <SelectTrigger className="w-[148px]">
                                    <SelectValue placeholder="All Statuses" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All Statuses</SelectItem>
                                    <SelectItem value="open">All Open ({summary.open})</SelectItem>
                                    {statuses.map((s) => (
                                        <SelectItem key={s.value} value={s.value}>
                                            {s.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>

                            <Select
                                value={filters.credential_type ?? "all"}
                                onValueChange={(v) => applyFilter("credential_type", v)}
                            >
                                <SelectTrigger className="w-[162px]">
                                    <SelectValue placeholder="All Credentials" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All Credentials</SelectItem>
                                    {catalog.map((c) => (
                                        <SelectItem key={c.key} value={c.key}>
                                            {c.short_label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>

                            <Select value={filters.clearance ?? "all"} onValueChange={(v) => applyFilter("clearance", v)}>
                                <SelectTrigger className="w-[145px]">
                                    <SelectValue placeholder="All Clearance" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All Clearance</SelectItem>
                                    <SelectItem value="cleared">Cleared</SelectItem>
                                    <SelectItem value="balance_due">Balance Due</SelectItem>
                                    <SelectItem value="hold_active">Hold Active</SelectItem>
                                </SelectContent>
                            </Select>

                            {hasActiveFilters && (
                                <Button variant="ghost" size="sm" onClick={resetFilters} className="gap-1">
                                    <RotateCcw className="size-3.5" />
                                    Reset
                                </Button>
                            )}
                        </div>
                    </div>
                </Card>

                {/* Request List */}
                {requests.data.length === 0 ? (
                    <Card className="border-dashed">
                        <CardContent className="flex flex-col items-center justify-center gap-2 py-14 text-center">
                            <FileBadge className="text-muted-foreground/50 size-10" />
                            <p className="text-base font-semibold">No credential requests match your filters</p>
                            <p className="text-muted-foreground max-w-md text-sm">
                                Student and alumni requests submitted from the Student Portal or KoAkademy Mobile appear here automatically.
                            </p>
                        </CardContent>
                    </Card>
                ) : (
                    <div className="space-y-3">
                        {requests.data.map((row) => (
                            <Card key={row.id} className="border-border/60 transition-colors hover:border-primary/35">
                                <CardContent className="flex flex-col justify-between gap-4 p-4 sm:p-5 lg:flex-row lg:items-center">
                                    <div className="min-w-0 flex-1 space-y-2">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="bg-muted rounded px-2 py-0.5 font-mono text-xs font-semibold">
                                                {row.reference_number}
                                            </span>
                                            <Badge variant={statusBadgeVariant[row.status]}>{row.status_label}</Badge>
                                            {row.clearance_status === "cleared" ? (
                                                <Badge variant="success-light" className="gap-1">
                                                    <ShieldCheck className="size-3" />
                                                    Cleared
                                                </Badge>
                                            ) : row.clearance_status === "hold_active" ? (
                                                <Badge variant="destructive-light" className="gap-1">
                                                    <AlertCircle className="size-3" />
                                                    Hold Active ({row.active_holds_snapshot})
                                                </Badge>
                                            ) : (
                                                <Badge variant="warning-light" className="gap-1">
                                                    <AlertCircle className="size-3" />
                                                    Balance Due {row.unpaid_balance_formatted ?? ""}
                                                </Badge>
                                            )}
                                            {row.student?.is_graduated && (
                                                <Badge variant="outline" className="gap-1">
                                                    <GraduationCap className="size-3" />
                                                    Alumni{row.student.year_graduated ? ` · ${row.student.year_graduated}` : ""}
                                                </Badge>
                                            )}
                                        </div>

                                        <div>
                                            <h3 className="text-foreground text-base font-semibold">
                                                {row.credential_label}{" "}
                                                <span className="text-muted-foreground font-normal">
                                                    ({row.copies} {row.copies === 1 ? "copy" : "copies"})
                                                </span>
                                            </h3>
                                            <div className="text-muted-foreground mt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
                                                {row.student && (
                                                    <Link
                                                        href={`/administrators/students/${row.student.id}`}
                                                        className="text-foreground hover:text-primary inline-flex items-center gap-1 font-medium underline-offset-4 hover:underline"
                                                    >
                                                        <UserRound className="size-3.5" />
                                                        {row.student.name} ({row.student.student_number})
                                                    </Link>
                                                )}
                                                {row.student?.program && <span>{row.student.program}</span>}
                                                <span>{row.release_method_label}</span>
                                                <span className="inline-flex items-center gap-1">
                                                    <Clock className="size-3" />
                                                    {row.created_at_label}
                                                </span>
                                            </div>
                                        </div>

                                        <p className="text-muted-foreground text-xs">
                                            <span className="text-foreground font-medium">Purpose:</span> {row.purpose}
                                            {row.student_notes ? ` · Note: ${row.student_notes}` : ""}
                                        </p>

                                        {(row.fee_amount_formatted || row.expected_release_label || row.pickup_instructions) && (
                                            <div className="text-muted-foreground flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
                                                {row.expected_release_label && (
                                                    <span className="inline-flex items-center gap-1">
                                                        <Calendar className="size-3.5" />
                                                        Release: {row.expected_release_label}
                                                    </span>
                                                )}
                                                {row.fee_amount_formatted && (
                                                    <span className="inline-flex items-center gap-1">
                                                        <CreditCard className="size-3.5" />
                                                        {row.fee_amount_formatted}
                                                        {row.or_number ? ` (OR #${row.or_number})` : ""}
                                                    </span>
                                                )}
                                                {row.pickup_instructions && (
                                                    <span className="text-foreground font-medium">
                                                        Pickup: {row.pickup_instructions}
                                                    </span>
                                                )}
                                            </div>
                                        )}
                                    </div>

                                    <div className="flex shrink-0 items-center gap-2">
                                        <Button
                                            size="sm"
                                            variant={row.status === "pending" || row.status === "ready_for_pickup" ? "default" : "outline"}
                                            onClick={() => openManageDialog(row)}
                                            className="gap-1.5"
                                        >
                                            <SlidersHorizontal className="size-3.5" />
                                            Manage
                                        </Button>
                                    </div>
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                )}

                {/* Pagination */}
                {requests.links.length > 3 && (
                    <div className="flex flex-wrap items-center justify-center gap-1.5 pt-2">
                        {requests.links.map((link, idx) =>
                            link.url ? (
                                <Button
                                    key={idx}
                                    render={<Link href={link.url} preserveScroll />}
                                    nativeButton={false}
                                    size="sm"
                                    variant={link.active ? "default" : "outline"}
                                >
                                    <span dangerouslySetInnerHTML={{ __html: link.label }} />
                                </Button>
                            ) : (
                                <Button key={idx} size="sm" variant="ghost" disabled>
                                    <span dangerouslySetInnerHTML={{ __html: link.label }} />
                                </Button>
                            ),
                        )}
                    </div>
                )}
            </div>

            {/* Manage Credential Request Dialog */}
            <Dialog open={Boolean(selectedRequest)} onOpenChange={(open) => !open && setSelectedRequest(null)}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                    {selectedRequest && (
                        <>
                            <DialogHeader className="text-left">
                                <div className="flex items-center gap-2">
                                    <span className="bg-muted rounded px-2 py-0.5 font-mono text-xs font-semibold">
                                        {selectedRequest.reference_number}
                                    </span>
                                    <Badge variant={statusBadgeVariant[selectedRequest.status]}>
                                        {selectedRequest.status_label}
                                    </Badge>
                                </div>
                                <DialogTitle className="pt-1">{selectedRequest.credential_label}</DialogTitle>
                                <DialogDescription>
                                    {selectedRequest.student?.name ?? "Student"} ({selectedRequest.student?.student_number ?? "—"}) ·{" "}
                                    {selectedRequest.copies} {selectedRequest.copies === 1 ? "copy" : "copies"} ·{" "}
                                    {selectedRequest.release_method_label}
                                </DialogDescription>
                            </DialogHeader>

                            <form onSubmit={submitUpdate} className="space-y-4">
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="space-y-1.5">
                                        <Label htmlFor="admin_status">Workflow Status</Label>
                                        <Select
                                            value={manageForm.data.status}
                                            onValueChange={(value) => manageForm.setData("status", value)}
                                        >
                                            <SelectTrigger id="admin_status">
                                                <SelectValue placeholder="Select status" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {staff_statuses.map((s) => (
                                                    <SelectItem key={s.value} value={s.value}>
                                                        {s.label}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label htmlFor="expected_release_at">Expected Release Date</Label>
                                        <Input
                                            id="expected_release_at"
                                            type="date"
                                            value={manageForm.data.expected_release_at}
                                            onChange={(e) => manageForm.setData("expected_release_at", e.target.value)}
                                        />
                                    </div>
                                </div>

                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="space-y-1.5">
                                        <Label htmlFor="fee_amount">Processing Fee ({currency})</Label>
                                        <Input
                                            id="fee_amount"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={manageForm.data.fee_amount}
                                            onChange={(e) => manageForm.setData("fee_amount", e.target.value)}
                                            placeholder="0.00"
                                        />
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label htmlFor="or_number">Official Receipt (OR) Number</Label>
                                        <Input
                                            id="or_number"
                                            value={manageForm.data.or_number}
                                            onChange={(e) => manageForm.setData("or_number", e.target.value)}
                                            placeholder="e.g. OR-2026-1042"
                                        />
                                    </div>
                                </div>

                                <div className="space-y-1.5">
                                    <Label htmlFor="pickup_instructions">Pickup / Release Instructions (Visible to Student)</Label>
                                    <Textarea
                                        id="pickup_instructions"
                                        rows={2}
                                        value={manageForm.data.pickup_instructions}
                                        onChange={(e) => manageForm.setData("pickup_instructions", e.target.value)}
                                        placeholder="e.g. Claim at Registrar Window 2, Mon–Fri 8:00 AM–4:30 PM. Bring valid photo ID."
                                    />
                                </div>

                                <div className="space-y-1.5">
                                    <Label htmlFor="registrar_notes">Registrar Remarks</Label>
                                    <Textarea
                                        id="registrar_notes"
                                        rows={2}
                                        value={manageForm.data.registrar_notes}
                                        onChange={(e) => manageForm.setData("registrar_notes", e.target.value)}
                                        placeholder="Notes on verification, clearance, or decline reason..."
                                    />
                                </div>

                                {selectedRequest.history.length > 0 && (
                                    <div className="space-y-2 border-t pt-3">
                                        <p className="text-muted-foreground text-xs font-semibold uppercase tracking-wide">
                                            Audit Timeline
                                        </p>
                                        <div className="space-y-1.5 border-l pl-3 text-xs">
                                            {selectedRequest.history.map((entry, idx) => (
                                                <div key={idx}>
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

                                <DialogFooter>
                                    <Button type="button" variant="outline" onClick={() => setSelectedRequest(null)}>
                                        Cancel
                                    </Button>
                                    <Button type="submit" disabled={manageForm.processing} className="gap-1.5">
                                        {manageForm.processing ? (
                                            <Loader2 className="size-4 animate-spin" />
                                        ) : (
                                            <CheckCircle2 className="size-4" />
                                        )}
                                        Save &amp; Notify Student
                                    </Button>
                                </DialogFooter>
                            </form>
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
