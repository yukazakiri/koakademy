<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Student;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use PDOException;
use RuntimeException;

final class ClassEnrollmentService
{
    private const int MAX_LOCK_ATTEMPTS = 8;

    public function canOverrideCapacity(?User $actor): bool
    {
        if (! $actor instanceof User) {
            return false;
        }

        return $actor->can('Update:StudentEnrollment')
            || $actor->can('Update:ClassEnrollment')
            || $actor->can('Update:Classes')
            || $actor->hasRole('super_admin')
            || ($actor->role?->isAdministrative() ?? false)
            || in_array($actor->role, [UserRole::Registrar, UserRole::AssistantRegistrar], true);
    }

    public function activeSeatCount(int $classId, ?int $excludeStudentId = null, bool $lockForUpdate = false): int
    {
        $query = ClassEnrollment::withoutSchoolScope()
            ->where('class_id', $classId)
            ->when(
                $excludeStudentId !== null,
                static fn (Builder $builder): Builder => $builder->where('student_id', '!=', $excludeStudentId),
            )
            ->activeSeat();

        if ($lockForUpdate) {
            return $query->orderBy('id')->lockForUpdate()->get(['id'])->count();
        }

        return $query->count();
    }

    public function hasActiveSeat(int $classId, int $studentId, bool $lockForUpdate = false): bool
    {
        $query = ClassEnrollment::withoutSchoolScope()
            ->where('class_id', $classId)
            ->where('student_id', $studentId)
            ->activeSeat();

        if ($lockForUpdate) {
            return $query->orderBy('id')->lockForUpdate()->first(['id']) instanceof ClassEnrollment;
        }

        return $query->exists();
    }

