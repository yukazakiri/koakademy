<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Enrollment\CompiledEnrollmentPolicy;
use App\Data\Enrollment\EnrollmentContext;
use App\Enrollment\EnrollmentPolicyCompiler;
use App\Enrollment\EnrollmentPolicyResolver;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentPolicySnapshot;
use App\Models\EnrollmentPolicyVersion;
use App\Models\EnrollmentRequirement;
use App\Models\EnrollmentWorkflowEvent;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\StudentDocumentRecord;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use BackedEnum;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Throwable;

final class StudentInvestigationService
{
    /** @var list<string> */
    private const array UnitLimitHandlers = [
        'academics.maximum_assigned_units',
        'eligibility.unit_limit',
    ];

    /** @var list<string> */
    private const array PositiveWorkflowOverloadEvents = [
        'unit_overload_approved',
        'overload_approved',
        'unit_limit_overridden',
        'unit_overload_override',
        'dean_overload_approved',
        'overload_permit_approved',
        'overload_permit_verified',
        'overload_permit_waived',
    ];

    /** @var list<string> */
    private const array PositiveActivityOverloadEvents = [
        'unit_overload_approved',
        'unit_limit_overridden',
        'unit_overload_override',
        'dean_overload_approved',
        'overload_permit_approved',
        'overload_permit_verified',
        'overload_permit_waived',
    ];

    private EnrollmentPolicyResolver $policyResolver;

    public function __construct(
        private ?EnrollmentBillingService $billingService = null,
        private ?GeneralSettingsService $settingsService = null,
        private ?StudentChecklistService $checklistService = null,
        private ?GradingSystemService $gradingSystem = null,
        ?EnrollmentPolicyResolver $policyResolver = null,
    ) {
        $this->billingService ??= app(EnrollmentBillingService::class);
        $this->settingsService ??= app(GeneralSettingsService::class);
        $this->checklistService ??= app(StudentChecklistService::class);
        $this->gradingSystem ??= app(GradingSystemService::class);
        $this->policyResolver = $policyResolver ?? app(EnrollmentPolicyResolver::class);
    }

