<?php

declare(strict_types=1);

namespace App\Ai\Concerns;

use App\Models\Faculty;
use App\Models\User;
use App\Services\ApiIdentityService;

/**
 * Resolves the faculty record that an authenticated user should be scoped to.
 */
trait ResolvesFacultyScope
{
    private function hasFullClassVisibility(User $user): bool
    {
        return $user->isMcpAdmin();
    }

    private function resolveFacultyScope(User $user): ?Faculty
    {
        return app(ApiIdentityService::class)->facultyFor($user);
    }

    private function resolveScopedFaculty(User $user): ?Faculty
    {
        return $this->hasFullClassVisibility($user) ? null : $this->resolveFacultyScope($user);
    }
}
