<?php

declare(strict_types=1);

namespace App\Mcp\Methods;

use App\Mcp\Concerns\EnforcesModuleMcpAccess;
use App\Mcp\ModuleMcpRegistry;
use App\Modules\ModuleAccessService;
use Generator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use InvalidArgumentException;
use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Methods\GetPrompt;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use ReflectionProperty;

final class AuthorizedGetPrompt extends GetPrompt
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
            'name' => ['nullable', 'string'],
        ]);

        $rawName = $request->get('name');
        $name = is_string($rawName) ? $rawName : null;
        $hiddenByRegistration = false;

        try {
            $prompt = $this->resolvePrompt($name, $context);
        } catch (InvalidArgumentException $invalidArgumentException) {
            if ($name === null || $name === '') {
                throw new JsonRpcException(
                    $invalidArgumentException->getMessage(),
                    ErrorCode::INVALID_PARAMS->value,
                    $request->id,
                );
            }

            $prompt = $this->findConfiguredPrompt($context, $name)
                ?? Container::getInstance()->make(ModuleMcpRegistry::class)->findInstalledPromptByName($name);

            if (! $prompt instanceof Prompt) {
                throw new JsonRpcException(
                    $invalidArgumentException->getMessage(),
                    ErrorCode::INVALID_PARAMS->value,
                    $request->id,
                );
            }

            $hiddenByRegistration = true;
        }

        $container = Container::getInstance();
        $container->make(ModuleMcpRegistry::class)->recordDispatchedOwner(
            $container->make(ModuleAccessService::class)->owningClass($prompt::class),
        );

        try {
            $this->enforceModuleAccess($prompt);
        } catch (AuthorizationException $exception) {
            throw new JsonRpcException(
                $exception->getMessage(),
                ErrorCode::INVALID_PARAMS->value,
                $request->id,
            );
        }

        if ($hiddenByRegistration || ! $prompt->eligibleForRegistration()) {
            throw new JsonRpcException(
                'You are not authorized to access this prompt.',
                ErrorCode::INVALID_PARAMS->value,
                $request->id,
            );
        }

        // @phpstan-ignore-next-line
        $response = $this->callHandler(fn (): mixed => Container::getInstance()->call([$prompt, 'handle']), $request);

        /** @var array<int, Response|ResponseFactory|string>|iterable<Response|ResponseFactory|string>|Response|ResponseFactory|string $response */
        return ! $response instanceof Response && ! $response instanceof ResponseFactory && is_iterable($response)
            ? $this->toJsonRpcStreamedResponse($request, $response, $this->serializable($prompt))
            : $this->toJsonRpcResponse($request, $response, $this->serializable($prompt));
    }

    private function findConfiguredPrompt(ServerContext $context, string $name): ?Prompt
    {
        $property = new ReflectionProperty($context, 'prompts');
        /** @var array<int, Prompt|string> $configured */
        $configured = $property->getValue($context);
        $container = Container::getInstance();

        foreach ($configured as $entry) {
            if ($entry instanceof Prompt) {
                $candidate = $entry;
            } elseif (is_subclass_of($entry, Prompt::class)) {
                /** @var Prompt $candidate */
                $candidate = $container->make($entry);
            } else {
                continue;
            }

            if ($candidate->name() === $name) {
                return $candidate;
            }
        }

        return null;
    }
}