    /**
     * Investigate student enrollment records for mistakes, prerequisite violations, and inconsistencies.
     *
     * @return array<string, mixed>
     */
    public function investigateEnrollment(Student $student, ?string $schoolYear = null, ?int $semester = null): array
    {
        $findings = [];
        $unitLoads = [];

        $studentSchoolId = $this->readNullableInt($student, 'school_id');

        $enrollmentsQuery = StudentEnrollment::withTrashed()
            ->withoutGlobalScope(SchoolScope::class)
            ->with('policySnapshot')
            ->when(
                $studentSchoolId !== null,
                fn ($query) => $query->where(
                    fn ($sq) => $sq->where('school_id', $studentSchoolId)->orWhereNull('school_id'),
                ),
            )
            ->where(function ($q) use ($student): void {
                $q->where('student_id', (string) $student->id);
                if (filled($student->student_id)) {
                    $q->orWhere('student_id', (string) $student->student_id);
                }
            });

        if (filled($schoolYear)) {
            $enrollmentsQuery->where('school_year', $schoolYear);
        }
        if ($semester !== null) {
            $enrollmentsQuery->where('semester', $semester);
        }

        $enrollments = $enrollmentsQuery->get();

        $school = $student->school ?? app(TenantContext::class)->getCurrentSchool();
        $gradingConfig = $this->gradingSystem->getConfig($school);

        // 1. Check for student-level status mismatches
        if (in_array($student->status, ['dropped', 'cancelled', 'withdrawn', 'on_leave'], true)) {
            $activeSubjectCount = SubjectEnrollment::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->when(
                    $studentSchoolId !== null,
                    fn ($query) => $query->where(
                        fn ($sq) => $sq->where('school_id', $studentSchoolId)->orWhereNull('school_id'),
                    ),
                )
                ->where('student_id', $student->id)
                ->count();
            $activeClassCount = ClassEnrollment::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->when(
                    $studentSchoolId !== null,
                    fn ($query) => $query->where(
                        fn ($sq) => $sq->where('school_id', $studentSchoolId)->orWhereNull('school_id'),
                    ),
                )
                ->where('student_id', $student->id)
                ->count();
            if ($activeSubjectCount > 0 || $activeClassCount > 0) {
                $findings[] = [
                    'category' => 'status_mismatch',
                    'severity' => 'critical',
                    'record_type' => 'student',
                    'record_id' => $student->id,
                    'issue' => "Student profile is marked '{$student->status}', but still has {$activeSubjectCount} subject enrollments and {$activeClassCount} class enrollments assigned.",
                    'evidence' => [
                        'student_status' => $student->status,
                        'subject_enrollments_count' => $activeSubjectCount,
                        'class_enrollments_count' => $activeClassCount,
                    ],
                    'suggested_action' => 'Drop or archive remaining subject and class enrollments, or restore student status.',
                ];
            }
        }

        // 2. Analyze each enrollment record
        foreach ($enrollments as $enrollment) {
            $subjects = SubjectEnrollment::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('enrollment_id', $enrollment->id)
                ->with([
                    'subject' => fn ($q) => $q->withoutGlobalScope(SchoolScope::class),
                    'class' => fn ($q) => $q->withoutGlobalScope(SchoolScope::class),
                    'class.schedules',
                ])
                ->get();

            // A. Check for soft-deleted enrollment with active subjects
            if ($enrollment->trashed() && $subjects->isNotEmpty()) {
                $findings[] = [
                    'category' => 'orphaned_record',
                    'severity' => 'critical',
                    'record_type' => 'student_enrollment',
                    'record_id' => $enrollment->id,
                    'issue' => "Enrollment #{$enrollment->id} is soft-deleted, but has {$subjects->count()} subject enrollment records linked to it.",
                    'evidence' => ['enrolled_subjects' => $subjects->pluck('id')->all()],
                    'suggested_action' => 'Delete or reassign the linked subject enrollments, or restore enrollment #'.$enrollment->id.'.',
                ];
            }

            // B. Check for active enrollment with zero subjects
            if (! $enrollment->trashed() && $enrollment->status === 'enrolled' && $subjects->isEmpty()) {
                $findings[] = [
                    'category' => 'unit_load',
                    'severity' => 'warning',
                    'record_type' => 'student_enrollment',
                    'record_id' => $enrollment->id,
                    'issue' => "Enrollment #{$enrollment->id} ({$enrollment->school_year} Sem {$enrollment->semester}) is marked 'enrolled' but has 0 subjects registered.",
                    'evidence' => ['status' => $enrollment->status, 'subjects_count' => 0],
                    'suggested_action' => 'Add subjects via ManageSubjectEnrollmentTool or update status to pending/cancelled.',
                ];
            }

            // C. Policy-driven unit load calculation and overload audit
            if (! $enrollment->trashed()) {
                $unitLoadAudit = $this->auditEnrollmentUnitLoad($enrollment, $student, $school, $subjects);
                $unitLoads[] = $unitLoadAudit['summary'];
                if ($unitLoadAudit['finding'] !== null) {
                    $findings[] = $unitLoadAudit['finding'];
                }
            }

            // D. Check for duplicate subjects within same enrollment
            $seenSubjectCodes = [];
            foreach ($subjects as $se) {
                $code = $se->subject?->code ?? $se->external_subject_code;
                if ($code) {
                    if (isset($seenSubjectCodes[$code])) {
                        $findings[] = [
                            'category' => 'duplicate_enrollment',
                            'severity' => 'critical',
                            'record_type' => 'subject_enrollment',
                            'record_id' => $se->id,
                            'issue' => "Duplicate enrollment detected for subject {$code} in the same term ({$enrollment->school_year} Sem {$enrollment->semester}).",
                            'evidence' => ['subject_code' => $code, 'duplicate_ids' => [$seenSubjectCodes[$code], $se->id]],
                            'suggested_action' => "Drop duplicate subject enrollment #{$se->id}.",
                        ];
                    } else {
                        $seenSubjectCodes[$code] = $se->id;
                    }
                }
            }

            // E. Prerequisite checks
            foreach ($subjects as $se) {
                $subject = $se->subject;
                if ($subject instanceof Subject && filled($subject->pre_riquisite)) {
                    $prereqItems = is_array($subject->pre_riquisite) ? $subject->pre_riquisite : [$subject->pre_riquisite];
                    foreach ($prereqItems as $prereqItem) {
                        $isNumericId = is_int($prereqItem) || (is_string($prereqItem) && ctype_digit($prereqItem));
                        $prereqCode = $isNumericId
                            ? (string) (Subject::withoutSchoolScope()->whereKey((int) $prereqItem)->value('code') ?? "#{$prereqItem}")
                            : mb_strtoupper(mb_trim((string) $prereqItem));

                        if ($prereqCode !== 'NONE' && $prereqCode !== 'N/A' && $prereqCode !== '') {
                            $prereqPassed = SubjectEnrollment::query()
                                ->withoutGlobalScope(SchoolScope::class)
                                ->when(
                                    $studentSchoolId !== null,
                                    fn ($query) => $query->where(
                                        fn ($sq) => $sq->where('school_id', $studentSchoolId)->orWhereNull('school_id'),
                                    ),
                                )
                                ->where('student_id', $student->id)
                                ->where('id', '!=', $se->id)
                                ->where(function ($q) use ($isNumericId, $prereqItem, $prereqCode): void {
                                    if ($isNumericId) {
                                        $q->where('subject_id', (int) $prereqItem)
                                            ->orWhere('credited_subject_id', (int) $prereqItem);
                                    } else {
                                        $q->whereHas('subject', fn ($subQuery) => $subQuery->withoutGlobalScope(SchoolScope::class)->where('code', $prereqCode))
                                            ->orWhere('external_subject_code', $prereqCode);
                                    }
                                })
                                ->get()
                                ->contains(fn (SubjectEnrollment $candidate): bool => in_array(mb_strtolower((string) $candidate->grade_outcome), ['pass', 'passed'], true)
                                    || ($candidate->grade !== null && $this->gradingSystem->isPassingGrade($candidate->grade, $gradingConfig))
                                );

                            if (! $prereqPassed) {
                                $findings[] = [
                                    'category' => 'prerequisite_violation',
                                    'severity' => 'critical',
                                    'record_type' => 'subject_enrollment',
                                    'record_id' => $se->id,
                                    'issue' => "Student enrolled in {$subject->code} without passing required prerequisite {$prereqCode}.",
                                    'evidence' => [
                                        'subject' => $subject->code,
                                        'required_prerequisite' => $prereqCode,
                                        'term' => "{$enrollment->school_year} Sem {$enrollment->semester}",
                                    ],
                                    'suggested_action' => "Drop {$subject->code} or verify crediting of {$prereqCode}.",
                                ];
                            }
                        }
                    }
                }
            }

            // F. Schedule clashes between assigned class sections
            $enrolledClasses = $subjects->filter(fn ($s) => $s->class instanceof Classes)->map(fn ($s) => $s->class);
            $classesArray = $enrolledClasses->values()->all();
            for ($i = 0; $i < count($classesArray); $i++) {
                for ($j = $i + 1; $j < count($classesArray); $j++) {
                    $c1 = $classesArray[$i];
                    $c2 = $classesArray[$j];

                    // Check day and time overlap
                    $overlap = $this->classesOverlap($c1, $c2);
                    if ($overlap !== null) {
                        $findings[] = [
                            'category' => 'schedule_clash',
                            'severity' => 'critical',
                            'record_type' => 'classes',
                            'record_id' => $c1->id,
                            'issue' => "Schedule conflict detected between class #{$c1->id} ({$c1->subject_code} Sec {$c1->section}) and class #{$c2->id} ({$c2->subject_code} Sec {$c2->section}).",
                            'evidence' => [
                                'class_1' => "{$c1->subject_code} ({$overlap['day']} {$overlap['time_1']})",
                                'class_2' => "{$c2->subject_code} ({$overlap['day']} {$overlap['time_2']})",
                            ],
                            'suggested_action' => 'Transfer one subject to an alternate non-conflicting section.',
                        ];
                    }
                }
            }
        }

        // 3. Check for orphaned subject enrollments (subject enrollment exists without student_enrollment)
        $orphanedSubjects = SubjectEnrollment::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->when(
                $studentSchoolId !== null,
                fn ($query) => $query->where(
                    fn ($sq) => $sq->where('school_id', $studentSchoolId)->orWhereNull('school_id'),
                ),
            )
            ->where('student_id', $student->id)
            ->where(function ($q): void {
                $q->whereNull('enrollment_id')
                    ->orWhere('enrollment_id', 0)
                    ->orWhereNotExists(function ($subQ): void {
                        $subQ->select(DB::raw(1))
                            ->from('student_enrollment')
                            ->whereColumn('student_enrollment.id', 'subject_enrollments.enrollment_id');
                    });
            })
            ->get();

        foreach ($orphanedSubjects as $orphaned) {
            $findings[] = [
                'category' => 'orphaned_record',
                'severity' => 'critical',
                'record_type' => 'subject_enrollment',
                'record_id' => $orphaned->id,
                'issue' => "Subject enrollment #{$orphaned->id} has no valid parent student enrollment record.",
                'evidence' => ['enrollment_id' => $orphaned->enrollment_id],
                'suggested_action' => "Link to an active enrollment record or delete orphaned subject enrollment #{$orphaned->id}.",
            ];
        }

        // 4. Grade-release clearance is independent of enrollment eligibility.
        $currentSy = (string) ($schoolYear ?: $this->settingsService->getCurrentSchoolYearString());
        $currentSem = (int) ($semester ?: $this->settingsService->getCurrentSemester());

        $clearance = \App\Models\GradeReleaseClearance::query()
            ->where('student_id', $student->id)
            ->where('school_year', GeneralSettingsService::normalizeSchoolYear($currentSy))
            ->where('semester', $currentSem)
            ->first();

        if ($student->status === 'enrolled' && $clearance instanceof \App\Models\GradeReleaseClearance && ! $clearance->is_cleared) {
            $findings[] = [
                'category' => 'clearance_hold',
                'severity' => 'warning',
                'record_type' => 'grade_release_clearance',
                'record_id' => $clearance->id,
                'issue' => "Grade-release clearance for {$currentSy} Sem {$currentSem} is not cleared ({$clearance->remarks}).",
                'evidence' => ['is_cleared' => false, 'remarks' => $clearance->remarks],
                'suggested_action' => 'Resolve clearance hold with the registrar/department.',
            ];
        }

        $criticalCount = count(array_filter($findings, fn ($f) => $f['severity'] === 'critical'));
        $warningCount = count(array_filter($findings, fn ($f) => $f['severity'] === 'warning'));

        $programCode = 'N/A';
        $studentCourse = $student->relationLoaded('Course') ? $student->getRelationValue('Course') : null;
        if ($studentCourse instanceof Course && filled($studentCourse->code)) {
            $programCode = (string) $studentCourse->code;
        } elseif ($student->course_id !== null) {
            $resolvedCode = Course::withoutSchoolScope()->whereKey($student->course_id)->value('code');
            if (is_string($resolvedCode) && $resolvedCode !== '') {
                $programCode = $resolvedCode;
            }
        }

        return [
            'investigation_type' => 'enrollment_records_audit',
            'student' => [
                'id' => $student->id,
                'student_number' => (string) $student->student_id,
                'name' => $student->full_name,
                'status' => $student->status,
                'program' => $programCode,
            ],
            'scope' => [
                'school_year' => $schoolYear ?: 'All periods',
                'semester' => $semester ?: 'All semesters',
                'total_enrollments_audited' => $enrollments->count(),
            ],
            'issues_detected' => count($findings),
            'critical_issues' => $criticalCount,
            'warnings' => $warningCount,
            'status' => count($findings) === 0 ? 'clean' : ($criticalCount > 0 ? 'critical_attention_required' : 'warnings_found'),
            'unit_loads' => $unitLoads,
            'findings' => $findings,
            'summary' => count($findings) === 0
                ? 'No enrollment discrepancies or policy violations found.'
                : sprintf('Found %d issue(s) (%d critical, %d warning) in enrollment records.', count($findings), $criticalCount, $warningCount),
        ];
    }

