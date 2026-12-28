import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { createRequire, Module } from "node:module";
import { test } from "node:test";
import { fileURLToPath } from "node:url";
import ts from "typescript";

function loadTs(url) {
    const filename = fileURLToPath(url);
    const { outputText } = ts.transpileModule(readFileSync(url, "utf8"), {
        fileName: filename,
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            target: ts.ScriptTarget.ES2022,
        },
    });
    const mod = new Module(filename);
    mod.require = createRequire(url);
    mod._compile(outputText, filename);
    return mod.exports;
}

const gwaUrl = new URL("../../resources/js/lib/gwa.ts", import.meta.url);
const {
    DEFAULT_GRADING_CONFIG,
    computeChecklistSummary,
    computeGwa,
    computeGwaBreakdown,
    formatGwa,
    getGwaExclusionMatch,
    isCollegeStudentType,
    isSubjectFailed,
    resolveDisplayedSubjectUnits,
} = loadTs(gwaUrl);

test("computes unit-weighted semester GWA as sum(grade * units) / total graded units", () => {
    // (90 * 3 + 85 * 5 + 95 * 2) / (3 + 5 + 2) = 885 / 10 = 88.50
    const result = computeGwa(
        [
            { subject_id: 1, code: "CS101", title: "Programming 1", units: 3, grade: 90, is_enrolled: true },
            { subject_id: 2, code: "MATH101", title: "Calculus 1", units: 5, grade: 85, is_enrolled: true },
            { subject_id: 3, code: "PE101", title: "Physical Education", units: 2, grade: 95, is_enrolled: true },
        ],
        { config: DEFAULT_GRADING_CONFIG },
    );

    assert.strictEqual(result.gradedUnits, 10);
    assert.strictEqual(result.totalUnits, 10);
    assert.strictEqual(result.gradedCount, 3);
    assert.strictEqual(result.gwa, 88.5);
    assert.strictEqual(formatGwa(result, DEFAULT_GRADING_CONFIG), "88.50");
});

test("excludes exempted subject_ids, keywords, and zero-unit subjects accurately", () => {
    const config = {
        ...DEFAULT_GRADING_CONFIG,
        excluded_keywords: ["NSTP", "OJT"],
        excluded_subject_ids: [99],
        exclude_zero_unit_subjects: true,
    };

    // Only CS101 (90 * 3) + IT102 (84 * 3) = 522 / 6 = 87.00
    const result = computeGwa(
        [
            { subject_id: 1, code: "CS101", title: "Intro to CS", units: 3, grade: 90, is_enrolled: true },
            { subject_id: 2, code: "IT102", title: "Databases", units: 3, grade: 84, is_enrolled: true },
            { subject_id: 3, code: "NSTP1", title: "Civic Welfare Training", units: 3, grade: 100, is_enrolled: true },
            { subject_id: 99, code: "SEM101", title: "Excluded By ID", units: 3, grade: 70, is_enrolled: true },
            { subject_id: 5, code: "GUID0", title: "Zero Unit Seminar", units: 0, grade: 100, is_enrolled: true },
            { subject_id: 6, code: "IT103", title: "Pending Grade", units: 3, grade: null, is_enrolled: true },
        ],
        { config },
    );

    assert.strictEqual(result.gwa, 87);
    assert.strictEqual(result.gradedUnits, 6);
    assert.strictEqual(result.gradedCount, 2);
    assert.strictEqual(result.excludedCount, 3);
    assert.strictEqual(formatGwa(result, config), "87.00");
});

test("computes point-scale (1.00-5.00) GWA accurately", () => {
    const pointConfig = {
        ...DEFAULT_GRADING_CONFIG,
        numeric_min: 1.0,
        numeric_max: 5.0,
        direction: "lower_is_better",
        decimal_places: 2,
        bands: [
            { id: "pass", symbol: null, label: "Passing", min: 1.0, max: 3.0, outcome: "pass", quality_points: null, color: "success", sort_order: 0 },
            { id: "fail", symbol: null, label: "Failing", min: 3.01, max: 5.0, outcome: "fail", quality_points: null, color: "destructive", sort_order: 1 },
        ],
    };

    // (1.25 * 3 + 1.50 * 4 + 2.00 * 3) / 10 = 15.75 / 10 = 1.575 -> "1.58"
    const result = computeGwa(
        [
            { subject_id: 11, code: "CS201", title: "Data Structures", units: 3, grade: 1.25, is_enrolled: true },
            { subject_id: 12, code: "MATH201", title: "Discrete Math", units: 4, grade: 1.5, is_enrolled: true },
            { subject_id: 13, code: "ENG201", title: "Technical Writing", units: 3, grade: 2.0, is_enrolled: true },
        ],
        { config: pointConfig },
    );

    assert.strictEqual(result.gradedUnits, 10);
    assert.strictEqual(Math.round(result.gwa * 1000) / 1000, 1.575);
    assert.strictEqual(formatGwa(result, pointConfig), "1.58");
});

