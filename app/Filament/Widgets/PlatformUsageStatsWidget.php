<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Services\OnlineUserPresenceService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Override;

final class PlatformUsageStatsWidget extends BaseWidget
{
    #[Override]
    protected static ?int $sort = 2;

    #[Override]
    protected ?string $heading = 'Live Presence & Platform Popularity (Mobile vs. Web)';

    #[Override]
    protected ?string $pollingInterval = '30s';

    protected function getStats(): array
    {
        $presence = app(OnlineUserPresenceService::class);
        $live = $presence->liveBreakdown();
        $week = $presence->popularitySummary(7);
        $month = $presence->popularitySummary(30);

        $winnerLabel = match ($week['popular_platform']) {
            'mobile' => "Mobile App ({$week['mobile_share_percent']}%)",
            'web' => "Web Portal ({$week['web_share_percent']}%)",
            default => $week['total_active_users'] > 0 ? 'Even Split (50% / 50%)' : 'No activity yet',
        };

        $winnerColor = match ($week['popular_platform']) {
            'mobile' => 'primary',
            'web' => 'info',
            default => 'gray',
        };

        $mobileSparkline = array_map(
            static fn (array $pt): int => (int) $pt['mobile'],
            $week['daily_trend'],
        );

        $topVersions = array_map(
            static fn (array $v): string => "v{$v['version']} ({$v['users']})",
            array_slice($month['app_versions'], 0, 3),
        );
        $versionSuffix = $topVersions !== [] ? ' · '.implode(', ', $topVersions) : '';

        return [
            Stat::make('Online Right Now', (string) $live['total'])
                ->description("Mobile: {$live['mobile']} · Web: {$live['web']} · Both: {$live['both']}")
                ->descriptionIcon('heroicon-m-signal')
                ->color($live['total'] > 0 ? 'success' : 'gray'),

            Stat::make('Most Popular (Last 7 Days)', $winnerLabel)
                ->description("Mobile: {$week['mobile_users']} · Web: {$week['web_users']} · Both: {$week['both_users']}")
                ->descriptionIcon($week['popular_platform'] === 'mobile' ? 'heroicon-m-device-phone-mobile' : 'heroicon-m-globe-alt')
                ->chart($mobileSparkline)
                ->color($winnerColor),

            Stat::make('30-Day Active Users', (string) $month['total_active_users'])
                ->description("Mobile {$month['mobile_share_percent']}% vs Web {$month['web_share_percent']}%{$versionSuffix}")
                ->descriptionIcon('heroicon-m-chart-bar')
                ->color('warning'),
        ];
    }
}
