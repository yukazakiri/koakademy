import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Switch } from "@/components/ui/switch";
import type { GradingConfigPayload } from "@/pages/administrators/system-management/types";
import type { ClassGradingCategoryEntry, ClassGradingSetup } from "@/types/class-detail-types";
import { router } from "@inertiajs/react";
import axios from "axios";
import { Calculator, Loader2, Plus, Save, SlidersHorizontal, Sparkles, Trash2 } from "lucide-react";
import { useEffect, useMemo, useState } from "react";
import { toast } from "sonner";

const PRESET_DEFINITIONS: Record<
    "deped_shs" | "college_standard",
    { label: string; description: string; categories: ClassGradingCategoryEntry[] }
> = {
    deped_shs: {
        label: "DepEd SHS (25 / 50 / 25)",
        description: "Written Work 25%, Performance Tasks 50%, Quarterly Assessment 25%",
        categories: [
            { key: "written_work", label: "Written Work", weight: 25, drop_lowest_count: 0, sort_order: 0 },
            { key: "performance_task", label: "Performance Task", weight: 50, drop_lowest_count: 0, sort_order: 1 },
            { key: "quarterly_assessment", label: "Quarterly Assessment", weight: 25, drop_lowest_count: 0, sort_order: 2 },
        ],
    },
    college_standard: {
        label: "College Standard (20 / 30 / 50)",
        description: "Quizzes 20%, Activities/Labs 30%, Major Exams 50%",
        categories: [
            { key: "quizzes", label: "Quizzes", weight: 20, drop_lowest_count: 0, sort_order: 0 },
            { key: "activities_labs", label: "Activities / Labs", weight: 30, drop_lowest_count: 0, sort_order: 1 },
            { key: "major_exams", label: "Major Exams", weight: 50, drop_lowest_count: 0, sort_order: 2 },
        ],
    },
};

export function createDefaultGradingSetup(isShs = false): ClassGradingSetup {
    const presetKey = isShs ? "deped_shs" : "college_standard";
    const preset = PRESET_DEFINITIONS[presetKey];
    return {
        preset_key: presetKey,
        score_entry_mode: "raw_points",
        transmutation_enabled: isShs,
        drop_lowest_enabled: false,
        treat_missing_as_zero: false,
        allow_excused: true,
        categories: preset.categories.map((cat) => ({ ...cat })),
    };
}

interface ClassGradingSetupPanelProps {
    classId: number;
    isShs?: boolean;
    initialSetup?: ClassGradingSetup | null;
    gradingPolicy?: GradingConfigPayload;
    onSaved?: (setup: ClassGradingSetup) => void;
    compact?: boolean;
}

