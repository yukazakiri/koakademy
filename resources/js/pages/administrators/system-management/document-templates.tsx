import {
    previewDocumentTemplate,
    resetDocumentTemplates,
    updateDocumentTemplates,
} from "@/actions/App/Http/Controllers/AdministratorSystemManagementController";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Textarea } from "@/components/ui/textarea";
import { cn } from "@/lib/utils";
import { Link, router, useForm } from "@inertiajs/react";
import {
    Check,
    ExternalLink,
    Eye,
    FileCheck2,
    FileText,
    History,
    Layers,
    Loader2,
    Palette,
    Printer,
    QrCode,
    RefreshCw,
    RotateCcw,
    Save,
    ShieldCheck,
    Stamp,
} from "lucide-react";
import { useMemo, useState } from "react";
import { toast } from "sonner";

import SystemManagementLayout from "./layout";
import type {
    DocumentTemplateAuditEntry,
    DocumentTemplateDefinition,
    DocumentTemplateProviderDefinition,
    DocumentTemplateSettings,
    DocumentTemplateTypeKey,
    DocumentTemplateTypeMeta,
    SystemManagementPageProps,
} from "./types";

interface DocumentTemplateFormData {
    provider: string;
    default_template: string;
    document_templates: Record<DocumentTemplateTypeKey, string | null>;
    options: {
        paper_size: "A4" | "Letter" | "Legal";
        accent_color: string;
        use_school_brand_color: boolean;
        show_logo: boolean;
        show_qr_verification: boolean;
        show_signatories: boolean;
        show_document_control_number: boolean;
        footer_note: string;
        signatories: {
            assessed_by_label: string;
            registrar_label: string;
            registrar_name: string;
            cashier_label: string;
            cashier_name: string;
        };
    };
    change_reason: string;
}

const ACCENT_SWATCHES = [
    { label: "Assessment Royal Blue", hex: "#1e40af" },
    { label: "Registrar Charcoal", hex: "#17202a" },
    { label: "Enterprise Teal", hex: "#0f766e" },
    { label: "Academic Crimson", hex: "#991b1b" },
    { label: "Institutional Forest", hex: "#166534" },
    { label: "Slate Ink", hex: "#334155" },
];

