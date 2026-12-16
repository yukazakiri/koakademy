<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Student;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\HelpTicket;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List the authenticated student\'s own campus help tickets and staff replies. Strictly self-scoped.')]
#[IsReadOnly]
final class ListMyHelpTicketsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForStudent();
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);
        if (! $user->isStudentRole()) {
            throw new AuthorizationException('This tool is restricted to students.');
        }

        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:open,in_progress,resolved,closed,all'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:30'],
        ]);

        $query = HelpTicket::query()
            ->where('user_id', $user->id)
            ->with('replies.user:id,name');

        $status = (string) ($validated['status'] ?? 'all');
        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $tickets = $query->latest('id')->limit((int) ($validated['limit'] ?? 20))->get()
            ->map(fn (HelpTicket $t): array => [
                'id' => $t->id,
                'subject' => $t->subject,
                'type' => $t->type,
                'status' => $t->status,
                'priority' => $t->priority,
                'message' => $t->message,
                'created_at' => $t->created_at?->toIso8601String(),
                'replies' => $t->replies->map(fn ($r): array => [
                    'id' => $r->id,
                    'author' => $r->user?->name ?? 'Support',
                    'message' => $r->message,
                    'created_at' => $r->created_at?->toIso8601String(),
                ])->values()->all(),
            ])
            ->values()
            ->all();

        return Response::structured([
            'count' => count($tickets),
            'tickets' => $tickets,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(['open', 'in_progress', 'resolved', 'closed', 'all'])->description('Filter status. Defaults to all.'),
            'limit' => $schema->integer()->min(1)->max(30)->description('Max tickets to return. Defaults to 20.'),
        ];
    }
}
