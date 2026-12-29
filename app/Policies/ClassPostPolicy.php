<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\Faculty;
use App\Models\Student;
use App\Models\User;
use App\Services\TenantContext;
use App\Support\Database\JsonArrayQuery;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Support\Facades\Schema;

final class ClassPostPolicy
{
    use HandlesAuthorization;

    private const array PLATFORM_ADMIN_ROLES = [
        UserRole::Developer,
        UserRole::SuperAdmin,
        UserRole::Admin,
    ];

    private const array ADMIN_OR_REGISTRAR_ROLES = [
        UserRole::Developer,
        UserRole::SuperAdmin,
        UserRole::Admin,
        UserRole::Registrar,
        UserRole::AssistantRegistrar,
    ];

    private const string AUDIENCE_SPECIFIC_STUDENTS = 'specific_students';

    private const string STATUS_DRAFT = 'draft';

    public function viewAny(AuthUser $authUser): bool
    {
        if (! $authUser instanceof User || ! $this->hasAccessibleSchoolContext($authUser)) {
            return false;
        }

        return $authUser->can('ViewAny:ClassPost')
            || $authUser->isAdministrative()
            || $authUser->isFaculty()
            || $authUser->isStudentRole()
            || in_array($authUser->role, self::ADMIN_OR_REGISTRAR_ROLES, true);
    }

    public function view(AuthUser $authUser, ?ClassPost $post = null): bool
    {
        if (! $authUser instanceof User || ! $post instanceof ClassPost || ! $this->canAccessPost($authUser, $post)) {
            return false;
        }

        if ($authUser->isStudentRole()) {
            return $this->isPostVisibleToStudent($authUser, $post);
        }

        if ($authUser->can('View:ClassPost')
            || $authUser->isAdministrative()
            || in_array($authUser->role, self::ADMIN_OR_REGISTRAR_ROLES, true)
        ) {
            return true;
        }

        if ($authUser->isFaculty() || $authUser->canAccessAdminPortal()) {
            return $this->ownsClass($authUser, $this->resolvePostClass($post));
        }

        return false;
    }

    public function create(AuthUser $authUser, ?Classes $class = null): bool
    {
        if (! $authUser instanceof User) {
            return false;
        }

        if ($class === null) {
            return $this->hasAccessibleSchoolContext($authUser)
                && ($authUser->can('Create:ClassPost') || in_array($authUser->role, self::ADMIN_OR_REGISTRAR_ROLES, true));
        }

        if (! $this->canAccessClass($authUser, $class)) {
            return false;
        }

        if ($authUser->can('Create:ClassPost')
            || in_array($authUser->role, self::ADMIN_OR_REGISTRAR_ROLES, true)
        ) {
            return true;
        }

        if ($authUser->isFaculty() || $authUser->canAccessAdminPortal()) {
            return $this->ownsClass($authUser, $class);
        }

        return false;
    }

    public function update(AuthUser $authUser, ?ClassPost $post = null): bool
    {
        if (! $authUser instanceof User || ! $post instanceof ClassPost || ! $this->canAccessPost($authUser, $post)) {
            return false;
        }

        if ($authUser->can('Update:ClassPost')
            || in_array($authUser->role, self::ADMIN_OR_REGISTRAR_ROLES, true)
        ) {
            return true;
        }

        if ($authUser->isFaculty() || $authUser->canAccessAdminPortal()) {
            return $this->ownsClass($authUser, $this->resolvePostClass($post));
        }

        return false;
    }

    public function delete(AuthUser $authUser, ?ClassPost $post = null): bool
    {
        if (! $authUser instanceof User || ! $post instanceof ClassPost || ! $this->canAccessPost($authUser, $post)) {
            return false;
        }

        if ($authUser->can('Delete:ClassPost')
            || in_array($authUser->role, self::ADMIN_OR_REGISTRAR_ROLES, true)
        ) {
            return true;
        }

        if ($authUser->isFaculty() || $authUser->canAccessAdminPortal()) {
            return $this->ownsClass($authUser, $this->resolvePostClass($post));
        }

        return false;
    }

    public function restore(AuthUser $authUser, ?ClassPost $post = null): bool
    {
        if (! $authUser instanceof User || ! $post instanceof ClassPost || ! $this->canAccessPost($authUser, $post)) {
            return false;
        }

        return $authUser->can('Restore:ClassPost')
            || in_array($authUser->role, self::ADMIN_OR_REGISTRAR_ROLES, true);
    }

