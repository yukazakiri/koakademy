import AdminLayout from "@/components/administrators/admin-layout";
import { Badge } from "@/components/reui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import type { User } from "@/types/user";
import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    Calendar,
    Loader2,
    MapPin,
    Pencil,
    Plus,
    RotateCcw,
    Search,
    Trash2,
    Users,
} from "lucide-react";
import { useEffect, useState } from "react";
import { toast } from "sonner";

type AttendeeRow = {
    id: number;
    name: string;
    email: string | null;
    responded_at: string | null;
};

type AdminEventRow = {
    id: number;
    title: string;
    description: string;
    category: string;
    location: string;
    start_datetime: string | null;
    end_datetime: string | null;
    date_label: string;
    is_all_day: boolean;
    max_attendees: number | null;
    requires_rsvp: boolean;
    status: string;
    visibility: string;
    attendees_count: number;
    creator_name: string | null;
    attendees: AttendeeRow[];
};

interface Props {
    user: User;
    events: {
        data: AdminEventRow[];
        links: Array<{ url: string | null; label: string; active: boolean }>;
        total: number;
    };
    summary: {
        total: number;
        upcoming: number;
        alumni_events: number;
        total_rsvps: number;
    };
    filters: {
        search?: string;
        visibility?: string;
        status?: string;
    };
}

function defaultStartLocal(): string {
    const d = new Date();
    d.setDate(d.getDate() + 3);
    d.setHours(9, 0, 0, 0);
    return d.toISOString().slice(0, 16);
}

function defaultEndLocal(): string {
    const d = new Date();
    d.setDate(d.getDate() + 3);
    d.setHours(12, 0, 0, 0);
    return d.toISOString().slice(0, 16);
}

