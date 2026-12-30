<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Activitylog\Models\Activity;

final class AuditAccess
{
    public static function canView(mixed $user): bool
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

    public static function canAccessSchool(User $user, int $schoolId): bool
    {
        if (! self::canView($user)) {
            return false;
        }

        if (self::isInstanceAuditor($user)) {
            return true;
        }

        if ((int) $user->school_id === $schoolId) {
            return ! $user->organizations()->where('schools.id', $schoolId)
                ->wherePivot('is_active', false)->exists()
                && School::query()->whereKey($schoolId)->where('is_active', true)->exists();
        }

        return $user->organizations()->where('schools.id', $schoolId)
            ->wherePivot('is_active', true)->where('schools.is_active', true)->exists();
    }

    /** @return Builder<Activity> */
    public static function query(mixed $user, ?int $schoolId = null): Builder
    {
        $query = Activity::query();
        if (! $user instanceof User || ! self::canView($user)) {
            return $query->whereRaw('1 = 0');
        }

        $tenant = app(TenantContext::class);
        $schoolId ??= $tenant->getCurrentSchoolId();
        if ($schoolId !== null) {
            // Unknown legacy events are deliberately excluded from tenant views.
            return self::canAccessSchool($user, $schoolId)
                ? $query->where('school_id', $schoolId)
                : $query->whereRaw('1 = 0');
        }

        return self::isInstanceAuditor($user) ? $query : $query->whereRaw('1 = 0');
    }
}
