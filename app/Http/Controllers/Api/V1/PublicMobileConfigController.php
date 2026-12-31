<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\GeneralSetting;
use App\Modules\ModuleAccessService;
use App\Services\SocialiteProviderService;
use App\Services\StudentFinanceAccessService;
use App\Settings\SiteSettings;
use App\Support\ConfiguresPasskeysForRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

final class PublicMobileConfigController extends Controller
{
    public function __invoke(
        SiteSettings $siteSettings,
        ModuleAccessService $modules,
        SocialiteProviderService $socialiteProviders,
        StudentFinanceAccessService $studentFinanceAccess,
    ): JsonResponse {
        $general = GeneralSetting::query()->first();

        $siteNameCandidate = $this->firstNonEmptyString(
            $siteSettings->portal_name,
            $siteSettings->app_name,
            $siteSettings->name,
        );
        $generalNameCandidate = $this->firstNonEmptyString(
            $general?->school_portal_title,
            $general?->site_name,
        );
        $isStockSiteName = $siteNameCandidate !== null
            && in_array(mb_strtolower($siteNameCandidate), ['koakademy', 'portal'], true);
        $name = ($isStockSiteName && $generalNameCandidate !== null)
            ? $generalNameCandidate
            : ($siteNameCandidate ?? $generalNameCandidate ?? $siteSettings->getAppName());

        $rawLogo = $this->firstNonEmptyString(
            $siteSettings->logo,
            $general?->school_portal_logo,
        ) ?? $siteSettings->getLogo();

        $siteColorCandidate = $this->firstNonEmptyString($siteSettings->theme_color);
        $generalColorCandidate = $this->firstNonEmptyString($general?->theme_color);
        $isStockSiteColor = $siteColorCandidate !== null
            && mb_strtolower($siteColorCandidate) === '#0f172a';
        $primaryColor = ($isStockSiteColor && $generalColorCandidate !== null)
            ? $generalColorCandidate
            : ($siteColorCandidate ?? $generalColorCandidate ?? $siteSettings->getThemeColor());

        $supportEmail = $this->firstNonEmptyString(
            $siteSettings->support_email,
            $general?->support_email,
        );

        $supportPhone = $this->firstNonEmptyString(
            $siteSettings->support_phone,
            $general?->support_phone,
        );

        $currency = $this->firstNonEmptyString(
            $siteSettings->currency,
            $general?->currency,
        ) ?? $siteSettings->getCurrency();

        $capabilities = [
            'auth.sanctum',
            'auth.mfa',
            'student.schedule',
            'student.grades',
            'faculty.attendance',
            'faculty.grading',
            'admin.portal',
        ];

        if ($studentFinanceAccess->isAvailableForInstallation()) {
            $capabilities[] = 'student.finance';
        }

        if ($modules->isAvailable('Announcement')) {
            $capabilities[] = 'module.announcements';
        }

        if ((bool) config('mobile.email_otp_enabled', true)) {
            $capabilities[] = 'auth.email_otp';
        }

        if ($socialiteProviders->isEnabled('google')) {
            $capabilities[] = 'auth.social.google';
        }

        if (ConfiguresPasskeysForRequest::isMobilePasskeysEnabled()) {
            $capabilities[] = 'auth.passkeys';
        }

        if ($modules->isAvailable('LibrarySystem') && (bool) ($general?->library_module_enabled ?? false)) {
            $capabilities[] = 'module.library';
        }

        if ((bool) ($general?->enable_clearance_check ?? false)) {
            $capabilities[] = 'module.clearance';
        }

        if ((bool) ($general?->online_enrollment_enabled ?? false)) {
            $capabilities[] = 'module.enrollment';
        }

        if ((bool) ($general?->enable_qr_codes ?? true)) {
            $capabilities[] = 'module.qr';
        }

        if ((bool) config('mobile.lms_classroom_enabled', true)) {
            $capabilities[] = 'lms.classroom';
        }

        return response()->json([
            'api_version' => 1,
            'server_version' => (string) config('app.version', '1.0.0'),
            'min_mobile_version' => (string) config('mobile.min_version', '1.0.0'),
            'institution' => [
                'name' => $name,
                'short_name' => $siteSettings->getAppShortName(),
                'logo_url' => $this->resolveAbsoluteAssetUrl($rawLogo, '/logo.png'),
                'primary_color' => $primaryColor,
                'support_email' => $supportEmail,
                'support_phone' => $supportPhone,
                'currency' => $currency,
            ],
            'capabilities' => array_values($capabilities),
        ], 200, [
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    private function firstNonEmptyString(?string ...$candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && mb_trim($candidate) !== '') {
                return mb_trim($candidate);
            }
        }

        return null;
    }

    private function resolveAbsoluteAssetUrl(?string $raw, string $fallback): string
    {
        $value = $this->firstNonEmptyString($raw) ?? $fallback;

        if (filter_var($value, FILTER_VALIDATE_URL) !== false) {
            return $value;
        }

        if (str_starts_with($value, '/')) {
            return url($value);
        }

        $storageUrl = Storage::url($value);

        if (filter_var($storageUrl, FILTER_VALIDATE_URL) !== false) {
            return $storageUrl;
        }

        return url($storageUrl);
    }
}