export default function DocumentTemplatesSettingsPage({
    user,
    access,
    document_template_settings: settings,
    document_template_providers: providers = [],
    document_template_types: documentTypes = [],
    document_template_audit_logs: auditLogs = [],
}: SystemManagementPageProps) {
    const initialSettings: DocumentTemplateSettings = settings ?? {
        provider: providers[0]?.key ?? "koakademy_builtin",
        default_template: "koakademy_assessment",
        document_templates: {
            assessment_form: null,
            certificate_of_enrollment: null,
            registration_form: null,
            grade_report: null,
            official_receipt: null,
            official_invoice: null,
        },
        options: {
            paper_size: "A4",
            accent_color: "#1e40af",
            use_school_brand_color: false,
            show_logo: true,
            show_qr_verification: true,
            show_signatories: true,
            show_document_control_number: true,
            footer_note: "",
            signatories: {
                assessed_by_label: "Assessed By",
                registrar_label: "Registrar",
                registrar_name: "",
                cashier_label: "Cashier",
                cashier_name: "",
            },
        },
        revision: 1,
        updated_at: null,
        updated_by: null,
    };

    const form = useForm<DocumentTemplateFormData>({
        provider: initialSettings.provider,
        default_template: initialSettings.default_template,
        document_templates: {
            assessment_form: initialSettings.document_templates?.assessment_form ?? null,
            certificate_of_enrollment: initialSettings.document_templates?.certificate_of_enrollment ?? null,
            registration_form: initialSettings.document_templates?.registration_form ?? null,
            grade_report: initialSettings.document_templates?.grade_report ?? null,
            official_receipt: initialSettings.document_templates?.official_receipt ?? null,
            official_invoice: initialSettings.document_templates?.official_invoice ?? null,
        },
        options: {
            paper_size: initialSettings.options.paper_size,
            accent_color: initialSettings.options.accent_color,
            use_school_brand_color: initialSettings.options.use_school_brand_color,
            show_logo: initialSettings.options.show_logo,
            show_qr_verification: initialSettings.options.show_qr_verification,
            show_signatories: initialSettings.options.show_signatories,
            show_document_control_number: initialSettings.options.show_document_control_number,
            footer_note: initialSettings.options.footer_note ?? "",
            signatories: {
                assessed_by_label: initialSettings.options.signatories?.assessed_by_label ?? "Assessed By",
                registrar_label: initialSettings.options.signatories?.registrar_label ?? "Registrar",
                registrar_name: initialSettings.options.signatories?.registrar_name ?? "",
                cashier_label: initialSettings.options.signatories?.cashier_label ?? "Cashier",
                cashier_name: initialSettings.options.signatories?.cashier_name ?? "",
            },
        },
        change_reason: "",
    });

    const [previewDocType, setPreviewDocType] = useState<DocumentTemplateTypeKey>("assessment_form");
    const [previewNonce, setPreviewNonce] = useState(0);
    const [resetting, setResetting] = useState(false);

    const canUpdate = access.sections.document_templates?.can_update ?? false;

    const activeProvider: DocumentTemplateProviderDefinition | undefined = useMemo(
        () => providers.find((item) => item.key === form.data.provider) ?? providers[0],
        [providers, form.data.provider],
    );

    const availableTemplates: DocumentTemplateDefinition[] = activeProvider?.templates ?? [];

    const effectivePreviewTemplate = form.data.document_templates[previewDocType] || form.data.default_template;

    const previewUrl = useMemo(() => {
        const params = new URLSearchParams({
            document_type: previewDocType,
            provider: form.data.provider,
            template: effectivePreviewTemplate,
            paper_size: form.data.options.paper_size,
            accent_color: form.data.options.accent_color,
            use_school_brand_color: form.data.options.use_school_brand_color ? "1" : "0",
            show_logo: form.data.options.show_logo ? "1" : "0",
            show_qr_verification: form.data.options.show_qr_verification ? "1" : "0",
            show_signatories: form.data.options.show_signatories ? "1" : "0",
            show_document_control_number: form.data.options.show_document_control_number ? "1" : "0",
            footer_note: form.data.options.footer_note,
            assessed_by_label: form.data.options.signatories.assessed_by_label,
            registrar_label: form.data.options.signatories.registrar_label,
            registrar_name: form.data.options.signatories.registrar_name,
            cashier_label: form.data.options.signatories.cashier_label,
            cashier_name: form.data.options.signatories.cashier_name,
            _r: String(previewNonce),
        });

        return `${previewDocumentTemplate.url()}?${params.toString()}`;
    }, [previewDocType, form.data, effectivePreviewTemplate, previewNonce]);

    const handleProviderChange = (nextProviderKey: string) => {
        const nextProvider = providers.find((item) => item.key === nextProviderKey);
        const nextDefault =
            nextProvider?.templates.find((tpl) => tpl.is_default)?.key ??
            nextProvider?.templates[0]?.key ??
            "koakademy_assessment";

        form.setData((prev) => ({
            ...prev,
            provider: nextProviderKey,
            default_template: nextDefault,
            document_templates: {
                assessment_form: null,
                certificate_of_enrollment: null,
                registration_form: null,
                grade_report: null,
                official_receipt: null,
                official_invoice: null,
            },
        }));
    };

    const setOption = <K extends keyof DocumentTemplateFormData["options"]>(
        key: K,
        value: DocumentTemplateFormData["options"][K],
    ) => {
        form.setData("options", {
            ...form.data.options,
            [key]: value,
        });
    };

    const setSignatory = <K extends keyof DocumentTemplateFormData["options"]["signatories"]>(key: K, value: string) => {
        form.setData("options", {
            ...form.data.options,
            signatories: {
                ...form.data.options.signatories,
                [key]: value,
            },
        });
    };

    const submit = () => {
        form.put(updateDocumentTemplates.url(), {
            preserveScroll: true,
            onSuccess: () => {
                form.setData("change_reason", "");
                toast.success("Document template configuration saved and recorded in audit logs.");
            },
            onError: () => toast.error("Please review the template configuration fields and try again."),
        });
    };

    const handleReset = () => {
        if (!canUpdate || resetting) return;
        setResetting(true);
        router.post(
            resetDocumentTemplates.url(),
            { change_reason: form.data.change_reason || "Reset to KoAkademy Assessment Classic defaults" },
            {
                preserveScroll: true,
                onSuccess: () => {
                    toast.success("Reset to KoAkademy Assessment Classic defaults.");
                },
                onError: () => toast.error("Could not reset document template settings."),
                onFinish: () => setResetting(false),
            },
        );
    };

    return (
        <SystemManagementLayout
            user={user}
            access={access}
            activeSection="document_templates"
            heading="Document Templates"
            description="Configure the institutional template provider, default PDF design, per-document overrides, signatories, and auditable change history."
            allowReadOnlyInteractions
        >
            <div className="space-y-6">
                {/* Active Provider & Action Header */}
                <Card className="border-border/60 bg-card/70 shadow-xs backdrop-blur-xs">
                    <CardHeader className="flex-col gap-4 border-b border-border/40 pb-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="space-y-1">
                            <div className="flex flex-wrap items-center gap-2">
                                <CardTitle className="text-base font-semibold">Template Provider & Global Default</CardTitle>
                                <Badge variant="outline" className="font-mono text-[11px] font-medium">
                                    Rev #{initialSettings.revision}
                                </Badge>
                                <Badge variant="outline" className="border-emerald-500/30 bg-emerald-500/10 text-[11px] text-emerald-700 dark:text-emerald-300">
                                    <ShieldCheck className="mr-1 size-3" />
                                    Audited
                                </Badge>
                            </div>
                            <CardDescription className="text-xs">
                                Changes apply immediately to Assessment Forms, Certificates of Enrollment (COR), Registration Forms, Grade Reports, eReceipts, and eInvoices.
                            </CardDescription>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={handleReset}
                                disabled={!canUpdate || resetting || form.processing}
                                className="h-9 gap-1.5"
                            >
                                {resetting ? <Loader2 className="size-3.5 animate-spin" /> : <RotateCcw className="size-3.5" />}
                                <span>Reset Default</span>
                            </Button>

                            <Button
                                type="button"
                                onClick={submit}
                                disabled={!canUpdate || form.processing}
                                className="h-9 gap-1.5"
                            >
                                {form.processing ? <Loader2 className="size-4 animate-spin" /> : <Save className="size-4" />}
                                <span>Save Configuration</span>
                            </Button>
                        </div>
                    </CardHeader>

                    <CardContent className="space-y-5 pt-5">
                        {/* Provider Selection */}
                        <div className="grid gap-4 md:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="doc-template-provider" className="text-xs font-semibold">
                                    Active Template Provider
                                </Label>
                                <select
                                    id="doc-template-provider"
                                    value={form.data.provider}
                                    onChange={(e) => handleProviderChange(e.target.value)}
                                    disabled={!canUpdate}
                                    className="border-input bg-background text-foreground focus-visible:ring-ring flex h-9 w-full rounded-md border px-3 py-1 text-sm shadow-xs focus-visible:ring-1 focus-visible:outline-none disabled:opacity-60"
                                >
                                    {providers.map((provider) => (
                                        <option key={provider.key} value={provider.key}>
                                            {provider.label} ({provider.key})
                                        </option>
                                    ))}
                                </select>
                                {activeProvider && (
                                    <p className="text-muted-foreground text-[11px] leading-relaxed">{activeProvider.description}</p>
                                )}
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="doc-template-reason" className="text-xs font-semibold">
                                    Audit Change Note (Optional)
                                </Label>
                                <Input
                                    id="doc-template-reason"
                                    value={form.data.change_reason}
                                    onChange={(e) => form.setData("change_reason", e.target.value)}
                                    disabled={!canUpdate}
                                    placeholder="e.g. Adopted Modern Minimal layout for SY 2026-2027"
                                    className="h-9 text-xs"
                                />
                                <p className="text-muted-foreground text-[11px]">
                                    Stored alongside the before/after diff and actor identity in System Audit Logs.
                                </p>
                            </div>
                        </div>

                        {/* Layout Gallery Cards */}
                        <div className="space-y-2.5">
                            <div className="flex items-center justify-between">
                                <Label className="text-xs font-semibold">Default Document Design / Layout</Label>
                                <span className="text-muted-foreground text-[11px]">
                                    Default matches KoAkademy&apos;s student assessment email PDF
                                </span>
                            </div>

                            <div className="grid gap-3.5 sm:grid-cols-2">
                                {availableTemplates.map((template) => {
                                    const selected = form.data.default_template === template.key;

                                    return (
                                        <button
                                            key={template.key}
                                            type="button"
                                            disabled={!canUpdate}
                                            onClick={() => form.setData("default_template", template.key)}
                                            className={cn(
                                                "group relative flex flex-col gap-3 rounded-xl border p-4 text-left transition-all outline-none",
                                                selected
                                                    ? "border-primary bg-primary/5 ring-primary/25 shadow-sm ring-2"
                                                    : "border-border/70 bg-background/60 hover:border-border hover:bg-muted/30",
                                                !canUpdate && "cursor-not-allowed opacity-70",
                                            )}
                                        >
                                            <div className="flex items-start justify-between gap-3">
                                                {/* Mini Visual Paper Schematic */}
                                                <div
                                                    className="flex h-16 w-20 shrink-0 flex-col justify-between overflow-hidden rounded-md border bg-white p-1.5 shadow-xs"
                                                    style={{ borderColor: template.preview_palette.border }}
                                                    aria-hidden="true"
                                                >
                                                    <div
                                                        className="h-2.5 w-full rounded-[2px]"
                                                        style={{ backgroundColor: template.preview_palette.primary }}
                                                    />
                                                    <div
                                                        className="h-3 w-full rounded-[2px] border"
                                                        style={{
                                                            backgroundColor: template.preview_palette.surface,
                                                            borderColor: template.preview_palette.border,
                                                        }}
                                                    />
                                                    <div className="space-y-1">
                                                        <div className="h-1 w-full rounded bg-slate-200" />
                                                        <div className="h-1 w-3/4 rounded bg-slate-200" />
                                                    </div>
                                                </div>

                                                <div className="min-w-0 flex-1 space-y-1">
                                                    <div className="flex items-center justify-between gap-2">
                                                        <span className="text-foreground truncate text-sm font-semibold">
                                                            {template.label}
                                                        </span>
                                                        {selected && (
                                                            <span className="bg-primary text-primary-foreground flex size-5 shrink-0 items-center justify-center rounded-full">
                                                                <Check className="size-3" />
                                                            </span>
                                                        )}
                                                    </div>

                                                    <Badge
                                                        variant="outline"
                                                        className={cn(
                                                            "h-5 px-1.5 text-[10px] font-medium",
                                                            template.is_default &&
                                                                "border-blue-500/30 bg-blue-500/10 text-blue-700 dark:text-blue-300",
                                                        )}
                                                    >
                                                        {template.badge}
                                                    </Badge>

                                                    <p className="text-muted-foreground line-clamp-2 text-[11px] leading-relaxed">
                                                        {template.description}
                                                    </p>
                                                </div>
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Live Interactive Preview Studio */}
                <Card className="border-border/60 bg-card/70 shadow-xs backdrop-blur-xs">
                    <CardHeader className="flex-col gap-3 border-b border-border/40 pb-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="space-y-0.5">
                            <div className="flex items-center gap-2">
                                <Eye className="text-primary size-4" />
                                <CardTitle className="text-base font-semibold">Live Document Layout Preview</CardTitle>
                            </div>
                            <CardDescription className="text-xs">
                                Preview the actual server-rendered Blade template with synthetic sample data before saving.
                            </CardDescription>
                        </div>

                        <div className="flex items-center gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="h-8 gap-1.5 text-xs"
                                onClick={() => setPreviewNonce((n) => n + 1)}
                            >
                                <RefreshCw className="size-3.5" />
                                <span>Refresh Preview</span>
                            </Button>
                            <a
                                href={previewUrl}
                                target="_blank"
                                rel="noreferrer"
                                className="border-border/70 bg-background hover:bg-muted inline-flex h-8 items-center gap-1.5 rounded-md border px-2.5 text-xs font-medium transition-colors"
                            >
                                <ExternalLink className="size-3.5" />
                                <span>Open Full Page</span>
                            </a>
                        </div>
                    </CardHeader>

                    <CardContent className="space-y-4 pt-4">
                        <div className="flex flex-wrap items-center gap-1.5">
                            {documentTypes.map((docType) => {
                                const active = previewDocType === docType.key;
                                return (
                                    <button
                                        key={docType.key}
                                        type="button"
                                        onClick={() => setPreviewDocType(docType.key)}
                                        className={cn(
                                            "inline-flex h-8 items-center gap-1.5 rounded-lg border px-3 text-xs font-medium transition-colors",
                                            active
                                                ? "border-primary bg-primary text-primary-foreground shadow-xs"
                                                : "border-border/60 bg-background/60 text-muted-foreground hover:bg-muted hover:text-foreground",
                                        )}
                                    >
                                        <FileText className="size-3.5" />
                                        <span>{docType.label}</span>
                                    </button>
                                );
                            })}
                        </div>

                        <div className="overflow-hidden rounded-xl border border-border/70 bg-zinc-100 p-3 dark:bg-zinc-900">
                            <iframe
                                key={previewUrl}
                                title="Document Template Live Preview"
                                src={previewUrl}
                                sandbox="allow-same-origin"
                                className="h-[520px] w-full rounded-lg border border-zinc-300 bg-white shadow-sm dark:border-zinc-700"
                            />
                        </div>
                    </CardContent>
                </Card>

                {/* Per-Document Overrides */}
                <Card className="border-border/60 bg-card/70 shadow-xs backdrop-blur-xs">
                    <CardHeader className="border-b border-border/40 pb-4">
                        <div className="flex items-center gap-2">
                            <Layers className="text-primary size-4" />
                            <CardTitle className="text-base font-semibold">Per-Document Layout Overrides</CardTitle>
                        </div>
                        <CardDescription className="text-xs">
                            Optionally assign a dedicated layout to individual document types while all others inherit the global default.
                        </CardDescription>
                    </CardHeader>

                    <CardContent className="divide-y divide-border/40 pt-2">
                        {documentTypes.map((docType) => (
                            <div
                                key={docType.key}
                                className="flex flex-col gap-3 py-3.5 sm:flex-row sm:items-center sm:justify-between"
                            >
                                <div className="min-w-0 space-y-0.5">
                                    <div className="flex items-center gap-2">
                                        <span className="text-foreground text-sm font-semibold">{docType.label}</span>
                                        <Badge variant="outline" className="h-5 px-1.5 font-mono text-[10px] uppercase">
                                            {docType.default_orientation}
                                        </Badge>
                                    </div>
                                    <p className="text-muted-foreground text-xs">{docType.description}</p>
                                </div>

                                <div className="flex items-center gap-2 sm:w-64 sm:shrink-0">
                                    <select
                                        aria-label={`${docType.label} layout override`}
                                        value={form.data.document_templates[docType.key] ?? ""}
                                        disabled={!canUpdate}
                                        onChange={(e) =>
                                            form.setData("document_templates", {
                                                ...form.data.document_templates,
                                                [docType.key]: e.target.value || null,
                                            })
                                        }
                                        className="border-input bg-background text-foreground focus-visible:ring-ring flex h-9 w-full rounded-md border px-2.5 py-1 text-xs shadow-xs focus-visible:ring-1 focus-visible:outline-none disabled:opacity-60"
                                    >
                                        <option value="">Inherit Global Default</option>
                                        {availableTemplates.map((tpl) => (
                                            <option key={tpl.key} value={tpl.key}>
                                                {tpl.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>
                        ))}
                    </CardContent>
                </Card>

                {/* Paper, Branding, Visibility & Signatories */}
                <div className="grid gap-6 lg:grid-cols-2">
                    <Card className="border-border/60 bg-card/70 shadow-xs backdrop-blur-xs">
                        <CardHeader className="border-b border-border/40 pb-4">
                            <div className="flex items-center gap-2">
                                <Palette className="text-primary size-4" />
                                <CardTitle className="text-base font-semibold">Paper, Accent & Visibility</CardTitle>
                            </div>
                            <CardDescription className="text-xs">
                                Fine-tune paper size, institutional accent color, QR verification footer, and document control numbering.
                            </CardDescription>
                        </CardHeader>

                        <CardContent className="space-y-4 pt-4">
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label htmlFor="doc-paper-size" className="text-xs font-semibold">
                                        Paper Size
                                    </Label>
                                    <select
                                        id="doc-paper-size"
                                        value={form.data.options.paper_size}
                                        disabled={!canUpdate}
                                        onChange={(e) => setOption("paper_size", e.target.value as "A4" | "Letter" | "Legal")}
                                        className="border-input bg-background text-foreground flex h-9 w-full rounded-md border px-3 py-1 text-xs shadow-xs disabled:opacity-60"
                                    >
                                        <option value="A4">A4 (210 × 297 mm)</option>
                                        <option value="Letter">US Letter (8.5 × 11 in)</option>
                                        <option value="Legal">US Legal (8.5 × 14 in)</option>
                                    </select>
                                </div>

                                <div className="space-y-1.5">
                                    <Label htmlFor="doc-accent-color" className="text-xs font-semibold">
                                        Accent Color
                                    </Label>
                                    <div className="flex items-center gap-2">
                                        <input
                                            type="color"
                                            aria-label="Pick accent color"
                                            value={form.data.options.accent_color}
                                            disabled={!canUpdate || form.data.options.use_school_brand_color}
                                            onChange={(e) => setOption("accent_color", e.target.value)}
                                            className="border-input h-9 w-10 cursor-pointer rounded-md border bg-transparent p-1 disabled:opacity-50"
                                        />
                                        <Input
                                            id="doc-accent-color"
                                            value={form.data.options.accent_color}
                                            disabled={!canUpdate || form.data.options.use_school_brand_color}
                                            onChange={(e) => setOption("accent_color", e.target.value)}
                                            className="h-9 font-mono text-xs"
                                        />
                                    </div>
                                </div>
                            </div>

                            <div className="flex flex-wrap items-center gap-1.5">
                                {ACCENT_SWATCHES.map((swatch) => (
                                    <button
                                        key={swatch.hex}
                                        type="button"
                                        disabled={!canUpdate || form.data.options.use_school_brand_color}
                                        onClick={() => setOption("accent_color", swatch.hex)}
                                        className="border-border/70 bg-background hover:bg-muted inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-[11px] font-medium transition-colors disabled:opacity-50"
                                    >
                                        <span className="size-2.5 rounded-full" style={{ backgroundColor: swatch.hex }} />
                                        <span>{swatch.label}</span>
                                    </button>
                                ))}
                            </div>

                            <div className="divide-y divide-border/40 border-t border-border/40 pt-2">
                                <ToggleRow
                                    icon={Palette}
                                    label="Use Institution Brand Color"
                                    description="Automatically pull the primary theme color from Brand & Sign-in settings."
                                    checked={form.data.options.use_school_brand_color}
                                    disabled={!canUpdate}
                                    onChange={(v) => setOption("use_school_brand_color", v)}
                                />
                                <ToggleRow
                                    icon={FileCheck2}
                                    label="Show School Logo"
                                    description="Render the institutional seal/logo in document headers."
                                    checked={form.data.options.show_logo}
                                    disabled={!canUpdate}
                                    onChange={(v) => setOption("show_logo", v)}
                                />
                                <ToggleRow
                                    icon={QrCode}
                                    label="Show QR Verification Block"
                                    description="Include public QR authenticity codes on registrar & finance documents."
                                    checked={form.data.options.show_qr_verification}
                                    disabled={!canUpdate}
                                    onChange={(v) => setOption("show_qr_verification", v)}
                                />
                                <ToggleRow
                                    icon={Stamp}
                                    label="Show Signatory Blocks"
                                    description="Render authorized signature lines on assessments and registrar sheets."
                                    checked={form.data.options.show_signatories}
                                    disabled={!canUpdate}
                                    onChange={(v) => setOption("show_signatories", v)}
                                />
                                <ToggleRow
                                    icon={Printer}
                                    label="Show Document Control Number"
                                    description="Display unique ASSMT / COR / REG / GRD / OR control numbers in headers."
                                    checked={form.data.options.show_document_control_number}
                                    disabled={!canUpdate}
                                    onChange={(v) => setOption("show_document_control_number", v)}
                                />
                            </div>
                        </CardContent>
                    </Card>

                    <Card className="border-border/60 bg-card/70 shadow-xs backdrop-blur-xs">
                        <CardHeader className="border-b border-border/40 pb-4">
                            <div className="flex items-center gap-2">
                                <Stamp className="text-primary size-4" />
                                <CardTitle className="text-base font-semibold">Signatories & Footer Disclaimer</CardTitle>
                            </div>
                            <CardDescription className="text-xs">
                                Customize official signatory role titles, named officers, and an optional institutional footer disclaimer.
                            </CardDescription>
                        </CardHeader>

                        <CardContent className="space-y-4 pt-4">
                            <div className="space-y-1.5">
                                <Label htmlFor="sig-assessed-label" className="text-xs font-semibold">
                                    Assessment Officer Label
                                </Label>
                                <Input
                                    id="sig-assessed-label"
                                    value={form.data.options.signatories.assessed_by_label}
                                    disabled={!canUpdate}
                                    onChange={(e) => setSignatory("assessed_by_label", e.target.value)}
                                    className="h-9 text-xs"
                                />
                            </div>

                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label htmlFor="sig-registrar-label" className="text-xs font-semibold">
                                        Registrar Title Label
                                    </Label>
                                    <Input
                                        id="sig-registrar-label"
                                        value={form.data.options.signatories.registrar_label}
                                        disabled={!canUpdate}
                                        onChange={(e) => setSignatory("registrar_label", e.target.value)}
                                        className="h-9 text-xs"
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="sig-registrar-name" className="text-xs font-semibold">
                                        Registrar Signatory Name
                                    </Label>
                                    <Input
                                        id="sig-registrar-name"
                                        value={form.data.options.signatories.registrar_name}
                                        disabled={!canUpdate}
                                        placeholder="e.g. Dr. Maria Clara Reyes"
                                        onChange={(e) => setSignatory("registrar_name", e.target.value)}
                                        className="h-9 text-xs"
                                    />
                                </div>
                            </div>

                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label htmlFor="sig-cashier-label" className="text-xs font-semibold">
                                        Cashier Title Label
                                    </Label>
                                    <Input
                                        id="sig-cashier-label"
                                        value={form.data.options.signatories.cashier_label}
                                        disabled={!canUpdate}
                                        onChange={(e) => setSignatory("cashier_label", e.target.value)}
                                        className="h-9 text-xs"
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="sig-cashier-name" className="text-xs font-semibold">
                                        Cashier Signatory Name
                                    </Label>
                                    <Input
                                        id="sig-cashier-name"
                                        value={form.data.options.signatories.cashier_name}
                                        disabled={!canUpdate}
                                        placeholder="e.g. Roberto M. Santos, CPA"
                                        onChange={(e) => setSignatory("cashier_name", e.target.value)}
                                        className="h-9 text-xs"
                                    />
                                </div>
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="doc-footer-note" className="text-xs font-semibold">
                                    Custom Institutional Footer Note (Optional)
                                </Label>
                                <Textarea
                                    id="doc-footer-note"
                                    rows={3}
                                    value={form.data.options.footer_note}
                                    disabled={!canUpdate}
                                    onChange={(e) => setOption("footer_note", e.target.value)}
                                    placeholder="e.g. Not valid without official school dry seal or verified QR code."
                                    className="text-xs"
                                />
                            </div>
                        </CardContent>
                    </Card>
                </div>

                {/* Auditable Change History */}
                <Card className="border-border/60 bg-card/70 shadow-xs backdrop-blur-xs">
                    <CardHeader className="flex-col gap-3 border-b border-border/40 pb-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="space-y-0.5">
                            <div className="flex items-center gap-2">
                                <History className="text-primary size-4" />
                                <CardTitle className="text-base font-semibold">Auditable Template Change History</CardTitle>
                            </div>
                            <CardDescription className="text-xs">
                                Every configuration save, reset, and document issuance is recorded with revision numbers and actor attribution.
                            </CardDescription>
                        </div>

                        <Link
                            href="/administrators/audit-logs?log_name=document_templates"
                            className="border-border/70 bg-background hover:bg-muted inline-flex h-8 items-center gap-1.5 rounded-md border px-3 text-xs font-medium transition-colors"
                        >
                            <span>Open Full Audit Logs</span>
                            <ExternalLink className="size-3.5" />
                        </Link>
                    </CardHeader>

                    <CardContent className="pt-4">
                        {auditLogs.length === 0 ? (
                            <div className="border-border/60 text-muted-foreground rounded-lg border border-dashed p-6 text-center text-xs">
                                No document template changes have been recorded yet. Changes saved above will appear here with full diffs.
                            </div>
                        ) : (
                            <div className="divide-y divide-border/40">
                                {auditLogs.map((entry: DocumentTemplateAuditEntry) => (
                                    <div key={entry.id} className="flex flex-col gap-1.5 py-3 first:pt-0 last:pb-0">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Badge variant="outline" className="font-mono text-[10px] uppercase">
                                                    {entry.event}
                                                </Badge>
                                                {entry.revision !== null && (
                                                    <Badge variant="secondary" className="font-mono text-[10px]">
                                                        Rev #{entry.revision}
                                                    </Badge>
                                                )}
                                                <span className="text-foreground text-xs font-semibold">{entry.description}</span>
                                            </div>
                                            <span className="text-muted-foreground text-[11px]">{entry.created_at_human}</span>
                                        </div>

                                        <div className="text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px]">
                                            <span>
                                                Actor: <strong className="text-foreground">{entry.causer?.name ?? "System"}</strong>
                                                {entry.causer?.email ? ` (${entry.causer.email})` : ""}
                                            </span>
                                            {entry.reason && (
                                                <span>
                                                    Reason: <em className="text-foreground">{entry.reason}</em>
                                                </span>
                                            )}
                                            {entry.changed_keys.length > 0 && (
                                                <span>
                                                    Changed: <code className="font-mono text-[10px]">{entry.changed_keys.join(", ")}</code>
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>
        </SystemManagementLayout>
    );
}

function ToggleRow({
    icon: Icon,
    label,
    description,
    checked,
    disabled,
    onChange,
}: {
    icon: typeof Palette;
    label: string;
    description: string;
    checked: boolean;
    disabled: boolean;
    onChange: (checked: boolean) => void;
}) {
    return (
        <div className="flex items-center justify-between gap-4 py-3">
            <div className="flex items-start gap-3">
                <div className="bg-primary/10 text-primary mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-md">
                    <Icon className="size-3.5" />
                </div>
                <div>
                    <Label
                        className="text-foreground cursor-pointer text-xs font-semibold"
                        onClick={() => !disabled && onChange(!checked)}
                    >
                        {label}
                    </Label>
                    <p className="text-muted-foreground mt-0.5 text-[11px] leading-relaxed">{description}</p>
                </div>
            </div>
            <Switch checked={checked} disabled={disabled} onCheckedChange={onChange} aria-label={label} />
        </div>
    );
}
