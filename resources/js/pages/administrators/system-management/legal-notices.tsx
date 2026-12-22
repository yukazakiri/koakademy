import { SafeLegalMarkdown } from "@/components/legal/safe-legal-markdown";
import { Alert, AlertDescription, AlertTitle } from "@/components/reui/alert";
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from "@/components/reui/alert-dialog";
import { Badge } from "@/components/reui/badge";
import { Frame, FrameDescription, FramePanel, FrameTitle } from "@/components/reui/frame";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Switch } from "@/components/ui/switch";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Textarea } from "@/components/ui/textarea";
import type {
    LegalNoticeConfigurationData,
    LegalNoticeDocument,
    LegalNoticeMode,
    LegalNoticeTemplateOption,
} from "@/types/legal-notices";
import { router, useForm } from "@inertiajs/react";
import { AlertTriangle, Eye, ExternalLink, Loader2, PenLine, Save, Scale, ShieldAlert } from "lucide-react";
import { useState, type FormEvent } from "react";
import { toast } from "sonner";
import SystemManagementLayout from "./layout";
import type { SystemManagementPageProps } from "./types";

interface LegalNoticeFormState {
    scope_type: "installation" | "school";
    school_id: number | null;
    privacy: LegalNoticeDocument;
    terms: LegalNoticeDocument;
    enrollment_consent: LegalNoticeConfigurationData["enrollment_consent"];
}

function modeBadge(mode: LegalNoticeMode) {
    switch (mode) {
        case "custom":
            return <Badge variant="secondary">Custom Content</Badge>;
        case "external_url":
            return <Badge variant="outline">External Link</Badge>;
        default:
            return (
                <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300">
                    Unconfigured
                </Badge>
            );
    }
}

