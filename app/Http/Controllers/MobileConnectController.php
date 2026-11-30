<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\GeneralSetting;
use App\Services\SchoolBrandingService;
use App\Settings\SiteSettings;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

final class MobileConnectController extends Controller
{
    public function __invoke(
        Request $request,
        SiteSettings $siteSettings,
        SchoolBrandingService $brandingService,
    ): View {
        $schemeAndHost = mb_rtrim($request->getSchemeAndHttpHost(), '/');
        $serverUrl = $schemeAndHost !== ''
            ? $schemeAndHost
            : mb_rtrim((string) config('app.url'), '/');

        $deepLink = 'koakademy://connect?server='.rawurlencode($serverUrl);

        $qrResult = new Builder(
            writer: new PngWriter(),
            writerOptions: [],
            validateResult: false,
            data: $deepLink,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: 360,
            margin: 12,
            roundBlockSizeMode: RoundBlockSizeMode::Margin,
        )->build();

        $branding = $brandingService->resolve();
        $general = GeneralSetting::query()->first();

        $schoolName = is_string($siteSettings->portal_name) && mb_trim($siteSettings->portal_name) !== ''
            ? mb_trim($siteSettings->portal_name)
            : $branding['name'];

        $rawColor = is_string($siteSettings->theme_color) && mb_trim($siteSettings->theme_color) !== ''
            ? mb_trim($siteSettings->theme_color)
            : (is_string($general?->theme_color) && mb_trim($general->theme_color) !== ''
                ? mb_trim($general->theme_color)
                : $siteSettings->getThemeColor());

        $primaryColor = preg_match('/^#[0-9A-Fa-f]{3,8}$/', $rawColor) === 1
            ? $rawColor
            : '#0f172a';

        $logoUrl = $branding['logo'];
        if (str_starts_with($logoUrl, '/')) {
            $logoUrl = url($logoUrl);
        }

        return view('mobile-connect', [
            'schoolName' => $schoolName,
            'logoUrl' => $logoUrl,
            'primaryColor' => $primaryColor,
            'serverUrl' => $serverUrl,
            'deepLink' => $deepLink,
            'qrDataUri' => 'data:image/png;base64,'.base64_encode($qrResult->getString()),
        ]);
    }
}
