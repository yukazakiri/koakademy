<?php

declare(strict_types=1);

namespace Koakademy\SchoolNotes\Mcp\Prompts;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('school-notes-digest-prompt')]
#[Description('Summarize recent school notes for the active school and highlight follow-up actions.')]
final class SchoolNotesDigestPrompt extends Prompt
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin('school-notes.view');
    }

    /**
     * @return list<Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('focus', 'Optional topic to prioritize in the digest.', required: false),
        ];
    }

    /**
     * @return list<Response>
     */
    public function handle(Request $request): array
    {
        $user = $this->requireAdmin($request);
        $this->requirePermission($user, 'school-notes.view', 'You are not permitted to view school notes.');

        $focus = is_scalar($request->get('focus')) ? mb_trim((string) $request->get('focus')) : '';

        return [
            Response::text(
                'Read `module://school-notes/summary` or call `school-notes-list-tool` for the active school, '
                .'then produce a concise action digest grouped by priority.'
                .($focus !== '' ? " Focus especially on: {$focus}." : '')
            )->asAssistant(),
        ];
    }
}
