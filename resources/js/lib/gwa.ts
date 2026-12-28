/**
 * General Weighted Average (GWA) utilities.
 *
 * Centralized so both administrator and student-facing pages compute and
 * format GWAs consistently. The active school policy declares numerical
 * direction, grade bands, and precision instead of assuming a country-specific
 * score range or passing threshold.
 */

export type GradeScale = "numeric";

export interface GwaItemLike {
    units: number | string | null | undefined;
    grade: number | string | null | undefined;
    // Optional identifiers used to apply admin-configured exclusions.
    subject_id?: number | string | null;
    id?: number | string | null;
    code?: string | null;
    title?: string | null;
    grade_quality_points?: number | string | null;
    grade_outcome?: string | null;
    grade_symbol?: string | null;
    enrollment_id?: number | string | null;
    is_enrolled?: boolean;
    classification?: string | null;
    history?: Array<Partial<GwaItemLike>>;
}

export interface GradingConfig {
    name: string;
    input_type: "numeric" | "symbol";
    numeric_min: number;
    numeric_max: number;
    direction: "higher_is_better" | "lower_is_better";
    decimal_places: number;
    include_failed_in_gwa: boolean;
    gwa_formula?: "weighted_units" | "weighted_subjects" | "unweighted";
    gwa_subject_divisor_basis?: "enrolled_subjects" | "graded_subjects" | "curriculum_subjects";
    gwa_calculation_metric?: "numeric_grade" | "quality_points";
    retake_strategy?: "latest" | "highest" | "first" | "all";
    include_credited_in_gwa?: boolean;
    zero_is_dropped?: boolean;
    treat_incomplete_as?: "exclude" | "fail";
    exclude_zero_unit_subjects?: boolean;
    transferee_scale_enabled?: boolean;
    transferee_point_scale_min?: number;
    transferee_point_scale_max?: number;
    transferee_point_passing_grade?: number;
    transferee_point_direction?: "lower_is_better" | "higher_is_better";
    transferee_conversion_method?: "formula" | "table";
    excluded_keywords: string[];
    excluded_subject_ids: number[];
    bands: Array<{
        id: string;
        symbol: string | null;
        label: string;
        min: number | null;
        max: number | null;
        outcome: "pass" | "fail" | "incomplete" | "withdrawn" | "non_credit";
        quality_points: number | null;
        color: string;
        sort_order: number;
    }>;
    components: Array<{
        id: string;
        key: string;
        label: string;
        weight: number;
        required: boolean;
        sort_order: number;
    }>;
    policy_version_id?: number;
    policy_version?: number;
}

export interface ChecklistSummaryItemLike extends Omit<GwaItemLike, "history"> {
    status?: string | null;
}

export interface ChecklistSummaryResult {
    totalSubjects: number;
    gradedSubjects: number;
    passedSubjects: number;
    failedSubjects: number;
    totalUnits: number;
    earnedUnits: number;
}

export interface GwaResult {
    gwa: number | null;
    totalUnits: number;
    gradedUnits: number;
    scale: GradeScale | null;
    itemCount: number;
    gradedCount: number;
    enrolledCount: number;
    divisor: number;
    divisorType: "units" | "subjects";
    excludedCount: number;
    weightedSum?: number;
}

export interface GwaExclusionMatch {
    kind: "excluded_keyword" | "excluded_subject" | "non_credited" | "credited_disabled" | "zero_units";
    keyword?: string;
    shortLabel: string;
    reason: string;
}

export interface GwaBreakdownRow {
    key: string;
    code: string;
    title: string;
    units: number;
    rawGrade: string | null;
    effectiveScore: number | null;
    scoreNote: string | null;
    weightUsed: number;
    contribution: number | null;
    category: "included" | "excluded_policy" | "excluded_status" | "pending";
    badgeLabel: string;
    reason: string;
    outcome: string | null;
}

export interface GwaBreakdownRule {
    label: string;
    value: string;
    tone?: "default" | "amber" | "emerald";
}

export interface GwaBreakdown {
    result: GwaResult;
    weightedSum: number;
    rawGwa: number | null;
    formattedGwa: string;
    formula: "weighted_units" | "weighted_subjects" | "unweighted";
    formulaLabel: string;
    formulaExpression: string;
    divisorLabel: string;
    policyName: string;
    policyVersion: number | null;
    excludedKeywords: string[];
    excludedSubjectIdsCount: number;
    activeRules: GwaBreakdownRule[];
    includedRows: GwaBreakdownRow[];
    excludedPolicyRows: GwaBreakdownRow[];
    excludedStatusRows: GwaBreakdownRow[];
    pendingRows: GwaBreakdownRow[];
    allRows: GwaBreakdownRow[];
}

export const DEFAULT_GRADING_CONFIG: GradingConfig = {
    name: "Default grading policy",
    input_type: "numeric",
    numeric_min: 0,
    numeric_max: 100,
    direction: "higher_is_better",
    decimal_places: 2,
    include_failed_in_gwa: true,
    gwa_formula: "weighted_units",
    gwa_subject_divisor_basis: "enrolled_subjects",
    gwa_calculation_metric: "numeric_grade",
    retake_strategy: "latest",
    include_credited_in_gwa: true,
    zero_is_dropped: false,
    treat_incomplete_as: "exclude",
    exclude_zero_unit_subjects: true,
    transferee_scale_enabled: true,
    transferee_point_scale_min: 1.0,
    transferee_point_scale_max: 5.0,
    transferee_point_passing_grade: 3.0,
    transferee_point_direction: "lower_is_better",
    transferee_conversion_method: "formula",
    excluded_keywords: [],
    excluded_subject_ids: [],
    bands: [
        { id: "pass", symbol: null, label: "Passing", min: 75, max: 100, outcome: "pass", quality_points: null, color: "success", sort_order: 0 },
        {
            id: "fail",
            symbol: null,
            label: "Failing",
            min: 0,
            max: 74.9999,
            outcome: "fail",
            quality_points: null,
            color: "destructive",
            sort_order: 1,
        },
    ],
    components: [
        { id: "prelim", key: "prelim", label: "Prelim", weight: 30, required: true, sort_order: 0 },
        { id: "midterm", key: "midterm", label: "Midterm", weight: 30, required: true, sort_order: 1 },
        { id: "final", key: "final", label: "Final", weight: 40, required: true, sort_order: 2 },
    ],
};

