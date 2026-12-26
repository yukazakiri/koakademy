<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Services\GeneralSettingsService;
use App\Services\StatementOfAccountService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class StudentTuitionController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        /** @var Student|null $student */
        $student = Student::query()
            ->where(function ($query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhere(function ($emailQuery) use ($user): void {
                        $emailQuery->whereNull('user_id')->where('email', $user->email);
                    });
            })
            ->first();

        // Handle case where no student record exists
        if (! $student) {
            return Inertia::render('student/tuition/index', [
                'tuition' => null,
                'transactions' => [],
                'filters' => [
                    'semester' => app(GeneralSettingsService::class)->getCurrentSemester(),
                    'school_year' => app(GeneralSettingsService::class)->getCurrentSchoolYearString(),
                ],
                'history' => [],
                'error' => 'No enrollment record found. Please contact the registrar.',
            ]);
        }

        $settings = app(GeneralSettingsService::class);

        // Get filter inputs or defaults
        $semester = (int) $request->input('semester', $settings->getCurrentSemester());
        $schoolYear = $request->input('school_year', $settings->getCurrentSchoolYearString());

        // Fetch Tuition Record with Enrollment
        // First try by student_id (preferred), then fallback to enrollment relationship
        /** @var StudentTuition|null $tuition */
        $tuition = StudentTuition::with('enrollment.student')
            ->where('student_id', $student->id)
            ->where('semester', $semester)
            ->where('school_year', $schoolYear)
            ->first();

        // Fallback: If no tuition found by student_id, try via enrollment relationship
        // This handles cases where student_tuition.student_id is null but enrollment_id is set
        if (! $tuition) {
            $enrollment = StudentEnrollment::where('student_id', $student->id)
                ->where('semester', $semester)
                ->where('school_year', $schoolYear)
                ->first();

            if ($enrollment) {
                $tuition = StudentTuition::with('enrollment.student')
                    ->where('enrollment_id', $enrollment->id)
                    ->first();
            }
        }

        // Append formatted attributes if tuition exists
        if ($tuition) {
            $tuition->append([
                'formatted_total_balance',
                'formatted_overall_tuition',
                'formatted_total_tuition',
                'formatted_semester',
                'formatted_total_lectures',
                'formatted_total_laboratory',
                'formatted_total_miscelaneous_fees',
                'formatted_downpayment',
                'formatted_discount',
                'formatted_total_paid',
                'payment_progress',
                'payment_status',
                'status_class',
            ]);
        }

        // Fetch Transactions
        $transactions = collect();

        $resolvedEnrollment = $tuition?->enrollment;
        if (! $resolvedEnrollment) {
            $resolvedEnrollment = StudentEnrollment::where('student_id', $student->id)
                ->forAcademicPeriod($schoolYear, $semester)
                ->first();
        }

        if ($resolvedEnrollment) {
            if (! $resolvedEnrollment->relationLoaded('student')) {
                $resolvedEnrollment->setRelation('student', $student);
            }

            $enrollmentTransactions = $resolvedEnrollment->enrollmentTransactions()
                ->with('transaction')
                ->get();

            $allocatedTransactions = $student->Transaction()
                ->whereHas('paymentAllocations', static function ($alloc) use ($resolvedEnrollment, $tuition): void {
                    $alloc->where('student_enrollment_id', $resolvedEnrollment->id)
                        ->when($tuition !== null, static fn ($q) => $q->orWhere('student_tuition_id', $tuition->id));
                })
                ->orderBy('transactions.created_at', 'desc')
                ->get();

            $seenTxIds = $enrollmentTransactions->pluck('transaction_id')->filter()->all();
            $extraAllocated = $allocatedTransactions->reject(static fn ($tx): bool => in_array($tx->id, $seenTxIds, true));
            $transactions = $enrollmentTransactions->concat($extraAllocated)->values();
        } else {
            // Last resort: explicit academic period attribution (never overlapping date windows)
            $schoolYearForScope = str_replace(' ', '', $schoolYear);
            $transactions = $student->Transaction()
                ->forAcademicPeriod($schoolYearForScope, $semester)
                ->orderBy('transactions.created_at', 'desc')
                ->get();
        }

        // Normalize both StudentTransaction and Transaction rows to parent Transaction identity and sort descending.
        $mappedTransactions = $transactions
            ->map(function ($t): array {
                $transaction = $t->relationLoaded('transaction') && $t->transaction ? $t->transaction : $t;
                $displayDate = $transaction->transaction_date ?? $transaction->created_at ?? $t->created_at;

                return [
                    'id' => $transaction->id,
                    'sort_timestamp' => $displayDate?->getTimestamp() ?? 0,
                    'date' => $displayDate?->format('M d, Y'),
                    'description' => $transaction->description ?? 'Tuition Payment',
                    'amount' => $transaction->total_amount,
                    'status' => $t->status ?? $transaction->status,
                    'invoice' => $transaction->invoicenumber,
                    'method' => $transaction->payment_method,
                ];
            })
            ->sortByDesc(static fn (array $row): array => [$row['sort_timestamp'], $row['id']])
            ->unique('id')
            ->map(static fn (array $row): array => \Illuminate\Support\Arr::except($row, ['sort_timestamp']))
            ->values();

        // Get History for Dropdown
        // Use both Tuition and Enrollment history to be comprehensive
        $tuitionHistory = StudentTuition::where('student_id', $student->id)
            ->select('school_year', 'semester')
            ->distinct();

        $history = StudentEnrollment::where('student_id', $student->id)
            ->select('school_year', 'semester')
            ->distinct()
            ->union($tuitionHistory)
            ->orderBy('school_year', 'desc')
            ->orderBy('semester', 'desc')
            ->get()
            ->map(fn ($h): array => [
                'school_year' => $h->school_year,
                'semester' => $h->semester,
                'label' => $h->school_year.' - '.match ((int) $h->semester) {
                    1 => '1st Sem',
                    2 => '2nd Sem',
                    3 => 'Summer',
                    default => "Sem {$h->semester}",
                },
            ]);

        $termEnrollment = $tuition?->enrollment
            ?? StudentEnrollment::query()
                ->where('student_id', $student->id)
                ->where('semester', $semester)
                ->where('school_year', $schoolYear)
                ->latest('id')
                ->first();

        $assessmentDownloadUrl = $termEnrollment instanceof StudentEnrollment
            && $termEnrollment->resources()->where('type', 'assessment')->exists()
            ? route('student.enrollments.assessment.download', ['enrollment' => $termEnrollment->id])
            : null;

        return Inertia::render('student/tuition/index', [
            'tuition' => $tuition,
            'transactions' => $mappedTransactions,
            'filters' => [
                'semester' => $semester,
                'school_year' => $schoolYear,
            ],
            'history' => $history,
            'assessment_download_url' => $assessmentDownloadUrl,
        ]);
    }

    /**
     * Display the Statement of Account (SOA) for printing
     */
    public function soa(Request $request): Response
    {
        $user = $request->user();
        /** @var Student|null $student */
        $student = Student::with(['course'])
            ->where(function ($query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhere(function ($emailQuery) use ($user): void {
                        $emailQuery->whereNull('user_id')->where('email', $user->email);
                    });
            })
            ->first();

        // Handle case where no student record exists
        if (! $student) {
            return Inertia::render('student/tuition/soa', [
                'student' => null,
                'tuition' => null,
                'transactions' => [],
                'filters' => [
                    'semester' => app(GeneralSettingsService::class)->getCurrentSemester(),
                    'school_year' => app(GeneralSettingsService::class)->getCurrentSchoolYearString(),
                ],
                'school' => [],
                'generated_at' => now()->format('F d, Y h:i A'),
                'error' => 'No enrollment record found. Please contact the registrar.',
            ]);
        }

        $settings = app(GeneralSettingsService::class);
        $semester = (int) $request->input('semester', $settings->getCurrentSemester());
        $schoolYear = $request->input('school_year', $settings->getCurrentSchoolYearString());
        $viewData = app(StatementOfAccountService::class)->build($student, (string) $schoolYear, $semester);

        return Inertia::render('student/tuition/soa', $viewData + ['official' => false]);
    }
}
