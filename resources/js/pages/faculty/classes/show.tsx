import { ActivityLogSheet } from "@/components/class/activity-log-sheet";
import { ClassGradingSetupPanel } from "@/components/class/class-grading-setup-dialog";
import { ClassSettingsDialog } from "@/components/class/class-settings-sheet";
import { ClassroomNavigation, ClassroomTab } from "@/components/class/classroom-navigation";
import { ClassroomUpcoming } from "@/components/class/classroom-upcoming";
import { ClassworkGradebookPanel } from "@/components/class/classwork-gradebook-panel";
import { EnhancedClassHeader } from "@/components/class/enhanced-class-header";
import { StudentProfileSheet } from "@/components/class/student-profile-sheet";
import { AttendanceTab } from "@/components/class/tabs/attendance-tab";
import { ClassworkTab } from "@/components/class/tabs/classwork-tab";
import { PeopleTab } from "@/components/class/tabs/people-tab";
import { ClassResourcesTab, type CopyableClassOptionPayload, type OnlineResourceCategoryPayload } from "@/components/class/tabs/resources-tab";
import { StreamTab } from "@/components/class/tabs/stream-tab";
import FacultyLayout from "@/components/faculty/faculty-layout";
import { GradeSheet } from "@/components/grade-sheet";
import { Button } from "@/components/ui/button";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import type { GradingConfigPayload } from "@/pages/administrators/system-management/types";
import {
    AttendanceOverview,
    ClassGradingSetup,
    ClassPostEntry,
    ClassSettings,
    ClassTopicEntry,
    ClassworkGradebookData,
    ScheduleEntry,
    StudentEntry,
    TeacherEntry,
} from "@/types/class-detail-types";
import { User } from "@/types/user";
import { Head, Link } from "@inertiajs/react";
import axios from "axios";
import { ArrowLeft, BookOpenCheck, Calculator, GraduationCap, Link2, Radio, Settings2, TableProperties, UserCheck, UsersRound } from "lucide-react";
import { useEffect, useMemo, useState } from "react";
import { toast } from "sonner";

interface ScheduleOption {
    id: string;
    label: string;
    day: string;
    room?: string | null;
    raw: ScheduleEntry;
}

interface GradesFinalizedSummary {
    total: number;
    finalized: number;
    all_finalized: boolean;
    any_finalized?: boolean;
}

interface ClassDetailProps {
    user: User;
    classData: {
        id: number;
        subject_code: string;
        subject_title: string;
        course_title?: string;
        section: string;
        classification: string;
        maximum_slots?: number | null;
        schedules?: Array<{ id: number; day_of_week: string; start_time: string; end_time: string; room_id: number }>;
        settings: ClassSettings;
    };
    current_faculty: { id: string | null; name: string; email?: string | null };
    teacher: TeacherEntry;
    students: StudentEntry[];
    posts: ClassPostEntry[];
    topics?: ClassTopicEntry[];
    schedule: ScheduleEntry[];
    attendance: AttendanceOverview;
    auto_average: boolean;
    grading_policy: GradingConfigPayload;
    gradesFinalized?: GradesFinalizedSummary;
    class_grading_setup?: ClassGradingSetup | null;
    classwork_gradebook?: ClassworkGradebookData | null;
    rooms?: { id: number; name: string }[];
    online_resources_module_enabled?: boolean;
    online_resources?: OnlineResourceCategoryPayload[];
    online_resources_hub?: {
        url: string;
        qr_svg_url: string;
        qr_png_url: string;
        sheet_pdf_url: string;
    } | null;
    online_resources_hub_settings?: Record<string, unknown> | null;
    online_resources_header_meta?: Record<string, unknown> | null;
    copyable_classes?: CopyableClassOptionPayload[];
}