export interface ComputeGwaOptions {
    config?: Partial<GradingConfig> | null;
}

function resolveConfig(config: Partial<GradingConfig> | null | undefined): GradingConfig {
    if (!config) {
        return DEFAULT_GRADING_CONFIG;
    }
    return { ...DEFAULT_GRADING_CONFIG, ...config };
}

function itemSubjectId(item: GwaItemLike): number | null {
    const raw = item.subject_id ?? item.id;
    if (raw === null || raw === undefined || raw === "") {
        return null;
    }
    const asNumber = typeof raw === "number" ? raw : Number(raw);
    return Number.isFinite(asNumber) ? asNumber : null;
}

function findMatchedKeyword(item: GwaItemLike, keywords: string[]): string | null {
    if (keywords.length === 0) {
        return null;
    }
    const haystack = `${item.code ?? ""} ${item.title ?? ""}`.toLowerCase();
    if (!haystack.trim()) {
        return null;
    }
    for (const keyword of keywords) {
        const trimmed = keyword.trim();
        const needle = trimmed.toLowerCase();
        if (needle !== "" && haystack.includes(needle)) {
            return trimmed;
        }
    }
    return null;
}

export function isItemExcluded(item: GwaItemLike, config: GradingConfig): boolean {
    const id = itemSubjectId(item);
    if (id !== null && config.excluded_subject_ids.includes(id)) {
        return true;
    }
    return findMatchedKeyword(item, config.excluded_keywords) !== null;
}

export function getGwaExclusionMatch(item: Omit<GwaItemLike, "history">, config?: Partial<GradingConfig> | null): GwaExclusionMatch | null {
    const resolved = resolveConfig(config);
    const id = itemSubjectId(item);
    if (id !== null && resolved.excluded_subject_ids.includes(id)) {
        return {
            kind: "excluded_subject",
            shortLabel: "Excluded by policy",
            reason: "Explicitly exempted in your school's Grading Policy subject exclusions (configured setting, not hardcoded).",
        };
    }

    const matchedKeyword = findMatchedKeyword(item, resolved.excluded_keywords);
    if (matchedKeyword !== null) {
        return {
            kind: "excluded_keyword",
            keyword: matchedKeyword,
            shortLabel: `Excl. ("${matchedKeyword}")`,
            reason: `Excluded because "${matchedKeyword}" is listed in your school's Grading Policy keyword exclusions (configured setting, not hardcoded).`,
        };
    }

    if (item.classification === "non_credited") {
        return {
            kind: "non_credited",
            shortLabel: "Non-credited",
            reason: "Non-credited external subjects are recorded for reference only and do not count toward GWA.",
        };
    }

    if (item.classification === "credited" && !(resolved.include_credited_in_gwa ?? true)) {
        return {
            kind: "credited_disabled",
            shortLabel: "Credited excl.",
            reason: "Excluded because your school's Grading Policy has \"Include credited / transfer subjects\" turned OFF.",
        };
    }

    const units = Number(item.units) || 0;
    if ((resolved.exclude_zero_unit_subjects ?? true) && units <= 0) {
        return {
            kind: "zero_units",
            shortLabel: "0 units",
            reason: "Excluded because this subject has 0 units and your school's Grading Policy excludes 0-unit subjects.",
        };
    }

    return null;
}

export function parseNumericGrade(grade: number | string | null | undefined): number | null {
    if (grade === null || grade === undefined || grade === "" || grade === "-") {
        return null;
    }
    const parsed = typeof grade === "number" ? grade : Number(grade);
    if (!Number.isFinite(parsed)) {
        return null;
    }
    return parsed;
}

export function convertTransfereePointToPercentage(
    grade: number,
    config?: Partial<GradingConfig> | null,
): { isPass: boolean; equivalent: number } {
    const resolved = resolveConfig(config);
    const pointMin = resolved.transferee_point_scale_min ?? 1.0;
    const pointMax = resolved.transferee_point_scale_max ?? 5.0;
    const pointPassing = resolved.transferee_point_passing_grade ?? 3.0;
    const pointDirection = resolved.transferee_point_direction ?? "lower_is_better";
    const method = resolved.transferee_conversion_method ?? "formula";

    const isPass = pointDirection === "lower_is_better" ? grade <= pointPassing : grade >= pointPassing;

    const passBands = resolved.bands.filter((b) => b.outcome === "pass" && typeof b.min === "number");
    const instPassing = passBands.length > 0 ? Math.min(...passBands.map((b) => b.min as number)) : 75.0;
    const instMax = passBands.length > 0 ? Math.max(...passBands.map((b) => b.max as number)) : 100.0;

    let equivalent: number;
    if (method === "table") {
        if (pointDirection === "higher_is_better") {
            if (grade >= 5.0) equivalent = 99.0;
            else if (grade >= 4.75) equivalent = 96.0;
            else if (grade >= 4.5) equivalent = 93.0;
            else if (grade >= 4.25) equivalent = 90.0;
            else if (grade >= 4.0) equivalent = 87.0;
            else if (grade >= 3.75) equivalent = 84.0;
            else if (grade >= 3.5) equivalent = 81.0;
            else if (grade >= 3.25) equivalent = 78.0;
            else if (grade >= 3.0) equivalent = instPassing;
            else if (grade >= 2.0) equivalent = Math.max(0, instPassing - 5.0);
            else equivalent = Math.max(0, instPassing - 10.0);
        } else {
            if (grade <= 1.0) equivalent = 99.0;
            else if (grade <= 1.25) equivalent = 96.0;
            else if (grade <= 1.5) equivalent = 93.0;
            else if (grade <= 1.75) equivalent = 90.0;
            else if (grade <= 2.0) equivalent = 87.0;
            else if (grade <= 2.25) equivalent = 84.0;
            else if (grade <= 2.5) equivalent = 81.0;
            else if (grade <= 2.75) equivalent = 78.0;
            else if (grade <= 3.0) equivalent = instPassing;
            else if (grade <= 4.0) equivalent = Math.max(0, instPassing - 5.0);
            else equivalent = Math.max(0, instPassing - 10.0);
        }
    } else {
        if (pointDirection === "higher_is_better") {
            if (isPass) {
                const span = Math.max(0.01, pointMax - pointPassing);
                const fraction = (grade - pointPassing) / span;
                equivalent = instPassing + fraction * (instMax - instPassing);
            } else {
                const span = Math.max(0.01, pointPassing - pointMin);
                const fraction = (pointPassing - grade) / span;
                equivalent = Math.max(0, instPassing - 1.0 - fraction * 15.0);
            }
        } else {
            if (isPass) {
                const span = Math.max(0.01, pointPassing - pointMin);
                const fraction = (pointPassing - grade) / span;
                equivalent = instPassing + fraction * (instMax - instPassing);
            } else {
                const span = Math.max(0.01, pointMax - pointPassing);
                const fraction = (grade - pointPassing) / span;
                equivalent = Math.max(0, instPassing - 1.0 - fraction * 15.0);
            }
        }
    }

    return {
        isPass,
        equivalent: Math.round(Math.max(0, Math.min(instMax, equivalent)) * 100) / 100,
    };
}

