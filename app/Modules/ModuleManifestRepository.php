<?php

declare(strict_types=1);

namespace App\Modules;

use App\Modules\Contracts\InstalledModule;
use App\Modules\Contracts\ModuleManifest;

final class ModuleManifestRepository
{
    private readonly InstalledModuleCatalog $catalog;

    public function __construct(
        private readonly ModuleStateRepository $states,
        private readonly ?string $modulesPath = null,
        ?InstalledModuleCatalog $catalog = null,
    ) {
        $this->catalog = $modulesPath !== null
            ? new InstalledModuleCatalog
            : ($catalog ?? app(InstalledModuleCatalog::class));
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
        return $this->catalog->installed($this->manifestDirectories());
    }

    public function installedModule(string $identifier): ?InstalledModule
    {
        return $this->catalog->findByIdentifier($this->manifestDirectories(), $identifier);
    }

    public function owningFile(string $file): ?InstalledModule
    {
        return $this->catalog->owningFile(
            $this->manifestDirectories(),
            $file,
            allowCoreFastPath: $this->modulesPath === null,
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

        if ((bool) config('modules.scan.enabled', false)) {
            foreach (config()->array('modules.scan.paths', []) as $path) {
                if (is_string($path) && $path !== '') {
                    $directories[] = $path;
                }
            }
        }

        return $directories;
    }
}
