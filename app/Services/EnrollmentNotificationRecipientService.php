<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\StudentEnrollment;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Gate;

/**
 * Resolves active, authorized staff recipients for enrollment notifications.
 */
final readonly class EnrollmentNotificationRecipientService
{
    /**
     * Resolve active, authorized database-notification recipients for a continuing enrollment.
     *
     * Rules:
     * - Fail closed when the enrollment has no persisted, existing school_id.
     * - Only active accounts (not soft-deleted, not suspended) with admin-panel access qualify.
     * - School-scoped users must hold an active organization_user membership for the enrollment's
     *   school, or have it as their primary school_id without a revoked (inactive) membership.
     * - Platform-wide oversight is intentionally limited to unscoped SuperAdmin/Developer accounts
     *   (school_id is null and no organization_user memberships, including soft-deleted schools),
     *   matching AuthServiceProvider's Gate::before bypass. Users in those roles bound to another
     *   school are excluded unless actively assigned to the enrollment's school.
     * - Every recipient must pass Gate::forUser($user)->allows('view', $enrollment).
     *
     * @return Collection<int, User>
     */
    public function continuingEnrollmentRecipients(StudentEnrollment $enrollment): Collection
    {
        $schoolId = $this->validEnrollmentSchoolId($enrollment);
        if ($schoolId === null) {
            return new Collection;
        }

        $platformRoleNames = $this->platformOversightRoleNames();
        $adminPanel = Filament::getPanel('admin');

        /** @var Collection<int, User> $candidates */
        $candidates = User::query()
            ->with([
                'roles.permissions',
                'permissions',
                'organizations' => static function (BelongsToMany $orgQuery): void {
                    $orgQuery->withTrashed();
                },
            ])
            ->whereNull('suspended_at')
            ->where(static function (Builder $query) use ($schoolId, $platformRoleNames): void {
                $query->whereHas('organizations', static function (Builder $orgQuery) use ($schoolId): void {
                    $orgQuery->where('schools.id', $schoolId)
                        ->where('organization_user.is_active', true);
                })->orWhere(static function (Builder $primaryQuery) use ($schoolId): void {
                    $primaryQuery->where('school_id', $schoolId)
                        ->whereDoesntHave('organizations', static function (Builder $revokedQuery) use ($schoolId): void {
                            $revokedQuery->where('schools.id', $schoolId)
                                ->where('organization_user.is_active', false);
                        });
                })->orWhere(static function (Builder $platformQuery) use ($platformRoleNames): void {
                    $platformQuery->whereNull('school_id')
                        ->whereDoesntHave('organizations', static function (Builder $orgQuery): void {
                            $orgQuery->withTrashed();
                        })
                        ->where(static function (Builder $roleQuery) use ($platformRoleNames): void {
                            $roleQuery->whereIn('role', $platformRoleNames)
                                ->orWhereHas('roles', static function (Builder $spatieQuery) use ($platformRoleNames): void {
                                    $spatieQuery->where('guard_name', 'web')
                                        ->whereIn('name', $platformRoleNames);
                                });
                        });
                });
            })
            ->get();

        return $candidates
            ->unique('id')
            ->filter(fn (User $user): bool => $this->isEligibleRecipient(
                $user,
                $enrollment,
                $schoolId,
                $user->organizations,
                $platformRoleNames,
                $adminPanel,
            ))
            ->values();
    }

    /**
     * Authorize opening a continuing-enrollment notification link under the enrollment's school context.
     */
    public function canOpenContinuingEnrollment(User $user, StudentEnrollment $enrollment): bool
    {
        $schoolId = $this->validEnrollmentSchoolId($enrollment);
        if ($schoolId === null) {
            return false;
        }

        $memberships = $user->organizations()
            ->withTrashed()
            ->get();

        return $this->isEligibleRecipient(
            $user,
            $enrollment,
            $schoolId,
            $memberships,
            $this->platformOversightRoleNames(),
            Filament::getPanel('admin'),
        );
    }

    private function validEnrollmentSchoolId(StudentEnrollment $enrollment): ?int
    {
        $schoolId = $enrollment->school_id !== null ? (int) $enrollment->school_id : null;
        if ($schoolId === null || $schoolId <= 0) {
            return null;
        }

        if (! School::query()->whereKey($schoolId)->exists()) {
            return null;
        }

        return $schoolId;
    }

    /**
     * @param  Collection<int, School>  $memberships
     * @param  list<string>  $platformRoleNames
     */
    private function isEligibleRecipient(
        User $user,
        StudentEnrollment $enrollment,
        int $schoolId,
        Collection $memberships,
        array $platformRoleNames,
        Panel $adminPanel,
    ): bool {
        if ($user->suspended_at !== null || $user->trashed()) {
            return false;
        }

        if (! $user->canAccessPanel($adminPanel)) {
            return false;
        }

        $membershipForSchool = $memberships->firstWhere('id', $schoolId);
        $hasActiveMembership = $membershipForSchool !== null && (bool) ($membershipForSchool->pivot->is_active ?? false);
        $hasRevokedMembership = $membershipForSchool !== null && ! (bool) ($membershipForSchool->pivot->is_active ?? false);

        $isBoundToSchool = $hasActiveMembership
            || ($user->school_id !== null && (int) $user->school_id === $schoolId && ! $hasRevokedMembership);

        $isUnscopedPlatformOversight = $user->school_id === null
            && $memberships->isEmpty()
            && $this->isPlatformOversightUser($user, $platformRoleNames);

        if (! $isBoundToSchool && ! $isUnscopedPlatformOversight) {
            return false;
        }

        return Gate::forUser($user)->allows('view', $enrollment);
    }

    /**
     * @param  list<string>  $platformRoleNames
     */
    private function isPlatformOversightUser(User $user, array $platformRoleNames): bool
    {
        if (in_array($user->role, [UserRole::SuperAdmin, UserRole::Developer], true)) {
            return true;
        }

        return $user->hasAnyRole($platformRoleNames);
    }

    /**
     * @return list<string>
     */
    private function platformOversightRoleNames(): array
    {
        $superAdminRoleName = (string) config('filament-shield.super_admin.name', UserRole::SuperAdmin->value);

        return array_values(array_unique([
            $superAdminRoleName,
            UserRole::SuperAdmin->value,
            UserRole::Developer->value,
        ]));
    }
}