    public function forceDelete(AuthUser $authUser, ?ClassPost $post = null): bool
    {
        if (! $authUser instanceof User || ! $post instanceof ClassPost || ! $this->canAccessPost($authUser, $post)) {
            return false;
        }

        return $authUser->can('ForceDelete:ClassPost')
            || in_array($authUser->role, self::PLATFORM_ADMIN_ROLES, true);
    }

    public function hasBroadListAccess(User $user): bool
    {
        if ($user->isStudentRole() || ! $this->hasAccessibleSchoolContext($user)) {
            return false;
        }

        return $user->can('ViewAny:ClassPost')
            || $user->isAdministrative()
            || in_array($user->role, self::ADMIN_OR_REGISTRAR_ROLES, true);
    }

    public function hasSchoolScopedAdminAccess(User $user, Classes $class): bool
    {
        return ! $user->isStudentRole()
            && $this->canAccessClass($user, $class)
            && $this->hasBroadListAccess($user);
    }

    /**
     * Global cross-school access is restricted to platform administrators who
     * have explicit unscoped API global access (no school selected).
     */
    public function hasGlobalPlatformAccess(User $user): bool
    {
        if (! in_array($user->role, self::PLATFORM_ADMIN_ROLES, true)) {
            return false;
        }

        if (! app()->bound(TenantContext::class)) {
            return false;
        }

        $tenantContext = app(TenantContext::class);

        return $tenantContext->getCurrentSchoolId() === null
            && $tenantContext->hasApiGlobalAccess();
    }

    public function canAccessClass(User $user, ?Classes $class): bool
    {
        if (! $class instanceof Classes || $class->trashed() || $class->school_id === null) {
            return false;
        }

        if ($this->hasGlobalPlatformAccess($user)) {
            return true;
        }

        $currentSchoolId = $this->resolveCurrentSchoolId();
        if ($currentSchoolId === null) {
            return false;
        }

        $classSchoolId = (int) $class->school_id;

        return $classSchoolId === $currentSchoolId
            && $this->canAccessSchoolId($user, $classSchoolId);
    }

    /**
     * Constrain a class-post query to active classes inside the caller's
     * selected accessible school (or leave school unfiltered only for unscoped
     * platform administrators with explicit global API access).
     *
     * @param  Builder<ClassPost>  $query
     */
    public function scopeToAccessibleSchool(Builder $query, User $user): void
    {
        if ($this->hasGlobalPlatformAccess($user)) {
            $query->whereHas('class', static function (Builder $classQuery): void {
                $classQuery->whereNotNull('classes.school_id');
            });

            return;
        }

        $currentSchoolId = $this->resolveCurrentSchoolId();

        if ($currentSchoolId === null || ! $this->canAccessSchoolId($user, $currentSchoolId)) {
            $query->whereRaw('0 = 1');

            return;
        }

        $query->whereHas('class', static function (Builder $classQuery) use ($currentSchoolId): void {
            $classQuery->where('classes.school_id', $currentSchoolId);
        });
    }

    public function isPostVisibleToStudent(User $user, ClassPost $post): bool
    {
        if (! $this->canAccessPost($user, $post)) {
            return false;
        }

        $student = $this->resolveAuthenticatedStudent($user);

        if (! $student instanceof Student) {
            return false;
        }

        return $this->applyActiveEnrollmentFilter(
            ClassEnrollment::query()
                ->where('class_id', $post->class_id)
                ->where('student_id', $student->id)
                ->whereHas('class')
        )
            ->get()
            ->contains(fn (ClassEnrollment $enrollment): bool => $this->isVisibleToEnrollment($post, $enrollment));
    }

