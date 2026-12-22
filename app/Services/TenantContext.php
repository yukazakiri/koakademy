<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\School;
use App\Models\User;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

/**
 * TenantContext - Manages the current organization (school) context for multi-tenancy.
 *
 * This service provides a single source of truth for the current tenant (school)
 * throughout the request lifecycle. It supports:
 * - Session-based tenant persistence
 * - User default tenant fallback
 * - Super admin bypass for global access
 */
final class TenantContext
{
    private const string SESSION_KEY = 'current_school_id';

    private ?School $currentSchool = null;

    private bool $resolved = false;

    private ?int $resolvedForUserId = null;

    private bool $apiRequest = false;

    /**
     * Whether the current request is required to resolve a tenant before
     * tenant-scoped models may be queried.
     */
    private bool $tenantRequired = false;

    /**
     * Whether an API caller was granted cross-tenant access by role.
     */
    private bool $apiGlobalAccess = false;

    public function setApiSchool(School $school): void
    {
        $this->currentSchool = $school;
        $this->resolved = true;
        $this->resolvedForUserId = $this->currentUserId();
        $this->apiRequest = true;
        $this->apiGlobalAccess = false;
    }

    /**
     * Grant the current API request explicit cross-tenant access.
     *
     * Only used for platform administrators who legitimately operate across
     * schools and have no primary organization to scope to.
     */
    public function setApiGlobalAccess(): void
    {
        $this->currentSchool = null;
        $this->resolved = true;
        $this->resolvedForUserId = $this->currentUserId();
        $this->apiRequest = true;
        $this->apiGlobalAccess = true;
    }

    /**
     * Mark the current request as requiring a resolved tenant.
     */
    public function requireTenant(): void
    {
        $this->tenantRequired = true;
    }

    /**
     * Determine whether the current request requires a resolved tenant.
     */
    public function requiresTenant(): bool
    {
        return $this->tenantRequired;
    }

    /**
     * Determine whether the current API request may access every organization.
     */
    public function hasApiGlobalAccess(): bool
    {
        return $this->apiGlobalAccess;
    }

    /**
     * Get the current school/organization for the tenant context.
     */
    public function getCurrentSchool(): ?School
    {
        if (! Auth::hasUser() && ! Session::isStarted()) {
            return $this->resolved ? $this->currentSchool : null;
        }

        $user = Auth::user();
        $currentUserId = $user instanceof User ? $this->userId($user) : null;

        if ($this->resolved && ($this->apiRequest || $this->resolvedForUserId === $currentUserId)) {
            return $this->currentSchool;
        }

        if ($this->apiRequest) {
            $this->resolved = true;
            $this->resolvedForUserId = $currentUserId;

            return $this->currentSchool;
        }

        $this->currentSchool = null;
        $this->resolved = false;
        $this->resolvedForUserId = $currentUserId;

        $sessionSchoolId = $this->normalizeSchoolId(Session::get(self::SESSION_KEY));

        // Unauthenticated guest flows (such as public enrollment) may keep a session-selected school.
        if (! $user instanceof User) {
            if ($sessionSchoolId !== null) {
                $school = School::query()->find($sessionSchoolId);

                if ($school instanceof School) {
                    $this->currentSchool = $school;
                    $this->resolved = true;

                    return $this->currentSchool;
                }

                Session::forget(self::SESSION_KEY);
            } elseif (Session::has(self::SESSION_KEY)) {
                Session::forget(self::SESSION_KEY);
            }

            $this->resolved = true;

            return null;
        }

        // Revalidate session selection against the authenticated user's current access.
        if ($sessionSchoolId !== null) {
            $school = School::query()->find($sessionSchoolId);

            if ($school instanceof School && $this->canAccessOrganization($school)) {
                $this->currentSchool = $school;
                $this->resolved = true;

                return $this->currentSchool;
            }

            Session::forget(self::SESSION_KEY);
        } elseif (Session::has(self::SESSION_KEY)) {
            Session::forget(self::SESSION_KEY);
        }

        // Revalidate stored user preference (user_settings.active_school_id).
        try {
            $storedSchoolId = app(GeneralSettingsService::class)->getActiveSchoolId();
        } catch (Exception) {
            $storedSchoolId = null;
        }

        if ($storedSchoolId !== null) {
            $school = School::query()->find($storedSchoolId);

            if ($school instanceof School && $this->canAccessOrganization($school)) {
                $this->setCurrentSchool($school);

                return $this->currentSchool;
            }
        }

        // Fall back to an authorized active primary school or active organization membership.
        $defaultSchool = $this->resolveDefaultSchoolForUser($user);

        if ($defaultSchool instanceof School) {
            $this->setCurrentSchool($defaultSchool);

            return $this->currentSchool;
        }

        $this->currentSchool = null;
        $this->resolved = true;

        return null;
    }

    /**
     * Discard cached web resolution and revalidate against the current user and active memberships.
     */
    public function revalidate(): ?School
    {
        if ($this->apiRequest) {
            return $this->currentSchool;
        }

        $this->resolved = false;
        $this->currentSchool = null;
        $this->resolvedForUserId = null;

        return $this->getCurrentSchool();
    }

    /**
     * Get the current school ID for queries.
     */
    public function getCurrentSchoolId(): ?int
    {
        return $this->getCurrentSchool()?->id;
    }

