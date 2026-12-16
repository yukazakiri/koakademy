<?php

declare(strict_types=1);

namespace App\Ai\Mcp;

use App\Models\McpServer;
use App\Services\Ai\AiEndpointGuard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Mcp\Client;
use Laravel\Mcp\Client\Primitives\Tool as ClientTool;
use Laravel\Mcp\Facades\Mcp;
use RuntimeException;
use Throwable;

/**
 * Decides which external MCP servers apply to an agent, and registers each one
 * as a tenant-namespaced MCP client so servers across schools can never collide.
 */
final class McpClientRegistry
{
    public function __construct(
        private readonly McpClientFactory $factory,
    ) {}

    /**
     * Servers that apply to the given agent, in a stable order.
     *
     * @return Collection<int, McpServer>
     */
    public function serversForAgent(string $agent): Collection
    {
        return McpServer::query()
            ->active()
            ->orderBy('name')
            ->get()
            ->filter(fn (McpServer $server): bool => $server->isUsable() && $server->visibleToAgent($agent))
            ->values();
    }

    /**
     * Resolve a registered client by name within the active school scope.
     */
    public function client(string $name): ?Client
    {
        $server = McpServer::query()->active()->where('name', $name)->first();

        if (! $server instanceof McpServer) {
            return null;
        }

        return $this->clientForServer($server);
    }

    /**
     * Build and register a client directly from the given McpServer record under
     * a tenant- and server-ID-namespaced client key so Octane workers or two
     * schools sharing a server name can never collide or bleed credentials.
     */
    public function clientForServer(McpServer $server): ?Client
    {
        if (! $server->isUsable()) {
            return null;
        }

        $clientKey = $this->clientKey($server);

        Mcp::registerClient($clientKey, fn (): Client => $this->factory->make($server));

        try {
            return Mcp::client($clientKey);
        } catch (Throwable $e) {
            Log::warning('mcp.client_build_failed', [
                'school_id' => $server->school_id,
                'server_id' => $server->id,
                'server' => $server->name,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    public function clientKey(McpServer $server): string
    {
        return "school:{$server->school_id}:server:{$server->id}:{$server->name}";
    }

    /**
     * Cache plain discovery metadata, never connected clients or credentials.
     * Rebind cached tools to the current tenant's freshly configured client.
     *
     * @return Collection<int, ClientTool>
     */
    public function tools(McpServer $server): Collection
    {
        if ($server->transport !== McpServer::TRANSPORT_LOCAL) {
            app(AiEndpointGuard::class)->assertSafe((string) $server->url);
        }

        $client = $this->clientForServer($server);

        if ($client === null) {
            throw new RuntimeException('The MCP client could not be configured. Check the server transport and authentication settings.');
        }

        $fetch = fn (): array => $client->tools()->map(fn (ClientTool $tool): array => [
            'name' => $tool->name,
            'title' => $tool->title,
            'description' => $tool->description,
            'inputSchema' => $tool->inputSchema,
            'outputSchema' => $tool->outputSchema,
            'annotations' => $tool->annotations,
            '_meta' => $tool->meta,
        ])->values()->all();

        $ttl = max(0, (int) $server->cache_ttl_seconds);
        $key = 'mcp-tools:'.$server->school_id.':'.hash('sha256', serialize([
            $server->getKey(), $server->name, $server->transport, $server->url,
            $server->command, $server->command_arguments, $server->auth_type,
            $server->getRawOriginal('credentials'), $server->timeout_seconds, $ttl,
        ]));

        $payloads = $ttl > 0 ? Cache::remember($key, $ttl, $fetch) : $fetch();

        return collect($payloads)->map(fn (array $payload): ClientTool => ClientTool::from($client, $payload));
    }

    /**
     * Discover every tool a server advertises, for the administration screen.
     *
     * @return array{tools: list<array{name: string, title: ?string, description: ?string, enabled: bool, read_only: bool, remote_read_only_hint: bool}>, error: ?string}
     */
    public function discover(McpServer $server): array
    {
        if (! $server->isUsable()) {
            return ['tools' => [], 'error' => 'This server is not fully configured.'];
        }

        try {
            $tools = $this->tools($server);
        } catch (Throwable $e) {
            $server->forceFill(['last_error' => Str::limit($e->getMessage(), 500)])->save();

            return ['tools' => [], 'error' => $e->getMessage()];
        }

        $server->forceFill([
            'last_connected_at' => now(),
            'last_error' => null,
        ])->save();

        return [
            'tools' => $tools->map(fn ($tool): array => [
                'name' => $tool->name,
                'title' => $tool->title,
                'description' => $tool->description,
                'enabled' => $server->exposesTool($tool->name),
                'read_only' => $server->isToolMarkedReadOnly($tool->name),
                'remote_read_only_hint' => ($tool->annotations['readOnlyHint'] ?? false) === true,
            ])->values()->all(),
            'error' => null,
        ];
    }
}
