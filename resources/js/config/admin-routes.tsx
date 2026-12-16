import { AiCircleLogo } from "@/components/ai/ai-circle-logo";
import type { Route } from "@/components/sidebar-03/nav-main";
import { modulePageExists } from "@/lib/module-page-registry";
import { index as libraryIndex } from "@/routes/library";
import {
    ACADEMIC_ADMIN_ROLES,
    ALL_ADMIN_ROLES,
    ALL_STAFF_ROLES,
    FINANCE_ROLES,
    HR_ROLES,
    IT_SUPPORT_ROLES,
    STUDENT_SERVICES_ROLES,
    SYSTEM_ADMIN_ROLES,
    UserRole,
} from "@/types/user-role";
import {
    IconBell,
    IconBook,
    IconBooks,
    IconBriefcase,
    IconBuilding,
    IconCalendarEvent,
    IconCalendarStats,
    IconCash,
    IconCertificate,
    IconChartBar,
    IconChecklist,
    IconClipboardCheck,
    IconDashboard,
    IconDoor,
    IconFileAnalytics,
    IconFileDescription,
    IconGavel,
    IconHelp,
    IconHistory,
    IconMedicalCross,
    IconQrcode,
    IconReceipt,
    IconReportAnalytics,
    IconSchool,
    IconServer,
    IconSettings,
    IconShieldLock,
    IconSparkles,
    IconTools,
    IconUser,
    IconUserCheck,
    IconUserCircle,
    IconUserPlus,
    IconUsers,
    IconUsersGroup,
} from "@tabler/icons-react";

const ROUTE_ICON_MAP = {
    bell: <IconBell className="size-4" />,
    book: <IconBook className="size-4" />,
    books: <IconBooks className="size-4" />,
    briefcase: <IconBriefcase className="size-4" />,
    building: <IconBuilding className="size-4" />,
    calendar_event: <IconCalendarEvent className="size-4" />,
    calendar_stats: <IconCalendarStats className="size-4" />,
    cash: <IconCash className="size-4" />,
    certificate: <IconCertificate className="size-4" />,
    chart_bar: <IconChartBar className="size-4" />,
    checklist: <IconChecklist className="size-4" />,
    clipboard_check: <IconClipboardCheck className="size-4" />,
    dashboard: <IconDashboard className="size-4" />,
    door: <IconDoor className="size-4" />,
    file_analytics: <IconFileAnalytics className="size-4" />,
    file_description: <IconFileDescription className="size-4" />,
    gavel: <IconGavel className="size-4" />,
    help: <IconHelp className="size-4" />,
    history: <IconHistory className="size-4" />,
    medical_cross: <IconMedicalCross className="size-4" />,
    qrcode: <IconQrcode className="size-4" />,
    report_analytics: <IconReportAnalytics className="size-4" />,
    school: <IconSchool className="size-4" />,
    server: <IconServer className="size-4" />,
    settings: <IconSettings className="size-4" />,
    shield_lock: <IconShieldLock className="size-4" />,
    sparkles: <IconSparkles className="size-4" />,
    tools: <IconTools className="size-4" />,
    user: <IconUser className="size-4" />,
    user_check: <IconUserCheck className="size-4" />,
    user_circle: <IconUserCircle className="size-4" />,
    user_plus: <IconUserPlus className="size-4" />,
    users: <IconUsers className="size-4" />,
    users_group: <IconUsersGroup className="size-4" />,
} as const;

export type AdminRouteIconKey = keyof typeof ROUTE_ICON_MAP;

/**
 * Extended Route type with role-based access control and permission-based access
 */
export interface AdminRoute extends Route {
    /** Roles allowed to view this route when no explicit permission is configured */
    allowedRoles?: UserRole[];
    /** Section group for organizing the sidebar */
    section?: RouteSection;
    /** Badge to display (e.g., "New", "Beta" or a component) */
    badge?: string | React.ReactNode;
    /**
     * Spatie permission(s) required to view this route.
     * Uses Filament Shield format: "ViewAny:ModelName" or "View:PageName"
     * If specified, user must have at least one of these permissions.
     */
    requiredPermission?: string | string[];
    moduleSource?: string;
    /** Match exact path only */
    exact?: boolean;
}

export interface ModuleAdminRoute {
    id: string;
    title: string;
    link: string;
    section?: RouteSection;
    icon?: AdminRouteIconKey;
    badge?: string | null;
    requiredPermission?: string | string[];
    allowedRoles?: UserRole[];
    separator?: boolean;
    module?: string;
    modulePath?: string | null;
    inertiaPage?: string;
    autodiscovered?: boolean;
    subs?: {
        title: string;
        link: string;
        icon?: AdminRouteIconKey;
        disabled?: boolean;
        disabledTooltip?: string;
        badge?: string | null;
    }[];
}

