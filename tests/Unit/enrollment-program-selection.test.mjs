import assert from "node:assert/strict";
import { test } from "node:test";
import { getAvailableCourses, getAvailableDepartments, resolveSubmissionDepartment } from "../../resources/js/pages/enrollment/program-selection.ts";

const departments = [
    { code: "CCS", label: "College of Computer Studies", description: "Computing programs" },
    { code: "CBA", label: "College of Business Administration", description: "Business programs" },
    { code: "UNUSED", label: "Unused Department", description: null },
    { code: "TESDA", label: "TESDA", description: "Technical-Vocational" },
];

test("single department college school ignores browse filter and resolves department from selected program", () => {
    const singleDeptCourses = [
        { id: 1, code: "BSIT", title: "BS Information Technology", department: "CCS", curriculum_kind: "program" },
        { id: 2, code: "BSCS", title: "BS Computer Science", department: "CCS", curriculum_kind: "program" },
        { id: 3, code: "CSS-NC2", title: "Computer Systems Servicing NC II", department: null, curriculum_kind: "tesda_qualification" },
    ];

    const availableDepartments = getAvailableDepartments("college", departments, singleDeptCourses);
    assert.deepEqual(
        availableDepartments.map((department) => department.code),
        ["CCS"],
    );

    // Even if a stale/unrelated filter is present, single-department catalogs do not filter out programs.
    const availableCourses = getAvailableCourses("college", "CBA", singleDeptCourses, availableDepartments.length);
    assert.deepEqual(
        availableCourses.map((course) => course.code),
        ["BSIT", "BSCS"],
    );

    // Submitting derives the department strictly from the selected course.
    assert.equal(resolveSubmissionDepartment(availableCourses[0]), "CCS");
});

test("multiple departments support All Departments, case-insensitive filtering, departmentless programs, and ignore unrelated filters on submit", () => {
    const multiDeptCourses = [
        { id: 10, code: "BSIT", title: "BS Information Technology", department: "CCS", curriculum_kind: "program" },
        { id: 11, code: "BSBA", title: "BS Business Administration", department: "CBA", curriculum_kind: "program" },
        { id: 12, code: "GEN-ED", title: "General Studies", department: null, curriculum_kind: "program" },
        { id: 13, code: "COOK-NC2", title: "Cookery NC II", department: null, curriculum_kind: "tesda_qualification" },
    ];

    const availableDepartments = getAvailableDepartments("college", departments, multiDeptCourses);
    assert.deepEqual(
        availableDepartments.map((department) => department.code),
        ["CCS", "CBA"],
    );

    // "All Departments" (empty filter) includes every college program, including departmentless ones.
    const allCollegeCourses = getAvailableCourses("college", "", multiDeptCourses, availableDepartments.length);
    assert.deepEqual(
        allCollegeCourses.map((course) => course.code),
        ["BSIT", "BSBA", "GEN-ED"],
    );

    // Case-insensitive department filtering.
    const filteredCcsCourses = getAvailableCourses("college", "  ccs ", multiDeptCourses, availableDepartments.length);
    assert.deepEqual(
        filteredCcsCourses.map((course) => course.code),
        ["BSIT"],
    );

    // Submission department is always derived from the selected course, never the browse filter.
    assert.equal(resolveSubmissionDepartment(multiDeptCourses[0]), "CCS");
    assert.equal(resolveSubmissionDepartment(multiDeptCourses[1]), "CBA");
    assert.equal(resolveSubmissionDepartment(multiDeptCourses[2]), "");
    assert.equal(resolveSubmissionDepartment(null), "");
});

test("departmentless-only college catalog remains browsable and omits department on submission", () => {
    const departmentlessCourses = [{ id: 20, code: "BSHM", title: "BS Hospitality Management", department: null, curriculum_kind: "program" }];

    const availableDepartments = getAvailableDepartments("college", [], departmentlessCourses);
    assert.deepEqual(availableDepartments, []);

    const availableCourses = getAvailableCourses("college", "ANY", departmentlessCourses, availableDepartments.length);
    assert.deepEqual(
        availableCourses.map((course) => course.code),
        ["BSHM"],
    );

    assert.equal(resolveSubmissionDepartment(availableCourses[0]), "");
});

test("metadata-based TESDA qualifications work without a TESDA department row", () => {
    const tesdaCourses = [
        { id: 30, code: "BSIT", title: "BS Information Technology", department: "CCS", curriculum_kind: "program" },
        { id: 31, code: "CSS-NC2", title: "Computer Systems Servicing NC II", department: null, curriculum_kind: "tesda_qualification" },
        { id: 32, code: "LEGACY-NC2", title: "Legacy Qualification", department: "TESDA", curriculum_kind: "tesda_qualification" },
    ];

    const availableDepartments = getAvailableDepartments("tesda", [], tesdaCourses);
    assert.deepEqual(
        availableDepartments.map((department) => department.code),
        ["TESDA"],
    );

    const availableCourses = getAvailableCourses("tesda", "CCS", tesdaCourses, availableDepartments.length);
    assert.deepEqual(
        availableCourses.map((course) => course.code),
        ["CSS-NC2", "LEGACY-NC2"],
    );

    // Metadata-based TESDA qualification has no department to send; legacy TESDA course preserves its code.
    assert.equal(resolveSubmissionDepartment(availableCourses[0]), "");
    assert.equal(resolveSubmissionDepartment(availableCourses[1]), "TESDA");
});
