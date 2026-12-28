<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\Middleware\UseConfiguredAdminPasskeyOrigin;
use App\Services\MobilePasskeySettingsService;
use Illuminate\Http\Request;

trait ConfiguresPasskeysForRequest
{
    /**
     * Derive WebAuthn `android:apk-key-hash:<base64url>` origins from configured Android
     * signing certificate SHA-256 fingerprints so web-registered passkeys verify inside the Android app.
     *
     * @return list<string>
     */
    public static function mobileAndroidPasskeyOrigins(): array
    {
        return app(MobilePasskeySettingsService::class)->androidPasskeyOrigins();
    }

    /**
     * Whether mobile native passkeys should be advertised by this campus server.
     */
    public static function isMobilePasskeysEnabled(): bool
    {
        return app(MobilePasskeySettingsService::class)->isMobilePasskeysEnabled();
    }

    private function configurePasskeysForRequest(Request $request, bool $includeMobileOrigins = false): void
    {
        if ($request->attributes->get(UseConfiguredAdminPasskeyOrigin::REQUEST_ATTRIBUTE) === true) {
            return;
        }

        $appOrigin = $this->configuredAppOrigin();
        $appHost = $this->configuredAppHost();

        $allowedOrigins = [
            $request->getSchemeAndHttpHost(),
            $appOrigin,
        ];

        if ($includeMobileOrigins) {
            $allowedOrigins = array_merge($allowedOrigins, self::mobileAndroidPasskeyOrigins());
        }

        config([
            'passkeys.relying_party_id' => $appHost ?? $request->getHost(),
            'passkeys.allowed_origins' => array_values(array_unique(array_filter($allowedOrigins))),
        ]);
    }

    private function configuredAppOrigin(): ?string
    {
        $appUrl = config('app.url');

        if (! is_string($appUrl) || $appUrl === '') {
            return null;
        }

        $scheme = parse_url($appUrl, PHP_URL_SCHEME);
        $host = parse_url($appUrl, PHP_URL_HOST);
        $port = parse_url($appUrl, PHP_URL_PORT);

        if (! is_string($scheme) || ! is_string($host)) {
            return null;
        }

        return $scheme.'://'.$host.($port ? ':'.$port : '');
    }

    private function configuredAppHost(): ?string
    {
        $appUrl = config('app.url');

        if (! is_string($appUrl) || $appUrl === '') {
            return null;
        }

        $host = parse_url($appUrl, PHP_URL_HOST);

        return is_string($host) ? $host : null;
    }
}
