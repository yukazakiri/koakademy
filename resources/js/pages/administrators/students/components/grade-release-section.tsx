import {
    publish,
    retryNotifications,
    unpublish,
    clearance as updateClearance,
} from "@/actions/App/Http/Controllers/AdministratorGradeReleaseController";
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from "@/components/ui/alert-dialog";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Label } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Textarea } from "@/components/ui/textarea";
import { useForm } from "@inertiajs/react";
import { AlertTriangle, ArrowRight, CheckCircle2, Eye, EyeOff, Lock, RotateCcw, ShieldAlert, Zap } from "lucide-react";
import { useEffect, useState } from "react";
import { toast } from "sonner";
import type { GradeReleasePeriod, StudentDetail } from "../types";

export function GradePublishDialog({
    studentId,
    period,
    force,
    onClose,
}: {
    studentId: number;
    period: GradeReleasePeriod | null;
    force: boolean;
    onClose: () => void;
}) {
    const publishForm = useForm<{
        school_year: string;
        semester: number;
        correction_reason: string;
        force: boolean;
        period?: string;
    }>({
        school_year: "",
        semester: 1,
        correction_reason: "",
        force: false,
    });

    useEffect(() => {
        if (period) {
            publishForm.setData({
                school_year: period.school_year,
                semester: period.semester,
                correction_reason: "",
                force,
            });
            publishForm.clearErrors();
        }
    }, [period, force]);

    const gradedCount = period ? (period.graded ?? Math.max(0, period.total - period.missing)) : 0;
    const isBlockedByHold = Boolean(period?.blocked_by_hold);
    const isBlockedByClearance = Boolean(period?.clearance_required && !period.clearance?.is_cleared);
    const pendingChanges = period?.pending_changes ?? [];

    return (
        <AlertDialog open={period !== null} onOpenChange={(open) => !open && onClose()}>
            <AlertDialogContent className="sm:max-w-lg">
                <AlertDialogHeader>
                    <AlertDialogTitle>
                        {force
                            ? "Force publish available grades?"
                            : period?.published_at
                              ? "Publish grade updates?"
                              : "Publish these grades?"}
                    </AlertDialogTitle>
                    <AlertDialogDescription>
                        {force ? (
                            <>
                                Only the <strong>{gradedCount}</strong> of <strong>{period?.total ?? 0}</strong> enrolled subject(s) with an
                                admin-entered grade for {period?.school_year}, semester {period?.semester}, will be released.{" "}
                            </>
                        ) : (
                            <>
                                Grades for {period?.school_year}, semester {period?.semester}, will be posted.{" "}
                            </>
                        )}
                        {isBlockedByHold
                            ? "They remain hidden while an active grade-release hold is on this student; notification is deferred until the hold is resolved."
                            : isBlockedByClearance
                              ? "They remain hidden until the student is cleared; notification is deferred until then."
                              : "They will be visible to the student immediately, and a notification will be sent through supported configured channels."}
                    </AlertDialogDescription>
                </AlertDialogHeader>

                {pendingChanges.length > 0 && (
                    <div className="bg-muted/40 space-y-2 rounded-lg border p-3 text-xs">
                        <p className="font-semibold">Changes the student will see ({pendingChanges.length})</p>
                        <div className="max-h-40 space-y-1.5 overflow-y-auto pr-1">
                            {pendingChanges.map((change) => (
                                <div
                                    key={change.subject_enrollment_id}
                                    className="bg-background flex items-center justify-between gap-2 rounded border px-2.5 py-1.5"
                                >
                                    <span className="truncate font-medium">{change.label}</span>
                                    <span className="flex shrink-0 items-center gap-1.5 font-mono">
                                        <span className="text-muted-foreground line-through">{change.old_grade ?? "Hidden"}</span>
                                        <ArrowRight className="text-muted-foreground h-3 w-3" />
                                        <span className="text-foreground font-bold">{change.new_grade ?? "Hidden"}</span>
                                    </span>
                                </div>
                            ))}
                        </div>
                    </div>
                )}

                {force && period && period.missing > 0 && (
                    <div className="rounded-lg border border-amber-500/35 bg-amber-500/10 p-3 text-xs text-amber-900 dark:text-amber-200">
                        <div className="flex items-center gap-1.5 font-semibold">
                            <AlertTriangle className="h-3.5 w-3.5 shrink-0" />
                            <span>
                                {period.missing} subject{period.missing === 1 ? "" : "s"} still missing a grade
                            </span>
                        </div>
                        <p className="mt-1 opacity-90">
                            The student will continue to see these subjects as <strong>In Progress</strong> until an admin enters their grade and
                            republishes:
                        </p>
                        {period.missing_items.length > 0 && (
                            <p className="mt-1 font-mono text-[11px]">{period.missing_items.join(", ")}</p>
                        )}
                    </div>
                )}

                {(period?.needs_correction_reason || Boolean(publishForm.errors.correction_reason)) && (
                    <div className="flex flex-col gap-2">
                        <Label htmlFor="grade-correction-reason">Reason for update / correction</Label>
                        <Textarea
                            id="grade-correction-reason"
                            placeholder="e.g. Added remaining subject grades or corrected final grade"
                            value={publishForm.data.correction_reason}
                            onChange={(event) => publishForm.setData("correction_reason", event.target.value)}
                        />
                        {publishForm.errors.correction_reason && (
                            <p className="text-destructive text-sm" role="alert">
                                {publishForm.errors.correction_reason}
                            </p>
                        )}
                    </div>
                )}
                {publishForm.errors.period && <p className="text-destructive text-sm">{publishForm.errors.period}</p>}
                <AlertDialogFooter>
                    <AlertDialogCancel disabled={publishForm.processing}>Cancel</AlertDialogCancel>
                    <AlertDialogAction
                        disabled={publishForm.processing}
                        onClick={(event) => {
                            event.preventDefault();
                            publishForm.post(publish.url(studentId), {
                                preserveScroll: true,
                                onSuccess: () => {
                                    onClose();
                                    toast.success(
                                        force
                                            ? `Grades force-published (${gradedCount}/${period?.total ?? 0} subjects).`
                                            : "Grades published.",
                                    );
                                },
                                onError: () => toast.error("Grades could not be published."),
                            });
                        }}
                    >
                        {force ? `Force publish (${gradedCount}/${period?.total ?? 0})` : period?.published_at ? "Publish changes" : "Publish grades"}
                    </AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}

export function GradeReleaseSection({ student }: { student: StudentDetail }) {
    const [editing, setEditing] = useState<GradeReleasePeriod | null>(null);
    const [publishing, setPublishing] = useState<{ period: GradeReleasePeriod; force: boolean } | null>(null);
    const [unpublishing, setUnpublishing] = useState<GradeReleasePeriod | null>(null);
    const clearanceForm = useForm({ school_year: "", semester: 1, is_cleared: false, remarks: "" });
    const unpublishForm = useForm<{ school_year: string; semester: number; reason: string; period?: string }>({
        school_year: "",
        semester: 1,
        reason: "",
    });
    const retryForm = useForm({ school_year: "", semester: 1 });
    const requiresPublish = student.grade_release_settings?.require_publish ?? true;
    const allowsPartialPublish = student.grade_release_settings?.allow_partial_publish ?? true;
    const enforcesGradeHolds = student.grade_release_settings?.enforce_grade_holds ?? true;
    const gradeBlockingHolds = enforcesGradeHolds ? (student.active_holds ?? []).filter((hold) => hold.blocks_grade_release) : [];

    if (!student.can_view_grade_release) {
        return (
            <Card>
                <CardHeader>
                    <CardTitle>Grade release and clearance</CardTitle>
                    <CardDescription>You do not have permission to view grade-release clearance.</CardDescription>
                </CardHeader>
            </Card>
        );
    }

    const edit = (period: GradeReleasePeriod) => {
        clearanceForm.setData({
            school_year: period.school_year,
            semester: period.semester,
            is_cleared: period.clearance?.is_cleared ?? false,
            remarks: period.clearance?.remarks ?? "",
        });
        clearanceForm.clearErrors();
        setEditing(period);
    };

    const confirmPublish = (period: GradeReleasePeriod, force = false) => {
        setPublishing({ period, force });
    };

    const confirmUnpublish = (period: GradeReleasePeriod) => {
        unpublishForm.setData({
            school_year: period.school_year,
            semester: period.semester,
            reason: "",
        });
        unpublishForm.clearErrors();
        setUnpublishing(period);
    };

    return (
        <>
            <Card>
                <CardHeader>
                    <CardTitle>Grade release and clearance</CardTitle>
                    <CardDescription>
                        Only admin-entered subject grades are visible to students (class results are ignored).{" "}
                        {requiresPublish
                            ? "Staff must publish (or force publish) grades before students see them. "
                            : "Direct visibility mode is enabled — students immediately see admin-entered grades without manual publishing. "}
                        Students{" "}
                        {student.grade_release_clearance_required
                            ? "must be cleared to view current and future semester finals (past semesters do not require clearance)."
                            : "do not require clearance."}
                    </CardDescription>
                </CardHeader>
                <CardContent className="flex flex-col gap-4">
                    {!requiresPublish && (
                        <div className="rounded-lg border border-emerald-500/30 bg-emerald-500/10 p-3 text-xs text-emerald-900 dark:text-emerald-200">
                            <div className="flex items-center gap-1.5 font-semibold">
                                <CheckCircle2 className="h-4 w-4 shrink-0" />
                                <span>Direct grade visibility mode is active</span>
                            </div>
                            <p className="mt-1 opacity-90">
                                Manual publishing and force publishing are disabled in{" "}
                                <a href="/administrators/system-management/grading" className="underline underline-offset-2">
                                    System Management → Grading Policy
                                </a>
                                . Any grade entered by an admin on a subject enrollment is immediately visible to the student once clearance
                                {enforcesGradeHolds ? " and holds" : ""} allow it.
                            </p>
                        </div>
                    )}
                    {gradeBlockingHolds.length > 0 && (
                        <div className="rounded-lg border border-rose-500/35 bg-rose-500/10 p-3 text-xs text-rose-800 dark:text-rose-200">
                            <div className="flex items-center gap-1.5 font-semibold">
                                <ShieldAlert className="h-4 w-4 shrink-0" />
                                <span>
                                    {gradeBlockingHolds.length} active hold{gradeBlockingHolds.length === 1 ? "" : "s"} blocking student grade
                                    visibility
                                </span>
                            </div>
                            <p className="mt-1 opacity-90">
                                {gradeBlockingHolds.map((hold) => `${hold.title} (${hold.office_label})`).join(" · ")}. Posted grades remain hidden
                                from this student until all blocking grade-release holds are released.
                            </p>
                        </div>
                    )}

                    {student.grade_release_periods.length === 0 && <p className="text-muted-foreground text-sm">No semesters have been recorded.</p>}
                    {student.grade_release_periods.map((period) => {
                        const isDirectMode = period.direct_visibility ?? !requiresPublish;
                        const blockedByHold = Boolean(period.blocked_by_hold);
                        const blockedByClearance = period.clearance_required && !period.clearance?.is_cleared;
                        const blocked = blockedByHold || blockedByClearance;
                        const graded = period.graded ?? Math.max(0, period.total - period.missing);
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
                                className="flex flex-col gap-3 border-b pb-4 last:border-0 last:pb-0"
                            >
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="font-medium">
                                        {period.school_year} · Semester {period.semester}
                                    </span>
                                    {period.is_current && <Badge variant="outline">Current</Badge>}
                                    <Badge variant={period.clearance?.is_cleared ? "default" : "secondary"}>
                                        {period.clearance ? (period.clearance.is_cleared ? "Cleared" : "Not cleared") : "No clearance record"}
                                    </Badge>
                                    {isDirectMode ? (
                                        graded === 0 ? (
                                            <Badge variant="secondary" className="gap-1">
                                                <EyeOff className="h-3 w-3" />
                                                No grades yet
                                            </Badge>
                                        ) : blockedByHold ? (
                                            <Badge variant="destructive" className="gap-1">
                                                <ShieldAlert className="h-3 w-3" />
                                                Blocked by hold
                                            </Badge>
                                        ) : blockedByClearance ? (
                                            <Badge
                                                variant="secondary"
                                                className="gap-1 border-amber-500/30 bg-amber-500/15 text-amber-700 dark:text-amber-300"
                                            >
                                                <Lock className="h-3 w-3" />
                                                Awaiting clearance ({graded}/{period.total} ready)
                                            </Badge>
                                        ) : (
                                            <Badge className="gap-1 bg-emerald-600 text-white hover:bg-emerald-700">
                                                <Eye className="h-3 w-3" />
                                                Visible directly ({graded}/{period.total})
                                            </Badge>
                                        )
                                    ) : period.published_at ? (
                                        blockedByHold ? (
                                            <Badge variant="destructive" className="gap-1">
                                                <ShieldAlert className="h-3 w-3" />
                                                Posted · Blocked by hold
                                            </Badge>
                                        ) : blockedByClearance ? (
                                            <Badge
                                                variant="secondary"
                                                className="gap-1 border-amber-500/30 bg-amber-500/15 text-amber-700 dark:text-amber-300"
                                            >
                                                <Lock className="h-3 w-3" />
                                                Posted · Awaiting clearance
                                            </Badge>
                                        ) : (
                                            <Badge className="gap-1 bg-emerald-600 text-white hover:bg-emerald-700">
                                                <Eye className="h-3 w-3" />
                                                Visible to student ({publishedGraded}/{period.total})
                                            </Badge>
                                        )
                                    ) : (
                                        <Badge variant="secondary" className="gap-1">
                                            <EyeOff className="h-3 w-3" />
                                            Draft · Hidden from student
                                        </Badge>
                                    )}
                                    {period.is_partial_release && (
                                        <Badge variant="outline" className="border-amber-500/40 text-amber-700 dark:text-amber-300">
                                            Partial release
                                        </Badge>
                                    )}
                                    {period.published_at && period.has_changes && (
                                        <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300">
                                            Unpublished changes
                                        </Badge>
                                    )}
                                </div>
                                <div className="text-muted-foreground flex flex-col gap-1 text-sm">
                                    <span>
                                        {graded}/{period.total} enrolled subjects have an admin-entered grade
                                        {period.published_at && !blocked ? ` · Student currently sees ${publishedGraded}/${period.total}.` : "."}
                                    </span>
                                    {period.missing_items.length > 0 && <span>Missing grades: {period.missing_items.join(", ")}</span>}
                                    {period.clearance?.cleared_by && (
                                        <span>
                                            Cleared by {period.clearance.cleared_by}
                                            {period.clearance.cleared_at ? ` on ${new Date(period.clearance.cleared_at).toLocaleString()}` : ""}
                                        </span>
                                    )}
                                    {period.clearance?.remarks && <span>Remarks: {period.clearance.remarks}</span>}
                                    {period.published_at && (
                                        <span>
                                            Last published {new Date(period.published_at).toLocaleString()} · Revision {period.revision}
                                            {period.is_legacy_baseline ? " (legacy baseline)" : ""}
                                        </span>
                                    )}
                                    {period.notification_status && (
                                        <span>
                                            Notification: email {period.notification_status.mail}, in-app {period.notification_status.database}.
                                        </span>
                                    )}
                                    {blockedByHold && (
                                        <span className="text-rose-700 dark:text-rose-300">
                                            An active student hold is blocking grade visibility for this student.
                                        </span>
                                    )}
                                    {!blockedByHold && blockedByClearance && (
                                        <span className="text-amber-700 dark:text-amber-300">
                                            Clearance is required before the student can view posted grades for this semester.
                                        </span>
                                    )}
                                    {period.notification_status?.warnings?.map((warning) => (
                                        <span key={warning}>{warning}</span>
                                    ))}
                                </div>
                                {period.events.length > 0 && (
                                    <details className="text-sm">
                                        <summary className="cursor-pointer font-medium">Recent activity</summary>
                                        <ul className="text-muted-foreground mt-2 flex flex-col gap-1">
                                            {period.events.map((event) => (
                                                <li key={event.id}>
                                                    {event.event === "published"
                                                        ? event.forced
                                                            ? `Grades force-published (revision ${event.revision}${
                                                                  event.graded_count != null && event.total_count != null
                                                                      ? ` · ${event.graded_count}/${event.total_count} subjects`
                                                                      : ""
                                                              })`
                                                            : `Grades published (revision ${event.revision})`
                                                        : event.event === "unpublished"
                                                          ? `Grade release retracted (revision ${event.revision})`
                                                          : event.event === "clearance_granted"
                                                            ? "Clearance granted"
                                                            : "Clearance revoked"}
                                                    {event.actor ? ` by ${event.actor}` : ""}
                                                    {event.at ? ` · ${new Date(event.at).toLocaleString()}` : ""}
                                                    {event.reason ? ` — ${event.reason}` : ""}
                                                </li>
                                            ))}
                                        </ul>
                                    </details>
                                )}
                                <div className="flex flex-wrap gap-2">
                                    {student.can_manage_grade_clearance && (
                                        <Button type="button" variant="outline" size="sm" onClick={() => edit(period)}>
                                            Manage clearance
                                        </Button>
                                    )}
                                    {!isDirectMode && student.can_publish_grades && (
                                        <Button type="button" size="sm" disabled={!canPublish} onClick={() => confirmPublish(period, false)}>
                                            {period.published_at ? "Publish changes" : "Publish grades"}
                                        </Button>
                                    )}
                                    {!isDirectMode && student.can_publish_grades && canForcePublish && (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            className="gap-1.5 border-amber-500/50 text-amber-700 hover:bg-amber-500/10 dark:text-amber-300"
                                            onClick={() => confirmPublish(period, true)}
                                        >
                                            <Zap className="h-3.5 w-3.5" />
                                            Force publish ({graded}/{period.total})
                                        </Button>
                                    )}
                                    {!isDirectMode && student.can_publish_grades && period.published_at && (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            className="text-destructive border-destructive/40 hover:bg-destructive/10 gap-1.5"
                                            onClick={() => confirmUnpublish(period)}
                                        >
                                            <RotateCcw className="h-3.5 w-3.5" />
                                            Unpublish
                                        </Button>
                                    )}
                                    {student.can_publish_grades &&
                                        period.published_at &&
                                        period.notification_status &&
                                        [period.notification_status.mail, period.notification_status.database].some(
                                            (status) => status === "failed" || status === "unavailable",
                                        ) && (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                disabled={retryForm.processing || blocked}
                                                onClick={() => {
                                                    retryForm.transform(() => ({ school_year: period.school_year, semester: period.semester }));
                                                    retryForm.post(retryNotifications.url(student.id), {
                                                        preserveScroll: true,
                                                        onSuccess: () => toast.success("Notification retry processed."),
                                                        onError: () => toast.error("Notification retry failed."),
                                                    });
                                                }}
                                            >
                                                Retry notification
                                            </Button>
                                        )}
                                </div>
                            </div>
                        );
                    })}
                </CardContent>
            </Card>

            <Dialog open={editing !== null} onOpenChange={(open) => !open && setEditing(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Manage grade-release clearance</DialogTitle>
                        <DialogDescription>
                            {editing?.school_year} · Semester {editing?.semester}
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        className="flex flex-col gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            clearanceForm.post(updateClearance.url(student.id), {
                                preserveScroll: true,
                                onSuccess: () => {
                                    setEditing(null);
                                    toast.success("Grade-release clearance updated.");
                                },
                                onError: () => toast.error("Clearance could not be updated."),
                            });
                        }}
                    >
                        <div className="flex items-center gap-3">
                            <Switch
                                id="grade-cleared"
                                checked={clearanceForm.data.is_cleared}
                                onCheckedChange={(value) => clearanceForm.setData("is_cleared", value)}
                            />
                            <Label htmlFor="grade-cleared">Student is cleared</Label>
                        </div>
                        <div className="flex flex-col gap-2">
                            <Label htmlFor="grade-clearance-remarks">Remarks</Label>
                            <Textarea
                                id="grade-clearance-remarks"
                                value={clearanceForm.data.remarks}
                                onChange={(event) => clearanceForm.setData("remarks", event.target.value)}
                            />
                            {clearanceForm.errors.remarks && <p className="text-destructive text-sm">{clearanceForm.errors.remarks}</p>}
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setEditing(null)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={clearanceForm.processing}>
                                Save clearance
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <AlertDialog open={unpublishing !== null} onOpenChange={(open) => !open && setUnpublishing(null)}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Retract published grades?</AlertDialogTitle>
                        <AlertDialogDescription>
                            Grades for {unpublishing?.school_year}, semester {unpublishing?.semester}, will be hidden from the student immediately
                            and reverted to Draft. The retraction is recorded in the audit log.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <div className="flex flex-col gap-2">
                        <Label htmlFor="grade-unpublish-reason">Reason for retraction</Label>
                        <Textarea
                            id="grade-unpublish-reason"
                            placeholder="e.g. Released prematurely before registrar verification"
                            value={unpublishForm.data.reason}
                            onChange={(event) => unpublishForm.setData("reason", event.target.value)}
                        />
                        {unpublishForm.errors.reason && (
                            <p className="text-destructive text-sm" role="alert">
                                {unpublishForm.errors.reason}
                            </p>
                        )}
                        {unpublishForm.errors.period && <p className="text-destructive text-sm">{unpublishForm.errors.period}</p>}
                    </div>
                    <AlertDialogFooter>
                        <AlertDialogCancel disabled={unpublishForm.processing}>Cancel</AlertDialogCancel>
                        <AlertDialogAction
                            disabled={unpublishForm.processing || unpublishForm.data.reason.trim() === ""}
                            className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
                            onClick={(event) => {
                                event.preventDefault();
                                unpublishForm.post(unpublish.url(student.id), {
                                    preserveScroll: true,
                                    onSuccess: () => {
                                        setUnpublishing(null);
                                        toast.success("Grade release retracted.");
                                    },
                                    onError: () => toast.error("Grade release could not be retracted."),
                                });
                            }}
                        >
                            Unpublish grades
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <GradePublishDialog
                studentId={student.id}
                period={publishing?.period ?? null}
                force={publishing?.force ?? false}
                onClose={() => setPublishing(null)}
            />
        </>
    );
}
