import { LegalNoticeView } from "@/components/legal/legal-notice-view";
import type { LegalNoticeDocument } from "@/types/legal-notices";

interface TermsOfServiceProps {
    document: LegalNoticeDocument;
    institution?: { name?: string | null; school_id?: number | null };
    scope: string;
    multiSchoolAmbiguous?: boolean;
    invalidSchool?: boolean;
    otherNoticeUrl?: string;
    otherNoticeLabel?: string;
}

export default function TermsOfService({
    document,
    institution,
    scope,
    multiSchoolAmbiguous = false,
    invalidSchool = false,
    otherNoticeUrl = "/privacy-policy",
    otherNoticeLabel = "Privacy Policy",
}: TermsOfServiceProps) {
    return (
        <LegalNoticeView
            documentType="terms"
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