export function ClassGradingSetupPanel({
    classId,
    isShs = false,
    initialSetup,
    gradingPolicy,
    onSaved,
    compact = false,
}: ClassGradingSetupPanelProps) {
    const [setup, setSetup] = useState<ClassGradingSetup>(() => initialSetup ?? createDefaultGradingSetup(isShs));
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (initialSetup) {
            setSetup({
                ...initialSetup,
                categories: (initialSetup.categories ?? []).map((cat, idx) => ({
                    ...cat,
                    sort_order: cat.sort_order ?? idx,
                })),
            });
        }
    }, [initialSetup]);

    const weightSum = useMemo(
        () => setup.categories.reduce((sum, cat) => sum + (Number(cat.weight) || 0), 0),
        [setup.categories],
    );
    const weightValid = Math.abs(weightSum - 100) < 0.001;
    const keysValid = useMemo(() => {
        const keys = setup.categories.map((c) => c.key.trim()).filter(Boolean);
        return keys.length === setup.categories.length && new Set(keys).size === keys.length;
    }, [setup.categories]);
    const canSave = setup.categories.length > 0 && weightValid && keysValid && !saving;

    const applyPreset = (presetKey: "deped_shs" | "college_standard" | "custom") => {
        if (presetKey === "custom") {
            setSetup((prev) => ({ ...prev, preset_key: "custom" }));
            return;
        }
        const preset = PRESET_DEFINITIONS[presetKey];
        setSetup((prev) => ({
            ...prev,
            preset_key: presetKey,
            transmutation_enabled: presetKey === "deped_shs" ? true : prev.transmutation_enabled,
            categories: preset.categories.map((cat) => ({ ...cat })),
        }));
    };

    const addCategory = () => {
        const idx = setup.categories.length + 1;
        setSetup((prev) => ({
            ...prev,
            preset_key: "custom",
            categories: [
                ...prev.categories,
                {
                    key: `category_${idx}`,
                    label: `Category ${idx}`,
                    weight: 0,
                    drop_lowest_count: 0,
                    sort_order: prev.categories.length,
                },
            ],
        }));
    };

    const updateCategory = (index: number, patch: Partial<ClassGradingCategoryEntry>) => {
        setSetup((prev) => ({
            ...prev,
            preset_key: "custom",
            categories: prev.categories.map((cat, idx) => (idx === index ? { ...cat, ...patch } : cat)),
        }));
    };

    const removeCategory = (index: number) => {
        if (setup.categories.length <= 1) {
            toast.error("At least one grading category is required.");
            return;
        }
        setSetup((prev) => ({
            ...prev,
            preset_key: "custom",
            categories: prev.categories
                .filter((_, idx) => idx !== index)
                .map((cat, idx) => ({ ...cat, sort_order: idx })),
        }));
    };

    const handleSave = async () => {
        if (!canSave) return;
        setSaving(true);
        try {
            const payload: ClassGradingSetup = {
                ...setup,
                categories: setup.categories.map((cat, idx) => ({
                    ...cat,
                    key: cat.key.trim().toLowerCase().replace(/[^a-z0-9_]/g, "_") || `cat_${idx + 1}`,
                    label: cat.label.trim() || `Category ${idx + 1}`,
                    weight: Number(cat.weight) || 0,
                    drop_lowest_count: Math.max(0, Math.floor(Number(cat.drop_lowest_count) || 0)),
                    sort_order: idx,
                })),
            };
            const response = await axios.put(`/faculty/classes/${classId}/grading-setup`, payload);
            const saved = (response.data?.data ?? response.data?.setup ?? payload) as ClassGradingSetup;
            setSetup(saved);
            toast.success("Class grading setup saved.");
            onSaved?.(saved);
            router.reload({ only: ["class_grading_setup", "classwork_gradebook"] });
        } catch (error: unknown) {
            const axiosError = error as { response?: { data?: { message?: string } } };
            toast.error(axiosError.response?.data?.message ?? "Failed to save class grading setup.");
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="space-y-5">
            {gradingPolicy && (
                <div className="bg-muted/30 flex flex-wrap items-center justify-between gap-2 rounded-lg border px-4 py-3 text-xs">
                    <div>
                        <span className="font-semibold">School Policy Inherited:</span> {gradingPolicy.name} (
                        {gradingPolicy.input_type === "symbol"
                            ? "Symbolic scale"
                            : `${gradingPolicy.numeric_min}–${gradingPolicy.numeric_max}, ${gradingPolicy.direction === "lower_is_better" ? "lower is better" : "higher is better"}`}
                        , {gradingPolicy.decimal_places} decimals)
                    </div>
                    <Badge variant="outline">Layer 1 Policy</Badge>
                </div>
            )}

            <Card>
                <CardHeader className={compact ? "pb-3" : undefined}>
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <Sparkles className="text-primary size-4" /> Grading Presets
                            </CardTitle>
                            <CardDescription>
                                Choose a starting template for classwork weights, then customize categories below.
                            </CardDescription>
                        </div>
                        <Button type="button" size="sm" onClick={handleSave} disabled={!canSave} className="gap-1.5">
                            {saving ? <Loader2 className="size-4 animate-spin" /> : <Save className="size-4" />}
                            Save Grading Setup
                        </Button>
                    </div>
                </CardHeader>
                <CardContent className="grid gap-3 md:grid-cols-3">
                    {(["deped_shs", "college_standard"] as const).map((key) => {
                        const preset = PRESET_DEFINITIONS[key];
                        const active = setup.preset_key === key;
                        return (
                            <button
                                key={key}
                                type="button"
                                onClick={() => applyPreset(key)}
                                className={`rounded-lg border p-3.5 text-left transition-colors ${
                                    active ? "border-primary bg-primary/5 ring-primary/30 ring-1" : "hover:bg-muted/40"
                                }`}
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-sm font-semibold">{preset.label}</span>
                                    {active && <Badge variant="default">Active</Badge>}
                                </div>
                                <p className="text-muted-foreground mt-1 text-xs">{preset.description}</p>
                            </button>
                        );
                    })}
                    <button
                        type="button"
                        onClick={() => applyPreset("custom")}
                        className={`rounded-lg border p-3.5 text-left transition-colors ${
                            setup.preset_key === "custom" ? "border-primary bg-primary/5 ring-primary/30 ring-1" : "hover:bg-muted/40"
                        }`}
                    >
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-sm font-semibold">Custom Weights</span>
                            {setup.preset_key === "custom" && <Badge variant="default">Active</Badge>}
                        </div>
                        <p className="text-muted-foreground mt-1 text-xs">Build your own category breakdown totaling 100%.</p>
                    </button>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <Calculator className="text-primary size-4" /> Weighted Categories
                            </CardTitle>
                            <CardDescription>Tag assignments, activities, and quizzes to these categories to compute classwork grades.</CardDescription>
                        </div>
                        <div className="flex items-center gap-2">
                            <Badge variant={weightValid ? "default" : "destructive"} className="font-mono">
                                Total: {weightSum.toFixed(1)}%
                            </Badge>
                            <Button type="button" variant="outline" size="sm" onClick={addCategory} className="gap-1.5">
                                <Plus className="size-4" /> Add Category
                            </Button>
                        </div>
                    </div>
                </CardHeader>
                <CardContent className="space-y-3">
                    {setup.categories.map((cat, index) => (
                        <div
                            key={`${cat.id ?? "new"}-${index}`}
                            className="bg-muted/20 grid items-end gap-3 rounded-xl border p-3.5 md:grid-cols-[minmax(0,1fr)_10rem_7rem_7rem_auto]"
                        >
                            <div className="space-y-1.5">
                                <Label>Category Label</Label>
                                <Input
                                    value={cat.label}
                                    onChange={(e) => updateCategory(index, { label: e.target.value })}
                                    placeholder="e.g. Written Work"
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label>Key</Label>
                                <Input
                                    value={cat.key}
                                    onChange={(e) =>
                                        updateCategory(index, { key: e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, "_") })
                                    }
                                    placeholder="written_work"
                                    className="font-mono text-xs"
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label>Weight %</Label>
                                <Input
                                    type="number"
                                    min={0}
                                    max={100}
                                    step="0.5"
                                    value={cat.weight}
                                    onChange={(e) => updateCategory(index, { weight: Number(e.target.value) })}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label>Drop lowest</Label>
                                <Input
                                    type="number"
                                    min={0}
                                    max={10}
                                    disabled={!setup.drop_lowest_enabled}
                                    value={cat.drop_lowest_count}
                                    onChange={(e) => updateCategory(index, { drop_lowest_count: Number(e.target.value) || 0 })}
                                />
                            </div>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                className="text-destructive"
                                onClick={() => removeCategory(index)}
                                aria-label={`Remove ${cat.label}`}
                            >
                                <Trash2 className="size-4" />
                            </Button>
                        </div>
                    ))}

                    {!weightValid && (
                        <Alert variant="destructive">
                            <AlertTitle>Category weights must total 100%</AlertTitle>
                            <AlertDescription>Currently {weightSum.toFixed(1)}%. Adjust weights before saving.</AlertDescription>
                        </Alert>
                    )}
                    {!keysValid && (
                        <Alert variant="destructive">
                            <AlertTitle>Unique category keys required</AlertTitle>
                            <AlertDescription>Each category must have a unique non-empty internal key.</AlertDescription>
                        </Alert>
                    )}
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle className="flex items-center gap-2 text-base">
                        <SlidersHorizontal className="text-primary size-4" /> Scoring &amp; Calculation Rules
                    </CardTitle>
                </CardHeader>
                <CardContent className="space-y-4">
                    <div className="space-y-2">
                        <Label>Score Entry Mode</Label>
                        <Select
                            value={setup.score_entry_mode}
                            onValueChange={(value) =>
                                setSetup((prev) => ({
                                    ...prev,
                                    score_entry_mode: value as ClassGradingSetup["score_entry_mode"],
                                }))
                            }
                        >
                            <SelectTrigger className="max-w-md">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="raw_points">Raw Points (e.g. 18 / 20)</SelectItem>
                                <SelectItem value="percentage">Percentage (0–100%)</SelectItem>
                                <SelectItem value="school_scale">Direct School Scale (inherits policy range)</SelectItem>
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="grid gap-3 md:grid-cols-2">
                        <div className="flex items-start justify-between gap-3 rounded-lg border p-3.5">
                            <div className="space-y-0.5">
                                <Label className="text-sm font-medium">DepEd Transmutation (60% &rarr; 75%)</Label>
                                <p className="text-muted-foreground text-xs">Applies DepEd transmutation floor before converting to school scale.</p>
                            </div>
                            <Switch
                                checked={setup.transmutation_enabled}
                                onCheckedChange={(checked) => setSetup((prev) => ({ ...prev, transmutation_enabled: checked }))}
                            />
                        </div>

                        <div className="flex items-start justify-between gap-3 rounded-lg border p-3.5">
                            <div className="space-y-0.5">
                                <Label className="text-sm font-medium">Drop Lowest Score per Category</Label>
                                <p className="text-muted-foreground text-xs">Automatically drops the lowest N scores configured above.</p>
                            </div>
                            <Switch
                                checked={setup.drop_lowest_enabled}
                                onCheckedChange={(checked) => setSetup((prev) => ({ ...prev, drop_lowest_enabled: checked }))}
                            />
                        </div>

                        <div className="flex items-start justify-between gap-3 rounded-lg border p-3.5">
                            <div className="space-y-0.5">
                                <Label className="text-sm font-medium">Treat Missing Past-Due Work as Zero</Label>
                                <p className="text-muted-foreground text-xs">Counts unsubmitted past-due items as 0 instead of omitting them.</p>
                            </div>
                            <Switch
                                checked={setup.treat_missing_as_zero}
                                onCheckedChange={(checked) => setSetup((prev) => ({ ...prev, treat_missing_as_zero: checked }))}
                            />
                        </div>

                        <div className="flex items-start justify-between gap-3 rounded-lg border p-3.5">
                            <div className="space-y-0.5">
                                <Label className="text-sm font-medium">Allow Excused Submissions</Label>
                                <p className="text-muted-foreground text-xs">Excused work is excluded cleanly from the student's denominator.</p>
                            </div>
                            <Switch
                                checked={setup.allow_excused}
                                onCheckedChange={(checked) => setSetup((prev) => ({ ...prev, allow_excused: checked }))}
                            />
                        </div>
                    </div>
                </CardContent>
            </Card>
        </div>
    );
}

interface ClassGradingSetupDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    classId: number;
    isShs?: boolean;
    initialSetup?: ClassGradingSetup | null;
    gradingPolicy?: GradingConfigPayload;
    onSaved?: (setup: ClassGradingSetup) => void;
}

export function ClassGradingSetupDialog({
    open,
    onOpenChange,
    classId,
    isShs = false,
    initialSetup,
    gradingPolicy,
    onSaved,
}: ClassGradingSetupDialogProps) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] max-w-4xl overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Class Grading Setup</DialogTitle>
                    <DialogDescription>Configure classwork categories, weights, and score conversion rules.</DialogDescription>
                </DialogHeader>
                <ClassGradingSetupPanel
                    classId={classId}
                    isShs={isShs}
                    initialSetup={initialSetup}
                    gradingPolicy={gradingPolicy}
                    onSaved={(saved) => {
                        onSaved?.(saved);
                        onOpenChange(false);
                    }}
                    compact
                />
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                        Close
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
