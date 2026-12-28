import { AssignmentComposerDialog, type ComposerPostInput } from "@/components/class/assignment-composer-dialog";
import { ClassCommentsSection } from "@/components/class/class-comments-section";
import { StudentSubmissionDialog } from "@/components/class/student-submission-dialog";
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
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import {
    canStudentSubmit,
    canStudentUnsubmit,
    classPostTypeMeta,
    formatClassDate,
    formatSubmissionScore,
    getEffectiveDueTimestamp,
    getStudentWorkStatus,
    isClassPostOverdue,
    isSubmittablePost,
} from "@/lib/classroom";
import { cn } from "@/lib/utils";
import type { GradingConfigPayload } from "@/pages/administrators/system-management/types";
import { ClassGradingSetup, ClassPostEntry, ClassTopicEntry, StudentEntry } from "@/types/class-detail-types";
import { router } from "@inertiajs/react";
import axios from "axios";
import {
    BookOpenCheck,
    CalendarClock,
    ChevronDown,
    ClipboardCheck,
    FileQuestion,
    FolderPlus,
    History,
    MessageSquare,
    Paperclip,
    Pencil,
    Plus,
    RotateCcw,
    Send,
    Trash2,
    UsersRound,
} from "lucide-react";
import { useMemo, useState } from "react";
import { toast } from "sonner";

interface ClassworkTabProps {
    classId?: number;
    classCode?: string;
    classSection?: string;
    currentFacultyId?: string | null;
    classPosts: ClassPostEntry[];
    students?: StudentEntry[];
    topics?: ClassTopicEntry[];
    gradingSetup?: ClassGradingSetup | null;
    gradingPolicy?: GradingConfigPayload;
    isStudentView?: boolean;
}

const typeIcons = { assignment: ClipboardCheck, activity: BookOpenCheck, quiz: FileQuestion };

