<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\FinancialDocumentStatus;
use App\Enums\FinancialDocumentType;
use App\Enums\StudentType;
use App\Enums\SubjectEnrolledEnum;
use App\Http\Controllers\Controller;
use App\Learning\SubmissionService;
use App\Models\AdditionalFee;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\FinancialDocumentIssuance;
use App\Models\GradeReleaseClearance;
use App\Models\School;
use App\Models\StrandSubject;
use App\Models\Student;
use App\Models\StudentHold;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\Transaction;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use App\Services\EnrollmentBillingService;
use App\Services\GeneralSettingsService;
use App\Services\GradeEvaluationService;
use App\Services\GradeReleaseService;
use App\Services\GradingSystemService;
use App\Services\StudentCredentialRequestService;
use App\Services\StudentFinanceAccessService;
use App\Services\StudentHoldService;
use App\Services\StudentTermEnrollmentStateService;
use App\Services\TransactionOriginResolver;
use App\Settings\SiteSettings;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Announcement\Services\AnnouncementDataService;
use Throwable;

final class StudentPortalController extends Controller
{
    public function __invoke(
        Request $request,
        GeneralSettingsService $generalSettings,
        GradeReleaseService $gradeReleases,
        GradingSystemService $gradingSystem,
        GradeEvaluationService $gradeEvaluator,
        StudentFinanceAccessService $studentFinanceAccess,
        TransactionOriginResolver $originResolver,
        StudentTermEnrollmentStateService $enrollmentStateService,
    ): JsonResponse|Response {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);

        $studentRelations = [
            'Course' => static fn ($query) => $query->withoutSchoolScope(),
            'shsStrand',
        ];

        $student = Student::withoutSchoolScope()
            ->with($studentRelations)
            ->where('user_id', $user->id)
            ->first();

        if (! $student instanceof Student && filled($user->email)) {
            $normalizedEmail = mb_strtolower(mb_trim((string) $user->email));
            $unclaimedQuery = Student::withoutSchoolScope()
                ->with($studentRelations)
                ->whereNull('user_id')
                ->whereRaw('LOWER(email) = ?', [$normalizedEmail]);

            if ($user->school_id !== null) {
                $unclaimedQuery->where(static function ($schoolScope) use ($user): void {
                    $schoolScope->where('school_id', $user->school_id)
                        ->orWhereNull('school_id');
                });
            }

            $unclaimed = $unclaimedQuery->first();
            if ($unclaimed instanceof Student) {
                $unclaimed->forceFill(['user_id' => $user->id])->saveQuietly();
                $student = $unclaimed;
            }
        }

        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $settings = $generalSettings->getGlobalSettingsModel();
        $currencyCode = $this->resolveCurrencyCode($generalSettings);
        $currencySymbol = \App\Support\Currency::symbol($currencyCode);

        $currentEnrollments = $student->getCurrentClasses();
        if ($currentEnrollments->isNotEmpty()) {
            $currentEnrollments->loadMissing(['class.schedules.room']);
        }

        $enrollmentStatus = $enrollmentStateService->resolve(
            student: $student,
            currentClassEnrollments: $currentEnrollments,
            settings: $settings,
            currencySymbol: $currencySymbol,
        );
        $schoolYear = (string) ($enrollmentStatus['current_term']['school_year'] ?? $generalSettings->getCurrentSchoolYearString());
        $semester = (int) ($enrollmentStatus['current_term']['semester'] ?? $settings?->semester ?? $generalSettings->getCurrentSemester());

        $publishedGrades = $this->resolvePublishedGrades($gradeReleases, $student);
        $gradingConfig = $gradingSystem->getConfig($student->school);

        $serializedCurrent = $this->serializeClassEnrollments(
            enrollments: $currentEnrollments,
            student: $student,
            gradeReleases: $gradeReleases,
            publishedGrades: $publishedGrades,
            gradingSystem: $gradingSystem,
            gradingConfig: $gradingConfig,
        );
        $courses = $serializedCurrent['courses'];
        $termGwaEntries = $serializedCurrent['gwa_entries'];
        $enrolledClassIds = $serializedCurrent['class_ids'];

        $termGwa = $gradingSystem->computeGwa($termGwaEntries, $gradingConfig, $gradeEvaluator);
        $termGwaIsHistorical = false;
        $previousTermLabel = null;
        $previousTermCourses = [];
        $lastCompletedTerm = null;

        if ($currentEnrollments->isEmpty()) {
            $historicalEnrollments = ClassEnrollment::withoutSchoolScope()
                ->where('student_id', $student->id)
                ->with([
                    'class' => static fn ($query) => $query->withoutSchoolScope()->with([
                        'subject',
                        'subjectByCode',
                        'subjectByCodeFallback',
                        'shsSubject',
                        'faculty',
                        'schedules.room',
                        'room',
                    ]),
                ])
                ->latest('id')
                ->get()
                ->filter(static fn (ClassEnrollment $enrollment): bool => $enrollment->class !== null)
                ->sortByDesc(static function (ClassEnrollment $enrollment): array {
                    $class = $enrollment->class;

                    return [
                        GeneralSettingsService::normalizeSchoolYear((string) ($class?->school_year ?? '')),
                        (int) ($class?->semester ?? 0),
                        (int) $enrollment->id,
                    ];
                })
                ->values();

            if ($historicalEnrollments->isNotEmpty()) {
                $latestClass = $historicalEnrollments->first()->class;
                $prevSyRaw = (string) ($latestClass?->school_year ?? '');
                $prevSy = GeneralSettingsService::normalizeSchoolYear($prevSyRaw);
                $prevSem = (int) ($latestClass?->semester ?? 1);

                $prevTermEnrollments = $historicalEnrollments
                    ->filter(
                        static fn (ClassEnrollment $enrollment): bool => GeneralSettingsService::normalizeSchoolYear((string) ($enrollment->class?->school_year ?? '')) === $prevSy
                            && (int) ($enrollment->class?->semester ?? 0) === $prevSem
                    )
                    ->values();

                $serializedPrev = $this->serializeClassEnrollments(
                    enrollments: $prevTermEnrollments,
                    student: $student,
                    gradeReleases: $gradeReleases,
                    publishedGrades: $publishedGrades,
                    gradingSystem: $gradingSystem,
                    gradingConfig: $gradingConfig,
                );
                $previousTermCourses = $serializedPrev['courses'];
                $prevTermGwa = $gradingSystem->computeGwa($serializedPrev['gwa_entries'], $gradingConfig, $gradeEvaluator);
                $prevTermShort = match ($prevSem) {
                    1 => 'First Semester',
                    2 => 'Second Semester',
                    default => 'Summer Term',
                };
                $previousTermLabel = $prevSy !== '' ? "{$prevTermShort} · A.Y. {$prevSy}" : $prevTermShort;

                $lastCompletedTerm = [
                    'school_year' => $prevSy,
                    'semester' => $prevSem,
                    'term_short' => $prevTermShort,
                    'term_label' => $previousTermLabel,
                    'subjects_count' => count($previousTermCourses),
                    'units' => array_sum(array_map(static fn (array $course): int => (int) ($course['units'] ?? 0), $previousTermCourses)),
                    'term_gwa' => $prevTermGwa['gwa_formatted'],
                    'graded_units' => $prevTermGwa['graded_units'],
                ];

                if ($termGwa['gwa_formatted'] === null && $prevTermGwa['gwa_formatted'] !== null) {
                    $termGwa = $prevTermGwa;
                    $termGwaIsHistorical = true;
                }
            }
        }

        $enrollmentStatus['last_completed_term'] = $lastCompletedTerm;

        $financeEnabled = $studentFinanceAccess->isEnabledForUser($user);
        $finance = $financeEnabled
            ? $this->buildFinancePayload($student, $currencyCode, $originResolver)
            : $this->buildDisabledFinancePayload($currencyCode);
        $announcements = $this->buildAnnouncements($student, $enrolledClassIds);
        $dueSoon = $this->buildDueSoonItems($student, $currentEnrollments);
        $events = app(StudentCredentialRequestService::class)->upcomingEventsForUser($user);
        $activeHolds = $this->resolveActiveHolds($student);
        $holdNote = $this->formatHoldNoteFromActiveHolds($activeHolds);
        $checklist = $this->buildChecklistPayload(
            $student,
            $gradeReleases,
            $publishedGrades,
            $gradingSystem,
            $gradeEvaluator,
        );

        $programName = (string) (
            $student->Course?->title
            ?? $student->Course?->code
            ?? $student->shsStrand?->strand_name
            ?? 'College Program'
        );
        $yearLevel = $this->resolveYearLevel($student);
        $yearGraduated = $enrollmentStatus['alumni']['year_graduated'] ?? $student->year_graduated;
        $unenrolledSectionLabel = match ($enrollmentStatus['state'] ?? '') {
            StudentTermEnrollmentStateService::STATE_GRADUATED => $yearGraduated !== null ? "Class of {$yearGraduated}" : 'Alumni',
            StudentTermEnrollmentStateService::STATE_FORMER => (string) ($enrollmentStatus['student_status_label'] ?? 'Former Student'),
            StudentTermEnrollmentStateService::STATE_ON_LEAVE => 'On Leave',
            StudentTermEnrollmentStateService::STATE_IN_PROGRESS => 'In Progress',
            default => 'Not Enrolled',
        };
        $firstSection = isset($courses[0]['section']) && mb_trim((string) $courses[0]['section']) !== ''
            ? (string) $courses[0]['section']
            : ((bool) $enrollmentStatus['is_enrolled_current_term'] ? 'Block A' : $unenrolledSectionLabel);
        $termShort = match ($semester) {
            1 => 'First Semester',
            2 => 'Second Semester',
            default => 'Summer Term',
        };

        [$termWeek, $termWeeks] = $this->resolveTermProgress(
            $settings?->school_starting_date,
            $settings?->school_ending_date,
        );
        $termStartDate = $this->formatIsoDate($settings?->school_starting_date);
        $termEndDate = $this->formatIsoDate($settings?->school_ending_date);

        $monday = now()->startOfWeek(Carbon::MONDAY);
        $dayDates = [
            'Mon' => (string) $monday->copy()->day,
            'Tue' => (string) $monday->copy()->addDays(1)->day,
            'Wed' => (string) $monday->copy()->addDays(2)->day,
            'Thu' => (string) $monday->copy()->addDays(3)->day,
            'Fri' => (string) $monday->copy()->addDays(4)->day,
            'Sat' => (string) $monday->copy()->addDays(5)->day,
        ];