export function isTransfereeDecimalGrade(
    grade: number | string | null | undefined,
    config?: Partial<GradingConfig> | null,
    classification?: string | null,
): boolean {
    if (classification === "internal") return false;
    const numeric = parseNumericGrade(grade);
    if (numeric === null) return false;
    const resolved = resolveConfig(config);
    if ((resolved.transferee_scale_enabled ?? true) === false) return false;
    const policyMax = resolved.numeric_max ?? 100;
    const pointMin = resolved.transferee_point_scale_min ?? 1.0;
    const pointMax = resolved.transferee_point_scale_max ?? 5.0;

    return policyMax >= 50 && numeric >= pointMin && numeric <= pointMax;
}

export function resolveItemBand(
    grade: number | string | null | undefined,
    config?: Partial<GradingConfig> | null,
    classification?: string | null,
): GradingConfig["bands"][number] | null {
    if (grade === null || grade === undefined || grade === "" || grade === "-") {
        return null;
    }
    const resolved = resolveConfig(config);
    const asString = String(grade).trim().toUpperCase();

    const symbolMatch = resolved.bands.find((band) => band.symbol !== null && band.symbol.trim().toUpperCase() === asString);
    if (symbolMatch) {
        return symbolMatch;
    }

    const numericGrade = parseNumericGrade(grade);
    if (numericGrade !== null) {
        if (isTransfereeDecimalGrade(numericGrade, resolved, classification)) {
            const { isPass } = convertTransfereePointToPercentage(numericGrade, resolved);
            const targetOutcome = isPass ? "pass" : "fail";
            return resolved.bands.find((band) => band.outcome === targetOutcome) ?? null;
        }

        return (
            resolved.bands.find(
                (band) => typeof band.min === "number" && typeof band.max === "number" && numericGrade >= band.min && numericGrade <= band.max,
            ) ?? null
        );
    }

    return null;
}

export function gradeOutcome(
    grade: number | string | null | undefined,
    config?: Partial<GradingConfig> | null,
    classification?: string | null,
): GradingConfig["bands"][number]["outcome"] | null {
    const band = resolveItemBand(grade, config, classification);
    return band?.outcome ?? null;
}

/**
 * Canonical wording for a grade *result*.
 *
 * Band labels are policy-defined (the default policy names them "Passing" and
 * "Failing") and describe a score range, while a result describes what
 * happened to a subject. Screens render the result wording so the same outcome
 * always reads the same, whether it came from a stored `grade_outcome` snapshot
 * or from a live band lookup.
 */
export const GRADE_OUTCOME_STATUS_LABELS: Record<string, string> = {
    pass: "Passed",
    passed: "Passed",
    fail: "Failed",
    failed: "Failed",
    dropped: "Dropped",
    withdrawn: "Dropped",
    incomplete: "Incomplete",
};

/**
 * Resolve the display label for a grade outcome.
 *
 * Outcomes without a canonical wording (e.g. "non_credit") fall back to the
 * caller-supplied label, which is usually the policy's own band name.
 */
export function gradeOutcomeStatusLabel(outcome: string | null | undefined, fallback = ""): string {
    if (!outcome) {
        return fallback;
    }

    return GRADE_OUTCOME_STATUS_LABELS[outcome] ?? fallback;
}

/**
 * Whether a stored grade outcome represents a pass.
 *
 * Accepts the "passed" alias so a row recorded under either spelling is
 * treated identically everywhere.
 */
export function isPassingOutcome(outcome: string | null | undefined): boolean {
    if (!outcome) {
        return false;
    }

    return GRADE_OUTCOME_STATUS_LABELS[outcome] === "Passed";
}

export function isPassingGrade(
    grade: number | string,
    config?: Partial<GradingConfig> | null,
    classification?: string | null,
): boolean {
    const resolved = resolveConfig(config);
    return gradeOutcome(grade, resolved, classification) === "pass";
}

