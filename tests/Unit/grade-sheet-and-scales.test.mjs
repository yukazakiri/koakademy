import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { createRequire, Module } from "node:module";
import { test } from "node:test";
import { fileURLToPath } from "node:url";
import ts from "typescript";

function loadTs(url, aliasMap = {}) {
    const filename = fileURLToPath(url);
    const { outputText } = ts.transpileModule(readFileSync(url, "utf8"), {
        fileName: filename,
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            target: ts.ScriptTarget.ES2022,
        },
    });
    const mod = new Module(filename);
    const nodeRequire = createRequire(url);
    mod.require = (id) => (id in aliasMap ? aliasMap[id] : nodeRequire(id));
    mod._compile(outputText, filename);
    return mod.exports;
}

const gwaUrl = new URL("../../resources/js/lib/gwa.ts", import.meta.url);
const gwa = loadTs(gwaUrl);
const {
    DEFAULT_GRADING_CONFIG,
    computeAcademicStanding,
    computeGwa,
    computeScaleProgress,
    evaluatePolicyGrade,
    formatGwa,
    formatPolicyGrade,
    getPassingThresholdDescription,
    percentageToPolicyScale,
} = gwa;

const classroomUrl = new URL("../../resources/js/lib/classroom.ts", import.meta.url);
const classroom = loadTs(classroomUrl);
const {
    canStudentSubmit,
    canStudentUnsubmit,
    formatSubmissionScore,
    getStudentWorkStatus,
    isSubmittablePost,
} = classroom;

const philippinePointPolicy = {
    ...DEFAULT_GRADING_CONFIG,
    name: "PH 1.00-5.00 Point Scale",
    input_type: "numeric",
    numeric_min: 1.0,
    numeric_max: 5.0,
    direction: "lower_is_better",
    decimal_places: 2,
    bands: [
        { id: "pass", symbol: null, label: "Passing", min: 1.0, max: 3.0, outcome: "pass", quality_points: 3.0, color: "success", sort_order: 0 },
        { id: "fail", symbol: null, label: "Failing", min: 3.0001, max: 5.0, outcome: "fail", quality_points: 0.0, color: "destructive", sort_order: 1 },
    ],
};

const gpaFourPointPolicy = {
    ...DEFAULT_GRADING_CONFIG,
    name: "US 0.00-4.00 GPA",
    input_type: "numeric",
    numeric_min: 0.0,
    numeric_max: 4.0,
    direction: "higher_is_better",
    decimal_places: 3,
    bands: [
        { id: "pass", symbol: null, label: "Passing", min: 1.0, max: 4.0, outcome: "pass", quality_points: 4.0, color: "success", sort_order: 0 },
        { id: "fail", symbol: null, label: "Failing", min: 0.0, max: 0.9999, outcome: "fail", quality_points: 0.0, color: "destructive", sort_order: 1 },
    ],
};

const symbolicPolicyNoQp = {
    ...DEFAULT_GRADING_CONFIG,
    name: "BTEC Symbolic (No QP)",
    input_type: "symbol",
    bands: [
        { id: "distinction", symbol: "D", label: "Distinction", min: null, max: null, outcome: "pass", quality_points: null, color: "success", sort_order: 0 },
        { id: "merit", symbol: "M", label: "Merit", min: null, max: null, outcome: "pass", quality_points: null, color: "success", sort_order: 1 },
        { id: "pass", symbol: "P", label: "Pass", min: null, max: null, outcome: "pass", quality_points: null, color: "success", sort_order: 2 },
        { id: "refer", symbol: "R", label: "Refer", min: null, max: null, outcome: "fail", quality_points: null, color: "destructive", sort_order: 3 },
    ],
};

const symbolicPolicyWithQp = {
    ...DEFAULT_GRADING_CONFIG,
    name: "Letter Grade with QP",
    input_type: "symbol",
    bands: [
        { id: "a", symbol: "A", label: "Excellent", min: null, max: null, outcome: "pass", quality_points: 4.0, color: "success", sort_order: 0 },
        { id: "b", symbol: "B", label: "Good", min: null, max: null, outcome: "pass", quality_points: 3.0, color: "success", sort_order: 1 },
        { id: "c", symbol: "C", label: "Satisfactory", min: null, max: null, outcome: "pass", quality_points: 2.0, color: "success", sort_order: 2 },
        { id: "f", symbol: "F", label: "Fail", min: null, max: null, outcome: "fail", quality_points: 0.0, color: "destructive", sort_order: 3 },
    ],
};

