import { SafeLegalMarkdown } from "@/components/legal/safe-legal-markdown";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { useBranding } from "@/lib/branding";
import { sanitizeLegalUrl } from "@/lib/safe-url";
import type { LegalNoticeDocument } from "@/types/legal-notices";
import { Head, Link } from "@inertiajs/react";
import { AlertTriangle, ExternalLink, Info, Mail, MapPin, Phone, ShieldAlert } from "lucide-react";

interface LegalNoticeViewProps {
    documentType: "privacy" | "terms";
    document: LegalNoticeDocument;
    institution?: { name?: string | null; school_id?: number | null };
    scope: string;
    multiSchoolAmbiguous?: boolean;
    invalidSchool?: boolean;
    otherNoticeUrl: string;
    otherNoticeLabel: string;
}

export function LegalNoticeView({
    documentType,
    document,
    institution,
    multiSchoolAmbiguous = false,
    invalidSchool = false,
    otherNoticeUrl,
    otherNoticeLabel,
}: LegalNoticeViewProps) {
    const branding = useBranding();

    const defaultHeading = documentType === "privacy" ? "Privacy Notice" : "Terms of Service";
    const heading = document.title?.trim() !== "" ? document.title.trim() : defaultHeading;
    const displayInstitution =
        institution?.name && institution.name.trim() !== ""
            ? institution.name.trim()
            : invalidSchool
              ? null
              : branding.organizationName && branding.organizationName !== "Portal"
                ? branding.organizationName
                : null;

    const safeExternalUrl = document.mode === "external_url" ? sanitizeLegalUrl(document.external_url) : null;
    const safeOtherUrl = sanitizeLegalUrl(otherNoticeUrl, { allowRelative: true }) ?? (documentType === "privacy" ? "/terms-of-service" : "/privacy-policy");

    const safeContactEmail = document.contact_email?.trim() ? document.contact_email.trim() : null;
    const safeContactMailto = safeContactEmail ? sanitizeLegalUrl(`mailto:${safeContactEmail}`, { allowMailto: true }) : null;

    const hasContact =
        document.mode !== "unconfigured" &&
        (Boolean(document.contact_name?.trim()) ||
            Boolean(safeContactMailto) ||
            Boolean(document.contact_phone?.trim()) ||
            Boolean(document.contact_address?.trim()));

    return (
        <>
            <Head title={displayInstitution ? `${heading} — ${displayInstitution}` : heading} />
            <div className="bg-background min-h-screen">
                <div className="mx-auto max-w-4xl px-4 py-12">
                    <div className="space-y-8">
                        <header className="space-y-3 text-center">
                            <h1 className="text-foreground text-3xl font-bold tracking-tight sm:text-4xl">{heading}</h1>
                            {displayInstitution && <p className="text-muted-foreground text-base">{displayInstitution}</p>}
                            {document.mode !== "unconfigured" && (
                                <div className="flex flex-wrap items-center justify-center gap-2 pt-1">
                                    {document.version && document.version !== "unconfigured" && (
                                        <Badge variant="outline">Version {document.version}</Badge>
                                    )}
                                    {document.effective_date && <Badge variant="secondary">Effective: {document.effective_date}</Badge>}
                                    {document.last_updated && <Badge variant="outline">Last Updated: {document.last_updated}</Badge>}
                                </div>
                            )}
                        </header>

                        {document.template_key && document.mode !== "unconfigured" && (
                            <Alert className="border-amber-500/40 bg-amber-500/10">
                                <AlertTriangle className="h-4 w-4 text-amber-600 dark:text-amber-400" />
                                <AlertTitle>Operator Example Template Notice</AlertTitle>
                                <AlertDescription>
                                    This statement was initialized from an opt-in example template ({document.template_key}). Legal sufficiency,
                                    accuracy, and regulatory compliance remain the institution operator&apos;s responsibility.
                                </AlertDescription>
                            </Alert>
                        )}

                        {document.mode === "unconfigured" && (
                            <Alert className="border-border bg-muted/40">
                                <ShieldAlert className="text-muted-foreground h-4 w-4" />
                                <AlertTitle>No Reviewed Notice Published Yet</AlertTitle>
                                <AlertDescription className="space-y-2">
                                    <p>
                                        {invalidSchool
                                            ? "The requested institution could not be found or is not currently active."
                                            : displayInstitution
                                              ? `${displayInstitution} has not yet published a reviewed ${defaultHeading.toLowerCase()} for this deployment.`
                                              : `The operator of this installation has not yet published a reviewed ${defaultHeading.toLowerCase()}.`}
                                    </p>
                                    {multiSchoolAmbiguous && !invalidSchool && (
                                        <p>
                                            If you are looking for a specific campus or school&apos;s legal statement, please use the direct link
                                            provided by that school office.
                                        </p>
                                    )}
                                    <p className="text-muted-foreground text-xs">
                                        Legal sufficiency of published notices and consent wording remains the operator&apos;s responsibility.
                                        Administrators can publish their own text or link under System Management &rarr; Legal Notices.
                                    </p>
                                </AlertDescription>
                            </Alert>
                        )}

                        {document.mode === "external_url" && (
                            <div className="bg-card space-y-5 rounded-xl border p-6 shadow-xs">
                                {document.summary && <SafeLegalMarkdown content={document.summary} />}
                                {safeExternalUrl ? (
                                    <div className="space-y-3">
                                        <p className="text-muted-foreground text-sm">
                                            The official {defaultHeading.toLowerCase()} is maintained externally by the institution.
                                        </p>
                                        <Button
                                            render={<a href={safeExternalUrl} target="_blank" rel="noopener noreferrer" />}
                                            nativeButton={false}
                                            className="gap-2"
                                        >
                                            Open {heading}
                                            <ExternalLink className="h-4 w-4" />
                                        </Button>
                                    </div>
                                ) : (
                                    <Alert variant="destructive">
                                        <Info className="h-4 w-4" />
                                        <AlertTitle>Unavailable External Link</AlertTitle>
                                        <AlertDescription>
                                            The configured external notice link is unavailable or invalid. Please contact the institution
                                            administrator.
                                        </AlertDescription>
                                    </Alert>
                                )}
                            </div>
                        )}

                        {document.mode === "custom" && document.body && (
                            <article className="bg-card rounded-xl border p-6 shadow-xs sm:p-8">
                                <SafeLegalMarkdown content={document.body} />
                            </article>
                        )}

                        {hasContact && (
                            <section className="bg-muted/35 space-y-3 rounded-xl border p-5">
                                <h2 className="text-foreground text-base font-semibold">Contact Information</h2>
                                <div className="text-muted-foreground space-y-1.5 text-sm">
                                    {document.contact_name && (
                                        <p className="text-foreground font-medium">{document.contact_name}</p>
                                    )}
                                    {document.contact_address && (
                                        <p className="flex items-start gap-2 whitespace-pre-line">
                                            <MapPin className="mt-0.5 h-4 w-4 shrink-0" />
                                            <span>{document.contact_address}</span>
                                        </p>
                                    )}
                                    {safeContactEmail && safeContactMailto && (
                                        <p className="flex items-center gap-2">
                                            <Mail className="h-4 w-4 shrink-0" />
                                            <a
                                                href={safeContactMailto}
                                                className="text-primary underline underline-offset-4 hover:opacity-80"
                                            >
                                                {safeContactEmail}
                                            </a>
                                        </p>
                                    )}
                                    {document.contact_phone && (
                                        <p className="flex items-center gap-2">
                                            <Phone className="h-4 w-4 shrink-0" />
                                            <span>{document.contact_phone}</span>
                                        </p>
                                    )}
                                </div>
                            </section>
                        )}

                        {document.regulator_info && document.mode !== "unconfigured" && (
                            <section className="bg-muted/35 space-y-2 rounded-xl border p-5">
                                <h2 className="text-foreground text-base font-semibold">Supervisory Authority / Regulatory Information</h2>
                                <p className="text-muted-foreground text-sm whitespace-pre-line">{document.regulator_info}</p>
                            </section>
                        )}

                        <footer className="flex flex-wrap items-center justify-center gap-3 pt-4">
                            <Button variant="outline" render={<Link href="/login" />} nativeButton={false}>
                                Back to Login
                            </Button>
                            <Button render={<Link href={safeOtherUrl} />} nativeButton={false}>
                                {otherNoticeLabel}
                            </Button>
                        </footer>
                    </div>
                </div>
            </div>
        </>
    );
}
