import { AssignmentComposerDialog, type ComposerPostInput } from "@/components/class/assignment-composer-dialog";
import { ClassPostCard } from "@/components/class/class-post-card";
import { SubmissionViewerSheet } from "@/components/class/submission-viewer-sheet";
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
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from "@/components/ui/sheet";
import { Switch } from "@/components/ui/switch";
import { Textarea } from "@/components/ui/textarea";
import { useIsMobile } from "@/hooks/use-mobile";
import { classPostTypeMeta } from "@/lib/classroom";
import { cn } from "@/lib/utils";
import type { GradingConfigPayload } from "@/pages/administrators/system-management/types";
import {
    ClassGradingSetup,
    ClassPostAttachment,
    ClassPostEntry,
    ClassTopicEntry,
    StudentEntry,
} from "@/types/class-detail-types";
import { router, useForm } from "@inertiajs/react";
import { BookOpenCheck, ClipboardPen, FileQuestion, Link2, Megaphone, Paperclip, Plus, Send, Trash2, X } from "lucide-react";
import { ChangeEvent, FormEvent, useMemo, useRef, useState } from "react";
import { toast } from "sonner";

interface StreamTabProps {
    classData: {
        id: number;
        subject_code: string;
        section: string;
    };
    currentFaculty: {
        id: string | null;
        name: string;
        email?: string | null;
    };
    students: StudentEntry[];
    classPosts: ClassPostEntry[];
    topics?: ClassTopicEntry[];
    gradingSetup?: ClassGradingSetup | null;
    gradingPolicy?: GradingConfigPayload;
}

type QuickPostType = "announcement" | "activity" | "quiz";
type PublicationMode = "published" | "scheduled" | "draft";
type LatePolicyOption = "allow" | "mark_late" | "block";

interface QuickPostForm {
    title: string;
    content: string;
    type: QuickPostType;
    publication_status: PublicationMode;
    published_at: string;
    due_at: string;
    is_ungraded: boolean;
    total_points: number;
    topic_id: string;
    grading_category_id: string;
    term_period_key: string;
    late_policy: LatePolicyOption;
    allow_unsubmit: boolean;
    attachments: ClassPostAttachment[];
    files: File[];
}

const MAX_FILE_SIZE = 50 * 1024 * 1024;

function toDateTimeLocalValue(isoOrDate?: string | null): string {
    if (!isoOrDate) return "";
    if (/^\d{4}-\d{2}-\d{2}$/.test(isoOrDate)) return `${isoOrDate}T23:59`;
    const d = new Date(isoOrDate);
    if (Number.isNaN(d.getTime())) return "";
    const yyyy = d.getFullYear();
    const mm = String(d.getMonth() + 1).padStart(2, "0");
    const dd = String(d.getDate()).padStart(2, "0");
    const hh = String(d.getHours()).padStart(2, "0");
    const min = String(d.getMinutes()).padStart(2, "0");
    return `${yyyy}-${mm}-${dd}T${hh}:${min}`;
}

