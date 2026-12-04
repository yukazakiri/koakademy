<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\OnlineUserPresenceService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class TrackApiPresenceMiddleware
{
    public function __construct(
        private OnlineUserPresenceService $presence,
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $user = $request->user();
        if (! $user instanceof User || $response->getStatusCode() >= 400) {
            return $response;
        }

        $clientHeader = mb_strtolower(mb_trim((string) $request->header('X-KoAkademy-Client', '')));
        $userAgent = (string) $request->userAgent();

        $platform = match (true) {
            $clientHeader === 'ios' || str_contains($userAgent, 'KoAkademyMobile-iOS') => OnlineUserPresenceService::PLATFORM_MOBILE_IOS,
            $clientHeader === 'android' || $clientHeader === 'mobile' || str_contains($userAgent, 'KoAkademyMobile') => OnlineUserPresenceService::PLATFORM_MOBILE_ANDROID,
            default => OnlineUserPresenceService::PLATFORM_WEB,
        };

        $version = mb_trim((string) $request->header('X-KoAkademy-App-Version', ''));
        if ($version === '' && preg_match('/KoAkademyMobile\/([0-9A-Za-z._-]+)/', $userAgent, $m) === 1) {
            $version = $m[1];
        }

        $variant = mb_strtolower(mb_trim((string) $request->header('X-KoAkademy-App-Variant', '')));
        if (! in_array($variant, ['official', 'whitelabel', 'web'], true)) {
            $variant = $platform === OnlineUserPresenceService::PLATFORM_WEB ? 'web' : 'official';
        }

        $this->presence->recordActivity(
            userId: (int) $user->id,
            platform: $platform,
            appVersion: $version !== '' ? $version : null,
            appVariant: $variant,
        );

        return $response;
    }
}
