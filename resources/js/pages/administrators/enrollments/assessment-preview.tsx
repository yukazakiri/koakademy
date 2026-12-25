/**
 * Assessment print preview.
 *
 * This page deliberately renders without the admin shell, so the command palette
 * is not mounted here: a search overlay has no place on a document that is about
 * to be printed.
 */
import { Button } from "@/components/ui/button";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Head, usePage } from "@inertiajs/react";
import { ArrowLeft, Download, Printer } from "lucide-react";
import { useCallback, useRef, useState } from "react";
import { route } from "ziggy-js";

// Paper sizes in mm (Philippines standard)
const PAPER_SIZES = {
    a4: {
        name: "A4 (210 x 297 mm)",
        width: 297,
        height: 210,
        cssWidth: "297mm",
        cssHeight: "210mm",
    },
    long: {
        name: 'Long Bond (8.5" x 13")',
        width: 330.2,
        height: 215.9,
        cssWidth: "330.2mm",
        cssHeight: "215.9mm",
    },
    short: {
        name: 'Short Bond (8.5" x 11")',
        width: 279.4,
        height: 215.9,
        cssWidth: "279.4mm",
        cssHeight: "215.9mm",
    },
} as const;

type PaperSize = keyof typeof PAPER_SIZES;

type DayKey = "monday" | "tuesday" | "wednesday" | "thursday" | "friday" | "saturday" | "sunday";

const DAY_LABELS: Record<DayKey, string> = {
    monday: "Mon",
    tuesday: "Tue",
    wednesday: "Wed",
    thursday: "Thu",
    friday: "Fri",
    saturday: "Sat",
    sunday: "Sun",
};

interface ScheduleEntry {
    time: string;
    section: string;
    room: string;
    delivery_mode?: string;
    is_online?: boolean;
    location?: string;
    label: string;
}

interface InstallmentRow {
    term: string;
    percentage: number;
    amount: number;
}

interface SignatoryRow {
    role: string;
    subtitle?: string;
    name?: string;
}

interface AssessmentData {
    student: {
        full_name: string;
        student_id: string;
        email?: string;
        course_code: string;
        course_title?: string;
        department?: string;
        year_level?: number | null;
        year_level_label?: string;
        scholarship?: string | null;
    };
    enrollment: {
        id?: number;
        document_number?: string;
        school_year: string;
        semester: number;
        semester_label: string;
        status?: string;
        is_official?: boolean;
        copy_label?: string;
    };
    subjects: Array<{
        code: string;
        title: string;
        units: number;
        lec_units?: number;
        lab_units?: number;
        section?: string;
        instructor?: string;
        is_modular: boolean;
        exclude_from_tuition?: boolean;
        lecture_fee: number;
        laboratory_fee: number;
        modular_fee?: number;
        schedule: {
            monday: ScheduleEntry[];
            tuesday: ScheduleEntry[];
            wednesday: ScheduleEntry[];
            thursday: ScheduleEntry[];
            friday: ScheduleEntry[];
            saturday: ScheduleEntry[];
            sunday?: ScheduleEntry[];
        };
    }>;
    has_sunday_schedule?: boolean;
    totals: {
        units: number;
        lec_units?: number;
        lab_units?: number;
        lecture: number;
        laboratory: number;
        modular_subjects: number;
        modular_fee: number;
        modular_fee_per_subject: number;
    };
    additional_fees: Array<{
        name: string;
        amount: number;
        is_required: boolean;
    }>;
    additional_fees_total: number;
    tuition: {
        total_lectures: number;
        total_laboratory: number;
        total_tuition?: number;
        total_miscelaneous_fees: number;
        modular_fee?: number;
        assessment_adjustment?: number;
        adjustment_note?: string | null;
        discount: number;
        discount_name?: string | null;
        discount_amount?: number;
        discount_scope?: "lecture_only" | "lecture_and_laboratory";
        downpayment: number;
        overall_tuition: number;
        total_paid?: number;
        total_balance: number;
        credit?: number;
        payment_status?: string;
        installments?: InstallmentRow[];
    } | null;
    total_amount: number;
    currency_code?: string;
    currency_symbol?: string;
    school: {
        name: string;
        tagline?: string | null;
        logo: string;
        logo_embedded?: string | null;
        contact: string;
        email: string;
        address: string;
    };
    signatories?: SignatoryRow[];
    generated_at: string;
}

interface PageProps {
    data: AssessmentData;
    enrollmentId: number;
    assessmentDownloadUrl?: string;
}

interface Branding {
    currency: string;
}