    /**
     * The single source of truth for student post visibility: only published (or
     * scheduled whose publish time has passed) posts, active enrollments, and
     * assignments addressed to specific students only for their enrollment.
     */
    public function isVisibleToEnrollment(ClassPost $post, ClassEnrollment $enrollment): bool
    {
        if ((int) $post->class_id !== (int) $enrollment->class_id || ! $this->isEnrollmentActive($enrollment)) {
            return false;
        }

        if (! $this->isPublishedForStudents($post)) {
            return false;
        }

        if (! $this->isAudienceRestrictedAssignment($post)) {
            return true;
        }

        $assignedEnrollmentIds = collect($post->assigned_student_ids ?? [])
            ->filter(static fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id)))
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        return in_array((int) $enrollment->id, $assignedEnrollmentIds, true);
    }

    /**
     * Apply the same visibility rules to a query of posts for a student.
     *
     * @param  Builder<ClassPost>  $query
     */
    public function scopeVisibleToStudent(Builder $query, Student $student): void
    {
        // Keep enrollment scopes (including tenant, active status, and soft-delete checks)
        // in the audience subquery as well as the class-membership check.
        $enrollments = $this->applyActiveEnrollmentFilter(
            ClassEnrollment::query()
                ->select('class_enrollments.id')
                ->whereColumn('class_enrollments.class_id', 'class_posts.class_id')
                ->where('class_enrollments.student_id', $student->id)
        );

        $query->whereHas('class.class_enrollments', function (Builder $enrollmentQuery) use ($student): void {
            $enrollmentQuery->where('class_enrollments.student_id', $student->id);
            $this->applyActiveEnrollmentFilter($enrollmentQuery);
        })->where(function (Builder $publication): void {
            $publication->where('class_posts.publication_status', ClassPostPublicationStatus::Published->value)
                ->orWhere(function (Builder $scheduled): void {
                    $scheduled->where('class_posts.publication_status', ClassPostPublicationStatus::Scheduled->value)
                        ->whereNotNull('class_posts.published_at')
                        ->where('class_posts.published_at', '<=', now());
                })
                ->orWhere(function (Builder $legacy): void {
                    $legacy->whereNull('class_posts.publication_status')
                        ->where(function (Builder $status): void {
                            $status->whereNull('class_posts.status')
                                ->orWhere('class_posts.status', '!=', self::STATUS_DRAFT);
                        });
                });
        })->where(function (Builder $visibility) use ($enrollments): void {
            $visibility->where(function (Builder $type): void {
                $type->whereNull('class_posts.type')
                    ->orWhere('class_posts.type', '!=', ClassPostType::Assignment->value);
            })->orWhere(function (Builder $audience): void {
                $audience->whereNull('class_posts.audience_mode')
                    ->orWhere('class_posts.audience_mode', '!=', self::AUDIENCE_SPECIFIC_STUDENTS);
            });

            JsonArrayQuery::whereElementMatches(
                $visibility,
                'class_posts.assigned_student_ids',
                '{element} IN ('.$enrollments->toSql().')',
                $enrollments->getBindings(),
                'or',
            );
        });
    }

    public function ownsClass(User $user, ?Classes $class): bool
    {
        if (! $class || $class->faculty_id === null || (! $user->isFaculty() && ! $user->canAccessAdminPortal()) || ! $this->canAccessClass($user, $class)) {
            return false;
        }

        $faculty = $this->resolveAuthenticatedFaculty($user);

        return $faculty instanceof Faculty && (string) $class->faculty_id === (string) $faculty->id;
    }

    public function isEnrolledInClass(User $user, int $classId): bool
    {
        return $this->resolveStudentEnrollment($user, $classId) instanceof ClassEnrollment;
    }

    public function resolveStudentEnrollment(User $user, int $classId): ?ClassEnrollment
    {
        $student = $this->resolveAuthenticatedStudent($user);

        if (! $student instanceof Student) {
            return null;
        }

        return $this->applyActiveEnrollmentFilter(
            ClassEnrollment::query()
                ->where('class_id', $classId)
                ->where('student_id', $student->id)
                ->whereHas('class')
        )->first();
    }

    public function resolveAuthenticatedFaculty(User $user): ?Faculty
    {
        if (filled($user->email)) {
            $faculty = Faculty::query()->where('email', $user->email)->first();
            if ($faculty instanceof Faculty) {
                return $faculty;
            }
        }

        if (filled($user->record_id)) {
            $faculty = Faculty::query()->find($user->record_id);
            if ($faculty instanceof Faculty && (empty($faculty->email) || strcasecmp((string) $faculty->email, (string) $user->email) === 0)) {
                return $faculty;
            }
        }

        if (filled($user->faculty_id_number)) {
            $faculty = Faculty::query()->where('faculty_id_number', $user->faculty_id_number)->first();
            if ($faculty instanceof Faculty && (empty($faculty->email) || strcasecmp((string) $faculty->email, (string) $user->email) === 0)) {
                return $faculty;
            }
        }

        return null;
    }

    public function resolveAuthenticatedStudent(User $user): ?Student
    {
        if (filled($user->record_id)) {
            $student = Student::query()->find($user->record_id);
            if (
                $student instanceof Student
                && ($student->user_id === null || (int) $student->user_id === (int) $user->id)
                && (empty($student->email) || strcasecmp((string) $student->email, (string) $user->email) === 0)
            ) {
                return $student;
            }
        }

        if (Schema::hasColumn('students', 'user_id')) {
            $student = Student::query()->where('user_id', $user->id)->first();
            if ($student instanceof Student) {
                return $student;
            }
        }

        if (filled($user->email)) {
            $student = Student::query()->where('email', $user->email)->first();
            if ($student instanceof Student) {
                return $student;
            }
        }

        return null;
    }

    private function isEnrollmentActive(ClassEnrollment $enrollment): bool
    {
        if ($enrollment->status === false) {
            return false;
        }

        $enrollmentStatus = $enrollment->enrollment_status;

        return ! is_string($enrollmentStatus) || ! in_array($enrollmentStatus, [
            ClassEnrollment::STATUS_DROPPED,
            ClassEnrollment::STATUS_WITHDRAWN,
        ], true);
    }

    private function isPublishedForStudents(ClassPost $post): bool
    {
        $publicationStatus = is_string($post->publication_status) && $post->publication_status !== ''
            ? $post->publication_status
            : ($post->status === self::STATUS_DRAFT
                ? ClassPostPublicationStatus::Draft->value
                : ClassPostPublicationStatus::Published->value);

        return match ($publicationStatus) {
            ClassPostPublicationStatus::Published->value => true,
            ClassPostPublicationStatus::Scheduled->value => $post->published_at !== null
                && $post->published_at->lessThanOrEqualTo(now()),
            default => false,
        };
    }

    /**
     * @param  Builder<ClassEnrollment>  $query
     * @return Builder<ClassEnrollment>
     */
    private function applyActiveEnrollmentFilter(Builder $query): Builder
    {
        return $query
            ->where(static function (Builder $statusQuery): void {
                $statusQuery->whereNull('class_enrollments.status')
                    ->orWhere('class_enrollments.status', true);
            })
            ->where(static function (Builder $enrollmentStatusQuery): void {
                $enrollmentStatusQuery->whereNull('class_enrollments.enrollment_status')
                    ->orWhereNotIn('class_enrollments.enrollment_status', [
                        ClassEnrollment::STATUS_DROPPED,
                        ClassEnrollment::STATUS_WITHDRAWN,
                    ]);
            });
    }

    private function isAudienceRestrictedAssignment(ClassPost $post): bool
    {
        $type = $post->type instanceof ClassPostType ? $post->type->value : (string) $post->type;

        return $type === ClassPostType::Assignment->value
            && $post->audience_mode === self::AUDIENCE_SPECIFIC_STUDENTS;
    }

    private function canAccessPost(User $user, ClassPost $post): bool
    {
        return $this->canAccessClass($user, $this->resolvePostClass($post));
    }

    private function resolvePostClass(ClassPost $post): ?Classes
    {
        if ($post->relationLoaded('class')) {
            $class = $post->getRelation('class');

            return $class instanceof Classes ? $class : null;
        }

        return $post->class;
    }

    private function canAccessSchoolId(User $user, int $schoolId): bool
    {
        return in_array($user->role, self::PLATFORM_ADMIN_ROLES, true)
            || $user->hasAccessToOrganization($schoolId);
    }

    private function hasAccessibleSchoolContext(User $user): bool
    {
        if ($this->hasGlobalPlatformAccess($user)) {
            return true;
        }

        $currentSchoolId = $this->resolveCurrentSchoolId();

        return $currentSchoolId !== null && $this->canAccessSchoolId($user, $currentSchoolId);
    }

    private function resolveCurrentSchoolId(): ?int
    {
        if (! app()->bound(TenantContext::class)) {
            return null;
        }

        return app(TenantContext::class)->getCurrentSchoolId();
    }
}
