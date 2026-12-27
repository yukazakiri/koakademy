<?php

declare(strict_types=1);

namespace App\Mcp\Methods;

use App\Mcp\Concerns\EnforcesModuleMcpAccess;
use App\Mcp\ModuleMcpRegistry;
use App\Modules\ModuleAccessService;
use Generator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\ToolInvoker;
use Laravel\Mcp\Server\Tools\ExecuteTools;
use Laravel\Mcp\Server\Tools\ToolSearch;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * Custom tools/call handler that preserves shouldRegister() hiding in tools/list
 * while routing direct unauthorized tool invocations through fail-closed authorization
 * checks. A hidden tool is rejected before its handler runs.
 */
final class AuthorizedCallTool extends CallTool
{
    use EnforcesModuleMcpAccess;

    /**
     * @return JsonRpcResponse|Generator<JsonRpcResponse>
     *
     * @throws JsonRpcException
     */
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $request->validate([
            'name' => ['nullable', 'string'],
        ]);

        if (is_null($request->get('name'))) {
            throw new JsonRpcException(
                'Missing [name] parameter.',
                -32602,
                $request->id,
            );
        }

        $rawName = $request->get('name');
        $toolName = is_string($rawName) ? $rawName : '';

        $tool = $context
            ->tools()
            ->first(fn (Tool $candidate): bool => $candidate->name() === $toolName);

        $foundViaInstalledFallback = false;

        if (! $tool instanceof Tool) {
            $tool = $this->findConfiguredTool($context, $toolName);

            if (! $tool instanceof Tool) {
                $tool = Container::getInstance()->make(ModuleMcpRegistry::class)->findInstalledToolByName($toolName);
                $foundViaInstalledFallback = $tool instanceof Tool;
            }
        }

        if (! $tool instanceof Tool) {
            throw new JsonRpcException(
                "Tool [{$toolName}] not found.",
                -32602,
                $request->id,
            );
        }

        $container = Container::getInstance();
        $registry = $container->make(ModuleMcpRegistry::class);
        $access = $container->make(ModuleAccessService::class);
        if (! $tool instanceof ExecuteTools) {
            $registry->recordDispatchedOwner($access->owningClass($tool::class));
        }

        try {
            $this->enforceModuleAccess($tool);

            if ($tool instanceof ExecuteTools) {
                $this->enforceExecuteToolsAccess($request, $context);
            }
        } catch (AuthorizationException $exception) {
            return JsonRpcResponse::result(
                $request->id,
                [
                    'content' => [['type' => 'text', 'text' => $exception->getMessage()]],
                    'isError' => true,
                ],
            );
        }

        // Keep module ownership and specific host-gate errors above, but never
        // invoke a hidden handler just to obtain a more specific error message.
        if ($foundViaInstalledFallback || ! $tool->eligibleForRegistration()) {
            return JsonRpcResponse::result(
                $request->id,
                [
                    'content' => [['type' => 'text', 'text' => 'You are not authorized to access this tool.']],
                    'isError' => true,
                ],
            );
        }

        if ($context->headers instanceof HeaderBag) {
            $this->validateMirroredHeaders($tool, $request, $context->headers);
        }

        return (new ToolInvoker)->invoke($tool, $request);
    }

    /**
     * @throws AuthorizationException
     */
    private function enforceExecuteToolsAccess(JsonRpcRequest $request, ServerContext $context): void
    {
        $arguments = $request->get('arguments');
        if (! is_array($arguments)) {
            return;
        }

        $calls = $arguments['calls'] ?? null;
        if (! is_array($calls)) {
            return;
        }

        $container = Container::getInstance();
        $registry = $container->make(ModuleMcpRegistry::class);
        $access = $container->make(ModuleAccessService::class);
        $matchedOwners = [];

        foreach ($calls as $call) {
            if (! is_array($call) || ! is_string($call['name'] ?? null) || $call['name'] === '') {
                continue;
            }

            $targetName = $call['name'];
            $targetTool = $this->findConfiguredTool($context, $targetName);
            $targetFromFallback = false;

            if (! $targetTool instanceof Tool) {
                $targetTool = $registry->findInstalledToolByName($targetName);
                $targetFromFallback = $targetTool instanceof Tool;
            }

            if (! $targetTool instanceof Tool) {
                continue;
            }

            $owner = $access->owningClass($targetTool::class);
            if ($owner !== null) {
                $matchedOwners[$owner->manifest->name] = $owner;
            }

            $this->enforceModuleAccess($targetTool);

            if ($targetFromFallback || ! $targetTool->eligibleForRegistration()) {
                if (count($matchedOwners) === 1) {
                    $registry->recordDispatchedOwner(reset($matchedOwners));
                }
                throw new AuthorizationException('You are not authorized to access this tool.');
            }
        }

        if (count($matchedOwners) === 1) {
            $registry->recordDispatchedOwner(reset($matchedOwners));
        }
    }

    private function findConfiguredTool(ServerContext $context, string $toolName): ?Tool
    {
        $property = new ReflectionProperty($context, 'tools');
        /** @var array<int|string, Tool|string|array<int, Tool|string>> $configured */
        $configured = $property->getValue($context);
        $container = Container::getInstance();

        foreach ($configured as $key => $entry) {
            $items = $key === ToolSearch::class && is_array($entry) ? $entry : [$entry];

            foreach ($items as $item) {
                $candidate = match (true) {
                    $item instanceof Tool => $item,
                    is_string($item) && is_subclass_of($item, Tool::class) => $container->make($item),
                    default => null,
                };

                if ($candidate instanceof Tool && $candidate->name() === $toolName) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
