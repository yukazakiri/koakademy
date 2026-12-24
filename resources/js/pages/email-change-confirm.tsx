import { Link, router, usePage } from "@inertiajs/react";
import { ArrowLeft, Loader2, MailCheck, ShieldAlert, ShieldCheck } from "lucide-react";
import { useState, type FormEvent } from "react";

import { Button } from "@/components/ui/button";
import { AuthLayout, type AuthLayoutProps } from "@/layouts/auth-layout";
import { resolveBranding, type Branding } from "@/lib/branding";

interface EmailChangeConfirmProps {
    mode: "confirm" | "cancel";
    currentEmail: string;
    newEmail: string;
    actionUrl: string;
}

export default function EmailChangeConfirmPage({ mode, currentEmail, newEmail, actionUrl }: EmailChangeConfirmProps) {
    const { props } = usePage<{
        branding?: Partial<Branding> | null;
        announcements?: AuthLayoutProps["announcements"];
    }>();

    const appName = resolveBranding(props.branding).appName;
    const [submitting, setSubmitting] = useState(false);
    const isCancel = mode === "cancel";

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        if (submitting) return;
        setSubmitting(true);
        router.post(
            actionUrl,
            {},
            {
                onFinish: () => setSubmitting(false),
            },
        );
    };

    return (
        <AuthLayout
            metaTitle={isCancel ? "Cancel Email Change" : "Confirm Email Change"}
            badge={isCancel ? "Security Action" : "Email Verification"}
            icon={isCancel ? <ShieldAlert className="size-6 text-destructive" /> : <MailCheck className="size-6 text-primary" />}
            title={isCancel ? "Cancel this email change?" : "Confirm your new email"}
            description={
                isCancel
                    ? `Cancel the pending ${appName} email change from ${currentEmail} to ${newEmail}.`
                    : `Confirm below to update your ${appName} account email from ${currentEmail} to ${newEmail}.`
            }
            announcements={props.announcements}
            showBackToLogin={true}
            maxWidth="sm"
        >
            <form onSubmit={handleSubmit} className="space-y-5">
                <div className="flex items-start gap-3 rounded-xl border border-primary/20 bg-primary/5 p-3.5 text-xs text-muted-foreground">
                    <ShieldCheck className="mt-0.5 size-4 shrink-0 text-primary" />
                    <p>
                        {isCancel
                            ? "This confirmation prevents automated email scanners from acting on your cancellation link. Your current email address will stay unchanged."
                            : "This extra confirmation prevents automated email scanners from consuming your one-time verification link. After confirming, sign-in links, password resets, and verification codes will use your new address."}
                    </p>
                </div>

                <Button
                    type="submit"
                    variant={isCancel ? "destructive" : "default"}
                    className="h-11 w-full rounded-xl font-semibold shadow-sm"
                    disabled={submitting}
                >
                    {submitting ? (
                        <>
                            <Loader2 className="mr-2 size-4 animate-spin" />
                            <span>{isCancel ? "Cancelling..." : "Confirming..."}</span>
                        </>
                    ) : isCancel ? (
                        "Cancel email change request"
                    ) : (
                        `Switch email to ${newEmail}`
                    )}
                </Button>

                <div className="text-center text-xs text-muted-foreground">
                    <Link href="/login" className="inline-flex items-center gap-1 font-medium text-muted-foreground transition-colors hover:text-primary">
                        <ArrowLeft className="size-3" />
                        <span>Return to login</span>
                    </Link>
                </div>
            </form>
        </AuthLayout>
    );
}
