import { FilePreview } from "@/components/class/file-preview";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from "@/components/ui/collapsible";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { RadioGroup, RadioGroupItem } from "@/components/ui/radio-group";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Separator } from "@/components/ui/separator";
import { Switch } from "@/components/ui/switch";
import { Textarea } from "@/components/ui/textarea";
import type { GradingConfigPayload } from "@/pages/administrators/system-management/types";
import {
    AssignmentRubricCriterion,
    AssignmentRubricLevel,
    ClassGradingSetup,
    ClassTopicEntry,
    StudentEntry,
} from "@/types/class-detail-types";
import { router, useForm } from "@inertiajs/react";
import { IconChevronDown, IconPaperclip, IconPlus, IconSearch, IconTrash, IconUsers, IconX } from "@tabler/icons-react";
import axios from "axios";
import { ChangeEvent, FormEvent, useEffect, useMemo, useRef, useState } from "react";
import { toast } from "sonner";

export interface ComposerPostInput {
    id: number;
    title: string;
    content?: string | null;
    instruction?: string | null;
    type?: string | null;
    publication_status?: string | null;
    published_at?: string | null;
    due_date?: string | null;
    due_at?: string | null;
    late_policy?: string | null;
    allow_unsubmit?: boolean | null;
    topic_id?: number | null;
    grading_category_id?: number | null;
    term_period_key?: string | null;
    total_points?: number | null;
    assigned_faculty_id?: string | null;
    audience_mode?: string | null;
    assigned_student_ids?: number[] | null;
    rubric?: AssignmentRubricCriterion[] | null;
    attachments?: { name: string; url: string; kind: "link" | "file" }[] | null;
}

interface AssignmentComposerDialogProps {
    classId: number;
    classCode: string;
    classSection: string;
    currentFacultyId: string | null;
    students: StudentEntry[];
    topics?: ClassTopicEntry[];
    gradingSetup?: ClassGradingSetup | null;
    gradingPolicy?: GradingConfigPayload;
    defaultType?: "assignment" | "activity" | "quiz" | "announcement";
    mode?: "create" | "edit";
    post?: ComposerPostInput | null;
    trigger?: React.ReactNode;
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
}

type PostTypeOption = "assignment" | "activity" | "quiz" | "announcement";
type PublicationMode = "published" | "scheduled" | "draft";
type LatePolicyOption = "allow" | "mark_late" | "block";

interface AssignmentComposerForm {
    title: string;
    content: string;
    instruction: string;
    type: PostTypeOption;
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
    assigned_faculty_id: string | null;
    audience_mode: "all_students" | "specific_students";
    assigned_student_ids: number[];
    rubric: AssignmentRubricCriterion[];
    attachments: { name: string; url: string; kind: "link" | "file" }[];
    files: File[];
}

const MAX_FILE_SIZE_MB = 50;
const MAX_FILE_SIZE = MAX_FILE_SIZE_MB * 1024 * 1024;

const createRubricLevel = (): AssignmentRubricLevel => ({
    title: "",
    description: "",
});

const createRubricCriterion = (): AssignmentRubricCriterion => ({
    title: "",
    description: "",
    points: 0,
    levels: [createRubricLevel()],
});

function toDateTimeLocalValue(isoOrDate?: string | null): string {
    if (!isoOrDate) return "";
    if (/^\d{4}-\d{2}-\d{2}$/.test(isoOrDate)) {
        return `${isoOrDate}T23:59`;
    }
    const d = new Date(isoOrDate);
    if (Number.isNaN(d.getTime())) return "";
    const yyyy = d.getFullYear();
    const mm = String(d.getMonth() + 1).padStart(2, "0");
    const dd = String(d.getDate()).padStart(2, "0");
    const hh = String(d.getHours()).padStart(2, "0");
    const min = String(d.getMinutes()).padStart(2, "0");
    return `${yyyy}-${mm}-${dd}T${hh}:${min}`;
}

