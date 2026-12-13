<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds a strong content-hashed ETag and conditional 304 Not Modified handling
 * to cache-friendly GET/HEAD JSON responses so WAN clients avoid re-downloading
 * unchanged options, schedules, and organization lists.
 */
final class SupportApiEtag
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethodCacheable() || $response->getStatusCode() !== Response::HTTP_OK) {
            return $response;
        }

        if ($response->getEtag() === null) {
            $content = $response->getContent();
            if (! is_string($content) || $content === '') {
                return $response;
            }

            $response->setEtag(sha1($content));
        }

        $response->headers->set('Cache-Control', 'private, no-cache');
        $response->setVary(['Authorization', 'X-KoAkademy-School'], false);
        $response->isNotModified($request);

        return $response;
    }
}
