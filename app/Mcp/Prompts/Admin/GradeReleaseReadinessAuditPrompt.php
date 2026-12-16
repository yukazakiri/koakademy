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

#[Name('grade-release-readiness-audit')]
#[Description('Guided workflow to audit class grade finalization, student clearances, and active grade-release holds before publishing official term grades.')]
final class GradeReleaseReadinessAuditPrompt extends Prompt
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['Manage:GradeRelease', 'manage_clearance', 'View:Student']);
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
        $this->requireAnyPermission(
            $user,
            ['Manage:GradeRelease', 'manage_clearance', 'View:Student'],
            'You are not permitted to audit grade-release readiness.'
        );
        $school = $this->school();
        $termNote = mb_trim(implode(' ', array_filter([
            $request->get('school_year'),
            $request->get('semester') ? 'Semester '.$request->get('semester') : null,
        ]))) ?: 'the active academic period';

        return [
            Response::text(
                "You are auditing grade-release readiness for {$school->name} ({$school->code}). Never publish or retract grades without running preview_publish first and receiving explicit administrator confirmation."
            )->asAssistant(),
            Response::text(<<<TEXT
Audit grade-release readiness for {$termNote}:
1. Read `school://policies/active` to verify whether `requires_publish` and `requires_clearance` are enabled.
2. Call `manage-grade-release-tool` with `action="status"` to inspect class-level graded/finalized/verified/published counts.
3. Call `get-campus-analytics-tool` with `category="clearance"` to check pending clearance counts and top blocking remarks.
4. Call `manage-student-holds-tool` with `action="list"` and `status="active"` to identify any holds blocking grade release.
5. Summarize classes not yet finalized, students missing clearance, and exact next steps. Only call `preview_publish` / `publish` once the administrator selects specific students and confirms.
TEXT),
        ];
    }
}
