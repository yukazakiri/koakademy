import { useCallback, useEffect, useMemo, useRef, useState } from "react";

import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from "@/components/ui/alert-dialog";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Switch } from "@/components/ui/switch";
import { DEFAULT_GRADING_CONFIG, evaluatePolicyGrade, formatPolicyGrade, getPassingThresholdDescription, type GradingConfig } from "@/lib/gwa";
import type { GradingComponentPayload, GradingConfigPayload } from "@/pages/administrators/system-management/types";
import type { SyncPreviewResponse } from "@/types/class-detail-types";
import { router, usePage } from "@inertiajs/react";
import axios from "axios";
import { ArrowRightLeft, Calculator, Download, Info, Loader2, Lock, Save, Search, Send, ShieldCheck, Upload } from "lucide-react";
import { toast } from "sonner";

type StudentRow = {
    id: number | string;
    name: string;
    studentId?: string;
    student_id?: string;
    is_grades_finalized?: boolean;
    is_grades_verified?: boolean;
    grades: {
        prelim?: number | null;
        midterm?: number | null;
        final?: number | null;
        average?: number | null;
        symbol?: string | null;
        outcome?: string | null;
        quality_points?: number | null;
        components?: Record<string, number | null>;
    };
};

type GradeRow = {
    enrollmentId: number | string;
    name: string;
    studentId: string;
    isFinalized: boolean;
    isVerified: boolean;
    components: Record<string, string>;
    average: string;
    symbol: string;
};

interface GradesFinalizedSummary {
    total: number;
    finalized: number;
    all_finalized: boolean;
    any_finalized?: boolean;
}

interface GradeSheetProps {
    classId: number | string;
    students: StudentRow[];
    autoAverageDefault?: boolean;
    gradingPolicy?: GradingConfigPayload;
    gradesFinalized?: GradesFinalizedSummary;
    isShs?: boolean;
    syncModalOpenExternal?: boolean;
    onSyncModalOpenChange?: (open: boolean) => void;
    initialSyncTermKey?: string;
}

const fallbackComponents: GradingComponentPayload[] = [
    { id: "prelim", key: "prelim", label: "Prelim", weight: 30, required: true, sort_order: 0 },
    { id: "midterm", key: "midterm", label: "Midterm", weight: 30, required: true, sort_order: 1 },
    { id: "final", key: "final", label: "Final", weight: 40, required: true, sort_order: 2 },
];

