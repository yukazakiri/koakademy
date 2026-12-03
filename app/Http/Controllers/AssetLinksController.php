<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

final class AssetLinksController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $statements = array_values(array_filter([
            $this->buildStatement(
                (string) config('mobile.android.official_package', ''),
                (string) config('mobile.android.official_sha256', ''),
            ),
            $this->buildStatement(
                (string) config('mobile.android.white_label_package', ''),
                (string) config('mobile.android.white_label_sha256', ''),
            ),
        ]));

        return response()->json(
            $statements,
            200,
            [
                'Content-Type' => 'application/json',
                'Cache-Control' => 'public, max-age=3600',
            ],
            JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildStatement(string $package, string $rawFingerprints): ?array
    {
        $cleanPackage = mb_trim($package);
        $fingerprints = array_values(array_unique(array_filter(
            array_map(
                static fn (string $fp): string => mb_strtoupper(mb_trim($fp)),
                explode(',', $rawFingerprints),
            ),
            static fn (string $fp): bool => $fp !== '',
        )));

        if ($cleanPackage === '' || $fingerprints === []) {
            return null;
        }

        return [
            'relation' => [
                'delegate_permission/common.handle_all_urls',
                'delegate_permission/common.get_login_creds',
            ],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => $cleanPackage,
                'sha256_cert_fingerprints' => $fingerprints,
            ],
        ];
    }
}
