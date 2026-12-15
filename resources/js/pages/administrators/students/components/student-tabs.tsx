import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from "@/components/ui/accordion";
import { Badge } from "@/components/ui/badge";
import { Button, buttonVariants } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Separator } from "@/components/ui/separator";
import { Table, TableBody, TableCell, TableRow } from "@/components/ui/table";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Link, usePage } from "@inertiajs/react";
import {
    AlertCircle,
    Banknote,
    BookOpen,
    Calendar as CalendarIcon,
    CheckCircle,
    ExternalLink,
    FileText,
    GraduationCap,
    History,
    Printer,
    ShieldCheck,
} from "lucide-react";
import { Cell, Legend, Pie, PieChart, Tooltip as RechartsTooltip, ResponsiveContainer } from "recharts";
import { toast } from "sonner";
import type { Branding, StudentDetail } from "../types";
import { DocumentStudioCards } from "./document-studio-cards";
import { GradeReleaseSection } from "./grade-release-section";
import { TextEntry } from "./text-entry";

declare const route: (name: string, params?: Record<string, unknown> | string | number) => string;

interface StudentTabsProps {
    student: StudentDetail;
    options: {
        statuses?: { value: string; label: string }[];
    };
    onAdjustTuition?: () => void;
    selectedTab: string;
    onTabChange: (tab: string) => void;
    onJumpToChecklist?: () => void;
}

