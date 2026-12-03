<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Services\OnlineUserPresenceService;
use Filament\Widgets\ChartWidget;
use Override;

final class PlatformTrendChartWidget extends ChartWidget
{
    public ?string $filter = '7';

    #[Override]
    protected static ?int $sort = 3;

    #[Override]
    protected ?string $heading = 'Mobile App vs. Web Portal Daily Active Users';

    #[Override]
    protected ?string $pollingInterval = '60s';

    #[Override]
    protected function getFilters(): array
    {
        return [
            '7' => 'Last 7 days',
            '30' => 'Last 30 days',
        ];
    }

    #[Override]
    protected function getData(): array
    {
        $days = (int) ($this->filter ?: 7);
        $summary = app(OnlineUserPresenceService::class)->popularitySummary($days);
        $trend = $summary['daily_trend'];

        return [
            'datasets' => [
                [
                    'label' => 'Mobile App',
                    'data' => array_map(static fn (array $p): int => (int) $p['mobile'], $trend),
                    'backgroundColor' => '#3B5BDB',
                    'borderColor' => '#3B5BDB',
                ],
                [
                    'label' => 'Web Portal',
                    'data' => array_map(static fn (array $p): int => (int) $p['web'], $trend),
                    'backgroundColor' => '#10B981',
                    'borderColor' => '#10B981',
                ],
            ],
            'labels' => array_map(static fn (array $p): string => (string) $p['label'], $trend),
        ];
    }

    #[Override]
    protected function getType(): string
    {
        return 'bar';
    }
}