const MODULE_REACT_PAGES = {
    ...import.meta.glob("../../../Modules/**/resources/assets/js/Pages/**/*.tsx"),
    ...import.meta.glob("../../../vendor/*/*/resources/assets/js/Pages/**/*.tsx"),
};

/**
 * Route sections for organizing the sidebar
 */
export type RouteSection = "core" | "desks" | "academic" | "student_services" | "finance" | "hr" | "system" | "support" | "library" | "inventory";

/**
 * Section configuration for display
 */
export interface SectionConfig {
    id: RouteSection;
    title: string;
    allowedRoles: UserRole[];
}

/**
 * Section definitions with their allowed roles
 */
export const ROUTE_SECTIONS: SectionConfig[] = [
    {
        id: "core",
        title: "Dashboards",
        allowedRoles: ALL_STAFF_ROLES,
    },
    {
        id: "desks",
        title: "Work Desks",
        allowedRoles: ALL_STAFF_ROLES,
    },
    {
        id: "academic",
        title: "Academics",
        allowedRoles: [...ALL_ADMIN_ROLES, ...STUDENT_SERVICES_ROLES],
    },
    {
        id: "student_services",
        title: "Students",
        allowedRoles: [
            ...SYSTEM_ADMIN_ROLES,
            ...STUDENT_SERVICES_ROLES,
            ...FINANCE_ROLES,
            UserRole.Dean,
            UserRole.AssociateDean,
            UserRole.DepartmentHead,
            UserRole.ProgramChair,
        ],
    },
    {
        id: "finance",
        title: "Finance",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...FINANCE_ROLES, UserRole.President, UserRole.VicePresident],
    },
    {
        id: "hr",
        title: "HR",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...HR_ROLES, UserRole.President, UserRole.VicePresident],
    },
    {
        id: "system",
        title: "System",
        allowedRoles: SYSTEM_ADMIN_ROLES,
    },
    {
        id: "library",
        title: "Library",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...STUDENT_SERVICES_ROLES],
    },
    {
        id: "inventory",
        title: "Inventory",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...IT_SUPPORT_ROLES],
    },
    {
        id: "support",
        title: "Support",
        allowedRoles: ALL_STAFF_ROLES,
    },
];

/**
 * All administrator routes organized by section
 */
