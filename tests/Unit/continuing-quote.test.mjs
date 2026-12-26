import assert from "node:assert/strict";
import { test } from "node:test";
import {
    buildContinuingSubmissionSubjects,
    calculateContinuingTotals,
    repriceSelectedSubjects,
    resolveModularFeePerSubject,
    resolveSubjectQuote,
} from "../../resources/js/pages/enrollment/continuing-quote.ts";

test("prefers server-provided standard_quote and modular_quote over client fallback", () => {
    const subject = {
        id: 10,
        code: "BIO-101",
        title: "General Biology",
        lecture: 3,
        laboratory: 1,
        academic_year: 2,
        semester: 1,
        lec_per_unit: 999,
        lab_per_unit: 9999,
        has_classes: true,
        standard_quote: { lecture_fee: 300, laboratory_fee: 1500, modular_fee: 0 },
        modular_quote: { lecture_fee: 300, laboratory_fee: 375, modular_fee: 650 },
    };

    assert.deepEqual(resolveSubjectQuote(subject, false), {
        lecture_fee: 300,
        laboratory_fee: 1500,
        modular_fee: 0,
    });
    assert.deepEqual(resolveSubjectQuote(subject, true), {
        lecture_fee: 300,
        laboratory_fee: 375,
        modular_fee: 650,
    });
});

test("fallback keeps full modular laboratory fee by default (1.0 multiplier) instead of legacy halving", () => {
    const subject = {
        id: 11,
        code: "BIO-102",
        title: "Cell Biology",
        lecture: 3,
        laboratory: 1,
        academic_year: 2,
        semester: 1,
        lec_per_unit: 500,
        lab_per_unit: 1000,
        has_classes: false,
    };

    assert.deepEqual(resolveSubjectQuote(subject, true), {
        lecture_fee: 2000,
        laboratory_fee: 1000,
        modular_fee: 2400,
    });
});

test("fallback honors custom billing policy bases, multipliers, explicit zeros, and disabled NSTP marker", () => {
    const subject = {
        id: 12,
        code: "NSTP-101",
        title: "Civic Welfare",
        lecture: 3,
        laboratory: 2,
        academic_year: 1,
        semester: 1,
        lec_per_unit: 400,
        lab_per_unit: 600,
        has_classes: true,
    };

    assert.deepEqual(
        resolveSubjectQuote(subject, true, {
            lecture_fee_basis: "lecture_units",
            laboratory_fee_basis: "lab_units",
            nstp_code_marker: "NSTP",
            nstp_lecture_multiplier: 0.25,
            modular_laboratory_multiplier: 0.5,
            modular_fee: 700,
        }),
        {
            lecture_fee: 300,
            laboratory_fee: 600,
            modular_fee: 700,
        },
    );

    assert.deepEqual(
        resolveSubjectQuote(subject, true, {
            nstp_code_marker: "",
            nstp_lecture_multiplier: 0,
            modular_laboratory_multiplier: 0,
            modular_fee: 0,
        }),
        {
            lecture_fee: 2000,
            laboratory_fee: 0,
            modular_fee: 0,
        },
    );
    assert.equal(resolveModularFeePerSubject({ modular_fee: 0 }), 0);
});

test("totals include totalModularFee inside totalTuition to match StudentTuition.total_tuition", () => {
    const selected = [
        {
            subject_id: 1,
            code: "CS-201",
            title: "Algorithms",
            lecture_units: 3,
            laboratory_units: 1,
            lec_per_unit: 500,
            lab_per_unit: 1000,
            is_modular: true,
            lecture_fee: 2000,
            laboratory_fee: 500,
            modular_fee: 700,
        },
        {
            subject_id: 2,
            code: "CS-202",
            title: "Discrete Math",
            lecture_units: 3,
            laboratory_units: 0,
            lec_per_unit: 500,
            lab_per_unit: 1000,
            is_modular: false,
            lecture_fee: 1500,
            laboratory_fee: 0,
            modular_fee: 0,
        },
    ];

    const totals = calculateContinuingTotals(
        selected,
        { id: 1, code: "BSCS", title: "BSCS", lec_per_unit: 500, lab_per_unit: 1000, miscellaneous: 125.75 },
        { modular_fee: 700, miscellaneous_fee: 125.75, miscellaneous_fee_configured: true },
    );

    assert.equal(totals.totalLectures, 3500);
    assert.equal(totals.totalLaboratory, 500);
    assert.equal(totals.modularCount, 1);
    assert.equal(totals.modularFeePerSubject, 700);
    assert.equal(totals.totalModularFee, 700);
    assert.equal(totals.totalTuition, 4700);
    assert.equal(totals.miscellaneous, 125.75);
    assert.equal(totals.overallTotal, 4825.75);

    const zeroMisc = calculateContinuingTotals(
        selected,
        { id: 1, code: "BSCS", title: "BSCS", lec_per_unit: 500, lab_per_unit: 1000, miscellaneous: 0 },
        { modular_fee: 700, miscellaneous_fee: 0, miscellaneous_fee_configured: true },
    );
    assert.equal(zeroMisc.miscellaneous, 0);
    assert.equal(zeroMisc.miscellaneousConfigured, true);
    assert.equal(zeroMisc.overallTotal, 4700);

    const unconfiguredMisc = calculateContinuingTotals(
        selected,
        { id: 1, code: "BSCS", title: "BSCS", lec_per_unit: 500, lab_per_unit: 1000, miscellaneous: null },
        { modular_fee: 700, miscellaneous_fee: null, miscellaneous_fee_configured: false },
    );
    assert.equal(unconfiguredMisc.miscellaneous, null);
    assert.equal(unconfiguredMisc.miscellaneousConfigured, false);
    assert.equal(unconfiguredMisc.overallTotal, null);
});

test("repriceSelectedSubjects updates selected subject quotes after term/policy refresh", () => {
    const selected = [
        {
            subject_id: 5,
            code: "CS-201",
            title: "Algorithms",
            lecture_units: 3,
            laboratory_units: 1,
            lec_per_unit: 500,
            lab_per_unit: 1000,
            is_modular: true,
            lecture_fee: 2000,
            laboratory_fee: 1000,
            modular_fee: 2400,
        },
    ];

    const refreshed = [
        {
            id: 5,
            code: "CS-201",
            title: "Algorithms",
            lecture: 3,
            laboratory: 1,
            academic_year: 2,
            semester: 2,
            lec_per_unit: 600,
            lab_per_unit: 1200,
            has_classes: true,
            standard_quote: { lecture_fee: 1800, laboratory_fee: 1200, modular_fee: 0 },
            modular_quote: { lecture_fee: 1800, laboratory_fee: 600, modular_fee: 800 },
        },
    ];

    const repriced = repriceSelectedSubjects(selected, refreshed, { modular_fee: 800 });
    assert.equal(repriced[0].lecture_fee, 1800);
    assert.equal(repriced[0].laboratory_fee, 600);
    assert.equal(repriced[0].modular_fee, 800);
});

test("buildContinuingSubmissionSubjects sends only subject_id and is_modular", () => {
    const payload = buildContinuingSubmissionSubjects([
        { subject_id: 42, is_modular: true },
        { subject_id: 99, is_modular: false },
    ]);

    assert.deepEqual(payload, [
        { subject_id: 42, is_modular: true },
        { subject_id: 99, is_modular: false },
    ]);
    assert.deepEqual(Object.keys(payload[0]).sort(), ["is_modular", "subject_id"]);
});
