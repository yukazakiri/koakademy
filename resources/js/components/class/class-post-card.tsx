import { ClassCommentsSection } from "@/components/class/class-comments-section";
import { Avatar, AvatarFallback, AvatarImage } from "@/components/ui/avatar";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from "@/components/ui/dropdown-menu";
import {
    canStudentSubmit,
    canStudentUnsubmit,
    classPostTypeMeta,
    formatClassDate,
    formatSubmissionScore,
    getStudentWorkStatus,
    isClassPostOverdue,
    isSubmittablePost,
} from "@/lib/classroom";
import { cn } from "@/lib/utils";
import { ClassPostAttachment, ClassPostEntry, StudentEntry } from "@/types/class-detail-types";
import { router } from "@inertiajs/react";
import {
    ChevronDown,
    Download,
    EllipsisVertical,
    ExternalLink,
    FileText,
    History,
    MessageSquare,
    Pencil,
    RotateCcw,
    Send,
    Trash2,
    UsersRound,
} from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";

interface ClassPostCardProps {
    post: ClassPostEntry;
    classId?: number;
    authorName: string;
    authorAvatar?: string | null;
    viewer: "faculty" | "student";
    students?: StudentEntry[];
    onEdit?: (post: ClassPostEntry) => void;
    onDelete?: (post: ClassPostEntry) => void;
    onViewSubmissions?: (post: ClassPostEntry) => void;
    onSubmit?: (post: ClassPostEntry) => void;
}

const isImageAttachment = (attachment: ClassPostAttachment) => attachment.kind === "file" && /\.(jpe?g|png|gif|webp)$/i.test(attachment.name);
const isVideoAttachment = (attachment: ClassPostAttachment) => attachment.kind === "file" && /\.(mp4|webm|ogg)$/i.test(attachment.name);

function youtubeEmbedUrl(url: string): string | null {
    try {
        const parsed = new URL(url);
        const id = parsed.hostname.includes("youtu.be") ? parsed.pathname.slice(1) : parsed.searchParams.get("v");
        return id ? `https://www.youtube.com/embed/${id}` : null;
    } catch {
        return null;
    }
}

