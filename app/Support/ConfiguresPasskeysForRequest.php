<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\Middleware\UseConfiguredAdminPasskeyOrigin;
use Illuminate\Http\Request;
use ParagonIE\ConstantTime\Base64UrlSafe;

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
        $rawSources = [
            (string) config('mobile.android.official_sha256', ''),
            (string) config('mobile.android.white_label_sha256', ''),
        ];

        $origins = [];
        foreach ($rawSources as $source) {
            foreach (explode(',', $source) as $entry) {
                $hex = preg_replace('/[^0-9a-fA-F]/', '', mb_trim($entry)) ?? '';
                if (mb_strlen($hex) !== 64) {
                    continue;
                }
                $binary = hex2bin($hex);
                if ($binary === false) {
                    continue;
                }
                $origins[] = 'android:apk-key-hash:'.Base64UrlSafe::encodeUnpadded($binary);
            }
        }

        return array_values(array_unique($origins));
    }

    /**
     * Whether mobile native passkeys should be advertised by this campus server.
     */
    public static function isMobilePasskeysEnabled(): bool
    {
        $explicit = config('mobile.passkeys_enabled');
        if (is_bool($explicit)) {
            return $explicit;
        }

        return self::mobileAndroidPasskeyOrigins() !== [];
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