export const ADMIN_ROUTES: AdminRoute[] = [
    // ============================================
    // CORE - Dashboards & Overview
    // ============================================
    {
        id: "admin-dashboard-overview",
        title: "Executive Overview",
        link: "/administrators/dashboard/overview",
        icon: <IconDashboard className="size-4" />,
        section: "core",
        exact: true,
    },
    {
        id: "admin-dashboard-enrollment",
        title: "Enrollment Analytics",
        link: "/administrators/dashboard/enrollment",
        icon: <IconChartBar className="size-4" />,
        section: "core",
        exact: true,
    },
    {
        id: "admin-dashboard-students",
        title: "Student Demographics",
        link: "/administrators/dashboard/students",
        icon: <IconUsers className="size-4" />,
        section: "core",
        exact: true,
    },
    {
        id: "admin-dashboard-operations",
        title: "Operations Command",
        link: "/administrators/dashboard/operations",
        icon: <IconShieldLock className="size-4" />,
        section: "core",
        exact: true,
    },
    {
        id: "admin-dashboard-finance",
        title: "Finance Desk",
        link: "/administrators/finance",
        icon: <IconCash className="size-4" />,
        section: "core",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...FINANCE_ROLES, UserRole.President, UserRole.VicePresident],
        exact: true,
    },
    {
        id: "admin-ai-chat",
        title: "AI Chat",
        icon: <AiCircleLogo className="size-4" />,
        link: "/administrators/ai",
        section: "core",
        badge: "Copilot",
        separator: true,
        allowedRoles: ALL_STAFF_ROLES,
    },
    {
        id: "admin-digital-library",
        title: "Digital Library",
        icon: <IconBooks className="size-4" />,
        link: libraryIndex.url(),
        section: "core",
        allowedRoles: ALL_STAFF_ROLES,
    },
    {
        id: "admin-notifications",
        title: "Notifications",
        icon: <IconBell className="size-4" />,
        link: "/administrators/notifications",
        section: "core",
    },
    {
        id: "admin-push-notifications",
        title: "Push Broadcasts",
        icon: <IconSparkles className="size-4" />,
        link: "/administrators/system-management/notifications",
        section: "core",
        requiredPermission: ["View:SystemManagementNotifications", "Update:SystemManagementNotifications"],
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...ACADEMIC_ADMIN_ROLES],
    },

    // ============================================
    // ACADEMIC MANAGEMENT
    // ============================================
    {
        id: "admin-classes",
        title: "Classes",
        icon: <IconSchool className="size-4" />,
        link: "/administrators/classes",
        section: "academic",
        requiredPermission: "ViewAny:Classes",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...ACADEMIC_ADMIN_ROLES, ...STUDENT_SERVICES_ROLES],
    },
    {
        id: "admin-scheduling-analytics",
        title: "Schedule",
        icon: <IconCalendarStats className="size-4" />,
        link: "/administrators/scheduling-analytics",
        section: "academic",
        requiredPermission: ["ViewAny:Classes", "View:Timetable"],
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...ACADEMIC_ADMIN_ROLES, UserRole.Registrar, UserRole.AssistantRegistrar],
    },
    {
        id: "admin-schedule-board",
        title: "Schedule Board",
        icon: <IconCalendarEvent className="size-4" />,
        link: "/administrators/schedule-board",
        section: "academic",
        requiredPermission: ["ViewAny:Classes", "View:Timetable"],
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...ACADEMIC_ADMIN_ROLES, UserRole.Registrar, UserRole.AssistantRegistrar],
    },
    {
        id: "admin-rooms",
        title: "Rooms",
        icon: <IconDoor className="size-4" />,
        link: "/administrators/rooms",
        section: "academic",
        requiredPermission: ["ViewAny:Room", "View:Room", "view_rooms", "manage_rooms"],
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...ACADEMIC_ADMIN_ROLES, UserRole.Registrar, UserRole.AssistantRegistrar],
    },
    {
        id: "admin-curriculum",
        title: "Curriculum",
        icon: <IconFileDescription className="size-4" />,
        link: "/administrators/curriculum",
        section: "academic",
        requiredPermission: ["ViewAny:Course", "ViewAny:Subject"],
        allowedRoles: [...SYSTEM_ADMIN_ROLES, UserRole.Dean, UserRole.AssociateDean, UserRole.DepartmentHead, UserRole.ProgramChair],
    },
    {
        id: "admin-faculty",
        title: "Faculty",
        icon: <IconUsers className="size-4" />,
        link: "/administrators/faculties",
        section: "academic",
        separator: true,
        requiredPermission: "ViewAny:Faculty",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...ACADEMIC_ADMIN_ROLES, ...HR_ROLES],
    },
    {
        id: "admin-academic-departments",
        title: "Departments",
        icon: <IconBuilding className="size-4" />,
        link: "/administrators/departments",
        section: "academic",
        requiredPermission: "ViewAny:Department",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...ACADEMIC_ADMIN_ROLES, ...HR_ROLES, UserRole.President, UserRole.VicePresident],
    },
    {
        id: "admin-academic-calendar",
        title: "Events & Calendar",
        icon: <IconCalendarEvent className="size-4" />,
        link: "/administrators/events",
        section: "academic",
        requiredPermission: "ViewAny:Event",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...ACADEMIC_ADMIN_ROLES, ...STUDENT_SERVICES_ROLES],
    },
    {
        id: "admin-grade-management",
        title: "Grades",
        icon: <IconClipboardCheck className="size-4" />,
        link: "/administrators/grades",
        section: "academic",
        disabled: true,
        disabledTooltip: "Grades & transcripts module coming soon",
        requiredPermission: "ViewAny:Student",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, UserRole.Registrar, UserRole.AssistantRegistrar, UserRole.Dean, UserRole.DepartmentHead],
    },

    // ============================================
    // STUDENT SERVICES
    // ============================================
    {
        id: "admin-students",
        title: "Records",
        icon: <IconUser className="size-4" />,
        link: "/administrators/students",
        section: "student_services",
        requiredPermission: "ViewAny:Student",
        subs: [
            {
                title: "Directory",
                link: "/administrators/students",
                icon: <IconUsers className="size-4" />,
            },
            {
                title: "Documents",
                link: "/administrators/students/documents",
                icon: <IconFileDescription className="size-4" />,
            },
            {
                title: "Alumni & Tracer",
                link: "/administrators/students?status=graduated",
                icon: <IconCertificate className="size-4" />,
            },
            {
                title: "Duplicates",
                link: "/administrators/students/duplicates",
                icon: <IconUser className="size-4" />,
            },
        ],
        allowedRoles: [
            ...SYSTEM_ADMIN_ROLES,
            ...STUDENT_SERVICES_ROLES,
            ...FINANCE_ROLES,
            UserRole.Dean,
            UserRole.DepartmentHead,
            UserRole.ProgramChair,
        ],
    },
    {
        id: "admin-enrollments",
        title: "Admissions",
        icon: <IconChecklist className="size-4" />,
        link: "/administrators/enrollments/applicants",
        section: "student_services",
        requiredPermission: "ViewAny:StudentEnrollment",
        subs: [
            {
                title: "Applicants",
                link: "/administrators/enrollments/applicants",
                icon: <IconUserPlus className="size-4" />,
            },
            {
                title: "Enrollments",
                link: "/administrators/enrollments",
                icon: <IconUsers className="size-4" />,
            },
        ],
        allowedRoles: [...SYSTEM_ADMIN_ROLES, UserRole.Registrar, UserRole.AssistantRegistrar, ...FINANCE_ROLES, UserRole.DepartmentHead],
    },
    {
        id: "admin-registrar-insights",
        title: "Registrar",
        icon: <IconChartBar className="size-4" />,
        link: "/administrators/registrar/analytics",
        section: "student_services",
        requiredPermission: "ViewAny:StudentEnrollment",
        subs: [
            {
                title: "Analytics",
                link: "/administrators/registrar/analytics",
                icon: <IconReportAnalytics className="size-4" />,
            },
            {
                title: "Reports",
                link: "/administrators/registrar/reports",
                icon: <IconFileAnalytics className="size-4" />,
            },
        ],
        allowedRoles: [...SYSTEM_ADMIN_ROLES, UserRole.Registrar, UserRole.AssistantRegistrar, ...FINANCE_ROLES, UserRole.DepartmentHead],
    },
    {
        id: "admin-document-requests",
        title: "Document Requests",
        icon: <IconCertificate className="size-4" />,
        link: "/administrators/document-requests",
        section: "student_services",
        requiredPermission: "ViewAny:Student",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, UserRole.Registrar, UserRole.AssistantRegistrar],
    },
    {
        id: "admin-student-clearance",
        title: "Clearance",
        icon: <IconUserCheck className="size-4" />,
        link: "/administrators/clearance",
        section: "student_services",
        disabled: true,
        disabledTooltip: "Clearance & compliance module coming soon",
        requiredPermission: "View:ManageStudentClearances",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...STUDENT_SERVICES_ROLES, ...FINANCE_ROLES],
    },
    {
        id: "admin-library",
        title: "Library",
        icon: <IconBooks className="size-4" />,
        link: "/administrators/library",
        section: "library",
        requiredPermission: ["ViewAny:Book", "ViewAny:Author", "ViewAny:Category", "ViewAny:BorrowRecord"],
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...STUDENT_SERVICES_ROLES],
        subs: [
            {
                title: "Overview",
                link: "/administrators/library",
                icon: <IconDashboard className="size-4" />,
            },
            {
                title: "Circulation Desk",
                link: "/administrators/library/circulation",
                icon: <IconQrcode className="size-4" />,
            },
            {
                title: "Books",
                link: "/administrators/library/books",
                icon: <IconBook className="size-4" />,
            },
            {
                title: "Authors",
                link: "/administrators/library/authors",
                icon: <IconUser className="size-4" />,
            },
            {
                title: "Categories",
                link: "/administrators/library/categories",
                icon: <IconChecklist className="size-4" />,
            },
            {
                title: "Loans",
                link: "/administrators/library/borrow-records",
                icon: <IconClipboardCheck className="size-4" />,
            },
            {
                title: "Holds & Waitlists",
                link: "/administrators/library/holds",
                icon: <IconChecklist className="size-4" />,
            },
            {
                title: "Policies",
                link: "/administrators/library/policies",
                icon: <IconGavel className="size-4" />,
            },
            {
                title: "Reading Lists",
                link: "/administrators/library/reading-lists",
                icon: <IconBooks className="size-4" />,
            },
            {
                title: "Research",
                link: "/administrators/library/research-papers",
                icon: <IconFileDescription className="size-4" />,
            },
            {
                title: "Tools & Stocktaking",
                link: "/administrators/library/tools",
                icon: <IconTools className="size-4" />,
            },
            {
                title: "Trash & Restore",
                link: "/administrators/library/trash",
                icon: <IconHistory className="size-4" />,
            },
        ],
    },
    {
        id: "admin-guidance",
        title: "Guidance",
        icon: <IconUserCircle className="size-4" />,
        link: "/administrators/guidance",
        section: "student_services",
        disabled: true,
        disabledTooltip: "Guidance & counseling module coming soon",
        requiredPermission: "ViewAny:Student",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, UserRole.GuidanceCounselor, UserRole.StudentAffairsOfficer],
    },
    {
        id: "admin-medical-records",
        title: "Health Records",
        icon: <IconMedicalCross className="size-4" />,
        link: "/administrators/medical-records",
        section: "student_services",
        disabled: true,
        disabledTooltip: "Health & medical records module coming soon",
        requiredPermission: "ViewAny:MedicalRecord",
        allowedRoles: SYSTEM_ADMIN_ROLES,
    },

    // ============================================
    // FINANCE & BILLING
    // ============================================
    {
        id: "admin-finance-overview",
        title: "Overview",
        icon: <IconChartBar className="size-4" />,
        link: "/administrators/finance",
        section: "finance",
        exact: true,
        requiredPermission: "View:Cashier",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...FINANCE_ROLES, UserRole.President, UserRole.VicePresident],
    },
    {
        id: "admin-invoices",
        title: "Billing",
        icon: <IconFileDescription className="size-4" />,
        link: "/administrators/finance/invoices",
        section: "finance",
        requiredPermission: "View:Cashier",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...FINANCE_ROLES],
    },
    {
        id: "admin-payments",
        title: "Payments",
        icon: <IconCash className="size-4" />,
        link: "/administrators/finance/payments",
        section: "finance",
        requiredPermission: "View:Cashier",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...FINANCE_ROLES, UserRole.Cashier],
    },
    {
        id: "admin-tuition-adjustments",
        title: "Adjustments",
        icon: <IconReceipt className="size-4" />,
        link: "/administrators/finance/tuition-adjustments",
        section: "finance",
        separator: true,
        requiredPermission: "view_tuition_fees",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...FINANCE_ROLES],
    },
    {
        id: "admin-tuition-update-requests",
        title: "Update Requests",
        icon: <IconReceipt className="size-4" />,
        link: "/administrators/finance/tuition-update-requests",
        section: "finance",
        requiredPermission: "view_tuition_fees",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...FINANCE_ROLES],
    },
    {
        id: "admin-financial-reports",
        title: "Reports",
        icon: <IconReportAnalytics className="size-4" />,
        link: "/administrators/finance/reports",
        section: "finance",
        separator: true,
        requiredPermission: "View:Cashier",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, UserRole.AccountingOfficer, UserRole.BursarOfficer, UserRole.President, UserRole.VicePresident],
    },
    {
        id: "admin-scholarships",
        title: "Scholarships",
        icon: <IconGavel className="size-4" />,
        link: "/administrators/scholarships",
        section: "finance",
        disabled: true,
        disabledTooltip: "Scholarships & financial aid module coming soon",
        requiredPermission: "View:ScholarshipStatsWidget",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...FINANCE_ROLES],
    },

    // ============================================
    // HUMAN RESOURCES & CAMPUS
    // ============================================
    {
        id: "admin-departments",
        title: "Departments",
        icon: <IconBuilding className="size-4" />,
        link: "/administrators/departments",
        section: "hr",
        requiredPermission: "ViewAny:Department",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...HR_ROLES, UserRole.President, UserRole.VicePresident],
    },
    {
        id: "admin-campus-rooms",
        title: "Rooms",
        icon: <IconDoor className="size-4" />,
        link: "/administrators/rooms",
        section: "hr",
        requiredPermission: ["ViewAny:Room", "View:Room", "view_rooms", "manage_rooms"],
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...ACADEMIC_ADMIN_ROLES, ...HR_ROLES, UserRole.Registrar, UserRole.AssistantRegistrar],
    },
    {
        id: "admin-hr-faculty",
        title: "Faculty & Staff",
        icon: <IconUsers className="size-4" />,
        link: "/administrators/faculties",
        section: "hr",
        separator: true,
        requiredPermission: "ViewAny:Faculty",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...ACADEMIC_ADMIN_ROLES, ...HR_ROLES],
    },
    {
        id: "admin-employees",
        title: "Employees",
        icon: <IconUsersGroup className="size-4" />,
        link: "/administrators/employees",
        section: "hr",
        disabled: true,
        disabledTooltip: "Employee directory module coming soon",
        requiredPermission: "ViewAny:Faculty",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...HR_ROLES],
    },
    {
        id: "admin-payroll",
        title: "Payroll",
        icon: <IconBriefcase className="size-4" />,
        link: "/administrators/payroll",
        section: "hr",
        disabled: true,
        disabledTooltip: "Payroll module coming soon",
        requiredPermission: "View:Cashier",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...HR_ROLES, ...FINANCE_ROLES],
    },

    // ============================================
    // SYSTEM ADMINISTRATION
    // ============================================
    {
        id: "admin-users",
        title: "Users",
        icon: <IconUsers className="size-4" />,
        link: "/administrators/users",
        section: "system",
        requiredPermission: "ViewAny:User",
        allowedRoles: SYSTEM_ADMIN_ROLES,
    },
    {
        id: "admin-roles",
        title: "Roles",
        icon: <IconShieldLock className="size-4" />,
        link: "/administrators/roles",
        section: "system",
        requiredPermission: "ViewAny:Role",
        allowedRoles: [UserRole.Developer, UserRole.SuperAdmin],
    },
    {
        id: "admin-audit-logs",
        title: "Audit Logs",
        icon: <IconHistory className="size-4" />,
        link: "/administrators/audit-logs",
        section: "system",
        requiredPermission: "ViewAny:Activity",
        allowedRoles: SYSTEM_ADMIN_ROLES,
    },
    {
        id: "admin-onboarding-features",
        title: "Features",
        icon: <IconSparkles className="size-4" />,
        link: "/administrators/feature-toggles",
        section: "system",
        separator: true,
        requiredPermission: "View:ModuleManager",
        allowedRoles: SYSTEM_ADMIN_ROLES,
        badge: "New",
    },
    {
        id: "admin-module-marketplace",
        title: "Extensions & Licenses",
        icon: <IconTools className="size-4" />,
        link: "/administrators/module-marketplace",
        section: "system",
        badge: "New",
        allowedRoles: SYSTEM_ADMIN_ROLES,
    },
    {
        id: "admin-inventory",
        title: "Assets",
        icon: <IconTools className="size-4" />,
        link: "/administrators/inventory",
        section: "inventory",
        requiredPermission: ["ViewAny:InventoryProduct", "ViewAny:InventoryBorrowing"],
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...IT_SUPPORT_ROLES],
        subs: [
            {
                title: "Overview",
                link: "/administrators/inventory",
                icon: <IconDashboard className="size-4" />,
            },
            {
                title: "Equipment",
                link: "/administrators/inventory/items?item_type=tool",
                icon: <IconChecklist className="size-4" />,
            },
            {
                title: "Devices",
                link: "/administrators/inventory/items?item_type=network",
                icon: <IconServer className="size-4" />,
            },
            {
                title: "Borrowing",
                link: "/administrators/inventory/borrowings",
                icon: <IconClipboardCheck className="size-4" />,
            },
        ],
    },
    {
        id: "admin-reports",
        title: "Reports",
        icon: <IconReportAnalytics className="size-4" />,
        link: "/administrators/reports",
        section: "system",
        disabled: true,
        disabledTooltip: "Institutional reports module coming soon",
        requiredPermission: "View:StudentAnalyticsStatsOverview",
        allowedRoles: SYSTEM_ADMIN_ROLES,
    },
    {
        id: "admin-system-health",
        title: "Monitoring",
        icon: <IconServer className="size-4" />,
        link: "/administrators/system-management/observability",
        section: "system",
        requiredPermission: [
            "View:SystemManagementObservability",
            "View:SystemManagementPulse",
            "View:SystemManagementLogRetention",
        ],
        allowedRoles: SYSTEM_ADMIN_ROLES,
        subs: [
            {
                title: "Observability Hub",
                link: "/administrators/system-management/observability",
                icon: <IconChartBar className="size-4" />,
            },
            {
                title: "System Health (Pulse)",
                link: "/administrators/system-management/pulse",
                icon: <IconServer className="size-4" />,
            },
            {
                title: "Logs & Retention",
                link: "/administrators/system-management/log-retention",
                icon: <IconHistory className="size-4" />,
            },
        ],
    },
    {
        id: "admin-approvals",
        title: "Approvals",
        icon: <IconFileAnalytics className="size-4" />,
        link: "/administrators/approvals",
        section: "system",
        disabled: true,
        disabledTooltip: "Approval workflows module coming soon",
        requiredPermission: "ViewAny:User",
        allowedRoles: SYSTEM_ADMIN_ROLES,
    },
    {
        id: "admin-system-management",
        title: "Settings",
        icon: <IconSettings className="size-4" />,
        link: "/administrators/system-management",
        section: "system",
        separator: true,
        requiredPermission: [
            "View:SystemManagementSchool",
            "Update:SystemManagementSchool",
            "View:SystemManagementEnrollmentPipeline",
            "Update:SystemManagementEnrollmentPipeline",
            "View:SystemManagementSeo",
            "Update:SystemManagementSeo",
            "View:SystemManagementAnalytics",
            "Update:SystemManagementAnalytics",
            "View:SystemManagementBrand",
            "Update:SystemManagementBrand",
            "View:SystemManagementSocialite",
            "Update:SystemManagementSocialite",
            "View:SystemManagementMail",
            "Update:SystemManagementMail",
            "View:SystemManagementNewsletter",
            "Update:SystemManagementNewsletter",
            "View:SystemManagementApi",
            "Update:SystemManagementApi",
            "View:SystemManagementNotifications",
            "Update:SystemManagementNotifications",
            "View:SystemManagementFinanceDocuments",
            "Update:SystemManagementFinanceDocuments",
            "View:SystemManagementGrading",
            "Update:SystemManagementGrading",
            "View:SystemManagementIdentifiers",
            "Update:SystemManagementIdentifiers",
            "View:SystemManagementPulse",
            "View:SystemManagementObservability",
            "Update:SystemManagementObservability",
            "View:SystemManagementLogRetention",
            "Update:SystemManagementLogRetention",
        ],
        allowedRoles: SYSTEM_ADMIN_ROLES,
    },

    // ============================================
    // SUPPORT
    // ============================================
    {
        id: "admin-help-tickets",
        title: "Tickets",
        icon: <IconHelp className="size-4" />,
        link: "/administrators/help-tickets",
        section: "support",
        allowedRoles: [...SYSTEM_ADMIN_ROLES, ...IT_SUPPORT_ROLES, UserRole.StudentAffairsOfficer],
    },
    {
        id: "admin-help",
        title: "Help",
        icon: <IconBook className="size-4" />,
        link: "/help",
        section: "support",
        separator: true,
    },
];

