<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Runtime\ExtensionInstallerService;
use Illuminate\Console\Command;
use Override;
use Throwable;

final class UninstallModule extends Command
{
    #[Override]
    protected $signature = 'modules:uninstall {module : runtime-installed module name or alias}';

    #[Override]
    protected $description = 'Disable and remove a runtime-installed extension while preserving database tables.';

    public function handle(ExtensionInstallerService $installer): int
    {
        try {
            $result = $installer->uninstall((string) $this->argument('module'));
            $this->info($result->message);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
