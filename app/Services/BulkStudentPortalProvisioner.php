<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

final class BulkStudentPortalProvisioner
{
    // Keep synchronous password hashing within the Desktop request budget.
    public const int MAX_STUDENTS = 25;

    public function __construct(
        private readonly UserSystemRoleService $roles,
        private readonly StudentOrganizationAssignmentService $organizations,
    ) {}

    /**
     * @param  list<int>  $studentIds
     * @return array{affected: int, skipped: int, failed: int, results: list<array{student_id: int, status: string}>}
     */
    public function provision(int $schoolId, array $studentIds): array
    {
        $affected = 0;
        $skipped = 0;
        $failed = 0;
        $results = [];

        foreach ($studentIds as $studentId) {
            try {
                $status = DB::transaction(fn (): string => $this->provisionOne($schoolId, $studentId), 3);
            } catch (Throwable $exception) {
                report($exception);
                $status = 'failed';
            }

            match ($status) {
                'created' => $affected++,
                'failed' => $failed++,
                default => $skipped++,
            };

            $results[] = ['student_id' => $studentId, 'status' => $status];
        }

        return ['affected' => $affected, 'skipped' => $skipped, 'failed' => $failed, 'results' => $results];
    }

    private function provisionOne(int $schoolId, int $studentId): string
    {
        $student = Student::query()->forSchool($schoolId)->lockForUpdate()->find($studentId);
        if (! $student instanceof Student) {
            // Do not distinguish missing, archived, or another school's records.
            return 'unavailable';
        }

        if ($student->user_id !== null) {
            return 'already_linked';
        }

        $email = mb_strtolower(mb_trim((string) $student->email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'invalid_email';
        }

        if ($this->userEmailExists($email) || Student::query()
            ->forSchool($schoolId)
            ->whereKeyNot($studentId)
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->exists()
        ) {
            // Never link, reset, or disclose another existing identity in bulk.
            return 'email_conflict';
        }

        $role = $student->student_type === StudentType::SeniorHighSchool ? UserRole::ShsStudent : UserRole::Student;

        try {
            // Savepoint so a concurrent user-email collision can be handled without
            // making the outer student's transaction unusable on PostgreSQL.
            $user = DB::transaction(fn (): User => User::query()->create([
                'name' => $student->full_name,
                'email' => $email,
                'password' => Hash::make(Str::random(32)),
                'role' => $role,
                'school_id' => $schoolId,
                'record_id' => $studentId,
            ]));
        } catch (UniqueConstraintViolationException $exception) {
            if ($this->userEmailExists($email)) {
                return 'email_conflict';
            }

            throw $exception;
        }

        $this->roles->assign($user, $role);
        $user->markPasswordProvisioned(false);
        $this->organizations->assign($user, $student);

        return 'created';
    }

    private function userEmailExists(string $email): bool
    {
        return User::withTrashed()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->exists();
    }
}
