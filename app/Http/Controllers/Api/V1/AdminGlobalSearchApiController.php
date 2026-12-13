<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\GlobalSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminGlobalSearchApiController extends Controller
{
    public function __construct(private readonly GlobalSearchService $globalSearch) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->canAccessAdminPortal()) {
            return response()->json([
                'error' => true,
                'message' => 'Administrative portal access is required.',
                'code' => 'ADMIN_ACCESS_REQUIRED',
            ], 403);
        }

        $type = $this->globalSearch->resolveType(
            $request->query('type'),
            GlobalSearchService::ADMINISTRATOR_GROUPS,
        );
        $query = $this->globalSearch->normalizeQuery(
            $request->query('q') ?? $request->query('query'),
        );

        return response()->json([
            'data' => $this->globalSearch->searchAdministrator($query, $type),
            'meta' => [
                'query' => $query ?? '',
                'type' => $type,
                'engine' => (string) config('scout.driver', 'database'),
            ],
        ]);
    }
}