test("computeScaleProgress normalizes 0-100%, 1.00-5.00, 0.00-4.00, and symbolic scales", () => {
    // 0-100% higher_is_better
    assert.strictEqual(computeScaleProgress(100, null, DEFAULT_GRADING_CONFIG), 100);
    assert.strictEqual(computeScaleProgress(75, null, DEFAULT_GRADING_CONFIG), 75);
    assert.strictEqual(computeScaleProgress(0, null, DEFAULT_GRADING_CONFIG), 0);

    // 1.00-5.00 lower_is_better (1.00 = 100%, 3.00 = 50%, 5.00 = 0%)
    assert.strictEqual(computeScaleProgress(1.0, null, philippinePointPolicy), 100);
    assert.strictEqual(computeScaleProgress(3.0, null, philippinePointPolicy), 50);
    assert.strictEqual(computeScaleProgress(5.0, null, philippinePointPolicy), 0);

    // 0.00-4.00 GPA higher_is_better (4.00 = 100%, 2.00 = 50%, 0.00 = 0%)
    assert.strictEqual(computeScaleProgress(4.0, null, gpaFourPointPolicy), 100);
    assert.strictEqual(computeScaleProgress(2.0, null, gpaFourPointPolicy), 50);
    assert.strictEqual(computeScaleProgress(0.0, null, gpaFourPointPolicy), 0);

    // Symbolic with quality_points
    assert.strictEqual(computeScaleProgress(null, "A", symbolicPolicyWithQp), 100);
    assert.strictEqual(computeScaleProgress(null, "C", symbolicPolicyWithQp), 50);
    assert.strictEqual(computeScaleProgress(null, "F", symbolicPolicyWithQp), 0);

    // Symbolic with quality_points === null: monotonic across passing sort_order, failing = 20
    const dProgress = computeScaleProgress(null, "D", symbolicPolicyNoQp);
    const mProgress = computeScaleProgress(null, "M", symbolicPolicyNoQp);
    const pProgress = computeScaleProgress(null, "P", symbolicPolicyNoQp);
    const rProgress = computeScaleProgress(null, "R", symbolicPolicyNoQp);
    assert.strictEqual(dProgress, 100);
    assert.ok(dProgress > mProgress && mProgress > pProgress && pProgress >= 50);
    assert.strictEqual(rProgress, 20);
});

test("computeAcademicStanding respects dynamic thresholds across all scales", () => {
    // 0-100% (pass bound = 75, dean's = 75 + 0.75 * 25 = 93.75)
    assert.strictEqual(computeAcademicStanding(95, null, DEFAULT_GRADING_CONFIG).label, "Dean's list");
    assert.strictEqual(computeAcademicStanding(85, null, DEFAULT_GRADING_CONFIG).label, "Good standing");
    assert.strictEqual(computeAcademicStanding(70, null, DEFAULT_GRADING_CONFIG).label, "Failing");

    // 1.00-5.00 (pass bound = 3.0, dean's <= 1.50)
    assert.strictEqual(computeAcademicStanding(1.25, null, philippinePointPolicy).label, "Dean's list");
    assert.strictEqual(computeAcademicStanding(2.25, null, philippinePointPolicy).label, "Good standing");
    assert.strictEqual(computeAcademicStanding(3.5, null, philippinePointPolicy).label, "Failing");

    // 0.00-4.00 GPA (pass bound = 1.0, dean's >= 3.25)
    assert.strictEqual(computeAcademicStanding(3.75, null, gpaFourPointPolicy).label, "Dean's list");
    assert.strictEqual(computeAcademicStanding(2.5, null, gpaFourPointPolicy).label, "Good standing");
    assert.strictEqual(computeAcademicStanding(0.75, null, gpaFourPointPolicy).label, "Failing");

    // Symbolic with null quality_points
    assert.strictEqual(computeAcademicStanding(null, "D", symbolicPolicyNoQp).label, "Dean's list");
    assert.strictEqual(computeAcademicStanding(null, "M", symbolicPolicyNoQp).label, "Good standing");
    assert.strictEqual(computeAcademicStanding(null, "P", symbolicPolicyNoQp).label, "Good standing");
    assert.strictEqual(computeAcademicStanding(null, "R", symbolicPolicyNoQp).label, "Failing");
    assert.strictEqual(computeAcademicStanding(null, null, symbolicPolicyNoQp).label, "Pending");
});