/**
 * Check if a role is a system administrator (has full access)
 */
function isSystemAdminRole(role: string): boolean {
    // Check against enum values string AND labels
    const systemAdminRoles: string[] = [
        UserRole.Developer,
        UserRole.SuperAdmin,
        UserRole.Admin,
        "admin",
        "super_admin",
        "developer",
        "System Administrator",
        "Super Administrator",
        "System Developer",
    ];

    return systemAdminRoles.includes(role);
}

/**
 * Check if user has the required permission(s) for a route
 */
export function hasRequiredPermission(userPermissions: string[], requiredPermission?: string | string[]): boolean {
    // No permission required = everyone has access
    if (!requiredPermission) {
        return true;
    }

    // Normalize to array
    const permissions = Array.isArray(requiredPermission) ? requiredPermission : [requiredPermission];

    // User needs at least one of the required permissions
    return permissions.some((perm) => userPermissions.includes(perm));
}

/**
 * Check if user matches the allowed roles for a route.
 */
export function hasAllowedRole(userRole: string, allowedRoles?: UserRole[]): boolean {
    if (!allowedRoles || allowedRoles.length === 0) {
        return true;
    }

    return allowedRoles.includes(userRole as UserRole);
}

/**
 * Check if a user can access a route.
 *
 * Permission-protected routes are permission-driven.
 * Role checks are only used for routes without an explicit permission.
 */