export function ClassPostCard({
    post,
    classId,
    authorName,
    authorAvatar,
    viewer,
    students = [],
    onEdit,
    onDelete,
    onViewSubmissions,
    onSubmit,
}: ClassPostCardProps) {
    const [commentsOpen, setCommentsOpen] = useState(false);
    const [attemptsOpen, setAttemptsOpen] = useState(false);
    const [unsubmitting, setUnsubmitting] = useState(false);

    const typeMeta = classPostTypeMeta[post.type] ?? { label: post.type, tone: "bg-muted text-muted-foreground" };
    const submittable = isSubmittablePost(post);
    const overdue = isClassPostOverdue(post);
    const mediaAttachments = post.attachments.filter(
        (attachment) => isImageAttachment(attachment) || isVideoAttachment(attachment) || Boolean(youtubeEmbedUrl(attachment.url)),
    );
    const fileAttachments = post.attachments.filter((attachment) => !mediaAttachments.includes(attachment));
    const isFaculty = viewer === "faculty";
    const resolvedClassId = classId ?? post.class_id ?? 0;

    const studentWorkStatus = !isFaculty && submittable ? getStudentWorkStatus(post) : null;
    const allowSubmit = !isFaculty && canStudentSubmit(post);
    const allowUnsubmit = !isFaculty && canStudentUnsubmit(post);
    const mySub = post.my_submission;
    const isUnsubmitted = mySub?.status === "unsubmitted";
    const attempts = mySub?.attempts ?? [];
    const commentCount = post.comments?.length ?? 0;

    const handleUnsubmit = () => {
        if (!resolvedClassId || unsubmitting) return;
        setUnsubmitting(true);
        router.post(
            `/student/classes/${resolvedClassId}/posts/${post.id}/unsubmit`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => toast.success("Submission retracted. You can edit and resubmit."),
                onError: () => toast.error("Could not unsubmit this work."),
                onFinish: () => setUnsubmitting(false),
            },
        );
    };

    return (
        <Card className="border-border/70 overflow-hidden rounded-lg shadow-sm">
            <article className="p-4 sm:p-5">
                <header className="flex items-start gap-3">
                    <Avatar className="size-10 shrink-0">
                        <AvatarImage src={authorAvatar || undefined} alt={authorName} />
                        <AvatarFallback>{authorName.slice(0, 1).toUpperCase()}</AvatarFallback>
                    </Avatar>
                    <div className="min-w-0 flex-1">
                        <div className="flex items-start justify-between gap-2">
                            <div className="min-w-0">
                                <p className="truncate text-sm font-semibold">{authorName}</p>
                                <p className="text-muted-foreground text-xs">{formatClassDate(post.created_at, true)}</p>
                            </div>
                            {isFaculty && (onEdit || onDelete || onViewSubmissions) && (
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button type="button" variant="ghost" size="icon" className="-mt-2 -mr-2 size-10 shrink-0">
                                            <EllipsisVertical className="size-4" />
                                            <span className="sr-only">Post actions</span>
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end" className="w-52">
                                        {submittable && onViewSubmissions && (
                                            <DropdownMenuItem onClick={() => onViewSubmissions(post)}>
                                                <UsersRound className="size-4" />
                                                View submissions
                                                {post.submission_count !== undefined && (
                                                    <Badge variant="secondary" className="ml-auto text-[10px]">
                                                        {post.submission_count}
                                                    </Badge>
                                                )}
                                            </DropdownMenuItem>
                                        )}
                                        {onEdit && (
                                            <DropdownMenuItem onClick={() => onEdit(post)}>
                                                <Pencil className="size-4" />
                                                Edit post
                                            </DropdownMenuItem>
                                        )}
                                        {onDelete && (
                                            <>
                                                <DropdownMenuSeparator />
                                                <DropdownMenuItem variant="destructive" onClick={() => onDelete(post)}>
                                                    <Trash2 className="size-4" />
                                                    Delete post
                                                </DropdownMenuItem>
                                            </>
                                        )}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                        </div>
                        <div className="mt-2 flex flex-wrap items-center gap-1.5">
                            <Badge className={cn("border-0 text-[10px]", typeMeta.tone)}>{typeMeta.label}</Badge>
                            {isFaculty && post.publication_status && post.publication_status !== "published" && (
                                <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-[10px] text-amber-700 capitalize">
                                    {post.publication_status}
                                </Badge>
                            )}
                            {post.topic_title && (
                                <Badge variant="secondary" className="text-[10px] font-normal">
                                    {post.topic_title}
                                </Badge>
                            )}
                            {post.grading_category_label && (
                                <Badge variant="outline" className="text-[10px] font-normal">
                                    {post.grading_category_label}
                                </Badge>
                            )}
                            {studentWorkStatus && (
                                <Badge
                                    variant={studentWorkStatus.tone === "destructive" ? "destructive" : "outline"}
                                    className={cn(
                                        "text-[10px]",
                                        studentWorkStatus.tone === "success" && "border-emerald-500/40 bg-emerald-500/10 text-emerald-700",
                                        studentWorkStatus.tone === "warning" && "border-amber-500/40 bg-amber-500/10 text-amber-700",
                                        studentWorkStatus.tone === "default" && "border-primary/40 bg-primary/10 text-primary",
                                    )}
                                >
                                    {studentWorkStatus.label}
                                </Badge>
                            )}
                            {(post.due_at || post.due_date) && (
                                <Badge
                                    variant="outline"
                                    className={cn("text-[10px] font-normal", overdue && "border-destructive/40 text-destructive")}
                                >
                                    {overdue ? "Overdue" : "Due"} {formatClassDate(post.due_at ?? post.due_date, Boolean(post.due_at))}
                                </Badge>
                            )}
                            {submittable && (
                                <Badge variant="outline" className="text-[10px] font-normal">
                                    {post.total_points !== null && post.total_points !== undefined
                                        ? `${post.total_points} points`
                                        : "Ungraded"}
                                </Badge>
                            )}
                        </div>
                    </div>
                </header>

                <div className="mt-4 min-w-0">
                    <h2 className="text-base leading-snug font-semibold">{post.title}</h2>
                    {post.content && <p className="text-muted-foreground mt-2 text-sm leading-6 whitespace-pre-wrap">{post.content}</p>}

                    {(post.instruction || post.assignment?.instruction) && (
                        <div className="border-border/70 bg-muted/25 mt-3 rounded-md border px-3 py-3">
                            <p className="text-sm leading-6 whitespace-pre-wrap">{post.instruction || post.assignment?.instruction}</p>
                            {isFaculty && (
                                <p className="text-muted-foreground mt-2 text-xs">
                                    {(post.audience_mode ?? post.assignment?.audience_mode ?? "all_students") === "all_students"
                                        ? "Assigned to all students"
                                        : `Assigned to ${(post.assigned_student_ids ?? post.assignment?.assigned_student_ids ?? []).length} selected students`}
                                    {(post.rubric ?? post.assignment?.rubric ?? []).length > 0
                                        ? ` | ${(post.rubric ?? post.assignment?.rubric ?? []).length} rubric criteria`
                                        : ""}
                                </p>
                            )}
                        </div>
                    )}

                    {mediaAttachments.length > 0 && (
                        <div className="mt-4 grid grid-cols-1 gap-2 sm:grid-cols-2">
                            {mediaAttachments.map((attachment, index) => {
                                const embedUrl = youtubeEmbedUrl(attachment.url);
                                if (embedUrl) {
                                    return (
                                        <div
                                            key={`${attachment.url}-${index}`}
                                            className="border-border/70 overflow-hidden rounded-md border sm:col-span-2"
                                        >
                                            <div className="aspect-video">
                                                <iframe
                                                    src={embedUrl}
                                                    title={attachment.name || "Video attachment"}
                                                    className="size-full"
                                                    allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                                                    allowFullScreen
                                                />
                                            </div>
                                        </div>
                                    );
                                }

                                if (isVideoAttachment(attachment)) {
                                    return (
                                        <video
                                            key={`${attachment.url}-${index}`}
                                            src={attachment.url}
                                            controls
                                            className="border-border/70 max-h-96 w-full rounded-md border bg-black sm:col-span-2"
                                        />
                                    );
                                }

                                return (
                                    <a
                                        key={`${attachment.url}-${index}`}
                                        href={attachment.url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="border-border/70 bg-muted/20 block aspect-[4/3] overflow-hidden rounded-md border"
                                    >
                                        <img src={attachment.url} alt={attachment.name} className="size-full object-cover" />
                                    </a>
                                );
                            })}
                        </div>
                    )}

                    {fileAttachments.length > 0 && (
                        <div className="mt-4 grid gap-2 sm:grid-cols-2">
                            {fileAttachments.map((attachment, index) => (
                                <div
                                    key={`${attachment.url}-${index}`}
                                    className="border-border/70 flex min-w-0 items-center gap-3 rounded-md border p-3"
                                >
                                    <div className="bg-primary/10 text-primary flex size-10 shrink-0 items-center justify-center rounded-md">
                                        <FileText className="size-5" />
                                    </div>
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-medium">{attachment.name}</p>
                                        <p className="text-muted-foreground text-xs">
                                            {attachment.kind === "file" ? "File attachment" : "External link"}
                                        </p>
                                    </div>
                                    <a
                                        href={attachment.url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="hover:bg-muted flex size-10 shrink-0 items-center justify-center rounded-md"
                                        aria-label={`Open ${attachment.name}`}
                                    >
                                        {attachment.kind === "file" ? <Download className="size-4" /> : <ExternalLink className="size-4" />}
                                    </a>
                                </div>
                            ))}
                        </div>
                    )}
                </div>

                {!isFaculty && submittable && (
                    <footer className="border-border/70 mt-4 space-y-3 border-t pt-4">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div className="space-y-1">
                                {mySub?.is_excused ? (
                                    <p className="text-sm font-medium">Excused by instructor</p>
                                ) : mySub && (mySub.status === "graded" || mySub.status === "returned" || mySub.points != null) ? (
                                    <>
                                        <p className="text-sm font-medium text-emerald-700 dark:text-emerald-400">
                                            {formatSubmissionScore(mySub.points, post.total_points)}
                                        </p>
                                        {mySub.feedback && (
                                            <p className="bg-muted/40 rounded-md border px-2.5 py-1.5 text-xs leading-relaxed">
                                                <span className="font-semibold">Feedback:</span> {mySub.feedback}
                                            </p>
                                        )}
                                    </>
                                ) : mySub && mySub.status === "submitted" ? (
                                    <p className="text-sm font-medium">
                                        {mySub.is_late ? "Turned in late" : "Turned in"}
                                        {mySub.submitted_at ? ` · ${formatClassDate(mySub.submitted_at, true)}` : ""}
                                        {mySub.attempt_number && mySub.attempt_number > 1 ? ` · Attempt #${mySub.attempt_number}` : ""}
                                    </p>
                                ) : (
                                    <p className={cn("text-sm", overdue ? "text-destructive" : "text-muted-foreground")}>
                                        {isUnsubmitted
                                            ? "Submission retracted. Ready to resubmit."
                                            : overdue
                                              ? "Missing · Past due date."
                                              : "Assigned · Not turned in yet."}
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
                                        onClick={() => setAttemptsOpen((v) => !v)}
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
                                        disabled={unsubmitting}
                                        onClick={handleUnsubmit}
                                        className="gap-1.5"
                                    >
                                        <RotateCcw className="size-3.5" />
                                        {unsubmitting ? "Unsubmitting..." : "Unsubmit"}
                                    </Button>
                                )}
                                {allowSubmit && onSubmit && (
                                    <Button type="button" className="min-h-10 sm:w-auto" onClick={() => onSubmit(post)}>
                                        <Send className="size-4" />
                                        {isUnsubmitted ? "Resubmit work" : `Submit ${typeMeta.label.toLowerCase()}`}
                                    </Button>
                                )}
                            </div>
                        </div>

                        {attemptsOpen && attempts.length > 0 && (
                            <div className="bg-muted/25 space-y-1.5 rounded-md border p-3 text-xs">
                                <p className="font-semibold">Attempt History</p>
                                {attempts.map((attempt) => (
                                    <div key={attempt.attempt_number} className="flex flex-wrap items-center justify-between gap-2 border-t pt-1.5 first:border-t-0 first:pt-0">
                                        <span>
                                            Attempt #{attempt.attempt_number} · {attempt.status}
                                            {attempt.is_late ? " (Late)" : ""}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {attempt.points != null ? formatSubmissionScore(attempt.points, post.total_points) : formatClassDate(attempt.submitted_at, true)}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </footer>
                )}

                {resolvedClassId > 0 && (
                    <div className="border-border/70 mt-3 border-t pt-3">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="text-muted-foreground h-8 gap-1.5 px-2 text-xs"
                            onClick={() => setCommentsOpen((v) => !v)}
                        >
                            <MessageSquare className="size-3.5" />
                            Comments {commentCount > 0 ? `(${commentCount})` : ""}
                            <ChevronDown className={cn("size-3.5 transition-transform", commentsOpen && "rotate-180")} />
                        </Button>

                        {commentsOpen && (
                            <ClassCommentsSection
                                classId={resolvedClassId}
                                postId={post.id}
                                viewer={viewer}
                                comments={post.comments ?? []}
                                students={students}
                                compact
                            />
                        )}
                    </div>
                )}
            </article>
        </Card>
    );
}
