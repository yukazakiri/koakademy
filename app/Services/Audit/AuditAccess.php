<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Activitylog\Models\Activity;

final class AuditAccess
{
    public static function canView(?User $user): bool
    {
        return $user instanceof User
            && $user->suspended_at === null
            && $user->canAccessAdminPortal()
            && (self::isInstanceAuditor($user) || $user->can('view_audit_logs') || $user->can('View:ActivityLog') || $user->can('ViewAny:Activity'));
    }

    public static function isInstanceAuditor(User $user): bool
    {
        return in_array($user->role, [UserRole::Admin, UserRole::SuperAdmin, UserRole::Developer], true)
            || $user->hasRole((string) config('filament-shield.super_admin.name', UserRole::SuperAdmin->value));
    }

    /** @return Builder<Activity> */
    public static function query(?User $user, ?int $schoolId = null): Builder
    {
        $query = Activity::query();
        if (! self::canView($user)) {
            return $query->whereRaw('1 = 0');
        }

        $tenant = app(TenantContext::class);
        $schoolId ??= $tenant->getCurrentSchoolId();
        if ($schoolId !== null) {
            // Unknown legacy events are deliberately excluded from tenant views.
            return $tenant->canAccessOrganization($schoolId)
                ? $query->where('school_id', $schoolId)
                : $query->whereRaw('1 = 0');
        }

        return self::isInstanceAuditor($user) ? $query : $query->whereRaw('1 = 0');
    }
}