        $payloadData = [
            'student' => [
                'id' => $student->id,
                'student_id' => (string) $student->student_id,
                'full_name' => (string) ($student->full_name ?: $user->name),
                'email' => (string) ($student->email ?: $user->email),
                'avatar_url' => $this->resolvePublicAssetUrl($user->avatar_url),
                'program' => $programName,
                'year_level' => $yearLevel,
                'section' => $firstSection,
            ],
            'term' => "{$termShort} · A.Y. {$schoolYear}",
            'term_short' => $termShort,
            'term_week' => $termWeek,
            'term_weeks' => $termWeeks,
            'term_start_date' => $termStartDate,
            'term_end_date' => $termEndDate,
            'month_label' => now()->format('F'),
            'day_dates' => $dayDates,
            'hold_note' => $holdNote,
            'active_holds' => $activeHolds,
            'school_year' => $schoolYear,
            'semester' => $semester,
            'is_enrolled_current_term' => (bool) $enrollmentStatus['is_enrolled_current_term'],
            'enrollment_state' => (string) $enrollmentStatus['state'],
            'enrollment_status' => $enrollmentStatus,
            'alumni' => $enrollmentStatus['alumni'] ?? null,
            'term_gwa' => $termGwa['gwa_formatted'],
            'term_graded_units' => $termGwa['graded_units'],
            'term_gwa_is_historical' => $termGwaIsHistorical,
            'courses' => $courses,
            'previous_term_label' => $previousTermLabel,
            'previous_term_courses' => $previousTermCourses,
            'grading_policy' => $gradingConfig,
            'due_soon' => $dueSoon,
            'checklist' => $checklist,
            'finance_enabled' => $financeEnabled,
            'finance' => $finance,
            'announcements' => $announcements,
            'events' => $events,
        ];

        $etag = '"'.hash('sha256', (string) json_encode($payloadData)).'"';
        if (mb_trim((string) $request->header('If-None-Match')) === $etag) {
            return response('', 304)->header('ETag', $etag);
        }

        $payloadData['synced_at'] = now()->toIso8601String();

