<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restore the visitor scheme and address when Cloudflare terminates TLS and
 * forwards plain HTTP to the origin.
 *
 * The edge proxy overwrites X-Forwarded-Proto/For with the Cloudflare
 * connection details, so the application only sees "http" and a shared edge
 * address. Cloudflare's own headers still describe the visitor. They are
 * trusted only when the request arrives through the configured trusted proxy
 * and the forwarding hop is a verified Cloudflare edge address.
 */
final class TrustCloudflareProxy
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isFromTrustedProxy()) {
            return $next($request);
        }

        $edgeAddress = $this->edgeAddress($request);

        /** @var array<int, string> $ranges */
        $ranges = (array) config('cloudflare.ip_ranges', []);

        if ($edgeAddress === null || ! IpUtils::checkIp($edgeAddress, $ranges)) {
            return $next($request);
        }

        $clientAddress = $request->headers->get('CF-Connecting-IP');

        if (is_string($clientAddress) && filter_var($clientAddress, FILTER_VALIDATE_IP) !== false) {
            $request->headers->set('X-Forwarded-For', $clientAddress);
        }

        if ($this->visitorUsedHttps($request)) {
            $request->headers->set('X-Forwarded-Proto', 'https');
            $request->headers->set('X-Forwarded-Port', '443');
        }

        return $next($request);
    }

    private function edgeAddress(Request $request): ?string
    {
        $forwardedFor = $request->headers->get('X-Forwarded-For');

        if (! is_string($forwardedFor) || $forwardedFor === '') {
            return null;
        }

        $addresses = array_map('trim', explode(',', $forwardedFor));

        return end($addresses) ?: null;
    }

    private function visitorUsedHttps(Request $request): bool
    {
        $visitor = json_decode((string) $request->headers->get('CF-Visitor'), true);

        return is_array($visitor) && ($visitor['scheme'] ?? null) === 'https';
    }
}
