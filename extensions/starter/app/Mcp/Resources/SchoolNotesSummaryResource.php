<?php

declare(strict_types=1);

namespace Koakademy\SchoolNotes\Mcp\Resources;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Koakademy\SchoolNotes\Models\SchoolNote;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('school-notes-summary')]
#[Uri('module://school-notes/summary')]
#[MimeType('application/json')]
#[Description('Read-only JSON summary of school-scoped notes for the active school.')]
final class SchoolNotesSummaryResource extends Resource
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin('school-notes.view');
    }

    public function handle(Request $request): Response
    {
        $user = $this->requireAdmin($request);
        $this->requirePermission($user, 'school-notes.view', 'You are not permitted to view school notes.');

        $school = $this->school();
        $count = SchoolNote::query()->where('school_id', $school->id)->count();
        $latest = SchoolNote::query()
            ->where('school_id', $school->id)
            ->latest('id')
            ->limit(5)
            ->get(['id', 'body', 'created_at'])
            ->map(static fn (SchoolNote $note): array => [
                'id' => $note->id,
                'body' => $note->body,
                'created_at' => $note->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return Response::text((string) json_encode([
            'school_id' => $school->id,
            'school_name' => $school->name,
            'notes_count' => $count,
            'recent_notes' => $latest,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
