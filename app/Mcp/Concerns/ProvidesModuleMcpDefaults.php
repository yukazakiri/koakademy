<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Modules\Contracts\InstalledModule;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Resource as McpResource;
use Laravel\Mcp\Server\Tool;

/**
 * Default empty implementations for `App\Mcp\Contracts\ModuleMcpContributor`.
 * Use this trait on a `final class ... implements ModuleMcpContributor` and
 * override only the methods your module needs.
 */
trait ProvidesModuleMcpDefaults
{
    /**
     * @return list<class-string<Tool>>
     */
    public function tools(InstalledModule $module): array
    {
        return [];
    }

    /**
     * @return list<class-string<McpResource>>
     */
    public function resources(InstalledModule $module): array
    {
        return [];
    }

    /**
     * @return list<class-string<Prompt>>
     */
    public function prompts(InstalledModule $module): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    public function skills(InstalledModule $module): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    public function redactKeys(InstalledModule $module): array
    {
        return [];
    }

    public function instructions(InstalledModule $module): ?string
    {
        return null;
    }
}