export default function AssessmentPreview({ data, enrollmentId, assessmentDownloadUrl }: PageProps) {
    const { props } = usePage<{ branding?: Branding }>();
    const currencyCode = data.currency_code || props.branding?.currency || "PHP";
    const currencySymbol = data.currency_symbol || (currencyCode === "USD" ? "$" : currencyCode === "EUR" ? "€" : "₱");

    const formatMoney = (amount: number | null | undefined) => {
        const value = Number(amount ?? 0);
        return `${currencySymbol}${value.toLocaleString("en-US", {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        })}`;
    };

    const formatSignedMoney = (amount: number | null | undefined) => {
        const value = Number(amount ?? 0);
        const prefix = value < 0 ? `-${currencySymbol}` : value > 0 ? `+${currencySymbol}` : currencySymbol;
        return `${prefix}${Math.abs(value).toLocaleString("en-US", {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        })}`;
    };

    const [paperSize, setPaperSize] = useState<PaperSize>("a4");
    const printRef = useRef<HTMLDivElement>(null);

    const handlePrint = useCallback(() => {
        window.print();
    }, []);

    const handleDownloadPdf = useCallback(() => {
        const downloadUrl =
            assessmentDownloadUrl ||
            route("administrators.enrollments.assessment-download", { enrollment: enrollmentId }, false);
        window.open(downloadUrl, "_blank", "noopener,noreferrer");
    }, [assessmentDownloadUrl, enrollmentId]);

    const handleBack = useCallback(() => {
        if (window.history.length > 1) {
            window.history.back();
        } else {
            window.location.href = route("administrators.enrollments.index");
        }
    }, []);

    const hasSunday = Boolean(data.has_sunday_schedule || data.subjects.some((subject) => (subject.schedule.sunday ?? []).length > 0));
    const daysOfWeek: readonly DayKey[] = hasSunday
        ? (["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"] as const)
        : (["monday", "tuesday", "wednesday", "thursday", "friday", "saturday"] as const);
    const dayColWidth = `${(80 / daysOfWeek.length).toFixed(3)}%`;
    const selectedPaper = PAPER_SIZES[paperSize];

    const isOfficial = Boolean(data.enrollment.is_official);
    const documentNumber = data.enrollment.document_number ?? "";
    const logoSrc = data.school.logo_embedded || data.school.logo;
    const netLecture = data.tuition?.total_lectures ?? data.totals.lecture;
    const netLab = data.tuition?.total_laboratory ?? data.totals.laboratory;
    const miscFee = data.tuition?.total_miscelaneous_fees ?? 0;
    const modularFee = data.totals.modular_fee ?? 0;
    const modularRate = data.totals.modular_fee_per_subject ?? 0;
    const hasUniformModularRate =
        data.totals.modular_subjects > 0 && Math.abs(Math.round(data.totals.modular_subjects * modularRate * 100) - Math.round(modularFee * 100)) < 1;
    const adjustment = Number(data.tuition?.assessment_adjustment ?? 0);
    const overallTuition = data.tuition?.overall_tuition ?? data.total_amount;
    const downpayment = Number(data.tuition?.downpayment ?? 0);
    const totalPaid = Number(data.tuition?.total_paid ?? 0);
    const balanceDue = Number(data.tuition?.total_balance ?? Math.max(0, overallTuition - totalPaid));
    const credit = Number(data.tuition?.credit ?? 0);
    const discountPercent = Number(data.tuition?.discount ?? 0);
    const discountAmount = Number(data.tuition?.discount_amount ?? 0);
    const discountScopeLabel = data.tuition?.discount_scope === "lecture_and_laboratory" ? "lecture & lab" : "lecture only";
    const paymentStatus = data.tuition?.payment_status ?? (balanceDue <= 0.009 ? "Paid" : totalPaid > 0 ? "Partially Paid" : "Pending");
    const paymentPillClass = balanceDue <= 0.009 ? "payment-status-paid" : totalPaid > 0 ? "payment-status-partial" : "payment-status-pending";
    const installments = data.tuition?.installments ?? [];
    const signatories: SignatoryRow[] =
        data.signatories && data.signatories.length > 0
            ? data.signatories
            : [{ role: "Assessed By" }, { role: "Student Signature", name: data.student.full_name }, { role: "Registrar" }, { role: "Cashier" }];
    const sigRows: SignatoryRow[][] = [];
    for (let i = 0; i < signatories.length; i += 2) {
        sigRows.push(signatories.slice(i, i + 2));
    }

    // Generate isolated document styles matching assesment-form.blade.php 1-to-1
    const documentStyles = `
    .assessment-doc,
    .assessment-doc * {
      all: revert;
      box-sizing: border-box;
      -webkit-print-color-adjust: exact !important;
      print-color-adjust: exact !important;
    }

    .assessment-doc {
      font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif !important;
      font-size: 6.8pt !important;
      line-height: 1.2 !important;
      color: #111827 !important;
      background-color: #ffffff !important;
      -webkit-font-smoothing: antialiased;
      -moz-osx-font-smoothing: grayscale;
      position: relative;
      overflow: visible;
    }

    .assessment-doc h1,
    .assessment-doc h2,
    .assessment-doc h3,
    .assessment-doc p,
    .assessment-doc span,
    .assessment-doc td,
    .assessment-doc th,
    .assessment-doc strong,
    .assessment-doc div {
      color: #111827 !important;
      margin: 0;
      padding: 0;
    }

    .assessment-doc strong {
      font-weight: 700 !important;
    }

    .assessment-doc .tabular {
      font-variant-numeric: tabular-nums;
    }

    /* Header */
    .assessment-doc .doc-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 8px;
      margin-bottom: 6px;
      padding-bottom: 5px;
      border-bottom: 1.5px solid #111827;
      width: 100%;
    }

    .assessment-doc .doc-header-logo {
      width: 150px;
      flex: 0 0 150px;
      display: flex;
      align-items: center;
    }

    .assessment-doc .doc-header-logo img {
      width: 42px;
      height: 42px;
      object-fit: contain;
    }

    .assessment-doc .doc-header-text {
      text-align: center;
      flex: 1;
    }

    .assessment-doc .doc-header h1 {
      font-size: 11pt !important;
      font-weight: 700 !important;
      margin: 0 0 1px 0 !important;
      text-transform: uppercase;
      letter-spacing: 0.3px;
    }

    .assessment-doc .doc-header .school-info {
      font-size: 6.2pt !important;
      color: #374151 !important;
      margin: 0 0 2px 0 !important;
    }

    .assessment-doc .doc-header .doc-title {
      font-size: 9pt !important;
      font-weight: 700 !important;
      text-transform: uppercase;
      letter-spacing: 0.6px;
    }

    .assessment-doc .doc-header-status {
      width: 150px;
      flex: 0 0 150px;
      text-align: right;
    }

    .assessment-doc .status-badge {
      display: inline-block;
      white-space: nowrap;
      padding: 2px 6px;
      border-radius: 3px;
      font-size: 5.8pt !important;
      font-weight: 700 !important;
      text-transform: uppercase;
      letter-spacing: 0.4px;
      border: 1px solid #1e40af;
    }

    .assessment-doc .status-badge-official {
      background-color: #dcfce7 !important;
      color: #166534 !important;
      border-color: #16a34a !important;
    }

    .assessment-doc .status-badge-preliminary {
      background-color: #fef3c7 !important;
      color: #92400e !important;
      border-color: #d97706 !important;
    }

    .assessment-doc .ref-meta {
      margin-top: 3px;
      color: #4b5563 !important;
      font-size: 5.6pt !important;
      line-height: 1.25;
    }

    /* Student Info Box */
    .assessment-doc .student-info {
      background-color: #f3f4f6 !important;
      padding: 5px 7px;
      border-radius: 3px;
      font-size: 6.5pt !important;
      margin-bottom: 6px;
      border: 1px solid #d1d5db;
      width: 100%;
    }

    .assessment-doc .student-info p {
      margin-bottom: 1.5px !important;
      color: #111827 !important;
    }

    .assessment-doc .student-info p:last-child {
      margin-bottom: 0 !important;
    }

    /* Tables */
    .assessment-doc table {
      width: 100%;
      border-collapse: collapse;
      font-size: 6.3pt !important;
      margin-bottom: 6px;
      table-layout: fixed;
    }

    .assessment-doc table th {
      background-color: #1e40af !important;
      color: #ffffff !important;
      font-weight: 700 !important;
      font-size: 6.1pt !important;
      padding: 3px 4px !important;
      text-align: left;
      border: 1px solid #1e3a8a !important;
      overflow-wrap: anywhere;
      white-space: normal;
    }

    .assessment-doc table th.text-center {
      text-align: center !important;
    }

    .assessment-doc table th.text-right {
      text-align: right !important;
    }

    .assessment-doc table td {
      padding: 2.5px 4px !important;
      border: 1px solid #d1d5db !important;
      color: #111827 !important;
      background-color: #ffffff !important;
      vertical-align: top;
      overflow-wrap: anywhere;
      white-space: normal;
    }

    .assessment-doc table td.text-center {
      text-align: center !important;
    }

    .assessment-doc table td.text-right {
      text-align: right !important;
    }

    .assessment-doc .subjects-table .code-column { width: 14%; }
    .assessment-doc .subjects-table .title-column { width: 38%; }
    .assessment-doc .subjects-table .type-column { width: 11%; }
    .assessment-doc .subjects-table .units-column { width: 9%; }
    .assessment-doc .subjects-table .fee-column { width: 14%; }

    .assessment-doc .subject-submeta {
      display: block;
      margin-top: 1px !important;
      color: #4b5563 !important;
      font-size: 5.4pt !important;
    }

    .assessment-doc table tr.total-row td {
      background-color: #e5e7eb !important;
      font-weight: 700 !important;
    }

    .assessment-doc table tr.modular-note td {
      background-color: #faf5ff !important;
      color: #6b21a8 !important;
      font-size: 5.8pt !important;
      font-style: italic;
    }

    /* Schedule table */
    .assessment-doc .schedule-table {
      font-size: 5.7pt !important;
    }

    .assessment-doc .schedule-table th {
      font-size: 5.8pt !important;
    }

    .assessment-doc .schedule-table td {
      font-size: 5.6pt !important;
      padding: 2.5px 3.5px !important;
    }

    .assessment-doc .schedule-table .subject-col {
      width: 20% !important;
    }

    .assessment-doc .schedule-cell-filled {
      background-color: #dbeafe !important;
    }

    .assessment-doc .schedule-subject-code {
      display: block;
      font-weight: 700 !important;
      line-height: 1.15 !important;
    }

    .assessment-doc .schedule-subject-title {
      display: block;
      margin-top: 1px !important;
      color: #374151 !important;
      line-height: 1.15 !important;
    }

    .assessment-doc .schedule-entry {
      padding: 1.5px 0 !important;
      border-bottom: 1px solid #bfdbfe !important;
      text-align: left !important;
    }

    .assessment-doc .schedule-entry:last-child {
      border-bottom: 0 !important;
    }

    .assessment-doc .schedule-time,
    .assessment-doc .schedule-section,
    .assessment-doc .schedule-room {
      display: block !important;
      line-height: 1.15 !important;
      white-space: normal !important;
      overflow-wrap: anywhere !important;
    }

    .assessment-doc .schedule-time {
      font-weight: 700 !important;
    }

    .assessment-doc .schedule-room {
      margin-top: 1px !important;
      color: #1e3a8a !important;
      font-weight: 600 !important;
    }

    /* Badges */
    .assessment-doc .badge-modular {
      background-color: #e9d5ff !important;
      color: #6b21a8 !important;
      padding: 1px 4px;
      border-radius: 3px;
      font-size: 5.6pt !important;
      font-weight: 700 !important;
      display: inline-block;
    }

    .assessment-doc .badge-excluded {
      background-color: #ffedd5 !important;
      color: #9a3412 !important;
      padding: 1px 4px;
      border-radius: 3px;
      font-size: 5.6pt !important;
      font-weight: 700 !important;
      display: inline-block;
    }

    .assessment-doc .badge-regular {
      color: #6b7280 !important;
      font-size: 5.6pt !important;
    }

    /* Right column - Fees breakdown */
    .assessment-doc .fees-column {
      border-left: 1.5px solid #d1d5db;
      padding-left: 7px;
    }

    .assessment-doc .fees-section {
      background-color: #f9fafb !important;
      padding: 6px;
      border-radius: 3px;
      border: 1px solid #d1d5db;
    }

    .assessment-doc .fees-section h2 {
      font-size: 8pt !important;
      font-weight: 700 !important;
      color: #111827 !important;
      border-bottom: 2px solid #1e40af;
      padding-bottom: 3px;
      margin-bottom: 6px !important;
    }

    .assessment-doc .fee-box {
      background-color: #ffffff !important;
      padding: 5px 6px;
      border-radius: 3px;
      border: 1px solid #d1d5db;
      margin-bottom: 5px;
      font-size: 6.2pt !important;
      width: 100%;
    }

    .assessment-doc .summary-box {
      background-color: #eff6ff !important;
      padding: 5px 6px;
      border-radius: 3px;
      border: 1.5px solid #93c5fd;
      margin-bottom: 5px;
      font-size: 6.2pt !important;
      width: 100%;
    }

    .assessment-doc .fee-box-title {
      font-weight: 700 !important;
      margin-bottom: 3px !important;
      color: #111827 !important;
      font-size: 6.6pt !important;
      border-bottom: 1px solid #e5e7eb;
      padding-bottom: 2px;
    }

    .assessment-doc .summary-box .fee-box-title {
      border-bottom-color: #bfdbfe;
    }

    .assessment-doc .kv-table {
      width: 100%;
      margin: 0 !important;
      border-collapse: collapse;
    }

    .assessment-doc .kv-table td {
      padding: 1px 0 !important;
      border: 0 !important;
      background: transparent !important;
      font-size: 6.1pt !important;
      vertical-align: top;
    }

    .assessment-doc .kv-table td.val {
      text-align: right !important;
      white-space: nowrap !important;
      font-variant-numeric: tabular-nums;
      width: 42%;
    }

    .assessment-doc .kv-table tr.divider-row td {
      padding-top: 3px !important;
      border-top: 1px solid #d1d5db !important;
      font-weight: 700 !important;
    }

    .assessment-doc .summary-box .kv-table tr.grand-total-row td {
      padding-top: 3px !important;
      border-top: 1.5px solid #3b82f6 !important;
      font-weight: 700 !important;
      font-size: 6.5pt !important;
    }

    .assessment-doc .kv-table tr.balance-row td {
      padding-top: 2px !important;
      color: #1e40af !important;
      font-size: 7.5pt !important;
      font-weight: 700 !important;
    }

    .assessment-doc .kv-table tr.credit-row td {
      padding-top: 2px !important;
      color: #166534 !important;
      font-size: 7pt !important;
      font-weight: 700 !important;
    }

    .assessment-doc .discount-text,
    .assessment-doc .discount-text td {
      color: #166534 !important;
    }

    .assessment-doc .modular-text,
    .assessment-doc .modular-text td {
      color: #6b21a8 !important;
    }

    .assessment-doc .sub-note {
      display: block;
      color: #4b5563 !important;
      font-size: 5.3pt !important;
      font-weight: 400 !important;
    }

    .assessment-doc .required-tag {
      color: #dc2626 !important;
      font-size: 5.4pt !important;
      font-weight: 600 !important;
      margin-left: 3px;
    }

    .assessment-doc .payment-status-pill {
      margin-top: 4px;
      padding: 2px 5px;
      border-radius: 3px;
      text-align: center;
      font-size: 5.8pt !important;
      font-weight: 700 !important;
      text-transform: uppercase;
      letter-spacing: 0.4px;
    }

    .assessment-doc .payment-status-paid {
      background-color: #dcfce7 !important;
      color: #166534 !important;
      border: 1px solid #86efac;
    }

    .assessment-doc .payment-status-partial {
      background-color: #fef3c7 !important;
      color: #92400e !important;
      border: 1px solid #fcd34d;
    }

    .assessment-doc .payment-status-pending {
      background-color: #fee2e2 !important;
      color: #991b1b !important;
      border: 1px solid #fca5a5;
    }

    /* Signatures */
    .assessment-doc .signatures {
      margin-top: 7px !important;
      margin-bottom: 0 !important;
      width: 100%;
      border-collapse: collapse;
    }

    .assessment-doc .signatures td {
      border: 0 !important;
      background: transparent !important;
      padding: 0 6px 8px 0 !important;
      width: 50%;
      vertical-align: top;
    }

    .assessment-doc .signatures td:nth-child(2n) {
      padding-right: 0 !important;
      padding-left: 6px !important;
    }

    .assessment-doc .signature-line-bar {
      height: 14px;
      border-bottom: 1px solid #111827;
      margin-bottom: 2px;
    }

    .assessment-doc .signature-label {
      color: #374151 !important;
      font-size: 5.6pt !important;
      font-weight: 600 !important;
    }

    .assessment-doc .signature-person {
      color: #111827 !important;
      font-size: 5.5pt !important;
      font-weight: 700 !important;
    }

    /* Layout */
    .assessment-doc .two-column {
      display: flex;
      gap: 7px;
      width: 100%;
      flex-direction: row;
    }

    .assessment-doc .left-column {
      flex: 0 0 69%;
      width: 69%;
      max-width: 69%;
    }

    .assessment-doc .right-column {
      flex: 0 0 31%;
      width: 31%;
      max-width: 31%;
    }

    /* ==========================================
       PRINT STYLES (multi-page safe)
       ========================================== */
    @media print {
      @page {
        size: ${selectedPaper.cssWidth} ${selectedPaper.cssHeight};
        margin: 8mm;
      }

      html,
      body {
        height: auto !important;
        overflow: visible !important;
        background: #ffffff !important;
        margin: 0 !important;
        padding: 0 !important;
      }

      .print-wrapper {
        position: static !important;
        display: block !important;
        width: 100% !important;
        height: auto !important;
        min-height: 0 !important;
        overflow: visible !important;
        background: #ffffff !important;
        margin: 0 !important;
        padding: 0 !important;
      }

      .assessment-doc {
        display: block !important;
        width: 100% !important;
        min-height: 0 !important;
        padding: 0 !important;
        margin: 0 !important;
        background: #ffffff !important;
        position: static !important;
        box-shadow: none !important;
        border: none !important;
        transform: none !important;
        overflow: visible !important;
      }

      .no-print {
        display: none !important;
      }

      .assessment-doc .two-column {
        display: flex !important;
        flex-direction: row !important;
        gap: 7px !important;
        width: 100% !important;
      }

      .assessment-doc .left-column {
        width: 69% !important;
        flex: 0 0 69% !important;
      }

      .assessment-doc .right-column {
        width: 31% !important;
        flex: 0 0 31% !important;
      }

      .assessment-doc .fee-box,
      .assessment-doc .summary-box,
      .assessment-doc .student-info,
      .assessment-doc .signatures {
        break-inside: avoid !important;
        page-break-inside: avoid !important;
      }
    }
  `;

    return (
        <>
            <Head title={`Assessment - ${data.student.full_name}`} />

            <style dangerouslySetInnerHTML={{ __html: documentStyles }} />

            <div className="print-wrapper flex min-h-screen items-start justify-center overflow-auto bg-[#525659] py-8">
                {/* Print Controls - Hidden when printing */}
                <div className="no-print fixed top-4 right-4 z-50 flex items-center gap-2 rounded-lg border border-gray-200 bg-white p-2 shadow-lg">
                    <div className="flex items-center gap-2">
                        <span className="text-xs text-gray-600">Paper:</span>
                        <Select value={paperSize} onValueChange={(v) => setPaperSize(v as PaperSize)}>
                            <SelectTrigger className="h-8 w-[180px] text-xs">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {Object.entries(PAPER_SIZES).map(([key, { name }]) => (
                                    <SelectItem key={key} value={key} className="text-xs">
                                        {name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <Button variant="outline" size="sm" onClick={handleBack} className="h-8">
                        <ArrowLeft className="mr-1 h-3 w-3" />
                        Back
                    </Button>
                    <Button variant="outline" size="sm" onClick={handleDownloadPdf} className="h-8">
                        <Download className="mr-1 h-3 w-3" />
                        Download PDF
                    </Button>
                    <Button size="sm" onClick={handlePrint} className="h-8 bg-black text-white hover:bg-gray-800">
                        <Printer className="mr-1 h-3 w-3" />
                        Print
                    </Button>
                </div>

                {/* Document Preview Container */}
                <div className="no-print-label relative">
                    <div className="no-print absolute -top-6 left-0 text-[10px] font-medium text-white/70">Previewing: {selectedPaper.name}</div>

                    <div
                        ref={printRef}
                        className="assessment-doc"
                        style={{
                            width: selectedPaper.cssWidth,
                            minHeight: selectedPaper.cssHeight,
                            padding: "8mm",
                            boxShadow: "0 25px 50px -12px rgba(0, 0, 0, 0.5)",
                        }}
                    >
                        {/* Document Header */}
                        <div className="doc-header">
                            <div className="doc-header-logo">{logoSrc && <img src={logoSrc} alt="School Logo" />}</div>
                            <div className="doc-header-text">
                                <h1>{data.school.name}</h1>
                                <p className="school-info">
                                    {data.school.address}
                                    {data.school.contact && `${data.school.address ? " | " : ""}Tel: ${data.school.contact}`}
                                    {data.school.email && `${data.school.address || data.school.contact ? " | " : ""}Email: ${data.school.email}`}
                                </p>
                                <p className="doc-title">Assessment Form</p>
                            </div>
                            <div className="doc-header-status">
                                <span className={`status-badge ${isOfficial ? "status-badge-official" : "status-badge-preliminary"}`}>
                                    {isOfficial ? "Official Assessment" : "Preliminary Assessment"}
                                </span>
                                {documentNumber && <div className="ref-meta">{documentNumber}</div>}
                            </div>
                        </div>

                        {/* Two Column Layout */}
                        <div className="two-column">
                            {/* Left Column - Subjects & Schedule */}
                            <div className="left-column">
                                <div className="student-info">
                                    <p>
                                        <strong>Course:</strong> {data.student.course_code}
                                        {data.student.course_title && ` — ${data.student.course_title}`}
                                        {data.student.year_level_label && (
                                            <>
                                                {" | "}
                                                <strong>Year Level:</strong> {data.student.year_level_label}
                                            </>
                                        )}
                                    </p>
                                    <p>
                                        <strong>Full Name:</strong> {data.student.full_name} | <strong>ID:</strong> {data.student.student_id}
                                        {data.student.scholarship && (
                                            <>
                                                {" | "}
                                                <strong>Scholarship:</strong> {data.student.scholarship}
                                            </>
                                        )}
                                    </p>
                                    <p>
                                        <strong>Semester/School Year:</strong> {data.enrollment.semester_label} {data.enrollment.school_year}
                                        {" | "}
                                        <strong>Date Generated:</strong> {data.generated_at}
                                    </p>
                                </div>

                                {/* Subjects Table */}
                                <table className="subjects-table">
                                    <thead>
                                        <tr>
                                            <th className="code-column">Code</th>
                                            <th className="title-column">Subject Title</th>
                                            <th className="type-column text-center">Type</th>
                                            <th className="units-column text-center">Units</th>
                                            <th className="fee-column text-right">Lec Fee</th>
                                            <th className="fee-column text-right">Lab Fee</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.subjects.map((subject, idx) => {
                                            const lecU = subject.lec_units ?? 0;
                                            const labU = subject.lab_units ?? 0;
                                            return (
                                                <tr key={idx}>
                                                    <td>
                                                        <strong>{subject.code}</strong>
                                                    </td>
                                                    <td>
                                                        {subject.title}
                                                        {(subject.section || subject.instructor) && (
                                                            <span className="subject-submeta">
                                                                {subject.section && `Sec: ${subject.section}`}
                                                                {subject.section && subject.instructor && " · "}
                                                                {subject.instructor}
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="text-center">
                                                        {subject.exclude_from_tuition ? (
                                                            <span className="badge-excluded">Excluded</span>
                                                        ) : subject.is_modular ? (
                                                            <span className="badge-modular">Modular</span>
                                                        ) : (
                                                            <span className="badge-regular">Regular</span>
                                                        )}
                                                    </td>
                                                    <td className="tabular text-center">
                                                        {subject.units}
                                                        {(lecU > 0 || labU > 0) && (
                                                            <span className="subject-submeta">
                                                                ({lecU}/{labU})
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="tabular text-right">{formatMoney(subject.lecture_fee)}</td>
                                                    <td className="tabular text-right">{formatMoney(subject.laboratory_fee)}</td>
                                                </tr>
                                            );
                                        })}
                                        <tr className="total-row">
                                            <td colSpan={3}>
                                                <strong>
                                                    TOTAL ({data.subjects.length} {data.subjects.length === 1 ? "Subject" : "Subjects"})
                                                </strong>
                                            </td>
                                            <td className="tabular text-center">
                                                <strong>{data.totals.units}</strong>
                                            </td>
                                            <td className="tabular text-right">
                                                <strong>{formatMoney(data.totals.lecture)}</strong>
                                            </td>
                                            <td className="tabular text-right">
                                                <strong>{formatMoney(data.totals.laboratory)}</strong>
                                            </td>
                                        </tr>
                                        {data.totals.modular_subjects > 0 && (
                                            <tr className="modular-note">
                                                <td colSpan={6}>
                                                    {hasUniformModularRate
                                                        ? `* ${data.totals.modular_subjects} Modular Subject(s) @ ${formatMoney(modularRate)} each = ${formatMoney(modularFee)}`
                                                        : `* ${data.totals.modular_subjects} Modular Subject(s) = ${formatMoney(modularFee)}`}
                                                </td>
                                            </tr>
                                        )}
                                    </tbody>
                                </table>

                                {/* Class Schedule Table */}
                                <table className="schedule-table">
                                    <thead>
                                        <tr>
                                            <th className="subject-col">Subject</th>
                                            {daysOfWeek.map((day) => (
                                                <th key={day} className="text-center" style={{ width: dayColWidth }}>
                                                    {DAY_LABELS[day]}
                                                </th>
                                            ))}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.subjects.map((subject, idx) => (
                                            <tr key={idx}>
                                                <td>
                                                    <span className="schedule-subject-code">{subject.code}</span>
                                                    <span className="schedule-subject-title">{subject.title}</span>
                                                </td>
                                                {daysOfWeek.map((day) => {
                                                    const entries = subject.schedule[day] ?? [];

                                                    return (
                                                        <td key={day} className={entries.length > 0 ? "schedule-cell-filled" : "text-center"}>
                                                            {entries.length > 0
                                                                ? entries.map((entry, entryIndex) => {
                                                                      const location =
                                                                          entry.location ||
                                                                          (entry.is_online ? entry.room || "Online" : `Room: ${entry.room}`);
                                                                      return (
                                                                          <div key={`${day}-${entryIndex}`} className="schedule-entry">
                                                                              <span className="schedule-time">{entry.time}</span>
                                                                              {entry.section && (
                                                                                  <span className="schedule-section">Sec: {entry.section}</span>
                                                                              )}
                                                                              <span className="schedule-room">{location}</span>
                                                                          </div>
                                                                      );
                                                                  })
                                                                : "-"}
                                                        </td>
                                                    );
                                                })}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            {/* Right Column - Fee Breakdown */}
                            <div className="right-column fees-column">
                                <div className="fees-section">
                                    <h2>Breakdown of Fees</h2>

                                    {/* Tuition Fee Details */}
                                    <div className="fee-box">
                                        <p className="fee-box-title">Tuition Fee Details</p>
                                        <table className="kv-table">
                                            <tbody>
                                                <tr>
                                                    <td>Sub-Total (Tuition)</td>
                                                    <td className="val">{formatMoney(data.totals.lecture)}</td>
                                                </tr>
                                                <tr className={discountPercent > 0 ? "discount-text" : undefined}>
                                                    <td>
                                                        Discount ({discountPercent}%)
                                                        <span className="sub-note">
                                                            {data.tuition?.discount_name ? `${data.tuition.discount_name} · ` : ""}
                                                            {discountScopeLabel}
                                                        </span>
                                                    </td>
                                                    <td className="val">{discountAmount > 0 ? `-${formatMoney(discountAmount)}` : formatMoney(0)}</td>
                                                </tr>
                                                <tr className="divider-row">
                                                    <td>Total Tuition</td>
                                                    <td className="val">{formatMoney(netLecture)}</td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>

                                    {/* Additional Fees */}
                                    <div className="fee-box">
                                        <p className="fee-box-title">Additional Fees</p>
                                        <table className="kv-table">
                                            <tbody>
                                                <tr>
                                                    <td>Laboratory Fee</td>
                                                    <td className="val">{formatMoney(netLab)}</td>
                                                </tr>
                                                <tr>
                                                    <td>Miscellaneous Fee</td>
                                                    <td className="val">{formatMoney(miscFee)}</td>
                                                </tr>
                                                {data.totals.modular_subjects > 0 && (
                                                    <tr className="modular-text">
                                                        <td>
                                                            {hasUniformModularRate
                                                                ? `Modular Fee (${data.totals.modular_subjects} × ${formatMoney(modularRate)})`
                                                                : `Modular Fee (${data.totals.modular_subjects} ${data.totals.modular_subjects === 1 ? "subject" : "subjects"})`}
                                                        </td>
                                                        <td className="val">{formatMoney(modularFee)}</td>
                                                    </tr>
                                                )}
                                                {data.additional_fees.map((fee, idx) => (
                                                    <tr key={idx}>
                                                        <td>
                                                            {fee.name}
                                                            {fee.is_required && <span className="required-tag">(Required)</span>}
                                                        </td>
                                                        <td className="val">{formatMoney(fee.amount)}</td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>

                                    {/* Payment Summary */}
                                    <div className="summary-box">
                                        <p className="fee-box-title">Payment Summary</p>
                                        <table className="kv-table">
                                            <tbody>
                                                <tr>
                                                    <td>Tuition Fee</td>
                                                    <td className="val">{formatMoney(netLecture)}</td>
                                                </tr>
                                                <tr>
                                                    <td>Laboratory Fee</td>
                                                    <td className="val">{formatMoney(netLab)}</td>
                                                </tr>
                                                <tr>
                                                    <td>Miscellaneous Fee</td>
                                                    <td className="val">{formatMoney(miscFee)}</td>
                                                </tr>
                                                {modularFee > 0 && (
                                                    <tr className="modular-text">
                                                        <td>Modular Fee ({data.totals.modular_subjects})</td>
                                                        <td className="val">{formatMoney(modularFee)}</td>
                                                    </tr>
                                                )}
                                                {data.additional_fees_total > 0 && (
                                                    <tr>
                                                        <td>Additional Fees</td>
                                                        <td className="val">{formatMoney(data.additional_fees_total)}</td>
                                                    </tr>
                                                )}
                                                {Math.abs(adjustment) > 0.00001 && (
                                                    <tr>
                                                        <td>
                                                            Finance Adjustment
                                                            {data.tuition?.adjustment_note && (
                                                                <span className="sub-note">{data.tuition.adjustment_note}</span>
                                                            )}
                                                        </td>
                                                        <td className="val">{formatSignedMoney(adjustment)}</td>
                                                    </tr>
                                                )}
                                                <tr className="grand-total-row">
                                                    <td>Total Amount</td>
                                                    <td className="val">{formatMoney(overallTuition)}</td>
                                                </tr>
                                                <tr>
                                                    <td>Downpayment</td>
                                                    <td className="val">{formatMoney(downpayment)}</td>
                                                </tr>
                                                {totalPaid > 0 && Math.abs(totalPaid - downpayment) > 0.009 && (
                                                    <tr>
                                                        <td>Total Payments Posted</td>
                                                        <td className="val">{formatMoney(totalPaid)}</td>
                                                    </tr>
                                                )}
                                                <tr className="balance-row">
                                                    <td>Balance</td>
                                                    <td className="val">{formatMoney(balanceDue)}</td>
                                                </tr>
                                                {credit > 0.009 && (
                                                    <tr className="credit-row">
                                                        <td>Credit Balance</td>
                                                        <td className="val">{formatMoney(credit)}</td>
                                                    </tr>
                                                )}
                                            </tbody>
                                        </table>

                                        <div className={`payment-status-pill ${paymentPillClass}`}>{paymentStatus}</div>
                                    </div>

                                    {/* Payment Schedule */}
                                    {installments.length > 0 && (
                                        <div className="fee-box">
                                            <p className="fee-box-title">Payment Schedule</p>
                                            <table className="kv-table">
                                                <tbody>
                                                    {installments.map((inst, idx) => (
                                                        <tr key={idx}>
                                                            <td>
                                                                {inst.term} ({inst.percentage}%)
                                                            </td>
                                                            <td className="val">{formatMoney(inst.amount)}</td>
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                    )}

                                    {/* Signature Lines */}
                                    <table className="signatures">
                                        <tbody>
                                            {sigRows.map((pair, rowIdx) => (
                                                <tr key={rowIdx}>
                                                    {pair.map((sig, colIdx) => (
                                                        <td key={colIdx}>
                                                            <div className="signature-line-bar" />
                                                            {sig.name && <p className="signature-person">{sig.name}</p>}
                                                            <p className="signature-label">{sig.role}</p>
                                                        </td>
                                                    ))}
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </>
    );
}