export default function ClassDetail({
    user,
    classData,
    current_faculty,
    teacher,
    students = [],
    posts = [],
    topics = [],
    schedule = [],
    attendance,
    auto_average,
    grading_policy,
    gradesFinalized,
    class_grading_setup = null,
    classwork_gradebook = null,
    rooms = [],
    online_resources_module_enabled = true,
    online_resources = [],
    online_resources_hub = null,
    online_resources_hub_settings = null,
    online_resources_header_meta = null,
    copyable_classes = [],
}: ClassDetailProps) {
    const isShs = classData.classification === "shs";

    const tabs = useMemo<ClassroomTab[]>(
        () => [
            { value: "stream", label: "Stream", icon: Radio },
            { value: "classwork", label: "Classwork", icon: BookOpenCheck },
            ...(online_resources_module_enabled
                ? [{ value: "resources" as const, label: "Resources", icon: Link2, description: "Curated class links and QR codes" }]
                : []),
            { value: "attendance", label: "Attendance", icon: UserCheck, description: "Manage sessions and student records" },
            { value: "people", label: "People", icon: UsersRound, description: "Manage the class roster" },
            {
                value: "grades",
                label: "Grades",
                icon: GraduationCap,
                description: isShs ? "Classwork gradebook & LIS overview" : "Record and submit term grades",
            },
        ],
        [isShs, online_resources_module_enabled],
    );

    const [activeTab, setActiveTab] = useState("stream");
    const [gradesSubTab, setGradesSubTab] = useState<"official" | "classwork" | "setup">(isShs ? "classwork" : "official");
    const [syncModalOpen, setSyncModalOpen] = useState(false);
    const [syncTermKey, setSyncTermKey] = useState<string | undefined>(undefined);
    const [isSettingsOpen, setIsSettingsOpen] = useState(false);
    const [isActivityLogOpen, setIsActivityLogOpen] = useState(false);
    const [studentInfoOpen, setStudentInfoOpen] = useState(false);
    const [selectedStudent, setSelectedStudent] = useState<StudentEntry | null>(null);
    const [studentInfo, setStudentInfo] = useState<Record<string, unknown> | null>(null);
    const [loadingStudentInfo, setLoadingStudentInfo] = useState(false);
    const [focusedAttendanceStudentId, setFocusedAttendanceStudentId] = useState<number | null>(null);

    useEffect(() => {
        const params = new URLSearchParams(window.location.search);
        const requested = params.get("tab");
        if (requested && tabs.some((tab) => tab.value === requested && !tab.disabled)) {
            setActiveTab(requested);
        }
        const requestedSubTab = params.get("grades_view");
        if (requestedSubTab === "official" || requestedSubTab === "classwork" || requestedSubTab === "setup") {
            setGradesSubTab(requestedSubTab);
        }
    }, [tabs]);

    const handleTabChange = (value: string) => {
        const tab = tabs.find((item) => item.value === value);
        if (!tab || tab.disabled) return;
        setActiveTab(value);
        const url = new URL(window.location.href);
        url.searchParams.set("tab", value);
        window.history.replaceState({}, "", url);
    };

    const scheduleOptions: ScheduleOption[] = schedule.map((item) => ({
        id: item.id.toString(),
        label: `${item.day} ${item.start}-${item.end}`,
        day: item.day,
        room: item.room,
        raw: item,
    }));
    const toLocalYmd = (date: Date) =>
        `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-${String(date.getDate()).padStart(2, "0")}`;
    const classStartDate = classData.settings.start_date ? new Date(classData.settings.start_date) : null;

    const handleViewStudentInfo = async (student: StudentEntry) => {
        setSelectedStudent(student);
        setStudentInfoOpen(true);
        setLoadingStudentInfo(true);
        setStudentInfo(null);
        try {
            if (!student.student_db_id) throw new Error("Student record incomplete");
            const response = await axios.get(`/faculty/students/${student.student_db_id}`);
            setStudentInfo(response.data.student);
        } catch {
            toast.error("Could not load student information");
        } finally {
            setLoadingStudentInfo(false);
        }
    };

    const handleTrackAttendance = (studentId: number) => {
        setFocusedAttendanceStudentId(studentId);
        handleTabChange("attendance");
        setStudentInfoOpen(false);
    };

    return (
        <FacultyLayout user={{ name: user.name, email: user.email, avatar: user.avatar, role: user.role }}>
            <Head title={`${classData.subject_code} - ${classData.section}`} />
            <main className="mx-auto flex w-full max-w-7xl flex-col gap-4 px-3 py-4 pb-20 sm:px-5 md:gap-5 md:px-6 md:py-6">
                <Button variant="ghost" size="sm" className="w-fit gap-2 px-1" render={<Link href="/faculty/classes" />} nativeButton={false}>
                    <ArrowLeft className="size-4" />
                    My classes
                </Button>
                <EnhancedClassHeader
                    classData={classData}
                    teacher={teacher}
                    schedule={schedule}
                    enrollmentStats={{ current_count: students.length, max_slots: classData.maximum_slots ?? 40 }}
                    onSettingsClick={() => setIsSettingsOpen(true)}
                    onActivityLogClick={() => setIsActivityLogOpen(true)}
                />

                <Tabs value={activeTab} onValueChange={handleTabChange} className="w-full">
                    <ClassroomNavigation activeTab={activeTab} onTabChange={handleTabChange} tabs={tabs} />
                    <TabsContent value="stream" className="mt-4">
                        <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,1fr)_280px]">
                            <div className="min-w-0">
                                <StreamTab
                                    classData={classData}
                                    currentFaculty={current_faculty}
                                    students={students}
                                    classPosts={posts}
                                    topics={topics}
                                    gradingSetup={class_grading_setup}
                                    gradingPolicy={grading_policy}
                                />
                            </div>
                            <ClassroomUpcoming posts={posts} onViewClasswork={() => handleTabChange("classwork")} />
                        </div>
                    </TabsContent>
                    <TabsContent value="classwork" className="mt-4">
                        <ClassworkTab
                            classId={classData.id}
                            classCode={classData.subject_code}
                            classSection={classData.section}
                            currentFacultyId={current_faculty.id}
                            classPosts={posts}
                            students={students}
                            topics={topics}
                            gradingSetup={class_grading_setup}
                            gradingPolicy={grading_policy}
                        />
                    </TabsContent>
                    <TabsContent value="resources" className="mt-4">
                        <ClassResourcesTab
                            classId={classData.id}
                            categories={online_resources}
                            copyableClasses={copyable_classes}
                            enableOnlineResources={classData.settings.enable_online_resources ?? true}
                            hub={online_resources_hub}
                            hubSettings={online_resources_hub_settings}
                            headerMeta={online_resources_header_meta}
                            onOpenSettings={() => setIsSettingsOpen(true)}
                        />
                    </TabsContent>
                    <TabsContent value="attendance" className="mt-4">
                        <AttendanceTab
                            classData={classData}
                            attendance={attendance}
                            scheduleOptions={scheduleOptions}
                            classSchedules={classData.schedules ?? []}
                            rooms={rooms}
                            defaultSessionDate={toLocalYmd(new Date())}
                            classStartDate={classStartDate}
                            focusStudentId={focusedAttendanceStudentId}
                            onClearFocus={() => setFocusedAttendanceStudentId(null)}
                        />
                    </TabsContent>
                    <TabsContent value="people" className="mt-4">
                        <PeopleTab
                            classData={classData}
                            teacher={teacher}
                            students={students}
                            onViewProfile={handleViewStudentInfo}
                            onTrackAttendance={(id) => handleTrackAttendance(id as number)}
                            onManageGrades={() => handleTabChange("grades")}
                        />
                    </TabsContent>
                    <TabsContent value="grades" className="mt-4 space-y-4">
                        <Tabs value={gradesSubTab} onValueChange={(v) => setGradesSubTab(v as "official" | "classwork" | "setup")}>
                            <TabsList className="no-scrollbar flex w-full max-w-full justify-start overflow-x-auto p-1 sm:w-fit">
                                <TabsTrigger value="official" className="shrink-0 gap-1.5 px-3">
                                    <Calculator className="size-4" />
                                    <span>Official Term Grades</span>
                                </TabsTrigger>
                                <TabsTrigger value="classwork" className="shrink-0 gap-1.5 px-3">
                                    <TableProperties className="size-4" />
                                    <span>Classwork Gradebook</span>
                                </TabsTrigger>
                                <TabsTrigger value="setup" className="shrink-0 gap-1.5 px-3">
                                    <Settings2 className="size-4" />
                                    <span>Grading Setup</span>
                                </TabsTrigger>
                            </TabsList>

                            <TabsContent value="official" className="mt-4">
                                <GradeSheet
                                    classId={classData.id}
                                    students={students.map((student) => ({
                                        id: student.id,
                                        name: student.name,
                                        studentId: student.student_id,
                                        is_grades_finalized: student.is_grades_finalized,
                                        is_grades_verified: student.is_grades_verified,
                                        grades: {
                                            prelim: student.grades.prelim,
                                            midterm: student.grades.midterm,
                                            final: student.grades.final,
                                            average: student.grades.average,
                                            symbol: student.grades.symbol,
                                            outcome: student.grades.outcome,
                                            quality_points: student.grades.quality_points,
                                            components: student.grades.components,
                                        },
                                    }))}
                                    autoAverageDefault={auto_average}
                                    gradingPolicy={grading_policy}
                                    gradesFinalized={gradesFinalized}
                                    isShs={isShs}
                                    syncModalOpenExternal={syncModalOpen}
                                    onSyncModalOpenChange={setSyncModalOpen}
                                    initialSyncTermKey={syncTermKey}
                                />
                            </TabsContent>

                            <TabsContent value="classwork" className="mt-4">
                                <ClassworkGradebookPanel
                                    classId={classData.id}
                                    isShs={isShs}
                                    gradingPolicy={grading_policy}
                                    setup={class_grading_setup}
                                    gradebook={classwork_gradebook}
                                    onOpenSetup={() => setGradesSubTab("setup")}
                                    onOpenSyncModal={(termKey) => {
                                        setSyncTermKey(termKey);
                                        setGradesSubTab("official");
                                        setSyncModalOpen(true);
                                    }}
                                />
                            </TabsContent>

                            <TabsContent value="setup" className="mt-4">
                                <ClassGradingSetupPanel
                                    classId={classData.id}
                                    isShs={isShs}
                                    initialSetup={class_grading_setup}
                                    gradingPolicy={grading_policy}
                                />
                            </TabsContent>
                        </Tabs>
                    </TabsContent>
                </Tabs>
            </main>

            <ClassSettingsDialog
                open={isSettingsOpen}
                onOpenChange={setIsSettingsOpen}
                classData={{ ...classData, maximum_slots: classData.maximum_slots ?? undefined }}
                rooms={rooms}
            />
            <StudentProfileSheet
                open={studentInfoOpen}
                onOpenChange={setStudentInfoOpen}
                student={selectedStudent}
                studentInfo={studentInfo}
                loading={loadingStudentInfo}
                onTrackAttendance={handleTrackAttendance}
            />
            <ActivityLogSheet
                open={isActivityLogOpen}
                onOpenChange={setIsActivityLogOpen}
                classId={classData.id}
                className={`${classData.subject_code} - ${classData.section}`}
            />
        </FacultyLayout>
    );
}