export function AssignmentComposerDialog({
    classId,
    classCode,
    classSection,
    currentFacultyId,
    students,
    topics: initialTopics = [],
    gradingSetup,
    gradingPolicy,
    defaultType = "assignment",
    mode = "create",
    post = null,
    trigger,
    open: controlledOpen,
    onOpenChange,
}: AssignmentComposerDialogProps) {
    const [internalOpen, setInternalOpen] = useState(false);
    const isControlled = controlledOpen !== undefined && onOpenChange !== undefined;
    const open = isControlled ? controlledOpen : internalOpen;
    const setOpen = isControlled ? onOpenChange : setInternalOpen;

    const [rubricOpen, setRubricOpen] = useState(false);
    const [studentSearch, setStudentSearch] = useState("");
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [localTopics, setLocalTopics] = useState<ClassTopicEntry[]>(initialTopics);
    const [creatingTopic, setCreatingTopic] = useState(false);
    const [newTopicTitle, setNewTopicTitle] = useState("");
    const [savingTopic, setSavingTopic] = useState(false);
    const fileInputRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        setLocalTopics(initialTopics);
    }, [initialTopics]);

    const getInitialForm = (): AssignmentComposerForm => {
        if (mode === "edit" && post) {
            const isUngraded = post.total_points === null || post.total_points === undefined;
            return {
                title: post.title ?? "",
                content: post.content ?? "",
                instruction: post.instruction ?? "",
                type: (post.type as PostTypeOption) || "assignment",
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
                assigned_faculty_id: post.assigned_faculty_id ?? currentFacultyId,
                audience_mode: (post.audience_mode as AssignmentComposerForm["audience_mode"]) ?? "all_students",
                assigned_student_ids: post.assigned_student_ids ?? [],
                rubric: post.rubric ?? [],
                attachments: post.attachments ?? [],
                files: [],
            };
        }

        return {
            title: "",
            content: "",
            instruction: "",
            type: defaultType,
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
            assigned_faculty_id: currentFacultyId,
            audience_mode: "all_students",
            assigned_student_ids: [],
            rubric: [],
            attachments: [],
            files: [],
        };
    };

    const form = useForm<AssignmentComposerForm>(getInitialForm());

    useEffect(() => {
        if (open) {
            const initial = getInitialForm();
            form.setData(initial);
            form.clearErrors();
            setRubricOpen((post?.rubric?.length ?? 0) > 0);
            setStudentSearch("");
            setCreatingTopic(false);
            setNewTopicTitle("");
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, post?.id, mode, defaultType]);

    const filteredStudents = useMemo(() => {
        const query = studentSearch.trim().toLowerCase();
        if (query === "") {
            return students;
        }

        return students.filter((student) => {
            return student.name.toLowerCase().includes(query) || student.student_id.toLowerCase().includes(query);
        });
    }, [students, studentSearch]);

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
    const isSubmittableType = form.data.type !== "announcement";
    const selectedStudentCount = form.data.audience_mode === "all_students" ? students.length : form.data.assigned_student_ids.length;

    const canSubmit =
        form.data.title.trim() !== "" &&
        (!isSubmittableType || form.data.is_ungraded || form.data.total_points > 0) &&
        (form.data.publication_status !== "scheduled" || form.data.published_at.trim() !== "");

    const handleCreateInlineTopic = async () => {
        const title = newTopicTitle.trim();
        if (!title || savingTopic) return;
        setSavingTopic(true);
        try {
            const response = await axios.post(`/faculty/classes/${classId}/topics`, { title });
            const created = (response.data?.data ?? response.data?.topic) as ClassTopicEntry | undefined;
            if (created?.id) {
                setLocalTopics((prev) => [...prev, created]);
                form.setData("topic_id", String(created.id));
            }
            setCreatingTopic(false);
            setNewTopicTitle("");
            toast.success(`Topic "${title}" created.`);
            router.reload({ only: ["topics"] });
        } catch {
            toast.error("Could not create topic.");
        } finally {
            setSavingTopic(false);
        }
    };

    const handleFilesSelected = (event: ChangeEvent<HTMLInputElement>) => {
        if (!event.target.files) return;

        const incomingFiles = Array.from(event.target.files);
        const oversizedFiles = incomingFiles.filter((file) => file.size > MAX_FILE_SIZE);
        const validFiles = incomingFiles.filter((file) => file.size <= MAX_FILE_SIZE);

        if (oversizedFiles.length > 0) {
            const names = oversizedFiles.map((file) => file.name).join(", ");
            toast.error(`These files exceed ${MAX_FILE_SIZE_MB}MB: ${names}`);
        }

        if (validFiles.length > 0) {
            form.setData("files", [...form.data.files, ...validFiles]);
        }

        event.target.value = "";
    };

    const handleRemoveFile = (index: number) => {
        form.setData(
            "files",
            form.data.files.filter((_, fileIndex) => fileIndex !== index),
        );
    };

    const handleRemoveAttachment = (index: number) => {
        form.setData(
            "attachments",
            form.data.attachments.filter((_, attachmentIndex) => attachmentIndex !== index),
        );
    };

    const handleToggleSpecificStudent = (enrollmentId: number, checked: boolean) => {
        if (checked) {
            form.setData("assigned_student_ids", [...form.data.assigned_student_ids, enrollmentId]);
            return;
        }

        form.setData(
            "assigned_student_ids",
            form.data.assigned_student_ids.filter((studentId) => studentId !== enrollmentId),
        );
    };

    const handleSelectAllVisible = () => {
        const visibleIds = filteredStudents.map((student) => Number(student.id));
        form.setData("assigned_student_ids", Array.from(new Set([...form.data.assigned_student_ids, ...visibleIds])));
    };

    const handleClearSpecificStudents = () => {
        form.setData("assigned_student_ids", []);
    };

    const handleUpdateCriterion = (index: number, patch: Partial<AssignmentRubricCriterion>) => {
        form.setData(
            "rubric",
            form.data.rubric.map((criterion, criterionIndex) => (criterionIndex === index ? { ...criterion, ...patch } : criterion)),
        );
    };

    const handleRemoveCriterion = (index: number) => {
        const nextRubric = form.data.rubric.filter((_, criterionIndex) => criterionIndex !== index);
        form.setData("rubric", nextRubric);
        if (nextRubric.length === 0) setRubricOpen(false);
    };

    const handleAddCriterion = () => {
        if (!rubricOpen) setRubricOpen(true);
        form.setData("rubric", [...form.data.rubric, createRubricCriterion()]);
    };

    const handleUpdateLevel = (criterionIndex: number, levelIndex: number, patch: Partial<AssignmentRubricLevel>) => {
        const nextRubric = form.data.rubric.map((criterion, currentCriterionIndex) => {
            if (currentCriterionIndex !== criterionIndex) return criterion;
            return {
                ...criterion,
                levels: criterion.levels.map((level, currentLevelIndex) => (currentLevelIndex === levelIndex ? { ...level, ...patch } : level)),
            };
        });
        form.setData("rubric", nextRubric);
    };

    const handleAddLevel = (criterionIndex: number) => {
        const nextRubric = form.data.rubric.map((criterion, currentCriterionIndex) => {
            if (currentCriterionIndex !== criterionIndex) return criterion;
            return { ...criterion, levels: [...criterion.levels, createRubricLevel()] };
        });
        form.setData("rubric", nextRubric);
    };

    const handleRemoveLevel = (criterionIndex: number, levelIndex: number) => {
        const nextRubric = form.data.rubric.map((criterion, currentCriterionIndex) => {
            if (currentCriterionIndex !== criterionIndex) return criterion;
            return { ...criterion, levels: criterion.levels.filter((_, currentLevelIndex) => currentLevelIndex !== levelIndex) };
        });
        form.setData("rubric", nextRubric);
    };

    const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (isSubmitting) return;

        if (isSubmittableType && form.data.audience_mode === "specific_students" && form.data.assigned_student_ids.length === 0) {
            toast.error("Select at least one student or assign to all students.");
            return;
        }

        if (isSubmittableType && !form.data.is_ungraded && form.data.total_points <= 0) {
            toast.error("Points must be greater than zero, or mark as Ungraded.");
            return;
        }

        const totalUploadSize = form.data.files.reduce((size, file) => size + file.size, 0);
        if (totalUploadSize > MAX_FILE_SIZE) {
            toast.error(`Total attachment size must be ${MAX_FILE_SIZE_MB}MB or less.`);
            return;
        }

        form.clearErrors();
        const formData = new FormData();
        formData.append("title", form.data.title);
        formData.append("content", form.data.content);
        formData.append("type", form.data.type);
        formData.append("publication_status", form.data.publication_status);
        if (form.data.publication_status === "scheduled" && form.data.published_at) {
            formData.append("published_at", new Date(form.data.published_at).toISOString());
        } else if (mode === "edit") {
            formData.append("published_at", "");
        }
        formData.append("assigned_faculty_id", form.data.assigned_faculty_id ?? "");

        if (form.data.topic_id && form.data.topic_id !== "none") {
            formData.append("topic_id", form.data.topic_id);
        } else if (mode === "edit") {
            formData.append("topic_id", "");
        }

        if (isSubmittableType) {
            formData.append("instruction", form.data.instruction);
            if (form.data.due_at) {
                const dueDateObj = new Date(form.data.due_at);
                if (!Number.isNaN(dueDateObj.getTime())) {
                    formData.append("due_at", dueDateObj.toISOString());
                    formData.append("due_date", form.data.due_at.slice(0, 10));
                }
            } else if (mode === "edit") {
                formData.append("due_at", "");
                formData.append("due_date", "");
            }
            if (!form.data.is_ungraded) {
                formData.append("total_points", String(form.data.total_points));
            } else if (mode === "edit") {
                formData.append("total_points", "");
            }
            if (form.data.grading_category_id && form.data.grading_category_id !== "none") {
                formData.append("grading_category_id", form.data.grading_category_id);
            } else if (mode === "edit") {
                formData.append("grading_category_id", "");
            }
            if (form.data.term_period_key && form.data.term_period_key !== "none") {
                formData.append("term_period_key", form.data.term_period_key);
            } else if (mode === "edit") {
                formData.append("term_period_key", "");
            }
            formData.append("late_policy", form.data.late_policy);
            formData.append("allow_unsubmit", form.data.allow_unsubmit ? "1" : "0");
            formData.append("audience_mode", form.data.audience_mode);

            form.data.assigned_student_ids.forEach((id, index) => {
                formData.append(`assigned_student_ids[${index}]`, String(id));
            });

            if (mode === "edit" && form.data.rubric.length === 0) {
                formData.append("rubric", "");
            }

            form.data.rubric.forEach((criterion, criterionIndex) => {
                formData.append(`rubric[${criterionIndex}][title]`, criterion.title);
                formData.append(`rubric[${criterionIndex}][description]`, criterion.description ?? "");
                formData.append(`rubric[${criterionIndex}][points]`, String(criterion.points));

                criterion.levels.forEach((level, levelIndex) => {
                    formData.append(`rubric[${criterionIndex}][levels][${levelIndex}][title]`, level.title);
                    formData.append(`rubric[${criterionIndex}][levels][${levelIndex}][description]`, level.description ?? "");
                });
            });
        }

        // Send explicit attachments_present flag so clearing all existing attachments on edit reconciles cleanly.
        formData.append("attachments_present", "1");
        form.data.attachments.forEach((attachment, index) => {
            formData.append(`attachments[${index}][name]`, attachment.name);
            formData.append(`attachments[${index}][url]`, attachment.url);
            formData.append(`attachments[${index}][kind]`, attachment.kind);
        });

        form.data.files.forEach((file, index) => {
            formData.append(`files[${index}]`, file);
        });

        if (mode === "edit" && post) {
            formData.append("_method", "PUT");
            router.post(`/faculty/classes/${classId}/posts/${post.id}`, formData, {
                forceFormData: true,
                preserveScroll: true,
                onStart: () => setIsSubmitting(true),
                onSuccess: () => {
                    toast.success("Post updated.");
                    setOpen(false);
                },
                onError: (errors) => {
                    form.setError(errors);
                    toast.error("Please review the form and try again.");
                },
                onFinish: () => setIsSubmitting(false),
            });
        } else {
            router.post(`/faculty/classes/${classId}/posts`, formData, {
                forceFormData: true,
                preserveScroll: true,
                onStart: () => setIsSubmitting(true),
                onSuccess: () => {
                    toast.success(
                        form.data.publication_status === "draft"
                            ? "Saved as draft."
                            : form.data.publication_status === "scheduled"
                              ? "Post scheduled."
                              : "Posted to class.",
                    );
                    setOpen(false);
                },
                onError: (errors) => {
                    form.setError(errors);
                    toast.error("Please review the form and try again.");
                },
                onFinish: () => setIsSubmitting(false),
            });
        }
    };

    return (
        <div className={mode === "create" ? "flex justify-end" : undefined}>
            <Dialog open={open} onOpenChange={setOpen}>
                {mode === "create" ? (
                    trigger ? (
                        <DialogTrigger asChild>{trigger}</DialogTrigger>
                    ) : (
                        <DialogTrigger asChild>
                            <Button className="rounded-full">
                                <IconPlus className="mr-2 size-4" />
                                Create classwork
                            </Button>
                        </DialogTrigger>
                    )
                ) : (
                    trigger && <DialogTrigger asChild>{trigger}</DialogTrigger>
                )}

                <DialogContent className="flex h-[100dvh] max-h-[100dvh] w-screen max-w-none flex-col gap-0 overflow-hidden rounded-none border-0 p-0 sm:h-auto sm:max-h-[90dvh] sm:w-full sm:max-w-4xl sm:rounded-lg sm:border">
                    <DialogHeader className="shrink-0 space-y-2 px-4 pt-5 pb-4 text-left sm:px-8 sm:pt-6 sm:pb-5">
                        <Badge variant="secondary" className="w-fit text-xs font-medium">
                            Classroom Composer
                        </Badge>
                        <DialogTitle className="text-xl font-semibold tracking-tight">
                            {mode === "edit" ? "Edit class post" : "Create classwork or announcement"}
                        </DialogTitle>
                        <p className="text-muted-foreground text-sm">
                            {classCode} · Section {classSection}
                        </p>
                    </DialogHeader>

                    <Separator />

                    <form onSubmit={handleSubmit} className="flex min-h-0 flex-1 flex-col overflow-hidden">
                        <div className="min-h-0 flex-1 overflow-y-auto pr-1">
                            <div className="space-y-5 px-4 py-5 sm:space-y-6 sm:px-8 sm:py-6">
                                <section className="space-y-4 rounded-lg border p-4 sm:p-5">
                                    <p className="text-sm font-semibold">1. Details &amp; Topic</p>

                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <div className="space-y-2">
                                            <Label>Post Type</Label>
                                            <Select
                                                value={form.data.type}
                                                onValueChange={(value) => form.setData("type", value as PostTypeOption)}
                                            >
                                                <SelectTrigger className="h-11">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="assignment">Assignment</SelectItem>
                                                    <SelectItem value="activity">Activity</SelectItem>
                                                    <SelectItem value="quiz">Quiz</SelectItem>
                                                    <SelectItem value="announcement">Announcement</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </div>

                                        <div className="space-y-2">
                                            <div className="flex items-center justify-between">
                                                <Label>Topic / Learning Module</Label>
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    className="h-6 px-2 text-xs"
                                                    onClick={() => setCreatingTopic((v) => !v)}
                                                >
                                                    {creatingTopic ? "Cancel" : "+ New topic"}
                                                </Button>
                                            </div>
                                            {creatingTopic ? (
                                                <div className="flex gap-2">
                                                    <Input
                                                        value={newTopicTitle}
                                                        onChange={(e) => setNewTopicTitle(e.target.value)}
                                                        placeholder="e.g. Module 2: Calculus"
                                                        className="h-11"
                                                    />
                                                    <Button
                                                        type="button"
                                                        onClick={handleCreateInlineTopic}
                                                        disabled={!newTopicTitle.trim() || savingTopic}
                                                        className="h-11"
                                                    >
                                                        {savingTopic ? "Saving..." : "Add"}
                                                    </Button>
                                                </div>
                                            ) : (
                                                <Select
                                                    value={form.data.topic_id}
                                                    onValueChange={(value) => form.setData("topic_id", value)}
                                                >
                                                    <SelectTrigger className="h-11">
                                                        <SelectValue placeholder="No topic" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="none">No topic</SelectItem>
                                                        {localTopics.map((topic) => (
                                                            <SelectItem key={topic.id} value={String(topic.id)}>
                                                                {topic.title}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            )}
                                        </div>
                                    </div>

                                    <div className="space-y-2">
                                        <Label htmlFor="assignment-title" className="text-sm font-medium">
                                            Title
                                        </Label>
                                        <Input
                                            id="assignment-title"
                                            value={form.data.title}
                                            onChange={(event) => form.setData("title", event.target.value)}
                                            placeholder="e.g., Unit 3 Problem Set"
                                            className="h-11"
                                            required
                                        />
                                        {form.errors.title && <p className="text-destructive text-xs">{form.errors.title}</p>}
                                    </div>

                                    <div className="space-y-2">
                                        <div className="flex items-center justify-between">
                                            <Label htmlFor="assignment-instruction" className="text-sm font-medium">
                                                {isSubmittableType ? "Instructions" : "Message"}
                                            </Label>
                                            <span className="text-muted-foreground text-xs">Max {MAX_FILE_SIZE_MB}MB per file</span>
                                        </div>

                                        <div className="overflow-hidden rounded-lg border">
                                            <Textarea
                                                id="assignment-instruction"
                                                value={isSubmittableType ? form.data.instruction : form.data.content}
                                                onChange={(event) =>
                                                    isSubmittableType
                                                        ? form.setData("instruction", event.target.value)
                                                        : form.setData("content", event.target.value)
                                                }
                                                placeholder="Describe what students should do, include any requirements, resources, or steps to follow..."
                                                rows={5}
                                                className="min-h-[130px] resize-none border-0 text-sm shadow-none focus-visible:ring-0"
                                            />

                                            {(form.data.attachments.length > 0 || form.data.files.length > 0) && (
                                                <div className="space-y-2 overflow-x-hidden px-3 pb-3">
                                                    {form.data.attachments.map((attachment, index) => (
                                                        <FilePreview
                                                            key={`attachment-${attachment.url}-${index}`}
                                                            name={attachment.name}
                                                            url={attachment.url}
                                                            kind={attachment.kind}
                                                            onRemove={() => handleRemoveAttachment(index)}
                                                        />
                                                    ))}

                                                    {form.data.files.map((file, index) => (
                                                        <FilePreview
                                                            key={`file-${file.name}-${index}`}
                                                            name={file.name}
                                                            size={file.size}
                                                            kind="file"
                                                            file={file}
                                                            onRemove={() => handleRemoveFile(index)}
                                                        />
                                                    ))}
                                                </div>
                                            )}

                                            <div className="bg-muted/20 flex min-w-0 items-center justify-between gap-2 rounded-b-xl border-t px-3 py-2">
                                                <Button type="button" variant="ghost" size="sm" onClick={() => fileInputRef.current?.click()}>
                                                    <IconPaperclip className="mr-2 size-4" />
                                                    {form.data.attachments.length > 0 || form.data.files.length > 0
                                                        ? "Add attachment"
                                                        : "Attach file"}
                                                </Button>
                                                {(form.data.attachments.length > 0 || form.data.files.length > 0) && (
                                                    <Badge variant="secondary" className="shrink-0 text-xs font-normal">
                                                        {form.data.attachments.length + form.data.files.length} item
                                                        {form.data.attachments.length + form.data.files.length > 1 ? "s" : ""}
                                                    </Badge>
                                                )}
                                            </div>
                                        </div>

                                        {form.errors.instruction && <p className="text-destructive text-xs">{form.errors.instruction}</p>}
                                        <input ref={fileInputRef} type="file" multiple className="hidden" onChange={handleFilesSelected} />
                                    </div>
                                </section>

                                <section className="space-y-4 rounded-lg border p-4 sm:p-5">
                                    <p className="text-sm font-semibold">2. Publishing &amp; Grading Options</p>

                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <div className="space-y-2">
                                            <Label>Publishing</Label>
                                            <Select
                                                value={form.data.publication_status}
                                                onValueChange={(value) => form.setData("publication_status", value as PublicationMode)}
                                            >
                                                <SelectTrigger className="h-11">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="published">Publish Now</SelectItem>
                                                    <SelectItem value="scheduled">Schedule for Later</SelectItem>
                                                    <SelectItem value="draft">Save as Draft</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </div>

                                        {form.data.publication_status === "scheduled" && (
                                            <div className="space-y-2">
                                                <Label htmlFor="publish-at">Scheduled Publish Date &amp; Time</Label>
                                                <Input
                                                    id="publish-at"
                                                    type="datetime-local"
                                                    value={form.data.published_at}
                                                    onChange={(e) => form.setData("published_at", e.target.value)}
                                                    className="h-11"
                                                    required
                                                />
                                            </div>
                                        )}
                                    </div>

                                    {isSubmittableType && (
                                        <>
                                            <div className="grid gap-4 sm:grid-cols-2">
                                                <div className="space-y-2">
                                                    <div className="flex items-center justify-between">
                                                        <Label htmlFor="assignment-points" className="text-sm font-medium">
                                                            Points
                                                        </Label>
                                                        <label className="flex cursor-pointer items-center gap-2 text-xs">
                                                            <Checkbox
                                                                checked={form.data.is_ungraded}
                                                                onCheckedChange={(checked) => form.setData("is_ungraded", Boolean(checked))}
                                                            />
                                                            Ungraded
                                                        </label>
                                                    </div>
                                                    <Input
                                                        id="assignment-points"
                                                        type="number"
                                                        min={1}
                                                        disabled={form.data.is_ungraded}
                                                        value={form.data.is_ungraded ? "" : form.data.total_points}
                                                        placeholder={form.data.is_ungraded ? "Ungraded (no point cap)" : "100"}
                                                        onChange={(event) => {
                                                            const points = Number(event.target.value);
                                                            form.setData("total_points", Number.isNaN(points) ? 0 : points);
                                                        }}
                                                        className="h-11"
                                                    />
                                                </div>

                                                <div className="space-y-2">
                                                    <Label htmlFor="assignment-due-at" className="text-sm font-medium">
                                                        Due date &amp; time
                                                    </Label>
                                                    <Input
                                                        id="assignment-due-at"
                                                        type="datetime-local"
                                                        value={form.data.due_at}
                                                        onChange={(event) => form.setData("due_at", event.target.value)}
                                                        className="h-11"
                                                    />
                                                </div>
                                            </div>

                                            <div className="grid gap-4 sm:grid-cols-3">
                                                <div className="space-y-2">
                                                    <Label>Grading Category</Label>
                                                    <Select
                                                        value={form.data.grading_category_id}
                                                        onValueChange={(value) => form.setData("grading_category_id", value)}
                                                    >
                                                        <SelectTrigger className="h-11">
                                                            <SelectValue placeholder="Uncategorized" />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            <SelectItem value="none">Uncategorized</SelectItem>
                                                            {categories
                                                                .filter((cat) => cat.id != null)
                                                                .map((cat) => (
                                                                    <SelectItem key={cat.key} value={String(cat.id)}>
                                                                        {cat.label} ({cat.weight}%)
                                                                    </SelectItem>
                                                                ))}
                                                        </SelectContent>
                                                    </Select>
                                                </div>

                                                <div className="space-y-2">
                                                    <Label>Term Period</Label>
                                                    <Select
                                                        value={form.data.term_period_key}
                                                        onValueChange={(value) => form.setData("term_period_key", value)}
                                                    >
                                                        <SelectTrigger className="h-11">
                                                            <SelectValue placeholder="Any term" />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            <SelectItem value="none">Any / General</SelectItem>
                                                            {termComponents.map((comp) => (
                                                                <SelectItem key={comp.key} value={comp.key}>
                                                                    {comp.label}
                                                                </SelectItem>
                                                            ))}
                                                        </SelectContent>
                                                    </Select>
                                                </div>

                                                <div className="space-y-2">
                                                    <Label>Late Submission Policy</Label>
                                                    <Select
                                                        value={form.data.late_policy}
                                                        onValueChange={(value) => form.setData("late_policy", value as LatePolicyOption)}
                                                    >
                                                        <SelectTrigger className="h-11">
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

                                            <div className="flex items-center justify-between rounded-lg border px-4 py-3">
                                                <div>
                                                    <Label htmlFor="allow-unsubmit-toggle" className="text-sm font-medium">
                                                        Allow students to unsubmit &amp; resubmit
                                                    </Label>
                                                    <p className="text-muted-foreground text-xs">
                                                        Students can retract an ungraded submission and upload a revised attempt.
                                                    </p>
                                                </div>
                                                <Switch
                                                    id="allow-unsubmit-toggle"
                                                    checked={form.data.allow_unsubmit}
                                                    onCheckedChange={(checked) => form.setData("allow_unsubmit", checked)}
                                                />
                                            </div>
                                        </>
                                    )}
                                </section>

                                {isSubmittableType && (
                                    <section className="space-y-4 rounded-lg border p-4 sm:p-5">
                                        <div className="flex items-center gap-2">
                                            <IconUsers className="text-muted-foreground size-4" />
                                            <p className="text-sm font-semibold">3. Assign to</p>
                                            <Badge variant="secondary" className="ml-auto text-xs font-normal">
                                                {selectedStudentCount} students
                                            </Badge>
                                        </div>

                                        <RadioGroup
                                            value={form.data.audience_mode}
                                            onValueChange={(value) => {
                                                const nextMode = value as "all_students" | "specific_students";
                                                form.setData("audience_mode", nextMode);
                                                if (nextMode === "all_students") {
                                                    form.setData("assigned_student_ids", []);
                                                }
                                            }}
                                            className="gap-3"
                                        >
                                            <label className="hover:bg-muted/50 has-[[data-state=checked]]:border-primary/50 has-[[data-state=checked]]:bg-primary/5 flex cursor-pointer items-start gap-3 rounded-lg border p-4 transition-colors">
                                                <RadioGroupItem value="all_students" id="audience-all" className="mt-0.5" />
                                                <div className="space-y-0.5">
                                                    <p className="text-sm font-medium">All students</p>
                                                    <p className="text-muted-foreground text-xs">Everyone enrolled in this class</p>
                                                </div>
                                            </label>

                                            <label className="hover:bg-muted/50 has-[[data-state=checked]]:border-primary/50 has-[[data-state=checked]]:bg-primary/5 flex cursor-pointer items-start gap-3 rounded-lg border p-4 transition-colors">
                                                <RadioGroupItem value="specific_students" id="audience-specific" className="mt-0.5" />
                                                <div className="space-y-0.5">
                                                    <p className="text-sm font-medium">Specific students</p>
                                                    <p className="text-muted-foreground text-xs">Select individual students from the roster</p>
                                                </div>
                                            </label>
                                        </RadioGroup>

                                        {form.data.audience_mode === "specific_students" && (
                                            <div className="space-y-3 rounded-lg border p-3">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <div className="relative min-w-0 flex-1">
                                                        <IconSearch className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                                                        <Input
                                                            value={studentSearch}
                                                            onChange={(event) => setStudentSearch(event.target.value)}
                                                            placeholder="Search by name or student ID"
                                                            className="pl-9"
                                                        />
                                                    </div>
                                                    <Button type="button" variant="outline" size="sm" onClick={handleSelectAllVisible}>
                                                        Select visible
                                                    </Button>
                                                    <Button type="button" variant="ghost" size="sm" onClick={handleClearSpecificStudents}>
                                                        Clear
                                                    </Button>
                                                </div>

                                                <div className="max-h-[240px] overflow-y-auto rounded-lg border">
                                                    {filteredStudents.length === 0 ? (
                                                        <p className="text-muted-foreground px-3 py-4 text-sm">No students match your search.</p>
                                                    ) : (
                                                        filteredStudents.map((student) => {
                                                            const enrollmentId = Number(student.id);
                                                            const checked = form.data.assigned_student_ids.includes(enrollmentId);

                                                            return (
                                                                <label
                                                                    key={student.id}
                                                                    className="hover:bg-muted/40 flex cursor-pointer items-center gap-3 px-3 py-2.5 transition-colors"
                                                                >
                                                                    <Checkbox
                                                                        checked={checked}
                                                                        onCheckedChange={(value) =>
                                                                            handleToggleSpecificStudent(enrollmentId, Boolean(value))
                                                                        }
                                                                    />
                                                                    <div className="min-w-0">
                                                                        <p className="text-sm font-medium">{student.name}</p>
                                                                        <p className="text-muted-foreground text-xs">{student.student_id}</p>
                                                                    </div>
                                                                </label>
                                                            );
                                                        })
                                                    )}
                                                </div>
                                            </div>
                                        )}
                                    </section>
                                )}

                                {isSubmittableType && (
                                    <section className="space-y-3 rounded-lg border p-4 sm:p-5">
                                        <Collapsible open={rubricOpen} onOpenChange={setRubricOpen}>
                                            <div className="flex items-center justify-between gap-2">
                                                <div className="flex items-center gap-2">
                                                    <p className="text-sm font-semibold">4. Grading rubric</p>
                                                    <Badge variant="outline" className="text-xs font-normal">
                                                        Optional
                                                    </Badge>
                                                </div>
                                                <CollapsibleTrigger asChild>
                                                    <Button type="button" variant="ghost" size="sm" className="gap-1">
                                                        {form.data.rubric.length === 0 ? "Add rubric" : rubricOpen ? "Collapse" : "Expand"}
                                                        <IconChevronDown className={`size-4 transition-transform ${rubricOpen ? "rotate-180" : ""}`} />
                                                    </Button>
                                                </CollapsibleTrigger>
                                            </div>

                                            <CollapsibleContent className="mt-3 space-y-4">
                                                    {form.data.rubric.length === 0 && (
                                                        <button
                                                            type="button"
                                                            onClick={handleAddCriterion}
                                                            className="border-border/60 hover:border-primary/40 hover:bg-muted/50 flex w-full flex-col items-center justify-center gap-2 rounded-lg border-2 border-dashed py-6 transition-colors"
                                                        >
                                                            <div className="bg-primary/10 flex size-10 items-center justify-center rounded-full">
                                                                <IconPlus className="text-primary size-5" />
                                                            </div>
                                                            <span className="text-muted-foreground text-sm">Add your first rubric criterion</span>
                                                        </button>
                                                    )}

                                                    {form.data.rubric.map((criterion, criterionIndex) => (
                                                        <div key={`criterion-${criterionIndex}`} className="space-y-4 rounded-lg border p-4">
                                                            <div className="flex items-start justify-between gap-3">
                                                                <div className="grid flex-1 gap-3 sm:grid-cols-[1fr_auto]">
                                                                    <Input
                                                                        value={criterion.title}
                                                                        onChange={(event) =>
                                                                            handleUpdateCriterion(criterionIndex, { title: event.target.value })
                                                                        }
                                                                        placeholder="Criteria title"
                                                                    />
                                                                    <Input
                                                                        type="number"
                                                                        min={0}
                                                                        value={criterion.points}
                                                                        onChange={(event) => {
                                                                            const points = Number(event.target.value);
                                                                            handleUpdateCriterion(criterionIndex, {
                                                                                points: Number.isNaN(points) ? 0 : points,
                                                                            });
                                                                        }}
                                                                        className="w-24"
                                                                    />
                                                                </div>
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="icon"
                                                                    className="size-8 shrink-0"
                                                                    onClick={() => handleRemoveCriterion(criterionIndex)}
                                                                >
                                                                    <IconTrash className="size-4" />
                                                                </Button>
                                                            </div>

                                                            <Textarea
                                                                value={criterion.description ?? ""}
                                                                onChange={(event) =>
                                                                    handleUpdateCriterion(criterionIndex, { description: event.target.value })
                                                                }
                                                                rows={2}
                                                                placeholder="Criterion description"
                                                                className="resize-none text-sm"
                                                            />

                                                            <Separator />

                                                            <div className="space-y-2">
                                                                <div className="flex items-center justify-between">
                                                                    <span className="text-muted-foreground text-xs font-medium tracking-wider uppercase">
                                                                        Levels
                                                                    </span>
                                                                    <Button
                                                                        type="button"
                                                                        size="sm"
                                                                        variant="ghost"
                                                                        onClick={() => handleAddLevel(criterionIndex)}
                                                                    >
                                                                        <IconPlus className="mr-1 size-3.5" />
                                                                        Add level
                                                                    </Button>
                                                                </div>

                                                                {criterion.levels.map((level, levelIndex) => (
                                                                    <div
                                                                        key={`criterion-${criterionIndex}-level-${levelIndex}`}
                                                                        className="rounded-lg border p-3"
                                                                    >
                                                                        <div className="flex items-start gap-3">
                                                                            <div className="grid min-w-0 flex-1 gap-2">
                                                                                <Input
                                                                                    value={level.title}
                                                                                    onChange={(event) =>
                                                                                        handleUpdateLevel(criterionIndex, levelIndex, {
                                                                                            title: event.target.value,
                                                                                        })
                                                                                    }
                                                                                    placeholder="Level title"
                                                                                    className="h-9"
                                                                                />
                                                                                <Textarea
                                                                                    value={level.description ?? ""}
                                                                                    onChange={(event) =>
                                                                                        handleUpdateLevel(criterionIndex, levelIndex, {
                                                                                            description: event.target.value,
                                                                                        })
                                                                                    }
                                                                                    rows={2}
                                                                                    placeholder="Level description"
                                                                                    className="resize-none text-sm"
                                                                                />
                                                                            </div>
                                                                            <Button
                                                                                type="button"
                                                                                size="icon"
                                                                                variant="ghost"
                                                                                className="size-8 shrink-0"
                                                                                disabled={criterion.levels.length === 1}
                                                                                onClick={() => handleRemoveLevel(criterionIndex, levelIndex)}
                                                                            >
                                                                                <IconX className="size-4" />
                                                                            </Button>
                                                                        </div>
                                                                    </div>
                                                                ))}
                                                            </div>
                                                        </div>
                                                    ))}

                                                    {form.data.rubric.length > 0 && (
                                                        <Button type="button" variant="outline" size="sm" onClick={handleAddCriterion}>
                                                            <IconPlus className="mr-2 size-4" />
                                                            Add another criterion
                                                        </Button>
                                                    )}
                                            </CollapsibleContent>
                                        </Collapsible>
                                    </section>
                                )}

                                {isSubmittableType && (
                                    <div className="space-y-2 rounded-lg border p-4">
                                        <Label htmlFor="assignment-content" className="text-sm font-medium">
                                            Additional notes (optional)
                                        </Label>
                                        <Textarea
                                            id="assignment-content"
                                            value={form.data.content}
                                            onChange={(event) => form.setData("content", event.target.value)}
                                            placeholder="Optional context, reminders, or references"
                                            rows={3}
                                            className="resize-none text-sm"
                                        />
                                    </div>
                                )}
                            </div>
                        </div>

                        <Separator />

                        <DialogFooter className="bg-background/95 border-border shrink-0 border-t px-4 py-3 pb-[max(.75rem,env(safe-area-inset-bottom))] backdrop-blur sm:px-8 sm:py-4">
                            <Button type="button" variant="outline" onClick={() => setOpen(false)} disabled={isSubmitting}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={isSubmitting || !canSubmit} size="lg" className="rounded-full px-8">
                                {isSubmitting
                                    ? "Saving..."
                                    : mode === "edit"
                                      ? "Save changes"
                                      : form.data.publication_status === "draft"
                                        ? "Save draft"
                                        : form.data.publication_status === "scheduled"
                                          ? "Schedule post"
                                          : "Post to class"}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </div>
    );
}