export default function LegalNoticesSettingsPage(props: SystemManagementPageProps) {
    const editor = props.legal_notices_editor;
    const scopes = props.legal_notice_scopes ?? { can_manage_installation: true, schools: [] };
    const canUpdate = props.access.sections.legal_notices?.can_update ?? false;

    const initialScopeType = editor?.scope_type ?? "installation";
    const initialSchoolId = editor?.school_id ?? null;

    const [previewTab, setPreviewTab] = useState<{ privacy: boolean; terms: boolean }>({
        privacy: false,
        terms: false,
    });
    const [pendingTemplate, setPendingTemplate] = useState<LegalNoticeTemplateOption | null>(null);

    const { data, setData, put, processing, errors, isDirty } = useForm<LegalNoticeFormState>({
        scope_type: initialScopeType,
        school_id: initialSchoolId,
        privacy: editor?.configuration.privacy ?? {
            mode: "unconfigured",
            title: "Privacy Notice",
            version: "unconfigured",
            effective_date: null,
            last_updated: null,
            external_url: null,
            body: null,
            summary: null,
            template_key: null,
            contact_name: null,
            contact_email: null,
            contact_phone: null,
            contact_address: null,
            regulator_info: null,
        },
        terms: editor?.configuration.terms ?? {
            mode: "unconfigured",
            title: "Terms of Service",
            version: "unconfigured",
            effective_date: null,
            last_updated: null,
            external_url: null,
            body: null,
            summary: null,
            template_key: null,
            contact_name: null,
            contact_email: null,
            contact_phone: null,
            contact_address: null,
            regulator_info: null,
        },
        enrollment_consent: editor?.configuration.enrollment_consent ?? {
            heading: "Privacy Notice & Enrollment Consent",
            statement: null,
            marketing_label: null,
            terms_acknowledgement_enabled: false,
        },
    });

    const templates = editor?.templates ?? [];
    const currentScopeValue = data.scope_type === "school" && data.school_id !== null ? `school:${data.school_id}` : "installation";

    const handleScopeChange = (value: string) => {
        if (value === "installation") {
            router.get("/administrators/system-management/legal-notices", { scope_type: "installation" }, { preserveScroll: true });
            return;
        }
        const match = value.match(/^school:(\d+)$/);
        if (match) {
            router.get(
                "/administrators/system-management/legal-notices",
                { scope_type: "school", school_id: Number(match[1]) },
                { preserveScroll: true },
            );
        }
    };

    const updateDocumentField = <K extends keyof LegalNoticeDocument>(
        section: "privacy" | "terms",
        field: K,
        value: LegalNoticeDocument[K],
    ) => {
        setData(section, {
            ...data[section],
            [field]: value,
        });
    };

    const applyTemplate = (template: LegalNoticeTemplateOption) => {
        setData({
            ...data,
            privacy: { ...template.configuration.privacy },
            terms: { ...template.configuration.terms },
            enrollment_consent: { ...template.configuration.enrollment_consent },
        });
        setPendingTemplate(null);
        toast.info("Example template loaded into the draft editor. Review all placeholders, dates, and contact details before saving.");
    };

    const handleSubmit = (event: FormEvent) => {
        event.preventDefault();
        put("/administrators/system-management/legal-notices", {
            preserveScroll: true,
            onSuccess: () => {
                toast.success("Legal notices saved.");
            },
            onError: () => {
                toast.error("Please fix the validation errors before saving.");
            },
        });
    };

    const errorFor = (key: string): string | undefined => (errors as Record<string, string | undefined>)[key];

    const renderDocumentEditor = (section: "privacy" | "terms", label: string) => {
        const doc = data[section];
        const isPreview = previewTab[section];
        const publicPreviewHref =
            data.scope_type === "school" && data.school_id !== null
                ? `/${section === "privacy" ? "privacy-policy" : "terms-of-service"}?school=${data.school_id}`
                : `/${section === "privacy" ? "privacy-policy" : "terms-of-service"}`;

        return (
            <Frame>
                <FramePanel>
                    <div className="space-y-5">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <div className="flex items-center gap-2">
                                    <FrameTitle>{label}</FrameTitle>
                                    {modeBadge(doc.mode)}
                                </div>
                                <FrameDescription>
                                    Choose whether this notice is unconfigured, published inline as Markdown, or linked to an external https:// page.
                                </FrameDescription>
                            </div>
                            <Button
                                variant="outline"
                                size="sm"
                                render={<a href={publicPreviewHref} target="_blank" rel="noopener noreferrer" />}
                                nativeButton={false}
                                className="gap-1.5"
                            >
                                View Public Page
                                <ExternalLink className="h-3.5 w-3.5" />
                            </Button>
                        </div>

                        {doc.template_key && doc.mode !== "unconfigured" && (
                            <Alert className="border-amber-500/40 bg-amber-500/10">
                                <AlertTriangle className="h-4 w-4 text-amber-600 dark:text-amber-400" />
                                <AlertTitle>Example Template Loaded ({doc.template_key}) — Review Required</AlertTitle>
                                <AlertDescription className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                    <span>
                                        Replace all bracketed placeholders, add your institution&apos;s contact email and effective dates, and
                                        review with legal counsel before publishing.
                                    </span>
                                    {canUpdate && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() => updateDocumentField(section, "template_key", null)}
                                            className="shrink-0"
                                        >
                                            Mark as reviewed (clear label)
                                        </Button>
                                    )}
                                </AlertDescription>
                            </Alert>
                        )}

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor={`${section}-mode`}>Publication Mode</Label>
                                <Select
                                    value={doc.mode}
                                    onValueChange={(value) => {
                                        if (!value) return;
                                        const nextMode = value as LegalNoticeMode;
                                        setData(section, {
                                            ...doc,
                                            mode: nextMode,
                                            version:
                                                nextMode === "unconfigured"
                                                    ? "unconfigured"
                                                    : doc.version === "unconfigured"
                                                      ? "1.0"
                                                      : doc.version,
                                        });
                                    }}
                                    disabled={!canUpdate}
                                >
                                    <SelectTrigger id={`${section}-mode`}>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="unconfigured">Unconfigured (safe default)</SelectItem>
                                        <SelectItem value="custom">Custom inline content (Markdown)</SelectItem>
                                        <SelectItem value="external_url">External URL (https:// or http://)</SelectItem>
                                    </SelectContent>
                                </Select>
                                {errorFor(`${section}.mode`) && <p className="text-destructive text-xs">{errorFor(`${section}.mode`)}</p>}
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor={`${section}-title`}>Document Title</Label>
                                <Input
                                    id={`${section}-title`}
                                    value={doc.title}
                                    onChange={(event) => updateDocumentField(section, "title", event.target.value)}
                                    placeholder={section === "privacy" ? "Privacy Policy" : "Terms of Service"}
                                    disabled={!canUpdate}
                                />
                                {errorFor(`${section}.title`) && <p className="text-destructive text-xs">{errorFor(`${section}.title`)}</p>}
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor={`${section}-version`}>Version Identifier</Label>
                                <Input
                                    id={`${section}-version`}
                                    value={doc.version}
                                    onChange={(event) => updateDocumentField(section, "version", event.target.value)}
                                    placeholder="e.g. 2026.1"
                                    disabled={!canUpdate || doc.mode === "unconfigured"}
                                />
                                {errorFor(`${section}.version`) && <p className="text-destructive text-xs">{errorFor(`${section}.version`)}</p>}
                            </div>

                            <div className="grid grid-cols-2 gap-3">
                                <div className="space-y-1.5">
                                    <Label htmlFor={`${section}-effective-date`}>Effective Date</Label>
                                    <Input
                                        id={`${section}-effective-date`}
                                        type="date"
                                        value={doc.effective_date ?? ""}
                                        onChange={(event) => updateDocumentField(section, "effective_date", event.target.value || null)}
                                        disabled={!canUpdate}
                                    />
                                    {errorFor(`${section}.effective_date`) && (
                                        <p className="text-destructive text-xs">{errorFor(`${section}.effective_date`)}</p>
                                    )}
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor={`${section}-last-updated`}>Last Updated</Label>
                                    <Input
                                        id={`${section}-last-updated`}
                                        type="date"
                                        value={doc.last_updated ?? ""}
                                        onChange={(event) => updateDocumentField(section, "last_updated", event.target.value || null)}
                                        disabled={!canUpdate}
                                    />
                                    {errorFor(`${section}.last_updated`) && (
                                        <p className="text-destructive text-xs">{errorFor(`${section}.last_updated`)}</p>
                                    )}
                                </div>
                            </div>
                        </div>

                        {doc.mode === "external_url" && (
                            <div className="space-y-4">
                                <div className="space-y-1.5">
                                    <Label htmlFor={`${section}-external-url`}>External Notice URL</Label>
                                    <Input
                                        id={`${section}-external-url`}
                                        type="url"
                                        value={doc.external_url ?? ""}
                                        onChange={(event) => updateDocumentField(section, "external_url", event.target.value || null)}
                                        placeholder="https://example.edu/privacy"
                                        disabled={!canUpdate}
                                    />
                                    <p className="text-muted-foreground text-xs">Must start with https:// or http://.</p>
                                    {errorFor(`${section}.external_url`) && (
                                        <p className="text-destructive text-xs">{errorFor(`${section}.external_url`)}</p>
                                    )}
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor={`${section}-summary`}>Optional Summary Excerpt (Markdown)</Label>
                                    <Textarea
                                        id={`${section}-summary`}
                                        rows={3}
                                        value={doc.summary ?? ""}
                                        onChange={(event) => updateDocumentField(section, "summary", event.target.value || null)}
                                        placeholder="Short plain-language summary shown alongside the external link."
                                        disabled={!canUpdate}
                                    />
                                    {errorFor(`${section}.summary`) && <p className="text-destructive text-xs">{errorFor(`${section}.summary`)}</p>}
                                </div>
                            </div>
                        )}

                        {doc.mode === "custom" && (
                            <div className="space-y-2">
                                <div className="flex items-center justify-between gap-2">
                                    <Label htmlFor={`${section}-body`}>Notice Body (Plain text / Markdown; raw HTML is escaped)</Label>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => setPreviewTab((current) => ({ ...current, [section]: !current[section] }))}
                                        className="gap-1.5"
                                    >
                                        {isPreview ? <PenLine className="h-3.5 w-3.5" /> : <Eye className="h-3.5 w-3.5" />}
                                        {isPreview ? "Edit Markdown" : "Preview"}
                                    </Button>
                                </div>

                                {isPreview ? (
                                    <div className="bg-muted/30 min-h-56 rounded-lg border p-4">
                                        {doc.body?.trim() ? (
                                            <SafeLegalMarkdown content={doc.body} />
                                        ) : (
                                            <p className="text-muted-foreground text-sm">Nothing to preview yet.</p>
                                        )}
                                    </div>
                                ) : (
                                    <Textarea
                                        id={`${section}-body`}
                                        rows={14}
                                        value={doc.body ?? ""}
                                        onChange={(event) => updateDocumentField(section, "body", event.target.value || null)}
                                        placeholder="Write or paste your institution's reviewed notice in Markdown..."
                                        className="font-mono text-xs sm:text-sm"
                                        disabled={!canUpdate}
                                    />
                                )}
                                {errorFor(`${section}.body`) && <p className="text-destructive text-xs">{errorFor(`${section}.body`)}</p>}
                            </div>
                        )}

                        <div className="space-y-3 border-t pt-4">
                            <h3 className="text-foreground text-sm font-semibold">Contact &amp; Supervisory Authority Details</h3>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label htmlFor={`${section}-contact-name`}>Contact Office / Officer Name</Label>
                                    <Input
                                        id={`${section}-contact-name`}
                                        value={doc.contact_name ?? ""}
                                        onChange={(event) => updateDocumentField(section, "contact_name", event.target.value || null)}
                                        placeholder="e.g. Privacy Office / Data Protection Officer"
                                        disabled={!canUpdate}
                                    />
                                    {errorFor(`${section}.contact_name`) && (
                                        <p className="text-destructive text-xs">{errorFor(`${section}.contact_name`)}</p>
                                    )}
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor={`${section}-contact-email`}>Contact Email</Label>
                                    <Input
                                        id={`${section}-contact-email`}
                                        type="email"
                                        value={doc.contact_email ?? ""}
                                        onChange={(event) => updateDocumentField(section, "contact_email", event.target.value || null)}
                                        placeholder="privacy@example.edu"
                                        disabled={!canUpdate}
                                    />
                                    {errorFor(`${section}.contact_email`) && (
                                        <p className="text-destructive text-xs">{errorFor(`${section}.contact_email`)}</p>
                                    )}
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor={`${section}-contact-phone`}>Contact Phone</Label>
                                    <Input
                                        id={`${section}-contact-phone`}
                                        value={doc.contact_phone ?? ""}
                                        onChange={(event) => updateDocumentField(section, "contact_phone", event.target.value || null)}
                                        disabled={!canUpdate}
                                    />
                                    {errorFor(`${section}.contact_phone`) && (
                                        <p className="text-destructive text-xs">{errorFor(`${section}.contact_phone`)}</p>
                                    )}
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor={`${section}-contact-address`}>Postal Address</Label>
                                    <Textarea
                                        id={`${section}-contact-address`}
                                        rows={2}
                                        value={doc.contact_address ?? ""}
                                        onChange={(event) => updateDocumentField(section, "contact_address", event.target.value || null)}
                                        disabled={!canUpdate}
                                    />
                                    {errorFor(`${section}.contact_address`) && (
                                        <p className="text-destructive text-xs">{errorFor(`${section}.contact_address`)}</p>
                                    )}
                                </div>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor={`${section}-regulator-info`}>Supervisory Authority / Regulatory Information (optional)</Label>
                                <Textarea
                                    id={`${section}-regulator-info`}
                                    rows={3}
                                    value={doc.regulator_info ?? ""}
                                    onChange={(event) => updateDocumentField(section, "regulator_info", event.target.value || null)}
                                    placeholder="Optional regulator or complaints office applicable to your institution's jurisdiction."
                                    disabled={!canUpdate}
                                />
                                {errorFor(`${section}.regulator_info`) && (
                                    <p className="text-destructive text-xs">{errorFor(`${section}.regulator_info`)}</p>
                                )}
                            </div>
                        </div>
                    </div>
                </FramePanel>
            </Frame>
        );
    };

    return (
        <SystemManagementLayout
            user={props.user}
            access={props.access}
            activeSection="legal_notices"
            heading="Legal Notices"
            description="Configure deployment-specific privacy notices, terms of service, and enrollment consent wording."
            allowReadOnlyInteractions
        >
            <form onSubmit={handleSubmit} className="space-y-6">
                <Alert className="border-border bg-muted/40">
                    <ShieldAlert className="h-4 w-4" />
                    <AlertTitle>Operator Responsibility Notice</AlertTitle>
                    <AlertDescription>
                        Legal sufficiency of published notices and consent wording remains the operator&apos;s responsibility. This application does
                        not publish jurisdiction-specific legal statements or a project support address by default.
                    </AlertDescription>
                </Alert>

                <Frame>
                    <FramePanel>
                        <div className="flex flex-col gap-4 md:flex-row md:items-end md:justify-between">
                            <div className="space-y-1.5 md:max-w-sm md:flex-1">
                                <Label htmlFor="legal-notice-scope">Configuration Scope</Label>
                                <Select value={currentScopeValue} onValueChange={(value) => value && handleScopeChange(value)}>
                                    <SelectTrigger id="legal-notice-scope">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {scopes.can_manage_installation && <SelectItem value="installation">Installation default</SelectItem>}
                                        {scopes.schools.map((school) => (
                                            <SelectItem key={school.id} value={`school:${school.id}`}>
                                                {school.name} ({school.code}){school.country_code ? ` · ${school.country_code}` : ""}
                                                {!school.is_active ? " (inactive)" : ""}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                {errorFor("scope_type") && <p className="text-destructive text-xs">{errorFor("scope_type")}</p>}
                                {errorFor("school_id") && <p className="text-destructive text-xs">{errorFor("school_id")}</p>}
                                {editor?.inherits_installation && (
                                    <p className="text-muted-foreground text-xs">
                                        This school currently has no school-specific override and inherits the installation default (revision{" "}
                                        {editor.installation_fallback_summary?.revision}).
                                    </p>
                                )}
                                {editor?.revision && (
                                    <p className="text-muted-foreground text-xs">
                                        Saved revision {editor.revision}
                                        {editor.updated_by ? ` by ${editor.updated_by.name}` : ""}
                                        {editor.content_sha256 ? ` · SHA-256 ${editor.content_sha256.slice(0, 12)}…` : ""}
                                    </p>
                                )}
                            </div>

                            {canUpdate && templates.length > 0 && (
                                <div className="flex flex-wrap gap-2">
                                    {templates.map((template) => (
                                        <Button
                                            key={template.template_key}
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() => setPendingTemplate(template)}
                                            className="gap-1.5"
                                        >
                                            <Scale className="h-3.5 w-3.5" />
                                            {template.label}
                                        </Button>
                                    ))}
                                </div>
                            )}
                        </div>
                    </FramePanel>
                </Frame>

                <Tabs defaultValue="privacy" className="space-y-4">
                    <TabsList>
                        <TabsTrigger value="privacy" className="gap-2">
                            Privacy Notice {modeBadge(data.privacy.mode)}
                        </TabsTrigger>
                        <TabsTrigger value="terms" className="gap-2">
                            Terms of Service {modeBadge(data.terms.mode)}
                        </TabsTrigger>
                        <TabsTrigger value="enrollment">Enrollment Consent</TabsTrigger>
                    </TabsList>

                    <TabsContent value="privacy">{renderDocumentEditor("privacy", "Privacy Notice")}</TabsContent>

                    <TabsContent value="terms">{renderDocumentEditor("terms", "Terms of Service")}</TabsContent>

                    <TabsContent value="enrollment">
                        <Frame>
                            <FramePanel>
                                <div className="space-y-5">
                                    <div>
                                        <FrameTitle>Enrollment Consent Gate</FrameTitle>
                                        <FrameDescription>
                                            Wording presented before new applicants and continuing students submit enrollment details. Server-side
                                            consent records capture the active notice version, scope, and content hash at submission time.
                                        </FrameDescription>
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label htmlFor="consent-heading">Heading</Label>
                                        <Input
                                            id="consent-heading"
                                            value={data.enrollment_consent.heading}
                                            onChange={(event) =>
                                                setData("enrollment_consent", {
                                                    ...data.enrollment_consent,
                                                    heading: event.target.value,
                                                })
                                            }
                                            placeholder="Privacy Notice & Enrollment Consent"
                                            disabled={!canUpdate}
                                        />
                                        {errorFor("enrollment_consent.heading") && (
                                            <p className="text-destructive text-xs">{errorFor("enrollment_consent.heading")}</p>
                                        )}
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label htmlFor="consent-statement">Consent Statement</Label>
                                        <Textarea
                                            id="consent-statement"
                                            rows={5}
                                            value={data.enrollment_consent.statement ?? ""}
                                            onChange={(event) =>
                                                setData("enrollment_consent", {
                                                    ...data.enrollment_consent,
                                                    statement: event.target.value || null,
                                                })
                                            }
                                            placeholder="Leave blank to show neutral default text referencing the school's name and configured notice links."
                                            disabled={!canUpdate}
                                        />
                                        {errorFor("enrollment_consent.statement") && (
                                            <p className="text-destructive text-xs">{errorFor("enrollment_consent.statement")}</p>
                                        )}
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label htmlFor="consent-marketing-label">Optional Marketing Communications Label</Label>
                                        <Textarea
                                            id="consent-marketing-label"
                                            rows={2}
                                            value={data.enrollment_consent.marketing_label ?? ""}
                                            onChange={(event) =>
                                                setData("enrollment_consent", {
                                                    ...data.enrollment_consent,
                                                    marketing_label: event.target.value || null,
                                                })
                                            }
                                            placeholder="Optional wording shown on the non-required marketing consent checkbox."
                                            disabled={!canUpdate}
                                        />
                                        {errorFor("enrollment_consent.marketing_label") && (
                                            <p className="text-destructive text-xs">{errorFor("enrollment_consent.marketing_label")}</p>
                                        )}
                                    </div>

                                    <div className="flex items-center justify-between gap-4 rounded-lg border p-3.5">
                                        <div>
                                            <Label htmlFor="consent-terms-ack">Record terms acknowledgement metadata flag</Label>
                                            <p className="text-muted-foreground text-xs">
                                                Records a boolean metadata flag in consent snapshots indicating whether terms acknowledgement was
                                                enabled alongside privacy consent (does not add a separate checkbox).
                                            </p>
                                        </div>
                                        <Switch
                                            id="consent-terms-ack"
                                            checked={Boolean(data.enrollment_consent.terms_acknowledgement_enabled)}
                                            onCheckedChange={(checked) =>
                                                setData("enrollment_consent", {
                                                    ...data.enrollment_consent,
                                                    terms_acknowledgement_enabled: checked,
                                                })
                                            }
                                            disabled={!canUpdate}
                                        />
                                    </div>
                                </div>
                            </FramePanel>
                        </Frame>
                    </TabsContent>
                </Tabs>

                {canUpdate && (
                    <div className="flex items-center justify-end gap-3">
                        {isDirty && <span className="text-muted-foreground text-xs">Unsaved changes</span>}
                        <Button type="submit" disabled={processing} className="gap-2">
                            {processing ? <Loader2 className="h-4 w-4 animate-spin" /> : <Save className="h-4 w-4" />}
                            Save Legal Notices
                        </Button>
                    </div>
                )}
            </form>

            <AlertDialog open={pendingTemplate !== null} onOpenChange={(open) => !open && setPendingTemplate(null)}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>{pendingTemplate?.label ?? "Load Example Template"}</AlertDialogTitle>
                        <AlertDialogDescription>{pendingTemplate?.disclaimer}</AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction onClick={() => pendingTemplate && applyTemplate(pendingTemplate)}>
                            Load Draft Into Editor
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </SystemManagementLayout>
    );
}
