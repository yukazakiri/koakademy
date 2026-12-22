import { LegalNoticeView } from "@/components/legal/legal-notice-view";
import type { LegalNoticeDocument } from "@/types/legal-notices";

interface PrivacyPolicyProps {
    document: LegalNoticeDocument;
    institution?: { name?: string | null; school_id?: number | null };
    scope: string;
    multiSchoolAmbiguous?: boolean;
    invalidSchool?: boolean;
    otherNoticeUrl?: string;
    otherNoticeLabel?: string;
}

export default function PrivacyPolicy({
    document,
    institution,
    scope,
    multiSchoolAmbiguous = false,
    invalidSchool = false,
    otherNoticeUrl = "/terms-of-service",
    otherNoticeLabel = "Terms of Service",
}: PrivacyPolicyProps) {
    return (
        <LegalNoticeView
            documentType="privacy"
            document={document}
            institution={institution}
            scope={scope}
            multiSchoolAmbiguous={multiSchoolAmbiguous}
            invalidSchool={invalidSchool}
            otherNoticeUrl={otherNoticeUrl}
            otherNoticeLabel={otherNoticeLabel}
        />
    );
}
