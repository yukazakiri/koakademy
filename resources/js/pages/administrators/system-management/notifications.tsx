import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from "@/components/ui/accordion";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Switch } from "@/components/ui/switch";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Textarea } from "@/components/ui/textarea";
import { router, useForm } from "@inertiajs/react";
import type { LucideIcon } from "lucide-react";
import {
    AlertTriangle,
    Bell,
    BellRing,
    Bolt,
    CalendarDays,
    CheckCircle2,
    Clock,
    CloudLightning,
    FileText,
    History,
    Loader2,
    Mail,
    Megaphone,
    MessageSquare,
    Pencil,
    Plus,
    Radio,
    Save,
    Search,
    Send,
    ShieldAlert,
    Signal,
    Smartphone,
    Sparkles,
    Trash2,
    Users,
} from "lucide-react";
import { useMemo, useState } from "react";
import { toast } from "sonner";
import { route } from "ziggy-js";

import { submitSystemForm } from "./form-submit";
import SystemManagementLayout from "./layout";
import type {
    PushNotificationAudienceKey,
    PushNotificationCampaignItem,
    PushNotificationCategoryKey,
    PushNotificationTemplateItem,
    SystemManagementPageProps,
} from "./types";

// ── Channel & category metadata ─────────────────────────────────────

interface ChannelDefinition {
    key: string;
    label: string;
    description: string;
    icon: LucideIcon;
    color: string;
}

const CHANNEL_DEFINITIONS: ChannelDefinition[] = [
    {
        key: "push",
        label: "Push Notifications (FCM)",
        description: "Send realtime mobile push alerts to students, faculty, and admins via Firebase Cloud Messaging.",
        icon: Radio,
        color: "text-rose-500",
    },
    {
        key: "mail",
        label: "Email",
        description: "Send notifications via email using your configured SMTP provider.",
        icon: Mail,
        color: "text-blue-500",
    },
    {
        key: "database",
        label: "In-App (Database)",
        description: "Store notifications in the database for in-app bell / notification panel display.",
        icon: Bell,
        color: "text-amber-500",
    },
    {
        key: "broadcast",
        label: "Realtime (Broadcast)",
        description: "Push live notifications to the browser and open mobile sessions via WebSocket broadcasting.",
        icon: Signal,
        color: "text-emerald-500",
    },
    {
        key: "sms",
        label: "SMS",
        description: "Deliver notifications as SMS text messages via a gateway provider.",
        icon: Smartphone,
        color: "text-violet-500",
    },
    {
        key: "pusher",
        label: "Pusher Channels",
        description: "Use Pusher as the broadcast driver for realtime events.",
        icon: Bolt,
        color: "text-orange-500",
    },
];

interface CategoryVisual {
    label: string;
    icon: LucideIcon;
    badgeClass: string;
    iconBoxClass: string;
}

const CATEGORY_VISUALS: Record<PushNotificationCategoryKey, CategoryVisual> = {
    suspension: {
        label: "School Suspension",
        icon: CloudLightning,
        badgeClass: "border-rose-500/30 bg-rose-500/10 text-rose-600 dark:text-rose-400",
        iconBoxClass: "bg-rose-500/15 text-rose-600 dark:text-rose-400",
    },
    announcement: {
        label: "School-Wide Announcement",
        icon: Megaphone,
        badgeClass: "border-blue-500/30 bg-blue-500/10 text-blue-600 dark:text-blue-400",
        iconBoxClass: "bg-blue-500/15 text-blue-600 dark:text-blue-400",
    },
    event: {
        label: "Campus Event",
        icon: CalendarDays,
        badgeClass: "border-emerald-500/30 bg-emerald-500/10 text-emerald-600 dark:text-emerald-400",
        iconBoxClass: "bg-emerald-500/15 text-emerald-600 dark:text-emerald-400",
    },
    reminder: {
        label: "Reminder",
        icon: Clock,
        badgeClass: "border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-400",
        iconBoxClass: "bg-amber-500/15 text-amber-700 dark:text-amber-400",
    },
    emergency: {
        label: "Emergency Advisory",
        icon: ShieldAlert,
        badgeClass: "border-red-600/40 bg-red-600/15 text-red-700 dark:text-red-400",
        iconBoxClass: "bg-red-600/15 text-red-700 dark:text-red-400",
    },
    custom: {
        label: "Custom",
        icon: Sparkles,
        badgeClass: "border-violet-500/30 bg-violet-500/10 text-violet-600 dark:text-violet-400",
        iconBoxClass: "bg-violet-500/15 text-violet-600 dark:text-violet-400",
    },
};

const AUDIENCE_LABELS: Record<PushNotificationAudienceKey, string> = {
    all: "All Students & Faculty",
    students: "Students Only",
    faculty: "Faculty Only",
    admins: "Admins Only",
};

// ── Component ───────────────────────────────────────────────────────

