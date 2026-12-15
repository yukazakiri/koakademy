<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Analytics;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Services\GeneralSettingsService;
use App\Services\RegistrarAnalyticsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get official Registrar Form B/C analytics, enrollment breakdown by program/department/year/gender/status, annual graduates, and all registrar data-quality audit flags for the active school. Restricted to authorized administrators.')]
#[IsReadOnly]
final class GetRegistrarAnalyticsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?RegistrarAnalyticsService $registrarAnalytics = null,
        private ?GeneralSettingsService $settings = null,
    ) {
        $this->registrarAnalytics ??= app(RegistrarAnalyticsService::class);
        $this->settings ??= app(GeneralSettingsService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin('ViewAny:StudentEnrollment');
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        $this->requirePermission($user, 'ViewAny:StudentEnrollment', 'You are not permitted to view registrar analytics.');
        $school = $this->school();

        $validated = $request->validate([
            'school_year' => ['nullable', 'string', 'regex:/^\d{4}\s?-\s?\d{4}$/'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'course_id' => ['nullable', 'integer', 'min:1'],
            'academic_year' => ['nullable', 'integer', 'min:1', 'max:6'],
            'gender' => ['nullable', 'string', 'max:32'],
            'student_type' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', 'string', 'max:50'],
            'include_details' => ['nullable', 'boolean'],
        ]);

        $includeDetails = (bool) ($validated['include_details'] ?? false);
        if ($includeDetails) {
            $this->requirePermission($user, 'ViewAny:Student', 'You are not permitted to view student-level registrar drill-down rows.');
        }

        $departmentId = $this->resolveScopedDepartmentId(
            $user,
            isset($validated['department_id']) ? (int) $validated['department_id'] : null,
        );

        $filters = [
            'school_year' => isset($validated['school_year'])
                ? GeneralSettingsService::normalizeSchoolYear((string) $validated['school_year'])
                : $this->settings->getCurrentSchoolYearString(),
            'semester' => (int) ($validated['semester'] ?? $this->settings->getCurrentSemester()),
            'department_id' => $departmentId,
            'course_id' => isset($validated['course_id']) ? (int) $validated['course_id'] : null,
            'academic_year' => isset($validated['academic_year']) ? (int) $validated['academic_year'] : null,
            'gender' => $validated['gender'] ?? null,
            'student_type' => $validated['student_type'] ?? null,
            'status' => $validated['status'] ?? null,
        ];

        $built = $this->registrarAnalytics->build($filters, includeDetails: $includeDetails);
        $analytics = $built['analytics'];

        $canViewEquity = $this->isPlatformSuperAdmin($user) || $user->can('view_student_equity');
        if (! $canViewEquity) {
            unset($analytics['by_income_bracket'], $analytics['by_equity_group']);
        }

        if ($includeDetails && isset($analytics['detailed_enrollments']) && is_array($analytics['detailed_enrollments'])) {
            $analytics['detailed_enrollments'] = array_slice($analytics['detailed_enrollments'], 0, 50);
            $analytics['detailed_enrollments_capped_at'] = 50;
        }

        return Response::structured([
            'school' => [
                'id' => $school->id,
                'name' => $school->name,
                'code' => $school->code,
            ],
            'filters' => $filters,
            'generated_at' => $built['generatedAt'] ?? now()->toIso8601String(),
            'equity_included' => $canViewEquity,
            'analytics' => $analytics,
            'data_quality' => $built['quality'] ?? [],
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'school_year' => $schema->string()->description('Optional school year (YYYY - YYYY). Defaults to current academic period.'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Optional semester (1, 2, or 3). Defaults to current period.'),
            'department_id' => $schema->integer()->min(1)->description('Optional department filter (enforced automatically for DepartmentHead/ProgramChair).'),
            'course_id' => $schema->integer()->min(1)->description('Optional course/program ID filter.'),
            'academic_year' => $schema->integer()->min(1)->max(6)->description('Optional year level filter.'),
            'gender' => $schema->string()->description('Optional sex/gender filter.'),
            'student_type' => $schema->string()->description('Optional student type filter.'),
            'status' => $schema->string()->description('Optional enrollment status filter.'),
            'include_details' => $schema->boolean()->description('Include up to 50 student-level rows (requires ViewAny:Student permission). Default false.'),
        ];
    }
}
