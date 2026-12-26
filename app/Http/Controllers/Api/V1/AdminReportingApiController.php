<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Dashboards\Support\StatAggregates;
use App\Enums\UserRole;
use App\Exceptions\AssessmentExportLimitReached;
use App\Http\Controllers\Controller;
use App\Models\AssessmentExport;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\EnrollmentClassWaitlist;
use App\Models\GradeRelease;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentCredentialRequest;
use App\Models\StudentDocumentRecord;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\SubjectEnrollment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AssessmentExportPayloadService;
use App\Services\GeneralSettingsService;
use App\Services\GradeReleaseService;
use App\Services\QueueRegulatoryReportExportService;
use App\Services\RegistrarAnalyticsService;
use App\Services\RegulatoryReportRegistry;
use App\Services\TenantContext;
use App\Services\TransactionOriginResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\EnterpriseReporting\Services\ConsolidatedEnrollmentReport;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class AdminReportingApiController extends Controller
{
    /** @var list<string> */
    private const array SUPPORTED_FINANCE_RANGES = ['today', '7d', '30d', '90d', 'term'];

    private const int MAX_AUDIT_TRANSACTIONS = 2000;

    private const int MAX_AR_AGING_ROWS = 50;

    /** @var list<UserRole> */
    private const array PRIVILEGED_ROLES = [
        UserRole::Developer,
        UserRole::SuperAdmin,
        UserRole::Admin,
        UserRole::President,
        UserRole::VicePresident,
    ];

    /** @var list<UserRole> */
    private const array REGULATORY_ROLES = [
        UserRole::Developer,
        UserRole::SuperAdmin,
        UserRole::Admin,
        UserRole::President,
        UserRole::VicePresident,
        UserRole::Registrar,
        UserRole::AssistantRegistrar,
        UserRole::Dean,
        UserRole::AssociateDean,
    ];

    /** @var list<UserRole> */
    private const array FINANCE_ROLES = [
        UserRole::Developer,
        UserRole::SuperAdmin,
        UserRole::Admin,
        UserRole::President,
        UserRole::VicePresident,
        UserRole::Cashier,
        UserRole::AccountingOfficer,
        UserRole::BursarOfficer,
    ];

    /** @var list<UserRole> */
    private const array ACADEMIC_ROLES = [
        UserRole::Developer,
        UserRole::SuperAdmin,
        UserRole::Admin,
        UserRole::President,
        UserRole::VicePresident,
        UserRole::Dean,
        UserRole::AssociateDean,
        UserRole::DepartmentHead,
        UserRole::ProgramChair,
        UserRole::Registrar,
        UserRole::AssistantRegistrar,
    ];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly GeneralSettingsService $settingsService,
        private readonly RegulatoryReportRegistry $regulatoryReports,
        private readonly QueueRegulatoryReportExportService $regulatoryExportQueue,
        private readonly AssessmentExportPayloadService $exportPayloads,
        private readonly StatAggregates $statAggregates,
        private readonly TransactionOriginResolver $originResolver,
        private readonly RegistrarAnalyticsService $registrarAnalytics,
        private readonly GradeReleaseService $gradeReleases,
    ) {}

    public function catalog(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->canAccessAdminPortal()) {
            return $this->forbiddenResponse('Administrative portal access is required.', 'ADMIN_ACCESS_REQUIRED');
        }

        $school = $this->tenantContext->getCurrentSchool();
        [$schoolYear, $semester] = $this->resolveAcademicPeriod($request);

        $isPrivileged = $this->isPrivileged($user);
        $canRegulatory = $this->canRegulatory($user);
        $canFinance = $this->canFinance($user);
        $canAcademic = $this->canAcademic($user);
        $canConsolidated = $this->canConsolidated($user);

        $packs = [];

        if ($canRegulatory) {
            $packs[] = $this->buildRegulatoryPack($school);
        }

        if ($canFinance) {
            $packs[] = $this->buildFinancialPack();
        }

        if ($canAcademic) {
            $packs[] = $this->buildAcademicPack();
        }

        if ($isPrivileged || $canConsolidated) {
            $packs[] = $this->buildExecutivePack($canConsolidated);
        }

        $dataQuality = ($canRegulatory || $canAcademic)
            ? $this->buildDataQualitySummary($school?->id, $schoolYear, $semester)
            : null;

        $activeJobs = $this->loadActiveJobs($user, $school?->id);

        return response()->json([
            'data' => [
                'context' => [
                    'school_id' => $school?->id,
                    'school_name' => $school?->name,
                    'school_year' => $schoolYear,
                    'semester' => $semester,
                    'period_label' => $this->periodLabel($schoolYear, $semester),
                    'can_multi_campus' => $canConsolidated,
                ],
                'packs' => $packs,
                'data_quality' => $dataQuality,
                'active_jobs' => $activeJobs,
            ],
        ]);
    }

    public function queueRegulatoryExport(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->canAccessAdminPortal() || ! $this->canRegulatory($user)) {
            return $this->forbiddenResponse('You do not have permission to queue regulatory report exports.', 'REGULATORY_EXPORT_FORBIDDEN');
        }

        $school = $this->tenantContext->getCurrentSchool();
        if (! $school instanceof School) {
            return response()->json([
                'error' => true,
                'message' => 'A school must be selected before queuing a regulatory export.',
            ], 422);
        }

        /** @var array{report_key: string, school_year?: string|null, semester?: int|null, department_id?: int|null, course_id?: int|null} $validated */
        $validated = $request->validate([
            'report_key' => ['required', 'string', 'max:80'],
            'school_year' => ['nullable', 'string', 'max:40'],
            'semester' => ['nullable', 'integer', 'min:1', 'max:3'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'course_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $reportKey = mb_trim($validated['report_key']);
        $definition = $this->regulatoryReports->definition($reportKey);

        if ($definition === null) {
            return response()->json([
                'error' => true,
                'message' => "Unknown regulatory report [{$reportKey}].",
                'errors' => [
                    'report_key' => ["Unknown regulatory report [{$reportKey}]."],
                ],
            ], 422);
        }

        if (! $this->regulatoryReports->isAvailable($reportKey, $school)) {
            return response()->json([
                'error' => true,
                'message' => 'This regulatory report is not available for the active campus jurisdiction or curriculum framework.',
                'errors' => [
                    'report_key' => ['This regulatory report is not available for the active campus jurisdiction or curriculum framework.'],
                ],
            ], 422);
        }

        $rawSchoolYear = isset($validated['school_year']) ? mb_trim((string) $validated['school_year']) : '';
        $schoolYear = $rawSchoolYear !== ''
            ? GeneralSettingsService::normalizeSchoolYear($rawSchoolYear)
            : $this->settingsService->getCurrentSchoolYearString();
        $semester = isset($validated['semester'])
            ? (int) $validated['semester']
            : $this->settingsService->getCurrentSemester();
        $departmentId = isset($validated['department_id']) ? (int) $validated['department_id'] : 'all';
        $courseId = isset($validated['course_id']) ? (int) $validated['course_id'] : null;

        $filters = [
            'school_year' => $schoolYear,
            'semester' => $semester,
            'department_id' => $departmentId,
            'course_id' => $courseId,
            'course_ids' => $courseId !== null ? [$courseId] : [],
            'merge_programs' => true,
            'only_with_data' => false,
            'delivery_mode' => 'all',
            'program_status' => 'all',
            'school_id' => $school->id,
        ];

        try {
            $export = $this->regulatoryExportQueue->queue($user, $school->id, $reportKey, $filters, $definition);
        } catch (AssessmentExportLimitReached $exception) {
            return response()->json([
                'error' => true,
                'message' => $exception->getMessage(),
            ], 409);
        }

        return response()->json([
            'message' => 'Regulatory report export queued.',
            'data' => $this->formatExportJob($export),
        ], 202);
    }

    public function downloadExport(Request $request, string $assessmentExport): StreamedResponse|JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->canAccessAdminPortal()) {
            return $this->forbiddenResponse('Administrative portal access is required.', 'ADMIN_ACCESS_REQUIRED');
        }

        $export = AssessmentExport::withoutSchoolScope()->find($assessmentExport);
        if (! $export instanceof AssessmentExport) {
            return response()->json([
                'error' => true,
                'message' => 'Export job not found.',
            ], 404);
        }

        $currentSchoolId = $this->tenantContext->getCurrentSchoolId();
        if (
            (int) $export->user_id !== (int) $user->id
            || $currentSchoolId === null
            || (int) $export->school_id !== $currentSchoolId
        ) {
            return $this->forbiddenResponse('You do not have permission to download this export.', 'EXPORT_DOWNLOAD_FORBIDDEN');
        }

        if ($export->status !== 'completed' || ! filled($export->output_path)) {
            return response()->json([
                'error' => true,
                'message' => 'This export is not yet completed and ready for download.',
            ], 409);
        }

        $disk = Storage::disk($export->output_disk ?: 'local');
        if (! $disk->exists($export->output_path)) {
            return response()->json([
                'error' => true,
                'message' => 'Export file not found on storage.',
            ], 404);
        }

        return $disk->download(
            $export->output_path,
            $export->output_name ?: basename($export->output_path),
        );
    }

    public function financialAudit(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->canAccessAdminPortal() || ! $this->canFinance($user)) {
            return $this->forbiddenResponse('You do not have permission to view financial audit reports.', 'FINANCIAL_REPORT_FORBIDDEN');
        }

        $school = $this->tenantContext->getCurrentSchool();
        $schoolId = $school?->id;
        [$schoolYear, $semester] = $this->resolveAcademicPeriod($request);

        $requestedRange = mb_strtolower(mb_trim((string) $request->query('range', '30d')));
        $range = in_array($requestedRange, self::SUPPORTED_FINANCE_RANGES, true) ? $requestedRange : '30d';

        $snapshot = $this->safeCall(
            fn (): array => $this->statAggregates->financeSnapshot($schoolYear, $semester, $school),
            [],
        );

        $arAudit = $this->buildArAgingAudit($schoolId, $schoolYear, $semester);
        $txAudit = $this->buildTransactionBreakdown($schoolId, $schoolYear, $semester, $range);
        $todayStats = $this->buildTodayTransactionStats($schoolId);

        return response()->json([
            'data' => [
                'range' => $range,
                'period_label' => $this->periodLabel($schoolYear, $semester),
                'generated_at' => now()->toIso8601String(),
                'summary' => [
                    'total_assessed' => round((float) ($snapshot['total_assessed'] ?? 0.0), 2),
                    'total_collected' => round((float) ($snapshot['total_revenue'] ?? 0.0), 2),
                    'current_term_collectibles' => round((float) ($snapshot['total_collectibles'] ?? 0.0), 2),
                    'prior_arrears_total' => $arAudit['prior_arrears_total'],
                    'prior_arrears_count' => $arAudit['prior_arrears_count'],
                    'collection_rate' => round((float) ($snapshot['collection_rate'] ?? 0.0), 1),
                    'period_volume' => $txAudit['period_volume'],
                    'period_transactions' => $txAudit['period_transactions'],
                    'today_volume' => $todayStats['volume'],
                    'today_transactions' => $todayStats['count'],
                ],
                'ar_aging_rows' => $arAudit['rows'],
                'by_method' => $txAudit['by_method'],
                'by_category' => $txAudit['by_category'],
                'by_cashier' => $txAudit['by_cashier'],
            ],
        ]);
    }

    public function academicCensus(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->canAccessAdminPortal() || ! $this->canAcademic($user)) {
            return $this->forbiddenResponse('You do not have permission to view academic census reports.', 'ACADEMIC_REPORT_FORBIDDEN');
        }

        $school = $this->tenantContext->getCurrentSchool();
        $schoolId = $school?->id;
        [$schoolYear, $semester] = $this->resolveAcademicPeriod($request);

        $built = $this->safeCall(
            fn (): array => $this->registrarAnalytics->build([
                'school_year' => $schoolYear,
                'semester' => $semester,
            ]),
            [],
        );

        $analytics = is_array($built['analytics'] ?? null) ? $built['analytics'] : [];
        $programMatrix = $this->buildProgramMatrix($analytics);
        $classCompliance = $this->buildFacultyComplianceSummary($schoolId, $schoolYear, $semester);
        $dataQuality = $this->buildDataQualitySummary($schoolId, $schoolYear, $semester);

        return response()->json([
            'data' => [
                'period_label' => $this->periodLabel($schoolYear, $semester),
                'generated_at' => now()->toIso8601String(),
                'summary' => [
                    'total_enrolled' => (int) ($analytics['current_semester_count'] ?? 0),
                    'previous_semester_count' => (int) ($analytics['previous_semester_count'] ?? 0),
                    'total_programs' => count($programMatrix),
                    'total_classes' => $classCompliance['total_classes'],
                    'published_classes' => $classCompliance['published_classes'],
                    'unassigned_classes' => $classCompliance['unassigned_classes'],
                    'waitlisted_count' => $classCompliance['waitlisted_count'],
                    'data_quality_score' => $dataQuality['score_percent'],
                ],
                'program_matrix' => $programMatrix,
                'faculty_load_rows' => $classCompliance['faculty_load_rows'],
                'data_quality' => $dataQuality,
            ],
        ]);
    }

    public function consolidated(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->canAccessAdminPortal()) {
            return $this->forbiddenResponse('Administrative portal access is required.', 'ADMIN_ACCESS_REQUIRED');
        }

        /** @var array{school_ids?: list<int|string>|null, school_year?: string|null, semester?: int|string|null} $validated */
        $validated = $request->validate([
            'school_ids' => ['nullable', 'array', 'min:1', 'max:50'],
            'school_ids.*' => ['integer', 'min:1', 'distinct'],
            'school_year' => ['nullable', 'string', 'max:40'],
            'semester' => ['nullable', 'integer', 'min:1', 'max:3'],
        ]);

        if (! class_exists(ConsolidatedEnrollmentReport::class)) {
            return $this->forbiddenResponse(
                'Consolidated multi-campus reporting is not enabled for your account.',
                'CONSOLIDATED_REPORTING_FORBIDDEN',
            );
        }

        /** @var ConsolidatedEnrollmentReport $consolidatedReport */
        $consolidatedReport = app(ConsolidatedEnrollmentReport::class);
        $availableSchools = $this->safeCall(
            static fn () => $consolidatedReport->availableSchools($user),
            collect(),
        );

        if ($availableSchools->isEmpty()) {
            return $this->forbiddenResponse(
                'Consolidated multi-campus reporting is not enabled for your account.',
                'CONSOLIDATED_REPORTING_FORBIDDEN',
            );
        }

        $rawSchoolYear = isset($validated['school_year']) ? mb_trim((string) $validated['school_year']) : '';
        $schoolYear = $rawSchoolYear !== ''
            ? GeneralSettingsService::normalizeSchoolYear($rawSchoolYear)
            : $this->settingsService->getCurrentSchoolYearString();
        $semester = isset($validated['semester'])
            ? (int) $validated['semester']
            : $this->settingsService->getCurrentSemester();

        /** @var list<int> $targetIds */
        $targetIds = isset($validated['school_ids']) && $validated['school_ids'] !== []
            ? array_values(array_map(static fn (int|string $id): int => (int) $id, $validated['school_ids']))
            : $availableSchools->pluck('id')->map(static fn (mixed $id): int => (int) $id)->values()->all();

        $generated = $consolidatedReport->generate($user, $targetIds, $schoolYear, $semester);

        return response()->json([
            'data' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
                'period_label' => $this->periodLabel($schoolYear, $semester),
                'generated_at' => now()->toIso8601String(),
                'rows' => $generated['rows'],
                'totals' => $generated['totals'],
                'available_schools' => $availableSchools->map(static fn (School $school): array => [
                    'id' => $school->id,
                    'name' => $school->name,
                    'code' => $school->code,
                ])->values()->all(),
            ],
        ]);
    }

    private function isPrivileged(User $user): bool
    {
        return in_array($user->role, self::PRIVILEGED_ROLES, true);
    }

    private function canRegulatory(User $user): bool
    {
        return in_array($user->role, self::REGULATORY_ROLES, true);
    }

    private function canFinance(User $user): bool
    {
        return in_array($user->role, self::FINANCE_ROLES, true);
    }

    private function canAcademic(User $user): bool
    {
        return in_array($user->role, self::ACADEMIC_ROLES, true);
    }

    private function canConsolidated(User $user): bool
    {
        if (! class_exists(ConsolidatedEnrollmentReport::class)) {
            return false;
        }

        return $this->safeCall(static function () use ($user): bool {
            /** @var ConsolidatedEnrollmentReport $report */
            $report = app(ConsolidatedEnrollmentReport::class);

            return $report->availableSchools($user)->isNotEmpty();
        }, false);
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function resolveAcademicPeriod(Request $request): array
    {
        $rawSchoolYear = mb_trim((string) $request->query('school_year', ''));
        $schoolYear = $rawSchoolYear !== ''
            ? GeneralSettingsService::normalizeSchoolYear($rawSchoolYear)
            : $this->settingsService->getCurrentSchoolYearString();

        $rawSemester = $request->query('semester');
        $semester = is_numeric($rawSemester) && (int) $rawSemester >= 1 && (int) $rawSemester <= 3
            ? (int) $rawSemester
            : $this->settingsService->getCurrentSemester();

        return [$schoolYear, $semester];
    }

    private function periodLabel(string $schoolYear, int $semester): string
    {
        return sprintf('SY %s, Semester %d', $schoolYear, $semester);
    }

    /**
     * @return array{key: string, title: string, description: string, reports: list<array{key: string, title: string, description: string, category: string, agency: string|null, format: string, delivery: string, available: bool, unavailable_reason: string|null}>}
     */
    private function buildRegulatoryPack(?School $school): array
    {
        $context = $this->regulatoryReports->context($school);
        $availableKeys = is_array($context['available_report_keys'] ?? null) ? $context['available_report_keys'] : [];
        $definitions = is_array($context['definitions'] ?? null) ? $context['definitions'] : [];

        $reports = [];
        foreach ($definitions as $definition) {
            if (! is_array($definition)) {
                continue;
            }

            $key = (string) ($definition['key'] ?? '');
            if ($key === '') {
                continue;
            }

            $available = in_array($key, $availableKeys, true);
            $unavailableReason = null;

            if (! $available) {
                $countryCode = is_string($definition['country_code'] ?? null) ? $definition['country_code'] : null;
                $framework = is_string($definition['framework'] ?? null) ? $definition['framework'] : null;

                if (! $school instanceof School) {
                    $unavailableReason = 'Select an active campus to queue regulatory exports.';
                } elseif ($countryCode !== null && $school->country_code !== $countryCode) {
                    $unavailableReason = sprintf('Requires %s campus jurisdiction.', $countryCode);
                } elseif ($framework !== null) {
                    $unavailableReason = sprintf('Requires the %s curriculum framework capability.', $framework);
                } else {
                    $unavailableReason = 'Not enabled for the active campus.';
                }
            }

            $reports[] = [
                'key' => $key,
                'title' => (string) ($definition['title'] ?? $key),
                'description' => (string) ($definition['description'] ?? ''),
                'category' => 'regulatory',
                'agency' => is_string($definition['agency'] ?? null) ? $definition['agency'] : null,
                'format' => 'xlsx',
                'delivery' => 'queued',
                'available' => $available,
                'unavailable_reason' => $unavailableReason,
            ];
        }

        return [
            'key' => 'regulatory',
            'title' => 'Regulatory & Compliance Exports',
            'description' => 'Official regulatory agency workbooks generated asynchronously in Excel format.',
            'reports' => $reports,
        ];
    }

    /**
     * @return array{key: string, title: string, description: string, reports: list<array{key: string, title: string, description: string, category: string, agency: string|null, format: string, delivery: string, available: bool, unavailable_reason: string|null}>}
     */
    private function buildFinancialPack(): array
    {
        return [
            'key' => 'financial',
            'title' => 'Financial & Cashier Audit',
            'description' => 'Collection readings, accounts receivable aging, and payment channel reconciliation.',
            'reports' => [
                [
                    'key' => 'cashier_z_reading',
                    'title' => 'Cashier Collection Summary (Z-Reading)',
                    'description' => 'Collection totals, daily volume, and per-cashier accountability breakdown.',
                    'category' => 'financial',
                    'agency' => null,
                    'format' => 'pdf',
                    'delivery' => 'instant_pdf',
                    'available' => true,
                    'unavailable_reason' => null,
                ],
                [
                    'key' => 'ar_aging',
                    'title' => 'Accounts Receivable Aging (Current vs. Prior Arrears)',
                    'description' => 'Unpaid student balances separating current-term collectibles from prior-term arrears.',
                    'category' => 'financial',
                    'agency' => null,
                    'format' => 'pdf',
                    'delivery' => 'instant_pdf',
                    'available' => true,
                    'unavailable_reason' => null,
                ],
                [
                    'key' => 'channel_reconciliation',
                    'title' => 'Payment Channel & Origin Reconciliation',
                    'description' => 'Collections reconciled across payment methods, charge categories, and settlement channels.',
                    'category' => 'financial',
                    'agency' => null,
                    'format' => 'pdf',
                    'delivery' => 'instant_pdf',
                    'available' => true,
                    'unavailable_reason' => null,
                ],
            ],
        ];
    }

    /**
     * @return array{key: string, title: string, description: string, reports: list<array{key: string, title: string, description: string, category: string, agency: string|null, format: string, delivery: string, available: bool, unavailable_reason: string|null}>}
     */
    private function buildAcademicPack(): array
    {
        return [
            'key' => 'academic',
            'title' => 'Academic & Enrollment Census',
            'description' => 'Program enrollment matrices, faculty grade-release compliance, and CHED data quality checks.',
            'reports' => [
                [
                    'key' => 'program_census',
                    'title' => 'Program & Year-Level Enrollment Census',
                    'description' => 'Enrolled student distribution across academic programs, year levels, and sex.',
                    'category' => 'academic',
                    'agency' => null,
                    'format' => 'pdf',
                    'delivery' => 'instant_pdf',
                    'available' => true,
                    'unavailable_reason' => null,
                ],
                [
                    'key' => 'grade_release_compliance',
                    'title' => 'Faculty Load & Grade Release Compliance',
                    'description' => 'Assigned teaching loads and grade publication completion across active classes.',
                    'category' => 'academic',
                    'agency' => null,
                    'format' => 'pdf',
                    'delivery' => 'instant_pdf',
                    'available' => true,
                    'unavailable_reason' => null,
                ],
                [
                    'key' => 'data_quality_audit',
                    'title' => 'CHED Record Completeness Audit',
                    'description' => 'Pre-flight audit of missing student sex values, intake categories, and pending records.',
                    'category' => 'academic',
                    'agency' => 'CHED',
                    'format' => 'pdf',
                    'delivery' => 'instant_pdf',
                    'available' => true,
                    'unavailable_reason' => null,
                ],
            ],
        ];
    }

    /**
     * @return array{key: string, title: string, description: string, reports: list<array{key: string, title: string, description: string, category: string, agency: string|null, format: string, delivery: string, available: bool, unavailable_reason: string|null}>}
     */
    private function buildExecutivePack(bool $canConsolidated): array
    {
        return [
            'key' => 'executive',
            'title' => 'Executive & Multi-Campus',
            'description' => 'Institution-wide enrollment rollups and executive leadership snapshots.',
            'reports' => [
                [
                    'key' => 'multi_campus_consolidated',
                    'title' => 'Multi-Campus Consolidated Enrollment Rollup',
                    'description' => 'Cross-campus enrollment, distinct student, and program totals across licensed campuses.',
                    'category' => 'executive',
                    'agency' => null,
                    'format' => 'csv',
                    'delivery' => 'instant_csv',
                    'available' => $canConsolidated,
                    'unavailable_reason' => $canConsolidated
                        ? null
                        : 'Consolidated multi-campus reporting is not enabled or licensed for your account.',
                ],
                [
                    'key' => 'executive_briefing',
                    'title' => 'Institutional Executive Snapshot',
                    'description' => 'Executive summary combining enrollment, financial collections, and academic readiness.',
                    'category' => 'executive',
                    'agency' => null,
                    'format' => 'pdf',
                    'delivery' => 'instant_pdf',
                    'available' => true,
                    'unavailable_reason' => null,
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadActiveJobs(User $user, ?int $schoolId): array
    {
        if ($schoolId === null || ! Schema::hasTable('assessment_exports')) {
            return [];
        }

        return $this->safeCall(function () use ($user, $schoolId): array {
            return AssessmentExport::withoutSchoolScope()
                ->where('user_id', $user->id)
                ->where('school_id', $schoolId)
                ->whereNull('dismissed_at')
                ->latest()
                ->limit(20)
                ->get()
                ->map(fn (AssessmentExport $export): array => $this->formatExportJob($export))
                ->values()
                ->all();
        }, []);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatExportJob(AssessmentExport $export): array
    {
        $payload = $this->exportPayloads->make($export);
        $payload['api_download_url'] = filled($export->output_path)
            ? route('api.v1.admin.reports.exports.download', $export, false)
            : null;

        return $payload;
    }

    /**
     * @return array{
     *     total_records: int,
     *     score_percent: float,
     *     missing_sex_count: int,
     *     unclassified_intake_count: int,
     *     pending_documents_count: int,
     *     pending_credentials_count: int,
     *     issues: list<array{key: string, label: string, count: int, severity: string}>
     * }
     */
    private function buildDataQualitySummary(?int $schoolId, string $schoolYear, int $semester): array
    {
        $totalRecords = 0;
        $missingSexCount = 0;
        $unclassifiedIntakeCount = 0;

        try {
            $termEnrollments = StudentEnrollment::query()
                ->forAcademicPeriod($schoolYear, $semester)
                ->when($schoolId !== null, static fn (Builder $query) => $query->where('student_enrollment.school_id', $schoolId));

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
                ->when($schoolId !== null, static fn (Builder $query) => $query->where('school_id', $schoolId))
                ->count();
        }, 0);

        $pendingCredentialsCount = $this->safeCall(static function () use ($schoolId): int {
            if (! Schema::hasTable('student_credential_requests')) {
                return 0;
            }

            return StudentCredentialRequest::query()
                ->open()
                ->when($schoolId !== null, static fn (Builder $query) => $query->where('school_id', $schoolId))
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
            ];
        }
        if ($unclassifiedIntakeCount > 0) {
            $issues[] = [
                'key' => 'unclassified_intake',
                'label' => 'First-year enrollments missing intake classification',
                'count' => $unclassifiedIntakeCount,
                'severity' => 'warning',
            ];
        }
        if ($pendingDocumentsCount > 0) {
            $issues[] = [
                'key' => 'pending_documents',
                'label' => 'Uploaded student documents awaiting verification',
                'count' => $pendingDocumentsCount,
                'severity' => 'warning',
            ];
        }
        if ($pendingCredentialsCount > 0) {
            $issues[] = [
                'key' => 'pending_credentials',
                'label' => 'Open credential requests awaiting processing',
                'count' => $pendingCredentialsCount,
                'severity' => 'info',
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
     *     prior_arrears_total: float,
     *     prior_arrears_count: int,
     *     rows: list<array{
     *         student_id: int,
     *         student_number: string,
     *         student_name: string,
     *         program: string,
     *         current_term_balance: float,
     *         prior_arrears_balance: float,
     *         total_balance: float,
     *         unpaid_terms_count: int,
     *         standing: string
     *     }>
     * }
     */
    private function buildArAgingAudit(?int $schoolId, string $schoolYear, int $semester): array
    {
        if (! Schema::hasTable('student_tuition')) {
            return [
                'prior_arrears_total' => 0.0,
                'prior_arrears_count' => 0,
                'rows' => [],
            ];
        }

        $yearVariants = $this->schoolYearVariants($schoolYear);

        return $this->safeCall(static function () use ($schoolId, $yearVariants, $semester): array {
            $hasTerminalOutcome = Schema::hasColumn('student_enrollment', 'terminal_outcome');

            $tuitions = StudentTuition::query()
                ->with([
                    'student' => static fn ($q) => $q->withoutSchoolScope()->with(['Course' => static fn ($c) => $c->withoutSchoolScope()]),
                    'enrollment' => static fn ($q) => $q->withoutSchoolScope()->with(['course' => static fn ($c) => $c->withoutSchoolScope()]),
                ])
                ->where('total_balance', '>', 0)
                ->where(static function ($query): void {
                    $query->whereNull('status')
                        ->orWhereRaw("LOWER(status) NOT IN ('cancelled', 'canceled', 'void', 'rejected')");
                })
                ->where(static function ($query) use ($hasTerminalOutcome): void {
                    $query->whereNull('enrollment_id')
                        ->orWhereHas('enrollment', static function ($enrollment) use ($hasTerminalOutcome): void {
                            $enrollment->withoutSchoolScope()
                                ->where(static function ($statusQuery): void {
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
                        $tenantQuery->whereHas('enrollment', static fn ($enrollment) => $enrollment->withoutSchoolScope()->where('school_id', $schoolId))
                            ->orWhere(static function ($studentScoped) use ($schoolId): void {
                                $studentScoped->whereNull('enrollment_id')
                                    ->whereHas('student', static fn ($student) => $student->withoutSchoolScope()->where('school_id', $schoolId));
                            });
                    });
                })
                ->get();

            $priorArrearsTotal = 0.0;
            $priorArrearsCount = 0;

            /** @var array<int, array{student_id: int, student_number: string, student_name: string, program: string, current_term_balance: float, prior_arrears_balance: float, terms: array<string, true>}> $grouped */
            $grouped = [];

            foreach ($tuitions as $tuition) {
                $balance = round((float) $tuition->total_balance, 2);
                if ($balance <= 0.0) {
                    continue;
                }

                $tuitionYear = is_string($tuition->school_year) ? mb_trim($tuition->school_year) : '';
                $isCurrentTerm = $tuitionYear !== ''
                    && in_array($tuitionYear, $yearVariants, true)
                    && (int) $tuition->semester === $semester;

                if (! $isCurrentTerm) {
                    $priorArrearsTotal += $balance;
                    $priorArrearsCount++;
                }

                $studentId = (int) $tuition->student_id;
                if ($studentId <= 0) {
                    continue;
                }

                if (! isset($grouped[$studentId])) {
                    $student = $tuition->student;
                    $enrollment = $tuition->enrollment;
                    $programCode = (string) ($student?->Course?->code ?? $enrollment?->course?->code ?? 'Unassigned');

                    $grouped[$studentId] = [
                        'student_id' => $studentId,
                        'student_number' => (string) ($student instanceof Student ? ($student->student_id ?? '') : ''),
                        'student_name' => (string) ($student instanceof Student ? $student->full_name : "Student #{$studentId}"),
                        'program' => $programCode !== '' ? $programCode : 'Unassigned',
                        'current_term_balance' => 0.0,
                        'prior_arrears_balance' => 0.0,
                        'terms' => [],
                    ];
                }

                if ($isCurrentTerm) {
                    $grouped[$studentId]['current_term_balance'] += $balance;
                } else {
                    $grouped[$studentId]['prior_arrears_balance'] += $balance;
                }

                $termKey = $tuitionYear !== ''
                    ? GeneralSettingsService::normalizeSchoolYear($tuitionYear).':'.(int) ($tuition->semester ?? 0)
                    : 'tuition:'.$tuition->id;
                $grouped[$studentId]['terms'][$termKey] = true;
            }

            $rows = collect($grouped)
                ->map(static function (array $entry): array {
                    $current = round($entry['current_term_balance'], 2);
                    $prior = round($entry['prior_arrears_balance'], 2);
                    $total = round($current + $prior, 2);
                    $standing = match (true) {
                        $prior > 0.0 && $current > 0.0 => 'Prior & Current Due',
                        $prior > 0.0 => 'Prior Arrears',
                        default => 'Current Term Due',
                    };

                    return [
                        'student_id' => $entry['student_id'],
                        'student_number' => $entry['student_number'],
                        'student_name' => $entry['student_name'],
                        'program' => $entry['program'],
                        'current_term_balance' => $current,
                        'prior_arrears_balance' => $prior,
                        'total_balance' => $total,
                        'unpaid_terms_count' => count($entry['terms']),
                        'standing' => $standing,
                    ];
                })
                ->sortByDesc('total_balance')
                ->take(self::MAX_AR_AGING_ROWS)
                ->values()
                ->all();

            return [
                'prior_arrears_total' => round($priorArrearsTotal, 2),
                'prior_arrears_count' => $priorArrearsCount,
                'rows' => $rows,
            ];
        }, [
            'prior_arrears_total' => 0.0,
            'prior_arrears_count' => 0,
            'rows' => [],
        ]);
    }

    /**
     * @return array{
     *     period_volume: float,
     *     period_transactions: int,
     *     by_method: list<array{method: string, count: int, volume: float, percent: float}>,
     *     by_category: list<array{key: string, label: string, count: int, volume: float, percent: float}>,
     *     by_cashier: list<array{name: string, role: string, count: int, volume: float}>
     * }
     */
    private function buildTransactionBreakdown(?int $schoolId, string $schoolYear, int $semester, string $range): array
    {
        return $this->safeCall(function () use ($schoolId, $schoolYear, $semester, $range): array {
            $relations = $this->transactionEagerRelations();
            $query = Transaction::query()->with($relations);

            $this->scopeTransactionsToSchool($query, $schoolId);
            $this->applyFinanceRange($query, $range, $schoolYear, $semester);

            $transactions = $query
                ->orderByDesc('transaction_date')
                ->orderByDesc('id')
                ->limit(self::MAX_AUDIT_TRANSACTIONS)
                ->get();

            $periodVolume = 0.0;
            $periodTransactions = 0;

            /** @var array<string, array{method: string, count: int, volume: float}> $methodAgg */
            $methodAgg = [];
            /** @var array<string, array{key: string, label: string, count: int, volume: float}> $categoryAgg */
            $categoryAgg = [];
            /** @var array<string, array{name: string, role: string, count: int, volume: float}> $cashierAgg */
            $cashierAgg = [];

            $canonicalSchoolYear = GeneralSettingsService::normalizeSchoolYear(str_replace('–', '-', $schoolYear));

            foreach ($transactions as $tx) {
                $row = $this->originResolver->serializeRow($tx);
                $amount = (float) ($row['amount'] ?? 0.0);
                $chargeItems = (array) ($row['charge_items'] ?? []);

                if ($range === 'term' && $tx->relationLoaded('paymentAllocations') && $tx->paymentAllocations->isNotEmpty()) {
                    $hasEnrollmentPeriod = $tx->relationLoaded('studentTransactions')
                        && $tx->studentTransactions->contains(static fn ($st): bool => $st->enrollment?->school_year !== null
                            && $st->enrollment->semester !== null
                            && \App\Support\AcademicTerm::isSupported((int) $st->enrollment->semester));

                    if (! $hasEnrollmentPeriod) {
                        $hasTargetedAllocation = $tx->paymentAllocations->contains(static function ($alloc): bool {
                            $target = $alloc->enrollment ?? $alloc->tuition;

                            return $target?->school_year !== null
                                && $target->semester !== null
                                && \App\Support\AcademicTerm::isSupported((int) $target->semester);
                        });

                        if ($hasTargetedAllocation) {
                            $matchingAllocations = $tx->paymentAllocations->filter(static function ($alloc) use ($canonicalSchoolYear, $semester): bool {
                                $target = $alloc->enrollment ?? $alloc->tuition;
                                if ($target?->school_year === null || $target->semester === null) {
                                    return false;
                                }

                                return GeneralSettingsService::normalizeSchoolYear(str_replace('–', '-', (string) $target->school_year)) === $canonicalSchoolYear
                                    && (int) $target->semester === $semester;
                            });

                            $amount = round((float) $matchingAllocations->sum('amount'), 2);
                            if ($amount <= 0.0) {
                                continue;
                            }

                            $chargeItems = $matchingAllocations->map(static function ($alloc): array {
                                $key = (string) ($alloc->charge_category ?: 'others');

                                return [
                                    'key' => $key,
                                    'label' => ucfirst(str_replace('_', ' ', $key)),
                                    'amount' => (float) $alloc->amount,
                                ];
                            })->values()->all();
                        }
                    }
                }

                $periodVolume += $amount;
                $periodTransactions++;

                $method = (string) ($row['payment_method'] ?? 'Cash');
                if (! isset($methodAgg[$method])) {
                    $methodAgg[$method] = ['method' => $method, 'count' => 0, 'volume' => 0.0];
                }
                $methodAgg[$method]['count']++;
                $methodAgg[$method]['volume'] += $amount;

                $seenCategories = [];
                foreach ($chargeItems as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $catAmount = (float) ($item['amount'] ?? 0.0);
                    if ($catAmount <= 0.0) {
                        continue;
                    }

                    $catKey = (string) ($item['key'] ?? 'others');
                    $catLabel = (string) ($item['label'] ?? 'Other Fee');
                    if (! isset($categoryAgg[$catKey])) {
                        $categoryAgg[$catKey] = ['key' => $catKey, 'label' => $catLabel, 'count' => 0, 'volume' => 0.0];
                    }
                    $categoryAgg[$catKey]['volume'] += $catAmount;
                    if (! isset($seenCategories[$catKey])) {
                        $categoryAgg[$catKey]['count']++;
                        $seenCategories[$catKey] = true;
                    }
                }

                $cashierName = (string) ($row['cashier_name'] ?: 'System');
                $cashierRole = (string) ($row['cashier_role'] ?: 'Staff');
                if (! isset($cashierAgg[$cashierName])) {
                    $cashierAgg[$cashierName] = [
                        'name' => $cashierName,
                        'role' => $cashierRole,
                        'count' => 0,
                        'volume' => 0.0,
                    ];
                }
                $cashierAgg[$cashierName]['count']++;
                $cashierAgg[$cashierName]['volume'] += $amount;
            }

            $periodVolume = round($periodVolume, 2);
            $volumeDenom = max(0.01, $periodVolume);

            $byMethod = collect($methodAgg)
                ->sortByDesc('volume')
                ->map(static fn (array $item): array => [
                    'method' => $item['method'],
                    'count' => $item['count'],
                    'volume' => round($item['volume'], 2),
                    'percent' => $periodVolume > 0.0 ? round(($item['volume'] / $volumeDenom) * 100.0, 1) : 0.0,
                ])
                ->values()
                ->all();

            $categoryTotal = max(0.01, (float) collect($categoryAgg)->sum('volume'));
            $byCategory = collect($categoryAgg)
                ->sortByDesc('volume')
                ->map(static fn (array $item): array => [
                    'key' => $item['key'],
                    'label' => $item['label'],
                    'count' => $item['count'],
                    'volume' => round($item['volume'], 2),
                    'percent' => $periodVolume > 0.0 ? round(($item['volume'] / $categoryTotal) * 100.0, 1) : 0.0,
                ])
                ->values()
                ->all();

            $byCashier = collect($cashierAgg)
                ->sortByDesc('volume')
                ->map(static fn (array $item): array => [
                    'name' => $item['name'],
                    'role' => $item['role'],
                    'count' => $item['count'],
                    'volume' => round($item['volume'], 2),
                ])
                ->values()
                ->all();

            return [
                'period_volume' => $periodVolume,
                'period_transactions' => $periodTransactions,
                'by_method' => $byMethod,
                'by_category' => $byCategory,
                'by_cashier' => $byCashier,
            ];
        }, [
            'period_volume' => 0.0,
            'period_transactions' => 0,
            'by_method' => [],
            'by_category' => [],
            'by_cashier' => [],
        ]);
    }

    /**
     * @return array{volume: float, count: int}
     */
    private function buildTodayTransactionStats(?int $schoolId): array
    {
        return $this->safeCall(function () use ($schoolId): array {
            $now = CarbonImmutable::now();
            $start = $now->startOfDay();
            $end = $now->endOfDay();

            $query = Transaction::query()
                ->with(['studentTransactions:id,transaction_id,amount', 'adminTransactions:id,transaction_id,amount']);

            $this->scopeTransactionsToSchool($query, $schoolId);

            $transactions = $query
                ->where(static function (Builder $nested) use ($start, $end): void {
                    $nested->whereBetween('transaction_date', [$start, $end])
                        ->orWhere(static function (Builder $fallback) use ($start, $end): void {
                            $fallback->whereNull('transaction_date')
                                ->whereBetween('created_at', [$start, $end]);
                        });
                })
                ->get(['id', 'settlements', 'transaction_date', 'created_at']);

            $volume = 0.0;
            foreach ($transactions as $tx) {
                $volume += $this->originResolver->resolveAmount($tx);
            }

            return [
                'volume' => round($volume, 2),
                'count' => $transactions->count(),
            ];
        }, ['volume' => 0.0, 'count' => 0]);
    }

    /**
     * @return array<int|string, mixed>
     */
    private function transactionEagerRelations(): array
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
     * @param  Builder<Transaction>  $query
     */
    private function scopeTransactionsToSchool(Builder $query, ?int $schoolId): void
    {
        if ($schoolId === null) {
            return;
        }

        $query->whereHas('studentTransactions', static function (Builder $stQuery) use ($schoolId): void {
            $stQuery->whereHas('enrollment', static fn (Builder $enrollment) => $enrollment->withoutSchoolScope()->where('school_id', $schoolId))
                ->orWhere(static function (Builder $studentFallback) use ($schoolId): void {
                    $studentFallback->whereNull('student_enrollment_id')
                        ->whereHas('student', static fn (Builder $student) => $student->withoutSchoolScope()->where('school_id', $schoolId));
                });
        });
    }

    /**
     * @param  Builder<Transaction>  $query
     */
    private function applyFinanceRange(Builder $query, string $range, string $schoolYear, int $semester): void
    {
        if ($range === 'term') {
            $query->forAcademicPeriod($schoolYear, $semester);

            return;
        }

        $now = CarbonImmutable::now();
        $end = $now->endOfDay();
        $start = match ($range) {
            'today' => $now->startOfDay(),
            '7d' => $now->subDays(6)->startOfDay(),
            '90d' => $now->subDays(89)->startOfDay(),
            default => $now->subDays(29)->startOfDay(),
        };

        $query->where(static function (Builder $nested) use ($start, $end): void {
            $nested->whereBetween('transaction_date', [$start, $end])
                ->orWhere(static function (Builder $fallback) use ($start, $end): void {
                    $fallback->whereNull('transaction_date')
                        ->whereBetween('created_at', [$start, $end]);
                });
        });
    }

    /**
     * @param  array<string, mixed>  $analytics
     * @return list<array{program_code: string, program_title: string, year_1: int, year_2: int, year_3: int, year_4: int, male: int, female: int, total: int}>
     */
    private function buildProgramMatrix(array $analytics): array
    {
        /** @var array<string, array{male: int, female: int}> $genderByProgram */
        $genderByProgram = [];
        foreach (collect($analytics['gender_by_program'] ?? []) as $genderRow) {
            $code = (string) (data_get($genderRow, 'program_code') ?? 'Unassigned');
            $title = (string) (data_get($genderRow, 'program_title') ?? 'Unassigned program');
            $gender = mb_strtolower((string) (data_get($genderRow, 'gender') ?? ''));
            $count = (int) (data_get($genderRow, 'count') ?? 0);
            $key = $code.'|'.$title;

            if (! isset($genderByProgram[$key])) {
                $genderByProgram[$key] = ['male' => 0, 'female' => 0];
            }

            if ($gender === 'male') {
                $genderByProgram[$key]['male'] += $count;
            } elseif ($gender === 'female') {
                $genderByProgram[$key]['female'] += $count;
            }
        }

        /** @var array<string, array{program_code: string, program_title: string, year_1: int, year_2: int, year_3: int, year_4: int, male: int, female: int, total: int}> $rows */
        $rows = [];
        foreach (collect($analytics['program_year_matrix'] ?? []) as $matrixRow) {
            $code = (string) (data_get($matrixRow, 'program_code') ?? 'Unassigned');
            $title = (string) (data_get($matrixRow, 'program_title') ?? 'Unassigned program');
            $key = $code.'|'.$title;

            if (! isset($rows[$key])) {
                $rows[$key] = [
                    'program_code' => $code,
                    'program_title' => $title,
                    'year_1' => 0,
                    'year_2' => 0,
                    'year_3' => 0,
                    'year_4' => 0,
                    'male' => (int) ($genderByProgram[$key]['male'] ?? 0),
                    'female' => (int) ($genderByProgram[$key]['female'] ?? 0),
                    'total' => 0,
                ];
            }

            $rows[$key]['year_1'] += (int) (data_get($matrixRow, 'year_1') ?? 0);
            $rows[$key]['year_2'] += (int) (data_get($matrixRow, 'year_2') ?? 0);
            $rows[$key]['year_3'] += (int) (data_get($matrixRow, 'year_3') ?? 0);
            $rows[$key]['year_4'] += (int) (data_get($matrixRow, 'year_4') ?? 0);
            $rows[$key]['total'] += (int) (data_get($matrixRow, 'total') ?? 0);
        }

        return collect($rows)
            ->sort(static fn (array $a, array $b): int => [$b['total'], $a['program_code']] <=> [$a['total'], $b['program_code']])
            ->values()
            ->all();
    }

    /**
     * @return array{
     *     total_classes: int,
     *     published_classes: int,
     *     unassigned_classes: int,
     *     waitlisted_count: int,
     *     faculty_load_rows: list<array{faculty_name: string, department: string, classes_count: int, published_count: int, pending_count: int, status: string}>
     * }
     */
    private function buildFacultyComplianceSummary(?int $schoolId, string $schoolYear, int $semester): array
    {
        $yearVariants = $this->schoolYearVariants($schoolYear);

        $totalClasses = 0;
        $publishedClasses = 0;
        $unassignedClasses = 0;
        /** @var array<string, array{faculty_name: string, department: string, classes_count: int, published_count: int}> $facultyLoads */
        $facultyLoads = [];

        try {
            $classes = Classes::query()
                ->forAcademicPeriod($schoolYear, $semester)
                ->when($schoolId !== null, static fn (Builder $query) => $query->where('classes.school_id', $schoolId))
                ->with([
                    'Faculty' => static fn ($q) => $q->withoutSchoolScope()->with([
                        'departmentRecord' => static fn ($d) => $d->withoutSchoolScope(),
                    ]),
                ])
                ->get(['id', 'school_id', 'faculty_id', 'school_year', 'semester']);

            $totalClasses = $classes->count();

            if ($totalClasses > 0) {
                $classIds = $classes->pluck('id')->all();

                $rostersByClass = ClassEnrollment::query()
                    ->activeForNotices()
                    ->whereIn('class_id', $classIds)
                    ->whereNotNull('student_id')
                    ->when($schoolId !== null, static fn (Builder $query) => $query->where('class_enrollments.school_id', $schoolId))
                    ->get(['class_id', 'student_id', 'is_grades_finalized', 'is_grades_verified'])
                    ->groupBy('class_id');

                $attemptsByClass = SubjectEnrollment::query()
                    ->whereIn('class_id', $classIds)
                    ->whereIn('school_year', $yearVariants)
                    ->where('semester', $semester)
                    ->when($schoolId !== null, static fn (Builder $query) => $query->where('school_id', $schoolId))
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
                            ->where('semester', $semester)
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
                    $isPublished = false;

                    if ($enrolledCount > 0) {
                        $classAttempts = $attemptsByClass->get($class->id, collect())->groupBy('student_id');
                        $publishedCount = 0;

                        foreach ($rosterRows as $studentId => $studentRosterRows) {
                            $isFinalized = $studentRosterRows->contains('is_grades_finalized', true);
                            $attempts = $classAttempts->get($studentId, collect());

                            if ($attempts->isEmpty()) {
                                if ($isFinalized && ! $requiresPublish) {
                                    $publishedCount++;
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
                            $isPublished = true;
                            $publishedClasses++;
                        }
                    }

                    $facultyId = is_string($class->faculty_id) ? mb_trim($class->faculty_id) : '';
                    if ($facultyId === '') {
                        $unassignedClasses++;

                        continue;
                    }

                    if (! isset($facultyLoads[$facultyId])) {
                        $faculty = $class->Faculty;
                        $department = (string) ($faculty?->departmentRecord?->code ?: ($faculty?->department ?: 'Unassigned'));

                        $facultyLoads[$facultyId] = [
                            'faculty_name' => (string) ($faculty?->full_name ?: "Faculty #{$facultyId}"),
                            'department' => $department !== '' ? $department : 'Unassigned',
                            'classes_count' => 0,
                            'published_count' => 0,
                        ];
                    }

                    $facultyLoads[$facultyId]['classes_count']++;
                    if ($isPublished) {
                        $facultyLoads[$facultyId]['published_count']++;
                    }
                }
            }
        } catch (Throwable) {
            $totalClasses = 0;
            $publishedClasses = 0;
            $unassignedClasses = 0;
            $facultyLoads = [];
        }

        $waitlistedCount = $this->safeCall(static function () use ($yearVariants, $semester, $schoolId): int {
            if (! Schema::hasTable('enrollment_class_waitlists')) {
                return 0;
            }

            return EnrollmentClassWaitlist::query()
                ->waiting()
                ->whereIn('school_year', $yearVariants)
                ->where('semester', $semester)
                ->when($schoolId !== null, static fn (Builder $query) => $query->where('school_id', $schoolId))
                ->count();
        }, 0);

        $facultyLoadRows = collect($facultyLoads)
            ->map(static function (array $entry): array {
                $pending = max(0, $entry['classes_count'] - $entry['published_count']);
                $status = match (true) {
                    $entry['classes_count'] > 0 && $pending === 0 => 'Published',
                    $entry['published_count'] > 0 => 'In Progress',
                    default => 'Pending',
                };

                return [
                    'faculty_name' => $entry['faculty_name'],
                    'department' => $entry['department'],
                    'classes_count' => $entry['classes_count'],
                    'published_count' => $entry['published_count'],
                    'pending_count' => $pending,
                    'status' => $status,
                ];
            })
            ->sort(static fn (array $a, array $b): int => [
                $b['pending_count'],
                $b['classes_count'],
                $a['faculty_name'],
            ] <=> [
                $a['pending_count'],
                $a['classes_count'],
                $b['faculty_name'],
            ])
            ->values()
            ->all();

        return [
            'total_classes' => $totalClasses,
            'published_classes' => $publishedClasses,
            'unassigned_classes' => $unassignedClasses,
            'waitlisted_count' => $waitlistedCount,
            'faculty_load_rows' => $facultyLoadRows,
        ];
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