export function computeGwaBreakdown(items: GwaItemLike[], options: ComputeGwaOptions = {}): GwaBreakdown {
    const config = resolveConfig(options.config);
    const gwaFormula = config.gwa_formula ?? "weighted_units";
    const divisorBasis = config.gwa_subject_divisor_basis ?? "enrolled_subjects";
    const metric = config.gwa_calculation_metric ?? (config.input_type === "symbol" ? "quality_points" : "numeric_grade");
    const zeroIsDropped = config.zero_is_dropped ?? false;
    const includeCredited = config.include_credited_in_gwa ?? true;
    const treatIncompleteAs = config.treat_incomplete_as ?? "exclude";
    const excludeZeroUnits = config.exclude_zero_unit_subjects ?? true;

    let weightedSum = 0;
    let gradedUnits = 0;
    let totalUnits = 0;
    let gradedCount = 0;
    let enrolledCount = 0;
    let eligibleItemCount = 0;
    let excludedCount = 0;
    const scale: GradeScale = "numeric";

    const includedRows: GwaBreakdownRow[] = [];
    const excludedPolicyRows: GwaBreakdownRow[] = [];
    const excludedStatusRows: GwaBreakdownRow[] = [];
    const pendingRows: GwaBreakdownRow[] = [];

    items.forEach((item, index) => {
        const code = (item.code ?? "").trim() || `SUBJ-${index + 1}`;
        const title = (item.title ?? "").trim() || code;
        const units = Number(item.units) || 0;
        const rawGradeToken =
            item.grade_symbol && item.grade_symbol.trim() !== "" && item.grade_symbol.trim() !== "-"
                ? item.grade_symbol.trim()
                : item.grade !== null && item.grade !== undefined && String(item.grade).trim() !== "" && String(item.grade).trim() !== "-"
                  ? String(item.grade).trim()
                  : null;
        const rowKey = `${item.subject_id ?? item.id ?? code}-${item.enrollment_id ?? index}`;

        const exclusion = getGwaExclusionMatch(item, config);
        if (exclusion !== null) {
            excludedCount += 1;
            excludedPolicyRows.push({
                key: rowKey,
                code,
                title,
                units,
                rawGrade: rawGradeToken,
                effectiveScore: null,
                scoreNote: null,
                weightUsed: 0,
                contribution: null,
                category: "excluded_policy",
                badgeLabel: exclusion.shortLabel,
                reason: exclusion.reason,
                outcome: item.grade_outcome ?? null,
            });
            return;
        }

        totalUnits += units;
        eligibleItemCount += 1;

        const isEnrolled = item.is_enrolled !== false && (item.enrollment_id != null || item.is_enrolled === true);
        if (isEnrolled) {
            enrolledCount += 1;
        }

        const band = resolveItemBand(item.grade, config, item.classification);
        const outcome = item.grade_outcome ?? band?.outcome ?? null;
        const numericGrade = parseNumericGrade(item.grade);

        const isDropped = outcome === "withdrawn" || outcome === "dropped" || (zeroIsDropped && numericGrade === 0);
        if (isDropped) {
            excludedStatusRows.push({
                key: rowKey,
                code,
                title,
                units,
                rawGrade: rawGradeToken,
                effectiveScore: null,
                scoreNote: null,
                weightUsed: 0,
                contribution: null,
                category: "excluded_status",
                badgeLabel: outcome === "withdrawn" ? "Withdrawn" : "Dropped",
                reason:
                    zeroIsDropped && numericGrade === 0
                        ? "Not counted because grade 0 is treated as Dropped under the active Grading Policy."
                        : "Dropped and withdrawn subjects are excluded from GWA.",
                outcome: outcome ?? "dropped",
            });
            return;
        }

        if (outcome === "non_credit") {
            excludedStatusRows.push({
                key: rowKey,
                code,
                title,
                units,
                rawGrade: rawGradeToken,
                effectiveScore: null,
                scoreNote: null,
                weightUsed: 0,
                contribution: null,
                category: "excluded_status",
                badgeLabel: "Non-credit band",
                reason: "Not counted because this grade maps to a Non-credit achievement band in the active Grading Policy.",
                outcome,
            });
            return;
        }

        if (outcome === "incomplete" && treatIncompleteAs === "exclude") {
            excludedStatusRows.push({
                key: rowKey,
                code,
                title,
                units,
                rawGrade: rawGradeToken,
                effectiveScore: null,
                scoreNote: null,
                weightUsed: 0,
                contribution: null,
                category: "excluded_status",
                badgeLabel: "Incomplete (INC)",
                reason: "Not counted because Incomplete (INC) grades are excluded until completed under the active Grading Policy.",
                outcome,
            });
            return;
        }

        let gradeValue: number | null = null;
        let scoreNote: string | null = null;
        const isTransfereeDecimal = numericGrade !== null && isTransfereeDecimalGrade(numericGrade, config, item.classification);

        if (metric === "quality_points" || config.input_type === "symbol") {
            const qp = parseNumericGrade(item.grade_quality_points) ?? band?.quality_points ?? null;
            if (qp !== null) {
                gradeValue = qp;
                scoreNote = rawGradeToken ? `Quality points for ${rawGradeToken}` : "Band quality points";
            } else if (numericGrade !== null && !isTransfereeDecimal) {
                gradeValue = numericGrade;
            }
        } else if (isTransfereeDecimal) {
            const { equivalent } = convertTransfereePointToPercentage(numericGrade, config);
            gradeValue = equivalent;
            scoreNote = `Transferee ${numericGrade} → ${equivalent}% eq.`;
        } else {
            gradeValue = numericGrade ?? parseNumericGrade(item.grade_quality_points);
        }

        if (gradeValue === null) {
            pendingRows.push({
                key: rowKey,
                code,
                title,
                units,
                rawGrade: rawGradeToken,
                effectiveScore: null,
                scoreNote: null,
                weightUsed: 0,
                contribution: null,
                category: "pending",
                badgeLabel: rawGradeToken ? "Non-numeric grade" : isEnrolled ? "Pending grade" : "Not taken",
                reason: rawGradeToken
                    ? `Grade "${rawGradeToken}" has no numeric or quality-point value configured for GWA.`
                    : isEnrolled
                      ? "Enrolled, but no published numeric grade is recorded yet."
                      : "Subject not taken or graded yet.",
                outcome,
            });
            return;
        }

        const isPassing = isPassingOutcome(outcome) || (outcome === null && numericGrade !== null && isPassingGrade(numericGrade, config, item.classification));
        if (!config.include_failed_in_gwa && !isPassing) {
            excludedStatusRows.push({
                key: rowKey,
                code,
                title,
                units,
                rawGrade: rawGradeToken,
                effectiveScore: gradeValue,
                scoreNote,
                weightUsed: 0,
                contribution: null,
                category: "excluded_status",
                badgeLabel: "Failed (excl.)",
                reason: "Not counted because your school's Grading Policy has \"Include failed grades in GWA\" turned OFF.",
                outcome: outcome ?? "fail",
            });
            return;
        }

        const weightUsed = gwaFormula === "unweighted" ? 1 : units;
        const contribution = gwaFormula === "unweighted" ? gradeValue : gradeValue * units;
        weightedSum += contribution;
        gradedUnits += units;
        gradedCount += 1;

        includedRows.push({
            key: rowKey,
            code,
            title,
            units,
            rawGrade: rawGradeToken ?? String(gradeValue),
            effectiveScore: gradeValue,
            scoreNote,
            weightUsed,
            contribution,
            category: "included",
            badgeLabel: "Included",
            reason:
                gwaFormula === "unweighted"
                    ? `Counted with equal weight (${gradeValue}).`
                    : `Weighted by ${units} unit${units === 1 ? "" : "s"}: ${gradeValue} × ${units} = ${contribution.toFixed(2)}.`,
            outcome,
        });
    });

    let divisor = 0;
    let divisorType: "units" | "subjects" = "units";
    let divisorLabel = "0 graded units";

    if (gwaFormula === "weighted_units") {
        divisor = gradedUnits;
        divisorType = "units";
        divisorLabel = `${gradedUnits} graded unit${gradedUnits === 1 ? "" : "s"}`;
    } else {
        divisorType = "subjects";
        if (divisorBasis === "graded_subjects") {
            divisor = gradedCount;
            divisorLabel = `${gradedCount} graded subject${gradedCount === 1 ? "" : "s"}`;
        } else if (divisorBasis === "curriculum_subjects") {
            divisor = eligibleItemCount;
            divisorLabel = `${eligibleItemCount} curriculum subject${eligibleItemCount === 1 ? "" : "s"}`;
        } else {
            divisor = enrolledCount > 0 ? enrolledCount : gradedCount;
            divisorLabel = `${divisor} enrolled subject${divisor === 1 ? "" : "s"}`;
        }
    }

    const rawGwa = divisor > 0 && gradedCount > 0 ? weightedSum / divisor : null;

    const result: GwaResult = {
        gwa: rawGwa,
        totalUnits,
        gradedUnits,
        scale,
        itemCount: eligibleItemCount,
        gradedCount,
        enrolledCount,
        divisor,
        divisorType,
        excludedCount,
        weightedSum,
    };

    const formulaLabel =
        gwaFormula === "unweighted"
            ? "Unweighted Mean"
            : gwaFormula === "weighted_subjects"
              ? "Weighted by Units ÷ Subjects"
              : "Standard Weighted (by Units)";

    const formulaExpression =
        gwaFormula === "unweighted"
            ? "Σ(Grade) ÷ Subject Count"
            : gwaFormula === "weighted_subjects"
              ? "Σ(Grade × Units) ÷ Subject Count"
              : "Σ(Grade × Units) ÷ Σ(Graded Units)";

    const retakeLabels: Record<string, string> = {
        latest: "Latest attempt replaces prior",
        highest: "Highest / best attempt used",
        first: "First graded attempt kept",
        all: "All attempts counted",
    };

    const excludedKeywords = (config.excluded_keywords ?? []).map((kw) => kw.trim()).filter(Boolean);
    const excludedSubjectIdsCount = (config.excluded_subject_ids ?? []).length;

    const activeRules: GwaBreakdownRule[] = [
        { label: "Formula", value: `${formulaLabel} (${formulaExpression})` },
        {
            label: "Grade metric",
            value:
                metric === "quality_points" || config.input_type === "symbol"
                    ? "Band Quality Points"
                    : `Numeric Grade (${config.numeric_min}–${config.numeric_max}, ${config.direction === "lower_is_better" ? "lower is better" : "higher is better"})`,
        },
        { label: "Retakes", value: retakeLabels[config.retake_strategy ?? "latest"] ?? "Latest attempt" },
        {
            label: "Failed grades",
            value: config.include_failed_in_gwa ? "Included in GWA" : "Excluded from GWA",
            tone: config.include_failed_in_gwa ? "default" : "amber",
        },
        {
            label: "Credited subjects",
            value: includeCredited ? "Included in GWA" : "Excluded from GWA",
            tone: includeCredited ? "default" : "amber",
        },
        {
            label: "Incomplete (INC)",
            value: treatIncompleteAs === "fail" ? "Treated as failing" : "Excluded until completed",
        },
        {
            label: "0-unit subjects",
            value: excludeZeroUnits ? "Excluded from GWA" : "Included",
        },
        {
            label: "Keyword exclusions",
            value: excludedKeywords.length > 0 ? `${excludedKeywords.join(", ")} (configured in Grading Policy)` : "None configured",
            tone: excludedKeywords.length > 0 ? "amber" : "default",
        },
    ];

    if (excludedSubjectIdsCount > 0) {
        activeRules.push({
            label: "Subject exclusions",
            value: `${excludedSubjectIdsCount} specific subject${excludedSubjectIdsCount === 1 ? "" : "s"} exempted in Grading Policy`,
            tone: "amber",
        });
    }

    return {
        result,
        weightedSum,
        rawGwa,
        formattedGwa: formatGwa(result, config),
        formula: gwaFormula,
        formulaLabel,
        formulaExpression,
        divisorLabel,
        policyName: config.name || "School Grading Policy",
        policyVersion: config.policy_version ?? null,
        excludedKeywords,
        excludedSubjectIdsCount,
        activeRules,
        includedRows,
        excludedPolicyRows,
        excludedStatusRows,
        pendingRows,
        allRows: [...includedRows, ...excludedPolicyRows, ...excludedStatusRows, ...pendingRows],
    };
}

