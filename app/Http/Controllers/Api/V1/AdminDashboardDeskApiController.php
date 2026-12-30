<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Dashboards\Contracts\Dashboard;
use App\Dashboards\DashboardContext;
use App\Dashboards\DashboardRegistry;
use App\Dashboards\Support\StatAggregates;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Department;
use App\Models\EnrollmentClassWaitlist;
use App\Models\GeneralSetting;
use App\Models\GradeRelease;
use App\Models\HelpTicket;
use App\Models\StudentCredentialRequest;
use App\Models\StudentDocumentRecord;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\StudentTuitionUpdateRequest;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\GeneralSettingsService;
use App\Services\GradeReleaseService;
use App\Services\ObservabilityToolsSettingsService;
use App\Services\OnlineUserPresenceService;
use App\Services\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\EnterpriseReporting\Services\ConsolidatedEnrollmentReport;
use Modules\Inventory\Models\InventoryBorrowing;
use Modules\Inventory\Models\InventoryProduct;
use Spatie\Activitylog\Models\Activity;
use Throwable;

final class AdminDashboardDeskApiController extends Controller
{
    /** @var list<string> */
    private const array SUPPORTED_RANGES = ['today', '7d', '30d', '90d', 'term', '12m'];

    /** @var list<UserRole> */
    private const array MONITORING_ROLES = [
        UserRole::Developer,
        UserRole::SuperAdmin,
        UserRole::Admin,
        UserRole::ITSupport,
    ];

    /** @var list<UserRole> */
    private const array CROSS_DEPARTMENT_ROLES = [
        UserRole::SuperAdmin,
        UserRole::Developer,
        UserRole::Admin,
        UserRole::President,
        UserRole::VicePresident,
        UserRole::Dean,
        UserRole::AssociateDean,
        UserRole::HRManager,
    ];

    public function __construct(
        private readonly DashboardRegistry $registry,
        private readonly TenantContext $tenantContext,
        private readonly GeneralSettingsService $settingsService,
        private readonly StatAggregates $statAggregates,
        private readonly OnlineUserPresenceService $presence,
        private readonly ObservabilityToolsSettingsService $observabilityTools,
        private readonly GradeReleaseService $gradeReleases,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->canAccessAdminPortal()) {
            return $this->forbiddenResponse('Administrative portal access is required.', 'ADMIN_ACCESS_REQUIRED');
        }

        $range = $this->resolveRangeKey($request);
        $context = $this->buildContext($request, $user, $range);
        $defaultDesk = $this->registry->defaultFor($user);

