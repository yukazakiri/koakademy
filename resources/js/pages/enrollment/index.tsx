import EnrollmentPolicyContextController from "@/actions/App/Http/Controllers/EnrollmentPolicyContextController";
import { store as storeEnrollment } from "@/actions/App/Http/Controllers/EnrollmentRegistrationController";
import { ConfiguredStudentField } from "@/components/administrators/configured-student-field";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent } from "@/components/ui/card";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { InputOTP, InputOTPGroup, InputOTPSlot } from "@/components/ui/input-otp";
import { Label } from "@/components/ui/label";
import { RadioGroup, RadioGroupItem } from "@/components/ui/radio-group";
import { Separator } from "@/components/ui/separator";
import { Textarea } from "@/components/ui/textarea";
import { resolveBranding } from "@/lib/branding";
import { sanitizeLegalUrl } from "@/lib/safe-url";
import { cn } from "@/lib/utils";
import type { ResolvedLegalNotice } from "@/types/legal-notices";
import type { StudentConfiguration } from "@/types/student-configuration";
import { Head, router, useForm, usePage } from "@inertiajs/react";
import axios from "axios";
import { AnimatePresence, motion } from "framer-motion";
import {
    AlertTriangle,
    ArrowRight,
    BookOpen,
    Calendar,
    Check,
    CheckCircle2,
    ChevronRight,
    Copy,
    Eraser,
    ExternalLink,
    FileText,
    GraduationCap,
    Loader2,
    LogIn,
    Mail,
    PencilLine,
    School,
    Search,
    ShieldCheck,
    Sparkles,
    Trash2,
    Upload,
    User,
    UserPlus,
} from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import SignaturePad from "signature_pad";
import { toast } from "sonner";
import { z } from "zod";
import {
    buildContinuingSubmissionSubjects,
    calculateContinuingTotals,
    DEFAULT_CONTINUING_BILLING,
    repriceSelectedSubjects,
    resolveSubjectQuote,
    type ContinuingBillingPolicy,
    type ContinuingCourseInfo,
    type ContinuingSubjectOption,
    type SelectedContinuingSubject,
} from "./continuing-quote";
import { formatPhp } from "./format-php";
import { getAvailableCourses, getAvailableDepartments, resolveSubmissionDepartment } from "./program-selection";

type Department = {
    code: string;
    label: string;
    description: string | null;
};

type Course = {
    id: number;
    code: string;
    title: string;
    department: string | null;
    department_name: string | null;
    description: string | null;
    curriculum_kind: string;
    curriculum_stage: string | null;
    curriculum_framework: string | null;
    qualification_level: string | null;
    duration_hours: number | null;
    tesda_program_type: string | null;
    duration_years: number | string | null;
    internship_hours: number | null;
    bundled_qualifications: string[] | null;
    advanced_topics: string | null;
};

type FlashSubject = {
    code: string;
    title: string;
    lecture_units: number;
    laboratory_units: number;
    is_modular: boolean;
    lecture_fee: number;
    laboratory_fee: number;
    modular_fee?: number;
};

type FlashTuition = {
    total_lectures: number;
    total_laboratory: number;
    modular_count?: number;
    modular_fee_per_subject?: number;
    total_modular?: number;
    total_tuition: number;
    miscellaneous: number;
    overall: number;
    balance: number;
};

type Flash = {
    success?: string;
    error?: string;
    studentId?: string;
    studentName?: string;
    course?: string;
    courseCode?: string;
    continuing?: boolean;
    schoolYear?: string;
    semester?: number;
    semesterLabel?: string;
    academicYear?: number | null;
    yearLevelLabel?: string | null;
    subjects?: FlashSubject[];
    totalUnits?: number;
    tuition?: FlashTuition | null;
};

type EnrollmentFormData = {
    student_type: "college" | "tesda";
    course_id: string;
    academic_year: string;

    first_name: string;
    middle_name: string;
    last_name: string;
    suffix: string;

    birth_date: string;
    gender: string;
    civil_status: string;
    nationality: string;
    religion: string;
    ethnicity: string;

    email: string;
    phone: string;
    address: string;

    city_of_origin: string;
    province_of_origin: string;
    region_of_origin: string;
    is_indigenous_person: boolean;
    indigenous_group: string;
    is_pwd: boolean;
    pwd_type: string;
    is_solo_parent: boolean;
    is_senior_citizen: boolean;
    is_magna_carta: boolean;
    is_underprivileged: boolean;
    is_first_generation: boolean;
    income_bracket_mode: string;
    use_same_parent_income: boolean;
    family_income_bracket: string;
    father_income_bracket: string;
    mother_income_bracket: string;

    personal_info: {
        birthplace: string;
        citizenship: string;
        weight: string;
        height: string;
        current_address: string;
        permanent_address: string;
    };

    contacts: {
        personal_contact: string;
        facebook: string;
        twitter: string;
        instagram: string;
        linkedin: string;
        emergency_contact_name: string;
        emergency_contact_phone: string;
        emergency_contact_relationship: string;
    };

    parents: {
        father_name: string;
        father_occupation: string;
        father_contact: string;
        father_email: string;
        mother_name: string;
        mother_occupation: string;
        mother_contact: string;
        mother_email: string;
        guardian_name: string;
        guardian_relationship: string;
        guardian_contact: string;
        guardian_email: string;
        family_address: string;
    };

    education: {
        elementary_school: string;
        elementary_year_graduated: string;
        high_school: string;
        high_school_year_graduated: string;
        senior_high_school: string;
        senior_high_year_graduated: string;
        college_school: string;
        college_course: string;
        college_year_graduated: string;
        vocational_school: string;
        vocational_course: string;
        vocational_year_graduated: string;
    };

    remarks: string;
    consent: boolean;
    marketing_consent: boolean;
};

type IncomeBracketOption = {
    value: string;
    label: string;
};

type IncomeModeOption = {
    value: string;
    label: string;
    brackets: IncomeBracketOption[];
};

interface EnrollmentInitialSelection {
    student_type?: "college" | "tesda" | null;
    course_id?: string | null;
    course_code?: string | null;
    course_title?: string | null;
    department?: string | null;
}

type MatchedStudentProp = {
    id: number;
    student_id: string;
    first_name: string;
    middle_name: string | null;
    last_name: string;
    full_name: string;
    email: string | null;
    student_type: string;
    status: string;
    academic_year: number | null;
    year_levels?: { value: number; label: string }[];
    course: { id: number; code: string; title: string; department: string | null } | null;
};

interface EnrollmentCreateProps {
    student_configuration: StudentConfiguration;
    departments: Department[];
    courses: Course[];
    flash?: Flash;
    college_enrollment_enabled?: boolean;
    tesda_enrollment_enabled?: boolean;
    initial_selection?: EnrollmentInitialSelection;
    income_modes?: IncomeModeOption[];
    default_income_mode?: string;
    currency_symbol?: string;
    school_name?: string;
    legal_notice?: ResolvedLegalNotice;
    authenticated_student?: MatchedStudentProp | null;
}

const steps = [
    { id: "program", label: "Program Selection", icon: BookOpen, description: "Browse & pick your program" },
    { id: "personal", label: "Personal Details", icon: User, description: "Tell us about you" },
    {
        id: "contacts",
        label: "Family & Education",
        icon: School,
        description: "Family & background",
    },
    { id: "documents", label: "Documents", icon: FileText, description: "Upload requirements" },
    { id: "review", label: "Review & Submit", icon: Sparkles, description: "Final check" },
] as const;

type PolicyRequirement = {
    key: string;
    label: string;
    description: string | null;
    required: boolean;
    enforcement_step: string | null;
};

type PolicyContextResponse = {
    runtime: "legacy" | "policy_v1";
    requirements: PolicyRequirement[];
    eligibility: {
        passed: boolean;
        messages: string[];
    };
};

type DocumentFile = {
    id: string;
    type: string;
    file: File;
    preview?: string;
};

// Validation Schemas
const programSchema = z.object({
    student_type: z.enum(["college", "tesda"]),
    course_id: z.string().min(1, "Please select a course"),
});

const personalSchema = z.object({
    first_name: z.string().trim().min(1, "First name is required"),
    last_name: z.string().trim().min(1, "Last name is required"),
    birth_date: z.string().min(1, "Birth date is required"),
    gender: z.string().min(1, "Gender is required"),
});

