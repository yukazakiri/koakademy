<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Analytics;

use App\Enterprise\CapabilityAccessService;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\School;
use App\Services\GeneralSettingsService;
use App\Services\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\EnterpriseReporting\Services\ConsolidatedEnrollmentReport;

#[Description('Generate a consolidated multi-school enrollment summary across organizations the caller is explicitly licensed and authorized to access under enterprise.consolidated-reports.')]
#[IsReadOnly]
final class GetConsolidatedMultiSchoolReportTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?GeneralSettingsService $settings = null,
        private ?CapabilityAccessService $capabilityAccess = null,
    ) {
        $this->settings ??= app(GeneralSettingsService::class);
        $this->capabilityAccess ??= app(CapabilityAccessService::class);
    }

    public function shouldRegister(): bool
    {
        if (! class_exists(ConsolidatedEnrollmentReport::class)) {
            return false;
        }

        $user = $this->currentRegistrationUser();
        if ($user === null) {
            return true;
        }

        if (! $this->canRegisterForAdmin()) {
            return false;
        }

        $tenantContext = app(TenantContext::class);
        if (! $tenantContext->canAccessAllOrganizations() && ! $user->is_super_admin) {
            return app(ConsolidatedEnrollmentReport::class)->availableSchools($user)->count() > 1;
        }

        return true;
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);

        if (! class_exists(ConsolidatedEnrollmentReport::class)) {
            throw new AuthorizationException('Enterprise consolidated reporting module is not available.');
        }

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
            : $available->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();

        $allowedIds = $available->pluck('id')->map(fn ($id): int => (int) $id)->all();
        foreach ($requestedIds as $schoolId) {
            if (! in_array($schoolId, $allowedIds, true)) {
                throw new AuthorizationException('Every selected school must be accessible, licensed, and enabled for enterprise.consolidated-reports.');
            }

            $school = School::query()->whereKey($schoolId)->where('is_active', true)->first();
            if (! $school instanceof School || ! $this->capabilityAccess->decide(ConsolidatedEnrollmentReport::CAPABILITY, $user, $school)->allowed) {
                throw new AuthorizationException('Every selected school must be accessible, licensed, and enabled for enterprise.consolidated-reports.');
            }
        }

        $schoolYear = GeneralSettingsService::normalizeSchoolYear(
            (string) ($validated['school_year'] ?? $this->settings->getCurrentSchoolYearString()),
        );
        $semester = (int) ($validated['semester'] ?? $this->settings->getCurrentSemester());

        $result = $report->generate($user, $requestedIds, $schoolYear, $semester);

        return Response::structured([
            'academic_period' => [
                'school_year' => $schoolYear,
                'semester' => $semester,
            ],
            'rows' => $result['rows'],
            'totals' => $result['totals'],
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'school_ids' => $schema->array()->items($schema->integer()->min(1))->description('Optional list of school IDs to consolidate. Defaults to all licensed accessible schools.'),
            'school_year' => $schema->string()->description('Optional school year (YYYY - YYYY). Defaults to current period.'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Optional semester (1, 2, or 3). Defaults to current period.'),
        ];
    }
}
