<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Enrollment\EnrollmentContext;
use App\Data\Enrollment\EnrollmentSubmissionData;
use App\Enrollment\EnrollmentFeeCalculator;
use App\Enrollment\EnrollmentPolicyResolver;
use App\Enrollment\EnrollmentWorkflowCoordinator;
use App\Enums\EnrollStat;
use App\Features\DynamicEnrollmentPolicies;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use BackedEnum;
use DomainException;
use Exception;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Pennant\Feature;
use Throwable;

/**
 * Handles continuing-student self-service re-enrollment / pre-advising options
 * and submission for authenticated students via the mobile/web API.
 */
final class StudentContinuingEnrollmentService
{
    public const int MAX_UNITS = 27;

    public const int MIN_UNITS = 1;

    public function __construct(
        private readonly StudentTermEnrollmentStateService $stateService,
        private readonly GeneralSettingsService $generalSettings,
        private readonly GradingSystemService $gradingSystem,
        private readonly GradeEvaluationService $gradeEvaluator,
        private readonly EnrollmentFeeCalculator $feeCalculator,
        private readonly EnrollmentWorkflowCoordinator $workflowCoordinator,
        private readonly EnrollmentService $enrollmentService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function options(Student $student): array
    {
        $student->loadMissing(['Course', 'shsStrand']);
        $settings = $this->generalSettings->getGlobalSettingsModel();
        $currencySymbol = $this->resolveCurrencySymbol($settings?->currency);

        $state = $this->stateService->resolve(
            student: $student,
            settings: $settings,
            currencySymbol: $currencySymbol,
        );

        $schoolYear = (string) ($state['current_term']['school_year'] ?? $this->generalSettings->getCurrentSchoolYearString());
        $semester = (int) ($state['current_term']['semester'] ?? $this->generalSettings->getCurrentSemester());
        $schoolYearVariants = $this->schoolYearVariants($schoolYear);

        $course = $student->Course;
        $academicYear = max(1, min(6, (int) ($student->academic_year ?: 1)));
        $miscFee = $course?->getMiscellaneousFee();

        $subjects = [];
        $recommendedIds = [];

        if ($student->course_id !== null) {
            [$passedIds, $passedCodes] = $this->resolvePassedSubjects($student);
            $openSubjectCodes = $this->resolveOpenClassSubjectCodes($student, $schoolYearVariants, $semester);
            $feeConfig = $this->resolveFeeConfiguration($student, $schoolYear, $semester, $academicYear);

            $curriculumSubjects = Subject::withoutSchoolScope()
                ->with(['course' => static fn ($q) => $q->withoutSchoolScope()])
                ->where('course_id', $student->course_id)
                ->orderBy('academic_year')
                ->orderBy('semester')
                ->orderBy('code')
                ->get();

            $subjectLookupById = $curriculumSubjects->keyBy('id');

            foreach ($curriculumSubjects as $subject) {
                $subjectId = (int) $subject->id;
                $normalizedCode = $this->normalizeCode((string) $subject->code);

                if (isset($passedIds[$subjectId]) || ($normalizedCode !== '' && isset($passedCodes[$normalizedCode]))) {
                    continue;
                }

                $missingPrereqs = $this->missingPrerequisites($subject, $passedIds, $passedCodes, $subjectLookupById);
                $prereqsMet = $missingPrereqs === [];
                $hasOpenClass = $normalizedCode !== '' && isset($openSubjectCodes[$normalizedCode]);
                $fees = $this->feeCalculator->subject($subject->toArray(), $feeConfig, false);
                $estimatedFee = round((float) $fees['lecture_fee'] + (float) $fees['laboratory_fee'], 2);

                $subjectYear = (int) ($subject->academic_year ?? 1);
                $subjectSem = (int) ($subject->semester ?? 1);
                $isRecommended = $prereqsMet
                    && $subjectSem === $semester
                    && $subjectYear <= $academicYear;

                $subjects[] = [
                    'id' => $subjectId,
                    'code' => (string) $subject->code,
                    'title' => (string) $subject->title,
                    'units' => max(0, (int) $subject->units),
                    'lecture_units' => max(0, (int) ($subject->lecture ?? 0)),
                    'laboratory_units' => max(0, (int) ($subject->laboratory ?? 0)),
                    'academic_year' => $subjectYear,
                    'semester' => $subjectSem,
                    'has_open_class' => $hasOpenClass,
                    'recommended' => $isRecommended,
                    'prerequisites_met' => $prereqsMet,
                    'missing_prerequisites' => $missingPrereqs,
                    'estimated_fee' => $estimatedFee,
                ];
            }

            // Build default recommended selection capped within MAX_UNITS
            $runningUnits = 0;
            foreach ($subjects as $row) {
                if (! $row['recommended']) {
                    continue;
                }
                if ($runningUnits + $row['units'] > self::MAX_UNITS) {
                    continue;
                }
                $recommendedIds[] = $row['id'];
                $runningUnits += $row['units'];
            }

            // Fallback: if student is promoted ahead of curriculum year, recommend earliest eligible current-sem subjects
            if ($recommendedIds === []) {
                foreach ($subjects as $idx => $row) {
                    if (! $row['prerequisites_met'] || $row['semester'] !== $semester) {
                        continue;
                    }
                    if ($runningUnits + $row['units'] > self::MAX_UNITS) {
                        break;
                    }
                    $subjects[$idx]['recommended'] = true;
                    $recommendedIds[] = $row['id'];
                    $runningUnits += $row['units'];
                }
            }
        }

        $canSubmit = (bool) ($state['can_self_enroll'] ?? false)
            && $student->course_id !== null
            && $subjects !== [];

        return [
            'can_submit' => $canSubmit,
            'enrollment_status' => $state,
            'student' => [
                'id' => (int) $student->id,
                'student_id' => (string) $student->student_id,
                'academic_year' => $academicYear,
                'course_id' => $student->course_id !== null ? (int) $student->course_id : null,
                'course_code' => $course?->code,
                'course_title' => $course?->title,
            ],
            'term' => $state['current_term'],
            'currency' => $currencySymbol,
            'miscellaneous_fee' => $miscFee !== null ? round($miscFee, 2) : null,
            'miscellaneous_fee_configured' => $miscFee !== null,
            'min_units' => self::MIN_UNITS,
            'max_units' => self::MAX_UNITS,
            'recommended_subject_ids' => $recommendedIds,
            'subjects' => $subjects,
        ];
    }

    /**
     * @param  list<int>  $subjectIds
     * @return array<string, mixed>
     *
     * @throws DomainException
     */
    public function submit(
        Student $student,
        User $actor,
        array $subjectIds,
        ?int $academicYear = null,
        ?string $remarks = null,
    ): array {
        $student->loadMissing(['Course', 'shsStrand']);
        $settings = $this->generalSettings->getGlobalSettingsModel();
        $currencySymbol = $this->resolveCurrencySymbol($settings?->currency);

        $state = $this->stateService->resolve(
            student: $student,
            settings: $settings,
            currencySymbol: $currencySymbol,
        );

        $this->assertEligibleForSubmission($student, $state);

        $schoolYear = (string) ($state['current_term']['school_year'] ?? $this->generalSettings->getCurrentSchoolYearString());
        $semester = (int) ($state['current_term']['semester'] ?? $this->generalSettings->getCurrentSemester());
        $schoolYearVariants = $this->schoolYearVariants($schoolYear);
        $targetYear = max(1, min(6, (int) ($academicYear ?? $student->academic_year ?: 1)));

        $existing = StudentEnrollment::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('student_id', $student->id)
            ->whereIn('school_year', $schoolYearVariants)
            ->where('semester', $semester)
            ->latest('id')
            ->first();

        if ($existing instanceof StudentEnrollment) {
            $terminalOutcome = mb_strtolower(mb_trim((string) ($existing->terminal_outcome ?? '')));
            $rawStatus = mb_strtolower(mb_trim((string) ($existing->status ?? '')));
            $isCancelled = in_array($terminalOutcome, ['cancelled', 'rejected', 'withdrawn', 'declined'], true)
                || str_contains($rawStatus, 'cancel')
                || str_contains($rawStatus, 'reject')
                || str_contains($rawStatus, 'withdraw');

            if (! $isCancelled) {
                throw new DomainException('An enrollment request for this term is already on file.');
            }
        }

        $requestedIds = array_values(array_unique(array_map(static fn (mixed $id): int => (int) $id, $subjectIds)));
        if ($requestedIds === []) {
            throw new DomainException('Please select at least one subject to enroll in.');
        }

        $curriculumSubjects = Subject::withoutSchoolScope()
            ->with(['course' => static fn ($q) => $q->withoutSchoolScope()])
            ->where('course_id', $student->course_id)
            ->get()
            ->keyBy('id');

        $selectedSubjects = collect($requestedIds)
            ->map(static fn (int $id): ?Subject => $curriculumSubjects->get($id))
            ->filter();

        if ($selectedSubjects->count() !== count($requestedIds)) {
            throw new DomainException('One or more selected subjects do not belong to your degree program.');
        }

        [$passedIds, $passedCodes] = $this->resolvePassedSubjects($student);

        $totalUnits = 0;
        foreach ($selectedSubjects as $subject) {
            /** @var Subject $subject */
            $normCode = $this->normalizeCode((string) $subject->code);
            if (isset($passedIds[(int) $subject->id]) || ($normCode !== '' && isset($passedCodes[$normCode]))) {
                throw new DomainException("You have already completed {$subject->code}. Remove it from your selection.");
            }

            $missingPrereqs = $this->missingPrerequisites($subject, $passedIds, $passedCodes, $curriculumSubjects);
            if ($missingPrereqs !== []) {
                throw new DomainException(sprintf(
                    '%s requires %s before enrolling. Contact your Department Head for special advising.',
                    (string) $subject->code,
                    implode(', ', $missingPrereqs),
                ));
            }

            $totalUnits += max(0, (int) $subject->units);
        }

        if ($totalUnits > self::MAX_UNITS) {
            throw new DomainException(sprintf(
                'Selected load (%d units) exceeds the standard %d-unit limit. Visit the Registrar or Department Head for an overload request.',
                $totalUnits,
                self::MAX_UNITS,
            ));
        }

        $feeConfig = $this->resolveFeeConfiguration($student, $schoolYear, $semester, $targetYear);
        $computedSubjects = $selectedSubjects
            ->map(function (Subject $subject) use ($feeConfig): array {
                $fees = $this->feeCalculator->subject($subject->toArray(), $feeConfig, false);

                return [
                    'subject_id' => (int) $subject->id,
                    'is_modular' => false,
                    'lecture_fee' => $fees['lecture_fee'],
                    'laboratory_fee' => $fees['laboratory_fee'],
                    'enrolled_lecture_units' => max(0, (int) ($subject->lecture ?? 0)),
                    'enrolled_laboratory_units' => max(0, (int) ($subject->laboratory ?? 0)),
                ];
            })
            ->values()
            ->all();

        $schoolId = $student->school_id !== null ? (int) $student->school_id : null;
        $trimmedRemarks = is_string($remarks) && mb_trim($remarks) !== '' ? mb_trim($remarks) : null;

        $enrollment = DB::transaction(function () use (
            $student,
            $actor,
            $schoolId,
            $schoolYear,
            $semester,
            $targetYear,
            $computedSubjects,
            $trimmedRemarks,
        ): StudentEnrollment {
            $priorCancelledAttempts = StudentEnrollment::withTrashed()
                ->where('student_id', $student->id)
                ->whereIn('school_year', StudentEnrollment::schoolYearVariants($schoolYear))
                ->where('semester', $semester)
                ->whereIn('terminal_outcome', ['cancelled', 'rejected'])
                ->count();
            $idempotencyKey = sprintf(
                'continuing-%d-%s-%d%s',
                $student->id,
                str_replace(' ', '', $schoolYear),
                $semester,
                $priorCancelledAttempts > 0 ? '-attempt-'.($priorCancelledAttempts + 1) : '',
            );

            $submission = new EnrollmentSubmissionData(
                enrollmentAttributes: [
                    'school_id' => $schoolId,
                    'student_id' => $student->id,
                    'course_id' => $student->course_id,
                    'semester' => $semester,
                    'academic_year' => $targetYear,
                    'school_year' => $schoolYear,
                    'status' => EnrollStat::Pending->value,
                    'remarks' => $trimmedRemarks,
                ],
                subjects: $computedSubjects,
                billingOverrides: ['discount_percentage' => 0, 'downpayment' => 0],
                channel: 'continuing',
                idempotencyKey: $idempotencyKey,
                actor: $actor,
            );

            return $this->workflowCoordinator->submit(
                $submission,
                function (StudentEnrollment $legacyEnrollment) use ($computedSubjects, $schoolId, $student, $targetYear, $schoolYear, $semester): void {
                    foreach ($computedSubjects as $subjectData) {
                        $legacyEnrollment->subjectsEnrolled()->create([
                            ...$subjectData,
                            'school_id' => $schoolId,
                            'class_id' => null,
                            'student_id' => $student->id,
                            'academic_year' => $targetYear,
                            'school_year' => $schoolYear,
                            'semester' => $semester,
                        ]);
                    }

                    $this->enrollmentService->createStudentTuition($legacyEnrollment, [
                        'subjectsEnrolled' => $computedSubjects,
                        'discount' => 0,
                        'downpayment' => 0,
                        'additionalFees' => [],
                    ]);
                },
            );
        });

        $this->notifyAdminsOfReEnrollment($enrollment, $student, $schoolYear, $semester);

        $enrollment->loadMissing('studentTuition');
        $tuition = $enrollment->studentTuition;
        $estimatedTotal = $tuition !== null
            ? round((float) ($tuition->overall_tuition > 0 ? $tuition->overall_tuition : $tuition->total_tuition), 2)
            : 0.0;

        $freshState = $this->stateService->resolve(
            student: $student->fresh(['Course', 'shsStrand']) ?? $student,
            settings: $settings,
            currencySymbol: $currencySymbol,
        );

        return [
            'enrollment_id' => (int) $enrollment->id,
            'status' => (string) ($enrollment->status ?? EnrollStat::Pending->value),
            'subjects_count' => count($computedSubjects),
            'total_units' => $totalUnits,
            'estimated_tuition' => $estimatedTotal,
            'estimated_tuition_formatted' => $currencySymbol.number_format($estimatedTotal, 2),
            'enrollment_status' => $freshState,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     *
     * @throws DomainException
     */
    private function assertEligibleForSubmission(Student $student, array $state): void
    {
        if ($student->course_id === null) {
            throw new DomainException('Your student record has no assigned program. Please visit the Registrar to enroll.');
        }

        $currentState = (string) ($state['state'] ?? '');
        if ($currentState === StudentTermEnrollmentStateService::STATE_ENROLLED) {
            throw new DomainException('You are already officially enrolled for the current term.');
        }
        if ($currentState === StudentTermEnrollmentStateService::STATE_IN_PROGRESS) {
            throw new DomainException('You already have an enrollment request in progress for the current term.');
        }
        if ($currentState === StudentTermEnrollmentStateService::STATE_BLOCKED) {
            throw new DomainException('You have an active hold that must be cleared before enrolling.');
        }
        if ($currentState === StudentTermEnrollmentStateService::STATE_FORMER || $currentState === StudentTermEnrollmentStateService::STATE_ON_LEAVE) {
            throw new DomainException('Your current student status is not eligible for online self-enrollment. Please coordinate with the Registrar.');
        }
        if ($currentState === StudentTermEnrollmentStateService::STATE_CLOSED) {
            throw new DomainException('The enrollment window for this term is currently closed.');
        }
        if (! (bool) ($state['can_self_enroll'] ?? false)) {
            throw new DomainException('Online self-enrollment is currently disabled. Please visit the Registrar or Department Head counter to enroll.');
        }
    }

    /**
     * @return array{0: array<int, true>, 1: array<string, true>}
     */
    private function resolvePassedSubjects(Student $student): array
    {
        $passedIds = [];
        $passedCodes = [];
        $gradingConfig = $this->gradingSystem->getConfig($student->school);

        try {
            $subjectEnrollments = SubjectEnrollment::withoutSchoolScope()
                ->with(['subject' => static fn ($q) => $q->withoutSchoolScope()])
                ->where('student_id', $student->id)
                ->get();

            foreach ($subjectEnrollments as $row) {
                if (! $this->isEnrollmentPassed($row, $gradingConfig)) {
                    continue;
                }
                if ($row->subject_id !== null) {
                    $passedIds[(int) $row->subject_id] = true;
                }
                if ($row->credited_subject_id !== null) {
                    $passedIds[(int) $row->credited_subject_id] = true;
                }
                $code = $this->normalizeCode((string) ($row->subject?->code ?? $row->external_subject_code ?? ''));
                if ($code !== '') {
                    $passedCodes[$code] = true;
                }
            }
        } catch (Throwable) {
        }

        try {
            $classEnrollments = ClassEnrollment::withoutSchoolScope()
                ->with(['class' => static fn ($q) => $q->withoutSchoolScope()])
                ->where('student_id', $student->id)
                ->whereNotNull('total_average')
                ->get();

            foreach ($classEnrollments as $row) {
                $evaluation = $this->gradeEvaluator->evaluate($row->total_average, $gradingConfig, ['classification' => 'internal']);
                if (! in_array($evaluation['outcome'] ?? null, ['pass', 'passed'], true)) {
                    continue;
                }
                $class = $row->class;
                if ($class?->subject_id !== null) {
                    $passedIds[(int) $class->subject_id] = true;
                }
                $code = $this->normalizeCode((string) ($class?->subject_code ?? ''));
                if ($code !== '') {
                    $passedCodes[$code] = true;
                }
            }
        } catch (Throwable) {
        }

        return [$passedIds, $passedCodes];
    }

    /**
     * @param  array<string, mixed>  $gradingConfig
     */
    private function isEnrollmentPassed(SubjectEnrollment $enrollment, array $gradingConfig): bool
    {
        if ((bool) ($enrollment->is_credited ?? false)) {
            return true;
        }
        if (in_array(mb_strtolower((string) ($enrollment->grade_outcome ?? '')), ['pass', 'passed'], true)) {
            return true;
        }

        $hasGrade = $enrollment->grade !== null && $enrollment->grade !== '';
        $hasSymbol = $enrollment->grade_symbol !== null && mb_trim((string) $enrollment->grade_symbol) !== '';
        if (! $hasGrade && ! $hasSymbol) {
            return false;
        }

        $raw = $hasSymbol ? (string) $enrollment->grade_symbol : $enrollment->grade;
        $evaluation = $this->gradeEvaluator->evaluate($raw, $gradingConfig, [
            'classification' => $enrollment->classification,
        ]);

        return in_array($evaluation['outcome'] ?? null, ['pass', 'passed'], true);
    }

    /**
     * @param  array<int, true>  $passedIds
     * @param  array<string, true>  $passedCodes
     * @param  Collection<int, Subject>  $subjectLookupById
     * @return list<string>
     */
    private function missingPrerequisites(
        Subject $subject,
        array $passedIds,
        array $passedCodes,
        Collection $subjectLookupById,
    ): array {
        $raw = $subject->pre_riquisite;
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        $tokens = [];
        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (is_scalar($item)) {
                    $val = mb_trim((string) $item);
                    if ($val !== '' && mb_strtolower($val) !== 'none') {
                        $tokens[] = $val;
                    }
                }
            }
        } elseif (is_string($raw)) {
            foreach (explode(',', $raw) as $part) {
                $val = mb_trim($part);
                if ($val !== '' && mb_strtolower($val) !== 'none') {
                    $tokens[] = $val;
                }
            }
        }

        $missing = [];
        foreach ($tokens as $token) {
            if (ctype_digit($token)) {
                $prereqId = (int) $token;
                if (isset($passedIds[$prereqId])) {
                    continue;
                }
                /** @var Subject|null $prereqSubject */
                $prereqSubject = $subjectLookupById->get($prereqId);
                $prereqCode = $prereqSubject !== null ? $this->normalizeCode((string) $prereqSubject->code) : '';
                if ($prereqCode !== '' && isset($passedCodes[$prereqCode])) {
                    continue;
                }
                $missing[] = $prereqSubject !== null ? (string) $prereqSubject->code : "Subject #{$prereqId}";
            } else {
                $norm = $this->normalizeCode($token);
                if ($norm === '' || isset($passedCodes[$norm])) {
                    continue;
                }
                $missing[] = $token;
            }
        }

        return array_values(array_unique($missing));
    }

    /**
     * @param  list<string>  $schoolYearVariants
     * @return array<string, true>
     */
    private function resolveOpenClassSubjectCodes(Student $student, array $schoolYearVariants, int $semester): array
    {
        $codes = [];
        try {
            $classes = Classes::withoutSchoolScope()
                ->whereIn('school_year', $schoolYearVariants)
                ->where('semester', $semester)
                ->get(['subject_id', 'subject_ids', 'subject_code', 'course_codes']);

            foreach ($classes as $class) {
                if (is_array($class->course_codes) && $class->course_codes !== []) {
                    $allowedCourses = array_map(strval(...), $class->course_codes);
                    if (! in_array((string) $student->course_id, $allowedCourses, true)) {
                        continue;
                    }
                }

                if (is_string($class->subject_code) && mb_trim($class->subject_code) !== '') {
                    foreach (explode(',', $class->subject_code) as $part) {
                        $norm = $this->normalizeCode($part);
                        if ($norm !== '') {
                            $codes[$norm] = true;
                        }
                    }
                }
            }
        } catch (Throwable) {
        }

        return $codes;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveFeeConfiguration(Student $student, string $schoolYear, int $semester, int $academicYear): array
    {
        $policyBillingConfig = [];
        try {
            if (Feature::active(DynamicEnrollmentPolicies::class) && $student->course_id !== null) {
                $context = new EnrollmentContext(
                    schoolId: $student->school_id !== null ? (int) $student->school_id : null,
                    studentType: $student->student_type instanceof BackedEnum
                        ? (string) $student->student_type->value
                        : (is_string($student->student_type) ? $student->student_type : null),
                    courseId: (int) $student->course_id,
                    schoolYear: $schoolYear,
                    semester: $semester,
                    yearLevel: $academicYear,
                    channel: 'continuing',
                    student: $student,
                );
                $policyBillingConfig = data_get(
                    app(EnrollmentPolicyResolver::class)->resolve($context)->configuration,
                    'billing.configuration',
                    [],
                );
            }
        } catch (Throwable) {
            $policyBillingConfig = [];
        }

        return [
            ...EnrollmentFeeCalculator::Defaults,
            ...(is_array($policyBillingConfig) ? $policyBillingConfig : []),
            'course_lecture_rate_per_unit' => data_get($policyBillingConfig, 'course_lecture_rate_per_unit') ?? (float) ($student->Course?->lec_per_unit ?? 0),
            'course_laboratory_rate_per_unit' => data_get($policyBillingConfig, 'course_laboratory_rate_per_unit') ?? (float) ($student->Course?->lab_per_unit ?? 0),
        ];
    }

    private function notifyAdminsOfReEnrollment(StudentEnrollment $enrollment, Student $student, string $schoolYear, int $semester): void
    {
        try {
            $enrollmentSchoolId = $enrollment->school_id;
            $admins = User::query()
                ->whereNotNull('role')
                ->when($enrollmentSchoolId !== null, static function ($query) use ($enrollmentSchoolId): void {
                    $query->where(static function ($schoolQuery) use ($enrollmentSchoolId): void {
                        $schoolQuery->where('school_id', $enrollmentSchoolId)
                            ->orWhereNull('school_id');
                    });
                })
                ->whereIn('role', [
                    'developer',
                    'super_admin',
                    'admin',
                    'dean',
                    'department_head',
                    'program_chair',
                    'registrar',
                    'assistant_registrar',
                ])
                ->get();

            if ($admins->isEmpty()) {
                return;
            }

            $semLabel = match ($semester) {
                1 => '1st Semester',
                2 => '2nd Semester',
                3 => 'Summer Term',
                default => "Semester {$semester}",
            };

            FilamentNotification::make()
                ->title('New Mobile Re-Enrollment Submitted')
                ->body(sprintf(
                    '%s %s (ID: %s) submitted a continuing re-enrollment for %s, %s.',
                    (string) $student->first_name,
                    (string) $student->last_name,
                    (string) $student->student_id,
                    $semLabel,
                    $schoolYear,
                ))
                ->icon('heroicon-o-user-plus')
                ->success()
                ->sendToDatabase($admins);
        } catch (Exception $e) {
            Log::warning('Admin notification failed for mobile continuing enrollment', [
                'enrollment_id' => $enrollment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function schoolYearVariants(string $schoolYear): array
    {
        $normalized = GeneralSettingsService::normalizeSchoolYear($schoolYear);
        $compact = str_replace(' ', '', $normalized);

        return array_values(array_unique(array_filter([$normalized, $compact], static fn (string $v): bool => $v !== '')));
    }

    private function normalizeCode(string $code): string
    {
        return mb_strtoupper(mb_trim($code));
    }

    private function resolveCurrencySymbol(?string $currency): string
    {
        $code = mb_strtoupper(mb_trim((string) ($currency ?? 'PHP')));

        return $code === 'USD' ? '$' : '₱';
    }
}