export function canAccessRoute(route: AdminRoute, userRole: string, userPermissions: string[] = []): boolean {
    if (isSystemAdminRole(userRole)) {
        return true;
    }

    if (route.requiredPermission) {
        return hasRequiredPermission(userPermissions, route.requiredPermission);
    }

    return hasAllowedRole(userRole, route.allowedRoles);
}

/**
 * Filter routes based on user role and permissions.
 *
 * Access is granted if ANY of these conditions are met:
 * 1. User is a system admin (developer, super_admin, admin) - full access
 * 2. Route declares requiredPermission and user has at least one of them (Spatie/Shield)
 * 3. Route has no requiredPermission and the user's role is in allowedRoles
 */
export function getRoutesForRole(userRole: string, userPermissions: string[] = []): AdminRoute[] {
    return ADMIN_ROUTES.filter((route) => canAccessRoute(route, userRole, userPermissions));
}

function resolveRouteIcon(icon?: AdminRouteIconKey): React.ReactNode | undefined {
    return icon ? ROUTE_ICON_MAP[icon] : undefined;
}

function hydrateModuleRoutes(moduleRoutes: ModuleAdminRoute[]): AdminRoute[] {
    return moduleRoutes
        .filter((route) => hasModuleBackedReactPage(route))
        .map((route) => ({
            id: route.id,
            title: route.title,
            link: route.link,
            section: route.section,
            icon: resolveRouteIcon(route.icon),
            badge: route.badge ?? undefined,
            requiredPermission: route.requiredPermission,
            allowedRoles: route.allowedRoles,
            separator: route.separator,
            moduleSource: route.module,
            subs: route.subs?.map((subRoute) => ({
                title: subRoute.title,
                link: subRoute.link,
                icon: resolveRouteIcon(subRoute.icon),
                disabled: subRoute.disabled,
                disabledTooltip: subRoute.disabledTooltip,
                badge: subRoute.badge ?? undefined,
            })),
        }));
}

