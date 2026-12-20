<?php

declare(strict_types=1);

namespace Modules\EnterpriseReporting\Mcp\Prompts;

use App\Mcp\Attributes\RequiresCapability;
use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;
use Modules\EnterpriseReporting\Services\ConsolidatedEnrollmentReport;

#[Name('enterprise-reporting-executive-brief-prompt')]
#[Description('Prepare an executive consolidated multi-school enrollment brief across licensed schools.')]
#[RequiresCapability(ConsolidatedEnrollmentReport::CAPABILITY)]
final class EnterpriseReportingExecutiveBriefPrompt extends Prompt
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(
            anyPermission: 'ViewAny:StudentEnrollment',
            capability: ConsolidatedEnrollmentReport::CAPABILITY,
        );
    }

    /**
     * @return list<Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('school_year', 'Optional school year (YYYY - YYYY).', required: false),
            new Argument('semester', 'Optional semester (1, 2, or 3).', required: false),
        ];
    }

    /**
     * @return list<Response>
     */
    public function handle(Request $request): array
    {
        $user = $this->requireAdmin($request);
        $this->requireModuleCapability(ConsolidatedEnrollmentReport::CAPABILITY, $user);

        $schoolYear = is_scalar($request->get('school_year')) ? mb_trim((string) $request->get('school_year')) : '';
        $semester = is_scalar($request->get('semester')) ? mb_trim((string) $request->get('semester')) : '';
        $periodNote = ($schoolYear !== '' || $semester !== '')
            ? " Target period: school_year={$schoolYear}, semester={$semester}."
            : ' Use the current academic period by default.';

        return [
            Response::text(
                '1. Read `module://enterprise-reporting/licensed-schools` to inspect the licensed campuses accessible to this executive.'."\n"
                .'2. Call `enterprise-reporting-summary-tool` to retrieve live enrollment, unique student, course, and enrollment-share metrics.'."\n"
                .'3. Present a clear markdown comparison table and highlight campus concentration without fabricating any unreturned metrics.'.$periodNote
            )->asAssistant(),
        ];
    }
}