export function StudentTabs({ student, options, onAdjustTuition, selectedTab, onTabChange, onJumpToChecklist }: StudentTabsProps) {
    const { props } = usePage<{ branding?: Branding }>();
    const currency = props.branding?.currency || "PHP";
    const zeroString = currency === "USD" ? "$ 0.00" : "₱ 0.00";
    const soaPrintUrl = route("administrators.students.tuition.soa", {
        student: student.id,
        school_year: student.tuition?.school_year ?? student.current_school_year,
        semester: student.tuition?.semester ?? student.current_semester,
    });
    const hasGuardianInfo = Boolean(
        student.parents?.guardian_name ||
            student.parents?.guardian_relationship ||
            student.parents?.guardian_contact ||
            student.parents?.guardian_email,
    );
    const guardianName = hasGuardianInfo ? student.parents?.guardian_name : student.contacts?.emergency_contact_name;
    const guardianRelationship = hasGuardianInfo
        ? student.parents?.guardian_relationship
        : student.contacts?.emergency_contact_relationship;
    const guardianContact = hasGuardianInfo ? student.parents?.guardian_contact : student.contacts?.emergency_contact_phone;

    return (
        <Tabs value={selectedTab} onValueChange={onTabChange} className="w-full">
            <TabsList className="grid h-auto w-full grid-cols-2 lg:grid-cols-8">
                <TabsTrigger value="academic">Academic</TabsTrigger>
                <TabsTrigger value="parents">Parents</TabsTrigger>
                <TabsTrigger value="school">School</TabsTrigger>
                <TabsTrigger value="contact">Contact</TabsTrigger>
                <TabsTrigger value="documents">Documents</TabsTrigger>
                <TabsTrigger value="tuition">Tuition</TabsTrigger>
                <TabsTrigger value="clearance">Clearance</TabsTrigger>
                <TabsTrigger value="audit">Audit Trail</TabsTrigger>
            </TabsList>

            <div className="mt-4">
                <TabsContent value="academic">
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-4">
                            <div className="space-y-1">
                                <CardTitle className="text-base font-semibold">Academic Profile</CardTitle>
                                <CardDescription>Current enrollment status and program details.</CardDescription>
                            </div>
                            <Badge
                                variant={
                                    student.status === "enrolled"
                                        ? "default"
                                        : student.status === "graduated"
                                          ? "secondary"
                                          : student.status === "dropped"
                                            ? "destructive"
                                            : "outline"
                                }
                                className="capitalize"
                            >
                                {options.statuses?.find((statusOption) => statusOption.value === student.status)?.label || student.status}
                            </Badge>
                        </CardHeader>
                        <Separator />
                        <CardContent className="p-6">
                            <div className="grid grid-cols-1 gap-6 md:grid-cols-2">
                                <div className="space-y-4">
                                    <div className="grid gap-1">
                                        <div className="text-muted-foreground flex items-center gap-2">
                                            <CalendarIcon className="h-3.5 w-3.5" />
                                            <span className="text-xs font-medium tracking-wider uppercase">Academic Year</span>
                                        </div>
                                        <div className="pl-5.5 text-sm font-medium">
                                            {student.academic_year}
                                            <span className="text-muted-foreground ml-2 font-normal">— Current Level</span>
                                        </div>
                                    </div>

                                    <div className="grid gap-1">
                                        <div className="text-muted-foreground flex items-center gap-2">
                                            <BookOpen className="h-3.5 w-3.5" />
                                            <span className="text-xs font-medium tracking-wider uppercase">Program</span>
                                        </div>
                                        <div className="pl-5.5">
                                            <div className="text-sm font-semibold">{student.course.code}</div>
                                            <div className="text-muted-foreground text-sm">{student.course.title}</div>
                                        </div>
                                    </div>
                                </div>

                                <div className="space-y-4">
                                    <div className="grid gap-1">
                                        <div className="text-muted-foreground flex items-center gap-2">
                                            <ShieldCheck className="h-3.5 w-3.5" />
                                            <span className="text-xs font-medium tracking-wider uppercase">Status Details</span>
                                        </div>
                                        <div className="pl-5.5">
                                            {student.status === "graduated" ? (
                                                <div className="bg-muted/70 space-y-2 rounded-md border p-3 text-sm">
                                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                                        <div className="flex items-center gap-2 font-medium">
                                                            <GraduationCap className="h-4 w-4" />
                                                            Alumni
                                                            {student.year_graduated ? ` · Class of ${student.year_graduated}` : ""}
                                                        </div>
                                                        <Button
                                                            render={
                                                                <Link
                                                                    href={`/administrators/document-requests?search=${encodeURIComponent(String(student.student_id ?? student.name))}`}
                                                                />
                                                            }
                                                            nativeButton={false}
                                                            size="sm"
                                                            variant="outline"
                                                            className="h-7 text-xs"
                                                        >
                                                            Credential Requests
                                                        </Button>
                                                    </div>
                                                    <p className="text-muted-foreground text-xs leading-relaxed">
                                                        Student has successfully completed all program requirements.
                                                        {student.graduation_date ? ` Graduated ${student.graduation_date}.` : ""}
                                                        {student.honors_received ? ` Honors: ${student.honors_received}.` : ""}
                                                    </p>
                                                    {(student.employment_status_label || student.employer_name) && (
                                                        <div className="border-border/60 space-y-0.5 border-t pt-2 text-xs">
                                                            <p className="text-foreground font-medium">
                                                                Graduate Tracer: {student.employment_status_label ?? "Recorded"}
                                                                {student.employed_by_institution ? " (Institution Staff)" : ""}
                                                            </p>
                                                            {student.employer_name && (
                                                                <p className="text-muted-foreground">
                                                                    Employer / Institution: {student.employer_name}
                                                                    {student.employment_date ? ` · Since ${student.employment_date}` : ""}
                                                                </p>
                                                            )}
                                                        </div>
                                                    )}
                                                </div>
                                            ) : (
                                                <div className="flex flex-col gap-1.5 text-sm">
                                                    <div>
                                                        Currently <span className="font-medium">{student.status}</span> for S.Y.{" "}
                                                        {student.current_school_year} (Sem {student.current_semester})
                                                    </div>
                                                    <div>
                                                        <Link
                                                            href={
                                                                student.current_enrollment_url ||
                                                                (student.current_enrollment_id
                                                                    ? `/administrators/enrollments/${student.current_enrollment_id}`
                                                                    : `/administrators/students/${student.id}/current-enrollment`)
                                                            }
                                                            className="text-primary inline-flex items-center gap-1 text-xs font-medium hover:underline"
                                                        >
                                                            View Enrollment Record
                                                            <ExternalLink className="h-3 w-3" />
                                                        </Link>
                                                    </div>
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </CardContent>
                    </Card>
                </TabsContent>
                <TabsContent value="parents">
                    <Card>
                        <CardHeader>
                            <CardTitle>Parent &amp; Guardian Information</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-6">
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <TextEntry label="Father's Name" value={student.parents?.father_name ?? student.parents?.fathers_name} />
                                <TextEntry label="Father's Occupation" value={student.parents?.father_occupation} />
                                <TextEntry label="Father's Contact" value={student.parents?.father_contact} />
                                <TextEntry label="Father's Email" value={student.parents?.father_email} />
                            </div>
                            <Separator />
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <TextEntry label="Mother's Name" value={student.parents?.mother_name ?? student.parents?.mothers_name} />
                                <TextEntry label="Mother's Occupation" value={student.parents?.mother_occupation} />
                                <TextEntry label="Mother's Contact" value={student.parents?.mother_contact} />
                                <TextEntry label="Mother's Email" value={student.parents?.mother_email} />
                            </div>
                            <Separator />
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <TextEntry label="Guardian Name" value={guardianName} />
                                <TextEntry label="Relationship" value={guardianRelationship} />
                                <TextEntry label="Guardian Contact" value={guardianContact} />
                                <TextEntry label="Guardian Email" value={student.parents?.guardian_email} />
                                <TextEntry label="Family Address" value={student.parents?.family_address} />
                            </div>
                        </CardContent>
                    </Card>
                </TabsContent>
                <TabsContent value="school">
                    <Card>
                        <CardHeader>
                            <CardTitle>Academic Background</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-5">
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                                <TextEntry label="Elementary School" value={student.education?.elementary_school} />
                                <TextEntry label="Elem. Grad Year" value={student.education?.elementary_graduate_year} />
                                <TextEntry label="Elem. Address" value={student.education?.elementary_school_address} />
                            </div>
                            <Separator />
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                                <TextEntry
                                    label="Junior High School"
                                    value={student.education?.junior_high_school_name ?? student.education?.high_school}
                                />
                                <TextEntry label="JHS Grad Year" value={student.education?.junior_high_graduation_year} />
                                <TextEntry label="JHS Address" value={student.education?.junior_high_school_address} />
                            </div>
                            <Separator />
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                                <TextEntry
                                    label="Senior High School"
                                    value={student.education?.senior_high_name ?? student.education?.senior_high_school}
                                />
                                <TextEntry label="SHS Grad Year" value={student.education?.senior_high_graduate_year} />
                                <TextEntry label="SHS Address" value={student.education?.senior_high_address} />
                            </div>
                            {(student.education?.college_school || student.education?.vocational_school) && (
                                <>
                                    <Separator />
                                    <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                                        <TextEntry label="Prior College" value={student.education?.college_school} />
                                        <TextEntry label="Prior Program" value={student.education?.college_course} />
                                        <TextEntry label="College Year" value={student.education?.college_year_graduated} />
                                        <TextEntry label="Vocational School" value={student.education?.vocational_school} />
                                        <TextEntry label="Vocational Course" value={student.education?.vocational_course} />
                                        <TextEntry label="Vocational Year" value={student.education?.vocational_year_graduated} />
                                    </div>
                                </>
                            )}
                        </CardContent>
                    </Card>
                </TabsContent>
                <TabsContent value="contact">
                    <Card>
                        <CardHeader>
                            <CardTitle>Contact Information</CardTitle>
                        </CardHeader>
                        <CardContent className="grid grid-cols-1 gap-6 md:grid-cols-2">
                            <TextEntry label="Phone Number" value={student.phone ?? student.contacts?.personal_contact} />
                            <TextEntry label="Facebook" value={student.contacts?.facebook_contact} />
                            <Separator className="md:col-span-2" />
                            <TextEntry label="Emergency Contact" value={student.contacts?.emergency_contact_name} />
                            <TextEntry label="Emergency Phone" value={student.contacts?.emergency_contact_phone} />
                            <TextEntry label="Emergency Address" value={student.contacts?.emergency_contact_address} />
                        </CardContent>
                    </Card>
                </TabsContent>
                <TabsContent value="documents">
                    {student.dossier ? (
                        <DocumentStudioCards
                            key={student.id}
                            studentId={student.id}
                            studentName={student.name}
                            dossier={student.dossier}
                            exportZipUrl={student.export_zip_url}
                            compact
                        />
                    ) : (
                        <Card>
                            <CardContent className="flex items-center justify-between p-6">
                                <div>
                                    <p className="text-sm font-medium">Document Studio</p>
                                    <p className="text-muted-foreground text-xs">Upload, verify, and manage required student files.</p>
                                </div>
                                <Link
                                    href={route("administrators.students.documents.index", student.id)}
                                    className={buttonVariants({ variant: "outline", size: "sm", className: "gap-2" })}
                                >
                                    <FileText className="h-4 w-4" />
                                    Open Studio
                                </Link>
                            </CardContent>
                        </Card>
                    )}
                </TabsContent>
                <TabsContent value="tuition">
                    {student.tuition ? (
                        <div className="space-y-6">
                            {/* Dashboard Header */}
                            <div className="flex flex-col justify-between gap-4 md:flex-row md:items-center">
                                <div>
                                    <h3 className="flex items-center gap-2 text-xl font-bold tracking-tight">
                                        Financial Dashboard
                                        <Badge variant="outline" className="ml-2">
                                            {student.tuition.school_year} • Sem {student.tuition.semester}
                                        </Badge>
                                    </h3>
                                    <p className="text-muted-foreground text-sm">Real-time overview of student tuition and fees.</p>
                                </div>
                                <div className="flex items-center gap-2">
                                    <Badge
                                        className={
                                            student.tuition.total_balance === zeroString
                                                ? "border-green-200 bg-green-500/10 text-green-600 hover:bg-green-500/20"
                                                : "border-amber-200 bg-amber-500/10 text-amber-600 hover:bg-amber-500/20"
                                        }
                                    >
                                        {student.tuition.payment_status}
                                    </Badge>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        className="h-8 gap-2"
                                        onClick={async () => {
                                            const toastId = "soa-pdf-queue";
                                            toast.loading("Queueing SOA PDF...", { id: toastId });
                                            try {
                                                const response = await fetch(soaPrintUrl as string, {
                                                    method: "GET",
                                                    headers: {
                                                        Accept: "application/json",
                                                    },
                                                });

                                                const payload = (await response.json().catch(() => ({}))) as { message?: string; error?: string };

                                                if (!response.ok) {
                                                    throw new Error(payload.error || payload.message || "Failed to queue SOA PDF generation.");
                                                }

                                                toast.success("SOA PDF queued", {
                                                    id: toastId,
                                                    description: payload.message || "You'll receive a notification once your SOA is ready.",
                                                });
                                            } catch (error: unknown) {
                                                const message = error instanceof Error ? error.message : "An unexpected error occurred.";
                                                toast.error("SOA request failed", {
                                                    id: toastId,
                                                    description: message,
                                                });
                                            }
                                        }}
                                    >
                                        <Printer className="h-3.5 w-3.5" />
                                        Print SOA
                                    </Button>
                                    {onAdjustTuition && (
                                        <Button variant="default" size="sm" className="h-8 gap-2" onClick={onAdjustTuition}>
                                            <Banknote className="h-3.5 w-3.5" />
                                            Adjust Tuition
                                        </Button>
                                    )}
                                </div>
                            </div>

                            {/* Main Metrics Cards */}
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                                <Card className="dark:to-background border-blue-100 bg-gradient-to-br from-blue-50 to-white shadow-sm transition-shadow hover:shadow-md dark:border-blue-900 dark:from-blue-950/20">
                                    <CardContent className="p-6">
                                        <div className="flex items-start justify-between">
                                            <div>
                                                <p className="mb-1 text-sm font-medium text-blue-600 dark:text-blue-400">Total Assessment</p>
                                                <h4 className="text-foreground text-3xl font-bold tracking-tight">
                                                    {student.tuition.overall_tuition}
                                                </h4>
                                            </div>
                                            <div className="rounded-full bg-blue-100 p-2 dark:bg-blue-900/30">
                                                <Banknote className="h-5 w-5 text-blue-600 dark:text-blue-400" />
                                            </div>
                                        </div>
                                        <div className="text-muted-foreground mt-4 flex items-center gap-1 text-xs">
                                            <span className="text-foreground font-medium">{student.tuition.total_tuition}</span> tuition + misc fees
                                        </div>
                                    </CardContent>
                                </Card>

                                <Card className="dark:to-background border-green-100 bg-gradient-to-br from-green-50 to-white shadow-sm transition-shadow hover:shadow-md dark:border-green-900 dark:from-green-950/20">
                                    <CardContent className="p-6">
                                        <div className="flex items-start justify-between">
                                            <div>
                                                <p className="mb-1 text-sm font-medium text-green-600 dark:text-green-400">Total Paid</p>
                                                <h4 className="text-foreground text-3xl font-bold tracking-tight">{student.tuition.total_paid}</h4>
                                            </div>
                                            <div className="rounded-full bg-green-100 p-2 dark:bg-green-900/30">
                                                <CheckCircle className="h-5 w-5 text-green-600 dark:text-green-400" />
                                            </div>
                                        </div>
                                        <div className="mt-4 h-1.5 w-full overflow-hidden rounded-full bg-green-100 dark:bg-green-900/20">
                                            <div
                                                className="h-full rounded-full bg-green-500"
                                                style={{ width: `${student.tuition.payment_progress}%` }}
                                            />
                                        </div>
                                        <div className="mt-1 text-right text-xs font-medium text-green-600 dark:text-green-400">
                                            {student.tuition.payment_progress}% Paid
                                        </div>
                                    </CardContent>
                                </Card>

                                <Card className="dark:to-background border-amber-100 bg-gradient-to-br from-amber-50 to-white shadow-sm transition-shadow hover:shadow-md dark:border-amber-900 dark:from-amber-950/20">
                                    <CardContent className="p-6">
                                        <div className="flex items-start justify-between">
                                            <div>
                                                <p className="mb-1 text-sm font-medium text-amber-600 dark:text-amber-400">Balance Due</p>
                                                <h4 className="text-foreground text-3xl font-bold tracking-tight">{student.tuition.total_balance}</h4>
                                            </div>
                                            <div className="rounded-full bg-amber-100 p-2 dark:bg-amber-900/30">
                                                <AlertCircle className="h-5 w-5 text-amber-600 dark:text-amber-400" />
                                            </div>
                                        </div>
                                        <div className="text-muted-foreground mt-4 text-xs">
                                            {student.tuition.total_balance === zeroString ? (
                                                <span className="flex items-center gap-1 font-medium text-green-600">
                                                    <CheckCircle className="h-3 w-3" /> Fully Settled
                                                </span>
                                            ) : (
                                                <span className="font-medium text-amber-600">Payment required</span>
                                            )}
                                        </div>
                                    </CardContent>
                                </Card>
                            </div>

                            <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                                {/* Visualization Column */}
                                <Card className="border-none bg-transparent shadow-none lg:col-span-1">
                                    <CardContent className="p-0">
                                        <div className="bg-card h-full rounded-xl border p-4">
                                            <h4 className="mb-4 text-sm font-semibold">Fee Distribution</h4>
                                            <div className="relative h-[250px] w-full">
                                                <ResponsiveContainer width="100%" height="100%">
                                                    <PieChart>
                                                        <Pie
                                                            data={[
                                                                {
                                                                    name: "Lecture",
                                                                    value: parseFloat(student.tuition.total_lectures.replace(/[^0-9.-]+/g, "")),
                                                                },
                                                                {
                                                                    name: "Laboratory",
                                                                    value: parseFloat(student.tuition.total_laboratory.replace(/[^0-9.-]+/g, "")),
                                                                },
                                                                {
                                                                    name: "Misc",
                                                                    value: parseFloat(
                                                                        student.tuition.total_miscelaneous_fees.replace(/[^0-9.-]+/g, ""),
                                                                    ),
                                                                },
                                                            ]}
                                                            cx="50%"
                                                            cy="50%"
                                                            innerRadius={60}
                                                            outerRadius={80}
                                                            paddingAngle={5}
                                                            dataKey="value"
                                                        >
                                                            <Cell fill="#3b82f6" /> {/* blue-500 */}
                                                            <Cell fill="#8b5cf6" /> {/* violet-500 */}
                                                            <Cell fill="#f59e0b" /> {/* amber-500 */}
                                                        </Pie>
                                                        <RechartsTooltip
                                                            formatter={(value) =>
                                                                new Intl.NumberFormat(currency === "USD" ? "en-US" : "en-PH", {
                                                                    style: "currency",
                                                                    currency: currency,
                                                                }).format(Number(value ?? 0))
                                                            }
                                                            contentStyle={{
                                                                borderRadius: "8px",
                                                                border: "none",
                                                                boxShadow: "0 4px 6px -1px rgb(0 0 0 / 0.1)",
                                                            }}
                                                        />
                                                        <Legend verticalAlign="bottom" height={36} />
                                                    </PieChart>
                                                </ResponsiveContainer>
                                                {/* Center text */}
                                                <div className="pointer-events-none absolute inset-0 flex items-center justify-center pb-8">
                                                    <div className="text-center">
                                                        <div className="text-muted-foreground text-xs">Total</div>
                                                        <div className="text-sm font-bold">{student.tuition.overall_tuition}</div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </CardContent>
                                </Card>

                                {/* Breakdown & Details */}
                                <Card className="overflow-hidden rounded-xl border lg:col-span-2">
                                    <CardHeader className="bg-muted/30 pb-4">
                                        <CardTitle className="text-base font-semibold">Detailed Breakdown</CardTitle>
                                    </CardHeader>
                                    <CardContent className="p-0">
                                        <Accordion type="single" collapsible defaultValue="fees" className="w-full">
                                            <AccordionItem value="fees" className="border-b">
                                                <AccordionTrigger className="hover:bg-muted/50 px-6 py-3 transition-colors hover:no-underline">
                                                    <div className="flex items-center gap-2">
                                                        <FileText className="text-primary h-4 w-4" />
                                                        <span>Tuition & Fees Breakdown</span>
                                                    </div>
                                                </AccordionTrigger>
                                                <AccordionContent className="px-6 pb-4">
                                                    <Table>
                                                        <TableBody>
                                                            <TableRow className="border-none hover:bg-transparent">
                                                                <TableCell className="py-2 pl-0">Lecture Fees</TableCell>
                                                                <TableCell className="py-2 pr-0 text-right font-mono">
                                                                    {student.tuition.total_lectures}
                                                                </TableCell>
                                                            </TableRow>
                                                            <TableRow className="border-none hover:bg-transparent">
                                                                <TableCell className="py-2 pl-0">Laboratory Fees</TableCell>
                                                                <TableCell className="py-2 pr-0 text-right font-mono">
                                                                    {student.tuition.total_laboratory}
                                                                </TableCell>
                                                            </TableRow>
                                                            <TableRow className="border-b hover:bg-transparent">
                                                                <TableCell className="py-2 pl-0">Miscellaneous Fees</TableCell>
                                                                <TableCell className="py-2 pr-0 text-right font-mono">
                                                                    {student.tuition.total_miscelaneous_fees}
                                                                </TableCell>
                                                            </TableRow>

                                                            {student.tuition.discount !== "0%" && (
                                                                <TableRow className="text-green-600 hover:bg-transparent">
                                                                    <TableCell className="flex items-center gap-2 py-2 pl-0">
                                                                        Discount
                                                                        <Badge
                                                                            variant="outline"
                                                                            className="h-5 border-green-200 bg-green-50 text-[10px] text-green-700"
                                                                        >
                                                                            {student.tuition.discount}
                                                                        </Badge>
                                                                    </TableCell>
                                                                    <TableCell className="py-2 pr-0 text-right font-mono">- Applied</TableCell>
                                                                </TableRow>
                                                            )}

                                                            <TableRow className="text-base font-bold hover:bg-transparent">
                                                                <TableCell className="pt-4 pl-0">Total Amount Due</TableCell>
                                                                <TableCell className="text-primary pt-4 pr-0 text-right font-mono">
                                                                    {student.tuition.overall_tuition}
                                                                </TableCell>
                                                            </TableRow>
                                                        </TableBody>
                                                    </Table>
                                                </AccordionContent>
                                            </AccordionItem>

                                            <AccordionItem value="payment" className="border-b-0">
                                                <AccordionTrigger className="hover:bg-muted/50 px-6 py-3 transition-colors hover:no-underline">
                                                    <div className="flex items-center gap-2">
                                                        <Banknote className="h-4 w-4 text-green-600" />
                                                        <span>Payment Details</span>
                                                    </div>
                                                </AccordionTrigger>
                                                <AccordionContent className="px-6 pb-4">
                                                    <div className="grid grid-cols-2 gap-4 pt-2">
                                                        <div className="space-y-1">
                                                            <p className="text-muted-foreground text-xs tracking-wider uppercase">Downpayment</p>
                                                            <p className="font-medium">{student.tuition.downpayment}</p>
                                                        </div>
                                                        <div className="space-y-1">
                                                            <p className="text-muted-foreground text-xs tracking-wider uppercase">Payment Status</p>
                                                            <Badge
                                                                variant="outline"
                                                                className={
                                                                    student.tuition.total_balance === zeroString
                                                                        ? "border-green-200 bg-green-50 text-green-700"
                                                                        : "border-amber-200 bg-amber-50 text-amber-700"
                                                                }
                                                            >
                                                                {student.tuition.payment_status}
                                                            </Badge>
                                                        </div>
                                                        <div className="space-y-1">
                                                            <p className="text-muted-foreground text-xs tracking-wider uppercase">Academic Year</p>
                                                            <p className="font-medium">Year {student.tuition.academic_year}</p>
                                                        </div>
                                                        <div className="space-y-1">
                                                            <p className="text-muted-foreground text-xs tracking-wider uppercase">Last Updated</p>
                                                            <p className="text-muted-foreground text-sm font-medium">
                                                                {student.tuition.adjusted_at || student.tuition.updated_at || "—"}
                                                            </p>
                                                        </div>
                                                    </div>
                                                </AccordionContent>
                                            </AccordionItem>
                                        </Accordion>
                                    </CardContent>
                                </Card>
                            </div>
                        </div>
                    ) : (
                        <Card>
                            <CardContent className="py-12">
                                <div className="flex flex-col items-center justify-center space-y-4 text-center">
                                    <div className="bg-muted rounded-full p-4">
                                        <AlertCircle className="text-muted-foreground h-8 w-8" />
                                    </div>
                                    <div>
                                        <h3 className="text-lg font-semibold">No Tuition Record Found</h3>
                                        <p className="text-muted-foreground mt-1 text-sm">
                                            No tuition record exists for the current academic period ({student.current_school_year} • Semester{" "}
                                            {student.current_semester}).
                                        </p>
                                    </div>
                                    {(() => {
                                        const currentEnrollmentId =
                                            student.current_enrollment?.id ?? student.current_enrollment_id ?? null;
                                        return (
                                            <Link
                                                href={
                                                    currentEnrollmentId
                                                        ? `/administrators/enrollments/${currentEnrollmentId}`
                                                        : `/administrators/enrollments/create?student_id=${student.id}`
                                                }
                                                className={buttonVariants({ variant: "outline" })}
                                            >
                                                {currentEnrollmentId ? "View Enrollment & Billing" : "Create Enrollment & Billing"}
                                            </Link>
                                        );
                                    })()}
                                </div>
                            </CardContent>
                        </Card>
                    )}
                </TabsContent>
                <TabsContent value="clearance">
                    <GradeReleaseSection student={student} onJumpToChecklist={onJumpToChecklist} />
                </TabsContent>
                <TabsContent value="audit">
                    <Card>
                        <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div className="space-y-1">
                                <CardTitle className="flex items-center gap-2 text-base font-semibold">
                                    <History className="h-4 w-4" />
                                    Student Audit Trail
                                </CardTitle>
                                <CardDescription>
                                    Inspect profile updates, status changes, ID reassignments, and administrative actions recorded for{" "}
                                    <span className="text-foreground font-medium">{student.name}</span>.
                                </CardDescription>
                            </div>
                            <Link
                                href={`/administrators/audit-logs?subject_type=${encodeURIComponent("App\\Models\\Student")}&subject_id=${student.id}&range=all`}
                                className={buttonVariants({ variant: "outline", size: "sm", className: "gap-2" })}
                            >
                                Open Full Audit Log
                                <ExternalLink className="h-3.5 w-3.5" />
                            </Link>
                        </CardHeader>
                        <Separator />
                        <CardContent className="space-y-4 p-6">
                            {(student.grade_release_periods ?? []).some((period) => (period.events ?? []).length > 0) ? (
                                <div className="space-y-2">
                                    <p className="text-muted-foreground text-xs font-medium tracking-wider uppercase">
                                        Recent Grade Release &amp; Clearance Activity
                                    </p>
                                    <div className="divide-y rounded-lg border">
                                        {(student.grade_release_periods ?? [])
                                            .flatMap((period) =>
                                                (period.events ?? []).map((event) => ({
                                                    ...event,
                                                    periodLabel: `${period.school_year} · Sem ${period.semester}`,
                                                })),
                                            )
                                            .slice(0, 6)
                                            .map((event) => (
                                                <div key={event.id} className="flex flex-col justify-between gap-1 px-4 py-3 text-sm sm:flex-row sm:items-center">
                                                    <div>
                                                        <span className="font-medium capitalize">{event.event.replace(/_/g, " ")}</span>
                                                        <span className="text-muted-foreground ml-2 text-xs">({event.periodLabel})</span>
                                                        {event.reason && <p className="text-muted-foreground text-xs">{event.reason}</p>}
                                                    </div>
                                                    <div className="text-muted-foreground text-xs">
                                                        {event.actor ?? "System"}
                                                        {event.at ? ` · ${event.at}` : ""}
                                                    </div>
                                                </div>
                                            ))}
                                    </div>
                                </div>
                            ) : (
                                <div className="bg-muted/30 flex flex-col items-start justify-between gap-3 rounded-lg border border-dashed p-4 sm:flex-row sm:items-center">
                                    <div className="space-y-1">
                                        <p className="text-sm font-medium">Complete change history lives in the central Audit Log</p>
                                        <p className="text-muted-foreground text-xs">
                                            Filter by Subject Type <code className="font-mono">Student</code> and Subject ID{" "}
                                            <code className="font-mono">#{student.id}</code> to review every logged change and export CSV evidence.
                                        </p>
                                    </div>
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </TabsContent>
            </div>
        </Tabs>
    );
}
