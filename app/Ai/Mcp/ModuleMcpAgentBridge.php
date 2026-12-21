<?php

declare(strict_types=1);

namespace App\Ai\Mcp;

use App\Mcp\ModuleMcpRegistry;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Laravel\Ai\Contracts\Tool;

/**
 * Dynamic bridge connecting KoAkademy's built-in AI agents to every active,
 * caller-authorized extension module's MCP tools, resources, prompts, and skills.
 *
 * Instead of hardcoding module tools into each agent, this bridge exposes three
 * dynamic meta-tools (`discover-module-capabilities`, `execute-module-mcp-tool`,
 * `read-module-mcp-resource`) and injects active module guidance into agent
 * instructions so agents can compose across any installed or runtime-added module.
 */
final class ModuleMcpAgentBridge
{
    public function __construct(
        private readonly ModuleMcpRegistry $registry,
    ) {}

    /**
     * @return list<Tool>
     */
    public function toolsFor(string $agent, bool $readOnly = false): array
    {
        $user = Auth::user();
        if (! $user instanceof User || $user->suspended_at !== null) {
            return [];
        }

        $summary = $this->registry->activeModuleSummaryFor(user: $user, readOnlyOnly: $readOnly);
        if ($summary === []) {
            return [];
        }

        return [
            new DiscoverModuleCapabilitiesTool(readOnlyOnly: $readOnly),
            new ExecuteModuleMcpTool(readOnlyOnly: $readOnly),
            new ReadModuleMcpResourceTool,
        ];
    }

    public function instructionsFor(?User $user = null, bool $readOnly = false): string
    {
        $user ??= Auth::user();
        if (! $user instanceof User || $user->suspended_at !== null) {
            return '';
        }

        $summary = $this->registry->activeModuleSummaryFor(user: $user, readOnlyOnly: $readOnly);
        if ($summary === []) {
            return '';
        }

        $lines = [
            '',
            'Dynamic Installed Module Extensions (MCP):',
            '- You have dynamic access to currently enabled KoAkademy extension modules strictly scoped to the signed-in user\'s role, permissions, active school, and enterprise licenses.',
            '- When a request involves any installed module domain (or spans multiple modules), call `discover-module-capabilities` first to inspect the exact available tools, input schemas, and `module://` resources for this user.',
            '- Use `read-module-mcp-resource` for read-only `module://` snapshots and `execute-module-mcp-tool` to invoke discovered module tools.',
        ];

        if ($readOnly) {
            $lines[] = '- This specialist agent operates in READ-ONLY module mode: only invoke read-only module tools or read-only actions.';
        } else {
            $lines[] = '- Always execute read-only/preview actions before any mutating module tool action; mutating module actions automatically require human confirmation.';
        }

        $lines[] = '- Never fabricate module records or probe excluded modules (such as StudentMedicalRecords).';
        $lines[] = '- Currently active modules for this user:';

        foreach ($summary as $module) {
            $counts = sprintf(
                '%d tool(s), %d resource(s), %d prompt(s)',
                $module['tools_count'],
                $module['resources_count'],
                $module['prompts_count'],
            );
            $guidance = $module['instructions'] !== [] ? ' — '.implode(' ', $module['instructions']) : '';
            $lines[] = "  - {$module['name']} (prefix `{$module['prefix']}-`, {$counts}){$guidance}";
        }

        return implode("\n", $lines);
    }
}
