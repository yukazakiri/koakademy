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
import { AlertTriangle, ArrowDown, ArrowRight, CheckCircle2, Eye, EyeOff, Lock, RotateCcw, Settings2, ShieldAlert, Zap } from "lucide-react";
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

export function GradeClearanceDialog({
    studentId,
    period,
    onClose,
}: {
    studentId: number;
    period: GradeReleasePeriod | null;
    onClose: () => void;
}) {
    const clearanceForm = useForm({ school_year: "", semester: 1, is_cleared: false, remarks: "" });

    useEffect(() => {
        if (period) {
            clearanceForm.setData({
                school_year: period.school_year,
                semester: period.semester,
                is_cleared: period.clearance?.is_cleared ?? false,
                remarks: period.clearance?.remarks ?? "",
            });
            clearanceForm.clearErrors();
        }
    }, [period]);

    return (
        <Dialog open={period !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Manage grade-release clearance</DialogTitle>
                    <DialogDescription>
                        {period?.school_year} · Semester {period?.semester}
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        clearanceForm.post(updateClearance.url(studentId), {
                            preserveScroll: true,
                            onSuccess: () => {
                                onClose();
                                toast.success(
                                    clearanceForm.data.is_cleared
                                        ? "Clearance approved. Published grades for this semester are now unlocked for the student."
                                        : "Clearance revoked. Current/future semester grades are withheld until cleared.",
                                );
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
                        <Label htmlFor="grade-cleared">Student is cleared to view grades for this semester</Label>
                    </div>
                    <div className="flex flex-col gap-2">
                        <Label htmlFor="grade-clearance-remarks">Remarks</Label>
                        <Textarea
                            id="grade-clearance-remarks"
                            placeholder="e.g. Tuition settled and registrar requirements cleared"
                            value={clearanceForm.data.remarks}
                            onChange={(event) => clearanceForm.setData("remarks", event.target.value)}
                        />
                        {clearanceForm.errors.remarks && <p className="text-destructive text-sm">{clearanceForm.errors.remarks}</p>}
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            Cancel
                        </Button>
                        <Button type="submit" disabled={clearanceForm.processing}>
                            Save clearance
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export function GradeUnpublishDialog({
    studentId,
    period,
    onClose,
}: {
    studentId: number;
    period: GradeReleasePeriod | null;
    onClose: () => void;
}) {
    const unpublishForm = useForm<{ school_year: string; semester: number; reason: string; period?: string }>({
        school_year: "",
        semester: 1,
        reason: "",
    });

    useEffect(() => {
        if (period) {
            unpublishForm.setData({
                school_year: period.school_year,
                semester: period.semester,
                reason: "",
            });
            unpublishForm.clearErrors();
        }
    }, [period]);

    return (
        <AlertDialog open={period !== null} onOpenChange={(open) => !open && onClose()}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>Retract published grades?</AlertDialogTitle>
                    <AlertDialogDescription>
                        Grades for {period?.school_year}, semester {period?.semester}, will be hidden from the student immediately and reverted to
                        Draft. The retraction is recorded in the audit log.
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
                            unpublishForm.post(unpublish.url(studentId), {
                                preserveScroll: true,
                                onSuccess: () => {
                                    onClose();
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
    );
}

export function GradeReleaseSection({ student, onJumpToChecklist }: { student: StudentDetail; onJumpToChecklist?: () => void }) {
    const [editing, setEditing] = useState<GradeReleasePeriod | null>(null);
    const requiresPublish = student.grade_release_settings?.require_publish ?? true;
    const enforcesGradeHolds = student.grade_release_settings?.enforce_grade_holds ?? true;
    const gradeBlockingHolds = enforcesGradeHolds ? (student.active_holds ?? []).filter((hold) => hold.blocks_grade_release) : [];

    if (!student.can_view_grade_release) {
        return (
            <Card>
                <CardHeader>
                    <CardTitle>Term clearance status</CardTitle>
                    <CardDescription>You do not have permission to view grade-release clearance.</CardDescription>
                </CardHeader>
            </Card>
        );
    }

    return (
        <>
            <Card>
                <CardHeader>
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="space-y-1">
                            <CardTitle>Term clearance &amp; grade-release gate</CardTitle>
                            <CardDescription>
                                {student.grade_release_clearance_required
                                    ? "Clearance is currently REQUIRED for current and future semesters before the student can view posted grades (past semesters do not require clearance)."
                                    : "Clearance is currently OPTIONAL in System Settings — students can view published grades without semester clearance."}
                            </CardDescription>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            {onJumpToChecklist && (
                                <Button type="button" variant="outline" size="sm" className="gap-1.5" onClick={onJumpToChecklist}>
                                    <ArrowDown className="h-3.5 w-3.5" />
                                    Grade publishing in Checklist
                                </Button>
                            )}
                            <a
                                href="/administrators/system-management/grading"
                                className="hover:bg-muted inline-flex h-8 items-center gap-1.5 rounded-md border px-2.5 text-xs font-medium transition-colors"
                            >
                                <Settings2 className="h-3.5 w-3.5" />
                                Configure policy
                            </a>
                        </div>
                    </div>
                </CardHeader>
                <CardContent className="flex flex-col gap-4">
                    <div className="bg-muted/35 flex flex-wrap items-center justify-between gap-2 rounded-lg border px-3.5 py-2.5 text-xs">
                        <span className="text-muted-foreground">
                            {requiresPublish
                                ? "Publish, Force Publish, Unpublish, and Student View Preview controls are unified directly in the Checklist below so you don't have to switch tabs while entering grades."
                                : "Direct visibility mode is active — admin-entered grades in the Checklist become visible immediately once clearance and holds allow it."}
                        </span>
                    </div>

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
                                {gradeBlockingHolds.map((hold) => `${hold.title} (${hold.office_label})`).join(" · ")}. Release the hold in the
                                Active Holds sidebar card to unlock student grade visibility.
                            </p>
                        </div>
                    )}

                    {student.grade_release_periods.length === 0 && <p className="text-muted-foreground text-sm">No semesters have been recorded.</p>}
                    {student.grade_release_periods.map((period) => {
                        const blockedByHold = Boolean(period.blocked_by_hold);
                        const blockedByClearance = period.clearance_required && !period.clearance?.is_cleared;

                        return (
                            <div
                                key={`${period.school_year}-${period.semester}`}
                                className="flex flex-wrap items-center justify-between gap-3 border-b pb-3 last:border-0 last:pb-0"
                            >
                                <div className="space-y-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-medium">
                                            {period.school_year} · Semester {period.semester}
                                        </span>
                                        {period.is_current && <Badge variant="outline">Current</Badge>}
                                        <Badge variant={period.clearance?.is_cleared ? "default" : "secondary"}>
                                            {period.clearance ? (period.clearance.is_cleared ? "Cleared" : "Not cleared") : "No clearance record"}
                                        </Badge>
                                        {!period.clearance_required && (
                                            <Badge variant="outline" className="text-muted-foreground text-[11px]">
                                                Clearance not required for this term
                                            </Badge>
                                        )}
                                        {blockedByHold ? (
                                            <Badge variant="destructive" className="gap-1">
                                                <ShieldAlert className="h-3 w-3" />
                                                Blocked by hold
                                            </Badge>
                                        ) : blockedByClearance ? (
                                            <Badge
                                                variant="outline"
                                                className="gap-1 border-amber-500/35 bg-amber-500/10 text-amber-700 dark:text-amber-300"
                                            >
                                                <Lock className="h-3 w-3" />
                                                Withholding grades until cleared
                                            </Badge>
                                        ) : (
                                            <Badge
                                                variant="outline"
                                                className="gap-1 border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300"
                                            >
                                                <CheckCircle2 className="h-3 w-3" />
                                                Clearance gate satisfied
                                            </Badge>
                                        )}
                                    </div>
                                    <div className="text-muted-foreground flex flex-col gap-0.5 text-xs">
                                        {period.clearance?.cleared_by && (
                                            <span>
                                                Cleared by {period.clearance.cleared_by}
                                                {period.clearance.cleared_at ? ` on ${new Date(period.clearance.cleared_at).toLocaleString()}` : ""}
                                            </span>
                                        )}
                                        {period.clearance?.remarks && <span>Remarks: {period.clearance.remarks}</span>}
                                    </div>
                                </div>

                                {student.can_manage_grade_clearance && (
                                    <Button type="button" variant="outline" size="sm" onClick={() => setEditing(period)}>
                                        {period.clearance?.is_cleared ? "Edit clearance" : "Approve clearance"}
                                    </Button>
                                )}
                            </div>
                        );
                    })}
                </CardContent>
            </Card>

            <GradeClearanceDialog studentId={student.id} period={editing} onClose={() => setEditing(null)} />
        </>
    );
}
