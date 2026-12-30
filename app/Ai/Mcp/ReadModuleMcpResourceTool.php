<?php

declare(strict_types=1);

namespace App\Ai\Mcp;

use App\Mcp\Concerns\EnforcesModuleMcpAccess;
use App\Mcp\ModuleMcpRegistry;
use App\Models\McpAuditLog;
use App\Models\User;
use App\Modules\ModuleAccessService;
use App\Services\TenantContext;
use BackedEnum;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response as McpResponse;
use Laravel\Mcp\ResponseFactory as McpResponseFactory;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource as McpResource;
use Stringable;
use Throwable;

/**
 * Dynamically reads an active, caller-authorized `module://...` MCP resource
 * with full fail-closed module, capability, and persona authorization checks.
 */
final class ReadModuleMcpResourceTool implements Tool
{
    use EnforcesModuleMcpAccess;

    public function name(): string
    {
        return 'read-module-mcp-resource';
    }

    public function description(): Stringable|string
    {
        return 'Read a read-only KoAkademy extension module MCP resource by URI (e.g. "module://announcement/active-feed" or "module://library-system/catalog-summary") discovered via discover-module-capabilities.';
    }

    public function handle(Request $request): Stringable|string
    {
        $startedAt = microtime(true);
        $user = Auth::user();
        $uri = is_scalar($request['uri'] ?? null) ? mb_trim((string) $request['uri']) : '';

        if (! $user instanceof User) {
            return $this->errorPayload($uri, 'Authentication is required.', denied: true);
        }

        if ($user->suspended_at !== null) {
            return $this->errorPayload($uri, 'Your account has been suspended.', denied: true);
        }

        if ($uri === '' || ! str_starts_with($uri, 'module://')) {
            return $this->errorPayload($uri, 'A valid module:// resource URI is required.', denied: false);
        }

        $registry = app(ModuleMcpRegistry::class);
        $resource = $registry->findActiveResourceByUri($uri);
        $owner = $resource instanceof McpResource
            ? (app(ModuleAccessService::class)->owningClass($resource::class) ?? $registry->owningModuleForClass($resource::class))
            : $registry->ownerForPrimitive('resources/read', $uri);

        if (! $resource instanceof McpResource) {
            $installed = $registry->findInstalledResourceByUri($uri);
            $message = $installed instanceof McpResource
                ? "Module resource [{$uri}] is unavailable or disabled for your current role or school."
                : "Module resource [{$uri}] was not found. Call discover-module-capabilities to inspect available module resources.";

            $this->recordAudit($user, $uri, $owner?->manifest->name, $installed instanceof McpResource ? 'denied' : 'error', $startedAt);

            return $this->errorPayload($uri, $message, denied: $installed instanceof McpResource);
        }

        try {
            $this->enforceModuleAccess($resource);

            if (! $resource->eligibleForRegistration()) {
                throw new AuthorizationException("You are not authorized to read module resource [{$uri}].");
            }

            $params = [];
            if ($resource instanceof HasUriTemplate) {
                $matched = $resource->uriTemplate()->match($uri);
                if (is_array($matched)) {
                    $params = $matched;
                }
            }

            $content = $this->invokeResource($resource, $uri, $params);
            $this->recordAudit($user, $uri, $owner?->manifest->name, 'ok', $startedAt);

            return $content;
        } catch (AuthorizationException $exception) {
            $this->recordAudit($user, $uri, $owner?->manifest->name, 'denied', $startedAt);

            return $this->errorPayload($uri, $exception->getMessage(), denied: true);
        } catch (Throwable $exception) {
            $this->recordAudit($user, $uri, $owner?->manifest->name, 'error', $startedAt);

            return $this->errorPayload($uri, $exception->getMessage(), denied: false);
        }
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'uri' => $schema->string()->max(255)->description('Exact module:// resource URI returned by discover-module-capabilities.')->required(),
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function invokeResource(McpResource $resource, string $uri, array $params): string
    {
        $container = Container::getInstance();
        $previous = $container->bound(McpRequest::class)
            ? $container->make(McpRequest::class)
            : null;

        $mcpRequest = new McpRequest($params, uri: $uri);
        $container->instance(McpRequest::class, $mcpRequest);

        try {
            $response = $container->call([$resource, 'handle']);

            if ($response instanceof McpResponseFactory) {
                $first = $response->responses()->first();

                return $first instanceof McpResponse ? (string) $first->content() : '';
            }

            if ($response instanceof McpResponse) {
                return (string) $response->content();
            }

            return is_string($response) ? $response : (string) json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        } finally {
            $previous !== null
                ? $container->instance(McpRequest::class, $previous)
                : $container->forgetInstance(McpRequest::class);
        }
    }

    private function errorPayload(string $uri, string $message, bool $denied): string
    {
        return (string) json_encode([
            'error' => true,
            'denied' => $denied,
            'uri' => $uri,
            'message' => $message,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function recordAudit(
        User $user,
        string $uri,
        ?string $moduleName,
        string $status,
        float $startedAt,
    ): void {
        try {
            if (! Schema::hasTable('mcp_audit_logs')) {
                return;
            }

            $attributes = [
                'school_id' => app(TenantContext::class)->getCurrentSchoolId() ?? $user->school_id,
                'user_id' => $user->id,
                'user_role' => $user->role instanceof BackedEnum ? $user->role->value : null,
                'auth_guard' => 'ai_agent',
                'token_or_client_id' => 'dynamic-module-bridge',
                'rpc_method' => 'agent/resources/read',
                'tool_name' => Str::limit($uri, 128, ''),
                'arguments_redacted' => null,
                'status' => $status,
                'http_status' => $status === 'ok' ? 200 : ($status === 'denied' ? 403 : 500),
                'duration_ms' => max(0, (int) round((microtime(true) - $startedAt) * 1000)),
                'ip_address' => request()->ip(),
                'request_id' => \App\Services\Audit\AuditEventContext::requestId(request()),
                'created_at' => now(),
            ];

            if (Schema::hasColumn('mcp_audit_logs', 'module_name')) {
                $attributes['module_name'] = $moduleName;
            }

            McpAuditLog::withoutSchoolScope()->create($attributes);
        } catch (Throwable $exception) {
            Log::warning('mcp.agent_bridge_audit_failed', ['error' => $exception->getMessage()]);
        }
    }
}