export default function SystemManagementNotificationsPage({
    user,
    branding,
    notification_channels,
    push_notifications,
    third_party_services,
    access,
}: SystemManagementPageProps) {
    const canUpdate = access.sections.notifications?.can_update ?? false;
    const [activeTab, setActiveTab] = useState<string>("studio");

    // ── Channels form ────────────────────────────────────────────────
    const channelsForm = useForm({
        enabled_channels: notification_channels?.enabled_channels ?? ["mail", "database"],
        pusher: {
            app_id: notification_channels?.pusher?.app_id ?? "",
            key: notification_channels?.pusher?.key ?? "",
            secret: notification_channels?.pusher?.secret ?? "",
            cluster: notification_channels?.pusher?.cluster ?? "mt1",
        },
        sms: {
            provider: notification_channels?.sms?.provider ?? "",
            api_key: notification_channels?.sms?.api_key ?? "",
            sender_id: notification_channels?.sms?.sender_id ?? "",
        },
        third_party_services: third_party_services ?? {},
    });

    const isEnabled = (channelKey: string) => channelsForm.data.enabled_channels.includes(channelKey);
    const toggleChannel = (channelKey: string) => {
        const current = [...channelsForm.data.enabled_channels];
        if (current.includes(channelKey)) {
            channelsForm.setData(
                "enabled_channels",
                current.filter((key) => key !== channelKey),
            );
        } else {
            channelsForm.setData("enabled_channels", [...current, channelKey]);
        }
    };

    // ── Push Broadcast Composer form ─────────────────────────────────
    const broadcastForm = useForm<{
        title: string;
        body: string;
        category: PushNotificationCategoryKey;
        audience: PushNotificationAudienceKey;
        channel: "ko_announcements" | "ko_classes";
        is_urgent: boolean;
        publish_announcement: boolean;
        template_id: number | null;
    }>({
        title: "",
        body: "",
        category: "announcement",
        audience: "all",
        channel: "ko_announcements",
        is_urgent: false,
        publish_announcement: true,
        template_id: null,
    });

    // ── Template modal form ──────────────────────────────────────────
    const [templateDialogOpen, setTemplateDialogOpen] = useState(false);
    const [editingTemplate, setEditingTemplate] = useState<PushNotificationTemplateItem | null>(null);
    const [templateSearch, setTemplateSearch] = useState("");
    const [templateCategoryFilter, setTemplateCategoryFilter] = useState<string>("all");
    const [deletingTemplateId, setDeletingTemplateId] = useState<number | null>(null);

    const templateForm = useForm<{
        name: string;
        category: PushNotificationCategoryKey;
        title: string;
        body: string;
        default_audience: PushNotificationAudienceKey;
        channel: "ko_announcements" | "ko_classes";
        is_urgent: boolean;
    }>({
        name: "",
        category: "announcement",
        title: "",
        body: "",
        default_audience: "all",
        channel: "ko_announcements",
        is_urgent: false,
    });

    const templates = push_notifications?.templates ?? [];
    const recentCampaigns = push_notifications?.recent_campaigns ?? [];
    const audienceStats = push_notifications?.audience_stats;
    const fcmConfigured = push_notifications?.fcm_configured ?? false;
    const fcmProjectId = push_notifications?.fcm_project_id ?? "";
    const selectedAudienceStat = audienceStats?.[broadcastForm.data.audience];
    const totalDevices = audienceStats?.all?.devices ?? 0;

    const filteredTemplates = useMemo(() => {
        const q = templateSearch.trim().toLowerCase();
        return templates.filter((tpl) => {
            if (templateCategoryFilter !== "all" && tpl.category !== templateCategoryFilter) {
                return false;
            }
            if (!q) return true;
            return (
                tpl.name.toLowerCase().includes(q) ||
                tpl.title.toLowerCase().includes(q) ||
                tpl.body.toLowerCase().includes(q)
            );
        });
    }, [templates, templateSearch, templateCategoryFilter]);

    const applyTemplateToComposer = (tpl: PushNotificationTemplateItem) => {
        broadcastForm.setData({
            title: tpl.title,
            body: tpl.body,
            category: tpl.category,
            audience: tpl.default_audience,
            channel: tpl.channel,
            is_urgent: tpl.is_urgent,
            publish_announcement: true,
            template_id: tpl.id,
        });
        setActiveTab("studio");
        toast.success(`Loaded template "${tpl.name}" into composer.`);
    };

    const reuseCampaign = (campaign: PushNotificationCampaignItem) => {
        broadcastForm.setData({
            title: campaign.title,
            body: campaign.body,
            category: campaign.category,
            audience: campaign.audience,
            channel: campaign.channel === "ko_classes" ? "ko_classes" : "ko_announcements",
            is_urgent: campaign.is_urgent,
            publish_announcement: campaign.publish_announcement,
            template_id: campaign.template_id,
        });
        setActiveTab("studio");
        toast.info("Loaded past campaign into composer.");
    };

    const openCreateTemplateModal = (prefillFromComposer = false) => {
        setEditingTemplate(null);
        templateForm.reset();
        templateForm.clearErrors();
        if (prefillFromComposer) {
            templateForm.setData({
                name: broadcastForm.data.title || "Custom Broadcast Template",
                category: broadcastForm.data.category,
                title: broadcastForm.data.title,
                body: broadcastForm.data.body,
                default_audience: broadcastForm.data.audience,
                channel: broadcastForm.data.channel,
                is_urgent: broadcastForm.data.is_urgent,
            });
        }
        setTemplateDialogOpen(true);
    };

    const openEditTemplateModal = (tpl: PushNotificationTemplateItem) => {
        setEditingTemplate(tpl);
        templateForm.clearErrors();
        templateForm.setData({
            name: tpl.name,
            category: tpl.category,
            title: tpl.title,
            body: tpl.body,
            default_audience: tpl.default_audience,
            channel: tpl.channel,
            is_urgent: tpl.is_urgent,
        });
        setTemplateDialogOpen(true);
    };

    const submitBroadcast = () => {
        if (!broadcastForm.data.title.trim() || !broadcastForm.data.body.trim()) {
            toast.error("Please enter both a headline and message before sending.");
            return;
        }
        broadcastForm.post(route("administrators.system-management.notifications.push.send"), {
            preserveScroll: true,
            onSuccess: () => {
                toast.success("Push notification broadcast executed.");
                broadcastForm.setData({
                    ...broadcastForm.data,
                    title: "",
                    body: "",
                    template_id: null,
                });
            },
            onError: () => toast.error("Failed to send push notification. Check the fields and try again."),
        });
    };

    const submitTemplate = () => {
        if (editingTemplate) {
            templateForm.put(
                route("administrators.system-management.notifications.push.templates.update", editingTemplate.id),
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        toast.success("Template updated.");
                        setTemplateDialogOpen(false);
                    },
                    onError: () => toast.error("Failed to update template."),
                },
            );
            return;
        }

        templateForm.post(route("administrators.system-management.notifications.push.templates.store"), {
            preserveScroll: true,
            onSuccess: () => {
                toast.success("Push template saved.");
                setTemplateDialogOpen(false);
                templateForm.reset();
            },
            onError: () => toast.error("Failed to save template."),
        });
    };

    const deleteTemplate = (tpl: PushNotificationTemplateItem) => {
        setDeletingTemplateId(tpl.id);
        router.delete(route("administrators.system-management.notifications.push.templates.destroy", tpl.id), {
            preserveScroll: true,
            onSuccess: () => toast.success(`Deleted template "${tpl.name}".`),
            onError: () => toast.error("Failed to delete template."),
            onFinish: () => setDeletingTemplateId(null),
        });
    };

    const showPusherConfig = isEnabled("broadcast") || isEnabled("pusher");
    const showSmsConfig = isEnabled("sms");
    const appBrandName = branding?.app_name || "KoAkademy";
    const activeCatVisual = CATEGORY_VISUALS[broadcastForm.data.category] ?? CATEGORY_VISUALS.announcement;
    const ActiveCatIcon = activeCatVisual.icon;

    return (
        <SystemManagementLayout
            user={user}
            access={access}
            activeSection="notifications"
            heading="Notifications & Push Broadcasts"
            description="Send school-wide push notifications (suspensions, announcements, events, reminders), manage reusable templates, and configure delivery channels."
            allowReadOnlyInteractions
        >
            {/* Summary strip */}
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <Card className="border-border/60">
                    <CardContent className="flex items-center gap-3 p-4">
                        <div className={`rounded-xl p-2.5 ${fcmConfigured ? "bg-emerald-500/15 text-emerald-600 dark:text-emerald-400" : "bg-amber-500/15 text-amber-600 dark:text-amber-400"}`}>
                            <Radio className="h-5 w-5" />
                        </div>
                        <div className="min-w-0">
                            <p className="text-muted-foreground text-xs font-medium">Firebase Push (FCM)</p>
                            <p className="truncate text-sm font-semibold">
                                {fcmConfigured ? `Live · ${fcmProjectId || "Configured"}` : "Setup needed (.env)"}
                            </p>
                        </div>
                    </CardContent>
                </Card>
                <Card className="border-border/60">
                    <CardContent className="flex items-center gap-3 p-4">
                        <div className="bg-primary/10 text-primary rounded-xl p-2.5">
                            <Smartphone className="h-5 w-5" />
                        </div>
                        <div>
                            <p className="text-muted-foreground text-xs font-medium">Registered Mobile Devices</p>
                            <p className="text-lg font-bold leading-tight">{totalDevices}</p>
                        </div>
                    </CardContent>
                </Card>
                <Card className="border-border/60">
                    <CardContent className="flex items-center gap-3 p-4">
                        <div className="rounded-xl bg-blue-500/15 p-2.5 text-blue-600 dark:text-blue-400">
                            <FileText className="h-5 w-5" />
                        </div>
                        <div>
                            <p className="text-muted-foreground text-xs font-medium">Reusable Templates</p>
                            <p className="text-lg font-bold leading-tight">{templates.length}</p>
                        </div>
                    </CardContent>
                </Card>
                <Card className="border-border/60">
                    <CardContent className="flex items-center gap-3 p-4">
                        <div className="rounded-xl bg-violet-500/15 p-2.5 text-violet-600 dark:text-violet-400">
                            <History className="h-5 w-5" />
                        </div>
                        <div>
                            <p className="text-muted-foreground text-xs font-medium">Campaigns Executed</p>
                            <p className="text-lg font-bold leading-tight">{recentCampaigns.length}</p>
                        </div>
                    </CardContent>
                </Card>
            </div>

            {!fcmConfigured && (
                <Alert>
                    <AlertTriangle className="h-4 w-4" />
                    <AlertTitle>Firebase Cloud Messaging (FCM) is not configured in server environment</AlertTitle>
                    <AlertDescription>
                        Broadcasts still deliver to in-app Notification Center, Pusher WebSockets, and School Announcements. To send background Android lock-screen pushes, set{" "}
                        <code className="rounded bg-muted px-1 py-0.5 text-xs">FCM_ENABLED=true</code>,{" "}
                        <code className="rounded bg-muted px-1 py-0.5 text-xs">FCM_PROJECT_ID</code>, and{" "}
                        <code className="rounded bg-muted px-1 py-0.5 text-xs">FCM_SERVICE_ACCOUNT_JSON</code> in your deployment environment.
                    </AlertDescription>
                </Alert>
            )}

            <Tabs value={activeTab} onValueChange={(value) => setActiveTab(String(value))} className="space-y-4">
                <TabsList className="w-full justify-start overflow-x-auto sm:w-fit">
                    <TabsTrigger value="studio" className="gap-1.5">
                        <Megaphone className="h-4 w-4" />
                        Push Studio
                    </TabsTrigger>
                    <TabsTrigger value="templates" className="gap-1.5">
                        <FileText className="h-4 w-4" />
                        Templates ({templates.length})
                    </TabsTrigger>
                    <TabsTrigger value="history" className="gap-1.5">
                        <History className="h-4 w-4" />
                        Delivery History ({recentCampaigns.length})
                    </TabsTrigger>
                    <TabsTrigger value="channels" className="gap-1.5">
                        <BellRing className="h-4 w-4" />
                        Channels ({channelsForm.data.enabled_channels.length})
                    </TabsTrigger>
                </TabsList>

                {/* ── TAB 1: PUSH BROADCAST STUDIO ─────────────────────────────── */}
                <TabsContent value="studio" className="space-y-5">
                    {/* Quick-launch template strip */}
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between gap-2 pb-3">
                            <div>
                                <CardTitle className="text-base">Quick Templates</CardTitle>
                                <CardDescription>
                                    Click any preset (Class Suspension, School-Wide Announcement, Event, Reminder, Emergency) to prefill the broadcast composer.
                                </CardDescription>
                            </div>
                            {canUpdate && (
                                <Button variant="outline" size="sm" onClick={() => openCreateTemplateModal(false)}>
                                    <Plus className="mr-1.5 h-3.5 w-3.5" />
                                    New template
                                </Button>
                            )}
                        </CardHeader>
                        <CardContent>
                            <div className="grid gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
                                {templates.slice(0, 6).map((tpl) => {
                                    const vis = CATEGORY_VISUALS[tpl.category] ?? CATEGORY_VISUALS.announcement;
                                    const Icon = vis.icon;
                                    const isSelected = broadcastForm.data.template_id === tpl.id;
                                    return (
                                        <button
                                            key={tpl.id}
                                            type="button"
                                            onClick={() => applyTemplateToComposer(tpl)}
                                            className={`group flex items-start gap-3 rounded-xl border p-3 text-left transition-all hover:border-primary/40 hover:bg-primary/5 ${
                                                isSelected ? "border-primary bg-primary/5 ring-1 ring-primary/30" : "border-border/70 bg-card"
                                            }`}
                                        >
                                            <div className={`mt-0.5 shrink-0 rounded-lg p-2 ${vis.iconBoxClass}`}>
                                                <Icon className="h-4 w-4" />
                                            </div>
                                            <div className="min-w-0 flex-1">
                                                <div className="flex items-center gap-1.5">
                                                    <span className="truncate text-sm font-semibold">{tpl.name}</span>
                                                    {tpl.is_urgent && (
                                                        <Badge variant="destructive" className="px-1.5 py-0 text-[10px]">
                                                            Urgent
                                                        </Badge>
                                                    )}
                                                </div>
                                                <p className="text-muted-foreground mt-0.5 line-clamp-2 text-xs">{tpl.body}</p>
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>
                        </CardContent>
                    </Card>

                    {/* Composer + Live Mobile Preview */}
                    <div className="grid gap-5 lg:grid-cols-12">
                        <Card className="lg:col-span-7">
                            <CardHeader>
                                <CardTitle>Compose Push Notification</CardTitle>
                                <CardDescription>
                                    Sends simultaneously to mobile devices (FCM), in-app Notification Center, Pusher realtime feed, and optionally School Announcements.
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="space-y-2">
                                        <Label htmlFor="push_category">Alert Category</Label>
                                        <Select
                                            value={broadcastForm.data.category}
                                            onValueChange={(value) => {
                                                const cat = value as PushNotificationCategoryKey;
                                                const def = push_notifications?.categories?.find((c) => c.key === cat);
                                                broadcastForm.setData({
                                                    ...broadcastForm.data,
                                                    category: cat,
                                                    is_urgent: def ? def.default_urgent : broadcastForm.data.is_urgent,
                                                    channel: def ? def.default_channel : broadcastForm.data.channel,
                                                });
                                            }}
                                        >
                                            <SelectTrigger id="push_category">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {(Object.keys(CATEGORY_VISUALS) as PushNotificationCategoryKey[]).map((key) => (
                                                    <SelectItem key={key} value={key}>
                                                        {CATEGORY_VISUALS[key].label}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>

                                    <div className="space-y-2">
                                        <Label htmlFor="push_audience">Target Audience</Label>
                                        <Select
                                            value={broadcastForm.data.audience}
                                            onValueChange={(value) =>
                                                broadcastForm.setData("audience", value as PushNotificationAudienceKey)
                                            }
                                        >
                                            <SelectTrigger id="push_audience">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {(Object.keys(AUDIENCE_LABELS) as PushNotificationAudienceKey[]).map((key) => {
                                                    const stat = audienceStats?.[key];
                                                    return (
                                                        <SelectItem key={key} value={key}>
                                                            {AUDIENCE_LABELS[key]}
                                                            {stat ? ` (${stat.users} users · ${stat.devices} devices)` : ""}
                                                        </SelectItem>
                                                    );
                                                })}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                </div>

                                <div className="space-y-2">
                                    <div className="flex items-center justify-between">
                                        <Label htmlFor="push_title">Notification Headline</Label>
                                        <span className="text-muted-foreground text-xs">{broadcastForm.data.title.length}/200</span>
                                    </div>
                                    <Input
                                        id="push_title"
                                        value={broadcastForm.data.title}
                                        onChange={(e) => broadcastForm.setData("title", e.target.value)}
                                        placeholder="e.g. Class Suspension Advisory — Typhoon Signal #2"
                                        maxLength={200}
                                    />
                                    {broadcastForm.errors.title && (
                                        <p className="text-destructive text-xs">{broadcastForm.errors.title}</p>
                                    )}
                                </div>

                                <div className="space-y-2">
                                    <div className="flex items-center justify-between">
                                        <Label htmlFor="push_body">Message Body</Label>
                                        <span className="text-muted-foreground text-xs">{broadcastForm.data.body.length}/4000</span>
                                    </div>
                                    <Textarea
                                        id="push_body"
                                        value={broadcastForm.data.body}
                                        onChange={(e) => broadcastForm.setData("body", e.target.value)}
                                        placeholder="Write the full advisory, instructions, or event details…"
                                        rows={5}
                                        maxLength={4000}
                                    />
                                    {broadcastForm.errors.body && (
                                        <p className="text-destructive text-xs">{broadcastForm.errors.body}</p>
                                    )}
                                </div>

                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="flex items-center justify-between gap-3 rounded-xl border p-3">
                                        <div>
                                            <p className="text-sm font-medium">Urgent / High Priority</p>
                                            <p className="text-muted-foreground text-xs">
                                                Heads-up banner & high-priority alert badge
                                            </p>
                                        </div>
                                        <Switch
                                            checked={broadcastForm.data.is_urgent}
                                            onCheckedChange={(checked) => broadcastForm.setData("is_urgent", checked)}
                                        />
                                    </div>
                                    <div className="flex items-center justify-between gap-3 rounded-xl border p-3">
                                        <div>
                                            <p className="text-sm font-medium">Post to Announcements</p>
                                            <p className="text-muted-foreground text-xs">
                                                Also show on portal announcement feed
                                            </p>
                                        </div>
                                        <Switch
                                            checked={broadcastForm.data.publish_announcement}
                                            onCheckedChange={(checked) => broadcastForm.setData("publish_announcement", checked)}
                                        />
                                    </div>
                                </div>

                                <div className="flex flex-wrap items-center justify-between gap-3 border-t pt-4">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        disabled={!canUpdate || (!broadcastForm.data.title.trim() && !broadcastForm.data.body.trim())}
                                        onClick={() => openCreateTemplateModal(true)}
                                    >
                                        <Save className="mr-2 h-4 w-4" />
                                        Save as template
                                    </Button>

                                    <Button
                                        type="button"
                                        disabled={!canUpdate || broadcastForm.processing || !broadcastForm.data.title.trim() || !broadcastForm.data.body.trim()}
                                        onClick={submitBroadcast}
                                        className={broadcastForm.data.is_urgent ? "bg-rose-600 text-white hover:bg-rose-700" : ""}
                                    >
                                        {broadcastForm.processing ? (
                                            <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                                        ) : (
                                            <Send className="mr-2 h-4 w-4" />
                                        )}
                                        Execute Push Notification
                                    </Button>
                                </div>
                            </CardContent>
                        </Card>

                        {/* Live Preview & Audience Reach Card */}
                        <div className="space-y-4 lg:col-span-5">
                            <Card>
                                <CardHeader className="pb-3">
                                    <CardTitle className="text-base">Live Mobile Notification Preview</CardTitle>
                                    <CardDescription>How recipients will see this alert on Android lock screens.</CardDescription>
                                </CardHeader>
                                <CardContent>
                                    <div className="rounded-2xl border bg-muted/40 p-4 shadow-inner">
                                        <div className="rounded-2xl border bg-background p-4 shadow-sm">
                                            <div className="flex items-center justify-between gap-2 text-xs">
                                                <div className="flex items-center gap-2 font-medium">
                                                    <span className={`inline-flex h-6 w-6 items-center justify-center rounded-full ${activeCatVisual.iconBoxClass}`}>
                                                        <ActiveCatIcon className="h-3.5 w-3.5" />
                                                    </span>
                                                    <span>{appBrandName}</span>
                                                    <span className="text-muted-foreground">• now</span>
                                                </div>
                                                {broadcastForm.data.is_urgent && (
                                                    <Badge variant="destructive" className="text-[10px]">
                                                        URGENT
                                                    </Badge>
                                                )}
                                            </div>
                                            <p className="mt-2.5 text-sm font-semibold leading-snug">
                                                {broadcastForm.data.title.trim() || "Notification headline preview"}
                                            </p>
                                            <p className="text-muted-foreground mt-1 whitespace-pre-line text-xs leading-relaxed">
                                                {broadcastForm.data.body.trim() ||
                                                    "Select a quick template or start typing your message to preview the mobile push alert."}
                                            </p>
                                            <div className="mt-3 flex flex-wrap items-center gap-1.5 border-t pt-2.5">
                                                <Badge variant="outline" className={`text-[10px] ${activeCatVisual.badgeClass}`}>
                                                    {activeCatVisual.label}
                                                </Badge>
                                                <Badge variant="secondary" className="text-[10px]">
                                                    {AUDIENCE_LABELS[broadcastForm.data.audience]}
                                                </Badge>
                                            </div>
                                        </div>
                                    </div>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardHeader className="pb-3">
                                    <CardTitle className="flex items-center gap-2 text-base">
                                        <Users className="h-4 w-4 text-primary" />
                                        Estimated Reach
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-3">
                                    <div className="grid grid-cols-2 gap-3">
                                        <div className="rounded-xl border p-3">
                                            <p className="text-muted-foreground text-xs">Target Users</p>
                                            <p className="mt-1 text-2xl font-bold">{selectedAudienceStat?.users ?? 0}</p>
                                            <p className="text-muted-foreground text-[11px]">In-app & Pusher</p>
                                        </div>
                                        <div className="rounded-xl border p-3">
                                            <p className="text-muted-foreground text-xs">Mobile Devices</p>
                                            <p className="mt-1 text-2xl font-bold">{selectedAudienceStat?.devices ?? 0}</p>
                                            <p className="text-muted-foreground text-[11px]">Active FCM tokens</p>
                                        </div>
                                    </div>
                                    <p className="text-muted-foreground text-xs">
                                        Automatic student class reminders run daily at{" "}
                                        <span className="text-foreground font-medium">
                                            {String(push_notifications?.daily_briefing_hour ?? 7).padStart(2, "0")}:00
                                        </span>{" "}
                                        and{" "}
                                        <span className="text-foreground font-medium">
                                            {push_notifications?.default_lead_minutes ?? 15} min
                                        </span>{" "}
                                        before each scheduled class.
                                    </p>
                                </CardContent>
                            </Card>
                        </div>
                    </div>
                </TabsContent>

                {/* ── TAB 2: PUSH TEMPLATES MANAGER ────────────────────────────── */}
                <TabsContent value="templates" className="space-y-4">
                    <Card>
                        <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <CardTitle>Push Notification Templates</CardTitle>
                                <CardDescription>
                                    Templates created here are shared automatically with the Mobile Admin Portal so admins can dispatch alerts in one tap anywhere.
                                </CardDescription>
                            </div>
                            {canUpdate && (
                                <Button onClick={() => openCreateTemplateModal(false)}>
                                    <Plus className="mr-2 h-4 w-4" />
                                    Create Template
                                </Button>
                            )}
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <div className="flex flex-col gap-3 sm:flex-row">
                                <div className="relative flex-1">
                                    <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2" />
                                    <Input
                                        value={templateSearch}
                                        onChange={(e) => setTemplateSearch(e.target.value)}
                                        placeholder="Search templates by name, headline, or text…"
                                        className="pl-9"
                                    />
                                </div>
                                <Select value={templateCategoryFilter} onValueChange={setTemplateCategoryFilter}>
                                    <SelectTrigger className="w-full sm:w-52">
                                        <SelectValue placeholder="All categories" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">All categories</SelectItem>
                                        {(Object.keys(CATEGORY_VISUALS) as PushNotificationCategoryKey[]).map((key) => (
                                            <SelectItem key={key} value={key}>
                                                {CATEGORY_VISUALS[key].label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            {filteredTemplates.length === 0 ? (
                                <div className="rounded-xl border border-dashed p-8 text-center">
                                    <p className="text-muted-foreground text-sm">No matching push templates found.</p>
                                </div>
                            ) : (
                                <div className="grid gap-3 md:grid-cols-2">
                                    {filteredTemplates.map((tpl) => {
                                        const vis = CATEGORY_VISUALS[tpl.category] ?? CATEGORY_VISUALS.announcement;
                                        const Icon = vis.icon;
                                        return (
                                            <div key={tpl.id} className="flex flex-col justify-between rounded-xl border p-4">
                                                <div>
                                                    <div className="flex items-start justify-between gap-2">
                                                        <div className="flex items-center gap-2.5">
                                                            <div className={`rounded-lg p-2 ${vis.iconBoxClass}`}>
                                                                <Icon className="h-4 w-4" />
                                                            </div>
                                                            <div>
                                                                <p className="font-semibold leading-tight">{tpl.name}</p>
                                                                <div className="mt-1 flex flex-wrap items-center gap-1.5">
                                                                    <Badge variant="outline" className={`text-[10px] ${vis.badgeClass}`}>
                                                                        {vis.label}
                                                                    </Badge>
                                                                    <Badge variant="secondary" className="text-[10px]">
                                                                        {AUDIENCE_LABELS[tpl.default_audience]}
                                                                    </Badge>
                                                                    {tpl.is_urgent && (
                                                                        <Badge variant="destructive" className="text-[10px]">
                                                                            Urgent
                                                                        </Badge>
                                                                    )}
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div className="mt-3 rounded-lg bg-muted/40 p-3">
                                                        <p className="text-sm font-medium">{tpl.title}</p>
                                                        <p className="text-muted-foreground mt-1 text-xs leading-relaxed">{tpl.body}</p>
                                                    </div>
                                                </div>
                                                <div className="mt-3 flex items-center justify-between gap-2 border-t pt-3">
                                                    <Button size="sm" variant="default" onClick={() => applyTemplateToComposer(tpl)}>
                                                        <Send className="mr-1.5 h-3.5 w-3.5" />
                                                        Use in Studio
                                                    </Button>
                                                    {canUpdate && (
                                                        <div className="flex items-center gap-1">
                                                            <Button size="sm" variant="ghost" onClick={() => openEditTemplateModal(tpl)}>
                                                                <Pencil className="h-3.5 w-3.5" />
                                                            </Button>
                                                            <Button
                                                                size="sm"
                                                                variant="ghost"
                                                                className="text-destructive hover:text-destructive"
                                                                disabled={deletingTemplateId === tpl.id}
                                                                onClick={() => deleteTemplate(tpl)}
                                                            >
                                                                {deletingTemplateId === tpl.id ? (
                                                                    <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                                                ) : (
                                                                    <Trash2 className="h-3.5 w-3.5" />
                                                                )}
                                                            </Button>
                                                        </div>
                                                    )}
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </TabsContent>

                {/* ── TAB 3: DELIVERY HISTORY ──────────────────────────────────── */}
                <TabsContent value="history" className="space-y-4">
                    <Card>
                        <CardHeader>
                            <CardTitle>Recent Push Campaigns</CardTitle>
                            <CardDescription>
                                Audit trail of every push broadcast executed from either the web admin panel or mobile admin portal.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            {recentCampaigns.length === 0 ? (
                                <div className="rounded-xl border border-dashed p-10 text-center">
                                    <Megaphone className="text-muted-foreground mx-auto h-8 w-8 opacity-60" />
                                    <p className="mt-2 font-medium">No push broadcasts sent yet</p>
                                    <p className="text-muted-foreground mt-1 text-sm">
                                        Use the Push Studio tab to send your first school-wide alert or class suspension notice.
                                    </p>
                                </div>
                            ) : (
                                <div className="space-y-3">
                                    {recentCampaigns.map((campaign) => {
                                        const vis = CATEGORY_VISUALS[campaign.category] ?? CATEGORY_VISUALS.announcement;
                                        const Icon = vis.icon;
                                        return (
                                            <div key={campaign.id} className="flex flex-col gap-3 rounded-xl border p-4 sm:flex-row sm:items-start sm:justify-between">
                                                <div className="flex min-w-0 items-start gap-3">
                                                    <div className={`mt-0.5 shrink-0 rounded-lg p-2 ${vis.iconBoxClass}`}>
                                                        <Icon className="h-4 w-4" />
                                                    </div>
                                                    <div className="min-w-0">
                                                        <div className="flex flex-wrap items-center gap-2">
                                                            <p className="font-semibold">{campaign.title}</p>
                                                            <Badge variant="outline" className={`text-[10px] ${vis.badgeClass}`}>
                                                                {vis.label}
                                                            </Badge>
                                                            {campaign.is_urgent && (
                                                                <Badge variant="destructive" className="text-[10px]">
                                                                    Urgent
                                                                </Badge>
                                                            )}
                                                        </div>
                                                        <p className="text-muted-foreground mt-1 text-sm">{campaign.body}</p>
                                                        <div className="text-muted-foreground mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
                                                            <span>Audience: {campaign.audience_label}</span>
                                                            <span>By {campaign.sent_by_name}</span>
                                                            <span>{campaign.sent_at_human}</span>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div className="flex shrink-0 flex-row items-center justify-between gap-3 sm:flex-col sm:items-end">
                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        <Badge variant="secondary" className="gap-1 text-xs">
                                                            <CheckCircle2 className="h-3 w-3 text-emerald-500" />
                                                            {campaign.in_app_sent_count} users
                                                        </Badge>
                                                        <Badge variant="outline" className="gap-1 text-xs">
                                                            <Smartphone className="h-3 w-3" />
                                                            {campaign.push_sent_count}/{campaign.push_devices_targeted} FCM
                                                        </Badge>
                                                    </div>
                                                    <Button size="sm" variant="outline" onClick={() => reuseCampaign(campaign)}>
                                                        Reuse
                                                    </Button>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </TabsContent>

                {/* ── TAB 4: DELIVERY CHANNELS & CONNECTIONS ───────────────────── */}
                <TabsContent value="channels" className="space-y-5">
                    <div className="bg-card/70 flex flex-col gap-4 rounded-2xl border p-4 shadow-sm backdrop-blur-sm sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex items-center gap-3">
                            <div className="bg-primary/10 text-primary rounded-xl p-2.5">
                                <BellRing className="h-5 w-5" />
                            </div>
                            <div>
                                <p className="font-medium">
                                    {channelsForm.data.enabled_channels.length} delivery channel
                                    {channelsForm.data.enabled_channels.length === 1 ? "" : "s"} active
                                </p>
                                <p className="text-muted-foreground text-sm">Only enabled channels can deliver future notifications.</p>
                            </div>
                        </div>
                        <Button
                            onClick={() =>
                                submitSystemForm({
                                    form: channelsForm,
                                    routeName: "administrators.system-management.notifications.update",
                                    successMessage: "Notification channels updated successfully.",
                                    errorMessage: "Failed to update notification channels.",
                                })
                            }
                            disabled={!canUpdate || channelsForm.processing || !channelsForm.isDirty}
                        >
                            {channelsForm.processing ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Save className="mr-2 h-4 w-4" />}
                            Save changes
                        </Button>
                    </div>

                    <Card>
                        <CardHeader>
                            <CardTitle>Delivery channels</CardTitle>
                            <CardDescription>
                                Choose how the institution can reach people. Push Notifications (FCM) powers lock-screen alerts on the mobile app.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-2">
                            {CHANNEL_DEFINITIONS.map((channel) => {
                                const Icon = channel.icon;
                                const active = isEnabled(channel.key);

                                return (
                                    <div
                                        key={channel.key}
                                        className={`flex items-center justify-between gap-4 rounded-xl border p-4 transition-colors duration-200 motion-reduce:transition-none ${active ? "border-primary/30 bg-primary/5" : "border-border"}`}
                                    >
                                        <div className="flex min-w-0 items-center gap-3">
                                            <div className={`bg-muted rounded-lg p-2.5 ${channel.color}`}>
                                                <Icon className="h-5 w-5" />
                                            </div>
                                            <div className="min-w-0">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <span className="font-medium">{channel.label}</span>
                                                    {active && (
                                                        <Badge variant="outline" className="text-xs text-green-600">
                                                            Active
                                                        </Badge>
                                                    )}
                                                    {channel.key === "push" && (
                                                        <Badge variant={fcmConfigured ? "secondary" : "outline"} className="text-xs">
                                                            {fcmConfigured ? `FCM Ready (${totalDevices} devices)` : "Env Setup Needed"}
                                                        </Badge>
                                                    )}
                                                </div>
                                                <p className="text-muted-foreground text-sm">{channel.description}</p>
                                            </div>
                                        </div>
                                        <Switch
                                            checked={active}
                                            disabled={!canUpdate}
                                            onCheckedChange={() => toggleChannel(channel.key)}
                                            aria-label={`Enable ${channel.label} notifications`}
                                        />
                                    </div>
                                );
                            })}
                        </CardContent>
                    </Card>

                    {(showPusherConfig || showSmsConfig || Object.keys(channelsForm.data.third_party_services || {}).length > 0) && (
                        <Card>
                            <CardHeader>
                                <CardTitle>Connections</CardTitle>
                                <CardDescription>
                                    Configure only the providers your active channels rely on. Sensitive values remain hidden until you choose to edit them.
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <Accordion type="multiple" className="space-y-2">
                                    {showPusherConfig && (
                                        <AccordionItem value="pusher" className="rounded-xl border px-4">
                                            <AccordionTrigger className="py-4 text-left hover:no-underline">
                                                <span className="flex items-center gap-3">
                                                    <span className="rounded-lg bg-orange-500/10 p-2 text-orange-500">
                                                        <Bolt className="h-4 w-4" />
                                                    </span>
                                                    <span>
                                                        <span className="block font-medium">Pusher Channels</span>
                                                        <span className="text-muted-foreground block text-sm font-normal">
                                                            Live browser notifications and broadcasts
                                                        </span>
                                                    </span>
                                                </span>
                                            </AccordionTrigger>
                                            <AccordionContent className="pb-4">
                                                <p className="text-muted-foreground mb-4 text-sm">
                                                    These values are written to the environment file when you save.
                                                </p>
                                                <div className="grid gap-4 sm:grid-cols-2">
                                                    <div className="space-y-2">
                                                        <Label htmlFor="pusher_app_id">App ID</Label>
                                                        <Input
                                                            id="pusher_app_id"
                                                            value={channelsForm.data.pusher.app_id}
                                                            onChange={(e) => channelsForm.setData("pusher", { ...channelsForm.data.pusher, app_id: e.target.value })}
                                                            placeholder="123456"
                                                        />
                                                    </div>
                                                    <div className="space-y-2">
                                                        <Label htmlFor="pusher_key">Key</Label>
                                                        <Input
                                                            id="pusher_key"
                                                            value={channelsForm.data.pusher.key}
                                                            onChange={(e) => channelsForm.setData("pusher", { ...channelsForm.data.pusher, key: e.target.value })}
                                                            placeholder="xxxxxxxxxxxxxxxx"
                                                        />
                                                    </div>
                                                    <div className="space-y-2">
                                                        <Label htmlFor="pusher_secret">Secret</Label>
                                                        <Input
                                                            id="pusher_secret"
                                                            type="password"
                                                            value={channelsForm.data.pusher.secret}
                                                            onChange={(e) => channelsForm.setData("pusher", { ...channelsForm.data.pusher, secret: e.target.value })}
                                                            placeholder="••••••••••••"
                                                        />
                                                    </div>
                                                    <div className="space-y-2">
                                                        <Label htmlFor="pusher_cluster">Cluster</Label>
                                                        <Select
                                                            value={channelsForm.data.pusher.cluster || "mt1"}
                                                            onValueChange={(value) => channelsForm.setData("pusher", { ...channelsForm.data.pusher, cluster: value })}
                                                        >
                                                            <SelectTrigger id="pusher_cluster">
                                                                <SelectValue />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                <SelectItem value="mt1">mt1 (US East)</SelectItem>
                                                                <SelectItem value="us2">us2 (US East 2)</SelectItem>
                                                                <SelectItem value="us3">us3 (US West)</SelectItem>
                                                                <SelectItem value="eu">eu (EU Ireland)</SelectItem>
                                                                <SelectItem value="ap1">ap1 (Asia Pacific – Singapore)</SelectItem>
                                                                <SelectItem value="ap2">ap2 (Asia Pacific – Mumbai)</SelectItem>
                                                                <SelectItem value="ap3">ap3 (Asia Pacific – Tokyo)</SelectItem>
                                                                <SelectItem value="ap4">ap4 (Asia Pacific – Sydney)</SelectItem>
                                                                <SelectItem value="sa1">sa1 (South America – São Paulo)</SelectItem>
                                                            </SelectContent>
                                                        </Select>
                                                    </div>
                                                </div>
                                            </AccordionContent>
                                        </AccordionItem>
                                    )}

                                    {showSmsConfig && (
                                        <AccordionItem value="sms" className="rounded-xl border px-4">
                                            <AccordionTrigger className="py-4 text-left hover:no-underline">
                                                <span className="flex items-center gap-3">
                                                    <span className="rounded-lg bg-violet-500/10 p-2 text-violet-500">
                                                        <MessageSquare className="h-4 w-4" />
                                                    </span>
                                                    <span>
                                                        <span className="block font-medium">SMS gateway</span>
                                                        <span className="text-muted-foreground block text-sm font-normal">
                                                            Text-message delivery provider
                                                        </span>
                                                    </span>
                                                </span>
                                            </AccordionTrigger>
                                            <AccordionContent className="pb-4">
                                                <div className="grid gap-4 sm:grid-cols-2">
                                                    <div className="space-y-2">
                                                        <Label htmlFor="sms_provider">Provider</Label>
                                                        <Select
                                                            value={channelsForm.data.sms.provider || ""}
                                                            onValueChange={(value) => channelsForm.setData("sms", { ...channelsForm.data.sms, provider: value })}
                                                        >
                                                            <SelectTrigger id="sms_provider">
                                                                <SelectValue placeholder="Select a provider" />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                <SelectItem value="vonage">Vonage (Nexmo)</SelectItem>
                                                                <SelectItem value="twilio">Twilio</SelectItem>
                                                                <SelectItem value="semaphore">Semaphore</SelectItem>
                                                                <SelectItem value="other">Other</SelectItem>
                                                            </SelectContent>
                                                        </Select>
                                                    </div>
                                                    <div className="space-y-2">
                                                        <Label htmlFor="sms_sender_id">Sender ID / From</Label>
                                                        <Input
                                                            id="sms_sender_id"
                                                            value={channelsForm.data.sms.sender_id}
                                                            onChange={(e) => channelsForm.setData("sms", { ...channelsForm.data.sms, sender_id: e.target.value })}
                                                            placeholder="KOA"
                                                        />
                                                    </div>
                                                    <div className="space-y-2 sm:col-span-2">
                                                        <Label htmlFor="sms_api_key">API key / auth token</Label>
                                                        <Input
                                                            id="sms_api_key"
                                                            type="password"
                                                            value={channelsForm.data.sms.api_key}
                                                            onChange={(e) => channelsForm.setData("sms", { ...channelsForm.data.sms, api_key: e.target.value })}
                                                            placeholder="••••••••••••"
                                                        />
                                                    </div>
                                                </div>
                                            </AccordionContent>
                                        </AccordionItem>
                                    )}

                                    {Object.entries(channelsForm.data.third_party_services || {}).map(([serviceName, config]) => (
                                        <AccordionItem key={serviceName} value={`service-${serviceName}`} className="rounded-xl border px-4">
                                            <AccordionTrigger className="py-4 text-left hover:no-underline">
                                                <span className="flex items-center gap-3">
                                                    <span className="bg-primary/10 text-primary rounded-lg p-2">
                                                        <Bolt className="h-4 w-4" />
                                                    </span>
                                                    <span>
                                                        <span className="block font-medium capitalize">{serviceName}</span>
                                                        <span className="text-muted-foreground block text-sm font-normal">Optional service overrides</span>
                                                    </span>
                                                </span>
                                            </AccordionTrigger>
                                            <AccordionContent className="pb-4">
                                                <p className="text-muted-foreground mb-4 text-sm">Leave a value blank to keep the environment default.</p>
                                                <div className="grid gap-4 sm:grid-cols-2">
                                                    {Object.entries(config || {}).map(([key, value]) => {
                                                        const isSensitive =
                                                            key.toLowerCase().includes("secret") ||
                                                            key.toLowerCase().includes("token") ||
                                                            key.toLowerCase().includes("key");
                                                        return (
                                                            <div key={key} className="space-y-2">
                                                                <Label htmlFor={`${serviceName}_${key}`} className="capitalize">
                                                                    {key.replace(/_/g, " ")}
                                                                </Label>
                                                                <Input
                                                                    id={`${serviceName}_${key}`}
                                                                    type={isSensitive ? "password" : "text"}
                                                                    value={value || ""}
                                                                    onChange={(e) => {
                                                                        const newServices = { ...channelsForm.data.third_party_services };
                                                                        newServices[serviceName] = { ...newServices[serviceName], [key]: e.target.value };
                                                                        channelsForm.setData("third_party_services", newServices);
                                                                    }}
                                                                    placeholder={`Optionally override ${key}`}
                                                                />
                                                            </div>
                                                        );
                                                    })}
                                                </div>
                                            </AccordionContent>
                                        </AccordionItem>
                                    ))}
                                </Accordion>
                            </CardContent>
                        </Card>
                    )}
                </TabsContent>
            </Tabs>

            {/* Create / Edit Template Dialog */}
            <Dialog open={templateDialogOpen} onOpenChange={setTemplateDialogOpen}>
                <DialogContent className="sm:max-w-xl">
                    <DialogHeader>
                        <DialogTitle>{editingTemplate ? "Edit Push Template" : "Create Push Notification Template"}</DialogTitle>
                        <DialogDescription>
                            Save a reusable message template that admins can execute from both the Web Admin Panel and the Mobile App.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4 py-2">
                        <div className="space-y-2">
                            <Label htmlFor="tpl_name">Template Name</Label>
                            <Input
                                id="tpl_name"
                                value={templateForm.data.name}
                                onChange={(e) => templateForm.setData("name", e.target.value)}
                                placeholder="e.g. Typhoon Class Suspension"
                            />
                            {templateForm.errors.name && <p className="text-destructive text-xs">{templateForm.errors.name}</p>}
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="tpl_category">Category</Label>
                                <Select
                                    value={templateForm.data.category}
                                    onValueChange={(value) =>
                                        templateForm.setData("category", value as PushNotificationCategoryKey)
                                    }
                                >
                                    <SelectTrigger id="tpl_category">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {(Object.keys(CATEGORY_VISUALS) as PushNotificationCategoryKey[]).map((key) => (
                                            <SelectItem key={key} value={key}>
                                                {CATEGORY_VISUALS[key].label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="tpl_audience">Default Audience</Label>
                                <Select
                                    value={templateForm.data.default_audience}
                                    onValueChange={(value) =>
                                        templateForm.setData("default_audience", value as PushNotificationAudienceKey)
                                    }
                                >
                                    <SelectTrigger id="tpl_audience">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {(Object.keys(AUDIENCE_LABELS) as PushNotificationAudienceKey[]).map((key) => (
                                            <SelectItem key={key} value={key}>
                                                {AUDIENCE_LABELS[key]}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="tpl_title">Notification Headline</Label>
                            <Input
                                id="tpl_title"
                                value={templateForm.data.title}
                                onChange={(e) => templateForm.setData("title", e.target.value)}
                                placeholder="e.g. Class Suspension Advisory"
                            />
                            {templateForm.errors.title && <p className="text-destructive text-xs">{templateForm.errors.title}</p>}
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="tpl_body">Message Body</Label>
                            <Textarea
                                id="tpl_body"
                                value={templateForm.data.body}
                                onChange={(e) => templateForm.setData("body", e.target.value)}
                                placeholder="Enter reusable message copy…"
                                rows={4}
                            />
                            {templateForm.errors.body && <p className="text-destructive text-xs">{templateForm.errors.body}</p>}
                        </div>
                        <div className="flex items-center justify-between rounded-xl border p-3">
                            <div>
                                <p className="text-sm font-medium">Urgent by default</p>
                                <p className="text-muted-foreground text-xs">Marks broadcasts from this template as high-priority.</p>
                            </div>
                            <Switch
                                checked={templateForm.data.is_urgent}
                                onCheckedChange={(checked) => templateForm.setData("is_urgent", checked)}
                            />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setTemplateDialogOpen(false)}>
                            Cancel
                        </Button>
                        <Button onClick={submitTemplate} disabled={templateForm.processing}>
                            {templateForm.processing && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
                            {editingTemplate ? "Save Changes" : "Create Template"}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </SystemManagementLayout>
    );
}
