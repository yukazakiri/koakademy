<?php

declare(strict_types=1);

namespace App\Filament\Plugins;

use App\Modules\Contracts\InstalledModule;
use App\Modules\ModuleAccessService;
use App\Modules\ModuleManifestRepository;
use App\Modules\ModuleStateRepository;
use Coolsam\Modules\Concerns\ModuleFilamentPlugin;
use Coolsam\Modules\Enums\ConfigMode;
use Coolsam\Modules\ModulesPlugin;
use Filament\Contracts\Plugin;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Override;

final class DiscoveredModulesPlugin extends ModulesPlugin
{
    #[Override]
    public function register(Panel $panel): void
    {
        parent::register($panel);

        $mode = ConfigMode::tryFrom(config()->string('filament-modules.mode', ConfigMode::BOTH->value));
        if (! $mode?->shouldRegisterPlugins() || ! config('filament-modules.auto-register-plugins', false)) {
            return;
        }

        $states = app(ModuleStateRepository::class);

        foreach (app(ModuleManifestRepository::class)->installed() as $module) {
            if ($states->isEnabled($module->manifest->name)) {
                continue;
            }

            $discovered = false;

            foreach ($module->classesIn('app/Filament', 'Plugin.php') as $class) {
                if (
                    ! is_subclass_of($class, Plugin::class)
                    || ! in_array(ModuleFilamentPlugin::class, class_uses_recursive($class), true)
                ) {
                    continue;
                }

                // Coolsam's ModuleFilamentPlugin::register() returns early when a module is
                // disabled at worker boot. Discover components once per module and run each
                // plugin's afterRegister() hook so enabling the module at runtime activates
                // routes, navigation, and widgets immediately with zero worker restart;
                // ModuleAwareNavigationManager, EnsureModuleEnabled, ModuleAvailabilityHook,
                // Dashboard, and ModuleAwareGlobalSearchProvider gate every surface dynamically.
                if (! $discovered) {
                    $this->discoverModuleFilamentComponents($panel, $module);
                    $discovered = true;
                }

                $plugin = $class::make();
                if (method_exists($plugin, 'afterRegister')) {
                    $plugin->afterRegister($panel);
                }
            }
        }
    }

    #[Override]
    public function boot(Panel $panel): void
    {
        $mode = ConfigMode::tryFrom(config()->string('filament-modules.mode', ConfigMode::BOTH->value));
        if (! $mode?->shouldRegisterPanels()) {
            return;
        }
        $panels = $this->getModulePanelEntries();
        if ($panels === []) {
            return;
        }
        $group = config()->string('filament-modules.panels.group', 'Panels');
        $panel->navigationGroups([NavigationGroup::make($group)]);
        $items = [];
        foreach ($panels as ['module' => $moduleName, 'panel' => $modulePanel]) {
            $items[] = NavigationItem::make($modulePanel->getBrandName() ?: $modulePanel->getId())
                ->group($group)
                ->sort(config()->integer('filament-modules.panels.group-sort', 0))
                ->url($modulePanel->getUrl())
                ->openUrlInNewTab(config()->boolean('filament-modules.panels.open-in-new-tab', false))
                ->visible(static fn (): bool => app(ModuleAccessService::class)->isAvailable($moduleName));
        }
        $panel->navigationItems($items);
    }

    /** @return list<class-string<Plugin>> */
    #[Override]
    protected function getModulePlugins(): array
    {
        if (! config('filament-modules.auto-register-plugins', false)) {
            return [];
        }
        $plugins = [];
        foreach (app(ModuleManifestRepository::class)->installed() as $module) {
            foreach ($module->classesIn('app/Filament', 'Plugin.php') as $class) {
                if (is_subclass_of($class, Plugin::class)) {
                    $plugins[] = $class;
                }
            }
        }

        return $plugins;
    }

    /** @return list<Panel> */
    #[Override]
    protected function getModulePanels(): array
    {
        return array_values(array_map(
            static fn (array $entry): Panel => $entry['panel'],
            $this->getModulePanelEntries(),
        ));
    }

    /** @return list<array{module: string, panel: Panel}> */
    private function getModulePanelEntries(): array
    {
        $panels = [];
        foreach (app(ModuleManifestRepository::class)->installed() as $module) {
            foreach ($module->classesIn('app/Providers/Filament') as $class) {
                if (is_subclass_of($class, PanelProvider::class)) {
                    $provider = app($class);
                    if ($provider instanceof PanelProvider) {
                        $panels[] = [
                            'module' => $module->manifest->name,
                            'panel' => $provider->panel(Panel::make()),
                        ];
                    }
                }
            }
        }

        return $panels;
    }

    private function discoverModuleFilamentComponents(Panel $panel, InstalledModule $module): void
    {
        $directories = [
            'app/Filament/Pages' => 'discoverPages',
            'app/Filament/Resources' => 'discoverResources',
            'app/Filament/Widgets' => 'discoverWidgets',
            'app/Livewire' => 'discoverLivewireComponents',
        ];

        if ((bool) config('filament-modules.clusters.enabled', false)) {
            $directories['app/Filament/Clusters'] = 'discoverClusters';
        }

        foreach ($directories as $relativePath => $method) {
            $namespace = $module->namespaceForDirectory($relativePath);
            if ($namespace === null) {
                continue;
            }

            $fullPath = $module->path.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            if (! is_dir($fullPath)) {
                continue;
            }

            $panel->{$method}(in: $fullPath, for: $namespace);
        }
    }
}
