<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Analytics;

use App\Finance\FinancePaymentChargeCatalog;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Mcp\Resources\Apps\FinanceAnalyticsApp;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\Transaction;
use App\Services\EnrollmentBillingService;
use App\Services\GeneralSettingsService;
use App\Services\TransactionOriginResolver;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Run school-scoped finance reports (daily_collection, collection_range, outstanding_balances, scholarship_summary, revenue_breakdown, fully_paid, cashier_performance, transaction_provenance). Restricted to authorized finance administrators.')]
#[IsReadOnly]
#[RendersApp(resource: FinanceAnalyticsApp::class)]
final class GetFinanceAnalyticsReportTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?GeneralSettingsService $settings = null,
        private ?EnrollmentBillingService $billing = null,
        private ?TransactionOriginResolver $originResolver = null,
    ) {
        $this->settings ??= app(GeneralSettingsService::class);
        $this->billing ??= app(EnrollmentBillingService::class);
        $this->originResolver ??= app(TransactionOriginResolver::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['View:Cashier', 'view_tuition_fees', 'view_payments']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        $this->requireAnyPermission(
            $user,
            ['View:Cashier', 'view_tuition_fees', 'view_payments'],
            'You are not permitted to access finance analytics reports.'
        );
        $school = $this->school();

        $validated = $request->validate([
            'report' => ['required', 'string', 'in:daily_collection,collection_range,outstanding_balances,scholarship_summary,revenue_breakdown,fully_paid,cashier_performance,transaction_provenance'],
            'date' => ['nullable', 'date'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'school_year' => ['nullable', 'string', 'regex:/^\d{4}\s?-\s?\d{4}$/'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'payment_method' => ['nullable', 'string', 'max:64'],
            'min_balance' => ['nullable', 'numeric', 'min:0'],
            'range' => ['nullable', 'string', 'in:today,7d,30d,term,all'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $report = (string) $validated['report'];
        $schoolYear = GeneralSettingsService::normalizeSchoolYear(
            (string) ($validated['school_year'] ?? $this->settings->getCurrentSchoolYearString()),
        );
        $semester = (int) ($validated['semester'] ?? $this->settings->getCurrentSemester());
        $limit = (int) ($validated['limit'] ?? 50);

        $data = match ($report) {
            'daily_collection' => $this->dailyCollection($school->id, $validated['date'] ?? null, $limit),
            'collection_range' => $this->collectionRange(
                $school->id,
                $validated['start_date'] ?? now()->subDays(29)->toDateString(),
                $validated['end_date'] ?? now()->toDateString(),
                $validated['payment_method'] ?? null,
                $limit,
            ),
            'outstanding_balances' => $this->outstandingBalances($school->id, $schoolYear, $semester, (float) ($validated['min_balance'] ?? 0), $limit),
            'scholarship_summary' => $this->scholarshipSummary($school->id, $schoolYear, $semester, $limit),
            'revenue_breakdown' => $this->revenueBreakdown($school->id, $schoolYear, $semester),
            'fully_paid' => $this->fullyPaid($school->id, $schoolYear, $semester, $limit),
            'cashier_performance' => $this->cashierPerformance(
                $school->id,
                $validated['start_date'] ?? now()->subDays(29)->toDateString(),
                $validated['end_date'] ?? now()->toDateString(),
            ),
            'transaction_provenance' => $this->transactionProvenance($school->id, (string) ($validated['range'] ?? '30d'), $schoolYear, $semester),
        };

        return Response::structured([
            'report' => $report,
            'school' => [
                'id' => $school->id,
                'name' => $school->name,
                'code' => $school->code,
            ],
            ...$data,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'report' => $schema->string()
                ->enum(['daily_collection', 'collection_range', 'outstanding_balances', 'scholarship_summary', 'revenue_breakdown', 'fully_paid', 'cashier_performance', 'transaction_provenance'])
                ->required()
                ->description('Which finance report to generate.'),
            'date' => $schema->string()->description('Target date (YYYY-MM-DD) for daily_collection. Defaults to today.'),
            'start_date' => $schema->string()->description('Start date (YYYY-MM-DD) for collection_range / cashier_performance.'),
            'end_date' => $schema->string()->description('End date (YYYY-MM-DD) for collection_range / cashier_performance.'),
            'school_year' => $schema->string()->description('School year (YYYY - YYYY). Defaults to current period.'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Semester (1, 2, or 3). Defaults to current period.'),
            'payment_method' => $schema->string()->description('Optional payment method filter for collection_range.'),
            'min_balance' => $schema->number()->description('Optional minimum balance filter for outstanding_balances.'),
            'range' => $schema->string()->enum(['today', '7d', '30d', 'term', 'all'])->description('Date range window for transaction_provenance. Defaults to 30d.'),
            'limit' => $schema->integer()->min(1)->max(100)->description('Max line items to return (aggregates cover all matching school records). Defaults to 50.'),
        ];
    }

    /**
     * Strictly scope Transaction rows to the active school (Transaction has no school_id column).
     *
     * @return Builder<Transaction>
     */
    private function scopedTransactions(int $schoolId): Builder
    {
        $schoolStudentIds = Student::query()
            ->withoutSchoolScope()
            ->where('school_id', $schoolId)
            ->select('id');

        return Transaction::query()->where(function (Builder $query) use ($schoolId, $schoolStudentIds): void {
            $query->whereHas('studentTransactions', fn (Builder $st) => $st->whereIn('student_id', $schoolStudentIds))
                ->orWhere(function (Builder $nonStudent) use ($schoolId): void {
                    $nonStudent->whereDoesntHave('studentTransactions')
                        ->whereHas('user', fn (Builder $u) => $u->where('school_id', $schoolId));
                });
        });
    }

    /**
     * Strictly scope StudentTuition rows to the active school via students + enrollments.
     *
     * @return Builder<StudentTuition>
     */
    private function scopedTuitions(int $schoolId, string $schoolYear, int $semester): Builder
    {
        $schoolStudentIds = Student::query()
            ->withoutSchoolScope()
            ->where('school_id', $schoolId)
            ->select('id');

        $schoolEnrollmentIds = StudentEnrollment::query()
            ->withoutSchoolScope()
            ->where('school_id', $schoolId)
            ->whereIn('school_year', [$schoolYear, str_replace(' ', '', $schoolYear)])
            ->where('semester', $semester)
            ->select('id');

        return StudentTuition::query()
            ->whereIn('student_id', $schoolStudentIds)
            ->where(function (Builder $query) use ($schoolEnrollmentIds, $schoolYear, $semester): void {
                $query->whereIn('enrollment_id', $schoolEnrollmentIds)
                    ->orWhere(function (Builder $fallback) use ($schoolYear, $semester): void {
                        $fallback->whereNull('enrollment_id')
                            ->whereIn('school_year', [$schoolYear, str_replace(' ', '', $schoolYear)])
                            ->where('semester', $semester);
                    });
            });
    }

    /** @return array<string, mixed> */
    private function dailyCollection(int $schoolId, ?string $dateStr, int $limit): array
    {
        $date = Carbon::parse($dateStr ?? now())->startOfDay();
        $transactions = $this->scopedTransactions($schoolId)
            ->with(['studentTransactions.student', 'user'])
            ->whereDate('transaction_date', $date)
            ->orderByDesc('transaction_date')
            ->get();

        $totalAmount = round((float) $transactions->sum(fn (Transaction $tx): float => (float) $tx->raw_total_amount), 2);

        return [
            'summary' => [
                'date' => $date->toDateString(),
                'total_transactions' => $transactions->count(),
                'total_amount' => $totalAmount,
                'by_payment_method' => $transactions->groupBy('payment_method')
                    ->map(fn ($group, $method): array => [
                        'method' => (string) ($method ?: 'unspecified'),
                        'count' => $group->count(),
                        'total' => round((float) $group->sum(fn (Transaction $tx): float => (float) $tx->raw_total_amount), 2),
                    ])
                    ->values()
                    ->all(),
            ],
            'transactions' => $transactions->take($limit)->map(fn (Transaction $tx): array => [
                'id' => $tx->id,
                'transaction_number' => $tx->transaction_number,
                'student_name' => $tx->studentTransactions->first()?->student?->full_name ?? 'N/A',
                'student_id' => $tx->studentTransactions->first()?->student?->student_id ?? 'N/A',
                'amount' => round((float) $tx->raw_total_amount, 2),
                'payment_method' => $tx->payment_method,
                'cashier' => $tx->user?->name ?? 'System',
                'timestamp' => $tx->transaction_date?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function collectionRange(int $schoolId, string $startDate, string $endDate, ?string $paymentMethod, int $limit): array
    {
        $query = $this->scopedTransactions($schoolId)
            ->with(['studentTransactions.student', 'user'])
            ->whereBetween('transaction_date', [
                Carbon::parse($startDate)->startOfDay(),
                Carbon::parse($endDate)->endOfDay(),
            ]);

        if (filled($paymentMethod)) {
            $query->where('payment_method', $paymentMethod);
        }

        $transactions = $query->orderByDesc('transaction_date')->get();

        return [
            'summary' => [
                'start_date' => Carbon::parse($startDate)->toDateString(),
                'end_date' => Carbon::parse($endDate)->toDateString(),
                'total_transactions' => $transactions->count(),
                'total_amount' => round((float) $transactions->sum(fn (Transaction $tx): float => (float) $tx->raw_total_amount), 2),
                'by_payment_method' => $transactions->groupBy('payment_method')
                    ->map(fn ($group, $method): array => [
                        'method' => (string) ($method ?: 'unspecified'),
                        'count' => $group->count(),
                        'total' => round((float) $group->sum(fn (Transaction $tx): float => (float) $tx->raw_total_amount), 2),
                    ])
                    ->values()
                    ->all(),
                'daily_breakdown' => $transactions->groupBy(fn (Transaction $tx): string => $tx->transaction_date->toDateString())
                    ->map(fn ($group, string $day): array => [
                        'date' => $day,
                        'count' => $group->count(),
                        'total' => round((float) $group->sum(fn (Transaction $tx): float => (float) $tx->raw_total_amount), 2),
                    ])
                    ->values()
                    ->all(),
            ],
            'transactions' => $transactions->take($limit)->map(fn (Transaction $tx): array => [
                'id' => $tx->id,
                'transaction_number' => $tx->transaction_number,
                'student_name' => $tx->studentTransactions->first()?->student?->full_name ?? 'N/A',
                'amount' => round((float) $tx->raw_total_amount, 2),
                'payment_method' => $tx->payment_method,
                'cashier' => $tx->user?->name ?? 'System',
                'date' => $tx->transaction_date?->toDateString(),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function outstandingBalances(int $schoolId, string $schoolYear, int $semester, float $minBalance, int $limit): array
    {
        $tuitions = $this->scopedTuitions($schoolId, $schoolYear, $semester)
            ->with(['student.Course', 'enrollment'])
            ->where('total_balance', '>', $minBalance)
            ->orderByDesc('total_balance')
            ->get();

        $totalCollectible = round((float) $tuitions->sum('overall_tuition'), 2);
        $totalCollected = round((float) $tuitions->sum(fn (StudentTuition $t): float => $this->billing->totalPaid($t)), 2);
        $totalOutstanding = round((float) $tuitions->sum(fn (StudentTuition $t): float => $this->billing->balanceDue($t)), 2);

        return [
            'summary' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
                'total_students' => $tuitions->count(),
                'total_collectible' => $totalCollectible,
                'total_collected' => $totalCollected,
                'total_outstanding' => $totalOutstanding,
                'collection_rate_percent' => $totalCollectible > 0 ? round(($totalCollected / $totalCollectible) * 100, 2) : null,
            ],
            'students' => $tuitions->take($limit)->map(fn (StudentTuition $tuition): array => [
                'tuition_id' => $tuition->id,
                'student_id' => $tuition->student?->id,
                'student_number' => $tuition->student?->student_id ?? 'N/A',
                'student_name' => $tuition->student?->full_name ?? 'N/A',
                'course' => $tuition->student?->Course?->code ?? 'N/A',
                'total_tuition' => round((float) $tuition->overall_tuition, 2),
                'total_paid' => round($this->billing->totalPaid($tuition), 2),
                'balance' => round($this->billing->balanceDue($tuition), 2),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function scholarshipSummary(int $schoolId, string $schoolYear, int $semester, int $limit): array
    {
        $tuitions = $this->scopedTuitions($schoolId, $schoolYear, $semester)
            ->with(['student.Course'])
            ->where('discount', '>', 0)
            ->orderByDesc('discount')
            ->get();

        return [
            'summary' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
                'total_scholars' => $tuitions->count(),
                'total_discount_granted' => round((float) $tuitions->sum(fn (StudentTuition $t): float => ((float) $t->total_tuition * (float) $t->discount) / 100.0), 2),
                'original_revenue' => round((float) $tuitions->sum('total_tuition'), 2),
                'discounted_revenue' => round((float) $tuitions->sum('overall_tuition'), 2),
                'by_discount_level' => $tuitions->groupBy('discount')
                    ->map(fn ($group, $discount): array => [
                        'discount' => $discount.'%',
                        'count' => $group->count(),
                        'total_discount' => round((float) $group->sum(fn (StudentTuition $t): float => ((float) $t->total_tuition * (float) $t->discount) / 100.0), 2),
                    ])
                    ->values()
                    ->all(),
            ],
            'scholars' => $tuitions->take($limit)->map(fn (StudentTuition $t): array => [
                'student_id' => $t->student?->id,
                'student_number' => $t->student?->student_id ?? 'N/A',
                'student_name' => $t->student?->full_name ?? 'N/A',
                'course' => $t->student?->Course?->code ?? 'N/A',
                'discount_percentage' => (float) $t->discount,
                'discount_amount' => round(((float) $t->total_tuition * (float) $t->discount) / 100.0, 2),
                'discounted_tuition' => round((float) $t->overall_tuition, 2),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function revenueBreakdown(int $schoolId, string $schoolYear, int $semester): array
    {
        $transactions = $this->scopedTransactions($schoolId)
            ->forAcademicPeriod($schoolYear, $semester)
            ->get();

        $feeTypes = [
            'tuition_fee' => 'Tuition Fee',
            ...FinancePaymentChargeCatalog::feeLabels(),
        ];

        $breakdown = [];
        foreach ($feeTypes as $key => $label) {
            $total = $transactions->sum(function (Transaction $tx) use ($key): float {
                $settlements = is_string($tx->settlements) ? json_decode($tx->settlements, true) : $tx->settlements;

                return is_array($settlements) && isset($settlements[$key]) ? (float) $settlements[$key] : 0.0;
            });

            $breakdown[] = [
                'key' => $key,
                'label' => $label,
                'total' => round((float) $total, 2),
            ];
        }

        $monthlyTrend = $transactions
            ->groupBy(fn (Transaction $tx): string => Carbon::parse($tx->transaction_date)->format('Y-m'))
            ->map(fn ($group, string $month): array => [
                'month' => $month,
                'count' => $group->count(),
                'total' => round((float) $group->sum(fn (Transaction $tx): float => (float) $tx->raw_total_amount), 2),
            ])
            ->values()
            ->all();

        return [
            'summary' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
                'total_revenue' => round((float) $transactions->sum(fn (Transaction $tx): float => (float) $tx->raw_total_amount), 2),
                'total_transactions' => $transactions->count(),
                'breakdown' => $breakdown,
                'monthly_trend' => $monthlyTrend,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function fullyPaid(int $schoolId, string $schoolYear, int $semester, int $limit): array
    {
        $tuitions = $this->scopedTuitions($schoolId, $schoolYear, $semester)
            ->with(['student.Course'])
            ->where('total_balance', '<=', 0)
            ->orderByDesc('updated_at')
            ->get();

        return [
            'summary' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
                'total_students' => $tuitions->count(),
                'total_collected' => round((float) $tuitions->sum('overall_tuition'), 2),
            ],
            'students' => $tuitions->take($limit)->map(fn (StudentTuition $t): array => [
                'student_id' => $t->student?->id,
                'student_number' => $t->student?->student_id ?? 'N/A',
                'student_name' => $t->student?->full_name ?? 'N/A',
                'course' => $t->student?->Course?->code ?? 'N/A',
                'total_paid' => round((float) $t->overall_tuition, 2),
                'discount_percentage' => (float) $t->discount,
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function cashierPerformance(int $schoolId, string $startDate, string $endDate): array
    {
        $transactions = $this->scopedTransactions($schoolId)
            ->with('user:id,name')
            ->whereBetween('transaction_date', [
                Carbon::parse($startDate)->startOfDay(),
                Carbon::parse($endDate)->endOfDay(),
            ])
            ->get();

        $cashiers = $transactions->groupBy(fn (Transaction $tx): string => (string) ($tx->user?->id ?? 'system'))
            ->map(function ($group): array {
                $total = round((float) $group->sum(fn (Transaction $tx): float => (float) $tx->raw_total_amount), 2);
                $count = $group->count();

                return [
                    'cashier_id' => $group->first()?->user?->id,
                    'cashier_name' => $group->first()?->user?->name ?? 'System',
                    'transaction_count' => $count,
                    'total_collected' => $total,
                    'average_transaction' => $count > 0 ? round($total / $count, 2) : 0.0,
                ];
            })
            ->sortByDesc('total_collected')
            ->values()
            ->all();

        return [
            'summary' => [
                'start_date' => Carbon::parse($startDate)->toDateString(),
                'end_date' => Carbon::parse($endDate)->toDateString(),
                'total_cashiers' => count($cashiers),
                'total_transactions' => $transactions->count(),
                'total_collected' => round((float) $transactions->sum(fn (Transaction $tx): float => (float) $tx->raw_total_amount), 2),
            ],
            'cashiers' => $cashiers,
        ];
    }

    /** @return array<string, mixed> */
    private function transactionProvenance(int $schoolId, string $range, string $schoolYear, int $semester): array
    {
        $now = Carbon::now();
        [$start, $end, $prevStart, $prevEnd] = match ($range) {
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay(), $now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay()],
            '7d' => [$now->copy()->subDays(6)->startOfDay(), $now->copy()->endOfDay(), $now->copy()->subDays(13)->startOfDay(), $now->copy()->subDays(7)->endOfDay()],
            '30d' => [$now->copy()->subDays(29)->startOfDay(), $now->copy()->endOfDay(), $now->copy()->subDays(59)->startOfDay(), $now->copy()->subDays(30)->endOfDay()],
            default => [null, null, null, null],
        };

        $query = $this->scopedTransactions($schoolId)
            ->with(['studentTransactions.student.Course', 'studentTransactions.enrollment', 'user']);

        if ($range === 'term') {
            $query->forAcademicPeriod($schoolYear, $semester);
        } elseif ($start instanceof Carbon && $end instanceof Carbon) {
            $query->whereBetween('transaction_date', [$start, $end]);
        }

        $transactions = $query->orderByDesc('transaction_date')->limit(2000)->get();
        $rows = $transactions->map(fn (Transaction $tx): array => $this->originResolver->serializeRow($tx));

        $currentVolume = round((float) $rows->sum(fn (array $r): float => (float) ($r['amount'] ?? 0)), 2);

        $previousVolume = null;
        if ($prevStart instanceof Carbon && $prevEnd instanceof Carbon) {
            $prevTxs = $this->scopedTransactions($schoolId)
                ->whereBetween('transaction_date', [$prevStart, $prevEnd])
                ->get();
            $previousVolume = round((float) $prevTxs->sum(fn (Transaction $tx): float => (float) $tx->raw_total_amount), 2);
        }

        $periodGrowth = ($previousVolume !== null && $previousVolume > 0.0)
            ? round((($currentVolume - $previousVolume) / $previousVolume) * 100, 1)
            : null;

        $groupSum = static fn (string $key): array => $rows
            ->groupBy(fn (array $r): string => (string) ($r[$key] ?: 'Unspecified'))
            ->map(fn ($group, string $label): array => [
                'label' => $label,
                'count' => $group->count(),
                'volume' => round((float) $group->sum(fn (array $r): float => (float) ($r['amount'] ?? 0)), 2),
            ])
            ->sortByDesc('volume')
            ->values()
            ->all();

        return [
            'summary' => [
                'range' => $range,
                'total_transactions' => $rows->count(),
                'total_volume' => $currentVolume,
                'previous_period_volume' => $previousVolume,
                'period_growth_percent' => $periodGrowth,
                'by_origin' => $groupSum('origin_label'),
                'by_method' => $groupSum('payment_method'),
                'by_category' => $groupSum('primary_category_label'),
                'by_program' => $groupSum('student_program'),
            ],
        ];
    }
}
