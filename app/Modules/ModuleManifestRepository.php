<?php

declare(strict_types=1);

namespace App\Modules;

use App\Modules\Contracts\InstalledModule;
use App\Modules\Contracts\ModuleManifest;
use App\Modules\Runtime\RuntimeExtensionStore;

final class ModuleManifestRepository
{
    private readonly InstalledModuleCatalog $catalog;

    private readonly ?RuntimeExtensionStore $runtimeStore;

    public function __construct(
        private readonly ModuleStateRepository $states,
        private readonly ?string $modulesPath = null,
        ?InstalledModuleCatalog $catalog = null,
        ?RuntimeExtensionStore $runtimeStore = null,
    ) {
        $this->catalog = $modulesPath !== null
            ? new InstalledModuleCatalog
            : ($catalog ?? app(InstalledModuleCatalog::class));
        $this->runtimeStore = $modulesPath !== null
            ? null
            : ($runtimeStore ?? (app()->bound(RuntimeExtensionStore::class) ? app(RuntimeExtensionStore::class) : new RuntimeExtensionStore));
    }

    /**
     * @return list<ModuleManifest>
     */
    public function all(): array
    {
        return array_map(static fn (InstalledModule $module): ModuleManifest => $module->manifest, $this->installed());
    }

    /**
     * @return list<InstalledModule>
     */
    public function installed(): array
    {
        return $this->catalog->installed($this->manifestDirectories(), $this->runtimeDirectories());
    }

    public function installedModule(string $identifier): ?InstalledModule
    {
        return $this->catalog->findByIdentifier($this->manifestDirectories(), $identifier, $this->runtimeDirectories());
    }

    public function owningFile(string $file): ?InstalledModule
    {
        return $this->catalog->owningFile(
            $this->manifestDirectories(),
            $file,
            allowCoreFastPath: $this->modulesPath === null,
            runtimeDirectories: $this->runtimeDirectories(),
        );
    }

    public function find(string $identifier): ?ModuleManifest
    {
        $installed = $this->installedModule($identifier);

        if ($installed === null) {
            return null;
        }

        return (strcasecmp($installed->manifest->name, $identifier) === 0
            || strcasecmp($installed->manifest->alias, $identifier) === 0)
            ? $installed->manifest
            : null;
    }

    /**
     * @return list<ModuleManifest>
     */
    public function enabled(): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (ModuleManifest $manifest): bool => $this->states->isEnabled($manifest->name),
        ));
    }

    public function forgetCache(): void
    {
        $this->catalog->forget();
    }

    /**
     * @return list<string>
     */
    private function manifestDirectories(): array
    {
        if ($this->modulesPath !== null) {
            return is_dir($this->modulesPath) ? [$this->modulesPath] : [];
        }

        $directories = [config()->string('modules.paths.modules', base_path('Modules'))];
        $runtimeActiveRoot = $this->runtimeStore !== null
            ? mb_rtrim(str_replace('\\', '/', $this->runtimeStore->activeRoot()), '/')
            : null;

        if ((bool) config('modules.scan.enabled', false)) {
            foreach (config()->array('modules.scan.paths', []) as $path) {
                if (! is_string($path) || $path === '') {
                    continue;
                }

                // Runtime extensions are overlaid separately via runtimeDirectories()
                // so they intentionally supersede older bundled vendor/ copies without
                // weakening duplicate-identity checks between Modules/ and vendor/.
                $normalized = mb_rtrim(str_replace('\\', '/', $path), '/');
                if ($runtimeActiveRoot !== null && strcasecmp($normalized, $runtimeActiveRoot) === 0) {
                    continue;
                }

                $directories[] = $path;
            }
        }

        return array_values(array_unique($directories));
    }

    /**
     * @return list<string>
     */
    private function runtimeDirectories(): array
    {
        if (
            $this->runtimeStore === null
            || ! (bool) config('modules-marketplace.enabled', false)
            || ! (bool) config('modules-marketplace.runtime_install.enabled', true)
        ) {
            return [];
        }

        return $this->runtimeStore->activeDirectories();
    }
}
