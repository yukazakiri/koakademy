export type SubjectFeeQuote = {
    lecture_fee: number;
    laboratory_fee: number;
    modular_fee: number;
};

export type ContinuingBillingPolicy = {
    runtime?: "legacy" | "policy_v1" | string;
    lecture_fee_basis?: "combined_units" | "lecture_units" | string;
    laboratory_fee_basis?: "flat_subject" | "lab_units" | string;
    nstp_code_marker?: string;
    nstp_lecture_multiplier?: number;
    modular_laboratory_multiplier?: number;
    modular_fee?: number;
    miscellaneous_fee?: number | null;
    miscellaneous_fee_configured?: boolean;
    estimate_notice?: string;
};

export type ContinuingSubjectOption = {
    id: number;
    code: string;
    title: string;
    lecture: number;
    laboratory: number;
    academic_year: number;
    semester: number;
    lec_per_unit: number;
    lab_per_unit: number;
    has_classes: boolean;
    standard_quote?: SubjectFeeQuote;
    modular_quote?: SubjectFeeQuote;
};

export type ContinuingCourseInfo = {
    id: number;
    code: string;
    title: string;
    lec_per_unit: number;
    lab_per_unit: number;
    miscellaneous: number | null;
    miscellaneous_fee_configured?: boolean;
};

export type SelectedContinuingSubject = {
    subject_id: number;
    code: string;
    title: string;
    lecture_units: number;
    laboratory_units: number;
    lec_per_unit: number;
    lab_per_unit: number;
    is_modular: boolean;
    lecture_fee: number;
    laboratory_fee: number;
    modular_fee: number;
};

export type ContinuingEstimateTotals = {
    subjectsCount: number;
    totalLectureUnits: number;
    totalLabUnits: number;
    totalUnits: number;
    totalLectures: number;
    totalLaboratory: number;
    modularCount: number;
    modularFeePerSubject: number;
    totalModularFee: number;
    totalTuition: number;
    miscellaneous: number | null;
    miscellaneousConfigured: boolean;
    overallTotal: number | null;
};

export const DEFAULT_CONTINUING_BILLING: {
    runtime: string;
    lecture_fee_basis: string;
    laboratory_fee_basis: string;
    nstp_code_marker: string;
    nstp_lecture_multiplier: number;
    modular_laboratory_multiplier: number;
    modular_fee: number;
    miscellaneous_fee: number | null;
    miscellaneous_fee_configured: boolean;
    estimate_notice: string;
} = {
    runtime: "legacy",
    lecture_fee_basis: "combined_units",
    laboratory_fee_basis: "flat_subject",
    nstp_code_marker: "NSTP",
    nstp_lecture_multiplier: 0.5,
    modular_laboratory_multiplier: 1.0,
    modular_fee: 2400,
    miscellaneous_fee: null,
    miscellaneous_fee_configured: false,
    estimate_notice:
        "Estimated fees based on the current billing policy. Final fees are pinned when you submit and confirmed by the registrar.",
};

function roundCurrency(value: number): number {
    return Math.round((value + Number.EPSILON) * 100) / 100;
}

export function resolveModularFeePerSubject(billing?: ContinuingBillingPolicy | null): number {
    const raw = billing?.modular_fee;

    return raw !== undefined && raw !== null ? roundCurrency(Number(raw)) : DEFAULT_CONTINUING_BILLING.modular_fee;
}