export function StreamTab({
    classData,
    currentFaculty,
    students,
    classPosts,
    topics = [],
    gradingSetup,
    gradingPolicy,
}: StreamTabProps) {
    const isMobile = useIsMobile();
    const fileInputRef = useRef<HTMLInputElement>(null);
    const [composerOpen, setComposerOpen] = useState(false);
    const [isSaving, setIsSaving] = useState(false);
    const [assignmentOpen, setAssignmentOpen] = useState(false);
    const [editingAssignment, setEditingAssignment] = useState<ClassPostEntry | null>(null);
    const [editingPostId, setEditingPostId] = useState<number | null>(null);
    const [deletePost, setDeletePost] = useState<ClassPostEntry | null>(null);
    const [submissionPost, setSubmissionPost] = useState<ClassPostEntry | null>(null);
    const [linkName, setLinkName] = useState("");
    const [linkUrl, setLinkUrl] = useState("");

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

    const categories = useMemo(() => gradingSetup?.categories ?? [], [gradingSetup?.categories]);

    const form = useForm<QuickPostForm>({
        title: "",
        content: "",
        type: "announcement",
        publication_status: "published",
        published_at: "",
        due_at: "",
        is_ungraded: false,
        total_points: 100,
        topic_id: "none",
        grading_category_id: "none",
        term_period_key: "none",
        late_policy: "allow",
        allow_unsubmit: true,
        attachments: [],
        files: [],
    });

    const resetComposer = () => {
        form.reset();
        form.clearErrors();
        setEditingPostId(null);
        setLinkName("");
        setLinkUrl("");
    };

    const openNewComposer = (type: QuickPostType = "announcement") => {
        resetComposer();
        form.setData("type", type);
        setComposerOpen(true);
    };

    const openAssignmentComposer = (post: ClassPostEntry | null = null) => {
        setComposerOpen(false);
        setEditingAssignment(post);
        window.requestAnimationFrame(() => setAssignmentOpen(true));
    };

    const openPostEditor = (post: ClassPostEntry) => {
        if (post.type === "assignment") {
            openAssignmentComposer(post);
            return;
        }

        const isUngraded = post.total_points === null || post.total_points === undefined;
        setEditingPostId(post.id);
        form.setData({
            title: post.title,
            content: post.content || "",
            type: post.type as QuickPostType,
            publication_status:
                post.publication_status === "draft" || post.publication_status === "scheduled"
                    ? post.publication_status
                    : "published",
            published_at: toDateTimeLocalValue(post.published_at),
            due_at: toDateTimeLocalValue(post.due_at ?? post.due_date),
            is_ungraded: isUngraded,
            total_points: isUngraded ? 100 : Number(post.total_points ?? 100),
            topic_id: post.topic_id != null ? String(post.topic_id) : "none",
            grading_category_id: post.grading_category_id != null ? String(post.grading_category_id) : "none",
            term_period_key: post.term_period_key ?? "none",
            late_policy: (post.late_policy as LatePolicyOption) || "allow",
            allow_unsubmit: post.allow_unsubmit ?? true,
            attachments: post.attachments || [],
            files: [],
        });
        setComposerOpen(true);
    };

    const handleFiles = (event: ChangeEvent<HTMLInputElement>) => {
        const incoming = Array.from(event.target.files ?? []);
        const valid = incoming.filter((file) => file.size <= MAX_FILE_SIZE);
        if (valid.length !== incoming.length) toast.error("Each attachment must be 50MB or smaller.");
        form.setData("files", [...form.data.files, ...valid]);
        event.target.value = "";
    };

    const addLink = () => {
        try {
            const parsed = new URL(linkUrl);
            form.setData("attachments", [
                ...form.data.attachments,
                { name: linkName.trim() || parsed.hostname, url: parsed.toString(), kind: "link" },
            ]);
            setLinkName("");
            setLinkUrl("");
        } catch {
            toast.error("Enter a valid link URL.");
        }
    };

    const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (isSaving) return;
        if (!form.data.title.trim()) {
            toast.error("Add a title before sharing this post.");
            return;
        }
        if (form.data.type !== "announcement" && !form.data.is_ungraded && form.data.total_points <= 0) {
            toast.error("Points must be greater than zero, or mark as Ungraded.");
            return;
        }

        const data = new FormData();
        data.append("title", form.data.title);
        data.append("content", form.data.content);
        data.append("type", form.data.type);
        data.append("publication_status", form.data.publication_status);
        if (form.data.publication_status === "scheduled" && form.data.published_at) {
            data.append("published_at", new Date(form.data.published_at).toISOString());
        } else if (editingPostId !== null) {
            data.append("published_at", "");
        }
        data.append("assigned_faculty_id", currentFaculty.id ?? "");

        if (form.data.topic_id && form.data.topic_id !== "none") {
            data.append("topic_id", form.data.topic_id);
        } else if (editingPostId !== null) {
            data.append("topic_id", "");
        }

        if (form.data.type !== "announcement") {
            if (form.data.due_at) {
                const dueDateObj = new Date(form.data.due_at);
                if (!Number.isNaN(dueDateObj.getTime())) {
                    data.append("due_at", dueDateObj.toISOString());
                    data.append("due_date", form.data.due_at.slice(0, 10));
                }
            } else if (editingPostId !== null) {
                data.append("due_at", "");
                data.append("due_date", "");
            }
            if (!form.data.is_ungraded) {
                data.append("total_points", String(form.data.total_points));
            } else if (editingPostId !== null) {
                data.append("total_points", "");
            }
            if (form.data.grading_category_id && form.data.grading_category_id !== "none") {
                data.append("grading_category_id", form.data.grading_category_id);
            } else if (editingPostId !== null) {
                data.append("grading_category_id", "");
            }
            if (form.data.term_period_key && form.data.term_period_key !== "none") {
                data.append("term_period_key", form.data.term_period_key);
            } else if (editingPostId !== null) {
                data.append("term_period_key", "");
            }
            data.append("late_policy", form.data.late_policy);
            data.append("allow_unsubmit", form.data.allow_unsubmit ? "1" : "0");
        }

        data.append("attachments_present", "1");
        form.data.attachments.forEach((attachment, index) => {
            data.append(`attachments[${index}][name]`, attachment.name);
            data.append(`attachments[${index}][url]`, attachment.url);
            data.append(`attachments[${index}][kind]`, attachment.kind);
        });
        form.data.files.forEach((file, index) => data.append(`files[${index}]`, file));
        if (editingPostId !== null) data.append("_method", "PUT");

        router.post(
            editingPostId === null ? `/faculty/classes/${classData.id}/posts` : `/faculty/classes/${classData.id}/posts/${editingPostId}`,
            data,
            {
                forceFormData: true,
                preserveScroll: true,
                onStart: () => setIsSaving(true),
                onSuccess: () => {
                    toast.success(editingPostId === null ? "Post shared with the class." : "Post updated.");
                    setComposerOpen(false);
                    resetComposer();
                },
                onError: () => toast.error("The post could not be saved. Check the form and try again."),
                onFinish: () => setIsSaving(false),
            },
        );
    };

    const assignmentPost = useMemo<ComposerPostInput | null>(() => {
        if (!editingAssignment) return null;
        return {
            ...editingAssignment,
            instruction: editingAssignment.instruction ?? editingAssignment.assignment?.instruction,
            audience_mode: editingAssignment.audience_mode ?? editingAssignment.assignment?.audience_mode,
            assigned_student_ids: (editingAssignment.assigned_student_ids ?? editingAssignment.assignment?.assigned_student_ids)?.map(Number),
            rubric: editingAssignment.rubric ?? editingAssignment.assignment?.rubric,
        };
    }, [editingAssignment]);

    return (
        <div className="space-y-3">
            <div className="border-border/70 bg-card flex items-center gap-3 rounded-lg border p-3 shadow-sm">
                <button
                    type="button"
                    className="hover:bg-muted/60 min-h-11 min-w-0 flex-1 rounded-md px-3 text-left text-sm"
                    onClick={() => openNewComposer()}
                >
                    <span className="text-muted-foreground">Share an announcement, activity, quiz, or assignment...</span>
                </button>
                <Button type="button" size="icon" className="size-11 shrink-0" onClick={() => openNewComposer()}>
                    <Plus className="size-5" />
                    <span className="sr-only">Create class post</span>
                </Button>
            </div>

            {classPosts.length > 0 ? (
                classPosts.map((post) => (
                    <ClassPostCard
                        key={post.id}
                        post={post}
                        classId={classData.id}
                        authorName={currentFaculty.name}
                        viewer="faculty"
                        students={students}
                        onEdit={openPostEditor}
                        onDelete={setDeletePost}
                        onViewSubmissions={setSubmissionPost}
                    />
                ))
            ) : (
                <div className="border-border/70 bg-card flex min-h-48 flex-col items-center justify-center rounded-lg border border-dashed px-6 text-center">
                    <Megaphone className="text-muted-foreground size-8" />
                    <h2 className="mt-3 text-sm font-semibold">Start the class stream</h2>
                    <p className="text-muted-foreground mt-1 max-w-sm text-sm">
                        Share an announcement, activity, quiz, or assignment with your students.
                    </p>
                </div>
            )}

            <Sheet
                open={composerOpen}
                onOpenChange={(open) => {
                    if (!open && isSaving) return;
                    setComposerOpen(open);
                    if (!open) resetComposer();
                }}
            >
                <SheetContent
                    side={isMobile ? "bottom" : "right"}
                    className={cn("w-full gap-0 p-0", isMobile ? "h-[100dvh] max-h-[100dvh] rounded-none" : "sm:max-w-xl")}
                >
                    <SheetHeader className="border-border border-b px-5 py-4 text-left">
                        <SheetTitle>{editingPostId === null ? "Create class post" : "Edit class post"}</SheetTitle>
                        <SheetDescription>Share an update or create work for {classData.subject_code}.</SheetDescription>
                    </SheetHeader>

                    <form onSubmit={handleSubmit} className="flex min-h-0 flex-1 flex-col">
                        <div className="flex-1 space-y-5 overflow-y-auto px-4 py-5 sm:px-6">
                            {editingPostId === null && (
                                <div className="grid grid-cols-2 gap-2">
                                    {[
                                        { type: "announcement", label: "Announcement", icon: Megaphone },
                                        { type: "activity", label: "Activity", icon: BookOpenCheck },
                                        { type: "quiz", label: "Quiz", icon: FileQuestion },
                                    ].map((option) => (
                                        <Button
                                            key={option.type}
                                            type="button"
                                            variant={form.data.type === option.type ? "secondary" : "outline"}
                                            className="min-h-12 justify-start gap-2"
                                            onClick={() => form.setData("type", option.type as QuickPostType)}
                                        >
                                            <option.icon className="size-4" />
                                            {option.label}
                                        </Button>
                                    ))}
                                    <Button
                                        type="button"
                                        variant="outline"
                                        className="min-h-12 justify-start gap-2"
                                        onClick={() => openAssignmentComposer()}
                                    >
                                        <ClipboardPen className="size-4" />
                                        Assignment
                                    </Button>
                                </div>
                            )}

                            <div className="space-y-2">
                                <Label htmlFor="quick-post-title">Title</Label>
                                <Input
                                    id="quick-post-title"
                                    value={form.data.title}
                                    onChange={(event) => form.setData("title", event.target.value)}
                                    placeholder={`${classPostTypeMeta[form.data.type]?.label ?? "Post"} title`}
                                    autoFocus={!isMobile}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="quick-post-content">Message or instructions</Label>
                                <Textarea
                                    id="quick-post-content"
                                    value={form.data.content}
                                    onChange={(event) => form.setData("content", event.target.value)}
                                    placeholder="Share context, instructions, or next steps..."
                                    rows={5}
                                    className="min-h-32 resize-y"
                                />
                            </div>

                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="space-y-2">
                                    <Label>Topic / Module</Label>
                                    <Select value={form.data.topic_id} onValueChange={(value) => form.setData("topic_id", value)}>
                                        <SelectTrigger className="w-full">
                                            <SelectValue placeholder="No topic" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="none">No topic</SelectItem>
                                            {topics.map((topic) => (
                                                <SelectItem key={topic.id} value={String(topic.id)}>
                                                    {topic.title}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>

                                <div className="space-y-2">
                                    <Label>Publishing</Label>
                                    <Select
                                        value={form.data.publication_status}
                                        onValueChange={(value) => form.setData("publication_status", value as PublicationMode)}
                                    >
                                        <SelectTrigger className="w-full">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="published">Publish Now</SelectItem>
                                            <SelectItem value="scheduled">Schedule</SelectItem>
                                            <SelectItem value="draft">Save as Draft</SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>

                            {form.data.publication_status === "scheduled" && (
                                <div className="space-y-2">
                                    <Label htmlFor="quick-post-publish-at">Scheduled Publish Date &amp; Time</Label>
                                    <Input
                                        id="quick-post-publish-at"
                                        type="datetime-local"
                                        value={form.data.published_at}
                                        onChange={(e) => form.setData("published_at", e.target.value)}
                                        required
                                    />
                                </div>
                            )}

                            {form.data.type !== "announcement" && (
                                <div className="space-y-4">
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <div className="space-y-2">
                                            <Label htmlFor="quick-post-due">Due date &amp; time</Label>
                                            <Input
                                                id="quick-post-due"
                                                type="datetime-local"
                                                value={form.data.due_at}
                                                onChange={(event) => form.setData("due_at", event.target.value)}
                                            />
                                        </div>
                                        <div className="space-y-2">
                                            <div className="flex items-center justify-between">
                                                <Label htmlFor="quick-post-points">Points</Label>
                                                <label className="flex cursor-pointer items-center gap-1.5 text-xs">
                                                    <Checkbox
                                                        checked={form.data.is_ungraded}
                                                        onCheckedChange={(checked) => form.setData("is_ungraded", Boolean(checked))}
                                                    />
                                                    Ungraded
                                                </label>
                                            </div>
                                            <Input
                                                id="quick-post-points"
                                                type="number"
                                                min={1}
                                                disabled={form.data.is_ungraded}
                                                placeholder={form.data.is_ungraded ? "Ungraded" : "100"}
                                                value={form.data.is_ungraded ? "" : form.data.total_points}
                                                onChange={(event) => form.setData("total_points", Number(event.target.value) || 0)}
                                            />
                                        </div>
                                    </div>

                                    <div className="grid gap-4 sm:grid-cols-3">
                                        <div className="space-y-2">
                                            <Label>Category</Label>
                                            <Select
                                                value={form.data.grading_category_id}
                                                onValueChange={(value) => form.setData("grading_category_id", value)}
                                            >
                                                <SelectTrigger className="w-full">
                                                    <SelectValue placeholder="Uncategorized" />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="none">Uncategorized</SelectItem>
                                                    {categories
                                                        .filter((c) => c.id != null)
                                                        .map((c) => (
                                                            <SelectItem key={c.key} value={String(c.id)}>
                                                                {c.label}
                                                            </SelectItem>
                                                        ))}
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="space-y-2">
                                            <Label>Term</Label>
                                            <Select
                                                value={form.data.term_period_key}
                                                onValueChange={(value) => form.setData("term_period_key", value)}
                                            >
                                                <SelectTrigger className="w-full">
                                                    <SelectValue placeholder="Any term" />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="none">Any term</SelectItem>
                                                    {termComponents.map((comp) => (
                                                        <SelectItem key={comp.key} value={comp.key}>
                                                            {comp.label}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="space-y-2">
                                            <Label>Late Policy</Label>
                                            <Select
                                                value={form.data.late_policy}
                                                onValueChange={(value) => form.setData("late_policy", value as LatePolicyOption)}
                                            >
                                                <SelectTrigger className="w-full">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="allow">Allow</SelectItem>
                                                    <SelectItem value="mark_late">Mark Late</SelectItem>
                                                    <SelectItem value="block">Close after due</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </div>
                                    </div>

                                    <div className="flex items-center justify-between rounded-md border px-3 py-2.5">
                                        <Label htmlFor="quick-allow-unsubmit" className="text-xs font-medium">
                                            Allow students to unsubmit &amp; resubmit
                                        </Label>
                                        <Switch
                                            id="quick-allow-unsubmit"
                                            checked={form.data.allow_unsubmit}
                                            onCheckedChange={(checked) => form.setData("allow_unsubmit", checked)}
                                        />
                                    </div>
                                </div>
                            )}

                            <div className="space-y-3">
                                <Label>Attachments</Label>
                                {(form.data.attachments.length > 0 || form.data.files.length > 0) && (
                                    <div className="space-y-2">
                                        {form.data.attachments.map((attachment, index) => (
                                            <div
                                                key={`${attachment.url}-${index}`}
                                                className="border-border flex items-center gap-2 rounded-md border px-3 py-2 text-sm"
                                            >
                                                <Link2 className="text-muted-foreground size-4 shrink-0" />
                                                <span className="min-w-0 flex-1 truncate">{attachment.name}</span>
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    className="size-9"
                                                    onClick={() =>
                                                        form.setData(
                                                            "attachments",
                                                            form.data.attachments.filter((_, itemIndex) => itemIndex !== index),
                                                        )
                                                    }
                                                >
                                                    <X className="size-4" />
                                                    <span className="sr-only">Remove attachment</span>
                                                </Button>
                                            </div>
                                        ))}
                                        {form.data.files.map((file, index) => (
                                            <div
                                                key={`${file.name}-${index}`}
                                                className="border-border flex items-center gap-2 rounded-md border px-3 py-2 text-sm"
                                            >
                                                <Paperclip className="text-muted-foreground size-4 shrink-0" />
                                                <span className="min-w-0 flex-1 truncate">{file.name}</span>
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    className="size-9"
                                                    onClick={() =>
                                                        form.setData(
                                                            "files",
                                                            form.data.files.filter((_, itemIndex) => itemIndex !== index),
                                                        )
                                                    }
                                                >
                                                    <X className="size-4" />
                                                    <span className="sr-only">Remove file</span>
                                                </Button>
                                            </div>
                                        ))}
                                    </div>
                                )}

                                <div className="grid gap-2 sm:grid-cols-[1fr_1fr_auto]">
                                    <Input value={linkName} onChange={(event) => setLinkName(event.target.value)} placeholder="Link name" />
                                    <Input
                                        value={linkUrl}
                                        onChange={(event) => setLinkUrl(event.target.value)}
                                        placeholder="https://..."
                                        type="url"
                                    />
                                    <Button type="button" variant="outline" onClick={addLink} disabled={!linkUrl.trim()}>
                                        <Link2 className="size-4" />
                                        Add
                                    </Button>
                                </div>
                                <Button type="button" variant="outline" className="w-full" onClick={() => fileInputRef.current?.click()}>
                                    <Paperclip className="size-4" />
                                    Attach files
                                </Button>
                                <input ref={fileInputRef} type="file" multiple className="hidden" onChange={handleFiles} />
                            </div>
                        </div>

                        <SheetFooter className="border-border bg-background border-t p-4 pb-[max(1rem,env(safe-area-inset-bottom))] sm:flex-row sm:justify-end">
                            <Button type="button" variant="outline" onClick={() => setComposerOpen(false)} disabled={isSaving}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={isSaving}>
                                <Send className="size-4" />
                                {isSaving
                                    ? "Saving..."
                                    : editingPostId === null
                                      ? form.data.publication_status === "draft"
                                          ? "Save draft"
                                          : form.data.publication_status === "scheduled"
                                            ? "Schedule"
                                            : "Share with class"
                                      : "Save changes"}
                            </Button>
                        </SheetFooter>
                    </form>
                </SheetContent>
            </Sheet>

            <AssignmentComposerDialog
                classId={classData.id}
                classCode={classData.subject_code}
                classSection={classData.section}
                currentFacultyId={currentFaculty.id}
                students={students}
                topics={topics}
                gradingSetup={gradingSetup}
                gradingPolicy={gradingPolicy}
                mode={editingAssignment ? "edit" : "create"}
                post={assignmentPost}
                open={assignmentOpen}
                onOpenChange={(open) => {
                    setAssignmentOpen(open);
                    if (!open) setEditingAssignment(null);
                }}
            />

            <SubmissionViewerSheet
                open={submissionPost !== null}
                onOpenChange={(open) => !open && setSubmissionPost(null)}
                classId={classData.id}
                post={submissionPost}
                students={students}
                scoreEntryMode={gradingSetup?.score_entry_mode}
                gradingPolicy={gradingPolicy}
            />

            <AlertDialog open={deletePost !== null} onOpenChange={(open) => !open && setDeletePost(null)}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Delete this class post?</AlertDialogTitle>
                        <AlertDialogDescription>
                            {deletePost?.title} and its class attachments will no longer be available to students.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction
                            className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
                            onClick={() => {
                                if (!deletePost) return;
                                router.delete(`/faculty/classes/${classData.id}/posts/${deletePost.id}`, {
                                    preserveScroll: true,
                                    onSuccess: () => toast.success("Post deleted."),
                                    onError: () => toast.error("The post could not be deleted."),
                                    onFinish: () => setDeletePost(null),
                                });
                            }}
                        >
                            <Trash2 className="size-4" />
                            Delete post
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </div>
    );
}