test("checklist summary counts all 9 semester subjects and 26 units even when NSTP is excluded from GWA", () => {
    const config = {
        ...DEFAULT_GRADING_CONFIG,
        excluded_keywords: ["NSTP"],
    };

    const semesterSubjects = [
        { subject_id: 1, code: "GE-1", title: "Understanding the Self", units: 3, grade: 90, grade_outcome: "pass", status: "Completed", is_enrolled: true },
        { subject_id: 2, code: "GE-2", title: "Readings in the Philippine History", units: 3, grade: 88, grade_outcome: "pass", status: "Completed", is_enrolled: true },
        { subject_id: 3, code: "GE-3", title: "The Contemporary World", units: 3, grade: 86, grade_outcome: "pass", status: "Completed", is_enrolled: true },
        { subject_id: 4, code: "GE-4", title: "Art Appreciation", units: 3, grade: 92, grade_outcome: "pass", status: "Completed", is_enrolled: true },
        { subject_id: 5, code: "GE-5", title: "Mathematics in the Modern World", units: 3, grade: 85, grade_outcome: "pass", status: "Completed", is_enrolled: true },
        { subject_id: 6, code: "GE-6", title: "Science, Technology, and Society", units: 3, grade: 87, grade_outcome: "pass", status: "Completed", is_enrolled: true },
        { subject_id: 7, code: "ITW 101", title: "Introduction to Computing", units: 3, grade: 91, grade_outcome: "pass", status: "Completed", is_enrolled: true },
        { subject_id: 8, code: "NSTP 1", title: "Civic Welfare Training Service 1", units: 3, grade: 99, grade_outcome: "pass", status: "Completed", is_enrolled: true },
        { subject_id: 9, code: "PE 1", title: "Self-Testing Activities", units: 2, grade: 95, grade_outcome: "pass", status: "Completed", is_enrolled: true },
    ];

    const gwa = computeGwa(semesterSubjects, { config });
    const summary = computeChecklistSummary(semesterSubjects, { config });

    assert.strictEqual(summary.totalSubjects, 9);
    assert.strictEqual(summary.gradedSubjects, 9);
    assert.strictEqual(summary.totalUnits, 26);
    assert.strictEqual(summary.earnedUnits, 26);
    assert.strictEqual(gwa.excludedCount, 1);
    assert.strictEqual(gwa.itemCount, 8);
    assert.strictEqual(gwa.gradedUnits, 23);
});

test("failed college subjects display 0 units and earn 0 units while keeping curriculum weight for GWA", () => {
    const config = {
        ...DEFAULT_GRADING_CONFIG,
        include_failed_in_gwa: true,
    };

    const passedSubject = { subject_id: 1, code: "IT101", title: "Computing", units: 3, grade: 90, grade_outcome: "pass", status: "Completed", is_enrolled: true };
    const failedSubject = { subject_id: 2, code: "MATH101", title: "Calculus", units: 3, grade: 65, grade_outcome: "fail", status: "Failed", is_enrolled: true };
    const pendingSubject = { subject_id: 3, code: "IT102", title: "Programming 2", units: 3, grade: null, grade_outcome: null, status: "Not Completed", is_enrolled: false };

    assert.strictEqual(isCollegeStudentType("college"), true);
    assert.strictEqual(isCollegeStudentType("shs"), false);
    assert.strictEqual(isSubjectFailed(failedSubject, config), true);
    assert.strictEqual(isSubjectFailed(passedSubject, config), false);
    assert.strictEqual(isSubjectFailed(pendingSubject, config), false);

    assert.strictEqual(resolveDisplayedSubjectUnits(failedSubject, config, true), 0);
    assert.strictEqual(resolveDisplayedSubjectUnits(failedSubject, config, false), 3);
    assert.strictEqual(resolveDisplayedSubjectUnits(passedSubject, config, true), 3);
    assert.strictEqual(resolveDisplayedSubjectUnits(pendingSubject, config, true), 3);

    const summary = computeChecklistSummary([passedSubject, failedSubject, pendingSubject], { config });
    assert.strictEqual(summary.totalSubjects, 3);
    assert.strictEqual(summary.gradedSubjects, 2);
    assert.strictEqual(summary.passedSubjects, 1);
    assert.strictEqual(summary.failedSubjects, 1);
    assert.strictEqual(summary.totalUnits, 9);
    assert.strictEqual(summary.earnedUnits, 3);

    const gwa = computeGwa([passedSubject, failedSubject, pendingSubject], { config });
    assert.strictEqual(gwa.gwa, 77.5);
    assert.strictEqual(gwa.gradedUnits, 6);
});

