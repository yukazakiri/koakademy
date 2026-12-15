<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Enums\EnrollStat;
use App\Enums\StudentStatus;
use App\Features\Toggles\OnlineCollegeEnrollment;
use App\Features\Toggles\OnlineTesdaEnrollment;
use App\Models\ClassEnrollment;
use App\Models\EnrollmentPeriod;
use App\Models\GeneralSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTuition;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Laravel\Pennant\Feature;
use Throwable;

/**
 * Resolves the authoritative current-term enrollment state, progress stepper,
 * enrollment window, active blockers, historical term summary, and Digital ID
 * validity for any student across Web and Mobile portals.
 */
final class StudentTermEnrollmentStateService
{
    public const string STATE_ENROLLED = 'enrolled';

    public const string STATE_IN_PROGRESS = 'in_progress';

    public const string STATE_ELIGIBLE = 'eligible';

    public const string STATE_BLOCKED = 'blocked';

    public const string STATE_CLOSED = 'closed';

    public const string STATE_ON_LEAVE = 'on_leave';

    public const string STATE_GRADUATED = 'graduated';

    public const string STATE_FORMER = 'former';

    public function __construct(
        private readonly GeneralSettingsService $generalSettings,
        private readonly EnrollmentPeriodService $enrollmentPeriodService,
        private readonly StudentHoldService $holdService,
        private readonly StudentConfigurationService $studentConfig,
    ) {}

