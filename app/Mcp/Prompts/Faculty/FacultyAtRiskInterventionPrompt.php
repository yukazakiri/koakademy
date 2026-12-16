<?php

declare(strict_types=1);

namespace App\Mcp\Prompts\Faculty;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('faculty-at-risk-intervention')]
#[Description('Guided workflow for faculty to identify at-risk students across their own assigned classes, review attendance/grade evidence, and draft supportive intervention outreach.')]
final class FacultyAtRiskInterventionPrompt extends Prompt
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForFaculty();
    }

    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [
            new Argument(name: 'class_id', description: 'Optional assigned class ID to focus on.', required: false),
        ];
    }

    /** @return array<int, Response> */
    public function handle(Request $request): array
    {
        ['faculty' => $faculty] = $this->requireFaculty($request);
        $classFilter = $request->get('class_id') ? 'for class_id='.$request->get('class_id') : 'across all your assigned classes';

        return [
            Response::text(
                "You are assisting Instructor {$faculty->full_name} within their assigned KoAkademy classes. Never guess attendance counts or grades, and never claim to send messages automatically without faculty approval."
            )->asAssistant(),
            Response::text(<<<TEXT
Review at-risk students {$classFilter}:
1. Call `get-my-assigned-classes-tool` (or read `faculty://my-classes`) to confirm active classes.
2. Call `get-faculty-at-risk-students-tool` to retrieve students triggering attendance (>= 3 absences or >= 4 lates) or failing grade thresholds.
3. For any high-risk student's class, inspect `get-class-attendance-summary-tool` and `get-class-grades-overview-tool` for context.
4. Present a prioritized list grouped by High vs Medium risk with concrete factual signals and supportive, non-punitive intervention outreach drafts for the instructor to review.
TEXT),
        ];
    }
}
