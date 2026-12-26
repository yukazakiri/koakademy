export type EnrollmentStudentType = "college" | "tesda";

export type EnrollmentDepartmentOption = {
    code: string;
    label: string;
    description: string | null;
};

export type EnrollmentProgramOption = {
    department: string | null;
    curriculum_kind: string;
};

export function getAvailableDepartments(
    studentType: EnrollmentStudentType,
    departments: readonly EnrollmentDepartmentOption[],
    courses: readonly EnrollmentProgramOption[],
): EnrollmentDepartmentOption[] {
    if (studentType === "tesda") {
        return courses.some((course) => course.curriculum_kind === "tesda_qualification")
            ? [{ code: "TESDA", label: "TESDA Qualifications", description: "TESDA Training Regulations" }]
            : [];
    }

    const deptCodesWithCourses = new Set(
        courses
            .filter((course) => course.curriculum_kind === "program")
            .map((course) => (course.department ?? "").trim().toUpperCase())
            .filter((code) => code.length > 0),
    );

    return departments.filter((dept) => dept.code.trim().toUpperCase() !== "TESDA" && deptCodesWithCourses.has(dept.code.trim().toUpperCase()));
}

export function getAvailableCourses<T extends EnrollmentProgramOption>(
    studentType: EnrollmentStudentType,
    departmentFilter: string,
    courses: readonly T[],
    availableDepartmentCount: number,
): T[] {
    if (studentType === "tesda") {
        return courses.filter((course) => course.curriculum_kind === "tesda_qualification");
    }

    const normalizedDepartment = availableDepartmentCount > 1 ? departmentFilter.trim().toUpperCase() : "";

    return courses.filter((course) => {
        if (course.curriculum_kind !== "program") {
            return false;
        }

        if (normalizedDepartment.length === 0) {
            return true;
        }

        return (course.department ?? "").trim().toUpperCase() === normalizedDepartment;
    });
}

export function resolveSubmissionDepartment(selectedCourse: Pick<EnrollmentProgramOption, "department"> | null | undefined): string {
    return (selectedCourse?.department ?? "").trim();
}
