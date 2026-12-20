<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class UseConfiguredAdminPasskeyOrigin
{
    public const string REQUEST_ATTRIBUTE = 'koakademy.admin-passkey-origin-configured';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs(
            'passkey.registration-options',
            'passkey.store',
            'passkey.login-options',
            'passkey.login',
            'passkey.confirm-options',
            'passkey.confirm',
            'passkeys.login.options',
            'passkeys.login.verify',
        )) {
            return $next($request);
        }

        $adminHost = mb_strtolower((string) config('app.admin_host'));
        $portalHost = mb_strtolower((string) config('app.portal_host'));

        if ($adminHost === '' || $adminHost === $portalHost || $request->getHost() !== $adminHost) {
            return $next($request);
        }

        $appUrl = (string) config('app.url');
        $scheme = parse_url($appUrl, PHP_URL_SCHEME);
        $port = parse_url($appUrl, PHP_URL_PORT);
        abort_unless(in_array($scheme, ['http', 'https'], true), 403);

        $defaultPort = $scheme === 'https' ? 443 : 80;
        $adminOrigin = $scheme.'://'.$adminHost.($port && $port !== $defaultPort ? ':'.$port : '');
        abort_unless($request->getSchemeAndHttpHost() === $adminOrigin, 403);

        $original = [
            'passkeys.relying_party_id' => config('passkeys.relying_party_id'),
            'passkeys.allowed_origins' => config('passkeys.allowed_origins'),
        ];
        $configuredRp = mb_strtolower((string) $original['passkeys.relying_party_id']);
        $usesConfiguredRp = $configuredRp !== ''
            && ($adminHost === $configuredRp || str_ends_with($adminHost, '.'.$configuredRp));

        config([
            'passkeys.relying_party_id' => $usesConfiguredRp ? $configuredRp : $adminHost,
            'passkeys.allowed_origins' => [$adminOrigin],
        ]);

        $request->attributes->set(self::REQUEST_ATTRIBUTE, true);

        try {
            return $next($request);
        } finally {
            config($original);
            $request->attributes->remove(self::REQUEST_ATTRIBUTE);
        }
    }
}