function hasModuleBackedReactPage(route: ModuleAdminRoute): boolean {
    if (!route.module) {
        return true;
    }

    const explicitPage = route.inertiaPage?.trim();
    if (explicitPage) {
        return modulePageExists(Object.keys(MODULE_REACT_PAGES), route.module, explicitPage, route.modulePath);
    }

    const inferredPages = inferInertiaPagesFromLink(route.link);
    if (inferredPages.length === 0) {
        return false;
    }

    return inferredPages.some((page) => modulePageExists(Object.keys(MODULE_REACT_PAGES), route.module as string, page, route.modulePath));
}

function inferInertiaPagesFromLink(link: string): string[] {
    const normalized = link.replace(/^\/+/, "").replace(/\/+$/, "");
    if (normalized === "") {
        return [];
    }

    return [`${normalized}/index`, normalized];
}

/**
 * Helper to determine if a route is currently active.
 * Supports exact matching and prefix matching (for sub-routes).
 */
export function isRouteActive(currentUrl: string, routeLink: string, exact = false): boolean {
    if (!routeLink || routeLink === "#") {
        return false;
    }

    const cleanUrl = currentUrl.split("?")[0].replace(/\/+$/, "") || "/";
    const cleanLink = routeLink.split("?")[0].replace(/\/+$/, "") || "/";

    if (exact || cleanLink === "/") {
        return cleanUrl === cleanLink;
    }

    return cleanUrl === cleanLink || cleanUrl.startsWith(`${cleanLink}/`);
}

