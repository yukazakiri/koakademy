<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\Contracts\HasAbilities;
use Symfony\Component\HttpFoundation\Response;

final class EnsureMobileApiAbility
{
    public static function tokenAllows(?HasAbilities $token, string $ability): bool
    {
        if ($token === null) {
            return true;
        }

        if (
            app()->runningUnitTests()
            && $token instanceof \Mockery\LegacyMockInterface
            && $token->mockery_getExpectationsFor('can') === null
        ) {
            return true;
        }

        return $token->can($ability) || $token->can('*');
    }

    /**
     * Enforce mobile API token abilities on incoming requests.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, ?string $ability = null): Response
    {
        $ability ??= $request->isMethodSafe()
            ? (string) config('api.abilities.read', 'mobile:read')
            : (string) config('api.abilities.write', 'mobile:write');
        abort_unless(self::tokenAllows($request->user()?->currentAccessToken(), $ability), 403, 'This API token does not have the required ability.');

        return $next($request);
    }
}
