<?php

declare(strict_types=1);

namespace App\Ai\Mcp;

use App\Mcp\ModuleMcpRegistry;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Dynamically discovers installed and enabled module MCP tools, resources,
 * prompts, and skills authorized for the current caller's persona, school,
 * permissions, and enterprise capabilities.
 */
final class DiscoverModuleCapabilitiesTool implements Tool
{
    public function __construct(
        private readonly bool $readOnlyOnly = false,
    ) {}

    public function name(): string
    {
        return 'discover-module-capabilities';
    }

    public function description(): Stringable|string
    {
        return $this->readOnlyOnly
            ? 'Dynamically discover active KoAkademy extension module read-only MCP tools, resources, prompts, and skills available to the current user. Call this whenever a request involves an installed module (such as announcements, library, forms, online resources, inventory, notifications, or enterprise reporting).'
            : 'Dynamically discover active KoAkademy extension module MCP tools, resources, prompts, and skills available to the current user (including exact parameter schemas and read-only vs approval-gated actions). Call this whenever a request involves an installed module.';
    }

    public function handle(Request $request): Stringable|string
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return (string) json_encode([
                'error' => true,
                'message' => 'Authentication is required to discover module capabilities.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }

        if ($user->suspended_at !== null) {
            return (string) json_encode([
                'error' => true,
                'denied' => true,
                'message' => 'Your account has been suspended.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }

        $query = is_scalar($request['query'] ?? null) ? mb_trim((string) $request['query']) : null;
        $module = is_scalar($request['module'] ?? null) ? mb_trim((string) $request['module']) : null;
        $kind = is_scalar($request['kind'] ?? null) ? mb_strtolower(mb_trim((string) $request['kind'])) : 'all';
        if (! in_array($kind, ['all', 'tools', 'resources', 'prompts', 'skills'], true)) {
            $kind = 'all';
        }

        $requestedReadOnly = isset($request['read_only']) && filter_var($request['read_only'], FILTER_VALIDATE_BOOLEAN);
        $effectiveReadOnly = $this->readOnlyOnly || $requestedReadOnly;
        $includeSchemas = ! isset($request['include_schemas'])
            || filter_var($request['include_schemas'], FILTER_VALIDATE_BOOLEAN);

        $modules = app(ModuleMcpRegistry::class)->catalogFor(
            user: $user,
            moduleFilter: $module !== '' ? $module : null,
            query: $query !== '' ? $query : null,
            readOnlyOnly: $effectiveReadOnly,
            includeSchemas: $includeSchemas,
        );

        if ($kind !== 'all') {
            $modules = array_values(array_filter(array_map(
                static function (array $entry) use ($kind): array {
                    foreach (['tools', 'resources', 'prompts', 'skills'] as $section) {
                        if ($section !== $kind) {
                            $entry[$section] = [];
                        }
                    }

                    return $entry;
                },
                $modules,
            ), static fn (array $entry): bool => $entry[$kind] !== []));
        }

        return (string) json_encode([
            'read_only_mode' => $effectiveReadOnly,
            'modules_count' => count($modules),
            'modules' => $modules,
            'usage_hint' => $effectiveReadOnly
                ? 'Use execute-module-mcp-tool with read-only tools/actions or read-module-mcp-resource with module:// URIs to inspect module records.'
                : 'Use execute-module-mcp-tool with the exact tool_name and arguments matching input_schema, or read-module-mcp-resource for module:// URIs. Always run preview/read actions before mutating actions.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->max(120)->description('Optional search keywords (e.g. "library hold", "announcement", "form invitations", "low stock").'),
            'module' => $schema->string()->max(80)->description('Optional module name, alias, or prefix filter (e.g. "LibrarySystem", "forms", "announcement").'),
            'kind' => $schema->string()->enum(['all', 'tools', 'resources', 'prompts', 'skills'])->description('Optional primitive category filter (defaults to "all").'),
            'read_only' => $schema->boolean()->description('When true, return only strictly read-only tools and tools with read-only actions.'),
            'include_schemas' => $schema->boolean()->description('Include JSON input schemas for each discovered tool (defaults to true).'),
        ];
    }
}
