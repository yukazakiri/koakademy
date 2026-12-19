<?php

declare(strict_types=1);

namespace App\Mcp\Methods;

use App\Mcp\Concerns\EnforcesModuleMcpAccess;
use App\Mcp\ModuleMcpRegistry;
use App\Modules\ModuleAccessService;
use Generator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Methods\ReadResource;
use Laravel\Mcp\Server\Resource as McpResource;
use Laravel\Mcp\Server\ResourceInvoker;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use ReflectionProperty;
use Throwable;

final class AuthorizedReadResource extends ReadResource
{
    use EnforcesModuleMcpAccess;

    /**
     * @return Generator<JsonRpcResponse>|JsonRpcResponse
     *
     * @throws JsonRpcException
     */
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $request->validate([
            'uri' => ['nullable', 'string'],
        ]);

        $rawUri = $request->get('uri');
        $uri = is_string($rawUri) ? $rawUri : null;
        $hiddenByRegistration = false;
        $foundViaInstalledFallback = false;

        try {
            $resource = $this->resolveResource($uri, $context);
        } catch (InvalidArgumentException $invalidArgumentException) {
            if ($uri === null || $uri === '') {
                throw new JsonRpcException(
                    $invalidArgumentException->getMessage(),
                    ErrorCode::INVALID_PARAMS->value,
                    $request->id,
                );
            }

            $resource = $this->findConfiguredResource($context, $uri);

            if (! $resource instanceof McpResource) {
                $resource = Container::getInstance()->make(ModuleMcpRegistry::class)->findInstalledResourceByUri($uri);
                $foundViaInstalledFallback = $resource instanceof McpResource;
            }

            if (! $resource instanceof McpResource) {
                throw new JsonRpcException(
                    $invalidArgumentException->getMessage(),
                    ErrorCode::INVALID_PARAMS->value,
                    $request->id,
                    ['uri' => $uri],
                );
            }

            $hiddenByRegistration = true;
        }

        $resolvedUri = (string) $uri;
        $container = Container::getInstance();
        $container->make(ModuleMcpRegistry::class)->recordDispatchedOwner(
            $container->make(ModuleAccessService::class)->owningClass($resource::class),
        );

        try {
            $this->enforceModuleAccess($resource);
        } catch (AuthorizationException $exception) {
            throw new JsonRpcException(
                $exception->getMessage(),
                ErrorCode::INVALID_PARAMS->value,
                $request->id,
            );
        }

        if ($foundViaInstalledFallback) {
            throw new JsonRpcException(
                'You are not authorized to access this resource.',
                ErrorCode::INVALID_PARAMS->value,
                $request->id,
            );
        }

        if ($hiddenByRegistration || ! $resource->eligibleForRegistration()) {
            return $this->invokeHiddenResourceFailClosed($resource, $resolvedUri, $request);
        }

        /** @var array<int, Response|ResponseFactory|string>|iterable<Response|ResponseFactory|string>|Response|ResponseFactory|string $response */
        $response = $this->callHandler(fn (): mixed => (new ResourceInvoker)->invoke($resource, $resolvedUri), $request);

        return ! $response instanceof Response && ! $response instanceof ResponseFactory && is_iterable($response)
            ? $this->toJsonRpcStreamedResponse($request, $response, $this->serializable($resource, $resolvedUri))
            : $this->toJsonRpcResponse($request, $response, $this->serializable($resource, $resolvedUri));
    }

    /**
     * @throws JsonRpcException
     */
    private function invokeHiddenResourceFailClosed(McpResource $resource, string $uri, JsonRpcRequest $request): JsonRpcResponse
    {
        $startedTransaction = false;

        try {
            DB::beginTransaction();
            $startedTransaction = true;
        } catch (Throwable) {
            // Proceeding without a savepoint when no database connection is configured.
        }

        try {
            (new ResourceInvoker)->invoke($resource, $uri);
        } catch (Throwable $exception) {
            if ($exception instanceof AuthenticationException || $exception instanceof AuthorizationException) {
                throw new JsonRpcException(
                    $exception->getMessage(),
                    ErrorCode::INVALID_PARAMS->value,
                    $request->id,
                );
            }

            throw new JsonRpcException(
                'You are not authorized to access this resource.',
                ErrorCode::INVALID_PARAMS->value,
                $request->id,
            );
        } finally {
            if ($startedTransaction) {
                try {
                    if (DB::transactionLevel() > 0) {
                        DB::rollBack();
                    }
                } catch (Throwable) {
                    // Best-effort rollback of the isolation savepoint.
                }
            }
        }

        Log::warning('mcp.hidden_resource_missing_handle_guard', [
            'uri' => $uri,
            'resource' => $resource::class,
        ]);

        throw new JsonRpcException(
            'You are not authorized to access this resource.',
            ErrorCode::INVALID_PARAMS->value,
            $request->id,
        );
    }

    private function findConfiguredResource(ServerContext $context, string $uri): ?McpResource
    {
        $property = new ReflectionProperty($context, 'resources');
        /** @var array<int, McpResource|string> $configured */
        $configured = $property->getValue($context);
        $container = Container::getInstance();

        foreach ($configured as $entry) {
            if ($entry instanceof McpResource) {
                $candidate = $entry;
            } elseif (is_subclass_of($entry, McpResource::class)) {
                /** @var McpResource $candidate */
                $candidate = $container->make($entry);
            } else {
                continue;
            }

            if ($candidate instanceof HasUriTemplate) {
                $template = $candidate->uriTemplate();
                if ((string) $template === $uri || $template->match($uri) !== null) {
                    return $candidate;
                }

                continue;
            }

            if ($candidate->uri() === $uri) {
                return $candidate;
            }
        }

        return null;
    }
}