const unicodeNameRegex = /^[\p{L}\s.'-]+$/u;
const optionalPhoneSchema = z
    .string()
    .trim()
    .refine((val) => val === "" || /^\+?\d[\d\s-]{6,19}$/.test(val), "Please enter a valid phone number");

const contactsSchema = z
    .object({
        contacts: z.object({
            facebook: z.string(),
            twitter: z.string(),
            instagram: z.string(),
            linkedin: z.string(),
            emergency_contact_name: z
                .string()
                .trim()
                .min(1, "Emergency contact name is required")
                .regex(unicodeNameRegex, "Name must contain only letters, spaces, apostrophes, periods, or hyphens"),
            emergency_contact_phone: z
                .string()
                .trim()
                .min(7, "Emergency contact phone is required")
                .regex(/^\+?\d[\d\s-]{6,19}$/, "Please enter a valid phone number"),
        }),
        parents: z.object({
            father_contact: optionalPhoneSchema,
            mother_contact: optionalPhoneSchema,
            guardian_name: z
                .string()
                .trim()
                .refine((val) => val === "" || unicodeNameRegex.test(val), "Name must contain only letters, spaces, apostrophes, periods, or hyphens"),
            guardian_relationship: z
                .string()
                .trim()
                .refine((val) => val === "" || unicodeNameRegex.test(val), "Relationship must contain only letters"),
            guardian_contact: optionalPhoneSchema,
        }),
        is_pwd: z.boolean(),
        pwd_type: z.string(),
        education: z.object({
            elementary_school: z.string().optional().default(""),
            elementary_year_graduated: z.string().optional().default(""),
            high_school: z.string().optional().default(""),
            high_school_year_graduated: z.string().optional().default(""),
            senior_high_school: z.string().optional().default(""),
            senior_high_year_graduated: z.string().optional().default(""),
            college_school: z.string().optional(),
            college_course: z.string().optional(),
            college_year_graduated: z.string().optional(),
            vocational_school: z.string().optional(),
            vocational_course: z.string().optional(),
            vocational_year_graduated: z.string().optional(),
        }),
    })
    .superRefine((value, ctx) => {
        if (value.is_pwd && value.pwd_type.trim().length === 0) {
            ctx.addIssue({
                code: z.ZodIssueCode.custom,
                path: ["pwd_type"],
                message: "Type of disability is required when PWD is selected",
            });
        }
    });

// Success state data
type SuccessData = {
    name: string;
    studentId: string;
    course: string;
    courseCode?: string;
    continuing: boolean;
    schoolYear?: string;
    semesterLabel?: string;
    yearLevelLabel?: string;
    subjects?: FlashSubject[];
    totalUnits?: number;
    tuition?: FlashTuition | null;
};

interface Branding {
    appName: string;
    appShortName: string;
    organizationShortName: string;
}

const sanitizeNumberInput = (value: string) => value.replace(/\D/g, "");
const sanitizeNameInput = (value: string) => value;

export default function EnrollmentCreate({
    student_configuration: configuration,
    departments,
    courses,
    flash,
    college_enrollment_enabled = false,
    tesda_enrollment_enabled = true,
    initial_selection,
    income_modes = [],
    default_income_mode = "annual",
    currency_symbol = "₱",
    school_name = "KoAkademy",
    legal_notice,
    authenticated_student = null,
}: EnrollmentCreateProps) {
    const { props } = usePage<{ branding?: Branding }>();
    const resolvedBranding = resolveBranding(props.branding);
    const appName = resolvedBranding.appName;
    const orgShortName = resolvedBranding.organizationShortName;
    const displaySchoolName =
        (legal_notice?.institution_name && legal_notice.institution_name.trim() !== "" ? legal_notice.institution_name.trim() : null) ??
        (school_name && school_name.trim() !== "" ? school_name.trim() : null) ??
        (resolvedBranding.organizationName && resolvedBranding.organizationName !== "Portal" ? resolvedBranding.organizationName : "this institution");
    const safePrivacyUrl =
        sanitizeLegalUrl(legal_notice?.privacy_url ?? "/privacy-policy", { allowRelative: true }) ?? "/privacy-policy";
    const safeTermsUrl =
        sanitizeLegalUrl(legal_notice?.terms_url ?? "/terms-of-service", { allowRelative: true }) ?? "/terms-of-service";
    const privacyIsExternal = Boolean(legal_notice?.privacy_external && /^https?:\/\//i.test(safePrivacyUrl));
    const termsIsExternal = Boolean(legal_notice?.terms_external && /^https?:\/\//i.test(safeTermsUrl));
    const privacyMode = legal_notice?.privacy.mode ?? "unconfigured";
    const termsMode = legal_notice?.terms.mode ?? "unconfigured";
    const privacyVersion = legal_notice?.privacy.version && legal_notice.privacy.version !== "unconfigured" ? legal_notice.privacy.version : null;
    const privacyEffectiveDate = legal_notice?.privacy.effective_date ?? null;
    const privacyContactEmail =
        privacyMode !== "unconfigured" && legal_notice?.privacy.contact_email?.trim() ? legal_notice.privacy.contact_email.trim() : null;
    const privacyContactMailto = privacyContactEmail ? sanitizeLegalUrl(`mailto:${privacyContactEmail}`, { allowMailto: true }) : null;
    const noticeHash = legal_notice?.notice_hash ?? "";
    const consentHeading =
        legal_notice?.enrollment_consent.heading && legal_notice.enrollment_consent.heading.trim() !== ""
            ? legal_notice.enrollment_consent.heading.trim()
            : "Privacy Notice & Enrollment Consent";
    const consentStatement =
        legal_notice?.enrollment_consent.statement && legal_notice.enrollment_consent.statement.trim() !== ""
            ? legal_notice.enrollment_consent.statement.trim()
            : null;
    const marketingLabel =
        legal_notice?.enrollment_consent.marketing_label && legal_notice.enrollment_consent.marketing_label.trim() !== ""
            ? legal_notice.enrollment_consent.marketing_label.trim()
            : null;

    const [currentStep, setCurrentStep] = useState(0);
    const [direction, setDirection] = useState(0);
    const [showSuccess, setShowSuccess] = useState(false);
    const [successData, setSuccessData] = useState<SuccessData | null>(null);
    const [privacyGateCompleted, setPrivacyGateCompleted] = useState(false);
    const [staleNoticeError, setStaleNoticeError] = useState<string | null>(null);
    const staleNoticeAlertRef = useRef<HTMLDivElement>(null);
    const [uploadedDocuments, setUploadedDocuments] = useState<DocumentFile[]>([]);
    const [isDragging, setIsDragging] = useState(false);
    const fileInputRef = useRef<HTMLInputElement>(null);
    const signatureCanvasRef = useRef<HTMLCanvasElement>(null);
    const signatureWrapperRef = useRef<HTMLDivElement>(null);
    const signaturePadRef = useRef<SignaturePad | null>(null);
    const [signatureCaptured, setSignatureCaptured] = useState(false);

    // Identify / returning-student flow
    type MatchedStudent = MatchedStudentProp;

    const [mode, setMode] = useState<"identify" | "new">("identify");
    const [lookupEmail, setLookupEmail] = useState(authenticated_student?.email ?? "");
    const [lookupStudentId, setLookupStudentId] = useState(authenticated_student?.student_id ?? "");
    const [lookupLoading, setLookupLoading] = useState(false);
    const [lookupAttempted, setLookupAttempted] = useState(false);
    const [lookupOtpSent, setLookupOtpSent] = useState(false);
    const [lookupOtpSending, setLookupOtpSending] = useState(false);
    const lookupOtpRequestSeqRef = useRef(0);
    const [lookupOtpCode, setLookupOtpCode] = useState("");
    const [lookupOtpNotice, setLookupOtpNotice] = useState<string | null>(null);
    const [lookupError, setLookupError] = useState<string | null>(null);
    const [submitProof, setSubmitProof] = useState<string | null>(null);
    const [matchedStudent, setMatchedStudent] = useState<MatchedStudent | null>(null);

    // Continuing-student form state
    const [continuingStep, setContinuingStep] = useState<0 | 1 | 2>(0); // 0=confirm, 1=subjects, 2=review
    const [continuingYear, setContinuingYear] = useState("");
    const [continuingSemester, setContinuingSemester] = useState("");
    const [continuingSubmitting, setContinuingSubmitting] = useState(false);
    const [courseInfo, setCourseInfo] = useState<ContinuingCourseInfo | null>(null);
    const [billingPolicy, setBillingPolicy] = useState<ContinuingBillingPolicy | null>(null);
    const [availableSubjects, setAvailableSubjects] = useState<ContinuingSubjectOption[]>([]);
    const [selectedSubjects, setSelectedSubjects] = useState<SelectedContinuingSubject[]>([]);
    const [subjectSearch, setSubjectSearch] = useState("");
    const [subjectsLoading, setSubjectsLoading] = useState(false);
    const [subjectsLoadingMore, setSubjectsLoadingMore] = useState(false);
    const [subjectsPage, setSubjectsPage] = useState(1);
    const [subjectsTotal, setSubjectsTotal] = useState(0);
    const [subjectsHasMore, setSubjectsHasMore] = useState(false);
    const [programSearch, setProgramSearch] = useState("");

    // Requirements are resolved server-side from the published, matched policy.
    const [policyRequirements, setPolicyRequirements] = useState<PolicyRequirement[]>([]);
    const [requirementsLoading, setRequirementsLoading] = useState(false);
    const [availableDocuments, setAvailableDocuments] = useState<Record<string, boolean>>({});

    // Check if user has any documents to upload
    const hasAnyDocumentsToUpload = useMemo(() => {
        return Object.values(availableDocuments).some((v) => v);
    }, [availableDocuments]);

    const defaultStudentType: "college" | "tesda" =
        initial_selection?.student_type === "college" && college_enrollment_enabled
            ? "college"
            : initial_selection?.student_type === "tesda" && tesda_enrollment_enabled
              ? "tesda"
              : tesda_enrollment_enabled
                ? "tesda"
                : "college";

    const [departmentFilter, setDepartmentFilter] = useState<string>(() =>
        defaultStudentType === "college" ? (initial_selection?.department ?? "").trim() : "",
    );

    const { data, setData, processing, errors, reset } = useForm<EnrollmentFormData>({
        student_type: defaultStudentType,
        course_id: initial_selection?.course_id ?? "",
        academic_year: "1",

        first_name: "",
        middle_name: "",
        last_name: "",
        suffix: "",

        birth_date: "",
        gender: configuration.defaults.gender ?? "",
        civil_status: "",
        nationality: configuration.defaults.nationality ?? "",
        religion: "",
        ethnicity: "",

        email: "",
        phone: "",
        address: "",

        city_of_origin: "",
        province_of_origin: "",
        region_of_origin: "",
        is_indigenous_person: false,
        indigenous_group: "",
        is_pwd: false,
        pwd_type: "",
        is_solo_parent: false,
        is_senior_citizen: false,
        is_magna_carta: false,
        is_underprivileged: false,
        is_first_generation: false,
        income_bracket_mode: default_income_mode,
        use_same_parent_income: true,
        family_income_bracket: "",
        father_income_bracket: "",
        mother_income_bracket: "",

        personal_info: {
            birthplace: "",
            citizenship: configuration.defaults.citizenship ?? "",
            weight: "",
            height: "",
            current_address: "",
            permanent_address: "",
        },

        contacts: {
            personal_contact: "",
            facebook: "",
            twitter: "",
            instagram: "",
            linkedin: "",
            emergency_contact_name: "",
            emergency_contact_phone: "",
            emergency_contact_relationship: "",
        },

        parents: {
            father_name: "",
            father_occupation: "",
            father_contact: "",
            father_email: "",
            mother_name: "",
            mother_occupation: "",
            mother_contact: "",
            mother_email: "",
            guardian_name: "",
            guardian_relationship: "",
            guardian_contact: "",
            guardian_email: "",
            family_address: "",
        },

        education: {
            elementary_school: "",
            elementary_year_graduated: "",
            high_school: "",
            high_school_year_graduated: "",
            senior_high_school: "",
            senior_high_year_graduated: "",
            college_school: "",
            college_course: "",
            college_year_graduated: "",
            vocational_school: "",
            vocational_course: "",
            vocational_year_graduated: "",
        },

        remarks: "",
        consent: false,
        marketing_consent: false,
    });

    useEffect(() => {
        if (!data.course_id) {
            setPolicyRequirements([]);
            setAvailableDocuments({});
            return;
        }

        const controller = new AbortController();
        setRequirementsLoading(true);
        axios
            .get<PolicyContextResponse>(
                EnrollmentPolicyContextController.url({
                    query: {
                        student_type: data.student_type,
                        course_id: data.course_id,
                        academic_year: data.academic_year || undefined,
                    },
                }),
                { signal: controller.signal },
            )
            .then(({ data: context }) => {
                setPolicyRequirements(context.requirements);
                setAvailableDocuments((current) =>
                    Object.fromEntries(context.requirements.map((requirement) => [requirement.key, current[requirement.key] ?? false])),
                );
                if (!context.eligibility.passed && context.eligibility.messages[0]) {
                    toast.error(context.eligibility.messages[0]);
                }
            })
            .catch((error: unknown) => {
                if (!axios.isCancel(error)) {
                    setPolicyRequirements([]);
                    setAvailableDocuments({});
                }
            })
            .finally(() => setRequirementsLoading(false));

        return () => controller.abort();
    }, [data.academic_year, data.course_id, data.student_type]);

    const errorsBag = errors as Record<string, string>;

    useEffect(() => {
        if (flash?.success) {
            // Prefer structured flash data (provided by both new + continuing endpoints),
            // fall back to regex parsing on the message for older payloads.
            const match = flash.success.match(/(?:Applicant|Student)\s+ID:\s*(\d+)/i);
            const fallbackId = match ? match[1] : "Pending";

            const formCourse = courses.find((c) => String(c.id) === data.course_id);
            const derivedName =
                flash.studentName || (data.first_name || data.last_name ? `${data.first_name} ${data.last_name}`.trim() : "") || "Student";

            setSuccessData({
                name: derivedName,
                studentId: flash.studentId ?? fallbackId,
                course: flash.course ?? formCourse?.title ?? "Program pending",
                courseCode: flash.courseCode,
                continuing: Boolean(flash.continuing),
                schoolYear: flash.schoolYear,
                semesterLabel: flash.semesterLabel,
                yearLevelLabel: flash.yearLevelLabel ?? undefined,
                subjects: flash.subjects,
                totalUnits: flash.totalUnits,
                tuition: flash.tuition,
            });
            setShowSuccess(true);
            toast.success(flash.continuing ? "Re-enrollment submitted successfully!" : "Registration submitted successfully!");
        }

        if (flash?.error) {
            toast.error(flash.error);
        }
    }, [
        flash?.error,
        flash?.success,
        flash?.studentId,
        flash?.studentName,
        flash?.course,
        flash?.continuing,
        courses,
        data.course_id,
        data.first_name,
        data.last_name,
    ]);

    // Reset dependent fields ONLY when student type actually changes (preserve deep-link initial_selection on mount)
    const previousStudentTypeRef = useRef(defaultStudentType);
    useEffect(() => {
        if (previousStudentTypeRef.current === data.student_type) {
            return;
        }
        previousStudentTypeRef.current = data.student_type;

        setDepartmentFilter("");
        setData("course_id", "");
    }, [data.student_type]);

    const availableDepartments = useMemo(
        () => getAvailableDepartments(data.student_type, departments, courses),
        [data.student_type, departments, courses],
    );

    const availableCourses = useMemo(
        () => getAvailableCourses(data.student_type, departmentFilter, courses, availableDepartments.length),
        [courses, data.student_type, departmentFilter, availableDepartments.length],
    );

    const filteredCoursesForGrid = useMemo(() => {
        if (!programSearch.trim()) return availableCourses;
        const q = programSearch.toLowerCase();
        return availableCourses.filter(
            (c) =>
                c.title.toLowerCase().includes(q) ||
                c.code.toLowerCase().includes(q) ||
                (c.department_name ?? "").toLowerCase().includes(q) ||
                (c.description ?? "").toLowerCase().includes(q),
        );
    }, [availableCourses, programSearch]);

    const departmentColorMap: Record<string, { bg: string; text: string; border: string; light: string }> = {
        TESDA: {
            bg: "bg-orange-500",
            text: "text-orange-700 dark:text-orange-400",
            border: "border-orange-500",
            light: "bg-orange-50 dark:bg-orange-950/40",
        },
        default: { bg: "bg-primary", text: "text-primary", border: "border-primary", light: "bg-primary/5" },
    };

    const getDeptColor = (code: string | null) => departmentColorMap[code ?? ""] ?? departmentColorMap.default;

    const selectedCourse = useMemo(() => {
        const id = Number(data.course_id);
        if (!id) return null;
        return courses.find((course) => course.id === id) ?? null;
    }, [courses, data.course_id]);

    const selectedIncomeMode = useMemo(() => {
        return income_modes.find((mode) => mode.value === data.income_bracket_mode) ?? income_modes[0] ?? null;
    }, [income_modes, data.income_bracket_mode]);

    const activeIncomeBrackets = selectedIncomeMode?.brackets ?? [];

    useEffect(() => {
        setData("family_income_bracket", "");
        setData("father_income_bracket", "");
        setData("mother_income_bracket", "");
    }, [data.income_bracket_mode]);

    useEffect(() => {
        if (data.use_same_parent_income) {
            setData("father_income_bracket", "");
            setData("mother_income_bracket", "");
            return;
        }

        setData("family_income_bracket", "");
    }, [data.use_same_parent_income]);

    const validateStep = (step: number) => {
        try {
            if (step === 0) {
                programSchema.parse({ student_type: data.student_type, course_id: data.course_id });
            } else if (step === 1) {
                personalSchema.parse(data);
                for (const [key, field] of Object.entries(configuration.fields)) {
                    const value = key in data ? data[key as keyof EnrollmentFormData] : data.personal_info[key as keyof typeof data.personal_info];
                    if (field.visible && field.required && !String(value ?? "").trim()) {
                        toast.error(`${field.label} is required`);
                        return false;
                    }
                }
            } else if (step === 2) {
                contactsSchema.parse(data);
            }
            return true;
        } catch (error) {
            if (error instanceof z.ZodError) {
                error.issues.forEach((issue) => {
                    toast.error(issue.message);
                });
            }
            return false;
        }
    };

    const goToStep = (stepIndex: number) => {
        if (stepIndex > currentStep) {
            // Validate current and intermediate steps
            for (let i = currentStep; i < stepIndex; i++) {
                if (!validateStep(i)) return;
            }
        }
        setDirection(stepIndex > currentStep ? 1 : -1);
        setCurrentStep(stepIndex);
    };

    const handleNext = () => {
        if (validateStep(currentStep)) {
            if (currentStep < steps.length - 1) {
                goToStep(currentStep + 1);
            }
        }
    };

    const handlePrev = () => {
        if (currentStep > 0) {
            goToStep(currentStep - 1);
        }
    };

    const submit = () => {
        if (!data.consent) {
            toast.error("Please agree to the data privacy notice.");
            return;
        }

        // Build FormData to include files
        const formData = new FormData();

        // Add all form data
        formData.append("student_type", data.student_type);
        const submissionDepartment = resolveSubmissionDepartment(selectedCourse);
        if (submissionDepartment !== "") {
            formData.append("department", submissionDepartment);
        }
        formData.append("course_id", data.course_id);
        formData.append("academic_year", data.academic_year);
        formData.append("first_name", data.first_name);
        formData.append("middle_name", data.middle_name);
        formData.append("last_name", data.last_name);
        formData.append("suffix", data.suffix);
        formData.append("birth_date", data.birth_date);
        formData.append("gender", data.gender);
        formData.append("civil_status", data.civil_status);
        if (configuration.fields.nationality?.visible !== false) {
            formData.append("nationality", data.nationality);
        }
        formData.append("religion", data.religion);
        formData.append("ethnicity", data.ethnicity);
        formData.append("email", data.email);
        formData.append("phone", data.phone);
        formData.append("address", data.address);
        formData.append("city_of_origin", data.city_of_origin);
        formData.append("province_of_origin", data.province_of_origin);
        formData.append("region_of_origin", data.region_of_origin);
        formData.append("is_indigenous_person", data.is_indigenous_person ? "1" : "0");
        formData.append("indigenous_group", data.indigenous_group);
        formData.append("is_pwd", data.is_pwd ? "1" : "0");
        formData.append("pwd_type", data.pwd_type);
        formData.append("is_solo_parent", data.is_solo_parent ? "1" : "0");
        formData.append("is_senior_citizen", data.is_senior_citizen ? "1" : "0");
        formData.append("is_magna_carta", data.is_magna_carta ? "1" : "0");
        formData.append("is_underprivileged", data.is_underprivileged ? "1" : "0");
        formData.append("is_first_generation", data.is_first_generation ? "1" : "0");
        formData.append("income_bracket_mode", data.income_bracket_mode);
        formData.append("use_same_parent_income", data.use_same_parent_income ? "1" : "0");
        formData.append("family_income_bracket", data.family_income_bracket);
        formData.append("father_income_bracket", data.father_income_bracket);
        formData.append("mother_income_bracket", data.mother_income_bracket);
        formData.append("remarks", data.remarks);
        formData.append("consent", data.consent ? "1" : "0");
        formData.append("marketing_consent", data.marketing_consent ? "1" : "0");
        if (noticeHash) {
            formData.append("legal_notice_hash", noticeHash);
        }

        // Add nested objects
        Object.entries(data.contacts).forEach(([key, value]) => {
            formData.append(`contacts[${key}]`, value);
        });
        Object.entries(data.parents).forEach(([key, value]) => {
            formData.append(`parents[${key}]`, value);
        });
        Object.entries(data.education).forEach(([key, value]) => {
            formData.append(`education[${key}]`, value);
        });
        Object.entries(data.personal_info).forEach(([key, value]) => {
            if (key === "citizenship" && configuration.fields.citizenship?.visible === false) {
                return;
            }
            formData.append(`personal_info[${key}]`, value);
        });

        // Add document files
        uploadedDocuments.forEach((doc, index) => {
            formData.append(`documents[${index}][type]`, doc.type);
            formData.append(`documents[${index}][file]`, doc.file);
        });

        router.post(storeEnrollment.url(), formData, {
            preserveScroll: true,
            forceFormData: true,
            onError: (errors) => {
                if (typeof errors.legal_notice_hash === "string") {
                    setStaleNoticeError(errors.legal_notice_hash);
                    setData("consent", false);
                    setPrivacyGateCompleted(false);
                    requestAnimationFrame(() => staleNoticeAlertRef.current?.scrollIntoView({ behavior: "smooth", block: "center" }));
                }
                const errorMessages = Object.values(errors);
                if (errorMessages.length > 0) {
                    toast.error(errorMessages[0] as string);
                } else {
                    toast.error("Please review the errors and try again.");
                }
            },
        });
    };

    const handleStartNewRegistration = () => {
        reset();
        setDepartmentFilter("");
        setShowSuccess(false);
        setSuccessData(null);
        setPrivacyGateCompleted(false);
        setCurrentStep(0);
        setUploadedDocuments([]);
        setAvailableDocuments(Object.fromEntries(policyRequirements.map((requirement) => [requirement.key, false])));
        setMode("identify");
        setMatchedStudent(null);
        setLookupAttempted(false);
        setLookupEmail("");
        setLookupStudentId("");
        setContinuingYear("");
        setContinuingSemester("");
        setContinuingStep(0);
        setCourseInfo(null);
        setAvailableSubjects([]);
        setSelectedSubjects([]);
        setSubjectSearch("");
    };

    const copyToClipboard = (text: string) => {
        navigator.clipboard.writeText(text);
        toast.success("Copied to clipboard!");
    };

    // Document upload handlers
    const handleFileSelect = useCallback((files: FileList | null, documentType: string) => {
        if (!files) return;

        const MAX_FILE_SIZE = 10 * 1024 * 1024; // 10MB per file
        const ALLOWED_TYPES = ["image/jpeg", "image/png", "image/webp", "application/pdf"];

        Array.from(files).forEach((file) => {
            if (file.size > MAX_FILE_SIZE) {
                toast.error(`${file.name} is too large. Maximum size is 10MB.`);
                return;
            }

            if (!ALLOWED_TYPES.includes(file.type)) {
                toast.error(`${file.name} is not a valid file type. Please upload images (JPG, PNG, WebP) or PDF files.`);
                return;
            }

            const docFile: DocumentFile = {
                id: `${documentType}-${Date.now()}-${Math.random().toString(36).slice(2, 9)}`,
                type: documentType,
                file,
            };

            // Generate preview for images
            if (file.type.startsWith("image/")) {
                const reader = new FileReader();
                reader.onload = (e) => {
                    setUploadedDocuments((prev) =>
                        prev.map((doc) => (doc.id === docFile.id ? { ...doc, preview: e.target?.result as string } : doc)),
                    );
                };
                reader.readAsDataURL(file);
            }

            setUploadedDocuments((prev) => [...prev, docFile]);
            toast.success(`${file.name} added successfully!`);
        });
    }, []);

    const handleRemoveDocument = useCallback((docId: string) => {
        setUploadedDocuments((prev) => prev.filter((doc) => doc.id !== docId));
    }, []);

    const handleDragOver = useCallback((e: React.DragEvent) => {
        e.preventDefault();
        setIsDragging(true);
    }, []);

    const handleDragLeave = useCallback((e: React.DragEvent) => {
        e.preventDefault();
        setIsDragging(false);
    }, []);

    const handleDrop = useCallback(
        (e: React.DragEvent, documentType: string) => {
            e.preventDefault();
            setIsDragging(false);
            handleFileSelect(e.dataTransfer.files, documentType);
        },
        [handleFileSelect],
    );

    const getDocumentsForType = useCallback(
        (type: string) => {
            return uploadedDocuments.filter((doc) => doc.type === type);
        },
        [uploadedDocuments],
    );

    const initializeSignaturePad = useCallback(() => {
        const canvas = signatureCanvasRef.current;
        const wrapper = signatureWrapperRef.current;
        if (!canvas || !wrapper) return;

        if (signaturePadRef.current) {
            signaturePadRef.current.off();
            signaturePadRef.current = null;
        }

        const width = Math.max(wrapper.clientWidth, 300);
        if (width <= 0) return;

        const ratio = Math.max(window.devicePixelRatio || 1, 1);
        canvas.width = width * ratio;
        canvas.height = 200 * ratio;
        canvas.style.width = `${width}px`;
        canvas.style.height = "200px";

        const context = canvas.getContext("2d");
        if (!context) return;
        context.scale(ratio, ratio);

        const dark = document.documentElement.classList.contains("dark");
        signaturePadRef.current = new SignaturePad(canvas, {
            minWidth: 1,
            maxWidth: 2.2,
            penColor: dark ? "rgb(255,255,255)" : "rgb(30,41,59)",
            backgroundColor: "rgba(255,255,255,0)",
        });

        signaturePadRef.current.addEventListener("endStroke", () => {
            const hasStroke = !signaturePadRef.current?.isEmpty();
            setSignatureCaptured(hasStroke);
            if (hasStroke) {
                canvas.toBlob((blob) => {
                    if (!blob) return;
                    const file = new File([blob], "signature.png", { type: "image/png" });
                    const docFile: DocumentFile = {
                        id: `signature-${Date.now()}`,
                        type: "signature",
                        file,
                        preview: canvas.toDataURL("image/png"),
                    };
                    setUploadedDocuments((prev) => [...prev.filter((doc) => doc.type !== "signature"), docFile]);
                }, "image/png");
            }
        });
    }, []);

    const clearSignature = useCallback(() => {
        signaturePadRef.current?.clear();
        setSignatureCaptured(false);
        setUploadedDocuments((prev) => prev.filter((doc) => doc.type !== "signature"));
    }, []);

    const saveSignatureToDocuments = useCallback(() => {
        const canvas = signatureCanvasRef.current;
        const signaturePad = signaturePadRef.current;
        if (!canvas || !signaturePad || signaturePad.isEmpty()) return;

        canvas.toBlob((blob) => {
            if (!blob) return;
            const file = new File([blob], "signature.png", { type: "image/png" });
            const docFile: DocumentFile = {
                id: `signature-${Date.now()}`,
                type: "signature",
                file,
                preview: canvas.toDataURL("image/png"),
            };
            setUploadedDocuments((prev) => [...prev.filter((doc) => doc.type !== "signature"), docFile]);
            toast.success("Signature captured!");
        }, "image/png");
    }, []);

    useEffect(() => {
        if (currentStep === 3) {
            const timer = setTimeout(() => {
                requestAnimationFrame(() => {
                    initializeSignaturePad();
                });
            }, 150);
            return () => clearTimeout(timer);
        }
    }, [currentStep, initializeSignaturePad]);

    useEffect(() => {
        if (currentStep !== 3) return;

        const handleResize = () => {
            const existingStrokeData = signaturePadRef.current?.toData() ?? [];
            requestAnimationFrame(() => {
                initializeSignaturePad();
                if (existingStrokeData.length > 0 && signaturePadRef.current) {
                    signaturePadRef.current.fromData(existingStrokeData);
                }
            });
        };

        window.addEventListener("resize", handleResize);
        return () => window.removeEventListener("resize", handleResize);
    }, [currentStep, initializeSignaturePad]);

    const variants = {
        enter: (direction: number) => ({
            x: direction > 0 ? 50 : -50,
            opacity: 0,
        }),
        center: {
            x: 0,
            opacity: 1,
        },
        exit: (direction: number) => ({
            x: direction < 0 ? 50 : -50,
            opacity: 0,
        }),
    };

    // --- Identify / returning-student handlers ---
    const isAuthenticatedMatch = Boolean(
        authenticated_student &&
            authenticated_student.email &&
            lookupEmail.trim().toLowerCase() === authenticated_student.email.trim().toLowerCase() &&
            lookupStudentId.trim() === authenticated_student.student_id.trim(),
    );

    const handleRequestLookupCode = async () => {
        if (lookupOtpSending) return;
        const requestedEmail = lookupEmail.trim();
        const requestedStudentId = lookupStudentId.trim();
        if (!requestedEmail || !requestedStudentId) {
            toast.error("Please enter both your email and Student ID.");
            return;
        }
        const requestSeq = ++lookupOtpRequestSeqRef.current;
        setLookupOtpSending(true);
        setLookupError(null);
        try {
            const { data: payload } = await axios.post<{ sent?: boolean; message?: string }>("/enrollment/identity-proof/request", {
                email: requestedEmail,
                student_id: requestedStudentId,
                action: "continuing_lookup",
            });
            if (requestSeq !== lookupOtpRequestSeqRef.current) return;
            setLookupOtpSent(true);
            setLookupOtpCode("");
            setLookupOtpNotice(
                payload.message ||
                    "If a matching student record is found, we have sent a 6-digit verification code to the email address on file.",
            );
            toast.success("Check your email for your 6-digit verification code.");
        } catch (error: unknown) {
            if (requestSeq !== lookupOtpRequestSeqRef.current) return;
            const err = error as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } };
            const message =
                err.response?.data?.message ||
                (err.response?.data?.errors && Object.values(err.response.data.errors)[0]?.[0]) ||
                "We couldn't send a verification code right now. Please try again.";
            setLookupError(message);
            toast.error(message);
        } finally {
            if (requestSeq === lookupOtpRequestSeqRef.current) {
                setLookupOtpSending(false);
            }
        }
    };

    const handleLookup = async (overrideEmail?: string, overrideStudentId?: string, skipOtp?: boolean) => {
        const targetEmail = (overrideEmail ?? lookupEmail).trim();
        const targetStudentId = (overrideStudentId ?? lookupStudentId).trim();

        if (!targetEmail || !targetStudentId) {
            toast.error("Please enter both your email and Student ID.");
            return;
        }

        const useSession = Boolean(skipOtp || isAuthenticatedMatch);
        if (!useSession && !/^\d{6}$/.test(lookupOtpCode.trim())) {
            setLookupError("Please enter the 6-digit verification code sent to your email.");
            toast.error("Please enter the 6-digit verification code sent to your email.");
            return;
        }

        setLookupLoading(true);
        setLookupError(null);
        try {
            const { data: payload } = await axios.post<{
                matched: boolean;
                student?: MatchedStudent;
                subjects_proof?: string;
                submit_proof?: string;
            }>("/enrollment/lookup", {
                email: targetEmail,
                student_id: targetStudentId,
                verification_code: useSession ? undefined : lookupOtpCode.trim(),
            });

            setLookupAttempted(true);

            if (payload.matched && payload.student) {
                setMatchedStudent(payload.student);
                setLookupEmail(targetEmail);
                setLookupStudentId(targetStudentId);
                setSubmitProof(payload.submit_proof ?? null);
                setLookupOtpSent(false);
                setLookupOtpCode("");
                setLookupOtpNotice(null);

                // Default to the student's current year level on file so 2nd-semester,
                // Summer, 5th-year, and SHS students are not inadvertently shifted to the wrong year.
                const prevYear = payload.student.academic_year ?? 0;
                setContinuingYear(prevYear > 0 ? String(prevYear) : "");
                setContinuingSemester("");
                setContinuingStep(0);
                setSelectedSubjects([]);
                setSubjectSearch("");
                setAvailableSubjects([]);
                setSubjectsPage(1);
                setSubjectsTotal(0);
                setSubjectsHasMore(false);
                setSubjectsLoadingMore(false);
                setCourseInfo(null);
                setBillingPolicy(null);
                // Pre-load the course + subject list using the scoped single-use subjects proof for guests.
                // Authenticated session-bound matches load and refresh via the effect below with AbortController.
                if (!useSession) {
                    void fetchContinuingSubjects(targetEmail, targetStudentId, payload.subjects_proof ?? null, {
                        academicYear: prevYear > 0 ? String(prevYear) : undefined,
                        page: 1,
                        perPage: 200,
                        append: false,
                    });
                }
                toast.success(`Welcome back, ${payload.student.first_name}!`);
            } else {
                setMatchedStudent(null);
                setSubmitProof(null);
                setBillingPolicy(null);
                toast.error("We could not verify your identity. Please check your details or request a new code.");
            }
        } catch (error: unknown) {
            setMatchedStudent(null);
            setSubmitProof(null);
            const err = error as { response?: { data?: { message?: string } } };
            const message =
                err.response?.data?.message || "We could not verify your identity. Please check your code or request a new one.";
            setLookupError(message);
            toast.error(message);
        } finally {
            setLookupLoading(false);
        }
    };

    const handleResetLookup = () => {
        lookupOtpRequestSeqRef.current += 1;
        setLookupOtpSending(false);
        setMatchedStudent(null);
        setLookupAttempted(false);
        setLookupOtpSent(false);
        setLookupOtpCode("");
        setLookupOtpNotice(null);
        setLookupError(null);
        setSubmitProof(null);
        setContinuingYear("");
        setContinuingSemester("");
        setContinuingStep(0);
        setCourseInfo(null);
        setBillingPolicy(null);
        setAvailableSubjects([]);
        setSelectedSubjects([]);
        setSubjectSearch("");
        setSubjectsPage(1);
        setSubjectsTotal(0);
        setSubjectsHasMore(false);
        setSubjectsLoadingMore(false);
    };

    const fetchContinuingSubjects = useCallback(
        async (
            email: string,
            studentId: string,
            proofToken: string | null,
            options: {
                academicYear?: string;
                semester?: string;
                search?: string;
                page?: number;
                perPage?: number;
                append?: boolean;
                signal?: AbortSignal;
            } = {},
        ) => {
            const page = options.page ?? 1;
            const perPage = options.perPage ?? 50;
            const append = Boolean(options.append);
            const signal = options.signal;

            if (append) {
                setSubjectsLoadingMore(true);
            } else {
                setSubjectsLoading(true);
            }

            try {
                const { data: payload } = await axios.post<{
                    course: ContinuingCourseInfo;
                    billing?: ContinuingBillingPolicy;
                    subjects: ContinuingSubjectOption[];
                    pagination?: { page: number; per_page: number; total: number; has_more: boolean };
                }>(
                    "/enrollment/subjects",
                    {
                        email,
                        student_id: studentId,
                        proof_token: proofToken || undefined,
                        ...(options.academicYear ? { academic_year: Number(options.academicYear) } : {}),
                        ...(options.semester ? { semester: Number(options.semester) } : {}),
                        ...(options.search?.trim() ? { search: options.search.trim() } : {}),
                        page,
                        per_page: perPage,
                    },
                    { signal },
                );
                const incoming = payload.subjects ?? [];
                const nextBilling = payload.billing ?? null;
                setCourseInfo(payload.course);
                setBillingPolicy(nextBilling);
                setAvailableSubjects((prev) =>
                    append ? [...prev, ...incoming.filter((subject) => !prev.some((existing) => existing.id === subject.id))] : incoming,
                );
                setSelectedSubjects((prev) => repriceSelectedSubjects(prev, incoming, nextBilling));
                setSubjectsPage(payload.pagination?.page ?? page);
                setSubjectsTotal(payload.pagination?.total ?? incoming.length);
                setSubjectsHasMore(Boolean(payload.pagination?.has_more));
            } catch (error: unknown) {
                if (axios.isCancel(error)) {
                    return;
                }
                const err = error as { response?: { status?: number; data?: { message?: string } } };
                if (err.response?.status === 401 || err.response?.status === 403) {
                    toast.error(err.response?.data?.message || "Your verification session expired. Please verify your identity again.");
                    handleResetLookup();
                    return;
                }
                toast.error("Could not load subjects for your course. Please try again.");
            } finally {
                if (!signal?.aborted) {
                    if (append) {
                        setSubjectsLoadingMore(false);
                    } else {
                        setSubjectsLoading(false);
                        setSubjectsLoadingMore(false);
                    }
                }
            }
        },
        [],
    );

    useEffect(() => {
        // Guest lookups consume a single-use subjects_proof inside handleLookup.
        // Only re-fetch on year/semester/search changes for authenticated session-bound students.
        if (!matchedStudent || !isAuthenticatedMatch) {
            return;
        }
        const email = (matchedStudent.email ?? lookupEmail).trim();
        const studentId = (matchedStudent.student_id || lookupStudentId).trim();
        if (!email || !studentId) {
            return;
        }

        const controller = new AbortController();
        const delay = subjectSearch.trim() === "" ? 0 : 250;
        const timer = setTimeout(() => {
            void fetchContinuingSubjects(email, studentId, null, {
                academicYear: continuingYear || (matchedStudent.academic_year ? String(matchedStudent.academic_year) : undefined),
                semester: continuingSemester || undefined,
                search: subjectSearch,
                page: 1,
                perPage: 50,
                append: false,
                signal: controller.signal,
            });
        }, delay);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [matchedStudent, isAuthenticatedMatch, continuingYear, continuingSemester, subjectSearch, fetchContinuingSubjects]);

    const toggleContinuingSubject = (subject: ContinuingSubjectOption) => {
        setSelectedSubjects((prev) => {
            const existingIndex = prev.findIndex((s) => s.subject_id === subject.id);
            if (existingIndex >= 0) {
                return prev.filter((s) => s.subject_id !== subject.id);
            }
            const fees = resolveSubjectQuote(subject, false, billingPolicy);
            return [
                ...prev,
                {
                    subject_id: subject.id,
                    code: subject.code,
                    title: subject.title,
                    lecture_units: subject.lecture,
                    laboratory_units: subject.laboratory,
                    lec_per_unit: subject.lec_per_unit,
                    lab_per_unit: subject.lab_per_unit,
                    is_modular: false,
                    lecture_fee: fees.lecture_fee,
                    laboratory_fee: fees.laboratory_fee,
                    modular_fee: fees.modular_fee,
                },
            ];
        });
    };

    const toggleContinuingModular = (subjectId: number, isModular: boolean) => {
        setSelectedSubjects((prev) =>
            prev.map((s) => {
                if (s.subject_id !== subjectId) return s;
                const subjectOption = availableSubjects.find((o) => o.id === subjectId) ?? {
                    id: s.subject_id,
                    code: s.code,
                    title: s.title,
                    lecture: s.lecture_units,
                    laboratory: s.laboratory_units,
                    academic_year: 0,
                    semester: 0,
                    lec_per_unit: s.lec_per_unit,
                    lab_per_unit: s.lab_per_unit,
                    has_classes: false,
                };
                const fees = resolveSubjectQuote(subjectOption, isModular, billingPolicy);
                return {
                    ...s,
                    is_modular: isModular,
                    lecture_fee: fees.lecture_fee,
                    laboratory_fee: fees.laboratory_fee,
                    modular_fee: fees.modular_fee,
                };
            }),
        );
    };

    const filteredContinuingSubjects = useMemo(() => {
        if (isAuthenticatedMatch) {
            return availableSubjects;
        }
        if (!subjectSearch.trim()) return availableSubjects;
        const q = subjectSearch.toLowerCase();
        return availableSubjects.filter((s) => s.code.toLowerCase().includes(q) || s.title.toLowerCase().includes(q));
    }, [isAuthenticatedMatch, availableSubjects, subjectSearch]);

    const continuingTotals = useMemo(
        () => calculateContinuingTotals(selectedSubjects, courseInfo, billingPolicy),
        [selectedSubjects, courseInfo, billingPolicy],
    );

    const handleContinueAsNewApplicant = () => {
        if (lookupEmail && !data.email) {
            setData("email", lookupEmail);
        }
        setMode("new");
    };

    const handleSubmitContinuing = () => {
        if (!matchedStudent) return;
        if (matchedStudent.student_type !== "tesda" && !continuingYear) {
            toast.error("Please select your year level.");
            return;
        }
        if (selectedSubjects.length === 0) {
            toast.error("Please select at least one subject to enroll in.");
            return;
        }
        if (!data.consent) {
            toast.error("Please agree to the data privacy notice.");
            return;
        }

        setContinuingSubmitting(true);
        router.post(
            "/enrollment/continuing",
            {
                email: lookupEmail.trim(),
                student_id: lookupStudentId.trim(),
                proof_token: submitProof || undefined,
                academic_year: continuingYear || String(matchedStudent.year_levels?.[0]?.value ?? "1"),
                semester: continuingSemester || undefined,
                subjects: buildContinuingSubmissionSubjects(selectedSubjects),
                consent: data.consent,
                marketing_consent: data.marketing_consent,
                ...(noticeHash ? { legal_notice_hash: noticeHash } : {}),
            },
            {
                preserveScroll: true,
                onError: (errs) => {
                    if (typeof errs.legal_notice_hash === "string") {
                        setStaleNoticeError(errs.legal_notice_hash);
                        setData("consent", false);
                        setPrivacyGateCompleted(false);
                        requestAnimationFrame(() => staleNoticeAlertRef.current?.scrollIntoView({ behavior: "smooth", block: "center" }));
                        return;
                    }
                    if (typeof errs.identity_proof === "string") {
                        toast.error(errs.identity_proof);
                        handleResetLookup();
                        return;
                    }
                    const first = Object.values(errs)[0];
                    if (typeof first === "string") {
                        toast.error(first);
                    } else {
                        toast.error("Please review the errors and try again.");
                    }
                },
                onFinish: () => setContinuingSubmitting(false),
            },
        );
    };

    const handlePrivacyContinue = () => {
        if (!data.consent) {
            toast.error(`Please agree to the required ${consentHeading} before continuing.`);
            return;
        }

        setPrivacyGateCompleted(true);
        window.scrollTo({ top: 0, behavior: "smooth" });
    };

    const privacyView = (
        <>
            <header className="bg-background/90 supports-[backdrop-filter]:bg-background/70 sticky top-0 z-40 w-full border-b backdrop-blur-md">
                <div className="container mx-auto flex h-16 max-w-3xl items-center justify-between px-4">
                    <div className="flex items-center gap-3">
                        <div className="bg-primary text-primary-foreground flex h-9 w-9 items-center justify-center rounded-lg shadow-sm">
                            <GraduationCap className="h-5 w-5" />
                        </div>
                        <div>
                            <h1 className="text-sm leading-none font-bold sm:text-base">{orgShortName} Enrollment</h1>
                            <p className="text-muted-foreground mt-0.5 text-[10px] sm:text-xs">Privacy and consent</p>
                        </div>
                    </div>
                    <Button variant="ghost" size="sm" render={<a href="/login" className="gap-1.5" />} nativeButton={false}>
                        <LogIn className="h-4 w-4" />
                        <span className="hidden sm:inline">Sign in</span>
                    </Button>
                </div>
            </header>

            <main className="container mx-auto flex w-full max-w-3xl flex-1 items-start px-4 py-6 sm:px-6 sm:py-10">
                <motion.div initial={{ opacity: 0, y: 12 }} animate={{ opacity: 1, y: 0 }} className="w-full space-y-5">
                    <div className="flex items-start gap-3">
                        <div className="bg-primary/10 text-primary flex h-11 w-11 shrink-0 items-center justify-center rounded-lg">
                            <ShieldCheck className="h-6 w-6" />
                        </div>
                        <div>
                            <Badge variant="secondary" className="mb-2">
                                Required before enrollment
                            </Badge>
                            {selectedCourse && (
                                <div className="border-primary/30 bg-primary/5 mb-2 flex flex-wrap items-center gap-2 rounded-lg border px-3 py-1.5 text-xs">
                                    <Sparkles className="text-primary h-3.5 w-3.5 shrink-0" />
                                    <span className="text-muted-foreground">Pre-selected program:</span>
                                    <span className="text-foreground font-semibold">
                                        {selectedCourse.title} ({selectedCourse.code})
                                    </span>
                                </div>
                            )}
                            <h2 className="text-foreground text-2xl font-bold sm:text-3xl">{consentHeading}</h2>
                            <p className="text-muted-foreground mt-2 text-sm leading-relaxed sm:text-base">
                                Review the institution&apos;s privacy notice before submitting your enrollment details.
                            </p>
                        </div>
                    </div>

                    {staleNoticeError && (
                        <div
                            ref={staleNoticeAlertRef}
                            role="alert"
                            className="border-destructive/40 bg-destructive/10 text-destructive flex flex-col gap-3 rounded-lg border p-4 text-sm sm:flex-row sm:items-center sm:justify-between"
                        >
                            <div className="flex items-start gap-2.5">
                                <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                                <span>{staleNoticeError}</span>
                            </div>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => {
                                    router.reload({
                                        only: ["legal_notice"],
                                        onFinish: () => setStaleNoticeError(null),
                                    });
                                }}
                            >
                                Reload latest notice
                            </Button>
                        </div>
                    )}

                    <Card className="overflow-hidden border-2 shadow-sm">
                        <CardContent className="space-y-6 p-5 sm:p-7">
                            <div className="space-y-4">
                                {privacyMode !== "unconfigured" && (privacyVersion || privacyEffectiveDate || legal_notice?.privacy.template_key) && (
                                    <div className="flex flex-wrap items-center gap-2">
                                        {privacyVersion && <Badge variant="outline">Version {privacyVersion}</Badge>}
                                        {privacyEffectiveDate && <Badge variant="secondary">Effective: {privacyEffectiveDate}</Badge>}
                                        {legal_notice?.privacy.template_key && (
                                            <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300">
                                                Example template — review required
                                            </Badge>
                                        )}
                                    </div>
                                )}

                                {privacyMode === "unconfigured" ? (
                                    <div className="border-border bg-muted/40 space-y-2 rounded-lg border p-4">
                                        <p className="text-foreground text-sm font-semibold">No reviewed privacy notice has been published yet</p>
                                        <p className="text-muted-foreground text-xs leading-relaxed sm:text-sm">
                                            {consentStatement ??
                                                `${displaySchoolName} has not yet published a reviewed privacy notice for this deployment. Legal sufficiency of published notices and consent wording remains the operator's responsibility.`}
                                        </p>
                                    </div>
                                ) : (
                                    <p className="text-foreground text-sm leading-7 whitespace-pre-line sm:text-base">
                                        {consentStatement ??
                                            `${displaySchoolName} collects and processes the personal information you submit in this form for admissions, enrollment, and academic records in accordance with its published Privacy Notice.`}
                                    </p>
                                )}

                                {privacyContactEmail && privacyContactMailto && (
                                    <p className="text-muted-foreground text-xs sm:text-sm">
                                        Privacy inquiries:{" "}
                                        <a href={privacyContactMailto} className="text-primary underline underline-offset-4">
                                            {privacyContactEmail}
                                        </a>
                                    </p>
                                )}

                                <div className="flex flex-wrap items-center gap-4">
                                    <a
                                        href={safePrivacyUrl}
                                        target={privacyIsExternal ? "_blank" : undefined}
                                        rel={privacyIsExternal ? "noopener noreferrer" : undefined}
                                        className="text-primary inline-flex items-center gap-1.5 text-sm font-medium underline underline-offset-4"
                                    >
                                        View Privacy Notice
                                        {privacyIsExternal && <ExternalLink className="h-3.5 w-3.5" />}
                                    </a>
                                    {termsMode !== "unconfigured" && (
                                        <a
                                            href={safeTermsUrl}
                                            target={termsIsExternal ? "_blank" : undefined}
                                            rel={termsIsExternal ? "noopener noreferrer" : undefined}
                                            className="text-primary inline-flex items-center gap-1.5 text-sm font-medium underline underline-offset-4"
                                        >
                                            View Terms of Service
                                            {termsIsExternal && <ExternalLink className="h-3.5 w-3.5" />}
                                        </a>
                                    )}
                                </div>
                            </div>

                            <Separator />

                            <label
                                htmlFor="privacy-consent"
                                className={cn(
                                    "flex cursor-pointer items-start gap-3 rounded-lg border-2 p-4 transition-colors",
                                    data.consent ? "border-primary bg-primary/5" : "hover:border-primary/50",
                                )}
                            >
                                <Checkbox
                                    id="privacy-consent"
                                    checked={data.consent}
                                    onCheckedChange={(checked) => setData("consent", checked === true)}
                                    className="mt-0.5"
                                />
                                <span className="min-w-0">
                                    <span className="text-foreground block text-sm font-semibold sm:text-base">
                                        I agree
                                        <span className="text-destructive ml-1" aria-hidden>
                                            *
                                        </span>
                                    </span>
                                    <span className="text-muted-foreground mt-1 block text-xs leading-relaxed sm:text-sm">
                                        I have read the notice presented above and consent to the collection and processing of the information I
                                        provide for enrollment.
                                    </span>
                                </span>
                            </label>

                            <label
                                htmlFor="marketing-consent"
                                className={cn(
                                    "flex cursor-pointer items-start gap-3 rounded-lg border p-4 transition-colors",
                                    data.marketing_consent ? "border-primary bg-primary/5" : "hover:border-primary/50",
                                )}
                            >
                                <Checkbox
                                    id="marketing-consent"
                                    checked={data.marketing_consent}
                                    onCheckedChange={(checked) => setData("marketing_consent", checked === true)}
                                    className="mt-0.5"
                                />
                                <span className="min-w-0">
                                    <span className="text-foreground flex flex-wrap items-center gap-2 text-sm font-semibold sm:text-base">
                                        I agree
                                        <Badge variant="outline">Optional</Badge>
                                    </span>
                                    <span className="text-muted-foreground mt-1 block text-xs leading-relaxed sm:text-sm">
                                        {marketingLabel ??
                                            `I consent to receive optional marketing communications, updates, and newsletters from ${displaySchoolName}.`}{" "}
                                        {(!marketingLabel || !/privacy\s+(policy|notice)/i.test(marketingLabel)) && (
                                            <a
                                                href={safePrivacyUrl}
                                                target={privacyIsExternal ? "_blank" : undefined}
                                                rel={privacyIsExternal ? "noopener noreferrer" : undefined}
                                                onClick={(event) => event.stopPropagation()}
                                                className="text-primary underline underline-offset-4"
                                            >
                                                Privacy Notice
                                            </a>
                                        )}
                                    </span>
                                </span>
                            </label>

                            <Button
                                type="button"
                                size="lg"
                                onClick={handlePrivacyContinue}
                                disabled={!data.consent}
                                className="h-12 w-full gap-2 text-base"
                            >
                                Continue to enrollment <ArrowRight className="h-5 w-5" />
                            </Button>
                        </CardContent>
                    </Card>
                </motion.div>
            </main>
        </>
    );

    const identifyView = (
        <>
            {/* Compact header */}
            <header className="bg-background/80 supports-[backdrop-filter]:bg-background/60 sticky top-0 z-40 w-full border-b backdrop-blur-md">
                <div className="container mx-auto flex h-16 max-w-3xl items-center justify-between px-4">
                    <div className="flex items-center gap-3">
                        <div className="bg-primary text-primary-foreground flex h-9 w-9 items-center justify-center rounded-lg shadow-sm">
                            <GraduationCap className="h-5 w-5" />
                        </div>
                        <div>
                            <h1 className="text-sm leading-none font-bold sm:text-base">{orgShortName} Enrollment</h1>
                            <p className="text-muted-foreground mt-0.5 text-[10px] sm:text-xs">Online Registration Portal</p>
                        </div>
                    </div>
                    <Button variant="ghost" size="sm" render={<a href="/login" className="gap-1.5" />} nativeButton={false}>
                        <LogIn className="h-4 w-4" />
                        <span className="hidden sm:inline">Sign in</span>
                    </Button>
                </div>
            </header>

            <main className="container mx-auto max-w-3xl flex-1 p-4 pb-20 sm:p-6 lg:p-8">
                {!matchedStudent ? (
                    <motion.div initial={{ opacity: 0, y: 12 }} animate={{ opacity: 1, y: 0 }} className="space-y-6">
                        {/* Hero */}
                        <div className="text-center">
                            <div className="bg-primary/10 text-primary mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-2xl">
                                <GraduationCap className="h-7 w-7" />
                            </div>
                            <h2 className="text-foreground text-2xl font-bold sm:text-3xl">Welcome to {appName}</h2>
                            <p className="text-muted-foreground mx-auto mt-2 max-w-xl text-sm sm:text-base">
                                Let&apos;s get you started. If you&apos;re a returning student, we&apos;ll pull up your record. If you&apos;re new,
                                we&apos;ll guide you through a quick registration.
                            </p>
                            {selectedCourse && (
                                <div className="border-primary/30 bg-primary/5 mx-auto mt-4 inline-flex flex-wrap items-center justify-center gap-2 rounded-full border px-4 py-1.5 text-xs font-medium">
                                    <Sparkles className="text-primary h-3.5 w-3.5" />
                                    <span className="text-muted-foreground">Pre-selected program:</span>
                                    <span className="text-foreground font-semibold">
                                        {selectedCourse.title} ({selectedCourse.code})
                                    </span>
                                </div>
                            )}
                        </div>

                        {/* Lookup card */}
                        <Card className="border-2 shadow-sm">
                            <CardContent className="space-y-5 p-6 sm:p-8">
                                <div className="flex items-start gap-3">
                                    <div className="bg-primary/10 text-primary flex h-10 w-10 shrink-0 items-center justify-center rounded-lg">
                                        <ShieldCheck className="h-5 w-5" />
                                    </div>
                                    <div>
                                        <h3 className="text-foreground text-lg font-semibold">Continuing / Returning student?</h3>
                                        <p className="text-muted-foreground mt-1 text-sm">
                                            {authenticated_student
                                                ? "You are signed in. Continue directly with your linked student record below."
                                                : "To protect your student record, we'll email a one-time 6-digit verification code to the address on file before showing your profile."}
                                        </p>
                                    </div>
                                </div>

                                {authenticated_student && authenticated_student.email ? (
                                    <div className="border-primary/30 bg-primary/5 flex flex-col gap-3 rounded-lg border p-4 sm:flex-row sm:items-center sm:justify-between">
                                        <div className="space-y-0.5">
                                            <p className="text-foreground text-sm font-semibold">{authenticated_student.full_name}</p>
                                            <p className="text-muted-foreground font-mono text-xs">
                                                ID {authenticated_student.student_id} &middot; {authenticated_student.email}
                                            </p>
                                        </div>
                                        <Button
                                            onClick={() =>
                                                void handleLookup(authenticated_student.email ?? "", authenticated_student.student_id, true)
                                            }
                                            disabled={lookupLoading}
                                            size="sm"
                                            className="shrink-0 gap-2"
                                        >
                                            {lookupLoading ? (
                                                <>
                                                    <Loader2 className="h-4 w-4 animate-spin" /> Loading&hellip;
                                                </>
                                            ) : (
                                                <>
                                                    Continue re-enrollment <ArrowRight className="h-4 w-4" />
                                                </>
                                            )}
                                        </Button>
                                    </div>
                                ) : (
                                    <>
                                        <div className="grid gap-4 sm:grid-cols-2">
                                            <div className="space-y-2">
                                                <Label htmlFor="lookup-email">School Email</Label>
                                                <Input
                                                    id="lookup-email"
                                                    type="email"
                                                    disabled={lookupOtpSent || lookupOtpSending}
                                                    placeholder="you@example.com"
                                                    value={lookupEmail}
                                                    autoComplete="email"
                                                    onChange={(e) => {
                                                        setLookupEmail(e.target.value);
                                                        setLookupError(null);
                                                    }}
                                                    onKeyDown={(e) => {
                                                        if (e.key === "Enter" && !lookupOtpSent && !lookupOtpSending) void handleRequestLookupCode();
                                                    }}
                                                />
                                            </div>
                                            <div className="space-y-2">
                                                <Label htmlFor="lookup-student-id">Student ID</Label>
                                                <Input
                                                    id="lookup-student-id"
                                                    disabled={lookupOtpSent || lookupOtpSending}
                                                    placeholder="e.g. 200123 or 2026-00123"
                                                    value={lookupStudentId}
                                                    onChange={(e) => {
                                                        setLookupStudentId(e.target.value.replace(/[^a-zA-Z0-9_-]/g, ""));
                                                        setLookupError(null);
                                                    }}
                                                    onKeyDown={(e) => {
                                                        if (e.key === "Enter" && !lookupOtpSent && !lookupOtpSending) void handleRequestLookupCode();
                                                    }}
                                                />
                                            </div>
                                        </div>

                                        {lookupOtpSent && (
                                            <div className="border-primary/25 bg-primary/5 space-y-3 rounded-lg border p-4">
                                                <div className="flex items-start gap-2.5 text-sm">
                                                    <Mail className="text-primary mt-0.5 h-4 w-4 shrink-0" />
                                                    <span className="text-foreground text-xs leading-relaxed">
                                                        {lookupOtpNotice ||
                                                            "If a matching student record is found, we have sent a 6-digit verification code to the email address on file."}
                                                    </span>
                                                </div>
                                                <div className="flex flex-col items-center gap-2 sm:items-start">
                                                    <Label htmlFor="lookup-otp" className="text-xs font-semibold">
                                                        6-Digit Verification Code
                                                    </Label>
                                                    <InputOTP
                                                        id="lookup-otp"
                                                        maxLength={6}
                                                        value={lookupOtpCode}
                                                        onChange={(val) => {
                                                            setLookupOtpCode(val.replace(/\D/g, ""));
                                                            setLookupError(null);
                                                        }}
                                                    >
                                                        <InputOTPGroup>
                                                            <InputOTPSlot index={0} />
                                                            <InputOTPSlot index={1} />
                                                            <InputOTPSlot index={2} />
                                                            <InputOTPSlot index={3} />
                                                            <InputOTPSlot index={4} />
                                                            <InputOTPSlot index={5} />
                                                        </InputOTPGroup>
                                                    </InputOTP>
                                                </div>
                                                <div className="flex flex-wrap items-center gap-3 text-xs">
                                                    <button
                                                        type="button"
                                                        disabled={lookupOtpSending}
                                                        onClick={() => void handleRequestLookupCode()}
                                                        className="text-primary font-medium hover:underline disabled:opacity-50"
                                                    >
                                                        {lookupOtpSending ? "Sending..." : "Resend code"}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={handleResetLookup}
                                                        className="text-muted-foreground hover:text-foreground hover:underline"
                                                    >
                                                        Change email or Student ID
                                                    </button>
                                                </div>
                                            </div>
                                        )}

                                        {!lookupOtpSent ? (
                                            <Button onClick={() => void handleRequestLookupCode()} disabled={lookupOtpSending} size="lg" className="w-full gap-2">
                                                {lookupOtpSending ? (
                                                    <>
                                                        <Loader2 className="h-4 w-4 animate-spin" /> Sending verification code&hellip;
                                                    </>
                                                ) : (
                                                    <>
                                                        <Mail className="h-4 w-4" /> Send verification code
                                                    </>
                                                )}
                                            </Button>
                                        ) : (
                                            <Button onClick={() => void handleLookup()} disabled={lookupLoading} size="lg" className="w-full gap-2">
                                                {lookupLoading ? (
                                                    <>
                                                        <Loader2 className="h-4 w-4 animate-spin" /> Verifying&hellip;
                                                    </>
                                                ) : (
                                                    <>
                                                        <ShieldCheck className="h-4 w-4" /> Verify &amp; find my record
                                                    </>
                                                )}
                                            </Button>
                                        )}
                                    </>
                                )}

                                {(lookupError || (lookupAttempted && !matchedStudent)) && (
                                    <div className="border-destructive/30 bg-destructive/5 text-destructive flex gap-2.5 rounded-lg border p-3 text-sm">
                                        <ShieldCheck className="mt-0.5 h-4 w-4 shrink-0" />
                                        <span>
                                            {lookupError ||
                                                "We could not verify your identity. If you're new, continue as a new applicant below."}
                                        </span>
                                    </div>
                                )}
                            </CardContent>
                        </Card>

                        {/* Divider */}
                        <div className="relative my-2">
                            <div className="absolute inset-0 flex items-center">
                                <Separator />
                            </div>
                            <div className="relative flex justify-center">
                                <span className="bg-background text-muted-foreground px-3 text-xs font-medium tracking-wider uppercase">or</span>
                            </div>
                        </div>

                        {/* New applicant card */}
                        <Card
                            role="button"
                            tabIndex={0}
                            onClick={handleContinueAsNewApplicant}
                            onKeyDown={(e) => {
                                if (e.key === "Enter" || e.key === " ") {
                                    e.preventDefault();
                                    handleContinueAsNewApplicant();
                                }
                            }}
                            className="hover:border-primary/60 hover:bg-primary/5 cursor-pointer border-2 transition-colors"
                        >
                            <CardContent className="flex items-center gap-4 p-6">
                                <div className="bg-primary/10 text-primary flex h-12 w-12 shrink-0 items-center justify-center rounded-lg">
                                    <UserPlus className="h-6 w-6" />
                                </div>
                                <div className="flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <h3 className="text-foreground text-lg font-semibold">I&apos;m a new applicant</h3>
                                        {selectedCourse && (
                                            <Badge variant="secondary" className="font-mono text-[10px]">
                                                Prefilled: {selectedCourse.code}
                                            </Badge>
                                        )}
                                    </div>
                                    <p className="text-muted-foreground mt-1 text-sm">
                                        {selectedCourse
                                            ? `Continue registering for ${selectedCourse.title} — your track and course are already selected.`
                                            : "First time applying? Register here — we'll walk you through a short 5-step form."}
                                    </p>
                                </div>
                                <ArrowRight className="text-muted-foreground h-5 w-5" />
                            </CardContent>
                        </Card>

                        <div className="space-y-1.5 text-center text-xs text-muted-foreground">
                            <p>
                                Already applied?{" "}
                                <a href="/enrollment/status" className="text-primary font-medium hover:underline">
                                    Check application status
                                </a>
                            </p>
                            <p>
                                Already have a portal account?{" "}
                                <a href="/login" className="text-primary hover:underline">
                                    Sign in
                                </a>{" "}
                                to re-enroll from your dashboard.
                            </p>
                        </div>
                    </motion.div>
                ) : (
                    /* =========== Matched / Continuing-student form =========== */
                    <motion.div initial={{ opacity: 0, y: 12 }} animate={{ opacity: 1, y: 0 }} className="space-y-6">
                        <Card className="border-2 shadow-sm">
                            <CardContent className="p-6 sm:p-8">
                                <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                                    <div className="flex items-start gap-3">
                                        <div className="bg-primary/10 text-primary flex h-12 w-12 shrink-0 items-center justify-center rounded-full">
                                            <CheckCircle2 className="h-6 w-6" />
                                        </div>
                                        <div>
                                            <p className="text-muted-foreground text-xs font-medium tracking-wider uppercase">Welcome back</p>
                                            <h3 className="text-foreground text-xl font-bold sm:text-2xl">{matchedStudent.full_name}</h3>
                                            <div className="mt-2 flex flex-wrap gap-2">
                                                <Badge variant="secondary" className="font-mono">
                                                    ID&nbsp;{matchedStudent.student_id}
                                                </Badge>
                                                <Badge variant="outline">{matchedStudent.student_type === "tesda" ? "TESDA" : "College"}</Badge>
                                                {matchedStudent.status && (
                                                    <Badge variant="outline" className="capitalize">
                                                        {matchedStudent.status.replace(/_/g, " ")}
                                                    </Badge>
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                    <Button variant="ghost" size="sm" onClick={handleResetLookup}>
                                        Not you?
                                    </Button>
                                </div>

                                {matchedStudent.course && (
                                    <div className="bg-muted/40 mt-5 rounded-lg border p-4 text-sm">
                                        <p className="text-muted-foreground text-xs font-medium tracking-wider uppercase">Current program on file</p>
                                        <p className="text-foreground mt-1 font-semibold">
                                            {matchedStudent.course.title}{" "}
                                            <span className="text-muted-foreground font-normal">({matchedStudent.course.code})</span>
                                        </p>
                                    </div>
                                )}
                            </CardContent>
                        </Card>

                        {/* Step indicator */}
                        <div className="flex items-center justify-center gap-2 text-xs sm:text-sm">
                            {[
                                { label: "Program", icon: GraduationCap },
                                { label: "Subjects", icon: BookOpen },
                                { label: "Review", icon: FileText },
                            ].map((s, idx) => {
                                const Icon = s.icon;
                                const active = continuingStep === idx;
                                const done = continuingStep > idx;
                                return (
                                    <div key={s.label} className="flex items-center gap-2">
                                        <div
                                            className={cn(
                                                "flex items-center gap-1.5 rounded-full border px-2.5 py-1 transition-colors sm:px-3",
                                                active && "bg-primary text-primary-foreground border-primary",
                                                done && "bg-primary/10 text-primary border-primary/30",
                                                !active && !done && "text-muted-foreground",
                                            )}
                                        >
                                            {done ? <Check className="h-3.5 w-3.5" /> : <Icon className="h-3.5 w-3.5" />}
                                            <span className="hidden font-medium sm:inline">{s.label}</span>
                                            <span className="font-medium sm:hidden">{idx + 1}</span>
                                        </div>
                                        {idx < 2 && <ChevronRight className="text-muted-foreground/50 h-3.5 w-3.5" />}
                                    </div>
                                );
                            })}
                        </div>

                        {/* === Step 0: Confirm program + year + semester === */}
                        {continuingStep === 0 && (
                            <Card className="border-2 shadow-sm">
                                <CardContent className="space-y-5 p-6 sm:p-8">
                                    <div>
                                        <h3 className="text-foreground text-lg font-semibold">Confirm your program</h3>
                                        <p className="text-muted-foreground mt-1 text-sm">
                                            Your course is locked to your student record. Review your year level and semester, then continue to pick
                                            subjects.
                                        </p>
                                    </div>

                                    {/* Locked course display */}
                                    <div className="bg-muted/40 flex items-start gap-3 rounded-lg border p-4">
                                        <div className="bg-primary/10 text-primary flex h-10 w-10 shrink-0 items-center justify-center rounded-lg">
                                            <GraduationCap className="h-5 w-5" />
                                        </div>
                                        <div className="flex-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <p className="text-muted-foreground text-xs font-medium tracking-wider uppercase">Course / Program</p>
                                                <span className="bg-primary/10 text-primary inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-medium">
                                                    <CheckCircle2 className="h-3 w-3" /> Locked
                                                </span>
                                            </div>
                                            <p className="text-foreground mt-0.5 font-semibold">
                                                {matchedStudent.course?.title ?? courseInfo?.title ?? "Your program"}
                                                {(matchedStudent.course?.code ?? courseInfo?.code) && (
                                                    <span className="text-muted-foreground font-normal">
                                                        {" "}
                                                        ({matchedStudent.course?.code ?? courseInfo?.code})
                                                    </span>
                                                )}
                                            </p>
                                            <p className="text-muted-foreground mt-1 text-xs">
                                                Need to transfer programs? Contact the registrar after submission.
                                            </p>
                                        </div>
                                    </div>

                                    {matchedStudent.student_type !== "tesda" && (
                                        <div className="space-y-2">
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <Label>Year Level</Label>
                                                {matchedStudent.academic_year && (
                                                    <span className="bg-muted text-muted-foreground inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-medium">
                                                        Last recorded:{" "}
                                                        {matchedStudent.academic_year === 11
                                                            ? "Grade 11"
                                                            : matchedStudent.academic_year === 12
                                                              ? "Grade 12"
                                                              : matchedStudent.academic_year === 1
                                                                ? "1st Year"
                                                                : matchedStudent.academic_year === 2
                                                                  ? "2nd Year"
                                                                  : matchedStudent.academic_year === 3
                                                                    ? "3rd Year"
                                                                    : `${matchedStudent.academic_year}th Year`}
                                                    </span>
                                                )}
                                            </div>
                                            <RadioGroup
                                                value={continuingYear}
                                                onValueChange={setContinuingYear}
                                                className="grid grid-cols-2 gap-2 sm:grid-cols-5"
                                            >
                                                {(matchedStudent.year_levels && matchedStudent.year_levels.length > 0
                                                    ? matchedStudent.year_levels.map((item) => ({
                                                          value: String(item.value),
                                                          label: item.label,
                                                      }))
                                                    : matchedStudent.academic_year && matchedStudent.academic_year >= 11
                                                      ? [
                                                            { value: "11", label: "Grade 11" },
                                                            { value: "12", label: "Grade 12" },
                                                        ]
                                                      : [
                                                            { value: "1", label: "1st Year" },
                                                            { value: "2", label: "2nd Year" },
                                                            { value: "3", label: "3rd Year" },
                                                            { value: "4", label: "4th Year" },
                                                            { value: "5", label: "5th Year" },
                                                        ]
                                                ).map((opt) => (
                                                    <Label
                                                        key={opt.value}
                                                        htmlFor={`cont-yr-${opt.value}`}
                                                        className={cn(
                                                            "hover:border-primary/60 flex cursor-pointer items-center justify-center gap-2 rounded-lg border-2 p-3 text-sm font-medium transition-colors",
                                                            continuingYear === opt.value && "border-primary bg-primary/5",
                                                        )}
                                                    >
                                                        <RadioGroupItem id={`cont-yr-${opt.value}`} value={opt.value} className="sr-only" />
                                                        {opt.label}
                                                    </Label>
                                                ))}
                                            </RadioGroup>
                                        </div>
                                    )}

                                    <div className="space-y-2">
                                        <Label>Semester (optional)</Label>
                                        <RadioGroup
                                            value={continuingSemester}
                                            onValueChange={setContinuingSemester}
                                            className="grid grid-cols-2 gap-2 sm:grid-cols-4"
                                        >
                                            {[
                                                { value: "", label: "Use current" },
                                                { value: "1", label: "1st Semester" },
                                                { value: "2", label: "2nd Semester" },
                                                { value: "3", label: "Summer" },
                                            ].map((opt) => (
                                                <Label
                                                    key={opt.label}
                                                    htmlFor={`cont-sem-${opt.value || "current"}`}
                                                    className={cn(
                                                        "hover:border-primary/60 flex cursor-pointer items-center justify-center gap-2 rounded-lg border-2 p-3 text-sm font-medium transition-colors",
                                                        continuingSemester === opt.value && "border-primary bg-primary/5",
                                                    )}
                                                >
                                                    <RadioGroupItem id={`cont-sem-${opt.value || "current"}`} value={opt.value} className="sr-only" />
                                                    {opt.label}
                                                </Label>
                                            ))}
                                        </RadioGroup>
                                    </div>

                                    <div className="flex flex-col gap-3 sm:flex-row">
                                        <Button variant="outline" onClick={handleResetLookup} className="sm:flex-1">
                                            Back
                                        </Button>
                                        <Button
                                            onClick={() => {
                                                if (matchedStudent.student_type !== "tesda" && !continuingYear) {
                                                    toast.error("Please select your year level.");
                                                    return;
                                                }
                                                setContinuingStep(1);
                                            }}
                                            size="lg"
                                            className="gap-2 sm:flex-[2]"
                                        >
                                            Pick subjects <ChevronRight className="h-4 w-4" />
                                        </Button>
                                    </div>
                                </CardContent>
                            </Card>
                        )}

                        {/* === Step 1: Subject selection === */}
                        {continuingStep === 1 && (
                            <Card className="border-2 shadow-sm">
                                <CardContent className="space-y-5 p-6 sm:p-8">
                                    <div>
                                        <h3 className="text-foreground text-lg font-semibold">Select your subjects</h3>
                                        <p className="text-muted-foreground mt-1 text-sm">
                                            Tap a subject to add it. Toggle <strong>Modular</strong> for self-paced subjects (
                                            {formatPhp(continuingTotals.modularFeePerSubject)} each).
                                        </p>
                                    </div>

                                    {/* Search */}
                                    <div className="relative">
                                        <Search className="text-muted-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2" />
                                        <Input
                                            value={subjectSearch}
                                            onChange={(e) => setSubjectSearch(e.target.value)}
                                            placeholder="Search by code or title..."
                                            className="pl-9"
                                        />
                                    </div>

                                    {/* Subject list */}
                                    <div className="max-h-[420px] space-y-2 overflow-y-auto pr-1 sm:max-h-[520px]">
                                        {subjectsLoading ? (
                                            <div className="text-muted-foreground flex items-center justify-center gap-2 py-10 text-sm">
                                                <Loader2 className="h-4 w-4 animate-spin" /> Loading subjects&hellip;
                                            </div>
                                        ) : filteredContinuingSubjects.length === 0 ? (
                                            <div className="text-muted-foreground flex flex-col items-center justify-center gap-2 py-10 text-sm">
                                                <BookOpen className="h-8 w-8 opacity-40" />
                                                <p>No subjects available for this course right now.</p>
                                            </div>
                                        ) : (
                                            filteredContinuingSubjects.map((subject) => {
                                                const selected = selectedSubjects.find((s) => s.subject_id === subject.id);
                                                const isSelected = Boolean(selected);
                                                return (
                                                    <div
                                                        key={subject.id}
                                                        className={cn(
                                                            "group flex flex-col gap-3 rounded-lg border p-3 transition-colors sm:flex-row sm:items-start",
                                                            isSelected ? "border-primary bg-primary/5" : "hover:border-primary/40 hover:bg-muted/30",
                                                        )}
                                                    >
                                                        <button
                                                            type="button"
                                                            onClick={() => toggleContinuingSubject(subject)}
                                                            className="flex flex-1 items-start gap-3 text-left"
                                                        >
                                                            <Checkbox checked={isSelected} className="pointer-events-none mt-0.5" aria-hidden />
                                                            <div className="flex-1">
                                                                <div className="flex flex-wrap items-center gap-2">
                                                                    <span className="text-foreground font-mono text-xs font-semibold">
                                                                        {subject.code}
                                                                    </span>
                                                                    {subject.has_classes && (
                                                                        <Badge variant="secondary" className="h-5 gap-1 px-1.5 text-[10px]">
                                                                            <CheckCircle2 className="h-3 w-3" /> Classes open
                                                                        </Badge>
                                                                    )}
                                                                    {subject.academic_year > 0 && (
                                                                        <Badge variant="outline" className="h-5 px-1.5 text-[10px]">
                                                                            Yr {subject.academic_year} • Sem {subject.semester}
                                                                        </Badge>
                                                                    )}
                                                                </div>
                                                                <p className="text-foreground mt-1 text-sm font-medium">{subject.title}</p>
                                                                <div className="text-muted-foreground mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-xs">
                                                                    <span>Lec: {subject.lecture} unit(s)</span>
                                                                    <span>Lab: {subject.laboratory} unit(s)</span>
                                                                </div>
                                                            </div>
                                                        </button>
                                                        {isSelected && selected && (
                                                            <div className="border-primary/20 flex flex-col gap-2 border-t pt-2 sm:border-t-0 sm:border-l sm:pt-0 sm:pl-3">
                                                                <label className="flex cursor-pointer items-center gap-2 text-xs">
                                                                    <Checkbox
                                                                        checked={selected.is_modular}
                                                                        onCheckedChange={(checked) =>
                                                                            toggleContinuingModular(subject.id, checked === true)
                                                                        }
                                                                    />
                                                                    <span className="text-muted-foreground">Modular</span>
                                                                </label>
                                                                <div className="text-right font-mono text-xs whitespace-nowrap">
                                                                    <div>Lec: {formatPhp(selected.lecture_fee)}</div>
                                                                    {selected.laboratory_fee > 0 && (
                                                                        <div>Lab: {formatPhp(selected.laboratory_fee)}</div>
                                                                    )}
                                                                    {selected.is_modular && selected.modular_fee > 0 && (
                                                                        <div>Mod: {formatPhp(selected.modular_fee)}</div>
                                                                    )}
                                                                </div>
                                                            </div>
                                                        )}
                                                    </div>
                                                );
                                            })
                                        )}
                                    </div>

                                    {!subjectsLoading && subjectsTotal > 0 && (
                                        <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                                            <span>
                                                Showing {availableSubjects.length} of {subjectsTotal} subject
                                                {subjectsTotal === 1 ? "" : "s"}
                                                {!isAuthenticatedMatch && subjectsHasMore ? " (sign in to load additional subjects)" : ""}
                                            </span>
                                            {isAuthenticatedMatch && subjectsHasMore && (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={subjectsLoadingMore}
                                                    onClick={() =>
                                                        void fetchContinuingSubjects(
                                                            (matchedStudent.email ?? lookupEmail).trim(),
                                                            (matchedStudent.student_id || lookupStudentId).trim(),
                                                            null,
                                                            {
                                                                academicYear:
                                                                    continuingYear ||
                                                                    (matchedStudent.academic_year ? String(matchedStudent.academic_year) : undefined),
                                                                semester: continuingSemester || undefined,
                                                                search: subjectSearch,
                                                                page: subjectsPage + 1,
                                                                perPage: 50,
                                                                append: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    {subjectsLoadingMore ? (
                                                        <>
                                                            <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" /> Loading&hellip;
                                                        </>
                                                    ) : (
                                                        "Load more subjects"
                                                    )}
                                                </Button>
                                            )}
                                        </div>
                                    )}

                                    {/* Selection summary */}
                                    <div className="bg-muted/40 flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3 text-sm">
                                        <div className="text-muted-foreground">
                                            <strong className="text-foreground">{continuingTotals.subjectsCount}</strong> subject
                                            {continuingTotals.subjectsCount === 1 ? "" : "s"} •{" "}
                                            <strong className="text-foreground">{continuingTotals.totalUnits}</strong> unit
                                            {continuingTotals.totalUnits === 1 ? "" : "s"}
                                        </div>
                                        <div className="text-right">
                                            <div className="text-muted-foreground text-[11px]">Estimated tuition subtotal</div>
                                            <div className="text-foreground font-mono font-semibold">{formatPhp(continuingTotals.totalTuition)}</div>
                                        </div>
                                    </div>

                                    <div className="flex flex-col gap-3 sm:flex-row">
                                        <Button variant="outline" onClick={() => setContinuingStep(0)} className="sm:flex-1">
                                            Back
                                        </Button>
                                        <Button
                                            onClick={() => {
                                                if (selectedSubjects.length === 0) {
                                                    toast.error("Please pick at least one subject.");
                                                    return;
                                                }
                                                setContinuingStep(2);
                                            }}
                                            size="lg"
                                            className="gap-2 sm:flex-[2]"
                                        >
                                            Review tuition <ChevronRight className="h-4 w-4" />
                                        </Button>
                                    </div>
                                </CardContent>
                            </Card>
                        )}

                        {/* === Step 2: Review + tuition breakdown === */}
                        {continuingStep === 2 && (
                            <Card className="border-2 shadow-sm">
                                <CardContent className="space-y-5 p-6 sm:p-8">
                                    <div>
                                        <h3 className="text-foreground text-lg font-semibold">Review &amp; submit</h3>
                                        <p className="text-muted-foreground mt-1 text-sm">
                                            Here&apos;s your estimated tuition for this term. The registrar will finalize sections and payment
                                            details.
                                        </p>
                                    </div>

                                    {/* Selected subjects list */}
                                    <div className="overflow-hidden rounded-lg border">
                                        <div className="bg-muted/50 text-muted-foreground border-b px-3 py-2 text-xs font-semibold tracking-wider uppercase">
                                            Selected subjects ({continuingTotals.subjectsCount})
                                        </div>
                                        <div className="divide-y">
                                            {selectedSubjects.map((s) => (
                                                <div
                                                    key={s.subject_id}
                                                    className="flex flex-col gap-1 p-3 text-sm sm:flex-row sm:items-center sm:justify-between"
                                                >
                                                    <div className="min-w-0">
                                                        <p className="text-foreground truncate font-medium">
                                                            <span className="font-mono text-xs">{s.code}</span> &middot; {s.title}
                                                            {s.is_modular && (
                                                                <Badge variant="outline" className="ml-2 h-5 px-1.5 text-[10px]">
                                                                    Modular
                                                                </Badge>
                                                            )}
                                                        </p>
                                                        <p className="text-muted-foreground text-xs">
                                                            {s.lecture_units} lec + {s.laboratory_units} lab unit(s)
                                                        </p>
                                                    </div>
                                                    <div className="text-right font-mono text-xs whitespace-nowrap">
                                                        {formatPhp(s.lecture_fee + s.laboratory_fee + (s.is_modular ? s.modular_fee : 0))}
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    </div>

                                    {/* Estimated tuition breakdown */}
                                    <div className="bg-muted/30 space-y-2 rounded-lg border p-4 text-sm">
                                        <div className="text-muted-foreground mb-2 flex items-center gap-1.5 text-xs font-semibold tracking-wider uppercase">
                                            <Sparkles className="h-3.5 w-3.5" /> Estimated tuition breakdown
                                        </div>
                                        <div className="flex justify-between">
                                            <span className="text-muted-foreground">Lecture fees</span>
                                            <span className="font-mono">{formatPhp(continuingTotals.totalLectures)}</span>
                                        </div>
                                        <div className="flex justify-between">
                                            <span className="text-muted-foreground">Laboratory fees</span>
                                            <span className="font-mono">{formatPhp(continuingTotals.totalLaboratory)}</span>
                                        </div>
                                        {continuingTotals.modularCount > 0 && (
                                            <div className="flex justify-between">
                                                <span className="text-muted-foreground">
                                                    Modular ({continuingTotals.modularCount} × {formatPhp(continuingTotals.modularFeePerSubject)})
                                                </span>
                                                <span className="font-mono">{formatPhp(continuingTotals.totalModularFee)}</span>
                                            </div>
                                        )}
                                        <Separator className="my-1" />
                                        <div className="flex justify-between font-medium">
                                            <span>Estimated tuition subtotal</span>
                                            <span className="font-mono">{formatPhp(continuingTotals.totalTuition)}</span>
                                        </div>
                                        <div className="flex justify-between">
                                            <span className="text-muted-foreground">Miscellaneous fees</span>
                                            <span className="font-mono">
                                                {continuingTotals.miscellaneous !== null
                                                    ? formatPhp(continuingTotals.miscellaneous)
                                                    : "Not configured"}
                                            </span>
                                        </div>
                                        <Separator className="my-1" />
                                        <div className="text-foreground flex items-center justify-between pt-1 text-base font-bold">
                                            <span>{continuingTotals.overallTotal !== null ? "Estimated total" : "Estimated tuition subtotal"}</span>
                                            <span className="font-mono">
                                                {formatPhp(continuingTotals.overallTotal ?? continuingTotals.totalTuition)}
                                            </span>
                                        </div>
                                        <p className="text-muted-foreground mt-2 text-xs">
                                            {billingPolicy?.estimate_notice ?? DEFAULT_CONTINUING_BILLING.estimate_notice}
                                        </p>
                                    </div>

                                    <div className="bg-muted/20 flex items-start justify-between gap-3 rounded-lg border p-3 text-sm">
                                        <div className="flex items-start gap-2.5">
                                            <ShieldCheck className="text-primary mt-0.5 h-4 w-4 shrink-0" />
                                            <div>
                                                <p className="text-foreground font-medium">Privacy consent recorded</p>
                                                <p className="text-muted-foreground mt-0.5 text-xs">
                                                    Notice: {privacyVersion ? `v${privacyVersion}` : "Unconfigured"} &middot; Marketing communications:{" "}
                                                    {data.marketing_consent ? "Accepted" : "Not accepted"}
                                                </p>
                                            </div>
                                        </div>
                                        <Button variant="ghost" size="sm" onClick={() => setPrivacyGateCompleted(false)}>
                                            Review
                                        </Button>
                                    </div>

                                    <div className="flex flex-col gap-3 sm:flex-row">
                                        <Button variant="outline" onClick={() => setContinuingStep(1)} className="sm:flex-1">
                                            Back
                                        </Button>
                                        <Button
                                            onClick={handleSubmitContinuing}
                                            disabled={continuingSubmitting}
                                            size="lg"
                                            className="gap-2 sm:flex-[2]"
                                        >
                                            {continuingSubmitting ? (
                                                <>
                                                    <Loader2 className="h-4 w-4 animate-spin" /> Submitting&hellip;
                                                </>
                                            ) : (
                                                <>
                                                    Submit re-enrollment <ArrowRight className="h-4 w-4" />
                                                </>
                                            )}
                                        </Button>
                                    </div>
                                </CardContent>
                            </Card>
                        )}
                    </motion.div>
                )}
            </main>
        </>
    );

    return (
        <div className="bg-background relative flex min-h-screen flex-col">
            <Head title="Enrollment Registration" />

            {/* Decorative background — themed via shadcn tokens */}
            <div aria-hidden className="pointer-events-none absolute inset-0 -z-10 overflow-hidden">
                <div className="bg-primary/10 absolute -top-24 -left-24 h-72 w-72 rounded-full blur-3xl sm:h-96 sm:w-96" />
                <div className="bg-primary/5 absolute top-1/3 -right-32 h-80 w-80 rounded-full blur-3xl sm:h-[28rem] sm:w-[28rem]" />
                <div
                    className="absolute inset-0 opacity-[0.03] dark:opacity-[0.05]"
                    style={{
                        backgroundImage: "radial-gradient(circle at 1px 1px, currentColor 1px, transparent 0)",
                        backgroundSize: "24px 24px",
                    }}
                />
            </div>

            {/* Success Screen - Full-screen overlay, scrollable on mobile, centered on desktop */}
            <AnimatePresence>
                {showSuccess && successData && (
                    <motion.div
                        initial={{ opacity: 0 }}
                        animate={{ opacity: 1 }}
                        exit={{ opacity: 0 }}
                        className="bg-background/90 fixed inset-0 z-50 overflow-y-auto backdrop-blur-sm"
                    >
                        <div className="flex min-h-full items-start justify-center p-3 sm:items-center sm:p-6">
                            <motion.div initial={{ scale: 0.95, y: 20 }} animate={{ scale: 1, y: 0 }} className="w-full max-w-2xl">
                                <Card className="border-primary/20 overflow-hidden border-2 shadow-2xl">
                                    {/* Header */}
                                    <div className="from-primary/10 via-primary/5 to-background bg-gradient-to-br p-6 text-center sm:p-8">
                                        <motion.div
                                            initial={{ scale: 0 }}
                                            animate={{ scale: 1 }}
                                            transition={{ delay: 0.2, type: "spring", stiffness: 200 }}
                                            className="bg-primary/10 mx-auto mb-3 flex h-16 w-16 items-center justify-center rounded-full shadow-inner sm:h-20 sm:w-20"
                                        >
                                            <CheckCircle2 className="text-primary h-8 w-8 sm:h-10 sm:w-10" />
                                        </motion.div>
                                        <motion.div initial={{ opacity: 0, y: 10 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: 0.3 }}>
                                            <h2 className="text-foreground text-xl font-bold sm:text-2xl">
                                                {successData.continuing ? "Re-enrollment Submitted!" : "Registration Submitted!"}
                                            </h2>
                                            <p className="text-muted-foreground mt-1.5 text-sm">
                                                {successData.continuing
                                                    ? "Your re-enrollment request is on file. The registrar will review your subjects and finalize your assessment."
                                                    : "Your application is on file. The registrar will reach out for confirmation and document verification."}
                                            </p>
                                            {(successData.schoolYear || successData.semesterLabel) && (
                                                <div className="mt-3 flex flex-wrap justify-center gap-1.5">
                                                    {successData.schoolYear && (
                                                        <Badge variant="secondary" className="gap-1">
                                                            <Calendar className="h-3 w-3" />
                                                            SY {successData.schoolYear}
                                                        </Badge>
                                                    )}
                                                    {successData.semesterLabel && <Badge variant="secondary">{successData.semesterLabel}</Badge>}
                                                    {successData.yearLevelLabel && <Badge variant="outline">{successData.yearLevelLabel}</Badge>}
                                                </div>
                                            )}
                                        </motion.div>
                                    </div>

                                    <CardContent className="space-y-5 p-4 sm:p-6">
                                        {/* Student + Program card */}
                                        <div className="bg-muted/30 divide-y rounded-lg border">
                                            <div className="flex flex-col gap-1 p-3 sm:flex-row sm:items-center sm:justify-between sm:p-4">
                                                <span className="text-muted-foreground text-xs font-medium tracking-wider uppercase">
                                                    {successData.continuing ? "Student" : "Applicant"}
                                                </span>
                                                <span className="text-foreground font-semibold sm:text-right">{successData.name}</span>
                                            </div>
                                            <div className="flex flex-col gap-1.5 p-3 sm:flex-row sm:items-center sm:justify-between sm:p-4">
                                                <span className="text-muted-foreground text-xs font-medium tracking-wider uppercase">
                                                    {successData.continuing ? "Student ID" : "Applicant ID"}
                                                </span>
                                                <div className="flex items-center gap-2 sm:justify-end">
                                                    <Badge variant="secondary" className="font-mono text-sm sm:text-base">
                                                        {successData.studentId}
                                                    </Badge>
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        className="h-7 w-7 sm:h-8 sm:w-8"
                                                        onClick={() => copyToClipboard(successData.studentId)}
                                                    >
                                                        <Copy className="h-3.5 w-3.5 sm:h-4 sm:w-4" />
                                                    </Button>
                                                </div>
                                            </div>
                                            <div className="flex flex-col gap-1 p-3 sm:flex-row sm:items-center sm:justify-between sm:p-4">
                                                <span className="text-muted-foreground text-xs font-medium tracking-wider uppercase">Program</span>
                                                <span className="text-foreground font-medium sm:text-right">
                                                    {successData.course}
                                                    {successData.courseCode && (
                                                        <span className="text-muted-foreground ml-1 font-normal">({successData.courseCode})</span>
                                                    )}
                                                </span>
                                            </div>
                                        </div>

                                        {/* Subjects list (continuing students only) */}
                                        {successData.continuing && successData.subjects && successData.subjects.length > 0 && (
                                            <div className="overflow-hidden rounded-lg border">
                                                <div className="bg-muted/50 text-muted-foreground flex items-center justify-between border-b px-3 py-2 text-xs font-semibold tracking-wider uppercase sm:px-4">
                                                    <span className="flex items-center gap-1.5">
                                                        <BookOpen className="h-3.5 w-3.5" /> Enrolled subjects
                                                    </span>
                                                    <span>
                                                        {successData.subjects.length} subj • {successData.totalUnits ?? 0} unit
                                                        {(successData.totalUnits ?? 0) === 1 ? "" : "s"}
                                                    </span>
                                                </div>
                                                <div className="max-h-56 divide-y overflow-y-auto sm:max-h-72">
                                                    {successData.subjects.map((s, idx) => (
                                                        <div
                                                            key={`${s.code}-${idx}`}
                                                            className="flex flex-col gap-1 px-3 py-2.5 text-sm sm:flex-row sm:items-center sm:justify-between sm:px-4"
                                                        >
                                                            <div className="min-w-0">
                                                                <p className="text-foreground truncate font-medium">
                                                                    <span className="font-mono text-xs">{s.code}</span>
                                                                    <span className="text-muted-foreground"> · </span>
                                                                    {s.title}
                                                                    {s.is_modular && (
                                                                        <Badge variant="outline" className="ml-2 h-5 px-1.5 text-[10px]">
                                                                            Modular
                                                                        </Badge>
                                                                    )}
                                                                </p>
                                                                <p className="text-muted-foreground text-xs">
                                                                    {s.lecture_units} lec + {s.laboratory_units} lab unit(s)
                                                                </p>
                                                            </div>
                                                            <div className="text-right font-mono text-xs whitespace-nowrap sm:text-sm">
                                                                {formatPhp(s.lecture_fee + s.laboratory_fee + (s.is_modular ? (s.modular_fee ?? 0) : 0))}
                                                            </div>
                                                        </div>
                                                    ))}
                                                </div>
                                            </div>
                                        )}

                                        {/* Tuition breakdown (continuing students) */}
                                        {successData.continuing && successData.tuition && (
                                            <div className="bg-primary/5 space-y-2 rounded-lg border p-3 text-sm sm:p-4">
                                                <div className="text-muted-foreground mb-1 flex items-center gap-1.5 text-xs font-semibold tracking-wider uppercase">
                                                    <Sparkles className="h-3.5 w-3.5" /> Estimated tuition breakdown
                                                </div>
                                                <div className="grid grid-cols-1 gap-1.5 sm:grid-cols-2 sm:gap-x-6">
                                                    <div className="flex justify-between">
                                                        <span className="text-muted-foreground">Lecture fees</span>
                                                        <span className="font-mono">{formatPhp(successData.tuition.total_lectures)}</span>
                                                    </div>
                                                    <div className="flex justify-between">
                                                        <span className="text-muted-foreground">Laboratory fees</span>
                                                        <span className="font-mono">{formatPhp(successData.tuition.total_laboratory)}</span>
                                                    </div>
                                                    {(successData.tuition.modular_count ?? 0) > 0 && (
                                                        <div className="flex justify-between">
                                                            <span className="text-muted-foreground">
                                                                Modular ({successData.tuition.modular_count} ×{" "}
                                                                {formatPhp(successData.tuition.modular_fee_per_subject ?? 0)})
                                                            </span>
                                                            <span className="font-mono">
                                                                {formatPhp(successData.tuition.total_modular ?? 0)}
                                                            </span>
                                                        </div>
                                                    )}
                                                    <div className="flex justify-between">
                                                        <span className="text-muted-foreground">Estimated tuition subtotal</span>
                                                        <span className="font-mono">{formatPhp(successData.tuition.total_tuition)}</span>
                                                    </div>
                                                    <div className="flex justify-between">
                                                        <span className="text-muted-foreground">Miscellaneous</span>
                                                        <span className="font-mono">{formatPhp(successData.tuition.miscellaneous)}</span>
                                                    </div>
                                                </div>
                                                <Separator className="my-1" />
                                                <div className="text-foreground flex items-center justify-between pt-1 text-base font-bold">
                                                    <span>Estimated total</span>
                                                    <span className="font-mono">{formatPhp(successData.tuition.overall)}</span>
                                                </div>
                                                <p className="text-muted-foreground text-xs">
                                                    Any discounts, downpayment, or additional fees will be applied by the registrar during final
                                                    assessment.
                                                </p>
                                            </div>
                                        )}

                                        {/* Next steps */}
                                        <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 sm:p-4 dark:border-amber-900 dark:bg-amber-950/20">
                                            <h4 className="flex items-center gap-2 font-semibold text-amber-800 dark:text-amber-200">
                                                <Sparkles className="h-4 w-4" /> What&apos;s next?
                                            </h4>
                                            <ul className="mt-2 ml-5 list-disc space-y-1 text-sm text-amber-700 dark:text-amber-300">
                                                <li>
                                                    Save your <strong>{successData.continuing ? "Student ID" : "Applicant ID"}</strong> for reference.
                                                </li>
                                                {successData.continuing ? (
                                                    <>
                                                        <li>Watch your email for the finalized assessment slip.</li>
                                                        <li>Settle any downpayment with the cashier to complete enrollment.</li>
                                                    </>
                                                ) : (
                                                    <>
                                                        <li>Wait for confirmation from the registrar.</li>
                                                        <li>Prepare required documents for verification.</li>
                                                    </>
                                                )}
                                            </ul>
                                        </div>

                                        {/* Actions */}
                                        <div className="flex flex-col gap-2 pt-2 sm:flex-row-reverse">
                                            <Button size="lg" onClick={handleStartNewRegistration} className="sm:flex-1">
                                                {successData.continuing ? "Enroll another student" : "Submit another registration"}
                                            </Button>
                                            <Button variant="outline" size="lg" render={<a href="/" />} nativeButton={false} className="sm:flex-1">
                                                Back to homepage
                                            </Button>
                                        </div>
                                    </CardContent>
                                </Card>
                            </motion.div>
                        </div>
                    </motion.div>
                )}
            </AnimatePresence>

            {!privacyGateCompleted ? (
                privacyView
            ) : mode !== "new" ? (
                identifyView
            ) : (
                <>
                    {/* Main Header - Sticky */}
                    <header className="bg-background/80 supports-[backdrop-filter]:bg-background/60 sticky top-0 z-40 w-full border-b backdrop-blur-md">
                        <div className="container mx-auto flex h-16 max-w-5xl items-center justify-between px-4">
                            <div className="flex items-center gap-3">
                                <div className="bg-primary text-primary-foreground flex h-9 w-9 items-center justify-center rounded-lg shadow-sm">
                                    <GraduationCap className="h-5 w-5" />
                                </div>
                                <div>
                                    <h1 className="text-sm leading-none font-bold sm:text-base">{orgShortName} Enrollment</h1>
                                    <p className="text-muted-foreground mt-0.5 text-[10px] sm:text-xs">Online Registration</p>
                                </div>
                            </div>

                            {/* Desktop Steps */}
                            <div className="hidden items-center gap-2 md:flex">
                                {steps.map((step, index) => (
                                    <div key={step.id} className="flex items-center">
                                        <div
                                            className={cn(
                                                "flex h-8 w-8 items-center justify-center rounded-full border-2 text-xs font-bold transition-colors",
                                                currentStep === index
                                                    ? "border-primary bg-primary text-primary-foreground"
                                                    : currentStep > index
                                                      ? "border-primary bg-primary text-primary-foreground"
                                                      : "border-muted-foreground/30 text-muted-foreground",
                                            )}
                                        >
                                            {currentStep > index ? <Check className="h-4 w-4" /> : index + 1}
                                        </div>
                                        {index < steps.length - 1 && (
                                            <div className={cn("mx-2 h-0.5 w-8", currentStep > index ? "bg-primary" : "bg-muted-foreground/30")} />
                                        )}
                                    </div>
                                ))}
                            </div>

                            {/* Mobile Step Indicator */}
                            <div className="flex flex-col items-end md:hidden">
                                <span className="text-muted-foreground text-xs font-medium">
                                    Step {currentStep + 1} of {steps.length}
                                </span>
                                <div className="bg-muted mt-1 h-1.5 w-24 overflow-hidden rounded-full">
                                    <motion.div
                                        className="bg-primary h-full"
                                        initial={{ width: 0 }}
                                        animate={{ width: `${((currentStep + 1) / steps.length) * 100}%` }}
                                    />
                                </div>
                            </div>
                        </div>
                    </header>

                    {/* Content Area */}
                    <main className="container mx-auto max-w-3xl flex-1 p-4 pb-32 sm:p-6 lg:p-8">
                        {/* Mobile Step Title */}
                        <div className="mb-6 md:hidden">
                            <h2 className="text-2xl font-bold">{steps[currentStep].label}</h2>
                            <p className="text-muted-foreground mt-1 text-sm">{steps[currentStep].description}</p>
                        </div>

                        <AnimatePresence mode="wait" custom={direction}>
                            <motion.div
                                key={currentStep}
                                custom={direction}
                                variants={variants}
                                initial="enter"
                                animate="center"
                                exit="exit"
                                transition={{ type: "spring", stiffness: 300, damping: 30 }}
                                className="space-y-6"
                            >
                                {/* Desktop Title (Hidden on mobile to avoid duplication) */}
                                <div className="mb-8 hidden space-y-2 md:block">
                                    <h2 className="text-3xl font-bold tracking-tight">{steps[currentStep].label}</h2>
                                    <p className="text-muted-foreground text-lg">
                                        {currentStep === 0 && "Browse and choose the program that fits your goals."}
                                        {currentStep === 1 && "Fill in your personal information accurately."}
                                        {currentStep === 2 && "Provide contact details for emergencies."}
                                        {currentStep === 3 && "Check the documents you have ready to upload."}
                                        {currentStep === 4 && "Review all information before submitting."}
                                    </p>
                                    <Separator className="mt-6" />
                                </div>

                                {/* Step 1: Program Selection — High-Focus Progressive UI */}
                                {currentStep === 0 && (
                                    <div className="flex flex-col gap-6 sm:gap-8">
                                        {/* ── 1. Enrollment Type (Segmented Control) ── */}
                                        <div className="space-y-3">
                                            <div className="flex items-center justify-between">
                                                <Label className="text-base font-bold sm:text-lg">1. Choose Enrollment Path</Label>
                                            </div>
                                            <div className="bg-muted/50 dark:bg-muted/20 grid grid-cols-2 gap-1.5 rounded-xl p-1.5">
                                                <button
                                                    type="button"
                                                    disabled={!college_enrollment_enabled}
                                                    onClick={() => {
                                                        setData("student_type", "college");
                                                        setProgramSearch("");
                                                        setData("course_id", "");
                                                    }}
                                                    className={cn(
                                                        "flex items-center justify-center gap-2.5 rounded-lg py-3 text-sm font-semibold transition-all",
                                                        data.student_type === "college"
                                                            ? "bg-background text-foreground ring-border/50 shadow-sm ring-1"
                                                            : "text-muted-foreground hover:bg-background/50 hover:text-foreground",
                                                        !college_enrollment_enabled && "cursor-not-allowed opacity-50",
                                                    )}
                                                >
                                                    <BookOpen className="h-4 w-4" />
                                                    College Degree
                                                </button>
                                                <button
                                                    type="button"
                                                    disabled={!tesda_enrollment_enabled}
                                                    onClick={() => {
                                                        setData("student_type", "tesda");
                                                        setProgramSearch("");
                                                        setData("course_id", "");
                                                    }}
                                                    className={cn(
                                                        "flex items-center justify-center gap-2.5 rounded-lg py-3 text-sm font-semibold transition-all",
                                                        data.student_type === "tesda"
                                                            ? "bg-background text-foreground ring-border/50 shadow-sm ring-1"
                                                            : "text-muted-foreground hover:bg-background/50 hover:text-foreground",
                                                        !tesda_enrollment_enabled && "cursor-not-allowed opacity-50",
                                                    )}
                                                >
                                                    <Sparkles className="h-4 w-4" />
                                                    TESDA Training
                                                </button>
                                            </div>
                                        </div>

                                        {/* ── 2. Filters & Search ── */}
                                        <div className="space-y-4">
                                            <Label className="text-base font-bold sm:text-lg">2. Find Your Program</Label>

                                            {/* Department Pills */}
                                            {data.student_type === "college" && availableDepartments.length > 1 && (
                                                <div className="-mx-2 flex scrollbar-none gap-2 overflow-x-auto px-2 pb-1 sm:mx-0 sm:flex-wrap sm:px-0">
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setDepartmentFilter("");
                                                            setData("course_id", "");
                                                        }}
                                                        className={cn(
                                                            "inline-flex shrink-0 items-center rounded-full px-4 py-1.5 text-xs font-semibold transition-all active:scale-95",
                                                            departmentFilter.trim() === ""
                                                                ? "bg-primary text-primary-foreground shadow-sm"
                                                                : "bg-muted text-muted-foreground hover:bg-muted/80 hover:text-foreground",
                                                        )}
                                                    >
                                                        All Departments
                                                    </button>
                                                    {availableDepartments.map((dept) => (
                                                        <button
                                                            key={dept.code}
                                                            type="button"
                                                            onClick={() => {
                                                                setDepartmentFilter(dept.code);
                                                                setData("course_id", "");
                                                            }}
                                                            className={cn(
                                                                "inline-flex shrink-0 items-center rounded-full px-4 py-1.5 text-xs font-semibold transition-all active:scale-95",
                                                                departmentFilter.trim().toUpperCase() === dept.code.trim().toUpperCase()
                                                                    ? "bg-primary text-primary-foreground shadow-sm"
                                                                    : "bg-muted text-muted-foreground hover:bg-muted/80 hover:text-foreground",
                                                            )}
                                                        >
                                                            {dept.label}
                                                        </button>
                                                    ))}
                                                </div>
                                            )}

                                            {/* Global Search Bar */}
                                            <div className="relative">
                                                <Search className="text-muted-foreground/70 absolute top-1/2 left-4 h-5 w-5 -translate-y-1/2" />
                                                <Input
                                                    value={programSearch}
                                                    onChange={(e) => setProgramSearch(e.target.value)}
                                                    placeholder="Fast search (e.g., BSIT, Culinary, Tourism)..."
                                                    className="bg-card border-border/50 focus-visible:ring-primary/30 h-12 rounded-xl pl-12 text-base shadow-sm"
                                                />
                                                {programSearch && (
                                                    <button
                                                        type="button"
                                                        onClick={() => setProgramSearch("")}
                                                        className="text-muted-foreground hover:text-foreground absolute top-1/2 right-4 -translate-y-1/2 rounded-full p-1 transition-all active:scale-90"
                                                    >
                                                        <Eraser className="h-5 w-5" />
                                                    </button>
                                                )}
                                            </div>
                                        </div>

                                        {/* ── 3. Expandable Course List ── */}
                                        <div className="space-y-3">
                                            <div className="flex items-center justify-between pb-1">
                                                <span className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                                                    {filteredCoursesForGrid.length} {filteredCoursesForGrid.length === 1 ? "Program" : "Programs"}{" "}
                                                    Available
                                                </span>
                                            </div>

                                            {filteredCoursesForGrid.length === 0 ? (
                                                <div className="flex flex-col items-center rounded-2xl border-2 border-dashed py-16">
                                                    <div className="bg-muted mb-3 flex h-14 w-14 items-center justify-center rounded-full">
                                                        <Search className="text-muted-foreground h-6 w-6" />
                                                    </div>
                                                    <p className="text-foreground font-semibold">No programs matched your search</p>
                                                    <p className="text-muted-foreground mt-1 text-sm">Try clearing your filters or search term.</p>
                                                    {(programSearch || (availableDepartments.length > 1 && departmentFilter.trim() !== "")) && (
                                                        <Button
                                                            variant="outline"
                                                            className="mt-4"
                                                            onClick={() => {
                                                                setProgramSearch("");
                                                                setDepartmentFilter("");
                                                            }}
                                                        >
                                                            Clear All Filters
                                                        </Button>
                                                    )}
                                                </div>
                                            ) : (
                                                <div className="space-y-2.5">
                                                    {filteredCoursesForGrid.map((course) => {
                                                        const isSelected = String(course.id) === data.course_id;
                                                        return (
                                                            <div
                                                                key={course.id}
                                                                className={cn(
                                                                    "group overflow-hidden rounded-xl border transition-all duration-300",
                                                                    isSelected
                                                                        ? "border-primary bg-primary/[0.02] ring-primary/20 shadow-md ring-1"
                                                                        : "border-border/50 bg-card hover:border-primary/40 cursor-pointer",
                                                                )}
                                                            >
                                                                {/* Compact Header Row */}
                                                                <div
                                                                    className="flex items-center gap-3 p-4 sm:px-5"
                                                                    onClick={() => setData("course_id", String(course.id))}
                                                                >
                                                                    <div
                                                                        className={cn(
                                                                            "flex h-5 w-5 shrink-0 items-center justify-center rounded-full border transition-all duration-300",
                                                                            isSelected
                                                                                ? "border-primary bg-primary scale-110"
                                                                                : "border-muted-foreground/30 group-hover:border-primary/50",
                                                                        )}
                                                                    >
                                                                        {isSelected && <Check className="text-primary-foreground h-3.5 w-3.5" />}
                                                                    </div>
                                                                    <div className="flex min-w-0 flex-1 flex-col gap-1 sm:flex-row sm:items-center sm:gap-4">
                                                                        <span
                                                                            className={cn(
                                                                                "shrink-0 font-mono text-xs font-bold sm:w-20",
                                                                                isSelected
                                                                                    ? "text-primary"
                                                                                    : "text-muted-foreground group-hover:text-primary/80",
                                                                            )}
                                                                        >
                                                                            {course.code}
                                                                        </span>
                                                                        <h4
                                                                            className={cn(
                                                                                "truncate text-sm font-semibold transition-colors",
                                                                                isSelected
                                                                                    ? "text-primary"
                                                                                    : "text-foreground group-hover:text-primary/90",
                                                                            )}
                                                                        >
                                                                            {course.title}
                                                                        </h4>
                                                                        {course.curriculum_kind === "tesda_qualification" && (
                                                                            <Badge
                                                                                variant="outline"
                                                                                className="w-fit shrink-0 border-amber-500/30 bg-amber-500/5 text-[10px] text-amber-700 dark:text-amber-300"
                                                                            >
                                                                                {course.tesda_program_type === "diploma"
                                                                                    ? "Institutional Diploma"
                                                                                    : "National Certificate"}
                                                                            </Badge>
                                                                        )}
                                                                    </div>
                                                                </div>

                                                                {/* Expanded Context Details (Only visible when selected) */}
                                                                <AnimatePresence>
                                                                    {isSelected && (
                                                                        <motion.div
                                                                            initial={{ height: 0, opacity: 0 }}
                                                                            animate={{ height: "auto", opacity: 1 }}
                                                                            exit={{ height: 0, opacity: 0 }}
                                                                            transition={{ duration: 0.2 }}
                                                                            className="border-primary/10 bg-primary/[0.04] dark:bg-primary/[0.08] border-t"
                                                                        >
                                                                            <div className="space-y-3 p-4 pb-5 pl-[48px] sm:px-5 sm:pl-[68px]">
                                                                                {/* Context Tags */}
                                                                                <div className="flex flex-wrap items-center gap-2">
                                                                                    <Badge className="bg-primary/10 text-primary hover:bg-primary/20 border-0 shadow-none">
                                                                                        {data.student_type === "college"
                                                                                            ? "4-Year Degree Program"
                                                                                            : "Tech-Voc Training"}
                                                                                    </Badge>
                                                                                    {course.curriculum_kind === "tesda_qualification" && (
                                                                                        <>
                                                                                            <Badge
                                                                                                variant="outline"
                                                                                                className="bg-background border-border/60"
                                                                                            >
                                                                                                {course.tesda_program_type === "diploma"
                                                                                                    ? "Institutional Diploma"
                                                                                                    : "National Certificate"}
                                                                                            </Badge>
                                                                                            <Badge
                                                                                                variant="outline"
                                                                                                className="bg-background border-border/60"
                                                                                            >
                                                                                                {course.qualification_level || "TESDA Qualification"}
                                                                                            </Badge>
                                                                                            {course.duration_hours && (
                                                                                                <Badge
                                                                                                    variant="outline"
                                                                                                    className="bg-background border-border/60"
                                                                                                >
                                                                                                    {course.duration_hours.toLocaleString()} total
                                                                                                    hours
                                                                                                </Badge>
                                                                                            )}
                                                                                            {course.tesda_program_type === "diploma" &&
                                                                                                course.internship_hours && (
                                                                                                    <Badge
                                                                                                        variant="outline"
                                                                                                        className="bg-background border-border/60"
                                                                                                    >
                                                                                                        {course.internship_hours.toLocaleString()} OJT
                                                                                                        hours
                                                                                                    </Badge>
                                                                                                )}
                                                                                        </>
                                                                                    )}
                                                                                    {course.department_name && (
                                                                                        <Badge
                                                                                            variant="outline"
                                                                                            className="bg-background text-muted-foreground border-border/60"
                                                                                        >
                                                                                            {course.department_name}
                                                                                        </Badge>
                                                                                    )}
                                                                                </div>

                                                                                {/* Description */}
                                                                                {course.description ? (
                                                                                    <p className="text-muted-foreground text-sm leading-relaxed">
                                                                                        {course.description}
                                                                                    </p>
                                                                                ) : (
                                                                                    <p className="text-muted-foreground text-sm italic">
                                                                                        No specific description available for this program.
                                                                                    </p>
                                                                                )}

                                                                                {course.tesda_program_type === "diploma" && (
                                                                                    <div className="text-muted-foreground space-y-1 text-sm">
                                                                                        {course.duration_years && (
                                                                                            <p>Typical duration: {course.duration_years} year(s)</p>
                                                                                        )}
                                                                                        {course.bundled_qualifications?.length ? (
                                                                                            <p>
                                                                                                Includes: {course.bundled_qualifications.join(", ")}
                                                                                            </p>
                                                                                        ) : null}
                                                                                        {course.advanced_topics && (
                                                                                            <p>Advanced topics: {course.advanced_topics}</p>
                                                                                        )}
                                                                                    </div>
                                                                                )}

                                                                                {/* Next Step Context Note */}
                                                                                <div className="mt-4 flex items-center gap-2 text-sm font-medium text-emerald-600 dark:text-emerald-400">
                                                                                    <CheckCircle2 className="h-4 w-4" />
                                                                                    Selection confirmed. You can proceed to the next step.
                                                                                </div>
                                                                            </div>
                                                                        </motion.div>
                                                                    )}
                                                                </AnimatePresence>
                                                            </div>
                                                        );
                                                    })}
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                )}

                                {currentStep === 1 && (
                                    <div className="space-y-5">
                                        <Card className="border shadow-sm">
                                            <CardContent className="space-y-4 p-4 sm:p-6">
                                                <div className="mb-1 flex items-center gap-2">
                                                    <User className="text-primary h-5 w-5" />
                                                    <h3 className="text-base font-semibold">Identity</h3>
                                                </div>
                                                <div className="grid gap-3 sm:grid-cols-2">
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">
                                                            First Name <span className="text-destructive">*</span>
                                                        </Label>
                                                        <Input
                                                            value={data.first_name}
                                                            onChange={(e) => setData("first_name", sanitizeNameInput(e.target.value))}
                                                            placeholder="e.g. Juan"
                                                        />
                                                        {errorsBag.first_name && <p className="text-destructive text-xs">{errorsBag.first_name}</p>}
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">
                                                            Last Name <span className="text-destructive">*</span>
                                                        </Label>
                                                        <Input
                                                            value={data.last_name}
                                                            onChange={(e) => setData("last_name", sanitizeNameInput(e.target.value))}
                                                            placeholder="e.g. Dela Cruz"
                                                        />
                                                        {errorsBag.last_name && <p className="text-destructive text-xs">{errorsBag.last_name}</p>}
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">
                                                            Middle Name <span className="text-destructive">*</span>
                                                        </Label>
                                                        <Input
                                                            value={data.middle_name}
                                                            onChange={(e) => setData("middle_name", sanitizeNameInput(e.target.value))}
                                                            placeholder="e.g. Santos"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">Suffix</Label>
                                                        <Input
                                                            value={data.suffix}
                                                            onChange={(e) => setData("suffix", sanitizeNameInput(e.target.value))}
                                                            placeholder="e.g. Jr."
                                                        />
                                                    </div>
                                                </div>
                                            </CardContent>
                                        </Card>

                                        <Card className="border shadow-sm">
                                            <CardContent className="space-y-4 p-4 sm:p-6">
                                                <div className="mb-1 flex items-center gap-2">
                                                    <FileText className="text-primary h-5 w-5" />
                                                    <h3 className="text-base font-semibold">Birth & Demographics</h3>
                                                </div>
                                                <div className="grid gap-3 sm:grid-cols-2">
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">
                                                            Birth Date <span className="text-destructive">*</span>
                                                        </Label>
                                                        <Input
                                                            type="date"
                                                            value={data.birth_date}
                                                            onChange={(e) => setData("birth_date", e.target.value)}
                                                            className="block w-full"
                                                        />
                                                    </div>
                                                    <ConfiguredStudentField name="birthplace" policy={configuration.fields.birthplace}>
                                                        <Input
                                                            id="birthplace"
                                                            value={data.personal_info.birthplace}
                                                            onChange={(e) =>
                                                                setData("personal_info", { ...data.personal_info, birthplace: e.target.value })
                                                            }
                                                            placeholder="City or place of birth"
                                                        />
                                                    </ConfiguredStudentField>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">
                                                            Gender <span className="text-destructive">*</span>
                                                        </Label>
                                                        <select
                                                            className="border-input bg-background ring-offset-background focus-visible:ring-ring flex h-10 w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none"
                                                            value={data.gender}
                                                            onChange={(e) => setData("gender", e.target.value)}
                                                        >
                                                            <option value="">Select Gender</option>
                                                            <option value="male">Male</option>
                                                            <option value="female">Female</option>
                                                            <option value="other">Other</option>
                                                            <option value="prefer_not_to_say">Prefer not to say</option>
                                                        </select>
                                                    </div>
                                                    <ConfiguredStudentField name="civil_status" policy={configuration.fields.civil_status}>
                                                        <select
                                                            className="border-input bg-background ring-offset-background focus-visible:ring-ring flex h-10 w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none"
                                                            value={data.civil_status}
                                                            onChange={(e) => setData("civil_status", e.target.value)}
                                                        >
                                                            <option value="">Select Status</option>
                                                            <option value="Single">Single</option>
                                                            <option value="Married">Married</option>
                                                            <option value="Widowed">Widowed</option>
                                                            <option value="Separated">Separated</option>
                                                        </select>
                                                    </ConfiguredStudentField>
                                                    <ConfiguredStudentField name="nationality" policy={configuration.fields.nationality}>
                                                        <Input
                                                            id="nationality"
                                                            value={data.nationality}
                                                            onChange={(e) => setData("nationality", sanitizeNameInput(e.target.value))}
                                                            placeholder="Nationality"
                                                        />
                                                    </ConfiguredStudentField>
                                                    <ConfiguredStudentField name="citizenship" policy={configuration.fields.citizenship}>
                                                        <Input
                                                            id="citizenship"
                                                            value={data.personal_info.citizenship}
                                                            onChange={(e) =>
                                                                setData("personal_info", { ...data.personal_info, citizenship: e.target.value })
                                                            }
                                                            placeholder="Citizenship"
                                                        />
                                                    </ConfiguredStudentField>
                                                    <ConfiguredStudentField name="religion" policy={configuration.fields.religion}>
                                                        <Input
                                                            id="religion"
                                                            value={data.religion}
                                                            onChange={(e) => setData("religion", e.target.value)}
                                                            placeholder="e.g. Roman Catholic"
                                                        />
                                                    </ConfiguredStudentField>
                                                    {configuration.philippine_reporting && (
                                                        <div className="space-y-1.5">
                                                            <Label className="text-sm">Ethnicity</Label>
                                                            <Input
                                                                value={data.ethnicity}
                                                                onChange={(e) => setData("ethnicity", e.target.value)}
                                                                placeholder="e.g. Tagalog, Cebuano"
                                                            />
                                                        </div>
                                                    )}
                                                </div>
                                            </CardContent>
                                        </Card>

                                        {configuration.philippine_reporting && (
                                            <>
                                                <Card className="border shadow-sm">
                                                    <CardContent className="space-y-4 p-4 sm:p-6">
                                                        <div className="mb-1 flex items-center gap-2">
                                                            <School className="text-primary h-5 w-5" />
                                                            <h3 className="text-base font-semibold">Origin</h3>
                                                        </div>
                                                        <div className="grid gap-3 sm:grid-cols-3">
                                                            <div className="space-y-1.5">
                                                                <Label className="text-sm">
                                                                    City <span className="text-destructive">*</span>
                                                                </Label>
                                                                <Input
                                                                    value={data.city_of_origin}
                                                                    onChange={(e) => setData("city_of_origin", e.target.value)}
                                                                    placeholder="City of origin"
                                                                />
                                                            </div>
                                                            <div className="space-y-1.5">
                                                                <Label className="text-sm">
                                                                    Province <span className="text-destructive">*</span>
                                                                </Label>
                                                                <Input
                                                                    value={data.province_of_origin}
                                                                    onChange={(e) => setData("province_of_origin", e.target.value)}
                                                                    placeholder="Province"
                                                                />
                                                            </div>
                                                            <div className="space-y-1.5">
                                                                <Label className="text-sm">
                                                                    Region <span className="text-destructive">*</span>
                                                                </Label>
                                                                <Input
                                                                    value={data.region_of_origin}
                                                                    onChange={(e) => setData("region_of_origin", e.target.value)}
                                                                    placeholder="Region"
                                                                />
                                                            </div>
                                                        </div>
                                                        <div className="space-y-3 rounded-lg border p-3">
                                                            <div className="flex items-center gap-2">
                                                                <Checkbox
                                                                    id="indigenous"
                                                                    checked={data.is_indigenous_person}
                                                                    onCheckedChange={(checked) => setData("is_indigenous_person", checked === true)}
                                                                />
                                                                <Label htmlFor="indigenous" className="cursor-pointer text-sm font-medium">
                                                                    I am an Indigenous Person (IP)
                                                                </Label>
                                                            </div>
                                                            {data.is_indigenous_person && (
                                                                <div className="space-y-1.5">
                                                                    <Label className="text-sm">Indigenous Group</Label>
                                                                    <Input
                                                                        value={data.indigenous_group}
                                                                        onChange={(e) => setData("indigenous_group", e.target.value)}
                                                                        placeholder="e.g. Manobo, Ifugao"
                                                                    />
                                                                </div>
                                                            )}
                                                        </div>
                                                    </CardContent>
                                                </Card>

                                                <Card className="border shadow-sm">
                                                    <CardContent className="space-y-4 p-4 sm:p-6">
                                                        <div className="mb-1 flex items-center gap-2">
                                                            <School className="text-primary h-5 w-5" />
                                                            <h3 className="text-base font-semibold">Special Equity Groups</h3>
                                                        </div>
                                                        <p className="text-muted-foreground text-sm">
                                                            Select any categories that apply to you. This helps the institution provide appropriate
                                                            support.
                                                        </p>
                                                        <div className="space-y-3">
                                                            <div className="space-y-3 rounded-lg border p-3">
                                                                <div className="flex items-center gap-2">
                                                                    <Checkbox
                                                                        id="pwd"
                                                                        checked={data.is_pwd}
                                                                        onCheckedChange={(checked) => {
                                                                            setData("is_pwd", checked === true);
                                                                            if (!checked) setData("pwd_type", "");
                                                                        }}
                                                                    />
                                                                    <Label htmlFor="pwd" className="cursor-pointer text-sm font-medium">
                                                                        Person with Disability (PWD)
                                                                    </Label>
                                                                </div>
                                                                {data.is_pwd && (
                                                                    <div className="space-y-1.5">
                                                                        <Label className="text-sm">Type of Disability</Label>
                                                                        <select
                                                                            value={data.pwd_type}
                                                                            onChange={(e) => setData("pwd_type", e.target.value)}
                                                                            className="border-input bg-background ring-offset-background focus-visible:ring-ring placeholder:text-muted-foreground flex h-9 w-full rounded-md border px-3 py-1 text-sm shadow-sm transition-colors file:border-0 file:bg-transparent file:text-sm file:font-medium focus-visible:ring-1 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                                                                        >
                                                                            <option value="">Select type...</option>
                                                                            <option value="Apparent Physical Disability">
                                                                                Apparent Physical Disability
                                                                            </option>
                                                                            <option value="Deaf/Hard of Hearing Disability">
                                                                                Deaf/Hard of Hearing Disability
                                                                            </option>
                                                                            <option value="Intellectual Disability">Intellectual Disability</option>
                                                                            <option value="Mental/Psychological Disability">
                                                                                Mental/Psychological Disability
                                                                            </option>
                                                                            <option value="Learning Disability">Learning Disability</option>
                                                                            <option value="Visual Disability">Visual Disability</option>
                                                                            <option value="Speech and Language Impairment">
                                                                                Speech and Language Impairment
                                                                            </option>
                                                                            <option value="Non-apparent Rare Disease">
                                                                                Non-apparent Rare Disease
                                                                            </option>
                                                                        </select>
                                                                    </div>
                                                                )}
                                                            </div>
                                                            <div className="grid gap-3 sm:grid-cols-2">
                                                                <div className="flex items-center gap-2 rounded-lg border p-3">
                                                                    <Checkbox
                                                                        id="solo_parent"
                                                                        checked={data.is_solo_parent}
                                                                        onCheckedChange={(checked) => setData("is_solo_parent", checked === true)}
                                                                    />
                                                                    <Label htmlFor="solo_parent" className="cursor-pointer text-sm font-medium">
                                                                        Solo Parent
                                                                    </Label>
                                                                </div>
                                                                <div className="flex items-center gap-2 rounded-lg border p-3">
                                                                    <Checkbox
                                                                        id="senior_citizen"
                                                                        checked={data.is_senior_citizen}
                                                                        onCheckedChange={(checked) => setData("is_senior_citizen", checked === true)}
                                                                    />
                                                                    <Label htmlFor="senior_citizen" className="cursor-pointer text-sm font-medium">
                                                                        Senior Citizen
                                                                    </Label>
                                                                </div>
                                                                <div className="flex items-center gap-2 rounded-lg border p-3">
                                                                    <Checkbox
                                                                        id="magna_carta"
                                                                        checked={data.is_magna_carta}
                                                                        onCheckedChange={(checked) => setData("is_magna_carta", checked === true)}
                                                                    />
                                                                    <Label htmlFor="magna_carta" className="cursor-pointer text-sm font-medium">
                                                                        Magna Carta of the Poor
                                                                    </Label>
                                                                </div>
                                                                <div className="flex items-center gap-2 rounded-lg border p-3">
                                                                    <Checkbox
                                                                        id="underprivileged"
                                                                        checked={data.is_underprivileged}
                                                                        onCheckedChange={(checked) => setData("is_underprivileged", checked === true)}
                                                                    />
                                                                    <Label htmlFor="underprivileged" className="cursor-pointer text-sm font-medium">
                                                                        Underprivileged / Homeless
                                                                    </Label>
                                                                </div>
                                                                <div className="flex items-center gap-2 rounded-lg border p-3 sm:col-span-2">
                                                                    <Checkbox
                                                                        id="first_generation"
                                                                        checked={data.is_first_generation}
                                                                        onCheckedChange={(checked) =>
                                                                            setData("is_first_generation", checked === true)
                                                                        }
                                                                    />
                                                                    <Label htmlFor="first_generation" className="cursor-pointer text-sm font-medium">
                                                                        First Generation Student (first in family to attend college)
                                                                    </Label>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </CardContent>
                                                </Card>

                                                <Card className="border shadow-sm">
                                                    <CardContent className="space-y-4 p-4 sm:p-6">
                                                        <div className="mb-1 flex items-center gap-2">
                                                            <School className="text-primary h-5 w-5" />
                                                            <h3 className="text-base font-semibold">Family Income</h3>
                                                        </div>
                                                        <p className="text-muted-foreground text-sm">
                                                            Set income basis first (monthly or annual), then choose one shared family range or
                                                            separate father and mother ranges.
                                                        </p>
                                                        <div className="grid gap-3 sm:grid-cols-2">
                                                            <div className="space-y-1.5">
                                                                <Label className="text-sm">Income Basis</Label>
                                                                <select
                                                                    value={data.income_bracket_mode}
                                                                    onChange={(e) => setData("income_bracket_mode", e.target.value)}
                                                                    className="border-input bg-background ring-offset-background focus-visible:ring-ring placeholder:text-muted-foreground flex h-9 w-full rounded-md border px-3 py-1 text-sm shadow-sm transition-colors file:border-0 file:bg-transparent file:text-sm file:font-medium focus-visible:ring-1 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                                                                >
                                                                    {income_modes.map((mode) => (
                                                                        <option key={mode.value} value={mode.value}>
                                                                            {mode.label}
                                                                        </option>
                                                                    ))}
                                                                </select>
                                                            </div>
                                                            <div className="flex items-center gap-2 rounded-lg border p-3">
                                                                <Checkbox
                                                                    id="same_parent_income"
                                                                    checked={data.use_same_parent_income}
                                                                    onCheckedChange={(checked) => setData("use_same_parent_income", checked === true)}
                                                                />
                                                                <Label htmlFor="same_parent_income" className="cursor-pointer text-sm font-medium">
                                                                    Father and mother have the same income bracket
                                                                </Label>
                                                            </div>
                                                        </div>

                                                        {data.use_same_parent_income ? (
                                                            <div className="space-y-1.5">
                                                                <Label className="text-sm">Family Income Bracket</Label>
                                                                <select
                                                                    value={data.family_income_bracket}
                                                                    onChange={(e) => setData("family_income_bracket", e.target.value)}
                                                                    className="border-input bg-background ring-offset-background focus-visible:ring-ring placeholder:text-muted-foreground flex h-9 w-full rounded-md border px-3 py-1 text-sm shadow-sm transition-colors file:border-0 file:bg-transparent file:text-sm file:font-medium focus-visible:ring-1 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                                                                >
                                                                    <option value="">Select income range...</option>
                                                                    {activeIncomeBrackets.map((bracket) => (
                                                                        <option key={bracket.value} value={bracket.value}>
                                                                            {bracket.label}
                                                                        </option>
                                                                    ))}
                                                                </select>
                                                            </div>
                                                        ) : (
                                                            <div className="grid gap-3 sm:grid-cols-2">
                                                                <div className="space-y-1.5">
                                                                    <Label className="text-sm">Father's Income Bracket</Label>
                                                                    <select
                                                                        value={data.father_income_bracket}
                                                                        onChange={(e) => setData("father_income_bracket", e.target.value)}
                                                                        className="border-input bg-background ring-offset-background focus-visible:ring-ring placeholder:text-muted-foreground flex h-9 w-full rounded-md border px-3 py-1 text-sm shadow-sm transition-colors file:border-0 file:bg-transparent file:text-sm file:font-medium focus-visible:ring-1 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                                                                    >
                                                                        <option value="">Select income range...</option>
                                                                        {activeIncomeBrackets.map((bracket) => (
                                                                            <option key={bracket.value} value={bracket.value}>
                                                                                {bracket.label}
                                                                            </option>
                                                                        ))}
                                                                    </select>
                                                                </div>
                                                                <div className="space-y-1.5">
                                                                    <Label className="text-sm">Mother's Income Bracket</Label>
                                                                    <select
                                                                        value={data.mother_income_bracket}
                                                                        onChange={(e) => setData("mother_income_bracket", e.target.value)}
                                                                        className="border-input bg-background ring-offset-background focus-visible:ring-ring placeholder:text-muted-foreground flex h-9 w-full rounded-md border px-3 py-1 text-sm shadow-sm transition-colors file:border-0 file:bg-transparent file:text-sm file:font-medium focus-visible:ring-1 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                                                                    >
                                                                        <option value="">Select income range...</option>
                                                                        {activeIncomeBrackets.map((bracket) => (
                                                                            <option key={bracket.value} value={bracket.value}>
                                                                                {bracket.label}
                                                                            </option>
                                                                        ))}
                                                                    </select>
                                                                </div>
                                                            </div>
                                                        )}
                                                    </CardContent>
                                                </Card>
                                            </>
                                        )}
                                        {(configuration.fields.weight.visible || configuration.fields.height.visible) && (
                                            <Card className="border shadow-sm">
                                                <CardContent className="space-y-4 p-4 sm:p-6">
                                                    <div className="mb-1 flex items-center gap-2">
                                                        <User className="text-primary h-5 w-5" />
                                                        <h3 className="text-base font-semibold">Physical Info</h3>
                                                    </div>
                                                    <div className="grid gap-3 sm:grid-cols-2">
                                                        <ConfiguredStudentField name="weight" policy={configuration.fields.weight}>
                                                            <Input
                                                                id="weight"
                                                                value={data.personal_info.weight}
                                                                onChange={(e) =>
                                                                    setData("personal_info", { ...data.personal_info, weight: e.target.value })
                                                                }
                                                                placeholder="e.g. 60"
                                                            />
                                                        </ConfiguredStudentField>
                                                        <ConfiguredStudentField name="height" policy={configuration.fields.height}>
                                                            <Input
                                                                id="height"
                                                                value={data.personal_info.height}
                                                                onChange={(e) =>
                                                                    setData("personal_info", { ...data.personal_info, height: e.target.value })
                                                                }
                                                                placeholder="e.g. 170"
                                                            />
                                                        </ConfiguredStudentField>
                                                    </div>
                                                </CardContent>
                                            </Card>
                                        )}

                                        <Card className="border shadow-sm">
                                            <CardContent className="space-y-4 p-4 sm:p-6">
                                                <div className="mb-1 flex items-center gap-2">
                                                    <School className="text-primary h-5 w-5" />
                                                    <h3 className="text-base font-semibold">Contact Info</h3>
                                                </div>
                                                <div className="grid gap-3 sm:grid-cols-2">
                                                    <ConfiguredStudentField name="email" policy={configuration.fields.email}>
                                                        <Input
                                                            id="email"
                                                            type="email"
                                                            value={data.email}
                                                            onChange={(e) => setData("email", e.target.value)}
                                                            placeholder="student@example.com"
                                                        />
                                                    </ConfiguredStudentField>
                                                    <ConfiguredStudentField name="phone" policy={configuration.fields.phone}>
                                                        <Input
                                                            id="phone"
                                                            value={data.phone}
                                                            onChange={(e) => setData("phone", e.target.value)}
                                                            placeholder="Phone number"
                                                            type="tel"
                                                        />
                                                    </ConfiguredStudentField>
                                                </div>
                                                <ConfiguredStudentField name="current_address" policy={configuration.fields.current_address}>
                                                    <Input
                                                        id="current_address"
                                                        value={data.personal_info.current_address}
                                                        onChange={(e) => {
                                                            setData("personal_info", { ...data.personal_info, current_address: e.target.value });
                                                            setData("address", e.target.value);
                                                        }}
                                                        placeholder="Current address"
                                                    />
                                                </ConfiguredStudentField>
                                                <div className="grid gap-3 sm:grid-cols-2">
                                                    <ConfiguredStudentField
                                                        name="permanent_address"
                                                        policy={configuration.fields.permanent_address}
                                                        className="sm:col-span-2"
                                                    >
                                                        <Input
                                                            id="permanent_address"
                                                            value={data.personal_info.permanent_address}
                                                            onChange={(e) =>
                                                                setData("personal_info", { ...data.personal_info, permanent_address: e.target.value })
                                                            }
                                                            placeholder="Permanent address"
                                                        />
                                                    </ConfiguredStudentField>
                                                </div>
                                            </CardContent>
                                        </Card>

                                        <Card className="border shadow-sm">
                                            <CardContent className="space-y-4 p-4 sm:p-6">
                                                <div className="mb-1 flex items-center gap-2">
                                                    <User className="text-primary h-5 w-5" />
                                                    <h3 className="text-base font-semibold">Social Media (optional)</h3>
                                                </div>
                                                <div className="grid gap-3 sm:grid-cols-2">
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">Facebook</Label>
                                                        <Input
                                                            value={data.contacts.facebook}
                                                            onChange={(e) => setData("contacts", { ...data.contacts, facebook: e.target.value })}
                                                            placeholder="facebook.com/username"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">Instagram</Label>
                                                        <Input
                                                            value={data.contacts.instagram}
                                                            onChange={(e) => setData("contacts", { ...data.contacts, instagram: e.target.value })}
                                                            placeholder="@username"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">Twitter / X</Label>
                                                        <Input
                                                            value={data.contacts.twitter}
                                                            onChange={(e) => setData("contacts", { ...data.contacts, twitter: e.target.value })}
                                                            placeholder="@username"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">LinkedIn</Label>
                                                        <Input
                                                            value={data.contacts.linkedin}
                                                            onChange={(e) => setData("contacts", { ...data.contacts, linkedin: e.target.value })}
                                                            placeholder="linkedin.com/in/username"
                                                        />
                                                    </div>
                                                </div>
                                            </CardContent>
                                        </Card>
                                    </div>
                                )}

                                {currentStep === 2 && (
                                    <div className="space-y-5">
                                        <Card className="border shadow-sm">
                                            <CardContent className="space-y-4 p-4 sm:p-6">
                                                <div className="mb-1 flex items-center gap-2">
                                                    <School className="text-primary h-5 w-5" />
                                                    <h3 className="text-base font-semibold">Emergency Contact</h3>
                                                </div>
                                                <div className="grid gap-3 sm:grid-cols-2">
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">
                                                            Contact Name <span className="text-destructive">*</span>
                                                        </Label>
                                                        <Input
                                                            value={data.contacts.emergency_contact_name}
                                                            onChange={(e) =>
                                                                setData("contacts", {
                                                                    ...data.contacts,
                                                                    emergency_contact_name: sanitizeNameInput(e.target.value),
                                                                })
                                                            }
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">
                                                            Phone Number <span className="text-destructive">*</span>
                                                        </Label>
                                                        <Input
                                                            value={data.contacts.emergency_contact_phone}
                                                            onChange={(e) =>
                                                                setData("contacts", {
                                                                    ...data.contacts,
                                                                    emergency_contact_phone: sanitizeNumberInput(e.target.value),
                                                                })
                                                            }
                                                            type="tel"
                                                            inputMode="numeric"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5 sm:col-span-2">
                                                        <Label className="text-sm">Relationship</Label>
                                                        <Input
                                                            value={data.contacts.emergency_contact_relationship}
                                                            onChange={(e) =>
                                                                setData("contacts", {
                                                                    ...data.contacts,
                                                                    emergency_contact_relationship: sanitizeNameInput(e.target.value),
                                                                })
                                                            }
                                                            placeholder="e.g. Mother, Father"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5 sm:col-span-2">
                                                        <Label className="text-sm">Personal Contact (if different from mobile)</Label>
                                                        <Input
                                                            value={data.contacts.personal_contact}
                                                            onChange={(e) =>
                                                                setData("contacts", {
                                                                    ...data.contacts,
                                                                    personal_contact: sanitizeNumberInput(e.target.value),
                                                                })
                                                            }
                                                            type="tel"
                                                            inputMode="numeric"
                                                            placeholder="Optional alternate number"
                                                        />
                                                    </div>
                                                </div>
                                            </CardContent>
                                        </Card>

                                        <Card className="border shadow-sm">
                                            <CardContent className="space-y-4 p-4 sm:p-6">
                                                <div className="mb-1 flex items-center gap-2">
                                                    <User className="text-primary h-5 w-5" />
                                                    <h3 className="text-base font-semibold">Father</h3>
                                                </div>
                                                <div className="grid gap-3 sm:grid-cols-2">
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">Name</Label>
                                                        <Input
                                                            value={data.parents.father_name}
                                                            onChange={(e) =>
                                                                setData("parents", {
                                                                    ...data.parents,
                                                                    father_name: sanitizeNameInput(e.target.value),
                                                                })
                                                            }
                                                            placeholder="Full name"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">Occupation</Label>
                                                        <Input
                                                            value={data.parents.father_occupation}
                                                            onChange={(e) =>
                                                                setData("parents", { ...data.parents, father_occupation: e.target.value })
                                                            }
                                                            placeholder="e.g. Engineer"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">
                                                            Contact Number <span className="text-destructive">*</span>
                                                        </Label>
                                                        <Input
                                                            value={data.parents.father_contact}
                                                            onChange={(e) =>
                                                                setData("parents", {
                                                                    ...data.parents,
                                                                    father_contact: sanitizeNumberInput(e.target.value),
                                                                })
                                                            }
                                                            type="tel"
                                                            inputMode="numeric"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">Email</Label>
                                                        <Input
                                                            type="email"
                                                            value={data.parents.father_email}
                                                            onChange={(e) => setData("parents", { ...data.parents, father_email: e.target.value })}
                                                            placeholder="father@example.com"
                                                        />
                                                    </div>
                                                </div>
                                            </CardContent>
                                        </Card>

                                        <Card className="border shadow-sm">
                                            <CardContent className="space-y-4 p-4 sm:p-6">
                                                <div className="mb-1 flex items-center gap-2">
                                                    <User className="text-primary h-5 w-5" />
                                                    <h3 className="text-base font-semibold">Mother</h3>
                                                </div>
                                                <div className="grid gap-3 sm:grid-cols-2">
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">Name</Label>
                                                        <Input
                                                            value={data.parents.mother_name}
                                                            onChange={(e) =>
                                                                setData("parents", {
                                                                    ...data.parents,
                                                                    mother_name: sanitizeNameInput(e.target.value),
                                                                })
                                                            }
                                                            placeholder="Full name"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">Occupation</Label>
                                                        <Input
                                                            value={data.parents.mother_occupation}
                                                            onChange={(e) =>
                                                                setData("parents", { ...data.parents, mother_occupation: e.target.value })
                                                            }
                                                            placeholder="e.g. Teacher"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">
                                                            Contact Number <span className="text-destructive">*</span>
                                                        </Label>
                                                        <Input
                                                            value={data.parents.mother_contact}
                                                            onChange={(e) =>
                                                                setData("parents", {
                                                                    ...data.parents,
                                                                    mother_contact: sanitizeNumberInput(e.target.value),
                                                                })
                                                            }
                                                            type="tel"
                                                            inputMode="numeric"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">Email</Label>
                                                        <Input
                                                            type="email"
                                                            value={data.parents.mother_email}
                                                            onChange={(e) => setData("parents", { ...data.parents, mother_email: e.target.value })}
                                                            placeholder="mother@example.com"
                                                        />
                                                    </div>
                                                </div>
                                            </CardContent>
                                        </Card>

                                        <Card className="border shadow-sm">
                                            <CardContent className="space-y-4 p-4 sm:p-6">
                                                <div className="mb-1 flex items-center gap-2">
                                                    <User className="text-primary h-5 w-5" />
                                                    <h3 className="text-base font-semibold">
                                                        Guardian{" "}
                                                        <span className="text-muted-foreground text-xs font-normal">(if different from parents)</span>
                                                    </h3>
                                                </div>
                                                <div className="grid gap-3 sm:grid-cols-2">
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">
                                                            Name <span className="text-destructive">*</span>
                                                        </Label>
                                                        <Input
                                                            value={data.parents.guardian_name}
                                                            onChange={(e) =>
                                                                setData("parents", {
                                                                    ...data.parents,
                                                                    guardian_name: sanitizeNameInput(e.target.value),
                                                                })
                                                            }
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">
                                                            Relationship <span className="text-destructive">*</span>
                                                        </Label>
                                                        <Input
                                                            value={data.parents.guardian_relationship}
                                                            onChange={(e) =>
                                                                setData("parents", {
                                                                    ...data.parents,
                                                                    guardian_relationship: sanitizeNameInput(e.target.value),
                                                                })
                                                            }
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">
                                                            Contact <span className="text-destructive">*</span>
                                                        </Label>
                                                        <Input
                                                            value={data.parents.guardian_contact}
                                                            onChange={(e) =>
                                                                setData("parents", {
                                                                    ...data.parents,
                                                                    guardian_contact: sanitizeNumberInput(e.target.value),
                                                                })
                                                            }
                                                            type="tel"
                                                            inputMode="numeric"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-sm">Email</Label>
                                                        <Input
                                                            type="email"
                                                            value={data.parents.guardian_email}
                                                            onChange={(e) => setData("parents", { ...data.parents, guardian_email: e.target.value })}
                                                            placeholder="guardian@example.com"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5 sm:col-span-2">
                                                        <Label className="text-sm">Family Address</Label>
                                                        <Textarea
                                                            value={data.parents.family_address}
                                                            onChange={(e) => setData("parents", { ...data.parents, family_address: e.target.value })}
                                                            placeholder="If different from your address"
                                                            className="min-h-[60px]"
                                                        />
                                                    </div>
                                                </div>
                                            </CardContent>
                                        </Card>

                                        <Card className="border shadow-sm">
                                            <CardContent className="space-y-4 p-4 sm:p-6">
                                                <div className="mb-1 flex items-center gap-2">
                                                    <FileText className="text-primary h-5 w-5" />
                                                    <h3 className="text-base font-semibold">Education Background</h3>
                                                </div>
                                                <div className="space-y-4">
                                                    <div className="grid gap-3 sm:grid-cols-2">
                                                        <div className="space-y-1.5">
                                                            <Label className="text-sm">
                                                                Elementary School <span className="text-destructive">*</span>
                                                            </Label>
                                                            <Input
                                                                value={data.education.elementary_school}
                                                                onChange={(e) =>
                                                                    setData("education", { ...data.education, elementary_school: e.target.value })
                                                                }
                                                                placeholder="School name"
                                                            />
                                                        </div>
                                                        <div className="space-y-1.5">
                                                            <Label className="text-sm">
                                                                Year Graduated <span className="text-destructive">*</span>
                                                            </Label>
                                                            <Input
                                                                value={data.education.elementary_year_graduated}
                                                                onChange={(e) =>
                                                                    setData("education", {
                                                                        ...data.education,
                                                                        elementary_year_graduated: e.target.value,
                                                                    })
                                                                }
                                                                placeholder="YYYY"
                                                            />
                                                        </div>
                                                    </div>
                                                    <div className="grid gap-3 sm:grid-cols-2">
                                                        <div className="space-y-1.5">
                                                            <Label className="text-sm">
                                                                High School <span className="text-destructive">*</span>
                                                            </Label>
                                                            <Input
                                                                value={data.education.high_school}
                                                                onChange={(e) =>
                                                                    setData("education", { ...data.education, high_school: e.target.value })
                                                                }
                                                                placeholder="School name"
                                                            />
                                                        </div>
                                                        <div className="space-y-1.5">
                                                            <Label className="text-sm">
                                                                Year Graduated <span className="text-destructive">*</span>
                                                            </Label>
                                                            <Input
                                                                value={data.education.high_school_year_graduated}
                                                                onChange={(e) =>
                                                                    setData("education", {
                                                                        ...data.education,
                                                                        high_school_year_graduated: e.target.value,
                                                                    })
                                                                }
                                                                placeholder="YYYY"
                                                            />
                                                        </div>
                                                    </div>
                                                    <div className="grid gap-3 sm:grid-cols-2">
                                                        <div className="space-y-1.5">
                                                            <Label className="text-sm">
                                                                Senior High School <span className="text-destructive">*</span>
                                                            </Label>
                                                            <Input
                                                                value={data.education.senior_high_school}
                                                                onChange={(e) =>
                                                                    setData("education", { ...data.education, senior_high_school: e.target.value })
                                                                }
                                                                placeholder="School name"
                                                            />
                                                        </div>
                                                        <div className="space-y-1.5">
                                                            <Label className="text-sm">
                                                                Year Graduated <span className="text-destructive">*</span>
                                                            </Label>
                                                            <Input
                                                                value={data.education.senior_high_year_graduated}
                                                                onChange={(e) =>
                                                                    setData("education", {
                                                                        ...data.education,
                                                                        senior_high_year_graduated: e.target.value,
                                                                    })
                                                                }
                                                                placeholder="YYYY"
                                                            />
                                                        </div>
                                                    </div>
                                                    <div className="rounded-lg border p-3">
                                                        <p className="text-muted-foreground mb-2 text-xs font-medium tracking-wider uppercase">
                                                            College / Transferee (if applicable)
                                                        </p>
                                                        <div className="grid gap-3 sm:grid-cols-2">
                                                            <div className="space-y-1.5">
                                                                <Label className="text-sm">School</Label>
                                                                <Input
                                                                    value={data.education.college_school}
                                                                    onChange={(e) =>
                                                                        setData("education", { ...data.education, college_school: e.target.value })
                                                                    }
                                                                    placeholder="Previous college"
                                                                />
                                                            </div>
                                                            <div className="space-y-1.5">
                                                                <Label className="text-sm">Course</Label>
                                                                <Input
                                                                    value={data.education.college_course}
                                                                    onChange={(e) =>
                                                                        setData("education", { ...data.education, college_course: e.target.value })
                                                                    }
                                                                    placeholder="Previous course"
                                                                />
                                                            </div>
                                                            <div className="space-y-1.5 sm:col-span-2">
                                                                <Label className="text-sm">Year Graduated / Last Attended</Label>
                                                                <Input
                                                                    value={data.education.college_year_graduated}
                                                                    onChange={(e) =>
                                                                        setData("education", {
                                                                            ...data.education,
                                                                            college_year_graduated: e.target.value,
                                                                        })
                                                                    }
                                                                    placeholder="YYYY"
                                                                />
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div className="grid gap-3 sm:grid-cols-2">
                                                        <div className="space-y-1.5">
                                                            <Label className="text-sm">Vocational School</Label>
                                                            <Input
                                                                value={data.education.vocational_school}
                                                                onChange={(e) =>
                                                                    setData("education", { ...data.education, vocational_school: e.target.value })
                                                                }
                                                                placeholder="School name"
                                                            />
                                                        </div>
                                                        <div className="space-y-1.5">
                                                            <Label className="text-sm">Course</Label>
                                                            <Input
                                                                value={data.education.vocational_course}
                                                                onChange={(e) =>
                                                                    setData("education", { ...data.education, vocational_course: e.target.value })
                                                                }
                                                                placeholder="Course taken"
                                                            />
                                                        </div>
                                                        <div className="space-y-1.5 sm:col-span-2">
                                                            <Label className="text-sm">Year Graduated</Label>
                                                            <Input
                                                                value={data.education.vocational_year_graduated}
                                                                onChange={(e) =>
                                                                    setData("education", {
                                                                        ...data.education,
                                                                        vocational_year_graduated: e.target.value,
                                                                    })
                                                                }
                                                                placeholder="YYYY"
                                                            />
                                                        </div>
                                                    </div>
                                                </div>
                                            </CardContent>
                                        </Card>
                                    </div>
                                )}

                                {currentStep === 3 && (
                                    <div className="space-y-5">
                                        <Card className="border shadow-sm">
                                            <CardContent className="space-y-4 p-4 sm:p-6">
                                                <div className="mb-1 flex items-center gap-2">
                                                    <Upload className="text-primary h-5 w-5" />
                                                    <h3 className="text-base font-semibold">Profile Photo</h3>
                                                    <Badge variant="secondary" className="h-5 px-1.5 text-[10px]">
                                                        Recommended
                                                    </Badge>
                                                </div>
                                                <p className="text-muted-foreground text-sm">
                                                    Upload a clear 2x2 or passport-size photo with a plain background.{" "}
                                                    <span className="text-foreground font-medium">You can skip this and upload it later.</span>
                                                </p>
                                                <div className="space-y-3">
                                                    {getDocumentsForType("profile_photo").length > 0 && (
                                                        <div className="grid grid-cols-1 gap-2">
                                                            {getDocumentsForType("profile_photo").map((doc) => (
                                                                <div
                                                                    key={doc.id}
                                                                    className="bg-background flex items-center gap-3 rounded-lg border p-2 pr-3 shadow-sm"
                                                                >
                                                                    {doc.preview ? (
                                                                        <img
                                                                            src={doc.preview}
                                                                            className="h-10 w-10 rounded border object-cover"
                                                                            alt=""
                                                                        />
                                                                    ) : (
                                                                        <div className="bg-muted flex h-10 w-10 items-center justify-center rounded">
                                                                            <FileText className="text-muted-foreground h-5 w-5" />
                                                                        </div>
                                                                    )}
                                                                    <div className="min-w-0 flex-1">
                                                                        <p className="truncate text-sm font-medium">{doc.file.name}</p>
                                                                        <p className="text-muted-foreground text-xs">
                                                                            {(doc.file.size / 1024).toFixed(0)} KB
                                                                        </p>
                                                                    </div>
                                                                    <Button
                                                                        size="icon"
                                                                        variant="ghost"
                                                                        className="text-destructive h-8 w-8"
                                                                        onClick={() => handleRemoveDocument(doc.id)}
                                                                    >
                                                                        <Trash2 className="h-4 w-4" />
                                                                    </Button>
                                                                </div>
                                                            ))}
                                                        </div>
                                                    )}
                                                    <div
                                                        onClick={() => {
                                                            if (fileInputRef.current) {
                                                                fileInputRef.current.setAttribute("data-doc-type", "profile_photo");
                                                                fileInputRef.current.click();
                                                            }
                                                        }}
                                                        className="hover:bg-muted/30 active:bg-muted flex cursor-pointer flex-col items-center justify-center gap-3 rounded-xl border-2 border-dashed p-6 text-center transition-colors"
                                                    >
                                                        <div className="bg-primary/10 text-primary flex h-10 w-10 items-center justify-center rounded-full">
                                                            <Upload className="h-5 w-5" />
                                                        </div>
                                                        <div>
                                                            <p className="text-foreground text-sm font-medium">Tap to upload photo</p>
                                                            <p className="text-muted-foreground mt-0.5 text-xs">JPG, PNG, or WebP</p>
                                                        </div>
                                                    </div>
                                                </div>
                                            </CardContent>
                                        </Card>

                                        <Card className="border shadow-sm">
                                            <CardContent className="space-y-4 p-4 sm:p-6">
                                                <div className="mb-1 flex items-center gap-2">
                                                    <PencilLine className="text-primary h-5 w-5" />
                                                    <h3 className="text-base font-semibold">Signature</h3>
                                                    <Badge variant="secondary" className="h-5 px-1.5 text-[10px]">
                                                        Recommended
                                                    </Badge>
                                                </div>
                                                <p className="text-muted-foreground text-sm">
                                                    Draw your signature below using your mouse or finger.{" "}
                                                    <span className="text-foreground font-medium">You can skip this and add it later.</span>
                                                </p>
                                                <div className="space-y-3">
                                                    {getDocumentsForType("signature").length > 0 && (
                                                        <div className="grid grid-cols-1 gap-2">
                                                            {getDocumentsForType("signature").map((doc) => (
                                                                <div
                                                                    key={doc.id}
                                                                    className="bg-background flex items-center gap-3 rounded-lg border p-2 pr-3 shadow-sm"
                                                                >
                                                                    {doc.preview ? (
                                                                        <img
                                                                            src={doc.preview}
                                                                            className="h-10 w-10 rounded border object-cover"
                                                                            alt=""
                                                                        />
                                                                    ) : (
                                                                        <div className="bg-muted flex h-10 w-10 items-center justify-center rounded">
                                                                            <FileText className="text-muted-foreground h-5 w-5" />
                                                                        </div>
                                                                    )}
                                                                    <div className="min-w-0 flex-1">
                                                                        <p className="truncate text-sm font-medium">{doc.file.name}</p>
                                                                        <p className="text-muted-foreground text-xs">
                                                                            {(doc.file.size / 1024).toFixed(0)} KB
                                                                        </p>
                                                                    </div>
                                                                    <Button
                                                                        size="icon"
                                                                        variant="ghost"
                                                                        className="text-destructive h-8 w-8"
                                                                        onClick={() => {
                                                                            handleRemoveDocument(doc.id);
                                                                            clearSignature();
                                                                        }}
                                                                    >
                                                                        <Trash2 className="h-4 w-4" />
                                                                    </Button>
                                                                </div>
                                                            ))}
                                                        </div>
                                                    )}
                                                    <div
                                                        ref={signatureWrapperRef}
                                                        className="min-w-[300px] overflow-hidden rounded-lg border bg-white dark:bg-zinc-900"
                                                    >
                                                        <canvas
                                                            ref={signatureCanvasRef}
                                                            className="block w-full touch-none"
                                                            style={{ height: 200 }}
                                                        />
                                                    </div>
                                                    <div className="flex items-center justify-between">
                                                        <Button type="button" variant="outline" size="sm" onClick={clearSignature}>
                                                            <Eraser className="mr-1.5 h-3.5 w-3.5" />
                                                            Clear
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            onClick={saveSignatureToDocuments}
                                                            disabled={!signatureCaptured}
                                                        >
                                                            <Check className="mr-1.5 h-3.5 w-3.5" />
                                                            Save Signature
                                                        </Button>
                                                    </div>
                                                </div>
                                            </CardContent>
                                        </Card>

                                        <div className="rounded-lg border border-blue-200 bg-blue-50 p-4 dark:border-blue-900 dark:bg-blue-950/20">
                                            <div className="flex gap-3">
                                                <div className="mt-0.5">
                                                    <FileText className="h-5 w-5 text-blue-600 dark:text-blue-400" />
                                                </div>
                                                <div>
                                                    <h4 className="font-semibold text-blue-800 dark:text-blue-200">Document Availability</h4>
                                                    <p className="mt-1 text-sm leading-relaxed text-blue-700 dark:text-blue-300">
                                                        Do you have soft copies (photos/scans) of your documents right now?
                                                    </p>
                                                </div>
                                            </div>
                                        </div>

                                        <Card className="border shadow-sm">
                                            <CardContent className="space-y-4 p-4 sm:p-6">
                                                <div className="flex items-center justify-between">
                                                    <h3 className="text-base font-semibold">Checklist</h3>
                                                    <span className="text-muted-foreground text-xs">Select what you have</span>
                                                </div>
                                                <div className="grid gap-3">
                                                    {requirementsLoading && (
                                                        <div className="text-muted-foreground flex items-center gap-2 rounded-lg border p-4 text-sm">
                                                            <Loader2 className="h-4 w-4 animate-spin" />
                                                            Loading configured requirements…
                                                        </div>
                                                    )}
                                                    {!requirementsLoading &&
                                                        policyRequirements.map((docType) => (
                                                            <label
                                                                key={docType.key}
                                                                htmlFor={`doc-check-${docType.key}`}
                                                                className={cn(
                                                                    "relative flex cursor-pointer items-start gap-4 rounded-xl border p-4 transition-all active:scale-[0.99]",
                                                                    availableDocuments[docType.key]
                                                                        ? "border-primary bg-primary/5 shadow-sm"
                                                                        : "border-border hover:bg-muted/30",
                                                                )}
                                                            >
                                                                <Checkbox
                                                                    id={`doc-check-${docType.key}`}
                                                                    checked={availableDocuments[docType.key]}
                                                                    onCheckedChange={(checked) => {
                                                                        setAvailableDocuments((prev) => ({
                                                                            ...prev,
                                                                            [docType.key]: checked === true,
                                                                        }));
                                                                        if (!checked)
                                                                            setUploadedDocuments((prev) =>
                                                                                prev.filter((doc) => doc.type !== docType.key),
                                                                            );
                                                                    }}
                                                                    className="mt-1"
                                                                />
                                                                <div className="flex-1">
                                                                    <div className="flex items-center gap-2">
                                                                        <span className="text-foreground font-medium">{docType.label}</span>
                                                                        {docType.required && (
                                                                            <Badge variant="secondary" className="h-5 px-1.5 text-[10px]">
                                                                                Required
                                                                            </Badge>
                                                                        )}
                                                                    </div>
                                                                    <p className="text-muted-foreground mt-0.5 text-xs">
                                                                        {docType.description ??
                                                                            (availableDocuments[docType.key]
                                                                                ? "I have this document ready"
                                                                                : "I will bring this later")}
                                                                    </p>
                                                                </div>
                                                            </label>
                                                        ))}
                                                </div>
                                            </CardContent>
                                        </Card>

                                        {hasAnyDocumentsToUpload && (
                                            <div className="space-y-5">
                                                <div className="flex items-center gap-2 px-2">
                                                    <Upload className="text-primary h-5 w-5" />
                                                    <h3 className="text-base font-semibold">Upload Selected Files</h3>
                                                </div>

                                                {policyRequirements
                                                    .filter((d) => availableDocuments[d.key])
                                                    .map((docType) => {
                                                        const docsForType = getDocumentsForType(docType.key);
                                                        return (
                                                            <Card key={docType.key} className="overflow-hidden border shadow-sm">
                                                                <div className="bg-muted/30 flex items-center justify-between border-b p-3">
                                                                    <span className="text-sm font-medium">{docType.label}</span>
                                                                    {docsForType.length > 0 && (
                                                                        <Badge
                                                                            variant="default"
                                                                            className="bg-green-600 text-[10px] hover:bg-green-700"
                                                                        >
                                                                            {docsForType.length} Added
                                                                        </Badge>
                                                                    )}
                                                                </div>
                                                                <CardContent className="space-y-3 p-4">
                                                                    {docsForType.length > 0 && (
                                                                        <div className="grid grid-cols-1 gap-2">
                                                                            {docsForType.map((doc) => (
                                                                                <div
                                                                                    key={doc.id}
                                                                                    className="bg-background flex items-center gap-3 rounded-lg border p-2 pr-3 shadow-sm"
                                                                                >
                                                                                    {doc.preview ? (
                                                                                        <img
                                                                                            src={doc.preview}
                                                                                            className="h-10 w-10 rounded border object-cover"
                                                                                            alt=""
                                                                                        />
                                                                                    ) : (
                                                                                        <div className="bg-muted flex h-10 w-10 items-center justify-center rounded">
                                                                                            <FileText className="text-muted-foreground h-5 w-5" />
                                                                                        </div>
                                                                                    )}
                                                                                    <div className="min-w-0 flex-1">
                                                                                        <p className="truncate text-sm font-medium">
                                                                                            {doc.file.name}
                                                                                        </p>
                                                                                        <p className="text-muted-foreground text-xs">
                                                                                            {(doc.file.size / 1024).toFixed(0)} KB
                                                                                        </p>
                                                                                    </div>
                                                                                    <Button
                                                                                        size="icon"
                                                                                        variant="ghost"
                                                                                        className="text-destructive h-8 w-8"
                                                                                        onClick={() => handleRemoveDocument(doc.id)}
                                                                                    >
                                                                                        <Trash2 className="h-4 w-4" />
                                                                                    </Button>
                                                                                </div>
                                                                            ))}
                                                                        </div>
                                                                    )}

                                                                    <div
                                                                        onClick={() => {
                                                                            if (fileInputRef.current) {
                                                                                fileInputRef.current.setAttribute("data-doc-type", docType.key);
                                                                                fileInputRef.current.click();
                                                                            }
                                                                        }}
                                                                        onDragOver={handleDragOver}
                                                                        onDragLeave={handleDragLeave}
                                                                        onDrop={(e) => handleDrop(e, docType.key)}
                                                                        className={cn(
                                                                            "hover:bg-muted/30 active:bg-muted flex cursor-pointer flex-col items-center justify-center gap-3 rounded-xl border-2 border-dashed p-6 text-center transition-colors",
                                                                            isDragging && "border-primary bg-primary/5",
                                                                        )}
                                                                    >
                                                                        <div className="bg-primary/10 text-primary flex h-10 w-10 items-center justify-center rounded-full">
                                                                            <Upload className="h-5 w-5" />
                                                                        </div>
                                                                        <div>
                                                                            <p className="text-foreground text-sm font-medium">Tap to upload</p>
                                                                            <p className="text-muted-foreground mt-0.5 text-xs">or drag files here</p>
                                                                        </div>
                                                                    </div>
                                                                </CardContent>
                                                            </Card>
                                                        );
                                                    })}
                                            </div>
                                        )}

                                        {!hasAnyDocumentsToUpload && (
                                            <p className="text-muted-foreground px-4 text-center text-sm">
                                                You can skip uploading for now. Please bring your original documents to the registrar.
                                            </p>
                                        )}
                                    </div>
                                )}

                                {currentStep === 4 && (
                                    <div className="space-y-5">
                                        <Card className="border-primary/20 shadow-md">
                                            <div className="bg-primary/5 border-primary/10 border-b p-4 text-center sm:p-6">
                                                <h3 className="text-primary text-lg font-bold sm:text-xl">Review Details</h3>
                                                <p className="text-muted-foreground text-sm">Verify your information before submitting</p>
                                            </div>
                                            <CardContent className="p-0">
                                                <div className="divide-y">
                                                    <div className="grid gap-1 p-4 sm:p-6">
                                                        <span className="text-muted-foreground text-xs font-medium uppercase">Program</span>
                                                        <p className="text-foreground font-medium">{selectedCourse?.title || "Not Selected"}</p>
                                                        <div className="mt-1 flex flex-wrap gap-2">
                                                            <Badge variant="outline" className="w-fit">
                                                                {data.student_type.toUpperCase()}
                                                            </Badge>
                                                            {data.academic_year && (
                                                                <Badge variant="outline" className="w-fit">
                                                                    {data.academic_year} Year
                                                                </Badge>
                                                            )}
                                                        </div>
                                                    </div>

                                                    <div className="grid gap-1 p-4 sm:p-6">
                                                        <span className="text-muted-foreground text-xs font-medium uppercase">Identity</span>
                                                        <p className="text-lg font-semibold">
                                                            {data.last_name}, {data.first_name} {data.middle_name} {data.suffix}
                                                        </p>
                                                        <div className="text-muted-foreground mt-1 flex flex-wrap gap-x-4 gap-y-1 text-sm">
                                                            <span>{data.gender}</span>
                                                            <span>•</span>
                                                            <span>{data.birth_date}</span>
                                                        </div>
                                                    </div>

                                                    <div className="grid gap-1 p-4 sm:p-6">
                                                        <span className="text-muted-foreground text-xs font-medium uppercase">Demographics</span>
                                                        <div className="text-muted-foreground flex flex-wrap gap-x-4 gap-y-1 text-sm">
                                                            <span>{data.nationality}</span>
                                                            {data.personal_info.citizenship && <span>• {data.personal_info.citizenship}</span>}
                                                            {data.civil_status && <span>• {data.civil_status}</span>}
                                                            {data.religion && <span>• {data.religion}</span>}
                                                            {data.ethnicity && <span>• {data.ethnicity}</span>}
                                                        </div>
                                                        {(data.city_of_origin || data.province_of_origin || data.region_of_origin) && (
                                                            <p className="text-muted-foreground mt-1 text-sm">
                                                                Origin:{" "}
                                                                {[data.city_of_origin, data.province_of_origin, data.region_of_origin]
                                                                    .filter(Boolean)
                                                                    .join(", ")}
                                                            </p>
                                                        )}
                                                        {data.is_indigenous_person && (
                                                            <Badge variant="outline" className="mt-2 w-fit">
                                                                IP - {data.indigenous_group || "Indigenous Person"}
                                                            </Badge>
                                                        )}
                                                        {(data.is_pwd ||
                                                            data.is_solo_parent ||
                                                            data.is_senior_citizen ||
                                                            data.is_magna_carta ||
                                                            data.is_underprivileged ||
                                                            data.is_first_generation) && (
                                                            <div className="mt-2 flex flex-wrap gap-1.5">
                                                                {data.is_pwd && (
                                                                    <Badge variant="secondary" className="text-xs">
                                                                        PWD{data.pwd_type ? `: ${data.pwd_type}` : ""}
                                                                    </Badge>
                                                                )}
                                                                {data.is_solo_parent && (
                                                                    <Badge variant="secondary" className="text-xs">
                                                                        Solo Parent
                                                                    </Badge>
                                                                )}
                                                                {data.is_senior_citizen && (
                                                                    <Badge variant="secondary" className="text-xs">
                                                                        Senior Citizen
                                                                    </Badge>
                                                                )}
                                                                {data.is_magna_carta && (
                                                                    <Badge variant="secondary" className="text-xs">
                                                                        Magna Carta
                                                                    </Badge>
                                                                )}
                                                                {data.is_underprivileged && (
                                                                    <Badge variant="secondary" className="text-xs">
                                                                        Underprivileged
                                                                    </Badge>
                                                                )}
                                                                {data.is_first_generation && (
                                                                    <Badge variant="secondary" className="text-xs">
                                                                        First Gen
                                                                    </Badge>
                                                                )}
                                                            </div>
                                                        )}
                                                        {(data.family_income_bracket || data.father_income_bracket || data.mother_income_bracket) && (
                                                            <div className="text-muted-foreground mt-2 space-y-1 text-sm">
                                                                <p>Income Basis: {selectedIncomeMode?.label || data.income_bracket_mode}</p>
                                                                {data.use_same_parent_income && data.family_income_bracket && (
                                                                    <p>
                                                                        Family Income:{" "}
                                                                        {activeIncomeBrackets.find((b) => b.value === data.family_income_bracket)
                                                                            ?.label || data.family_income_bracket}
                                                                    </p>
                                                                )}
                                                                {!data.use_same_parent_income && (
                                                                    <>
                                                                        {data.father_income_bracket && (
                                                                            <p>
                                                                                Father:{" "}
                                                                                {activeIncomeBrackets.find(
                                                                                    (b) => b.value === data.father_income_bracket,
                                                                                )?.label || data.father_income_bracket}
                                                                            </p>
                                                                        )}
                                                                        {data.mother_income_bracket && (
                                                                            <p>
                                                                                Mother:{" "}
                                                                                {activeIncomeBrackets.find(
                                                                                    (b) => b.value === data.mother_income_bracket,
                                                                                )?.label || data.mother_income_bracket}
                                                                            </p>
                                                                        )}
                                                                    </>
                                                                )}
                                                            </div>
                                                        )}
                                                    </div>

                                                    <div className="grid gap-1 p-4 sm:p-6">
                                                        <span className="text-muted-foreground text-xs font-medium uppercase">Contact</span>
                                                        <p className="text-sm">{data.phone}</p>
                                                        {data.email && <p className="text-muted-foreground text-sm">{data.email}</p>}
                                                        <p className="text-muted-foreground mt-1 text-sm">{data.address}</p>
                                                    </div>

                                                    <div className="grid gap-1 p-4 sm:p-6">
                                                        <span className="text-muted-foreground text-xs font-medium uppercase">Family</span>
                                                        <p className="font-medium">{data.parents.guardian_name}</p>
                                                        <p className="text-muted-foreground text-sm">
                                                            {data.parents.guardian_relationship} • {data.parents.guardian_contact}
                                                        </p>
                                                        {(data.parents.father_name || data.parents.mother_name) && (
                                                            <p className="text-muted-foreground mt-1 text-sm">
                                                                Parents:{" "}
                                                                {[data.parents.father_name, data.parents.mother_name].filter(Boolean).join(" & ")}
                                                            </p>
                                                        )}
                                                    </div>

                                                    <div className="grid gap-1 p-4 sm:p-6">
                                                        <span className="text-muted-foreground text-xs font-medium uppercase">Education</span>
                                                        <div className="text-muted-foreground space-y-0.5 text-sm">
                                                            {data.education.elementary_school && (
                                                                <p>
                                                                    Elem: {data.education.elementary_school} (
                                                                    {data.education.elementary_year_graduated})
                                                                </p>
                                                            )}
                                                            {data.education.high_school && (
                                                                <p>
                                                                    HS: {data.education.high_school} ({data.education.high_school_year_graduated})
                                                                </p>
                                                            )}
                                                            {data.education.senior_high_school && (
                                                                <p>
                                                                    SHS: {data.education.senior_high_school} (
                                                                    {data.education.senior_high_year_graduated})
                                                                </p>
                                                            )}
                                                            {data.education.college_school && (
                                                                <p>
                                                                    College: {data.education.college_school} - {data.education.college_course} (
                                                                    {data.education.college_year_graduated})
                                                                </p>
                                                            )}
                                                            {data.education.vocational_school && (
                                                                <p>
                                                                    Vocational: {data.education.vocational_school} -{" "}
                                                                    {data.education.vocational_course} ({data.education.vocational_year_graduated})
                                                                </p>
                                                            )}
                                                        </div>
                                                    </div>

                                                    <div className="p-4 sm:p-6">
                                                        <span className="text-muted-foreground mb-3 block text-xs font-medium uppercase">
                                                            Documents
                                                        </span>
                                                        <div className="flex flex-wrap gap-2">
                                                            {getDocumentsForType("profile_photo").length > 0 && (
                                                                <Badge variant="secondary" className="gap-1 py-1 pr-2 pl-1">
                                                                    <Check className="h-3 w-3 text-green-600" /> Profile Photo
                                                                </Badge>
                                                            )}
                                                            {getDocumentsForType("signature").length > 0 && (
                                                                <Badge variant="secondary" className="gap-1 py-1 pr-2 pl-1">
                                                                    <Check className="h-3 w-3 text-green-600" /> Signature
                                                                </Badge>
                                                            )}
                                                            {policyRequirements
                                                                .filter((d) => getDocumentsForType(d.key).length > 0)
                                                                .map((doc) => (
                                                                    <Badge key={doc.key} variant="secondary" className="gap-1 py-1 pr-2 pl-1">
                                                                        <Check className="h-3 w-3 text-green-600" /> {doc.label}
                                                                    </Badge>
                                                                ))}
                                                            {uploadedDocuments.length === 0 && (
                                                                <p className="text-muted-foreground text-sm italic">
                                                                    No documents uploaded (to follow)
                                                                </p>
                                                            )}
                                                        </div>
                                                    </div>
                                                </div>
                                            </CardContent>
                                        </Card>

                                        <div className="bg-card flex items-start justify-between gap-3 rounded-lg border p-4 shadow-sm">
                                            <div className="flex items-start gap-3">
                                                <ShieldCheck className="text-primary mt-0.5 h-5 w-5 shrink-0" />
                                                <div className="space-y-1">
                                                    <p className="text-sm font-semibold sm:text-base">Privacy consent recorded</p>
                                                    <p className="text-muted-foreground text-xs leading-relaxed">
                                                        Notice: {privacyVersion ? `v${privacyVersion}` : "Unconfigured"} &middot; Marketing
                                                        communications: {data.marketing_consent ? "Accepted" : "Not accepted"}
                                                    </p>
                                                </div>
                                            </div>
                                            <Button variant="ghost" size="sm" onClick={() => setPrivacyGateCompleted(false)}>
                                                Review
                                            </Button>
                                        </div>
                                    </div>
                                )}
                            </motion.div>
                        </AnimatePresence>
                    </main>

                    {/* Sticky Bottom Navigation Bar */}
                    <div className="bg-background/95 supports-[backdrop-filter]:bg-background/80 sticky bottom-0 z-30 w-full border-t p-4 shadow-[0_-4px_6px_-1px_rgba(0,0,0,0.05)] backdrop-blur">
                        <div className="container mx-auto flex max-w-3xl items-center gap-3">
                            <Button
                                variant="outline"
                                size="lg"
                                onClick={handlePrev}
                                disabled={currentStep === 0}
                                className="h-12 flex-1 border-2 text-base sm:w-32 sm:flex-none"
                            >
                                Back
                            </Button>

                            <Button
                                onClick={currentStep < steps.length - 1 ? handleNext : submit}
                                disabled={processing}
                                size="lg"
                                className={cn(
                                    "shadow-primary/20 h-12 flex-[2] text-base font-semibold shadow-lg",
                                    currentStep === steps.length - 1 && "from-primary to-primary/90 bg-gradient-to-r",
                                )}
                            >
                                {processing ? (
                                    <>
                                        <Loader2 className="mr-2 h-5 w-5 animate-spin" />
                                        Processing...
                                    </>
                                ) : currentStep < steps.length - 1 ? (
                                    <>
                                        Next Step <ChevronRight className="ml-2 h-5 w-5" />
                                    </>
                                ) : (
                                    <>
                                        Submit Application <Sparkles className="ml-2 h-5 w-5" />
                                    </>
                                )}
                            </Button>
                        </div>
                    </div>

                    {/* Hidden Inputs (Required for functionality) */}
                    <input
                        ref={fileInputRef}
                        type="file"
                        className="hidden"
                        accept="image/jpeg,image/png,image/webp,application/pdf"
                        multiple
                        onChange={(e) => {
                            const docType = e.target.getAttribute("data-doc-type") || "other";
                            handleFileSelect(e.target.files, docType);
                            e.target.value = "";
                        }}
                    />
                </>
            )}
        </div>
    );
}
