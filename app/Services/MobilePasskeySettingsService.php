<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GeneralSetting;
use Illuminate\Http\Request;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Throwable;

final class MobilePasskeySettingsService
{
    public const string CONFIG_KEY = 'mobile_passkeys';

    public const string OFFICIAL_DEFAULT_PACKAGE = 'com.koamishin.koakademy';

    /**
     * Public SHA-256 signing certificate fingerprint of the official KoAkademy Mobile release keystore.
     */
    public const string OFFICIAL_DEFAULT_SHA256 = '5A:55:5B:44:80:07:3A:4E:68:89:03:8D:D5:FC:85:98:1A:27:0D:E1:6A:C4:46:C0:4F:12:FA:BB:96:F8:3B:84';

    /**
     * Normalize an Android certificate SHA-256 fingerprint into strict uppercase colon-separated form
     * (`AA:BB:...:FF`), as required by Android Digital Asset Links (`/.well-known/assetlinks.json`).
     */
    public static function normalizeSha256(string $raw): ?string
    {
        $trimmed = mb_trim($raw);
        if ($trimmed === '') {
            return null;
        }

        // Reject any unexpected non-hex / non-separator characters instead of silently stripping garbage.
        if (preg_match('/^[0-9a-fA-F:\-\s]+$/', $trimmed) !== 1) {
            return null;
        }

        $hex = preg_replace('/[^0-9a-fA-F]/', '', $trimmed) ?? '';
        if (mb_strlen($hex) !== 64) {
            return null;
        }

        return implode(':', mb_str_split(mb_strtoupper($hex), 2));
    }

