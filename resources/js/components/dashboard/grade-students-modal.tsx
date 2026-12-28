import { GradeSheet } from "@/components/grade-sheet";
import { Badge } from "@/components/ui/badge";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Skeleton } from "@/components/ui/skeleton";
import type { GradingConfigPayload } from "@/pages/administrators/system-management/types";
import axios from "axios";
import { useState } from "react";
import { toast } from "sonner";

interface ClassOption {
    id: number | string;
    subject_code: string;
    subject_title: string;
    section: string;
    classification?: string;
}

interface StudentRow {
    id: number;
    name: string;
    student_id: string;
    is_grades_finalized?: boolean;
    is_grades_verified?: boolean;
    grades: {
        prelim: number | null;
        midterm: number | null;
        final: number | null;
        average: number | null;
        symbol?: string | null;
        outcome?: string | null;
        quality_points?: number | null;
        components?: Record<string, number | null>;
    };
}

interface QuickActionStudent {
    id: number;
    name: string;
    student_id: string;
    is_grades_finalized?: boolean;
    is_grades_verified?: boolean;
    grades?: StudentRow["grades"];
}

interface GradesFinalizedSummary {
    total: number;
    finalized: number;
    all_finalized: boolean;
    any_finalized?: boolean;
}

interface GradeStudentsModalProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    classes: ClassOption[];
}

export function GradeStudentsModal({ open, onOpenChange, classes }: GradeStudentsModalProps) {
    const [selectedClassId, setSelectedClassId] = useState<string>("");
    const [students, setStudents] = useState<StudentRow[]>([]);
    const [autoAverage, setAutoAverage] = useState(true);
    const [isLoading, setIsLoading] = useState(false);
    const [selectedClass, setSelectedClass] = useState<ClassOption | null>(null);
    const [gradingPolicy, setGradingPolicy] = useState<GradingConfigPayload | null>(null);
    const [gradesFinalized, setGradesFinalized] = useState<GradesFinalizedSummary | undefined>(undefined);

    const handleClassChange = async (classId: string) => {
        setSelectedClassId(classId);
        setIsLoading(true);
        setStudents([]);

        const classItem = classes.find((c) => c.id.toString() === classId);
        setSelectedClass(classItem || null);

        try {
            const response = await axios.get(`/faculty/classes/${classId}/quick-action-data`);
            const data = response.data;

            const transformedStudents: StudentRow[] = (data.students || []).map((student: QuickActionStudent) => ({
                id: student.id,
                name: student.name,
                student_id: student.student_id,
                is_grades_finalized: Boolean(student.is_grades_finalized),
                is_grades_verified: Boolean(student.is_grades_verified),
                grades: {
                    prelim: student.grades?.prelim ?? null,
                    midterm: student.grades?.midterm ?? null,
                    final: student.grades?.final ?? null,
                    average: student.grades?.average ?? null,
                    symbol: student.grades?.symbol ?? null,
                    outcome: student.grades?.outcome ?? null,
                    quality_points: student.grades?.quality_points ?? null,
                    components: student.grades?.components ?? {},
                },
            }));

            setStudents(transformedStudents);
            setAutoAverage(data.auto_average ?? true);
            setGradingPolicy(data.grading_policy ?? null);
            setGradesFinalized(data.gradesFinalized ?? undefined);
        } catch (error) {
            console.error("Failed to fetch class data:", error);
            toast.error("Failed to load class data");
        } finally {
            setIsLoading(false);
        }
    };

    const handleClose = () => {
        setSelectedClassId("");
        setStudents([]);
        setSelectedClass(null);
        setGradingPolicy(null);
        setGradesFinalized(undefined);
        onOpenChange(false);
    };

    // Filter out SHS classes (official grades managed in LIS)
    const gradeableClasses = classes.filter((c) => c.classification !== "shs");

    return (
        <Dialog open={open} onOpenChange={handleClose}>
            <DialogContent className="max-h-[90vh] max-w-5xl overflow-y-auto">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        Grade Students
                        {selectedClass && (
                            <Badge variant="secondary" className="ml-2">
                                {selectedClass.subject_code} - {selectedClass.section}
                            </Badge>
                        )}
                    </DialogTitle>
                    <DialogDescription>Select a class to view and edit student grades.</DialogDescription>
                </DialogHeader>

                <div className="space-y-6 py-4">
                    <div className="space-y-2">
                        <label className="text-sm font-medium">Select Class</label>
                        <Select value={selectedClassId} onValueChange={handleClassChange}>
                            <SelectTrigger>
                                <SelectValue placeholder="Choose a class to grade..." />
                            </SelectTrigger>
                            <SelectContent>
                                {gradeableClasses.length === 0 ? (
                                    <div className="text-muted-foreground p-4 text-center text-sm">No gradeable classes available</div>
                                ) : (
                                    gradeableClasses.map((classItem) => (
                                        <SelectItem key={classItem.id} value={classItem.id.toString()}>
                                            {classItem.subject_code} - {classItem.section} ({classItem.subject_title})
                                        </SelectItem>
                                    ))
                                )}
                            </SelectContent>
                        </Select>
                    </div>

                    {isLoading && (
                        <div className="space-y-4">
                            <Skeleton className="h-10 w-full" />
                            <Skeleton className="h-64 w-full" />
                        </div>
                    )}

                    {!isLoading && selectedClassId && students.length > 0 && (
                        <GradeSheet
                            classId={parseInt(selectedClassId, 10)}
                            students={students.map((s) => ({
                                id: s.id,
                                name: s.name,
                                studentId: s.student_id,
                                is_grades_finalized: s.is_grades_finalized,
                                is_grades_verified: s.is_grades_verified,
                                grades: s.grades,
                            }))}
                            autoAverageDefault={autoAverage}
                            gradingPolicy={gradingPolicy ?? undefined}
                            gradesFinalized={gradesFinalized}
                        />
                    )}

                    {!isLoading && selectedClassId && students.length === 0 && (
                        <div className="rounded-lg border border-dashed p-8 text-center">
                            <p className="text-muted-foreground">No students enrolled in this class yet.</p>
                        </div>
                    )}

                    {!selectedClassId && (
                        <div className="rounded-lg border border-dashed p-8 text-center">
                            <p className="text-muted-foreground">Select a class above to start grading students.</p>
                        </div>
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}