function escapeCsvCell(raw: string): string {
    const trimmedLeading = raw.replace(/^[\s\t\r\n]+/, "");
    const safe = trimmedLeading.length > 0 && ["=", "+", "-", "@"].includes(trimmedLeading[0]) ? `'${raw}` : raw;
    if (/[",\r\n]/.test(safe)) {
        return `"${safe.replace(/"/g, '""')}"`;
    }
    return safe;
}

function parseCsvRows(text: string): string[][] {
    const cleaned = text.replace(/^\uFEFF/, "");
    const rows: string[][] = [];
    let currentRow: string[] = [];
    let currentField = "";
    let inQuotes = false;

    for (let i = 0; i < cleaned.length; i++) {
        const char = cleaned[i];
        const nextChar = cleaned[i + 1];

        if (inQuotes) {
            if (char === '"' && nextChar === '"') {
                currentField += '"';
                i++;
            } else if (char === '"') {
                inQuotes = false;
            } else {
                currentField += char;
            }
        } else if (char === '"') {
            inQuotes = true;
        } else if (char === ",") {
            currentRow.push(currentField.trim());
            currentField = "";
        } else if (char === "\r" && nextChar === "\n") {
            currentRow.push(currentField.trim());
            rows.push(currentRow);
            currentRow = [];
            currentField = "";
            i++;
        } else if (char === "\n" || char === "\r") {
            currentRow.push(currentField.trim());
            rows.push(currentRow);
            currentRow = [];
            currentField = "";
        } else {
            currentField += char;
        }
    }

    if (currentField.length > 0 || currentRow.length > 0) {
        currentRow.push(currentField.trim());
        rows.push(currentRow);
    }

    return rows.filter((row) => row.some((cell) => cell !== ""));
}

function formatSyncSkipReason(reason?: string | null): string {
    switch (reason) {
        case "no_classwork_scores":
            return "No scores yet";
        case "unchanged":
            return "Up to date";
        case "finalized":
        case "verified":
            return "Locked · Skipped";
        case "shs_lis_managed":
            return "LIS Managed";
        default:
            return reason ?? "Up to date";
    }
}

export function GradeSheet({
    classId,
    students,
    autoAverageDefault = true,
    gradingPolicy,
    gradesFinalized,
    isShs = false,
    syncModalOpenExternal,
    onSyncModalOpenChange,
    initialSyncTermKey,
}: GradeSheetProps) {
    const pageProps = usePage<{
        students?: Array<{
            id: number | string;
            is_grades_finalized?: boolean;
            is_grades_verified?: boolean;
            grades?: { symbol?: string | null };
        }>;
        gradesFinalized?: GradesFinalizedSummary;
    }>().props;

    const resolvedPolicy = useMemo<GradingConfig>(
        () => (gradingPolicy ? { ...DEFAULT_GRADING_CONFIG, ...gradingPolicy } : DEFAULT_GRADING_CONFIG),
        [gradingPolicy],
    );

    const pageFinalizedById = useMemo(() => {
        const map = new Map<string, { finalized: boolean; verified: boolean; symbol?: string | null }>();
        for (const item of pageProps.students ?? []) {
            map.set(String(item.id), {
                finalized: Boolean(item.is_grades_finalized),
                verified: Boolean(item.is_grades_verified),
                symbol: item.grades?.symbol,
            });
        }
        return map;
    }, [pageProps.students]);

    const isSymbolic = resolvedPolicy.input_type === "symbol";
    const decimalPlaces = Math.max(0, Math.min(4, resolvedPolicy.decimal_places ?? 2));
    const availableSymbols = useMemo(
        () => resolvedPolicy.bands?.map((b) => b.symbol).filter((s): s is string => Boolean(s)) ?? [],
        [resolvedPolicy.bands],
    );

    const components = useMemo(
        () =>
            resolvedPolicy.components?.length
                ? [...resolvedPolicy.components].sort((left, right) => left.sort_order - right.sort_order)
                : fallbackComponents,
        [resolvedPolicy.components],
    );

    const [autoAverageEnabled, setAutoAverageEnabled] = useState(autoAverageDefault);
    const [isSavingGrades, setIsSavingGrades] = useState(false);
    const [searchQuery, setSearchQuery] = useState("");
    const fileInputRef = useRef<HTMLInputElement>(null);
    const cellRefs = useRef<Record<string, Array<HTMLInputElement | HTMLSelectElement | null>>>({});

    const setCellRef = useCallback((colKey: string, rowIndex: number, el: HTMLInputElement | HTMLSelectElement | null) => {
        if (!cellRefs.current[colKey]) {
            cellRefs.current[colKey] = [];
        }
        cellRefs.current[colKey][rowIndex] = el;
    }, []);

    const handleVerticalKeyDown = useCallback(
        (event: React.KeyboardEvent<HTMLInputElement | HTMLSelectElement>, colKey: string, rowIndex: number, totalRows: number) => {
            if (event.key === "ArrowDown" || event.key === "Enter") {
                event.preventDefault();
                for (let next = rowIndex + 1; next < totalRows; next++) {
                    const target = cellRefs.current[colKey]?.[next];
                    if (target && !target.disabled) {
                        target.focus();
                        if (target instanceof HTMLInputElement) target.select();
                        return;
                    }
                }
            } else if (event.key === "ArrowUp") {
                event.preventDefault();
                for (let prev = rowIndex - 1; prev >= 0; prev--) {
                    const target = cellRefs.current[colKey]?.[prev];
                    if (target && !target.disabled) {
                        target.focus();
                        if (target instanceof HTMLInputElement) target.select();
                        return;
                    }
                }
            }
        },
        [],
    );

    const initialRows = useMemo<GradeRow[]>(
        () =>
            students.map((student) => {
                const legacy: Record<string, number | null | undefined> = {
                    prelim: student.grades.prelim,
                    midterm: student.grades.midterm,
                    final: student.grades.final,
                };
                const source = student.grades.components && Object.keys(student.grades.components).length > 0 ? student.grades.components : legacy;
                const gradeComponents = Object.fromEntries(
                    components.map((component) => [component.key, source[component.key] == null ? "" : String(source[component.key])]),
                );
                const pageMeta = pageFinalizedById.get(String(student.id));
                const isFinalized =
                    student.is_grades_finalized !== undefined ? Boolean(student.is_grades_finalized) : Boolean(pageMeta?.finalized);
                const isVerified =
                    student.is_grades_verified !== undefined ? Boolean(student.is_grades_verified) : Boolean(pageMeta?.verified);

                return {
                    enrollmentId: student.id,
                    name: student.name,
                    studentId: student.studentId ?? student.student_id ?? "",
                    isFinalized,
                    isVerified,
                    components: gradeComponents,
                    average: student.grades.average == null ? "" : String(student.grades.average),
                    symbol: student.grades.symbol ?? pageMeta?.symbol ?? "",
                };
            }),
        [components, pageFinalizedById, students],
    );

    const initialRowsSnapshot = JSON.stringify([classId, initialRows]);
    const previousRowsSnapshot = useRef(initialRowsSnapshot);
    const [gradeRows, setGradeRows] = useState(initialRows);
    const [isDirty, setIsDirty] = useState(false);
    const [showSubmitDialog, setShowSubmitDialog] = useState(false);
    const [isSubmittingGrades, setIsSubmittingGrades] = useState(false);

    // Sync from Classwork modal state
    const [internalSyncOpen, setInternalSyncOpen] = useState(false);
    const syncOpen = syncModalOpenExternal !== undefined ? syncModalOpenExternal : internalSyncOpen;
    const setSyncOpen = useCallback(
        (next: boolean) => {
            if (onSyncModalOpenChange) {
                onSyncModalOpenChange(next);
            } else {
                setInternalSyncOpen(next);
            }
        },
        [onSyncModalOpenChange],
    );

    const syncTermOptions = useMemo(() => {
        if (isSymbolic) {
            return [{ key: "overall", label: "Overall Classwork Grade" }];
        }
        return components.map((c) => ({ key: c.key, label: `${c.label} (${c.weight}%)` }));
    }, [components, isSymbolic]);

    const [syncTermKey, setSyncTermKey] = useState<string>(() => initialSyncTermKey || syncTermOptions[0]?.key || "midterm");
    const [syncPreview, setSyncPreview] = useState<SyncPreviewResponse | null>(null);
    const [loadingSyncPreview, setLoadingSyncPreview] = useState(false);
    const [applyingSync, setApplyingSync] = useState(false);
    const syncRequest = useRef(0);

    useEffect(() => {
        if (initialSyncTermKey) {
            setSyncTermKey(initialSyncTermKey);
        }
    }, [initialSyncTermKey]);

    const fetchSyncPreview = useCallback(
        async (termKey: string) => {
            const request = ++syncRequest.current;
            setSyncPreview(null);
            setLoadingSyncPreview(true);
            try {
                const response = await axios.get(`/faculty/classes/${classId}/grades/sync-preview`, {
                    params: { term_period_key: termKey },
                });
                if (request === syncRequest.current) {
                    setSyncPreview((response.data?.data ?? response.data) as SyncPreviewResponse);
                }
            } catch (error: unknown) {
                if (request !== syncRequest.current) return;
                const axiosErr = error as { response?: { data?: { message?: string } } };
                toast.error(axiosErr.response?.data?.message ?? "Unable to preview classwork grades.");
                setSyncPreview(null);
            } finally {
                if (request === syncRequest.current) setLoadingSyncPreview(false);
            }
        },
        [classId],
    );

    useEffect(() => {
        if (syncOpen && !isShs) {
            const effectiveKey = syncTermOptions.some((opt) => opt.key === syncTermKey)
                ? syncTermKey
                : (syncTermOptions[0]?.key ?? "midterm");
            if (effectiveKey !== syncTermKey) {
                setSyncTermKey(effectiveKey);
            }
            void fetchSyncPreview(effectiveKey);
        }
        return () => {
            syncRequest.current++;
        };
    }, [fetchSyncPreview, isShs, syncOpen, syncTermKey, syncTermOptions]);

    const handleApplySync = async () => {
        if (isShs || applyingSync || isDirty || loadingSyncPreview || !syncPreview || syncPreview.term_period_key !== syncTermKey) return;
        setApplyingSync(true);
        try {
            await axios.post(`/faculty/classes/${classId}/grades/sync-from-classwork`, {
                term_period_key: syncTermKey,
            });
            toast.success("Proposed classwork grades synced to official sheet.");
            setSyncOpen(false);
            router.reload({
                only: ["students", "gradesFinalized", "classwork_gradebook"],
                preserveScroll: true,
                onFinish: () => setApplyingSync(false),
            });
        } catch (error: unknown) {
            const axiosErr = error as { response?: { data?: { message?: string } } };
            toast.error(axiosErr.response?.data?.message ?? "Unable to sync classwork grades.");
            setApplyingSync(false);
        }
    };

    useEffect(() => {
        if (previousRowsSnapshot.current === initialRowsSnapshot) return;
        previousRowsSnapshot.current = initialRowsSnapshot;
        setGradeRows(initialRows);
        setIsDirty(false);
    }, [initialRows, initialRowsSnapshot]);

    const resolvedFinalizedSummary = useMemo<GradesFinalizedSummary>(() => {
        const direct = gradesFinalized ?? pageProps.gradesFinalized;
        const lockedCount = gradeRows.filter((row) => row.isFinalized || row.isVerified).length;
        const total = gradeRows.length;
        if (direct) {
            return {
                total: direct.total,
                finalized: Math.max(direct.finalized, lockedCount),
                all_finalized: total > 0 && (direct.all_finalized || lockedCount === total),
                any_finalized: direct.any_finalized ?? Math.max(direct.finalized, lockedCount) > 0,
            };
        }
        return {
            total,
            finalized: lockedCount,
            all_finalized: total > 0 && lockedCount === total,
            any_finalized: lockedCount > 0,
        };
    }, [gradeRows, gradesFinalized, pageProps.gradesFinalized]);

    const allFinalized = resolvedFinalizedSummary.all_finalized;
    const anyFinalized = Boolean(resolvedFinalizedSummary.any_finalized || resolvedFinalizedSummary.finalized > 0);
    const sheetReadOnly = isShs || allFinalized;

    const numericRange =
        resolvedPolicy.input_type === "numeric" ? { min: resolvedPolicy.numeric_min, max: resolvedPolicy.numeric_max } : { min: 0, max: 100 };
    const label = resolvedPolicy.name ?? "Default grading policy";

    const isValueOutOfRange = useCallback(
        (raw: string): boolean => {
            const trimmed = raw.trim();
            if (trimmed === "") return false;
            const num = Number(trimmed);
            if (!Number.isFinite(num)) return true;
            return num < numericRange.min || num > numericRange.max;
        },
        [numericRange.max, numericRange.min],
    );

    const hasValidationErrors = useMemo(() => {
        if (isSymbolic) return false;
        return gradeRows.some((row) => {
            if (row.isFinalized || row.isVerified) return false;
            if (!autoAverageEnabled && isValueOutOfRange(row.average)) return true;
            return components.some((c) => isValueOutOfRange(row.components[c.key] ?? ""));
        });
    }, [autoAverageEnabled, components, gradeRows, isSymbolic, isValueOutOfRange]);

    const gradedCount = useMemo(() => {
        return gradeRows.filter((row) => {
            if (isSymbolic) {
                return row.symbol.trim() !== "";
            }
            if (row.average.trim() !== "") {
                return true;
            }
            const requiredComponents = components.filter((c) => c.required);
            if (requiredComponents.length > 0) {
                return requiredComponents.every((c) => (row.components[c.key] ?? "").trim() !== "");
            }
            return components.some((c) => (row.components[c.key] ?? "").trim() !== "");
        }).length;
    }, [components, gradeRows, isSymbolic]);

    const classStats = useMemo(() => {
        const numericValues: number[] = [];
        let passingCount = 0;
        let evaluatedCount = 0;

        for (const row of gradeRows) {
            const target = isSymbolic ? row.symbol.trim() : row.average.trim();
            if (!target) continue;
            const evaluation = evaluatePolicyGrade(target, resolvedPolicy);
            if (evaluation.outcome) {
                evaluatedCount += 1;
                if (evaluation.isPassing) passingCount += 1;
            }
            if (!isSymbolic) {
                const n = Number(target);
                if (Number.isFinite(n) && n >= numericRange.min && n <= numericRange.max) {
                    numericValues.push(n);
                }
            }
        }

        const mean = numericValues.length > 0 ? numericValues.reduce((sum, v) => sum + v, 0) / numericValues.length : null;
        const best =
            numericValues.length > 0
                ? resolvedPolicy.direction === "lower_is_better"
                    ? Math.min(...numericValues)
                    : Math.max(...numericValues)
                : null;
        const lowest =
            numericValues.length > 0
                ? resolvedPolicy.direction === "lower_is_better"
                    ? Math.max(...numericValues)
                    : Math.min(...numericValues)
                : null;
        const passRate = evaluatedCount > 0 ? Math.round((passingCount / evaluatedCount) * 100) : null;

        return { mean, best, lowest, passingCount, evaluatedCount, passRate };
    }, [gradeRows, isSymbolic, resolvedPolicy]);

    const visibleRows = useMemo(() => {
        const query = searchQuery.trim().toLowerCase();
        if (!query) return gradeRows;
        return gradeRows.filter((row) => row.name.toLowerCase().includes(query) || row.studentId.toLowerCase().includes(query));
    }, [gradeRows, searchQuery]);

    // Re-normalize weights across entered components when optional (required === false) components are blank.
    const calculateAverage = useCallback(
        (componentsForStudent: Record<string, string>): string => {
            let weightedSum = 0;
            let enteredWeightSum = 0;

            for (const component of components) {
                const raw = (componentsForStudent[component.key] ?? "").trim();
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
            const renormalized = weightedSum / (enteredWeightSum / 100);
            const scale = 10 ** decimalPlaces;
            const rounded = Math.round((renormalized + Number.EPSILON * Math.abs(renormalized)) * scale) / scale;
            return rounded.toFixed(decimalPlaces);
        },
        [components, decimalPlaces],
    );

    const updateComponent = (enrollmentId: number | string, key: string, value: string) => {
        if (isShs) return;
        setIsDirty(true);
        setGradeRows((previous) =>
            previous.map((row) => {
                if (row.enrollmentId !== enrollmentId || row.isFinalized || row.isVerified) return row;
                const componentValues = { ...row.components, [key]: value };
                return {
                    ...row,
                    components: componentValues,
                    average: autoAverageEnabled ? calculateAverage(componentValues) : row.average,
                };
            }),
        );
    };

    const updateManualAverage = (enrollmentId: number | string, value: string) => {
        if (isShs || autoAverageEnabled) return;
        setIsDirty(true);
        setGradeRows((previous) =>
            previous.map((row) => {
                if (row.enrollmentId !== enrollmentId || row.isFinalized || row.isVerified) return row;
                return { ...row, average: value };
            }),
        );
    };

    const updateSymbol = (enrollmentId: number | string, symbol: string) => {
        if (isShs) return;
        setIsDirty(true);
        setGradeRows((previous) =>
            previous.map((row) =>
                row.enrollmentId === enrollmentId && !row.isFinalized && !row.isVerified ? { ...row, symbol } : row,
            ),
        );
    };

    const handleToggleAutoAverage = (checked: boolean) => {
        setAutoAverageEnabled(checked);
        if (checked) {
            setIsDirty(true);
            setGradeRows((previous) =>
                previous.map((row) => {
                    if (row.isFinalized || row.isVerified) return row;
                    const recomputed = calculateAverage(row.components);
                    return { ...row, average: recomputed };
                }),
            );
        }
    };

    const handleExportCsv = () => {
        const lines: string[] = [];
        if (isSymbolic) {
            lines.push(["student_id", "student_name", "symbol"].join(","));
            for (const row of gradeRows) {
                lines.push([escapeCsvCell(row.studentId), escapeCsvCell(row.name), escapeCsvCell(row.symbol)].join(","));
            }
        } else {
            const componentKeys = components.map((c) => c.key);
            const isDefaultTriplet =
                componentKeys.length === 3 &&
                componentKeys.includes("prelim") &&
                componentKeys.includes("midterm") &&
                (componentKeys.includes("final") || componentKeys.includes("finals"));
            const headerKeys = isDefaultTriplet ? ["prelim", "midterm", "final"] : componentKeys;
            lines.push(["student_id", "student_name", ...headerKeys, "average"].join(","));

            for (const row of gradeRows) {
                const values = headerKeys.map((key) => {
                    const value = row.components[key] ?? (key === "final" ? row.components["finals"] : "") ?? "";
                    return escapeCsvCell(value);
                });
                lines.push([escapeCsvCell(row.studentId), escapeCsvCell(row.name), ...values, escapeCsvCell(row.average)].join(","));
            }
        }

        const blob = new Blob([lines.join("\n")], { type: "text/csv;charset=utf-8;" });
        const url = URL.createObjectURL(blob);
        const anchor = document.createElement("a");
        anchor.href = url;
        anchor.download = `gradesheet-class-${classId}.csv`;
        document.body.appendChild(anchor);
        anchor.click();
        document.body.removeChild(anchor);
        URL.revokeObjectURL(url);
        toast.success("CSV gradebook exported");
    };

    const handleImportCsvFile = async (event: React.ChangeEvent<HTMLInputElement>) => {
        const file = event.target.files?.[0];
        event.target.value = "";
        if (!file || sheetReadOnly) return;

        try {
            const text = await file.text();
            const parsed = parseCsvRows(text);
            if (parsed.length < 2) {
                toast.error("CSV must include a header row and at least one student row.");
                return;
            }

            const headers = parsed[0].map((h) => h.trim().toLowerCase());
            const studentIdIdx = headers.findIndex((h) => ["student_id", "student id", "lrn", "id"].includes(h));
            if (studentIdIdx === -1) {
                toast.error("CSV is missing a required student_id column.");
                return;
            }

            const rowIndexByStudentId = new Map<string, number>();
            gradeRows.forEach((row, index) => {
                const key = row.studentId.trim().toLowerCase();
                if (key !== "") {
                    rowIndexByStudentId.set(key, index);
                }
            });

            const updatedRows = gradeRows.map((row) => ({ ...row, components: { ...row.components } }));
            let imported = 0;
            let skipped = 0;

            for (const csvRow of parsed.slice(1)) {
                const rawId = (csvRow[studentIdIdx] ?? "").replace(/^'/, "").trim().toLowerCase();
                const targetIndex = rowIndexByStudentId.get(rawId);

                if (targetIndex === undefined) {
                    skipped++;
                    continue;
                }

                const targetRow = updatedRows[targetIndex];
                if (targetRow.isFinalized || targetRow.isVerified) {
                    skipped++;
                    continue;
                }

                if (isSymbolic) {
                    const symbolIdx = headers.findIndex((h) => ["symbol", "grade", "grade_symbol"].includes(h));
                    const rawSymbol = symbolIdx >= 0 ? (csvRow[symbolIdx] ?? "").trim() : "";
                    if (rawSymbol === "") {
                        skipped++;
                        continue;
                    }
                    if (availableSymbols.length > 0 && !availableSymbols.some((sym) => sym.toLowerCase() === rawSymbol.toLowerCase())) {
                        skipped++;
                        continue;
                    }
                    const matchedSymbol = availableSymbols.find((sym) => sym.toLowerCase() === rawSymbol.toLowerCase()) ?? rawSymbol;
                    targetRow.symbol = matchedSymbol;
                    imported++;
                    continue;
                }

                let rowValid = true;
                let rowHasAnyScore = false;
                const nextComponents = { ...targetRow.components };

                for (const component of components) {
                    const aliases =
                        component.key === "final"
                            ? ["final", "finals"]
                            : component.key === "finals"
                              ? ["finals", "final"]
                              : [component.key.toLowerCase(), component.label.toLowerCase()];
                    const colIdx = headers.findIndex((h) => aliases.includes(h));
                    if (colIdx === -1) continue;

                    const rawCell = (csvRow[colIdx] ?? "").trim();
                    if (rawCell === "") continue;

                    const num = Number(rawCell);
                    if (!Number.isFinite(num) || num < numericRange.min || num > numericRange.max) {
                        rowValid = false;
                        break;
                    }
                    nextComponents[component.key] = String(num);
                    rowHasAnyScore = true;
                }

                const avgIdx = headers.findIndex((h) => ["average", "total_average", "final_average"].includes(h));
                let importedAvg: string | null = null;
                if (rowValid && avgIdx >= 0) {
                    const rawAvg = (csvRow[avgIdx] ?? "").trim();
                    if (rawAvg !== "") {
                        const avgNum = Number(rawAvg);
                        if (!Number.isFinite(avgNum) || avgNum < numericRange.min || avgNum > numericRange.max) {
                            rowValid = false;
                        } else {
                            importedAvg = String(avgNum);
                            rowHasAnyScore = true;
                        }
                    }
                }

                if (!rowValid || !rowHasAnyScore) {
                    skipped++;
                    continue;
                }

                targetRow.components = nextComponents;
                targetRow.average = autoAverageEnabled ? calculateAverage(nextComponents) : (importedAvg ?? targetRow.average);
                imported++;
            }

            if (imported > 0) {
                setGradeRows(updatedRows);
                setIsDirty(true);
                toast.success(`${imported} rows imported, ${skipped} skipped. Review and click Save grades.`);
            } else {
                toast.warning(`0 rows imported, ${skipped} skipped. Check student IDs and grade bounds (${numericRange.min}–${numericRange.max}).`);
            }
        } catch {
            toast.error("Unable to parse CSV file.");
        }
    };

    const buildGradePayload = () => ({
        grades: gradeRows
            .filter((row) => !row.isFinalized && !row.isVerified)
            .map((row) => ({
                enrollment_id: row.enrollmentId,
                symbol: isSymbolic ? row.symbol || null : null,
                components: Object.fromEntries(Object.entries(row.components).map(([key, value]) => [key, value === "" ? null : Number(value)])),
                average: row.average === "" ? null : Number(row.average),
            })),
    });

    const saveGrades = (onSaved?: () => void) => {
        if (isShs) {
            toast.error("Official SHS term grades are managed through LIS.");
            return;
        }
        if (allFinalized) {
            toast.error("All grades in this class are finalized and locked.");
            return;
        }
        if (hasValidationErrors) {
            toast.error(`Fix out-of-range grades (${numericRange.min}–${numericRange.max}) before saving.`);
            return;
        }
        setIsSavingGrades(true);
        router.put(`/faculty/classes/${classId}/grades`, buildGradePayload(), {
            preserveScroll: true,
            onSuccess: (page) => {
                const flash = (page.props as { flash?: { error?: string; success?: string } })?.flash;
                if (flash?.error) {
                    toast.error(flash.error);
                    return;
                }
                setIsDirty(false);
                toast.success(flash?.success || "Grades saved");
                onSaved?.();
            },
            onError: () => toast.error("Unable to save grades"),
            onFinish: () => setIsSavingGrades(false),
        });
    };

    const confirmAndSubmitGrades = () => {
        if (isShs) return;
        const executeSubmit = () => {
            setIsSubmittingGrades(true);
            router.post(
                `/faculty/classes/${classId}/grades/submit`,
                {},
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        setShowSubmitDialog(false);
                        toast.success("Grades finalized and submitted");
                    },
                    onError: () => toast.error("Unable to submit grades"),
                    onFinish: () => setIsSubmittingGrades(false),
                },
            );
        };

        if (isDirty && !allFinalized) {
            saveGrades(executeSubmit);
        } else {
            executeSubmit();
        }
    };

    return (
        <div className="space-y-4">
            {isShs && (
                <Alert>
                    <Info className="size-4" />
                    <AlertTitle>Official SHS Term Grades Managed Through LIS</AlertTitle>
                    <AlertDescription>
                        For Senior High School classes, official term grade submission and registrar finalization are managed through LIS. Switch to
                        the <strong>Classwork Gradebook</strong> tab to track formative scores, compute transmuted averages, and export CSV reports.
                    </AlertDescription>
                </Alert>
            )}

            <Card>
                <CardHeader className="bg-muted/20 gap-4 border-b sm:flex-row sm:items-start sm:justify-between">
                    <div className="space-y-1">
                        <CardTitle className="flex flex-wrap items-center gap-2">
                            <Calculator className="size-5" /> Official Term Gradebook
                            <Badge variant="secondary" className="font-mono text-xs tabular-nums">
                                {gradedCount} / {gradeRows.length} graded
                            </Badge>
                            {allFinalized ? (
                                <Badge variant="outline" className="gap-1 border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300">
                                    <Lock className="size-3" />
                                    Finalized · Locked
                                </Badge>
                            ) : anyFinalized ? (
                                <Badge variant="outline" className="gap-1 border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300">
                                    <Lock className="size-3" />
                                    {resolvedFinalizedSummary.finalized} / {resolvedFinalizedSummary.total} Locked
                                </Badge>
                            ) : null}
                            {isDirty && !sheetReadOnly && (
                                <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300">
                                    Unsaved changes
                                </Badge>
                            )}
                        </CardTitle>
                        <CardDescription>{label}. Weighted from the active school policy, with optional-component re-normalization.</CardDescription>
                        {anyFinalized && (
                            <p className="text-muted-foreground flex items-center gap-1.5 pt-0.5 text-xs">
                                <Lock className="size-3.5 shrink-0" />
                                Finalized or registrar-verified rows are locked. Contact the Registrar for corrections.
                            </p>
                        )}
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {!isSymbolic && !isShs && (
                            <div className="mr-1 flex items-center gap-2">
                                <Label htmlFor="auto-average" className="text-sm">
                                    Auto-calculate
                                </Label>
                                <Switch
                                    id="auto-average"
                                    checked={autoAverageEnabled}
                                    onCheckedChange={handleToggleAutoAverage}
                                    disabled={sheetReadOnly}
                                />
                            </div>
                        )}
                        <input
                            ref={fileInputRef}
                            type="file"
                            accept=".csv,text/csv"
                            onChange={handleImportCsvFile}
                            className="hidden"
                            aria-label="Import grades CSV"
                        />
                        {!isShs && (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => setSyncOpen(true)}
                                disabled={sheetReadOnly || gradeRows.length === 0 || isSavingGrades || isSubmittingGrades}
                                className="gap-1.5"
                            >
                                <ArrowRightLeft className="size-4" /> Sync from Classwork
                            </Button>
                        )}
                        <Button variant="outline" size="sm" onClick={handleExportCsv} disabled={gradeRows.length === 0} className="gap-1.5">
                            <Download className="size-4" /> Export CSV
                        </Button>
                        {!isShs && (
                            <>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => fileInputRef.current?.click()}
                                    disabled={sheetReadOnly || gradeRows.length === 0 || isSavingGrades || isSubmittingGrades}
                                    className="gap-1.5"
                                >
                                    <Upload className="size-4" /> Import CSV
                                </Button>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => setShowSubmitDialog(true)}
                                    disabled={sheetReadOnly || gradeRows.length === 0 || isSavingGrades || isSubmittingGrades || hasValidationErrors}
                                    className="gap-1.5"
                                >
                                    <Send className="size-4" /> Submit &amp; Finalize
                                </Button>
                                <Button
                                    size="sm"
                                    onClick={() => saveGrades()}
                                    disabled={sheetReadOnly || gradeRows.length === 0 || isSavingGrades || isSubmittingGrades || hasValidationErrors}
                                    className="gap-1.5"
                                >
                                    <Save className="size-4" /> {isSavingGrades ? "Saving" : "Save grades"}
                                </Button>
                            </>
                        )}
                    </div>
                </CardHeader>

                {/* Scale Banner */}
                <div className="bg-muted/30 flex flex-wrap items-center justify-between gap-2 border-b px-6 py-2.5 text-xs">
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge variant="outline" className="font-medium">
                            {isSymbolic
                                ? "Symbolic Scale"
                                : `Numeric Scale: ${numericRange.min}–${numericRange.max} (${resolvedPolicy.direction === "lower_is_better" ? "lower is better" : "higher is better"})`}
                        </Badge>
                        <span className="text-muted-foreground">{getPassingThresholdDescription(resolvedPolicy)}</span>
                        {!isSymbolic && <span className="text-muted-foreground">· {decimalPlaces} decimal places</span>}
                    </div>
                    <span className="text-muted-foreground hidden sm:inline">Tip: Use ArrowUp / ArrowDown / Enter to move vertically</span>
                </div>

                {/* Class Summary Strip */}
                <div className="bg-background grid grid-cols-2 gap-3 border-b px-6 py-3 sm:grid-cols-5">
                    <div>
                        <p className="text-muted-foreground text-[11px] uppercase">Graded</p>
                        <p className="font-mono text-sm font-semibold tabular-nums">
                            {gradedCount} / {gradeRows.length}
                        </p>
                    </div>
                    <div>
                        <p className="text-muted-foreground text-[11px] uppercase">Class Mean</p>
                        <p className="font-mono text-sm font-semibold tabular-nums">
                            {classStats.mean !== null ? formatPolicyGrade(classStats.mean, resolvedPolicy) : "—"}
                        </p>
                    </div>
                    <div>
                        <p className="text-muted-foreground text-[11px] uppercase">Passing</p>
                        <p className="font-mono text-sm font-semibold tabular-nums">
                            {classStats.evaluatedCount > 0 ? `${classStats.passingCount} (${classStats.passRate}%)` : "—"}
                        </p>
                    </div>
                    <div>
                        <p className="text-muted-foreground text-[11px] uppercase">Best / Lowest</p>
                        <p className="font-mono text-sm font-semibold tabular-nums">
                            {classStats.best !== null && classStats.lowest !== null
                                ? `${formatPolicyGrade(classStats.best, resolvedPolicy)} / ${formatPolicyGrade(classStats.lowest, resolvedPolicy)}`
                                : "—"}
                        </p>
                    </div>
                    <div>
                        <p className="text-muted-foreground text-[11px] uppercase">Locked</p>
                        <p className="font-mono text-sm font-semibold tabular-nums">
                            {resolvedFinalizedSummary.finalized} / {resolvedFinalizedSummary.total}
                        </p>
                    </div>
                </div>

                <AlertDialog open={showSubmitDialog} onOpenChange={setShowSubmitDialog}>
                    <AlertDialogContent>
                        <AlertDialogHeader>
                            <AlertDialogTitle className="flex items-center gap-2">
                                <Lock className="size-4 text-amber-500" />
                                Finalize and submit grades?
                            </AlertDialogTitle>
                            <AlertDialogDescription>
                                {isDirty
                                    ? "Your unsaved grade edits will be saved first, then all evaluated grades for this class will be locked and submitted to the Registrar."
                                    : "Submitted grades will be locked from further editing and queued for Registrar release."}
                            </AlertDialogDescription>
                        </AlertDialogHeader>
                        <AlertDialogFooter>
                            <AlertDialogCancel disabled={isSavingGrades || isSubmittingGrades}>Cancel</AlertDialogCancel>
                            <AlertDialogAction
                                onClick={(event) => {
                                    event.preventDefault();
                                    confirmAndSubmitGrades();
                                }}
                                disabled={isSavingGrades || isSubmittingGrades}
                            >
                                {isSavingGrades || isSubmittingGrades ? "Submitting..." : "Confirm & Finalize"}
                            </AlertDialogAction>
                        </AlertDialogFooter>
                    </AlertDialogContent>
                </AlertDialog>

                <Dialog open={syncOpen} onOpenChange={setSyncOpen}>
                    <DialogContent className="max-h-[90vh] max-w-3xl overflow-y-auto">
                        <DialogHeader>
                            <DialogTitle className="flex items-center gap-2">
                                <ArrowRightLeft className="size-4" />
                                Sync Proposed Grades from Classwork
                            </DialogTitle>
                            <DialogDescription>
                                Preview proposed grades computed from your Classwork Gradebook before writing to the Official Term Sheet. Finalized and
                                registrar-verified rows are never overwritten.
                            </DialogDescription>
                        </DialogHeader>

                        <div className="space-y-4 py-2">
                            {isDirty && (
                                <Alert>
                                    <AlertDescription>Save your grade changes before applying a classwork sync.</AlertDescription>
                                </Alert>
                            )}
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div className="space-y-1">
                                    <Label>Target Official Term Column</Label>
                                    <Select
                                        value={syncTermKey}
                                        onValueChange={(key) => {
                                            syncRequest.current++;
                                            setSyncPreview(null);
                                            setSyncTermKey(key);
                                        }}
                                        disabled={applyingSync}
                                    >
                                        <SelectTrigger className="w-60">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {syncTermOptions.map((opt) => (
                                                <SelectItem key={opt.key} value={opt.key}>
                                                    {opt.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                {syncPreview && (
                                    <div className="flex flex-wrap gap-2 text-xs">
                                        <Badge variant="default">{syncPreview.summary.will_update} will update</Badge>
                                        <Badge variant="outline">{syncPreview.summary.skipped_locked} locked / skipped</Badge>
                                        <Badge variant="secondary">{syncPreview.summary.unchanged} unchanged</Badge>
                                    </div>
                                )}
                            </div>

                            {loadingSyncPreview ? (
                                <div className="flex items-center justify-center gap-2 py-10 text-sm">
                                    <Loader2 className="size-4 animate-spin" />
                                    Computing classwork grade diff...
                                </div>
                            ) : !syncPreview || syncPreview.rows.length === 0 ? (
                                <div className="rounded-lg border border-dashed p-6 text-center text-sm">
                                    No classwork scores found for this term yet. Tag posts with this term and grade them first.
                                </div>
                            ) : (
                                <div className="max-h-[45vh] overflow-auto rounded-lg border">
                                    <table className="w-full text-xs sm:text-sm">
                                        <thead className="bg-muted/50 sticky top-0">
                                            <tr>
                                                <th className="px-3 py-2 text-left font-medium">Student</th>
                                                <th className="px-3 py-2 text-center font-medium">Current</th>
                                                <th className="px-3 py-2 text-center font-medium">Proposed</th>
                                                <th className="px-3 py-2 text-center font-medium">Delta</th>
                                                <th className="px-3 py-2 text-right font-medium">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {syncPreview.rows.map((row) => (
                                                <tr key={row.enrollment_id} className="border-t">
                                                    <td className="px-3 py-2">
                                                        <div className="font-medium">{row.student_name}</div>
                                                        <div className="text-muted-foreground text-[11px]">{row.student_id}</div>
                                                    </td>
                                                    <td className="px-3 py-2 text-center font-mono">
                                                        {row.current_term_score != null ? String(row.current_term_score) : "—"}
                                                    </td>
                                                    <td className="px-3 py-2 text-center font-mono font-semibold">
                                                        {isSymbolic
                                                            ? (row.proposed_symbol ?? "—")
                                                            : row.proposed_term_score != null
                                                              ? formatPolicyGrade(row.proposed_term_score, resolvedPolicy)
                                                              : "—"}
                                                    </td>
                                                    <td className="px-3 py-2 text-center font-mono">
                                                        {row.delta != null ? `${row.delta >= 0 ? "+" : ""}${row.delta.toFixed(decimalPlaces)}` : "—"}
                                                    </td>
                                                    <td className="px-3 py-2 text-right">
                                                        {row.is_finalized || row.is_verified ? (
                                                            <Badge variant="outline" className="gap-1 border-emerald-500/40 text-emerald-700">
                                                                <Lock className="size-3" /> Locked · Skipped
                                                            </Badge>
                                                        ) : row.will_update ? (
                                                            <Badge variant="default">Will update</Badge>
                                                        ) : (
                                                            <Badge variant="secondary">{formatSyncSkipReason(row.skip_reason)}</Badge>
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setSyncOpen(false)} disabled={applyingSync}>
                                Cancel
                            </Button>
                            <Button
                                type="button"
                                onClick={handleApplySync}
                                disabled={
                                    applyingSync ||
                                    loadingSyncPreview ||
                                    isDirty ||
                                    !syncPreview ||
                                    syncPreview.term_period_key !== syncTermKey ||
                                    !syncPreview.can_sync ||
                                    syncPreview.summary.will_update === 0
                                }
                                className="gap-1.5"
                            >
                                {applyingSync && <Loader2 className="size-4 animate-spin" />}
                                Apply {syncPreview?.summary.will_update ?? 0} Update(s)
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>

                <CardContent className="pt-5">
                    <div className="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex flex-wrap gap-2">
                            {isSymbolic ? (
                                <>
                                    <Badge variant="outline">Symbolic Grading</Badge>
                                    {availableSymbols.length > 0 && <Badge variant="secondary">Symbols: {availableSymbols.join(", ")}</Badge>}
                                </>
                            ) : (
                                <>
                                    {components.map((component) => (
                                        <Badge key={component.key} variant="outline">
                                            {component.label} {component.weight}%{component.required ? "" : " · optional"}
                                        </Badge>
                                    ))}
                                    <Badge variant="secondary">
                                        Range {numericRange.min}–{numericRange.max}
                                    </Badge>
                                </>
                            )}
                        </div>
                        <div className="relative w-full sm:w-64">
                            <Search className="text-muted-foreground absolute top-2.5 left-3 size-4" />
                            <Input
                                value={searchQuery}
                                onChange={(event) => setSearchQuery(event.target.value)}
                                placeholder="Search student name or ID..."
                                className="pl-9"
                                aria-label="Search student"
                            />
                        </div>
                    </div>

                    {hasValidationErrors && (
                        <Alert variant="destructive" className="mb-4">
                            <AlertTitle>Out-of-range grade values detected</AlertTitle>
                            <AlertDescription>
                                Highlighted inputs must stay between {numericRange.min} and {numericRange.max}.
                            </AlertDescription>
                        </Alert>
                    )}

                    <div className="overflow-x-auto rounded-lg border">
                        <table className="w-full min-w-[820px] text-sm">
                            <thead className="bg-muted/50">
                                <tr>
                                    <th className="px-4 py-3 text-left font-medium">Student</th>
                                    {isSymbolic ? (
                                        <>
                                            <th className="px-4 py-3 text-center font-medium">Grade Symbol</th>
                                            <th className="px-4 py-3 text-center font-medium">Standing / Outcome</th>
                                        </>
                                    ) : (
                                        <>
                                            {components.map((component) => (
                                                <th key={component.key} className="px-3 py-3 text-center font-medium">
                                                    {component.label}
                                                    <span className="text-muted-foreground ml-1 text-xs">{component.weight}%</span>
                                                </th>
                                            ))}
                                            <th className="px-4 py-3 text-center font-medium">
                                                Calculated
                                                {!autoAverageEnabled && !isShs && (
                                                    <span className="text-muted-foreground block text-[10px] font-normal">Manual override</span>
                                                )}
                                            </th>
                                            <th className="px-4 py-3 text-center font-medium">Equivalent / Status</th>
                                        </>
                                    )}
                                </tr>
                            </thead>
                            <tbody>
                                {visibleRows.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={isSymbolic ? 3 : components.length + 3}
                                            className="text-muted-foreground px-4 py-8 text-center text-sm"
                                        >
                                            {gradeRows.length === 0
                                                ? "No enrolled students in this class yet."
                                                : "No students match your search query."}
                                        </td>
                                    </tr>
                                ) : (
                                    visibleRows.map((row, rowIndex) => {
                                        const isLocked = isShs || row.isFinalized || row.isVerified;
                                        const evalTarget = isSymbolic ? row.symbol : row.average;
                                        const evaluation = evaluatePolicyGrade(evalTarget, resolvedPolicy);
                                        const avgInvalid = !isSymbolic && !autoAverageEnabled && isValueOutOfRange(row.average);

                                        return (
                                            <tr key={row.enrollmentId} className={`border-t ${isLocked ? "bg-muted/20" : ""}`}>
                                                <td className="px-4 py-3">
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <span className="font-medium">{row.name}</span>
                                                        {row.isVerified ? (
                                                            <Badge
                                                                variant="outline"
                                                                className="gap-1 border-emerald-500/40 bg-emerald-500/10 text-[10px] text-emerald-700 dark:text-emerald-300"
                                                            >
                                                                <ShieldCheck className="size-2.5" />
                                                                Verified · Locked
                                                            </Badge>
                                                        ) : row.isFinalized ? (
                                                            <Badge
                                                                variant="outline"
                                                                className="gap-1 border-emerald-500/40 bg-emerald-500/10 text-[10px] text-emerald-700 dark:text-emerald-300"
                                                            >
                                                                <Lock className="size-2.5" />
                                                                Finalized · Locked
                                                            </Badge>
                                                        ) : null}
                                                    </div>
                                                    <div className="text-muted-foreground text-xs">{row.studentId}</div>
                                                </td>
                                                {isSymbolic ? (
                                                    <>
                                                        <td className="px-4 py-2 text-center">
                                                            {availableSymbols.length > 0 ? (
                                                                <select
                                                                    ref={(el) => setCellRef("symbol", rowIndex, el)}
                                                                    className="bg-background border-input ring-offset-background placeholder:text-muted-foreground focus:ring-ring mx-auto flex h-9 w-full max-w-[180px] rounded-md border px-3 py-1 text-sm shadow-xs focus:ring-2 focus:outline-hidden disabled:cursor-not-allowed disabled:opacity-60"
                                                                    value={row.symbol}
                                                                    disabled={isLocked}
                                                                    onKeyDown={(e) => handleVerticalKeyDown(e, "symbol", rowIndex, visibleRows.length)}
                                                                    onChange={(event) => updateSymbol(row.enrollmentId, event.target.value)}
                                                                    aria-label={`Symbol grade for ${row.name}`}
                                                                >
                                                                    <option value="">Select symbol...</option>
                                                                    {availableSymbols.map((sym) => (
                                                                        <option key={sym} value={sym}>
                                                                            {sym}
                                                                        </option>
                                                                    ))}
                                                                </select>
                                                            ) : (
                                                                <Input
                                                                    ref={(el) => setCellRef("symbol", rowIndex, el)}
                                                                    className="mx-auto max-w-[180px] text-center"
                                                                    value={row.symbol}
                                                                    disabled={isLocked}
                                                                    onKeyDown={(e) => handleVerticalKeyDown(e, "symbol", rowIndex, visibleRows.length)}
                                                                    onChange={(event) => updateSymbol(row.enrollmentId, event.target.value)}
                                                                    placeholder="Grade symbol"
                                                                    aria-label={`Symbol grade for ${row.name}`}
                                                                />
                                                            )}
                                                        </td>
                                                        <td className="px-4 py-3 text-center">
                                                            {evaluation.outcome ? (
                                                                <Badge
                                                                    variant={evaluation.isPassing ? "outline" : "destructive"}
                                                                    className={
                                                                        evaluation.isPassing
                                                                            ? "border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300"
                                                                            : undefined
                                                                    }
                                                                >
                                                                    {evaluation.label}
                                                                    {evaluation.qualityPoints != null ? ` · ${evaluation.qualityPoints}` : ""}
                                                                </Badge>
                                                            ) : (
                                                                <span className="text-muted-foreground text-xs">—</span>
                                                            )}
                                                        </td>
                                                    </>
                                                ) : (
                                                    <>
                                                        {components.map((component) => {
                                                            const rawVal = row.components[component.key] ?? "";
                                                            const invalid = isValueOutOfRange(rawVal);
                                                            return (
                                                                <td key={component.key} className="px-3 py-2">
                                                                    <Input
                                                                        ref={(el) => setCellRef(component.key, rowIndex, el)}
                                                                        type="number"
                                                                        min={numericRange.min}
                                                                        max={numericRange.max}
                                                                        step="any"
                                                                        disabled={isLocked}
                                                                        aria-invalid={invalid}
                                                                        title={
                                                                            invalid
                                                                                ? `Value must be between ${numericRange.min} and ${numericRange.max}`
                                                                                : undefined
                                                                        }
                                                                        className={
                                                                            invalid
                                                                                ? "border-destructive text-destructive focus-visible:ring-destructive"
                                                                                : undefined
                                                                        }
                                                                        value={rawVal}
                                                                        onKeyDown={(e) =>
                                                                            handleVerticalKeyDown(e, component.key, rowIndex, visibleRows.length)
                                                                        }
                                                                        onChange={(event) =>
                                                                            updateComponent(row.enrollmentId, component.key, event.target.value)
                                                                        }
                                                                        aria-label={`${component.label} grade for ${row.name}`}
                                                                    />
                                                                </td>
                                                            );
                                                        })}
                                                        <td className="px-4 py-2 text-center">
                                                            {!autoAverageEnabled && !isLocked ? (
                                                                <Input
                                                                    ref={(el) => setCellRef("average", rowIndex, el)}
                                                                    type="number"
                                                                    min={numericRange.min}
                                                                    max={numericRange.max}
                                                                    step="any"
                                                                    aria-invalid={avgInvalid}
                                                                    title={
                                                                        avgInvalid
                                                                            ? `Value must be between ${numericRange.min} and ${numericRange.max}`
                                                                            : undefined
                                                                    }
                                                                    className={`mx-auto w-24 text-center font-mono font-semibold ${
                                                                        avgInvalid
                                                                            ? "border-destructive text-destructive focus-visible:ring-destructive"
                                                                            : ""
                                                                    }`}
                                                                    value={row.average}
                                                                    onKeyDown={(e) => handleVerticalKeyDown(e, "average", rowIndex, visibleRows.length)}
                                                                    onChange={(event) => updateManualAverage(row.enrollmentId, event.target.value)}
                                                                    aria-label={`Calculated grade for ${row.name}`}
                                                                />
                                                            ) : (
                                                                <span className="font-mono font-semibold">
                                                                    {row.average !== "" ? formatPolicyGrade(row.average, resolvedPolicy) : "—"}
                                                                </span>
                                                            )}
                                                        </td>
                                                        <td className="px-4 py-3 text-center">
                                                            {evaluation.outcome ? (
                                                                <Badge
                                                                    variant={evaluation.isPassing ? "outline" : "destructive"}
                                                                    className={
                                                                        evaluation.isPassing
                                                                            ? "border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300"
                                                                            : undefined
                                                                    }
                                                                >
                                                                    {evaluation.label}
                                                                    {evaluation.qualityPoints != null ? ` · ${evaluation.qualityPoints}` : ""}
                                                                </Badge>
                                                            ) : (
                                                                <span className="text-muted-foreground text-xs">—</span>
                                                            )}
                                                        </td>
                                                    </>
                                                )}
                                            </tr>
                                        );
                                    })
                                )}
                            </tbody>
                        </table>
                    </div>
                </CardContent>
            </Card>
        </div>
    );
}
