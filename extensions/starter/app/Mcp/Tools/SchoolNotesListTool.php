<?php

declare(strict_types=1);

namespace Koakademy\SchoolNotes\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Koakademy\SchoolNotes\Models\SchoolNote;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('school-notes-list-tool')]
#[Description('List school-scoped notes within the active school.')]
#[IsReadOnly]
final class SchoolNotesListTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin('school-notes.view');
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        $this->requirePermission($user, 'school-notes.view', 'You are not permitted to view school notes.');

        $school = $this->school();

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $notes = SchoolNote::query()
            ->where('school_id', $school->id)
            ->latest('id')
            ->limit($limit)
            ->get(['id', 'school_id', 'created_by', 'body', 'created_at'])
            ->map(static fn (SchoolNote $note): array => [
                'id' => $note->id,
                'school_id' => $note->school_id,
                'created_by' => $note->created_by,
                'body' => $note->body,
                'created_at' => $note->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return Response::structured([
            'school_id' => $school->id,
            'count' => count($notes),
            'notes' => $notes,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->min(1)->max(50)->description('Maximum number of school notes to return (1-50).'),
        ];
    }
}
