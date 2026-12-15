<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentContinuingEnrollmentService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StudentEnrollmentApiController extends Controller
{
    public function options(
        Request $request,
        StudentContinuingEnrollmentService $service,
    ): JsonResponse {
        $student = $this->resolveAuthenticatedStudent($request);
        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        return response()->json([
            'data' => $service->options($student),
        ]);
    }

    public function submit(
        Request $request,
        StudentContinuingEnrollmentService $service,
    ): JsonResponse {
        /** @var User|null $user */
        $user = $request->user();
        $student = $this->resolveAuthenticatedStudent($request);
        if (! $student instanceof Student || ! $user instanceof User) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $validated = $request->validate([
            'subject_ids' => ['required', 'array', 'min:1', 'max:20'],
            'subject_ids.*' => ['required', 'integer', 'distinct'],
            'academic_year' => ['nullable', 'integer', 'in:1,2,3,4,5,6,11,12'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $result = $service->submit(
                student: $student,
                actor: $user,
                subjectIds: array_values(array_map(static fn (mixed $id): int => (int) $id, (array) $validated['subject_ids'])),
                academicYear: isset($validated['academic_year']) ? (int) $validated['academic_year'] : null,
                remarks: isset($validated['remarks']) ? (string) $validated['remarks'] : null,
            );

            return response()->json([
                'message' => 'Enrollment request submitted for advising.',
                'data' => $result,
            ], 201);
        } catch (DomainException $exception) {
            return response()->json([
                'error' => true,
                'code' => 'ENROLLMENT_REJECTED',
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    private function resolveAuthenticatedStudent(Request $request): ?Student
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);

        return Student::withoutSchoolScope()
            ->with([
                'Course' => static fn ($query) => $query->withoutSchoolScope(),
                'shsStrand',
            ])
            ->where(function ($query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhere(function ($unclaimed) use ($user): void {
                        $unclaimed->whereNull('user_id')
                            ->when($user->school_id !== null, static fn ($q) => $q->where('school_id', $user->school_id))
                            ->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $user->email))]);
                    });
            })
            ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$user->id])
            ->first();
    }
}
