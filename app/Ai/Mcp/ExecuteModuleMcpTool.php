<?php

declare(strict_types=1);

namespace App\Ai\Mcp;

use App\Http\Middleware\AuditMcpRequests;
use App\Mcp\Concerns\EnforcesModuleMcpAccess;
use App\Mcp\ModuleMcpRegistry;
use App\Models\McpAuditLog;
use App\Models\User;
use App\Modules\ModuleAccessService;
use App\Services\TenantContext;
use BackedEnum;
use Generator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Concerns\NormalizesMcpResult;
use Laravel\Ai\Tools\Request;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response as McpResponse;
use Laravel\Mcp\ResponseFactory as McpResponseFactory;
use Laravel\Mcp\Server\Tool as McpTool;
use Stringable;
use Throwable;

/**
 * Dynamically executes any active, caller-authorized module MCP tool with full
 * fail-closed module/capability/persona enforcement, automatic human approval
 * for mutating actions, and redacted MCP audit logging.
 */
final class ExecuteModuleMcpTool implements Approvable, Tool
{
    use EnforcesModuleMcpAccess;
    use InteractsWithApprovals;
    use NormalizesMcpResult;

    public function __construct(
        private readonly bool $readOnlyOnly = false,
    ) {}

    public function name(): string
    {
        return 'execute-module-mcp-tool';
    }

    public function description(): Stringable|string
    {
        return $this->readOnlyOnly
            ? 'Dynamically execute a read-only KoAkademy module MCP tool discovered via discover-module-capabilities. Mutating tools and actions are strictly blocked.'
            : 'Dynamically execute any authorized KoAkademy module MCP tool discovered via discover-module-capabilities. Read-only tools and preview/list actions run immediately; mutating actions require explicit human approval.';
    }

