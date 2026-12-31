<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Dashboards\DashboardContext;
use App\Dashboards\DashboardRegistry;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\FinancialDocumentIssuance;
use App\Models\GeneralSetting;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\StudentTuitionUpdateRequest;
use App\Models\Transaction;
use App\Models\User;
use App\Services\EnrollmentBillingService;
use App\Services\GeneralSettingsService;
use App\Services\TenantContext;
use App\Services\TransactionOriginResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class AdminTransactionAnalyticsApiController extends Controller
{
    private const int MAX_ANALYTICS_ROWS = 2000;

    public function __construct(
        private readonly TransactionOriginResolver $resolver,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        if ($request->boolean('dashboard')) {
            return $this->dashboardSummary($request, $admin);
        }

        $range = mb_strtolower(mb_trim($request->string('range', '30d')->toString()));
        if (! in_array($range, ['today', '7d', '30d', 'term', 'all'], true)) {
            $range = '30d';
        }

        $originFilter = mb_strtolower(mb_trim($request->string('origin', 'all')->toString()));
        $methodFilter = mb_trim($request->string('method', 'all')->toString());
        $categoryFilter = mb_strtolower(mb_trim($request->string('category', 'all')->toString()));
        $statusFilter = mb_strtolower(mb_trim($request->string('status', 'all')->toString()));
        $search = mb_trim($request->string('q')->toString());
        $perPage = max(10, min(100, (int) $request->query('per_page', 25)));
        $page = max(1, (int) $request->query('page', 1));

        $now = Carbon::now();
        [$rangeStart, $rangeEnd, $prevStart, $prevEnd, $rangeLabel] = $this->resolveRangeBounds($range, $now);

        $eager = $this->eagerRelations();

        $query = Transaction::query()->with($eager);
        $this->applyDateBounds($query, $range, $rangeStart, $rangeEnd);

        /** @var Collection<int, Transaction> $transactions */
        $transactions = $query
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->limit(self::MAX_ANALYTICS_ROWS)
            ->get();

        // Preload any linked StudentTuitionUpdateRequest records in one query if table exists
        /** @var array<int, StudentTuitionUpdateRequest> $tuitionRequestByTxId */
        $tuitionRequestByTxId = [];
        try {
            if ($transactions->isNotEmpty() && Schema::hasTable('student_tuition_update_requests')) {
                $txIds = $transactions->pluck('id')->all();
                StudentTuitionUpdateRequest::query()
                    ->whereIn('resolved_transaction_id', $txIds)
                    ->get(['id', 'resolved_transaction_id', 'concern_type', 'status', 'receipt_number', 'resolution_note', 'created_at', 'reviewed_by_user_id'])
                    ->each(static function (StudentTuitionUpdateRequest $req) use (&$tuitionRequestByTxId): void {
                        if ($req->resolved_transaction_id !== null) {
                            $tuitionRequestByTxId[(int) $req->resolved_transaction_id] = $req;
                        }
                    });
            }
        } catch (Throwable) {
            $tuitionRequestByTxId = [];
        }

        // Serialize all range transactions once
        $allRows = $transactions->map(function (Transaction $tx) use ($tuitionRequestByTxId): array {
            $linkedReq = $tuitionRequestByTxId[(int) $tx->id] ?? null;

            return [
                'tx' => $tx,
                'row' => $this->resolver->serializeRow($tx, $linkedReq),
            ];
        })->values();

        // Build range-level filter facets BEFORE applying origin/method/category filters
        $originFacetCounts = [];
        $methodFacetCounts = [];
        foreach ($allRows as $entry) {
            $r = $entry['row'];
            $oKey = (string) $r['origin_key'];
            $originFacetCounts[$oKey] = ($originFacetCounts[$oKey] ?? 0) + 1;

            $mKey = (string) $r['payment_method'];
            $methodFacetCounts[$mKey] = ($methodFacetCounts[$mKey] ?? 0) + 1;
        }
        arsort($methodFacetCounts);

        $availableOrigins = collect(TransactionOriginResolver::originCatalog())
            ->map(static fn (array $meta): array => [
                'key' => $meta['key'],
                'label' => $meta['label'],
                'channel' => $meta['channel'],
                'count' => (int) ($originFacetCounts[$meta['key']] ?? 0),
            ])
            ->filter(static fn (array $item): bool => $item['count'] > 0)
            ->values()
            ->all();

        $availableMethods = collect($methodFacetCounts)
            ->map(static fn (int $count, string $method): array => [
                'method' => $method,
                'count' => $count,
            ])
            ->values()
            ->all();

        // Apply active filters (origin, method, category, status, search)
        $needle = mb_strtolower($search);
        $filtered = $allRows->filter(static function (array $entry) use ($originFilter, $methodFilter, $categoryFilter, $statusFilter, $needle): bool {
            $r = $entry['row'];

            if ($originFilter !== '' && $originFilter !== 'all' && $r['origin_key'] !== $originFilter) {
                return false;
            }
            if ($methodFilter !== '' && mb_strtolower($methodFilter) !== 'all' && mb_strtolower((string) $r['payment_method']) !== mb_strtolower($methodFilter)) {
                return false;
            }
            if ($statusFilter !== '' && $statusFilter !== 'all' && mb_strtolower((string) $r['status_key']) !== $statusFilter) {
                return false;
            }
            if ($categoryFilter !== '' && $categoryFilter !== 'all') {
                $matchesCat = mb_strtolower((string) $r['primary_category']) === $categoryFilter;
                if (! $matchesCat && is_array($r['charge_items'] ?? null)) {
                    foreach ($r['charge_items'] as $ci) {
                        if (mb_strtolower((string) ($ci['key'] ?? '')) === $categoryFilter) {
                            $matchesCat = true;
                            break;
                        }
                    }
                }
                if (! $matchesCat) {
                    return false;
                }
            }
            if ($needle !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    (string) $r['student_name'],
                    (string) $r['student_id'],
                    (string) $r['student_program'],
                    (string) $r['receipt_number'],
                    (string) $r['transaction_number'],
                    (string) $r['reference_number'],
                    (string) $r['cashier_name'],
                    (string) $r['origin_label'],
                    (string) $r['origin_detail'],
                    (string) $r['payment_method'],
                    (string) $r['primary_category_label'],
                    (string) $r['description'],
                ]));

                return str_contains($haystack, $needle);
            }

            return true;
        })->values();

        // Previous period volume for honest period-over-period growth %
        $previousVolume = null;
        if ($prevStart instanceof Carbon && $prevEnd instanceof Carbon && $originFilter === 'all' && mb_strtolower($methodFilter) === 'all' && $categoryFilter === 'all' && $needle === '') {
            $previousVolume = $this->sumPeriodVolume($prevStart, $prevEnd);
        }

        // Compute analytics from filtered rows (if filters applied) or full range
        $analytics = $this->buildAnalytics(
            rows: $filtered,
            range: $range,
            rangeLabel: $rangeLabel,
            now: $now,
            previousVolume: $previousVolume,
            availableOrigins: $availableOrigins,
            availableMethods: $availableMethods,
        );

        // Paginate filtered rows
        $total = $filtered->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $clampedPage = min($page, $lastPage);
        $slice = $filtered
            ->slice(($clampedPage - 1) * $perPage, $perPage)
            ->map(static fn (array $entry): array => $entry['row'])
            ->values()
            ->all();

        $filteredVolume = round((float) $filtered->sum(static fn (array $entry): float => (float) $entry['row']['amount']), 2);

        return response()->json([
            'data' => $slice,
            'analytics' => $analytics,
            'meta' => [
                'current_page' => $clampedPage,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
                'has_more' => $clampedPage < $lastPage,
                'filtered_volume' => $filteredVolume,
            ],
        ]);
    }

    public function show(Request $request, Transaction $transaction, EnrollmentBillingService $billing): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $transaction->load($this->eagerRelations());

        $linkedTuitionRequest = null;
        try {
            if (Schema::hasTable('student_tuition_update_requests')) {
                $linkedTuitionRequest = StudentTuitionUpdateRequest::query()
                    ->with('reviewer:id,name')
                    ->where('resolved_transaction_id', $transaction->id)
                    ->first();
            }
        } catch (Throwable) {
            $linkedTuitionRequest = null;
        }

        $base = $this->resolver->serializeRow($transaction, $linkedTuitionRequest);

        $studentTx = $transaction->studentTransactions->first();
        $adminTx = $transaction->adminTransactions->first();
        $student = $studentTx?->student;
        $enrollment = $studentTx?->enrollment;
        $issuance = $transaction->relationLoaded('financialDocuments')
            ? $transaction->financialDocuments->first()
            : null;

        // Current student tuition ledger snapshot (if available)
        $studentBalance = null;
        if ($student !== null) {
            try {
                $tuition = null;
                if ($enrollment instanceof StudentEnrollment) {
                    $tuition = StudentTuition::query()
                        ->where('enrollment_id', $enrollment->id)
                        ->latest('id')
                        ->first();
                }
                if (! $tuition instanceof StudentTuition) {
                    $tuition = StudentTuition::query()
                        ->where('student_id', $student->id)
                        ->orderByDesc('school_year')
                        ->orderByDesc('semester')
                        ->orderByDesc('id')
                        ->first();
                }
                if ($tuition instanceof StudentTuition) {
                    $overall = (float) ($tuition->overall_tuition > 0 ? $tuition->overall_tuition : $tuition->total_tuition);
                    $paid = round($billing->totalPaid($tuition), 2);
                    $balance = round($billing->balanceDue($tuition), 2);
                    $studentBalance = [
                        'overall_tuition' => round($overall, 2),
                        'total_paid' => $paid,
                        'remaining_balance' => $balance,
                        'school_year' => (string) ($tuition->school_year ?? ''),
                        'semester' => (int) ($tuition->semester ?? 1),
                    ];
                }
            } catch (Throwable) {
                $studentBalance = null;
            }
        }

        $linkedEnrollment = $enrollment instanceof StudentEnrollment ? [
            'id' => (string) $enrollment->id,
            'school_year' => (string) ($enrollment->school_year ?? ''),
            'semester' => (int) ($enrollment->semester ?? 1),
            'status' => (string) ($enrollment->status ?? ''),
        ] : null;

        $linkedRequestPayload = $linkedTuitionRequest instanceof StudentTuitionUpdateRequest ? [
            'id' => (string) $linkedTuitionRequest->id,
            'concern_type' => (string) $linkedTuitionRequest->concern_type,
            'receipt_number' => (string) ($linkedTuitionRequest->receipt_number ?? ''),
            'reviewer_name' => (string) ($linkedTuitionRequest->reviewer?->name ?? ''),
            'resolution_note' => (string) ($linkedTuitionRequest->resolution_note ?? ''),
            'submitted_at' => $linkedTuitionRequest->created_at?->format('M j, Y · g:i A') ?? '',
        ] : null;

        $receiptDelivery = [
            'status' => (string) ($issuance instanceof FinancialDocumentIssuance
                ? $issuance->status->value
                : ($transaction->receipt_email_status ?? 'not_sent')),
            'document_number' => $issuance instanceof FinancialDocumentIssuance ? (string) $issuance->document_number : '',
            'recipient' => (string) ($issuance instanceof FinancialDocumentIssuance
                ? ($issuance->recipient ?? '')
                : ($transaction->receipt_email_recipient ?? '')),
            'sent_at' => $issuance instanceof FinancialDocumentIssuance
                ? ($issuance->sent_at?->format('M j, Y · g:i A') ?? '')
                : ($transaction->receipt_emailed_at?->format('M j, Y · g:i A') ?? ''),
            'error' => (string) ($issuance instanceof FinancialDocumentIssuance
                ? ($issuance->failure_message ?? '')
                : ($transaction->receipt_email_error ?? '')),
        ];

        $adminLedger = $adminTx !== null ? [
            'type' => (string) ($adminTx->type ?? 'credit'),
            'description' => (string) ($adminTx->description ?? ''),
            'status' => (string) ($adminTx->status ?? ''),
        ] : null;

        return response()->json([
            'data' => [
                ...$base,
                'student_email' => (string) ($student?->email ?? ''),
                'student_balance' => $studentBalance,
                'linked_enrollment' => $linkedEnrollment,
                'linked_tuition_request' => $linkedRequestPayload,
                'receipt_delivery' => $receiptDelivery,
                'admin_ledger' => $adminLedger,
            ],
        ]);
    }

    private function dashboardSummary(Request $request, User $user): JsonResponse
    {
        $registry = app(DashboardRegistry::class);
        if ($registry->resolve($user, 'accounting') === null && $registry->resolve($user, 'executive') === null) {
            return $this->forbidden('Finance dashboard access is required.');
        }

        $range = $request->string('range', '30d')->trim()->lower()->toString();
        if (! in_array($range, ['7d', '30d', '90d', 'term'], true)) {
            $range = '30d';
        }

        [$schoolYear, $semester] = DashboardContext::resolveApiPeriod($request, app(GeneralSettingsService::class));
        $schoolId = app(TenantContext::class)->getCurrentSchool()?->id;
        $now = Carbon::now();
        $key = 'admin_dashboard:transactions:'.hash('sha256', implode(':', [
            $user->id, $schoolId ?? 'all', $schoolYear, $semester, $range, $now->toDateString(),
        ]));

        $summary = Cache::remember(
            $key,
            30,
            fn (): array => $this->buildDashboardSummary($schoolId, $schoolYear, $semester, $range, $now),
        );

        return response()->json(['data' => $summary]);
    }

    /** @return array<string, mixed> */
    private function buildDashboardSummary(?int $schoolId, string $schoolYear, int $semester, string $range, Carbon $now): array
    {
        [$start, $end, , , $label] = $this->resolveRangeBounds($range, $now);
        $query = Transaction::query()->with($this->eagerRelations())->forCampusAcademicPeriod($schoolYear, $semester, $schoolId);
        if ($range !== 'term') {
            $this->applyDateBounds($query, $range, $start, $end);
        }

        $transactions = $query->latest('transaction_date')->orderByDesc('id')->limit(self::MAX_ANALYTICS_ROWS + 1)->get();
        $partial = $transactions->count() > self::MAX_ANALYTICS_ROWS;
        $rows = $transactions->take(self::MAX_ANALYTICS_ROWS)->map(fn (Transaction $transaction): array => [
            'tx' => $transaction,
            'row' => $this->resolver->serializeRow($transaction),
        ]);

        $analytics = $this->buildAnalytics($rows, $range, $label, $now, null, [], []);
        $amount = static fn (array $row): array => [...$row, 'amount' => $row['volume']];
        $series = $rows
            ->filter(static fn (array $entry): bool => ($entry['tx']->transaction_date ?? $entry['tx']->created_at) !== null)
            ->groupBy(static fn (array $entry): string => ($entry['tx']->transaction_date ?? $entry['tx']->created_at)->toDateString())
            ->sortKeys()
            ->map(static fn (Collection $day, string $date): array => [
                'date' => $date,
                'label' => Carbon::parse($date)->format('M j'),
                'amount' => round((float) $day->sum('row.amount'), 2),
                'count' => $day->count(),
            ])->values()->all();

        return [
            'range' => $range,
            'total_volume' => $analytics['total_volume'],
            'total_count' => $analytics['transaction_count'],
            'average_ticket' => $analytics['average_ticket'],
            'today_volume' => $analytics['today_volume'],
            'today_count' => $analytics['today_count'],
            'methods' => array_map($amount, $analytics['by_method']),
            'categories' => array_map($amount, $analytics['by_category']),
            'origins' => array_map($amount, $analytics['by_origin']),
            'top_cashiers' => array_map($amount, $analytics['top_cashiers']),
            'programs' => array_map(static fn (array $row): array => [
                ...$amount($row),
                'program_code' => $row['code'],
                'program_name' => $row['title'],
            ], $analytics['by_program']),
            'daily_series' => $series,
            'is_partial' => $partial,
        ];
    }

    /**
     * @return array<int|string, mixed>
     */
    private function eagerRelations(): array
    {
        $relations = [
            'studentTransactions.student.Course',
            'studentTransactions.enrollment' => static fn ($q) => $q->withoutSchoolScope()->withTrashed(),
            'adminTransactions',
            'user:id,name,role',
        ];

        try {
            if (Schema::hasTable('payment_allocations')) {
                $relations['paymentAllocations.enrollment'] = static fn ($q) => $q->withoutSchoolScope()->withTrashed();
                $relations['paymentAllocations.tuition'] = static fn ($q) => $q->withTrashed();
            }
        } catch (Throwable) {
        }

        try {
            if (Schema::hasTable('student_tuition_update_requests')) {
                $relations[] = 'tuitionUpdateRequests';
            }
        } catch (Throwable) {
        }

        try {
            if (Schema::hasTable('financial_document_issuances')) {
                $relations[] = 'financialDocuments';
            }
        } catch (Throwable) {
        }

        return $relations;
    }

    /**
     * @return array{0: Carbon|null, 1: Carbon|null, 2: Carbon|null, 3: Carbon|null, 4: string}
     */
    private function resolveRangeBounds(string $range, Carbon $now): array
    {
        return match ($range) {
            'today' => [
                $now->copy()->startOfDay(),
                $now->copy()->endOfDay(),
                $now->copy()->subDay()->startOfDay(),
                $now->copy()->subDay()->endOfDay(),
                'Today',
            ],
            '7d' => [
                $now->copy()->subDays(6)->startOfDay(),
                $now->copy()->endOfDay(),
                $now->copy()->subDays(13)->startOfDay(),
                $now->copy()->subDays(7)->endOfDay(),
                'Last 7 Days',
            ],
            '90d' => [
                $now->copy()->subDays(89)->startOfDay(),
                $now->copy()->endOfDay(),
                null,
                null,
                'Last 90 Days',
            ],
            '30d' => [
                $now->copy()->subDays(29)->startOfDay(),
                $now->copy()->endOfDay(),
                $now->copy()->subDays(59)->startOfDay(),
                $now->copy()->subDays(30)->endOfDay(),
                'Last 30 Days',
            ],
            'term' => [null, null, null, null, 'Current Term'],
            default => [null, null, null, null, 'All Time'],
        };
    }

    /**
     * @param  Builder<Transaction>  $query
     */
    private function applyDateBounds(Builder $query, string $range, ?Carbon $start, ?Carbon $end): void
    {
        if ($range === 'term') {
            $general = GeneralSetting::query()->first();
            $schoolYear = $general?->school_year;
            if (! is_string($schoolYear) || mb_trim($schoolYear) === '') {
                $startYr = $general?->school_starting_date ? (int) date('Y', strtotime((string) $general->school_starting_date)) : now()->year;
                $endYr = $general?->school_ending_date ? (int) date('Y', strtotime((string) $general->school_ending_date)) : ($startYr + 1);
                $schoolYear = "{$startYr}-{$endYr}";
            }
            $semester = (int) ($general?->semester ?? 1);
            if (! \App\Support\AcademicTerm::isSupported($semester)) {
                $semester = 1;
            }
            $query->forAcademicPeriod(str_replace('–', '-', $schoolYear), $semester);

            return;
        }

        if ($start instanceof Carbon && $end instanceof Carbon) {
            $query->where(static function (Builder $nested) use ($start, $end): void {
                $nested->whereBetween('transaction_date', [$start, $end])
                    ->orWhere(static function (Builder $fallback) use ($start, $end): void {
                        $fallback->whereNull('transaction_date')
                            ->whereBetween('created_at', [$start, $end]);
                    });
            });
        }
    }

    private function sumPeriodVolume(Carbon $start, Carbon $end): float
    {
        $total = 0.0;
        try {
            $rows = Transaction::query()
                ->with(['studentTransactions:id,transaction_id,amount'])
                ->where(static function (Builder $nested) use ($start, $end): void {
                    $nested->whereBetween('transaction_date', [$start, $end])
                        ->orWhere(static function (Builder $fallback) use ($start, $end): void {
                            $fallback->whereNull('transaction_date')
                                ->whereBetween('created_at', [$start, $end]);
                        });
                })
                ->select(['id', 'settlements'])
                ->get();

            foreach ($rows as $tx) {
                $total += $this->resolver->resolveAmount($tx);
            }
        } catch (Throwable) {
            return 0.0;
        }

        return round($total, 2);
    }

    /**
     * @param  Collection<int, array{tx: Transaction, row: array<string, mixed>}>  $rows
     * @param  list<array<string, mixed>>  $availableOrigins
     * @param  list<array<string, mixed>>  $availableMethods
     * @return array<string, mixed>
     */
    private function buildAnalytics(
        Collection $rows,
        string $range,
        string $rangeLabel,
        Carbon $now,
        ?float $previousVolume,
        array $availableOrigins,
        array $availableMethods,
    ): array {
        $totalVolume = 0.0;
        $txCount = $rows->count();
        $todayStr = $now->toDateString();
        $todayVolume = 0.0;
        $todayCount = 0;

        $originAgg = [];
        $methodAgg = [];
        $categoryAgg = [];
        $programAgg = [];
        $cashierAgg = [];

        foreach ($rows as $entry) {
            /** @var Transaction $tx */
            $tx = $entry['tx'];
            $r = $entry['row'];
            $amount = (float) $r['amount'];
            $totalVolume += $amount;

            $txDate = $tx->transaction_date ?? $tx->created_at;
            if ($txDate !== null && $txDate->toDateString() === $todayStr) {
                $todayVolume += $amount;
                $todayCount++;
            }

            // 1. By Origin
            $oKey = (string) $r['origin_key'];
            if (! isset($originAgg[$oKey])) {
                $originAgg[$oKey] = [
                    'key' => $oKey,
                    'label' => (string) $r['origin_label'],
                    'channel' => (string) $r['origin_channel'],
                    'volume' => 0.0,
                    'count' => 0,
                ];
            }
            $originAgg[$oKey]['volume'] += $amount;
            $originAgg[$oKey]['count']++;

            // 2. By Payment Method
            $mKey = (string) $r['payment_method'];
            if (! isset($methodAgg[$mKey])) {
                $methodAgg[$mKey] = [
                    'method' => $mKey,
                    'volume' => 0.0,
                    'count' => 0,
                ];
            }
            $methodAgg[$mKey]['volume'] += $amount;
            $methodAgg[$mKey]['count']++;

            // 3. By Charge Category (itemized!)
            $seenCatsForTx = [];
            foreach ((array) $r['charge_items'] as $ci) {
                $cKey = (string) ($ci['key'] ?? 'others');
                $cLabel = (string) ($ci['label'] ?? 'Other Fee');
                $cAmt = (float) ($ci['amount'] ?? 0.0);
                if ($cAmt <= 0.0) {
                    continue;
                }
                if (! isset($categoryAgg[$cKey])) {
                    $categoryAgg[$cKey] = [
                        'key' => $cKey,
                        'label' => $cLabel,
                        'volume' => 0.0,
                        'count' => 0,
                    ];
                }
                $categoryAgg[$cKey]['volume'] += $cAmt;
                if (! isset($seenCatsForTx[$cKey])) {
                    $categoryAgg[$cKey]['count']++;
                    $seenCatsForTx[$cKey] = true;
                }
            }

            // 4. By Student Program
            $pCode = (string) ($r['student_program'] ?: 'General');
            $pTitle = (string) ($r['student_program_title'] ?: $pCode);
            if (! isset($programAgg[$pCode])) {
                $programAgg[$pCode] = [
                    'code' => $pCode,
                    'title' => $pTitle,
                    'volume' => 0.0,
                    'count' => 0,
                ];
            }
            $programAgg[$pCode]['volume'] += $amount;
            $programAgg[$pCode]['count']++;

            // 5. By Cashier / Staff
            $cashierName = (string) ($r['cashier_name'] ?: 'System');
            $cashierRole = (string) ($r['cashier_role'] ?: 'Staff');
            if (! isset($cashierAgg[$cashierName])) {
                $cashierAgg[$cashierName] = [
                    'name' => $cashierName,
                    'role' => $cashierRole,
                    'volume' => 0.0,
                    'count' => 0,
                ];
            }
            $cashierAgg[$cashierName]['volume'] += $amount;
            $cashierAgg[$cashierName]['count']++;
        }

        $totalVolume = round($totalVolume, 2);
        $avgTicket = $txCount > 0 ? round($totalVolume / $txCount, 2) : 0.0;
        $denom = max(0.01, $totalVolume);

        $byOrigin = collect($originAgg)
            ->sortByDesc('volume')
            ->map(static fn (array $item) => [
                'key' => $item['key'],
                'label' => $item['label'],
                'channel' => $item['channel'],
                'volume' => round((float) $item['volume'], 2),
                'count' => (int) $item['count'],
                'percent' => $totalVolume > 0 ? (int) round(((float) $item['volume'] / $denom) * 100) : 0,
            ])
            ->values()
            ->all();

        $byMethod = collect($methodAgg)
            ->sortByDesc('volume')
            ->map(static fn (array $item) => [
                'method' => $item['method'],
                'volume' => round((float) $item['volume'], 2),
                'count' => (int) $item['count'],
                'percent' => $totalVolume > 0 ? (int) round(((float) $item['volume'] / $denom) * 100) : 0,
            ])
            ->values()
            ->all();

        $catTotal = max(0.01, (float) collect($categoryAgg)->sum('volume'));
        $byCategory = collect($categoryAgg)
            ->sortByDesc('volume')
            ->take(8)
            ->map(static fn (array $item) => [
                'key' => $item['key'],
                'label' => $item['label'],
                'volume' => round((float) $item['volume'], 2),
                'count' => (int) $item['count'],
                'percent' => $totalVolume > 0 ? (int) round(((float) $item['volume'] / $catTotal) * 100) : 0,
            ])
            ->values()
            ->all();

        $byProgram = collect($programAgg)
            ->sortByDesc('volume')
            ->take(6)
            ->map(static fn (array $item) => [
                'code' => $item['code'],
                'title' => $item['title'],
                'volume' => round((float) $item['volume'], 2),
                'count' => (int) $item['count'],
                'percent' => $totalVolume > 0 ? (int) round(((float) $item['volume'] / $denom) * 100) : 0,
            ])
            ->values()
            ->all();

        $topCashiers = collect($cashierAgg)
            ->sortByDesc('volume')
            ->take(6)
            ->map(static fn (array $item) => [
                'name' => $item['name'],
                'role' => $item['role'],
                'volume' => round((float) $item['volume'], 2),
                'count' => (int) $item['count'],
                'avg_ticket' => $item['count'] > 0 ? round((float) $item['volume'] / (int) $item['count'], 2) : 0.0,
                'percent' => $totalVolume > 0 ? (int) round(((float) $item['volume'] / $denom) * 100) : 0,
            ])
            ->values()
            ->all();

        $trend = $this->buildTrendSeries($rows, $range, $now);
        $peakBucket = collect($trend)->sortByDesc('volume')->first();

        $growthPercent = null;
        if ($previousVolume !== null) {
            if ($previousVolume > 0.0) {
                $growthPercent = round((($totalVolume - $previousVolume) / $previousVolume) * 100.0, 1);
            } elseif ($totalVolume > 0.0) {
                $growthPercent = 100.0;
            } else {
                $growthPercent = 0.0;
            }
        }

        return [
            'range' => $range,
            'range_label' => $rangeLabel,
            'total_volume' => $totalVolume,
            'transaction_count' => $txCount,
            'average_ticket' => $avgTicket,
            'today_volume' => round($todayVolume, 2),
            'today_count' => $todayCount,
            'previous_period_volume' => $previousVolume,
            'growth_percent' => $growthPercent,
            'peak_bucket_label' => is_array($peakBucket) ? (string) ($peakBucket['label'] ?? '') : '',
            'peak_bucket_volume' => is_array($peakBucket) ? round((float) ($peakBucket['volume'] ?? 0.0), 2) : 0.0,
            'trend' => $trend,
            'by_origin' => $byOrigin,
            'by_method' => $byMethod,
            'by_category' => $byCategory,
            'by_program' => $byProgram,
            'top_cashiers' => $topCashiers,
            'available_origins' => $availableOrigins,
            'available_methods' => $availableMethods,
        ];
    }

    /**
     * @param  Collection<int, array{tx: Transaction, row: array<string, mixed>}>  $rows
     * @return list<array{key: string, label: string, volume: float, count: int}>
     */
    private function buildTrendSeries(Collection $rows, string $range, Carbon $now): array
    {
        if ($range === 'today') {
            $slots = [
                0 => ['key' => '00-04', 'label' => '12AM', 'volume' => 0.0, 'count' => 0],
                1 => ['key' => '04-08', 'label' => '4AM', 'volume' => 0.0, 'count' => 0],
                2 => ['key' => '08-12', 'label' => '8AM', 'volume' => 0.0, 'count' => 0],
                3 => ['key' => '12-16', 'label' => '12PM', 'volume' => 0.0, 'count' => 0],
                4 => ['key' => '16-20', 'label' => '4PM', 'volume' => 0.0, 'count' => 0],
                5 => ['key' => '20-24', 'label' => '8PM', 'volume' => 0.0, 'count' => 0],
            ];
            foreach ($rows as $entry) {
                $dt = $entry['tx']->transaction_date ?? $entry['tx']->created_at;
                if ($dt === null) {
                    continue;
                }
                $slotIdx = (int) floor($dt->hour / 4);
                if (isset($slots[$slotIdx])) {
                    $slots[$slotIdx]['volume'] += (float) $entry['row']['amount'];
                    $slots[$slotIdx]['count']++;
                }
            }

            return array_values(array_map(static fn (array $s): array => [
                'key' => $s['key'],
                'label' => $s['label'],
                'volume' => round((float) $s['volume'], 2),
                'count' => (int) $s['count'],
            ], $slots));
        }

        if ($range === '7d') {
            $buckets = [];
            for ($i = 6; $i >= 0; $i--) {
                $d = $now->copy()->subDays($i);
                $buckets[$d->toDateString()] = [
                    'key' => $d->toDateString(),
                    'label' => $d->format('D'),
                    'volume' => 0.0,
                    'count' => 0,
                ];
            }
            foreach ($rows as $entry) {
                $dt = $entry['tx']->transaction_date ?? $entry['tx']->created_at;
                if ($dt === null) {
                    continue;
                }
                $k = $dt->toDateString();
                if (isset($buckets[$k])) {
                    $buckets[$k]['volume'] += (float) $entry['row']['amount'];
                    $buckets[$k]['count']++;
                }
            }

            return array_values(array_map(static fn (array $b): array => [
                'key' => $b['key'],
                'label' => $b['label'],
                'volume' => round((float) $b['volume'], 2),
                'count' => (int) $b['count'],
            ], $buckets));
        }

        if ($range === '30d') {
            // 10 clean 3-day buckets covering the last 30 days
            $start = $now->copy()->subDays(29)->startOfDay();
            $buckets = [];
            for ($b = 0; $b < 10; $b++) {
                $bStart = $start->copy()->addDays($b * 3);
                $buckets[$b] = [
                    'key' => $bStart->toDateString(),
                    'label' => $bStart->format('M j'),
                    'volume' => 0.0,
                    'count' => 0,
                ];
            }
            foreach ($rows as $entry) {
                $dt = $entry['tx']->transaction_date ?? $entry['tx']->created_at;
                if ($dt === null) {
                    continue;
                }
                $diffDays = (int) $start->diffInDays($dt->copy()->startOfDay(), false);
                if ($diffDays < 0 || $diffDays > 29) {
                    continue;
                }
                $idx = min(9, (int) floor($diffDays / 3));
                $buckets[$idx]['volume'] += (float) $entry['row']['amount'];
                $buckets[$idx]['count']++;
            }

            return array_values(array_map(static fn (array $b): array => [
                'key' => $b['key'],
                'label' => $b['label'],
                'volume' => round((float) $b['volume'], 2),
                'count' => (int) $b['count'],
            ], $buckets));
        }

        // 'term' or 'all': last 6 monthly buckets ending at current month
        $buckets = [];
        for ($i = 5; $i >= 0; $i--) {
            $m = $now->copy()->startOfMonth()->subMonths($i);
            $k = $m->format('Y-m');
            $buckets[$k] = [
                'key' => $k,
                'label' => $m->format('M'),
                'volume' => 0.0,
                'count' => 0,
            ];
        }
        foreach ($rows as $entry) {
            $dt = $entry['tx']->transaction_date ?? $entry['tx']->created_at;
            if ($dt === null) {
                continue;
            }
            $k = $dt->format('Y-m');
            if (isset($buckets[$k])) {
                $buckets[$k]['volume'] += (float) $entry['row']['amount'];
                $buckets[$k]['count']++;
            }
        }

        return array_values(array_map(static fn (array $b): array => [
            'key' => $b['key'],
            'label' => $b['label'],
            'volume' => round((float) $b['volume'], 2),
            'count' => (int) $b['count'],
        ], $buckets));
    }

    private function requireAdmin(Request $request): ?User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return null;
        }
        if (
            ($user->role?->isFinance() ?? false)
            || in_array($user->role, [
                UserRole::Developer,
                UserRole::SuperAdmin,
                UserRole::Admin,
                UserRole::President,
                UserRole::VicePresident,
            ], true)
            || $user->can('view_tuition_fees')
            || $user->can('manage_tuition_fees')
        ) {
            return $user;
        }

        return null;
    }

    private function forbidden(string $message = 'Administrator access is required.'): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => $message,
            'code' => 'FORBIDDEN',
        ], 403);
    }
}