    /**
     * @param  Collection<int, ClassEnrollment>|null  $currentClassEnrollments
     * @return array<string, mixed>
     */
    public function resolve(
        Student $student,
        ?Collection $currentClassEnrollments = null,
        ?GeneralSetting $settings = null,
        ?string $currencySymbol = null,
    ): array {
        $settings ??= $this->generalSettings->getGlobalSettingsModel();
        $periodMeta = $student->getCurrentAcademicPeriod();
        $schoolYear = GeneralSettingsService::normalizeSchoolYear(
            (string) ($periodMeta['school_year'] ?? $this->generalSettings->getCurrentSchoolYearString()),
        );
        $semester = (int) ($periodMeta['semester'] ?? $settings?->semester ?? $this->generalSettings->getCurrentSemester());
        $compactSchoolYear = str_replace(' ', '', $schoolYear);
        $schoolYearVariants = array_values(array_unique(array_filter(
            [
                ...(array) ($periodMeta['school_year_variants'] ?? []),
                $schoolYear,
                $compactSchoolYear,
            ],
            static fn (mixed $v): bool => is_string($v) && mb_trim($v) !== '',
        )));
        if ($schoolYearVariants === []) {
            $schoolYearVariants = [$schoolYear];
        }

        $termShort = $this->semesterLabel($semester);
        $termLabel = "{$termShort} · A.Y. {$schoolYear}";

        $currentClasses = $currentClassEnrollments ?? $student->getCurrentClasses();
        $hasCurrentClasses = $currentClasses->isNotEmpty();

        // Check StudentEnrollment records for the current term (school-scope safe for API calls)
        $currentEnrollment = $this->findCurrentTermEnrollment($student, $schoolYearVariants, $semester);
        $hasAnyPastHistory = $this->hasHistoricalRecords($student, $schoolYearVariants, $semester);

        $enrollmentStatusRaw = (string) ($currentEnrollment?->status ?? '');
        $terminalOutcome = mb_strtolower(mb_trim((string) ($currentEnrollment?->terminal_outcome ?? '')));
        $normalizedEnrollStatus = mb_strtolower(mb_trim($enrollmentStatusRaw));

        $isRejectedOrCancelled = $currentEnrollment instanceof StudentEnrollment && (
            in_array($terminalOutcome, ['cancelled', 'rejected', 'withdrawn', 'declined'], true)
            || str_contains($normalizedEnrollStatus, 'cancel')
            || str_contains($normalizedEnrollStatus, 'reject')
            || str_contains($normalizedEnrollStatus, 'withdraw')
        );

        $isOfficiallyEnrolledRecord = $currentEnrollment instanceof StudentEnrollment
            && ! $isRejectedOrCancelled
            && (
                in_array($terminalOutcome, ['completed', 'enrolled'], true)
                || in_array($normalizedEnrollStatus, [
                    mb_strtolower(EnrollStat::Enrolled->value),
                    mb_strtolower(EnrollStat::VerifiedByCashier->value),
                    'officially enrolled',
                    'completed',
                ], true)
            );

        $isInProgressRecord = $currentEnrollment instanceof StudentEnrollment
            && ! $isRejectedOrCancelled
            && ! $isOfficiallyEnrolledRecord;

        $isEnrolledCurrentTerm = $hasCurrentClasses || $isOfficiallyEnrolledRecord;

        // Lifecycle student status
        $studentStatusEnum = $student->status instanceof StudentStatus
            ? $student->status
            : StudentStatus::tryFrom(mb_strtolower(mb_trim((string) ($student->status ?? ''))));
        $studentStatusValue = $studentStatusEnum?->value ?? mb_strtolower(mb_trim((string) ($student->status ?? 'enrolled')));
        $studentStatusLabel = $studentStatusEnum?->getLabel() ?? ucfirst(str_replace('_', ' ', $studentStatusValue ?: 'Enrolled'));

        $isGraduated = $studentStatusEnum === StudentStatus::Graduated || $studentStatusValue === 'graduated';
        $isFormer = ! $isGraduated && (
            $studentStatusEnum?->isFormer()
            ?? in_array($studentStatusValue, ['transferred', 'withdrawn', 'dropped'], true)
        );
        $isOnLeave = $studentStatusEnum === StudentStatus::OnLeave || $studentStatusValue === 'on_leave';

        // Enrollment window / period status
        $periodInfo = $this->resolvePeriodInfo($student, $schoolYear, $schoolYearVariants, $semester, $settings);

        // Active holds, prior unpaid balances, and missing Registrar documents
        $currency = $currencySymbol ?? $this->resolveCurrencySymbol($settings);
        $blockers = $this->collectBlockers($student, $schoolYearVariants, $semester, $currency, $isEnrolledCurrentTerm || $isGraduated || $isFormer);
        $hasHardBlocker = collect($blockers)->contains(static fn (array $b): bool => (bool) ($b['blocking'] ?? false));

        // Canonical enrollment state
        $state = match (true) {
            $isEnrolledCurrentTerm => self::STATE_ENROLLED,
            $isGraduated => self::STATE_GRADUATED,
            $isFormer => self::STATE_FORMER,
            $isInProgressRecord => self::STATE_IN_PROGRESS,
            $isOnLeave => self::STATE_ON_LEAVE,
            $hasHardBlocker => self::STATE_BLOCKED,
            ! $periodInfo['is_open'] => self::STATE_CLOSED,
            default => self::STATE_ELIGIBLE,
        };

        $canSelfEnroll = $state === self::STATE_ELIGIBLE
            && (bool) $periodInfo['online_enrollment_enabled']
            && (bool) $periodInfo['is_open'];

        $journey = $this->buildJourneyPayload(
            enrollment: $isRejectedOrCancelled ? null : $currentEnrollment,
            isEnrolledCurrentTerm: $isEnrolledCurrentTerm,
            currency: $currency,
        );

        $alumniSummary = $isGraduated ? $this->buildAlumniSummary($student, $currency) : null;
        $yearGraduated = $alumniSummary['year_graduated'] ?? null;

        // Digital ID validity: active students enrolled this term (or legacy records with no term history yet)
        $digitalIdValid = match (true) {
            $isEnrolledCurrentTerm && ! $isGraduated && ! $isFormer && ! $isOnLeave => true,
            $isGraduated || $isFormer || $isOnLeave || $isInProgressRecord => false,
            $hasAnyPastHistory => false,
            default => $studentStatusEnum === StudentStatus::Enrolled || $studentStatusValue === 'enrolled',
        };
        $digitalIdBadge = match (true) {
            $digitalIdValid => 'Enrolled',
            $isGraduated => $yearGraduated !== null ? "Alumni · Class of {$yearGraduated}" : 'Alumni',
            $isFormer => $studentStatusLabel,
            $isOnLeave => 'On Leave',
            $isInProgressRecord => 'Enrollment In Progress',
            default => 'Not Enrolled (Current Term)',
        };

        [$headline, $message] = $this->buildStateCopy(
            state: $state,
            termShort: $termShort,
            termLabel: $termLabel,
            studentStatusLabel: $studentStatusLabel,
            yearGraduated: $yearGraduated,
            journey: $journey,
            period: $periodInfo,
            blockers: $blockers,
        );

        return [
            'state' => $state,
            'is_enrolled_current_term' => $isEnrolledCurrentTerm,
            'has_past_history' => $hasAnyPastHistory,
            'can_self_enroll' => $canSelfEnroll,
            'student_status' => $studentStatusValue,
            'student_status_label' => $studentStatusLabel,
            'current_term' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
                'term_short' => $termShort,
                'term_label' => $termLabel,
            ],
            'headline' => $headline,
            'message' => $message,
            'journey' => $journey,
            'period' => $periodInfo,
            'blockers' => $blockers,
            'alumni' => $alumniSummary,
            'digital_id_valid' => $digitalIdValid,
            'digital_id_badge' => $digitalIdBadge,
        ];
    }

    public function isDigitalIdValidForCurrentTerm(Student $student): bool
    {
        $resolved = $this->resolve($student);

        return (bool) ($resolved['digital_id_valid'] ?? false);
    }

    /**
     * Build the structured Alumni / Graduation metadata payload for graduated students.
     *
     * @return array<string, mixed>
     */
    public function buildAlumniSummary(Student $student, ?string $currencySymbol = null): array
    {
        $currency = $currencySymbol ?? $this->resolveCurrencySymbol($this->generalSettings->getGlobalSettingsModel());
        $gradSchoolYearRaw = mb_trim((string) ($student->graduation_school_year ?? ''));
        $gradSchoolYear = $gradSchoolYearRaw !== ''
            ? GeneralSettingsService::normalizeSchoolYear($gradSchoolYearRaw)
            : null;
        $gradSemester = $student->graduation_semester !== null ? (int) $student->graduation_semester : null;

        $yearGraduated = $student->year_graduated !== null ? (int) $student->year_graduated : null;
        if ($yearGraduated === null && $gradSchoolYear !== null && preg_match('/(\d{4})\s*$/', $gradSchoolYear, $matches) === 1) {
            $yearGraduated = (int) $matches[1];
        }

        $gradTermLabel = null;
        if ($gradSchoolYear !== null && $gradSemester !== null) {
            $gradTermLabel = $this->semesterLabel($gradSemester)." · A.Y. {$gradSchoolYear}";
        } elseif ($gradSchoolYear !== null) {
            $gradTermLabel = "A.Y. {$gradSchoolYear}";
        } elseif ($yearGraduated !== null) {
            $gradTermLabel = "Class of {$yearGraduated}";
        }

        $employmentEnum = $student->employment_status instanceof EmploymentStatus
            ? $student->employment_status
            : EmploymentStatus::tryFrom(mb_strtolower(mb_trim((string) ($student->employment_status ?? ''))));
        $employmentValue = $employmentEnum?->value;
        $employmentLabel = $employmentEnum !== null && $employmentEnum !== EmploymentStatus::NotApplicable
            ? $employmentEnum->getLabel()
            : null;

        $employerName = mb_trim((string) ($student->employer_name ?? ''));
        $employmentDate = $student->employment_date instanceof Carbon
            ? $student->employment_date->format('Y-m-d')
            : (is_string($student->employment_date) && mb_trim($student->employment_date) !== ''
                ? mb_substr(mb_trim($student->employment_date), 0, 10)
                : null);

        $unpaidBalance = 0.0;
        try {
            $unpaidBalance = round(max(0.0, (float) StudentTuition::query()
                ->where('student_id', $student->id)
                ->where('total_balance', '>', 0)
                ->where(static function ($query): void {
                    $query->whereNull('enrollment_id')
                        ->orWhereHas('enrollment', static function ($enr): void {
                            $enr->withoutSchoolScope()
                                ->whereNull('deleted_at')
                                ->where(static function ($outcome): void {
                                    $outcome->whereNull('terminal_outcome')
                                        ->orWhereNotIn('terminal_outcome', ['cancelled', 'rejected']);
                                });
                        });
                })
                ->sum('total_balance')), 2);
        } catch (Throwable) {
            $unpaidBalance = 0.0;
        }

        $hasActiveHolds = false;
        try {
            $hasActiveHolds = $this->holdService->activeHoldsForStudent((int) $student->id)->isNotEmpty();
        } catch (Throwable) {
            $hasActiveHolds = false;
        }

        $clearanceStatus = mb_trim((string) ($student->clearance_status ?? ''));

        return [
            'year_graduated' => $yearGraduated,
            'graduation_school_year' => $gradSchoolYear,
            'graduation_semester' => $gradSemester,
            'graduation_term_label' => $gradTermLabel,
            'employment_status' => $employmentValue !== EmploymentStatus::NotApplicable->value ? $employmentValue : null,
            'employment_status_label' => $employmentLabel,
            'employer_name' => $employerName !== '' ? $employerName : null,
            'employment_date' => $employmentDate,
            'employed_by_institution' => (bool) ($student->employed_by_institution ?? false),
            'clearance_status' => $clearanceStatus !== '' ? $clearanceStatus : null,
            'unpaid_balance' => $unpaidBalance,
            'unpaid_balance_formatted' => $currency.number_format($unpaidBalance, 2),
            'has_unpaid_balance' => $unpaidBalance > 0.01,
            'has_active_holds' => $hasActiveHolds,
            'career_profile_complete' => $employmentEnum !== null && $employmentEnum !== EmploymentStatus::NotApplicable,
        ];
    }

    /**
     * @param  list<string>  $schoolYearVariants
     */
    private function findCurrentTermEnrollment(Student $student, array $schoolYearVariants, int $semester): ?StudentEnrollment
    {
        try {
            return StudentEnrollment::withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->where('student_id', $student->id)
                ->whereIn('school_year', $schoolYearVariants)
                ->where('semester', $semester)
                ->with(['studentTuition'])
                ->latest('id')
                ->first();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  list<string>  $currentSyVariants
     */
    private function hasHistoricalRecords(Student $student, array $currentSyVariants, int $currentSemester): bool
    {
        try {
            $hasPastClass = ClassEnrollment::withoutSchoolScope()
                ->where('student_id', $student->id)
                ->whereHas('class', static function ($query) use ($currentSyVariants, $currentSemester): void {
                    $query->withoutSchoolScope()
                        ->where(static function ($nested) use ($currentSyVariants, $currentSemester): void {
                            $nested->whereNotIn('school_year', $currentSyVariants)
                                ->orWhere('semester', '!=', $currentSemester);
                        });
                })
                ->exists();

            if ($hasPastClass) {
                return true;
            }

            return StudentEnrollment::withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->where('student_id', $student->id)
                ->where(static function ($nested) use ($currentSyVariants, $currentSemester): void {
                    $nested->whereNotIn('school_year', $currentSyVariants)
                        ->orWhere('semester', '!=', $currentSemester);
                })
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  list<string>  $schoolYearVariants
     * @return array<string, mixed>
     */
    private function resolvePeriodInfo(Student $student, string $schoolYear, array $schoolYearVariants, int $semester, ?GeneralSetting $settings): array
    {
        $onlineEnabled = (bool) ($settings?->online_enrollment_enabled ?? false);
        if (! $onlineEnabled && $settings?->online_enrollment_enabled === null) {
            try {
                $onlineEnabled = Feature::active(OnlineCollegeEnrollment::class)
                    || Feature::active(OnlineTesdaEnrollment::class);
            } catch (Throwable) {
            }
        }
        $described = null;

        try {
            if (Schema::hasTable('enrollment_periods')) {
                $schoolId = $student->school_id;
                $period = EnrollmentPeriod::withoutGlobalScopes()
                    ->whereIn('school_year', $schoolYearVariants)
                    ->where('semester', $semester)
                    ->where(static function ($q) use ($schoolId): void {
                        if ($schoolId !== null) {
                            $q->where('school_id', $schoolId)->orWhereNull('school_id');
                        } else {
                            $q->whereNull('school_id');
                        }
                    })
                    ->orderByRaw('CASE WHEN school_id IS NOT NULL THEN 0 ELSE 1 END')
                    ->first();

                if ($period instanceof EnrollmentPeriod) {
                    $described = $this->describePeriodRecord($period);
                }
            }
        } catch (Throwable) {
            $described = null;
        }

        if ($described === null) {
            try {
                $described = $this->enrollmentPeriodService->describe($schoolYear, $semester);
            } catch (Throwable) {
                $described = [
                    'configured' => false,
                    'phase' => 'unconfigured',
                    'phase_label' => 'Open Registration',
                    'can_enroll' => true,
                    'is_late' => false,
                    'enforce_windows' => false,
                    'is_manually_closed' => false,
                    'regular_starts_at' => null,
                    'regular_ends_at' => null,
                    'late_ends_at' => null,
                    'summary_text' => 'Enrollment open',
                ];
            }
        }

        $isManuallyClosed = (bool) ($described['is_manually_closed'] ?? false);
        $enforceWindows = (bool) ($described['enforce_windows'] ?? false);
        $canEnroll = (bool) ($described['can_enroll'] ?? true);
        $isOpen = ! $isManuallyClosed && (! $enforceWindows || $canEnroll);

        $closingIso = $described['is_late'] ?? false
            ? ($described['late_ends_at'] ?? null)
            : ($described['regular_ends_at'] ?? $described['late_ends_at'] ?? null);

        $daysRemaining = null;
        if (is_string($closingIso) && $closingIso !== '') {
            try {
                $closesAt = Carbon::parse($closingIso);
                if ($closesAt->isFuture()) {
                    $daysRemaining = max(0, (int) now()->diffInDays($closesAt));
                }
            } catch (Throwable) {
            }
        }

        return [
            'configured' => (bool) ($described['configured'] ?? false),
            'is_open' => $isOpen,
            'online_enrollment_enabled' => $onlineEnabled,
            'phase' => (string) ($described['phase'] ?? 'regular'),
            'phase_label' => (string) ($described['phase_label'] ?? 'Registration'),
            'is_late' => (bool) ($described['is_late'] ?? false),
            'opens_at' => $described['regular_starts_at'] ?? null,
            'closes_at' => $closingIso,
            'days_remaining' => $daysRemaining,
            'summary_text' => (string) ($described['summary_text'] ?? ($isOpen ? 'Enrollment open' : 'Enrollment closed')),
            'web_enrollment_url' => $onlineEnabled ? url('/enrollment') : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function describePeriodRecord(EnrollmentPeriod $period): array
    {
        $clock = now();
        $regularStart = $period->regular_starts_at;
        $regularEnd = $period->regular_ends_at;
        $lateStart = $period->late_starts_at ?? $regularEnd;
        $lateEnd = $period->late_ends_at;
        $hasAnyDate = $regularStart !== null || $regularEnd !== null || $lateStart !== null || $lateEnd !== null;

        $phase = 'regular';
        $phaseLabel = 'Regular Registration';
        $canEnroll = true;
        $isLate = false;
        $summaryText = 'Regular enrollment open';

        if ($period->is_manually_closed) {
            $phase = 'closed';
            $phaseLabel = 'Registration Closed';
            $canEnroll = false;
            $summaryText = 'Enrollment is currently closed';
        } elseif (! $hasAnyDate) {
            $phase = 'regular';
            $phaseLabel = 'Open Registration';
            $canEnroll = true;
            $summaryText = 'Open registration';
        } elseif ($regularStart !== null && $clock->lt($regularStart)) {
            $phase = 'upcoming';
            $phaseLabel = 'Scheduled';
            $canEnroll = false;
            $summaryText = 'Opens '.$regularStart->format('M j, Y');
        } elseif ($regularEnd === null || $clock->lte($regularEnd)) {
            $phase = 'regular';
            $phaseLabel = 'Regular Registration';
            $canEnroll = true;
            $summaryText = $regularEnd !== null
                ? 'Regular closes '.$regularEnd->format('M j, Y')
                : 'Regular registration open';
        } elseif ($lateEnd !== null && $clock->lte($lateEnd) && ($lateStart === null || $clock->gte($lateStart))) {
            $phase = 'late';
            $phaseLabel = 'Late Registration';
            $canEnroll = true;
            $isLate = true;
            $summaryText = 'Late closes '.$lateEnd->format('M j, Y');
        } else {
            $phase = 'closed';
            $phaseLabel = 'Registration Closed';
            $canEnroll = false;
            $closedAt = $lateEnd ?? $regularEnd;
            $summaryText = $closedAt !== null ? 'Closed '.$closedAt->format('M j, Y') : 'Registration closed';
        }

        return [
            'configured' => true,
            'phase' => $phase,
            'phase_label' => $phaseLabel,
            'can_enroll' => $canEnroll,
            'is_late' => $isLate,
            'enforce_windows' => (bool) $period->enforce_windows,
            'is_manually_closed' => (bool) $period->is_manually_closed,
            'regular_starts_at' => $regularStart?->toIso8601String(),
            'regular_ends_at' => $regularEnd?->toIso8601String(),
            'late_ends_at' => $lateEnd?->toIso8601String(),
            'summary_text' => $summaryText,
        ];
    }

    /**
     * @param  list<string>  $currentSyVariants
     * @return list<array<string, mixed>>
     */
    private function collectBlockers(
        Student $student,
        array $currentSyVariants,
        int $currentSemester,
        string $currency,
        bool $skipBlockers,
    ): array {
        if ($skipBlockers) {
            return [];
        }

        $blockers = [];

        // 1. Active holds (blocking holds prevent enrollment)
        try {
            $activeHolds = $this->holdService->activeHoldsForStudent((int) $student->id);
            foreach ($activeHolds as $hold) {
                $isHardBlocking = $hold->severity === StudentHold::SeverityBlocking && (bool) $hold->blocks_enrollment;
                $office = (string) ($hold->office ?? 'registrar');
                $officeLabel = StudentHold::OFFICES[$office] ?? ucfirst(str_replace('_', ' ', $office));

                $blockers[] = [
                    'type' => 'hold',
                    'office' => $office,
                    'title' => (string) ($hold->title ?: "{$officeLabel} Hold"),
                    'detail' => (string) ($hold->reason ?: "Coordinate with {$officeLabel} to release this hold."),
                    'action_target' => $office === 'accounting' ? 'finance' : 'help',
                    'action_label' => $office === 'accounting' ? 'View Finance' : 'Contact Office',
                    'blocking' => $isHardBlocking,
                    'amount' => null,
                ];
            }
        } catch (Throwable) {
        }

        // 2. Prior-semester unpaid balance
        try {
            $priorBalance = (float) StudentTuition::query()
                ->where('student_id', $student->id)
                ->where('total_balance', '>', 0)
                ->where(static function ($query): void {
                    $query->whereNull('enrollment_id')
                        ->orWhereHas('enrollment', static function ($enr): void {
                            $enr->withoutSchoolScope()
                                ->whereNull('deleted_at')
                                ->where(static function ($outcome): void {
                                    $outcome->whereNull('terminal_outcome')
                                        ->orWhereNotIn('terminal_outcome', ['cancelled', 'rejected']);
                                });
                        });
                })
                ->where(static function ($nested) use ($currentSyVariants, $currentSemester): void {
                    $nested->whereNotIn('school_year', $currentSyVariants)
                        ->orWhere('semester', '!=', $currentSemester);
                })
                ->sum('total_balance');

            $priorBalance = round(max(0.0, $priorBalance), 2);
            if ($priorBalance > 0.01) {
                $blockers[] = [
                    'type' => 'balance',
                    'office' => 'accounting',
                    'title' => 'Unpaid prior semester balance',
                    'detail' => sprintf('%s%s remaining from previous term(s). Settle or submit a payment receipt.', $currency, number_format($priorBalance, 2)),
                    'action_target' => 'finance',
                    'action_label' => 'View Finance',
                    'blocking' => false,
                    'amount' => $priorBalance,
                ];
            }
        } catch (Throwable) {
        }

        // 3. Missing Registrar documents (advisory)
        try {
            $student->loadMissing('DocumentLocation');
            $docLocation = $student->DocumentLocation;
            $trackedDocs = $this->studentConfig->documentChecklist($student->school_id);
            $missingDocs = [];
            foreach ($trackedDocs as $field => $meta) {
                $val = $docLocation?->getAttribute($field);
                if (! is_string($val) || mb_trim($val) === '') {
                    $missingDocs[] = (string) ($meta['label'] ?? $field);
                }
            }
            if ($missingDocs !== []) {
                $preview = implode(', ', array_slice($missingDocs, 0, 3));
                $extra = count($missingDocs) > 3 ? ' +'.(count($missingDocs) - 3).' more' : '';
                $blockers[] = [
                    'type' => 'documents',
                    'office' => 'registrar',
                    'title' => count($missingDocs).' missing Registrar document'.(count($missingDocs) === 1 ? '' : 's'),
                    'detail' => "Upload {$preview}{$extra} to avoid advising delays.",
                    'action_target' => 'documents',
                    'action_label' => 'Upload Docs',
                    'blocking' => false,
                    'amount' => null,
                ];
            }
        } catch (Throwable) {
        }

        return $blockers;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildJourneyPayload(
        ?StudentEnrollment $enrollment,
        bool $isEnrolledCurrentTerm,
        string $currency,
    ): ?array {
        if (! $enrollment instanceof StudentEnrollment) {
            return null;
        }

        $rawStatus = (string) ($enrollment->status ?? EnrollStat::Pending->value);
        $lower = mb_strtolower(mb_trim($rawStatus));

        $stepIndex = match (true) {
            $isEnrolledCurrentTerm || $lower === mb_strtolower(EnrollStat::Enrolled->value) || $lower === mb_strtolower(EnrollStat::VerifiedByCashier->value) => 4,
            $lower === mb_strtolower(EnrollStat::VerifiedByDeptHead->value) || str_contains($lower, 'dept') || str_contains($lower, 'advis') => 3,
            default => 2,
        };

        $tuition = $enrollment->studentTuition;
        $downpaymentRequired = round(max(0.0, (float) ($tuition?->downpayment ?? $enrollment->downpayment ?? 0.0)), 2);
        $paidAmount = round(max(0.0, (float) ($tuition?->paid ?? 0.0)), 2);
        $downpaymentRemaining = $downpaymentRequired > 0.0
            ? round(max(0.0, $downpaymentRequired - $paidAmount), 2)
            : 0.0;

        $statusLabel = match ($stepIndex) {
            4 => 'Officially Enrolled',
            3 => 'Awaiting Cashier Payment',
            default => 'Awaiting Dept Head Advising',
        };

        $steps = [
            [
                'key' => 'submitted',
                'label' => 'Submitted',
                'completed' => true,
                'current' => false,
            ],
            [
                'key' => 'advising',
                'label' => 'Dept Advising',
                'completed' => $stepIndex >= 3,
                'current' => $stepIndex === 2,
            ],
            [
                'key' => 'cashier',
                'label' => 'Cashier Payment',
                'completed' => $stepIndex >= 4,
                'current' => $stepIndex === 3,
            ],
            [
                'key' => 'enrolled',
                'label' => 'Enrolled',
                'completed' => $stepIndex >= 4,
                'current' => $stepIndex === 4,
            ],
        ];

        $subjectsCount = 0;
        try {
            $subjectsCount = $enrollment->subjectsEnrolled()->count();
        } catch (Throwable) {
        }

        return [
            'enrollment_id' => (int) $enrollment->id,
            'status' => $rawStatus,
            'status_label' => $statusLabel,
            'current_step' => $stepIndex,
            'total_steps' => 4,
            'subjects_count' => $subjectsCount,
            'downpayment_required' => $downpaymentRequired,
            'downpayment_paid' => $paidAmount,
            'downpayment_remaining' => $downpaymentRemaining,
            'downpayment_formatted' => $downpaymentRemaining > 0.0
                ? $currency.number_format($downpaymentRemaining, 2)
                : null,
            'submitted_at' => $enrollment->created_at?->toIso8601String(),
            'submitted_label' => $enrollment->created_at?->diffForHumans() ?? 'Recently',
            'steps' => $steps,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $journey
     * @param  array<string, mixed>  $period
     * @param  list<array<string, mixed>>  $blockers
     * @return array{0: string, 1: string}
     */
    private function buildStateCopy(
        string $state,
        string $termShort,
        string $termLabel,
        string $studentStatusLabel,
        ?int $yearGraduated,
        ?array $journey,
        array $period,
        array $blockers,
    ): array {
        return match ($state) {
            self::STATE_ENROLLED => [
                "Officially enrolled · {$termShort}",
                'Your class schedule, grades, and billing are active for this term.',
            ],
            self::STATE_IN_PROGRESS => [
                (string) ($journey['status_label'] ?? 'Enrollment in progress'),
                ($journey['downpayment_remaining'] ?? 0) > 0 && ($journey['current_step'] ?? 2) === 3
                    ? sprintf('Your subjects are verified. Settle the %s downpayment at the Cashier or upload your receipt to finalize enrollment.', (string) $journey['downpayment_formatted'])
                    : 'Your enrollment request has been received and is moving through advising and verification.',
            ],
            self::STATE_BLOCKED => [
                'Action needed before enrollment',
                sprintf(
                    'Resolve %d blocking item%s below before enrolling for %s.',
                    count(array_filter($blockers, static fn (array $b): bool => (bool) ($b['blocking'] ?? false))),
                    count(array_filter($blockers, static fn (array $b): bool => (bool) ($b['blocking'] ?? false))) === 1 ? '' : 's',
                    $termLabel,
                ),
            ],
            self::STATE_ON_LEAVE => [
                'On Leave of Absence',
                "You are not enrolled for {$termLabel}. Your academic history, SOAs, and documents remain accessible.",
            ],
            self::STATE_GRADUATED => [
                $yearGraduated !== null ? "Class of {$yearGraduated} · Alumni" : 'Graduated · Alumni',
                'Your permanent academic record, official SOAs, and alumni credential services remain available here.',
            ],
            self::STATE_FORMER => [
                "{$studentStatusLabel} · Academic Archive",
                'Your completed grades, curriculum checklist, official SOAs, and payment receipts remain available here.',
            ],
            self::STATE_CLOSED => [
                "Enrollment closed for {$termShort}",
                (string) ($period['summary_text'] ?: 'Registration for this term is currently closed. Contact the Registrar for assistance.'),
            ],
            default => [
                (bool) ($period['online_enrollment_enabled'] ?? false)
                    ? "Ready to enroll for {$termShort}"
                    : "Not yet enrolled for {$termShort}",
                (bool) ($period['online_enrollment_enabled'] ?? false)
                    ? 'Review your past records or submit your continuing enrollment subjects for advising.'
                    : 'Visit the Registrar or Department Head counter to enroll for this term. Your history and finance records remain accessible.',
            ],
        };
    }

    private function semesterLabel(int $semester): string
    {
        return match ($semester) {
            1 => 'First Semester',
            2 => 'Second Semester',
            default => 'Summer Term',
        };
    }

    private function resolveCurrencySymbol(?GeneralSetting $settings): string
    {
        $code = mb_strtoupper(mb_trim((string) ($settings?->currency ?? 'PHP')));

        return $code === 'USD' ? '$' : '₱';
    }
}
