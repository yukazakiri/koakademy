<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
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

        $allowedGroups = $this->allowedGroupsFor($user);
        if ($allowedGroups === []) {
            return response()->json([
                'error' => true,
                'message' => 'You do not have permission to search administrative records.',
                'code' => 'INSUFFICIENT_AUTHORITY',
            ], 403);
        }

        $rawType = $request->query('type');
        if (is_string($rawType) && $rawType !== '' && $rawType !== 'all' && in_array($rawType, GlobalSearchService::ADMINISTRATOR_GROUPS, true) && ! in_array($rawType, $allowedGroups, true)) {
            return response()->json([
                'error' => true,
                'message' => 'You do not have permission to search that record group.',
                'code' => 'INSUFFICIENT_AUTHORITY',
            ], 403);
        }

        $type = $this->globalSearch->resolveType($rawType, $allowedGroups);
        $query = $this->globalSearch->normalizeQuery(
            $request->query('q') ?? $request->query('query'),
        );

        return response()->json([
            'data' => $this->globalSearch->searchAdministrator($query, $type, $allowedGroups),
            'meta' => [
                'query' => $query ?? '',
                'type' => $type,
                'engine' => (string) config('scout.driver', 'database'),
                'allowed_groups' => $allowedGroups,
            ],
        ]);
    }

    /**
     * @return list<string>
     */
    private function allowedGroupsFor(User $user): array
    {
        $role = $user->role;

        if (in_array($role, [
            UserRole::Developer,
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::President,
            UserRole::VicePresident,
        ], true)) {
            return GlobalSearchService::ADMINISTRATOR_GROUPS;
        }

        if (($role?->isAdministrative() ?? false) || in_array($role, [UserRole::Registrar, UserRole::AssistantRegistrar], true)) {
            $groups = ['students', 'classes', 'faculty', 'enrollments', 'courses', 'subjects', 'schedule', 'tickets'];
            if (($role?->getManageableRoles() ?? []) !== []) {
                $groups[] = 'users';
            }

            return $groups;
        }

        if ($role?->isFinance() ?? false) {
            return $role === UserRole::HRManager
                ? ['faculty', 'users', 'tickets']
                : ['students', 'enrollments', 'tickets'];
        }

        if (in_array($role, [UserRole::StudentAffairsOfficer, UserRole::GuidanceCounselor], true)) {
            return ['students', 'tickets'];
        }

        if ($role === UserRole::ITSupport) {
            return ['users', 'tickets'];
        }

        return [];
    }
}
