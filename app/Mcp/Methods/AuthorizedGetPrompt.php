<?php

declare(strict_types=1);

namespace App\Mcp\Methods;

use App\Mcp\Concerns\EnforcesModuleMcpAccess;
use App\Mcp\ModuleMcpRegistry;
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
use Laravel\Mcp\Server\Methods\GetPrompt;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use ReflectionProperty;
use Throwable;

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
            return $this->invokeHiddenPromptFailClosed($prompt, $request);
        }

        // @phpstan-ignore-next-line
        $response = $this->callHandler(fn (): mixed => Container::getInstance()->call([$prompt, 'handle']), $request);

        /** @var array<int, Response|ResponseFactory|string>|iterable<Response|ResponseFactory|string>|Response|ResponseFactory|string $response */
        return ! $response instanceof Response && ! $response instanceof ResponseFactory && is_iterable($response)
            ? $this->toJsonRpcStreamedResponse($request, $response, $this->serializable($prompt))
            : $this->toJsonRpcResponse($request, $response, $this->serializable($prompt));
    }

    /**
     * @throws JsonRpcException
     */
    private function invokeHiddenPromptFailClosed(Prompt $prompt, JsonRpcRequest $request): JsonRpcResponse
    {
        $startedTransaction = false;

        try {
            DB::beginTransaction();
            $startedTransaction = true;
        } catch (Throwable) {
            // Proceeding without a savepoint when no database connection is configured.
        }

        try {
            // @phpstan-ignore-next-line
            Container::getInstance()->call([$prompt, 'handle']);
        } catch (AuthenticationException|AuthorizationException $exception) {
            throw new JsonRpcException(
                $exception->getMessage(),
                ErrorCode::INVALID_PARAMS->value,
                $request->id,
            );
        } catch (Throwable) {
            throw new JsonRpcException(
                'You are not authorized to access this prompt.',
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

        Log::warning('mcp.hidden_prompt_missing_handle_guard', [
            'prompt' => $prompt->name(),
            'class' => $prompt::class,
        ]);

        throw new JsonRpcException(
            'You are not authorized to access this prompt.',
            ErrorCode::INVALID_PARAMS->value,
            $request->id,
        );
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
