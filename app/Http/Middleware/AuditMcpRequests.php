<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Mcp\ModuleMcpRegistry;
use App\Models\McpAuditLog;
use App\Models\User;
use App\Services\TenantContext;
use BackedEnum;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Passport\AccessToken;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class AuditMcpRequests
{
    /**
     * Sensitive argument keys whose values must always be redacted before storage.
     *
     * @var list<string>
     */
    private const array REDACT_KEYS = [
        'password',
        'password_confirmation',
        'token',
        'secret',
        'api_key',
        'authorization',
        'credentials',
        'lrn',
        'phone',
        'phone_number',
        'contact_number',
        'mobile',
        'email',
        'address',
        'address_line1',
        'home_address',
        'birth_date',
        'birthday',
        'medical',
        'ssn',
        'tin',
        'login_username',
        'wifi_ssid',
        'diagnosis',
        'prescription',
        'treatment',
    ];

    /**
     * Recursively redact sensitive keys and cap long strings before persisting audit entries.
     *
     * @param  array<mixed>  $data
     * @param  list<string>  $extraKeys
     * @return array<mixed>
     */
    public static function redactArguments(array $data, int $depth = 0, array $extraKeys = []): array
    {
        if ($depth > 5) {
            return ['[TRUNCATED]'];
        }

        $result = [];

        foreach ($data as $key => $value) {
            $keyLower = is_string($key) ? mb_strtolower($key) : '';
            if ($keyLower !== '' && self::shouldRedactKey($keyLower, $extraKeys)) {
                $result[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                $result[$key] = self::redactArguments($value, $depth + 1, $extraKeys);
            } elseif (is_string($value)) {
                $result[$key] = Str::limit($value, 200);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = microtime(true);

        $response = $next($request);

        try {
            $this->record($request, $response, $startedAt);
        } catch (Throwable $e) {
            Log::warning('mcp.audit_log_failed', ['exception_type' => $e::class]);
        }

        return $response;
    }

    /**
     * @param  list<string>  $extraKeys
     */
    private static function shouldRedactKey(string $key, array $extraKeys = []): bool
    {
        $keys = self::REDACT_KEYS;
        foreach ($extraKeys as $extraKey) {
            $normalized = mb_strtolower(mb_trim($extraKey));
            if ($normalized !== '') {
                $keys[] = $normalized;
            }
        }

        foreach ($keys as $sensitive) {
            if ($key === $sensitive || str_contains($key, $sensitive)) {
                return true;
            }
        }

        return false;
    }

    private function record(Request $request, Response $response, float $startedAt): void
    {
        if (! Schema::hasTable('mcp_audit_logs')) {
            return;
        }

        $user = $request->user();
        $payload = json_decode((string) $request->getContent(), true);
        if (! is_array($payload)) {
            $payload = [];
        }

        $rpcMethod = is_string($payload['method'] ?? null) ? Str::limit($payload['method'], 128, '') : null;
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
        $rawIdentifier = match ($rpcMethod) {
            'tools/call', 'prompts/get' => is_string($params['name'] ?? null) ? $params['name'] : null,
            'resources/read' => is_string($params['uri'] ?? null) ? $params['uri'] : null,
            default => null,
        };
        $toolName = $rawIdentifier !== null ? Str::limit($rawIdentifier, 128, '') : null;

        $registry = app(ModuleMcpRegistry::class);
        $rawArgs = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $extraRedactKeys = $registry->allInstalledRedactKeys();
        $redactedArgs = $rawArgs !== [] ? self::redactArguments($rawArgs, 0, $extraRedactKeys) : null;

        /** @var array<string, mixed> $typedArgs */
        $typedArgs = $rawArgs;
        $dispatchedOwner = $registry->consumeDispatchedOwner();
        $moduleName = $dispatchedOwner?->manifest->name
            ?? ($rpcMethod !== null && $rawIdentifier !== null
                ? $registry->ownerForPrimitive($rpcMethod, $rawIdentifier, $typedArgs)?->manifest->name
                : null);

        [$authGuard, $tokenOrClientId] = $this->resolveAuthMetadata($user);
        $httpStatus = $response->getStatusCode();
        $status = $this->determineStatus($response, $httpStatus);
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
        $schoolId = app(TenantContext::class)->getCurrentSchoolId()
            ?? ($user instanceof User ? $user->school_id : null);

        $attributes = [
            'school_id' => $schoolId,
            'user_id' => $user instanceof User ? $user->id : null,
            'user_role' => $user instanceof User && $user->role instanceof BackedEnum ? $user->role->value : null,
            'auth_guard' => $authGuard,
            'token_or_client_id' => $tokenOrClientId,
            'rpc_method' => $rpcMethod,
            'tool_name' => $toolName,
            'arguments_redacted' => $redactedArgs,
            'status' => $status,
            'http_status' => $httpStatus,
            'duration_ms' => max(0, $durationMs),
            'ip_address' => $request->ip(),
            'request_id' => \App\Services\Audit\AuditEventContext::requestId($request),
            'created_at' => now(),
        ];

        if (Schema::hasColumn('mcp_audit_logs', 'module_name')) {
            $attributes['module_name'] = $moduleName;
        }

        McpAuditLog::withoutSchoolScope()->create($attributes);
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveAuthMetadata(mixed $user): array
    {
        if (! $user instanceof User) {
            return [null, null];
        }

        $token = $user->currentAccessToken();

        if ($token instanceof AccessToken) {
            $tokenData = $token->toArray();
            $clientId = $tokenData['oauth_client_id'] ?? $tokenData['client_id'] ?? $token->getKey();

            return ['passport', is_scalar($clientId) ? Str::limit((string) $clientId, 128, '') : null];
        }

        if ($token instanceof PersonalAccessToken) {
            return ['sanctum', 'pat:'.$token->id];
        }

        return ['session', null];
    }

    private function determineStatus(Response $response, int $httpStatus): string
    {
        if (in_array($httpStatus, [401, 403], true)) {
            return 'denied';
        }

        $content = $response->getContent();
        if (is_string($content) && $content !== '') {
            $decoded = json_decode($content, true);
            if (is_array($decoded)) {
                if (is_array($decoded['error'] ?? null)) {
                    $rawMessage = $decoded['error']['message'] ?? '';
                    $message = mb_strtolower(is_string($rawMessage) ? $rawMessage : '');

                    return $this->looksLikeDenial($message) ? 'denied' : 'error';
                }

                $result = $decoded['result'] ?? null;
                if (is_array($result) && ($result['isError'] ?? false) === true) {
                    $contentItems = $result['content'] ?? null;
                    $firstItem = is_array($contentItems) ? ($contentItems[0] ?? null) : null;
                    $rawText = is_array($firstItem) ? ($firstItem['text'] ?? '') : '';
                    $text = mb_strtolower(is_string($rawText) ? $rawText : '');

                    return $this->looksLikeDenial($text) ? 'denied' : 'error';
                }
            }
        }

        if ($httpStatus >= 400) {
            return 'error';
        }

        return 'ok';
    }

    private function looksLikeDenial(string $text): bool
    {
        return str_contains($text, 'not permitted')
            || str_contains($text, 'restricted to')
            || str_contains($text, 'not authorized')
            || str_contains($text, 'does not have')
            || str_contains($text, 'forbidden')
            || str_contains($text, 'only access')
            || str_contains($text, 'only permitted')
            || str_contains($text, 'disabled in system settings')
            || str_contains($text, 'suspended')
            || str_contains($text, 'package is disabled')
            || str_contains($text, 'capability is turned off')
            || str_contains($text, 'school license does not include')
            || str_contains($text, 'user permission required')
            || str_contains($text, 'excluded from mcp')
            || str_contains($text, 'extension or module mcp access')
            || str_contains($text, 'unavailable');
    }
}
