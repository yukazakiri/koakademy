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
        $recordedBefore = false;
        $preUser = $request->user();

        if ($preUser instanceof User && $preUser->suspended_at === null) {
            $this->presence->recordFromApiRequest((int) $preUser->id, $request);
            $recordedBefore = true;
        }

        $response = $next($request);

        if ($recordedBefore || $response->getStatusCode() >= 400) {
            return $response;
        }

        $postUser = $request->user();
        if ($postUser instanceof User && $postUser->suspended_at === null) {
            $this->presence->recordFromApiRequest((int) $postUser->id, $request);
        }

        return $response;
    }
}
