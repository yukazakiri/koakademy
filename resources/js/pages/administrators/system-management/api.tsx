import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from "@/components/ui/accordion";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Switch } from "@/components/ui/switch";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Textarea } from "@/components/ui/textarea";
import { useForm } from "@inertiajs/react";
import {
    AlertCircle,
    BookOpen,
    Check,
    Copy,
    ExternalLink,
    Globe,
    KeyRound,
    Loader2,
    Mail,
    Palette,
    Phone,
    Plus,
    Save,
    School,
    ShieldCheck,
    Smartphone,
    Sparkles,
    Trash2,
    Webhook,
} from "lucide-react";
import * as React from "react";
import { toast } from "sonner";

import { submitSystemForm } from "./form-submit";
import SystemManagementLayout from "./layout";
import type { MobilePasskeyWhiteLabelApp, PublicApiFieldDefinition, SocialNetworkSettings, SystemManagementPageProps } from "./types";

type EditableFieldKey =
    | "site_name"
    | "site_description"
    | "theme_color"
    | "support_email"
    | "support_phone"
    | "school_portal_url"
    | "school_portal_title"
    | "school_portal_description";

interface MobilePasskeysFormState {
    mode: "auto" | "enabled" | "disabled";
    include_official_app: boolean;
    official_extra_sha256: string[];
    white_label_apps: MobilePasskeyWhiteLabelApp[];
}

interface ApiManagementFormData {
    public_api_enabled: boolean;
    public_settings_enabled: boolean;
    public_settings_fields: string[];
    mcp_enabled: boolean;
    mcp_write_enabled: boolean;
    site_name: string;
    site_description: string;
    theme_color: string;
    support_email: string;
    support_phone: string;
    social_network: SocialNetworkSettings;
    school_portal_url: string;
    school_portal_enabled: boolean;
    online_enrollment_enabled: boolean;
    school_portal_maintenance: boolean;
    school_portal_title: string;
    school_portal_description: string;
    mobile_passkeys: MobilePasskeysFormState;
}

function normalizeClientSha256(raw: string): string | null {
    const trimmed = raw.trim();
    if (!trimmed || !/^[0-9a-fA-F:\-\s]+$/.test(trimmed)) return null;
    const hex = trimmed.replace(/[^0-9a-fA-F]/g, "").toUpperCase();
    if (hex.length !== 64) return null;
    return hex.match(/.{1,2}/g)?.join(":") ?? null;
}

function splitFingerprintsText(raw: string): string[] {
    return raw
        .split(/[\r\n,;]+/)
        .map((item) => item.trim())
        .filter(Boolean);
}

function sha256ToAndroidOriginClient(normalizedSha256: string): string | null {
    const normalized = normalizeClientSha256(normalizedSha256);
    if (!normalized) return null;
    const hex = normalized.replace(/:/g, "");
    const bytes = new Uint8Array(32);
    for (let i = 0; i < 32; i++) {
        bytes[i] = Number.parseInt(hex.slice(i * 2, i * 2 + 2), 16);
    }
    let binary = "";
    bytes.forEach((b) => {
        binary += String.fromCharCode(b);
    });
    const base64url = btoa(binary).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/g, "");
    return `android:apk-key-hash:${base64url}`;
}

interface EditableFieldConfig {
    key: EditableFieldKey;
    icon: React.ElementType;
    helper: string;
}

const IDENTITY_FIELDS: EditableFieldConfig[] = [
    { key: "site_name", icon: Sparkles, helper: "Main public-facing website title." },
    { key: "site_description", icon: BookOpen, helper: "Short description used in hero sections and metadata." },
    { key: "theme_color", icon: Palette, helper: "Brand accent color stored as a string in the model." },
];

const CONTACT_FIELDS: EditableFieldConfig[] = [
    { key: "support_email", icon: Mail, helper: "Public contact email for support and inquiries." },
    { key: "support_phone", icon: Phone, helper: "Public support phone number." },
];

const PORTAL_FIELDS: EditableFieldConfig[] = [
    { key: "school_portal_url", icon: Globe, helper: "Student portal or school portal URL." },
    { key: "school_portal_title", icon: School, helper: "Portal CTA title shown on the website." },
    { key: "school_portal_description", icon: BookOpen, helper: "Short supporting copy for the portal CTA." },
];

const FIELD_GROUPS = [
    {
        value: "identity",
        title: "Identity",
        description: "Branding and descriptive copy.",
        fields: ["site_name", "site_description", "theme_color"],
    },
    {
        value: "contact",
        title: "Contact",
        description: "Support channels visible to visitors.",
        fields: ["support_email", "support_phone", "social_network"],
    },
    {
        value: "portal",
        title: "Portal",
        description: "Portal URL, labels, and public status flags.",
        fields: [
            "school_portal_url",
            "school_portal_enabled",
            "online_enrollment_enabled",
            "school_portal_maintenance",
            "school_portal_title",
            "school_portal_description",
        ],
    },
    {
        value: "computed",
        title: "Computed",
        description: "Read-only values derived by the app.",
        fields: ["school_year_string", "semester_name"],
    },
];

const SOCIAL_LINK_FIELDS: Array<{ key: keyof SocialNetworkSettings; label: string; placeholder: string }> = [
    { key: "facebook", label: "Facebook", placeholder: "https://facebook.com/your-page" },
    { key: "instagram", label: "Instagram", placeholder: "https://instagram.com/your-page" },
    { key: "twitter", label: "Twitter / X", placeholder: "https://x.com/your-page" },
    { key: "linkedin", label: "LinkedIn", placeholder: "https://linkedin.com/company/your-page" },
    { key: "youtube", label: "YouTube", placeholder: "https://youtube.com/@your-channel" },
    { key: "tiktok", label: "TikTok", placeholder: "https://tiktok.com/@your-page" },
];

