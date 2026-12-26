<?php

declare(strict_types=1);

namespace App\Enrollment;

use App\Data\Enrollment\ActionResult;
use App\Data\Enrollment\EnrollmentContext;
use App\Models\AdditionalFee;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Services\ClassEnrollmentService;
use App\Support\ScheduleDelivery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use InvalidArgumentException;

final readonly class EnrollmentAssignmentService
{
    public function __construct(private ClassEnrollmentService $classes, private EnrollmentFeeCalculator $fees, private EnrollmentCurriculumSelection $curriculum) {}

    /** @param array<string, mixed> $configuration */
    public function assignSubjects(EnrollmentContext $context, array $configuration): ActionResult
    {
        $enrollment = $context->enrollment;
        if (! $enrollment instanceof StudentEnrollment) {
            return ActionResult::failure('Subject assignment requires a persisted enrollment.');
        }

        $payload = $this->runtimePayload($configuration);
        $source = (string) ($configuration['source'] ?? (isset($payload['subjects']) ? 'runtime_payload' : 'curriculum'));
        if (! in_array($source, ['curriculum', 'runtime_payload'], true)) {
            return ActionResult::failure("Subject source [{$source}] is not supported.");
        }

        $mode = $configuration['curriculum_selection'] ?? 'current_year';
        if (! in_array($mode, ['current_year', 'eligible_back_subjects'], true)) {
            return ActionResult::failure('Unsupported curriculum selection mode.');
        }
        try {
            $subjects = $source === 'runtime_payload'
                ? $this->payloadSubjects($payload)
                : ($mode === 'eligible_back_subjects'
                    ? $this->curriculum->eligibleBackSubjects($enrollment)->map(fn (Subject $subject): array => ['subject' => $subject])
                    : $this->curriculumSubjects($enrollment));
        } catch (InvalidArgumentException $exception) {
            return ActionResult::failure($exception->getMessage());
        }
        if ($subjects->isEmpty()) {
            if ($source === 'runtime_payload' && $context->channel === 'public') {
                return ActionResult::success([
                    'subject_enrollment_ids' => [],
                    'source' => $source,
                    'skipped' => true,
                ]);
            }

            return ActionResult::failure($source === 'runtime_payload'
                ? 'The enrollment submission does not contain any subjects.'
                : 'No curriculum subjects match this enrollment.');
        }
        if ($source === 'runtime_payload' && $subjects->count() !== collect($payload['subjects'] ?? [])->count()) {
            return ActionResult::failure('One or more submitted subjects do not exist.');
        }

        $enrollment->loadMissing('course');
        $course = $enrollment->course()->first();
        if (! $course instanceof Course) {
            return ActionResult::failure('Subject assignment requires a valid enrollment program.');
        }
        $rawBillingConfiguration = data_get($context->pinnedPolicyConfiguration, 'billing.configuration', []);
        $billingConfiguration = is_array($rawBillingConfiguration)
            ? array_filter($rawBillingConfiguration, static fn (mixed $value): bool => $value !== null)
            : [];
        $lectureRate = (float) ($billingConfiguration['course_lecture_rate_per_unit'] ?? $course->lec_per_unit ?? 0);
        $laboratoryRate = (float) ($billingConfiguration['course_laboratory_rate_per_unit'] ?? $course->lab_per_unit ?? 0);
        $allowCrossProgram = (bool) ($configuration['allow_cross_program_subjects'] ?? false);
        $stripAssessedFeeOverrides = in_array($context->channel, ['public', 'continuing'], true);
        $created = [];
        foreach ($subjects as $item) {
            $subject = $item['subject'];
            if (! $allowCrossProgram && $enrollment->course_id !== null && (int) $subject->course_id !== (int) $enrollment->course_id) {
                return ActionResult::failure("Subject [{$subject->code}] does not belong to the enrollment program.");
            }

            $assessedOverrides = $stripAssessedFeeOverrides
                ? Arr::except($item, ['lecture_fee', 'laboratory_fee'])
                : $item;

            $fees = $this->fees->subject($subject->toArray(), [
                ...$billingConfiguration,
                'course_lecture_rate_per_unit' => $lectureRate,
                'course_laboratory_rate_per_unit' => $laboratoryRate,
            ], (bool) ($item['is_modular'] ?? false), $assessedOverrides);

            $record = $enrollment->subjectsEnrolled()->firstOrCreate(
                ['subject_id' => $subject->id],
                [
                    'student_id' => $enrollment->student_id,
                    'school_id' => $enrollment->school_id,
                    'academic_year' => $enrollment->academic_year,
                    'school_year' => $enrollment->school_year,
                    'semester' => $enrollment->semester,
                    'is_modular' => (bool) ($item['is_modular'] ?? false),
                    'exclude_from_tuition' => (bool) ($item['exclude_from_tuition'] ?? false),
                    'lecture_fee' => $fees['lecture_fee'],
                    'laboratory_fee' => $fees['laboratory_fee'],
                    'enrolled_lecture_units' => array_key_exists('enrolled_lecture_units', $item) && $item['enrolled_lecture_units'] !== null
                        ? max(0, (int) $item['enrolled_lecture_units'])
                        : (int) $subject->lecture,
                    'enrolled_laboratory_units' => array_key_exists('enrolled_laboratory_units', $item) && $item['enrolled_laboratory_units'] !== null
                        ? max(0, (int) $item['enrolled_laboratory_units'])
                        : (int) $subject->laboratory,
                ],
            );
            $created[] = $record->id;
        }

        return ActionResult::success(['subject_enrollment_ids' => $created, 'source' => $source]);
    }

    /** @param array<string, mixed> $configuration */
    public function assignClasses(EnrollmentContext $context, array $configuration): ActionResult
    {
        $enrollment = $context->enrollment;
        if (! $enrollment instanceof StudentEnrollment) {
            return ActionResult::failure('Class assignment requires a persisted enrollment.');
        }

        $payload = $this->runtimePayload($configuration);
        $mode = (string) ($configuration['mode'] ?? (isset($payload['assignments']) ? 'runtime_payload' : 'first_available'));
        if (! in_array($mode, ['first_available', 'runtime_payload'], true)) {
            return ActionResult::failure("Class selection mode [{$mode}] is not supported.");
        }
        $assignments = collect($payload['assignments'] ?? [])
            ->filter(fn (mixed $item): bool => is_array($item))
            ->keyBy(fn (array $item): int => (int) ($item['subject_id'] ?? 0));
        if ($mode === 'runtime_payload' && $assignments->isEmpty()) {
            if (($configuration['optional'] ?? false) === true) {
                return ActionResult::success(['assignments' => [], 'mode' => $mode, 'skipped' => true]);
            }

            return ActionResult::failure('The enrollment submission does not contain class assignments.');
        }

        $forceOverload = (bool) ($payload['force_overload'] ?? $configuration['force_overload'] ?? ($context->facts['force_overload'] ?? false));
        if ($forceOverload && ! $this->classes->canOverrideCapacity($context->actor)) {
            return ActionResult::failure('You are not authorized to override class seat capacity.');
        }

        return $this->classes->runRetryableTransaction(function () use ($context, $enrollment, $configuration, $mode, $assignments, $forceOverload): ActionResult {
            $subjectEnrollments = $enrollment->subjectsEnrolled()->with('subject')->orderBy('id')->get();
            if ($subjectEnrollments->isEmpty()) {
                return ActionResult::failure('Subjects must be assigned before classes can be assigned.');
            }

            $preferLeastFilled = (bool) ($configuration['prefer_least_filled'] ?? false);

            // Pre-lock all candidate classes across every subject in globally ascending ID order
            // before locking the student row, preventing AB-BA deadlocks across concurrent writers.
            $allCandidateClassIds = [];
            foreach ($subjectEnrollments as $subjectEnrollment) {
                if ($subjectEnrollment->class_id !== null) {
                    $allCandidateClassIds[] = (int) $subjectEnrollment->class_id;
                }

                $requestedClassId = data_get($assignments->get((int) $subjectEnrollment->subject_id), 'class_id');
                if ($requestedClassId !== null) {
                    $allCandidateClassIds[] = (int) $requestedClassId;

                    continue;
                }

                if ($mode === 'runtime_payload') {
                    continue;
                }

                $candidateIds = $this->candidateClassesForFirstAvailable($enrollment, $subjectEnrollment, $preferLeastFilled)
                    ->pluck('id')
                    ->map(intval(...))
                    ->values()
                    ->all();
                array_push($allCandidateClassIds, ...$candidateIds);
            }

            if ($allCandidateClassIds !== []) {
                $this->classes->lockClassesInOrder($allCandidateClassIds);
            }

            $assigned = [];
            foreach ($subjectEnrollments as $subjectEnrollment) {
                if ($subjectEnrollment->class_id !== null
                    && $this->classes->hasActiveSeat((int) $subjectEnrollment->class_id, (int) $enrollment->student_id, lockForUpdate: true)) {
                    $assigned[] = ['subject_enrollment_id' => $subjectEnrollment->id, 'class_id' => $subjectEnrollment->class_id];

                    continue;
                }

                $requestedClassId = data_get($assignments->get((int) $subjectEnrollment->subject_id), 'class_id');
                if ($mode === 'runtime_payload' && $requestedClassId === null) {
                    continue;
                }

                if ($requestedClassId !== null) {
                    $candidateClass = Classes::query()->whereKey((int) $requestedClassId)->lockForUpdate()->first();
                    if (! $candidateClass instanceof Classes || ! $this->classMatches($candidateClass, $enrollment, $subjectEnrollment)) {
                        return ActionResult::failure("No eligible class is available for subject [{$subjectEnrollment->subject?->code}].");
                    }

                    $reservation = $this->classes->tryReserveSeat(
                        studentId: (int) $enrollment->student_id,
                        classId: (int) $candidateClass->id,
                        attributes: ['school_id' => $enrollment->school_id],
                        forceOverload: $forceOverload,
                        actor: $context->actor,
                    );

                    if ($reservation === null) {
                        return ActionResult::failure("Class [{$candidateClass->section}] has no available seats.");
                    }
                } else {
                    $orderedCandidateIds = $this->orderFirstAvailableCandidateIds(
                        $enrollment,
                        $subjectEnrollment,
                        $preferLeastFilled,
                    );

                    $reservation = $orderedCandidateIds !== []
                        ? $this->classes->reserveFirstAvailableSeat(
                            studentId: (int) $enrollment->student_id,
                            candidateClassIds: $orderedCandidateIds,
                            attributes: ['school_id' => $enrollment->school_id],
                            forceOverload: $forceOverload,
                            actor: $context->actor,
                        )
                        : null;

                    if ($reservation === null) {
                        if (($configuration['optional'] ?? false) === true) {
                            continue;
                        }

                        return ActionResult::failure("No eligible class is available for subject [{$subjectEnrollment->subject?->code}].");
                    }
                }

                $class = $reservation['class'];
                if ($reservation['overloaded']) {
                    activity('enrollment')
                        ->performedOn($enrollment)
                        ->causedBy($context->actor)
                        ->withProperties([
                            'class_id' => $class->id,
                            'section' => $class->section,
                            'subject_code' => $subjectEnrollment->subject?->code,
                            'maximum_slots' => $class->maximum_slots,
                        ])
                        ->event('class_overload_approved')
                        ->log("Approved class seat overload into Section {$class->section}.");
                }

                $subjectEnrollment->forceFill([
                    'class_id' => $class->id,
                    'section' => $class->section,
                ])->saveQuietly();
                $assigned[] = ['subject_enrollment_id' => $subjectEnrollment->id, 'class_id' => $class->id];
            }

            if ($assigned === []) {
                if (($configuration['optional'] ?? false) === true) {
                    return ActionResult::success(['assignments' => [], 'mode' => $mode, 'skipped' => true]);
                }

                return ActionResult::failure('No classes were assigned.');
            }

            return ActionResult::success(['assignments' => $assigned, 'mode' => $mode]);
        });
    }

    /** @param array<string, mixed> $configuration */
    public function assignAdditionalFees(EnrollmentContext $context, array $configuration): ActionResult
    {
        $enrollment = $context->enrollment;
        if (! $enrollment instanceof StudentEnrollment) {
            return ActionResult::failure('Additional-fee assignment requires a persisted enrollment.');
        }
        $fees = collect($this->runtimePayload($configuration)['fees'] ?? [])->filter(fn (mixed $fee): bool => is_array($fee));
        $ids = [];
        foreach ($fees as $fee) {
            $name = mb_trim((string) ($fee['fee_name'] ?? $fee['name'] ?? ''));
            $amount = (float) ($fee['amount'] ?? 0);
            if ($name === '' || $amount < 0) {
                return ActionResult::failure('Every additional fee requires a name and a non-negative amount.');
            }
            $record = AdditionalFee::query()->firstOrCreate(
                ['enrollment_id' => $enrollment->id, 'fee_name' => $name],
                [
                    'amount' => $amount,
                    'is_separate_transaction' => (bool) ($fee['is_separate_transaction'] ?? false),
                ],
            );
            $ids[] = $record->id;
        }

        return ActionResult::success(['additional_fee_ids' => $ids]);
    }

    /** @return array<string, mixed> */
    public function recommend(EnrollmentContext $context, string $strategy, array $configuration): array
    {
        $result = [
            'strategy' => $strategy,
            'configuration' => $configuration,
            'enrollment_id' => $context->enrollment?->id,
        ];
        if ($strategy === 'assignment.curriculum_automatic' && ($configuration['curriculum_selection'] ?? 'current_year') === 'eligible_back_subjects') {
            if (! $context->enrollment?->exists) {
                return [...$result, 'selection_available' => false, 'reason' => 'Select a saved enrollment to inspect verified history.'];
            }
            try {
                $subjects = $this->curriculum->eligibleBackSubjects($context->enrollment);
            } catch (InvalidArgumentException $exception) {
                return [...$result, 'selection_available' => false, 'reason' => $exception->getMessage()];
            }

            return [...$result, 'selection_available' => true, 'subject_ids' => $subjects->modelKeys(), 'writes_performed' => false];
        }

        return $result;
    }

    /** @return Collection<int, array{subject: Subject}> */
    private function curriculumSubjects(StudentEnrollment $enrollment): Collection
    {
        if ($enrollment->course_id === null) {
            return collect();
        }

        return Subject::query()
            ->where('course_id', $enrollment->course_id)
            ->where('academic_year', $enrollment->academic_year)
            ->where('semester', $enrollment->semester)
            ->orderBy('code')
            ->get()
            ->map(fn (Subject $subject): array => ['subject' => $subject]);
    }

    /** @param array<string, mixed> $payload @return Collection<int, array<string, mixed>> */
    private function payloadSubjects(array $payload): Collection
    {
        $items = collect($payload['subjects'] ?? [])->filter(fn (mixed $item): bool => is_array($item));
        $subjects = Subject::query()->whereKey($items->pluck('subject_id')->map(fn (mixed $id): int => (int) $id)->filter())->get()->keyBy('id');

        return $items->map(function (array $item) use ($subjects): ?array {
            $subject = $subjects->get((int) ($item['subject_id'] ?? 0));

            return $subject instanceof Subject ? [...$item, 'subject' => $subject] : null;
        })->filter()->values();
    }

    /** @return Collection<int, Classes> */
    private function candidateClassesForFirstAvailable(StudentEnrollment $enrollment, SubjectEnrollment $subjectEnrollment, bool $preferLeastFilled): Collection
    {
        $candidates = Classes::query()
            ->forAcademicPeriod((string) $enrollment->school_year, (int) $enrollment->semester)
            ->when($enrollment->school_id !== null, fn (Builder $query): Builder => $query->where('school_id', $enrollment->school_id))
            ->where(function (Builder $query) use ($subjectEnrollment): void {
                $query->where('subject_id', $subjectEnrollment->subject_id)
                    ->orWhereJsonContains('subject_ids', (int) $subjectEnrollment->subject_id)
                    ->orWhereJsonContains('subject_ids', (string) $subjectEnrollment->subject_id);
                $code = mb_trim((string) $subjectEnrollment->subject?->code);
                if ($code !== '') {
                    $query->orWhere('subject_code', $code);
                }
            })
            ->with(['schedules'])
            ->withCount(['class_enrollments as active_enrollment_count' => fn (Builder $query): Builder => $query->activeSeat()])
            ->orderBy('id')
            ->get();

        // Prefer classes explicitly tagged for this enrollment's course when available.
        if ($enrollment->course_id !== null) {
            $courseMatched = $candidates->filter(function (Classes $class) use ($enrollment): bool {
                $codes = array_map(static fn (mixed $v): string => (string) $v, (array) ($class->course_codes ?? []));

                return $codes === [] || in_array((string) $enrollment->course_id, $codes, true);
            });
            if ($courseMatched->isNotEmpty()) {
                $candidates = $courseMatched;
            }
        }

        if ($preferLeastFilled) {
            $candidates = $candidates->sortByDesc(static fn (Classes $class): float => (int) $class->maximum_slots <= 0
                ? INF
                : (float) $class->maximum_slots - (float) $class->getAttribute('active_enrollment_count'));
        }

        return $candidates->values();
    }

    /** @return list<int> */
    private function orderFirstAvailableCandidateIds(StudentEnrollment $enrollment, SubjectEnrollment $subjectEnrollment, bool $preferLeastFilled): array
    {
        $candidates = $this->candidateClassesForFirstAvailable($enrollment, $subjectEnrollment, $preferLeastFilled);
        if ($candidates->isEmpty()) {
            return [];
        }

        $occupiedIntervals = $this->studentOccupiedScheduleIntervals($enrollment);
        [$conflictFree, $conflicting] = $candidates->partition(
            fn (Classes $candidate): bool => ! $this->classConflictsWithIntervals($candidate, $occupiedIntervals)
        );

        return $conflictFree->concat($conflicting)
            ->pluck('id')
            ->map(intval(...))
            ->values()
            ->all();
    }

    /** @return array<string, list<array{start: int, end: int}>> */
    private function studentOccupiedScheduleIntervals(StudentEnrollment $enrollment): array
    {
        $policy = ScheduleDelivery::policy();
        $assignedClasses = Classes::query()
            ->forAcademicPeriod((string) $enrollment->school_year, (int) $enrollment->semester)
            ->when($enrollment->school_id !== null, fn (Builder $query): Builder => $query->where('school_id', $enrollment->school_id))
            ->whereHas('class_enrollments', fn (Builder $query): Builder => $query
                ->where('student_id', $enrollment->student_id)
                ->activeSeat())
            ->with('schedules')
            ->get();

        $intervals = [];
        foreach ($assignedClasses as $class) {
            foreach ($class->schedules as $schedule) {
                if (mb_strtolower((string) ($schedule->status ?? 'published')) === 'draft') {
                    continue;
                }
                if (! ScheduleDelivery::checksStudentCohortConflicts($schedule->delivery_mode ?? $class->delivery_mode, $policy)) {
                    continue;
                }
                if ($schedule->start_time === null || $schedule->end_time === null) {
                    continue;
                }

                $day = mb_strtolower(mb_trim((string) $schedule->day_of_week));
                $start = $schedule->start_time->hour * 60 + $schedule->start_time->minute;
                $end = $schedule->end_time->hour * 60 + $schedule->end_time->minute;
                if ($day !== '' && $end > $start) {
                    $intervals[$day][] = ['start' => $start, 'end' => $end];
                }
            }
        }

        return $intervals;
    }

    /** @param array<string, list<array{start: int, end: int}>> $occupiedIntervals */
    private function classConflictsWithIntervals(Classes $candidate, array $occupiedIntervals): bool
    {
        if ($occupiedIntervals === []) {
            return false;
        }

        $policy = ScheduleDelivery::policy();
        foreach ($candidate->schedules as $schedule) {
            if (mb_strtolower((string) ($schedule->status ?? 'published')) === 'draft') {
                continue;
            }
            if (! ScheduleDelivery::checksStudentCohortConflicts($schedule->delivery_mode ?? $candidate->delivery_mode, $policy)) {
                continue;
            }
            if ($schedule->start_time === null || $schedule->end_time === null) {
                continue;
            }

            $day = mb_strtolower(mb_trim((string) $schedule->day_of_week));
            if (! isset($occupiedIntervals[$day])) {
                continue;
            }

            $start = $schedule->start_time->hour * 60 + $schedule->start_time->minute;
            $end = $schedule->end_time->hour * 60 + $schedule->end_time->minute;
            if ($end <= $start) {
                continue;
            }

            foreach ($occupiedIntervals[$day] as $occupied) {
                if ($start < $occupied['end'] && $end > $occupied['start']) {
                    return true;
                }
            }
        }

        return false;
    }

    private function classMatches(Classes $class, StudentEnrollment $enrollment, SubjectEnrollment $subjectEnrollment): bool
    {
        $period = Classes::query()->whereKey($class->id)
            ->forAcademicPeriod((string) $enrollment->school_year, (int) $enrollment->semester)
            ->exists();
        $school = $enrollment->school_id === null || (int) $class->school_id === (int) $enrollment->school_id;
        $classCode = mb_trim((string) $class->subject_code);
        $subjectCode = mb_trim((string) $subjectEnrollment->subject?->code);
        $subject = (int) $class->subject_id === (int) $subjectEnrollment->subject_id
            || ($classCode !== '' && $subjectCode !== '' && $classCode === $subjectCode)
            || in_array((int) $subjectEnrollment->subject_id, array_map(intval(...), $class->subject_ids ?? []), true);

        return $period && $school && $subject;
    }

    /** @param array<string, mixed> $configuration @return array<string, mixed> */
    private function runtimePayload(array $configuration): array
    {
        return is_array($configuration['runtime_payload'] ?? null) ? $configuration['runtime_payload'] : [];
    }
}
