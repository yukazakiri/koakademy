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

#[Name('triage-pending-operations')]
#[Description('Guided workflow for school administrators to inspect all pending operational queues, prioritize blockers, and safely preview before committing any actions.')]
final class TriagePendingOperationsPrompt extends Prompt
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin();
    }

    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [
            new Argument(
                name: 'focus',
                description: 'Optional focus area (all, enrollments, finance, registrar, scheduling, support).',
                required: false,
            ),
        ];
    }

    /** @return array<int, Response> */
    public function handle(Request $request): array
    {
        $this->requireAdmin($request);
        $school = $this->school();
        $focus = mb_trim((string) $request->get('focus', 'all'));

        return [
            Response::text(
                "You are assisting an authorized KoAkademy administrator for {$school->name} ({$school->code}). Follow strict school-scoped, preview-before-commit governance: never fabricate records, never mutate without explicit administrator confirmation and an idempotency key, and respect permission boundaries."
            )->asAssistant(),
            Response::text(<<<TEXT
Run a structured administrative operations triage (focus: {$focus}):
1. Call `get-my-context-tool` to confirm the caller's role, school, academic period, and write permissions.
2. Call `list-admin-action-queues-tool` to retrieve live queue counts and top pending items across enrollments, load changes, tuition update requests, credential requests, student document reviews, holds, schedule conflicts, and help tickets.
3. Read `school://policies/active` if any deadline, grading, or pipeline policy affects the pending items.
4. Present a prioritized triage summary grouped by urgency (blocking items first), naming exact record IDs and recommended next steps.
5. Wait for the administrator to choose an item before running any `preview` action; never call a `commit`/`approve`/`publish`/`override` mutation without explicit confirmation.
TEXT),
        ];
    }
}
