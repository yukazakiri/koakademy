<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\PasskeyReauthenticationService;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use STS\FilamentImpersonate\Facades\Impersonation;
use Symfony\Component\HttpFoundation\Response;

final class RequireOwnPasskeyEnrollmentConfirmation
{
    public const string SESSION_KEY = 'auth.admin_passkey_enrollment_confirmation';

    private const int MAX_AGE_SECONDS = 300;

    public static function clearStepUp(Session $session): void
    {
        $session->forget([
            self::SESSION_KEY,
            'auth.password_confirmed_at',
            'passkey.registration_options',
        ]);
        PasskeyReauthenticationService::clearSession($session);
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs('passkey.registration-options', 'passkey.store')) {
            return $next($request);
        }

        $user = $request->user('web');

        // Let the package handle unauthenticated requests.
        if (! $user instanceof User) {
            return $next($request);
        }

        abort_unless($user->canAccessPanel(Filament::getPanel('admin')), 403);

        $session = $request->session();
        abort_if($session->has('impersonator_id') || Impersonation::isImpersonating(), 403);

        $confirmation = $session->get(self::SESSION_KEY);
        $now = now()->unix();
        $confirmedAt = is_array($confirmation) ? ($confirmation['confirmed_at'] ?? null) : null;
        $timeout = min(self::MAX_AGE_SECONDS, (int) config('auth.password_timeout'));

        abort_unless(
            is_int($confirmedAt)
            && ($confirmation['user_id'] ?? null) === (string) $user->getAuthIdentifier()
            && $confirmedAt <= $now
            && $now - $confirmedAt < $timeout,
            423,
            'Password confirmation required.',
        );

        // The vendor's existing password.confirm still runs, but this confirmation
        // must not grant any other action in this session.
        $hadPreviousTimestamp = $session->exists('auth.password_confirmed_at');
        $previousTimestamp = $session->get('auth.password_confirmed_at');
        $session->put('auth.password_confirmed_at', $confirmedAt);

        try {
            $response = $next($request);

            if ($request->routeIs('passkey.store') && $response->isSuccessful()) {
                $session->forget(self::SESSION_KEY);
            }

            return $response;
        } finally {
            if ($hadPreviousTimestamp) {
                $session->put('auth.password_confirmed_at', $previousTimestamp);
            } else {
                $session->forget('auth.password_confirmed_at');
            }
        }
    }
}
