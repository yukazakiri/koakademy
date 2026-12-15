<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Enums\UserRole;
use App\Mcp\McpOAuth;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Department;
use App\Models\Faculty;
use App\Models\School;
use App\Models\Student;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\GeneralSettingsService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;

trait ScopesMcpPersona
{
    protected function isPlatformSuperAdmin(User $user): bool
    {
        $superAdminRole = (string) config('filament-shield.super_admin.name', UserRole::SuperAdmin->value);

        return $user->hasAnyRole([$superAdminRole, UserRole::SuperAdmin->value, UserRole::Developer->value])
            || in_array($user->role, [UserRole::SuperAdmin, UserRole::Developer], true);
    }

    /**
     * Resolve the verified Faculty record for the authenticated user within the school.
     * Matches ClassEnrollmentPolicy::resolveAuthenticatedFaculty() and is UUID-safe.
     */
    protected function resolveFacultyForCaller(User $user, ?School $school = null): ?Faculty
    {
        $school ??= $this->school();

        $baseQuery = fn (): Builder => Faculty::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id);

        if (filled($user->email)) {
            $faculty = $baseQuery()->where('email', $user->email)->first();
            if ($faculty instanceof Faculty) {
                return $faculty;
            }
        }

        if (filled($user->record_id) && Str::isUuid((string) $user->record_id)) {
            $faculty = $baseQuery()->whereKey((string) $user->record_id)->first();
            if ($faculty instanceof Faculty && (empty($faculty->email) || strcasecmp((string) $faculty->email, (string) $user->email) === 0)) {
                return $faculty;
            }
        }

        if (filled($user->faculty_id_number)) {
            $faculty = $baseQuery()->where('faculty_id_number', $user->faculty_id_number)->first();
            if ($faculty instanceof Faculty && (empty($faculty->email) || strcasecmp((string) $faculty->email, (string) $user->email) === 0)) {
                return $faculty;
            }
        }