export function ClassworkTab({
    classId = 0,
    classCode = "",
    classSection = "",
    currentFacultyId = null,
    classPosts,
    students = [],
    topics = [],
    gradingSetup,
    gradingPolicy,
    isStudentView = false,
}: ClassworkTabProps) {
    const [typeFilter, setTypeFilter] = useState("all");
    const [topicFilter, setTopicFilter] = useState<string>("all");
    const [submissionPost, setSubmissionPost] = useState<ClassPostEntry | null>(null);
    const [viewingSubmissions, setViewingSubmissions] = useState<ClassPostEntry | null>(null);
    const [editingPost, setEditingPost] = useState<ClassPostEntry | null>(null);
    const [creatingPost, setCreatingPost] = useState(false);
    const [deletePost, setDeletePost] = useState<ClassPostEntry | null>(null);
    const [newTopicOpen, setNewTopicOpen] = useState(false);
    const [newTopicTitle, setNewTopicTitle] = useState("");
    const [savingTopic, setSavingTopic] = useState(false);
    const [expandedComments, setExpandedComments] = useState<Record<number, boolean>>({});
    const [expandedAttempts, setExpandedAttempts] = useState<Record<number, boolean>>({});
    const [unsubmittingId, setUnsubmittingId] = useState<number | null>(null);

    const classwork = useMemo(() => {
        return classPosts
            .filter((post) => isSubmittablePost(post))
            .filter((post) => typeFilter === "all" || post.type === typeFilter)
            .filter((post) => {
                if (topicFilter === "all") return true;
                if (topicFilter === "unassigned") return post.topic_id == null;
                return String(post.topic_id) === topicFilter;
            })
            .sort((left, right) => {
                const leftDue = getEffectiveDueTimestamp(left) ?? Number.MAX_SAFE_INTEGER;
                const rightDue = getEffectiveDueTimestamp(right) ?? Number.MAX_SAFE_INTEGER;
                return leftDue - rightDue;
            });
    }, [classPosts, topicFilter, typeFilter]);

    const groupedByTopic = useMemo(() => {
        if (topics.length === 0) {
            return [{ key: "all", title: null as string | null, items: classwork }];
        }
        const groups: Array<{ key: string; title: string | null; items: ClassPostEntry[] }> = [];
        for (const topic of [...topics].sort((a, b) => a.sort_order - b.sort_order)) {
            const items = classwork.filter((p) => p.topic_id === topic.id);
            if (items.length > 0) {
                groups.push({ key: `topic-${topic.id}`, title: topic.title, items });
            }
        }
        const unassigned = classwork.filter((p) => p.topic_id == null || !topics.some((t) => t.id === p.topic_id));
        if (unassigned.length > 0) {
            groups.push({ key: "unassigned", title: groups.length > 0 ? "Other Classwork" : null, items: unassigned });
        }
        return groups;
    }, [classwork, topics]);

    const handleCreateTopic = async () => {
        const title = newTopicTitle.trim();
        if (!title || !classId || savingTopic) return;
        setSavingTopic(true);
        try {
            await axios.post(`/faculty/classes/${classId}/topics`, { title });
            setNewTopicTitle("");
            setNewTopicOpen(false);
            toast.success(`Topic "${title}" created.`);
            router.reload({ only: ["topics"] });
        } catch {
            toast.error("Could not create topic.");
        } finally {
            setSavingTopic(false);
        }
    };

    const handleUnsubmit = (post: ClassPostEntry) => {
        if (!classId || unsubmittingId !== null) return;
        setUnsubmittingId(post.id);
        router.post(
            `/student/classes/${classId}/posts/${post.id}/unsubmit`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => toast.success("Submission retracted. You can edit and resubmit."),
                onError: () => toast.error("Could not unsubmit this work."),
                onFinish: () => setUnsubmittingId(null),
            },
        );
    };

    const assignmentPost = useMemo<ComposerPostInput | null>(() => {
        if (!editingPost) return null;
        return {
            ...editingPost,
            instruction: editingPost.instruction ?? editingPost.assignment?.instruction ?? editingPost.content,
            audience_mode: editingPost.audience_mode ?? editingPost.assignment?.audience_mode,
            assigned_student_ids: (editingPost.assigned_student_ids ?? editingPost.assignment?.assigned_student_ids)?.map(Number),
            rubric: editingPost.rubric ?? editingPost.assignment?.rubric,
        };
    }, [editingPost]);

    return (
        <div className="space-y-4">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="no-scrollbar flex gap-2 overflow-x-auto pb-1">
                    {["all", "assignment", "activity", "quiz"].map((type) => (
                        <Button
                            key={type}
                            type="button"
                            size="sm"
                            variant={typeFilter === type ? "secondary" : "outline"}
                            className="shrink-0"
                            onClick={() => setTypeFilter(type)}
                        >
                            {type === "all" ? "All work" : (classPostTypeMeta[type]?.label ?? type)}
                        </Button>
                    ))}
                </div>

                {!isStudentView && classId > 0 && (
                    <div className="flex flex-wrap items-center gap-2">
                        <Button type="button" variant="outline" size="sm" onClick={() => setNewTopicOpen((v) => !v)} className="gap-1.5">
                            <FolderPlus className="size-4" />
                            New topic
                        </Button>
                        <Button type="button" size="sm" onClick={() => setCreatingPost(true)} className="gap-1.5">
                            <Plus className="size-4" />
                            Create classwork
                        </Button>
                    </div>
                )}
            </div>

            {newTopicOpen && !isStudentView && (
                <div className="bg-muted/25 flex flex-wrap items-center gap-2 rounded-lg border p-3">
                    <Input
                        value={newTopicTitle}
                        onChange={(e) => setNewTopicTitle(e.target.value)}
                        placeholder="Topic or learning module title (e.g. Week 3: Limits)"
                        className="max-w-md flex-1"
                    />
                    <Button type="button" size="sm" onClick={handleCreateTopic} disabled={!newTopicTitle.trim() || savingTopic}>
                        {savingTopic ? "Adding..." : "Add topic"}
                    </Button>
                    <Button type="button" size="sm" variant="ghost" onClick={() => setNewTopicOpen(false)}>
                        Cancel
                    </Button>
                </div>
            )}

            {topics.length > 0 && (
                <div className="no-scrollbar flex gap-2 overflow-x-auto pb-1">
                    <Button
                        type="button"
                        size="sm"
                        variant={topicFilter === "all" ? "default" : "ghost"}
                        className="h-7 shrink-0 text-xs"
                        onClick={() => setTopicFilter("all")}
                    >
                        All topics
                    </Button>
                    {topics.map((topic) => (
                        <Button
                            key={topic.id}
                            type="button"
                            size="sm"
                            variant={topicFilter === String(topic.id) ? "default" : "ghost"}
                            className="h-7 shrink-0 text-xs"
                            onClick={() => setTopicFilter(String(topic.id))}
                        >
                            {topic.title}
                        </Button>
                    ))}
                    <Button
                        type="button"
                        size="sm"
                        variant={topicFilter === "unassigned" ? "default" : "ghost"}
                        className="h-7 shrink-0 text-xs"
                        onClick={() => setTopicFilter("unassigned")}
                    >
                        Other
                    </Button>
                </div>
            )}

            {classwork.length > 0 ? (
                <div className="space-y-6">
                    {groupedByTopic.map((group) => (
                        <section key={group.key} className="space-y-3">
                            {group.title && (
                                <div className="flex items-center justify-between border-b pb-1.5">
                                    <h3 className="text-sm font-semibold tracking-tight">{group.title}</h3>
                                    <span className="text-muted-foreground text-xs">{group.items.length} item(s)</span>
                                </div>
                            )}

                            {group.items.map((post) => {
                                const Icon = typeIcons[post.type as keyof typeof typeIcons] ?? BookOpenCheck;
                                const overdue = isClassPostOverdue(post);
                                const workStatus = isStudentView ? getStudentWorkStatus(post) : null;
                                const allowSubmit = isStudentView && canStudentSubmit(post);
                                const allowUnsubmit = isStudentView && canStudentUnsubmit(post);
                                const mySub = post.my_submission;
                                const isUnsubmitted = mySub?.status === "unsubmitted";
                                const attempts = mySub?.attempts ?? [];
                                const commentsShown = Boolean(expandedComments[post.id]);
                                const attemptsShown = Boolean(expandedAttempts[post.id]);
                                const commentCount = post.comments?.length ?? 0;

                                return (
                                    <Card key={post.id} className="border-border/70 overflow-hidden rounded-lg shadow-sm">
                                        <article className="p-4 sm:p-5">
                                            <div className="flex items-start gap-3">
                                                <div
                                                    className={cn(
                                                        "flex size-10 shrink-0 items-center justify-center rounded-md",
                                                        classPostTypeMeta[post.type]?.tone,
                                                    )}
                                                >
                                                    <Icon className="size-5" />
                                                </div>
                                                <div className="min-w-0 flex-1">
                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        <Badge variant="secondary" className="text-[10px]">
                                                            {classPostTypeMeta[post.type]?.label ?? post.type}
                                                        </Badge>
                                                        {!isStudentView && post.publication_status && post.publication_status !== "published" && (
                                                            <Badge
                                                                variant="outline"
                                                                className="border-amber-500/40 bg-amber-500/10 text-[10px] text-amber-700 capitalize"
                                                            >
                                                                {post.publication_status}
                                                            </Badge>
                                                        )}
                                                        {post.grading_category_label && (
                                                            <Badge variant="outline" className="text-[10px] font-normal">
                                                                {post.grading_category_label}
                                                            </Badge>
                                                        )}
                                                        {workStatus && (
                                                            <Badge
                                                                variant={workStatus.tone === "destructive" ? "destructive" : "outline"}
                                                                className={cn(
                                                                    "text-[10px]",
                                                                    workStatus.tone === "success" &&
                                                                        "border-emerald-500/40 bg-emerald-500/10 text-emerald-700",
                                                                    workStatus.tone === "warning" &&
                                                                        "border-amber-500/40 bg-amber-500/10 text-amber-700",
                                                                    workStatus.tone === "default" &&
                                                                        "border-primary/40 bg-primary/10 text-primary",
                                                                )}
                                                            >
                                                                {workStatus.label}
                                                            </Badge>
                                                        )}
                                                    </div>
                                                    <h2 className="mt-2 text-base leading-snug font-semibold">{post.title}</h2>
                                                    {(post.instruction || post.assignment?.instruction || post.content) && (
                                                        <p className="text-muted-foreground mt-1 line-clamp-2 text-sm leading-5">
                                                            {post.instruction || post.assignment?.instruction || post.content}
                                                        </p>
                                                    )}

                                                    <div className="text-muted-foreground mt-3 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                                                        {(post.due_at || post.due_date) && (
                                                            <span className={cn("flex items-center gap-1", overdue && "text-destructive")}>
                                                                <CalendarClock className="size-3.5" />
                                                                {overdue ? "Overdue" : "Due"}{" "}
                                                                {formatClassDate(post.due_at ?? post.due_date, Boolean(post.due_at))}
                                                            </span>
                                                        )}
                                                        <span>
                                                            {post.total_points !== null && post.total_points !== undefined
                                                                ? `${post.total_points} points`
                                                                : "Ungraded"}
                                                        </span>
                                                        {post.attachments.length > 0 && (
                                                            <span className="flex items-center gap-1">
                                                                <Paperclip className="size-3.5" />
                                                                {post.attachments.length}
                                                            </span>
                                                        )}
                                                    </div>
                                                </div>
                                            </div>

                                            <div className="border-border/70 mt-4 space-y-3 border-t pt-4">
                                                <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                                    {isStudentView ? (
                                                        <>
                                                            <div className="space-y-1">
                                                                {mySub?.is_excused ? (
                                                                    <p className="text-sm font-medium">Excused by instructor</p>
                                                                ) : mySub &&
                                                                  (mySub.status === "graded" ||
                                                                      mySub.status === "returned" ||
                                                                      mySub.points != null) ? (
                                                                    <>
                                                                        <p className="text-sm font-medium text-emerald-700 dark:text-emerald-400">
                                                                            {formatSubmissionScore(mySub.points, post.total_points)}
                                                                        </p>
                                                                        {mySub.feedback && (
                                                                            <p className="bg-muted/40 rounded-md border px-2.5 py-1.5 text-xs">
                                                                                <span className="font-semibold">Feedback:</span> {mySub.feedback}
                                                                            </p>
                                                                        )}
                                                                    </>
                                                                ) : mySub && mySub.status === "submitted" ? (
                                                                    <p className="text-muted-foreground text-sm">
                                                                        {mySub.is_late ? "Turned in late" : "Turned in"}{" "}
                                                                        {formatClassDate(mySub.submitted_at, true)}
                                                                    </p>
                                                                ) : (
                                                                    <p className={cn("text-sm", overdue ? "text-destructive" : "text-muted-foreground")}>
                                                                        {isUnsubmitted
                                                                            ? "Submission retracted. Ready to resubmit."
                                                                            : overdue
                                                                              ? "Missing · Past due."
                                                                              : "Assigned · Ready to turn in."}
                                                                    </p>
                                                                )}
                                                            </div>
                                                            <div className="flex flex-wrap items-center gap-2">
                                                                {attempts.length > 0 && (
                                                                    <Button
                                                                        type="button"
                                                                        variant="ghost"
                                                                        size="sm"
                                                                        className="gap-1.5 text-xs"
                                                                        onClick={() =>
                                                                            setExpandedAttempts((prev) => ({
                                                                                ...prev,
                                                                                [post.id]: !prev[post.id],
                                                                            }))
                                                                        }
                                                                    >
                                                                        <History className="size-3.5" />
                                                                        Attempts ({attempts.length})
                                                                    </Button>
                                                                )}
                                                                {allowUnsubmit && (
                                                                    <Button
                                                                        type="button"
                                                                        variant="outline"
                                                                        size="sm"
                                                                        disabled={unsubmittingId === post.id}
                                                                        onClick={() => handleUnsubmit(post)}
                                                                        className="gap-1.5"
                                                                    >
                                                                        <RotateCcw className="size-3.5" />
                                                                        {unsubmittingId === post.id ? "Unsubmitting..." : "Unsubmit"}
                                                                    </Button>
                                                                )}
                                                                {allowSubmit && (
                                                                    <Button
                                                                        type="button"
                                                                        className="min-h-10 sm:w-auto"
                                                                        onClick={() => setSubmissionPost(post)}
                                                                    >
                                                                        <Send className="size-4" />
                                                                        {isUnsubmitted ? "Resubmit" : "Turn in"}
                                                                    </Button>
                                                                )}
                                                            </div>
                                                        </>
                                                    ) : (
                                                        <div className="ml-auto flex flex-wrap items-center gap-2">
                                                            <Button type="button" variant="outline" onClick={() => setViewingSubmissions(post)}>
                                                                <UsersRound className="size-4" />
                                                                Submissions
                                                                {post.submission_count !== undefined && (
                                                                    <Badge variant="secondary" className="ml-1 text-[10px]">
                                                                        {post.submission_count}
                                                                    </Badge>
                                                                )}
                                                            </Button>
                                                            <Button type="button" variant="ghost" onClick={() => setEditingPost(post)}>
                                                                <Pencil className="size-4" />
                                                                Edit
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                variant="ghost"
                                                                className="text-destructive"
                                                                onClick={() => setDeletePost(post)}
                                                            >
                                                                <Trash2 className="size-4" />
                                                                Delete
                                                            </Button>
                                                        </div>
                                                    )}
                                                </div>

                                                {attemptsShown && attempts.length > 0 && (
                                                    <div className="bg-muted/25 space-y-1.5 rounded-md border p-3 text-xs">
                                                        <p className="font-semibold">Attempt History</p>
                                                        {attempts.map((attempt) => (
                                                            <div
                                                                key={attempt.attempt_number}
                                                                className="flex flex-wrap items-center justify-between gap-2 border-t pt-1.5 first:border-t-0 first:pt-0"
                                                            >
                                                                <span>
                                                                    Attempt #{attempt.attempt_number} · {attempt.status}
                                                                    {attempt.is_late ? " (Late)" : ""}
                                                                </span>
                                                                <span className="text-muted-foreground">
                                                                    {attempt.points != null
                                                                        ? formatSubmissionScore(attempt.points, post.total_points)
                                                                        : formatClassDate(attempt.submitted_at, true)}
                                                                </span>
                                                            </div>
                                                        ))}
                                                    </div>
                                                )}

                                                {classId > 0 && (
                                                    <div className="border-t pt-2">
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="sm"
                                                            className="text-muted-foreground h-7 gap-1.5 px-2 text-xs"
                                                            onClick={() =>
                                                                setExpandedComments((prev) => ({ ...prev, [post.id]: !prev[post.id] }))
                                                            }
                                                        >
                                                            <MessageSquare className="size-3.5" />
                                                            Comments {commentCount > 0 ? `(${commentCount})` : ""}
                                                            <ChevronDown
                                                                className={cn("size-3.5 transition-transform", commentsShown && "rotate-180")}
                                                            />
                                                        </Button>

                                                        {commentsShown && (
                                                            <ClassCommentsSection
                                                                classId={classId}
                                                                postId={post.id}
                                                                viewer={isStudentView ? "student" : "faculty"}
                                                                comments={post.comments ?? []}
                                                                students={students}
                                                                compact
                                                            />
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        </article>
                                    </Card>
                                );
                            })}
                        </section>
                    ))}
                </div>
            ) : (
                <div className="border-border/70 bg-card flex min-h-48 flex-col items-center justify-center rounded-lg border border-dashed px-6 text-center">
                    <BookOpenCheck className="text-muted-foreground size-8" />
                    <h2 className="mt-3 text-sm font-semibold">No classwork here</h2>
                    <p className="text-muted-foreground mt-1 text-sm">Try another filter or check back when new work is posted.</p>
                </div>
            )}

            <StudentSubmissionDialog
                open={submissionPost !== null}
                onOpenChange={(open) => !open && setSubmissionPost(null)}
                classId={classId}
                post={submissionPost}
            />
            {!isStudentView && (
                <>
                    <SubmissionViewerSheet
                        open={viewingSubmissions !== null}
                        onOpenChange={(open) => !open && setViewingSubmissions(null)}
                        classId={classId}
                        post={viewingSubmissions}
                        students={students}
                        scoreEntryMode={gradingSetup?.score_entry_mode}
                        gradingPolicy={gradingPolicy}
                    />
                    <AssignmentComposerDialog
                        classId={classId}
                        classCode={classCode}
                        classSection={classSection}
                        currentFacultyId={currentFacultyId}
                        students={students}
                        topics={topics}
                        gradingSetup={gradingSetup}
                        gradingPolicy={gradingPolicy}
                        mode={editingPost ? "edit" : "create"}
                        post={assignmentPost}
                        open={creatingPost || editingPost !== null}
                        onOpenChange={(open) => {
                            if (!open) {
                                setCreatingPost(false);
                                setEditingPost(null);
                            }
                        }}
                    />
                    <AlertDialog open={deletePost !== null} onOpenChange={(open) => !open && setDeletePost(null)}>
                        <AlertDialogContent>
                            <AlertDialogHeader>
                                <AlertDialogTitle>Delete this classwork?</AlertDialogTitle>
                                <AlertDialogDescription>
                                    {deletePost?.title} and its attachments will be removed.
                                </AlertDialogDescription>
                            </AlertDialogHeader>
                            <AlertDialogFooter>
                                <AlertDialogCancel>Cancel</AlertDialogCancel>
                                <AlertDialogAction
                                    className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
                                    onClick={() => {
                                        if (!deletePost) return;
                                        router.delete(`/faculty/classes/${classId}/posts/${deletePost.id}`, {
                                            preserveScroll: true,
                                            onSuccess: () => toast.success("Classwork deleted."),
                                            onError: () => toast.error("Could not delete classwork."),
                                            onFinish: () => setDeletePost(null),
                                        });
                                    }}
                                >
                                    Delete
                                </AlertDialogAction>
                            </AlertDialogFooter>
                        </AlertDialogContent>
                    </AlertDialog>
                </>
            )}
        </div>
    );
}
