<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Modules\ModuleAccessService;
use App\Modules\Runtime\RuntimeExtensionStore;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves pre-built static and ESM frontend assets shipped inside a runtime-installed
 * extension's dist/ directory with strict path containment and availability checks.
 */
final class RuntimeExtensionAssetController
{
    /**
     * @var array<string, string>
     */
    private const array ALLOWED_MIME_TYPES = [
        'js' => 'application/javascript; charset=UTF-8',
        'mjs' => 'application/javascript; charset=UTF-8',
        'css' => 'text/css; charset=UTF-8',
        'map' => 'application/json; charset=UTF-8',
        'json' => 'application/json; charset=UTF-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
    ];

    public function __invoke(
        string $slug,
        string $version,
        string $asset,
        RuntimeExtensionStore $store,
        ModuleAccessService $access,
    ): BinaryFileResponse {
        abort_unless(
            (bool) config('modules-marketplace.enabled', false)
            && (bool) config('modules-marketplace.runtime_install.enabled', true),
            404,
        );

        abort_if(preg_match('/^[a-z0-9][a-z0-9-]{0,127}$/', $slug) !== 1, 404);
        abort_if(str_contains($asset, '..') || str_contains($asset, '\\') || str_contains($asset, "\0"), 404);

        $record = $store->find($slug);
        abort_if($record === null || $record->slug !== $slug || $record->activeVersion !== $version, 404);
        abort_unless($access->isAvailable($record->name), 404);

        $extension = mb_strtolower(pathinfo($asset, PATHINFO_EXTENSION));
        $mimeType = self::ALLOWED_MIME_TYPES[$extension] ?? null;
        abort_if($mimeType === null, 404);

        $distRoot = realpath($store->activePathForSlug($slug).DIRECTORY_SEPARATOR.'dist');
        abort_if($distRoot === false || ! is_dir($distRoot), 404);

        $candidate = realpath($distRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, mb_ltrim($asset, '/')));
        abort_if($candidate === false || ! is_file($candidate), 404);

        $normalizedRoot = (DIRECTORY_SEPARATOR === '\\' ? mb_strtolower($distRoot) : $distRoot).DIRECTORY_SEPARATOR;
        $normalizedCandidate = DIRECTORY_SEPARATOR === '\\' ? mb_strtolower($candidate) : $candidate;
        abort_unless(str_starts_with($normalizedCandidate, $normalizedRoot), 404);

        $headers = [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($extension === 'svg') {
            $headers['Content-Security-Policy'] = "default-src 'none'; sandbox";
        }

        return response()->file($candidate, $headers);
    }
}
