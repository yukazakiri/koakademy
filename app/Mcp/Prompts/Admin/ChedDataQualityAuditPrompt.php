<?php

declare(strict_types=1);

namespace App\Mcp\Prompts\Admin;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('ched-data-quality-audit')]
#[Description('Guided registrar workflow for auditing CHED Form B/C completeness, duplicate student clusters, and missing student documents before regulatory submission.')]
final class ChedDataQualityAuditPrompt extends Prompt
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin('ViewAny:StudentEnrollment');
    }

    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [
            new Argument(name: 'school_year', description: 'Optional academic year (YYYY - YYYY).', required: false),
            new Argument(name: 'semester', description: 'Optional semester (1, 2, or 3).', required: false),
        ];
    }

    /** @return array<int, Response> */
    public function handle(Request $request): array
    {
        $user = $this->requireAdmin($request);
        $this->requirePermission($user, 'ViewAny:StudentEnrollment', 'You are not permitted to run CHED data quality audits.');
        $school = $this->school();

        return [
            Response::text(
                "You are conducting a registrar data-quality audit for {$school->name} ({$school->code}). Keep drill-downs minimal and privacy-respecting; always preview duplicate merges before any commit."
            )->asAssistant(),
            Response::text(<<<'TEXT'
Run a comprehensive registrar & CHED Form B/C data-quality audit:
1. Call `get-registrar-analytics-tool` (with `include_details=false`) to inspect Form B/C control totals and all data-quality flags.
2. Call `preview-and-merge-duplicate-students-tool` with `action="list_clusters"` to uncover duplicate student identity clusters.
3. Call `manage-student-document-review-tool` with `action="list"` to see pending student document verifications.
4. Report each data-quality deficiency with exact counts, prioritized cleanup actions, and whether any duplicate merge needs a preview plan before committing.
TEXT),
        ];
    }
}
