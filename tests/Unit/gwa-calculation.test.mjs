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
const { DEFAULT_GRADING_CONFIG, computeGwa, formatGwa } = loadTs(gwaUrl);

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
