import { updateTuitionPaymentSchedule } from "@/actions/App/Http/Controllers/AdministratorSystemManagementController";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Switch } from "@/components/ui/switch";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { cn } from "@/lib/utils";
import { useForm } from "@inertiajs/react";
import { ArrowDown, ArrowUp, Calculator, Info, Loader2, Plus, Save, Trash2 } from "lucide-react";
import { toast } from "sonner";

import SystemManagementLayout from "./layout";
import type {
    SystemManagementPageProps,
    TuitionPaymentScheduleInstallment,
    TuitionPaymentScheduleProfile,
    TuitionPaymentScheduleSettings,
} from "./types";

const studentTypes = [
    { value: "college", label: "College Level" },
    { value: "shs", label: "Senior High School" },
    { value: "tesda", label: "TESDA Programs" },
    { value: "dhrt", label: "DHRT Vocational" },
] as const;

function slugifyInstallmentKey(input: string, fallback: string): string {
    const slug = input
        .toLowerCase()
        .trim()
        .replace(/[^a-z0-9]+/g, "_")
        .replace(/^_+|_+$/g, "")
        .slice(0, 32);
    return slug || fallback;
}

function getProfileInstallments(profile: TuitionPaymentScheduleProfile): TuitionPaymentScheduleInstallment[] {
    if (profile.installments && profile.installments.length > 0) {
        return profile.installments;
    }

    const keys = Object.keys(profile.percentages ?? {});
    const fallbackKeys = keys.length > 0 ? keys : ["prelim", "midterm", "finals"];

    return fallbackKeys.map((key) => ({
        key,
        label: key
            .replace(/_/g, " ")
            .replace(/\b\w/g, (ch) => ch.toUpperCase()),
        percentage: Number(profile.percentages?.[key] ?? 0),
        rounded: (profile.rounded_terms ?? []).includes(key),
        is_remainder: profile.remainder_term === key,
    }));
}

function syncProfileFromInstallments(
    profile: TuitionPaymentScheduleProfile,
    installments: TuitionPaymentScheduleInstallment[],
): TuitionPaymentScheduleProfile {
    const hasRemainder = installments.some((item) => item.is_remainder);
    const normalized = installments.map((item, idx) => {
        const isRemainder = hasRemainder ? item.is_remainder : idx === installments.length - 1;
        return {
            ...item,
            is_remainder: isRemainder,
            rounded: isRemainder ? false : item.rounded,
        };
    });

    const percentages: Record<string, number> = {};
    const roundedTerms: string[] = [];
    let remainderTerm = normalized[normalized.length - 1]?.key ?? "finals";

    for (const item of normalized) {
        percentages[item.key] = item.percentage;
        if (item.rounded) {
            roundedTerms.push(item.key);
        }
        if (item.is_remainder) {
            remainderTerm = item.key;
        }
    }

    return {
        ...profile,
        installments: normalized,
        percentages,
        rounded_terms: roundedTerms,
        remainder_term: remainderTerm,
    };
}