export function computeGwa(items: GwaItemLike[], options: ComputeGwaOptions = {}): GwaResult {
    return computeGwaBreakdown(items, options).result;
}

export function isCollegeStudentType(studentType: string | null | undefined): boolean {
    return (studentType ?? "college").trim().toLowerCase() !== "shs";
}

function hasRecordedChecklistGrade(item: ChecklistSummaryItemLike): boolean {
    const rawGrade = item.grade;
    const rawSymbol = item.grade_symbol;
    const hasGrade = rawGrade !== null && rawGrade !== undefined && rawGrade !== "" && rawGrade !== "-" && rawGrade !== "—";
    const hasSymbol = rawSymbol !== null && rawSymbol !== undefined && rawSymbol.trim() !== "" && rawSymbol.trim() !== "-" && rawSymbol.trim() !== "—";
    const hasOutcome = typeof item.grade_outcome === "string" && item.grade_outcome.trim() !== "";

    return hasGrade || hasSymbol || hasOutcome;
}

export function resolveChecklistItemOutcome(
    item: ChecklistSummaryItemLike,
    config?: Partial<GradingConfig> | null,
): "pass" | "fail" | "dropped" | "incomplete" | "non_credit" | null {
    const resolved = resolveConfig(config);
    const zeroIsDropped = resolved.zero_is_dropped ?? false;
    const numericGrade = parseNumericGrade(item.grade);
    const normalizedOutcome = typeof item.grade_outcome === "string" ? item.grade_outcome.trim().toLowerCase() : "";

    if (normalizedOutcome === "withdrawn" || normalizedOutcome === "dropped") {
        return "dropped";
    }
    if (zeroIsDropped && numericGrade === 0) {
        return "dropped";
    }
    if (normalizedOutcome === "pass" || normalizedOutcome === "passed") {
        return "pass";
    }
    if (normalizedOutcome === "fail" || normalizedOutcome === "failed") {
        return "fail";
    }
    if (normalizedOutcome === "incomplete") {
        return "incomplete";
    }
    if (normalizedOutcome === "non_credit") {
        return "non_credit";
    }

    const gradeCandidate = item.grade_symbol ?? item.grade;
    const band = resolveItemBand(gradeCandidate, resolved, item.classification) ?? resolveItemBand(item.grade, resolved, item.classification);
    if (band) {
        return band.outcome === "withdrawn" ? "dropped" : band.outcome;
    }

    if (typeof gradeCandidate === "string") {
        const token = gradeCandidate.trim().toUpperCase();
        if (token === "P" || token === "PASSED" || token === "S" || token === "SATISFACTORY") {
            return "pass";
        }
        if (token === "F" || token === "FAILED" || token === "FAIL") {
            return "fail";
        }
        if (token === "DRP" || token === "DROPPED" || token === "DROP" || token === "W" || token === "WITHDRAWN") {
            return "dropped";
        }
        if (token === "INC" || token === "INCOMPLETE") {
            return "incomplete";
        }
    }

    if (numericGrade !== null) {
        return isPassingGrade(numericGrade, resolved, item.classification) ? "pass" : "fail";
    }

    const normalizedStatus = typeof item.status === "string" ? item.status.trim().toLowerCase() : "";
    if (normalizedStatus === "completed" || normalizedStatus === "passed") {
        return "pass";
    }
    if (normalizedStatus === "failed") {
        return "fail";
    }
    if (normalizedStatus === "dropped" || normalizedStatus === "withdrawn") {
        return "dropped";
    }
    if (normalizedStatus === "incomplete") {
        return "incomplete";
    }

    return null;
}