        return null;
    }

    /**
     * Require an authenticated faculty caller with a verified faculty profile in the current school.
     *
     * @return array{user: User, faculty: Faculty}
     */
    protected function requireFaculty(Request $request): array
    {
        $user = $this->requireRead($request);

        if (! $user->isFaculty()) {
            throw new AuthorizationException('This tool is restricted to faculty members.');
        }

        $faculty = $this->resolveFacultyForCaller($user, $this->school());

        if (! $faculty instanceof Faculty) {
            throw new AuthorizationException('No faculty profile is associated with your account in this school.');
        }

        return ['user' => $user, 'faculty' => $faculty];
    }

    /**
     * Require an authenticated faculty caller with MCP write capability.
     *
     * @return array{user: User, faculty: Faculty}
     */
    protected function requireFacultyWrite(Request $request): array
    {
        $user = $this->requireWrite($request);

        if (! $user->isFaculty()) {
            throw new AuthorizationException('This tool is restricted to faculty members.');
        }

        $faculty = $this->resolveFacultyForCaller($user, $this->school(forMutation: true));

        if (! $faculty instanceof Faculty) {
            throw new AuthorizationException('No faculty profile is associated with your account in this school.');
        }

        return ['user' => $user, 'faculty' => $faculty];
    }

    /**
     * Assert the given class belongs to the active school and is assigned to the given faculty member.
     */
    protected function assertFacultyOwnsClass(Faculty $faculty, Classes $class, ?School $school = null): void
    {
        $school ??= $this->school();

        if ($class->school_id !== null && (int) $class->school_id !== (int) $school->id) {
            throw new AuthorizationException('The requested class does not belong to the selected school.');
        }

        if ($class->faculty_id === null || (string) $class->faculty_id !== (string) $faculty->id) {
            throw new AuthorizationException('You are only permitted to access classes assigned to you.');
        }
    }

    /**
     * Determine whether the given faculty member currently or previously teaches the student in this school.
     */
    protected function facultyTeachesStudent(Faculty $faculty, Student $student, ?School $school = null): bool
    {
        $school ??= $this->school();

        $inClassEnrollment = ClassEnrollment::query()
            ->where('student_id', $student->id)
            ->whereHas('class', function (Builder $query) use ($faculty, $school): void {
                $query->withoutSchoolScope()
                    ->where('school_id', $school->id)
                    ->where('faculty_id', (string) $faculty->id);
            })
            ->exists();

        if ($inClassEnrollment) {
            return true;
        }

        return SubjectEnrollment::query()
            ->withoutSchoolScope()
            ->where('student_id', $student->id)
            ->where('school_id', $school->id)
            ->whereHas('class', function (Builder $query) use ($faculty, $school): void {
                $query->withoutSchoolScope()
                    ->where('school_id', $school->id)
                    ->where('faculty_id', (string) $faculty->id);
            })
            ->exists();
    }

    protected function isDepartmentScopedRole(User $user): bool
    {
        return in_array($user->role, [
            UserRole::DepartmentHead,
            UserRole::ProgramChair,
        ], true);
    }

    /**
     * Return the pinned department_id for DepartmentHead / ProgramChair callers, or null for institution-wide roles.
     */
    protected function scopedDepartmentId(User $user): ?int
    {
        if (! $this->isDepartmentScopedRole($user)) {
            return null;
        }

        $departmentId = $user->department_id;

        return is_numeric($departmentId) && (int) $departmentId > 0
            ? (int) $departmentId
            : null;
    }

    /**
     * Resolve effective department filter, pinning DepartmentHead and ProgramChair strictly to their own department.
     */
    protected function resolveScopedDepartmentId(User $user, ?int $requestedDepartmentId = null): ?int
    {
        if ($this->isDepartmentScopedRole($user)) {
            $pinned = $this->scopedDepartmentId($user);

            if ($pinned === null) {
                throw new AuthorizationException('Your account must be assigned to a department to access department-scoped data.');
            }

            if ($requestedDepartmentId !== null && $requestedDepartmentId !== $pinned) {
                throw new AuthorizationException('You are only permitted to access data for your assigned department.');
            }

            return $pinned;
        }

        if ($requestedDepartmentId !== null) {
            $school = $this->school();
            $exists = Department::query()
                ->withoutSchoolScope()
                ->where('school_id', $school->id)
                ->whereKey($requestedDepartmentId)
                ->exists();

            if (! $exists) {
                throw new AuthorizationException('The requested department does not belong to the selected school.');
            }
        }

        return $requestedDepartmentId;
    }

    /**
     * Tenant-safe student resolver that ALWAYS encloses identifier OR conditions inside a closure
     * AND explicitly enforces school ownership.
     */
    protected function resolveSchoolStudent(string|int $identifier, bool $withTrashed = false, ?School $school = null): ?Student
    {
        $school ??= $this->school();
        $clean = mb_trim((string) $identifier);

        if ($clean === '') {
            return null;
        }

        $query = $withTrashed
            ? Student::withTrashed()->withoutSchoolScope()
            : Student::query()->withoutSchoolScope();

        $query->where(function (Builder $scope) use ($school): void {
            $scope->where('school_id', $school->id)
                ->orWhere(function (Builder $legacy) use ($school): void {
                    $legacy->whereNull('school_id')
                        ->where('institution_id', $school->id);
                });
        });

        $query->where(function (Builder $match) use ($clean): void {
            if (is_numeric($clean)) {
                $match->where('id', (int) $clean)
                    ->orWhere('student_id', $clean)
                    ->orWhere('lrn', $clean);
            } else {
                $escaped = addcslashes($clean, '%_\\');
                $term = '%'.$escaped.'%';
                $match->where('student_id', $clean)
                    ->orWhere('lrn', $clean)
                    ->orWhere('email', $clean)
                    ->orWhere('first_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term)
                    ->orWhereRaw("TRIM(CONCAT_WS(' ', first_name, last_name)) LIKE ?", [$term]);
            }
        });

        return $query->first();
    }

    /**
     * Enforce permission checks BEFORE attempting to resolve a student ID for non-student callers
     * so unauthorized callers cannot probe whether a student ID exists (existence oracle prevention).
     */
    protected function authorizeBeforeStudentResolve(User $user, string $permission, string $message): void
    {
        if (! $user->isStudentRole()) {
            $this->requirePermission($user, $permission, $message);
        }
    }

    protected function currentRegistrationUser(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    /**
     * Check whether an admin-only tool/resource/prompt should register for the current caller.
     *
     * @param  string|array<int, string>|null  $anyPermission
     */
    protected function canRegisterForAdmin(string|array|null $anyPermission = null): bool
    {
        $user = $this->currentRegistrationUser();

        if (! $user instanceof User) {
            return true;
        }

        if ($user->suspended_at !== null || ! $user->isMcpAdmin()) {
            return false;
        }

        if ($anyPermission === null || $this->isPlatformSuperAdmin($user)) {
            return true;
        }

        foreach ((array) $anyPermission as $permission) {
            if ($user->can($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether a faculty-scoped tool/resource/prompt should register for the current caller.
     */
    protected function canRegisterForFaculty(): bool
    {
        $user = $this->currentRegistrationUser();

        if (! $user instanceof User) {
            return true;
        }

        return $user->suspended_at === null && $user->isFaculty();
    }

    /**
     * Check whether a student-scoped tool/resource/prompt should register for the current caller.
     */
    protected function canRegisterForStudent(bool $requireSelfService = false): bool
    {
        $user = $this->currentRegistrationUser();

        if (! $user instanceof User) {
            return true;
        }

        if ($user->suspended_at !== null || ! $user->isStudentRole()) {
            return false;
        }

        if ($requireSelfService) {
            if (! app(GeneralSettingsService::class)->isMcpStudentSelfServiceEnabled()) {
                return false;
            }

            if ($user->currentAccessToken() !== null) {
                return $this->tokenHasExplicitAbility(
                    $user,
                    (string) config('api.mcp.abilities.student_action', McpOAuth::STUDENT_ACTION)
                );
            }
        }

        return true;
    }

    /**
     * Check whether a multi-persona tool/resource/prompt should register for the current caller.
     *
     * @param  string|array<int, string>|null  $adminAnyPermission
     */
    protected function canRegisterForPersonas(
        bool $admin = false,
        bool $faculty = false,
        bool $student = false,
        string|array|null $adminAnyPermission = null,
    ): bool {
        $user = $this->currentRegistrationUser();

        if (! $user instanceof User) {
            return true;
        }

        if ($user->suspended_at !== null) {
            return false;
        }

        if ($admin && $this->canRegisterForAdmin($adminAnyPermission)) {
            return true;
        }

        if ($faculty && $user->isFaculty()) {
            return true;
        }

        return $student && $user->isStudentRole();
    }
}
