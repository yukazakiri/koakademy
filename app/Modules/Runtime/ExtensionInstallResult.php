<?php

declare(strict_types=1);

namespace App\Modules\Runtime;

final readonly class ExtensionInstallResult
{
    /**
     * @param  list<string>  $ranMigrations
     */
    public function __construct(
        public string $moduleName,
        public string $action,
        public string $version,
        public ?string $previousVersion = null,
        public array $ranMigrations = [],
        public bool $reloadedOctane = false,
        public bool $restartRequired = false,
        public string $message = '',
    ) {}
}