export function getResolvedAdminRoutes(moduleRoutes: ModuleAdminRoute[] = [], deskRoutes: ModuleAdminRoute[] = []): AdminRoute[] {
    const deduplicatedRoutes = new Map<string, AdminRoute>();

    // Desk entries are already permission-filtered by DashboardRegistry::navigationFor(), so
    // they need no requiredPermission here: hydrating them without one lets the sidebar show
    // them to exactly the people who can open them.
    for (const route of [...ADMIN_ROUTES, ...hydrateModuleRoutes(moduleRoutes), ...hydrateModuleRoutes(deskRoutes)]) {
        deduplicatedRoutes.set(route.id, route);
    }

    const deduplicatedLinks = new Map<string, AdminRoute>();

    for (const route of deduplicatedRoutes.values()) {
        const linkKey = `${route.section || "core"}:${route.link}`;
        if (!deduplicatedLinks.has(linkKey)) {
            deduplicatedLinks.set(linkKey, route);
        }
    }

    return [...deduplicatedLinks.values()];
}

export function getRoutesForRoleWithModules(
    userRole: string,
    userPermissions: string[] = [],
    moduleRoutes: ModuleAdminRoute[] = [],
    deskRoutes: ModuleAdminRoute[] = [],
): AdminRoute[] {
    return getResolvedAdminRoutes(moduleRoutes, deskRoutes).filter((route) => canAccessRoute(route, userRole, userPermissions));
}

/**
 * Get routes grouped by section for a specific role
 */
export function getGroupedRoutesForRole(userRole: string, userPermissions: string[] = []): Map<RouteSection, AdminRoute[]> {
    const routes = getRoutesForRole(userRole, userPermissions);
    const grouped = new Map<RouteSection, AdminRoute[]>();

    routes.forEach((route) => {
        const section = route.section || "core";
        const existing = grouped.get(section) || [];
        grouped.set(section, [...existing, route]);
    });

    return grouped;
}

/**
 * Get visible sections for a specific role
 */
export function getVisibleSections(userRole: string, userPermissions: string[] = []): SectionConfig[] {
    const groupedRoutes = getGroupedRoutesForRole(userRole, userPermissions);

    return ROUTE_SECTIONS.filter((section) => (groupedRoutes.get(section.id)?.length ?? 0) > 0);
}

/**
 * Get section title by ID
 */
export function getSectionTitle(sectionId: RouteSection): string {
    const section = ROUTE_SECTIONS.find((s) => s.id === sectionId);
    return section?.title || sectionId;
}
