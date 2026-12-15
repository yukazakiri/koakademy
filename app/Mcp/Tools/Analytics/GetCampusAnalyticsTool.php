<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Analytics;

use App\Enums\StudentStatus;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Mcp\Resources\Apps\ExecutiveAnalyticsApp;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\GradeReleaseClearance;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Services\EnrollmentBillingService;
use App\Services\GeneralSettingsService;
use App\Services\RegistrarAnalyticsService;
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

#[Description('Query live, school-scoped institutional analytics across overview, enrollment, demographics, clearance, finance, faculty, retention_attrition, and data_quality_digest. Restricted to administrators. Never fabricates figures; reports unavailable metrics explicitly.')]
#[IsReadOnly]
#[RendersApp(resource: ExecutiveAnalyticsApp::class)]
final class GetCampusAnalyticsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?GeneralSettingsService $settings = null,
        private ?RegistrarAnalyticsService $registrarAnalytics = null,
        private ?EnrollmentBillingService $billing = null,
    ) {
        $this->settings ??= app(GeneralSettingsService::class);
        $this->registrarAnalytics ??= app(RegistrarAnalyticsService::class);
        $this->billing ??= app(EnrollmentBillingService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin();
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        $school = $this->school();

        $validated = $request->validate([
            'category' => ['required', 'string', 'in:overview,enrollment,demographics,clearance,finance,faculty,retention_attrition,data_quality_digest'],
            'school_year' => ['nullable', 'string', 'regex:/^\d{4}\s?-\s?\d{4}$/'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'department_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $category = (string) $validated['category'];
        $departmentId = $this->resolveScopedDepartmentId(
            $user,
            isset($validated['department_id']) ? (int) $validated['department_id'] : null,
        );

        if ($category === 'finance') {
            $this->requireAnyPermission(
                $user,
                ['View:Cashier', 'view_tuition_fees', 'view_payments'],
                'You are not permitted to access financial analytics.'
            );
        }

        if (in_array($category, ['enrollment', 'data_quality_digest'], true)) {
            $this->requirePermission(
                $user,
                'ViewAny:StudentEnrollment',
                'You are not permitted to access enrollment analytics.'
            );
        }

        $schoolYear = GeneralSettingsService::normalizeSchoolYear(
            (string) ($validated['school_year'] ?? $this->settings->getCurrentSchoolYearString()),
        );
        $semester = (int) ($validated['semester'] ?? $this->settings->getCurrentSemester());
        $period = [
            'school_year' => $schoolYear,
            'semester' => $semester,
            'label' => sprintf('%s · Semester %d', $schoolYear, $semester),
        ];

        $canViewEquity = $this->isPlatformSuperAdmin($user) || $user->can('view_student_equity');

        $payload = match ($category) {
            'overview' => $this->overview($school->id, $period, $departmentId),
            'enrollment' => $this->enrollment($period, $departmentId),
            'demographics' => $this->demographics($school->id, $period, $departmentId, $canViewEquity),
            'clearance' => $this->clearance($school->id, $period, $departmentId),
            'finance' => $this->finance($school->id, $period, $departmentId),
            'faculty' => $this->faculty($school->id, $period, $departmentId),
            'retention_attrition' => $this->retentionAttrition($school->id, $period, $departmentId),
            'data_quality_digest' => $this->dataQualityDigest($period, $departmentId),
        };

        return Response::structured([
            'category' => $category,
            'school' => [
                'id' => $school->id,
                'name' => $school->name,
                'code' => $school->code,
            ],
            'department_id' => $departmentId,
            ...$payload,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'category' => $schema->string()
                ->enum(['overview', 'enrollment', 'demographics', 'clearance', 'finance', 'faculty', 'retention_attrition', 'data_quality_digest'])
                ->required()
                ->description('Analytics category to compute from live school data.'),
            'school_year' => $schema->string()->description('Optional school year (YYYY - YYYY). Defaults to current period.'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Optional semester (1, 2, or 3). Defaults to current period.'),
            'department_id' => $schema->integer()->min(1)->description('Optional department ID filter (pinned automatically for DepartmentHead/ProgramChair).'),
        ];
    }

    /**
     * @return Builder<Student>
     */
    private function scopedStudents(int $schoolId, ?int $departmentId): Builder
    {
        $query = Student::query()
            ->withoutSchoolScope()
            ->where('school_id', $schoolId);

        if ($departmentId !== null) {
            $query->whereHas('Course', fn (Builder $q) => $q->withoutSchoolScope()->where('department_id', $departmentId));
        }

        return $query;
    }

    /**
     * @param  array{school_year: string, semester: int, label: string}  $period
     * @return array<string, mixed>
     */
    private function overview(int $schoolId, array $period, ?int $departmentId): array
    {
        $students = $this->scopedStudents($schoolId, $departmentId);
        $studentIds = (clone $students)->select('id');

        $totalStudents = (clone $students)->count();
        $enrolledStudents = (clone $students)->where('status', StudentStatus::Enrolled->value)->count();
        $applicants = (clone $students)->where('status', StudentStatus::Applicant->value)->count();
        $graduated = (clone $students)->where('status', StudentStatus::Graduated->value)->count();
        $attrition = (clone $students)
            ->whereIn('status', [StudentStatus::Dropped->value, StudentStatus::Withdrawn->value])
            ->count();

        $activeClasses = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $schoolId)
            ->whereIn('school_year', [$period['school_year'], str_replace(' ', '', $period['school_year'])])
            ->where('semester', $period['semester'])
            ->count();

        $activeFaculty = Faculty::query()
            ->withoutSchoolScope()
            ->where('school_id', $schoolId)
            ->count();

        $pendingClearances = GradeReleaseClearance::query()
            ->where('school_year', $period['school_year'])
            ->where('semester', $period['semester'])
            ->where('is_cleared', false)
            ->whereIn('student_id', $studentIds)
            ->count();

        return [
            'academic_period' => $period,
            'headline_metrics' => [
                'total_student_population' => $totalStudents,
                'currently_enrolled' => $enrolledStudents,
                'applicants' => $applicants,
                'graduates' => $graduated,
                'attrition_current_status' => $attrition,
                'faculty_count' => $activeFaculty,
                'classes_running_this_term' => $activeClasses,
                'pending_clearances' => $pendingClearances,
            ],
            'enrolled_share_of_population_percent' => $totalStudents > 0
                ? round(($enrolledStudents / $totalStudents) * 100, 1)
                : null,
            'unavailable' => [],
        ];
    }

    /**
     * @param  array{school_year: string, semester: int, label: string}  $period
     * @return array<string, mixed>
     */
    private function enrollment(array $period, ?int $departmentId): array
    {
        $built = $this->registrarAnalytics->build([
            'school_year' => $period['school_year'],
            'semester' => $period['semester'],
            'department_id' => $departmentId,
        ]);

        $analytics = $built['analytics'];
        $current = (int) ($analytics['current_semester_count'] ?? 0);
        $previous = (int) ($analytics['previous_semester_count'] ?? 0);
        $schoolYearCount = (int) ($analytics['current_school_year_count'] ?? 0);

        return [
            'academic_period' => $period,
            'current_term_enrollments' => $current,
            'school_year_enrollments' => $schoolYearCount,
            'previous_term_enrollments' => $previous,
            'term_over_term_growth_percent' => $previous > 0
                ? round((($current - $previous) / $previous) * 100, 1)
                : null,
            'by_program' => $this->labelCounts($analytics['by_program'] ?? [], 'program', 'title'),
            'by_department' => $this->labelCounts($analytics['by_department'] ?? [], 'department'),
            'by_year_level' => $this->labelCounts($analytics['by_year_level'] ?? [], 'year_level', null, 'Year '),
            'by_student_type' => $this->labelCounts($analytics['by_student_type'] ?? [], 'student_type', null, '', true),
            'by_status' => $this->labelCounts($analytics['by_status'] ?? [], 'status'),
            'unavailable' => $previous === 0
                ? ['term_over_term_growth_percent' => 'No prior-term enrollments recorded for comparison.']
                : [],
        ];
    }

    /**
     * @param  array{school_year: string, semester: int, label: string}  $period
     * @return array<string, mixed>
     */
    private function demographics(int $schoolId, array $period, ?int $departmentId, bool $canViewEquity): array
    {
        $enrolled = $this->scopedStudents($schoolId, $departmentId)
            ->where('status', StudentStatus::Enrolled->value);

        $result = [
            'academic_period' => $period,
            'note' => 'Distributions are computed over currently enrolled students in the active school scope.',
            'by_gender' => $this->distribution(clone $enrolled, 'gender', ['unspecified']),
            'by_year_level' => $this->distribution(clone $enrolled, 'academic_year'),
            'by_scholarship' => $this->distribution(clone $enrolled, 'scholarship_type', ['none']),
            'by_region_of_origin' => $this->distribution(clone $enrolled, 'region_of_origin', [], 15),
            'by_student_type' => $this->distribution(clone $enrolled, 'student_type'),
            'unavailable' => [],
        ];

        if ($canViewEquity) {
            $result['equity_groups'] = [
                'indigenous_person' => (clone $enrolled)->where('is_indigenous_person', true)->count(),
                'person_with_disability' => (clone $enrolled)->where('is_pwd', true)->count(),
                'solo_parent' => (clone $enrolled)->where('is_solo_parent', true)->count(),
                'underprivileged' => (clone $enrolled)->where('is_underprivileged', true)->count(),
                'first_generation' => (clone $enrolled)->where('is_first_generation', true)->count(),
            ];
        } else {
            $result['unavailable']['equity_groups'] = 'Restricted to accounts with view_student_equity permission.';
        }

        return $result;
    }

    /**
     * @param  array{school_year: string, semester: int, label: string}  $period
     * @return array<string, mixed>
     */
    private function clearance(int $schoolId, array $period, ?int $departmentId): array
    {
        $studentIds = $this->scopedStudents($schoolId, $departmentId)->select('id');
        $current = GradeReleaseClearance::query()
            ->where('school_year', $period['school_year'])
            ->where('semester', $period['semester'])
            ->whereIn('student_id', $studentIds);

        $cleared = (clone $current)->where('is_cleared', true)->count();
        $pending = (clone $current)->where('is_cleared', false)->count();
        $total = $cleared + $pending;

        $reasons = (clone $current)
            ->where('is_cleared', false)
            ->whereNotNull('remarks')
            ->whereRaw("TRIM(COALESCE(remarks, '')) <> ''")
            ->select('remarks')
            ->get()
            ->map(static fn ($record): array => array_filter(array_map(
                'trim',
                preg_split('/[;,\n]+/', (string) $record->remarks) ?: [],
            )))
            ->flatten()
            ->map(static fn (string $reason): string => mb_trim($reason))
            ->filter(static fn (string $reason): bool => $reason !== '')
            ->countBy()
            ->sortDesc()
            ->take(10)
            ->map(static fn (int $count, string $reason): array => ['reason' => $reason, 'count' => $count])
            ->values()
            ->all();

        return [
            'academic_period' => $period,
            'clearances_recorded_this_term' => $total,
            'cleared_count' => $cleared,
            'pending_count' => $pending,
            'completion_rate_percent' => $total > 0 ? round(($cleared / $total) * 100, 1) : null,
            'top_pending_reasons' => $reasons,
            'unavailable' => $total === 0
                ? ['completion_rate_percent' => 'No grade-release clearance records exist for this term.']
                : [],
        ];
    }

    /**
     * @param  array{school_year: string, semester: int, label: string}  $period
     * @return array<string, mixed>
     */
    private function finance(int $schoolId, array $period, ?int $departmentId): array
    {
        $studentIds = $this->scopedStudents($schoolId, $departmentId)->select('id');
        $tuition = StudentTuition::query()
            ->whereIn('school_year', [$period['school_year'], str_replace(' ', '', $period['school_year'])])
            ->where('semester', $period['semester'])
            ->whereIn('student_id', $studentIds);

        $recordsInScope = (clone $tuition)->count();
        $assessed = (float) (clone $tuition)->sum('overall_tuition');
        $adjustments = (float) (clone $tuition)->sum('assessment_adjustment');
        $paid = $this->billing->aggregatePaid(
            (clone $tuition)->get(['id', 'paid', 'paid_transaction_baseline', 'overall_tuition']),
        );

        $currency = GeneralSetting::query()->first()?->currency;

        return [
            'academic_period' => $period,
            'currency' => filled($currency) ? (string) $currency : 'PHP',
            'records_in_scope' => $recordsInScope,
            'assessed_tuition' => round($assessed, 2),
            'tuition_adjustments' => round($adjustments, 2),
            'collected_payments' => round($paid, 2),
            'outstanding_balance' => round(max(0.0, $assessed - $paid), 2),
            'collection_efficiency_percent' => $assessed > 0 ? round(($paid / $assessed) * 100, 1) : null,
            'unavailable' => $recordsInScope === 0
                ? ['assessed_tuition' => 'No tuition records exist in this school scope for the requested term.']
                : [],
        ];
    }

    /**
     * @param  array{school_year: string, semester: int, label: string}  $period
     * @return array<string, mixed>
     */
    private function faculty(int $schoolId, array $period, ?int $departmentId): array
    {
        $classes = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $schoolId)
            ->whereIn('school_year', [$period['school_year'], str_replace(' ', '', $period['school_year'])])
            ->where('semester', $period['semester']);

        $totalFaculty = Faculty::query()
            ->withoutSchoolScope()
            ->where('school_id', $schoolId)
            ->count();

        $totalClasses = (clone $classes)->count();
        $assignedClasses = (clone $classes)->whereNotNull('faculty_id')->count();
        $distinctInstructors = (clone $classes)->whereNotNull('faculty_id')->distinct()->count('faculty_id');

        return [
            'academic_period' => $period,
            'department_note' => $departmentId !== null ? 'Faculty counts are campus-wide because faculty department labels are free-text.' : null,
            'faculty_count' => $totalFaculty,
            'classes_this_term' => $totalClasses,
            'classes_with_assigned_instructor' => $assignedClasses,
            'unassigned_classes' => $totalClasses - $assignedClasses,
            'distinct_instructors_teaching' => $distinctInstructors,
            'instructors_without_classes' => max(0, $totalFaculty - $distinctInstructors),
            'average_classes_per_instructor' => $distinctInstructors > 0
                ? round($assignedClasses / $distinctInstructors, 1)
                : null,
            'unavailable' => $totalFaculty === 0
                ? ['faculty_count' => 'No faculty records exist for this school.']
                : [],
        ];
    }

    /**
     * @param  array{school_year: string, semester: int, label: string}  $period
     * @return array<string, mixed>
     */
    private function retentionAttrition(int $schoolId, array $period, ?int $departmentId): array
    {
        $students = $this->scopedStudents($schoolId, $departmentId);
        $studentIds = (clone $students)->select('id');

        [$prevSchoolYear, $prevSemester] = $this->previousPeriod($period['school_year'], $period['semester']);

        $previousCohortIds = StudentEnrollment::query()
            ->withoutSchoolScope()
            ->where('school_id', $schoolId)
            ->whereIn('student_id', $studentIds)
            ->forAcademicPeriod($prevSchoolYear, $prevSemester)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->distinct()
            ->pluck('student_id');

        $currentCohortIds = StudentEnrollment::query()
            ->withoutSchoolScope()
            ->where('school_id', $schoolId)
            ->whereIn('student_id', $studentIds)
            ->forAcademicPeriod($period['school_year'], $period['semester'])
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->distinct()
            ->pluck('student_id');

        $graduatedFromPrev = $previousCohortIds->isEmpty()
            ? 0
            : Student::query()
                ->withoutSchoolScope()
                ->where('school_id', $schoolId)
                ->whereIn('id', $previousCohortIds)
                ->where('status', StudentStatus::Graduated->value)
                ->count();

        $returningCount = $previousCohortIds->intersect($currentCohortIds)->count();
        $eligibleBase = max(0, $previousCohortIds->count() - $graduatedFromPrev);
        $retentionRate = $eligibleBase > 0 ? round(($returningCount / $eligibleBase) * 100, 1) : null;

        $statusBreakdown = [
            'enrolled' => (clone $students)->where('status', StudentStatus::Enrolled->value)->count(),
            'dropped' => (clone $students)->where('status', StudentStatus::Dropped->value)->count(),
            'withdrawn' => (clone $students)->where('status', StudentStatus::Withdrawn->value)->count(),
            'on_leave' => (clone $students)->where('status', StudentStatus::OnLeave->value)->count(),
            'graduated' => (clone $students)->where('status', StudentStatus::Graduated->value)->count(),
        ];

        $attritionByCategory = $this->distribution(
            (clone $students)->whereNotNull('attrition_category')->where('attrition_category', '!=', ''),
            'attrition_category',
        );

        return [
            'academic_period' => $period,
            'previous_period' => [
                'school_year' => $prevSchoolYear,
                'semester' => $prevSemester,
            ],
            'previous_term_cohort_size' => $previousCohortIds->count(),
            'graduated_excluded_from_base' => $graduatedFromPrev,
            'eligible_returning_base' => $eligibleBase,
            'returning_students_count' => $returningCount,
            'term_to_term_retention_rate_percent' => $retentionRate,
            'status_breakdown' => $statusBreakdown,
            'attrition_by_category' => $attritionByCategory,
            'unavailable' => $eligibleBase === 0
                ? ['term_to_term_retention_rate_percent' => 'No non-graduated enrollments found in the immediately preceding term to compute retention.']
                : [],
        ];
    }

    /**
     * @param  array{school_year: string, semester: int, label: string}  $period
     * @return array<string, mixed>
     */
    private function dataQualityDigest(array $period, ?int $departmentId): array
    {
        $built = $this->registrarAnalytics->build([
            'school_year' => $period['school_year'],
            'semester' => $period['semester'],
            'department_id' => $departmentId,
        ]);

        return [
            'academic_period' => $period,
            'flags' => $built['quality'] ?? [],
            'generated_at' => $built['generatedAt'] ?? now()->toIso8601String(),
            'unavailable' => [],
        ];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function previousPeriod(string $schoolYear, int $semester): array
    {
        if ($semester > 1) {
            return [$schoolYear, $semester - 1];
        }

        if (preg_match('/^(\d{4})\s*-\s*(\d{4})$/', $schoolYear, $matches) === 1) {
            $start = (int) $matches[1] - 1;
            $end = (int) $matches[2] - 1;

            return ["{$start} - {$end}", 2];
        }

        return [$schoolYear, 1];
    }

    /**
     * @param  Builder<Student>  $query
     * @param  array<int, string>  $normaliseBlankTo
     * @return list<array{label: string, value: int}>
     */
    private function distribution(Builder $query, string $column, array $normaliseBlankTo = [], int $limit = 50): array
    {
        $rows = $query
            ->toBase()
            ->select($column)
            ->selectRaw('COUNT(*) as aggregate')
            ->groupBy($column)
            ->orderByDesc('aggregate')
            ->limit($limit)
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $raw = $row->{$column};
            $value = is_string($raw) ? mb_trim($raw) : $raw;
            $label = in_array($value, ['', null], true)
                ? ($normaliseBlankTo[0] ?? 'Unspecified')
                : (string) $value;

            $out[] = [
                'label' => ucwords(str_replace('_', ' ', $label)),
                'value' => (int) $row->aggregate,
            ];
        }

        return $out;
    }

    /**
     * @param  iterable<mixed>  $rows
     * @return list<array{label: string, title: string|null, value: int}>
     */
    private function labelCounts(iterable $rows, string $labelKey, ?string $titleKey = null, string $prefix = '', bool $humanise = false): array
    {
        $out = [];
        foreach ($rows as $row) {
            $data = is_array($row) ? $row : (array) $row;
            $label = (string) ($data[$labelKey] ?? 'Unassigned');
            $label = $humanise ? ucwords(str_replace('_', ' ', $label)) : $prefix.$label;

            $out[] = [
                'label' => $label,
                'title' => $titleKey === null ? null : (string) ($data[$titleKey] ?? ''),
                'value' => (int) ($data['count'] ?? 0),
            ];
        }

        return $out;
    }
}
