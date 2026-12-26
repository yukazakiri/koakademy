<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Enrollment\EnrollmentContext;
use App\Enrollment\EnrollmentCancellationService;
use App\Enrollment\EnrollmentDiscountCalculation;
use App\Enrollment\EnrollmentFeeCalculator;
use App\Enrollment\EnrollmentPolicyCompiler;
use App\Enrollment\EnrollmentPolicyResolver;
use App\Jobs\GenerateAssessmentPdfJob;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentClassWaitlist;
use App\Models\EnrollmentPolicySnapshot;
use App\Models\EnrollmentTransferLog;
use App\Models\FeeScheduleVersion;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class EnrollmentTransferService
{
    public function __construct(
        private EnrollmentPolicyResolver $policyResolver,
        private EnrollmentPolicyCompiler $policyCompiler,
        private EnrollmentFeeCalculator $feeCalculator,
        private AssessmentCalculationService $assessmentCalculation,
        private TuitionAdjustmentRecalculationService $tuitionAdjustmentRecalculation,
        private EnrollmentBillingService $billingService,
    ) {}

    /**
     * Gather transfer history, available target sections, and target courses for an enrollment.
     *
     * @return array<string, mixed>
     */
    public function options(StudentEnrollment $enrollment): array
    {
        $enrollment->loadMissing(['course', 'subjectsEnrolled.class', 'subjectsEnrolled.subject']);

        $currentSection = $enrollment->subjectsEnrolled
            ->map(fn (SubjectEnrollment $se): ?string => $se->class?->section)
            ->filter()
            ->countBy()
            ->sortDesc()
            ->keys()
            ->first();

        $availableSections = Classes::query()
            ->where('school_year', $enrollment->school_year)
            ->where('semester', $enrollment->semester)
            ->whereNotNull('section')
            ->get()
            ->filter(function (Classes $class) use ($enrollment): bool {
                if (! $enrollment->course_id || empty($class->course_codes)) {
                    return true;
                }

                return in_array((string) $enrollment->course_id, array_map(strval(...), (array) $class->course_codes), true);
            })
            ->pluck('section')
            ->map(fn ($s): string => mb_trim((string) $s))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        $courses = Course::query()
            ->orderBy('code')
            ->get(['id', 'code', 'title'])
            ->map(fn (Course $course): array => [
                'id' => $course->id,
                'code' => $course->code,
                'title' => $course->title,
                'is_current' => (int) $course->id === (int) $enrollment->course_id,
            ])
            ->values()
            ->all();

        $history = EnrollmentTransferLog::query()
            ->with(['fromCourse:id,code,title', 'toCourse:id,code,title', 'performedBy:id,name'])
            ->where('student_enrollment_id', $enrollment->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (EnrollmentTransferLog $log): array => $this->serialize($log))
            ->values()
            ->all();

        return [
            'current_course' => $enrollment->course ? [
                'id' => $enrollment->course->id,
                'code' => $enrollment->course->code,
                'title' => $enrollment->course->title,
            ] : null,
            'current_section' => $currentSection,
            'academic_year' => $enrollment->academic_year,
            'available_sections' => $availableSections,
            'courses' => $courses,
            'history' => $history,
        ];
    }

    /**
     * Preview moving all subjects on an enrollment into a target block section.
     *
     * @return array<string, mixed>
     */
    public function previewSectionTransfer(StudentEnrollment $enrollment, string $targetSection, bool $forceOverload = false): array
    {
        $enrollment->loadMissing(['subjectsEnrolled.subject', 'subjectsEnrolled.class']);
        $cleanTarget = mb_trim($targetSection);

        $sectionClasses = Classes::query()
            ->where('school_year', $enrollment->school_year)
            ->where('semester', $enrollment->semester)
            ->whereRaw('LOWER(TRIM(section)) = LOWER(?)', [$cleanTarget])
            ->withCount(['class_enrollments' => fn ($query) => $query->activeSeat()])
            ->get();

        $movable = [];
        $full = [];
        $unmatched = [];

        foreach ($enrollment->subjectsEnrolled as $se) {
            if (! $se->subject instanceof Subject) {
                continue;
            }

            $matched = $this->findClassForSubject($sectionClasses, $se->subject);
            if (! $matched instanceof Classes) {
                $unmatched[] = [
                    'subject_code' => $se->subject->code,
                    'subject_title' => $se->subject->title,
                    'current_section' => $se->class?->section,
                ];

                continue;
            }

            $enrolled = (int) ($matched->class_enrollments_count ?? 0);
            $max = (int) ($matched->maximum_slots ?? 0);
            $isFull = $max > 0 && $enrolled >= $max && $se->class_id !== $matched->id;

            $entry = [
                'subject_enrollment_id' => $se->id,
                'subject_code' => $se->subject->code,
                'subject_title' => $se->subject->title,
                'from_section' => $se->class?->section ?? 'Unassigned',
                'to_class_id' => $matched->id,
                'to_section' => $matched->section,
                'enrolled_count' => $enrolled,
                'max_slots' => $max,
            ];

            if ($isFull && ! $forceOverload) {
                $full[] = $entry;
            } else {
                $movable[] = $entry;
            }
        }

        return [
            'transfer_type' => EnrollmentTransferLog::TypeSectionTransfer,
            'target_section' => $cleanTarget,
            'movable' => $movable,
            'full' => $full,
            'unmatched' => $unmatched,
            'movable_count' => count($movable),
            'full_count' => count($full),
            'unmatched_count' => count($unmatched),
        ];
    }

    /**
     * Atomically execute a block section transfer and preserve audit history.
     */
    public function executeSectionTransfer(
        StudentEnrollment $enrollment,
        string $targetSection,
        string $reason,
        User $actor,
        bool $forceOverload = false,
    ): EnrollmentTransferLog {
        if (in_array($enrollment->terminal_outcome, [EnrollmentCancellationService::OUTCOME, 'rejected'], true) || $enrollment->trashed()) {
            throw new RuntimeException('Cannot transfer sections on a cancelled, rejected, or trashed enrollment.');
        }

        $preview = $this->previewSectionTransfer($enrollment, $targetSection, $forceOverload);
        if ($preview['movable_count'] === 0) {
            throw new RuntimeException(
                $preview['full_count'] > 0
                    ? 'All matched classes in Section '.$targetSection.' are at capacity. Enable seat overload override to proceed.'
                    : 'No enrolled subjects have matching classes in Section '.$targetSection.'.',
            );
        }

        $enrollment->loadMissing(['subjectsEnrolled.class', 'studentTuition']);
        $fromSection = $enrollment->subjectsEnrolled
            ->map(fn (SubjectEnrollment $se): ?string => $se->class?->section)
            ->filter()
            ->countBy()
            ->sortDesc()
            ->keys()
            ->first();

        return DB::transaction(function () use ($enrollment, $preview, $fromSection, $targetSection, $reason, $actor, $forceOverload): EnrollmentTransferLog {
            $reassigned = 0;
            $subjectIds = SubjectEnrollment::query()
                ->whereIn('id', collect($preview['movable'])->pluck('subject_enrollment_id'))
                ->whereNotNull('subject_id')
                ->pluck('subject_id')->unique()->sort()->values();
            foreach ($subjectIds as $subjectId) {
                app(EnrollmentWaitlistService::class)->assertWaitlistAssignmentAllowed((int) $subjectId, $enrollment->id);
            }

            $targetClassIds = collect($preview['movable'])->pluck('to_class_id')->filter()->map(fn ($id): int => (int) $id)->unique()->sort()->values();
            $lockedClasses = $targetClassIds->isNotEmpty()
                ? Classes::query()->whereIn('id', $targetClassIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            foreach ($preview['movable'] as $move) {
                $se = SubjectEnrollment::query()->find($move['subject_enrollment_id']);
                if (! $se instanceof SubjectEnrollment) {
                    continue;
                }

                $oldClassId = $se->class_id;
                $newClassId = (int) $move['to_class_id'];
                $targetClass = $lockedClasses->get($newClassId);

                if ($targetClass instanceof Classes && $targetClass->maximum_slots > 0 && $oldClassId !== $newClassId) {
                    $activeSeats = ClassEnrollment::query()
                        ->where('class_id', $newClassId)
                        ->where('student_id', '!=', $enrollment->student_id)
                        ->activeSeat()
                        ->count();
                    if (! $forceOverload && $activeSeats >= $targetClass->maximum_slots) {
                        throw new RuntimeException("Section {$targetClass->section} filled up before transfer completed.");
                    }
                }

                $oldClassEnrollment = ($oldClassId && $oldClassId !== $newClassId)
                    ? ClassEnrollment::query()
                        ->where('student_id', $enrollment->student_id)
                        ->where('class_id', $oldClassId)
                        ->first()
                    : null;

                $existingTargetEnrollment = ClassEnrollment::query()
                    ->withTrashed()
                    ->where('student_id', $enrollment->student_id)
                    ->where('class_id', $newClassId)
                    ->first();

                if ($oldClassEnrollment instanceof ClassEnrollment && ! $existingTargetEnrollment instanceof ClassEnrollment) {
                    // Move the existing ClassEnrollment in-place so mid-term grades and metadata are preserved.
                    $oldClassEnrollment->class_id = $newClassId;
                    $oldClassEnrollment->status = true;
                    $oldClassEnrollment->enrollment_status = ClassEnrollment::STATUS_ENROLLED;
                    $oldClassEnrollment->save();

                    ClassAttendanceRecord::query()
                        ->where('class_enrollment_id', $oldClassEnrollment->id)
                        ->update(['class_id' => $newClassId]);
                } else {
                    $newClassEnrollment = $existingTargetEnrollment ?? new ClassEnrollment([
                        'student_id' => $enrollment->student_id,
                        'class_id' => $newClassId,
                    ]);
                    if ($newClassEnrollment->trashed()) {
                        $newClassEnrollment->restore();
                    }
                    if ($oldClassEnrollment instanceof ClassEnrollment) {
                        foreach ([
                            'prelim_grade',
                            'midterm_grade',
                            'finals_grade',
                            'total_average',
                            'grade_symbol',
                            'grade_outcome',
                            'grade_quality_points',
                            'grading_policy_version_id',
                            'is_grades_finalized',
                            'is_grades_verified',
                            'term_submitted',
                        ] as $gradeField) {
                            if ($oldClassEnrollment->{$gradeField} !== null && $newClassEnrollment->{$gradeField} === null) {
                                $newClassEnrollment->{$gradeField} = $oldClassEnrollment->{$gradeField};
                            }
                        }
                    }
                    $newClassEnrollment->status = true;
                    $newClassEnrollment->enrollment_status = ClassEnrollment::STATUS_ENROLLED;
                    $newClassEnrollment->save();

                    if ($oldClassEnrollment instanceof ClassEnrollment) {
                        ClassAttendanceRecord::query()
                            ->where('class_enrollment_id', $oldClassEnrollment->id)
                            ->update([
                                'class_id' => $newClassId,
                                'class_enrollment_id' => $newClassEnrollment->id,
                            ]);
                        $oldClassEnrollment->delete();
                    }
                }

                $se->forceFill([
                    'class_id' => $newClassId,
                    'section' => (string) $move['to_section'],
                ])->saveQuietly();

                EnrollmentClassWaitlist::query()
                    ->where('student_enrollment_id', $enrollment->id)
                    ->where('subject_enrollment_id', $se->id)
                    ->where('status', EnrollmentClassWaitlist::StatusWaiting)
                    ->update([
                        'status' => EnrollmentClassWaitlist::StatusPromoted,
                        'promoted_class_id' => $newClassId,
                        'promoted_by' => $actor->id,
                        'promoted_at' => now(),
                    ]);

                $reassigned++;
            }

            $tuitionTotal = (float) ($enrollment->studentTuition?->overall_tuition ?? 0);

            return EnrollmentTransferLog::query()->create([
                'student_enrollment_id' => $enrollment->id,
                'student_id' => $enrollment->student_id,
                'transfer_type' => EnrollmentTransferLog::TypeSectionTransfer,
                'from_course_id' => $enrollment->course_id,
                'to_course_id' => $enrollment->course_id,
                'from_section' => $fromSection,
                'to_section' => mb_trim($targetSection),
                'credited_subjects_count' => 0,
                'reassigned_classes_count' => $reassigned,
                'unmatched_subjects_count' => $preview['unmatched_count'] + $preview['full_count'],
                'previous_tuition_total' => $tuitionTotal,
                'new_tuition_total' => $tuitionTotal,
                'fee_delta' => 0,
                'details' => [
                    'moved' => $preview['movable'],
                    'unmatched' => $preview['unmatched'],
                    'full' => $preview['full'],
                ],
                'reason' => mb_trim($reason),
                'performed_by' => $actor->id,
            ]);
        });
    }

    /**
     * Preview shifting an enrollment to another program, showing credited overlaps, resolved fee policy, and tuition delta.
     *
     * @return array<string, mixed>
     */
    public function previewProgramShift(
        StudentEnrollment $enrollment,
        int $targetCourseId,
        ?int $targetYearLevel = null,
        bool $reconcileCurriculum = true,
        ?int $feeScheduleVersionId = null,
        ?float $approvedMiscellaneousFee = null,
        ?float $approvedOverallTotal = null,
    ): array {
        $targetCourse = Course::query()->findOrFail($targetCourseId);
        $yearLevel = $targetYearLevel ?? (int) ($enrollment->academic_year ?? 1);

        $plan = $this->planProgramShift(
            enrollment: $enrollment,
            targetCourse: $targetCourse,
            yearLevel: $yearLevel,
            reconcileCurriculum: $reconcileCurriculum,
            feeScheduleVersionId: $feeScheduleVersionId,
            approvedMiscellaneousFee: $approvedMiscellaneousFee,
            approvedOverallTotal: $approvedOverallTotal,
        );

        return $plan['preview'];
    }

    /**
     * Atomically shift a student enrollment to a new program, crediting overlaps and reconciling fees under the target policy.
     */
    public function executeProgramShift(
        StudentEnrollment $enrollment,
        int $targetCourseId,
        string $reason,
        User $actor,
        ?int $targetYearLevel = null,
        ?string $targetSection = null,
        bool $reconcileCurriculum = true,
        bool $forceOverload = false,
        bool $confirmGradeLoss = false,
        ?int $feeScheduleVersionId = null,
        ?float $approvedMiscellaneousFee = null,
        ?float $approvedOverallTotal = null,
        ?float $expectedNewTuitionTotal = null,
        bool $confirmFeeChange = false,
    ): EnrollmentTransferLog {
        if (in_array($enrollment->terminal_outcome, [EnrollmentCancellationService::OUTCOME, 'rejected'], true) || $enrollment->trashed()) {
            throw new RuntimeException('Cannot shift programs on a cancelled, rejected, or trashed enrollment.');
        }

        $targetCourse = Course::query()->findOrFail($targetCourseId);
        $yearLevel = $targetYearLevel ?? (int) ($enrollment->academic_year ?? 1);

        return DB::transaction(function () use (
            $enrollment,
            $targetCourse,
            $yearLevel,
            $targetSection,
            $reconcileCurriculum,
            $forceOverload,
            $confirmGradeLoss,
            $feeScheduleVersionId,
            $approvedMiscellaneousFee,
            $approvedOverallTotal,
            $expectedNewTuitionTotal,
            $confirmFeeChange,
            $reason,
            $actor,
        ): EnrollmentTransferLog {
            StudentEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->first();
            $enrollment->load(['course', 'student', 'policySnapshot', 'subjectsEnrolled.subject', 'additionalFees']);
            $tuition = StudentTuition::query()
                ->where('enrollment_id', $enrollment->id)
                ->lockForUpdate()
                ->first();

            $plan = $this->planProgramShift(
                enrollment: $enrollment,
                targetCourse: $targetCourse,
                yearLevel: $yearLevel,
                reconcileCurriculum: $reconcileCurriculum,
                feeScheduleVersionId: $feeScheduleVersionId,
                approvedMiscellaneousFee: $approvedMiscellaneousFee,
                approvedOverallTotal: $approvedOverallTotal,
                actor: $actor,
                lockedTuition: $tuition,
            );

            $preview = $plan['preview'];
            $fromCourseId = $enrollment->course_id;
            $previousTotal = (float) $preview['previous_tuition_total'];

            if ($reconcileCurriculum && $tuition instanceof StudentTuition && $plan['effective_miscellaneous_fee'] === null) {
                throw new RuntimeException('Miscellaneous fee is not configured for the target program or enrollment policy. Configure an explicit fee or provide an approved miscellaneous fee override before shifting programs.');
            }

            if ($expectedNewTuitionTotal !== null) {
                $recalculatedTotal = $preview['new_tuition_total'];
                if ($recalculatedTotal === null || abs((float) $recalculatedTotal - round($expectedNewTuitionTotal, 2)) > 0.005) {
                    throw new RuntimeException(sprintf(
                        'Program shift tuition preview is stale (expected %s, recalculated %s). Refresh the preview before shifting programs.',
                        number_format($expectedNewTuitionTotal, 2),
                        $recalculatedTotal !== null ? number_format((float) $recalculatedTotal, 2) : 'unconfigured',
                    ));
                }
            }

            if ((bool) $preview['requires_fee_change_approval'] && ! $confirmFeeChange && $approvedOverallTotal === null) {
                throw new RuntimeException('This program shift changes the student tuition total. Confirm the fee change or provide an approved overall tuition total to proceed.');
            }

            if ($reconcileCurriculum && ! $confirmGradeLoss) {
                foreach ($preview['dropped_subjects'] as $dropped) {
                    $se = SubjectEnrollment::query()->find($dropped['subject_enrollment_id']);
                    if (! $se instanceof SubjectEnrollment) {
                        continue;
                    }
                    $hasGrade = $se->grade !== null
                        || ($se->class_id !== null && ClassEnrollment::query()
                            ->where('student_id', $enrollment->student_id)
                            ->where('class_id', $se->class_id)
                            ->where(function ($query): void {
                                $query->whereNotNull('prelim_grade')
                                    ->orWhereNotNull('midterm_grade')
                                    ->orWhereNotNull('finals_grade')
                                    ->orWhereNotNull('total_average');
                            })
                            ->exists());
                    if ($hasGrade) {
                        throw new RuntimeException('Cannot drop graded subjects during a program shift without explicit grade-loss confirmation.');
                    }
                }
            }

            $policyPlan = $plan['policy_plan'];
            $previousPolicySnapshotId = $policyPlan['previous_policy_snapshot_id'];
            $newPolicySnapshotId = $previousPolicySnapshotId;

            if ($reconcileCurriculum && is_array($policyPlan['snapshot_configuration'])) {
                $newSnapshot = $this->persistPolicySnapshot(
                    schemaVersion: (int) $policyPlan['schema_version'],
                    checksum: (string) $policyPlan['snapshot_checksum'],
                    configuration: $policyPlan['snapshot_configuration'],
                    sourceVersionIds: $policyPlan['source_version_ids'],
                );
                $newPolicySnapshotId = $newSnapshot->id;
            }

            // Update enrollment & student course (preserve workflow_runtime; pin new snapshot when reconciling)
            $enrollmentUpdates = [
                'course_id' => $targetCourse->id,
                'academic_year' => $yearLevel,
            ];
            if ($reconcileCurriculum && $newPolicySnapshotId !== null) {
                $enrollmentUpdates['enrollment_policy_snapshot_id'] = $newPolicySnapshotId;
            }
            $enrollment->forceFill($enrollmentUpdates)->save();

            if ($enrollment->student) {
                $enrollment->student->forceFill([
                    'course_id' => $targetCourse->id,
                    'academic_year' => $yearLevel,
                ])->save();
            }

            $reassignedClasses = 0;
            $finalBalance = $preview['new_balance'];
            $finalCredit = $preview['credit'];
            $finalPaymentStatus = $preview['payment_status'];

            if ($reconcileCurriculum) {
                // 1. Drop non-overlapping subject enrollments & class seats
                foreach ($preview['dropped_subjects'] as $dropped) {
                    $se = SubjectEnrollment::query()->find($dropped['subject_enrollment_id']);
                    if (! $se instanceof SubjectEnrollment) {
                        continue;
                    }
                    $oldClassId = $se->class_id;
                    $se->delete();
                    if ($oldClassId) {
                        ClassEnrollment::query()
                            ->where('student_id', $enrollment->student_id)
                            ->where('class_id', $oldClassId)
                            ->delete();
                    }
                }

                // 2. Credit/map overlapping subjects using shared planner fees while preserving modular/excluded flags
                foreach ($plan['credited_plan'] as $credited) {
                    $se = SubjectEnrollment::query()->find($credited['from_subject_enrollment_id']);
                    if (! $se instanceof SubjectEnrollment) {
                        continue;
                    }
                    $se->forceFill([
                        'subject_id' => $credited['to_subject_id'],
                        'academic_year' => $yearLevel,
                        'enrolled_lecture_units' => $credited['lecture_units'],
                        'enrolled_laboratory_units' => $credited['laboratory_units'],
                        'lecture_fee' => $credited['raw_lecture_fee'],
                        'laboratory_fee' => $credited['raw_laboratory_fee'],
                        'is_modular' => $credited['is_modular'],
                        'exclude_from_tuition' => $credited['exclude_from_tuition'],
                    ])->saveQuietly();
                }

                // 3. Add missing target curriculum subjects & assign classes if open
                $termClasses = Classes::query()
                    ->where('school_year', $enrollment->school_year)
                    ->where('semester', $enrollment->semester)
                    ->withCount(['class_enrollments' => fn ($query) => $query->activeSeat()])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($plan['added_plan'] as $added) {
                    /** @var Subject $tgtSubject */
                    $tgtSubject = $added['subject'];
                    $matchedClass = $this->findClassForSubject($termClasses, $tgtSubject, $targetSection, $forceOverload);

                    $enrollment->subjectsEnrolled()->create([
                        'subject_id' => $tgtSubject->id,
                        'class_id' => $matchedClass?->id,
                        'section' => $matchedClass?->section,
                        'student_id' => $enrollment->student_id,
                        'academic_year' => $yearLevel,
                        'school_year' => $enrollment->school_year,
                        'semester' => $enrollment->semester,
                        'enrolled_lecture_units' => $added['lecture_units'],
                        'enrolled_laboratory_units' => $added['laboratory_units'],
                        'lecture_fee' => $added['raw_lecture_fee'],
                        'laboratory_fee' => $added['raw_laboratory_fee'],
                        'is_modular' => false,
                        'exclude_from_tuition' => false,
                    ]);

                    if ($matchedClass instanceof Classes) {
                        $ce = ClassEnrollment::query()->withTrashed()->firstOrNew([
                            'student_id' => $enrollment->student_id,
                            'class_id' => $matchedClass->id,
                        ]);
                        if ($ce->trashed()) {
                            $ce->restore();
                        }
                        $ce->status = true;
                        $ce->enrollment_status = ClassEnrollment::STATUS_ENROLLED;
                        $ce->save();
                        $reassignedClasses++;
                    }
                }

                // 4. Persist tuition atomically using precomputed preserved attributes & sync balance
                if ($tuition instanceof StudentTuition && is_array($plan['tuition_attributes'])) {
                    $tuition->forceFill($plan['tuition_attributes'])->save();

                    if ($plan['uses_recorded_paid']) {
                        $synced = $this->billingService->syncTuitionBalance($tuition->refresh());
                        $position = $this->billingService->accountPosition($synced);
                        $newTotal = round((float) $synced->overall_tuition, 2);
                        $finalBalance = round((float) $synced->total_balance, 2);
                        $finalCredit = round($position['credit'], 2);
                        $finalPaymentStatus = (string) $synced->status;
                    } else {
                        if (! $plan['is_revision_frozen']) {
                            $impliedPaid = round((float) ($preview['already_paid'] ?? 0.0), 2);
                            $tuitionUpdates = [
                                'total_balance' => (float) $preview['new_balance'],
                                'status' => (string) $preview['payment_status'],
                            ];
                            if ($impliedPaid > 0.0) {
                                $tuitionUpdates['paid'] = max((float) ($tuition->getRawOriginal('paid') ?? 0.0), $impliedPaid);
                                if ($tuition->getRawOriginal('paid_transaction_baseline') === null) {
                                    $tuitionUpdates['paid_transaction_baseline'] = $this->billingService->verifiedPaid($tuition);
                                }
                            }
                            $tuition->forceFill($tuitionUpdates)->save();
                        }
                        $tuition->refresh();
                        $newTotal = round((float) $tuition->overall_tuition, 2);
                        $finalBalance = round((float) $tuition->total_balance, 2);
                        $finalCredit = (float) ($preview['credit'] ?? 0.0);
                        $finalPaymentStatus = (string) $tuition->status;
                    }
                } else {
                    $newTotal = 0.0;
                    $finalBalance = null;
                    $finalCredit = null;
                    $finalPaymentStatus = null;
                }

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
            } else {
                $newTotal = $previousTotal;
            }

            $feeDelta = round($newTotal - $previousTotal, 2);

            return EnrollmentTransferLog::query()->create([
                'student_enrollment_id' => $enrollment->id,
                'student_id' => $enrollment->student_id,
                'transfer_type' => EnrollmentTransferLog::TypeProgramShift,
                'from_course_id' => $fromCourseId,
                'to_course_id' => $targetCourse->id,
                'from_section' => null,
                'to_section' => $targetSection,
                'credited_subjects_count' => count($preview['credited_subjects']),
                'reassigned_classes_count' => $reassignedClasses,
                'unmatched_subjects_count' => $reconcileCurriculum
                    ? max(0, count($preview['added_subjects']) - $reassignedClasses)
                    : 0,
                'previous_tuition_total' => $previousTotal,
                'new_tuition_total' => $newTotal,
                'fee_delta' => $feeDelta,
                'details' => [
                    'reconcile_curriculum' => $reconcileCurriculum,
                    'credited' => $preview['credited_subjects'],
                    'added' => $preview['added_subjects'],
                    'dropped' => $preview['dropped_subjects'],
                    'previous_policy_snapshot_id' => $previousPolicySnapshotId,
                    'new_policy_snapshot_id' => $newPolicySnapshotId,
                    'policy' => [
                        ...$preview['policy'],
                        'previous_policy_snapshot_id' => $previousPolicySnapshotId,
                        'new_policy_snapshot_id' => $newPolicySnapshotId,
                    ],
                    'assessment' => [
                        ...$preview['assessment'],
                        'overall_tuition' => $newTotal,
                        'new_balance' => $finalBalance,
                        'credit' => $finalCredit,
                        'payment_status' => $finalPaymentStatus,
                    ],
                    'overrides' => [
                        ...$preview['overrides'],
                        'confirm_fee_change' => $confirmFeeChange,
                        'expected_new_tuition_total' => $expectedNewTuitionTotal !== null ? round($expectedNewTuitionTotal, 2) : null,
                    ],
                ],
                'reason' => mb_trim($reason),
                'performed_by' => $actor->id,
            ]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function serialize(EnrollmentTransferLog $log): array
    {
        return [
            'id' => $log->id,
            'transfer_type' => $log->transfer_type,
            'from_course' => $log->fromCourse?->code,
            'to_course' => $log->toCourse?->code,
            'from_section' => $log->from_section,
            'to_section' => $log->to_section,
            'credited_subjects_count' => (int) $log->credited_subjects_count,
            'reassigned_classes_count' => (int) $log->reassigned_classes_count,
            'unmatched_subjects_count' => (int) $log->unmatched_subjects_count,
            'previous_tuition_total' => round((float) $log->previous_tuition_total, 2),
            'new_tuition_total' => round((float) $log->new_tuition_total, 2),
            'fee_delta' => round((float) $log->fee_delta, 2),
            'details' => $log->details,
            'reason' => $log->reason,
            'performed_by' => $log->performedBy?->name ?? 'Administrator',
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }

    /**
     * Shared planner for both previewProgramShift() and executeProgramShift() so previewed
     * breakdowns and persisted assessments/logs are always identical.
     *
     * @return array<string, mixed>
     */
    private function planProgramShift(
        StudentEnrollment $enrollment,
        Course $targetCourse,
        int $yearLevel,
        bool $reconcileCurriculum = true,
        ?int $feeScheduleVersionId = null,
        ?float $approvedMiscellaneousFee = null,
        ?float $approvedOverallTotal = null,
        ?User $actor = null,
        ?StudentTuition $lockedTuition = null,
    ): array {
        if ((int) $targetCourse->id === (int) $enrollment->course_id) {
            throw new RuntimeException('Select a different target program to perform a program shift.');
        }

        if ($approvedMiscellaneousFee !== null && $approvedMiscellaneousFee < 0) {
            throw new RuntimeException('Approved miscellaneous fee cannot be negative.');
        }

        if ($approvedOverallTotal !== null && $approvedOverallTotal < 0) {
            throw new RuntimeException('Approved overall tuition total cannot be negative.');
        }

        $enrollment->loadMissing(['course', 'student', 'policySnapshot', 'subjectsEnrolled.subject', 'studentTuition', 'additionalFees']);
        $tuition = $lockedTuition ?? $enrollment->studentTuition;

        $feeSchedule = $this->resolveTargetFeeSchedule($enrollment, $targetCourse, $yearLevel, $feeScheduleVersionId);
        $policyPlan = $this->resolveTargetPolicy($enrollment, $targetCourse, $yearLevel, $feeSchedule, $actor);
        $billingConfig = $policyPlan['billing_configuration'];

        $previousTotal = $tuition instanceof StudentTuition ? round((float) $tuition->overall_tuition, 2) : 0.0;
        $previousBalance = $tuition instanceof StudentTuition ? round((float) $tuition->total_balance, 2) : 0.0;
        $isRevisionFrozen = $tuition instanceof StudentTuition && $tuition->active_revision_id !== null;
        $existingAdjustment = $tuition instanceof StudentTuition ? round((float) ($tuition->assessment_adjustment ?? 0), 2) : 0.0;
        $discountPercentage = $tuition instanceof StudentTuition ? (int) ($tuition->discount ?? 0) : 0;
        $additionalFeesTotal = round((float) $enrollment->additionalFees->sum('amount'), 2);

        $impliedPaid = $tuition instanceof StudentTuition
            ? max(0.0, round($previousTotal - $previousBalance, 2))
            : 0.0;
        $recordedPaid = $tuition instanceof StudentTuition
            ? round($this->billingService->totalPaid($tuition), 2)
            : 0.0;
        $usesRecordedPaid = $recordedPaid > 0.0;
        $alreadyPaid = $usesRecordedPaid ? $recordedPaid : $impliedPaid;

        if ($approvedOverallTotal !== null) {
            if (! (bool) ($billingConfig['allow_overall_override'] ?? true)) {
                throw new RuntimeException('Overall tuition override is not allowed by the target enrollment fee policy.');
            }
            if ($isRevisionFrozen) {
                throw new RuntimeException('Cannot apply an overall tuition override while an approved Finance assessment revision is frozen.');
            }
        }

        $configuredTargetMisc = $feeSchedule instanceof FeeScheduleVersion
            ? round((float) $feeSchedule->miscellaneous_fee, 2)
            : EnrollmentFeeCalculator::resolveMiscellaneousFee($billingConfig, $targetCourse->getMiscellaneousFee());
        $effectiveMisc = $approvedMiscellaneousFee !== null
            ? round($approvedMiscellaneousFee, 2)
            : $configuredTargetMisc;

        $discountScope = (string) ($billingConfig['discount_scope'] ?? 'lecture_only');
        $policySummary = [
            'workflow_runtime' => $policyPlan['workflow_runtime'],
            'previous_policy_snapshot_id' => $policyPlan['previous_policy_snapshot_id'],
            'resolved_from_published_policy' => $policyPlan['resolved_from_published_policy'],
            'policy_checksum' => $policyPlan['snapshot_checksum'],
            'source_version_ids' => $policyPlan['source_version_ids'],
            'source_layers' => $policyPlan['source_layers'],
            'fee_schedule_version_id' => $feeSchedule?->id,
            'fee_schedule_version' => $feeSchedule instanceof FeeScheduleVersion ? [
                'id' => $feeSchedule->id,
                'version' => (int) $feeSchedule->version,
                'academic_year' => $feeSchedule->academic_year,
                'school_year' => $feeSchedule->school_year,
                'semester' => (int) $feeSchedule->semester,
            ] : null,
            'lecture_rate_per_unit' => (float) ($billingConfig['course_lecture_rate_per_unit'] ?? 0),
            'laboratory_rate_per_unit' => (float) ($billingConfig['course_laboratory_rate_per_unit'] ?? 0),
            'lecture_fee_basis' => (string) ($billingConfig['lecture_fee_basis'] ?? 'combined_units'),
            'laboratory_fee_basis' => (string) ($billingConfig['laboratory_fee_basis'] ?? 'flat_subject'),
            'nstp_code_marker' => (string) ($billingConfig['nstp_code_marker'] ?? 'NSTP'),
            'nstp_lecture_multiplier' => (float) ($billingConfig['nstp_lecture_multiplier'] ?? 0.5),
            'modular_fee' => (float) ($billingConfig['modular_fee'] ?? 2400.0),
            'modular_laboratory_multiplier' => (float) ($billingConfig['modular_laboratory_multiplier'] ?? 1.0),
            'discount_scope' => $discountScope,
            'allow_overall_override' => (bool) ($billingConfig['allow_overall_override'] ?? true),
        ];

        $overridesSummary = [
            'fee_schedule_version_id' => $feeScheduleVersionId,
            'approved_miscellaneous_fee' => $approvedMiscellaneousFee !== null ? round($approvedMiscellaneousFee, 2) : null,
            'approved_overall_total' => $approvedOverallTotal !== null ? round($approvedOverallTotal, 2) : null,
        ];

        if (! $reconcileCurriculum) {
            $unchangedCredit = max(0.0, round($alreadyPaid - $previousTotal, 2));
            $unchangedStatus = $tuition instanceof StudentTuition
                ? ($usesRecordedPaid
                    ? $this->billingService->paymentStatus($tuition, $alreadyPaid)
                    : (string) ($tuition->status ?: ($previousBalance <= 0.009 ? 'Paid' : ($alreadyPaid > 0.0 ? 'Downpayment' : 'Pending'))))
                : 'Pending';

            $assessmentSummary = [
                'gross_lecture' => $tuition instanceof StudentTuition ? round((float) ($tuition->gross_lecture ?? $tuition->total_lectures ?? 0), 2) : 0.0,
                'discount_percentage' => $discountPercentage,
                'discount_amount' => 0.0,
                'discounted_lecture' => $tuition instanceof StudentTuition ? round((float) ($tuition->total_lectures ?? 0), 2) : 0.0,
                'laboratory' => $tuition instanceof StudentTuition ? round((float) ($tuition->total_laboratory ?? 0), 2) : 0.0,
                'modular' => $tuition instanceof StudentTuition
                    ? max(0.0, round((float) $tuition->total_tuition - (float) $tuition->total_lectures - (float) $tuition->total_laboratory, 2))
                    : 0.0,
                'total_tuition' => $tuition instanceof StudentTuition ? round((float) ($tuition->total_tuition ?? 0), 2) : 0.0,
                'miscellaneous' => $tuition instanceof StudentTuition ? round((float) ($tuition->total_miscelaneous_fees ?? 0), 2) : null,
                'additional_fees' => $additionalFeesTotal,
                'calculated_total' => $previousTotal,
                'assessment_adjustment' => $existingAdjustment,
                'overall_tuition' => $previousTotal,
                'already_paid' => $alreadyPaid,
                'previous_balance' => $previousBalance,
                'new_balance' => $previousBalance,
                'credit' => $unchangedCredit,
                'payment_status' => $unchangedStatus,
                'is_revision_frozen' => $isRevisionFrozen,
                'needs_finance_review' => $tuition instanceof StudentTuition ? (bool) ($tuition->needs_finance_review ?? false) : false,
            ];

            return [
                'preview' => [
                    'transfer_type' => EnrollmentTransferLog::TypeProgramShift,
                    'reconcile_curriculum' => false,
                    'from_course' => [
                        'id' => $enrollment->course?->id,
                        'code' => $enrollment->course?->code,
                        'title' => $enrollment->course?->title,
                    ],
                    'to_course' => [
                        'id' => $targetCourse->id,
                        'code' => $targetCourse->code,
                        'title' => $targetCourse->title,
                    ],
                    'target_year_level' => $yearLevel,
                    'credited_subjects' => [],
                    'added_subjects' => [],
                    'dropped_subjects' => [],
                    'target_miscellaneous_fee' => $effectiveMisc,
                    'miscellaneous_fee_configured' => $effectiveMisc !== null,
                    'missing_configuration' => [],
                    'previous_tuition_total' => $previousTotal,
                    'new_tuition_total' => $previousTotal,
                    'fee_delta' => 0.0,
                    'requires_fee_change_approval' => false,
                    'is_revision_frozen' => $isRevisionFrozen,
                    'needs_finance_review' => (bool) $assessmentSummary['needs_finance_review'],
                    'already_paid' => $alreadyPaid,
                    'previous_balance' => $previousBalance,
                    'new_balance' => $previousBalance,
                    'credit' => $unchangedCredit,
                    'payment_status' => $unchangedStatus,
                    'policy' => $policySummary,
                    'assessment' => $assessmentSummary,
                    'overrides' => $overridesSummary,
                ],
                'policy_plan' => $policyPlan,
                'effective_miscellaneous_fee' => $effectiveMisc,
                'credited_plan' => [],
                'added_plan' => [],
                'tuition_attributes' => null,
                'uses_recorded_paid' => $usesRecordedPaid,
                'is_revision_frozen' => $isRevisionFrozen,
            ];
        }

        $targetSubjects = Subject::query()
            ->where('course_id', $targetCourse->id)
            ->where('academic_year', $yearLevel)
            ->where('semester', $enrollment->semester)
            ->orderBy('code')
            ->get();

        $currentEnrolled = $enrollment->subjectsEnrolled;

        $credited = [];
        $creditedPlan = [];
        $added = [];
        $addedPlan = [];
        $matchedCurrentIds = [];

        $grossLecture = 0.0;
        $laboratory = 0.0;
        $modular = 0.0;

        foreach ($targetSubjects as $targetSubject) {
            $overlap = $currentEnrolled->first(function (SubjectEnrollment $se) use ($targetSubject, $matchedCurrentIds): bool {
                if (in_array($se->id, $matchedCurrentIds, true)) {
                    return false;
                }

                $currCode = mb_strtolower(mb_trim((string) ($se->subject?->code ?? '')));
                $currTitle = mb_strtolower(mb_trim((string) ($se->subject?->title ?? '')));
                $tgtCode = mb_strtolower(mb_trim((string) $targetSubject->code));
                $tgtTitle = mb_strtolower(mb_trim((string) $targetSubject->title));

                return ($currCode !== '' && $currCode === $tgtCode) || ($currTitle !== '' && $currTitle === $tgtTitle);
            });

            $lecUnits = (int) ($targetSubject->lecture ?? 0);
            $labUnits = (int) ($targetSubject->laboratory ?? 0);

            if ($overlap instanceof SubjectEnrollment) {
                $matchedCurrentIds[] = $overlap->id;
                $isModular = (bool) $overlap->is_modular;
                $excludeFromTuition = (bool) $overlap->exclude_from_tuition;

                $computedFees = $this->feeCalculator->subject(
                    $targetSubject->toArray(),
                    $billingConfig,
                    $isModular,
                    [
                        'enrolled_lecture_units' => $lecUnits,
                        'enrolled_laboratory_units' => $labUnits,
                    ],
                );

                $effectiveLec = $excludeFromTuition ? 0.0 : $computedFees['lecture_fee'];
                $effectiveLab = $excludeFromTuition ? 0.0 : $computedFees['laboratory_fee'];
                $effectiveMod = $excludeFromTuition ? 0.0 : $computedFees['modular_fee'];

                $grossLecture += $effectiveLec;
                $laboratory += $effectiveLab;
                $modular += $effectiveMod;

                $credited[] = [
                    'from_subject_enrollment_id' => $overlap->id,
                    'from_code' => $overlap->subject?->code,
                    'to_subject_id' => $targetSubject->id,
                    'to_code' => $targetSubject->code,
                    'title' => $targetSubject->title,
                    'units' => $lecUnits + $labUnits,
                    'lecture_units' => $lecUnits,
                    'laboratory_units' => $labUnits,
                    'is_modular' => $isModular,
                    'exclude_from_tuition' => $excludeFromTuition,
                    'lecture_fee' => $effectiveLec,
                    'laboratory_fee' => $effectiveLab,
                    'modular_fee' => $effectiveMod,
                ];

                $creditedPlan[] = [
                    'from_subject_enrollment_id' => $overlap->id,
                    'to_subject_id' => $targetSubject->id,
                    'lecture_units' => $lecUnits,
                    'laboratory_units' => $labUnits,
                    'raw_lecture_fee' => $computedFees['lecture_fee'],
                    'raw_laboratory_fee' => $computedFees['laboratory_fee'],
                    'is_modular' => $isModular,
                    'exclude_from_tuition' => $excludeFromTuition,
                ];
            } else {
                $computedFees = $this->feeCalculator->subject(
                    $targetSubject->toArray(),
                    $billingConfig,
                    false,
                    [
                        'enrolled_lecture_units' => $lecUnits,
                        'enrolled_laboratory_units' => $labUnits,
                    ],
                );

                $grossLecture += $computedFees['lecture_fee'];
                $laboratory += $computedFees['laboratory_fee'];
                $modular += $computedFees['modular_fee'];

                $added[] = [
                    'subject_id' => $targetSubject->id,
                    'code' => $targetSubject->code,
                    'title' => $targetSubject->title,
                    'units' => $lecUnits + $labUnits,
                    'lecture_units' => $lecUnits,
                    'laboratory_units' => $labUnits,
                    'lecture_fee' => $computedFees['lecture_fee'],
                    'laboratory_fee' => $computedFees['laboratory_fee'],
                    'modular_fee' => $computedFees['modular_fee'],
                ];

                $addedPlan[] = [
                    'subject' => $targetSubject,
                    'lecture_units' => $lecUnits,
                    'laboratory_units' => $labUnits,
                    'raw_lecture_fee' => $computedFees['lecture_fee'],
                    'raw_laboratory_fee' => $computedFees['laboratory_fee'],
                ];
            }
        }

        $dropped = $currentEnrolled
            ->filter(fn (SubjectEnrollment $se): bool => ! in_array($se->id, $matchedCurrentIds, true))
            ->map(fn (SubjectEnrollment $se): array => [
                'subject_enrollment_id' => $se->id,
                'code' => $se->subject?->code ?? 'Subject',
                'title' => $se->subject?->title ?? 'Untitled',
                'units' => (int) ($se->enrolled_lecture_units ?? $se->subject?->lecture ?? 0) + (int) ($se->enrolled_laboratory_units ?? $se->subject?->laboratory ?? 0),
            ])
            ->values()
            ->all();

        $grossLecture = round($grossLecture, 2);
        $laboratory = round($laboratory, 2);
        $modular = round($modular, 2);

        $tuitionAttributes = null;
        $needsFinanceReview = false;

        if ($effectiveMisc === null) {
            $discounted = (new EnrollmentDiscountCalculation)->calculate($grossLecture, $laboratory, $discountPercentage, $discountScope);
            $newTotal = null;
            $feeDelta = null;
            $newBalance = null;
            $credit = null;
            $paymentStatus = null;
            $requiresFeeChangeApproval = false;

            $assessmentSummary = [
                'gross_lecture' => $grossLecture,
                'discount_percentage' => $discountPercentage,
                'discount_amount' => $discounted['amount'],
                'discounted_lecture' => $discounted['lecture'],
                'laboratory' => $discounted['laboratory'],
                'modular' => $modular,
                'total_tuition' => round($discounted['lecture'] + $discounted['laboratory'] + $modular, 2),
                'miscellaneous' => null,
                'additional_fees' => $additionalFeesTotal,
                'calculated_total' => null,
                'assessment_adjustment' => $existingAdjustment,
                'overall_tuition' => null,
                'already_paid' => $alreadyPaid,
                'previous_balance' => $previousBalance,
                'new_balance' => null,
                'credit' => null,
                'payment_status' => null,
                'is_revision_frozen' => $isRevisionFrozen,
                'needs_finance_review' => $tuition instanceof StudentTuition ? (bool) ($tuition->needs_finance_review ?? false) : false,
            ];
        } else {
            $components = $this->assessmentCalculation->calculateComponents(
                grossLecture: $grossLecture,
                laboratory: $laboratory,
                modular: $modular,
                miscellaneous: $effectiveMisc,
                additionalFees: $additionalFeesTotal,
                discountPercentage: $discountPercentage,
                totalFees: $approvedOverallTotal,
                discountScope: $discountScope,
            );

            $candidateAttributes = [
                'academic_year' => $yearLevel,
                'gross_lecture' => $components['gross_lecture'],
                'total_lectures' => $components['discounted_lecture'],
                'total_laboratory' => $components['laboratory'],
                'total_tuition' => $components['total_tuition'],
                'total_miscelaneous_fees' => $components['miscellaneous'],
                'overall_tuition' => $components['overall_tuition'],
                'total_balance' => $components['overall_tuition'],
            ];

            if ($approvedOverallTotal !== null) {
                $preserved = [
                    ...$candidateAttributes,
                    'assessment_adjustment' => $components['assessment_adjustment'],
                ];
            } else {
                $preserved = $this->tuitionAdjustmentRecalculation->preserveFinanceAdjustment($tuition, $candidateAttributes);
                if ($isRevisionFrozen && $tuition instanceof StudentTuition) {
                    $preserved['gross_lecture'] = $tuition->gross_lecture;
                }
            }

            $tuitionAttributes = $preserved;
            $newTotal = round((float) $preserved['overall_tuition'], 2);
            $needsFinanceReview = (bool) ($preserved['needs_finance_review'] ?? false);
            $feeDelta = round($newTotal - $previousTotal, 2);

            if ($isRevisionFrozen && ! $usesRecordedPaid && $tuition instanceof StudentTuition) {
                $newBalance = round((float) $tuition->total_balance, 2);
                $credit = max(0.0, round($alreadyPaid - $newTotal, 2));
                $paymentStatus = (string) ($tuition->status ?: ($newBalance <= 0.009 ? 'Paid' : ($alreadyPaid > 0.0 ? 'Downpayment' : 'Pending')));
            } else {
                $signedBalance = round($newTotal - $alreadyPaid, 2);
                $newBalance = max(0.0, $signedBalance);
                $credit = max(0.0, round(-$signedBalance, 2));
                $paymentStatus = $newBalance <= 0.009
                    ? 'Paid'
                    : ($alreadyPaid > 0.0 ? 'Downpayment' : 'Pending');
            }

            $requiresFeeChangeApproval = $tuition instanceof StudentTuition
                && ! $isRevisionFrozen
                && abs($newTotal - $previousTotal) > 0.005;

            $assessmentSummary = [
                'gross_lecture' => $isRevisionFrozen && $tuition instanceof StudentTuition
                    ? round((float) ($tuition->gross_lecture ?? $tuition->total_lectures ?? 0), 2)
                    : $components['gross_lecture'],
                'discount_percentage' => $isRevisionFrozen && $tuition instanceof StudentTuition
                    ? (int) ($tuition->discount ?? 0)
                    : $components['discount_percentage'],
                'discount_amount' => $isRevisionFrozen && $tuition instanceof StudentTuition
                    ? max(0.0, round((float) ($tuition->gross_lecture ?? $tuition->total_lectures ?? 0) - (float) $preserved['total_lectures'], 2))
                    : $components['discount_amount'],
                'discounted_lecture' => round((float) $preserved['total_lectures'], 2),
                'laboratory' => round((float) $preserved['total_laboratory'], 2),
                'modular' => $isRevisionFrozen && $tuition instanceof StudentTuition
                    ? max(0.0, round((float) $preserved['total_tuition'] - (float) $preserved['total_lectures'] - (float) $preserved['total_laboratory'], 2))
                    : $components['modular'],
                'total_tuition' => round((float) $preserved['total_tuition'], 2),
                'miscellaneous' => round((float) $preserved['total_miscelaneous_fees'], 2),
                'additional_fees' => $components['additional_fees'],
                'calculated_total' => $components['calculated_total'],
                'assessment_adjustment' => round((float) ($preserved['assessment_adjustment'] ?? $components['assessment_adjustment']), 2),
                'overall_tuition' => $newTotal,
                'already_paid' => $alreadyPaid,
                'previous_balance' => $previousBalance,
                'new_balance' => $newBalance,
                'credit' => $credit,
                'payment_status' => $paymentStatus,
                'is_revision_frozen' => $isRevisionFrozen,
                'needs_finance_review' => $needsFinanceReview,
            ];
        }

        return [
            'preview' => [
                'transfer_type' => EnrollmentTransferLog::TypeProgramShift,
                'reconcile_curriculum' => true,
                'from_course' => [
                    'id' => $enrollment->course?->id,
                    'code' => $enrollment->course?->code,
                    'title' => $enrollment->course?->title,
                ],
                'to_course' => [
                    'id' => $targetCourse->id,
                    'code' => $targetCourse->code,
                    'title' => $targetCourse->title,
                ],
                'target_year_level' => $yearLevel,
                'credited_subjects' => $credited,
                'added_subjects' => $added,
                'dropped_subjects' => $dropped,
                'target_miscellaneous_fee' => $effectiveMisc,
                'miscellaneous_fee_configured' => $effectiveMisc !== null,
                'missing_configuration' => $effectiveMisc === null ? ['target_course_miscellaneous_fee'] : [],
                'previous_tuition_total' => $previousTotal,
                'new_tuition_total' => $newTotal,
                'fee_delta' => $feeDelta,
                'requires_fee_change_approval' => $requiresFeeChangeApproval,
                'is_revision_frozen' => $isRevisionFrozen,
                'needs_finance_review' => $needsFinanceReview,
                'already_paid' => $alreadyPaid,
                'previous_balance' => $previousBalance,
                'new_balance' => $newBalance,
                'credit' => $credit,
                'payment_status' => $paymentStatus,
                'policy' => $policySummary,
                'assessment' => $assessmentSummary,
                'overrides' => $overridesSummary,
            ],
            'policy_plan' => $policyPlan,
            'effective_miscellaneous_fee' => $effectiveMisc,
            'credited_plan' => $creditedPlan,
            'added_plan' => $addedPlan,
            'tuition_attributes' => $tuitionAttributes,
            'uses_recorded_paid' => $usesRecordedPaid,
            'is_revision_frozen' => $isRevisionFrozen,
        ];
    }

    /**
     * Resolve target enrollment policy & billing configuration without mutating existing snapshots.
     *
     * @return array<string, mixed>
     */
    private function resolveTargetPolicy(
        StudentEnrollment $enrollment,
        Course $targetCourse,
        int $yearLevel,
        ?FeeScheduleVersion $feeSchedule,
        ?User $actor = null,
    ): array {
        $workflowRuntime = (string) ($enrollment->workflow_runtime ?: StudentEnrollment::WorkflowRuntimeLegacy);
        $previousSnapshotId = $enrollment->enrollment_policy_snapshot_id !== null
            ? (int) $enrollment->enrollment_policy_snapshot_id
            : null;

        if ($workflowRuntime !== StudentEnrollment::WorkflowRuntimePolicyV1) {
            $billingConfig = [
                ...EnrollmentFeeCalculator::Defaults,
                'discount_scope' => 'lecture_only',
                'allow_overall_override' => true,
                'course_lecture_rate_per_unit' => (float) ($targetCourse->lec_per_unit ?? 0),
                'course_laboratory_rate_per_unit' => (float) ($targetCourse->lab_per_unit ?? 0),
            ];

            $snapshotConfig = null;
            $snapshotChecksum = null;
            $sourceVersionIds = [];
            if ($feeSchedule instanceof FeeScheduleVersion) {
                $billingConfig = [
                    ...$billingConfig,
                    'course_lecture_rate_per_unit' => (float) $feeSchedule->lecture_rate_per_unit,
                    'course_laboratory_rate_per_unit' => (float) $feeSchedule->laboratory_rate_per_unit,
                    'course_miscellaneous_fee' => round((float) $feeSchedule->miscellaneous_fee, 2),
                    'modular_fee' => (float) $feeSchedule->modular_fee,
                    'nstp_lecture_multiplier' => (float) $feeSchedule->nstp_multiplier,
                    'modular_laboratory_multiplier' => (float) $feeSchedule->modular_lab_multiplier,
                ];
                $snapshotConfig = [
                    'billing' => [
                        'configuration' => $billingConfig,
                    ],
                ];
                $snapshotChecksum = hash('sha256', (string) json_encode($snapshotConfig, JSON_THROW_ON_ERROR));
                $sourceVersionIds = ['fee_schedule_version_id' => $feeSchedule->id];
            }

            return [
                'workflow_runtime' => $workflowRuntime,
                'is_policy_v1' => false,
                'previous_policy_snapshot_id' => $previousSnapshotId,
                'resolved_from_published_policy' => false,
                'schema_version' => EnrollmentPolicyCompiler::CurrentSchemaVersion,
                'source_version_ids' => $sourceVersionIds,
                'source_layers' => [],
                'snapshot_configuration' => $snapshotConfig,
                'snapshot_checksum' => $snapshotChecksum,
                'billing_configuration' => $billingConfig,
            ];
        }

        $existingSnapshot = $enrollment->policySnapshot;
        $baseContext = EnrollmentContext::fromEnrollment($enrollment, actor: $actor);
        $targetContext = new EnrollmentContext(
            schoolId: $baseContext->schoolId,
            studentType: $baseContext->studentType,
            courseId: $targetCourse->id,
            schoolYear: $enrollment->school_year,
            semester: $enrollment->semester !== null ? (int) $enrollment->semester : null,
            yearLevel: $yearLevel,
            channel: $baseContext->channel,
            enrollment: $enrollment,
            facts: $baseContext->facts,
            actor: $actor,
            pinnedPolicyConfiguration: $baseContext->pinnedPolicyConfiguration,
            student: $baseContext->student,
        );

        try {
            $compiled = $this->policyResolver->resolve($targetContext);
            $resolvedFromPublished = true;
            $schemaVersion = $compiled->schemaVersion;
            $sourceVersionIds = $compiled->sourceVersionIds;
            $sourceLayers = $compiled->sourceLayers;
            $configuration = $compiled->configuration;

            $currentStepKey = $enrollment->current_step_key;
            if (is_string($currentStepKey) && $currentStepKey !== '') {
                $hasCurrentStep = collect(data_get($configuration, 'workflow.steps', []))
                    ->contains(static fn (mixed $step): bool => is_array($step) && ($step['key'] ?? null) === $currentStepKey);
                if (! $hasCurrentStep && is_array(data_get($existingSnapshot?->configuration, 'workflow.steps'))) {
                    $configuration['workflow'] = $existingSnapshot->configuration['workflow'];
                }
            }
        } catch (ValidationException) {
            $resolvedFromPublished = false;
            $schemaVersion = (int) ($existingSnapshot?->schema_version ?? EnrollmentPolicyCompiler::CurrentSchemaVersion);
            $sourceVersionIds = is_array($existingSnapshot?->source_version_ids) ? $existingSnapshot->source_version_ids : [];
            $sourceLayers = [];
            $configuration = is_array($existingSnapshot?->configuration) ? $existingSnapshot->configuration : [];

            data_set($configuration, 'billing.configuration.course_lecture_rate_per_unit', null);
            data_set($configuration, 'billing.configuration.course_laboratory_rate_per_unit', null);
            data_set($configuration, 'billing.configuration.course_miscellaneous_fee', null);
        }

        if (data_get($configuration, 'billing.configuration.course_lecture_rate_per_unit') === null) {
            data_set($configuration, 'billing.configuration.course_lecture_rate_per_unit', (float) ($targetCourse->lec_per_unit ?? 0));
        }

        if (data_get($configuration, 'billing.configuration.course_laboratory_rate_per_unit') === null) {
            data_set($configuration, 'billing.configuration.course_laboratory_rate_per_unit', (float) ($targetCourse->lab_per_unit ?? 0));
        }

        if (data_get($configuration, 'billing.configuration.course_miscellaneous_fee') === null) {
            $resolvedMiscellaneous = data_get($configuration, 'billing.configuration.miscellaneous_fee_override')
                ?? $targetCourse->getMiscellaneousFee()
                ?? data_get($configuration, 'billing.configuration.miscellaneous_fee_fallback');
            if ($resolvedMiscellaneous !== null) {
                data_set($configuration, 'billing.configuration.course_miscellaneous_fee', round((float) $resolvedMiscellaneous, 2));
            }
        }

        if ($feeSchedule instanceof FeeScheduleVersion) {
            data_set($configuration, 'billing.configuration.course_lecture_rate_per_unit', (float) $feeSchedule->lecture_rate_per_unit);
            data_set($configuration, 'billing.configuration.course_laboratory_rate_per_unit', (float) $feeSchedule->laboratory_rate_per_unit);
            data_set($configuration, 'billing.configuration.course_miscellaneous_fee', round((float) $feeSchedule->miscellaneous_fee, 2));
            data_set($configuration, 'billing.configuration.miscellaneous_fee_override', null);
            data_set($configuration, 'billing.configuration.modular_fee', (float) $feeSchedule->modular_fee);
            data_set($configuration, 'billing.configuration.nstp_lecture_multiplier', (float) $feeSchedule->nstp_multiplier);
            data_set($configuration, 'billing.configuration.modular_laboratory_multiplier', (float) $feeSchedule->modular_lab_multiplier);
        }

        $snapshotChecksum = $this->policyCompiler->checksumConfiguration($configuration);
        $rawBilling = is_array(data_get($configuration, 'billing.configuration'))
            ? data_get($configuration, 'billing.configuration')
            : [];
        $billingConfig = [
            ...EnrollmentFeeCalculator::Defaults,
            'discount_scope' => 'lecture_only',
            'allow_overall_override' => true,
            'course_lecture_rate_per_unit' => (float) ($targetCourse->lec_per_unit ?? 0),
            'course_laboratory_rate_per_unit' => (float) ($targetCourse->lab_per_unit ?? 0),
            ...array_filter($rawBilling, static fn (mixed $value): bool => $value !== null),
        ];

        return [
            'workflow_runtime' => $workflowRuntime,
            'is_policy_v1' => true,
            'previous_policy_snapshot_id' => $previousSnapshotId,
            'resolved_from_published_policy' => $resolvedFromPublished,
            'schema_version' => $schemaVersion,
            'source_version_ids' => $sourceVersionIds,
            'source_layers' => $sourceLayers,
            'snapshot_configuration' => $configuration,
            'snapshot_checksum' => $snapshotChecksum,
            'billing_configuration' => $billingConfig,
        ];
    }

    /**
     * Resolve an explicit fee schedule version (validating target course or global scope)
     * or the active target-course fee schedule version for the enrollment term.
     */
    private function resolveTargetFeeSchedule(
        StudentEnrollment $enrollment,
        Course $targetCourse,
        int $yearLevel,
        ?int $feeScheduleVersionId = null,
    ): ?FeeScheduleVersion {
        if ($feeScheduleVersionId !== null) {
            $schedule = FeeScheduleVersion::query()->find($feeScheduleVersionId);
            if (! $schedule instanceof FeeScheduleVersion) {
                throw new RuntimeException('Selected fee schedule version was not found.');
            }
            if ($schedule->course_id !== null && (int) $schedule->course_id !== (int) $targetCourse->id) {
                throw new RuntimeException('Selected fee schedule version does not belong to the target program.');
            }

            return $schedule;
        }

        $schoolYearVariants = $this->schoolYearVariants($enrollment->school_year);
        $query = FeeScheduleVersion::query()
            ->where('is_active', true)
            ->where('course_id', $targetCourse->id)
            ->where('semester', (int) $enrollment->semester)
            ->where(function ($q) use ($yearLevel): void {
                $q->where('academic_year', $yearLevel)
                    ->orWhereNull('academic_year');
            });

        if ($schoolYearVariants !== []) {
            $query->whereIn('school_year', $schoolYearVariants);
        }

        return $query
            ->orderByRaw('CASE WHEN academic_year = ? THEN 0 ELSE 1 END', [$yearLevel])
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Create or find an immutable policy snapshot by checksum without mutating existing rows.
     *
     * @param  array<string, mixed>  $configuration
     * @param  array<int, int>  $sourceVersionIds
     */
    private function persistPolicySnapshot(
        int $schemaVersion,
        string $checksum,
        array $configuration,
        array $sourceVersionIds,
    ): EnrollmentPolicySnapshot {
        try {
            return EnrollmentPolicySnapshot::query()->firstOrCreate(
                ['checksum' => $checksum],
                [
                    'schema_version' => $schemaVersion,
                    'configuration' => $configuration,
                    'source_version_ids' => $sourceVersionIds,
                ],
            );
        } catch (UniqueConstraintViolationException) {
            return EnrollmentPolicySnapshot::query()->where('checksum', $checksum)->firstOrFail();
        }
    }

    /**
     * @return list<string>
     */
    private function schoolYearVariants(?string $schoolYear): array
    {
        if ($schoolYear === null || mb_trim($schoolYear) === '') {
            return [];
        }

        $trimmed = mb_trim($schoolYear);
        $compact = preg_replace('/\s*-\s*/', '-', $trimmed) ?? $trimmed;
        $spaced = preg_replace('/\s*-\s*/', ' - ', $trimmed) ?? $trimmed;

        return array_values(array_unique(array_filter([$trimmed, $compact, $spaced])));
    }

    /**
     * @param  Collection<int, Classes>  $classes
     */
    private function findClassForSubject(
        Collection $classes,
        Subject $subject,
        ?string $preferredSection = null,
        bool $forceOverload = false,
    ): ?Classes {
        $needle = mb_strtolower(mb_trim((string) $subject->code));

        $matches = $classes->filter(function (Classes $class) use ($subject, $needle): bool {
            $ids = array_map(intval(...), (array) ($class->subject_ids ?? []));
            if (in_array((int) $subject->id, $ids, true)) {
                return true;
            }

            $codes = array_map(
                fn (string $c): string => mb_strtolower(mb_trim($c)),
                explode(',', (string) $class->subject_code),
            );

            return in_array($needle, $codes, true);
        });

        if ($preferredSection !== null && mb_trim($preferredSection) !== '') {
            $preferred = $matches->first(function (Classes $class) use ($preferredSection, $forceOverload): bool {
                $sameSection = mb_strtolower(mb_trim((string) $class->section)) === mb_strtolower(mb_trim($preferredSection));
                $max = (int) ($class->maximum_slots ?? 0);
                $hasSeat = $forceOverload || $max <= 0 || (int) ($class->class_enrollments_count ?? 0) < $max;

                return $sameSection && $hasSeat;
            });
            if ($preferred instanceof Classes) {
                return $preferred;
            }
        }

        return $matches
            ->filter(function (Classes $class) use ($forceOverload): bool {
                $max = (int) ($class->maximum_slots ?? 0);

                return $forceOverload || $max <= 0 || (int) ($class->class_enrollments_count ?? 0) < $max;
            })
            ->sortBy('class_enrollments_count')
            ->first();
    }
}