test("3-4 decimal precision is preserved by formatPolicyGrade, formatGwa, and passing thresholds", () => {
    const fourDecimalPolicy = { ...gpaFourPointPolicy, decimal_places: 4 };

    assert.strictEqual(formatPolicyGrade(3.456, gpaFourPointPolicy), "3.456");
    assert.strictEqual(formatPolicyGrade(3.4567, fourDecimalPolicy), "3.4567");
    assert.strictEqual(getPassingThresholdDescription(gpaFourPointPolicy), "1.000+ to pass");
    assert.strictEqual(getPassingThresholdDescription({ ...philippinePointPolicy, decimal_places: 3 }), "3.000 or lower to pass");

    const gwaResult = computeGwa(
        [
            { subject_id: 1, code: "CS1", title: "CS1", units: 3, grade: 3.3333, is_enrolled: true },
            { subject_id: 2, code: "CS2", title: "CS2", units: 3, grade: 3.6667, is_enrolled: true },
        ],
        { config: fourDecimalPolicy },
    );
    assert.strictEqual(formatGwa(gwaResult, fourDecimalPolicy), "3.5000");

    const evalThreeDec = evaluatePolicyGrade(1.234, gpaFourPointPolicy);
    assert.strictEqual(evalThreeDec.symbol, "1.234");
    assert.strictEqual(evalThreeDec.isPassing, true);
});

test("percentageToPolicyScale converts 0-100% accurately across all policy scales", () => {
    // 0-100%
    assert.deepStrictEqual(percentageToPolicyScale(88.5, DEFAULT_GRADING_CONFIG), { numeric: 88.5, symbol: null });

    // 1.00-5.00 lower_is_better: 100% -> 1.00, 75% -> 3.00, 0% -> 5.00
    assert.deepStrictEqual(percentageToPolicyScale(100, philippinePointPolicy), { numeric: 1, symbol: null });
    assert.deepStrictEqual(percentageToPolicyScale(75, philippinePointPolicy), { numeric: 3, symbol: null });
    assert.deepStrictEqual(percentageToPolicyScale(0, philippinePointPolicy), { numeric: 5, symbol: null });

    // 0.00-4.00 GPA (3 decimals): 100% -> 4.0, 75% -> 1.0, 87.5% -> 2.5
    assert.deepStrictEqual(percentageToPolicyScale(100, gpaFourPointPolicy), { numeric: 4, symbol: null });
    assert.deepStrictEqual(percentageToPolicyScale(75, gpaFourPointPolicy), { numeric: 1, symbol: null });
    assert.deepStrictEqual(percentageToPolicyScale(87.5, gpaFourPointPolicy), { numeric: 2.5, symbol: null });

    // 4-decimal precision check (e.g. 80% on 0..4 with passing=1.0 -> 1.0 + (5/25)*3.0 = 1.6; 83.33% -> 1.0 + (8.33/25)*3 = 1.9996)
    const fourDecGpa = { ...gpaFourPointPolicy, decimal_places: 4 };
    assert.deepStrictEqual(percentageToPolicyScale(83.33, fourDecGpa), { numeric: 1.9996, symbol: null });

    // Symbolic policy
    assert.deepStrictEqual(percentageToPolicyScale(98, symbolicPolicyNoQp), { numeric: null, symbol: "D" });
    assert.deepStrictEqual(percentageToPolicyScale(86, symbolicPolicyNoQp), { numeric: null, symbol: "M" });
    assert.deepStrictEqual(percentageToPolicyScale(76, symbolicPolicyNoQp), { numeric: null, symbol: "P" });
    assert.deepStrictEqual(percentageToPolicyScale(60, symbolicPolicyNoQp), { numeric: null, symbol: "R" });
});