    /**
     * Investigate student tuition assessments, transactions, and balance calculations for mistakes.
     *
     * @return array<string, mixed>
     */
    public function investigateFinances(Student $student, ?string $schoolYear = null, ?int $semester = null): array
    {
        $findings = [];
        $totalVariance = 0.0;

        $tuitionsQuery = StudentTuition::withTrashed()
            ->where(function ($q) use ($student): void {
                $q->where('student_id', $student->id)
                    ->orWhere('student_id', $student->student_id);
            });

        if (filled($schoolYear)) {
            $tuitionsQuery->where('school_year', $schoolYear);
        }
        if ($semester !== null) {
            $tuitionsQuery->where('semester', $semester);
        }

        $tuitions = $tuitionsQuery->with(['enrollment', 'installments'])->get();

        foreach ($tuitions as $tuition) {
            $enrollment = $tuition->enrollment;

            // 1. Balance math discrepancy check: overall_tuition - totalPaid != total_balance
            $actualPaid = $this->billingService->totalPaid($tuition);
            $expectedBalance = round(max(0.0, (float) $tuition->overall_tuition - $actualPaid), 2);
            $storedBalance = round((float) $tuition->total_balance, 2);

            $balanceDiff = round(abs($expectedBalance - $storedBalance), 2);
            if ($balanceDiff > 0.05) {
                $totalVariance += $balanceDiff;
                $findings[] = [
                    'category' => 'balance_desynchronization',
                    'severity' => 'critical',
                    'record_type' => 'student_tuition',
                    'record_id' => $tuition->id,
                    'term' => "{$tuition->school_year} Sem {$tuition->semester}",
                    'issue' => "Stored balance (₱{$storedBalance}) does not match calculated balance (₱{$expectedBalance} = ₱{$tuition->overall_tuition} assessed - ₱{$actualPaid} paid).",
                    'evidence' => [
                        'overall_tuition' => (float) $tuition->overall_tuition,
                        'total_paid' => $actualPaid,
                        'stored_balance' => $storedBalance,
                        'expected_balance' => $expectedBalance,
                        'variance' => $balanceDiff,
                    ],
                    'suggested_action' => "Run EnrollmentBillingService::syncTuitionBalance() on tuition #{$tuition->id}.",
                ];
            }

            // 2. Status flag mismatch
            $expectedStatus = $this->billingService->paymentStatus($tuition, $actualPaid);
            if (mb_strtolower((string) $tuition->status) !== mb_strtolower($expectedStatus)) {
                $findings[] = [
                    'category' => 'payment_status_mismatch',
                    'severity' => 'warning',
                    'record_type' => 'student_tuition',
                    'record_id' => $tuition->id,
                    'term' => "{$tuition->school_year} Sem {$tuition->semester}",
                    'issue' => "Tuition status is marked '{$tuition->status}', but calculated payment position is '{$expectedStatus}'.",
                    'evidence' => [
                        'current_status' => $tuition->status,
                        'expected_status' => $expectedStatus,
                        'total_paid' => $actualPaid,
                        'balance_due' => $expectedBalance,
                    ],
                    'suggested_action' => "Synchronize payment status to '{$expectedStatus}'.",
                ];
            }

            // 3. Tuition calculation vs Enrolled Subject units
            if ($enrollment instanceof StudentEnrollment) {
                $subjects = SubjectEnrollment::query()
                    ->where('enrollment_id', $enrollment->id)
                    ->where('exclude_from_tuition', false)
                    ->with('subject')
                    ->get();

                $expectedLecturesFee = 0.0;
                $expectedLabFee = 0.0;

                foreach ($subjects as $se) {
                    $expectedLecturesFee += (float) $se->lecture_fee;
                    $expectedLabFee += (float) $se->laboratory_fee;
                }

                $lectureDiff = round(abs((float) $tuition->total_lectures - $expectedLecturesFee), 2);
                $labDiff = round(abs((float) $tuition->total_laboratory - $expectedLabFee), 2);

                if ($lectureDiff > 1.0 && $subjects->isNotEmpty() && $expectedLecturesFee > 0) {
                    $findings[] = [
                        'category' => 'fee_assessment_mismatch',
                        'severity' => 'warning',
                        'record_type' => 'student_tuition',
                        'record_id' => $tuition->id,
                        'term' => "{$tuition->school_year} Sem {$tuition->semester}",
                        'issue' => "Assessed lecture total (₱{$tuition->total_lectures}) differs from enrolled subject lecture fees sum (₱{$expectedLecturesFee}).",
                        'evidence' => [
                            'stored_lectures' => (float) $tuition->total_lectures,
                            'enrolled_subjects_lecture_sum' => $expectedLecturesFee,
                            'variance' => $lectureDiff,
                        ],
                        'suggested_action' => "Recalculate enrollment tuition using recalculateEnrollmentTuition(#{$enrollment->id}).",
                    ];
                }

                if ($labDiff > 1.0 && $subjects->isNotEmpty() && $expectedLabFee > 0) {
                    $findings[] = [
                        'category' => 'fee_assessment_mismatch',
                        'severity' => 'warning',
                        'record_type' => 'student_tuition',
                        'record_id' => $tuition->id,
                        'term' => "{$tuition->school_year} Sem {$tuition->semester}",
                        'issue' => "Assessed lab fee (₱{$tuition->total_laboratory}) differs from enrolled subject lab fees sum (₱{$expectedLabFee}).",
                        'evidence' => [
                            'stored_lab' => (float) $tuition->total_laboratory,
                            'enrolled_subjects_lab_sum' => $expectedLabFee,
                            'variance' => $labDiff,
                        ],
                        'suggested_action' => "Recalculate enrollment tuition using recalculateEnrollmentTuition(#{$enrollment->id}).",
                    ];
                }
            }

            // 4. Overpayment check
            if ($actualPaid > (float) $tuition->overall_tuition && (float) $tuition->overall_tuition > 0) {
                $overpaidAmount = round($actualPaid - (float) $tuition->overall_tuition, 2);
                $findings[] = [
                    'category' => 'overpayment_detected',
                    'severity' => 'info',
                    'record_type' => 'student_tuition',
                    'record_id' => $tuition->id,
                    'term' => "{$tuition->school_year} Sem {$tuition->semester}",
                    'issue' => "Account has an overpayment credit of ₱{$overpaidAmount}.",
                    'evidence' => [
                        'overall_tuition' => (float) $tuition->overall_tuition,
                        'total_paid' => $actualPaid,
                        'credit_balance' => $overpaidAmount,
                    ],
                    'suggested_action' => 'Apply credit balance to subsequent terms or issue refund according to school policy.',
                ];
            }

            // 5. Installment schedule totals check
            if ($tuition->installments->isNotEmpty()) {
                $installmentSum = round((float) $tuition->installments->sum('amount'), 2);
                $overall = round((float) $tuition->overall_tuition, 2);
                $downpayment = round((float) ($tuition->downpayment ?? 0.0), 2);
                $scheduledBalance = max(0.0, round($overall - $downpayment, 2));

                $matchesGross = abs($overall - $installmentSum) <= 1.0;
                $matchesNet = abs($scheduledBalance - $installmentSum) <= 1.0;

                if (! $matchesGross && ! $matchesNet && $overall > 0) {
                    $findings[] = [
                        'category' => 'installment_schedule_error',
                        'severity' => 'warning',
                        'record_type' => 'student_tuition',
                        'record_id' => $tuition->id,
                        'term' => "{$tuition->school_year} Sem {$tuition->semester}",
                        'issue' => "Sum of installment breakdown amounts (₱{$installmentSum}) does not equal overall tuition (₱{$overall}) or scheduled balance after downpayment (₱{$scheduledBalance}).",
                        'evidence' => [
                            'overall_tuition' => $overall,
                            'downpayment' => $downpayment,
                            'installments_sum' => $installmentSum,
                            'scheduled_balance' => $scheduledBalance,
                        ],
                        'suggested_action' => 'Regenerate installment schedule for tuition #'.$tuition->id.'.',
                    ];
                }
            }
        }

        // 6. Check for duplicate transactions or unallocated payments
        $transactions = StudentTransaction::query()
            ->where('student_id', $student->id)
            ->with('transaction')
            ->get();

        $seenAmounts = [];
        foreach ($transactions as $st) {
            $key = $st->amount.'-'.$st->created_at?->format('Y-m-d H:i');
            if (isset($seenAmounts[$key])) {
                $findings[] = [
                    'category' => 'potential_duplicate_transaction',
                    'severity' => 'warning',
                    'record_type' => 'student_transaction',
                    'record_id' => $st->id,
                    'issue' => "Possible duplicate payment transaction of ₱{$st->amount} recorded at {$st->created_at?->toIso8601String()}.",
                    'evidence' => [
                        'amount' => (float) $st->amount,
                        'first_transaction_id' => $seenAmounts[$key],
                        'second_transaction_id' => $st->id,
                    ],
                    'suggested_action' => 'Inspect cashier receipts to verify if payment was double-encoded.',
                ];
            } else {
                $seenAmounts[$key] = $st->id;
            }
        }

        // 7. Check for orphaned student transactions (enrollment_id deleted)
        $orphanedTransactions = StudentTransaction::query()
            ->where('student_id', $student->id)
            ->whereNotNull('student_enrollment_id')
            ->whereNotExists(function ($subQ): void {
                $subQ->select(DB::raw(1))
                    ->from('student_enrollment')
                    ->whereColumn('student_enrollment.id', 'student_transactions.student_enrollment_id');
            })
            ->get();

        foreach ($orphanedTransactions as $orphanedTx) {
            $findings[] = [
                'category' => 'orphaned_transaction',
                'severity' => 'warning',
                'record_type' => 'student_transaction',
                'record_id' => $orphanedTx->id,
                'issue' => "Transaction #{$orphanedTx->id} (₱{$orphanedTx->amount}) is linked to non-existent enrollment #{$orphanedTx->student_enrollment_id}.",
                'evidence' => ['amount' => (float) $orphanedTx->amount, 'enrollment_id' => $orphanedTx->student_enrollment_id],
                'suggested_action' => 'Reassign transaction to current active enrollment record.',
            ];
        }

        $criticalCount = count(array_filter($findings, fn ($f) => $f['severity'] === 'critical'));
        $warningCount = count(array_filter($findings, fn ($f) => $f['severity'] === 'warning'));

        return [
            'investigation_type' => 'financial_ledger_audit',
            'student' => [
                'id' => $student->id,
                'student_number' => (string) $student->student_id,
                'name' => $student->full_name,
            ],
            'scope' => [
                'school_year' => $schoolYear ?: 'All periods',
                'semester' => $semester ?: 'All semesters',
                'total_tuition_ledgers_audited' => $tuitions->count(),
            ],
            'discrepancies_found' => count($findings),
            'critical_discrepancies' => $criticalCount,
            'warnings' => $warningCount,
            'net_balance_variance' => $totalVariance,
            'status' => count($findings) === 0 ? 'clean' : ($criticalCount > 0 ? 'discrepancies_detected' : 'warnings_detected'),
            'findings' => $findings,
            'summary' => count($findings) === 0
                ? 'All tuition ledgers, payment allocations, and balances are mathematically consistent.'
                : sprintf('Found %d financial discrepancy item(s) with net variance of ₱%s.', count($findings), number_format($totalVariance, 2)),
        ];
    }