    /**
     * Set the current school/organization context.
     */
    public function setCurrentSchool(?School $school): void
    {
        $this->currentSchool = $school;
        $this->resolved = true;
        $this->resolvedForUserId = $this->currentUserId();

        if ($this->apiRequest) {
            return;
        }

        if ($school instanceof School) {
            Session::put(self::SESSION_KEY, $school->id);
        } else {
            Session::forget(self::SESSION_KEY);
        }
    }

    /**
     * Set the current school by ID.
     */
    public function setCurrentSchoolId(?int $schoolId): void
    {
        if ($schoolId === null) {
            $this->setCurrentSchool(null);

            return;
        }

        $school = School::find($schoolId);
        $this->setCurrentSchool($school);
    }

    /**
     * Check if a tenant context is currently active.
     */
    public function hasCurrentSchool(): bool
    {
        return $this->getCurrentSchool() instanceof School;
    }

    /**
     * Check if the current user can access all organizations (super admin).
     */
    public function canAccessAllOrganizations(): bool
    {
        $user = Auth::user();

        if (! $user) {
            return false;
        }

        return in_array($user->role->value ?? $user->role, [
            'developer',
            'admin',
            'super_admin',
        ], true);
    }

    /**
     * Check if the current user can access a specific organization.
     */
    public function canAccessOrganization(School|int $school): bool
    {
        // Super admins can access all
        if ($this->canAccessAllOrganizations()) {
            return true;
        }

        $schoolId = $school instanceof School ? $school->id : $school;
        $user = Auth::user();

        if (! $user instanceof User) {
            return false;
        }

        // Check primary school assignment unless explicitly revoked on the pivot table.
        if ($user->school_id !== null && (int) $user->school_id === $schoolId) {
            $hasInactiveMembership = $user->organizations()
                ->where('schools.id', $schoolId)
                ->wherePivot('is_active', false)
                ->exists();

            if ($hasInactiveMembership) {
                return false;
            }

            return $this->isActiveSchool($school, $schoolId);
        }

        // Check pivot table for active multi-org membership on an active school.
        return $user->organizations()
            ->wherePivot('is_active', true)
            ->where('schools.id', $schoolId)
            ->where('schools.is_active', true)
            ->exists();
    }

    /**
     * Get all organizations the current user can access.
     * Results are cached per request to avoid duplicate queries.
     *
     * @return Collection<int, School>
     */
    public function getAccessibleOrganizations(): Collection
    {
        $cacheKey = 'accessible_organizations_'.Auth::id();

        return cache()->remember($cacheKey, 60, function () {
            $user = Auth::user();

            if (! $user) {
                return new Collection;
            }

            // Super admins can access all active organizations
            if ($this->canAccessAllOrganizations()) {
                return School::query()
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->get();
            }

            // Get organizations through membership
            $organizations = $user->organizations()
                ->wherePivot('is_active', true)
                ->orderBy('name')
                ->get();

            // Also include the user's primary organization if not already included
            if ($user->school_id && ! $organizations->contains('id', $user->school_id)) {
                $primarySchool = $user->school;

                if ($primarySchool && $primarySchool->is_active) {
                    $organizations->prepend($primarySchool);
                }
            }

            return $organizations;
        });
    }

    /**
     * Clear the current tenant context.
     */
    public function clear(): void
    {
        $this->currentSchool = null;
        $this->resolved = false;
        $this->resolvedForUserId = null;
        $this->apiRequest = false;
        $this->tenantRequired = false;
        $this->apiGlobalAccess = false;
        Session::forget(self::SESSION_KEY);
    }

    /**
     * Reset the resolved state (useful for testing).
     */
    public function reset(): void
    {
        $this->resolved = false;
        $this->currentSchool = null;
        $this->resolvedForUserId = null;
        $this->apiRequest = false;
        $this->tenantRequired = false;
        $this->apiGlobalAccess = false;
    }

    private function normalizeSchoolId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && ctype_digit($value)) {
            $id = (int) $value;

            return $id > 0 ? $id : null;
        }

        return null;
    }

    private function currentUserId(): ?int
    {
        $user = Auth::user();

        return $user instanceof User ? $this->userId($user) : null;
    }

    private function userId(User $user): ?int
    {
        $identifier = $user->getAuthIdentifier();

        if (is_int($identifier)) {
            return $identifier;
        }

        return is_string($identifier) && ctype_digit($identifier) ? (int) $identifier : null;
    }

    private function isActiveSchool(School|int $school, int $schoolId): bool
    {
        if ($school instanceof School && (int) $school->id === $schoolId) {
            return (bool) $school->is_active;
        }

        return School::query()
            ->whereKey($schoolId)
            ->where('is_active', true)
            ->exists();
    }

    private function resolveDefaultSchoolForUser(User $user): ?School
    {
        if ($user->school_id !== null) {
            $primarySchool = School::query()
                ->whereKey($user->school_id)
                ->where('is_active', true)
                ->first();

            if ($primarySchool instanceof School && $this->canAccessOrganization($primarySchool)) {
                return $primarySchool;
            }
        }

        $membership = $user->organizations()
            ->wherePivot('is_active', true)
            ->where('schools.is_active', true)
            ->orderByDesc('organization_user.is_primary')
            ->orderBy('schools.name')
            ->first();

        return $membership instanceof School ? $membership : null;
    }
}
