<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connection;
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

    public function recordActivity(
        int $userId,
        string $platform = self::PLATFORM_WEB,
        ?string $appVersion = null,
        ?string $appVariant = null,
    ): void {
        $normalizedPlatform = $this->normalizePlatform($platform);
        $isMobile = $normalizedPlatform !== self::PLATFORM_WEB;
        $now = now();

        // Throttle durable writes to once per minute per user+platform (and skip duplicate
        // invocations within the same request when multiple middleware stacks apply).
        $cacheKey = sprintf('presence:touch:%d:%s', $userId, $normalizedPlatform);
        try {
            if (! Cache::add($cacheKey, 1, 60)) {
                return;
            }
        } catch (Throwable) {
            // Fall through to DB-level throttle when cache store is unavailable.
        }

        $cutoff = $now->copy()->subMinute();
        $platformCol = $isMobile ? 'last_mobile_active_at' : 'last_web_active_at';

        $payload = [
            'last_active_at' => $now,
            $platformCol => $now,
            'last_client_platform' => $normalizedPlatform,
        ];
        if ($isMobile && $appVersion !== null && $appVersion !== '') {
            $payload['last_app_version'] = mb_substr($appVersion, 0, 32);
        }

        $updated = 0;
        try {
            $updated = DB::table('users')
                ->where('id', $userId)
                ->where(function ($query) use ($platformCol, $cutoff): void {
                    $query->whereNull($platformCol)
                        ->orWhere($platformCol, '<=', $cutoff);
                })
                ->update($payload);
        } catch (Throwable) {
            try {
                $updated = DB::table('users')
                    ->where('id', $userId)
                    ->where(function ($query) use ($cutoff): void {
                        $query->whereNull('last_active_at')
                            ->orWhere('last_active_at', '<=', $cutoff);
                    })
                    ->update(['last_active_at' => $now]);
            } catch (Throwable) {
                $updated = 0;
            }
        }

        if ($updated > 0) {
            $this->recordDailyUsage(
                userId: $userId,
                platform: $normalizedPlatform,
                appVariant: $appVariant ?: ($isMobile ? 'official' : 'web'),
                appVersion: $isMobile ? $appVersion : null,
                now: $now,
            );
        }

        if (config('session.driver') === 'redis') {
            $this->touchRedis($userId, $isMobile ? 'mobile' : 'web', $now->timestamp);
        }
    }

    /**
     * Live online breakdown (15-minute sliding window) split by Web vs. Mobile App.
     *
     * @return array{
     *   total: int,
     *   web: int,
     *   mobile: int,
     *   web_only: int,
     *   mobile_only: int,
     *   both: int,
     *   web_ids: list<int>,
     *   mobile_ids: list<int>,
     *   all_ids: list<int>
     * }
     */
    public function liveBreakdown(): array
    {
        $cutoff = now()->subMinutes(self::ONLINE_WINDOW_MINUTES);
        $webIds = [];
        $mobileIds = [];

        if (config('session.driver') === 'redis') {
            $webIds = $this->redisOnlineUserIds('web');
            $mobileIds = $this->redisOnlineUserIds('mobile');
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
        } catch (Throwable) {
            // Keep session-only fallback if columns don't exist yet.
        }

        $allIds = array_values(array_unique(array_merge($webIds, $mobileIds)));
        $bothIds = array_values(array_intersect($webIds, $mobileIds));
        $webOnlyCount = count($webIds) - count($bothIds);
        $mobileOnlyCount = count($mobileIds) - count($bothIds);

        return [
            'total' => count($allIds),
            'web' => count($webIds),
            'mobile' => count($mobileIds),
            'web_only' => max(0, $webOnlyCount),
            'mobile_only' => max(0, $mobileOnlyCount),
            'both' => count($bothIds),
            'web_ids' => $webIds,
            'mobile_ids' => $mobileIds,
            'all_ids' => $allIds,
        ];
    }

    /**
     * Historical popularity summary (Mobile vs. Web) over the last [days] days.
     *
     * @return array{
     *   period_days: int,
     *   web_users: int,
     *   mobile_users: int,
     *   both_users: int,
     *   total_active_users: int,
     *   web_share_percent: int,
     *   mobile_share_percent: int,
     *   popular_platform: string,
     *   daily_trend: list<array{date: string, label: string, web: int, mobile: int}>,
     *   app_versions: list<array{version: string, users: int}>,
     *   app_variants: list<array{variant: string, users: int}>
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
            ];
        }

        if (! Schema::hasTable('user_platform_daily')) {
            return [
                'period_days' => $days,
                'web_users' => 0,
                'mobile_users' => 0,
                'both_users' => 0,
                'total_active_users' => 0,
                'web_share_percent' => 0,
                'mobile_share_percent' => 0,
                'popular_platform' => 'tie',
                'daily_trend' => array_values($emptyTrend),
                'app_versions' => [],
                'app_variants' => [],
            ];
        }

        $rows = DB::table('user_platform_daily')
            ->where('activity_date', '>=', $startStr)
            ->get(['user_id', 'activity_date', 'platform', 'app_variant', 'app_version']);

        $webSet = [];
        $mobileSet = [];
        $dailyWeb = [];
        $dailyMobile = [];
        $versionUsers = [];
        $variantUsers = [];

        foreach ($rows as $row) {
            $uid = (int) $row->user_id;
            $date = (string) $row->activity_date;
            $isMobile = (string) $row->platform !== self::PLATFORM_WEB;

            if ($isMobile) {
                $mobileSet[$uid] = true;
                $dailyMobile[$date][$uid] = true;
                $ver = mb_trim((string) ($row->app_version ?? ''));
                if ($ver !== '') {
                    $versionUsers[$ver][$uid] = true;
                }
                $variant = mb_trim((string) ($row->app_variant ?? 'official')) ?: 'official';
                $variantUsers[$variant][$uid] = true;
            } else {
                $webSet[$uid] = true;
                $dailyWeb[$date][$uid] = true;
            }
        }

        foreach ($emptyTrend as $dateKey => &$point) {
            $point['web'] = count($dailyWeb[$dateKey] ?? []);
            $point['mobile'] = count($dailyMobile[$dateKey] ?? []);
        }
        unset($point);

        $webCount = count($webSet);
        $mobileCount = count($mobileSet);
        $bothCount = count(array_intersect_key($webSet, $mobileSet));
        $totalActive = count($webSet + $mobileSet);

        $denom = $webCount + $mobileCount;
        $mobileShare = $denom > 0 ? (int) round(($mobileCount / $denom) * 100) : 0;
        $webShare = $denom > 0 ? (100 - $mobileShare) : 0;

        $winner = match (true) {
            $mobileCount > $webCount => 'mobile',
            $webCount > $mobileCount => 'web',
            default => 'tie',
        };

        $versions = [];
        foreach ($versionUsers as $ver => $users) {
            $versions[] = ['version' => $ver, 'users' => count($users)];
        }
        usort($versions, static fn (array $a, array $b): int => $b['users'] <=> $a['users']);

        $variants = [];
        foreach ($variantUsers as $variant => $users) {
            $variants[] = ['variant' => $variant, 'users' => count($users)];
        }
        usort($variants, static fn (array $a, array $b): int => $b['users'] <=> $a['users']);

        return [
            'period_days' => $days,
            'web_users' => $webCount,
            'mobile_users' => $mobileCount,
            'both_users' => $bothCount,
            'total_active_users' => $totalActive,
            'web_share_percent' => $webShare,
            'mobile_share_percent' => $mobileShare,
            'popular_platform' => $winner,
            'daily_trend' => array_values($emptyTrend),
            'app_versions' => array_slice($versions, 0, 5),
            'app_variants' => $variants,
        ];
    }

    private function normalizePlatform(string $platform): string
    {
        return match (mb_strtolower(mb_trim($platform))) {
            'android', 'mobile_android', 'mobile' => self::PLATFORM_MOBILE_ANDROID,
            'ios', 'mobile_ios' => self::PLATFORM_MOBILE_IOS,
            default => self::PLATFORM_WEB,
        };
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
            $cleanVersion = $appVersion !== null && $appVersion !== '' ? mb_substr($appVersion, 0, 32) : null;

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
            }
        } catch (Throwable) {
            // Never fail a user request due to presence analytics write races.
        }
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
