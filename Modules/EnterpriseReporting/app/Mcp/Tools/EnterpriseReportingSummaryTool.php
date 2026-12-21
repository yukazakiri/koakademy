<?php

declare(strict_types=1);

namespace Modules\EnterpriseReporting\Mcp\Tools;

use App\Enterprise\CapabilityAccessService;
use App\Mcp\Attributes\RequiresCapability;
use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use App\Models\School;
use App\Services\GeneralSettingsService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\EnterpriseReporting\Services\ConsolidatedEnrollmentReport;

#[Name('enterprise-reporting-summary-tool')]
#[Description('Compare consolidated enrollments, unique students, and active courses across schools licensed under enterprise.consolidated-reports.')]
#[IsReadOnly]
#[RequiresCapability(ConsolidatedEnrollmentReport::CAPABILITY)]
final class EnterpriseReportingSummaryTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(
            anyPermission: 'ViewAny:StudentEnrollment',
            capability: ConsolidatedEnrollmentReport::CAPABILITY,
        );
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        $this->requireModuleCapability(ConsolidatedEnrollmentReport::CAPABILITY, $user);

        $report = app(ConsolidatedEnrollmentReport::class);
        $available = $report->availableSchools($user);

        if ($available->isEmpty()) {
            throw new AuthorizationException('You do not have licensed enterprise.consolidated-reports access for any school.');
        }

        $validated = $request->validate([
            'school_ids' => ['nullable', 'array', 'min:1', 'max:50'],
            'school_ids.*' => ['integer', 'min:1'],
            'school_year' => ['nullable', 'string', 'regex:/^\d{4}\s?-\s?\d{4}$/'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
        ]);

        $requestedIds = isset($validated['school_ids'])
            ? array_values(array_unique(array_map('intval', $validated['school_ids'])))
            : $available->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();

        $allowedIds = $available->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $capabilityAccess = app(CapabilityAccessService::class);

        foreach ($requestedIds as $schoolId) {
            if (! in_array($schoolId, $allowedIds, true)) {
                throw new AuthorizationException('Every selected school must be accessible, licensed, and enabled for enterprise.consolidated-reports.');
            }

            $school = School::query()->whereKey($schoolId)->where('is_active', true)->first();
            if (! $school instanceof School || ! $capabilityAccess->decide(ConsolidatedEnrollmentReport::CAPABILITY, $user, $school)->allowed) {
                throw new AuthorizationException('Every selected school must be accessible, licensed, and enabled for enterprise.consolidated-reports.');
            }
        }

        $settings = app(GeneralSettingsService::class);
        $schoolYear = GeneralSettingsService::normalizeSchoolYear(
            (string) ($validated['school_year'] ?? $settings->getCurrentSchoolYearString()),
        );
        $semester = (int) ($validated['semester'] ?? $settings->getCurrentSemester());

        $result = $report->generate($user, $requestedIds, $schoolYear, $semester);
        $totalEnrollments = max(0, (int) ($result['totals']['enrollments'] ?? 0));

        $rows = array_map(
            static function (array $row) use ($totalEnrollments): array {
                $enrollments = (int) ($row['enrollments'] ?? 0);

                return [
                    ...$row,
                    'enrollment_share_percent' => $totalEnrollments > 0
                        ? round(($enrollments / $totalEnrollments) * 100, 2)
                        : 0.0,
                ];
            },
            $result['rows'],
        );

        return Response::structured([
            'capability' => ConsolidatedEnrollmentReport::CAPABILITY,
            'academic_period' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
            ],
            'rows' => $rows,
            'totals' => $result['totals'],
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'school_ids' => $schema->array()->items($schema->integer()->min(1))->description('Optional list of licensed school IDs to consolidate. Defaults to all accessible licensed schools.'),
            'school_year' => $schema->string()->description('Optional school year (YYYY - YYYY). Defaults to the current academic period.'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Optional semester (1, 2, or 3). Defaults to the current academic period.'),
        ];
    }
}