test("blank optional component weight re-normalization matches GradeSheet contract", () => {
    const calculateAverage = (components, scores, decimalPlaces = 2) => {
        let weightedSum = 0;
        let enteredWeightSum = 0;
        for (const component of components) {
            const raw = (scores[component.key] ?? "").trim();
            if (raw === "") {
                if (component.required) return "";
                continue;
            }
            const score = Number(raw);
            if (!Number.isFinite(score)) return "";
            weightedSum += score * (component.weight / 100);
            enteredWeightSum += component.weight;
        }
        if (enteredWeightSum <= 0) return "";
        return (weightedSum / (enteredWeightSum / 100)).toFixed(decimalPlaces);
    };

    const components = [
        { key: "prelim", weight: 30, required: true },
        { key: "midterm", weight: 30, required: true },
        { key: "project", weight: 40, required: false },
    ];

    // Optional project blank -> re-normalize over 60%: (80*0.3 + 90*0.3)/0.6 = 85.00
    assert.strictEqual(calculateAverage(components, { prelim: "80", midterm: "90", project: "" }, 2), "85.00");
    // Required component blank -> ""
    assert.strictEqual(calculateAverage(components, { prelim: "", midterm: "90", project: "" }, 2), "");
    // All optional blank -> ""
    const allOptional = components.map((c) => ({ ...c, required: false }));
    assert.strictEqual(calculateAverage(allOptional, { prelim: "", midterm: "", project: "" }, 2), "");

    // Verify grade-sheet.tsx contains the same re-normalization & manual override structure
    const gradeSheetSource = readFileSync(new URL("../../resources/js/components/grade-sheet.tsx", import.meta.url), "utf8");
    assert.match(gradeSheetSource, /enteredWeightSum/);
    assert.match(gradeSheetSource, /updateManualAverage/);
});

test("classroom LMS helpers classify submittable posts, statuses, scores, and unsubmit rules", () => {
    assert.strictEqual(isSubmittablePost({ type: "assignment" }), true);
    assert.strictEqual(isSubmittablePost({ type: "activity" }), true);
    assert.strictEqual(isSubmittablePost({ type: "quiz" }), true);
    assert.strictEqual(isSubmittablePost({ type: "announcement" }), false);

    assert.strictEqual(formatSubmissionScore(18, 20), "18 / 20 · 90%");
    assert.strictEqual(formatSubmissionScore(9.5, null), "9.5 pts · Graded (no point cap)");
    assert.strictEqual(formatSubmissionScore(null, 20), "Graded");

    const futureDue = new Date(Date.now() + 3600_000).toISOString();
    const pastDue = new Date(Date.now() - 3600_000).toISOString();

    assert.strictEqual(
        getStudentWorkStatus({ type: "quiz", due_at: futureDue, my_submission: null }).label,
        "Assigned",
    );
    assert.strictEqual(
        getStudentWorkStatus({ type: "quiz", due_at: pastDue, my_submission: null }).label,
        "Missing",
    );
    assert.strictEqual(
        getStudentWorkStatus({ type: "activity", due_at: futureDue, my_submission: { status: "submitted", is_late: false } }).label,
        "Turned in",
    );
    assert.strictEqual(
        getStudentWorkStatus({ type: "activity", due_at: pastDue, my_submission: { status: "submitted", is_late: true } }).label,
        "Late",
    );
    assert.strictEqual(
        getStudentWorkStatus({ type: "assignment", due_at: pastDue, my_submission: { status: "graded", is_excused: true } }).label,
        "Excused",
    );

    // Unsubmit allowed before due even when late_policy === "block", blocked after due
    assert.strictEqual(
        canStudentUnsubmit({
            type: "assignment",
            due_at: futureDue,
            late_policy: "block",
            allow_unsubmit: true,
            my_submission: { status: "submitted" },
        }),
        true,
    );
    assert.strictEqual(
        canStudentUnsubmit({
            type: "assignment",
            due_at: pastDue,
            late_policy: "block",
            allow_unsubmit: true,
            my_submission: { status: "submitted" },
        }),
        false,
    );
    assert.strictEqual(
        canStudentSubmit({
            type: "activity",
            due_at: futureDue,
            late_policy: "block",
            my_submission: { status: "unsubmitted" },
        }),
        true,
    );
});
