<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\MobilePasskeySettingsService;
use Illuminate\Http\JsonResponse;

final class AssetLinksController extends Controller
{
    public function __invoke(MobilePasskeySettingsService $mobilePasskeys): JsonResponse
    {
        return response()->json(
            $mobilePasskeys->assetLinksStatements(),
            200,
            [
                'Content-Type' => 'application/json',
                'Cache-Control' => 'public, max-age=300',
            ],
            JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT,
        );
    }
}
