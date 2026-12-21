<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Runtime\ExtensionInstallerService;
use Illuminate\Console\Command;
use Override;
use Throwable;

final class RollbackModule extends Command
{
    #[Override]
    protected $signature = 'modules:rollback {module : runtime-installed module name or alias}';

    #[Override]
    protected $description = 'Roll back a runtime-installed extension to its previous version or bundled image copy.';

    public function handle(ExtensionInstallerService $installer): int
    {
        try {
            $result = $installer->rollback((string) $this->argument('module'));
            $this->info($result->message);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
