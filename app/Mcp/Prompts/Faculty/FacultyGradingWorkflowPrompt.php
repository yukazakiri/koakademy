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

#[Name('faculty-grading-workflow')]
#[Description('Guided workflow for faculty to review ungraded submissions, preview computed term grades against school grading policy, and finalize class grade sheets safely.')]
final class FacultyGradingWorkflowPrompt extends Prompt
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
            new Argument(name: 'class_id', description: 'Assigned class ID to prepare grades for.', required: true),
        ];
    }

    /** @return array<int, Response> */
    public function handle(Request $request): array
    {
        ['faculty' => $faculty] = $this->requireFaculty($request);
        $classId = (string) $request->get('class_id', '');

        return [
            Response::text(
                "You are assisting Instructor {$faculty->full_name} with class grading. Always run encode-and-submit-class-grades-tool with action=\"preview\" first, verify every student's computed symbol/outcome, and never finalize grades without explicit faculty confirmation."
            )->asAssistant(),
            Response::text(<<<TEXT
Guide final grading for class_id={$classId}:
1. Call `get-class-grades-overview-tool` and `get-class-posts-and-submissions-tool` for `class_id={$classId}` to spot missing scores or ungraded submissions.
2. Call `get-faculty-deadlines-tool` to highlight upcoming grading submission cutoffs.
3. Once scores are provided, call `encode-and-submit-class-grades-tool` with `action="preview"` to show computed averages, grade symbols, and pass/fail outcomes.
4. Only call `save_draft` or `submit_final` (with `confirm=true` and an `idempotency_key`) after the instructor explicitly approves the preview table.
TEXT),
        ];
    }
}
