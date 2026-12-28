import { Avatar, AvatarFallback, AvatarImage } from "@/components/ui/avatar";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Textarea } from "@/components/ui/textarea";
import { formatClassDate } from "@/lib/classroom";
import type { ClassCommentEntry } from "@/types/class-detail-types";
import { router } from "@inertiajs/react";
import { Lock, MessageSquare, Send, Trash2 } from "lucide-react";
import { FormEvent, useEffect, useMemo, useState } from "react";
import { toast } from "sonner";

interface ClassCommentsSectionProps {
    classId: number;
    postId: number;
    viewer: "faculty" | "student";
    comments?: ClassCommentEntry[];
    visibilityMode?: "class" | "private" | "both";
    targetStudentId?: number | string | null;
    targetStudentName?: string | null;
    students?: Array<{ id: number | string; student_db_id?: number | string | null; name: string }>;
    compact?: boolean;
}

export function ClassCommentsSection({
    classId,
    postId,
    viewer,
    comments = [],
    visibilityMode = "both",
    targetStudentId = null,
    targetStudentName = null,
    students = [],
    compact = false,
}: ClassCommentsSectionProps) {
    const [activeTab, setActiveTab] = useState<"class" | "private">(visibilityMode === "private" ? "private" : "class");
    const [selectedStudentId, setSelectedStudentId] = useState<string>(() =>
        targetStudentId != null ? String(targetStudentId) : "",
    );
    const [body, setBody] = useState("");
    const [submitting, setSubmitting] = useState(false);

    useEffect(() => {
        if (targetStudentId != null) {
            setSelectedStudentId(String(targetStudentId));
        }
    }, [targetStudentId]);

    useEffect(() => {
        if (visibilityMode === "class" || visibilityMode === "private") {
            setActiveTab(visibilityMode);
        }
    }, [visibilityMode]);

    const effectiveVisibility = visibilityMode === "both" ? activeTab : visibilityMode;

    const visibleComments = useMemo(() => {
        return comments.filter((c) => {
            if (c.visibility !== effectiveVisibility) return false;
            if (effectiveVisibility === "private" && viewer === "faculty") {
                const filterId = targetStudentId != null ? String(targetStudentId) : selectedStudentId;
                if (filterId) {
                    return String(c.student_id ?? "") === filterId;
                }
            }
            return true;
        });
    }, [comments, effectiveVisibility, selectedStudentId, targetStudentId, viewer]);

    const classCount = useMemo(() => comments.filter((c) => c.visibility === "class").length, [comments]);
    const privateCount = useMemo(() => {
        return comments.filter((c) => {
            if (c.visibility !== "private") return false;
            if (viewer === "faculty" && targetStudentId != null) {
                return String(c.student_id ?? "") === String(targetStudentId);
            }
            return true;
        }).length;
    }, [comments, targetStudentId, viewer]);

    const baseRoutePrefix = viewer === "faculty" ? "/faculty" : "/student";

    const handleSubmit = (event: FormEvent) => {
        event.preventDefault();
        const trimmed = body.trim();
        if (!trimmed || submitting) return;

        const studentTarget =
            effectiveVisibility === "private" && viewer === "faculty"
                ? targetStudentId != null
                    ? Number(targetStudentId)
                    : selectedStudentId
                      ? Number(selectedStudentId)
                      : null
                : null;

        if (effectiveVisibility === "private" && viewer === "faculty" && !studentTarget) {
            toast.error("Select a student to send a private comment.");
            return;
        }

        const payload: Record<string, unknown> = {
            body: trimmed,
            visibility: effectiveVisibility,
        };
        if (studentTarget) {
            payload.student_id = studentTarget;
        }

        setSubmitting(true);
        router.post(`${baseRoutePrefix}/classes/${classId}/posts/${postId}/comments`, payload as Record<string, string | number>, {
            preserveScroll: true,
            onSuccess: () => {
                setBody("");
                toast.success(effectiveVisibility === "private" ? "Private comment sent." : "Comment posted.");
            },
            onError: () => {
                toast.error("Could not post comment.");
            },
            onFinish: () => setSubmitting(false),
        });
    };

    const handleDelete = (commentId: number) => {
        router.delete(`${baseRoutePrefix}/classes/${classId}/posts/${postId}/comments/${commentId}`, {
            preserveScroll: true,
            onSuccess: () => toast.success("Comment removed."),
            onError: () => toast.error("Could not remove comment."),
        });
    };

    const studentOptions = useMemo(
        () =>
            students
                .filter((s) => s.student_db_id != null)
                .map((s) => ({ id: String(s.student_db_id), name: s.name })),
        [students],
    );

    return (
        <div className={compact ? "space-y-3" : "border-border/70 mt-4 space-y-3 border-t pt-4"}>
            {visibilityMode === "both" && (
                <div className="flex flex-wrap items-center gap-2">
                    <Button
                        type="button"
                        size="sm"
                        variant={activeTab === "class" ? "secondary" : "ghost"}
                        className="h-8 gap-1.5 text-xs"
                        onClick={() => setActiveTab("class")}
                    >
                        <MessageSquare className="size-3.5" />
                        Class comments
                        {classCount > 0 && (
                            <Badge variant="outline" className="h-4 px-1 text-[10px]">
                                {classCount}
                            </Badge>
                        )}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant={activeTab === "private" ? "secondary" : "ghost"}
                        className="h-8 gap-1.5 text-xs"
                        onClick={() => setActiveTab("private")}
                    >
                        <Lock className="size-3.5" />
                        Private comments
                        {privateCount > 0 && (
                            <Badge variant="outline" className="h-4 px-1 text-[10px]">
                                {privateCount}
                            </Badge>
                        )}
                    </Button>
                </div>
            )}

            {effectiveVisibility === "private" && viewer === "faculty" && targetStudentId == null && (
                <div className="flex items-center gap-2">
                    <select
                        value={selectedStudentId}
                        onChange={(e) => setSelectedStudentId(e.target.value)}
                        className="bg-background border-input h-8 rounded-md border px-2.5 text-xs"
                        aria-label="Select student for private comment"
                    >
                        <option value="">Select student for private comment...</option>
                        {studentOptions.map((s) => (
                            <option key={s.id} value={s.id}>
                                {s.name}
                            </option>
                        ))}
                    </select>
                </div>
            )}

            {effectiveVisibility === "private" && targetStudentName && (
                <p className="text-muted-foreground flex items-center gap-1.5 text-xs">
                    <Lock className="size-3" />
                    Private thread with {targetStudentName}
                </p>
            )}

            {visibleComments.length > 0 ? (
                <div className="space-y-2.5">
                    {visibleComments.map((comment) => (
                        <div key={comment.id} className="bg-muted/35 flex items-start gap-2.5 rounded-md border px-3 py-2.5">
                            <Avatar className="size-7 shrink-0">
                                <AvatarImage src={comment.author_avatar || undefined} alt={comment.author_name} />
                                <AvatarFallback className="text-[11px]">
                                    {comment.author_name.slice(0, 1).toUpperCase()}
                                </AvatarFallback>
                            </Avatar>
                            <div className="min-w-0 flex-1">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <span className="text-xs font-semibold">{comment.author_name}</span>
                                        {comment.visibility === "private" && (
                                            <Badge variant="outline" className="h-4 px-1 text-[10px]">
                                                Private{comment.student_name ? ` · ${comment.student_name}` : ""}
                                            </Badge>
                                        )}
                                        {comment.created_at && (
                                            <span className="text-muted-foreground text-[11px]">
                                                {formatClassDate(comment.created_at, true)}
                                            </span>
                                        )}
                                    </div>
                                    {comment.can_delete && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="text-muted-foreground hover:text-destructive size-6"
                                            onClick={() => handleDelete(comment.id)}
                                            aria-label="Delete comment"
                                        >
                                            <Trash2 className="size-3.5" />
                                        </Button>
                                    )}
                                </div>
                                <p className="mt-1 text-xs leading-relaxed whitespace-pre-wrap">{comment.body}</p>
                            </div>
                        </div>
                    ))}
                </div>
            ) : (
                <p className="text-muted-foreground text-xs">
                    {effectiveVisibility === "private"
                        ? "No private comments yet."
                        : "No class comments yet. Start the conversation below."}
                </p>
            )}

            <form onSubmit={handleSubmit} className="flex items-end gap-2">
                <Textarea
                    value={body}
                    onChange={(e) => setBody(e.target.value)}
                    placeholder={
                        effectiveVisibility === "private"
                            ? viewer === "student"
                                ? "Send a private comment to your instructor..."
                                : "Reply privately to student..."
                            : "Add a class comment..."
                    }
                    rows={1}
                    className="min-h-9 resize-none text-xs"
                />
                <Button type="submit" size="sm" disabled={submitting || !body.trim()} className="h-9 shrink-0 gap-1">
                    <Send className="size-3.5" />
                    Send
                </Button>
            </form>
        </div>
    );
}