    /**
     * Split a comma/newline/whitespace-delimited list (or array) of SHA-256 fingerprints into
     * deduplicated, normalized uppercase colon-separated fingerprints.
     *
     * @param  string|array<int, mixed>|null  $raw
     * @return list<string>
     */
    public static function parseSha256List(string|array|null $raw): array
    {
        if ($raw === null) {
            return [];
        }

        $items = is_array($raw)
            ? $raw
            : (preg_split('/[\r\n,;]+/', $raw) ?: []);

        $normalized = [];
        foreach ($items as $item) {
            if (is_string($item) === false) {
                continue;
            }
            $fp = self::normalizeSha256($item);
            if ($fp !== null) {
                $normalized[] = $fp;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Convert a SHA-256 certificate fingerprint into the WebAuthn Android origin format
     * (`android:apk-key-hash:<unpadded-base64url>`).
     */
    public static function sha256ToAndroidOrigin(string $sha256): ?string
    {
        $normalized = self::normalizeSha256($sha256);
        if ($normalized === null) {
            return null;
        }

        $hex = str_replace(':', '', $normalized);
        $binary = hex2bin($hex);
        if ($binary === false) {
            return null;
        }

        return 'android:apk-key-hash:'.Base64UrlSafe::encodeUnpadded($binary);
    }

    public static function isValidPackageName(string $package): bool
    {
        return preg_match('/^[a-zA-Z][a-zA-Z0-9_]*(\.[a-zA-Z0-9_]+)+$/', mb_trim($package)) === 1;
    }

    /**
     * Read the persisted mobile passkey settings from `general_settings.more_configs['mobile_passkeys']`.
     *
     * @return array{
     *     mode: 'auto'|'enabled'|'disabled',
     *     include_official_app: bool,
     *     official_extra_sha256: list<string>,
     *     white_label_apps: list<array{
     *         label: string,
     *         package_name: string,
     *         sha256_fingerprints: list<string>,
     *         enabled: bool
     *     }>
     * }
     */
    public function getStoredConfig(): array
    {
        $saved = null;
        try {
            $settings = GeneralSetting::query()->first();
            $more = is_array($settings?->more_configs) ? $settings->more_configs : [];
            $saved = is_array($more[self::CONFIG_KEY] ?? null) ? $more[self::CONFIG_KEY] : null;
        } catch (Throwable) {
            // Safe fallback before migrations or in non-database unit tests.
        }

        return $this->sanitizeStoredConfig($saved ?? []);
    }

    /**
     * Persist updated mobile passkey settings into `general_settings.more_configs['mobile_passkeys']`.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{
     *     mode: 'auto'|'enabled'|'disabled',
     *     include_official_app: bool,
     *     official_extra_sha256: list<string>,
     *     white_label_apps: list<array{
     *         label: string,
     *         package_name: string,
     *         sha256_fingerprints: list<string>,
     *         enabled: bool
     *     }>
     * }
     */
    public function updateConfig(array $attributes): array
    {
        $sanitized = $this->sanitizeStoredConfig($attributes);

        $settings = GeneralSetting::firstOrCreateGlobal();
        $moreConfigs = is_array($settings->more_configs) ? $settings->more_configs : [];
        $moreConfigs[self::CONFIG_KEY] = $sanitized;

        $settings->update([
            'more_configs' => $moreConfigs,
        ]);

        GeneralSetting::clearCache();

        return $this->getStoredConfig();
    }

    /**
     * Resolve all active Android apps (official + env white-label + DB white-label), merging
     * fingerprints whenever multiple sources configure the same package name.
     *
     * @return list<array{
     *     label: string,
     *     package_name: string,
     *     sha256_fingerprints: list<string>,
     *     source: string
     * }>
     */
    public function resolvedAndroidApps(): array
    {
        $stored = $this->getStoredConfig();
        $byPackage = [];

        $mergeApp = static function (string $label, string $package, array $fingerprints, string $source) use (&$byPackage): void {
            $cleanPkg = mb_trim($package);
            $cleanFps = self::parseSha256List($fingerprints);
            if ($cleanPkg === '' || self::isValidPackageName($cleanPkg) === false || $cleanFps === []) {
                return;
            }

            if (isset($byPackage[$cleanPkg])) {
                $byPackage[$cleanPkg]['sha256_fingerprints'] = array_values(array_unique(array_merge(
                    $byPackage[$cleanPkg]['sha256_fingerprints'],
                    $cleanFps,
                )));

                return;
            }

            $byPackage[$cleanPkg] = [
                'label' => $label !== '' ? $label : $cleanPkg,
                'package_name' => $cleanPkg,
                'sha256_fingerprints' => $cleanFps,
                'source' => $source,
            ];
        };

        // 1. Official KoAkademy Mobile app (env/default + optional extra fingerprints such as Play App Signing)
        if ($stored['include_official_app']) {
            $officialPackage = (string) config('mobile.android.official_package', self::OFFICIAL_DEFAULT_PACKAGE);
            $officialFingerprints = array_merge(
                self::parseSha256List((string) config('mobile.android.official_sha256', '')),
                $stored['official_extra_sha256'],
            );
            $mergeApp('KoAkademy Mobile (Official)', $officialPackage, $officialFingerprints, 'official');
        }

        // 2. Environment-configured white-label app
        $envWhiteLabelPackage = (string) config('mobile.android.white_label_package', '');
        $envWhiteLabelFingerprints = self::parseSha256List((string) config('mobile.android.white_label_sha256', ''));
        $mergeApp('White-Label App (.env)', $envWhiteLabelPackage, $envWhiteLabelFingerprints, 'env_white_label');

        // 3. Admin-configured white-label apps persisted in database
        foreach ($stored['white_label_apps'] as $app) {
            if ($app['enabled'] === false) {
                continue;
            }
            $mergeApp($app['label'], $app['package_name'], $app['sha256_fingerprints'], 'white_label');
        }

        return array_values($byPackage);
    }

    /**
     * Build the Digital Asset Links manifest statements served at `/.well-known/assetlinks.json`.
     *
     * @return list<array{
     *     relation: list<string>,
     *     target: array{
     *         namespace: string,
     *         package_name: string,
     *         sha256_cert_fingerprints: list<string>
     *     }
     * }>
     */
    public function assetLinksStatements(): array
    {
        return array_map(
            static fn (array $app): array => [
                'relation' => [
                    'delegate_permission/common.handle_all_urls',
                    'delegate_permission/common.get_login_creds',
                ],
                'target' => [
                    'namespace' => 'android_app',
                    'package_name' => $app['package_name'],
                    'sha256_cert_fingerprints' => $app['sha256_fingerprints'],
                ],
            ],
            $this->resolvedAndroidApps(),
        );
    }

    /**
     * Derive all trusted WebAuthn `android:apk-key-hash:<base64url>` origins.
     *
     * @return list<string>
     */
    public function androidPasskeyOrigins(): array
    {
        $stored = $this->getStoredConfig();
        $fingerprints = [];

        foreach ($this->resolvedAndroidApps() as $app) {
            foreach ($app['sha256_fingerprints'] as $fp) {
                $fingerprints[] = $fp;
            }
        }

        // Preserve compatibility when a deployment or test only sets raw SHA-256 config without package names.
        if ($stored['include_official_app']) {
            foreach (self::parseSha256List((string) config('mobile.android.official_sha256', '')) as $fp) {
                $fingerprints[] = $fp;
            }
        }
        foreach (self::parseSha256List((string) config('mobile.android.white_label_sha256', '')) as $fp) {
            $fingerprints[] = $fp;
        }

        $origins = [];
        foreach (array_values(array_unique($fingerprints)) as $fp) {
            $origin = self::sha256ToAndroidOrigin($fp);
            if ($origin !== null) {
                $origins[] = $origin;
            }
        }

        return array_values(array_unique($origins));
    }

    /**
     * Whether mobile native passkeys should be advertised by this campus server.
     */
    public function isMobilePasskeysEnabled(): bool
    {
        $explicit = config('mobile.passkeys_enabled');
        if (is_bool($explicit)) {
            return $explicit;
        }

        $mode = $this->getStoredConfig()['mode'];
        if ($mode === 'disabled') {
            return false;
        }
        if ($mode === 'enabled') {
            return true;
        }

        return $this->androidPasskeyOrigins() !== [];
    }

    /**
     * Check whether a specific Android app (package + signing certificate SHA-256) is currently
     * authorized in this server's Digital Asset Links & WebAuthn origin list.
     * Returns null when the caller did not supply a valid package/fingerprint pair.
     */
    public function isAndroidAppTrusted(?string $packageName, ?string $sha256): ?bool
    {
        if (is_string($packageName) === false || is_string($sha256) === false) {
            return null;
        }

        $cleanPkg = mb_trim($packageName);
        $normalizedSha = self::normalizeSha256($sha256);

        if ($cleanPkg === '' || self::isValidPackageName($cleanPkg) === false || $normalizedSha === null) {
            return null;
        }

        foreach ($this->resolvedAndroidApps() as $app) {
            if (
                $app['package_name'] === $cleanPkg
                && in_array($normalizedSha, $app['sha256_fingerprints'], true)
            ) {
                return true;
            }
        }

        return false;
    }

    public function relyingPartyId(?Request $request = null): string
    {
        $appUrl = config('app.url');
        if (is_string($appUrl) && $appUrl !== '') {
            $host = parse_url($appUrl, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                return $host;
            }
        }

        return $request?->getHost() ?: 'localhost';
    }

    /**
     * Build the full System Management payload + live readiness diagnostics for the Admin UI.
     *
     * @return array<string, mixed>
     */
    public function adminPayload(?Request $request = null): array
    {
        $stored = $this->getStoredConfig();
        $appUrl = (string) config('app.url', '');
        $rpId = $this->relyingPartyId($request);
        $scheme = mb_strtolower((string) parse_url($appUrl, PHP_URL_SCHEME));
        $isHttps = $scheme === 'https';
        $isLocalHost = in_array(mb_strtolower($rpId), ['localhost', '127.0.0.1', '::1', '10.0.2.2'], true);
        $envPasskeysEnabled = config('mobile.passkeys_enabled');
        $isEnabled = $this->isMobilePasskeysEnabled();
        $origins = $this->androidPasskeyOrigins();
        $statements = $this->assetLinksStatements();

        $warnings = [];
        if ($isHttps === false) {
            $warnings[] = 'APP_URL is not using HTTPS. Android Credential Manager strictly requires an HTTPS domain with a valid TLS certificate to verify /.well-known/assetlinks.json.';
        }
        if ($isLocalHost) {
            $warnings[] = "Relying Party ID is currently \"{$rpId}\". Set APP_URL to your public campus HTTPS domain before testing passkeys on Android devices.";
        }
        if ($isEnabled && $statements === []) {
            $warnings[] = 'Mobile passkeys are enabled, but no Android package + SHA-256 fingerprint is configured. Add the official app or a white-label app below so /.well-known/assetlinks.json is populated.';
        }
        if (is_bool($envPasskeysEnabled)) {
            $warnings[] = sprintf(
                'Environment variable MOBILE_PASSKEYS_ENABLED=%s currently overrides the mode selector below.',
                $envPasskeysEnabled ? 'true' : 'false',
            );
        }

        return [
            'mode' => $stored['mode'],
            'include_official_app' => $stored['include_official_app'],
            'official_extra_sha256' => $stored['official_extra_sha256'],
            'white_label_apps' => $stored['white_label_apps'],
            'env_official_package' => (string) config('mobile.android.official_package', self::OFFICIAL_DEFAULT_PACKAGE),
            'env_official_sha256' => self::parseSha256List((string) config('mobile.android.official_sha256', '')),
            'env_white_label_package' => mb_trim((string) config('mobile.android.white_label_package', '')),
            'env_white_label_sha256' => self::parseSha256List((string) config('mobile.android.white_label_sha256', '')),
            'env_passkeys_enabled' => is_bool($envPasskeysEnabled) ? $envPasskeysEnabled : null,
            'diagnostics' => [
                'is_enabled' => $isEnabled,
                'relying_party_id' => $rpId,
                'app_url' => $appUrl,
                'is_https' => $isHttps,
                'assetlinks_url' => url('/.well-known/assetlinks.json'),
                'android_origins' => $origins,
                'assetlinks_preview' => $statements,
                'warnings' => $warnings,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{
     *     mode: 'auto'|'enabled'|'disabled',
     *     include_official_app: bool,
     *     official_extra_sha256: list<string>,
     *     white_label_apps: list<array{
     *         label: string,
     *         package_name: string,
     *         sha256_fingerprints: list<string>,
     *         enabled: bool
     *     }>
     * }
     */
    private function sanitizeStoredConfig(array $raw): array
    {
        $rawMode = is_string($raw['mode'] ?? null) ? mb_strtolower(mb_trim($raw['mode'])) : 'auto';
        $mode = in_array($rawMode, ['auto', 'enabled', 'disabled'], true) ? $rawMode : 'auto';

        $includeOfficial = array_key_exists('include_official_app', $raw)
            ? (bool) $raw['include_official_app']
            : true;

        $officialExtra = self::parseSha256List(
            is_array($raw['official_extra_sha256'] ?? null) || is_string($raw['official_extra_sha256'] ?? null)
                ? $raw['official_extra_sha256']
                : [],
        );

        $whiteLabelApps = [];
        $rawApps = is_array($raw['white_label_apps'] ?? null) ? $raw['white_label_apps'] : [];
        foreach (array_slice($rawApps, 0, 25) as $entry) {
            if (is_array($entry) === false) {
                continue;
            }
            $packageName = is_string($entry['package_name'] ?? null) ? mb_trim($entry['package_name']) : '';
            $fingerprints = self::parseSha256List(
                is_array($entry['sha256_fingerprints'] ?? null) || is_string($entry['sha256_fingerprints'] ?? null)
                    ? $entry['sha256_fingerprints']
                    : [],
            );
            if ($packageName === '' || self::isValidPackageName($packageName) === false || $fingerprints === []) {
                continue;
            }

            $label = is_string($entry['label'] ?? null) ? mb_trim($entry['label']) : '';

            $whiteLabelApps[] = [
                'label' => $label !== '' ? mb_substr($label, 0, 120) : $packageName,
                'package_name' => $packageName,
                'sha256_fingerprints' => array_slice($fingerprints, 0, 10),
                'enabled' => array_key_exists('enabled', $entry) ? (bool) $entry['enabled'] : true,
            ];
        }

        return [
            'mode' => $mode,
            'include_official_app' => $includeOfficial,
            'official_extra_sha256' => array_slice($officialExtra, 0, 10),
            'white_label_apps' => $whiteLabelApps,
        ];
    }
}