export default function AdministratorEventsIndex({ user, events, summary, filters }: Props) {
    const pageProps = usePage<{ status?: string | null; flash?: { status?: string; error?: string } }>().props;
    const [search, setSearch] = useState(String(filters.search ?? ""));
    const [editorOpen, setEditorOpen] = useState(false);
    const [editingEvent, setEditingEvent] = useState<AdminEventRow | null>(null);
    const [attendeesEvent, setAttendeesEvent] = useState<AdminEventRow | null>(null);
    const [pendingDeleteEvent, setPendingDeleteEvent] = useState<AdminEventRow | null>(null);
    const [deletingId, setDeletingId] = useState<number | null>(null);

    const eventForm = useForm({
        title: "",
        description: "",
        category: "Alumni",
        location: "Main Auditorium",
        start_datetime: defaultStartLocal(),
        end_datetime: defaultEndLocal(),
        max_attendees: "",
        requires_rsvp: true,
        status: "active",
        visibility: "public",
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

    function openCreate() {
        setEditingEvent(null);
        eventForm.clearErrors();
        eventForm.setData({
            title: "",
            description: "",
            category: "Alumni",
            location: "Main Auditorium",
            start_datetime: defaultStartLocal(),
            end_datetime: defaultEndLocal(),
            max_attendees: "150",
            requires_rsvp: true,
            status: "active",
            visibility: "public",
        });
        setEditorOpen(true);
    }

    function openEdit(row: AdminEventRow) {
        setEditingEvent(row);
        eventForm.clearErrors();
        eventForm.setData({
            title: row.title,
            description: row.description,
            category: row.category,
            location: row.location,
            start_datetime: row.start_datetime ?? defaultStartLocal(),
            end_datetime: row.end_datetime ?? defaultEndLocal(),
            max_attendees: row.max_attendees !== null ? String(row.max_attendees) : "",
            requires_rsvp: row.requires_rsvp,
            status: row.status,
            visibility: row.visibility,
        });
        setEditorOpen(true);
    }

    function submitEvent(e: React.FormEvent) {
        e.preventDefault();
        if (editingEvent) {
            eventForm.put(`/administrators/events/${editingEvent.id}`, {
                preserveScroll: true,
                onSuccess: () => setEditorOpen(false),
            });
        } else {
            eventForm.post("/administrators/events", {
                preserveScroll: true,
                onSuccess: () => setEditorOpen(false),
            });
        }
    }

    function deleteEvent(row: AdminEventRow) {
        setDeletingId(row.id);
        router.delete(`/administrators/events/${row.id}`, {
            preserveScroll: true,
            onFinish: () => {
                setDeletingId(null);
                setPendingDeleteEvent(null);
            },
        });
    }

    function applyFilter(key: string, value: string) {
        router.get(
            "/administrators/events",
            { ...filters, search: search || undefined, [key]: value === "all" ? undefined : value },
            { preserveState: true, replace: true },
        );
    }

    function submitSearch(e: React.FormEvent) {
        e.preventDefault();
        router.get(
            "/administrators/events",
            { ...filters, search: search || undefined },
            { preserveState: true, replace: true },
        );
    }

    function resetFilters() {
        setSearch("");
        router.get("/administrators/events", {}, { preserveState: true, replace: true });
    }

    const hasActiveFilters = Boolean(filters.search || filters.visibility || filters.status);

    return (
        <AdminLayout user={user} title="Events & Calendar">
            <Head title="Administrators · Campus & Alumni Events" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6">
                <header className="flex flex-col justify-between gap-4 border-b pb-5 md:flex-row md:items-end">
                    <div className="space-y-1">
                        <Badge variant="primary-light" className="gap-1.5 tracking-wider uppercase">
                            <Calendar className="size-3.5" />
                            Campus &amp; Alumni Engagement
                        </Badge>
                        <h1 className="text-2xl font-bold tracking-tight sm:text-3xl">Campus &amp; Alumni Events</h1>
                        <p className="text-muted-foreground max-w-3xl text-sm">
                            Publish campus activities, alumni homecomings, and career fairs. Events marked public, students, or alumni
                            appear immediately for RSVP in the Student Portal and KoAkademy Mobile.
                        </p>
                    </div>
                    <Button size="sm" onClick={openCreate} className="gap-1.5">
                        <Plus className="size-4" />
                        Create Event
                    </Button>
                </header>

                {/* KPI Row */}
                <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <Card className="p-4">
                        <span className="text-muted-foreground text-xs font-medium">Upcoming Events</span>
                        <p className="mt-2 text-2xl font-bold tabular-nums">{summary.upcoming}</p>
                        <p className="text-muted-foreground mt-0.5 text-xs">Active &amp; scheduled</p>
                    </Card>
                    <Card className="p-4">
                        <span className="text-muted-foreground text-xs font-medium">Confirmed RSVPs</span>
                        <p className="mt-2 text-2xl font-bold tabular-nums">{summary.total_rsvps}</p>
                        <p className="text-muted-foreground mt-0.5 text-xs">Across all events</p>
                    </Card>
                    <Card className="p-4">
                        <span className="text-muted-foreground text-xs font-medium">Alumni-Targeted</span>
                        <p className="mt-2 text-2xl font-bold tabular-nums">{summary.alumni_events}</p>
                        <p className="text-muted-foreground mt-0.5 text-xs">Dedicated alumni events</p>
                    </Card>
                    <Card className="p-4">
                        <span className="text-muted-foreground text-xs font-medium">Total Events</span>
                        <p className="mt-2 text-2xl font-bold tabular-nums">{summary.total}</p>
                        <p className="text-muted-foreground mt-0.5 text-xs">All-time calendar items</p>
                    </Card>
                </div>

                {/* Filters */}
                <Card className="p-4">
                    <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                        <form onSubmit={submitSearch} className="flex flex-1 items-center gap-2">
                            <div className="relative flex-1">
                                <Search className="text-muted-foreground absolute top-1/2 left-2.5 size-4 -translate-y-1/2" />
                                <Input
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Search events by title, venue, or category..."
                                    className="pl-8"
                                />
                            </div>
                            <Button type="submit" variant="secondary" size="sm">
                                Search
                            </Button>
                        </form>

                        <div className="flex flex-wrap items-center gap-2">
                            <Select value={filters.visibility ?? "all"} onValueChange={(v) => applyFilter("visibility", v)}>
                                <SelectTrigger className="w-[155px]">
                                    <SelectValue placeholder="All Audiences" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All Audiences</SelectItem>
                                    <SelectItem value="public">Public</SelectItem>
                                    <SelectItem value="students">Students</SelectItem>
                                    <SelectItem value="alumni">Alumni</SelectItem>
                                    <SelectItem value="staff">Staff Only</SelectItem>
                                </SelectContent>
                            </Select>

                            <Select value={filters.status ?? "all"} onValueChange={(v) => applyFilter("status", v)}>
                                <SelectTrigger className="w-[150px]">
                                    <SelectValue placeholder="All Statuses" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All Statuses</SelectItem>
                                    <SelectItem value="active">Active</SelectItem>
                                    <SelectItem value="published">Published</SelectItem>
                                    <SelectItem value="draft">Draft</SelectItem>
                                    <SelectItem value="completed">Completed</SelectItem>
                                    <SelectItem value="cancelled">Cancelled</SelectItem>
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

                {/* Events Grid */}
                {events.data.length === 0 ? (
                    <Card className="border-dashed">
                        <CardContent className="flex flex-col items-center justify-center gap-2 py-14 text-center">
                            <Calendar className="text-muted-foreground/50 size-10" />
                            <p className="text-base font-semibold">No events scheduled yet</p>
                            <p className="text-muted-foreground max-w-md text-sm">
                                Create a campus event or alumni homecoming to make it visible for student and alumni RSVPs.
                            </p>
                            <Button size="sm" variant="outline" onClick={openCreate} className="mt-2 gap-1.5">
                                <Plus className="size-4" />
                                Create First Event
                            </Button>
                        </CardContent>
                    </Card>
                ) : (
                    <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                        {events.data.map((row) => (
                            <Card key={row.id} className="border-border/60 flex flex-col justify-between">
                                <CardHeader className="pb-3">
                                    <div className="flex flex-wrap items-center justify-between gap-1.5">
                                        <div className="flex items-center gap-1.5">
                                            <Badge variant="outline">{row.category}</Badge>
                                            {row.visibility.toLowerCase() !== row.category.toLowerCase() && (
                                                <Badge variant="primary-light" className="capitalize">
                                                    {row.visibility === "all" ? "Everyone" : row.visibility}
                                                </Badge>
                                            )}
                                        </div>
                                        <Badge
                                            variant={
                                                row.status === "cancelled"
                                                    ? "destructive-light"
                                                    : row.status === "draft"
                                                      ? "warning-light"
                                                      : "success-light"
                                            }
                                            className="capitalize"
                                        >
                                            {row.status}
                                        </Badge>
                                    </div>
                                    <CardTitle className="pt-1 text-base">{row.title}</CardTitle>
                                    {row.description && (
                                        <CardDescription className="line-clamp-2 text-xs">{row.description}</CardDescription>
                                    )}
                                </CardHeader>

                                <CardContent className="space-y-4">
                                    <div className="text-muted-foreground space-y-1.5 text-xs">
                                        <div className="flex items-center gap-2">
                                            <Calendar className="size-3.5 shrink-0" />
                                            <span>{row.date_label}</span>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <MapPin className="size-3.5 shrink-0" />
                                            <span>{row.location}</span>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <Users className="size-3.5 shrink-0" />
                                            <span>
                                                {row.attendees_count} confirmed
                                                {row.max_attendees ? ` / ${row.max_attendees} seats` : ""}
                                            </span>
                                        </div>
                                    </div>

                                    <div className="flex items-center justify-between gap-2 border-t pt-3">
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            onClick={() => setAttendeesEvent(row)}
                                            className="gap-1 text-xs"
                                        >
                                            <Users className="size-3.5" />
                                            RSVPs ({row.attendees_count})
                                        </Button>

                                        <div className="flex items-center gap-1">
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                aria-label={`Edit ${row.title}`}
                                                onClick={() => openEdit(row)}
                                            >
                                                <Pencil className="size-3.5" />
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                aria-label={`Delete ${row.title}`}
                                                disabled={deletingId === row.id}
                                                onClick={() => setPendingDeleteEvent(row)}
                                                className="text-destructive hover:text-destructive"
                                            >
                                                {deletingId === row.id ? (
                                                    <Loader2 className="size-3.5 animate-spin" />
                                                ) : (
                                                    <Trash2 className="size-3.5" />
                                                )}
                                            </Button>
                                        </div>
                                    </div>
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                )}

                {events.links.length > 3 && (
                    <div className="flex flex-wrap items-center justify-center gap-1.5">
                        {events.links.map((link, idx) =>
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

            {/* Create / Edit Event Dialog */}
            <Dialog open={editorOpen} onOpenChange={setEditorOpen}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>{editingEvent ? "Edit Event" : "Create Campus or Alumni Event"}</DialogTitle>
                        <DialogDescription>
                            Published events with Public, Students, or Alumni visibility appear immediately for RSVP.
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitEvent} className="space-y-4">
                        <div className="space-y-1.5">
                            <Label htmlFor="event_title">Event Title</Label>
                            <Input
                                id="event_title"
                                required
                                value={eventForm.data.title}
                                onChange={(e) => eventForm.setData("title", e.target.value)}
                                placeholder="e.g. Grand Alumni Homecoming 2026"
                            />
                            {eventForm.errors.title && (
                                <p className="text-destructive text-xs">{eventForm.errors.title}</p>
                            )}
                        </div>

                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="event_category">Category</Label>
                                <Input
                                    id="event_category"
                                    value={eventForm.data.category}
                                    onChange={(e) => eventForm.setData("category", e.target.value)}
                                    placeholder="Alumni, Career Fair, Academic..."
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="event_location">Venue / Location</Label>
                                <Input
                                    id="event_location"
                                    value={eventForm.data.location}
                                    onChange={(e) => eventForm.setData("location", e.target.value)}
                                    placeholder="Main Auditorium"
                                />
                            </div>
                        </div>

                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="event_start">Start Date &amp; Time</Label>
                                <Input
                                    id="event_start"
                                    type="datetime-local"
                                    required
                                    value={eventForm.data.start_datetime}
                                    onChange={(e) => eventForm.setData("start_datetime", e.target.value)}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="event_end">End Date &amp; Time</Label>
                                <Input
                                    id="event_end"
                                    type="datetime-local"
                                    value={eventForm.data.end_datetime}
                                    onChange={(e) => eventForm.setData("end_datetime", e.target.value)}
                                />
                            </div>
                        </div>

                        <div className="grid gap-3 sm:grid-cols-3">
                            <div className="space-y-1.5">
                                <Label htmlFor="event_visibility">Audience</Label>
                                <Select
                                    value={eventForm.data.visibility}
                                    onValueChange={(v) => eventForm.setData("visibility", v)}
                                >
                                    <SelectTrigger id="event_visibility">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="public">Public</SelectItem>
                                        <SelectItem value="students">Students</SelectItem>
                                        <SelectItem value="alumni">Alumni</SelectItem>
                                        <SelectItem value="all">Everyone</SelectItem>
                                        <SelectItem value="staff">Staff Only</SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="event_status">Status</Label>
                                <Select
                                    value={eventForm.data.status}
                                    onValueChange={(v) => eventForm.setData("status", v)}
                                >
                                    <SelectTrigger id="event_status">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="active">Active</SelectItem>
                                        <SelectItem value="published">Published</SelectItem>
                                        <SelectItem value="upcoming">Upcoming</SelectItem>
                                        <SelectItem value="draft">Draft</SelectItem>
                                        <SelectItem value="completed">Completed</SelectItem>
                                        <SelectItem value="cancelled">Cancelled</SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="event_max">Max Seats</Label>
                                <Input
                                    id="event_max"
                                    type="number"
                                    min={1}
                                    value={eventForm.data.max_attendees}
                                    onChange={(e) => eventForm.setData("max_attendees", e.target.value)}
                                    placeholder="Unlimited"
                                />
                            </div>
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="event_description">Description</Label>
                            <Textarea
                                id="event_description"
                                rows={3}
                                value={eventForm.data.description}
                                onChange={(e) => eventForm.setData("description", e.target.value)}
                                placeholder="Share agenda, dress code, or registration details..."
                            />
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setEditorOpen(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={eventForm.processing}>
                                {eventForm.processing && <Loader2 className="mr-1.5 size-4 animate-spin" />}
                                {editingEvent ? "Save Changes" : "Publish Event"}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Attendees List Dialog */}
            <Dialog open={Boolean(attendeesEvent)} onOpenChange={(open) => !open && setAttendeesEvent(null)}>
                <DialogContent className="sm:max-w-md">
                    {attendeesEvent && (
                        <>
                            <DialogHeader>
                                <DialogTitle>{attendeesEvent.title}</DialogTitle>
                                <DialogDescription>
                                    {attendeesEvent.attendees_count} confirmed{" "}
                                    {attendeesEvent.attendees_count === 1 ? "attendee" : "attendees"}
                                </DialogDescription>
                            </DialogHeader>

                            {attendeesEvent.attendees.length === 0 ? (
                                <p className="text-muted-foreground py-6 text-center text-sm">No RSVPs yet.</p>
                            ) : (
                                <div className="max-h-72 divide-y overflow-y-auto rounded-lg border">
                                    {attendeesEvent.attendees.map((att) => (
                                        <div key={att.id} className="flex items-center justify-between gap-2 px-3 py-2 text-xs">
                                            <div className="min-w-0">
                                                <p className="truncate font-medium">{att.name}</p>
                                                {att.email && <p className="text-muted-foreground truncate">{att.email}</p>}
                                            </div>
                                            {att.responded_at && (
                                                <span className="text-muted-foreground shrink-0">{att.responded_at}</span>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}

                            <DialogFooter>
                                <Button variant="outline" size="sm" onClick={() => setAttendeesEvent(null)}>
                                    Close
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>
            {/* Delete Event Confirmation Dialog */}
            <Dialog open={Boolean(pendingDeleteEvent)} onOpenChange={(open) => !open && setPendingDeleteEvent(null)}>
                <DialogContent className="sm:max-w-md">
                    {pendingDeleteEvent && (
                        <>
                            <DialogHeader className="text-left">
                                <DialogTitle>Delete event?</DialogTitle>
                                <DialogDescription>
                                    Are you sure you want to delete &ldquo;{pendingDeleteEvent.title}&rdquo;?
                                    {pendingDeleteEvent.attendees_count > 0
                                        ? ` This event currently has ${pendingDeleteEvent.attendees_count} confirmed ${
                                              pendingDeleteEvent.attendees_count === 1 ? "RSVP" : "RSVPs"
                                          }.`
                                        : ""}
                                </DialogDescription>
                            </DialogHeader>
                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={deletingId === pendingDeleteEvent.id}
                                    onClick={() => setPendingDeleteEvent(null)}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="sm"
                                    disabled={deletingId === pendingDeleteEvent.id}
                                    onClick={() => deleteEvent(pendingDeleteEvent)}
                                >
                                    {deletingId === pendingDeleteEvent.id && (
                                        <Loader2 className="mr-1.5 size-3.5 animate-spin" />
                                    )}
                                    Delete Event
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
