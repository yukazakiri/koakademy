<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\LegalNoticeSettingsService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class LegalNoticeController extends Controller
{
    public function privacy(Request $request, LegalNoticeSettingsService $legalNotices): Response
    {
        $resolved = $legalNotices->resolveForPublicRequest($request);

        return Inertia::render('privacy-policy', [
            'documentType' => 'privacy',
            'legalNotice' => $resolved,
            'document' => $resolved['privacy'],
            'institution' => [
                'name' => $resolved['institution_name'],
                'school_id' => $resolved['school_id'],
            ],
            'scope' => $resolved['scope'],
            'multiSchoolAmbiguous' => $resolved['multi_school_ambiguous'],
            'invalidSchool' => $resolved['invalid_school'],
            'otherNoticeUrl' => $resolved['terms_page_url'],
            'otherNoticeLabel' => 'Terms of Service',
        ]);
    }

    public function terms(Request $request, LegalNoticeSettingsService $legalNotices): Response
    {
        $resolved = $legalNotices->resolveForPublicRequest($request);

        return Inertia::render('terms-of-service', [
            'documentType' => 'terms',
            'legalNotice' => $resolved,
            'document' => $resolved['terms'],
            'institution' => [
                'name' => $resolved['institution_name'],
                'school_id' => $resolved['school_id'],
            ],
            'scope' => $resolved['scope'],
            'multiSchoolAmbiguous' => $resolved['multi_school_ambiguous'],
            'invalidSchool' => $resolved['invalid_school'],
            'otherNoticeUrl' => $resolved['privacy_page_url'],
            'otherNoticeLabel' => 'Privacy Policy',
        ]);
    }
}
