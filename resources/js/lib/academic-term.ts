export const SUPPORTED_ACADEMIC_TERMS = [1, 2, 3] as const;

export type AcademicTermNumber = (typeof SUPPORTED_ACADEMIC_TERMS)[number];

export function formatAcademicTermLabel(semester: number | string | null | undefined): string {
    const value = Number(semester);

    switch (value) {
        case 1:
            return "1st Semester";
        case 2:
            return "2nd Semester";
        case 3:
            return "Summer / 3rd Term";
        default:
            return Number.isFinite(value) && value > 0 ? `Term ${value}` : "Unknown Term";
    }
}

export function formatAcademicTermShort(semester: number | string | null | undefined): string {
    const value = Number(semester);

    switch (value) {
        case 1:
            return "1st Sem";
        case 2:
            return "2nd Sem";
        case 3:
            return "Summer / 3rd";
        default:
            return Number.isFinite(value) && value > 0 ? `Term ${value}` : "Unknown";
    }
}

export function formatAcademicTermOrdinal(semester: number | string | null | undefined): string {
    const value = Number(semester);

    switch (value) {
        case 1:
            return "1st";
        case 2:
            return "2nd";
        case 3:
            return "3rd";
        default:
            return Number.isFinite(value) && value > 0 ? `${value}th` : "";
    }
}
