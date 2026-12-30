<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\School;
use App\Models\User;
use App\Services\Audit\AuditEventContext;
use App\Services\Audit\SensitiveAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Observe the final HTTP outcome even when authentication or authorization
 * terminates the request before the controller or MCP tool is reached.
 */
final class AuditRequestOutcome
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/*', 'mcp/*')) {
            AuditEventContext::requestId($request);
            $request->attributes->set('koakademy_audit_request_started', microtime(true));
        }

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        SensitiveAccess::recordHttp($request, $response);

        $started = $request->attributes->get('koakademy_audit_request_started');
        $status = $response->getStatusCode();
        if (! is_float($started) || $status < 400
            || ($request->isMethodSafe() && ! in_array($status, [401, 403, 429], true) && $status < 500)) {
            return;
        }

        // Never persist request bodies, query strings, raw URLs, headers, tokens
        // or exception messages: all can contain credentials or private data.
        try {
            $user = $request->user();
            $school = $request->attributes->get('api_school');
            $request->attributes->set('koakademy_security_school_id', $user instanceof User && $school instanceof School ? $school->id : null);
            $outcome = match (true) {
                in_array($status, [401, 403], true) => 'denied',
                $status === 429 => 'rate_limited',
                default => 'failed',
            };
            $logger = activity('security-request')->event('request_'.$outcome)
                ->withProperties([
                    'outcome' => $outcome,
                    'http_status' => $status,
                    'duration_ms' => max(0, (int) round((microtime(true) - $started) * 1000)),
                ]);

            if ($user instanceof User) {
                $logger->causedBy($user);
            } else {
                $logger->causedByAnonymous();
            }

            $logger->log('API or MCP request '.$outcome);
        } catch (Throwable $exception) {
            // Audit infrastructure failures must not replace the original HTTP response.
            Log::warning('security.request_audit_failed', ['exception_type' => $exception::class]);
        }
    }
}