    public function handle(Request $request): Stringable|string
    {
        $startedAt = microtime(true);
        $user = Auth::user();
        $toolName = is_scalar($request['tool_name'] ?? null) ? mb_trim((string) $request['tool_name']) : '';
        $arguments = $this->extractArguments($request);

        if (! $user instanceof User) {
            return $this->errorPayload($toolName, 'Authentication is required.', denied: true);
        }

        if ($user->suspended_at !== null) {
            return $this->errorPayload($toolName, 'Your account has been suspended.', denied: true);
        }

        if ($toolName === '') {
            return $this->errorPayload($toolName, 'The tool_name parameter is required.', denied: false);
        }

        $registry = app(ModuleMcpRegistry::class);
        $tool = $registry->findActiveToolByName($toolName);
        $owner = $tool instanceof McpTool
            ? (app(ModuleAccessService::class)->owningClass($tool::class) ?? $registry->owningModuleForClass($tool::class))
            : $registry->ownerForPrimitive('tools/call', $toolName, $arguments);

        if (! $tool instanceof McpTool) {
            $installed = $registry->findInstalledToolByName($toolName);
            $message = $installed instanceof McpTool
                ? "Module tool [{$toolName}] is unavailable or disabled for your current role or school."
                : "Module tool [{$toolName}] was not found. Call discover-module-capabilities to inspect available module tools.";

            $this->recordAudit($user, $toolName, $owner?->manifest->name, $arguments, $installed instanceof McpTool ? 'denied' : 'error', $startedAt);

            return $this->errorPayload($toolName, $message, denied: $installed instanceof McpTool);
        }

        try {
            $this->enforceModuleAccess($tool);

            if (! $tool->eligibleForRegistration()) {
                throw new AuthorizationException("You are not authorized to access module tool [{$toolName}].");
            }

            if ($this->readOnlyOnly && ! $registry->isToolReadOnly($tool, $arguments)) {
                throw new AuthorizationException("Module tool [{$toolName}] performs mutations and cannot be executed by a read-only agent.");
            }

            $output = $this->invokeMcpTool($tool, $arguments);
            $this->recordAudit($user, $toolName, $owner?->manifest->name, $arguments, 'ok', $startedAt);

            return $output;
        } catch (AuthorizationException $exception) {
            $this->recordAudit($user, $toolName, $owner?->manifest->name, $arguments, 'denied', $startedAt);

            return $this->errorPayload($toolName, $exception->getMessage(), denied: true);
        } catch (Throwable $exception) {
            $this->recordAudit($user, $toolName, $owner?->manifest->name, $arguments, 'error', $startedAt);

            return $this->errorPayload($toolName, $exception->getMessage(), denied: false);
        }
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'tool_name' => $schema->string()->max(128)->description('Exact module MCP tool name returned by discover-module-capabilities (e.g. "announcement-list-active-tool").')->required(),
            'arguments' => $schema->object()->description('JSON object of arguments matching the discovered tool input_schema.')->withoutAdditionalProperties(false),
        ];
    }

    protected function needsApproval(Request $request): Approval|bool
    {
        if ($this->readOnlyOnly) {
            return false;
        }

        $toolName = is_scalar($request['tool_name'] ?? null) ? mb_trim((string) $request['tool_name']) : '';
        if ($toolName === '') {
            return false;
        }

        $registry = app(ModuleMcpRegistry::class);
        $tool = $registry->findActiveToolByName($toolName);
        if (! $tool instanceof McpTool || ! $tool->eligibleForRegistration()) {
            return false;
        }

        $arguments = $this->extractArguments($request);
        if ($registry->isToolReadOnly($tool, $arguments)) {
            return false;
        }

        $owner = app(ModuleAccessService::class)->owningClass($tool::class)
            ?? $registry->owningModuleForClass($tool::class);
        $moduleLabel = $owner?->manifest->name ?? 'module';
        $rawAction = $arguments['action'] ?? null;
        $actionSuffix = is_scalar($rawAction) && mb_trim((string) $rawAction) !== ''
            ? ' (action: '.mb_trim((string) $rawAction).')'
            : '';

        return Approval::required(
            "Confirm executing {$moduleLabel} tool [{$tool->name()}]{$actionSuffix}? This action modifies institutional records.",
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function invokeMcpTool(McpTool $tool, array $arguments): string
    {
        $container = Container::getInstance();
        $previous = $container->bound(McpRequest::class)
            ? $container->make(McpRequest::class)
            : null;

        $container->instance(McpRequest::class, new McpRequest($arguments));

        try {
            $response = $container->call([$tool, 'handle']);

            return $this->convertResponse($response);
        } finally {
            $previous !== null
                ? $container->instance(McpRequest::class, $previous)
                : $container->forgetInstance(McpRequest::class);
        }
    }

    private function convertResponse(mixed $response): string
    {
        if ($response instanceof McpResponseFactory) {
            $structured = $response->getStructuredContent();

            if (is_array($structured) && $structured !== []) {
                return $this->json($structured);
            }

            return $this->finalResponse($response->responses()->all());
        }

        $items = $response instanceof Generator
            ? iterator_to_array($response, false)
            : [$response];

        return $this->finalResponse($this->normalize($items));
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array<int, McpResponse>
     */
    private function normalize(array $items): array
    {
        return collect($items)->flatMap(fn (mixed $item): array => match (true) {
            $item instanceof McpResponse => [$item],
            $item instanceof McpResponseFactory => $item->responses()->all(),
            is_string($item) => [McpResponse::text($item)],
            is_array($item) => $this->normalize($item),
            default => [],
        })->all();
    }

    /**
     * @param  array<int, McpResponse>  $responses
     */
    private function finalResponse(array $responses): string
    {
        $final = collect($responses)->last(fn (McpResponse $response): bool => ! $response->isNotification());

        if ($final === null) {
            return '';
        }

        $text = (string) $final->content();

        return $final->isError()
            ? $this->errorMessage($text)
            : $text;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractArguments(Request $request): array
    {
        $raw = $request['arguments'] ?? [];
        if (is_string($raw) && mb_trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return is_array($raw) ? $raw : [];
    }

    private function errorPayload(string $toolName, string $message, bool $denied): string
    {
        return (string) json_encode([
            'error' => true,
            'denied' => $denied,
            'tool' => $toolName,
            'message' => $message,
            'guidance' => $denied
                ? 'This account or agent is not permitted to perform that module action. Report the missing permission or scope clearly.'
                : 'The module tool could not be completed. Verify arguments via discover-module-capabilities or report the failure clearly.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function recordAudit(
        User $user,
        string $toolName,
        ?string $moduleName,
        array $arguments,
        string $status,
        float $startedAt,
    ): void {
        try {
            if (! Schema::hasTable('mcp_audit_logs')) {
                return;
            }

            $extraKeys = app(ModuleMcpRegistry::class)->allInstalledRedactKeys();
            $redacted = $arguments !== []
                ? AuditMcpRequests::redactArguments($arguments, 0, $extraKeys)
                : null;

            $attributes = [
                'school_id' => app(TenantContext::class)->getCurrentSchoolId() ?? $user->school_id,
                'user_id' => $user->id,
                'user_role' => $user->role instanceof BackedEnum ? $user->role->value : null,
                'auth_guard' => 'ai_agent',
                'token_or_client_id' => 'dynamic-module-bridge',
                'rpc_method' => 'agent/tools/call',
                'tool_name' => Str::limit($toolName, 128, ''),
                'arguments_redacted' => $redacted,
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