export default function TuitionPaymentSchedulePage({
    user,
    access,
    tuition_payment_schedule_settings: settings,
}: SystemManagementPageProps) {
    const canUpdate = Boolean(access.sections.tuition_payment_schedule?.can_update);
    const form = useForm<TuitionPaymentScheduleSettings>(settings);

    const setProfile = (studentType: keyof TuitionPaymentScheduleSettings["profiles"], profile: TuitionPaymentScheduleProfile) => {
        form.setData("profiles", { ...form.data.profiles, [studentType]: profile });
    };

    const submit = () => {
        form.put(updateTuitionPaymentSchedule.url(), {
            preserveScroll: true,
            onSuccess: () => toast.success("Tuition payment schedule updated."),
            onError: () => toast.error("Review the payment schedule values."),
        });
    };

    return (
        <SystemManagementLayout
            user={user}
            access={access}
            activeSection="tuition_payment_schedule"
            heading="Tuition Payment Schedule"
            description="Configure ordered institution-defined installment schedules, percentage allocation, and rounding remainders by academic level."
        >
            <div className="space-y-6">
                <Alert className="border-border/60 bg-muted/30">
                    <Info className="size-4 text-primary" />
                    <AlertTitle className="text-sm font-semibold">Active enrollments remain untouched</AlertTitle>
                    <AlertDescription className="text-xs text-muted-foreground">
                        Updated installment formulas apply only to newly created assessment plans or when finance recalculates schedules.
                    </AlertDescription>
                </Alert>

                <Tabs defaultValue="college" className="space-y-4">
                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 border-b border-border/40 pb-3">
                        <TabsList className="h-9 p-1 bg-muted/50">
                            {studentTypes.map((type) => (
                                <TabsTrigger key={type.value} value={type.value} className="text-xs px-3">
                                    {type.label}
                                </TabsTrigger>
                            ))}
                        </TabsList>

                        <Button onClick={submit} disabled={form.processing || !canUpdate} className="h-8 gap-1.5 text-xs self-start sm:self-auto">
                            {form.processing ? <Loader2 className="size-3.5 animate-spin" /> : <Save className="size-3.5" />}
                            <span>Save Schedules</span>
                        </Button>
                    </div>

                    {studentTypes.map((type) => {
                        const profile = form.data.profiles[type.value];
                        const installments = getProfileInstallments(profile);
                        const percentageTotal = Math.round(installments.reduce((sum, item) => sum + Number(item.percentage || 0), 0) * 100) / 100;
                        const isBalanced = Math.abs(percentageTotal - 100) < 0.001;
                        const remainderItem = installments.find((item) => item.is_remainder) ?? installments[installments.length - 1];

                        const updateInstallments = (next: TuitionPaymentScheduleInstallment[]) => {
                            setProfile(type.value, syncProfileFromInstallments(profile, next));
                        };

                        const addInstallment = () => {
                            if (installments.length >= 12) return;
                            const nextNumber = installments.length + 1;
                            const baseKey = `installment_${nextNumber}`;
                            let key = baseKey;
                            let suffix = 2;
                            const existing = new Set(installments.map((item) => item.key));
                            while (existing.has(key)) {
                                key = `${baseKey}_${suffix++}`;
                            }
                            updateInstallments([
                                ...installments,
                                {
                                    key,
                                    label: `Installment ${nextNumber}`,
                                    percentage: 0,
                                    rounded: false,
                                    is_remainder: false,
                                },
                            ]);
                        };

                        const moveInstallment = (index: number, delta: -1 | 1) => {
                            const target = index + delta;
                            if (target < 0 || target >= installments.length) return;
                            const next = [...installments];
                            const [moved] = next.splice(index, 1);
                            next.splice(target, 0, moved);
                            updateInstallments(next);
                        };

                        const removeInstallment = (index: number) => {
                            if (installments.length <= 1) return;
                            updateInstallments(installments.filter((_, idx) => idx !== index));
                        };

                        return (
                            <TabsContent key={type.value} value={type.value} className="mt-0">
                                <Card className="border-border/60 bg-card/70 shadow-xs backdrop-blur-xs">
                                    <CardHeader className="flex-col sm:flex-row sm:items-center sm:justify-between gap-4 border-b border-border/40 pb-4">
                                        <div className="flex items-start gap-3">
                                            <div className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary mt-0.5">
                                                <Calculator className="size-5" />
                                            </div>
                                            <div>
                                                <div className="flex items-center gap-2">
                                                    <CardTitle className="text-base font-semibold">
                                                        {type.label} Installment Formula
                                                    </CardTitle>
                                                    <Badge
                                                        variant="outline"
                                                        className={
                                                            isBalanced
                                                                ? "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 text-[11px]"
                                                                : "border-destructive/30 bg-destructive/10 text-destructive text-[11px]"
                                                        }
                                                    >
                                                        {percentageTotal}% Allocated
                                                    </Badge>
                                                </div>
                                                <CardDescription className="text-xs mt-0.5">
                                                    Partition net tuition balance across one or more ordered, institution-defined installments.
                                                </CardDescription>
                                            </div>
                                        </div>

                                        <div className="flex items-center gap-2.5 rounded-lg border border-border/50 bg-background/50 px-3 py-1.5 self-start sm:self-center">
                                            <Label htmlFor={`${type.value}-enabled`} className="text-xs font-medium cursor-pointer">
                                                Active Formula
                                            </Label>
                                            <Switch
                                                id={`${type.value}-enabled`}
                                                checked={profile.enabled}
                                                onCheckedChange={(enabled) => setProfile(type.value, { ...profile, enabled })}
                                                disabled={!canUpdate}
                                            />
                                        </div>
                                    </CardHeader>

                                    <CardContent className="pt-5 space-y-6">
                                        {/* Ordered Installment List */}
                                        <div className="space-y-3">
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <Label className="text-xs font-semibold text-foreground uppercase tracking-wider">
                                                    Installment Schedule ({installments.length})
                                                </Label>
                                                <div className="flex items-center gap-3">
                                                    <span
                                                        className={cn(
                                                            "text-xs font-mono font-medium",
                                                            isBalanced ? "text-emerald-600 dark:text-emerald-400" : "text-destructive",
                                                        )}
                                                    >
                                                        {isBalanced ? "Formula balanced (100%)" : "Must total exactly 100%"}
                                                    </span>
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        className="h-7 gap-1 text-xs"
                                                        disabled={!canUpdate || installments.length >= 12}
                                                        onClick={addInstallment}
                                                    >
                                                        <Plus className="size-3.5" /> Add Installment
                                                    </Button>
                                                </div>
                                            </div>

                                            <div className="space-y-2.5">
                                                {installments.map((item, index) => (
                                                    <div
                                                        key={`${type.value}-${index}-${item.key}`}
                                                        className="grid gap-3 rounded-xl border border-border/50 bg-background/50 p-3 md:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)_120px_auto_auto]"
                                                    >
                                                        <div className="space-y-1">
                                                            <Label className="text-[11px] text-muted-foreground">Display Label</Label>
                                                            <Input
                                                                value={item.label}
                                                                disabled={!canUpdate}
                                                                onChange={(event) => {
                                                                    const label = event.target.value;
                                                                    const next = [...installments];
                                                                    next[index] = { ...item, label };
                                                                    updateInstallments(next);
                                                                }}
                                                                placeholder="e.g. Monthly 1"
                                                                className="h-8.5 text-xs"
                                                            />
                                                        </div>

                                                        <div className="space-y-1">
                                                            <Label className="text-[11px] text-muted-foreground">Key (Stable ID)</Label>
                                                            <Input
                                                                value={item.key}
                                                                disabled={!canUpdate}
                                                                onChange={(event) => {
                                                                    const key = slugifyInstallmentKey(
                                                                        event.target.value,
                                                                        `installment_${index + 1}`,
                                                                    );
                                                                    const next = [...installments];
                                                                    next[index] = { ...item, key };
                                                                    updateInstallments(next);
                                                                }}
                                                                className="h-8.5 font-mono text-xs"
                                                            />
                                                        </div>

                                                        <div className="space-y-1">
                                                            <Label className="text-[11px] text-muted-foreground">Portion (%)</Label>
                                                            <Input
                                                                type="number"
                                                                min="0"
                                                                max="100"
                                                                step="0.01"
                                                                disabled={!canUpdate}
                                                                value={item.percentage}
                                                                onChange={(event) => {
                                                                    const next = [...installments];
                                                                    next[index] = { ...item, percentage: Number(event.target.value) };
                                                                    updateInstallments(next);
                                                                }}
                                                                className="h-8.5 font-mono text-xs"
                                                            />
                                                        </div>

                                                        <div className="flex items-end pb-1.5 gap-3">
                                                            <label className="flex items-center gap-1.5 text-xs cursor-pointer whitespace-nowrap">
                                                                <Checkbox
                                                                    checked={item.rounded}
                                                                    disabled={item.is_remainder || !canUpdate}
                                                                    onCheckedChange={(checked) => {
                                                                        const next = [...installments];
                                                                        next[index] = { ...item, rounded: checked === true };
                                                                        updateInstallments(next);
                                                                    }}
                                                                />
                                                                <span>Round</span>
                                                            </label>
                                                        </div>

                                                        <div className="flex items-end justify-end gap-1">
                                                            <Button
                                                                type="button"
                                                                variant="ghost"
                                                                size="icon"
                                                                className="size-8"
                                                                disabled={!canUpdate || index === 0}
                                                                onClick={() => moveInstallment(index, -1)}
                                                                aria-label="Move up"
                                                            >
                                                                <ArrowUp className="size-3.5" />
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                variant="ghost"
                                                                size="icon"
                                                                className="size-8"
                                                                disabled={!canUpdate || index === installments.length - 1}
                                                                onClick={() => moveInstallment(index, 1)}
                                                                aria-label="Move down"
                                                            >
                                                                <ArrowDown className="size-3.5" />
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                variant="ghost"
                                                                size="icon"
                                                                className="size-8 text-destructive hover:text-destructive"
                                                                disabled={!canUpdate || installments.length <= 1}
                                                                onClick={() => removeInstallment(index)}
                                                                aria-label="Remove installment"
                                                            >
                                                                <Trash2 className="size-3.5" />
                                                            </Button>
                                                        </div>
                                                    </div>
                                                ))}
                                            </div>
                                        </div>

                                        {/* Rounding & Remainder Controls */}
                                        <div className="grid gap-4 md:grid-cols-3">
                                            <div className="space-y-1.5">
                                                <Label className="text-xs font-semibold">Exact Remainder Installment</Label>
                                                <Select
                                                    value={remainderItem?.key ?? ""}
                                                    disabled={!canUpdate}
                                                    onValueChange={(value) => {
                                                        updateInstallments(
                                                            installments.map((item) => ({
                                                                ...item,
                                                                is_remainder: item.key === value,
                                                                rounded: item.key === value ? false : item.rounded,
                                                            })),
                                                        );
                                                    }}
                                                >
                                                    <SelectTrigger className="h-9 text-xs bg-background">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {installments.map((item) => (
                                                            <SelectItem key={item.key} value={item.key} className="text-xs">
                                                                {item.label}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                                <p className="text-[11px] text-muted-foreground">
                                                    Absorbs rounding differences so totals match the assessment ledger.
                                                </p>
                                            </div>

                                            <div className="space-y-1.5">
                                                <Label htmlFor={`${type.value}-increment`} className="text-xs font-semibold">
                                                    Rounding Step Increment
                                                </Label>
                                                <Input
                                                    id={`${type.value}-increment`}
                                                    type="number"
                                                    min="0.01"
                                                    step="0.01"
                                                    disabled={!canUpdate}
                                                    value={profile.rounding_increment}
                                                    onChange={(event) =>
                                                        setProfile(type.value, {
                                                            ...profile,
                                                            rounding_increment: Number(event.target.value),
                                                        })
                                                    }
                                                    className="font-mono text-sm"
                                                />
                                                <p className="text-[11px] text-muted-foreground">
                                                    E.g. 100 rounds amounts to increments of 100.
                                                </p>
                                            </div>

                                            <div className="space-y-1.5">
                                                <Label className="text-xs font-semibold">Rounding Method</Label>
                                                <Select
                                                    value={profile.rounding_mode}
                                                    disabled={!canUpdate}
                                                    onValueChange={(value) =>
                                                        setProfile(type.value, {
                                                            ...profile,
                                                            rounding_mode: value as TuitionPaymentScheduleProfile["rounding_mode"],
                                                        })
                                                    }
                                                >
                                                    <SelectTrigger className="h-9 text-xs">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="nearest" className="text-xs">
                                                            Nearest increment
                                                        </SelectItem>
                                                        <SelectItem value="down" className="text-xs">
                                                            Always round down (Floor)
                                                        </SelectItem>
                                                        <SelectItem value="up" className="text-xs">
                                                            Always round up (Ceiling)
                                                        </SelectItem>
                                                    </SelectContent>
                                                </Select>
                                                <p className="text-[11px] text-muted-foreground">
                                                    {remainderItem?.label ?? "Remainder"} guarantees zero-remainder balance.
                                                </p>
                                            </div>
                                        </div>
                                    </CardContent>
                                </Card>
                            </TabsContent>
                        );
                    })}
                </Tabs>
            </div>
        </SystemManagementLayout>
    );
}
