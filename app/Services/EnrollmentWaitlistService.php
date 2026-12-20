<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\EnrollmentClassWaitlist;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class EnrollmentWaitlistService
{
    public const int DEFAULT_PER_PAGE = 25;

    public const int MAX_PER_PAGE = 100;

    public function __construct(
        private GeneralSettingsService $settingsService,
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
            ->where('school_year', $resolvedYear)
            ->where('semester', $resolvedSemester)
            ->withCount(['class_enrollments' => static fn ($q) => $q->where('status', true)])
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
                ->where('school_year', $resolvedYear)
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
                $matchingClasses = $this->matchingClassesForSubject($termClasses, $se->subject, $courseIdForMatch);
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
                ->where('school_year', $resolvedYear)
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
                ->with(['student.Course', 'subject', 'preferredClass', 'promotedClass', 'addedBy:id,name', 'promotedBy:id,name'])
                ->orderByRaw("CASE WHEN status = 'waiting' THEN 0 ELSE 1 END")
                ->orderBy('subject_id')
                ->orderBy('position')
                ->orderBy('id');
            $waitlistPaginator = $this->paginateQueue($waitlistQuery, $perPage, 'waitlist_page', $waitlistPage);

            $waitlists = $waitlistPaginator->getCollection()
                ->map(function (EnrollmentClassWaitlist $w) use ($termClasses): array {
                    $openForSubject = $w->subject instanceof Subject
                        ? $this->matchingClassesForSubject($termClasses, $w->subject, $w->student?->course_id)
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
        $existing = EnrollmentClassWaitlist::query()
            ->waiting()
            ->where('subject_enrollment_id', $subjectEnrollment->id)
            ->first();

        if ($existing instanceof EnrollmentClassWaitlist) {
            return $existing;
        }

        $nextPosition = ((int) EnrollmentClassWaitlist::query()
            ->waiting()
            ->where('subject_id', $subjectEnrollment->subject_id)
            ->where('school_year', $subjectEnrollment->school_year)
            ->where('semester', $subjectEnrollment->semester)
            ->max('position')) + 1;

        return EnrollmentClassWaitlist::query()->create([
            'student_enrollment_id' => $subjectEnrollment->enrollment_id,
            'student_id' => $subjectEnrollment->student_id,
            'subject_enrollment_id' => $subjectEnrollment->id,
            'subject_id' => $subjectEnrollment->subject_id,
            'preferred_class_id' => $preferredClassId,
            'school_year' => $subjectEnrollment->school_year,
            'semester' => $subjectEnrollment->semester,
            'position' => $nextPosition,
            'status' => EnrollmentClassWaitlist::StatusWaiting,
            'notes' => $notes !== null && mb_trim($notes) !== '' ? mb_trim($notes) : null,
            'added_by' => $actor->id,
        ]);
    }

    public function assignClass(
        SubjectEnrollment $subjectEnrollment,
        Classes $class,
        User $actor,
        bool $forceOverload = false,
        bool $overrideScheduleConflicts = false,
    ): void {
        DB::transaction(function () use ($subjectEnrollment, $class, $actor, $forceOverload, $overrideScheduleConflicts): void {
            /** @var Classes $lockedClass */
            $lockedClass = Classes::query()
                ->with('schedules')
                ->whereKey($class->id)
                ->lockForUpdate()
                ->firstOrFail();

            $enrolledCount = ClassEnrollment::query()
                ->where('class_id', $lockedClass->id)
                ->where('student_id', '!=', $subjectEnrollment->student_id)
                ->where('status', true)
                ->count();
            if (! $forceOverload && $lockedClass->maximum_slots > 0 && $enrolledCount >= $lockedClass->maximum_slots) {
                throw new RuntimeException(sprintf('Section %s (%s) is at full capacity (%d/%d).', $lockedClass->section, $lockedClass->subject_code, $enrolledCount, $lockedClass->maximum_slots));
            }

            if (! $overrideScheduleConflicts) {
                $existingClasses = ClassEnrollment::query()
                    ->where('student_id', $subjectEnrollment->student_id)
                    ->where('status', true)
                    ->where('class_id', '!=', $lockedClass->id)
                    ->whereHas('class', static function ($q) use ($subjectEnrollment): void {
                        $q->where('school_year', $subjectEnrollment->school_year)
                            ->where('semester', $subjectEnrollment->semester);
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

            $classEnrollment = ClassEnrollment::query()->withTrashed()->firstOrNew([
                'student_id' => $subjectEnrollment->student_id,
                'class_id' => $lockedClass->id,
            ]);
            if ($classEnrollment->trashed()) {
                $classEnrollment->restore();
            }
            $classEnrollment->status = true;
            $classEnrollment->enrollment_status = ClassEnrollment::STATUS_ENROLLED;
            $classEnrollment->save();

            // Update SubjectEnrollment cleanly without triggering duplicate deletion
            $subjectEnrollment->forceFill([
                'class_id' => $lockedClass->id,
                'section' => (string) $lockedClass->section,
            ])->saveQuietly();

            if (Schema::hasTable('enrollment_class_waitlists')) {
                EnrollmentClassWaitlist::query()
                    ->waiting()
                    ->where('subject_enrollment_id', $subjectEnrollment->id)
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
    ): EnrollmentClassWaitlist {
        return DB::transaction(function () use ($waitlist, $actor, $targetClassId, $forceOverload): EnrollmentClassWaitlist {
            $lockedWaitlist = EnrollmentClassWaitlist::query()->lockForUpdate()->findOrFail($waitlist->id);
            if ($lockedWaitlist->status !== EnrollmentClassWaitlist::StatusWaiting) {
                throw new RuntimeException('Only waiting entries can be promoted.');
            }

            $subjectEnrollment = SubjectEnrollment::query()->findOrFail($lockedWaitlist->subject_enrollment_id);
            $classId = $targetClassId ?? $lockedWaitlist->preferred_class_id;

            if ($classId !== null) {
                $class = Classes::query()->findOrFail($classId);
            } else {
                $subject = Subject::query()->findOrFail($lockedWaitlist->subject_id);
                $termClasses = Classes::query()
                    ->where('school_year', $lockedWaitlist->school_year)
                    ->where('semester', $lockedWaitlist->semester)
                    ->withCount(['class_enrollments' => static fn ($q) => $q->where('status', true)])
                    ->get();

                $class = $this->matchingClassesForSubject($termClasses, $subject, $lockedWaitlist->student?->course_id)
                    ->filter(fn (Classes $c): bool => $forceOverload || $this->hasAvailableSlot($c))
                    ->sortBy('class_enrollments_count')
                    ->first();

                if (! $class instanceof Classes) {
                    throw new RuntimeException('No open section is currently available for this subject.');
                }
            }

            $this->assignClass($subjectEnrollment, $class, $actor, $forceOverload);

            return $lockedWaitlist->fresh(['promotedClass', 'promotedBy']);
        });
    }

    public function cancelWaitlist(EnrollmentClassWaitlist $waitlist): EnrollmentClassWaitlist
    {
        $waitlist->forceFill(['status' => EnrollmentClassWaitlist::StatusCancelled])->save();

        return $waitlist->fresh();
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
            ->where('school_year', $resolvedYear)
            ->where('semester', $resolvedSemester)
            ->withCount(['class_enrollments' => static fn ($q) => $q->where('status', true)])
            ->get();

        // Maintain in-memory seat counters so capacity is respected across the whole batch
        $seatCounts = $termClasses->mapWithKeys(fn (Classes $c): array => [$c->id => (int) ($c->class_enrollments_count ?? 0)])->all();

        $activePairs = ClassEnrollment::query()
            ->whereIn('class_id', $termClasses->pluck('id'))
            ->where('status', true)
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

        $assignedCount = 0;
        $waitlistedCount = 0;
        $skippedCount = 0;

        foreach ($candidates as $se) {
            if (($se->class_id !== null && $activePairs->has($se->student_id.':'.$se->class_id)) || ! $se->subject instanceof Subject) {
                continue;
            }

            $courseId = $se->studentEnrollment?->course_id ?? $se->student?->course_id;
            $matching = $this->matchingClassesForSubject($termClasses, $se->subject, $courseId);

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
                } catch (RuntimeException) {
                    continue;
                }
            }

            if ($assigned) {
                continue;
            }

            if ($waitlistWhenFull) {
                $preferred = $matching->first();
                $this->addToWaitlist($se, $actor, $preferred?->id, 'Auto-waitlisted: all open sections reached capacity or conflicted.');
                $waitlistedCount++;
            } else {
                $skippedCount++;
            }
        }

        return [
            'assigned_count' => $assignedCount,
            'waitlisted_count' => $waitlistedCount,
            'skipped_count' => $skippedCount,
        ];
    }

    /**
     * @return Builder<SubjectEnrollment>
     */
    private function termSubjectEnrollmentsQuery(string $schoolYear, int $semester): Builder
    {
        return SubjectEnrollment::query()
            ->where('subject_enrollments.school_year', $schoolYear)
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
        $query->where(function (Builder $unassigned): void {
            $unassigned->whereNull('subject_enrollments.class_id')
                ->orWhereNotExists(function ($sub): void {
                    $sub->selectRaw('1')
                        ->from('class_enrollments as active_ce')
                        ->join('classes as active_class', 'active_class.id', '=', 'active_ce.class_id')
                        ->whereColumn('active_class.school_year', 'subject_enrollments.school_year')
                        ->whereColumn('active_class.semester', 'subject_enrollments.semester')
                        ->whereNull('active_class.deleted_at')
                        ->whereColumn('active_ce.class_id', 'subject_enrollments.class_id')
                        ->whereColumn('active_ce.student_id', 'subject_enrollments.student_id')
                        ->where('active_ce.status', true)
                        ->whereNull('active_ce.deleted_at');
                });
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
            ->selectRaw('COALESCE(term_enrollment.course_id, term_student.course_id) as effective_course_id')
            ->selectRaw('COUNT(*) as aggregate')
            ->groupBy('subject_enrollments.subject_id')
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

            $effectiveCourseId = $group->effective_course_id !== null ? (int) $group->effective_course_id : null;
            $matchingClasses = $this->matchingClassesForSubject($termClasses, $subject, $effectiveCourseId);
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
     * @param  Collection<int, Classes>  $termClasses
     * @return Collection<int, Classes>
     */
    private function matchingClassesForSubject(Collection $termClasses, Subject $subject, ?int $courseId): Collection
    {
        $needle = mb_strtolower(mb_trim((string) $subject->code));

        return $termClasses->filter(function (Classes $class) use ($subject, $needle, $courseId): bool {
            if ($courseId !== null && ! empty($class->course_codes)) {
                $courseStrings = array_map(strval(...), (array) $class->course_codes);
                if (! in_array((string) $courseId, $courseStrings, true)) {
                    return false;
                }
            }

            $ids = array_map(intval(...), (array) ($class->subject_ids ?? []));
            if (in_array((int) $subject->id, $ids, true)) {
                return true;
            }

            $codes = array_map(
                fn (string $c): string => mb_strtolower(mb_trim($c)),
                explode(',', (string) $class->subject_code),
            );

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
