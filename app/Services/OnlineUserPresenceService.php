<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class OnlineUserPresenceService
{
    public const string PLATFORM_WEB = 'web';

    public const string PLATFORM_MOBILE_ANDROID = 'mobile_android';

    public const string PLATFORM_MOBILE_IOS = 'mobile_ios';

    public const string PLATFORM_DESKTOP_WINDOWS = 'desktop_windows';

    public const string PLATFORM_DESKTOP_MACOS = 'desktop_macos';

    public const string PLATFORM_DESKTOP_LINUX = 'desktop_linux';

    public const string WEB_STALE_BUILD_LABEL = 'Previous build';

    private const int ONLINE_WINDOW_MINUTES = 15;

    /**
     * @return list<int>
     */
    public function onlineUserIds(): array
    {
        $sessionIds = match (config('session.driver')) {
            'database' => $this->databaseOnlineUserIds(),
            'redis' => $this->redisOnlineUserIds(),
            default => [],
        };

        $cutoff = now()->subMinutes(self::ONLINE_WINDOW_MINUTES);
        $dbIds = [];
        try {
            if (Schema::hasColumn('users', 'last_active_at')) {
                $dbIds = DB::table('users')
                    ->where('last_active_at', '>=', $cutoff)
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();
            }
        } catch (Throwable) {
            $dbIds = [];
        }

        return array_values(array_unique(array_merge($sessionIds, $dbIds)));
    }

    public function currentWebVersion(): string
    {
        $raw = $this->normalizeVersion((string) config('app.version', ''));

        return $raw ?? '1.0.0';
    }

    public function resolveWebVersion(?Request $request = null): string
    {
        if ($request instanceof Request) {
            $clientInertiaVersion = mb_trim((string) $request->header('X-Inertia-Version', ''));
            if ($clientInertiaVersion !== '') {
                try {
                    $serverInertiaVersion = app(AppBuildVersionService::class)->inertiaVersion();
                    if (
                        is_string($serverInertiaVersion)
                        && $serverInertiaVersion !== ''
                        && ! hash_equals($serverInertiaVersion, $clientInertiaVersion)
                    ) {
                        return self::WEB_STALE_BUILD_LABEL;
                    }
                } catch (Throwable) {
                    // Fall back to current configured version if Inertia build resolution fails.
                }
            }
        }

        return $this->currentWebVersion();
    }

    public function normalizeVersion(?string $version): ?string
    {
        if ($version === null) {
            return null;
        }

        $trimmed = mb_trim($version);
        if ($trimmed === '') {
            return null;
        }

        if ($trimmed === self::WEB_STALE_BUILD_LABEL) {
            return $trimmed;
        }

        $stripped = mb_ltrim($trimmed, "vV \t\n\r\0\x0B");

        return $stripped !== '' ? mb_substr($stripped, 0, 32) : null;
    }

    public function recordFromApiRequest(int $userId, ?Request $request = null): void
    {
        if (! $request instanceof Request) {
            $this->recordActivity($userId, self::PLATFORM_WEB, $this->currentWebVersion(), 'web');

            return;
        }

        $clientHeader = mb_strtolower(mb_trim((string) $request->header('X-KoAkademy-Client', '')));
        $userAgent = (string) $request->userAgent();

        $platform = match (true) {
            in_array($clientHeader, ['macos-desktop', 'desktop-macos', 'desktop_macos', 'macos'], true)
                || (str_contains($userAgent, 'KoAkademyDesktop') && mb_stripos($userAgent, 'mac') !== false) => self::PLATFORM_DESKTOP_MACOS,
            in_array($clientHeader, ['linux-desktop', 'desktop-linux', 'desktop_linux', 'linux'], true)
                || (str_contains($userAgent, 'KoAkademyDesktop') && mb_stripos($userAgent, 'linux') !== false) => self::PLATFORM_DESKTOP_LINUX,
            in_array($clientHeader, ['windows-desktop', 'desktop-windows', 'desktop_windows', 'windows', 'desktop'], true)
                || str_contains($userAgent, 'KoAkademyDesktop') => self::PLATFORM_DESKTOP_WINDOWS,
            $clientHeader === 'ios' || str_contains($userAgent, 'KoAkademyMobile-iOS') => self::PLATFORM_MOBILE_IOS,
            $clientHeader === 'android' || $clientHeader === 'mobile' || str_contains($userAgent, 'KoAkademyMobile') => self::PLATFORM_MOBILE_ANDROID,
            default => self::PLATFORM_WEB,
        };

        $version = mb_trim((string) $request->header('X-KoAkademy-App-Version', ''));
        if ($version === '' && preg_match('/KoAkademy(?:Mobile|Desktop)(?:-[A-Za-z]+)?\/([0-9A-Za-z._-]+)/', $userAgent, $m) === 1) {
            $version = $m[1];
        }

        $variant = mb_strtolower(mb_trim((string) $request->header('X-KoAkademy-App-Variant', '')));
        if (! in_array($variant, ['official', 'whitelabel', 'web'], true)) {
            $variant = $platform === self::PLATFORM_WEB ? 'web' : 'official';
        }

        $resolvedVersion = $platform === self::PLATFORM_WEB
            ? $this->resolveWebVersion($request)
            : ($version !== '' ? $version : null);

        $this->recordActivity(
            userId: $userId,
            platform: $platform,
            appVersion: $resolvedVersion,
            appVariant: $variant,
        );
    }

    public function recordActivity(
        int $userId,
        string $platform = self::PLATFORM_WEB,
        ?string $appVersion = null,
        ?string $appVariant = null,
    ): void {
        $normalizedPlatform = $this->normalizePlatform($platform);
        $group = $this->platformGroup($normalizedPlatform);
        $isWeb = $group === 'web';
        $isMobile = $group === 'mobile';
        $isDesktop = $group === 'desktop';
        $now = now();
        $cleanVersion = $this->normalizeVersion($appVersion);
        if ($isWeb && $cleanVersion === null) {
            $cleanVersion = $this->currentWebVersion();
        }
        $cleanVariant = mb_substr(mb_trim((string) ($appVariant ?: ($isWeb ? 'web' : 'official'))), 0, 24);
        if ($cleanVariant === '') {
            $cleanVariant = $isWeb ? 'web' : 'official';
        }

        // Throttle durable writes to once per minute per user+platform, EXCEPT when app
        // version or variant changes — version changes must persist immediately so live
        // analytics never stay stuck on a previous version after an upgrade.
        $signature = sprintf('%s|%s', $cleanVersion ?? '', $cleanVariant);
        $cacheKey = sprintf('presence:touch:%d:%s', $userId, $normalizedPlatform);
        $versionOrVariantChanged = false;
        try {
            $cached = Cache::get($cacheKey);
            if ($cached === $signature) {
                return;
            }
            $versionOrVariantChanged = $cached !== null && $cached !== $signature;
            Cache::put($cacheKey, $signature, 60);
        } catch (Throwable) {
            // Fall through to DB-level throttle when cache store is unavailable.
        }

        // Keep lightweight active web/desktop version in cache so live presence immediately reflects
        // whether each online client is on the current release.
        if ($isWeb && $cleanVersion !== null) {
            try {
                Cache::put(
                    $this->webVersionCacheKey($userId),
                    $cleanVersion,
                    now()->addMinutes(self::ONLINE_WINDOW_MINUTES + 5),
                );
            } catch (Throwable) {
            }
        } elseif ($isDesktop && $cleanVersion !== null) {
            try {
                Cache::put(
                    $this->desktopVersionCacheKey($userId),
                    $cleanVersion,
                    now()->addMinutes(self::ONLINE_WINDOW_MINUTES + 5),
                );
            } catch (Throwable) {
            }
        }

        $cutoff = $now->copy()->subMinute();
        $platformCol = match ($group) {
            'mobile' => 'last_mobile_active_at',
            'desktop' => 'last_desktop_active_at',
            default => 'last_web_active_at',
        };
        $versionCol = match ($group) {
            'mobile' => 'last_app_version',
            'desktop' => 'last_desktop_version',
            default => null,
        };

        $payload = [
            'last_active_at' => $now,
            $platformCol => $now,
            'last_client_platform' => $normalizedPlatform,
        ];
        if ($versionCol !== null && $cleanVersion !== null) {
            $payload[$versionCol] = $cleanVersion;
        }

        $updated = 0;
        try {
            $updated = DB::table('users')
                ->where('id', $userId)
                ->where(function ($query) use ($platformCol, $cutoff, $versionCol, $cleanVersion, $versionOrVariantChanged): void {
                    if ($versionOrVariantChanged) {
                        $query->whereRaw('1 = 1');

                        return;
                    }

                    $query->whereNull($platformCol)
                        ->orWhere($platformCol, '<=', $cutoff);

                    if ($versionCol !== null && $cleanVersion !== null) {
                        $query->orWhereNull($versionCol)
                            ->orWhere($versionCol, '!=', $cleanVersion);
                    }
                })
                ->update($payload);
        } catch (Throwable) {
            try {
                $fallbackPayload = ['last_active_at' => $now];
                if (Schema::hasColumn('users', 'last_client_platform')) {
                    $fallbackPayload['last_client_platform'] = $normalizedPlatform;
                }
                $updated = DB::table('users')
                    ->where('id', $userId)
                    ->where(function ($query) use ($cutoff, $versionOrVariantChanged): void {
                        if ($versionOrVariantChanged) {
                            $query->whereRaw('1 = 1');

                            return;
                        }
                        $query->whereNull('last_active_at')
                            ->orWhere('last_active_at', '<=', $cutoff);
                    })
                    ->update($fallbackPayload);
            } catch (Throwable) {
                $updated = 0;
            }
        }

        if ($updated > 0 || $versionOrVariantChanged) {
            $this->recordDailyUsage(
                userId: $userId,
                platform: $normalizedPlatform,
                appVariant: $cleanVariant,
                appVersion: $cleanVersion,
                now: $now,
            );
        }

        if (config('session.driver') === 'redis') {
            $this->touchRedis($userId, $group, $now->timestamp);
        }
    }

    /**
     * Live online breakdown (15-minute sliding window) split by Web, Mobile App, and Desktop App.
     *
     * @return array{
     *   total: int,
     *   web: int,
     *   mobile: int,
     *   desktop: int,
     *   web_only: int,
     *   mobile_only: int,
     *   desktop_only: int,
     *   both: int,
     *   multi_platform: int,
     *   web_ids: list<int>,
     *   mobile_ids: list<int>,
     *   desktop_ids: list<int>,
     *   all_ids: list<int>
     * }
     */
    public function liveBreakdown(): array
    {
        $cutoff = now()->subMinutes(self::ONLINE_WINDOW_MINUTES);
        $webIds = [];
        $mobileIds = [];
        $desktopIds = [];

        if (config('session.driver') === 'redis') {
            $webIds = $this->redisOnlineUserIds('web');
            $mobileIds = $this->redisOnlineUserIds('mobile');
            $desktopIds = $this->redisOnlineUserIds('desktop');
        } elseif (config('session.driver') === 'database') {
            $webIds = $this->databaseOnlineUserIds();
        }

        try {
            if (Schema::hasColumn('users', 'last_web_active_at')) {
                $dbWeb = DB::table('users')
                    ->where('last_web_active_at', '>=', $cutoff)
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();
                $webIds = array_values(array_unique(array_merge($webIds, $dbWeb)));
            }
            if (Schema::hasColumn('users', 'last_mobile_active_at')) {
                $dbMobile = DB::table('users')
                    ->where('last_mobile_active_at', '>=', $cutoff)
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();
                $mobileIds = array_values(array_unique(array_merge($mobileIds, $dbMobile)));
            }
            if (Schema::hasColumn('users', 'last_desktop_active_at')) {
                $dbDesktop = DB::table('users')
                    ->where('last_desktop_active_at', '>=', $cutoff)
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();
                $desktopIds = array_values(array_unique(array_merge($desktopIds, $dbDesktop)));
            } elseif (Schema::hasTable('user_platform_daily')) {
                $dbDesktop = DB::table('user_platform_daily')
                    ->whereIn('platform', [self::PLATFORM_DESKTOP_WINDOWS, self::PLATFORM_DESKTOP_MACOS, self::PLATFORM_DESKTOP_LINUX])
                    ->where('last_seen_at', '>=', $cutoff)
                    ->pluck('user_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();
                $desktopIds = array_values(array_unique(array_merge($desktopIds, $dbDesktop)));
            }
        } catch (Throwable) {
            // Keep session-only fallback if columns don't exist yet.
        }

        $allIds = array_values(array_unique(array_merge($webIds, $mobileIds, $desktopIds)));
        $webLookup = array_fill_keys($webIds, true);
        $mobileLookup = array_fill_keys($mobileIds, true);
        $desktopLookup = array_fill_keys($desktopIds, true);

        $webOnlyCount = 0;
        $mobileOnlyCount = 0;
        $desktopOnlyCount = 0;
        $multiPlatformCount = 0;

        foreach ($allIds as $uid) {
            $onWeb = isset($webLookup[$uid]);
            $onMobile = isset($mobileLookup[$uid]);
            $onDesktop = isset($desktopLookup[$uid]);
            $activePlatforms = ($onWeb ? 1 : 0) + ($onMobile ? 1 : 0) + ($onDesktop ? 1 : 0);

            if ($activePlatforms >= 2) {
                $multiPlatformCount++;
            } elseif ($onWeb) {
                $webOnlyCount++;
            } elseif ($onMobile) {
                $mobileOnlyCount++;
            } elseif ($onDesktop) {
                $desktopOnlyCount++;
            }
        }

        return [
            'total' => count($allIds),
            'web' => count($webIds),
            'mobile' => count($mobileIds),
            'desktop' => count($desktopIds),
            'web_only' => $webOnlyCount,
            'mobile_only' => $mobileOnlyCount,
            'desktop_only' => $desktopOnlyCount,
            'both' => $multiPlatformCount,
            'multi_platform' => $multiPlatformCount,
            'web_ids' => $webIds,
            'mobile_ids' => $mobileIds,
            'desktop_ids' => $desktopIds,
            'all_ids' => $allIds,
        ];
    }

    /**
     * Rich real-time presence snapshot for currently online users (15-minute sliding window),
     * reporting each online user's current active Mobile, Desktop, and/or Web version (never stale
     * historical versions) plus the sorted roster of online users.
     *
     * @return array{
     *   window_minutes: int,
     *   online_total: int,
     *   online_web: int,
     *   online_mobile: int,
     *   online_desktop: int,
     *   online_web_only: int,
     *   online_mobile_only: int,
     *   online_desktop_only: int,
     *   online_both: int,
     *   online_students: int,
     *   online_faculty: int,
     *   online_admins: int,
     *   web_current_version: string,
     *   latest_mobile_version: string,
     *   latest_desktop_version: string,
     *   online_app_versions: list<array{version: string, users: int, share_percent: int, is_latest: bool}>,
     *   online_desktop_versions: list<array{version: string, users: int, share_percent: int, is_latest: bool}>,
     *   online_web_versions: list<array{version: string, users: int, share_percent: int, is_latest: bool}>,
     *   online_users: list<array{
     *     id: string,
     *     name: string,
     *     email: string,
     *     role: string,
     *     role_label: string,
     *     on_mobile: bool,
     *     on_desktop: bool,
     *     on_web: bool,
     *     mobile_platform: string,
     *     desktop_platform: string,
     *     active_mobile_version: string,
     *     active_desktop_version: string,
     *     active_web_version: string,
     *     app_variant: string,
     *     desktop_variant: string,
     *     last_seen_at: string,
     *     last_seen_label: string
     *   }>,
     *   refreshed_at: string
     * }
     */
    public function livePresenceSnapshot(int $userLimit = 40): array
    {
        $live = $this->liveBreakdown();
        $webLookup = array_fill_keys($live['web_ids'], true);
        $mobileLookup = array_fill_keys($live['mobile_ids'], true);
        $desktopLookup = array_fill_keys($live['desktop_ids'], true);
        $allIds = $live['all_ids'];

        $webCurrentVersion = $this->currentWebVersion();

        $onlineStudents = 0;
        $onlineFaculty = 0;
        $onlineAdmins = 0;
        $mobileVersionCounts = [];
        $desktopVersionCounts = [];
        $webVersionCounts = [];
        $onlineUsers = [];

        if ($allIds !== []) {
            $todayMobileRows = [];
            $todayDesktopRows = [];
            $todayWebRows = [];
            try {
                if (Schema::hasTable('user_platform_daily')) {
                    $dailyRows = DB::table('user_platform_daily')
                        ->where('activity_date', now()->toDateString())
                        ->whereIn('user_id', $allIds)
                        ->orderByDesc('last_seen_at')
                        ->get(['user_id', 'platform', 'app_variant', 'app_version']);

                    foreach ($dailyRows as $row) {
                        $uid = (int) $row->user_id;
                        $rowGroup = $this->platformGroup((string) $row->platform);
                        if ($rowGroup === 'web') {
                            $todayWebRows[$uid] ??= $row;
                        } elseif ($rowGroup === 'desktop') {
                            $todayDesktopRows[$uid] ??= $row;
                        } else {
                            $todayMobileRows[$uid] ??= $row;
                        }
                    }
                }
            } catch (Throwable) {
            }

            $columns = ['id', 'name', 'email', 'role'];
            foreach (['last_active_at', 'last_web_active_at', 'last_mobile_active_at', 'last_desktop_active_at', 'last_client_platform', 'last_app_version', 'last_desktop_version'] as $col) {
                try {
                    if (Schema::hasColumn('users', $col)) {
                        $columns[] = $col;
                    }
                } catch (Throwable) {
                }
            }

            $users = collect();
            try {
                $users = User::query()
                    ->whereIn('id', $allIds)
                    ->get($columns);
            } catch (Throwable) {
            }

            $sortableUsers = [];
            foreach ($users as $u) {
                $uid = (int) $u->id;
                if ($u->role?->canAccessAdminPortal()) {
                    $onlineAdmins++;
                } elseif ($u->isFaculty()) {
                    $onlineFaculty++;
                } else {
                    $onlineStudents++;
                }

                $onWeb = isset($webLookup[$uid]);
                $onMobile = isset($mobileLookup[$uid]);
                $onDesktop = isset($desktopLookup[$uid]);

                $mobileRow = $todayMobileRows[$uid] ?? null;
                $desktopRow = $todayDesktopRows[$uid] ?? null;
                $webRow = $todayWebRows[$uid] ?? null;

                $mobilePlatform = '';
                $activeMobileVersion = '';
                $appVariant = '';
                if ($onMobile) {
                    $rawClientPlatform = (string) ($u->last_client_platform ?? '');
                    $rowPlatform = (string) ($mobileRow->platform ?? '');
                    $mobilePlatform = ($rawClientPlatform === self::PLATFORM_MOBILE_IOS || $rowPlatform === self::PLATFORM_MOBILE_IOS)
                        ? 'ios'
                        : 'android';

                    $activeMobileVersion = $this->normalizeVersion(is_string($u->last_app_version ?? null) ? $u->last_app_version : null)
                        ?? $this->normalizeVersion(is_string($mobileRow->app_version ?? null) ? $mobileRow->app_version : null)
                        ?? '';

                    $appVariant = mb_trim((string) ($mobileRow->app_variant ?? 'official')) ?: 'official';

                    if ($activeMobileVersion !== '') {
                        $mobileVersionCounts[$activeMobileVersion] = ($mobileVersionCounts[$activeMobileVersion] ?? 0) + 1;
                    }
                }

                $desktopPlatform = '';
                $activeDesktopVersion = '';
                $desktopVariant = '';
                if ($onDesktop) {
                    $rawClientPlatform = (string) ($u->last_client_platform ?? '');
                    $rowPlatform = (string) ($desktopRow->platform ?? '');
                    $resolvedDesktopPlat = $this->isDesktopPlatform($rowPlatform)
                        ? $rowPlatform
                        : ($this->isDesktopPlatform($rawClientPlatform) ? $rawClientPlatform : self::PLATFORM_DESKTOP_WINDOWS);
                    $desktopPlatform = $this->desktopOsLabel($resolvedDesktopPlat);

                    $cachedDesktopVer = null;
                    try {
                        $rawCachedDesktop = Cache::get($this->desktopVersionCacheKey($uid));
                        $cachedDesktopVer = is_string($rawCachedDesktop) ? $this->normalizeVersion($rawCachedDesktop) : null;
                    } catch (Throwable) {
                    }

                    $activeDesktopVersion = $this->normalizeVersion(is_string($u->last_desktop_version ?? null) ? $u->last_desktop_version : null)
                        ?? $cachedDesktopVer
                        ?? $this->normalizeVersion(is_string($desktopRow->app_version ?? null) ? $desktopRow->app_version : null)
                        ?? '';

                    $desktopVariant = mb_trim((string) ($desktopRow->app_variant ?? 'official')) ?: 'official';

                    if ($activeDesktopVersion !== '') {
                        $desktopVersionCounts[$activeDesktopVersion] = ($desktopVersionCounts[$activeDesktopVersion] ?? 0) + 1;
                    }
                }

                $activeWebVersion = '';
                if ($onWeb) {
                    $cachedWebVer = null;
                    try {
                        $rawCached = Cache::get($this->webVersionCacheKey($uid));
                        $cachedWebVer = is_string($rawCached) ? $this->normalizeVersion($rawCached) : null;
                    } catch (Throwable) {
                    }

                    $activeWebVersion = $cachedWebVer
                        ?? $this->normalizeVersion(is_string($webRow->app_version ?? null) ? $webRow->app_version : null)
                        ?? $webCurrentVersion;

                    if ($activeWebVersion !== '') {
                        $webVersionCounts[$activeWebVersion] = ($webVersionCounts[$activeWebVersion] ?? 0) + 1;
                    }
                }

                $lastSeen = $this->resolveLatestCarbon(
                    $u->last_mobile_active_at ?? null,
                    $u->last_desktop_active_at ?? null,
                    $u->last_web_active_at ?? null,
                    $u->last_active_at ?? null,
                );
                $lastSeenLabel = match (true) {
                    $lastSeen === null => 'Active now',
                    $lastSeen->gt(now()->subSeconds(90)) => 'Active now',
                    default => $lastSeen->diffForHumans(),
                };

                $sortableUsers[] = [
                    'sort_ts' => $lastSeen?->timestamp ?? 0,
                    'payload' => [
                        'id' => (string) $uid,
                        'name' => (string) $u->name,
                        'email' => (string) $u->email,
                        'role' => (string) ($u->role?->value ?? 'user'),
                        'role_label' => (string) ($u->role?->getLabel() ?? 'User'),
                        'on_mobile' => $onMobile,
                        'on_desktop' => $onDesktop,
                        'on_web' => $onWeb,
                        'mobile_platform' => $mobilePlatform,
                        'desktop_platform' => $desktopPlatform,
                        'active_mobile_version' => $activeMobileVersion,
                        'active_desktop_version' => $activeDesktopVersion,
                        'active_web_version' => $activeWebVersion,
                        'app_variant' => $appVariant,
                        'desktop_variant' => $desktopVariant,
                        'last_seen_at' => $lastSeen?->toIso8601String() ?? '',
                        'last_seen_label' => $lastSeenLabel,
                    ],
                ];
            }

            usort($sortableUsers, static fn (array $a, array $b): int => $b['sort_ts'] <=> $a['sort_ts']);
            $onlineUsers = array_map(
                static fn (array $entry): array => $entry['payload'],
                array_slice($sortableUsers, 0, max(1, $userLimit)),
            );
        }

        $latestMobileVersion = $this->resolveLatestSemver(array_keys($mobileVersionCounts));
        $latestDesktopVersion = $this->resolveLatestSemver(array_keys($desktopVersionCounts));
        $onlineAppVersions = $this->formatVersionBreakdown(
            counts: $mobileVersionCounts,
            totalUsers: max(0, (int) $live['mobile']),
            latestVersion: $latestMobileVersion,
        );
        $onlineDesktopVersions = $this->formatVersionBreakdown(
            counts: $desktopVersionCounts,
            totalUsers: max(0, (int) $live['desktop']),
            latestVersion: $latestDesktopVersion,
        );
        $onlineWebVersions = $this->formatVersionBreakdown(
            counts: $webVersionCounts,
            totalUsers: max(0, (int) $live['web']),
            latestVersion: $webCurrentVersion,
        );

        return [
            'window_minutes' => self::ONLINE_WINDOW_MINUTES,
            'online_total' => (int) $live['total'],
            'online_web' => (int) $live['web'],
            'online_mobile' => (int) $live['mobile'],
            'online_desktop' => (int) $live['desktop'],
            'online_web_only' => (int) $live['web_only'],
            'online_mobile_only' => (int) $live['mobile_only'],
            'online_desktop_only' => (int) $live['desktop_only'],
            'online_both' => (int) $live['both'],
            'online_students' => $onlineStudents,
            'online_faculty' => $onlineFaculty,
            'online_admins' => $onlineAdmins,
            'web_current_version' => $webCurrentVersion,
            'latest_mobile_version' => $latestMobileVersion,
            'latest_desktop_version' => $latestDesktopVersion,
            'online_app_versions' => $onlineAppVersions,
            'online_desktop_versions' => $onlineDesktopVersions,
            'online_web_versions' => $onlineWebVersions,
            'online_users' => $onlineUsers,
            'refreshed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Historical popularity summary (Mobile vs. Desktop vs. Web) over the last [days] days.
     * Each active user is attributed once to their current/latest active version
     * rather than duplicated across previous versions they upgraded from.
     *
     * @return array{
     *   period_days: int,
     *   web_users: int,
     *   mobile_users: int,
     *   desktop_users: int,
     *   both_users: int,
     *   total_active_users: int,
     *   web_share_percent: int,
     *   mobile_share_percent: int,
     *   desktop_share_percent: int,
     *   popular_platform: string,
     *   daily_trend: list<array{date: string, label: string, web: int, mobile: int, desktop: int}>,
     *   app_versions: list<array{version: string, users: int}>,
     *   desktop_versions: list<array{version: string, users: int}>,
     *   web_versions: list<array{version: string, users: int}>,
     *   app_variants: list<array{variant: string, users: int}>,
     *   desktop_variants: list<array{variant: string, users: int}>
     * }
     */
    public function popularitySummary(int $days = 7): array
    {
        $days = max(1, min(90, $days));
        $startDate = now()->subDays($days - 1)->startOfDay();
        $startStr = $startDate->toDateString();

        $emptyTrend = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = now()->subDays($i);
            $emptyTrend[$day->toDateString()] = [
                'date' => $day->toDateString(),
                'label' => $day->format('M j'),
                'web' => 0,
                'mobile' => 0,
                'desktop' => 0,
            ];
        }

        if (! Schema::hasTable('user_platform_daily')) {
            return [
                'period_days' => $days,
                'web_users' => 0,
                'mobile_users' => 0,
                'desktop_users' => 0,
                'both_users' => 0,
                'total_active_users' => 0,
                'web_share_percent' => 0,
                'mobile_share_percent' => 0,
                'desktop_share_percent' => 0,
                'popular_platform' => 'tie',
                'daily_trend' => array_values($emptyTrend),
                'app_versions' => [],
                'desktop_versions' => [],
                'web_versions' => [],
                'app_variants' => [],
                'desktop_variants' => [],
            ];
        }

        $rows = DB::table('user_platform_daily')
            ->where('activity_date', '>=', $startStr)
            ->orderBy('activity_date')
            ->orderBy('last_seen_at')
            ->orderBy('id')
            ->get(['user_id', 'activity_date', 'platform', 'app_variant', 'app_version']);

        $webSet = [];
        $mobileSet = [];
        $desktopSet = [];
        $dailyWeb = [];
        $dailyMobile = [];
        $dailyDesktop = [];
        $latestMobileVersionByUser = [];
        $latestMobileVariantByUser = [];
        $latestDesktopVersionByUser = [];
        $latestDesktopVariantByUser = [];
        $latestWebVersionByUser = [];

        foreach ($rows as $row) {
            $uid = (int) $row->user_id;
            $date = (string) $row->activity_date;
            $group = $this->platformGroup((string) $row->platform);

            if ($group === 'mobile') {
                $mobileSet[$uid] = true;
                $dailyMobile[$date][$uid] = true;
                $ver = $this->normalizeVersion(is_string($row->app_version ?? null) ? $row->app_version : null);
                if ($ver !== null) {
                    $latestMobileVersionByUser[$uid] = $ver;
                }
                $variant = mb_trim((string) ($row->app_variant ?? 'official')) ?: 'official';
                $latestMobileVariantByUser[$uid] = $variant;
            } elseif ($group === 'desktop') {
                $desktopSet[$uid] = true;
                $dailyDesktop[$date][$uid] = true;
                $ver = $this->normalizeVersion(is_string($row->app_version ?? null) ? $row->app_version : null);
                if ($ver !== null) {
                    $latestDesktopVersionByUser[$uid] = $ver;
                }
                $variant = mb_trim((string) ($row->app_variant ?? 'official')) ?: 'official';
                $latestDesktopVariantByUser[$uid] = $variant;
            } else {
                $webSet[$uid] = true;
                $dailyWeb[$date][$uid] = true;
                $ver = $this->normalizeVersion(is_string($row->app_version ?? null) ? $row->app_version : null);
                if ($ver !== null) {
                    $latestWebVersionByUser[$uid] = $ver;
                }
            }
        }

        // Prefer each user's current users.last_app_version so upgrades immediately replace
        // their previous version across both 7D and 30D summaries.
        if ($mobileSet !== []) {
            try {
                if (Schema::hasColumn('users', 'last_app_version')) {
                    $authoritativeVersions = DB::table('users')
                        ->whereIn('id', array_keys($mobileSet))
                        ->whereNotNull('last_app_version')
                        ->pluck('last_app_version', 'id');

                    foreach ($authoritativeVersions as $uid => $rawVer) {
                        $normalized = $this->normalizeVersion(is_string($rawVer) ? $rawVer : null);
                        if ($normalized !== null) {
                            $latestMobileVersionByUser[(int) $uid] = $normalized;
                        }
                    }
                }
            } catch (Throwable) {
            }
        }

        if ($desktopSet !== []) {
            try {
                if (Schema::hasColumn('users', 'last_desktop_version')) {
                    $authoritativeDesktopVersions = DB::table('users')
                        ->whereIn('id', array_keys($desktopSet))
                        ->whereNotNull('last_desktop_version')
                        ->pluck('last_desktop_version', 'id');

                    foreach ($authoritativeDesktopVersions as $uid => $rawVer) {
                        $normalized = $this->normalizeVersion(is_string($rawVer) ? $rawVer : null);
                        if ($normalized !== null) {
                            $latestDesktopVersionByUser[(int) $uid] = $normalized;
                        }
                    }
                }
            } catch (Throwable) {
            }
        }

        $versionUsers = [];
        foreach ($latestMobileVersionByUser as $uid => $ver) {
            $versionUsers[$ver][$uid] = true;
        }

        $variantUsers = [];
        foreach ($latestMobileVariantByUser as $uid => $variant) {
            $variantUsers[$variant][$uid] = true;
        }

        $desktopVersionUsers = [];
        foreach ($latestDesktopVersionByUser as $uid => $ver) {
            $desktopVersionUsers[$ver][$uid] = true;
        }

        $desktopVariantUsers = [];
        foreach ($latestDesktopVariantByUser as $uid => $variant) {
            $desktopVariantUsers[$variant][$uid] = true;
        }

        $webVersionUsers = [];
        $fallbackWebVersion = $this->currentWebVersion();
        foreach (array_keys($webSet) as $uid) {
            $ver = $latestWebVersionByUser[$uid] ?? $fallbackWebVersion;
            if ($ver !== '') {
                $webVersionUsers[$ver][$uid] = true;
            }
        }

        foreach ($emptyTrend as $dateKey => &$point) {
            $point['web'] = count($dailyWeb[$dateKey] ?? []);
            $point['mobile'] = count($dailyMobile[$dateKey] ?? []);
            $point['desktop'] = count($dailyDesktop[$dateKey] ?? []);
        }
        unset($point);

        $webCount = count($webSet);
        $mobileCount = count($mobileSet);
        $desktopCount = count($desktopSet);
        $allActiveSet = $webSet + $mobileSet + $desktopSet;
        $bothCount = 0;
        foreach (array_keys($allActiveSet) as $uid) {
            $platformsUsed = (isset($webSet[$uid]) ? 1 : 0)
                + (isset($mobileSet[$uid]) ? 1 : 0)
                + (isset($desktopSet[$uid]) ? 1 : 0);
            if ($platformsUsed >= 2) {
                $bothCount++;
            }
        }
        $totalActive = count($allActiveSet);

        $denom = $webCount + $mobileCount + $desktopCount;
        $mobileShare = 0;
        $desktopShare = 0;
        $webShare = 0;
        if ($denom > 0) {
            $shares = $this->distributeIntegerShares([
                'web' => $webCount,
                'mobile' => $mobileCount,
                'desktop' => $desktopCount,
            ]);
            $webShare = $shares['web'];
            $mobileShare = $shares['mobile'];
            $desktopShare = $shares['desktop'];
        }

        $countsByPlatform = [
            'mobile' => $mobileCount,
            'web' => $webCount,
            'desktop' => $desktopCount,
        ];
        arsort($countsByPlatform);
        $orderedPlatforms = array_keys($countsByPlatform);
        $topCount = $countsByPlatform[$orderedPlatforms[0]];
        $secondCount = $countsByPlatform[$orderedPlatforms[1]];
        $winner = ($topCount > 0 && $topCount > $secondCount) ? $orderedPlatforms[0] : 'tie';

        $versions = [];
        foreach ($versionUsers as $ver => $users) {
            $versions[] = ['version' => $ver, 'users' => count($users)];
        }
        usort($versions, fn (array $a, array $b): int => $this->compareVersionEntries($a, $b));

        $desktopVersions = [];
        foreach ($desktopVersionUsers as $ver => $users) {
            $desktopVersions[] = ['version' => $ver, 'users' => count($users)];
        }
        usort($desktopVersions, fn (array $a, array $b): int => $this->compareVersionEntries($a, $b));

        $webVersions = [];
        foreach ($webVersionUsers as $ver => $users) {
            $webVersions[] = ['version' => $ver, 'users' => count($users)];
        }
        usort($webVersions, fn (array $a, array $b): int => $this->compareVersionEntries($a, $b));

        $variants = [];
        foreach ($variantUsers as $variant => $users) {
            $variants[] = ['variant' => $variant, 'users' => count($users)];
        }
        usort($variants, static fn (array $a, array $b): int => $b['users'] <=> $a['users']);

        $desktopVariants = [];
        foreach ($desktopVariantUsers as $variant => $users) {
            $desktopVariants[] = ['variant' => $variant, 'users' => count($users)];
        }
        usort($desktopVariants, static fn (array $a, array $b): int => $b['users'] <=> $a['users']);

        return [
            'period_days' => $days,
            'web_users' => $webCount,
            'mobile_users' => $mobileCount,
            'desktop_users' => $desktopCount,
            'both_users' => $bothCount,
            'total_active_users' => $totalActive,
            'web_share_percent' => $webShare,
            'mobile_share_percent' => $mobileShare,
            'desktop_share_percent' => $desktopShare,
            'popular_platform' => $winner,
            'daily_trend' => array_values($emptyTrend),
            'app_versions' => array_slice($versions, 0, 6),
            'desktop_versions' => array_slice($desktopVersions, 0, 6),
            'web_versions' => array_slice($webVersions, 0, 4),
            'app_variants' => $variants,
            'desktop_variants' => $desktopVariants,
        ];
    }

    private function normalizePlatform(string $platform): string
    {
        return match (mb_strtolower(mb_trim($platform))) {
            'android', 'mobile_android', 'mobile' => self::PLATFORM_MOBILE_ANDROID,
            'ios', 'mobile_ios' => self::PLATFORM_MOBILE_IOS,
            'windows-desktop', 'desktop-windows', 'desktop_windows', 'windows', 'desktop' => self::PLATFORM_DESKTOP_WINDOWS,
            'macos-desktop', 'desktop-macos', 'desktop_macos', 'macos', 'mac' => self::PLATFORM_DESKTOP_MACOS,
            'linux-desktop', 'desktop-linux', 'desktop_linux', 'linux' => self::PLATFORM_DESKTOP_LINUX,
            default => self::PLATFORM_WEB,
        };
    }

    private function platformGroup(string $platform): string
    {
        $normalized = $this->normalizePlatform($platform);

        return match ($normalized) {
            self::PLATFORM_MOBILE_ANDROID, self::PLATFORM_MOBILE_IOS => 'mobile',
            self::PLATFORM_DESKTOP_WINDOWS, self::PLATFORM_DESKTOP_MACOS, self::PLATFORM_DESKTOP_LINUX => 'desktop',
            default => 'web',
        };
    }

    private function isDesktopPlatform(string $platform): bool
    {
        return in_array(
            $platform,
            [self::PLATFORM_DESKTOP_WINDOWS, self::PLATFORM_DESKTOP_MACOS, self::PLATFORM_DESKTOP_LINUX],
            true,
        );
    }

    private function desktopOsLabel(string $platform): string
    {
        return match ($platform) {
            self::PLATFORM_DESKTOP_MACOS => 'macos',
            self::PLATFORM_DESKTOP_LINUX => 'linux',
            default => 'windows',
        };
    }

    /**
     * Distribute integer percentages that always sum to 100 for non-zero totals.
     *
     * @param  array<string, int>  $counts
     * @return array<string, int>
     */
    private function distributeIntegerShares(array $counts): array
    {
        $total = array_sum($counts);
        if ($total <= 0) {
            return array_fill_keys(array_keys($counts), 0);
        }

        $floors = [];
        $remainders = [];
        $sumFloors = 0;

        foreach ($counts as $key => $count) {
            $exact = ($count / $total) * 100;
            $floor = (int) floor($exact);
            $floors[$key] = $floor;
            $remainders[$key] = $exact - $floor;
            $sumFloors += $floor;
        }

        $leftover = 100 - $sumFloors;
        if ($leftover > 0) {
            arsort($remainders);
            foreach (array_keys($remainders) as $key) {
                if ($leftover <= 0) {
                    break;
                }
                if ($counts[$key] > 0) {
                    $floors[$key]++;
                    $leftover--;
                }
            }
        }

        return $floors;
    }

    private function recordDailyUsage(
        int $userId,
        string $platform,
        string $appVariant,
        ?string $appVersion,
        Carbon $now,
    ): void {
        try {
            $date = $now->toDateString();
            $cleanVariant = mb_substr($appVariant, 0, 24);
            $cleanVersion = $this->normalizeVersion($appVersion);

            $updateCols = [
                'hit_count' => DB::raw('hit_count + 1'),
                'last_seen_at' => $now,
                'updated_at' => $now,
            ];
            if ($cleanVersion !== null) {
                $updateCols['app_version'] = $cleanVersion;
            }
            if ($cleanVariant !== '') {
                $updateCols['app_variant'] = $cleanVariant;
            }

            $affected = DB::table('user_platform_daily')
                ->where('user_id', $userId)
                ->where('activity_date', $date)
                ->where('platform', $platform)
                ->update($updateCols);

            if ($affected === 0) {
                try {
                    DB::table('user_platform_daily')->insert([
                        'user_id' => $userId,
                        'activity_date' => $date,
                        'platform' => $platform,
                        'app_variant' => $cleanVariant,
                        'app_version' => $cleanVersion,
                        'hit_count' => 1,
                        'last_seen_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } catch (Throwable) {
                    // Concurrent request inserted the daily row first; retry update so app_version persists.
                    DB::table('user_platform_daily')
                        ->where('user_id', $userId)
                        ->where('activity_date', $date)
                        ->where('platform', $platform)
                        ->update($updateCols);
                }
            }
        } catch (Throwable) {
            // Never fail a user request due to presence analytics write races.
        }
    }

    /**
     * @param  array<string, int>  $counts
     * @return list<array{version: string, users: int, share_percent: int, is_latest: bool}>
     */
    private function formatVersionBreakdown(array $counts, int $totalUsers, string $latestVersion): array
    {
        if ($counts === []) {
            return [];
        }

        $entries = [];
        $sumReported = array_sum($counts);
        $denom = max($totalUsers, $sumReported, 1);

        foreach ($counts as $ver => $count) {
            $entries[] = [
                'version' => (string) $ver,
                'users' => (int) $count,
                'share_percent' => (int) round(($count / $denom) * 100),
                'is_latest' => $latestVersion !== '' && $ver === $latestVersion,
            ];
        }

        usort($entries, fn (array $a, array $b): int => $this->compareVersionEntries($a, $b));

        return array_slice($entries, 0, 8);
    }

    /**
     * @param  list<string>  $versions
     */
    private function resolveLatestSemver(array $versions): string
    {
        $semver = array_values(array_filter(
            $versions,
            static fn (string $v): bool => preg_match('/^\d+(?:\.\d+){0,3}(?:[-+].*)?$/', $v) === 1,
        ));

        if ($semver === []) {
            return $versions[0] ?? '';
        }

        usort($semver, static fn (string $a, string $b): int => version_compare($b, $a));

        return $semver[0];
    }

    /**
     * @param  array{version: string, users: int}  $a
     * @param  array{version: string, users: int}  $b
     */
    private function compareVersionEntries(array $a, array $b): int
    {
        if ($a['users'] !== $b['users']) {
            return $b['users'] <=> $a['users'];
        }

        $aSemver = preg_match('/^\d+(?:\.\d+){0,3}/', $a['version']) === 1;
        $bSemver = preg_match('/^\d+(?:\.\d+){0,3}/', $b['version']) === 1;

        if ($aSemver && $bSemver) {
            return version_compare($b['version'], $a['version']);
        }
        if ($aSemver !== $bSemver) {
            return $aSemver ? -1 : 1;
        }

        return strcmp($b['version'], $a['version']);
    }

    private function resolveLatestCarbon(mixed ...$values): ?Carbon
    {
        $latest = null;
        foreach ($values as $value) {
            if ($value === null || $value === '') {
                continue;
            }
            try {
                $parsed = $value instanceof Carbon ? $value : Carbon::parse($value);
                if ($latest === null || $parsed->gt($latest)) {
                    $latest = $parsed;
                }
            } catch (Throwable) {
            }
        }

        return $latest;
    }

    private function webVersionCacheKey(int $userId): string
    {
        return sprintf('presence:web_ver:%d', $userId);
    }

    private function desktopVersionCacheKey(int $userId): string
    {
        return sprintf('presence:desktop_ver:%d', $userId);
    }

    private function touchRedis(int $userId, string $channel, int $timestamp): void
    {
        try {
            $connection = (string) (config('session.connection') ?: 'default');
            $expireBefore = $timestamp - (self::ONLINE_WINDOW_MINUTES * 60) - 1;

            foreach ([$this->redisKey(), $this->redisKey($channel)] as $key) {
                Redis::connection($connection)->zadd($key, [(string) $userId => $timestamp]);
                Redis::connection($connection)->zremrangebyscore($key, 0, $expireBefore);
            }
        } catch (Throwable) {
            // Ignore Redis hiccups; DB timestamps remain authoritative.
        }
    }

    /**
     * @return list<int>
     */
    private function databaseOnlineUserIds(): array
    {
        $connectionName = (string) (config('session.connection') ?: config('database.default'));
        $table = (string) config('session.table', 'sessions');

        if (! Schema::connection($connectionName)->hasTable($table)) {
            return [];
        }

        return $this->databaseConnection($connectionName)
            ->table($table)
            ->whereNotNull('user_id')
            ->where('last_activity', '>=', now()->subMinutes(self::ONLINE_WINDOW_MINUTES)->timestamp)
            ->distinct()
            ->pluck('user_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @return list<int>
     */
    private function redisOnlineUserIds(?string $channel = null): array
    {
        try {
            $connection = (string) (config('session.connection') ?: 'default');
            $ids = Redis::connection($connection)->zrangebyscore(
                $this->redisKey($channel),
                now()->subMinutes(self::ONLINE_WINDOW_MINUTES)->timestamp,
                '+inf',
            );

            return array_values(array_map(
                static fn (mixed $id): int => (int) $id,
                $ids,
            ));
        } catch (Throwable) {
            return [];
        }
    }

    private function databaseConnection(string $connection): Connection
    {
        return DB::connection($connection);
    }

    private function redisKey(?string $channel = null): string
    {
        $base = config('cache.prefix', '').'online-users';

        return $channel !== null ? "{$base}:{$channel}" : $base;
    }
}