    /** @return array{day: string, time_1: string, time_2: string}|null */
    private function classesOverlap(Classes $c1, Classes $c2): ?array
    {
        $schedules1 = $c1->relationLoaded('schedules') ? $c1->schedules : $c1->schedules()->get();
        $schedules2 = $c2->relationLoaded('schedules') ? $c2->schedules : $c2->schedules()->get();

        if ($schedules1->isNotEmpty() && $schedules2->isNotEmpty()) {
            foreach ($schedules1 as $s1) {
                foreach ($schedules2 as $s2) {
                    if ($this->schedulesOverlap($s1, $s2)) {
                        return [
                            'day' => (string) $s1->day_of_week,
                            'time_1' => "{$s1->start_time}-{$s1->end_time}",
                            'time_2' => "{$s2->start_time}-{$s2->end_time}",
                        ];
                    }
                }
            }

            return null;
        }

        // Fallback for direct properties on class if present
        $day1 = mb_strtoupper(mb_trim((string) ($c1->day ?? '')));
        $day2 = mb_strtoupper(mb_trim((string) ($c2->day ?? '')));
        if ($day1 !== '' && $day1 === $day2 && filled($c1->start_time) && filled($c2->start_time)) {
            if ($this->rawTimesOverlap((string) $c1->start_time, (string) $c1->end_time, (string) $c2->start_time, (string) $c2->end_time)) {
                return [
                    'day' => $day1,
                    'time_1' => "{$c1->start_time}-{$c1->end_time}",
                    'time_2' => "{$c2->start_time}-{$c2->end_time}",
                ];
            }
        }

        return null;
    }

    private function schedulesOverlap(\App\Models\Schedule $s1, \App\Models\Schedule $s2): bool
    {
        $day1 = mb_strtoupper(mb_trim((string) $s1->day_of_week));
        $day2 = mb_strtoupper(mb_trim((string) $s2->day_of_week));

        if ($day1 === '' || $day2 === '' || $day1 !== $day2) {
            return false;
        }

        return $this->rawTimesOverlap((string) $s1->start_time, (string) $s1->end_time, (string) $s2->start_time, (string) $s2->end_time);
    }

    private function rawTimesOverlap(string $start1Str, string $end1Str, string $start2Str, string $end2Str): bool
    {
        $start1 = strtotime($start1Str);
        $end1 = strtotime($end1Str);
        $start2 = strtotime($start2Str);
        $end2 = strtotime($end2Str);

        if (! $start1 || ! $end1 || ! $start2 || ! $end2) {
            return false;
        }

        return $start1 < $end2 && $start2 < $end1;
    }

