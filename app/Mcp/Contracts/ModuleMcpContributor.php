<?php

declare(strict_types=1);

namespace App\Mcp\Contracts;

use App\Modules\Contracts\InstalledModule;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Resource as McpResource;
use Laravel\Mcp\Server\Tool;

/**
 * Optional programmatic extension point for modules that want to compute their
 * MCP tools, resources, prompts, skills, redact keys, or instructions dynamically
 * at runtime instead of (or in addition to) static `module.json` declarations.
 *
 * Register either via `"mcp": { "contributor": "Modules\\MyMod\\Mcp\\MyContributor" }`
 * in `module.json` or programmatically via `ModuleMcpRegistry::registerContributor()`.
 */
interface ModuleMcpContributor
{
    /**
     * @return list<class-string<Tool>>
     */
    public function tools(InstalledModule $module): array;

    /**
     * @return list<class-string<McpResource>>
     */
    public function resources(InstalledModule $module): array;

    /**
     * @return list<class-string<Prompt>>
     */
    public function prompts(InstalledModule $module): array;

    /**
     * Relative paths inside the module root (e.g. `resources/mcp/skills`).
     *
     * @return list<string>
     */
    public function skills(InstalledModule $module): array;

    /**
     * Argument/field key fragments to redact from MCP audit logs.
     *
     * @return list<string>
     */
    public function redactKeys(InstalledModule $module): array;

    /**
     * Dynamic instructions snippet appended to MCP server & AI agent prompts when active.
     */
    public function instructions(InstalledModule $module): ?string;
}
