<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Auth\PasskeyReauthenticationService;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsurePasskeyReauthenticated
{
    public function __construct(private readonly PasskeyReauthenticationService $reauth) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof Authenticatable) {
            return $next($request);
        }

        $denied = $this->reauth->denyIfUnconfirmed($request, $user);
        if ($denied !== null) {
            return $denied;
        }

        return $next($request);
    }
}