function getPreviewValue(fieldKey: string, formData: ApiManagementFormData, generalSettings: SystemManagementPageProps["general_settings"]): unknown {
    return {
        site_name: formData.site_name || null,
        site_description: formData.site_description || null,
        theme_color: formData.theme_color || null,
        support_email: formData.support_email || null,
        support_phone: formData.support_phone || null,
        social_network: Object.fromEntries(Object.entries(formData.social_network).filter(([, value]) => Boolean(value))),
        school_portal_url: formData.school_portal_url || null,
        school_portal_enabled: formData.school_portal_enabled,
        online_enrollment_enabled: formData.online_enrollment_enabled,
        school_portal_maintenance: formData.school_portal_maintenance,
        school_portal_title: formData.school_portal_title || null,
        school_portal_description: formData.school_portal_description || null,
        school_year_string: generalSettings.school_year_string ?? null,
        semester_name: generalSettings.semester_name ?? null,
    }[fieldKey];
}

function ValueField({
    field,
    definition,
    form,
}: {
    field: EditableFieldConfig;
    definition: PublicApiFieldDefinition;
    form: ReturnType<typeof useForm<ApiManagementFormData>>;
}) {
    const Icon = field.icon;
    const isTextarea = definition.input === "textarea";
    const isColor = field.key === "theme_color";

    return (
        <div className="bg-background rounded-2xl border p-5">
            <div className="mb-4 flex items-start gap-3">
                <div className="bg-muted text-muted-foreground rounded-xl p-2">
                    <Icon className="h-4 w-4" />
                </div>
                <div className="min-w-0">
                    <div className="flex items-center gap-2">
                        <Label htmlFor={field.key} className="font-medium">
                            {definition.label}
                        </Label>
                        <code className="bg-muted rounded px-1.5 py-0.5 text-[11px]">{field.key}</code>
                    </div>
                    <p className="text-muted-foreground mt-1 text-sm">{field.helper}</p>
                </div>
            </div>

            {isColor ? (
                <div className="flex items-center gap-3">
                    <Input
                        id={`${field.key}-picker`}
                        type="color"
                        value={form.data.theme_color || "#0f172a"}
                        onChange={(event) => form.setData("theme_color", event.target.value)}
                        className="h-11 w-16 rounded-xl p-1"
                    />
                    <Input
                        id={field.key}
                        value={form.data.theme_color}
                        onChange={(event) => form.setData("theme_color", event.target.value)}
                        placeholder="#0f172a"
                    />
                </div>
            ) : isTextarea ? (
                <Textarea
                    id={field.key}
                    value={String(form.data[field.key] ?? "")}
                    onChange={(event) => form.setData(field.key, event.target.value)}
                    rows={4}
                />
            ) : (
                <Input
                    id={field.key}
                    type={definition.input}
                    value={String(form.data[field.key] ?? "")}
                    onChange={(event) => form.setData(field.key, event.target.value)}
                />
            )}
        </div>
    );
}