export function isSubjectFailed(item: ChecklistSummaryItemLike, config?: Partial<GradingConfig> | null): boolean {
    return resolveChecklistItemOutcome(item, config) === "fail";
}

export function resolveDisplayedSubjectUnits(
    item: ChecklistSummaryItemLike,
    config?: Partial<GradingConfig> | null,
    isCollege = true,
): number {
    const rawUnits = Number(item.units);
    const units = Number.isFinite(rawUnits) && rawUnits > 0 ? rawUnits : 0;

    if (isCollege && isSubjectFailed(item, config)) {
        return 0;
    }

    return units;
}

export function computeChecklistSummary(
    items: ChecklistSummaryItemLike[],
    options: ComputeGwaOptions = {},
): ChecklistSummaryResult {
    const config = resolveConfig(options.config);

    let totalSubjects = 0;
    let gradedSubjects = 0;
    let passedSubjects = 0;
    let failedSubjects = 0;
    let totalUnits = 0;
    let earnedUnits = 0;

    for (const item of items) {
        if (item.classification === "non_credited") {
            continue;
        }

        const rawUnits = Number(item.units);
        const units = Number.isFinite(rawUnits) && rawUnits > 0 ? rawUnits : 0;
        totalSubjects += 1;
        totalUnits += units;

        const outcome = resolveChecklistItemOutcome(item, config);
        const isGraded =
            hasRecordedChecklistGrade(item) ||
            outcome === "pass" ||
            outcome === "fail" ||
            outcome === "dropped" ||
            outcome === "incomplete";

        if (isGraded) {
            gradedSubjects += 1;
        }

        if (outcome === "pass") {
            passedSubjects += 1;
            earnedUnits += units;
        } else if (outcome === "fail") {
            failedSubjects += 1;
        }
    }

    return {
        totalSubjects,
        gradedSubjects,
        passedSubjects,
        failedSubjects,
        totalUnits: Math.round(totalUnits * 100) / 100,
        earnedUnits: Math.round(earnedUnits * 100) / 100,
    };
}

export function formatGwa(result: GwaResult, config?: Partial<GradingConfig> | null): string {
    if (result.gwa === null || !Number.isFinite(result.gwa)) {
        return "—";
    }
    const resolved = resolveConfig(config);
    const places = Math.max(0, Math.min(6, resolved.decimal_places));
    const factor = 10 ** places;
    const epsilon = Number.EPSILON * Math.max(1, Math.abs(result.gwa));
    const rounded = Math.round((result.gwa + Math.sign(result.gwa) * epsilon) * factor) / factor;
    return rounded.toFixed(places);
}

