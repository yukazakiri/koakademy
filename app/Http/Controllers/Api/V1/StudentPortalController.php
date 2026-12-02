<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassEnrollment;
use App\Models\ClassPost;
use App\Models\Student;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GeneralSettingsService;
use App\Services\GradeReleaseService;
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
                'final_rating' => $this->formatGrade($published['finals_grade'] ?? $enrollment->finals_grade),
                'final_grade' => $this->formatGrade($published['total_average'] ?? $enrollment->total_average),
                'attendance_percent' => $this->computeAttendancePercent($student, (int) $class->id),
            ];
        }

        $currencyCode = $this->resolveCurrencyCode($generalSettings);
        $finance = $this->buildFinancePayload($student, $currencyCode);
        $announcements = $this->buildAnnouncements($enrolledClassIds);
        $holdNote = $this->resolveHoldNote($student);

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

        $currency = mb_strtoupper($currencyCode) === 'USD' ? '$' : '₱';
        $tuitionTotal = $tuition instanceof StudentTuition
            ? (float) ($tuition->overall_tuition > 0 ? $tuition->overall_tuition : $tuition->total_tuition)
            : 0.0;
        $tuitionBalance = $tuition instanceof StudentTuition ? (float) ($tuition->total_balance ?? 0.0) : 0.0;
        $tuitionPaid = $tuition instanceof StudentTuition
            ? max(0.0, (float) ($tuition->paid ?? ($tuitionTotal - $tuitionBalance)))
            : 0.0;

        $fees = [];
        if ($tuition instanceof StudentTuition) {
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
        }

        $dueLabel = $tuition instanceof StudentTuition
            ? $this->resolveTuitionDueLabel($tuition, $tuitionPaid, $tuitionBalance)
            : 'Up to date';

        $transactions = $student->transactions()
            ->with('transaction')
            ->latest('id')
            ->limit(15)
            ->get();

        $payments = $transactions->map(function (StudentTransaction $row) use ($currency): ?array {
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
        })->filter()->values()->all();

        return [
            'currency' => $currency,
            'tuition_total' => $tuitionTotal,
            'tuition_paid' => $tuitionPaid,
            'tuition_balance' => $this->formatMoney($currency, $tuitionBalance),
            'tuition_due' => $dueLabel,
            'fees' => $fees,
            'payments' => $payments,
        ];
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
    private function buildAnnouncements(array $classIds): array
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
                    $posts = ClassPost::query()
                        ->whereIn('class_id', $classIds)
                        ->with(['class' => static fn ($query) => $query->withoutSchoolScope()->select('id', 'subject_code')])
                        ->latest('created_at')
                        ->limit(6)
                        ->get();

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
}
