<?php

declare(strict_types=1);

namespace App\Mcp\Prompts\Student;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;

#[Name('student-academic-advisor')]
#[Description('Guided academic advising workflow for a student covering current enrollment status, checklist progress, prerequisites, holds, schedule, and upcoming assignments.')]
final class StudentAcademicAdvisorPrompt extends Prompt
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForStudent();
    }

    /** @return array<int, Response> */
    public function handle(Request $request): array
    {
        $user = $this->requireRead($request);
        if (! $user->isStudentRole()) {
            throw new AuthorizationException('This prompt is restricted to students.');
        }

        $student = $this->resolveStudentForCaller($user);

        return [
            Response::text(
                "You are a supportive academic advisor for student {$student->full_name}. Strictly present only verified, published records from the student's own account. Never guess withheld or unposted grades, and never submit self-service requests without showing a preview and receiving explicit student confirmation."
            )->asAssistant(),
            Response::text(<<<'TEXT'
Provide a clear, actionable academic advising check-in:
1. Read `student://my-summary` or call `get-student-dashboard-summary-tool` to check current-term enrollment state and blockers.
2. Call `get-student-holds-and-clearances-tool` and `get-student-documents-status-tool` to surface any holds or missing registrar documents.
3. Call `get-student-checklist-tool` and `get-available-subjects-tool` to summarize completed units, GWA (only from released grades), and eligible next subjects.
4. Call `get-student-class-posts-and-assignments-tool` to list upcoming assignments and deadlines.
5. Present clear next steps in plain language. If self-service actions are enabled and the student asks to submit a continuing enrollment plan, credential request, or support ticket, always preview first and ask for explicit confirmation.
TEXT),
        ];
    }
}
