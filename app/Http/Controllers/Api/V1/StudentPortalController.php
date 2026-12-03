<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\StudentType;
use App\Enums\SubjectEnrolledEnum;
use App\Http\Controllers\Controller;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassEnrollment;
use App\Models\ClassPost;
use App\Models\School;
use App\Models\StrandSubject;
use App\Models\Student;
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
use App\Services\StudentHoldService;
use App\Settings\SiteSettings;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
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
    ): JsonResponse|Response {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);

        $student = Student::withoutSchoolScope()
            ->with([
                'Course' => static fn ($query) => $query->withoutSchoolScope(),
                'shsStrand',
            ])
            ->where(function ($query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhere(function ($unclaimed) use ($user): void {
                        $unclaimed->whereNull('user_id')
                            ->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $user->email))]);
                    });
            })
            ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$user->id])
            ->first();

        if (! $student instanceof Student) {
            return response()->json([
                'error' => true,
                'message' => 'Student record not found for this account.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $settings = $generalSettings->getGlobalSettingsModel();
        $semester = (int) ($settings?->semester ?? $generalSettings->getCurrentSemester());
        $schoolYear = $generalSettings->getCurrentSchoolYearString();

        $enrollments = $student->getCurrentClasses();
        if ($enrollments->isNotEmpty()) {
            $enrollments->loadMissing(['class.schedules.room']);
        } else {
            $allEnrollments = ClassEnrollment::withoutSchoolScope()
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
                ->values();

            if ($allEnrollments->isNotEmpty()) {
                $latestClass = $allEnrollments->first()->class;
                $targetSy = (string) ($latestClass?->school_year ?? $schoolYear);
                $targetSem = (int) ($latestClass?->semester ?? $semester);
                $schoolYear = $targetSy;
                $semester = $targetSem;

                $enrollments = $allEnrollments
                    ->filter(
                        static fn (ClassEnrollment $enrollment): bool => (string) $enrollment->class?->school_year === $targetSy
                            && (int) $enrollment->class?->semester === $targetSem
                    )
                    ->values();
            }
        }

        $publishedGrades = $this->resolvePublishedGrades($gradeReleases, $student);
        $courses = [];
        $enrolledClassIds = [];

        foreach ($enrollments as $enrollment) {
            $class = $enrollment->class;
            if ($class === null) {
                continue;
            }

            $enrolledClassIds[] = (int) $class->id;
            $subject = $class->subject ?? $class->subjectByCode ?? $class->subjectByCodeFallback ?? $class->shsSubject;
            $published = $this->resolvePublishedClass($gradeReleases, $enrollment, $publishedGrades, $student);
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

            $courses[] = [
                'id' => (int) $class->id,
                'code' => (string) ($class->subject_code ?? $subject?->code ?? 'COURSE'),
                'title' => (string) ($subject?->title ?? $class->subject_code ?? 'Untitled Subject'),
                'units' => (int) ($subject?->units ?? 3),
                'section' => (string) ($class->section ?? 'TBA'),
                'instructor' => (string) ($class->faculty?->full_name ?? 'TBA'),
                'sessions' => $sessions,
                'midterm_rating' => $this->formatGrade($enrollment->midterm_grade),
                'final_rating' => $this->formatGrade($published['finals_grade'] ?? $published['grade_symbol'] ?? null),
                'final_grade' => $this->formatGrade($published['total_average'] ?? $published['grade_symbol'] ?? null),
                'attendance_percent' => $this->computeAttendancePercent($student, (int) $class->id),
            ];
        }

        $currencyCode = $this->resolveCurrencyCode($generalSettings);
        $finance = $this->buildFinancePayload($student, $currencyCode);
        $announcements = $this->buildAnnouncements($student, $enrolledClassIds);
        $holdNote = $this->resolveHoldNote($student);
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
        $firstSection = isset($courses[0]['section']) && mb_trim((string) $courses[0]['section']) !== ''
            ? (string) $courses[0]['section']
            : 'Block A';
        $termShort = match ($semester) {
            1 => 'First Semester',
            2 => 'Second Semester',
            default => 'Summer Term',
        };

        [$termWeek, $termWeeks] = $this->resolveTermProgress(
            $settings?->school_starting_date,
            $settings?->school_ending_date,
        );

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
                'program' => $programName,
                'year_level' => $yearLevel,
                'section' => $firstSection,
            ],
            'term' => "{$termShort} · A.Y. {$schoolYear}",
            'term_short' => $termShort,
            'term_week' => $termWeek,
            'term_weeks' => $termWeeks,
            'month_label' => now()->format('F'),
            'day_dates' => $dayDates,
            'hold_note' => $holdNote,
            'school_year' => $schoolYear,
            'semester' => $semester,
            'courses' => $courses,
            'checklist' => $checklist,
            'finance' => $finance,
            'announcements' => $announcements,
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
     * @return array<string, mixed>
     */
    private function buildFinancePayload(Student $student, string $currencyCode): array
    {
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

        $billing = app(EnrollmentBillingService::class);
        $currency = mb_strtoupper($currencyCode) === 'USD' ? '$' : '₱';
        $tuitionTotal = $tuition instanceof StudentTuition
            ? (float) ($tuition->overall_tuition > 0 ? $tuition->overall_tuition : $tuition->total_tuition)
            : 0.0;
        $tuitionPaid = $tuition instanceof StudentTuition
            ? max(0.0, $billing->totalPaid($tuition))
            : 0.0;
        $tuitionBalance = $tuition instanceof StudentTuition
            ? max(0.0, $billing->balanceDue($tuition, $tuitionPaid))
            : 0.0;

        $fees = $tuition instanceof StudentTuition
            ? $this->buildTuitionFees($tuition, $currency)
            : [];

        $dueLabel = $tuition instanceof StudentTuition
            ? $this->resolveTuitionDueLabel($tuition, $tuitionPaid, $tuitionBalance)
            : 'Up to date';

        $transactions = $student->transactions()
            ->with('transaction')
            ->latest('id')
            ->limit(15)
            ->get();

        $payments = $transactions
            ->map(fn (StudentTransaction $row): ?array => $this->mapStudentTransactionRow($row, $currency))
            ->filter()
            ->values()
            ->all();

        $terms = $this->buildBillingTermsPayload($student, $tuition, $currency, $payments);

        return [
            'currency' => $currency,
            'tuition_total' => $tuitionTotal,
            'tuition_paid' => $tuitionPaid,
            'tuition_balance' => $this->formatMoney($currency, $tuitionBalance),
            'tuition_due' => $dueLabel,
            'fees' => $fees,
            'payments' => $payments,
            'terms' => $terms,
        ];
    }

    /**
     * @return list<array{label: string, amount: string}>
     */
    private function buildTuitionFees(StudentTuition $tuition, string $currency): array
    {
        $fees = [];
        if ((float) ($tuition->total_lectures ?? 0) > 0) {
            $fees[] = [
                'label' => 'Tuition / Lecture fees',
                'amount' => $this->formatMoney($currency, (float) $tuition->total_lectures),
            ];
        }
        if ((float) ($tuition->total_laboratory ?? 0) > 0) {
            $fees[] = [
                'label' => 'Laboratory fees',
                'amount' => $this->formatMoney($currency, (float) $tuition->total_laboratory),
            ];
        }
        if ((float) ($tuition->total_miscelaneous_fees ?? 0) > 0) {
            $fees[] = [
                'label' => 'Miscellaneous fees',
                'amount' => $this->formatMoney($currency, (float) $tuition->total_miscelaneous_fees),
            ];
        }
        if ((float) ($tuition->discount ?? 0) > 0) {
            $fees[] = [
                'label' => 'Scholarship / Discount',
                'amount' => '-'.$this->formatMoney($currency, (float) $tuition->discount),
            ];
        }

        return $fees;
    }

    /**
     * @return array{date: string, method: string, reference: string, amount: string}|null
     */
    private function mapStudentTransactionRow(StudentTransaction $row, string $currency): ?array
    {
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

        return [
            'date' => $this->formatDateValue($dateValue, 'Recent'),
            'method' => $method !== '' ? $method : 'Cashier',
            'reference' => $reference,
            'amount' => $this->formatMoney($currency, $amount),
        ];
    }

    /**
     * @param  list<array{date: string, method: string, reference: string, amount: string}>  $fallbackCurrentPayments
     * @return list<array<string, mixed>>
     */
    private function buildBillingTermsPayload(
        Student $student,
        ?StudentTuition $currentTuition,
        string $currency,
        array $fallbackCurrentPayments,
    ): array {
        try {
            $allTuitions = StudentTuition::query()
                ->where('student_id', $student->id)
                ->with(['enrollment'])
                ->orderByDesc('school_year')
                ->orderByDesc('semester')
                ->orderByDesc('id')
                ->get();

            if ($allTuitions->isEmpty()) {
                return [];
            }

            $hasInstallmentsTable = Schema::hasTable('student_tuition_installments');
            $terms = [];

            $billing = app(EnrollmentBillingService::class);
            foreach ($allTuitions as $index => $row) {
                $total = (float) ($row->overall_tuition > 0 ? $row->overall_tuition : $row->total_tuition);
                $paid = max(0.0, $billing->totalPaid($row));
                $balance = max(0.0, $billing->balanceDue($row, $paid));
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
                        $rows = $row->installments()
                            ->orderBy('sequence')
                            ->get(['term', 'sequence', 'amount']);
                        $remainingPaid = max(0.0, $paid - (float) ($row->downpayment ?? 0.0));
                        foreach ($rows as $inst) {
                            $instAmount = (float) ($inst->amount ?? 0.0);
                            $isPaid = $balance <= 0.0 || ($remainingPaid + 0.009 >= $instAmount && $instAmount > 0.0);
                            $remainingPaid = max(0.0, $remainingPaid - $instAmount);
                            $rawTerm = mb_trim((string) ($inst->term ?? ''));
                            $installments[] = [
                                'label' => $rawTerm !== '' ? ucfirst(str_replace('_', ' ', $rawTerm)) : 'Installment '.(int) $inst->sequence,
                                'amount' => $this->formatMoney($currency, $instAmount),
                                'amount_value' => $instAmount,
                                'paid' => $isPaid,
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
                            ->with('transaction')
                            ->get()
                            ->map(fn (StudentTransaction $txRow): ?array => $this->mapStudentTransactionRow($txRow, $currency))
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
                    'school_year' => $sy,
                    'semester' => $semInt,
                    'term_label' => $termLabel,
                    'term_full' => $termFull,
                    'is_current' => $isCurrent,
                    'status' => $statusLabel,
                    'tuition_total' => $total,
                    'tuition_paid' => $paid,
                    'tuition_balance_amount' => $balance,
                    'tuition_balance' => $this->formatMoney($currency, $balance),
                    'tuition_due' => $this->resolveTuitionDueLabel($row, $paid, $balance),
                    'downpayment' => (float) ($row->downpayment ?? 0.0),
                    'discount' => (float) ($row->discount ?? 0.0),
                    'fees' => $this->buildTuitionFees($row, $currency),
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
                $installments = $tuition->installments()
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

    private function computeAttendancePercent(Student $student, int $classId): int
    {
        if (! class_exists(ClassAttendanceRecord::class)) {
            return 100;
        }

        try {
            if (! Schema::hasTable('class_attendance_records')) {
                return 100;
            }

            $records = ClassAttendanceRecord::query()
                ->where('student_id', $student->id)
                ->where(static function ($query) use ($classId): void {
                    $query->where('class_id', $classId)
                        ->orWhereHas('session', static fn ($sessionQuery) => $sessionQuery->where('class_id', $classId));
                })
                ->get(['status']);

            if ($records->isEmpty()) {
                return 100;
            }

            $present = $records->filter(static function (ClassAttendanceRecord $record): bool {
                $rawStatus = $record->status instanceof BackedEnum
                    ? (string) $record->status->value
                    : (string) ($record->status ?? '');

                return in_array(mb_strtolower($rawStatus), ['present', 'late', 'excused'], true);
            })->count();

            return (int) round(($present / $records->count()) * 100);
        } catch (Throwable) {
            return 100;
        }
    }

    private function resolveHoldNote(Student $student): ?string
    {
        try {
            if (! Schema::hasTable('student_holds')) {
                return null;
            }

            $activeHolds = app(StudentHoldService::class)->activeHoldsForStudent((int) $student->id);
            if ($activeHolds->isEmpty()) {
                return null;
            }

            return $activeHolds
                ->map(static function ($hold): string {
                    $office = $hold->office instanceof BackedEnum
                        ? (string) $hold->office->value
                        : (string) ($hold->office ?? 'Campus');
                    $title = (string) ($hold->title ?: ucfirst(str_replace('_', ' ', $office)).' Hold');
                    $reason = mb_trim((string) ($hold->reason ?? ''));

                    return mb_trim($title.($reason !== '' ? ': '.$reason : ''));
                })
                ->implode(' · ');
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

    private function formatGrade(mixed $value): string
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        if ($value === null || $value === '') {
            return '—';
        }

        if (is_numeric($value)) {
            return number_format((float) $value, 2);
        }

        return (string) $value;
    }

    private function formatMoney(string $currency, float $amount): string
    {
        return $currency.number_format($amount, 2);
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
            ? number_format($numericMin, min($decimalPlaces, 2)).'–'.number_format($numericMax, min($decimalPlaces, 2))
            : (int) $numericMin.'–'.(int) $numericMax;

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
        $formula = (string) ($gradingConfig['gwa_formula'] ?? 'weighted_units');
        $includeFailed = (bool) ($gradingConfig['include_failed_in_gwa'] ?? true);
        $includeCredited = (bool) ($gradingConfig['include_credited_in_gwa'] ?? true);
        $zeroIsDropped = (bool) ($gradingConfig['zero_is_dropped'] ?? false);
        $excludeZeroUnits = (bool) ($gradingConfig['exclude_zero_unit_subjects'] ?? true);
        $metric = (string) ($gradingConfig['gwa_calculation_metric'] ?? (($gradingConfig['input_type'] ?? 'numeric') === 'symbol' ? 'quality_points' : 'numeric_grade'));
        $excludedIds = array_map('intval', (array) ($gradingConfig['excluded_subject_ids'] ?? []));
        $excludedKeywords = array_values(array_filter(array_map(
            static fn (mixed $kw): string => mb_strtolower(mb_trim((string) $kw)),
            (array) ($gradingConfig['excluded_keywords'] ?? []),
        )));

        $weightedSum = 0.0;
        $divisor = 0.0;
        $gradedCount = 0;
        $gradedUnits = 0;
        $totalUnits = 0;

        foreach ($entries as $entry) {
            $subjectId = $entry['subject_id'];
            if (in_array($subjectId, $excludedIds, true)) {
                continue;
            }
            $haystack = mb_strtolower($entry['code'].' '.$entry['title']);
            $matchesKeyword = false;
            foreach ($excludedKeywords as $kw) {
                if ($kw !== '' && str_contains($haystack, $kw)) {
                    $matchesKeyword = true;
                    break;
                }
            }
            if ($matchesKeyword) {
                continue;
            }

            $units = $entry['units'];
            if ($excludeZeroUnits && $units <= 0) {
                continue;
            }
            $totalUnits += $units;

            $enrollment = $entry['enrollment'];
            if (! $enrollment instanceof SubjectEnrollment) {
                continue;
            }
            if (! $includeCredited && $enrollment->classification === SubjectEnrolledEnum::CREDITED->value) {
                continue;
            }

            $hasGrade = $enrollment->grade !== null && $enrollment->grade !== '';
            $hasSymbol = $enrollment->grade_symbol !== null && mb_trim((string) $enrollment->grade_symbol) !== '';
            if (! $hasGrade && ! $hasSymbol) {
                continue;
            }

            $rawValue = $hasSymbol ? (string) $enrollment->grade_symbol : $enrollment->grade;
            $eval = $gradeEvaluator->evaluate($rawValue, $gradingConfig, [
                'classification' => $enrollment->classification,
            ]);
            $outcome = $enrollment->grade_outcome ?: ($eval['outcome'] ?? null);

            if (in_array($outcome, ['withdrawn', 'dropped', 'non_credit'], true)) {
                continue;
            }
            if ($zeroIsDropped && is_numeric($enrollment->grade) && (float) $enrollment->grade === 0.0) {
                continue;
            }
            if ($outcome === 'incomplete' && ($gradingConfig['treat_incomplete_as'] ?? 'exclude') !== 'fail') {
                continue;
            }
            if (in_array($outcome, ['fail', 'failed'], true) && ! $includeFailed) {
                continue;
            }

            $score = null;
            if ($metric === 'quality_points') {
                $score = is_numeric($enrollment->grade_quality_points)
                    ? (float) $enrollment->grade_quality_points
                    : (is_numeric($eval['quality_points'] ?? null) ? (float) $eval['quality_points'] : null);
            } else {
                $score = is_numeric($eval['equivalent_percentage'] ?? null)
                    ? (float) $eval['equivalent_percentage']
                    : (is_numeric($enrollment->grade) ? (float) $enrollment->grade : null);
            }

            if ($score === null) {
                continue;
            }

            $weight = $formula === 'weighted_units' ? (float) max(1, $units) : 1.0;
            $weightedSum += $score * $weight;
            $divisor += $weight;
            $gradedCount++;
            $gradedUnits += $units;
        }

        return [
            'gwa' => $divisor > 0.0 ? number_format(round($weightedSum / $divisor, $decimalPlaces), $decimalPlaces) : null,
            'graded_count' => $gradedCount,
            'graded_units' => $gradedUnits,
            'total_units' => $totalUnits,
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