export default function SystemManagementApiPage({
    user,
    api_management,
    mobile_passkeys,
    public_api_fields,
    public_api_url,
    mcp_server_url,
    general_settings,
    access,
}: SystemManagementPageProps) {
    const initialMobilePasskeys: MobilePasskeysFormState = {
        mode: mobile_passkeys?.mode ?? "auto",
        include_official_app: mobile_passkeys?.include_official_app ?? true,
        official_extra_sha256: mobile_passkeys?.official_extra_sha256 ?? [],
        white_label_apps: mobile_passkeys?.white_label_apps ?? [],
    };

    const form = useForm<ApiManagementFormData>({
        public_api_enabled: api_management?.public_api_enabled ?? true,
        public_settings_enabled: api_management?.public_settings_enabled ?? true,
        public_settings_fields: api_management?.public_settings_fields ?? [],
        mcp_enabled: api_management?.mcp_enabled ?? true,
        mcp_write_enabled: api_management?.mcp_write_enabled ?? true,
        site_name: general_settings.site_name ?? "",
        site_description: general_settings.site_description ?? "",
        theme_color: general_settings.theme_color ?? "#0f172a",
        support_email: general_settings.support_email ?? "",
        support_phone: general_settings.support_phone ?? "",
        social_network: general_settings.social_network ?? {},
        school_portal_url: general_settings.school_portal_url ?? "",
        school_portal_enabled: general_settings.school_portal_enabled ?? false,
        online_enrollment_enabled: general_settings.online_enrollment_enabled ?? false,
        school_portal_maintenance: general_settings.school_portal_maintenance ?? false,
        school_portal_title: general_settings.school_portal_title ?? "",
        school_portal_description: general_settings.school_portal_description ?? "",
        mobile_passkeys: initialMobilePasskeys,
    });

    const [officialExtraText, setOfficialExtraText] = React.useState<string>(() =>
        (mobile_passkeys?.official_extra_sha256 ?? []).join("\n"),
    );
    const [whiteLabelFingerprintTexts, setWhiteLabelFingerprintTexts] = React.useState<string[]>(() =>
        (mobile_passkeys?.white_label_apps ?? []).map((app) => app.sha256_fingerprints.join("\n")),
    );
    const [copiedAssetLinks, setCopiedAssetLinks] = React.useState<string | null>(null);

    const updateMobilePasskeys = (patch: Partial<MobilePasskeysFormState>) => {
        form.setData("mobile_passkeys", {
            ...form.data.mobile_passkeys,
            ...patch,
        });
    };

    const addWhiteLabelApp = () => {
        const nextApps: MobilePasskeyWhiteLabelApp[] = [
            ...form.data.mobile_passkeys.white_label_apps,
            {
                label: "",
                package_name: "",
                sha256_fingerprints: [],
                enabled: true,
            },
        ];
        setWhiteLabelFingerprintTexts((prev) => [...prev, ""]);
        updateMobilePasskeys({ white_label_apps: nextApps });
    };

    const removeWhiteLabelApp = (index: number) => {
        const nextApps = form.data.mobile_passkeys.white_label_apps.filter((_, idx) => idx !== index);
        setWhiteLabelFingerprintTexts((prev) => prev.filter((_, idx) => idx !== index));
        updateMobilePasskeys({ white_label_apps: nextApps });
    };

    const updateWhiteLabelApp = (index: number, patch: Partial<MobilePasskeyWhiteLabelApp>) => {
        const nextApps = form.data.mobile_passkeys.white_label_apps.map((app, idx) =>
            idx === index ? { ...app, ...patch } : app,
        );
        updateMobilePasskeys({ white_label_apps: nextApps });
    };

    const liveAssetLinksStatements = React.useMemo(() => {
        const byPackage = new Map<string, string[]>();
        const merge = (pkg: string, fps: string[]) => {
            const cleanPkg = pkg.trim();
            if (!cleanPkg || !/^[a-zA-Z][a-zA-Z0-9_]*(\.[a-zA-Z0-9_]+)+$/.test(cleanPkg)) return;
            const normalized = fps.map(normalizeClientSha256).filter((fp): fp is string => Boolean(fp));
            if (normalized.length === 0) return;
            const existing = byPackage.get(cleanPkg) ?? [];
            byPackage.set(cleanPkg, Array.from(new Set([...existing, ...normalized])));
        };

        if (form.data.mobile_passkeys.include_official_app) {
            merge(mobile_passkeys?.env_official_package || "com.koamishin.koakademy", [
                ...(mobile_passkeys?.env_official_sha256 ?? []),
                ...form.data.mobile_passkeys.official_extra_sha256,
            ]);
        }
        if (mobile_passkeys?.env_white_label_package) {
            merge(mobile_passkeys.env_white_label_package, mobile_passkeys.env_white_label_sha256 ?? []);
        }
        form.data.mobile_passkeys.white_label_apps.forEach((app) => {
            if (app.enabled) {
                merge(app.package_name, app.sha256_fingerprints);
            }
        });

        return Array.from(byPackage.entries()).map(([packageName, fingerprints]) => ({
            relation: ["delegate_permission/common.handle_all_urls", "delegate_permission/common.get_login_creds"],
            target: {
                namespace: "android_app",
                package_name: packageName,
                sha256_cert_fingerprints: fingerprints,
            },
        }));
    }, [form.data.mobile_passkeys, mobile_passkeys]);

    const liveAndroidOrigins = React.useMemo(() => {
        const allFps = liveAssetLinksStatements.flatMap((statement) => statement.target.sha256_cert_fingerprints);
        return Array.from(
            new Set(allFps.map(sha256ToAndroidOriginClient).filter((origin): origin is string => Boolean(origin))),
        );
    }, [liveAssetLinksStatements]);

    const mobilePasskeysEffectiveEnabled = React.useMemo(() => {
        if (typeof mobile_passkeys?.env_passkeys_enabled === "boolean") {
            return mobile_passkeys.env_passkeys_enabled;
        }
        if (form.data.mobile_passkeys.mode === "disabled") return false;
        if (form.data.mobile_passkeys.mode === "enabled") return true;
        return liveAndroidOrigins.length > 0;
    }, [form.data.mobile_passkeys.mode, liveAndroidOrigins.length, mobile_passkeys?.env_passkeys_enabled]);

    const copyText = (key: string, text: string, label: string) => {
        navigator.clipboard?.writeText(text);
        setCopiedAssetLinks(key);
        toast.success(`${label} copied.`);
        setTimeout(() => setCopiedAssetLinks(null), 2000);
    };

    const toggleField = (fieldKey: string, checked: boolean) => {
        const nextFields = checked
            ? [...form.data.public_settings_fields, fieldKey]
            : form.data.public_settings_fields.filter((field) => field !== fieldKey);

        form.setData("public_settings_fields", Array.from(new Set(nextFields)));
    };

    const updateSocialLink = (key: keyof SocialNetworkSettings, value: string) => {
        form.setData("social_network", {
            ...form.data.social_network,
            [key]: value || null,
        });
    };

    const responseData = React.useMemo(
        () =>
            Object.fromEntries(
                form.data.public_settings_fields.map((fieldKey) => [fieldKey, getPreviewValue(fieldKey, form.data, general_settings)]),
            ),
        [form.data, general_settings],
    );

    const responseExample = React.useMemo(
        () =>
            JSON.stringify(
                {
                    message: "Public website settings retrieved successfully",
                    data: responseData,
                },
                null,
                2,
            ),
        [responseData],
    );

    const selectedFieldCount = form.data.public_settings_fields.length;
    const publicApiReady = form.data.public_api_enabled && form.data.public_settings_enabled && selectedFieldCount > 0;

    return (
        <SystemManagementLayout
            user={user}
            access={access}
            activeSection="api"
            heading="API & Integrations"
            description="Configure public API exposure, portal values, and response contracts for connected services."
        >
            <div className="bg-card/70 flex flex-col gap-4 rounded-2xl border p-4 shadow-sm backdrop-blur-sm lg:flex-row lg:items-center lg:justify-between">
                <div className="flex min-w-0 items-center gap-3">
                    <div className="bg-primary/10 text-primary rounded-xl p-2.5">
                        <Webhook className="h-5 w-5" />
                    </div>
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                            <p className="font-medium">Public settings endpoint</p>
                            <Badge variant={publicApiReady ? "default" : "secondary"}>{publicApiReady ? "Ready" : "Needs attention"}</Badge>
                            <Badge variant="outline">{selectedFieldCount} selected</Badge>
                        </div>
                        <p className="text-muted-foreground truncate font-mono text-xs">{public_api_url}</p>
                    </div>
                </div>
                <Button
                    onClick={() =>
                        submitSystemForm({
                            form,
                            routeName: "administrators.system-management.api.update",
                            successMessage: "API management settings updated successfully.",
                            errorMessage: "Failed to update API management settings.",
                        })
                    }
                    disabled={form.processing || !form.isDirty}
                >
                    {form.processing ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Save className="mr-2 h-4 w-4" />}
                    Save changes
                </Button>
            </div>

            <Tabs defaultValue="exposure" className="min-w-0 space-y-6">
                <TabsList variant="underline" className="bg-muted/30 grid h-auto w-full grid-cols-2 gap-1 rounded-xl border p-1 sm:flex sm:w-fit">
                    <TabsTrigger value="exposure" className="justify-center rounded-lg px-3 py-2 sm:justify-start">
                        Exposure Rules
                    </TabsTrigger>
                    <TabsTrigger value="mcp" className="justify-center rounded-lg px-3 py-2 sm:justify-start">
                        Model Context Protocol (MCP)
                    </TabsTrigger>
                    <TabsTrigger value="mobile_passkeys" className="justify-center rounded-lg px-3 py-2 sm:justify-start">
                        Mobile & Passkeys
                    </TabsTrigger>
                    <TabsTrigger value="values" className="justify-center rounded-lg px-3 py-2 sm:justify-start">
                        Website Values
                    </TabsTrigger>
                    <TabsTrigger value="social" className="justify-center rounded-lg px-3 py-2 sm:justify-start">
                        Social Links
                    </TabsTrigger>
                    <TabsTrigger value="response" className="justify-center rounded-lg px-3 py-2 sm:justify-start">
                        Response Contract
                    </TabsTrigger>
                </TabsList>

                <TabsContent value="exposure" className="min-w-0">
                    <Card>
                        <CardHeader>
                            <CardTitle>Exposure Rules</CardTitle>
                            <CardDescription>Choose what is public before editing what the website receives.</CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-6">
                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="rounded-2xl border p-5">
                                    <div className="flex items-center justify-between gap-4">
                                        <div>
                                            <Label className="font-medium">Enable public API group</Label>
                                            <p className="text-muted-foreground mt-1 text-sm">Master switch for all public API endpoints.</p>
                                        </div>
                                        <Switch
                                            checked={form.data.public_api_enabled}
                                            onCheckedChange={(checked) => form.setData("public_api_enabled", checked)}
                                        />
                                    </div>
                                </div>

                                <div className="rounded-2xl border p-5">
                                    <div className="flex items-center justify-between gap-4">
                                        <div>
                                            <Label className="font-medium">Enable settings endpoint</Label>
                                            <p className="text-muted-foreground mt-1 text-sm">Controls `GET /api/v1/public/settings`.</p>
                                        </div>
                                        <Switch
                                            checked={form.data.public_settings_enabled}
                                            onCheckedChange={(checked) => form.setData("public_settings_enabled", checked)}
                                        />
                                    </div>
                                </div>
                            </div>

                            <Accordion type="multiple" defaultValue={["identity", "contact", "portal"]} className="rounded-2xl border px-5">
                                {FIELD_GROUPS.map((group) => (
                                    <AccordionItem key={group.value} value={group.value}>
                                        <AccordionTrigger className="hover:no-underline">
                                            <div>
                                                <div className="font-medium">{group.title}</div>
                                                <div className="text-muted-foreground mt-1 text-sm">{group.description}</div>
                                            </div>
                                        </AccordionTrigger>
                                        <AccordionContent>
                                            <div className="grid gap-3 md:grid-cols-2">
                                                {group.fields.map((fieldKey) => {
                                                    const definition = public_api_fields[fieldKey];
                                                    const checked = form.data.public_settings_fields.includes(fieldKey);

                                                    return (
                                                        <label
                                                            key={fieldKey}
                                                            className="hover:bg-muted/40 flex items-start gap-3 rounded-xl border p-4 transition-colors"
                                                        >
                                                            <Checkbox
                                                                checked={checked}
                                                                onCheckedChange={(value) => toggleField(fieldKey, value === true)}
                                                            />
                                                            <div className="space-y-1">
                                                                <div className="flex flex-wrap items-center gap-2">
                                                                    <span className="text-sm font-medium">{definition.label}</span>
                                                                    <Badge variant="outline">{definition.editable ? "Editable" : "Computed"}</Badge>
                                                                </div>
                                                                <p className="text-muted-foreground text-sm">{definition.description}</p>
                                                                <code className="text-muted-foreground text-xs">{fieldKey}</code>
                                                            </div>
                                                        </label>
                                                    );
                                                })}
                                            </div>
                                        </AccordionContent>
                                    </AccordionItem>
                                ))}
                            </Accordion>
                        </CardContent>
                    </Card>
                </TabsContent>

                <TabsContent value="mcp" className="min-w-0">
                    <Card>
                        <CardHeader>
                            <CardTitle>Model Context Protocol (MCP)</CardTitle>
                            <CardDescription>Configure AI agent connectivity to your KoAkademy application data.</CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-6">
                            <div className="bg-muted/50 rounded-2xl border p-4">
                                <p className="text-sm font-medium">Server Endpoint URL</p>
                                <p className="text-muted-foreground mt-1 text-xs">
                                    AI clients connect to this URL using HTTP POST and provide an authorized Bearer token.
                                </p>
                                <code className="bg-background mt-2 block rounded-lg border p-2 font-mono text-xs break-all">
                                    {mcp_server_url || `${window.location.origin}/mcp/koakademy`}
                                </code>
                            </div>

                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="rounded-2xl border p-5">
                                    <div className="flex items-center justify-between gap-4">
                                        <div>
                                            <Label className="font-medium">Enable MCP Server</Label>
                                            <p className="text-muted-foreground mt-1 text-sm">
                                                Allows authorized AI agents to discover tools and query your application.
                                            </p>
                                        </div>
                                        <Switch
                                            checked={form.data.mcp_enabled}
                                            onCheckedChange={(checked) => form.setData("mcp_enabled", checked)}
                                        />
                                    </div>
                                </div>

                                <div className="rounded-2xl border p-5">
                                    <div className="flex items-center justify-between gap-4">
                                        <div>
                                            <Label className="font-medium">Allow Data Modifications</Label>
                                            <p className="text-muted-foreground mt-1 text-sm">
                                                Permits mutation tools when the agent token has `mcp:write` and domain permissions.
                                            </p>
                                        </div>
                                        <Switch
                                            checked={form.data.mcp_write_enabled}
                                            disabled={!form.data.mcp_enabled}
                                            onCheckedChange={(checked) => form.setData("mcp_write_enabled", checked)}
                                        />
                                    </div>
                                </div>
                            </div>

                            <div className="rounded-2xl border p-5 space-y-3">
                                <div className="font-medium text-sm">Supported Tools & Access Rules</div>
                                <div className="grid gap-2 sm:grid-cols-2 text-xs text-muted-foreground">
                                    <div className="rounded-lg border p-2.5">
                                        <div className="font-semibold text-foreground">get_my_context</div>
                                        <div>Identifies caller, active school, academic period, and capabilities.</div>
                                    </div>
                                    <div className="rounded-lg border p-2.5">
                                        <div className="font-semibold text-foreground">search_students</div>
                                        <div>School-scoped student directory lookup (requires ViewAny:Student).</div>
                                    </div>
                                    <div className="rounded-lg border p-2.5">
                                        <div className="font-semibold text-foreground">get_student_schedule</div>
                                        <div>Retrieves student course schedules and conflict warnings (requires View:Student).</div>
                                    </div>
                                    <div className="rounded-lg border p-2.5">
                                        <div className="font-semibold text-foreground">get_enrollment_status</div>
                                        <div>Reads enrollment workflow state and requirements (requires View:StudentEnrollment).</div>
                                    </div>
                                    <div className="rounded-lg border p-2.5">
                                        <div className="font-semibold text-foreground">list_academic_offerings</div>
                                        <div>Lists active courses and classes for current period (requires ViewAny:Course, ViewAny:Classes).</div>
                                    </div>
                                    <div className="rounded-lg border p-2.5">
                                        <div className="font-semibold text-foreground">get_statement_of_account</div>
                                        <div>Calculated tuition and billing breakdown (requires finance/cashier permissions).</div>
                                    </div>
                                    <div className="rounded-lg border p-2.5 sm:col-span-2">
                                        <div className="font-semibold text-foreground">verify_enrollment_requirement (Mutation)</div>
                                        <div>Requires `mcp:write` token ability, Update:StudentEnrollment permission, and an idempotency key.</div>
                                    </div>
                                </div>
                            </div>
                        </CardContent>
                    </Card>
                </TabsContent>

                <TabsContent value="mobile_passkeys" className="min-w-0 space-y-6">
                    <Card>
                        <CardHeader>
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <CardTitle className="flex items-center gap-2">
                                        <KeyRound className="h-5 w-5 text-primary" />
                                        Mobile App Passkeys & Android Digital Asset Links
                                    </CardTitle>
                                    <CardDescription className="mt-1">
                                        Authorize official KoAkademy Mobile and institutional white-label Android apps to share web passkeys
                                        through Android Credential Manager and <code>/.well-known/assetlinks.json</code>.
                                    </CardDescription>
                                </div>
                                <div className="flex flex-wrap items-center gap-2">
                                    <Badge variant={mobilePasskeysEffectiveEnabled ? "default" : "secondary"}>
                                        {mobilePasskeysEffectiveEnabled ? "Mobile Passkeys Active" : "Mobile Passkeys Off"}
                                    </Badge>
                                    <Badge variant="outline">
                                        {liveAssetLinksStatements.length} {liveAssetLinksStatements.length === 1 ? "app" : "apps"} trusted
                                    </Badge>
                                </div>
                            </div>
                        </CardHeader>
                        <CardContent className="space-y-6">
                            {(mobile_passkeys?.diagnostics?.warnings ?? []).length > 0 ? (
                                <Alert>
                                    <AlertCircle className="h-4 w-4" />
                                    <AlertTitle>Passkey readiness notices</AlertTitle>
                                    <AlertDescription>
                                        <ul className="mt-1 list-disc space-y-1 pl-4 text-xs">
                                            {(mobile_passkeys?.diagnostics?.warnings ?? []).map((warning, idx) => (
                                                <li key={idx}>{warning}</li>
                                            ))}
                                        </ul>
                                    </AlertDescription>
                                </Alert>
                            ) : null}

                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="rounded-2xl border p-5 space-y-3">
                                    <div>
                                        <Label htmlFor="mobile-passkey-mode" className="font-medium">
                                            Mobile Passkey Mode
                                        </Label>
                                        <p className="text-muted-foreground mt-1 text-xs">
                                            Auto enables mobile passkeys whenever at least one Android signing fingerprint is configured.
                                        </p>
                                    </div>
                                    <Select
                                        value={form.data.mobile_passkeys.mode}
                                        onValueChange={(value) =>
                                            updateMobilePasskeys({ mode: value as MobilePasskeysFormState["mode"] })
                                        }
                                    >
                                        <SelectTrigger id="mobile-passkey-mode">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="auto">Automatic (recommended)</SelectItem>
                                            <SelectItem value="enabled">Force enabled</SelectItem>
                                            <SelectItem value="disabled">Disabled on mobile</SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>

                                <div className="rounded-2xl border p-5 space-y-3">
                                    <div className="flex items-center justify-between gap-3">
                                        <div>
                                            <Label className="font-medium">Trust Official KoAkademy Mobile</Label>
                                            <p className="text-muted-foreground mt-1 text-xs">
                                                Package <code>{mobile_passkeys?.env_official_package || "com.koamishin.koakademy"}</code>
                                            </p>
                                        </div>
                                        <Switch
                                            checked={form.data.mobile_passkeys.include_official_app}
                                            onCheckedChange={(checked) =>
                                                updateMobilePasskeys({ include_official_app: checked })
                                            }
                                        />
                                    </div>
                                    {(mobile_passkeys?.env_official_sha256 ?? []).length > 0 ? (
                                        <div className="rounded-lg bg-muted/40 p-2.5 text-[11px]">
                                            <div className="font-medium text-foreground">Built-in / .env SHA-256</div>
                                            {(mobile_passkeys?.env_official_sha256 ?? []).map((fp) => (
                                                <code key={fp} className="mt-1 block break-all text-muted-foreground">
                                                    {fp}
                                                </code>
                                            ))}
                                        </div>
                                    ) : null}
                                    <div className="space-y-1.5">
                                        <Label htmlFor="official-extra-sha256" className="text-xs font-medium">
                                            Additional Official SHA-256 Fingerprints (optional)
                                        </Label>
                                        <Textarea
                                            id="official-extra-sha256"
                                            rows={2}
                                            value={officialExtraText}
                                            onChange={(e) => {
                                                const next = e.target.value;
                                                setOfficialExtraText(next);
                                                updateMobilePasskeys({
                                                    official_extra_sha256: splitFingerprintsText(next),
                                                });
                                            }}
                                            placeholder="Add Google Play App Signing or debug SHA-256 (one per line)"
                                            className="font-mono text-xs"
                                        />
                                    </div>
                                </div>
                            </div>

                            {/* White-Label Android Apps */}
                            <div className="space-y-4 rounded-2xl border p-5">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <div>
                                        <div className="flex items-center gap-2 font-medium">
                                            <Smartphone className="h-4 w-4 text-primary" />
                                            White-Label Android Apps
                                        </div>
                                        <p className="text-muted-foreground mt-1 text-xs">
                                            Register your school&apos;s branded Android app(s) (e.g. DCCP Hub). Paste the Package ID and SHA-256
                                            certificate fingerprint(s) from your build summary or the app&apos;s About / Passkeys screen.
                                        </p>
                                    </div>
                                    <Button type="button" variant="outline" size="sm" onClick={addWhiteLabelApp}>
                                        <Plus className="mr-1.5 h-4 w-4" />
                                        Add white-label app
                                    </Button>
                                </div>

                                {mobile_passkeys?.env_white_label_package ? (
                                    <div className="rounded-xl border border-dashed bg-muted/30 p-3 text-xs">
                                        <div className="flex items-center gap-2 font-medium">
                                            <Badge variant="outline">.env</Badge>
                                            <span>{mobile_passkeys.env_white_label_package}</span>
                                        </div>
                                        <div className="mt-1 space-y-0.5 font-mono text-[11px] text-muted-foreground">
                                            {(mobile_passkeys.env_white_label_sha256 ?? []).map((fp) => (
                                                <div key={fp} className="break-all">
                                                    {fp}
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                ) : null}

                                {form.data.mobile_passkeys.white_label_apps.length === 0 ? (
                                    <div className="rounded-xl border border-dashed p-6 text-center text-sm text-muted-foreground">
                                        No white-label Android apps added yet. Click &ldquo;Add white-label app&rdquo; to authorize a branded APK/AAB.
                                    </div>
                                ) : (
                                    <div className="space-y-4">
                                        {form.data.mobile_passkeys.white_label_apps.map((app, index) => (
                                            <div key={index} className="rounded-xl border bg-background p-4 space-y-4">
                                                <div className="flex flex-wrap items-center justify-between gap-3">
                                                    <div className="flex items-center gap-2">
                                                        <Badge variant={app.enabled ? "default" : "secondary"}>
                                                            {app.enabled ? "Trusted" : "Paused"}
                                                        </Badge>
                                                        <span className="text-sm font-medium">
                                                            {app.label || app.package_name || `White-label app #${index + 1}`}
                                                        </span>
                                                    </div>
                                                    <div className="flex items-center gap-3">
                                                        <div className="flex items-center gap-2">
                                                            <Label className="text-xs text-muted-foreground">Enabled</Label>
                                                            <Switch
                                                                checked={app.enabled}
                                                                onCheckedChange={(checked) =>
                                                                    updateWhiteLabelApp(index, { enabled: checked })
                                                                }
                                                            />
                                                        </div>
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="sm"
                                                            className="text-destructive hover:text-destructive"
                                                            onClick={() => removeWhiteLabelApp(index)}
                                                        >
                                                            <Trash2 className="h-4 w-4" />
                                                        </Button>
                                                    </div>
                                                </div>

                                                <div className="grid gap-4 md:grid-cols-2">
                                                    <div className="space-y-1.5">
                                                        <Label className="text-xs font-medium">App Display Label</Label>
                                                        <Input
                                                            value={app.label}
                                                            onChange={(e) => updateWhiteLabelApp(index, { label: e.target.value })}
                                                            placeholder="e.g. DCCP Hub"
                                                        />
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label className="text-xs font-medium">Android Package ID</Label>
                                                        <Input
                                                            value={app.package_name}
                                                            onChange={(e) =>
                                                                updateWhiteLabelApp(index, { package_name: e.target.value })
                                                            }
                                                            placeholder="e.g. edu.dccp.hub"
                                                            className="font-mono text-xs"
                                                        />
                                                    </div>
                                                </div>

                                                <div className="space-y-1.5">
                                                    <Label className="text-xs font-medium">
                                                        Signing Certificate SHA-256 Fingerprint(s)
                                                    </Label>
                                                    <Textarea
                                                        rows={2}
                                                        value={whiteLabelFingerprintTexts[index] ?? app.sha256_fingerprints.join("\n")}
                                                        onChange={(e) => {
                                                            const raw = e.target.value;
                                                            setWhiteLabelFingerprintTexts((prev) =>
                                                                prev.map((val, idx) => (idx === index ? raw : val)),
                                                            );
                                                            updateWhiteLabelApp(index, {
                                                                sha256_fingerprints: splitFingerprintsText(raw),
                                                            });
                                                        }}
                                                        placeholder="Paste direct APK keystore SHA-256 and/or Google Play App Signing SHA-256 (one per line)"
                                                        className="font-mono text-xs"
                                                    />
                                                    <p className="text-[11px] text-muted-foreground">
                                                        Accepts uppercase, lowercase, colon-separated, or plain 64-char hex. Automatically normalized to
                                                        Android&apos;s uppercase <code>AA:BB:...</code> format on save.
                                                    </p>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>

                            {/* Live Diagnostics & AssetLinks Preview */}
                            <div className="grid gap-6 xl:grid-cols-2">
                                <div className="rounded-2xl border p-5 space-y-4">
                                    <div className="flex items-center justify-between gap-2">
                                        <div className="flex items-center gap-2 font-medium text-sm">
                                            <ShieldCheck className="h-4 w-4 text-primary" />
                                            Verification & WebAuthn Origins
                                        </div>
                                        <Badge variant={mobile_passkeys?.diagnostics?.is_https ? "default" : "secondary"}>
                                            {mobile_passkeys?.diagnostics?.is_https ? "HTTPS Ready" : "HTTPS Required"}
                                        </Badge>
                                    </div>

                                    <div className="space-y-2 text-xs">
                                        <div className="rounded-lg bg-muted/40 p-3">
                                            <div className="text-muted-foreground">Relying Party ID (rpId)</div>
                                            <code className="mt-0.5 block font-mono text-foreground">
                                                {mobile_passkeys?.diagnostics?.relying_party_id || "localhost"}
                                            </code>
                                        </div>
                                        <div className="rounded-lg bg-muted/40 p-3">
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="text-muted-foreground">Digital Asset Links Endpoint</span>
                                                <div className="flex items-center gap-1">
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        className="h-6 px-2 text-xs"
                                                        onClick={() =>
                                                            copyText(
                                                                "assetlinks_url",
                                                                mobile_passkeys?.diagnostics?.assetlinks_url ||
                                                                    `${window.location.origin}/.well-known/assetlinks.json`,
                                                                "AssetLinks URL",
                                                            )
                                                        }
                                                    >
                                                        {copiedAssetLinks === "assetlinks_url" ? (
                                                            <Check className="mr-1 h-3 w-3" />
                                                        ) : (
                                                            <Copy className="mr-1 h-3 w-3" />
                                                        )}
                                                        Copy
                                                    </Button>
                                                    <a
                                                        href={
                                                            mobile_passkeys?.diagnostics?.assetlinks_url ||
                                                            "/.well-known/assetlinks.json"
                                                        }
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="inline-flex h-6 items-center gap-1 rounded px-2 text-xs text-primary hover:underline"
                                                    >
                                                        Open <ExternalLink className="h-3 w-3" />
                                                    </a>
                                                </div>
                                            </div>
                                            <code className="mt-0.5 block break-all font-mono text-foreground">
                                                {mobile_passkeys?.diagnostics?.assetlinks_url ||
                                                    `${typeof window !== "undefined" ? window.location.origin : ""}/.well-known/assetlinks.json`}
                                            </code>
                                        </div>
                                        <div className="rounded-lg bg-muted/40 p-3">
                                            <div className="text-muted-foreground">
                                                Allowed Android WebAuthn Origins ({liveAndroidOrigins.length})
                                            </div>
                                            {liveAndroidOrigins.length > 0 ? (
                                                <div className="mt-1 space-y-1 font-mono text-[11px] text-foreground">
                                                    {liveAndroidOrigins.map((origin) => (
                                                        <div key={origin} className="break-all">
                                                            {origin}
                                                        </div>
                                                    ))}
                                                </div>
                                            ) : (
                                                <p className="mt-1 text-muted-foreground">No Android origins derived yet.</p>
                                            )}
                                        </div>
                                    </div>
                                </div>

                                <div className="rounded-2xl border p-5 space-y-3">
                                    <div className="flex items-center justify-between gap-2">
                                        <div className="font-medium text-sm">Live /.well-known/assetlinks.json Preview</div>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            className="h-7 text-xs"
                                            onClick={() =>
                                                copyText(
                                                    "assetlinks_json",
                                                    JSON.stringify(liveAssetLinksStatements, null, 2),
                                                    "assetlinks.json",
                                                )
                                            }
                                        >
                                            {copiedAssetLinks === "assetlinks_json" ? (
                                                <Check className="mr-1 h-3 w-3" />
                                            ) : (
                                                <Copy className="mr-1 h-3 w-3" />
                                            )}
                                            Copy JSON
                                        </Button>
                                    </div>
                                    <pre className="max-h-72 overflow-auto rounded-xl bg-slate-950 p-4 text-[11px] leading-5 text-slate-100">
                                        {JSON.stringify(liveAssetLinksStatements, null, 2)}
                                    </pre>
                                </div>
                            </div>
                        </CardContent>
                    </Card>
                </TabsContent>

                <TabsContent value="values" className="min-w-0">
                    <Card>
                        <CardContent className="space-y-6 p-6">
                            <div className="space-y-1">
                                <h2 className="text-xl font-semibold">Website Values</h2>
                                <p className="text-muted-foreground text-sm">Proper form fields based on the model schema and casts.</p>
                            </div>

                            <div className="grid gap-4 xl:grid-cols-2">
                                {IDENTITY_FIELDS.map((field) => (
                                    <ValueField key={field.key} field={field} definition={public_api_fields[field.key]} form={form} />
                                ))}
                                {CONTACT_FIELDS.map((field) => (
                                    <ValueField key={field.key} field={field} definition={public_api_fields[field.key]} form={form} />
                                ))}
                                {PORTAL_FIELDS.map((field) => (
                                    <ValueField key={field.key} field={field} definition={public_api_fields[field.key]} form={form} />
                                ))}
                            </div>

                            <div className="grid gap-4 md:grid-cols-3">
                                <div className="rounded-2xl border p-5">
                                    <div className="flex items-center justify-between gap-3">
                                        <div>
                                            <Label className="font-medium">Portal enabled</Label>
                                            <p className="text-muted-foreground mt-1 text-sm">Boolean cast on the model.</p>
                                        </div>
                                        <Switch
                                            checked={form.data.school_portal_enabled}
                                            onCheckedChange={(checked) => form.setData("school_portal_enabled", checked)}
                                        />
                                    </div>
                                </div>
                                <div className="rounded-2xl border p-5">
                                    <div className="flex items-center justify-between gap-3">
                                        <div>
                                            <Label className="font-medium">Online enrollment</Label>
                                            <p className="text-muted-foreground mt-1 text-sm">Boolean cast on the model.</p>
                                        </div>
                                        <Switch
                                            checked={form.data.online_enrollment_enabled}
                                            onCheckedChange={(checked) => form.setData("online_enrollment_enabled", checked)}
                                        />
                                    </div>
                                </div>
                                <div className="rounded-2xl border p-5">
                                    <div className="flex items-center justify-between gap-3">
                                        <div>
                                            <Label className="font-medium">Portal maintenance</Label>
                                            <p className="text-muted-foreground mt-1 text-sm">
                                                This setting does not stop staff, API, or background enrollment writes.
                                                For a database upgrade, follow the deployment maintenance runbook instead.
                                            </p>
                                        </div>
                                        <Switch
                                            checked={form.data.school_portal_maintenance}
                                            onCheckedChange={(checked) => form.setData("school_portal_maintenance", checked)}
                                        />
                                    </div>
                                </div>
                            </div>
                        </CardContent>
                    </Card>
                </TabsContent>

                <TabsContent value="social" className="min-w-0">
                    <Card>
                        <CardHeader>
                            <CardTitle>Social Links</CardTitle>
                            <CardDescription>
                                `social_network` is an array cast, so this section uses structured URL fields instead of a raw JSON editor.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-4 xl:grid-cols-2">
                            {SOCIAL_LINK_FIELDS.map((field) => (
                                <div key={field.key} className="rounded-2xl border p-5">
                                    <Label htmlFor={`social-${field.key}`} className="font-medium">
                                        {field.label}
                                    </Label>
                                    <Input
                                        id={`social-${field.key}`}
                                        type="url"
                                        value={form.data.social_network[field.key] ?? ""}
                                        onChange={(event) => updateSocialLink(field.key, event.target.value)}
                                        placeholder={field.placeholder}
                                        className="mt-3"
                                    />
                                </div>
                            ))}
                        </CardContent>
                    </Card>
                </TabsContent>

                <TabsContent value="response" className="min-w-0 space-y-6">
                    <Card>
                        <CardHeader>
                            <CardTitle>Response Contract</CardTitle>
                            <CardDescription>Selected fields on the left, exact JSON on the right.</CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-6 xl:grid-cols-[minmax(0,0.95fr)_minmax(0,1.05fr)]">
                            <div className="rounded-2xl border">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>Field</TableHead>
                                            <TableHead>Type</TableHead>
                                            <TableHead>Visibility</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {form.data.public_settings_fields.length > 0 ? (
                                            form.data.public_settings_fields.map((fieldKey) => (
                                                <TableRow key={fieldKey}>
                                                    <TableCell className="font-medium">{public_api_fields[fieldKey].label}</TableCell>
                                                    <TableCell>
                                                        <code className="text-xs">{public_api_fields[fieldKey].input}</code>
                                                    </TableCell>
                                                    <TableCell>
                                                        <Badge variant="outline">
                                                            {public_api_fields[fieldKey].editable ? "Editable" : "Computed"}
                                                        </Badge>
                                                    </TableCell>
                                                </TableRow>
                                            ))
                                        ) : (
                                            <TableRow>
                                                <TableCell colSpan={3} className="text-muted-foreground h-24 text-center">
                                                    No fields selected yet.
                                                </TableCell>
                                            </TableRow>
                                        )}
                                    </TableBody>
                                </Table>
                            </div>

                            <div className="space-y-3">
                                {!publicApiReady ? (
                                    <Alert>
                                        <AlertCircle className="h-4 w-4" />
                                        <AlertTitle>Preview incomplete</AlertTitle>
                                        <AlertDescription>
                                            Enable the endpoint and choose at least one field to generate a usable response example.
                                        </AlertDescription>
                                    </Alert>
                                ) : null}

                                <pre className="overflow-x-auto rounded-2xl bg-slate-950 p-5 text-xs leading-6 text-slate-100">{responseExample}</pre>
                            </div>
                        </CardContent>
                    </Card>
                </TabsContent>
            </Tabs>
        </SystemManagementLayout>
    );
}
