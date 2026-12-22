<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ClassEnrollment;
use App\Models\Student;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

final class ClassEnrollmentService
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function enrollOnce(int $studentId, int $classId, array $attributes = []): ClassEnrollment
    {
        return DB::transaction(function () use ($studentId, $classId, $attributes): ClassEnrollment {
            Student::query()->whereKey($studentId)->lockForUpdate()->firstOrFail();

            return $this->enrollOnceWhileLocked($studentId, $classId, $attributes);
        });
    }

    /**
     * The caller must already hold a row lock for the student.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function enrollOnceWhileLocked(int $studentId, int $classId, array $attributes = []): ClassEnrollment
    {
        $existing = ClassEnrollment::query()
            ->where('student_id', $studentId)
            ->where('class_id', $classId)
            ->first();

        $statusAttributes = ClassEnrollment::resolveStatusAttributes(
            enrollmentStatusInput: $attributes['enrollment_status'] ?? null,
            hasEnrollmentStatus: array_key_exists('enrollment_status', $attributes),
            statusInput: $attributes['status'] ?? null,
            hasStatus: array_key_exists('status', $attributes),
            existing: $existing,
        );

        if ($existing instanceof ClassEnrollment) {
            $updates = [];
            if ($statusAttributes !== []) {
                if ((bool) $existing->status !== $statusAttributes['status']) {
                    $updates['status'] = $statusAttributes['status'];
                }
                if ($existing->enrollment_status !== $statusAttributes['enrollment_status']) {
                    $updates['enrollment_status'] = $statusAttributes['enrollment_status'];
                }
            }

            if ($updates !== []) {
                $existing->forceFill($updates)->save();
            }

            return $existing;
        }

        $resolvedStatus = $statusAttributes !== []
            ? $statusAttributes
            : [
                'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
                'status' => true,
            ];

        return ClassEnrollment::query()->create([
            ...Arr::except($attributes, ['id', 'student_id', 'class_id', 'deleted_at', 'status', 'enrollment_status']),
            ...$resolvedStatus,
            'student_id' => $studentId,
            'class_id' => $classId,
        ]);
    }
}
