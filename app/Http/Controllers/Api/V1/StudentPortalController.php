<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ClassPost;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\User;
use App\Services\GeneralSettingsService;
use App\Services\GradeReleaseService;
use App\Settings\SiteSettings;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Modules\Announcement\Services\AnnouncementDataService;
use Throwable;

final class StudentPortalController extends Controller
{
    public function __invoke(
        Request $request,
        GeneralSettingsService $generalSettings,
        GradeReleaseService $gradeReleases,
        SiteSettings $siteSettings,
    ): JsonResponse {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User && $user->isStudentRole(), 403);

        $student = Student::query()
            ->with(['Course', 'shsStrand'])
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
        if ($enrollments->isEmpty()) {
            $enrollments = $student->classEnrollments()
                ->with([
                    'class.subject',
                    'class.subjectByCode',
                    'class.subjectByCodeFallback',
                    'class.shsSubject',
                    'class.faculty',
                    'class.schedules.room',
                    'class.room',
                ])
                ->get();
        }

        $publishedGrades = $gradeReleases->releases($student);
        $courses = [];
        $enrolledClassIds = [];

        foreach ($enrollments as $enrollment) {
            $class = $enrollment->class;
            if ($class === null) {
                continue;
            }

            $enrolledClassIds[] = $class->id;
            $subject = $class->subject ?? $class->subjectByCode ?? $class->subjectByCodeFallback ?? $class->shsSubject;
            $published = $gradeReleases->publishedClass($enrollment, $publishedGrades, $student);
            $schedules = $class->relationLoaded('schedules') ? $class->schedules : $class->schedules()->with('room')->get();

            $sessions = $schedules->map(function ($schedule) use ($class): array {
                $dayShort = ucfirst(mb_strtolower(mb_substr((string) $schedule->day_of_week, 0, 3)));
                $startTime = $schedule->start_time instanceof DateTimeInterface
                    ? $schedule->start_time->format('g:i A')
                    : ($schedule->start_time ? date('g:i A', strtotime((string) $schedule->start_time)) : '8:00 AM');
                $endTime = $schedule->end_time instanceof DateTimeInterface
                    ? $schedule->end_time->format('g:i A')
                    : ($schedule->end_time ? date('g:i A', strtotime((string) $schedule->end_time)) : '9:00 AM');
                $roomName = $schedule->room?->name ?? $class->room?->name ?? 'TBA';

                return [
                    'day' => $dayShort,
                    'start' => $startTime,
                    'end' => $endTime,
                    'room' => $roomName,
                ];
            })->values()->all();

            $courses[] = [
                'id' => $class->id,
                'code' => (string) ($class->subject_code ?? $subject?->code ?? 'COURSE'),
                'title' => (string) ($subject?->title ?? $class->subject_code ?? 'Untitled Subject'),
                'units' => (int) ($subject?->units ?? 3),
                'section' => (string) ($class->section ?? 'TBA'),
                'instructor' => (string) ($class->faculty?->full_name ?? 'TBA'),
                'sessions' => $sessions,
                'midterm_rating' => $this->formatGrade($enrollment->midterm_grade),
                'final_rating' => $this->formatGrade($published['finals_grade'] ?? $enrollment->finals_grade),
                'final_grade' => $this->formatGrade($published['total_average'] ?? $enrollment->total_average),
                'attendance_percent' => 100,
            ];
        }

        $latestEnrollment = StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->latest('id')
            ->first();

        $finance = $this->buildFinancePayload($student, $siteSettings->getCurrency());
        $announcements = $this->buildAnnouncements($enrolledClassIds);

        $programName = (string) ($student->Course?->title ?? $student->Course?->code ?? $student->shsStrand?->name ?? 'College Program');
        $yearLevel = (string) ($student->formatted_academic_year ?: 'Year '.$student->academic_year);
        $section = (string) ($latestEnrollment?->section ?? ($courses[0]['section'] ?? 'Block A'));
        $termShort = $semester === 1 ? 'First Semester' : 'Second Semester';