export function resolveSubjectQuote(
    subject: ContinuingSubjectOption,
    isModular: boolean,
    billing?: ContinuingBillingPolicy | null,
): SubjectFeeQuote {
    const serverQuote = isModular ? subject.modular_quote : subject.standard_quote;
    if (
        serverQuote &&
        serverQuote.lecture_fee !== undefined &&
        serverQuote.laboratory_fee !== undefined &&
        serverQuote.modular_fee !== undefined
    ) {
        return {
            lecture_fee: roundCurrency(Number(serverQuote.lecture_fee)),
            laboratory_fee: roundCurrency(Number(serverQuote.laboratory_fee)),
            modular_fee: roundCurrency(Number(serverQuote.modular_fee)),
        };
    }

    const lectureUnits = Math.max(0, Number(subject.lecture ?? 0));
    const laboratoryUnits = Math.max(0, Number(subject.laboratory ?? 0));
    const lectureRate = Number(subject.lec_per_unit ?? 0);
    const laboratoryRate = Number(subject.lab_per_unit ?? 0);

    const lectureBasis = billing?.lecture_fee_basis ?? DEFAULT_CONTINUING_BILLING.lecture_fee_basis;
    const laboratoryBasis = billing?.laboratory_fee_basis ?? DEFAULT_CONTINUING_BILLING.laboratory_fee_basis;
    const rawMarker =
        billing?.nstp_code_marker !== undefined && billing.nstp_code_marker !== null
            ? billing.nstp_code_marker
            : DEFAULT_CONTINUING_BILLING.nstp_code_marker;
    const marker = rawMarker.trim().toUpperCase();
    const nstpMultiplier =
        billing?.nstp_lecture_multiplier !== undefined && billing.nstp_lecture_multiplier !== null
            ? Number(billing.nstp_lecture_multiplier)
            : DEFAULT_CONTINUING_BILLING.nstp_lecture_multiplier;
    const modularLabMultiplier =
        billing?.modular_laboratory_multiplier !== undefined && billing.modular_laboratory_multiplier !== null
            ? Number(billing.modular_laboratory_multiplier)
            : DEFAULT_CONTINUING_BILLING.modular_laboratory_multiplier;
    const modularFee = resolveModularFeePerSubject(billing);

    let lectureFee =
        lectureUnits > 0
            ? (lectureBasis === "lecture_units" ? lectureUnits : lectureUnits + laboratoryUnits) * lectureRate
            : 0;
    if (marker !== "" && String(subject.code ?? "").toUpperCase().includes(marker)) {
        lectureFee *= nstpMultiplier;
    }

    let laboratoryFee =
        laboratoryUnits > 0 ? (laboratoryBasis === "lab_units" ? laboratoryUnits : 1) * laboratoryRate : 0;
    if (isModular) {
        laboratoryFee *= modularLabMultiplier;
    }

    return {
        lecture_fee: roundCurrency(lectureFee),
        laboratory_fee: roundCurrency(laboratoryFee),
        modular_fee: isModular ? modularFee : 0,
    };
}

export function repriceSelectedSubjects(
    selected: SelectedContinuingSubject[],
    availableSubjects: ContinuingSubjectOption[],
    billing?: ContinuingBillingPolicy | null,
): SelectedContinuingSubject[] {
    const byId = new Map(availableSubjects.map((subject) => [subject.id, subject]));

    return selected.map((item) => {
        const option = byId.get(item.subject_id);
        if (!option) {
            return item;
        }
        const quote = resolveSubjectQuote(option, item.is_modular, billing);

        return {
            ...item,
            code: option.code,
            title: option.title,
            lecture_units: option.lecture,
            laboratory_units: option.laboratory,
            lec_per_unit: option.lec_per_unit,
            lab_per_unit: option.lab_per_unit,
            lecture_fee: quote.lecture_fee,
            laboratory_fee: quote.laboratory_fee,
            modular_fee: quote.modular_fee,
        };
    });
}

export function calculateContinuingTotals(
    selectedSubjects: SelectedContinuingSubject[],
    courseInfo?: ContinuingCourseInfo | null,
    billing?: ContinuingBillingPolicy | null,
): ContinuingEstimateTotals {
    const totalLectures = roundCurrency(selectedSubjects.reduce((sum, s) => sum + Number(s.lecture_fee || 0), 0));
    const totalLaboratory = roundCurrency(selectedSubjects.reduce((sum, s) => sum + Number(s.laboratory_fee || 0), 0));
    const modularCount = selectedSubjects.filter((s) => s.is_modular).length;
    const modularFeePerSubject = resolveModularFeePerSubject(billing);
    const totalModularFee = roundCurrency(
        selectedSubjects.reduce(
            (sum, s) => sum + (s.is_modular ? Number(s.modular_fee ?? modularFeePerSubject) : 0),
            0,
        ),
    );
    const totalTuition = roundCurrency(totalLectures + totalLaboratory + totalModularFee);
    const resolvedMisc =
        billing?.miscellaneous_fee !== undefined ? billing.miscellaneous_fee : (courseInfo?.miscellaneous ?? null);
    const miscellaneous =
        resolvedMisc !== null && resolvedMisc !== undefined ? roundCurrency(Number(resolvedMisc)) : null;
    const overallTotal = miscellaneous !== null ? roundCurrency(totalTuition + miscellaneous) : null;
    const totalLectureUnits = selectedSubjects.reduce((sum, s) => sum + Number(s.lecture_units || 0), 0);
    const totalLabUnits = selectedSubjects.reduce((sum, s) => sum + Number(s.laboratory_units || 0), 0);

    return {
        subjectsCount: selectedSubjects.length,
        totalLectureUnits,
        totalLabUnits,
        totalUnits: totalLectureUnits + totalLabUnits,
        totalLectures,
        totalLaboratory,
        modularCount,
        modularFeePerSubject,
        totalModularFee,
        totalTuition,
        miscellaneous,
        miscellaneousConfigured: miscellaneous !== null,
        overallTotal,
    };
}

export function buildContinuingSubmissionSubjects(
    selectedSubjects: Pick<SelectedContinuingSubject, "subject_id" | "is_modular">[],
): Array<{ subject_id: number; is_modular: boolean }> {
    return selectedSubjects.map((s) => ({
        subject_id: s.subject_id,
        is_modular: Boolean(s.is_modular),
    }));
}