    /**
     * Lock one or more classes in globally ascending ID order to avoid AB-BA deadlocks.
     *
     * @param  list<int>  $classIds
     * @return Collection<int, Classes>
     */
    public function lockClassesInOrder(array $classIds): Collection
    {
        $uniqueIds = array_values(array_unique(array_filter(
            array_map(static fn (int|string $id): int => (int) $id, $classIds),
            static fn (int $id): bool => $id > 0,
        )));

        if ($uniqueIds === []) {
            return new Collection;
        }

        sort($uniqueIds, SORT_NUMERIC);

        return Classes::withoutSchoolScope()
            ->whereIn('id', $uniqueIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * Atomically lock a class, verify active-seat capacity, lock the student row,
     * and persist a canonical active ClassEnrollment.
     *
     * Lock order: [optional Subject lock] -> Classes (ascending id) -> Student (ascending id).
     *
     * @param  array<string, mixed>  $attributes
     * @param  (Closure(Classes): void)|null  $afterClassLocked
     * @return array{class: Classes, enrollment: ClassEnrollment, overloaded: bool, already_active: bool}
     */
    public function reserveSeat(
        int $studentId,
        int $classId,
        array $attributes = [],
        bool $forceOverload = false,
        ?User $actor = null,
        bool $restoreTrashed = false,
        ?Closure $afterClassLocked = null,
    ): array {
        if ($forceOverload && ! $this->canOverrideCapacity($actor)) {
            throw new RuntimeException('You are not authorized to override class seat capacity.');
        }

        return $this->runRetryableTransaction(function () use (
            $studentId,
            $classId,
            $attributes,
            $forceOverload,
            $restoreTrashed,
            $afterClassLocked,
        ): array {
            $lockedClass = Classes::withoutSchoolScope()
                ->whereKey($classId)
                ->lockForUpdate()
                ->first();

            if (! $lockedClass instanceof Classes || $lockedClass->trashed()) {
                throw new RuntimeException('The selected class is no longer available.');
            }

            if ($afterClassLocked !== null) {
                $afterClassLocked($lockedClass);
            }

            $reservation = $this->reserveLockedClassSeat(
                lockedClass: $lockedClass,
                studentId: $studentId,
                attributes: $attributes,
                forceOverload: $forceOverload,
                restoreTrashed: $restoreTrashed,
                throwWhenFull: true,
            );

            if ($reservation === null) {
                throw new RuntimeException(sprintf(
                    'Section %s (%s) is at full capacity.',
                    (string) $lockedClass->section,
                    (string) $lockedClass->subject_code,
                ));
            }

            return $reservation;
        });
    }

    /**
     * Attempt to reserve a seat in a specific class, returning null if the class is
     * missing/trashed or at capacity (when not forcing overload).
     *
     * @param  array<string, mixed>  $attributes
     * @param  (Closure(Classes): void)|null  $afterClassLocked
     * @return array{class: Classes, enrollment: ClassEnrollment, overloaded: bool, already_active: bool}|null
     */
    public function tryReserveSeat(
        int $studentId,
        int $classId,
        array $attributes = [],
        bool $forceOverload = false,
        ?User $actor = null,
        bool $restoreTrashed = false,
        ?Closure $afterClassLocked = null,
    ): ?array {
        if ($forceOverload && ! $this->canOverrideCapacity($actor)) {
            throw new RuntimeException('You are not authorized to override class seat capacity.');
        }

        return $this->runRetryableTransaction(function () use (
            $studentId,
            $classId,
            $attributes,
            $forceOverload,
            $restoreTrashed,
            $afterClassLocked,
        ): ?array {
            $lockedClass = Classes::withoutSchoolScope()
                ->whereKey($classId)
                ->lockForUpdate()
                ->first();

            if (! $lockedClass instanceof Classes || $lockedClass->trashed()) {
                return null;
            }

            if ($afterClassLocked !== null) {
                $afterClassLocked($lockedClass);
            }

            return $this->reserveLockedClassSeat(
                lockedClass: $lockedClass,
                studentId: $studentId,
                attributes: $attributes,
                forceOverload: $forceOverload,
                restoreTrashed: $restoreTrashed,
                throwWhenFull: false,
            );
        });
    }

    /**
     * Reserve a seat in the first candidate class (preserving caller preference order)
     * that has an available active seat, locking all candidates in ascending ID order
     * to prevent AB-BA deadlocks across concurrent writers.
     *
     * @param  list<int>  $candidateClassIds
     * @param  array<string, mixed>  $attributes
     * @param  (Closure(Classes): bool)|null  $candidateFilter
     * @return array{class: Classes, enrollment: ClassEnrollment, overloaded: bool, already_active: bool}|null
     */
    public function reserveFirstAvailableSeat(
        int $studentId,
        array $candidateClassIds,
        array $attributes = [],
        bool $forceOverload = false,
        ?User $actor = null,
        bool $restoreTrashed = false,
        ?Closure $candidateFilter = null,
    ): ?array {
        if ($forceOverload && ! $this->canOverrideCapacity($actor)) {
            throw new RuntimeException('You are not authorized to override class seat capacity.');
        }

        $orderedIds = array_values(array_unique(array_filter(
            array_map(static fn (int|string $id): int => (int) $id, $candidateClassIds),
            static fn (int $id): bool => $id > 0,
        )));

        if ($orderedIds === []) {
            return null;
        }

        return $this->runRetryableTransaction(function () use (
            $studentId,
            $orderedIds,
            $attributes,
            $forceOverload,
            $restoreTrashed,
            $candidateFilter,
        ): ?array {
            $lockedById = $this->lockClassesInOrder($orderedIds);

            $eligible = [];
            foreach ($orderedIds as $candidateId) {
                $lockedClass = $lockedById->get($candidateId);
                if (! $lockedClass instanceof Classes || $lockedClass->trashed()) {
                    continue;
                }

                if ($candidateFilter !== null && ! $candidateFilter($lockedClass)) {
                    continue;
                }

                $eligible[] = $lockedClass;
            }

            foreach ($eligible as $lockedClass) {
                $reservation = $this->reserveLockedClassSeat(
                    lockedClass: $lockedClass,
                    studentId: $studentId,
                    attributes: $attributes,
                    forceOverload: false,
                    restoreTrashed: $restoreTrashed,
                    throwWhenFull: false,
                );

                if ($reservation !== null) {
                    return $reservation;
                }
            }

            if ($forceOverload && $eligible !== []) {
                return $this->reserveLockedClassSeat(
                    lockedClass: $eligible[0],
                    studentId: $studentId,
                    attributes: $attributes,
                    forceOverload: true,
                    restoreTrashed: $restoreTrashed,
                    throwWhenFull: false,
                );
            }

            return null;
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runRetryableTransaction(Closure $callback, int $maxAttempts = self::MAX_LOCK_ATTEMPTS): mixed
    {
        if (DB::transactionLevel() > 0) {
            return DB::transaction($callback);
        }

        $attempt = 0;

        while (true) {
            try {
                return DB::transaction($callback, attempts: 3);
            } catch (PDOException $exception) {
                if (! $this->isRetryableLockFailure($exception)) {
                    throw $exception;
                }

                $attempt++;

                if ($attempt >= $maxAttempts) {
                    throw $exception;
                }

                usleep(random_int(5_000, 25_000) * $attempt);
            }
        }
    }

    public function isRetryableLockFailure(PDOException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        if (in_array($sqlState, ['40001', '40P01'], true)) {
            return true;
        }

        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        if (in_array($driverCode, [1205, 1213], true)) {
            return true;
        }

        $message = mb_strtolower($exception->getMessage());

        foreach ([
            'database is locked',
            'database table is locked',
            'deadlock',
            'lock wait timeout',
            'could not serialize access',
            'try restarting transaction',
        ] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function enrollOnce(int $studentId, int $classId, array $attributes = [], bool $restoreTrashed = false): ClassEnrollment
    {
        return DB::transaction(function () use ($studentId, $classId, $attributes, $restoreTrashed): ClassEnrollment {
            Student::withoutSchoolScope()->withTrashed()->whereKey($studentId)->lockForUpdate()->firstOrFail();

            return $this->enrollOnceWhileLocked($studentId, $classId, $attributes, $restoreTrashed);
        });
    }

    /**
     * The caller must already hold a row lock for the student.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function enrollOnceWhileLocked(
        int $studentId,
        int $classId,
        array $attributes = [],
        bool $restoreTrashed = false,
    ): ClassEnrollment {
        $existing = ClassEnrollment::withoutSchoolScope()
            ->where('student_id', $studentId)
            ->where('class_id', $classId)
            ->orderBy('id')
            ->lockForUpdate()
            ->first();

        if (! $existing instanceof ClassEnrollment && $restoreTrashed) {
            $existing = ClassEnrollment::withoutSchoolScope()
                ->onlyTrashed()
                ->where('student_id', $studentId)
                ->where('class_id', $classId)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($existing instanceof ClassEnrollment) {
                $existing->restore();
            }
        }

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

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{class: Classes, enrollment: ClassEnrollment, overloaded: bool, already_active: bool}|null
     */
    private function reserveLockedClassSeat(
        Classes $lockedClass,
        int $studentId,
        array $attributes,
        bool $forceOverload,
        bool $restoreTrashed,
        bool $throwWhenFull,
    ): ?array {
        $alreadyActive = $this->hasActiveSeat((int) $lockedClass->id, $studentId, lockForUpdate: true);
        $overloaded = false;

        if (! $alreadyActive && $lockedClass->hasSeatLimit()) {
            $activeSeats = $this->activeSeatCount(
                classId: (int) $lockedClass->id,
                excludeStudentId: $studentId,
                lockForUpdate: true,
            );

            if ($activeSeats >= (int) $lockedClass->maximum_slots) {
                if (! $forceOverload) {
                    if ($throwWhenFull) {
                        throw new RuntimeException(sprintf(
                            'Section %s (%s) is at full capacity (%d/%d).',
                            (string) $lockedClass->section,
                            (string) $lockedClass->subject_code,
                            $activeSeats,
                            (int) $lockedClass->maximum_slots,
                        ));
                    }

                    return null;
                }

                $overloaded = true;
            }
        }

        Student::withoutSchoolScope()->withTrashed()->whereKey($studentId)->lockForUpdate()->firstOrFail();

        $writeAttributes = $attributes;
        if (! $alreadyActive) {
            $writeAttributes['status'] = true;
            $writeAttributes['enrollment_status'] = ClassEnrollment::STATUS_ENROLLED;
        } else {
            $writeAttributes['status'] = true;
            unset($writeAttributes['enrollment_status']);
        }

        $enrollment = $this->enrollOnceWhileLocked(
            studentId: $studentId,
            classId: (int) $lockedClass->id,
            attributes: $writeAttributes,
            restoreTrashed: $restoreTrashed,
        );

        return [
            'class' => $lockedClass,
            'enrollment' => $enrollment,
            'overloaded' => $overloaded,
            'already_active' => $alreadyActive,
        ];
    }
}