export function gwaToneClass(result: GwaResult, config?: Partial<GradingConfig> | null): string {
    if (result.gwa === null || result.scale === null) {
        return "text-muted-foreground";
    }
    const normalizedGrade =
        result.divisorType === "subjects" && result.gradedUnits > 0 ? (result.gwa * result.divisor) / result.gradedUnits : result.gwa;
    return isPassingGrade(normalizedGrade, config) ? "text-green-600" : "text-destructive";
}

export function gradeScaleLabel(_scale: GradeScale | null, config?: Partial<GradingConfig> | null): string | null {
    const resolved = resolveConfig(config);
    if (resolved.input_type !== "numeric") {
        return "symbol";
    }

    return `${resolved.numeric_min}–${resolved.numeric_max}`;
}

export function formatPolicyGrade(grade: number | string | null | undefined, config?: Partial<GradingConfig> | null): string {
    if (grade === null || grade === undefined || grade === "") {
        return "—";
    }
    const resolved = resolveConfig(config);
    if (resolved.input_type === "symbol" && typeof grade === "string" && Number.isNaN(Number(grade))) {
        return grade;
    }
    const num = typeof grade === "number" ? grade : Number(grade);
    if (!Number.isFinite(num)) {
        return String(grade);
    }
    const places = Math.max(0, Math.min(4, resolved.decimal_places ?? 2));
    return num.toFixed(places);
}

export function evaluatePolicyGrade(
    gradeOrSymbol: number | string | null | undefined,
    config?: Partial<GradingConfig> | null,
): {
    band: GradingConfig["bands"][number] | null;
    label: string;
    outcome: GradingConfig["bands"][number]["outcome"] | null;
    symbol: string | null;
    qualityPoints: number | null;
    isPassing: boolean;
} {
    const resolved = resolveConfig(config);
    if (gradeOrSymbol === null || gradeOrSymbol === undefined || gradeOrSymbol === "") {
        return { band: null, label: "", outcome: null, symbol: null, qualityPoints: null, isPassing: false };
    }

    const band = resolveItemBand(gradeOrSymbol, resolved, "internal");
    if (band) {
        return {
            band,
            label: band.label || gradeOutcomeStatusLabel(band.outcome, band.outcome),
            outcome: band.outcome,
            symbol: band.symbol ?? (resolved.input_type === "numeric" ? formatPolicyGrade(gradeOrSymbol, resolved) : String(gradeOrSymbol)),
            qualityPoints: band.quality_points ?? null,
            isPassing: band.outcome === "pass",
        };
    }

    const num = parseNumericGrade(gradeOrSymbol);
    if (num !== null && resolved.input_type === "numeric") {
        const passBands = resolved.bands.filter((b) => b.outcome === "pass");
        let isPass = false;
        if (passBands.length > 0) {
            if (resolved.direction === "lower_is_better") {
                const maxPass = Math.max(...passBands.map((b) => b.max ?? resolved.numeric_max));
                isPass = num >= resolved.numeric_min && num <= maxPass;
            } else {
                const minPass = Math.min(...passBands.map((b) => b.min ?? resolved.numeric_min));
                isPass = num >= minPass && num <= resolved.numeric_max;
            }
        }
        return {
            band: null,
            label: isPass ? "Passing" : "Failing",
            outcome: isPass ? "pass" : "fail",
            symbol: formatPolicyGrade(num, resolved),
            qualityPoints: null,
            isPassing: isPass,
        };
    }

    return { band: null, label: "", outcome: null, symbol: String(gradeOrSymbol), qualityPoints: null, isPassing: false };
}

export function computeScaleProgress(
    value: number | string | null | undefined,
    symbol?: string | null,
    config?: Partial<GradingConfig> | null,
): number {
    const resolved = resolveConfig(config);
    if (resolved.input_type === "symbol") {
        const sym = symbol ?? (typeof value === "string" ? value : null);
        if (!sym) return 0;
        const band = resolveItemBand(sym, resolved, "internal");
        if (!band) return 0;

        const qps = resolved.bands.map((b) => b.quality_points).filter((q): q is number => typeof q === "number" && Number.isFinite(q));
        if (qps.length > 0 && typeof band.quality_points === "number") {
            const maxQp = Math.max(...qps);
            const minQp = Math.min(0, ...qps);
            const span = Math.max(0.0001, maxQp - minQp);
            return Math.max(0, Math.min(100, ((band.quality_points - minQp) / span) * 100));
        }

        if (band.outcome === "fail") return 20;
        if (band.outcome === "pass") {
            const passBands = [...resolved.bands]
                .filter((b) => b.outcome === "pass")
                .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));
            const idx = Math.max(0, passBands.findIndex((b) => b.id === band.id || b.symbol === band.symbol));
            const ratio = 1.0 - idx * (0.5 / Math.max(1, passBands.length));
            return Math.max(50, Math.min(100, ratio * 100));
        }
        return 0;
    }

    const num = parseNumericGrade(value);
    if (num === null) return 0;
    const min = resolved.numeric_min ?? 0;
    const max = resolved.numeric_max ?? 100;
    const span = Math.max(0.0001, max - min);
    const ratio = resolved.direction === "lower_is_better" ? (max - num) / span : (num - min) / span;
    return Math.max(0, Math.min(100, ratio * 100));
}

