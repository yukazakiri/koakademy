<?php

declare(strict_types=1);

namespace App\Services;

use App\Enrollment\EnrollmentCancellationService;
use App\Enrollment\EnrollmentDiscountCalculation;
use App\Enrollment\EnrollmentFeeCalculator;
use App\Enrollment\EnrollmentFeePolicy;
use App\Jobs\GenerateAssessmentPdfJob;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\EnrollmentClassWaitlist;
use App\Models\EnrollmentLoadChange;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class EnrollmentLoadChangeService
{
    public function __construct(
        private EnrollmentPeriodService $periodService,
        private StudentHoldService $holdService,
        private EnrollmentFeePolicy $feePolicy,
        private EnrollmentFeeCalculator $feeCalculator,
        private TuitionAdjustmentRecalculationService $tuitionAdjustmentRecalculation,
        private EnrollmentBillingService $billingService,
    ) {}

    /**
     * Preview units and tuition impact before creating or applying an Add / Drop / Swap change.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function preview(StudentEnrollment $enrollment, array $data): array
    {
        $enrollment->loadMissing(['course', 'studentTuition', 'additionalFees', 'subjectsEnrolled.subject']);

        $changeType = (string) $data['change_type'];
        $addedSubject = isset($data['added_subject_id']) ? Subject::query()->find((int) $data['added_subject_id']) : null;
        $droppedEnrollment = isset($data['dropped_subject_enrollment_id'])
            ? $enrollment->subjectsEnrolled->firstWhere('id', (int) $data['dropped_subject_enrollment_id'])
            : null;

        $feeConfiguration = $this->resolveFeeConfiguration($enrollment);
        $discountPct = (float) ($enrollment->studentTuition?->discount ?? 0);
        $discountScope = (string) ($feeConfiguration['discount_scope'] ?? 'lecture_only');
        $discountCalculator = new EnrollmentDiscountCalculation;

        $addedUnits = 0;
        $addedLecture = 0.0;
        $addedLaboratory = 0.0;
        $addedGross = 0.0;
        if (in_array($changeType, [EnrollmentLoadChange::TypeAdd, EnrollmentLoadChange::TypeSwap], true) && $addedSubject instanceof Subject) {
            $lecU = (int) ($addedSubject->lecture ?? 0);
            $labU = (int) ($addedSubject->laboratory ?? 0);
            $addedUnits = $lecU + $labU;
            $addedFees = $this->feeCalculator->subject($addedSubject->toArray(), $feeConfiguration, false);
            $addedLecture = $addedFees['lecture_fee'];
            $addedLaboratory = $addedFees['laboratory_fee'];
            $addedGross = round($addedLecture + $addedLaboratory + $addedFees['modular_fee'], 2);
        }

        $droppedUnits = 0;
        $droppedLecture = 0.0;
        $droppedLaboratory = 0.0;
        $droppedModular = 0.0;
        $droppedGross = 0.0;
        if (in_array($changeType, [EnrollmentLoadChange::TypeDrop, EnrollmentLoadChange::TypeSwap], true) && $droppedEnrollment instanceof SubjectEnrollment) {
            $droppedLecU = (int) ($droppedEnrollment->enrolled_lecture_units ?? $droppedEnrollment->subject?->lecture ?? 0);
            $droppedLabU = (int) ($droppedEnrollment->enrolled_laboratory_units ?? $droppedEnrollment->subject?->laboratory ?? 0);
            $droppedUnits = $droppedLecU + $droppedLabU;
            if (! $droppedEnrollment->exclude_from_tuition) {
                $droppedFees = $this->feeCalculator->subject(
                    $droppedEnrollment->subject?->toArray() ?? [],
                    $feeConfiguration,
                    (bool) $droppedEnrollment->is_modular,
                    $droppedEnrollment->toArray(),
                );
                $droppedLecture = $droppedFees['lecture_fee'];
                $droppedLaboratory = $droppedFees['laboratory_fee'];
                $droppedModular = $droppedFees['modular_fee'];
                $droppedGross = round($droppedLecture + $droppedLaboratory + $droppedModular, 2);
            }
        }

        $previousTotal = (float) ($enrollment->studentTuition?->overall_tuition ?? 0);
        $addedNet = $discountCalculator->calculate($addedLecture, $addedLaboratory, (int) round($discountPct), $discountScope);
        $droppedNet = $discountCalculator->calculate($droppedLecture, $droppedLaboratory, (int) round($discountPct), $discountScope);
        $tuitionDelta = round(
            ($addedNet['lecture'] + $addedNet['laboratory']) - ($droppedNet['lecture'] + $droppedNet['laboratory'] + $droppedModular),
            2,
        );
        $newTotal = max(0.0, round($previousTotal + $tuitionDelta, 2));

        $periodStatus = $this->periodService->describe($enrollment->school_year, $enrollment->semester);
        $blockingHolds = $enrollment->student_id
            ? $this->holdService->blockingAddDropHoldsForStudent((int) $enrollment->student_id)
            : collect();

        return [
            'change_type' => $changeType,
            'within_window' => (bool) $periodStatus['add_drop_open'],
            'add_drop_deadline_at' => $periodStatus['add_drop_deadline_at'],
            'blocking_holds_count' => $blockingHolds->count(),
            'added_subject' => $addedSubject ? [
                'id' => $addedSubject->id,
                'code' => $addedSubject->code,
                'title' => $addedSubject->title,
                'units' => $addedUnits,
                'gross_fee' => $addedGross,
            ] : null,
            'dropped_subject' => $droppedEnrollment ? [
                'subject_enrollment_id' => $droppedEnrollment->id,
                'subject_id' => $droppedEnrollment->subject_id,
                'code' => $droppedEnrollment->subject?->code ?? $droppedEnrollment->external_subject_code,
                'title' => $droppedEnrollment->subject?->title ?? $droppedEnrollment->external_subject_title,
                'units' => $droppedUnits,
                'gross_fee' => $droppedGross,
            ] : null,
            'units_delta' => $addedUnits - $droppedUnits,
            'tuition_delta' => $tuitionDelta,
            'previous_tuition_total' => $previousTotal,
            'new_tuition_total' => $newTotal,
        ];
    }

    /**
     * Create a tracked Add / Drop / Swap request and optionally approve & apply it immediately.
     *
     * @param  array<string, mixed>  $data
     */
    public function submit(StudentEnrollment $enrollment, array $data, User $actor): EnrollmentLoadChange
    {
        if (in_array($enrollment->terminal_outcome, [EnrollmentCancellationService::OUTCOME, 'rejected'], true) || $enrollment->trashed()) {
            throw new RuntimeException('Cannot submit a Change-of-Load on a cancelled, rejected, or trashed enrollment.');
        }

        $preview = $this->preview($enrollment, $data);
        $periodStatus = $this->periodService->describe($enrollment->school_year, $enrollment->semester);

        $overrideWindow = (bool) ($data['override_window'] ?? false);
        if (($periodStatus['enforce_windows'] ?? false) && ! $preview['within_window'] && ! $overrideWindow) {
            throw new RuntimeException('The Add/Drop/Swap deadline for this term has passed. Enable administrator window override to proceed.');
        }

        if ($preview['blocking_holds_count'] > 0) {
            $overrideHolds = (bool) ($data['override_holds'] ?? false);
            if (! $overrideHolds) {
                throw new RuntimeException('Student has an active hold blocking Add/Drop changes. Resolve or override the hold first.');
            }

            $overrideReason = mb_trim((string) ($data['override_holds_reason'] ?? $data['reason'] ?? ''));
            activity('enrollment')
                ->performedOn($enrollment)
                ->causedBy($actor)
                ->withProperties([
                    'blocking_holds_count' => $preview['blocking_holds_count'],
                    'override_reason' => $overrideReason,
                ])
                ->event('hold_override_for_load_change')
                ->log('Overrode blocking student holds for Change-of-Load request.');
        }

        $changeType = (string) $data['change_type'];
        if (in_array($changeType, [EnrollmentLoadChange::TypeAdd, EnrollmentLoadChange::TypeSwap], true) && ! $preview['added_subject']) {
            throw new RuntimeException('Select a subject to add.');
        }
        if (in_array($changeType, [EnrollmentLoadChange::TypeDrop, EnrollmentLoadChange::TypeSwap], true) && ! $preview['dropped_subject']) {
            throw new RuntimeException('Select an enrolled subject to drop.');
        }

        $change = EnrollmentLoadChange::query()->create([
            'reference_number' => sprintf('COL-%s-%s', now()->format('Y'), mb_strtoupper(Str::random(6))),
            'student_enrollment_id' => $enrollment->id,
            'student_id' => $enrollment->student_id,
            'change_type' => $changeType,
            'status' => EnrollmentLoadChange::StatusPending,
            'added_subject_id' => $preview['added_subject']['id'] ?? null,
            'added_class_id' => isset($data['added_class_id']) ? (int) $data['added_class_id'] : null,
            'added_subject_code' => $preview['added_subject']['code'] ?? null,
            'added_subject_title' => $preview['added_subject']['title'] ?? null,
            'dropped_subject_enrollment_id' => $preview['dropped_subject']['subject_enrollment_id'] ?? null,
            'dropped_subject_id' => $preview['dropped_subject']['subject_id'] ?? null,
            'dropped_subject_code' => $preview['dropped_subject']['code'] ?? null,
            'dropped_subject_title' => $preview['dropped_subject']['title'] ?? null,
            'units_delta' => (int) $preview['units_delta'],
            'tuition_delta' => (float) $preview['tuition_delta'],
            'previous_tuition_total' => (float) $preview['previous_tuition_total'],
            'new_tuition_total' => (float) $preview['new_tuition_total'],
            'within_window' => (bool) $preview['within_window'],
            'reason' => mb_trim((string) $data['reason']),
            'requested_by' => $actor->id,
        ]);

        if ((bool) ($data['apply_immediately'] ?? true)) {
            return $this->approve(
                $change,
                $actor,
                (bool) ($data['force_overload'] ?? false),
                (bool) ($data['confirm_grade_loss'] ?? false),
            );
        }

        return $change->fresh(['requestedBy', 'approvedBy', 'rejectedBy', 'addedClass']);
    }

    /**
     * Approve and atomically apply a pending Add / Drop / Swap request and recalculate tuition.
     */
    public function approve(
        EnrollmentLoadChange $change,
        User $actor,
        bool $forceOverload = false,
        bool $confirmGradeLoss = false,
    ): EnrollmentLoadChange {
        return DB::transaction(function () use ($change, $actor, $forceOverload, $confirmGradeLoss): EnrollmentLoadChange {
            $change = EnrollmentLoadChange::query()->lockForUpdate()->findOrFail($change->id);
            if ($change->status !== EnrollmentLoadChange::StatusPending) {
                throw new RuntimeException('Only pending load-change requests can be approved.');
            }

            $enrollment = StudentEnrollment::query()
                ->with(['course', 'studentTuition', 'additionalFees', 'subjectsEnrolled.subject'])
                ->findOrFail($change->student_enrollment_id);

            if ($change->added_class_id && $change->added_subject_id
                && in_array($change->change_type, [EnrollmentLoadChange::TypeAdd, EnrollmentLoadChange::TypeSwap], true)) {
                app(EnrollmentWaitlistService::class)->assertWaitlistAssignmentAllowed(
                    $change->added_subject_id,
                    $enrollment->id,
                );
            }

            if (in_array($enrollment->terminal_outcome, [EnrollmentCancellationService::OUTCOME, 'rejected'], true) || $enrollment->trashed()) {
                throw new RuntimeException('Cannot apply a Change-of-Load on a cancelled, rejected, or trashed enrollment.');
            }

            $previousTotal = (float) ($enrollment->studentTuition?->overall_tuition ?? 0);

            // 1. Handle drop (for drop or swap)
            if (in_array($change->change_type, [EnrollmentLoadChange::TypeDrop, EnrollmentLoadChange::TypeSwap], true)) {
                $subjectEnrollment = SubjectEnrollment::query()
                    ->where('enrollment_id', $enrollment->id)
                    ->whereKey($change->dropped_subject_enrollment_id)
                    ->first();

                if (! $subjectEnrollment instanceof SubjectEnrollment) {
                    throw new RuntimeException('The subject selected to drop is no longer on this enrollment.');
                }

                $hasGrade = $subjectEnrollment->grade !== null
                    || filled($subjectEnrollment->grade_symbol)
                    || filled($subjectEnrollment->grade_outcome)
                    || ($subjectEnrollment->class_id !== null && ClassEnrollment::query()
                        ->where('student_id', $enrollment->student_id)
                        ->where('class_id', $subjectEnrollment->class_id)
                        ->where(function ($query): void {
                            $query->whereNotNull('prelim_grade')
                                ->orWhereNotNull('midterm_grade')
                                ->orWhereNotNull('finals_grade')
                                ->orWhereNotNull('total_average')
                                ->orWhereNotNull('grade_symbol')
                                ->orWhereNotNull('grade_outcome')
                                ->orWhere('is_grades_finalized', true)
                                ->orWhere('is_grades_verified', true);
                        })
                        ->exists());

                if ($hasGrade && ! $confirmGradeLoss) {
                    throw new RuntimeException('Cannot drop a subject that already has recorded grades without explicit grade-loss confirmation.');
                }

                $oldClassId = $subjectEnrollment->class_id;
                $droppedSubjectEnrollmentId = $subjectEnrollment->id;
                $subjectEnrollment->delete();

                if ($oldClassId) {
                    ClassEnrollment::query()
                        ->where('student_id', $enrollment->student_id)
                        ->where('class_id', $oldClassId)
                        ->delete();
                }

                EnrollmentClassWaitlist::query()
                    ->where('student_enrollment_id', $enrollment->id)
                    ->where('subject_enrollment_id', $droppedSubjectEnrollmentId)
                    ->where('status', EnrollmentClassWaitlist::StatusWaiting)
                    ->update(['status' => EnrollmentClassWaitlist::StatusCancelled]);
            }

            // 2. Handle add (for add or swap)
            if (in_array($change->change_type, [EnrollmentLoadChange::TypeAdd, EnrollmentLoadChange::TypeSwap], true)) {
                $subject = Subject::query()->findOrFail($change->added_subject_id);

                $alreadyEnrolled = SubjectEnrollment::query()
                    ->where('enrollment_id', $enrollment->id)
                    ->where('subject_id', $subject->id)
                    ->exists();

                if ($alreadyEnrolled) {
                    throw new RuntimeException(sprintf('Student is already enrolled in %s.', $subject->code));
                }

                $classId = $change->added_class_id;
                $classSection = null;
                if ($classId) {
                    $class = Classes::query()->with('schedules')->whereKey($classId)->lockForUpdate()->firstOrFail();
                    $classSection = $class->section;
                    $enrolledCount = ClassEnrollment::query()
                        ->where('class_id', $class->id)
                        ->where('student_id', '!=', $enrollment->student_id)
                        ->where('status', true)
                        ->count();
                    if (! $forceOverload && $class->maximum_slots > 0 && $enrolledCount >= $class->maximum_slots) {
                        throw new RuntimeException(sprintf('Section %s for %s is full.', $class->section, $subject->code));
                    }

                    $existingClasses = ClassEnrollment::query()
                        ->where('student_id', $enrollment->student_id)
                        ->where('status', true)
                        ->where('class_id', '!=', $class->id)
                        ->whereHas('class', static function ($q) use ($enrollment): void {
                            $q->forAcademicPeriod((string) $enrollment->school_year, (int) $enrollment->semester);
                        })
                        ->with('class.schedules')
                        ->get()
                        ->pluck('class')
                        ->filter(static fn ($c): bool => $c instanceof Classes);

                    $conflictService = app(Scheduling\ScheduleConflictService::class);
                    foreach ($existingClasses as $existingClass) {
                        if ($conflictService->hasScheduleConflict($class, $existingClass)) {
                            throw new RuntimeException(sprintf(
                                'Section %s (%s) conflicts with %s (%s).',
                                (string) $class->section,
                                (string) $subject->code,
                                (string) $existingClass->subject_code,
                                (string) $existingClass->section,
                            ));
                        }
                    }

                    if ($forceOverload && $class->maximum_slots > 0 && $enrolledCount >= $class->maximum_slots) {
                        activity('enrollment')
                            ->performedOn($enrollment)
                            ->causedBy($actor)
                            ->withProperties([
                                'class_id' => $class->id,
                                'section' => $class->section,
                                'enrolled_count' => $enrolledCount,
                                'maximum_slots' => $class->maximum_slots,
                            ])
                            ->event('class_overload_approved')
                            ->log("Approved class seat overload into Section {$class->section} via Change-of-Load.");
                    }
                }

                $feeConfiguration = $this->resolveFeeConfiguration($enrollment);
                $lecUnits = (int) ($subject->lecture ?? 0);
                $labUnits = (int) ($subject->laboratory ?? 0);
                $computedSubjectFees = $this->feeCalculator->subject($subject->toArray(), $feeConfiguration, false);

                $createdSubjectEnrollment = $enrollment->subjectsEnrolled()->create([
                    'subject_id' => $subject->id,
                    'class_id' => $classId,
                    'section' => $classSection,
                    'student_id' => $enrollment->student_id,
                    'academic_year' => $enrollment->academic_year,
                    'school_year' => $enrollment->school_year,
                    'semester' => $enrollment->semester,
                    'enrolled_lecture_units' => $lecUnits,
                    'enrolled_laboratory_units' => $labUnits,
                    'lecture_fee' => $computedSubjectFees['lecture_fee'],
                    'laboratory_fee' => $computedSubjectFees['laboratory_fee'],
                    'is_modular' => false,
                    'exclude_from_tuition' => false,
                ]);

                if ($classId) {
                    $classEnrollment = ClassEnrollment::query()->withTrashed()->firstOrNew([
                        'student_id' => $enrollment->student_id,
                        'class_id' => $classId,
                    ]);
                    if ($classEnrollment->trashed()) {
                        $classEnrollment->restore();
                    }
                    $classEnrollment->status = true;
                    $classEnrollment->enrollment_status = ClassEnrollment::STATUS_ENROLLED;
                    $classEnrollment->save();

                    EnrollmentClassWaitlist::query()
                        ->where('student_enrollment_id', $enrollment->id)
                        ->where('subject_id', $subject->id)
                        ->where('status', EnrollmentClassWaitlist::StatusWaiting)
                        ->update([
                            'status' => EnrollmentClassWaitlist::StatusPromoted,
                            'subject_enrollment_id' => $createdSubjectEnrollment->id,
                            'promoted_class_id' => $classId,
                            'promoted_by' => $actor->id,
                            'promoted_at' => now(),
                        ]);
                }
            }

            // 3. Recalculate StudentTuition preserving already-paid amount and finance adjustments
            $newTotal = $this->recalculateEnrollmentTuition($enrollment);

            $change->forceFill([
                'status' => EnrollmentLoadChange::StatusApproved,
                'previous_tuition_total' => $previousTotal,
                'new_tuition_total' => $newTotal,
                'tuition_delta' => round($newTotal - $previousTotal, 2),
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ])->save();

            DB::afterCommit(static function () use ($enrollment): void {
                if ($enrollment->resources()->where('type', 'assessment')->exists()) {
                    GenerateAssessmentPdfJob::dispatch(
                        $enrollment->id,
                        createNewFile: false,
                        forceRegenerate: true,
                        notifyOnCompletion: false,
                    );
                }
            });

            return $change->fresh(['requestedBy', 'approvedBy', 'rejectedBy', 'addedClass']);
        });
    }

    public function reject(EnrollmentLoadChange $change, User $actor, string $reason): EnrollmentLoadChange
    {
        if ($change->status !== EnrollmentLoadChange::StatusPending) {
            throw new RuntimeException('Only pending load-change requests can be rejected.');
        }

        $change->forceFill([
            'status' => EnrollmentLoadChange::StatusRejected,
            'rejected_by' => $actor->id,
            'rejected_at' => now(),
            'rejection_reason' => mb_trim($reason),
        ])->save();

        return $change->fresh(['requestedBy', 'approvedBy', 'rejectedBy', 'addedClass']);
    }

    /**
     * Recompute tuition ledger totals from active SubjectEnrollments while preserving payments and finance adjustments.
     */
    public function recalculateEnrollmentTuition(StudentEnrollment $enrollment): float
    {
        $enrollment->load(['subjectsEnrolled.subject', 'additionalFees', 'studentTuition', 'course']);
        $tuition = StudentTuition::query()
            ->where('enrollment_id', $enrollment->id)
            ->lockForUpdate()
            ->first();

        if (! $tuition instanceof StudentTuition) {
            return 0.0;
        }

        $previousOverall = (float) $tuition->overall_tuition;
        $previousBalance = (float) $tuition->total_balance;
        $impliedPaid = max(0.0, round($previousOverall - $previousBalance, 2));
        $recordedPaid = $this->billingService->totalPaid($tuition);
        $alreadyPaid = $recordedPaid > 0 ? $recordedPaid : $impliedPaid;

        $configuration = $this->resolveFeeConfiguration($enrollment);
        $totalLecture = 0.0;
        $totalLaboratory = 0.0;
        $totalModularFee = 0.0;

        foreach ($enrollment->subjectsEnrolled as $se) {
            if ($se->exclude_from_tuition) {
                continue;
            }

            if ($se->subject instanceof Subject) {
                $fees = $this->feeCalculator->subject(
                    $se->subject->toArray(),
                    $configuration,
                    (bool) $se->is_modular,
                    array_filter([
                        'lecture_fee' => $se->lecture_fee,
                        'laboratory_fee' => $se->laboratory_fee,
                    ], static fn (mixed $v): bool => $v !== null),
                );
                $totalLecture += $fees['lecture_fee'];
                $totalLaboratory += $fees['laboratory_fee'];
                $totalModularFee += $fees['modular_fee'];
            } else {
                $totalLecture += (float) ($se->lecture_fee ?? 0);
                $totalLaboratory += (float) ($se->laboratory_fee ?? 0);
            }
        }

        $discountPct = (int) ($tuition->discount ?? 0);
        $discounted = (new EnrollmentDiscountCalculation)->calculate(
            $totalLecture,
            $totalLaboratory,
            $discountPct,
            (string) ($configuration['discount_scope'] ?? 'lecture_only'),
        );
        $discountedLecture = round($discounted['lecture'], 2);
        $discountedLab = round($discounted['laboratory'], 2);
        $discountedTuition = round($discountedLecture + $discountedLab + $totalModularFee, 2);

        $miscFees = (float) ($tuition->total_miscelaneous_fees ?? 0);
        $additionalTotal = round((float) $enrollment->additionalFees->sum('amount'), 2);
        $baseOverall = round($discountedTuition + $miscFees + $additionalTotal, 2);

        $preserved = $this->tuitionAdjustmentRecalculation->preserveFinanceAdjustment($tuition, [
            'total_lectures' => $discountedLecture,
            'total_laboratory' => $discountedLab,
            'total_tuition' => $discountedTuition,
            'overall_tuition' => $baseOverall,
            'total_balance' => $baseOverall,
        ]);

        $newOverall = (float) ($preserved['overall_tuition'] ?? $baseOverall);

        $tuition->forceFill($preserved)->save();

        if ($recordedPaid > 0) {
            $synced = $this->billingService->syncTuitionBalance($tuition->refresh());

            return (float) $synced->overall_tuition;
        }

        $newBalance = max(0.0, round($newOverall - $alreadyPaid, 2));
        $tuition->forceFill([
            'total_balance' => $newBalance,
            'status' => $newBalance <= 0.009 ? 'Paid' : ($alreadyPaid > 0 ? 'Downpayment' : 'Pending'),
        ])->save();

        return $newOverall;
    }

    /**
     * @return array<string, mixed>
     */
    public function serialize(EnrollmentLoadChange $change): array
    {
        return [
            'id' => $change->id,
            'reference_number' => $change->reference_number,
            'change_type' => $change->change_type,
            'status' => $change->status,
            'added_subject_id' => $change->added_subject_id,
            'added_class_id' => $change->added_class_id,
            'added_class_section' => $change->relationLoaded('addedClass') ? $change->addedClass?->section : null,
            'added_subject_code' => $change->added_subject_code,
            'added_subject_title' => $change->added_subject_title,
            'dropped_subject_enrollment_id' => $change->dropped_subject_enrollment_id,
            'dropped_subject_code' => $change->dropped_subject_code,
            'dropped_subject_title' => $change->dropped_subject_title,
            'units_delta' => (int) $change->units_delta,
            'tuition_delta' => round((float) $change->tuition_delta, 2),
            'previous_tuition_total' => round((float) $change->previous_tuition_total, 2),
            'new_tuition_total' => round((float) $change->new_tuition_total, 2),
            'within_window' => (bool) $change->within_window,
            'reason' => $change->reason,
            'requested_by' => $change->requestedBy?->name ?? 'Administrator',
            'approved_by' => $change->approvedBy?->name,
            'approved_at' => $change->approved_at?->toIso8601String(),
            'rejected_by' => $change->rejectedBy?->name,
            'rejected_at' => $change->rejected_at?->toIso8601String(),
            'rejection_reason' => $change->rejection_reason,
            'created_at' => $change->created_at?->toIso8601String(),
            'slip_url' => route('administrators.enrollments.load-changes.slip', [
                'enrollment' => $change->student_enrollment_id,
                'loadChange' => $change->id,
            ]),
        ];
    }

    /**
     * Resolve effective subject fee configuration, preserving legacy per-unit behavior
     * for non-policy_v1 enrollments while strictly applying pinned policy_v1 settings.
     *
     * @return array<string, mixed>
     */
    private function resolveFeeConfiguration(StudentEnrollment $enrollment): array
    {
        $configuration = $this->feePolicy->forEnrollment($enrollment);

        if ($enrollment->workflow_runtime !== StudentEnrollment::WorkflowRuntimePolicyV1) {
            $configuration['lecture_fee_basis'] = 'lecture_units';
            $configuration['laboratory_fee_basis'] = 'lab_units';
        }

        return $configuration;
    }
}
