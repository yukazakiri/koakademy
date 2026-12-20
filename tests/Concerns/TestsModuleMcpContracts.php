<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Mcp\ModuleMcpRegistry;
use App\Modules\CompatibilityChecker;
use App\Modules\ModuleAccessService;
use App\Modules\ModuleManifestRepository;
use App\Modules\ModulePermissionService;
use App\Modules\ModuleStateRepository;
use App\Services\GeneralSettingsService;
use Illuminate\Support\Facades\File;

/**
 * Reusable test harness for verifying module MCP discovery, persona scoping,
 * disable/enable lifecycle, and dynamic AI agent bridge integration.
 */
trait TestsModuleMcpContracts
{
    protected string $moduleMcpStatusesBackupPath = '';

    /**
     * Isolate modules_statuses.json to a temporary copy for the duration of a test
     * and reset all module/MCP container singletons.
     */
    protected function bootIsolatedModuleMcpEnvironment(bool $scanVendor = true): void
    {
        $tempPath = storage_path('framework/testing/mcp_modules_statuses_'.uniqid('', true).'.json');
        File::ensureDirectoryExists(dirname($tempPath));

        $source = base_path('modules_statuses.json');
        File::put($tempPath, File::exists($source) ? (string) File::get($source) : "{}\n");
        $this->moduleMcpStatusesBackupPath = $tempPath;

        config([
            'modules.statuses-file' => $tempPath,
            'modules.scan.enabled' => $scanVendor,
        ]);

        $this->resetModuleMcpServices();
        app(ModulePermissionService::class)->sync();
    }

    protected function teardownIsolatedModuleMcpEnvironment(): void
    {
        ModuleMcpRegistry::clearContributors();

        if ($this->moduleMcpStatusesBackupPath !== '' && File::exists($this->moduleMcpStatusesBackupPath)) {
            File::delete($this->moduleMcpStatusesBackupPath);
        }

        $this->moduleMcpStatusesBackupPath = '';
        $this->resetModuleMcpServices();
    }

    protected function resetModuleMcpServices(): void
    {
        foreach ([
            ModuleStateRepository::class,
            ModuleManifestRepository::class,
            ModuleAccessService::class,
            CompatibilityChecker::class,
            ModuleMcpRegistry::class,
            GeneralSettingsService::class,
        ] as $service) {
            app()->forgetInstance($service);
        }
    }
}