        return response()->json([
            'data' => [
                'default_desk_id' => $defaultDesk?->id(),
                'desks' => $this->registry->optionsFor($user),
                'context' => [
                    'school_id' => $context->school?->id,
                    'school_name' => $context->school?->name,
                    'school_year' => $context->schoolYear,
                    'semester' => $context->semester,
                    'period_label' => $context->periodLabel(),
                    'range' => $range,
                ],
            ],
        ]);
    }

    public function show(Request $request, string $desk): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->canAccessAdminPortal()) {
            return $this->forbiddenResponse('Administrative portal access is required.', 'ADMIN_ACCESS_REQUIRED');
        }

        $knownDeskIds = array_map(
            static fn (Dashboard $registered): string => $registered->id(),
            $this->registry->all(),
        );

        if (! in_array($desk, $knownDeskIds, true)) {
            return response()->json([
                'error' => true,
                'message' => 'Dashboard desk not found.',
                'code' => 'DESK_NOT_FOUND',
            ], 404);
        }

        $resolved = $this->registry->resolve($user, $desk);

        if (! $resolved instanceof Dashboard) {
            return $this->forbiddenResponse('You do not have permission to view this dashboard desk.', 'DESK_FORBIDDEN');
        }

        $range = $this->resolveRangeKey($request);
        $context = $this->buildContext($request, $user, $range);
        $snapshot = $this->loadDeskSnapshot($user, $resolved, $context);
        $payload = $snapshot['payload'];

        $data = [
            'id' => $resolved->id(),
            'title' => $resolved->title(),
            'description' => $resolved->description(),
            'period_label' => $context->periodLabel(),
            'range' => $range,
            'generated_at' => $snapshot['generated_at'],
            'scope' => $this->normalizeScope($payload['scope'] ?? null),
            'kpis' => $this->normalizeKpis(is_array($payload['kpis'] ?? null) ? $payload['kpis'] : []),
            'queues' => $this->normalizeQueues(is_array($payload['queues'] ?? null) ? $payload['queues'] : []),
            'trends' => $this->normalizeTrends(is_array($payload['trends'] ?? null) ? $payload['trends'] : []),
            'tables' => $this->normalizeTables(is_array($payload['tables'] ?? null) ? $payload['tables'] : []),
        ];

        $enrichments = array_intersect_key($payload, array_flip([
            'finance_snapshot', 'demographics', 'multi_campus', 'data_quality', 'grade_release', 'ecosystem_health',
        ]));

        return response()->json(['data' => [...$data, ...$enrichments]])
            ->setVary(['X-KoAkademy-School-Year', 'X-KoAkademy-Semester']);
    }

    public function monitoringOverview(Request $request): JsonResponse
    {
        $user = $request->user();

        if (
            ! $user instanceof User
            || ! $user->canAccessAdminPortal()
            || ! in_array($user->role, self::MONITORING_ROLES, true)
        ) {
            return $this->forbiddenResponse(
                'You do not have permission to view system monitoring telemetry.',
                'MONITORING_FORBIDDEN',
            );
        }

        $health = $this->buildEcosystemHealth($user);
        $health['open_tickets'] = $this->buildOpenTicketsList();

        return response()->json([
            'data' => $health,
        ]);
    }

    private function resolveRangeKey(Request $request): string
    {
        $requested = mb_strtolower(mb_trim((string) $request->query('range', '30d')));

        return in_array($requested, self::SUPPORTED_RANGES, true) ? $requested : '30d';
    }

    private function buildContext(Request $request, User $user, string $range): DashboardContext
    {
        $school = $this->tenantContext->getCurrentSchool();

        [$schoolYear, $semester] = DashboardContext::resolveApiPeriod($request, $this->settingsService);
        [$from, $to] = $this->resolveDateWindow($range, $schoolYear, $semester);
        $department = $this->resolveDepartment($request, $user);

        return new DashboardContext($school, $schoolYear, $semester, $from, $to, $department);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function resolveDateWindow(string $range, string $schoolYear, int $semester): array
    {
        $now = CarbonImmutable::now();
        $to = $now->endOfDay();

        if ($range === 'term') {
            $dates = $this->settingsService->getCurrentAcademicPeriodDates($schoolYear, $semester);
            if ($dates['starts_at'] !== null && $dates['ends_at'] !== null) {
                $start = $dates['starts_at'];

                return [$start, $dates['ends_at']->min($to)->max($start)];
            }
        }

        return match ($range) {
            'today' => [$now->startOfDay(), $to],
            '7d' => [$now->subDays(6)->startOfDay(), $to],
            '90d' => [$now->subDays(89)->startOfDay(), $to],
            'term' => [$now->startOfMonth()->subMonths(5)->startOfDay(), $to],
            '12m' => [$now->startOfMonth()->subMonths(11)->startOfDay(), $to],
            default => [$now->subDays(29)->startOfDay(), $to],
        };
    }

    private function resolveDepartment(Request $request, User $user): ?Department
    {
        $own = $this->ownDepartment($user);

        if (! in_array($user->role, self::CROSS_DEPARTMENT_ROLES, true)) {
            return $own;
        }

        $requested = $request->integer('department') ?: null;

        if ($requested === null) {
            return $own;
        }

        return Department::query()
            ->active()
            ->whereKey($requested)
            ->first();
    }

    private function ownDepartment(User $user): ?Department
    {
        $departmentId = $user->department_id;

        return is_int($departmentId) && $departmentId > 0
            ? Department::query()->whereKey($departmentId)->first()
            : null;
    }

    /** @return array{payload: array<string, mixed>, generated_at: string} */
    private function loadDeskSnapshot(User $user, Dashboard $resolved, DashboardContext $context): array
    {
        $enrich = fn (): array => match ($resolved->id()) {
            'executive' => [
                'finance_snapshot' => $this->buildFinanceSnapshot($context),
                'demographics' => $this->buildDemographics(),
                'multi_campus' => $this->buildMultiCampusRows($user, $context),
            ],
            'accounting' => ['finance_snapshot' => $this->buildFinanceSnapshot($context)],
            'registrar' => [
                'data_quality' => $this->buildDataQualitySummary($context),
                'demographics' => $this->buildDemographics(),
            ],
            'academic' => ['grade_release' => $this->buildGradeReleaseSummary($context)],
            'it-admin' => ['ecosystem_health' => $this->buildEcosystemHealth($user)],
            default => [],
        };

        try {
            return $this->registry->snapshotFor($user, $resolved, $context, $enrich);
        } catch (Throwable $exception) {
            if ($resolved->id() !== 'it-admin') {
                throw $exception;
            }

            return [
                'payload' => [...$this->safeItAdminPayload(), ...$enrich()],
                'generated_at' => now()->toIso8601String(),
            ];
        }
    }

    /**
     * Fallback IT & Support payload when optional Inventory module tables are unavailable.
     *
     * @return array<string, mixed>
     */
    private function safeItAdminPayload(): array
    {
        $openTickets = $this->countOpenTickets();
        $assets = $this->countInventoryProducts();
        $overdue = $this->countOverdueBorrowings();

        return [
            'kpis' => [
                [
                    'label' => 'Open Tickets',
                    'value' => $openTickets,
                    'description' => 'Help requests awaiting resolution.',
                    'tone' => $openTickets > 0 ? 'warning' : 'success',
                    'format' => 'number',
                ],
                [
                    'label' => 'Tracked Assets',
                    'value' => $assets,
                    'description' => 'Inventory products under management.',
                    'tone' => 'neutral',
                    'format' => 'number',
                ],
                [
                    'label' => 'Overdue Borrowings',
                    'value' => $overdue,
                    'description' => 'Items past their expected return date.',
                    'tone' => $overdue > 0 ? 'warning' : 'success',
                    'format' => 'number',
                ],
            ],
            'queues' => [
                [
                    'id' => 'open-tickets',
                    'title' => 'Open support tickets',
                    'description' => 'Help requests not yet closed.',
                    'count' => $openTickets,
                    'severity' => $openTickets > 0 ? 'warning' : 'success',
                    'href' => '/administrators/help-tickets',
                    'icon' => 'help',
                ],
                [
                    'id' => 'overdue-borrowings',
                    'title' => 'Overdue asset borrowings',
                    'description' => 'Borrowed items past their return date.',
                    'count' => $overdue,
                    'severity' => $overdue > 0 ? 'warning' : 'success',
                    'href' => '/administrators/inventory',
                    'icon' => 'tools',
                ],
            ],
            'trends' => [],
            'tables' => [],
        ];
    }

    /**
     * @return array{id: int, name: string, code: string}|null
     */
    private function normalizeScope(mixed $scope): ?array
    {
        if (! is_array($scope)) {
            return null;
        }

        return [
            'id' => (int) ($scope['id'] ?? 0),
            'name' => (string) ($scope['name'] ?? ''),
            'code' => (string) ($scope['code'] ?? ''),
        ];
    }

    /**
     * @param  array<int, mixed>  $kpis
     * @return list<array{label: string, value: float|int|string, display_value: string, description: string, tone: string, format: string, delta_percent: float|null}>
     */
    private function normalizeKpis(array $kpis): array
    {
        $currencySymbol = $this->currencySymbol();
        $normalized = [];

        foreach ($kpis as $kpi) {
            if (! is_array($kpi)) {
                continue;
            }

            $format = (string) ($kpi['format'] ?? 'number');
            $rawValue = $kpi['value'] ?? 0;

            if ($rawValue instanceof BackedEnum) {
                $rawValue = $rawValue->value;
            }

            [$value, $displayValue] = $this->formatKpiValue($rawValue, $format, $currencySymbol);

            $delta = $kpi['delta_percent'] ?? null;

            $normalized[] = [
                'label' => (string) ($kpi['label'] ?? ''),
                'value' => $value,
                'display_value' => isset($kpi['display_value']) && is_string($kpi['display_value']) && $kpi['display_value'] !== ''
                    ? $kpi['display_value']
                    : $displayValue,
                'description' => (string) ($kpi['description'] ?? ''),
                'tone' => (string) ($kpi['tone'] ?? 'neutral'),
                'format' => $format,
                'delta_percent' => is_numeric($delta) ? round((float) $delta, 1) : null,
            ];
        }

        return $normalized;
    }

    /**
     * @return array{0: float|int|string, 1: string}
     */
    private function formatKpiValue(mixed $rawValue, string $format, string $currencySymbol): array
    {
        if ($format === 'percent') {
            if (is_string($rawValue) && preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*%?\s*$/', $rawValue, $matches) === 1) {
                $numeric = round((float) $matches[1], 1);

                return [$numeric, sprintf('%.1f%%', $numeric)];
            }

            if (is_numeric($rawValue)) {
                $numeric = round((float) $rawValue, 1);

                return [$numeric, sprintf('%.1f%%', $numeric)];
            }

            $text = (string) $rawValue;

            return [$text, $text];
        }

        if ($format === 'currency' && is_numeric($rawValue)) {
            $numeric = round((float) $rawValue, 2);

            return [$numeric, $currencySymbol.number_format($numeric, 2)];
        }

        if (is_int($rawValue)) {
            return [$rawValue, number_format($rawValue)];
        }

        if (is_float($rawValue)) {
            $rounded = round($rawValue, 2);

            return [$rounded, number_format($rounded, fmod($rounded, 1.0) === 0.0 ? 0 : 2)];
        }

        if (is_numeric($rawValue)) {
            $stringRaw = (string) $rawValue;
            if (str_contains($stringRaw, '.')) {
                $floatVal = round((float) $stringRaw, 2);

                return [$floatVal, number_format($floatVal, fmod($floatVal, 1.0) === 0.0 ? 0 : 2)];
            }

            $intVal = (int) $stringRaw;

            return [$intVal, number_format($intVal)];
        }

        $text = (string) $rawValue;

        return [$text, $text];
    }

    /**
     * @param  array<int, mixed>  $queues
     * @return list<array{id: string, title: string, description: string, count: int, severity: string, desktop_route: string, href: string, icon: string}>
     */
    private function normalizeQueues(array $queues): array
    {
        $normalized = [];

        foreach ($queues as $queue) {
            if (! is_array($queue)) {
                continue;
            }

            $id = (string) ($queue['id'] ?? '');
            $href = (string) ($queue['href'] ?? '');

            $normalized[] = [
                'id' => $id,
                'title' => (string) ($queue['title'] ?? ''),
                'description' => (string) ($queue['description'] ?? ''),
                'count' => (int) ($queue['count'] ?? 0),
                'severity' => (string) ($queue['severity'] ?? 'info'),
                'desktop_route' => $this->mapDesktopRoute($href, $id),
                'href' => $href,
                'icon' => (string) ($queue['icon'] ?? 'alert-circle'),
            ];
        }

        return $normalized;
    }

    private function mapDesktopRoute(string $href, string $queueId): string
    {
        $path = mb_strtolower($href);
        $id = mb_strtolower($queueId);

        return match (true) {
            str_contains($path, '/students/documents') || str_contains($id, 'document') => 'students.documents',
            str_contains($path, '/enrollments') || str_contains($id, 'enrollment') || str_contains($id, 'applicant') || str_contains($id, 'pending-review') => 'enrollments',
            str_contains($path, '/finance') || str_contains($path, '/cashier') || str_contains($path, '/tuition') || str_contains($id, 'balance') => 'finance',
            str_contains($path, '/students') || str_contains($id, 'clearance') => 'students',
            str_contains($path, '/classes') || str_contains($path, '/courses') || str_contains($path, '/schedules') || str_contains($path, '/grades') || str_contains($path, '/faculties') => 'academics',
            str_contains($path, '/departments') || str_contains($path, '/help-tickets') || str_contains($path, '/inventory') || str_contains($path, '/users') || str_contains($path, '/settings') => 'administration',
            default => 'overview',
        };
    }

    /**
     * @param  array<int, mixed>  $trends
     * @return list<array{id: string, title: string, description: string, value_key: string, format: string, points: list<array{date: string, label: string, value: float, secondary_value: float|null}>}>
     */
    private function normalizeTrends(array $trends): array
    {
        $normalized = [];

        foreach ($trends as $trend) {
            if (! is_array($trend)) {
                continue;
            }

            $id = (string) ($trend['id'] ?? '');
            $rawPoints = is_array($trend['points'] ?? null)
                ? $trend['points']
                : (is_array($trend['data'] ?? null) ? $trend['data'] : []);

            $valueKey = $this->resolveTrendValueKey($trend, $rawPoints, $id);
            $format = isset($trend['format']) && is_string($trend['format'])
                ? $trend['format']
                : ($valueKey === 'total' || str_contains($id, 'collection') || str_contains($id, 'revenue') ? 'currency' : 'number');

            $points = [];
            foreach ($rawPoints as $point) {
                if (! is_array($point)) {
                    continue;
                }

                $date = (string) ($point['date'] ?? '');
                $label = (string) ($point['label'] ?? $date);
                $value = isset($point[$valueKey]) && is_numeric($point[$valueKey])
                    ? round((float) $point[$valueKey], 2)
                    : 0.0;

                $secondary = null;
                foreach (['secondary_value', 'transactions', 'count'] as $secondaryKey) {
                    if ($secondaryKey !== $valueKey && isset($point[$secondaryKey]) && is_numeric($point[$secondaryKey])) {
                        $secondary = round((float) $point[$secondaryKey], 2);
                        break;
                    }
                }

                $points[] = [
                    'date' => $date,
                    'label' => $label,
                    'value' => $value,
                    'secondary_value' => $secondary,
                ];
            }

            $normalized[] = [
                'id' => $id,
                'title' => (string) ($trend['title'] ?? ''),
                'description' => (string) ($trend['description'] ?? ''),
                'value_key' => $valueKey,
                'format' => $format,
                'points' => $points,
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $trend
     * @param  array<int, mixed>  $points
     */
    private function resolveTrendValueKey(array $trend, array $points, string $trendId): string
    {
        if (isset($trend['value_key']) && is_string($trend['value_key']) && $trend['value_key'] !== '') {
            return $trend['value_key'];
        }

        $firstPoint = $points[0] ?? null;
        if (is_array($firstPoint)) {
            foreach (['value', 'total', 'enrollments', 'count', 'amount'] as $candidate) {
                if (array_key_exists($candidate, $firstPoint)) {
                    return $candidate;
                }
            }

            foreach ($firstPoint as $key => $val) {
                if (! in_array($key, ['date', 'label'], true) && is_numeric($val)) {
                    return (string) $key;
                }
            }
        }

        return str_contains($trendId, 'collection') || str_contains($trendId, 'revenue') ? 'total' : 'value';
    }

    /**
     * @param  array<int, mixed>  $tables
     * @return list<array{id: string, title: string, description: string, columns: list<array{key: string, label: string, align: string, format: string}>, rows: list<array<string, string>>}>
     */
    private function normalizeTables(array $tables): array
    {
        $normalized = [];

        foreach ($tables as $table) {
            if (! is_array($table)) {
                continue;
            }

            $rawColumns = is_array($table['columns'] ?? null) ? $table['columns'] : [];
            $columns = [];
            $columnFormats = [];

            foreach ($rawColumns as $column) {
                if (! is_array($column)) {
                    continue;
                }

                $key = (string) ($column['key'] ?? '');
                $align = (string) ($column['align'] ?? 'start');
                $format = isset($column['format']) && is_string($column['format'])
                    ? $column['format']
                    : $this->inferColumnFormat($key, $align);

                $columnFormats[$key] = $format;
                $columns[] = [
                    'key' => $key,
                    'label' => (string) ($column['label'] ?? Str::headline($key)),
                    'align' => $align,
                    'format' => $format,
                ];
            }

            $rawRows = is_array($table['rows'] ?? null) ? $table['rows'] : [];
            $rows = [];

            foreach ($rawRows as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $stringRow = [];
                foreach ($row as $cellKey => $cellValue) {
                    $key = (string) $cellKey;
                    $stringRow[$key] = $this->stringifyCell($cellValue, $columnFormats[$key] ?? 'text');
                }

                $rows[] = $stringRow;
            }

            $normalized[] = [
                'id' => (string) ($table['id'] ?? ''),
                'title' => (string) ($table['title'] ?? ''),
                'description' => (string) ($table['description'] ?? ''),
                'columns' => $columns,
                'rows' => $rows,
            ];
        }

        return $normalized;
    }

    private function inferColumnFormat(string $key, string $align): string
    {
        $lower = mb_strtolower($key);

        if (in_array($lower, ['total', 'amount', 'balance', 'paid', 'revenue', 'tuition'], true)) {
            return 'currency';
        }

        if (str_contains($lower, 'rate') || str_contains($lower, 'percent')) {
            return 'percent';
        }

        if (
            $align === 'end'
            || in_array($lower, ['count', 'faculty', 'courses', 'students', 'classes', 'staff', 'transactions'], true)
        ) {
            return 'number';
        }

        return 'text';
    }

    private function stringifyCell(mixed $value, string $format): string
    {
        if ($value === null) {
            return '';
        }

        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($format === 'currency' && is_numeric($value)) {
            return number_format((float) $value, 2, '.', '');
        }

        if (is_float($value)) {
            return fmod($value, 1.0) === 0.0
                ? (string) (int) $value
                : mb_rtrim(mb_rtrim(number_format($value, 2, '.', ''), '0'), '.');
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        $encoded = json_encode($value);

        return is_string($encoded) ? $encoded : '';
    }

    /**
     * @return array{
     *     total_revenue: float,
     *     total_collectibles: float,
     *     total_assessed: float,
     *     collection_rate: float,
     *     fully_paid_count: int,
     *     outstanding_count: int,
     *     today_collection: float,
     *     today_transactions: int,
     *     prior_arrears_total: float,
     *     prior_arrears_count: int,
     *     pending_tuition_requests_count: int
     * }
     */
    private function buildFinanceSnapshot(DashboardContext $context): array
    {
        $snapshot = $this->safeCall(
            fn (): array => $this->statAggregates->financeSnapshot(
                $context->schoolYear,
                $context->semester,
                $context->school,
            ),
            [],
        );

        $schoolId = $context->school?->id;
        $yearVariants = $this->schoolYearVariants($context->schoolYear);

        $priorArrearsTotal = 0.0;
        $priorArrearsCount = 0;

        try {
            if (Schema::hasTable('student_tuition')) {
                $hasTerminalOutcome = Schema::hasColumn('student_enrollment', 'terminal_outcome');

                $priorQuery = StudentTuition::query()
                    ->where('total_balance', '>', 0)
                    ->where(static function ($query): void {
                        $query->whereNull('status')
                            ->orWhereRaw("LOWER(status) NOT IN ('cancelled', 'canceled', 'void', 'rejected')");
                    })
                    ->where(static function ($query) use ($yearVariants, $context): void {
                        $query->whereNull('school_year')
                            ->orWhereNotIn('school_year', $yearVariants)
                            ->orWhereNull('semester')
                            ->orWhere('semester', '!=', $context->semester);
                    })
                    ->where(static function ($query) use ($hasTerminalOutcome): void {
                        $query->whereNull('enrollment_id')
                            ->orWhereHas('enrollment', static function ($enrollment) use ($hasTerminalOutcome): void {
                                $enrollment->where(static function ($statusQuery): void {
                                    $statusQuery->whereNull('status')
                                        ->orWhereRaw("LOWER(status) NOT IN ('cancelled', 'canceled', 'rejected')");
                                });

                                if ($hasTerminalOutcome) {
                                    $enrollment->where(static function ($outcomeQuery): void {
                                        $outcomeQuery->whereNull('terminal_outcome')
                                            ->orWhereRaw("LOWER(terminal_outcome) NOT IN ('cancelled', 'canceled', 'rejected')");
                                    });
                                }
                            });
                    })
                    ->when($schoolId !== null, static function ($query) use ($schoolId): void {
                        $query->where(static function ($tenantQuery) use ($schoolId): void {
                            $tenantQuery->whereHas('enrollment', static fn ($enrollment) => $enrollment->where('school_id', $schoolId))
                                ->orWhere(static function ($studentScoped) use ($schoolId): void {
                                    $studentScoped->whereNull('enrollment_id')
                                        ->whereHas('student', static fn ($student) => $student->where('school_id', $schoolId));
                                });
                        });
                    });

                $priorArrearsTotal = round((float) (clone $priorQuery)->sum('total_balance'), 2);
                $priorArrearsCount = (int) (clone $priorQuery)->count();
            }
        } catch (Throwable) {
            $priorArrearsTotal = 0.0;
            $priorArrearsCount = 0;
        }

        $pendingTuitionRequestsCount = $this->safeCall(static function () use ($schoolId): int {
            if (! Schema::hasTable('student_tuition_update_requests')) {
                return 0;
            }

            return StudentTuitionUpdateRequest::query()
                ->open()
                ->when($schoolId !== null, static function ($query) use ($schoolId): void {
                    $query->where(static function ($tenantQuery) use ($schoolId): void {
                        $tenantQuery->whereHas('student', static fn ($student) => $student->where('school_id', $schoolId))
                            ->orWhereHas('enrollment', static fn ($enrollment) => $enrollment->where('school_id', $schoolId));
                    });
                })
                ->count();
        }, 0);

        return [
            'total_revenue' => round((float) ($snapshot['total_revenue'] ?? 0.0), 2),
            'total_collectibles' => round((float) ($snapshot['total_collectibles'] ?? 0.0), 2),
            'total_assessed' => round((float) ($snapshot['total_assessed'] ?? 0.0), 2),
            'collection_rate' => round((float) ($snapshot['collection_rate'] ?? 0.0), 1),
            'fully_paid_count' => (int) ($snapshot['fully_paid_count'] ?? 0),
            'outstanding_count' => (int) ($snapshot['outstanding_count'] ?? 0),
            'today_collection' => round((float) ($snapshot['today_collection'] ?? 0.0), 2),
            'today_transactions' => (int) ($snapshot['today_transactions'] ?? 0),
            'prior_arrears_total' => $priorArrearsTotal,
            'prior_arrears_count' => $priorArrearsCount,
            'pending_tuition_requests_count' => $pendingTuitionRequestsCount,
        ];
    }

    /**
     * @return list<array{label: string, count: int, percent: float}>
     */
    private function buildDemographics(): array
    {
        return $this->safeCall(function (): array {
            $stats = $this->statAggregates->studentStats();
            $totalStudents = (int) ($stats->total ?? 0);

            return array_values(array_map(
                static fn (array $entry): array => [
                    'label' => (string) ($entry['label'] ?? 'Unknown'),
                    'count' => (int) ($entry['count'] ?? 0),
                    'percent' => round((float) ($entry['percentage'] ?? 0.0), 1),
                ],
                $this->statAggregates->studentTypeDistribution($stats, $totalStudents),
            ));
        }, []);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildMultiCampusRows(User $user, DashboardContext $context): array
    {
        if (! $this->tenantContext->canAccessAllOrganizations()) {
            return [];
        }

        if (! class_exists(ConsolidatedEnrollmentReport::class)) {
            return [];
        }

        return $this->safeCall(function () use ($user, $context): array {
            /** @var ConsolidatedEnrollmentReport $report */
            $report = app(ConsolidatedEnrollmentReport::class);
            $schools = $report->availableSchools($user);

            if ($schools->count() <= 1) {
                return [];
            }

            $schoolIds = $schools->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->values()
                ->all();

            $generated = $report->generate($user, $schoolIds, $context->schoolYear, $context->semester);

            return is_array($generated['rows'] ?? null) ? array_values($generated['rows']) : [];
        }, []);
    }

    /**
     * @return array{
     *     total_records: int,
     *     score_percent: float,
     *     missing_sex_count: int,
     *     unclassified_intake_count: int,
     *     pending_documents_count: int,
     *     pending_credentials_count: int,
     *     issues: list<array{key: string, label: string, count: int, severity: string, desktop_route: string}>
     * }
     */
    private function buildDataQualitySummary(DashboardContext $context): array
    {
        $schoolId = $context->school?->id;

        $totalRecords = 0;
        $missingSexCount = 0;
        $unclassifiedIntakeCount = 0;

        try {
            $termEnrollments = StudentEnrollment::query()
                ->forAcademicPeriod($context->schoolYear, $context->semester)
                ->when($schoolId !== null, static fn ($query) => $query->where('student_enrollment.school_id', $schoolId));

            $totalRecords = (clone $termEnrollments)->count();

            if ($totalRecords > 0) {
                $missingSexCount = (clone $termEnrollments)
                    ->leftJoin('students', static function ($join): void {
                        $join->on('student_enrollment.student_id', '=', 'students.id')
                            ->whereRaw('(students.school_id = student_enrollment.school_id OR (students.school_id IS NULL AND student_enrollment.school_id IS NULL))');
                    })
                    ->where(static function ($query): void {
                        $query->whereNull('students.gender')
                            ->orWhereRaw("TRIM(COALESCE(students.gender, '')) = ''");
                    })
                    ->count();

                if (Schema::hasColumn('student_enrollment', 'intake_category')) {
                    $unclassifiedIntakeCount = (clone $termEnrollments)
                        ->where('student_enrollment.academic_year', 1)
                        ->whereNull('student_enrollment.intake_category')
                        ->count();
                }
            }
        } catch (Throwable) {
            $totalRecords = 0;
            $missingSexCount = 0;
            $unclassifiedIntakeCount = 0;
        }

        $pendingDocumentsCount = $this->safeCall(static function () use ($schoolId): int {
            if (! Schema::hasTable('student_document_records')) {
                return 0;
            }

            return StudentDocumentRecord::query()
                ->where('status', StudentDocumentRecord::StatusPendingReview)
                ->when($schoolId !== null, static fn ($query) => $query->where('school_id', $schoolId))
                ->count();
        }, 0);

        $pendingCredentialsCount = $this->safeCall(static function () use ($schoolId): int {
            if (! Schema::hasTable('student_credential_requests')) {
                return 0;
            }

            return StudentCredentialRequest::query()
                ->open()
                ->when($schoolId !== null, static fn ($query) => $query->where('school_id', $schoolId))
                ->count();
        }, 0);

        $recordDefects = $missingSexCount + $unclassifiedIntakeCount;
        $scorePercent = $totalRecords > 0
            ? round(max(0.0, min(100.0, (1.0 - ($recordDefects / $totalRecords)) * 100.0)), 1)
            : 100.0;

        $issues = [];
        if ($missingSexCount > 0) {
            $issues[] = [
                'key' => 'missing_sex',
                'label' => 'Student profiles missing sex/gender classification',
                'count' => $missingSexCount,
                'severity' => 'warning',
                'desktop_route' => 'students',
            ];
        }
        if ($unclassifiedIntakeCount > 0) {
            $issues[] = [
                'key' => 'unclassified_intake',
                'label' => 'First-year enrollments missing intake classification',
                'count' => $unclassifiedIntakeCount,
                'severity' => 'warning',
                'desktop_route' => 'enrollments',
            ];
        }
        if ($pendingDocumentsCount > 0) {
            $issues[] = [
                'key' => 'pending_documents',
                'label' => 'Uploaded student documents awaiting verification',
                'count' => $pendingDocumentsCount,
                'severity' => 'warning',
                'desktop_route' => 'students.documents',
            ];
        }
        if ($pendingCredentialsCount > 0) {
            $issues[] = [
                'key' => 'pending_credentials',
                'label' => 'Open credential requests awaiting processing',
                'count' => $pendingCredentialsCount,
                'severity' => 'info',
                'desktop_route' => 'students',
            ];
        }

        return [
            'total_records' => $totalRecords,
            'score_percent' => $scorePercent,
            'missing_sex_count' => $missingSexCount,
            'unclassified_intake_count' => $unclassifiedIntakeCount,
            'pending_documents_count' => $pendingDocumentsCount,
            'pending_credentials_count' => $pendingCredentialsCount,
            'issues' => $issues,
        ];
    }

    /**
     * @return array{
     *     total_classes: int,
     *     published: int,
     *     in_progress: int,
     *     unstarted: int,
     *     waitlisted_count: int
     * }
     */
    private function buildGradeReleaseSummary(DashboardContext $context): array
    {
        $schoolId = $context->school?->id;
        $yearVariants = $this->schoolYearVariants($context->schoolYear);

        $totalClasses = 0;
        $published = 0;
        $inProgress = 0;
        $unstarted = 0;

        try {
            $classes = Classes::query()
                ->forAcademicPeriod($context->schoolYear, $context->semester)
                ->when($schoolId !== null, static fn ($query) => $query->where('classes.school_id', $schoolId))
                ->when($context->department instanceof Department, static fn ($query) => $query->whereHas(
                    'Faculty',
                    static fn ($faculty) => $faculty->where('department_id', $context->department->id),
                ))
                ->get(['id', 'school_id', 'school_year', 'semester']);

            $totalClasses = $classes->count();

            if ($totalClasses > 0) {
                $classIds = $classes->pluck('id')->all();

                $rostersByClass = ClassEnrollment::query()
                    ->activeForNotices()
                    ->whereIn('class_id', $classIds)
                    ->whereNotNull('student_id')
                    ->when($schoolId !== null, static fn ($query) => $query->where('class_enrollments.school_id', $schoolId))
                    ->get(['class_id', 'student_id', 'is_grades_finalized', 'is_grades_verified'])
                    ->groupBy('class_id');

                $attemptsByClass = SubjectEnrollment::query()
                    ->whereIn('class_id', $classIds)
                    ->whereIn('school_year', $yearVariants)
                    ->where('semester', $context->semester)
                    ->when($schoolId !== null, static fn ($query) => $query->where('school_id', $schoolId))
                    ->orderByDesc('id')
                    ->get(['id', 'class_id', 'student_id', 'subject_id', 'grade', 'grade_symbol'])
                    ->groupBy('class_id');

                $requiresPublish = $this->safeCall(fn (): bool => $this->gradeReleases->requiresPublish(), false);

                $releasesByStudent = collect();
                if ($requiresPublish && Schema::hasTable('grade_releases')) {
                    $studentIds = $rostersByClass
                        ->flatten(1)
                        ->pluck('student_id')
                        ->filter()
                        ->unique()
                        ->values()
                        ->all();

                    if ($studentIds !== []) {
                        $releasesByStudent = GradeRelease::query()
                            ->whereIn('student_id', $studentIds)
                            ->whereIn('school_year', $yearVariants)
                            ->where('semester', $context->semester)
                            ->whereNotNull('published_at')
                            ->orderBy('updated_at')
                            ->orderBy('id')
                            ->get(['student_id', 'snapshot', 'published_at'])
                            ->keyBy('student_id');
                    }
                }

                foreach ($classes as $class) {
                    $rosterRows = $rostersByClass->get($class->id, collect())->groupBy('student_id');
                    $enrolledCount = $rosterRows->count();

                    if ($enrolledCount === 0) {
                        $unstarted++;

                        continue;
                    }

                    $classAttempts = $attemptsByClass->get($class->id, collect())->groupBy('student_id');
                    $gradedCount = 0;
                    $publishedCount = 0;
                    $finalizedCount = 0;

                    foreach ($rosterRows as $studentId => $studentRosterRows) {
                        $isFinalized = $studentRosterRows->contains('is_grades_finalized', true);
                        if ($isFinalized) {
                            $finalizedCount++;
                        }

                        $attempts = $classAttempts->get($studentId, collect());
                        if ($attempts->isEmpty()) {
                            if ($isFinalized) {
                                $gradedCount++;
                                if (! $requiresPublish) {
                                    $publishedCount++;
                                }
                            }

                            continue;
                        }

                        $latest = $attempts->unique(
                            static fn (SubjectEnrollment $row): string => $row->subject_id !== null
                                ? (string) $row->subject_id
                                : 'attempt:'.$row->id,
                        );

                        $hasAllGrades = $latest->every(
                            static fn (SubjectEnrollment $row): bool => $row->grade !== null || $row->grade_symbol !== null,
                        );

                        if ($hasAllGrades) {
                            $gradedCount++;
                        }

                        if (! $requiresPublish) {
                            if ($hasAllGrades) {
                                $publishedCount++;
                            }
                        } else {
                            $release = $releasesByStudent->get($studentId);
                            if (
                                $release instanceof GradeRelease
                                && $release->published_at !== null
                                && $latest->every(static function (SubjectEnrollment $row) use ($release): bool {
                                    $snap = $release->snapshot['subjects'][(string) $row->id] ?? null;

                                    return is_array($snap) && (($snap['grade'] ?? null) !== null || ($snap['grade_symbol'] ?? null) !== null);
                                })
                            ) {
                                $publishedCount++;
                            }
                        }
                    }

                    if ($publishedCount >= $enrolledCount) {
                        $published++;
                    } elseif ($gradedCount > 0 || $publishedCount > 0 || $finalizedCount > 0) {
                        $inProgress++;
                    } else {
                        $unstarted++;
                    }
                }
            }
        } catch (Throwable) {
            $totalClasses = 0;
            $published = 0;
            $inProgress = 0;
            $unstarted = 0;
        }

        $waitlistedCount = $this->safeCall(static function () use ($yearVariants, $context, $schoolId): int {
            if (! Schema::hasTable('enrollment_class_waitlists')) {
                return 0;
            }

            $query = EnrollmentClassWaitlist::query()
                ->waiting()
                ->whereIn('school_year', $yearVariants)
                ->where('semester', $context->semester)
                ->when($schoolId !== null, static fn ($q) => $q->where('school_id', $schoolId));

            if ($context->department instanceof Department) {
                $departmentId = $context->department->id;
                $query->where(static function ($nested) use ($departmentId): void {
                    $nested->whereHas('preferredClass.Faculty', static fn ($faculty) => $faculty->where('department_id', $departmentId))
                        ->orWhereHas('enrollment.course', static fn ($course) => $course->where('department_id', $departmentId));
                });
            }

            return $query->count();
        }, 0);

        return [
            'total_classes' => $totalClasses,
            'published' => $published,
            'in_progress' => $inProgress,
            'unstarted' => $unstarted,
            'waitlisted_count' => $waitlistedCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildEcosystemHealth(User $user): array
    {
        $liveSnapshot = $this->safeCall(fn (): array => $this->presence->livePresenceSnapshot(30), []);
        $usage7d = $this->safeCall(fn (): array => $this->presence->popularitySummary(7), []);

        $pendingJobs = $this->safeCall(
            static fn (): int => Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0,
            0,
        );
        $failedJobs = $this->safeCall(
            static fn (): int => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
            0,
        );

        $diskUsedPercent = 0;
        $diskTotalGb = 0.0;
        $diskUsedGb = 0.0;
        $diskFreeGb = 0.0;
        try {
            $totalDisk = @disk_total_space(base_path());
            $freeDisk = @disk_free_space(base_path());
            if (is_numeric($totalDisk) && $totalDisk > 0 && is_numeric($freeDisk)) {
                $usedBytes = max(0.0, (float) $totalDisk - (float) $freeDisk);
                $diskUsedPercent = (int) round(($usedBytes / (float) $totalDisk) * 100);
                $diskTotalGb = round((float) $totalDisk / (1024 ** 3), 1);
                $diskFreeGb = round((float) $freeDisk / (1024 ** 3), 1);
                $diskUsedGb = round($usedBytes / (1024 ** 3), 1);
            }
        } catch (Throwable) {
            $diskUsedPercent = 0;
        }

        $platformUsage7d = [
            [
                'platform' => 'Web',
                'count' => (int) ($usage7d['web_users'] ?? 0),
                'percent' => (float) ($usage7d['web_share_percent'] ?? 0),
            ],
            [
                'platform' => 'Mobile',
                'count' => (int) ($usage7d['mobile_users'] ?? 0),
                'percent' => (float) ($usage7d['mobile_share_percent'] ?? 0),
            ],
            [
                'platform' => 'Desktop',
                'count' => (int) ($usage7d['desktop_users'] ?? 0),
                'percent' => (float) ($usage7d['desktop_share_percent'] ?? 0),
            ],
        ];

        $platformTrend7d = array_values(array_map(
            static fn (array $pt): array => [
                'date' => (string) ($pt['date'] ?? ''),
                'label' => (string) ($pt['label'] ?? ''),
                'web' => (int) ($pt['web'] ?? 0),
                'mobile' => (int) ($pt['mobile'] ?? 0),
                'desktop' => (int) ($pt['desktop'] ?? 0),
            ],
            is_array($usage7d['daily_trend'] ?? null) ? $usage7d['daily_trend'] : [],
        ));

        $activity7d = $this->buildActivitySeries7d();
        $observabilityTools = $this->buildObservabilityTools($user);
        $recentAuditEvents = $this->buildRecentAuditEvents();
        $featureToggles = $this->buildFeatureToggles();
        $recentFailedJobs = $this->buildRecentFailedJobs();
        $securityPosture = $this->buildSecurityPosture();

        return [
            'online_total' => (int) ($liveSnapshot['online_total'] ?? 0),
            'online_web' => (int) ($liveSnapshot['online_web'] ?? 0),
            'online_mobile' => (int) ($liveSnapshot['online_mobile'] ?? 0),
            'online_desktop' => (int) ($liveSnapshot['online_desktop'] ?? 0),
            'online_both' => (int) ($liveSnapshot['online_both'] ?? 0),
            'online_window_minutes' => (int) ($liveSnapshot['window_minutes'] ?? 15),
            'online_students' => (int) ($liveSnapshot['online_students'] ?? 0),
            'online_faculty' => (int) ($liveSnapshot['online_faculty'] ?? 0),
            'online_admins' => (int) ($liveSnapshot['online_admins'] ?? 0),
            'pending_jobs' => $pendingJobs,
            'failed_jobs' => $failedJobs,
            'disk_used_percent' => $diskUsedPercent,
            'platform_usage_7d' => $platformUsage7d,
            'platform_trend_7d' => $platformTrend7d,
            'activity_7d' => $activity7d,
            'web_current_version' => (string) ($liveSnapshot['web_current_version'] ?? ''),
            'latest_mobile_version' => (string) ($liveSnapshot['latest_mobile_version'] ?? ''),
            'latest_desktop_version' => (string) ($liveSnapshot['latest_desktop_version'] ?? ''),
            'online_web_versions' => is_array($liveSnapshot['online_web_versions'] ?? null) ? $liveSnapshot['online_web_versions'] : [],
            'online_app_versions' => is_array($liveSnapshot['online_app_versions'] ?? null) ? $liveSnapshot['online_app_versions'] : [],
            'online_desktop_versions' => is_array($liveSnapshot['online_desktop_versions'] ?? null) ? $liveSnapshot['online_desktop_versions'] : [],
            'online_users' => is_array($liveSnapshot['online_users'] ?? null) ? $liveSnapshot['online_users'] : [],
            'runtime' => [
                'php_version' => PHP_VERSION,
                'laravel_version' => app()->version(),
                'environment' => (string) config('app.env', 'production'),
                'db_driver' => (string) config('database.default', 'mysql'),
                'cache_driver' => (string) config('cache.default', 'file'),
                'queue_driver' => (string) config('queue.default', 'sync'),
                'session_driver' => (string) config('session.driver', 'database'),
                'broadcast_driver' => (string) config('broadcasting.default', 'null'),
                'memory_mb' => (int) round(memory_get_usage(true) / (1024 * 1024)),
                'disk_total_gb' => $diskTotalGb,
                'disk_used_gb' => $diskUsedGb,
                'disk_free_gb' => $diskFreeGb,
                'refreshed_at' => now()->toIso8601String(),
            ],
            'security_posture' => $securityPosture,
            'recent_failed_jobs' => $recentFailedJobs,
            'observability_tools' => $observabilityTools,
            'recent_audit_events' => $recentAuditEvents,
            'feature_toggles' => $featureToggles,
            'open_tickets_count' => $this->countOpenTickets(),
            'overdue_borrowings_count' => $this->countOverdueBorrowings(),
        ];
    }

    /**
     * @return array{total_users: int, active_tokens_count: int, mfa_enabled_users: int, mfa_adoption_percent: int, suspended_users: int}
     */
    private function buildSecurityPosture(): array
    {
        return $this->safeCall(static function (): array {
            $totalUsers = User::query()->count();
            $suspendedUsers = Schema::hasColumn('users', 'suspended_at')
                ? User::query()->whereNotNull('suspended_at')->count()
                : 0;
            $activeTokens = Schema::hasTable('personal_access_tokens')
                ? DB::table('personal_access_tokens')
                    ->where(static function ($q): void {
                        $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                    })
                    ->count()
                : 0;

            $mfaEnabled = 0;
            if (Schema::hasColumn('users', 'app_authentication_secret')) {
                $mfaQuery = User::query()->where(static function ($q): void {
                    $q->whereNotNull('app_authentication_secret');
                    if (Schema::hasColumn('users', 'has_email_authentication')) {
                        $q->orWhere('has_email_authentication', true);
                    }
                });
                $mfaEnabled = $mfaQuery->count();
            }

            $activeAccounts = max(0, $totalUsers - $suspendedUsers);
            $mfaPercent = $activeAccounts > 0 ? (int) round(($mfaEnabled / $activeAccounts) * 100) : 0;

            return [
                'total_users' => $totalUsers,
                'active_tokens_count' => $activeTokens,
                'mfa_enabled_users' => $mfaEnabled,
                'mfa_adoption_percent' => min(100, $mfaPercent),
                'suspended_users' => $suspendedUsers,
            ];
        }, [
            'total_users' => 0,
            'active_tokens_count' => 0,
            'mfa_enabled_users' => 0,
            'mfa_adoption_percent' => 0,
            'suspended_users' => 0,
        ]);
    }

    /**
     * @return list<array{id: string, queue: string, connection: string, job_name: string, exception_summary: string, failed_at: string}>
     */
    private function buildRecentFailedJobs(): array
    {
        return $this->safeCall(static function (): array {
            if (! Schema::hasTable('failed_jobs')) {
                return [];
            }

            return DB::table('failed_jobs')
                ->orderByDesc('failed_at')
                ->limit(5)
                ->get(['id', 'connection', 'queue', 'payload', 'exception', 'failed_at'])
                ->map(static function (object $row): array {
                    $jobName = 'Background Job';
                    if (is_string($row->payload ?? null)) {
                        $decoded = json_decode($row->payload, true);
                        if (is_array($decoded) && is_string($decoded['displayName'] ?? null) && $decoded['displayName'] !== '') {
                            $jobName = class_basename($decoded['displayName']);
                        }
                    }

                    $firstLine = '';
                    if (is_string($row->exception ?? null)) {
                        $lines = preg_split('/\r\n|\r|\n/', mb_trim($row->exception)) ?: [];
                        $firstLine = Str::limit((string) ($lines[0] ?? ''), 140);
                    }

                    return [
                        'id' => (string) ($row->id ?? ''),
                        'queue' => (string) ($row->queue ?? 'default'),
                        'connection' => (string) ($row->connection ?? 'database'),
                        'job_name' => $jobName,
                        'exception_summary' => $firstLine !== '' ? $firstLine : 'Job execution error',
                        'failed_at' => (string) ($row->failed_at ?? ''),
                    ];
                })
                ->values()
                ->all();
        }, []);
    }

    /**
     * @return list<array{date: string, label: string, value: int}>
     */
    private function buildActivitySeries7d(): array
    {
        $sevenDaysStart = now()->subDays(6)->startOfDay();
        $activityByDate = [];

        try {
            $activityCol = Schema::hasColumn('users', 'last_active_at') ? 'last_active_at' : 'updated_at';
            User::query()
                ->where($activityCol, '>=', $sevenDaysStart)
                ->pluck($activityCol)
                ->each(static function (mixed $timestamp) use (&$activityByDate): void {
                    if ($timestamp === null) {
                        return;
                    }

                    $dateKey = mb_substr((string) $timestamp, 0, 10);
                    $activityByDate[$dateKey] = ($activityByDate[$dateKey] ?? 0) + 1;
                });
        } catch (Throwable) {
            $activityByDate = [];
        }

        $series = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = now()->subDays($i);
            $dateKey = $day->toDateString();
            $series[] = [
                'date' => $dateKey,
                'label' => $day->format('M j'),
                'value' => (int) ($activityByDate[$dateKey] ?? 0),
            ];
        }

        return $series;
    }

    /**
     * @return list<array{key: string, label: string, installed: bool, enabled: bool, dashboard_url: string|null}>
     */
    private function buildObservabilityTools(User $user): array
    {
        return $this->safeCall(function () use ($user): array {
            $resolved = $this->observabilityTools->get();
            $meta = $this->observabilityTools->meta($user);
            $items = [];

            foreach ($meta as $key => $info) {
                $config = is_array($resolved[$key] ?? null) ? $resolved[$key] : [];
                $items[] = [
                    'key' => (string) ($info['key'] ?? $key),
                    'label' => (string) ($info['label'] ?? Str::headline((string) $key)),
                    'installed' => (bool) ($info['installed'] ?? false),
                    'enabled' => (bool) ($config['enabled'] ?? false),
                    'dashboard_url' => is_string($info['dashboard_url'] ?? null) ? $info['dashboard_url'] : null,
                ];
            }

            return $items;
        }, []);
    }

    /**
     * @return list<array{id: string, event: string, actor: string, subject: string, created_at: string, severity: string}>
     */
    private function buildRecentAuditEvents(): array
    {
        return $this->safeCall(static function (): array {
            if (! Schema::hasTable('activity_log')) {
                return [];
            }

            $activities = \App\Services\Audit\AuditAccess::query(auth()->user())
                ->with('causer:id,name')
                ->latest('created_at')
                ->limit(15)
                ->get();

            $events = [];
            foreach ($activities as $activity) {
                $event = (string) ($activity->event ?? $activity->log_name ?? 'activity');
                $combined = mb_strtolower($event.' '.(string) ($activity->description ?? ''));
                $severity = match (true) {
                    str_contains($combined, 'delete')
                        || str_contains($combined, 'fail')
                        || str_contains($combined, 'error')
                        || str_contains($combined, 'revoke')
                        || str_contains($combined, 'suspend') => 'danger',
                    str_contains($combined, 'update')
                        || str_contains($combined, 'reset')
                        || str_contains($combined, 'override')
                        || str_contains($combined, 'cancel') => 'warning',
                    default => 'info',
                };

                $events[] = [
                    'id' => (string) $activity->id,
                    'event' => $event,
                    'actor' => (string) ($activity->causer?->name ?? 'System'),
                    'subject' => $activity->subject_type
                        ? class_basename((string) $activity->subject_type).' #'.$activity->subject_id
                        : (string) ($activity->description ?: 'Campus'),
                    'created_at' => $activity->created_at?->toIso8601String() ?? '',
                    'severity' => $severity,
                ];
            }

            return $events;
        }, []);
    }

    /**
     * @return list<array{key: string, label: string, enabled: bool}>
     */
    private function buildFeatureToggles(): array
    {
        $general = $this->safeCall(fn (): ?GeneralSetting => $this->settingsService->getGlobalSettingsModel(), null);

        return [
            [
                'key' => 'online_enrollment_enabled',
                'label' => 'Online Enrollment',
                'enabled' => (bool) ($general?->online_enrollment_enabled ?? false),
            ],
            [
                'key' => 'enable_clearance_check',
                'label' => 'Clearance Gate Check',
                'enabled' => (bool) ($general?->enable_clearance_check ?? false),
            ],
            [
                'key' => 'enable_qr_codes',
                'label' => 'Campus QR Verification',
                'enabled' => (bool) ($general?->enable_qr_codes ?? true),
            ],
            [
                'key' => 'library_module_enabled',
                'label' => 'Library Module',
                'enabled' => (bool) ($general?->library_module_enabled ?? false),
            ],
            [
                'key' => 'inventory_module_enabled',
                'label' => 'Inventory Module',
                'enabled' => (bool) ($general?->inventory_module_enabled ?? false),
            ],
            [
                'key' => 'school_portal_maintenance',
                'label' => 'Portal Maintenance Mode',
                'enabled' => (bool) ($general?->school_portal_maintenance ?? false),
            ],
        ];
    }

    /**
     * @return list<array{id: string, subject: string, type: string, status: string, priority: string, reporter_name: string, reporter_email: string, created_at: string}>
     */
    private function buildOpenTicketsList(): array
    {
        return $this->safeCall(static function (): array {
            if (! Schema::hasTable('help_tickets')) {
                return [];
            }

            return HelpTicket::query()
                ->with('user:id,name,email')
                ->whereNotIn('status', ['closed', 'resolved'])
                ->latest()
                ->limit(20)
                ->get()
                ->map(static fn (HelpTicket $ticket): array => [
                    'id' => (string) $ticket->id,
                    'subject' => (string) $ticket->subject,
                    'type' => (string) ($ticket->type ?? 'general'),
                    'status' => (string) ($ticket->status ?? 'open'),
                    'priority' => (string) ($ticket->priority ?? 'normal'),
                    'reporter_name' => (string) ($ticket->user?->name ?? 'Campus User'),
                    'reporter_email' => (string) ($ticket->user?->email ?? ''),
                    'created_at' => $ticket->created_at?->toIso8601String() ?? '',
                ])
                ->values()
                ->all();
        }, []);
    }

    private function countOpenTickets(): int
    {
        return $this->safeCall(static function (): int {
            if (! Schema::hasTable('help_tickets')) {
                return 0;
            }

            return HelpTicket::query()
                ->whereNotIn('status', ['closed', 'resolved'])
                ->count();
        }, 0);
    }

    private function countInventoryProducts(): int
    {
        return $this->safeCall(static function (): int {
            if (! class_exists(InventoryProduct::class)) {
                return 0;
            }

            $table = (new InventoryProduct)->getTable();
            if (! Schema::hasTable($table)) {
                return 0;
            }

            return InventoryProduct::query()->count();
        }, 0);
    }

    private function countOverdueBorrowings(): int
    {
        return $this->safeCall(static function (): int {
            if (! class_exists(InventoryBorrowing::class)) {
                return 0;
            }

            $table = (new InventoryBorrowing)->getTable();
            if (! Schema::hasTable($table)) {
                return 0;
            }

            return InventoryBorrowing::query()->overdue()->count();
        }, 0);
    }

    /**
     * @return list<string>
     */
    private function schoolYearVariants(string $schoolYear): array
    {
        $normalized = GeneralSettingsService::normalizeSchoolYear($schoolYear);
        $compact = str_replace(' ', '', $normalized);

        return array_values(array_unique([$schoolYear, $normalized, $compact]));
    }

    private function currencySymbol(): string
    {
        $currency = mb_strtoupper($this->safeCall(fn (): string => $this->settingsService->getCurrency(), 'PHP'));

        return match ($currency) {
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            default => '₱',
        };
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @param  T  $fallback
     * @return T
     */
    private function safeCall(callable $callback, mixed $fallback): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return $fallback;
        }
    }

    private function forbiddenResponse(string $message, string $code = 'FORBIDDEN'): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => $message,
            'code' => $code,
        ], 403);
    }
}
