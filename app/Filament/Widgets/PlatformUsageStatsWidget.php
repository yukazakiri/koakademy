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
    protected ?string $heading = 'Live Presence & Platform Popularity (Web, Mobile & Desktop)';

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
            'desktop' => "Desktop App ({$week['desktop_share_percent']}%)",
            'web' => "Web Portal ({$week['web_share_percent']}%)",
            default => $week['total_active_users'] > 0 ? 'Even Split' : 'No activity yet',
        };

        $winnerColor = match ($week['popular_platform']) {
            'mobile' => 'primary',
            'desktop' => 'success',
            'web' => 'info',
            default => 'gray',
        };

        $winnerIcon = match ($week['popular_platform']) {
            'mobile' => 'heroicon-m-device-phone-mobile',
            'desktop' => 'heroicon-m-computer-desktop',
            default => 'heroicon-m-globe-alt',
        };

        $activeSparkline = array_map(
            static fn (array $pt): int => (int) $pt['mobile'] + (int) $pt['desktop'],
            $week['daily_trend'],
        );

        $topMobileVersions = array_map(
            static fn (array $v): string => "M v{$v['version']} ({$v['users']})",
            array_slice($month['app_versions'], 0, 2),
        );
        $topDesktopVersions = array_map(
            static fn (array $v): string => "D v{$v['version']} ({$v['users']})",
            array_slice($month['desktop_versions'], 0, 2),
        );
        $topVersions = [...$topMobileVersions, ...$topDesktopVersions];
        $versionSuffix = $topVersions !== [] ? ' · '.implode(', ', $topVersions) : '';

        return [
            Stat::make('Online Right Now', (string) $live['total'])
                ->description("Web: {$live['web']} · Mobile: {$live['mobile']} · Desktop: {$live['desktop']} · Multi: {$live['both']}")
                ->descriptionIcon('heroicon-m-signal')
                ->color($live['total'] > 0 ? 'success' : 'gray'),

            Stat::make('Most Popular (Last 7 Days)', $winnerLabel)
                ->description("Web: {$week['web_users']} · Mobile: {$week['mobile_users']} · Desktop: {$week['desktop_users']} · Multi: {$week['both_users']}")
                ->descriptionIcon($winnerIcon)
                ->chart($activeSparkline)
                ->color($winnerColor),

            Stat::make('30-Day Active Users', (string) $month['total_active_users'])
                ->description("Web {$month['web_share_percent']}% · Mobile {$month['mobile_share_percent']}% · Desktop {$month['desktop_share_percent']}%{$versionSuffix}")
                ->descriptionIcon('heroicon-m-chart-bar')
                ->color('warning'),
        ];
    }
}