export function computeAcademicStanding(
    value: number | string | null | undefined,
    symbol?: string | null,
    config?: Partial<GradingConfig> | null,
): { label: string; tone: "emerald" | "blue" | "amber" | "rose" | "muted" } {
    const resolved = resolveConfig(config);
    const target = resolved.input_type === "symbol" ? (symbol ?? value) : value;
    if (target === null || target === undefined || target === "") {
        return { label: "Pending", tone: "muted" };
    }

    const evalResult = evaluatePolicyGrade(target, resolved);
    if (!evalResult.outcome) {
        return { label: "Pending", tone: "muted" };
    }
    if (evalResult.outcome === "fail") {
        return { label: "Failing", tone: "rose" };
    }
    if (evalResult.outcome === "incomplete" || evalResult.outcome === "withdrawn" || evalResult.outcome === "non_credit") {
        return { label: gradeOutcomeStatusLabel(evalResult.outcome, evalResult.label), tone: "amber" };
    }

    if (resolved.input_type === "symbol") {
        const qps = resolved.bands.map((b) => b.quality_points).filter((q): q is number => typeof q === "number" && Number.isFinite(q));
        if (qps.length > 0 && evalResult.qualityPoints !== null) {
            const maxQp = Math.max(...qps);
            const passQps = resolved.bands
                .filter((b) => b.outcome === "pass" && typeof b.quality_points === "number")
                .map((b) => b.quality_points as number);
            const minPassQp = passQps.length > 0 ? Math.min(...passQps) : 0;
            const threshold = minPassQp + 0.75 * (maxQp - minPassQp);
            return evalResult.qualityPoints >= threshold
                ? { label: "Dean's list", tone: "emerald" }
                : { label: "Good standing", tone: "blue" };
        }
        const passBands = [...resolved.bands]
            .filter((b) => b.outcome === "pass")
            .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));
        const idx = passBands.findIndex((b) => b.id === evalResult.band?.id || b.symbol === evalResult.symbol);
        return idx === 0 ? { label: "Dean's list", tone: "emerald" } : { label: "Good standing", tone: "blue" };
    }

    const num = parseNumericGrade(target);
    if (num === null) return { label: "Good standing", tone: "blue" };

    const passBands = resolved.bands.filter((b) => b.outcome === "pass");
    const min = resolved.numeric_min ?? 0;
    const max = resolved.numeric_max ?? 100;

    if (resolved.direction === "lower_is_better") {
        const passingBound = passBands.length > 0 ? Math.max(...passBands.map((b) => b.max ?? 3.0)) : min + 0.5 * (max - min);
        const deansThreshold = min + 0.25 * (passingBound - min);
        if (num <= deansThreshold) return { label: "Dean's list", tone: "emerald" };
        if (num <= passingBound) return { label: "Good standing", tone: "blue" };
        return { label: "Academic watch", tone: "amber" };
    }

    const passingBound = passBands.length > 0 ? Math.min(...passBands.map((b) => b.min ?? min + 0.75 * (max - min))) : min + 0.75 * (max - min);
    const deansThreshold = passingBound + 0.75 * (max - passingBound);
    if (num >= deansThreshold) return { label: "Dean's list", tone: "emerald" };
    if (num >= passingBound) return { label: "Good standing", tone: "blue" };
    return { label: "Academic watch", tone: "amber" };
}

export function getPassingThresholdDescription(config?: Partial<GradingConfig> | null): string {
    const resolved = resolveConfig(config);
    if (resolved.input_type === "symbol") {
        const passSymbols = resolved.bands
            .filter((b) => b.outcome === "pass" && b.symbol)
            .map((b) => b.symbol as string);
        return passSymbols.length > 0 ? `Passing: ${passSymbols.join(", ")}` : "Symbolic grading";
    }
    const passBands = resolved.bands.filter((b) => b.outcome === "pass");
    if (resolved.direction === "lower_is_better") {
        const threshold = passBands.length > 0 ? Math.max(...passBands.map((b) => b.max ?? 3.0)) : 3.0;
        return `${formatPolicyGrade(threshold, resolved)} or lower to pass`;
    }
    const threshold = passBands.length > 0 ? Math.min(...passBands.map((b) => b.min ?? 75)) : 75;
    return `${formatPolicyGrade(threshold, resolved)}+ to pass`;
}

export function percentageToPolicyScale(pct: number, config?: Partial<GradingConfig> | null): { numeric: number | null; symbol: string | null } {
    const resolved = resolveConfig(config);
    const clampedPct = Math.max(0, Math.min(100, pct));

    if (resolved.input_type === "symbol") {
        const passBands = [...resolved.bands]
            .filter((b) => b.outcome === "pass")
            .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));
        const failBands = [...resolved.bands]
            .filter((b) => b.outcome === "fail")
            .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));

        if (clampedPct < 75) {
            return { numeric: null, symbol: failBands[0]?.symbol ?? null };
        }
        if (passBands.length === 0) {
            return { numeric: null, symbol: null };
        }
        const bucket = Math.min(passBands.length - 1, Math.floor(((100 - clampedPct) / 25.0001) * passBands.length));
        return { numeric: null, symbol: passBands[Math.max(0, bucket)]?.symbol ?? null };
    }

    const min = resolved.numeric_min ?? 0;
    const max = resolved.numeric_max ?? 100;
    const passBands = resolved.bands.filter((b) => b.outcome === "pass");
    const sourcePassing = 75.0;
    const isPass = clampedPct >= sourcePassing;

    let val: number;
    if (resolved.direction === "lower_is_better") {
        const targetPassing = passBands.length > 0 ? Math.max(...passBands.map((b) => b.max ?? min + 0.5 * (max - min))) : max - 0.5 * (max - min);
        val = isPass
            ? targetPassing - ((clampedPct - sourcePassing) / 25.0) * (targetPassing - min)
            : targetPassing + ((sourcePassing - clampedPct) / 75.0) * (max - targetPassing);
    } else {
        const targetPassing = passBands.length > 0 ? Math.min(...passBands.map((b) => b.min ?? min + 0.75 * (max - min))) : min + 0.75 * (max - min);
        val = isPass
            ? targetPassing + ((clampedPct - sourcePassing) / 25.0) * (max - targetPassing)
            : targetPassing - ((sourcePassing - clampedPct) / 75.0) * (targetPassing - min);
    }

    const clamped = Math.max(min, Math.min(max, val));
    const places = Math.max(0, Math.min(4, resolved.decimal_places ?? 2));
    const rounded = Number(clamped.toFixed(places));
    return { numeric: rounded, symbol: null };
}