test("computeGwaBreakdown exposes exact weighted contributions and explains configured NSTP exclusion", () => {
    const config = {
        ...DEFAULT_GRADING_CONFIG,
        name: "DCCP College Policy",
        policy_version: 3,
        excluded_keywords: ["NSTP"],
        excluded_subject_ids: [77],
        include_failed_in_gwa: false,
    };

    const items = [
        { subject_id: 1, code: "GE-1", title: "Understanding the Self", units: 3, grade: 90, grade_outcome: "pass", is_enrolled: true },
        { subject_id: 2, code: "IT-101", title: "Programming", units: 4, grade: 85, grade_outcome: "pass", is_enrolled: true },
        { subject_id: 3, code: "NSTP 1", title: "Civic Welfare Training Service", units: 3, grade: 98, grade_outcome: "pass", is_enrolled: true },
        { subject_id: 77, code: "SEM-1", title: "Orientation", units: 1, grade: 95, grade_outcome: "pass", is_enrolled: true },
        { subject_id: 4, code: "MATH-1", title: "Calculus", units: 3, grade: 70, grade_outcome: "fail", is_enrolled: true },
        { subject_id: 5, code: "IT-102", title: "Data Structures", units: 3, grade: null, is_enrolled: true },
    ];

    const breakdown = computeGwaBreakdown(items, { config });
    assert.strictEqual(breakdown.includedRows.length, 2);
    assert.strictEqual(breakdown.weightedSum, 610); // 90*3 + 85*4 = 270 + 340
    assert.strictEqual(breakdown.result.divisor, 7);
    assert.strictEqual(breakdown.formattedGwa, "87.14");

    assert.strictEqual(breakdown.excludedPolicyRows.length, 2);
    const nstpRow = breakdown.excludedPolicyRows.find((row) => row.code === "NSTP 1");
    assert.ok(nstpRow);
    assert.match(nstpRow.reason, /"NSTP"/);
    assert.match(nstpRow.reason, /configured setting, not hardcoded/i);

    const nstpMatch = getGwaExclusionMatch(items[2], config);
    assert.strictEqual(nstpMatch?.kind, "excluded_keyword");
    assert.strictEqual(nstpMatch?.keyword, "NSTP");

    assert.strictEqual(breakdown.excludedStatusRows.length, 1);
    assert.strictEqual(breakdown.excludedStatusRows[0].code, "MATH-1");
    assert.match(breakdown.excludedStatusRows[0].reason, /Include failed grades in GWA/i);

    assert.strictEqual(breakdown.pendingRows.length, 1);
    assert.strictEqual(breakdown.pendingRows[0].code, "IT-102");
});

test("applies the documented subject-count divisor options independently of grade weighting", () => {
    const entries = [
        { subject_id: 1, code: "CS101", title: "Programming", units: 3, grade: 90, is_enrolled: true },
        { subject_id: 2, code: "IT102", title: "Databases", units: 1, grade: 80, is_enrolled: true },
        { subject_id: 3, code: "IT103", title: "Pending", units: 2, grade: null, is_enrolled: true },
        { subject_id: 4, code: "IT104", title: "Curriculum subject", units: 3, grade: null, is_enrolled: false },
    ];

    for (const [basis, divisor] of [
        ["graded_subjects", 2],
        ["enrolled_subjects", 3],
        ["curriculum_subjects", 4],
    ]) {
        const weighted = computeGwa(entries, { config: { ...DEFAULT_GRADING_CONFIG, gwa_formula: "weighted_subjects", gwa_subject_divisor_basis: basis } });
        const unweighted = computeGwa(entries, { config: { ...DEFAULT_GRADING_CONFIG, gwa_formula: "unweighted", gwa_subject_divisor_basis: basis } });

        assert.strictEqual(weighted.divisor, divisor);
        assert.strictEqual(weighted.gwa, 350 / divisor);
        assert.strictEqual(unweighted.divisor, divisor);
        assert.strictEqual(unweighted.gwa, 170 / divisor);
    }

    const standard = computeGwa(entries, { config: { ...DEFAULT_GRADING_CONFIG, gwa_formula: "weighted_units", gwa_subject_divisor_basis: "curriculum_subjects" } });
    assert.strictEqual(standard.divisor, 4);
    assert.strictEqual(standard.gwa, 87.5);
});
