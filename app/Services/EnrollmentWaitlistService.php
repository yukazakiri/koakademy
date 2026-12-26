<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\WaitlistAssignmentBlocked;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\EnrollmentClassWaitlist;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;

final readonly class EnrollmentWaitlistService
{
    public const int DEFAULT_PER_PAGE = 25;

    public const int MAX_PER_PAGE = 100;

    public const string INCOMPATIBLE_CLASS_MESSAGE = 'The selected class no longer matches this subject, program, and term.';

    /**
     * How many times a queue write is retried after a concurrent insert wins
     * the position or the active-entry slot.
     */
    private const int MaxQueueWriteAttempts = 8;

    public function __construct(
        private GeneralSettingsService $settingsService,
        private ClassEnrollmentService $classEnrollmentService,
    ) {}

    /**
     * Build the term-level Unassigned Seats + Waitlist Queue snapshot without N+1 queries.
     *
     * Unassigned rows are filtered and paginated in SQL so totals are accurate
     * regardless of the visible page. Waitlist rows are likewise paginated and
     * their status counts are aggregated over the full filtered queue.
     *
     * @return array<string, mixed>
     */
    public function queueSnapshot(
        ?string $schoolYear = null,
        ?int $semester = null,
        ?string $search = null,
        ?int $courseId = null,
        int $unassignedPage = 1,
        int $waitlistPage = 1,
        int $perPage = self::DEFAULT_PER_PAGE,
    ): array {
        $resolvedYear = GeneralSettingsService::normalizeSchoolYear(
            $schoolYear ?? $this->settingsService->getCurrentSchoolYearString()
        );
        $resolvedSemester = $semester ?? $this->settingsService->getCurrentSemester();
        $unassignedPage = max(1, $unassignedPage);
        $waitlistPage = max(1, $waitlistPage);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));

        $termClasses = Classes::query()
            ->with(['Faculty'])
            ->forAcademicPeriod($resolvedYear, $resolvedSemester)
            ->withCount(['class_enrollments' => static fn ($q) => $q->activeSeat()])
            ->get();

        $unassignedBase = $this->termSubjectEnrollmentsQuery($resolvedYear, $resolvedSemester);
        $this->applyUnassignedFilter($unassignedBase);
        $this->applySubjectEnrollmentFilters($unassignedBase, $search, $courseId);

        [$autoAssignableCount, $allFullCount] = $this->countUnassignedBySeatAvailability($termClasses, $unassignedBase);

        $unassignedQuery = (clone $unassignedBase)
            ->with(['student.Course', 'subject', 'studentEnrollment'])
            ->orderBy('subject_enrollments.id');
        $unassignedPaginator = $this->paginateQueue($unassignedQuery, $perPage, 'unassigned_page', $unassignedPage);

        $pageSubjectEnrollmentIds = $unassignedPaginator->getCollection()
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $waitingBySubjectEnrollment = Schema::hasTable('enrollment_class_waitlists') && $pageSubjectEnrollmentIds !== []
            ? EnrollmentClassWaitlist::query()
                ->waiting()
                ->whereRaw("REPLACE(school_year, ' ', '') = ?", [str_replace(' ', '', $resolvedYear)])
                ->where('semester', $resolvedSemester)
                ->whereIn('subject_enrollment_id', $pageSubjectEnrollmentIds)
                ->get()
                ->keyBy('subject_enrollment_id')
            : collect();

        $unassignedItems = $unassignedPaginator->getCollection()
            ->map(function (SubjectEnrollment $se) use ($termClasses, $waitingBySubjectEnrollment): ?array {
                if (! $se->subject instanceof Subject) {
                    return null;
                }

                $courseIdForMatch = $se->studentEnrollment?->course_id ?? $se->student?->course_id;
                $matchingClasses = $this->compatibleClassesForEnrollment($termClasses, $se, $se->studentEnrollment, $se->subject, $courseIdForMatch);
                $openClasses = $matchingClasses->filter(fn (Classes $c): bool => $this->hasAvailableSlot($c))->values();
                $fullClasses = $matchingClasses->filter(fn (Classes $c): bool => ! $this->hasAvailableSlot($c))->values();

                $waitlist = $waitingBySubjectEnrollment->get($se->id);

                return [
                    'subject_enrollment_id' => $se->id,
                    'enrollment_id' => $se->enrollment_id,
                    'student_id' => $se->student_id,
                    'student_number' => $se->student?->student_id ?? $se->student_id,
                    'student_name' => $se->student?->full_name ?? 'Unknown Student',
                    'course_code' => $se->student?->Course?->code,
                    'subject_id' => $se->subject->id,
                    'subject_code' => $se->subject->code,
                    'subject_title' => $se->subject->title,
                    'has_open_seat' => $openClasses->isNotEmpty(),
                    'is_waitlisted' => $waitlist instanceof EnrollmentClassWaitlist,
                    'waitlist_id' => $waitlist?->id,
                    'waitlist_position' => $waitlist?->position,
                    'open_classes' => $openClasses->map(fn (Classes $c): array => $this->serializeClassOption($c))->all(),
                    'full_classes' => $fullClasses->map(fn (Classes $c): array => $this->serializeClassOption($c))->all(),
                ];
            })
            ->filter()
            ->values()
            ->all();

        $waitlists = [];
        $waitlistPagination = [
            'current_page' => 1,
            'last_page' => 1,
            'per_page' => $perPage,
            'total' => 0,
            'from' => null,
            'to' => null,
        ];
        $waitingCount = 0;
        $promotedCount = 0;

        if (Schema::hasTable('enrollment_class_waitlists')) {
            $waitlistBase = EnrollmentClassWaitlist::query()
                ->whereRaw("REPLACE(school_year, ' ', '') = ?", [str_replace(' ', '', $resolvedYear)])
                ->where('semester', $resolvedSemester);

            $this->applyWaitlistFilters($waitlistBase, $search, $courseId);

            $statusCounts = (clone $waitlistBase)
                ->reorder()
                ->selectRaw('status, COUNT(*) as aggregate')
                ->groupBy('status')
                ->toBase()
                ->get()
                ->mapWithKeys(static fn (object $row): array => [(string) $row->status => (int) $row->aggregate]);

            $waitingCount = (int) ($statusCounts[EnrollmentClassWaitlist::StatusWaiting] ?? 0);
            $promotedCount = (int) ($statusCounts[EnrollmentClassWaitlist::StatusPromoted] ?? 0);

            $waitlistQuery = $waitlistBase
                ->with(['student.Course', 'subject', 'enrollment', 'subjectEnrollment', 'preferredClass', 'promotedClass', 'addedBy:id,name', 'promotedBy:id,name', 'fifoOverriddenBy:id,name'])
                ->orderByRaw("CASE WHEN status = 'waiting' THEN 0 ELSE 1 END")
                ->orderBy('subject_id')
                ->orderBy('position')
                ->orderBy('id');
            $waitlistPaginator = $this->paginateQueue($waitlistQuery, $perPage, 'waitlist_page', $waitlistPage);

            $waitlists = $waitlistPaginator->getCollection()
                ->map(function (EnrollmentClassWaitlist $w) use ($termClasses): array {
                    $courseIdForMatch = $w->enrollment?->course_id ?? $w->student?->course_id;
                    $openForSubject = $w->subject instanceof Subject
                        ? $this->compatibleClassesForEnrollment($termClasses, $w->subjectEnrollment, $w->enrollment, $w->subject, $courseIdForMatch)
                            ->filter(fn (Classes $c): bool => $this->hasAvailableSlot($c))
                            ->values()
                            ->map(fn (Classes $c): array => $this->serializeClassOption($c))
                            ->all()
                        : [];

                    return [
                        'id' => $w->id,
                        'student_enrollment_id' => $w->student_enrollment_id,
                        'subject_enrollment_id' => $w->subject_enrollment_id,
                        'student_id' => $w->student_id,
                        'student_number' => $w->student?->student_id ?? $w->student_id,
                        'student_name' => $w->student?->full_name ?? 'Unknown Student',
                        'course_code' => $w->student?->Course?->code,
                        'subject_id' => $w->subject_id,
                        'subject_code' => $w->subject?->code ?? 'Subject',
                        'subject_title' => $w->subject?->title ?? 'Untitled',
                        'position' => $w->position,
                        'status' => $w->status,
                        'notes' => $w->notes,
                        'fifo_override_reason' => $w->fifo_override_reason,
                        'fifo_overridden_by' => $w->fifoOverriddenBy?->name
                            ?? ($w->fifo_overridden_by !== null ? sprintf('User #%d', $w->fifo_overridden_by) : null),
                        'fifo_overridden_at' => $w->fifo_overridden_at?->toIso8601String(),
                        'preferred_class_id' => $w->preferred_class_id,
                        'preferred_section' => $w->preferredClass?->section,
                        'promoted_section' => $w->promotedClass?->section,
                        'promoted_at' => $w->promoted_at?->toIso8601String(),
                        'added_by' => $w->addedBy?->name ?? 'Administrator',
                        'created_at' => $w->created_at?->toIso8601String(),
                        'open_classes' => $openForSubject,
                    ];
                })
                ->values()
                ->all();

            $waitlistPagination = $this->paginationMeta($waitlistPaginator);
        }

        return [
            'term' => [
                'school_year' => $resolvedYear,
                'semester' => $resolvedSemester,
            ],
            'unassigned' => $unassignedItems,
            'unassigned_pagination' => $this->paginationMeta($unassignedPaginator),
            'waitlists' => $waitlists,
            'waitlists_pagination' => $waitlistPagination,
            'stats' => [
                'unassigned_count' => $unassignedPaginator->total(),
                'auto_assignable_count' => $autoAssignableCount,
                'all_sections_full_count' => $allFullCount,
                'waiting_count' => $waitingCount,
                'promoted_count' => $promotedCount,
            ],
        ];
    }

    public function addToWaitlist(
        SubjectEnrollment $subjectEnrollment,
        User $actor,
        ?int $preferredClassId = null,
        ?string $notes = null,
    ): EnrollmentClassWaitlist {
        if ($subjectEnrollment->subject_id === null) {
            throw new RuntimeException('Only subject enrollments linked to an enrollment and subject can join a waitlist.');
        }

        return $this->runQueueTransaction(function () use ($subjectEnrollment, $actor, $preferredClassId, $notes): EnrollmentClassWaitlist {
            $subjectId = (int) $subjectEnrollment->subject_id;
            $this->lockQueueScope($subjectId);
            $subjectEnrollment = SubjectEnrollment::query()->lockForUpdate()->findOrFail($subjectEnrollment->id);
            if ((int) $subjectEnrollment->subject_id !== $subjectId) {
                throw new RuntimeException('The subject changed. Refresh and try again.');
            }

            $studentEnrollment = $this->assertSubjectEnrollmentCanWait($subjectEnrollment);
            $schoolYear = GeneralSettingsService::normalizeSchoolYear((string) $subjectEnrollment->school_year);

            if ($preferredClassId !== null) {
                $preferredClass = Classes::query()->whereKey($preferredClassId)->lockForUpdate()->first();
                $this->assertClassCompatible($preferredClass, $subjectEnrollment, $studentEnrollment);
            }

            $existing = EnrollmentClassWaitlist::query()
                ->waiting()
                ->where('subject_enrollment_id', $subjectEnrollment->id)
                ->lockForUpdate()
                ->first();

            if ($existing instanceof EnrollmentClassWaitlist) {
                if ($this->entryMatchesEnrollment($existing, $subjectEnrollment)) {
                    return $existing;
                }

                if ((int) $existing->subject_id !== $subjectId) {
                    throw new RuntimeException('The waitlist subject changed. Refresh and try again.');
                }

                $existing->forceFill(['status' => EnrollmentClassWaitlist::StatusCancelled])->save();
            }

            // Positions are monotonic per subject/term across every status,
            // so a cancellation or promotion never frees a historical
            // position for a later arrival to reuse.
            $nextPosition = ((int) EnrollmentClassWaitlist::query()
                ->where('subject_id', $subjectEnrollment->subject_id)
                ->where('school_year', $schoolYear)
                ->where('semester', $subjectEnrollment->semester)
                ->max('position')) + 1;

            return EnrollmentClassWaitlist::query()->create([
                'school_id' => $subjectEnrollment->school_id ?? $studentEnrollment->school_id,
                'student_enrollment_id' => $subjectEnrollment->enrollment_id,
                'student_id' => $subjectEnrollment->student_id,
                'subject_enrollment_id' => $subjectEnrollment->id,
                'subject_id' => $subjectEnrollment->subject_id,
                'preferred_class_id' => $preferredClassId,
                'school_year' => $schoolYear,
                'semester' => $subjectEnrollment->semester,
                'position' => $nextPosition,
                'status' => EnrollmentClassWaitlist::StatusWaiting,
                'notes' => $notes !== null && mb_trim($notes) !== '' ? mb_trim($notes) : null,
                'added_by' => $actor->id,
            ]);
        });
    }

    public function assignClass(
        SubjectEnrollment $subjectEnrollment,
        Classes $class,
        User $actor,
        bool $forceOverload = false,
        bool $overrideScheduleConflicts = false,
        ?string $fifoOverrideReason = null,
    ): void {
        if ($forceOverload && ! $this->classEnrollmentService->canOverrideCapacity($actor)) {
            throw new RuntimeException('You are not authorized to override class seat capacity.');
        }

        $this->runQueueTransaction(function () use ($subjectEnrollment, $class, $actor, $forceOverload, $overrideScheduleConflicts, $fifoOverrideReason): void {
            if ($subjectEnrollment->subject_id === null || $subjectEnrollment->enrollment_id === null) {
                throw new RuntimeException('Only subject enrollments linked to an enrollment and subject can be assigned to a class.');
            }

            $subjectId = (int) $subjectEnrollment->subject_id;
            $this->lockQueueScope($subjectId);
            $subjectEnrollment = SubjectEnrollment::query()->lockForUpdate()->findOrFail($subjectEnrollment->id);
            if ((int) $subjectEnrollment->subject_id !== $subjectId) {
                throw new RuntimeException('The subject changed. Refresh and try again.');
            }

            $studentEnrollment = $this->assertActiveSubjectEnrollment($subjectEnrollment);
            $lockedCandidate = Classes::query()->whereKey($class->id)->lockForUpdate()->first();
            $this->assertClassCompatible($lockedCandidate, $subjectEnrollment, $studentEnrollment);

            $reservation = $this->classEnrollmentService->reserveSeat(
                studentId: (int) $subjectEnrollment->student_id,
                classId: (int) $class->id,
                attributes: ['school_id' => $subjectEnrollment->school_id ?? $studentEnrollment->school_id],
                forceOverload: $forceOverload,
                actor: $actor,
                restoreTrashed: true,
                afterClassLocked: function (Classes $lockedClass) use ($subjectEnrollment, $studentEnrollment, $actor, $fifoOverrideReason, $overrideScheduleConflicts): void {
                    $lockedClass->loadMissing('schedules');

                    $this->assertClassCompatible($lockedClass, $subjectEnrollment, $studentEnrollment);

                    $this->assertWaitlistAssignmentAllowed(
                        $subjectEnrollment->subject_id,
                        $subjectEnrollment->enrollment_id,
                        $actor,
                        $fifoOverrideReason,
                        schoolYear: (string) $subjectEnrollment->school_year,
                        semester: (int) $subjectEnrollment->semester,
                    );

                    if (! $overrideScheduleConflicts) {
                        $existingClasses = ClassEnrollment::query()
                            ->where('student_id', $subjectEnrollment->student_id)
                            ->activeSeat()
                            ->where('class_id', '!=', $lockedClass->id)
                            ->whereHas('class', static function ($q) use ($subjectEnrollment): void {
                                $q->forAcademicPeriod((string) $subjectEnrollment->school_year, (int) $subjectEnrollment->semester);
                            })
                            ->with('class.schedules')
                            ->get()
                            ->pluck('class')
                            ->filter(static fn ($c): bool => $c instanceof Classes);

                        $conflictService = app(Scheduling\ScheduleConflictService::class);
                        foreach ($existingClasses as $existingClass) {
                            if ($conflictService->hasScheduleConflict($lockedClass, $existingClass)) {
                                throw new RuntimeException(sprintf(
                                    'Section %s (%s) conflicts with %s (%s).',
                                    (string) $lockedClass->section,
                                    (string) $lockedClass->subject_code,
                                    (string) $existingClass->subject_code,
                                    (string) $existingClass->section,
                                ));
                            }
                        }
                    }
                },
            );

            $lockedClass = $reservation['class'];

            // Update SubjectEnrollment cleanly without triggering duplicate deletion
            $subjectEnrollment->forceFill([
                'class_id' => $lockedClass->id,
                'section' => (string) $lockedClass->section,
            ])->saveQuietly();

            if (Schema::hasTable('enrollment_class_waitlists')) {
                EnrollmentClassWaitlist::query()
                    ->waiting()
                    ->where('subject_enrollment_id', $subjectEnrollment->id)
                    ->where('student_enrollment_id', $subjectEnrollment->enrollment_id)
                    ->where('subject_id', $subjectEnrollment->subject_id)
                    ->where('school_year', GeneralSettingsService::normalizeSchoolYear((string) $subjectEnrollment->school_year))
                    ->where('semester', $subjectEnrollment->semester)
                    ->update([
                        'status' => EnrollmentClassWaitlist::StatusPromoted,
                        'promoted_by' => $actor->id,
                        'promoted_class_id' => $lockedClass->id,
                        'promoted_at' => now(),
                    ]);
            }
        });
    }

    public function promoteWaitlist(
        EnrollmentClassWaitlist $waitlist,
        User $actor,
        ?int $targetClassId = null,
        bool $forceOverload = false,
        ?string $fifoOverrideReason = null,
    ): EnrollmentClassWaitlist {
        $overrideReason = $this->normalizeReason($fifoOverrideReason);

        if ($forceOverload && ! $this->classEnrollmentService->canOverrideCapacity($actor)) {
            throw new RuntimeException('You are not authorized to override class seat capacity.');
        }

        if ($overrideReason !== null && ! $this->canOverrideFifo($actor)) {
            throw new RuntimeException('You are not authorized to override the waitlist FIFO order.');
        }

        if ($overrideReason !== null && (mb_strlen($overrideReason) < 5 || mb_strlen($overrideReason) > 500)) {
            throw new RuntimeException('The FIFO override reason must be between 5 and 500 characters.');
        }

        return $this->runQueueTransaction(function () use ($waitlist, $actor, $targetClassId, $forceOverload, $overrideReason): EnrollmentClassWaitlist {
            // Lock the subject row before the waitlist row so additions,
            // cancellations and promotions always take locks in the same
            // order. That keeps a queue scope stable without deadlocks.
            $this->lockQueueScope((int) $waitlist->subject_id);

            $subjectEnrollment = SubjectEnrollment::query()->lockForUpdate()->findOrFail($waitlist->subject_enrollment_id);
            $lockedWaitlist = EnrollmentClassWaitlist::query()->lockForUpdate()->findOrFail($waitlist->id);
            if ($lockedWaitlist->status !== EnrollmentClassWaitlist::StatusWaiting) {
                throw new RuntimeException('Only waiting entries can be promoted.');
            }
            if (! $this->entryMatchesEnrollment($lockedWaitlist, $subjectEnrollment)) {
                throw new RuntimeException('The waitlist entry no longer matches the current enrollment term. Cancel it before rejoining.');
            }

            $studentEnrollment = $this->assertSubjectEnrollmentCanWait($subjectEnrollment);

            $classId = $targetClassId ?? $lockedWaitlist->preferred_class_id;

            if ($classId !== null) {
                $class = Classes::query()->whereKey($classId)->lockForUpdate()->first();
                $this->assertClassCompatible($class, $subjectEnrollment, $studentEnrollment);

                $this->assignClass($subjectEnrollment, $class, $actor, $forceOverload, fifoOverrideReason: $overrideReason);
            } else {
                $subject = $subjectEnrollment->subject;
                if (! $subject instanceof Subject) {
                    throw new RuntimeException(self::INCOMPATIBLE_CLASS_MESSAGE);
                }

                $courseId = $studentEnrollment->course_id ?? $subjectEnrollment->student?->course_id;
                $termClasses = Classes::query()
                    ->forAcademicPeriod((string) $lockedWaitlist->school_year, $lockedWaitlist->semester)
                    ->withCount(['class_enrollments' => static fn ($q) => $q->activeSeat()])
                    ->get();

                $compatibleCandidates = $this->compatibleClassesForEnrollment($termClasses, $subjectEnrollment, $studentEnrollment, $subject, $courseId)
                    ->sortBy(fn (Classes $c): array => [
                        $this->hasAvailableSlot($c) ? 0 : 1,
                        (int) ($c->class_enrollments_count ?? 0),
                        (int) $c->id,
                    ])
                    ->values();

                if ($compatibleCandidates->isEmpty()) {
                    throw new RuntimeException('No open section is currently available for this subject.');
                }

                // Lock all compatible candidates in globally ascending ID order so a
                // concurrent seat loss on candidate A cleanly falls through to candidate B.
                $this->classEnrollmentService->lockClassesInOrder(
                    $compatibleCandidates->pluck('id')->map(intval(...))->values()->all(),
                );

                $assigned = false;
                $lastFailure = null;
                foreach ($compatibleCandidates as $candidate) {
                    try {
                        $this->assignClass($subjectEnrollment, $candidate, $actor, false, fifoOverrideReason: $overrideReason);
                        $assigned = true;
                        break;
                    } catch (WaitlistAssignmentBlocked $exception) {
                        throw $exception;
                    } catch (RuntimeException $exception) {
                        $lastFailure = $exception;
                    }
                }

                if (! $assigned && $forceOverload) {
                    foreach ($compatibleCandidates as $candidate) {
                        try {
                            $this->assignClass($subjectEnrollment, $candidate, $actor, true, fifoOverrideReason: $overrideReason);
                            $assigned = true;
                            break;
                        } catch (WaitlistAssignmentBlocked $exception) {
                            throw $exception;
                        } catch (RuntimeException $exception) {
                            $lastFailure = $exception;
                        }
                    }
                }

                if (! $assigned) {
                    throw new RuntimeException('No open section is currently available for this subject.', previous: $lastFailure);
                }
            }

            return $lockedWaitlist->fresh(['promotedClass', 'promotedBy', 'fifoOverriddenBy']);
        });
    }

    public function cancelWaitlist(EnrollmentClassWaitlist $waitlist): EnrollmentClassWaitlist
    {
        return $this->runQueueTransaction(function () use ($waitlist): EnrollmentClassWaitlist {
            $this->lockQueueScope((int) $waitlist->subject_id);

            $lockedWaitlist = EnrollmentClassWaitlist::query()->lockForUpdate()->findOrFail($waitlist->id);

            if ($lockedWaitlist->status === EnrollmentClassWaitlist::StatusCancelled) {
                return $lockedWaitlist;
            }

            if ($lockedWaitlist->status !== EnrollmentClassWaitlist::StatusWaiting) {
                throw new RuntimeException('Only waiting entries can be cancelled.');
            }

            // Cancelling never renumbers the queue: the entry keeps its
            // historical position so later arrivals cannot reuse it.
            $lockedWaitlist->forceFill(['status' => EnrollmentClassWaitlist::StatusCancelled])->save();

            return $lockedWaitlist->fresh();
        });
    }

    /**
     * FIFO overrides bypass an earlier eligible entry, so they require an
     * elevated permission and a recorded reason.
     */
    public function canOverrideFifo(User $actor): bool
    {
        return $actor->can('Update:StudentEnrollment')
            || $actor->hasRole('super_admin')
            || ($actor->role?->isAdministrative() ?? false);
    }

    /**
     * Guard assignment paths that also promote a waiting entry. The caller must
     * hold an open transaction until the assignment and promotion are saved.
     * Returns whether a waiting entry exists for this enrollment and subject.
     */
    public function assertWaitlistAssignmentAllowed(
        ?int $subjectId,
        ?int $studentEnrollmentId,
        ?User $actor = null,
        ?string $fifoOverrideReason = null,
        ?string $schoolYear = null,
        ?int $semester = null,
    ): bool {
        if ($subjectId === null || $subjectId <= 0 || $studentEnrollmentId === null || ! Schema::hasTable('enrollment_class_waitlists')) {
            return false;
        }

        if (DB::transactionLevel() === 0) {
            throw new RuntimeException('Waitlist assignment must be checked inside a transaction.');
        }

        $reason = $this->normalizeReason($fifoOverrideReason);
        if ($reason !== null && (! $actor instanceof User || ! $this->canOverrideFifo($actor))) {
            throw new RuntimeException('You are not authorized to override the waitlist FIFO order.');
        }

        if ($reason !== null && (mb_strlen($reason) < 5 || mb_strlen($reason) > 500)) {
            throw new RuntimeException('The FIFO override reason must be between 5 and 500 characters.');
        }

        $this->lockQueueScope($subjectId);

        if ($schoolYear === null || $semester === null) {
            $enrollment = StudentEnrollment::query()->findOrFail($studentEnrollmentId);
            $schoolYear ??= (string) $enrollment->school_year;
            $semester ??= (int) $enrollment->semester;
        }

        $entries = EnrollmentClassWaitlist::query()
            ->waiting()
            ->where('student_enrollment_id', $studentEnrollmentId)
            ->where('subject_id', $subjectId)
            ->where('school_year', GeneralSettingsService::normalizeSchoolYear($schoolYear))
            ->where('semester', $semester)
            ->orderBy('position')
            ->lockForUpdate()
            ->get();

        if ($entries->isEmpty()) {
            // Without an assignee queue row, there is nowhere to record an
            // override. Promote an eligible waiter before assigning this seat.
            $blockingEntry = $this->firstEligibleWaitingEntry($subjectId, $schoolYear, $semester);
            if ($blockingEntry instanceof EnrollmentClassWaitlist) {
                throw new WaitlistAssignmentBlocked(sprintf(
                    'Waitlist entry #%d is ahead of this student for %s. Promote an eligible waiting student first.',
                    $blockingEntry->position,
                    $blockingEntry->subject?->code ?? 'this subject',
                ));
            }

            return false;
        }

        foreach ($entries as $entry) {
            $blockingEntry = $this->firstEarlierEligibleEntry($entry);

            if (! $blockingEntry instanceof EnrollmentClassWaitlist) {
                continue;
            }

            if ($reason === null) {
                throw new WaitlistAssignmentBlocked(sprintf(
                    'Waitlist entry #%d for %s is ahead of this student for %s. Promote it first or provide an authorized FIFO override reason.',
                    $blockingEntry->position,
                    $blockingEntry->student?->full_name ?? 'another student',
                    $blockingEntry->subject?->code ?? 'this subject',
                ));
            }

            $entry->forceFill([
                'fifo_override_reason' => $reason,
                'fifo_overridden_by' => $actor->id,
                'fifo_overridden_at' => now(),
            ])->save();
        }

        return $entries->isNotEmpty();
    }

    /**
     * @param  list<int>  $subjectIds
     */
    public function lockAssignmentScopes(array $subjectIds): void
    {
        $subjectIds = array_unique($subjectIds);
        sort($subjectIds, SORT_NUMERIC);
        foreach ($subjectIds as $subjectId) {
            $this->lockQueueScope($subjectId);
        }
    }

    public function isUnchangedActiveSection(
        StudentEnrollment $enrollment,
        SubjectEnrollment $subjectEnrollment,
        int $classId,
    ): bool {
        if ($subjectEnrollment->subject_id === null) {
            return false;
        }

        $this->lockQueueScope((int) $subjectEnrollment->subject_id);
        $current = $enrollment->subjectsEnrolled()
            ->whereKey($subjectEnrollment->id)
            ->lockForUpdate()
            ->first();
        $enrollment->refresh();

        return $current instanceof SubjectEnrollment
            && (int) $current->subject_id === (int) $subjectEnrollment->subject_id
            && $this->retainsActiveSection(
                $enrollment,
                $current,
                $classId,
                (string) $enrollment->school_year,
                (int) $enrollment->semester,
            );
    }

    /**
     * Scope an enrollment edit's assignment checks to its destination term.
     * If the term changes, cancel obsolete waiting entries in the same
     * transaction, after acquiring subject locks in deterministic order.
     *
     * @param  list<array<string, mixed>>  $assignments
     * @return array<int, int> Retained class ID by subject ID.
     */
    public function prepareEnrollmentEditQueues(StudentEnrollment $enrollment, array $assignments, int $semester): array
    {
        if (! Schema::hasTable('enrollment_class_waitlists')) {
            return [];
        }

        if (DB::transactionLevel() === 0) {
            throw new RuntimeException('Enrollment queue edits must be prepared inside a transaction.');
        }

        $subjects = $enrollment->subjectsEnrolled()->whereNotNull('subject_id');
        // Match additions: lock subject scopes first, then the subject enrollments.
        // Include retained and unassigned subjects, even if there is no visible
        // queue entry yet. An in-flight add may hold their subject lock.
        $assigned = collect($assignments)
            ->filter(fn (array $assignment): bool => ! empty($assignment['class_id']))
            ->sortBy('class_id');
        $subjectIds = $assigned->pluck('subject_id')
            ->merge((clone $subjects)->pluck('subject_id'))
            ->map(intval(...))->unique()->sort()->values();

        foreach ($subjectIds as $subjectId) {
            $this->lockQueueScope($subjectId);
        }

        $lockedSubjects = $subjects->orderBy('id')->lockForUpdate()->get();
        if ($lockedSubjects->pluck('subject_id')->map(intval(...))->diff($subjectIds)->isNotEmpty()) {
            throw new RuntimeException('The enrollment subjects changed. Refresh and try again.');
        }

        $enrollment->refresh();
        $schoolYear = GeneralSettingsService::normalizeSchoolYear((string) $enrollment->school_year);
        $termChanges = (int) $enrollment->semester !== $semester;

        $retained = [];
        $currentBySubject = $lockedSubjects->keyBy('subject_id');
        foreach ($assigned as $assignment) {
            $subjectId = (int) $assignment['subject_id'];
            $classId = (int) $assignment['class_id'];
            $current = $currentBySubject->get($subjectId);
            if (! $termChanges
                && $current instanceof SubjectEnrollment
                && $this->retainsActiveSection($enrollment, $current, $classId, $schoolYear, $semester)) {
                $retained[$subjectId] = $classId;

                continue;
            }

            $this->assertWaitlistAssignmentAllowed(
                $subjectId,
                $enrollment->id,
                schoolYear: $schoolYear,
                semester: $semester,
            );
        }

        if ($termChanges) {
            EnrollmentClassWaitlist::query()
                ->waiting()
                ->where('student_enrollment_id', $enrollment->id)
                ->where('school_year', $schoolYear)
                ->where('semester', $enrollment->semester)
                ->update(['status' => EnrollmentClassWaitlist::StatusCancelled]);
        }

        return $retained;
    }

    /**
     * @return array{school_year: string, semester: int}
     */
    public function checkedBulkTerm(string $schoolYear, int $semester): array
    {
        $activeYear = GeneralSettingsService::normalizeSchoolYear($this->settingsService->getCurrentSchoolYearString());
        $activeSemester = $this->settingsService->getCurrentSemester();

        if (GeneralSettingsService::normalizeSchoolYear($schoolYear) !== $activeYear || $semester !== $activeSemester) {
            throw ValidationException::withMessages([
                'school_year' => 'The active enrollment term changed. Refresh the waitlist and try again.',
            ]);
        }

        return ['school_year' => $activeYear, 'semester' => $activeSemester];
    }

    /**
     * One-click bulk auto-assign across unassigned term subject enrollments.
     *
     * @param  list<int>|null  $subjectEnrollmentIds
     * @return array<string, mixed>
     */
    public function bulkAutoAssign(
        User $actor,
        ?array $subjectEnrollmentIds = null,
        bool $waitlistWhenFull = true,
        ?string $schoolYear = null,
        ?int $semester = null,
        ?string $search = null,
        ?int $courseId = null,
    ): array {
        $resolvedYear = GeneralSettingsService::normalizeSchoolYear(
            $schoolYear ?? $this->settingsService->getCurrentSchoolYearString()
        );
        $resolvedSemester = $semester ?? $this->settingsService->getCurrentSemester();

        $termClasses = Classes::query()
            ->forAcademicPeriod($resolvedYear, $resolvedSemester)
            ->withCount(['class_enrollments' => static fn ($q) => $q->activeSeat()])
            ->get();

        // Maintain in-memory seat counters so capacity is respected across the whole batch
        $seatCounts = $termClasses->mapWithKeys(fn (Classes $c): array => [$c->id => (int) ($c->class_enrollments_count ?? 0)])->all();

        $activePairs = ClassEnrollment::query()
            ->whereIn('class_id', $termClasses->pluck('id'))
            ->activeSeat()
            ->get(['student_id', 'class_id'])
            ->mapWithKeys(fn (ClassEnrollment $ce): array => [$ce->student_id.':'.$ce->class_id => true]);

        $query = $this->termSubjectEnrollmentsQuery($resolvedYear, $resolvedSemester)
            ->with(['student', 'subject', 'studentEnrollment']);
        $this->applyUnassignedFilter($query);

        if ($subjectEnrollmentIds !== null) {
            $query->whereIn('subject_enrollments.id', $subjectEnrollmentIds);
        } else {
            $this->applySubjectEnrollmentFilters($query, $search, $courseId);
        }

        $candidates = $query->orderBy('subject_enrollments.id')->get();
        $waiting = Schema::hasTable('enrollment_class_waitlists')
            ? EnrollmentClassWaitlist::query()->waiting()
                ->whereRaw("REPLACE(school_year, ' ', '') = ?", [str_replace(' ', '', $resolvedYear)])
                ->where('semester', $resolvedSemester)
                ->get(['subject_enrollment_id', 'subject_id', 'position'])
                ->keyBy('subject_enrollment_id')
            : collect();
        $candidates = $candidates->sortBy(static function (SubjectEnrollment $candidate) use ($waiting): array {
            $entry = $waiting->get($candidate->id);

            return [$entry === null ? 1 : 0, (int) $candidate->subject_id, (int) ($entry?->position ?? 0), $candidate->id];
        });

        $assignedCount = 0;
        $waitlistedCount = 0;
        $skippedCount = 0;
        $alreadyWaitingCount = 0;
        $databaseError = false;

        foreach ($candidates as $se) {
            if (($se->class_id !== null && $activePairs->has($se->student_id.':'.$se->class_id)) || ! $se->subject instanceof Subject) {
                continue;
            }

            $courseId = $se->studentEnrollment?->course_id ?? $se->student?->course_id;
            $matching = $this->compatibleClassesForEnrollment($termClasses, $se, $se->studentEnrollment, $se->subject, $courseId);

            if ($matching->isEmpty()) {
                $skippedCount++;

                continue;
            }

            $openCandidates = $matching
                ->filter(function (Classes $c) use ($seatCounts): bool {
                    $max = (int) ($c->maximum_slots ?? 0);

                    return $max <= 0 || ($seatCounts[$c->id] ?? 0) < $max;
                })
                ->sortBy(fn (Classes $c): int => $seatCounts[$c->id] ?? 0)
                ->values();

            $assigned = false;
            foreach ($openCandidates as $openCandidate) {
                try {
                    $this->assignClass($se, $openCandidate, $actor, false);
                    $seatCounts[$openCandidate->id] = ($seatCounts[$openCandidate->id] ?? 0) + 1;
                    $activePairs->put($se->student_id.':'.$openCandidate->id, true);
                    $assignedCount++;
                    $assigned = true;
                    break;
                } catch (QueryException $exception) {
                    report($exception);
                    $databaseError = true;

                    break 2;
                } catch (RuntimeException) {
                    continue;
                }
            }

            if ($assigned) {
                continue;
            }

            if ($waitlistWhenFull) {
                $preferred = $matching->first();

                try {
                    $entry = $this->addToWaitlist($se, $actor, $preferred?->id, 'Auto-waitlisted: all open sections reached capacity or conflicted.');
                    if ($entry->wasRecentlyCreated) {
                        $waitlistedCount++;
                    } else {
                        $alreadyWaitingCount++;
                    }
                } catch (QueryException $exception) {
                    report($exception);
                    $databaseError = true;

                    break;
                } catch (RuntimeException) {
                    // A concurrent assignment or status change made this
                    // subject enrollment ineligible between the batch read and
                    // the waitlist write.
                    $skippedCount++;
                }
            } else {
                $skippedCount++;
            }
        }

        return [
            'assigned_count' => $assignedCount,
            'waitlisted_count' => $waitlistedCount,
            'skipped_count' => $skippedCount,
            'already_waiting_count' => $alreadyWaitingCount,
            'database_error' => $databaseError,
        ];
    }

    private function retainsActiveSection(
        StudentEnrollment $enrollment,
        SubjectEnrollment $subject,
        int $classId,
        string $schoolYear,
        int $semester,
    ): bool {
        if ((int) $subject->class_id !== $classId
            || (int) $subject->student_id !== (int) $enrollment->student_id
            || (int) $subject->semester !== $semester
            || GeneralSettingsService::normalizeSchoolYear((string) $subject->school_year)
                !== GeneralSettingsService::normalizeSchoolYear($schoolYear)) {
            return false;
        }

        $class = Classes::query()->whereKey($classId)
            ->forAcademicPeriod($schoolYear, $semester)
            ->lockForUpdate()->first();
        if (! $class instanceof Classes
            || ! $subject->subject instanceof Subject
            || $this->matchingClassesForSubject(collect([$class]), $subject->subject, null)->isEmpty()) {
            return false;
        }

        return ClassEnrollment::query()->where('class_id', $classId)
            ->where('student_id', $enrollment->student_id)
            ->activeSeat()
            ->orderBy('id')
            ->lockForUpdate()->first() instanceof ClassEnrollment;
    }

    /**
     * @return Builder<SubjectEnrollment>
     */
    private function termSubjectEnrollmentsQuery(string $schoolYear, int $semester): Builder
    {
        return SubjectEnrollment::query()
            ->whereRaw("REPLACE(subject_enrollments.school_year, ' ', '') = ?", [str_replace(' ', '', $schoolYear)])
            ->where('subject_enrollments.semester', $semester)
            ->whereNotNull('subject_enrollments.enrollment_id')
            ->whereNotNull('subject_enrollments.subject_id')
            ->whereHas('studentEnrollment', static function (Builder $q): void {
                $q->whereNull('deleted_at')
                    ->where(function (Builder $outcomes): void {
                        $outcomes->whereNull('terminal_outcome')
                            ->orWhereNotIn('terminal_outcome', StudentDirectoryQuery::ABANDONED_TERMINAL_OUTCOMES);
                    });
            });
    }

    /**
     * @param  Builder<SubjectEnrollment>  $query
     */
    private function applyUnassignedFilter(Builder $query): void
    {
        $activeRoster = ClassEnrollment::query()
            ->selectRaw('1')
            ->whereColumn('class_enrollments.class_id', 'subject_enrollments.class_id')
            ->whereColumn('class_enrollments.student_id', 'subject_enrollments.student_id')
            ->activeSeat()
            ->whereHas('class', static function (Builder $class): void {
                $class->whereRaw("REPLACE(classes.school_year, ' ', '') = REPLACE(subject_enrollments.school_year, ' ', '')")
                    ->whereColumn('classes.semester', 'subject_enrollments.semester');
            });

        $query->where(function (Builder $unassigned) use ($activeRoster): void {
            $unassigned->whereNull('subject_enrollments.class_id')
                ->orWhereNotExists($activeRoster->toBase());
        });
    }

    /**
     * @param  Builder<SubjectEnrollment>  $query
     */
    private function applySubjectEnrollmentFilters(Builder $query, ?string $search, ?int $courseId): void
    {
        if (filled($search)) {
            $like = '%'.strtr(mb_strtolower(mb_trim((string) $search)), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function (Builder $sub) use ($like): void {
                $sub->whereHas('subject', static fn (Builder $s) => $s->whereRaw("LOWER(code) LIKE ? ESCAPE '!'", [$like])->orWhereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$like]))
                    ->orWhereHas('student', static fn (Builder $st) => $st->whereRaw("LOWER(first_name) LIKE ? ESCAPE '!'", [$like])->orWhereRaw("LOWER(last_name) LIKE ? ESCAPE '!'", [$like]));
            });
        }

        if ($courseId !== null) {
            $query->where(function (Builder $sub) use ($courseId): void {
                $sub->whereHas('studentEnrollment', static fn (Builder $en) => $en->where('course_id', $courseId))
                    ->orWhereHas('student', static fn (Builder $st) => $st->where('course_id', $courseId));
            });
        }
    }

    /**
     * @param  Builder<EnrollmentClassWaitlist>  $query
     */
    private function applyWaitlistFilters(Builder $query, ?string $search, ?int $courseId): void
    {
        if (filled($search)) {
            $like = '%'.strtr(mb_strtolower(mb_trim((string) $search)), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function (Builder $sub) use ($like): void {
                $sub->whereHas('subject', static fn (Builder $s) => $s->whereRaw("LOWER(code) LIKE ? ESCAPE '!'", [$like])->orWhereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$like]))
                    ->orWhereHas('student', static fn (Builder $st) => $st->whereRaw("LOWER(first_name) LIKE ? ESCAPE '!'", [$like])->orWhereRaw("LOWER(last_name) LIKE ? ESCAPE '!'", [$like]));
            });
        }

        if ($courseId !== null) {
            $query->where(function (Builder $sub) use ($courseId): void {
                $sub->whereHas('student', static fn (Builder $st) => $st->where('course_id', $courseId))
                    ->orWhereHas('enrollment', static fn (Builder $en) => $en->where('course_id', $courseId));
            });
        }
    }

    /**
     * @param  Collection<int, Classes>  $termClasses
     * @param  Builder<SubjectEnrollment>  $unassignedBase
     * @return array{0: int, 1: int}
     */
    private function countUnassignedBySeatAvailability(Collection $termClasses, Builder $unassignedBase): array
    {
        $groups = (clone $unassignedBase)
            ->leftJoin('student_enrollment as term_enrollment', 'term_enrollment.id', '=', 'subject_enrollments.enrollment_id')
            ->leftJoinSub(Student::query()->select(['id', 'course_id']), 'term_student', 'term_student.id', '=', 'subject_enrollments.student_id')
            ->selectRaw('subject_enrollments.subject_id as subject_id')
            ->selectRaw('subject_enrollments.school_id as subject_enrollment_school_id')
            ->selectRaw('term_enrollment.school_id as student_enrollment_school_id')
            ->selectRaw('COALESCE(term_enrollment.course_id, term_student.course_id) as effective_course_id')
            ->selectRaw('COUNT(*) as aggregate')
            ->groupBy('subject_enrollments.subject_id')
            ->groupBy('subject_enrollments.school_id')
            ->groupBy('term_enrollment.school_id')
            ->groupByRaw('COALESCE(term_enrollment.course_id, term_student.course_id)')
            ->toBase()
            ->get();

        if ($groups->isEmpty()) {
            return [0, 0];
        }

        $subjects = Subject::query()
            ->whereIn('id', $groups->pluck('subject_id')->map(static fn ($id): int => (int) $id)->unique()->all())
            ->get()
            ->keyBy('id');

        $autoAssignable = 0;
        $allFull = 0;

        foreach ($groups as $group) {
            $subject = $subjects->get((int) $group->subject_id);
            if (! $subject instanceof Subject) {
                continue;
            }

            $subjectEnrollmentSchoolId = $group->subject_enrollment_school_id !== null ? (int) $group->subject_enrollment_school_id : null;
            $studentEnrollmentSchoolId = $group->student_enrollment_school_id !== null ? (int) $group->student_enrollment_school_id : null;
            $effectiveCourseId = $group->effective_course_id !== null ? (int) $group->effective_course_id : null;
            $schoolClasses = $termClasses->filter(
                fn (Classes $c): bool => $this->schoolsMatchIds(
                    $c->school_id !== null ? (int) $c->school_id : null,
                    $subjectEnrollmentSchoolId,
                    $studentEnrollmentSchoolId,
                    $subject->school_id !== null ? (int) $subject->school_id : null,
                )
            )->values();
            $matchingClasses = $this->matchingClassesForSubject($schoolClasses, $subject, $effectiveCourseId);
            $count = (int) $group->aggregate;

            if ($matchingClasses->contains(fn (Classes $c): bool => $this->hasAvailableSlot($c))) {
                $autoAssignable += $count;
            } elseif ($matchingClasses->isNotEmpty()) {
                $allFull += $count;
            }
        }

        return [$autoAssignable, $allFull];
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return LengthAwarePaginator<int, TModel>
     */
    private function paginateQueue(Builder $query, int $perPage, string $pageName, int $page): LengthAwarePaginator
    {
        // A successful row action can remove the final row on the redirect's page.
        $total = (clone $query)->toBase()->getCountForPagination();
        $lastPage = max(1, (int) ceil($total / $perPage));

        return $query->paginate($perPage, ['*'], $pageName, min($page, $lastPage), $total);
    }

    /**
     * @param  LengthAwarePaginator<int, mixed>  $paginator
     * @return array{current_page: int, last_page: int, per_page: int, total: int, from: int|null, to: int|null}
     */
    private function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }

    /**
     * Waitlist scope is one subject in one school year and semester.
     *
     * Locking the subject row serializes adds, cancels and promotions for that
     * scope on databases with row-level locks. SQLite serializes writers and
     * the caller's retry loop absorbs its lock errors.
     */
    private function lockQueueScope(int $subjectId): void
    {
        Subject::withoutSchoolScope()
            ->whereKey($subjectId)
            ->lockForUpdate()
            ->first();
    }

    private function assertSubjectEnrollmentCanWait(SubjectEnrollment $subjectEnrollment): StudentEnrollment
    {
        $studentEnrollment = $this->assertActiveSubjectEnrollment(
            $subjectEnrollment,
            'Only subject enrollments linked to an enrollment and subject can join a waitlist.',
        );

        if ($this->hasActiveClassEnrollment($subjectEnrollment)) {
            throw new RuntimeException('The student already has an active class section for this subject.');
        }

        return $studentEnrollment;
    }

    private function assertActiveSubjectEnrollment(
        SubjectEnrollment $subjectEnrollment,
        string $missingLinkMessage = 'Only subject enrollments linked to an enrollment and subject can be assigned to a class.',
    ): StudentEnrollment {
        if ($subjectEnrollment->enrollment_id === null || $subjectEnrollment->subject_id === null) {
            throw new RuntimeException($missingLinkMessage);
        }

        $studentEnrollment = $subjectEnrollment->studentEnrollment()->withTrashed()->first();

        if (! $studentEnrollment instanceof StudentEnrollment || $studentEnrollment->trashed()) {
            throw new RuntimeException('The student enrollment linked to this subject is no longer active.');
        }

        if ($studentEnrollment->terminal_outcome !== null
            && in_array($studentEnrollment->terminal_outcome, StudentDirectoryQuery::ABANDONED_TERMINAL_OUTCOMES, true)) {
            throw new RuntimeException('The student enrollment linked to this subject is no longer active.');
        }

        if ($subjectEnrollment->student_id !== null
            && $studentEnrollment->student_id !== null
            && (int) $subjectEnrollment->student_id !== (int) $studentEnrollment->student_id) {
            throw new RuntimeException('The student enrollment linked to this subject is no longer active.');
        }

        if ($studentEnrollment->school_year !== null
            && $studentEnrollment->semester !== null
            && ! $this->academicPeriodsMatch(
                (string) $studentEnrollment->school_year,
                (int) $studentEnrollment->semester,
                (string) $subjectEnrollment->school_year,
                (int) $subjectEnrollment->semester,
            )) {
            throw new RuntimeException('The subject enrollment term no longer matches the student enrollment term.');
        }

        return $studentEnrollment;
    }

    private function assertClassCompatible(
        ?Classes $class,
        SubjectEnrollment $subjectEnrollment,
        StudentEnrollment $studentEnrollment,
    ): void {
        if (! $class instanceof Classes || $class->trashed()) {
            throw new RuntimeException(self::INCOMPATIBLE_CLASS_MESSAGE);
        }

        $subject = $subjectEnrollment->subject;
        $courseId = $studentEnrollment->course_id ?? $subjectEnrollment->student?->course_id;

        if (! $subject instanceof Subject
            || ! $this->academicPeriodsMatch(
                (string) $class->school_year,
                (int) $class->semester,
                (string) $subjectEnrollment->school_year,
                (int) $subjectEnrollment->semester,
            )
            || ! $this->schoolsMatch($class, $subjectEnrollment, $studentEnrollment, $subject)
            || $this->matchingClassesForSubject(collect([$class]), $subject, $courseId)->isEmpty()) {
            throw new RuntimeException(self::INCOMPATIBLE_CLASS_MESSAGE);
        }
    }

    /**
     * @param  Collection<int, Classes>  $termClasses
     * @return Collection<int, Classes>
     */
    private function compatibleClassesForEnrollment(
        Collection $termClasses,
        ?SubjectEnrollment $subjectEnrollment,
        ?StudentEnrollment $studentEnrollment,
        Subject $subject,
        ?int $courseId,
    ): Collection {
        if (! $subjectEnrollment instanceof SubjectEnrollment || ! $studentEnrollment instanceof StudentEnrollment || $studentEnrollment->trashed()) {
            return collect();
        }

        $compatible = $termClasses->filter(
            fn (Classes $class): bool => ! $class->trashed()
                && $this->academicPeriodsMatch(
                    (string) $class->school_year,
                    (int) $class->semester,
                    (string) $subjectEnrollment->school_year,
                    (int) $subjectEnrollment->semester,
                )
                && $this->schoolsMatch($class, $subjectEnrollment, $studentEnrollment, $subject)
        )->values();

        return $this->matchingClassesForSubject($compatible, $subject, $courseId);
    }

    private function schoolsMatch(
        Classes $class,
        SubjectEnrollment $subjectEnrollment,
        StudentEnrollment $studentEnrollment,
        Subject $subject,
    ): bool {
        return $this->schoolsMatchIds(
            $class->school_id !== null ? (int) $class->school_id : null,
            $subjectEnrollment->school_id !== null ? (int) $subjectEnrollment->school_id : null,
            $studentEnrollment->school_id !== null ? (int) $studentEnrollment->school_id : null,
            $subject->school_id !== null ? (int) $subject->school_id : null,
        );
    }

    private function schoolsMatchIds(
        ?int $classSchoolId,
        ?int $subjectEnrollmentSchoolId,
        ?int $studentEnrollmentSchoolId,
        ?int $subjectSchoolId,
    ): bool {
        if ($subjectEnrollmentSchoolId !== null
            && $studentEnrollmentSchoolId !== null
            && $subjectEnrollmentSchoolId !== $studentEnrollmentSchoolId) {
            return false;
        }

        $expectedSchoolId = $subjectEnrollmentSchoolId ?? $studentEnrollmentSchoolId;

        if ($expectedSchoolId !== null && $subjectSchoolId !== null && $subjectSchoolId !== $expectedSchoolId) {
            return false;
        }

        $expectedSchoolId ??= $subjectSchoolId;

        return $classSchoolId === $expectedSchoolId;
    }

    private function academicPeriodsMatch(string $schoolYearA, int $semesterA, string $schoolYearB, int $semesterB): bool
    {
        $normalizedA = mb_trim(GeneralSettingsService::normalizeSchoolYear($schoolYearA));
        $normalizedB = mb_trim(GeneralSettingsService::normalizeSchoolYear($schoolYearB));

        return $normalizedA !== ''
            && $normalizedB !== ''
            && $semesterA > 0
            && $semesterB > 0
            && $normalizedA === $normalizedB
            && $semesterA === $semesterB;
    }

    private function hasActiveClassEnrollment(SubjectEnrollment $subjectEnrollment): bool
    {
        $schoolYear = GeneralSettingsService::normalizeSchoolYear((string) $subjectEnrollment->school_year);
        $compactSchoolYear = str_replace(' ', '', $schoolYear);
        $rosterClasses = Classes::query()
            ->whereRaw("REPLACE(school_year, ' ', '') = ?", [$compactSchoolYear])
            ->where('semester', $subjectEnrollment->semester)
            ->whereHas('class_enrollments', fn (Builder $query) => $query
                ->where('student_id', $subjectEnrollment->student_id)
                ->activeSeat())
            ->get();

        if ($subjectEnrollment->class_id !== null && $rosterClasses->contains('id', $subjectEnrollment->class_id)) {
            return true;
        }

        return $subjectEnrollment->subject instanceof Subject
            && $this->matchingClassesForSubject($rosterClasses, $subjectEnrollment->subject, null)->isNotEmpty();
    }

    /**
     * Waiting entries ahead of the given entry that are still able to take a
     * seat. Cancelled, promoted, abandoned, deleted and already-assigned
     * entries do not block FIFO promotion.
     */
    private function firstEarlierEligibleEntry(EnrollmentClassWaitlist $entry): ?EnrollmentClassWaitlist
    {
        return $this->firstEligibleWaitingEntry($entry->subject_id, $entry->school_year, $entry->semester, $entry);
    }

    private function firstEligibleWaitingEntry(
        int $subjectId,
        string $schoolYear,
        int $semester,
        ?EnrollmentClassWaitlist $before = null,
    ): ?EnrollmentClassWaitlist {
        return EnrollmentClassWaitlist::query()
            ->waiting()
            ->where('subject_id', $subjectId)
            ->where('school_year', GeneralSettingsService::normalizeSchoolYear($schoolYear))
            ->where('semester', $semester)
            ->when($before !== null, fn (Builder $query) => $query->where(function (Builder $cutoff) use ($before): void {
                $cutoff->where('position', '<', $before->position)
                    ->orWhere(function (Builder $tie) use ($before): void {
                        $tie->where('position', $before->position)
                            ->where('id', '<', $before->id);
                    });
            }))
            ->whereHas('subjectEnrollment', function (Builder $query): void {
                $query->whereNotNull('enrollment_id')
                    ->whereNotNull('subject_id')
                    ->whereHas('studentEnrollment', function (Builder $enrollment): void {
                        $enrollment->whereNull('deleted_at')
                            ->where(function (Builder $outcomes): void {
                                $outcomes->whereNull('terminal_outcome')
                                    ->orWhereNotIn('terminal_outcome', StudentDirectoryQuery::ABANDONED_TERMINAL_OUTCOMES);
                            });
                    });
            })
            ->with('subjectEnrollment.subject')
            ->orderBy('position')
            ->orderBy('id')
            ->lazy()
            ->first(fn (EnrollmentClassWaitlist $candidate): bool => $candidate->subjectEnrollment instanceof SubjectEnrollment
                && $this->entryMatchesEnrollment($candidate, $candidate->subjectEnrollment)
                && ! $this->hasActiveClassEnrollment($candidate->subjectEnrollment));
    }

    private function entryMatchesEnrollment(EnrollmentClassWaitlist $entry, SubjectEnrollment $subjectEnrollment): bool
    {
        if ($entry->school_id !== null
            && $subjectEnrollment->school_id !== null
            && (int) $entry->school_id !== (int) $subjectEnrollment->school_id) {
            return false;
        }

        return (int) $entry->subject_id === (int) $subjectEnrollment->subject_id
            && (int) $entry->student_enrollment_id === (int) $subjectEnrollment->enrollment_id
            && $this->academicPeriodsMatch(
                (string) $entry->school_year,
                (int) $entry->semester,
                (string) $subjectEnrollment->school_year,
                (int) $subjectEnrollment->semester,
            );
    }

    private function normalizeReason(?string $reason): ?string
    {
        $cleanReason = $reason !== null ? mb_trim($reason) : '';

        return $cleanReason !== '' ? $cleanReason : null;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function runQueueTransaction(Closure $callback): mixed
    {
        // A nested concurrency failure can invalidate the caller's transaction.
        // Let its owner roll back before any retry of the whole operation.
        if (DB::transactionLevel() > 0) {
            return DB::transaction($callback);
        }

        $attempt = 0;

        while (true) {
            try {
                return DB::transaction($callback, attempts: 3);
            } catch (PDOException $exception) {
                if (! $this->isRetryableQueueWriteFailure($exception)) {
                    throw $exception;
                }

                $attempt++;

                if ($attempt >= self::MaxQueueWriteAttempts) {
                    throw $exception;
                }

                // Another request inserted the same active entry, took the
                // computed position, or held the SQLite write lock between
                // our read and write. Retry the whole transaction so it reads
                // the committed queue again.
                usleep(random_int(5_000, 25_000) * $attempt);
            }
        }
    }

    /**
     * SQLite returns "database is locked" when two connections try to upgrade
     * a read transaction to a write transaction at the same time. Retrying the
     * whole transaction is the supported way to resolve that lock upgrade.
     */
    private function isRetryableQueueWriteFailure(PDOException $exception): bool
    {
        return $this->classEnrollmentService->isRetryableLockFailure($exception);
    }

    /**
     * @param  Collection<int, Classes>  $termClasses
     * @return Collection<int, Classes>
     */
    private function matchingClassesForSubject(Collection $termClasses, Subject $subject, ?int $courseId): Collection
    {
        $needle = mb_strtolower(mb_trim((string) $subject->code));

        return $termClasses->filter(function (Classes $class) use ($subject, $needle, $courseId): bool {
            $courseCodes = array_values(array_filter(
                array_map(static fn (mixed $code): string => mb_trim((string) $code), (array) ($class->course_codes ?? [])),
                static fn (string $code): bool => $code !== '',
            ));
            if ($courseId !== null && $courseCodes !== [] && ! in_array((string) $courseId, $courseCodes, true)) {
                return false;
            }

            $explicitSubjectIds = array_values(array_unique(array_filter(
                array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, (array) ($class->subject_ids ?? [])),
                static fn (int $id): bool => $id > 0,
            )));
            if ($explicitSubjectIds !== []) {
                return in_array((int) $subject->id, $explicitSubjectIds, true);
            }

            if ($class->subject_id !== null && (int) $class->subject_id === (int) $subject->id) {
                return true;
            }

            if ($needle === '') {
                return false;
            }

            $codes = array_values(array_filter(
                array_map(
                    static fn (string $c): string => mb_strtolower(mb_trim($c)),
                    explode(',', (string) $class->subject_code),
                ),
                static fn (string $c): bool => $c !== '',
            ));

            return in_array($needle, $codes, true);
        })->values();
    }

    private function hasAvailableSlot(Classes $class): bool
    {
        $max = (int) ($class->maximum_slots ?? 0);

        return $max <= 0 || (int) ($class->class_enrollments_count ?? 0) < $max;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeClassOption(Classes $class): array
    {
        $enrolled = (int) ($class->class_enrollments_count ?? 0);
        $max = (int) ($class->maximum_slots ?? 0);

        return [
            'id' => $class->id,
            'section' => $class->section,
            'subject_code' => $class->subject_code,
            'faculty' => $class->Faculty?->full_name ?? 'TBA',
            'enrolled_count' => $enrolled,
            'max_slots' => $max,
            'available_slots' => $max > 0 ? max(0, $max - $enrolled) : null,
            'is_full' => $max > 0 && $enrolled >= $max,
        ];
    }
}
