<?php

declare(strict_types=1);

namespace Modules\EnterpriseReporting\Mcp\Resources;

use App\Mcp\Attributes\RequiresCapability;
use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use App\Models\School;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;
use Modules\EnterpriseReporting\Services\ConsolidatedEnrollmentReport;

#[Name('enterprise-reporting-licensed-schools')]
#[Uri('module://enterprise-reporting/licensed-schools')]
#[MimeType('application/json')]
#[Description('List active schools the caller is authorized and licensed to include in consolidated multi-school reports.')]
#[RequiresCapability(ConsolidatedEnrollmentReport::CAPABILITY)]
final class EnterpriseReportingSchoolsResource extends Resource
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(
            anyPermission: 'ViewAny:StudentEnrollment',
            capability: ConsolidatedEnrollmentReport::CAPABILITY,
        );
    }

    public function handle(Request $request): Response
    {
        $user = $this->requireAdmin($request);
        $this->requireModuleCapability(ConsolidatedEnrollmentReport::CAPABILITY, $user);

        $schools = app(ConsolidatedEnrollmentReport::class)
            ->availableSchools($user)
            ->map(static fn (School $school): array => [
                'id' => $school->id,
                'name' => $school->name,
                'code' => $school->code,
            ])
            ->values()
            ->all();

        return Response::text((string) json_encode([
            'capability' => ConsolidatedEnrollmentReport::CAPABILITY,
            'schools_count' => count($schools),
            'schools' => $schools,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
