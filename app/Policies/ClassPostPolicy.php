<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\ClassPostType;
use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\Faculty;
use App\Models\Student;
use App\Models\User;
use App\Support\Database\JsonArrayQuery;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Support\Facades\Schema;

final class ClassPostPolicy
{
    use HandlesAuthorization;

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
        return $authUser->can('ViewAny:ClassPost')
            || ($authUser instanceof User && (
                $authUser->isAdministrative()
                || $authUser->isFaculty()
                || $authUser->isStudentRole()
                || in_array($authUser->role, self::ADMIN_OR_REGISTRAR_ROLES, true)
            ));
    }

    public function view(AuthUser $authUser, ?ClassPost $post = null): bool
    {
        if ($authUser instanceof User && $authUser->isStudentRole()) {
            return $post !== null && $this->isPostVisibleToStudent($authUser, $post);
        }

        if ($authUser->can('View:ClassPost')
            || ($authUser instanceof User && ($authUser->isAdministrative() || in_array($authUser->role, self::ADMIN_OR_REGISTRAR_ROLES, true)))
        ) {
            return true;
        }

        if ($post !== null && $authUser instanceof User && $authUser->isFaculty()) {
            return $this->ownsClass($authUser, $post->class);
        }

        return false;
    }

    public function create(AuthUser $authUser, ?Classes $class = null): bool
    {
        if ($authUser->can('Create:ClassPost')
            || ($authUser instanceof User && in_array($authUser->role, self::ADMIN_OR_REGISTRAR_ROLES, true))
        ) {
            return true;
        }

        if ($class !== null && $authUser instanceof User && $authUser->isFaculty()) {
            return $this->ownsClass($authUser, $class);
        }

        return false;
    }

    public function update(AuthUser $authUser, ?ClassPost $post = null): bool
    {
        if ($authUser->can('Update:ClassPost')
            || ($authUser instanceof User && in_array($authUser->role, self::ADMIN_OR_REGISTRAR_ROLES, true))
        ) {
            return true;
        }

        if ($post !== null && $authUser instanceof User && $authUser->isFaculty()) {
            return $this->ownsClass($authUser, $post->class);
        }

        return false;
    }

    public function delete(AuthUser $authUser, ?ClassPost $post = null): bool
    {
        if ($authUser->can('Delete:ClassPost')
            || ($authUser instanceof User && in_array($authUser->role, self::ADMIN_OR_REGISTRAR_ROLES, true))
        ) {
            return true;
        }

        if ($post !== null && $authUser instanceof User && $authUser->isFaculty()) {
            return $this->ownsClass($authUser, $post->class);
        }

        return false;
    }

    public function restore(AuthUser $authUser, ?ClassPost $post = null): bool
    {
        return $authUser->can('Restore:ClassPost')
            || ($authUser instanceof User && in_array($authUser->role, self::ADMIN_OR_REGISTRAR_ROLES, true));
    }

    public function forceDelete(AuthUser $authUser, ?ClassPost $post = null): bool
    {
        return $authUser->can('ForceDelete:ClassPost')
            || ($authUser instanceof User && in_array($authUser->role, [
                UserRole::Developer,
                UserRole::SuperAdmin,
                UserRole::Admin,
            ], true));
    }

    public function hasBroadListAccess(User $user): bool
    {
        if ($user->isStudentRole()) {
            return false;
        }

        return $user->can('ViewAny:ClassPost')
            || $user->isAdministrative()
            || in_array($user->role, self::ADMIN_OR_REGISTRAR_ROLES, true);
    }

    public function isPostVisibleToStudent(User $user, ClassPost $post): bool
    {
        $student = $this->resolveAuthenticatedStudent($user);

        if (! $student instanceof Student) {
            return false;
        }

        return ClassEnrollment::query()
            ->where('class_id', $post->class_id)
            ->where('student_id', $student->id)
            ->whereHas('class')
            ->get()
            ->contains(fn (ClassEnrollment $enrollment): bool => $this->isVisibleToEnrollment($post, $enrollment));
    }

    /**
     * The single source of truth for student post visibility: no drafts, and
     * assignments addressed to specific students only for their enrollment.
     */
    public function isVisibleToEnrollment(ClassPost $post, ClassEnrollment $enrollment): bool
    {
        if ((int) $post->class_id !== (int) $enrollment->class_id || $post->status === self::STATUS_DRAFT) {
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
        // Keep enrollment scopes (including tenant and soft-delete checks) in
        // the audience subquery as well as the class-membership check.
        $enrollments = ClassEnrollment::query()
            ->select('class_enrollments.id')
            ->whereColumn('class_enrollments.class_id', 'class_posts.class_id')
            ->where('class_enrollments.student_id', $student->id);

        $query->whereHas('class.class_enrollments', fn (Builder $enrollmentQuery) => $enrollmentQuery->where('student_id', $student->id))
            ->where(function (Builder $status): void {
                $status->whereNull('class_posts.status')
                    ->orWhere('class_posts.status', '!=', self::STATUS_DRAFT);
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
        if (! $class || $class->faculty_id === null || ! $user->role?->isFaculty()) {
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

        return ClassEnrollment::query()
            ->where('class_id', $classId)
            ->where('student_id', $student->id)
            ->whereHas('class')
            ->first();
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
            if ($student instanceof Student && (empty($student->email) || strcasecmp((string) $student->email, (string) $user->email) === 0)) {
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

    private function isAudienceRestrictedAssignment(ClassPost $post): bool
    {
        $type = $post->type instanceof ClassPostType ? $post->type->value : (string) $post->type;

        return $type === ClassPostType::Assignment->value
            && $post->audience_mode === self::AUDIENCE_SPECIFIC_STUDENTS;
    }
}