        return response()->json([
            'data' => $payloadData,
        ], 200, [
            'ETag' => $etag,
            'Cache-Control' => 'private, no-cache',
        ]);
    }

    /**
     * @param  Collection<int, ClassEnrollment>  $enrollments
     * @param  Collection<string, mixed>  $publishedGrades
     * @param  array<string, mixed>  $gradingConfig
     * @return array{courses: list<array<string, mixed>>, gwa_entries: list<array<string, mixed>>, class_ids: list<int>}
     */
    private function serializeClassEnrollments(
        Collection $enrollments,
        Student $student,
        GradeReleaseService $gradeReleases,
        Collection $publishedGrades,
        GradingSystemService $gradingSystem,
        array $gradingConfig,
    ): array {
        $courses = [];
        $gwaEntries = [];
        $classIds = $enrollments
            ->map(static fn (ClassEnrollment $enrollment): ?int => $enrollment->class !== null ? (int) $enrollment->class->id : null)
            ->filter(static fn (?int $id): bool => $id !== null)
            ->unique()
            ->values()
            ->all();
        $attendancePercentMap = $this->computeAttendancePercentMap($student, $classIds);

        $decimalPlaces = max(0, min(4, (int) ($gradingConfig['decimal_places'] ?? 2)));

        foreach ($enrollments as $enrollment) {
            $class = $enrollment->class;
            if ($class === null) {
                continue;
            }

            $subject = $class->subject ?? $class->subjectByCode ?? $class->subjectByCodeFallback ?? $class->shsSubject;
            $subjectId = $subject?->id !== null ? (int) $subject->id : null;
            $courseCode = (string) ($class->subject_code ?? $subject?->code ?? 'COURSE');
            $courseTitle = (string) ($subject?->title ?? $class->subject_code ?? 'Untitled Subject');
            $courseUnits = max(0, (int) ($subject?->units ?? 0));
            $published = $this->resolvePublishedClass($gradeReleases, $enrollment, $publishedGrades, $student);
            $excludedFromGwa = $gradingSystem->isSubjectExcluded($subjectId, $courseCode, $courseTitle, $gradingConfig)
                || ((bool) ($gradingConfig['exclude_zero_unit_subjects'] ?? true) && $courseUnits <= 0);
            $schedules = $class->relationLoaded('schedules')
                ? $class->schedules
                : $class->schedules()->with('room')->get();

            $sessions = $schedules
                ->map(function ($schedule) use ($class): ?array {
                    $dayShort = $this->normalizeDayShort((string) ($schedule->day_of_week ?? ''));
                    if ($dayShort === null) {
                        return null;
                    }

                    $startTime = $this->formatTimeValue($schedule->start_time, '8:00 AM');
                    $endTime = $this->formatTimeValue($schedule->end_time, '9:00 AM');
                    $roomName = (string) ($schedule->room?->name ?? $class->room?->name ?? 'TBA');

                    return [
                        'day' => $dayShort,
                        'start' => $startTime,
                        'end' => $endTime,
                        'room' => $roomName !== '' ? $roomName : 'TBA',
                    ];
                })
                ->filter()
                ->values()
                ->all();

            $gwaEntries[] = [
                'subject_id' => $subjectId,
                'code' => $courseCode,
                'title' => $courseTitle,
                'units' => $courseUnits,
                'grade' => $published['total_average'] ?? null,
                'grade_symbol' => $published['grade_symbol'] ?? null,
                'grade_outcome' => $published['grade_outcome'] ?? null,
                'classification' => 'internal',
                'is_enrolled' => true,
            ];

            $componentsPayload = [];
            if ($published !== []) {
                $rawComponents = is_array($published['grading_components'] ?? null)
                    ? $published['grading_components']
                    : (is_array($enrollment->grading_components) ? $enrollment->grading_components : []);

                foreach ($rawComponents as $compKey => $compVal) {
                    if ($compVal !== null && $compVal !== '') {
                        $componentsPayload[(string) $compKey] = $this->formatGrade($compVal, $decimalPlaces);
                    }
                }

                if ($componentsPayload === []) {
                    if ($enrollment->prelim_grade !== null) {
                        $componentsPayload['prelim'] = $this->formatGrade($enrollment->prelim_grade, $decimalPlaces);
                    }
                    if ($enrollment->midterm_grade !== null) {
                        $componentsPayload['midterm'] = $this->formatGrade($enrollment->midterm_grade, $decimalPlaces);
                    }
                    if (($published['finals_grade'] ?? null) !== null) {
                        $componentsPayload['final'] = $this->formatGrade($published['finals_grade'], $decimalPlaces);
                    }
                }
            }

            $courses[] = [
                'id' => (int) $class->id,
                'subject_id' => $subjectId,
                'code' => $courseCode,
                'title' => $courseTitle,
                'units' => $courseUnits,
                'excluded_from_gwa' => $excludedFromGwa,
                'section' => (string) ($class->section ?? 'TBA'),
                'instructor' => (string) ($class->faculty?->full_name ?? 'TBA'),
                'sessions' => $sessions,
                'midterm_rating' => $this->formatGrade($enrollment->midterm_grade, $decimalPlaces),
                'final_rating' => $this->formatGrade($published['finals_grade'] ?? $published['grade_symbol'] ?? null, $decimalPlaces),
                'final_grade' => $this->formatGrade($published['total_average'] ?? $published['grade_symbol'] ?? null, $decimalPlaces),
                'grade_symbol' => $published['grade_symbol'] ?? null,
                'grade_outcome' => $published['grade_outcome'] ?? null,
                'grade_quality_points' => $published['grade_quality_points'] ?? null,
                'components' => $componentsPayload === [] ? (object) [] : $componentsPayload,
                'attendance_percent' => $attendancePercentMap[(int) $class->id] ?? 100,
            ];
        }

        return [
            'courses' => $courses,
            'gwa_entries' => $gwaEntries,
            'class_ids' => $classIds,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDisabledFinancePayload(string $currencyCode): array
    {
        $currency = \App\Support\Currency::symbol($currencyCode);
        $decimals = \App\Support\Currency::decimals($currencyCode);

        return [
            'enabled' => false,
            'currency' => $currency,
            'tuition_total' => 0.0,
            'tuition_paid' => 0.0,
            'tuition_balance' => $this->formatMoney($currency, 0.0, $decimals),
            'tuition_due' => 'Unavailable',
            'credit_amount' => 0.0,
            'credit' => $this->formatMoney($currency, 0.0, $decimals),
            'downpayment' => 0.0,
            'needs_finance_review' => false,
            'grade_clearance' => null,
            'discount_percent' => 0,
            'discount_amount' => 0.0,
            'discount_name' => null,
            'assessment_adjustment' => 0.0,
            'adjustment_note' => null,
            'enrollment_id' => null,
            'has_assessment_pdf' => false,
            'fees' => [],
            'payments' => [],
            'terms' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildFinancePayload(
        Student $student,
        string $currencyCode,
        TransactionOriginResolver $originResolver,
    ): array {
        $tuition = null;
        try {
            $tuition = $student->getCurrentTuitionModel();
        } catch (Throwable) {
            $tuition = null;
        }

        if (! $tuition instanceof StudentTuition) {
            $tuition = StudentTuition::query()
                ->where('student_id', $student->id)
                ->latest('id')
                ->first();
        }

        if ($tuition instanceof StudentTuition) {
            $tuition->loadMissing([
                'enrollmentDiscount',
                'enrollment' => static fn ($query) => $query->withoutSchoolScope()->with('resources'),
            ]);
        }

        $billing = app(EnrollmentBillingService::class);
        $currency = \App\Support\Currency::symbol($currencyCode);
        $decimals = \App\Support\Currency::decimals($currencyCode);
        $tuitionTotal = $tuition instanceof StudentTuition
            ? (float) ($tuition->overall_tuition > 0 ? $tuition->overall_tuition : $tuition->total_tuition)
            : 0.0;
        $tuitionPaid = $tuition instanceof StudentTuition
            ? max(0.0, $billing->totalPaid($tuition))
            : 0.0;
        $position = $tuition instanceof StudentTuition
            ? $billing->accountPosition($tuition, $tuitionPaid)
            : ['balance_due' => 0.0, 'credit' => 0.0];
        $tuitionBalance = max(0.0, (float) $position['balance_due']);
        $creditAmount = max(0.0, (float) $position['credit']);

        $discountSummary = $tuition instanceof StudentTuition
            ? $this->resolveDiscountSummary($tuition)
            : ['percent' => 0, 'amount' => 0.0, 'name' => null, 'gross_lecture' => 0.0];
        $assessmentAdjustment = $tuition instanceof StudentTuition
            ? round((float) ($tuition->assessment_adjustment ?? 0.0), 2)
            : 0.0;
        $adjustmentNote = $tuition instanceof StudentTuition
            ? (mb_trim((string) ($tuition->adjustment_note ?? '')) ?: null)
            : null;
        $hasAssessmentPdf = $tuition instanceof StudentTuition
            && $this->hasAssessmentResource($tuition);

        $fees = $tuition instanceof StudentTuition
            ? $this->buildTuitionFees($tuition, $currency, $discountSummary, $decimals)
            : [];

        $dueLabel = $tuition instanceof StudentTuition
            ? $this->resolveTuitionDueLabel($tuition, $tuitionPaid, $tuitionBalance)
            : 'Up to date';

        $receiptMap = $this->loadStudentReceiptIssuanceMap($student);

        $transactions = $student->transactions()
            ->with([
                'transaction.user',
                'transaction.studentTransactions',
                'transaction.adminTransactions',
                'transaction.paymentAllocations',
            ])
            ->latest('id')
            ->limit(50)
            ->get();

        $payments = $transactions
            ->map(fn (StudentTransaction $row): ?array => $this->mapStudentTransactionRow($row, $currency, $originResolver, $receiptMap, $decimals))
            ->filter()
            ->values()
            ->all();

        $gradeClearanceMap = $this->loadGradeClearanceMap($student);
        $currentGradeClearance = $tuition instanceof StudentTuition
            ? ($gradeClearanceMap[mb_trim((string) ($tuition->school_year ?? '')).'|'.(int) ($tuition->semester ?? 0)] ?? null)
            : null;
        $downpayment = $tuition instanceof StudentTuition
            ? (float) ($tuition->downpayment ?? 0.0)
            : 0.0;
        $needsFinanceReview = $tuition instanceof StudentTuition
            && (bool) ($tuition->needs_finance_review ?? false);

        $terms = $this->buildBillingTermsPayload(
            $student,
            $tuition,
            $currency,
            $payments,
            $originResolver,
            $receiptMap,
            $gradeClearanceMap,
            $decimals,
        );

        return [
            'enabled' => true,
            'currency' => $currency,
            'tuition_total' => $tuitionTotal,
            'tuition_paid' => $tuitionPaid,
            'tuition_balance' => $this->formatMoney($currency, $tuitionBalance, $decimals),
            'tuition_due' => $dueLabel,
            'credit_amount' => $creditAmount,
            'credit' => $this->formatMoney($currency, $creditAmount, $decimals),
            'downpayment' => $downpayment,
            'needs_finance_review' => $needsFinanceReview,
            'grade_clearance' => $currentGradeClearance,
            'discount_percent' => $discountSummary['percent'],
            'discount_amount' => $discountSummary['amount'],
            'discount_name' => $discountSummary['name'],
            'assessment_adjustment' => $assessmentAdjustment,
            'adjustment_note' => $adjustmentNote,
            'enrollment_id' => $tuition?->enrollment_id ? (int) $tuition->enrollment_id : null,
            'has_assessment_pdf' => $hasAssessmentPdf,
            'fees' => $fees,
            'payments' => $payments,
            'terms' => $terms,
        ];
    }

    /**
     * @return array{percent: int, amount: float, name: string|null, gross_lecture: float}
     */
    private function resolveDiscountSummary(StudentTuition $tuition): array
    {
        $percent = max(0, min(100, (int) ($tuition->discount ?? 0)));
        $netLecture = (float) ($tuition->total_lectures ?? 0.0);
        $grossLecture = (float) ($tuition->gross_lecture ?? 0.0);
        $name = $tuition->relationLoaded('enrollmentDiscount')
            ? $tuition->enrollmentDiscount?->name
            : null;
        if ($name === null && $tuition->discount_id !== null) {
            try {
                $name = $tuition->enrollmentDiscount()->value('name');
            } catch (Throwable) {
                $name = null;
            }
        }
        $name = is_string($name) && mb_trim($name) !== '' ? mb_trim($name) : null;

        if ($percent <= 0) {
            return [
                'percent' => 0,
                'amount' => 0.0,
                'name' => $name,
                'gross_lecture' => $grossLecture > 0.0 ? $grossLecture : $netLecture,
            ];
        }

        if ($grossLecture <= 0.0 && $netLecture > 0.0 && $percent < 100) {
            $grossLecture = round($netLecture / (1.0 - ($percent / 100.0)), 2);
        }

        $discountAmount = $grossLecture > $netLecture
            ? round($grossLecture - $netLecture, 2)
            : 0.0;

        if ($discountAmount <= 0.0 && $percent < 100 && (float) ($tuition->total_tuition ?? 0.0) > 0.0) {
            $grossTuition = round((float) $tuition->total_tuition / (1.0 - ($percent / 100.0)), 2);
            $discountAmount = max(0.0, round($grossTuition - (float) $tuition->total_tuition, 2));
        }

        return [
            'percent' => $percent,
            'amount' => $discountAmount,
            'name' => $name,
            'gross_lecture' => $grossLecture > 0.0 ? $grossLecture : $netLecture,
        ];
    }

    private function hasAssessmentResource(StudentTuition $tuition): bool
    {
        $enrollment = $tuition->enrollment;
        if ($enrollment === null) {
            return false;
        }

        try {
            if ($enrollment->relationLoaded('resources')) {
                return $enrollment->resources->contains(
                    static fn ($resource): bool => ($resource->type ?? null) === 'assessment'
                        && is_string($resource->file_path ?? null)
                        && $resource->file_path !== '',
                );
            }

            return $enrollment->resources()
                ->where('type', 'assessment')
                ->whereNotNull('file_path')
                ->where('file_path', '!=', '')
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array<int, string>
     */
    private function loadStudentReceiptIssuanceMap(Student $student): array
    {
        try {
            if (! Schema::hasTable('financial_document_issuances')) {
                return [];
            }

            return FinancialDocumentIssuance::query()
                ->where('student_id', $student->id)
                ->where('type', FinancialDocumentType::Receipt->value)
                ->where('status', '!=', FinancialDocumentStatus::Revoked->value)
                ->whereNotNull('transaction_id')
                ->pluck('document_number', 'transaction_id')
                ->mapWithKeys(static fn (mixed $docNum, mixed $txId): array => [(int) $txId => (string) $docNum])
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array{percent: int, amount: float, name: string|null, gross_lecture: float}|null  $discountSummary
     * @return list<array{label: string, amount: string}>
     */
    private function buildTuitionFees(
        StudentTuition $tuition,
        string $currency,
        ?array $discountSummary = null,
        int $decimals = 2,
    ): array {
        $discountSummary ??= $this->resolveDiscountSummary($tuition);
        $fees = [];

        $lectureDisplay = $discountSummary['percent'] > 0 && $discountSummary['amount'] > 0.0 && $discountSummary['gross_lecture'] > (float) ($tuition->total_lectures ?? 0.0)
            ? $discountSummary['gross_lecture']
            : (float) ($tuition->total_lectures ?? 0.0);

        if ($lectureDisplay > 0) {
            $fees[] = [
                'label' => 'Tuition / Lecture fees',
                'amount' => $this->formatMoney($currency, $lectureDisplay, $decimals),
            ];
        }
        if ((float) ($tuition->total_laboratory ?? 0) > 0) {
            $fees[] = [
                'label' => 'Laboratory fees',
                'amount' => $this->formatMoney($currency, (float) $tuition->total_laboratory, $decimals),
            ];
        }
        if ((float) ($tuition->total_miscelaneous_fees ?? 0) > 0) {
            $fees[] = [
                'label' => 'Miscellaneous fees',
                'amount' => $this->formatMoney($currency, (float) $tuition->total_miscelaneous_fees, $decimals),
            ];
        }
        if ($tuition->enrollment_id !== null) {
            try {
                if (Schema::hasTable('additional_fees')) {
                    $additionalFees = AdditionalFee::query()
                        ->where('enrollment_id', $tuition->enrollment_id)
                        ->where(static function ($query): void {
                            $query->where('is_separate_transaction', false)
                                ->orWhereNull('is_separate_transaction');
                        })
                        ->orderBy('id')
                        ->get(['fee_name', 'amount']);

                    foreach ($additionalFees as $additionalFee) {
                        $feeAmount = (float) ($additionalFee->amount ?? 0.0);
                        if ($feeAmount <= 0.0) {
                            continue;
                        }
                        $feeName = mb_trim((string) ($additionalFee->fee_name ?? ''));
                        $fees[] = [
                            'label' => $feeName !== '' ? $feeName : 'Additional fee',
                            'amount' => $this->formatMoney($currency, $feeAmount, $decimals),
                        ];
                    }
                }
            } catch (Throwable) {
                // Skip additional fees if table or columns are unavailable.
            }
        }
        if ($discountSummary['percent'] > 0) {
            $labelBase = $discountSummary['name'] ?? 'Scholarship / Discount';
            $fees[] = [
                'label' => "{$labelBase} ({$discountSummary['percent']}%)",
                'amount' => $discountSummary['amount'] > 0.0
                    ? '-'.$this->formatMoney($currency, $discountSummary['amount'], $decimals)
                    : ($discountSummary['percent'] >= 100 ? '100% Waived' : "-{$discountSummary['percent']}%"),
            ];
        }

        $adjustment = round((float) ($tuition->assessment_adjustment ?? 0.0), 2);
        if (abs($adjustment) >= 0.01) {
            $note = mb_trim((string) ($tuition->adjustment_note ?? ''));
            $fees[] = [
                'label' => $note !== '' ? "Assessment adjustment · {$note}" : 'Assessment adjustment',
                'amount' => ($adjustment < 0 ? '-' : '+').$this->formatMoney($currency, abs($adjustment), $decimals),
            ];
        }

        return $fees;
    }

    /**
     * @param  array<int, string>  $receiptMap
     * @return array<string, mixed>|null
     */
    private function mapStudentTransactionRow(
        StudentTransaction $row,
        string $currency,
        TransactionOriginResolver $originResolver,
        array $receiptMap = [],
        int $decimals = 2,
    ): ?array {
        $tx = $row->transaction;
        $hasTransaction = $tx instanceof Transaction && $tx->exists;

        if (! $hasTransaction && $row->amount === null) {
            return null;
        }

        $rowAmount = (float) ($row->amount ?? 0.0);
        $amount = $rowAmount > 0.0
            ? $rowAmount
            : ($hasTransaction ? (float) $tx->raw_total_amount : 0.0);

        $dateValue = $hasTransaction
            ? ($tx->transaction_date ?? $tx->created_at ?? $row->created_at)
            : $row->created_at;

        $method = $hasTransaction ? (string) ($tx->payment_method ?: 'Cashier') : 'Cashier';
        $reference = $hasTransaction
            ? (string) ($tx->invoicenumber ?: $tx->transaction_number ?: 'TX-'.$tx->id)
            : 'OR-'.$row->id;
        $description = $hasTransaction
            ? mb_trim((string) ($tx->description ?? ''))
            : '';
        $rawStatus = (string) ($row->status ?: ($hasTransaction ? ($tx->status ?? '') : ''));
        $normalizedStatus = mb_strtolower(mb_trim($rawStatus));
        $statusLabel = match ($normalizedStatus) {
            'paid', 'completed', 'verified' => 'Verified',
            'pending' => 'Pending',
            'voided', 'reversed', 'cancelled', 'canceled' => 'Reversed',
            '' => 'Posted',
            default => ucfirst(str_replace('_', ' ', $normalizedStatus)),
        };

        $originChannel = null;
        $originLabel = null;
        $cashierName = null;
        $officialReceiptAvailable = false;
        $officialReceiptDocNumber = null;

        if ($hasTransaction) {
            try {
                $origin = $originResolver->resolveOrigin($tx);
                $originChannel = $origin['channel'];
                $originLabel = $origin['label'];
            } catch (Throwable) {
                $originChannel = null;
                $originLabel = null;
            }
            $cashierName = $tx->relationLoaded('user') ? $tx->user?->name : null;
            $officialReceiptDocNumber = $receiptMap[(int) $tx->id] ?? null;
            $officialReceiptAvailable = $amount > 0.0
                && in_array($normalizedStatus, ['paid', 'completed', 'verified'], true)
                && in_array(mb_strtolower(mb_trim((string) ($tx->status ?? ''))), ['paid', 'completed', 'verified'], true);
        }

        $allocations = [];
        if ($hasTransaction && $tx->relationLoaded('paymentAllocations')) {
            foreach ($tx->paymentAllocations as $allocation) {
                $allocAmount = round((float) ($allocation->amount ?? 0.0), 2);
                if ($allocAmount <= 0.0) {
                    continue;
                }
                $rawCategory = mb_trim((string) ($allocation->charge_category ?? $allocation->target_type ?? ''));
                $allocLabel = $rawCategory !== ''
                    ? ucfirst(str_replace('_', ' ', $rawCategory))
                    : 'Tuition payment';
                $allocNotes = mb_trim((string) ($allocation->notes ?? ''));
                $allocations[] = [
                    'label' => $allocLabel,
                    'amount' => $this->formatMoney($currency, $allocAmount, $decimals),
                    'amount_value' => $allocAmount,
                    'notes' => $allocNotes !== '' ? $allocNotes : null,
                ];
            }
        }

        return [
            'id' => $hasTransaction ? (int) $tx->id : (int) $row->id,
            'transaction_id' => $hasTransaction ? (int) $tx->id : null,
            'date' => $this->formatDateValue($dateValue, 'Recent'),
            'method' => $method !== '' ? $method : 'Cashier',
            'reference' => $reference,
            'amount' => $this->formatMoney($currency, $amount, $decimals),
            'description' => $description !== '' ? $description : 'Tuition Payment',
            'status' => $statusLabel,
            'origin_channel' => $originChannel,
            'origin_label' => $originLabel,
            'cashier_name' => $cashierName,
            'official_receipt_available' => $officialReceiptAvailable,
            'official_receipt_document_number' => $officialReceiptDocNumber,
            'allocations' => $allocations,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $fallbackCurrentPayments
     * @param  array<int, string>  $receiptMap
     * @param  array<string, array{cleared: bool, remarks: string|null}>  $gradeClearanceMap
     * @return list<array<string, mixed>>
     */
    private function buildBillingTermsPayload(
        Student $student,
        ?StudentTuition $currentTuition,
        string $currency,
        array $fallbackCurrentPayments,
        TransactionOriginResolver $originResolver,
        array $receiptMap = [],
        array $gradeClearanceMap = [],
        int $decimals = 2,
    ): array {
        try {
            $hasInstallmentsTable = Schema::hasTable('student_tuition_installments');
            $withRelations = [
                'enrollment' => static fn ($query) => $query->withoutSchoolScope()->with('resources'),
                'enrollmentDiscount',
            ];
            if ($hasInstallmentsTable) {
                $withRelations['installments'] = static fn ($query) => $query
                    ->orderBy('sequence')
                    ->select(['id', 'student_tuition_id', 'term', 'sequence', 'amount']);
            }

            $allTuitions = StudentTuition::query()
                ->where('student_id', $student->id)
                ->with($withRelations)
                ->orderByDesc('school_year')
                ->orderByDesc('semester')
                ->orderByDesc('id')
                ->get();

            if ($allTuitions->isEmpty()) {
                return [];
            }

            $terms = [];

            $billing = app(EnrollmentBillingService::class);
            foreach ($allTuitions as $index => $row) {
                $total = (float) ($row->overall_tuition > 0 ? $row->overall_tuition : $row->total_tuition);
                $paid = max(0.0, $billing->totalPaid($row));
                $position = $billing->accountPosition($row, $paid);
                $balance = max(0.0, (float) $position['balance_due']);
                $creditAmount = max(0.0, (float) $position['credit']);
                $discountSummary = $this->resolveDiscountSummary($row);
                $assessmentAdjustment = round((float) ($row->assessment_adjustment ?? 0.0), 2);
                $adjustmentNote = mb_trim((string) ($row->adjustment_note ?? '')) ?: null;
                $isCurrent = $currentTuition instanceof StudentTuition
                    ? (int) $row->id === (int) $currentTuition->id
                    : $index === 0;

                $semInt = (int) ($row->semester ?? 1);
                $sy = mb_trim((string) ($row->school_year ?? ''));
                $semShort = match ($semInt) {
                    1 => '1st Sem',
                    2 => '2nd Sem',
                    3 => 'Summer',
                    default => "Sem {$semInt}",
                };
                $semFull = match ($semInt) {
                    1 => 'First Semester',
                    2 => 'Second Semester',
                    3 => 'Summer Term',
                    default => "Semester {$semInt}",
                };
                $termLabel = $sy !== '' ? "{$semShort} · {$sy}" : $semShort;
                $termFull = $sy !== '' ? "{$semFull} · A.Y. {$sy}" : $semFull;

                $installments = [];
                if ($hasInstallmentsTable) {
                    try {
                        $rows = $row->relationLoaded('installments')
                            ? $row->installments
                            : $row->installments()
                                ->orderBy('sequence')
                                ->get(['term', 'sequence', 'amount']);
                        $remainingPaid = max(0.0, $paid - (float) ($row->downpayment ?? 0.0));
                        foreach ($rows as $inst) {
                            $instAmount = round((float) ($inst->amount ?? 0.0), 2);
                            $paidTowardsInst = $balance <= 0.0
                                ? $instAmount
                                : round(min($instAmount, max(0.0, $remainingPaid)), 2);
                            $remainingTowardsInst = $balance <= 0.0
                                ? 0.0
                                : round(max(0.0, $instAmount - $paidTowardsInst), 2);
                            $isPaid = $balance <= 0.0 || ($remainingPaid + 0.009 >= $instAmount && $instAmount > 0.0);
                            $remainingPaid = max(0.0, $remainingPaid - $instAmount);
                            $rawTerm = mb_trim((string) ($inst->term ?? ''));
                            $installments[] = [
                                'label' => $rawTerm !== '' ? ucfirst(str_replace('_', ' ', $rawTerm)) : 'Installment '.(int) $inst->sequence,
                                'amount' => $this->formatMoney($currency, $instAmount, $decimals),
                                'amount_value' => $instAmount,
                                'paid' => $isPaid,
                                'paid_amount' => $paidTowardsInst,
                                'remaining_amount' => $remainingTowardsInst,
                            ];
                        }
                    } catch (Throwable) {
                        $installments = [];
                    }
                }

                $termPayments = [];
                if ($row->enrollment !== null) {
                    try {
                        $row->enrollment->setRelation('student', $student);
                        $termPayments = $row->enrollment->enrollmentTransactions()
                            ->with([
                                'transaction.user',
                                'transaction.studentTransactions',
                                'transaction.adminTransactions',
                                'transaction.paymentAllocations',
                            ])
                            ->get()
                            ->map(fn (StudentTransaction $txRow): ?array => $this->mapStudentTransactionRow($txRow, $currency, $originResolver, $receiptMap, $decimals))
                            ->filter()
                            ->values()
                            ->all();
                    } catch (Throwable) {
                        $termPayments = [];
                    }
                }
                if ($termPayments === [] && $isCurrent) {
                    $termPayments = $fallbackCurrentPayments;
                }

                $rawStatus = $row->status instanceof BackedEnum
                    ? (string) $row->status->value
                    : (string) ($row->status ?? '');
                $statusLabel = $balance <= 0.0
                    ? 'Settled'
                    : ucfirst(str_replace('_', ' ', $rawStatus !== '' ? $rawStatus : ($paid > 0.0 ? 'Partial' : 'Unpaid')));

                $terms[] = [
                    'id' => (string) $row->id,
                    'enrollment_id' => $row->enrollment_id ? (int) $row->enrollment_id : null,
                    'has_assessment_pdf' => $this->hasAssessmentResource($row),
                    'school_year' => $sy,
                    'semester' => $semInt,
                    'term_label' => $termLabel,
                    'term_full' => $termFull,
                    'is_current' => $isCurrent,
                    'status' => $statusLabel,
                    'currency' => $currency,
                    'tuition_total' => $total,
                    'tuition_paid' => $paid,
                    'tuition_balance_amount' => $balance,
                    'tuition_balance' => $this->formatMoney($currency, $balance, $decimals),
                    'tuition_due' => $this->resolveTuitionDueLabel($row, $paid, $balance),
                    'credit_amount' => $creditAmount,
                    'credit' => $this->formatMoney($currency, $creditAmount, $decimals),
                    'downpayment' => (float) ($row->downpayment ?? 0.0),
                    'needs_finance_review' => (bool) ($row->needs_finance_review ?? false),
                    'grade_clearance' => $gradeClearanceMap["{$sy}|{$semInt}"] ?? null,
                    'discount' => (float) $discountSummary['percent'],
                    'discount_percent' => $discountSummary['percent'],
                    'discount_amount' => $discountSummary['amount'],
                    'discount_name' => $discountSummary['name'],
                    'assessment_adjustment' => $assessmentAdjustment,
                    'adjustment_note' => $adjustmentNote,
                    'fees' => $this->buildTuitionFees($row, $currency, $discountSummary, $decimals),
                    'installments' => $installments,
                    'payments' => $termPayments,
                ];
            }

            return $terms;
        } catch (Throwable) {
            return [];
        }
    }

    private function resolveTuitionDueLabel(StudentTuition $tuition, float $tuitionPaid, float $tuitionBalance): string
    {
        if ($tuitionBalance <= 0.0) {
            return 'Up to date';
        }

        try {
            if (Schema::hasTable('student_tuition_installments')) {
                $installments = $tuition->relationLoaded('installments')
                    ? $tuition->installments
                    : $tuition->installments()
                        ->orderBy('sequence')
                        ->get(['term', 'sequence', 'amount']);

                if ($installments->isNotEmpty()) {
                    $remainingPaid = max(0.0, $tuitionPaid - (float) ($tuition->downpayment ?? 0.0));
                    foreach ($installments as $installment) {
                        $installmentAmount = (float) ($installment->amount ?? 0.0);
                        if ($remainingPaid + 0.009 < $installmentAmount) {
                            $term = mb_trim((string) ($installment->term ?? ''));
                            if ($term !== '') {
                                return ucfirst(str_replace('_', ' ', $term)).' installment';
                            }

                            break;
                        }
                        $remainingPaid -= $installmentAmount;
                    }
                }
            }
        } catch (Throwable) {
            // Fall through to tuition status if installment schedule lookup is unavailable.
        }

        $status = $tuition->status instanceof BackedEnum
            ? (string) $tuition->status->value
            : (string) ($tuition->status ?? 'Pending');

        return ucfirst(str_replace('_', ' ', $status !== '' ? $status : 'Pending'));
    }

    /**
     * @param  array<int, int>  $classIds
     * @return array<int, array<string, string>>
     */
    private function buildAnnouncements(Student $student, array $classIds): array
    {
        $items = [];

        try {
            if (class_exists(AnnouncementDataService::class) && Schema::hasTable('announcements')) {
                $dashboardItems = app(AnnouncementDataService::class)->getDashboardItems();
                if ($dashboardItems instanceof Collection || is_array($dashboardItems)) {
                    foreach ($dashboardItems as $entry) {
                        $arr = is_array($entry) ? $entry : (array) $entry;
                        $title = (string) ($arr['title'] ?? '');
                        if ($title === '') {
                            continue;
                        }
                        $items[] = [
                            'source' => (string) ($arr['category'] ?? $arr['department'] ?? 'Campus'),
                            'title' => $title,
                            'body' => mb_trim(strip_tags((string) ($arr['content'] ?? $arr['body'] ?? $arr['excerpt'] ?? ''))),
                            'date' => (string) ($arr['published_at_human'] ?? $arr['published_at'] ?? $arr['date'] ?? 'Recent'),
                        ];
                    }
                }
            }
        } catch (Throwable) {
            // Announcements module may be disabled cleanly; skip without failing portal sync.
        }

        if ($classIds !== []) {
            try {
                if (Schema::hasTable('class_posts')) {
                    $query = ClassPost::query()
                        ->whereIn('class_id', $classIds)
                        ->with(['class' => static fn ($query) => $query->withoutSchoolScope()->select('id', 'subject_code')])
                        ->latest('created_at');

                    app(ClassPostPolicy::class)->scopeVisibleToStudent($query, $student);
                    $posts = $query->limit(6)->get();

                    foreach ($posts as $post) {
                        $items[] = [
                            'source' => (string) ($post->class?->subject_code ?? 'Class'),
                            'title' => (string) ($post->title ?? 'Class announcement'),
                            'body' => mb_trim(strip_tags((string) ($post->content ?? ''))),
                            'date' => $this->formatDateValue($post->created_at, 'Recent', 'M j'),
                        ];
                    }
                }
            } catch (Throwable) {
                // Skip class posts cleanly if unavailable.
            }
        }

        return array_slice($items, 0, 10);
    }

    /**
     * @return Collection<string, mixed>
     */
    private function resolvePublishedGrades(GradeReleaseService $gradeReleases, Student $student): Collection
    {
        try {
            if (! Schema::hasTable('grade_releases')) {
                return collect();
            }

            return $gradeReleases->releases($student);
        } catch (Throwable) {
            return collect();
        }
    }

    /**
     * @param  Collection<string, mixed>  $publishedGrades
     * @return array<string, mixed>
     */
    private function resolvePublishedClass(
        GradeReleaseService $gradeReleases,
        ClassEnrollment $enrollment,
        Collection $publishedGrades,
        Student $student,
    ): array {
        try {
            return $gradeReleases->publishedClass($enrollment, $publishedGrades, $student) ?? [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Batch-compute attendance percentages for all enrolled classes in a single query.
     *
     * @param  list<int>  $classIds
     * @return array<int, int>
     */
    private function computeAttendancePercentMap(Student $student, array $classIds): array
    {
        if ($classIds === [] || ! class_exists(ClassAttendanceRecord::class)) {
            return [];
        }

        try {
            if (! Schema::hasTable('class_attendance_records')) {
                return [];
            }

            $records = ClassAttendanceRecord::query()
                ->with('session:id,class_id')
                ->where('student_id', $student->id)
                ->where(static function ($query) use ($classIds): void {
                    $query->whereIn('class_id', $classIds)
                        ->orWhereHas('session', static fn ($sessionQuery) => $sessionQuery->whereIn('class_id', $classIds));
                })
                ->get(['class_id', 'class_attendance_session_id', 'status']);

            if ($records->isEmpty()) {
                return [];
            }

            $totals = [];
            $attended = [];

            foreach ($records as $record) {
                $resolvedClassId = (int) ($record->class_id ?: ($record->session?->class_id ?? 0));
                if ($resolvedClassId <= 0 || ! in_array($resolvedClassId, $classIds, true)) {
                    continue;
                }

                $totals[$resolvedClassId] = ($totals[$resolvedClassId] ?? 0) + 1;

                $rawStatus = $record->status instanceof BackedEnum
                    ? (string) $record->status->value
                    : (string) ($record->status ?? '');

                if (in_array(mb_strtolower($rawStatus), ['present', 'late', 'excused'], true)) {
                    $attended[$resolvedClassId] = ($attended[$resolvedClassId] ?? 0) + 1;
                }
            }

            $percentages = [];
            foreach ($totals as $classId => $count) {
                $percentages[$classId] = $count > 0
                    ? (int) round((($attended[$classId] ?? 0) / $count) * 100)
                    : 100;
            }

            return $percentages;
        } catch (Throwable) {
            return [];
        }
    }

    private function resolvePublicAssetUrl(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = mb_trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, 'http://') || str_starts_with($trimmed, 'https://')) {
            return $trimmed;
        }

        if (str_starts_with($trimmed, '/')) {
            return url($trimmed);
        }

        $defaultDisk = (string) config('filesystems.default', 'public');
        $r2BaseUrl = mb_rtrim((string) config('filesystems.disks.r2.url', ''), '/');
        if ($defaultDisk === 'r2' && $r2BaseUrl !== '') {
            return $r2BaseUrl.'/'.mb_ltrim($trimmed, '/');
        }

        $storageUrl = Storage::url($trimmed);
        if (str_starts_with($storageUrl, 'http://') || str_starts_with($storageUrl, 'https://')) {
            return $storageUrl;
        }

        return url($storageUrl);
    }

    /**
     * @return array<string, array{cleared: bool, remarks: string|null}>
     */
    private function loadGradeClearanceMap(Student $student): array
    {
        try {
            if (! Schema::hasTable('grade_release_clearances')) {
                return [];
            }

            $map = [];
            $rows = GradeReleaseClearance::query()
                ->where('student_id', $student->id)
                ->get(['school_year', 'semester', 'is_cleared', 'remarks']);

            foreach ($rows as $row) {
                $sy = mb_trim((string) ($row->school_year ?? ''));
                $sem = (int) ($row->semester ?? 0);
                if ($sy === '' || $sem <= 0) {
                    continue;
                }
                $remarks = mb_trim((string) ($row->remarks ?? ''));
                $map["{$sy}|{$sem}"] = [
                    'cleared' => (bool) $row->is_cleared,
                    'remarks' => $remarks !== '' ? $remarks : null,
                ];
            }

            return $map;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<array{id: int, office: string, office_label: string, title: string, reason: string, severity: string, blocks_enrollment: bool, blocks_grade_release: bool}>
     */
    private function resolveActiveHolds(Student $student): array
    {
        try {
            if (! Schema::hasTable('student_holds')) {
                return [];
            }

            $activeHolds = app(StudentHoldService::class)->activeHoldsForStudent((int) $student->id);
            if ($activeHolds->isEmpty()) {
                return [];
            }

            return $activeHolds
                ->map(static function ($hold): array {
                    $office = $hold->office instanceof BackedEnum
                        ? (string) $hold->office->value
                        : mb_trim((string) ($hold->office ?? 'campus'));
                    $officeKey = mb_strtolower($office);
                    $officeLabel = StudentHold::OFFICES[$officeKey]
                        ?? ucfirst(str_replace('_', ' ', $office !== '' ? $office : 'Campus'));
                    $title = mb_trim((string) ($hold->title ?? ''));
                    $reason = mb_trim((string) ($hold->reason ?? ''));
                    $severity = $hold->severity instanceof BackedEnum
                        ? (string) $hold->severity->value
                        : mb_strtolower(mb_trim((string) ($hold->severity ?? 'warning')));

                    return [
                        'id' => (int) ($hold->id ?? 0),
                        'office' => $officeKey !== '' ? $officeKey : 'campus',
                        'office_label' => $officeLabel,
                        'title' => $title !== '' ? $title : "{$officeLabel} Hold",
                        'reason' => $reason,
                        'severity' => $severity !== '' ? $severity : 'warning',
                        'blocks_enrollment' => (bool) ($hold->blocks_enrollment ?? false),
                        'blocks_grade_release' => (bool) ($hold->blocks_grade_release ?? false),
                    ];
                })
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  list<array{id: int, office: string, office_label: string, title: string, reason: string, severity: string, blocks_enrollment: bool, blocks_grade_release: bool}>  $activeHolds
     */
    private function formatHoldNoteFromActiveHolds(array $activeHolds): ?string
    {
        if ($activeHolds === []) {
            return null;
        }

        return collect($activeHolds)
            ->map(static function (array $hold): string {
                $title = $hold['title'];
                $reason = $hold['reason'];

                return mb_trim($title.($reason !== '' ? ': '.$reason : ''));
            })
            ->implode(' · ');
    }

    private function formatIsoDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            if ($value instanceof DateTimeInterface) {
                return Carbon::instance($value)->format('Y-m-d');
            }

            return Carbon::parse((string) $value)->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }

    private function resolveCurrencyCode(GeneralSettingsService $generalSettings): string
    {
        try {
            return app(SiteSettings::class)->getCurrency();
        } catch (Throwable) {
            try {
                return $generalSettings->getCurrency();
            } catch (Throwable) {
                return 'PHP';
            }
        }
    }

    private function resolveYearLevel(Student $student): string
    {
        try {
            $formatted = mb_trim((string) $student->formatted_academic_year);
            if ($formatted !== '' && $formatted !== 'Year') {
                return $formatted;
            }
        } catch (Throwable) {
            // Fall back to standard year level formatting.
        }

        return match ((string) ($student->academic_year ?? '')) {
            '1' => '1st Year',
            '2' => '2nd Year',
            '3' => '3rd Year',
            '4' => '4th Year',
            '5' => '5th Year',
            '11' => 'Grade 11',
            '12' => 'Grade 12',
            default => 'Student',
        };
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function resolveTermProgress(mixed $startDate, mixed $endDate): array
    {
        if (empty($startDate) || empty($endDate)) {
            return [12, 18];
        }

        try {
            $start = Carbon::parse($startDate);
            $end = Carbon::parse($endDate);
            $totalWeeks = max(1, (int) ceil($start->diffInDays($end) / 7));
            $termWeeks = min(24, max(12, $totalWeeks));
            $elapsed = (int) floor($start->diffInDays(now(), false) / 7) + 1;
            $termWeek = max(1, min($termWeeks, $elapsed));

            return [$termWeek, $termWeeks];
        } catch (Throwable) {
            return [12, 18];
        }
    }

    private function normalizeDayShort(string $raw): ?string
    {
        $prefix = mb_strtolower(mb_substr(mb_trim($raw), 0, 3));

        return match ($prefix) {
            'mon' => 'Mon',
            'tue' => 'Tue',
            'wed' => 'Wed',
            'thu' => 'Thu',
            'fri' => 'Fri',
            'sat' => 'Sat',
            'sun' => 'Sun',
            default => null,
        };
    }

    private function formatTimeValue(mixed $value, string $fallback): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('g:i A');
        }

        $raw = mb_trim((string) ($value ?? ''));
        if ($raw === '') {
            return $fallback;
        }

        $timestamp = strtotime($raw);
        if ($timestamp === false) {
            return $fallback;
        }

        return date('g:i A', $timestamp);
    }

    private function formatDateValue(mixed $value, string $fallback, string $format = 'M j, Y'): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format($format);
        }

        $raw = mb_trim((string) ($value ?? ''));
        if ($raw === '') {
            return $fallback;
        }

        try {
            return Carbon::parse($raw)->format($format);
        } catch (Throwable) {
            return $fallback;
        }
    }

    /**
     * @param  Collection<int, ClassEnrollment>  $enrollments
     * @return list<array<string, mixed>>
     */
    private function buildDueSoonItems(Student $student, Collection $enrollments): array
    {
        if (! (bool) config('mobile.lms_classroom_enabled', true) || $enrollments->isEmpty()) {
            return [];
        }

        try {
            if (! Schema::hasTable('class_posts') || ! Schema::hasTable('class_post_submissions')) {
                return [];
            }

            $policy = app(ClassPostPolicy::class);
            $submissionService = app(SubmissionService::class);
            $enrollmentByClassId = $enrollments
                ->filter(static fn (ClassEnrollment $e): bool => $e->class !== null)
                ->keyBy('class_id');

            if ($enrollmentByClassId->isEmpty()) {
                return [];
            }

            $classIds = $enrollmentByClassId->keys()->map(static fn (mixed $id): int => (int) $id)->values()->all();
            $visiblePosts = ClassPost::query()
                ->whereIn('class_id', $classIds)
                ->tap(static fn ($query) => $policy->scopeVisibleToStudent($query, $student))
                ->latest('id')
                ->get()
                ->filter(static function (ClassPost $post) use ($enrollmentByClassId, $policy): bool {
                    $enrollment = $enrollmentByClassId->get($post->class_id);

                    return $enrollment instanceof ClassEnrollment && $policy->isVisibleToEnrollment($post, $enrollment);
                })
                ->values();

            if ($visiblePosts->isEmpty()) {
                return [];
            }

            $submittedPostIds = ClassPostSubmission::query()
                ->where('student_id', $student->id)
                ->whereIn('class_post_id', $visiblePosts->pluck('id'))
                ->whereNotIn('status', ['unsubmitted', 'draft'])
                ->pluck('class_post_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            $timezone = (string) config('app.timezone', 'UTC');
            $items = [];

            foreach ($visiblePosts as $post) {
                if (! $submissionService->isSubmittable($post) || in_array((int) $post->id, $submittedPostIds, true)) {
                    continue;
                }

                $effectiveDueAt = $submissionService->resolveEffectiveDueAt($post);
                if ($effectiveDueAt === null) {
                    continue;
                }

                /** @var ClassEnrollment|null $enrollment */
                $enrollment = $enrollmentByClassId->get($post->class_id);
                /** @var Classes|null $class */
                $class = $enrollment?->class;
                if (! $class instanceof Classes) {
                    continue;
                }

                $subject = $class->isShs()
                    ? $class->shsSubject
                    : ($class->subject ?? $class->subjectByCode ?? $class->subjectByCodeFallback);

                $items[] = [
                    'sort_ts' => $effectiveDueAt->getTimestamp(),
                    'payload' => [
                        'post_id' => $post->id,
                        'class_id' => $class->id,
                        'subject_code' => (string) ($subject?->code ?? $class->subject_code ?? 'N/A'),
                        'section' => (string) ($class->section ?? 'N/A'),
                        'title' => $post->title,
                        'type' => $post->type?->value ?? (string) $post->type,
                        'due_date' => $post->due_date?->toDateString() ?? $effectiveDueAt->copy()->timezone($timezone)->toDateString(),
                        'due_at' => $effectiveDueAt->copy()->timezone($timezone)->toIso8601String(),
                        'late_policy' => $submissionService->resolveEffectiveLatePolicy($post, $class),
                        'total_points' => $post->total_points,
                        'is_overdue' => now()->greaterThan($effectiveDueAt),
                    ],
                ];
            }

            usort($items, static fn (array $a, array $b): int => $a['sort_ts'] <=> $b['sort_ts']);

            return array_slice(
                array_map(static fn (array $item): array => $item['payload'], $items),
                0,
                10,
            );
        } catch (Throwable) {
            return [];
        }
    }

    private function formatGrade(mixed $value, int $decimalPlaces = 2): string
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        if ($value === null || $value === '') {
            return '—';
        }

        if (is_numeric($value)) {
            $places = max(0, min(4, $decimalPlaces));

            return number_format((float) $value, $places);
        }

        return (string) $value;
    }

    private function formatMoney(string $currency, float $amount, int $decimals = 2): string
    {
        return $currency.number_format($amount, $decimals);
    }

    /**
     * Build the student's full academic curriculum checklist grouped by year and semester,
     * mirroring the web administrator `students/show.tsx` checklist while enforcing
     * student-visible grade release snapshots.
     *
     * @param  Collection<string, mixed>  $publishedGrades
     * @return array<string, mixed>
     */
    private function buildChecklistPayload(
        Student $student,
        GradeReleaseService $gradeReleases,
        Collection $publishedGrades,
        GradingSystemService $gradingSystem,
        GradeEvaluationService $gradeEvaluator,
    ): array {
        $school = $student->school_id ? School::query()->find($student->school_id) : null;
        $gradingConfig = $gradingSystem->getConfig($school);
        $decimalPlaces = max(0, min(4, (int) ($gradingConfig['decimal_places'] ?? 2)));
        $direction = (string) ($gradingConfig['direction'] ?? 'higher_is_better');
        $numericMin = (float) ($gradingConfig['numeric_min'] ?? 0);
        $numericMax = (float) ($gradingConfig['numeric_max'] ?? 100);
        $scaleLabel = $direction === 'lower_is_better'
            ? number_format($numericMin, $decimalPlaces).'–'.number_format($numericMax, $decimalPlaces)
            : ($decimalPlaces > 0 && ($numericMax <= 10.0 || $numericMin !== (float) (int) $numericMin || $numericMax !== (float) (int) $numericMax)
                ? number_format($numericMin, $decimalPlaces).'–'.number_format($numericMax, $decimalPlaces)
                : (int) $numericMin.'–'.(int) $numericMax);

        $emptyPayload = [
            'grading' => [
                'direction' => $direction,
                'decimal_places' => $decimalPlaces,
                'numeric_min' => $numericMin,
                'numeric_max' => $numericMax,
                'scale_label' => $scaleLabel,
            ],
            'summary' => [
                'overall_gwa' => null,
                'total_units' => 0,
                'completed_units' => 0,
                'in_progress_units' => 0,
                'failed_units' => 0,
                'remaining_units' => 0,
                'progress_percentage' => 0.0,
                'total_subjects' => 0,
                'completed_subjects' => 0,
                'in_progress_subjects' => 0,
                'failed_subjects' => 0,
                'dropped_subjects' => 0,
                'not_completed_subjects' => 0,
                'graded_subjects' => 0,
                'graded_units' => 0,
            ],
            'years' => [],
        ];

        try {
            $isShs = $student->student_type === StudentType::SeniorHighSchool && $student->shs_strand_id !== null;
            $curriculumSubjects = collect();

            if ($isShs && Schema::hasTable('strand_subjects')) {
                $curriculumSubjects = StrandSubject::query()
                    ->where('strand_id', $student->shs_strand_id)
                    ->orderBy('grade_year')
                    ->orderBy('semester')
                    ->orderBy('code')
                    ->get()
                    ->map(static fn (StrandSubject $strandSubject): object => (object) [
                        'id' => (int) $strandSubject->id,
                        'academic_year' => (int) ($strandSubject->grade_year ?? 11),
                        'semester' => (int) ($strandSubject->semester ?? 1),
                        'code' => (string) $strandSubject->code,
                        'title' => (string) $strandSubject->title,
                        'units' => 1,
                    ]);
            } elseif ($student->course_id !== null && Schema::hasTable('subject')) {
                $curriculumSubjects = Subject::withoutSchoolScope()
                    ->where('course_id', $student->course_id)
                    ->orderBy('academic_year')
                    ->orderBy('semester')
                    ->orderBy('code')
                    ->get()
                    ->map(static fn (Subject $subject): object => (object) [
                        'id' => (int) $subject->id,
                        'academic_year' => (int) ($subject->academic_year ?? 1),
                        'semester' => (int) ($subject->semester ?? 1),
                        'code' => (string) $subject->code,
                        'title' => (string) $subject->title,
                        'units' => (int) ($subject->units ?? 0),
                    ]);
            }

            if ($curriculumSubjects->isEmpty()) {
                return $emptyPayload;
            }

            $rawEnrollments = Schema::hasTable('subject_enrollments')
                ? SubjectEnrollment::withoutSchoolScope()
                    ->where('student_id', $student->id)
                    ->with(['subject' => static fn ($query) => $query->withoutSchoolScope()])
                    ->get()
                : collect();

            $hasReleaseTable = Schema::hasTable('grade_releases');
            $visibleEnrollments = $hasReleaseTable
                ? $rawEnrollments->map(
                    static fn (SubjectEnrollment $enrollment): SubjectEnrollment => $gradeReleases->studentVisibleSubject(
                        $enrollment,
                        $publishedGrades,
                        $student,
                    ),
                )
                : $rawEnrollments;

            $creditedOrInternal = $visibleEnrollments->filter(
                static fn (SubjectEnrollment $enrollment): bool => $enrollment->classification !== SubjectEnrolledEnum::NON_CREDITED->value,
            );

            $enrollmentsBySubjectId = [];
            $enrollmentsByCode = [];
            foreach ($creditedOrInternal as $enrollment) {
                if ($enrollment->subject_id !== null) {
                    $enrollmentsBySubjectId[(int) $enrollment->subject_id][] = $enrollment;
                }
                if ($enrollment->credited_subject_id !== null && (int) $enrollment->credited_subject_id !== (int) $enrollment->subject_id) {
                    $enrollmentsBySubjectId[(int) $enrollment->credited_subject_id][] = $enrollment;
                }
                $codeKey = mb_strtoupper(mb_trim((string) ($enrollment->subject?->code ?? $enrollment->external_subject_code ?? '')));
                if ($codeKey !== '') {
                    $enrollmentsByCode[$codeKey][] = $enrollment;
                }
            }

            $totalUnits = 0;
            $completedUnits = 0;
            $inProgressUnits = 0;
            $failedUnits = 0;
            $remainingUnits = 0;

            $totalSubjects = 0;
            $completedSubjects = 0;
            $inProgressSubjects = 0;
            $failedSubjects = 0;
            $droppedSubjects = 0;
            $notCompletedSubjects = 0;

            $allGwaEntries = [];
            $years = [];

            foreach ($curriculumSubjects->groupBy('academic_year') as $yearKey => $subjectsForYear) {
                $yearInt = (int) $yearKey;
                $yearGwaEntries = [];
                $yearCompletedSubjects = 0;
                $yearTotalSubjects = 0;
                $yearCompletedUnits = 0;
                $yearTotalUnits = 0;
                $semestersPayload = [];

                foreach ($subjectsForYear->groupBy('semester') as $semKey => $subjectsForSem) {
                    $semInt = (int) $semKey;
                    $semGwaEntries = [];
                    $subjectRows = [];

                    foreach ($subjectsForSem as $subject) {
                        $units = max(0, (int) $subject->units);
                        $totalSubjects++;
                        $totalUnits += $units;
                        $yearTotalSubjects++;
                        $yearTotalUnits += $units;

                        $matched = $isShs
                            ? collect($enrollmentsByCode[mb_strtoupper(mb_trim((string) $subject->code))] ?? [])
                            : collect($enrollmentsBySubjectId[(int) $subject->id] ?? []);

                        $primaryEnrollment = $this->selectChecklistEnrollment($matched, $gradingConfig);
                        $primaryEval = $this->evaluateChecklistEnrollment(
                            $primaryEnrollment,
                            $gradingConfig,
                            $gradeEvaluator,
                            $decimalPlaces,
                        );

                        if ($primaryEval['status_key'] === 'passed') {
                            $completedSubjects++;
                            $completedUnits += $units;
                            $yearCompletedSubjects++;
                            $yearCompletedUnits += $units;
                        } elseif ($primaryEval['status_key'] === 'in_progress') {
                            $inProgressSubjects++;
                            $inProgressUnits += $units;
                        } elseif ($primaryEval['status_key'] === 'failed') {
                            $failedSubjects++;
                            $failedUnits += $units;
                            $remainingUnits += $units;
                        } elseif ($primaryEval['status_key'] === 'dropped') {
                            $droppedSubjects++;
                            $remainingUnits += $units;
                        } else {
                            $notCompletedSubjects++;
                            $remainingUnits += $units;
                        }

                        $sortedHistory = $matched
                            ->sortByDesc(static fn (SubjectEnrollment $e): int => (int) ($e->created_at?->getTimestamp() ?? 0))
                            ->sortByDesc('id')
                            ->values();

                        $historyCount = $sortedHistory->count();
                        $historyPayload = [];
                        foreach ($sortedHistory as $index => $attempt) {
                            $attemptEval = $this->evaluateChecklistEnrollment(
                                $attempt,
                                $gradingConfig,
                                $gradeEvaluator,
                                $decimalPlaces,
                            );
                            $historyPayload[] = [
                                'take_number' => $historyCount - $index,
                                'is_primary' => $primaryEnrollment !== null && (int) $attempt->id === (int) $primaryEnrollment->id,
                                'grade' => $attemptEval['grade'],
                                'equivalent_grade' => $attemptEval['equivalent_grade'],
                                'status' => $attemptEval['status'],
                                'status_key' => $attemptEval['status_key'],
                                'is_passed' => $attemptEval['is_passed'],
                                'classification' => (string) ($attempt->classification ?: 'internal'),
                                'remarks' => $attempt->remarks ? mb_trim((string) $attempt->remarks) : null,
                                'school_year' => $attempt->school_year ? mb_trim((string) $attempt->school_year) : null,
                                'semester' => $attempt->semester !== null ? (int) $attempt->semester : null,
                                'school_name' => $attempt->school_name ? mb_trim((string) $attempt->school_name) : null,
                            ];
                        }

                        if (($gradingConfig['retake_strategy'] ?? 'latest') === 'all' && $historyCount > 1) {
                            foreach ($sortedHistory as $attempt) {
                                $entry = [
                                    'subject_id' => (int) $subject->id,
                                    'code' => (string) $subject->code,
                                    'title' => (string) $subject->title,
                                    'units' => $units,
                                    'enrollment' => $attempt,
                                ];
                                $semGwaEntries[] = $entry;
                                $yearGwaEntries[] = $entry;
                                $allGwaEntries[] = $entry;
                            }
                        } else {
                            $entry = [
                                'subject_id' => (int) $subject->id,
                                'code' => (string) $subject->code,
                                'title' => (string) $subject->title,
                                'units' => $units,
                                'enrollment' => $primaryEnrollment,
                            ];
                            $semGwaEntries[] = $entry;
                            $yearGwaEntries[] = $entry;
                            $allGwaEntries[] = $entry;
                        }

                        $subjectRows[] = [
                            'id' => (int) $subject->id,
                            'code' => (string) $subject->code,
                            'title' => (string) $subject->title,
                            'units' => $units,
                            'classification' => (string) ($primaryEnrollment?->classification ?: 'internal'),
                            'status' => $primaryEval['status'],
                            'status_key' => $primaryEval['status_key'],
                            'is_passed' => $primaryEval['is_passed'],
                            'grade' => $primaryEval['grade'],
                            'equivalent_grade' => $primaryEval['equivalent_grade'],
                            'grade_outcome' => $primaryEval['grade_outcome'],
                            'remarks' => $primaryEnrollment?->remarks ? mb_trim((string) $primaryEnrollment->remarks) : null,
                            'school_year' => $primaryEnrollment?->school_year ? mb_trim((string) $primaryEnrollment->school_year) : null,
                            'semester_taken' => $primaryEnrollment?->semester !== null ? (int) $primaryEnrollment->semester : null,
                            'school_name' => $primaryEnrollment?->school_name ? mb_trim((string) $primaryEnrollment->school_name) : null,
                            'external_subject_code' => $primaryEnrollment?->external_subject_code ? mb_trim((string) $primaryEnrollment->external_subject_code) : null,
                            'external_subject_title' => $primaryEnrollment?->external_subject_title ? mb_trim((string) $primaryEnrollment->external_subject_title) : null,
                            'retake_count' => max(0, $historyCount - 1),
                            'history' => $historyPayload,
                        ];
                    }

                    $semGwa = $this->computeChecklistGwa($semGwaEntries, $gradingConfig, $gradeEvaluator, $decimalPlaces);
                    $semestersPayload[] = [
                        'semester' => $semInt,
                        'label' => $this->formatChecklistSemesterLabel($semInt),
                        'gwa' => $semGwa['gwa'],
                        'graded_subjects' => $semGwa['graded_count'],
                        'total_subjects' => count($subjectRows),
                        'graded_units' => $semGwa['graded_units'],
                        'total_units' => $semGwa['total_units'],
                        'subjects' => $subjectRows,
                    ];
                }

                $yearGwa = $this->computeChecklistGwa($yearGwaEntries, $gradingConfig, $gradeEvaluator, $decimalPlaces);
                $years[] = [
                    'year' => $yearInt,
                    'label' => $this->formatChecklistYearLabel($yearInt),
                    'gwa' => $yearGwa['gwa'],
                    'completed_subjects' => $yearCompletedSubjects,
                    'total_subjects' => $yearTotalSubjects,
                    'completed_units' => $yearCompletedUnits,
                    'total_units' => $yearTotalUnits,
                    'semesters' => $semestersPayload,
                ];
            }

            $overallGwa = $this->computeChecklistGwa($allGwaEntries, $gradingConfig, $gradeEvaluator, $decimalPlaces);
            $progressPercentage = $totalUnits > 0
                ? round(($completedUnits / $totalUnits) * 100, 1)
                : 0.0;

            return [
                'grading' => [
                    'direction' => $direction,
                    'decimal_places' => $decimalPlaces,
                    'numeric_min' => $numericMin,
                    'numeric_max' => $numericMax,
                    'scale_label' => $scaleLabel,
                ],
                'summary' => [
                    'overall_gwa' => $overallGwa['gwa'],
                    'total_units' => $totalUnits,
                    'completed_units' => $completedUnits,
                    'in_progress_units' => $inProgressUnits,
                    'failed_units' => $failedUnits,
                    'remaining_units' => $remainingUnits,
                    'progress_percentage' => $progressPercentage,
                    'total_subjects' => $totalSubjects,
                    'completed_subjects' => $completedSubjects,
                    'in_progress_subjects' => $inProgressSubjects,
                    'failed_subjects' => $failedSubjects,
                    'dropped_subjects' => $droppedSubjects,
                    'not_completed_subjects' => $notCompletedSubjects,
                    'graded_subjects' => $overallGwa['graded_count'],
                    'graded_units' => $overallGwa['graded_units'],
                ],
                'years' => $years,
            ];
        } catch (Throwable) {
            return $emptyPayload;
        }
    }

    /**
     * @param  Collection<int, SubjectEnrollment>  $enrollments
     * @param  array<string, mixed>  $gradingConfig
     */
    private function selectChecklistEnrollment(Collection $enrollments, array $gradingConfig): ?SubjectEnrollment
    {
        if ($enrollments->isEmpty()) {
            return null;
        }

        $strategy = (string) ($gradingConfig['retake_strategy'] ?? 'latest');
        $graded = $enrollments->filter(
            static fn (SubjectEnrollment $e): bool => $e->grade !== null || $e->grade_symbol !== null,
        );

        if ($strategy === 'highest' && $graded->isNotEmpty()) {
            $isLowerBetter = ($gradingConfig['direction'] ?? 'higher_is_better') === 'lower_is_better';

            return $isLowerBetter
                ? $graded->sortBy(static fn (SubjectEnrollment $e): float => is_numeric($e->grade) ? (float) $e->grade : INF)->first()
                : $graded->sortByDesc(static fn (SubjectEnrollment $e): float => is_numeric($e->grade) ? (float) $e->grade : -INF)->first();
        }

        if ($strategy === 'first') {
            return $graded->first() ?? $enrollments->first();
        }

        return $enrollments->sortByDesc('id')->firstWhere(
            static fn (SubjectEnrollment $e): bool => $e->grade !== null || $e->grade_symbol !== null,
        ) ?? $enrollments->sortByDesc('id')->first();
    }

    /**
     * @param  array<string, mixed>  $gradingConfig
     * @return array{status: string, status_key: string, is_passed: bool, grade: string|null, equivalent_grade: string|null, grade_outcome: string|null}
     */
    private function evaluateChecklistEnrollment(
        ?SubjectEnrollment $enrollment,
        array $gradingConfig,
        GradeEvaluationService $gradeEvaluator,
        int $decimalPlaces,
    ): array {
        if (! $enrollment instanceof SubjectEnrollment) {
            return [
                'status' => 'Not Completed',
                'status_key' => 'not_completed',
                'is_passed' => false,
                'grade' => null,
                'equivalent_grade' => null,
                'grade_outcome' => null,
            ];
        }

        $hasGrade = $enrollment->grade !== null && $enrollment->grade !== '';
        $hasSymbol = $enrollment->grade_symbol !== null && mb_trim((string) $enrollment->grade_symbol) !== '';

        if (! $hasGrade && ! $hasSymbol) {
            if ((bool) ($enrollment->is_credited ?? false) || in_array($enrollment->grade_outcome, ['pass', 'passed'], true)) {
                return [
                    'status' => 'Passed',
                    'status_key' => 'passed',
                    'is_passed' => true,
                    'grade' => 'Credited',
                    'equivalent_grade' => null,
                    'grade_outcome' => 'pass',
                ];
            }

            return [
                'status' => 'In Progress',
                'status_key' => 'in_progress',
                'is_passed' => false,
                'grade' => null,
                'equivalent_grade' => null,
                'grade_outcome' => null,
            ];
        }

        $rawValue = $hasSymbol ? (string) $enrollment->grade_symbol : $enrollment->grade;
        $evaluation = $gradeEvaluator->evaluate($rawValue, $gradingConfig, [
            'classification' => $enrollment->classification,
        ]);

        $outcome = $enrollment->grade_outcome ?: ($evaluation['outcome'] ?? null);
        $zeroIsDropped = (bool) ($gradingConfig['zero_is_dropped'] ?? false);
        $isDropped = in_array($outcome, ['withdrawn', 'dropped'], true)
            || ($zeroIsDropped && is_numeric($enrollment->grade) && (float) $enrollment->grade === 0.0);

        if ($isDropped) {
            $status = 'Dropped';
            $statusKey = 'dropped';
            $isPassed = false;
        } elseif (in_array($outcome, ['pass', 'passed'], true)) {
            $status = 'Passed';
            $statusKey = 'passed';
            $isPassed = true;
        } elseif ($outcome === 'incomplete') {
            $status = 'Incomplete';
            $statusKey = 'incomplete';
            $isPassed = false;
        } else {
            $status = 'Failed';
            $statusKey = 'failed';
            $isPassed = false;
        }

        $gradeDisplay = $hasSymbol
            ? mb_trim((string) $enrollment->grade_symbol)
            : (is_numeric($enrollment->grade)
                ? number_format((float) $enrollment->grade, $decimalPlaces)
                : mb_trim((string) $enrollment->grade));

        $equivalentGrade = null;
        if (
            ! $hasSymbol
            && is_numeric($enrollment->grade)
            && in_array($enrollment->classification, ['credited', 'non_credited'], true)
            && ($gradingConfig['transferee_scale_enabled'] ?? true)
            && (float) ($gradingConfig['numeric_max'] ?? 100) >= 50.0
            && (float) $enrollment->grade >= (float) ($gradingConfig['transferee_point_scale_min'] ?? 1.0)
            && (float) $enrollment->grade <= (float) ($gradingConfig['transferee_point_scale_max'] ?? 5.0)
            && is_numeric($evaluation['equivalent_percentage'] ?? null)
        ) {
            $equivalentGrade = number_format((float) $evaluation['equivalent_percentage'], 0).'%';
        }

        return [
            'status' => $status,
            'status_key' => $statusKey,
            'is_passed' => $isPassed,
            'grade' => $gradeDisplay,
            'equivalent_grade' => $equivalentGrade,
            'grade_outcome' => is_string($outcome) ? $outcome : null,
        ];
    }

    /**
     * @param  array<int, array{subject_id: int, code: string, title: string, units: int, enrollment: ?SubjectEnrollment}>  $entries
     * @param  array<string, mixed>  $gradingConfig
     * @return array{gwa: string|null, graded_count: int, graded_units: int, total_units: int}
     */
    private function computeChecklistGwa(
        array $entries,
        array $gradingConfig,
        GradeEvaluationService $gradeEvaluator,
        int $decimalPlaces,
    ): array {
        $normalizedEntries = array_map(static function (array $entry): array {
            $enrollment = $entry['enrollment'];

            return [
                'subject_id' => $entry['subject_id'],
                'code' => $entry['code'],
                'title' => $entry['title'],
                'units' => $entry['units'],
                'grade' => $enrollment instanceof SubjectEnrollment ? $enrollment->grade : null,
                'grade_symbol' => $enrollment instanceof SubjectEnrollment ? $enrollment->grade_symbol : null,
                'grade_outcome' => $enrollment instanceof SubjectEnrollment ? $enrollment->grade_outcome : null,
                'grade_quality_points' => $enrollment instanceof SubjectEnrollment ? $enrollment->grade_quality_points : null,
                'classification' => $enrollment instanceof SubjectEnrollment ? ($enrollment->classification ?: 'internal') : 'internal',
                'is_enrolled' => $enrollment instanceof SubjectEnrollment,
            ];
        }, $entries);

        $configWithDecimals = [...$gradingConfig, 'decimal_places' => $decimalPlaces];
        $result = app(GradingSystemService::class)->computeGwa($normalizedEntries, $configWithDecimals, $gradeEvaluator);

        return [
            'gwa' => $result['gwa_formatted'],
            'graded_count' => $result['graded_count'],
            'graded_units' => $result['graded_units'],
            'total_units' => $result['total_units'],
        ];
    }

    private function formatChecklistYearLabel(int $year): string
    {
        return match ($year) {
            1 => '1st Year',
            2 => '2nd Year',
            3 => '3rd Year',
            4 => '4th Year',
            11 => 'Grade 11',
            12 => 'Grade 12',
            default => "{$year}th Year",
        };
    }

    private function formatChecklistSemesterLabel(int $semester): string
    {
        return match ($semester) {
            1 => '1st Semester',
            2 => '2nd Semester',
            3 => 'Summer',
            default => "Semester {$semester}",
        };
    }
}
