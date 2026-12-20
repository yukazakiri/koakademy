<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Modules\ModuleAccessService;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;
use Override;

/**
 * Filters registered Filament dashboard widgets dynamically against runtime
 * module availability so toggling a module hides or reveals its widgets
 * immediately without restarting workers.
 */
final class Dashboard extends BaseDashboard
{
    /**
     * @return array<class-string<Widget>|WidgetConfiguration>
     */
    #[Override]
    public function getWidgets(): array
    {
        $access = app(ModuleAccessService::class);

        return array_values(array_filter(
            parent::getWidgets(),
            static function (string|WidgetConfiguration $widget) use ($access): bool {
                $class = $widget instanceof WidgetConfiguration ? $widget->widget : $widget;
                $owner = $access->owningClass($class);

                return $owner === null || $access->isAvailable($owner->manifest->name);
            },
        ));
    }
}