        return response()->json([
            'data' => [
                'student' => [
                    'id' => $student->id,
                    'student_id' => (string) $student->student_id,
                    'full_name' => $student->full_name,
                    'email' => (string) ($student->email ?: $user->email),
                    'program' => $programName,
                    'year_level' => $yearLevel,
                    'section' => $section,
                ],
                'term' => "{$termShort} · A.Y. {$schoolYear}",
                'term_short' => $termShort,
                'school_year' => $schoolYear,
                'semester' => $semester,
                'courses' => $courses,
                'finance' => $finance,
                'announcements' => $announcements,
                'synced_at' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildFinancePayload(Student $student, string $currencyCode): array
    {
        $tuition = $student->getCurrentTuitionModel();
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

        $dueLabel = 'Up to date';
        if ($tuition instanceof StudentTuition) {
            $nextInstallment = $tuition->installments()
                ->where('status', '!=', 'paid')
                ->orderBy('sequence')
                ->first();

            if ($nextInstallment !== null && $nextInstallment->due_date !== null) {
                $dueLabel = 'Due '.$nextInstallment->due_date->format('M j');
            } elseif ($tuitionBalance > 0) {
                $dueLabel = ucfirst(str_replace('_', ' ', (string) ($tuition->status ?? 'Pending')));
            }
        }

        $transactions = $student->transactions()
            ->with('transaction')
            ->latest('id')
            ->limit(15)
            ->get();

        $payments = $transactions->map(function (StudentTransaction $row) use ($currency): ?array {
            $tx = $row->transaction;
            if ($tx === null) {
                return null;
            }

            $amount = (float) ($row->amount ?? $tx->total_amount ?? 0);

            return [
                'date' => ($tx->transaction_date ?? $tx->created_at)?->format('M j, Y') ?? 'Recent',
                'method' => (string) ($tx->payment_method ?: 'Cashier'),
                'reference' => (string) ($tx->invoicenumber ?: $tx->transaction_number ?: 'TX-'.$tx->id),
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

    /**
     * @param  array<int, int>  $classIds
     * @return array<int, array<string, string>>
     */
    private function buildAnnouncements(array $classIds): array
    {
        $items = [];

        try {
            $dashboardItems = app(AnnouncementDataService::class)->getDashboardItems();
            if ($dashboardItems instanceof Collection || is_array($dashboardItems)) {
                foreach ($dashboardItems as $entry) {
                    $title = (string) ($entry['title'] ?? $entry->title ?? '');
                    if ($title === '') {
                        continue;
                    }
                    $items[] = [
                        'source' => (string) ($entry['category'] ?? $entry->category ?? 'Campus'),
                        'title' => $title,
                        'body' => mb_trim(strip_tags((string) ($entry['content'] ?? $entry['body'] ?? $entry->content ?? $entry->body ?? ''))),
                        'date' => (string) ($entry['published_at'] ?? $entry['date'] ?? 'Recent'),
                    ];
                }
            }
        } catch (Throwable) {
            // Announcements module may be disabled cleanly; skip without failing portal sync.
        }

        if ($classIds !== []) {
            $posts = ClassPost::query()
                ->whereIn('class_id', $classIds)
                ->with('class:id,subject_code')
                ->latest('created_at')
                ->limit(6)
                ->get();

            foreach ($posts as $post) {
                $items[] = [
                    'source' => (string) ($post->class?->subject_code ?? 'Class'),
                    'title' => (string) ($post->title ?? 'Class announcement'),
                    'body' => mb_trim(strip_tags((string) ($post->content ?? ''))),
                    'date' => $post->created_at?->format('M j') ?? 'Recent',
                ];
            }
        }

        return array_slice($items, 0, 10);
    }

    private function formatGrade(mixed $value): string
    {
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
