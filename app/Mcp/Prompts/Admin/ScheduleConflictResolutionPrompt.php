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

#[Name('schedule-conflict-resolution')]
#[Description('Guided workflow to detect room, faculty, and cohort-section conflicts, rank open replacement rooms/slots, and preview timetable updates before committing.')]
final class ScheduleConflictResolutionPrompt extends Prompt
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin('ViewAny:Classes');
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
        $this->requirePermission($user, 'ViewAny:Classes', 'You are not permitted to run schedule conflict resolution workflows.');
        $school = $this->school();

        return [
            Response::text(
                "You are resolving scheduling conflicts for {$school->name} ({$school->code}). Always call resolve-schedule-conflict-tool with action=\"suggest\" first and obtain explicit administrator confirmation before applying schedule changes."
            )->asAssistant(),
            Response::text(<<<'TEXT'
Run a guided schedule conflict resolution pass:
1. Call `get-scheduling-analytics-tool` to retrieve active conflicts (room, faculty, cohort-section), overcrowded sessions, unassigned rooms, and unscheduled classes.
2. For the highest-impact conflicts, call `resolve-schedule-conflict-tool` with `action="suggest"` using the conflicting `schedule_id`.
3. Present each conflict alongside the top conflict-free room or time-slot options (noting capacity fit and building match).
4. Once the administrator selects an option, call `resolve-schedule-conflict-tool` with `action="apply"`, `confirm=true`, and a unique `idempotency_key`, then re-run `get-scheduling-analytics-tool` to confirm the conflict count dropped.
TEXT),
        ];
    }
}