    /**
     * @param  Collection<int, SubjectEnrollment>  $subjects
     * @return array{summary: array<string, mixed>, finding: array<string, mixed>|null}
     */
    private function auditEnrollmentUnitLoad(
        StudentEnrollment $enrollment,
        Student $student,
        ?School $school,
        Collection $subjects,
    ): array {
        $policyResolution = $this->resolveUnitLimitPolicyForEnrollment($enrollment, $student, $school);
        $unitCalculation = $this->calculateEnrollmentUnitLoad($subjects);

        $enrolledUnits = $unitCalculation['enrolled_units'];
        $missingUnitData = array_merge($policyResolution['missing_unit_data'], $unitCalculation['missing_unit_data']);

        $effectiveSchoolId = $this->resolveEffectiveSchoolId($enrollment, $student, $school);
        $approvalCheck = $this->detectUnitOverloadApprovals($enrollment, $student, $effectiveSchoolId);
        $overloadApprovals = $approvalCheck['overload_approvals'];
        $pendingOverloadRequirements = $approvalCheck['pending_overload_requirements'];

        $threshold = $policyResolution['threshold'];
        $ruleEnabled = $policyResolution['rule_enabled'];
        $ruleKey = $policyResolution['rule_key'];
        $ruleHandler = $policyResolution['rule_handler'];
        $policySource = $policyResolution['policy_source'];
        $policyLabel = $this->formatPolicySourceLabel($policySource);

        $finding = null;
        $overloadApproved = $overloadApprovals !== [];

        if ($threshold === null) {
            $status = 'no_rule_resolved';
            if ($ruleEnabled) {
                $explanation = sprintf(
                    'Enrolled load is %s units across %d subject(s) under %s, but the configured maximum-units rule threshold is missing or invalid; no unit-overload violation asserted.',
                    $this->formatUnits($enrolledUnits),
                    $subjects->count(),
                    $policyLabel,
                );
            } elseif ($policySource['resolution_mode'] === 'none') {
                $explanation = sprintf(
                    'Enrolled load is %s units across %d subject(s). No published, enabled enrollment policy could be resolved for this enrollment; no unit-overload violation asserted.',
                    $this->formatUnits($enrolledUnits),
                    $subjects->count(),
                );
            } else {
                $explanation = sprintf(
                    'Enrolled load is %s units across %d subject(s) under %s, which has no enabled maximum-units rule; no unit-overload violation asserted.',
                    $this->formatUnits($enrolledUnits),
                    $subjects->count(),
                    $policyLabel,
                );
            }
            if ($missingUnitData !== []) {
                $explanation .= ' Some unit data was missing or fell back to alternative fields (see missing_unit_data).';
            }
        } else {
            $roundedThreshold = round($threshold, 2);
            if ($enrolledUnits > $roundedThreshold) {
                if ($overloadApprovals !== []) {
                    $status = 'overload_approved';
                    $overloadApproved = true;
                    $explanation = sprintf(
                        'Enrolled load (%s units across %d subject(s)) exceeds the configured maximum of %s units under %s, with recorded unit-overload approval or rule override.',
                        $this->formatUnits($enrolledUnits),
                        $subjects->count(),
                        $this->formatUnits($roundedThreshold),
                        $policyLabel,
                    );
                    if ($missingUnitData !== []) {
                        $explanation .= ' Some unit data was missing or fell back to alternative fields (see missing_unit_data).';
                    }
                } else {
                    $status = 'overload_violation';
                    $overloadApproved = false;
                    $issue = sprintf(
                        'Enrolled load (%s units) exceeds the configured maximum of %s units under %s (rule: %s). No recorded unit-overload approval or rule override was found.',
                        $this->formatUnits($enrolledUnits),
                        $this->formatUnits($roundedThreshold),
                        $policyLabel,
                        $ruleHandler ?? 'unknown',
                    );
                    if ($pendingOverloadRequirements !== []) {
                        $issue .= ' Pending overload requirement(s) remain unverified.';
                    }
                    if ($missingUnitData !== []) {
                        $issue .= ' Some unit data was missing or fell back to alternative fields (see missing_unit_data).';
                    }
                    $explanation = $issue;

                    $suggestedAction = "Review the enrolled subjects against {$policyLabel}, record or verify an authorized unit-overload approval or rule override";
                    if ($pendingOverloadRequirements !== []) {
                        $suggestedAction .= ' (including pending overload requirement verification)';
                    }
                    if ($missingUnitData !== []) {
                        $suggestedAction .= ' and resolve missing subject unit data';
                    }
                    $suggestedAction .= ', or adjust subject enrollments; no formal overload decision is recorded on this enrollment.';

                    $finding = [
                        'category' => 'unit_overload',
                        'severity' => 'warning',
                        'record_type' => 'student_enrollment',
                        'record_id' => $enrollment->id,
                        'issue' => $issue,
                        'evidence' => [
                            'enrolled_units' => $enrolledUnits,
                            'threshold' => $roundedThreshold,
                            'excess_units' => round($enrolledUnits - $roundedThreshold, 2),
                            'school_year' => $enrollment->school_year,
                            'semester' => $enrollment->semester,
                            'policy_source' => $policySource,
                            'overload_approval_checked' => true,
                            'overload_approved' => false,
                            'overload_approvals' => [],
                            'pending_overload_requirements' => $pendingOverloadRequirements,
                            'missing_unit_data' => $missingUnitData,
                        ],
                        'suggested_action' => $suggestedAction,
                    ];
                }
            } else {
                $status = 'within_limit';
                $explanation = sprintf(
                    'Enrolled load (%s units across %d subject(s)) is within the configured maximum of %s units under %s.',
                    $this->formatUnits($enrolledUnits),
                    $subjects->count(),
                    $this->formatUnits($roundedThreshold),
                    $policyLabel,
                );
                if ($missingUnitData !== []) {
                    $explanation .= ' Some unit data was missing or fell back to alternative fields (see missing_unit_data).';
                }
            }
        }

        return [
            'summary' => [
                'enrollment_id' => $enrollment->id,
                'school_year' => $enrollment->school_year,
                'semester' => $enrollment->semester,
                'enrolled_units' => $enrolledUnits,
                'subject_count' => $subjects->count(),
                'threshold' => $threshold !== null ? round($threshold, 2) : null,
                'rule_enabled' => $ruleEnabled,
                'rule_key' => $ruleKey,
                'rule_handler' => $ruleHandler,
                'policy_source' => $policySource,
                'status' => $status,
                'overload_approval_checked' => true,
                'overload_approved' => $overloadApproved,
                'overload_approvals' => $overloadApprovals,
                'pending_overload_requirements' => $pendingOverloadRequirements,
                'missing_unit_data' => $missingUnitData,
                'explanation' => $explanation,
            ],
            'finding' => $finding,
        ];
    }

    /**
     * @return array{
     *     threshold: ?float,
     *     rule_enabled: bool,
     *     rule_key: ?string,
     *     rule_handler: ?string,
     *     missing_unit_data: list<array<string, mixed>>,
     *     policy_source: array<string, mixed>
     * }
     */
    private function resolveUnitLimitPolicyForEnrollment(
        StudentEnrollment $enrollment,
        Student $student,
        ?School $school,
    ): array {
        $snapshot = $enrollment->policySnapshot;
        if ($snapshot instanceof EnrollmentPolicySnapshot && is_array($snapshot->getAttribute('configuration'))) {
            return $this->resolveFromPinnedSnapshot($snapshot);
        }

        $effectiveSchoolId = $this->resolveEffectiveSchoolId($enrollment, $student, $school);
        $rawStudentType = $student->getAttribute('student_type');
        $studentType = $rawStudentType instanceof BackedEnum
            ? (string) $rawStudentType->value
            : (is_string($rawStudentType) ? $rawStudentType : null);

        $courseId = $this->readNullableInt($enrollment, 'course_id')
            ?? $this->readNullableInt($student, 'course_id');

        $yearLevel = $this->readNullableInt($enrollment, 'academic_year')
            ?? $this->readNullableInt($student, 'academic_year');

        $context = new EnrollmentContext(
            schoolId: $effectiveSchoolId,
            studentType: $studentType,
            courseId: $courseId,
            schoolYear: $enrollment->school_year,
            semester: $this->readNullableInt($enrollment, 'semester'),
            yearLevel: $yearLevel,
            channel: (string) ($enrollment->submission_channel ?: 'administrator'),
            enrollment: $enrollment,
            student: $student,
        );

        try {
            $compiled = $this->policyResolver->resolve($context);
        } catch (ValidationException) {
            return $this->noResolvedPolicyResult();
        }

        $compiled = $this->filterPublishedPolicyLayers($compiled);
        if (! $compiled instanceof CompiledEnrollmentPolicy) {
            return $this->noResolvedPolicyResult();
        }

        $extracted = $this->extractMaxUnitsRule($compiled->configuration);
        $winningRuleKey = $extracted['rule_key'];

        $sourceMeta = [];
        if ($winningRuleKey !== null && isset($compiled->sourceMap["rules.{$winningRuleKey}"])) {
            $sourceMeta = $compiled->sourceMap["rules.{$winningRuleKey}"];
        } elseif ($compiled->sourceLayers !== []) {
            $sourceMeta = $compiled->sourceLayers[array_key_last($compiled->sourceLayers)];
        }

        $sourceVersionIds = array_values($compiled->sourceVersionIds);

        return [
            'threshold' => $extracted['threshold'],
            'rule_enabled' => $extracted['rule_enabled'],
            'rule_key' => $extracted['rule_key'],
            'rule_handler' => $extracted['rule_handler'],
            'missing_unit_data' => $extracted['missing_unit_data'],
            'policy_source' => [
                'resolution_mode' => 'effective_policy',
                'snapshot_id' => null,
                'checksum' => $compiled->checksum,
                'policy_id' => isset($sourceMeta['policy_id']) && is_numeric($sourceMeta['policy_id']) ? (int) $sourceMeta['policy_id'] : null,
                'policy_name' => is_string($sourceMeta['policy_name'] ?? null) ? $sourceMeta['policy_name'] : null,
                'version_id' => isset($sourceMeta['version_id']) && is_numeric($sourceMeta['version_id']) ? (int) $sourceMeta['version_id'] : null,
                'version' => isset($sourceMeta['version']) && is_numeric($sourceMeta['version']) ? (int) $sourceMeta['version'] : null,
                'source_version_ids' => $sourceVersionIds,
                'rule_key' => $extracted['rule_key'],
                'rule_handler' => $extracted['rule_handler'],
                'scope' => $this->normalizeScopeMap($sourceMeta['scope'] ?? []),
            ],
        ];
    }

