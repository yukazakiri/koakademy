<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Runtime\ExtensionInstallerService;
use Illuminate\Console\Command;
use Override;
use Throwable;

final class InstallModule extends Command
{
    #[Override]
    protected $signature = 'modules:install
                            {module : module name, alias, or Composer package from the signed registry}
                            {--release= : specific semantic version to install (defaults to latest release)}
                            {--disabled : install without immediately enabling the module}
                            {--refresh : force-refresh the signed registry catalog before downloading}';

    #[Override]
    protected $description = 'Download, verify, and install or update a signed extension into runtime storage.';

    public function handle(ExtensionInstallerService $installer): int
    {
        $module = (string) $this->argument('module');
        $version = $this->option('release');

        try {
            $result = $installer->install(
                identifier: $module,
                targetVersion: is_string($version) && mb_trim($version) !== '' ? mb_trim($version) : null,
                enableAfterInstall: ! (bool) $this->option('disabled'),
                forceRefreshCatalog: (bool) $this->option('refresh'),
            );

            $this->info($result->message);

            if ($result->ranMigrations !== []) {
                $this->line('Applied migrations: '.implode(', ', $result->ranMigrations));
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
