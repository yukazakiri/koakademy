<?php

declare(strict_types=1);

namespace App\Filament\Navigation;

use App\Modules\ModuleAccessService;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationManager;
use Override;

/**
 * Filters Filament navigation dynamically against runtime module availability
 * so enabling or disabling a module updates sidebar items on the next request
 * without restarting Octane or FrankenPHP workers.
 */
final class ModuleAwareNavigationManager extends NavigationManager
{
    #[Override]
    public function mountNavigation(): void
    {
        $previousPageConfigurationKey = Filament::getCurrentPageConfigurationKey();
        $previousResourceConfigurationKey = Filament::getCurrentResourceConfigurationKey();
        $access = app(ModuleAccessService::class);

        try {
            Filament::setCurrentPageConfigurationKey(null);
            Filament::setCurrentResourceConfigurationKey(null);

            foreach ($this->panel->getPages() as $page) {
                if (! $this->isComponentModuleAvailable($access, $page)) {
                    continue;
                }

                $page::registerNavigationItems();
            }

            foreach ($this->panel->getPageConfigurations() as $configuration) {
                if (! $this->isComponentModuleAvailable($access, $configuration->page)) {
                    continue;
                }

                Filament::setCurrentPageConfigurationKey($configuration->getKey());

                $configuration->page::registerNavigationItems();

                Filament::setCurrentPageConfigurationKey(null);
            }

            foreach ($this->panel->getResources() as $resource) {
                if (! $this->isComponentModuleAvailable($access, $resource)) {
                    continue;
                }

                $resource::registerNavigationItems();
            }

            foreach ($this->panel->getResourceConfigurations() as $configuration) {
                if (! $this->isComponentModuleAvailable($access, $configuration->resource)) {
                    continue;
                }

                Filament::setCurrentResourceConfigurationKey($configuration->getKey());

                $configuration->resource::registerNavigationItems();

                Filament::setCurrentResourceConfigurationKey(null);
            }

            $this->isNavigationMounted = true;
        } finally {
            Filament::setCurrentPageConfigurationKey($previousPageConfigurationKey);
            Filament::setCurrentResourceConfigurationKey($previousResourceConfigurationKey);
        }
    }

    private function isComponentModuleAvailable(ModuleAccessService $access, string $class): bool
    {
        $owner = $access->owningClass($class);

        return $owner === null || $access->isAvailable($owner->manifest->name);
    }
}