    /**
     * @return array{
     *     threshold: ?float,
     *     rule_enabled: bool,
     *     rule_key: ?string,
     *     rule_handler: ?string,
     *     missing_unit_data: list<array<string, mixed>>,
     *     policy_source: array<string, mixed>
     * }
     */
    private function resolveFromPinnedSnapshot(EnrollmentPolicySnapshot $snapshot): array
    {
        $configuration = $this->normalizeConfiguration($snapshot->getAttribute('configuration'));
        $extracted = $this->extractMaxUnitsRule($configuration);

        $rawSourceIds = $snapshot->getAttribute('source_version_ids');
        $sourceVersionIds = [];
        if (is_array($rawSourceIds)) {
            foreach ($rawSourceIds as $id) {
                if (is_numeric($id)) {
                    $sourceVersionIds[] = (int) $id;
                }
            }
        }

        $attributedVersion = null;
        if ($sourceVersionIds !== []) {
            $versionsById = EnrollmentPolicyVersion::query()
                ->with(['policy.school', 'policy.course' => fn ($q) => $q->withoutGlobalScope(SchoolScope::class)])
                ->whereIn('id', $sourceVersionIds)
                ->get()
                ->keyBy('id');

            $winningRuleKey = $extracted['rule_key'];
            $reversedIds = array_reverse($sourceVersionIds);

            if ($winningRuleKey !== null) {
                foreach ($reversedIds as $versionId) {
                    $candidate = $versionsById->get($versionId);
                    if (! $candidate instanceof EnrollmentPolicyVersion) {
                        continue;
                    }
                    $rawVersionConfig = $candidate->getAttribute('configuration');
                    $versionConfig = is_array($rawVersionConfig) ? $rawVersionConfig : [];
                    $versionRules = is_array($versionConfig['rules'] ?? null) ? $versionConfig['rules'] : [];
                    foreach ($versionRules as $versionRule) {
                        if (
                            is_array($versionRule)
                            && ($versionRule['key'] ?? null) === $winningRuleKey
                            && ! $this->isRuleDisabled($versionRule)
                        ) {
                            $attributedVersion = $candidate;
                            break 2;
                        }
                    }
                }
            }

            if (! $attributedVersion instanceof EnrollmentPolicyVersion) {
                foreach ($reversedIds as $versionId) {
                    $candidate = $versionsById->get($versionId);
                    if ($candidate instanceof EnrollmentPolicyVersion) {
                        $attributedVersion = $candidate;
                        break;
                    }
                }
            }
        }

        $policy = $attributedVersion?->getRelationValue('policy');
        $hasPolicy = $policy instanceof \App\Models\EnrollmentPolicy;

        return [
            'threshold' => $extracted['threshold'],
            'rule_enabled' => $extracted['rule_enabled'],
            'rule_key' => $extracted['rule_key'],
            'rule_handler' => $extracted['rule_handler'],
            'missing_unit_data' => $extracted['missing_unit_data'],
            'policy_source' => [
                'resolution_mode' => 'pinned_snapshot',
                'snapshot_id' => (int) $snapshot->id,
                'checksum' => (string) $snapshot->checksum,
                'policy_id' => $hasPolicy ? (int) $policy->id : null,
                'policy_name' => $hasPolicy ? $policy->name : null,
                'version_id' => $attributedVersion !== null ? (int) $attributedVersion->id : null,
                'version' => $attributedVersion !== null ? (int) $attributedVersion->version : null,
                'source_version_ids' => $sourceVersionIds,
                'rule_key' => $extracted['rule_key'],
                'rule_handler' => $extracted['rule_handler'],
                'scope' => $hasPolicy ? $policy->scopeLabels() : [],
            ],
        ];
    }

