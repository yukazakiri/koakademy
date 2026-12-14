<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Faculty;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

final class ApiIdentityService
{
    public function studentFor(User $user): ?Student
    {
        $schoolId = app(TenantContext::class)->getCurrentSchoolId() ?? $user->school_id;

        return Student::query()
            ->when($schoolId !== null, function (Builder $query) use ($schoolId): void {
                $query->where(function (Builder $scope) use ($schoolId): void {
                    $scope->where('school_id', $schoolId)
                        ->orWhere(function (Builder $legacy) use ($schoolId): void {
                            $legacy->whereNull('school_id')
                                ->where('institution_id', $schoolId);
                        });
                });
            })
            ->where(function (Builder $query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhere(function (Builder $emailFallback) use ($user): void {
                        $emailFallback->whereNull('user_id')
                            ->where('email', $user->email);
                    });
            })
            ->first();
    }

    public function facultyFor(User $user): ?Faculty
    {
        $schoolId = app(TenantContext::class)->getCurrentSchoolId() ?? $user->school_id;

        $baseQuery = static fn (): Builder => Faculty::query()
            ->when($schoolId !== null, fn (Builder $query) => $query->where('school_id', $schoolId));

        if (filled($user->record_id) && Str::isUuid((string) $user->record_id)) {
            $faculty = $baseQuery()->whereKey((string) $user->record_id)->first();
            if ($faculty instanceof Faculty) {
                return $faculty;
            }
        }

        if (filled($user->faculty_id_number)) {
            $faculty = $baseQuery()->where('faculty_id_number', $user->faculty_id_number)->first();
            if ($faculty instanceof Faculty) {
                return $faculty;
            }
        }

        if (filled($user->email)) {
            $faculty = $baseQuery()->where('email', $user->email)->first();
            if ($faculty instanceof Faculty) {
                return $faculty;
            }
        }

        return null;
    }
}