    private function filterPublishedPolicyLayers(CompiledEnrollmentPolicy $compiled): ?CompiledEnrollmentPolicy
    {
        if ($compiled->sourceVersionIds === []) {
            return null;
        }

        $versionsById = EnrollmentPolicyVersion::query()
            ->with(['policy.school', 'policy.course' => fn ($q) => $q->withoutGlobalScope(SchoolScope::class)])
            ->whereIn('id', $compiled->sourceVersionIds)
            ->get()
            ->keyBy('id');

        $allPublished = true;
        foreach ($compiled->sourceVersionIds as $versionId) {
            $version = $versionsById->get($versionId);
            if (! $version instanceof EnrollmentPolicyVersion || $version->state !== EnrollmentPolicyVersion::Published) {
                $allPublished = false;
                break;
            }
        }

        if ($allPublished) {
            return $compiled;
        }

        $publishedLayers = [];
        foreach ($compiled->sourceLayers as $layer) {
            $layerVersionId = isset($layer['version_id']) && is_numeric($layer['version_id'])
                ? (int) $layer['version_id']
                : null;
            if ($layerVersionId === null) {
                continue;
            }

            $version = $versionsById->get($layerVersionId);
            if (! $version instanceof EnrollmentPolicyVersion || $version->state !== EnrollmentPolicyVersion::Published) {
                continue;
            }

            $policy = $version->getRelationValue('policy');
            $hasPolicy = $policy instanceof \App\Models\EnrollmentPolicy;
            $rawVersionConfig = $version->getAttribute('configuration');

            $layerPayload = [
                'version_id' => (int) $version->id,
                'version' => (int) $version->version,
                'scope' => $hasPolicy
                    ? $policy->scopeLabels()
                    : $this->normalizeScopeMap($layer['scope'] ?? []),
                'configuration' => $this->normalizeConfiguration($rawVersionConfig),
            ];

            $policyId = $hasPolicy
                ? (int) $policy->id
                : (isset($layer['policy_id']) && is_numeric($layer['policy_id']) ? (int) $layer['policy_id'] : null);
            if ($policyId !== null) {
                $layerPayload['policy_id'] = $policyId;
            }

            $policyName = $hasPolicy
                ? $policy->name
                : (is_string($layer['policy_name'] ?? null) ? $layer['policy_name'] : null);
            if ($policyName !== null) {
                $layerPayload['policy_name'] = $policyName;
            }

            $publishedLayers[] = $layerPayload;
        }

        if ($publishedLayers === []) {
            return null;
        }

        try {
            return app(EnrollmentPolicyCompiler::class)->compile($publishedLayers);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * @return array{
     *     threshold: ?float,
     *     rule_enabled: bool,
     *     rule_key: ?string,
     *     rule_handler: ?string,
     *     missing_unit_data: list<array<string, mixed>>,
     *     policy_source: array<string, mixed>
     * }
     */
    private function noResolvedPolicyResult(): array
    {
        return [
            'threshold' => null,
            'rule_enabled' => false,
            'rule_key' => null,
            'rule_handler' => null,
            'missing_unit_data' => [],
            'policy_source' => [
                'resolution_mode' => 'none',
                'snapshot_id' => null,
                'checksum' => null,
                'policy_id' => null,
                'policy_name' => null,
                'version_id' => null,
                'version' => null,
                'source_version_ids' => [],
                'rule_key' => null,
                'rule_handler' => null,
                'scope' => [],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @return array{
     *     threshold: ?float,
     *     rule_enabled: bool,
     *     rule_key: ?string,
     *     rule_handler: ?string,
     *     missing_unit_data: list<array<string, mixed>>
     * }
     */
    private function extractMaxUnitsRule(array $configuration): array
    {
        $rules = is_array($configuration['rules'] ?? null) ? $configuration['rules'] : [];

        $bestThreshold = null;
        $bestRuleKey = null;
        $bestRuleHandler = null;
        $firstUnresolvedKey = null;
        $firstUnresolvedHandler = null;
        $anyEnabledRule = false;
        $missingUnitData = [];

        foreach ($rules as $rule) {
            if (! is_array($rule) || $this->isRuleDisabled($rule)) {
                continue;
            }

            $handler = $rule['handler'] ?? null;
            if (! is_string($handler) || ! in_array($handler, self::UnitLimitHandlers, true)) {
                continue;
            }

            $anyEnabledRule = true;
            $ruleKey = is_string($rule['key'] ?? null) ? $rule['key'] : null;
            $ruleConfig = is_array($rule['configuration'] ?? null) ? $rule['configuration'] : [];

            $rawThreshold = null;
            if ($handler === 'academics.maximum_assigned_units') {
                $rawThreshold = $ruleConfig['maximum'] ?? null;
            } else {
                if (array_key_exists('maximum', $ruleConfig) && $ruleConfig['maximum'] !== null) {
                    $rawThreshold = $ruleConfig['maximum'];
                } elseif (array_key_exists('max_units', $ruleConfig) && $ruleConfig['max_units'] !== null) {
                    $rawThreshold = $ruleConfig['max_units'];
                } else {
                    $rawThreshold = 24;
                }
            }

            $isValid = is_numeric($rawThreshold)
                && is_finite((float) $rawThreshold)
                && (float) $rawThreshold >= 0.0;

            if (! $isValid) {
                $missingUnitData[] = [
                    'reason' => 'missing_rule_threshold',
                    'rule_key' => $ruleKey,
                    'rule_handler' => $handler,
                    'detail' => "Enabled unit-limit rule [{$handler}] is missing a valid non-negative numeric threshold.",
                ];
                if ($firstUnresolvedHandler === null) {
                    $firstUnresolvedKey = $ruleKey;
                    $firstUnresolvedHandler = $handler;
                }

                continue;
            }

            $candidateThreshold = round((float) $rawThreshold, 2);

            if ($bestThreshold === null || $candidateThreshold < $bestThreshold) {
                $bestThreshold = $candidateThreshold;
                $bestRuleKey = $ruleKey;
                $bestRuleHandler = $handler;
            } elseif ($candidateThreshold === $bestThreshold) {
                if (
                    $handler === 'academics.maximum_assigned_units'
                    || $bestRuleHandler !== 'academics.maximum_assigned_units'
                ) {
                    $bestThreshold = $candidateThreshold;
                    $bestRuleKey = $ruleKey;
                    $bestRuleHandler = $handler;
                }
            }
        }

        if ($bestThreshold === null) {
            return [
                'threshold' => null,
                'rule_enabled' => $anyEnabledRule,
                'rule_key' => $firstUnresolvedKey,
                'rule_handler' => $firstUnresolvedHandler,
                'missing_unit_data' => $missingUnitData,
            ];
        }

        return [
            'threshold' => $bestThreshold,
            'rule_enabled' => true,
            'rule_key' => $bestRuleKey,
            'rule_handler' => $bestRuleHandler,
            'missing_unit_data' => $missingUnitData,
        ];
    }

    /** @param array<array-key, mixed> $rule */
    private function isRuleDisabled(array $rule): bool
    {
        if (! array_key_exists('enabled', $rule)) {
            return false;
        }

        $enabled = $rule['enabled'];

        return $enabled === false
            || $enabled === 0
            || $enabled === '0'
            || (is_string($enabled) && mb_strtolower(mb_trim($enabled)) === 'false');
    }

    /**
     * @param  Collection<int, SubjectEnrollment>  $subjects
     * @return array{enrolled_units: float, missing_unit_data: list<array<string, mixed>>}
     */
    private function calculateEnrollmentUnitLoad(Collection $subjects): array
    {
        $totalUnits = 0.0;
        $missingUnitData = [];

        foreach ($subjects as $se) {
            if ($se->subject instanceof Subject) {
                $lec = $this->readNumericUnit($se->subject, 'lecture');
                $lab = $this->readNumericUnit($se->subject, 'laboratory');

                if ($lec !== null || $lab !== null) {
                    $rowUnits = max(0.0, (float) ($lec ?? 0.0)) + max(0.0, (float) ($lab ?? 0.0));
                } else {
                    $subjUnits = $this->readNumericUnit($se->subject, 'units');
                    if ($subjUnits !== null) {
                        $rowUnits = max(0.0, $subjUnits);
                    } else {
                        $rowUnits = 0.0;
                        $missingUnitData[] = [
                            'subject_enrollment_id' => $se->id,
                            'subject_id' => $se->subject_id,
                            'subject_code' => $se->subject->code,
                            'reason' => 'missing_subject_units',
                            'detail' => "Subject #{$se->subject->id} ({$se->subject->code}) has no lecture, laboratory, or total units defined.",
                        ];
                    }
                }
            } else {
                if ($se->subject_id !== null) {
                    $missingUnitData[] = [
                        'subject_enrollment_id' => $se->id,
                        'subject_id' => $se->subject_id,
                        'subject_code' => $se->external_subject_code,
                        'reason' => 'missing_subject_record',
                        'detail' => "Linked curriculum Subject #{$se->subject_id} could not be found.",
                    ];
                } else {
                    $missingUnitData[] = [
                        'subject_enrollment_id' => $se->id,
                        'subject_id' => null,
                        'subject_code' => $se->external_subject_code,
                        'reason' => 'unlinked_external_subject',
                        'detail' => 'Subject enrollment is not linked to a curriculum Subject record.',
                    ];
                }

                $ext = $this->readNumericUnit($se, 'external_subject_units');
                if ($ext !== null) {
                    $rowUnits = max(0.0, $ext);
                } else {
                    $eLec = $this->readNumericUnit($se, 'enrolled_lecture_units');
                    $eLab = $this->readNumericUnit($se, 'enrolled_laboratory_units');
                    if ($eLec !== null || $eLab !== null) {
                        $rowUnits = max(0.0, (float) ($eLec ?? 0.0)) + max(0.0, (float) ($eLab ?? 0.0));
                        if ($rowUnits === 0.0) {
                            $missingUnitData[] = [
                                'subject_enrollment_id' => $se->id,
                                'subject_id' => $se->subject_id,
                                'subject_code' => $se->external_subject_code,
                                'reason' => 'missing_unit_values',
                                'detail' => "Subject enrollment #{$se->id} has zero fallback unit values and no curriculum subject units.",
                            ];
                        }
                    } else {
                        $rowUnits = 0.0;
                        $missingUnitData[] = [
                            'subject_enrollment_id' => $se->id,
                            'subject_id' => $se->subject_id,
                            'subject_code' => $se->external_subject_code,
                            'reason' => 'missing_unit_values',
                            'detail' => "Subject enrollment #{$se->id} has no unit values defined.",
                        ];
                    }
                }
            }

            $totalUnits += $rowUnits;
        }

        return [
            'enrolled_units' => round($totalUnits, 2),
            'missing_unit_data' => $missingUnitData,
        ];
    }

    private function readNumericUnit(Model $model, string $column): ?float
    {
        $raw = $model->getRawOriginal($column);
        if (is_numeric($raw) && is_finite((float) $raw)) {
            return (float) $raw;
        }

        $attr = $model->getAttribute($column);
        if (is_numeric($attr) && is_finite((float) $attr)) {
            return (float) $attr;
        }

        return null;
    }

    /**
     * @return array{
     *     overload_approvals: list<array<string, mixed>>,
     *     pending_overload_requirements: list<array<string, mixed>>
     * }
     */
    private function detectUnitOverloadApprovals(
        StudentEnrollment $enrollment,
        Student $student,
        ?int $effectiveSchoolId,
    ): array {
        $overloadApprovals = [];
        $pendingOverloadRequirements = [];

        // 1. EnrollmentRequirement
        $requirements = $enrollment->relationLoaded('requirements')
            ? $enrollment->requirements
            : $enrollment->requirements()->get();

        foreach ($requirements as $requirement) {
            $key = (string) ($requirement->requirement_key ?? '');
            $label = (string) ($requirement->label ?? '');
            $combined = mb_trim("{$key} {$label}");

            if ($this->isClassCapacityOverloadTerm($combined)) {
                continue;
            }

            if (! $this->isUnitOverloadTerm($combined)) {
                continue;
            }

            $status = mb_strtolower((string) $requirement->status);
            if (
                in_array($status, [EnrollmentRequirement::Verified, EnrollmentRequirement::Waived], true)
                && ! $this->hasNegativeOrPendingOutcome($key)
            ) {
                $overloadApprovals[] = [
                    'source' => 'enrollment_requirement',
                    'record_id' => $requirement->id,
                    'requirement_key' => $requirement->requirement_key,
                    'label' => $requirement->label,
                    'status' => $requirement->status,
                    'actor_id' => $requirement->waived_by ?? $requirement->verified_by,
                    'timestamp' => $this->formatTimestamp($requirement->waived_at ?? $requirement->verified_at ?? $requirement->updated_at),
                    'reason' => $requirement->waiver_reason,
                ];
            } else {
                $pendingOverloadRequirements[] = [
                    'requirement_id' => $requirement->id,
                    'requirement_key' => $requirement->requirement_key,
                    'label' => $requirement->label,
                    'status' => $requirement->status,
                ];
            }
        }

        // 2. EnrollmentWorkflowEvent
        $workflowEvents = $enrollment->relationLoaded('workflowEvents')
            ? $enrollment->workflowEvents
            : $enrollment->workflowEvents()->get();

        foreach ($workflowEvents as $event) {
            $eventType = mb_strtolower(mb_trim((string) $event->event_type));
            if (in_array($eventType, ['transition_failed', 'migration_warning'], true)) {
                continue;
            }

            if ($this->isClassCapacityOverloadTerm($eventType) || $this->hasNegativeOrPendingOutcome($eventType)) {
                continue;
            }

            $rawResult = $event->getAttribute('result');
            $result = is_array($rawResult) ? $rawResult : [];
            $resultStatus = is_string($result['status'] ?? null) ? $result['status'] : '';
            if ($resultStatus !== '' && $this->hasNegativeOrPendingOutcome($resultStatus)) {
                continue;
            }

            if (
                in_array($eventType, self::PositiveWorkflowOverloadEvents, true)
                || $this->hasOverloadApprovalInPayload($result)
            ) {
                $overloadApprovals[] = [
                    'source' => 'workflow_event',
                    'record_id' => $event->id,
                    'event_type' => $event->event_type,
                    'actor_id' => $event->actor_id,
                    'reason' => $event->reason,
                    'timestamp' => $this->formatTimestamp($event->created_at),
                ];
            }
        }

        // 3. Spatie Activity Log
        if (class_exists(Activity::class)) {
            try {
                $activityTable = (new Activity)->getTable();
                if (Schema::hasTable($activityTable)) {
                    $activities = Activity::query()
                        ->where('subject_type', $enrollment->getMorphClass())
                        ->where('subject_id', $enrollment->id)
                        ->get();

                    foreach ($activities as $activity) {
                        $eventName = mb_strtolower(mb_trim((string) ($activity->event ?? '')));
                        if ($this->isClassCapacityOverloadTerm($eventName) || $this->hasNegativeOrPendingOutcome($eventName)) {
                            continue;
                        }

                        $rawProperties = $activity->getAttribute('properties');
                        $properties = $rawProperties instanceof Collection
                            ? $rawProperties->toArray()
                            : (is_array($rawProperties) ? $rawProperties : []);

                        $propStatus = is_string($properties['status'] ?? null) ? $properties['status'] : '';
                        if ($propStatus !== '' && $this->hasNegativeOrPendingOutcome($propStatus)) {
                            continue;
                        }

                        if (
                            in_array($eventName, self::PositiveActivityOverloadEvents, true)
                            || $this->hasOverloadApprovalInPayload($properties)
                        ) {
                            $overloadApprovals[] = [
                                'source' => 'activity_log',
                                'record_id' => $activity->id,
                                'event' => $activity->event,
                                'causer_id' => $activity->causer_id,
                                'description' => $activity->description,
                                'timestamp' => $this->formatTimestamp($activity->created_at),
                            ];
                        }
                    }
                }
            } catch (Throwable) {
                // Activity log table unavailable in minimal test environments.
            }
        }

        // 4. StudentDocumentRecord
        try {
            if (Schema::hasTable('student_document_records')) {
                $documents = StudentDocumentRecord::withoutSchoolScope()
                    ->where('student_id', $student->id)
                    ->when(
                        $effectiveSchoolId !== null,
                        fn ($query) => $query->where(
                            fn ($q) => $q->where('school_id', $effectiveSchoolId)->orWhereNull('school_id'),
                        ),
                    )
                    ->whereIn('status', StudentDocumentRecord::COMPLIANT_STATUSES)
                    ->get();

                foreach ($documents as $document) {
                    $docKey = (string) $document->document_key;
                    if (
                        $this->isClassCapacityOverloadTerm($docKey)
                        || $this->hasNegativeOrPendingOutcome($docKey)
                        || ! $this->isUnitOverloadTerm($docKey)
                    ) {
                        continue;
                    }

                    $overloadApprovals[] = [
                        'source' => 'student_document_record',
                        'record_id' => $document->id,
                        'document_key' => $document->document_key,
                        'status' => $document->status,
                        'verified_by' => $document->verified_by,
                        'timestamp' => $this->formatTimestamp($document->verified_at ?? $document->updated_at),
                    ];
                }
            }
        } catch (Throwable) {
            // Document records table unavailable in minimal test environments.
        }

        return [
            'overload_approvals' => $overloadApprovals,
            'pending_overload_requirements' => $pendingOverloadRequirements,
        ];
    }

    /** @param array<array-key, mixed> $payload */
    private function hasOverloadApprovalInPayload(array $payload): bool
    {
        foreach (['override_unit_overload', 'unit_overload_approved', 'overload_approved', 'dean_overload_approved'] as $flagKey) {
            if ($this->isTruthyApprovalFlag($payload[$flagKey] ?? null)) {
                return true;
            }
        }

        $matchingOverrideTargets = [
            'unit_overload',
            'academics.maximum_assigned_units',
            'eligibility.unit_limit',
        ];

        foreach (['applied_overrides', 'overrides'] as $overridesKey) {
            $overrides = $payload[$overridesKey] ?? null;
            if (! is_array($overrides)) {
                continue;
            }

            foreach ($overrides as $key => $value) {
                if (is_string($value) && in_array($value, $matchingOverrideTargets, true)) {
                    return true;
                }

                if (is_string($key) && in_array($key, $matchingOverrideTargets, true) && $this->isTruthyApprovalFlag($value)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isTruthyApprovalFlag(mixed $value): bool
    {
        return $value === true
            || $value === 1
            || $value === '1'
            || (is_string($value) && mb_strtolower(mb_trim($value)) === 'true');
    }

    private function isClassCapacityOverloadTerm(string $text): bool
    {
        $normalized = str_replace(['_', '-'], ' ', $text);

        return preg_match('/\b(class\s+overload|seat\s+overload|capacity\s+overload|section\s+overload|force\s+overload)\b/i', $normalized) === 1
            || preg_match('/(class_overload|seat_overload|capacity_overload|section_overload|force_overload)/i', $text) === 1;
    }

    private function isUnitOverloadTerm(string $text): bool
    {
        $normalized = str_replace(['_', '-'], ' ', $text);

        return preg_match('/(unit_overload|overload_permit|dean_overload|dean_permit|unit_limit_waiver|unit_limit_override|\boverload\b)/i', $text) === 1
            || preg_match('/\b(unit\s+overload|overload\s+permit|dean\s+overload|dean\s+permit|unit\s+limit\s+waiver|unit\s+limit\s+override|overload)\b/i', $normalized) === 1;
    }

    private function hasNegativeOrPendingOutcome(string $text): bool
    {
        $normalized = str_replace(['_', '-'], ' ', $text);

        return preg_match('/\b(denied|rejected|reverted|revoked|cancelled|canceled|requested|pending|exceeded|failed|blocked|violation)\b/i', $normalized) === 1;
    }

    private function readNullableInt(Model $model, string $column): ?int
    {
        $value = $model->getAttribute($column);

        return is_numeric($value) ? (int) $value : null;
    }

    private function formatTimestamp(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toIso8601String();
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function resolveEffectiveSchoolId(StudentEnrollment $enrollment, Student $student, ?School $school): ?int
    {
        if ($enrollment->school_id !== null) {
            return (int) $enrollment->school_id;
        }

        if ($student->school_id !== null) {
            return (int) $student->school_id;
        }

        return $school instanceof School ? (int) $school->id : null;
    }

    /** @return array<string, mixed> */
    private function normalizeConfiguration(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $normalized = [];
        foreach ($raw as $k => $v) {
            if (is_string($k)) {
                $normalized[$k] = $v;
            }
        }

        return $normalized;
    }

    /** @return array<string, string> */
    private function normalizeScopeMap(mixed $rawScope): array
    {
        if (! is_array($rawScope)) {
            return [];
        }

        $normalized = [];
        foreach ($rawScope as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $normalized[$k] = (string) $v;
            }
        }

        return $normalized;
    }

    /** @param array<string, mixed> $policySource */
    private function formatPolicySourceLabel(array $policySource): string
    {
        $mode = $policySource['resolution_mode'] ?? 'none';
        $policyName = is_string($policySource['policy_name'] ?? null) ? $policySource['policy_name'] : null;
        $version = isset($policySource['version']) && is_numeric($policySource['version']) ? (int) $policySource['version'] : null;

        if ($mode === 'pinned_snapshot') {
            $snapshotId = isset($policySource['snapshot_id']) && is_numeric($policySource['snapshot_id'])
                ? (int) $policySource['snapshot_id']
                : null;
            $label = $snapshotId !== null ? "pinned policy snapshot #{$snapshotId}" : 'pinned policy snapshot';
            if ($policyName !== null) {
                $label .= " ({$policyName}".($version !== null ? " v{$version}" : '').')';
            }

            return $label;
        }

        if ($mode === 'effective_policy') {
            $label = 'effective enrollment policy';
            if ($policyName !== null) {
                $label .= " '{$policyName}'";
            }
            if ($version !== null) {
                $label .= " (v{$version})";
            }

            return $label;
        }

        return 'no active enrollment policy';
    }

    private function formatUnits(float $units): string
    {
        $rounded = round($units, 2);

        return floor($rounded) === $rounded
            ? (string) (int) $rounded
            : mb_rtrim(mb_rtrim(number_format($rounded, 2, '.', ''), '0'), '.');
    }
}
