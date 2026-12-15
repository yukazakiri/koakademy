<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\HelpTicket;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('List, inspect, reply to, or update status/priority of school-scoped campus help tickets. Restricted to administrators.')]
#[IsIdempotent]
final class ManageHelpTicketTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin();
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action', 'list'));

        if ($action === 'list' || $action === 'get') {
            $this->requireAdmin($request);

            return $action === 'list' ? $this->list($request) : $this->get($request);
        }

        $user = $this->requireAdminWrite($request);
        $school = $this->school(forMutation: true);

        return match ($action) {
            'reply' => $this->reply($request, $user, $school->id),
            'update_status' => $this->updateStatus($request, $school->id),
            default => Response::structured(['error' => true, 'message' => "Unsupported action '{$action}'."]),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'get', 'reply', 'update_status'])->required()->description('Operation to perform.'),
            'ticket_id' => $schema->integer()->min(1)->description('Help ticket ID (required for get, reply, update_status).'),
            'status' => $schema->string()->enum(['open', 'in_progress', 'resolved', 'closed', 'all'])->description('Filter status for list, or target status for update_status.'),
            'priority' => $schema->string()->enum(['low', 'medium', 'high', 'urgent'])->description('Filter priority for list, or updated priority for update_status.'),
            'message' => $schema->string()->max(3000)->description('Reply message body for action="reply".'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->description('Idempotency key for mutations.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Max tickets to return for list.'),
        ];
    }

    private function list(Request $request): ResponseFactory
    {
        $school = $this->school();
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:open,in_progress,resolved,closed,all'],
            'priority' => ['nullable', 'string', 'in:low,medium,high,urgent'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = HelpTicket::query()
            ->whereHas('user', fn ($q) => $q->where('school_id', $school->id))
            ->with('user:id,name,email');

        $status = (string) ($validated['status'] ?? 'open');
        if ($status !== 'all') {
            $query->where('status', $status);
        }

        if (filled($validated['priority'] ?? null)) {
            $query->where('priority', (string) $validated['priority']);
        }

        $items = $query->latest('id')->limit((int) ($validated['limit'] ?? 25))->get()
            ->map(fn (HelpTicket $t): array => $this->serialize($t))
            ->values()
            ->all();

        return Response::structured(['action' => 'list', 'count' => count($items), 'tickets' => $items]);
    }

    private function get(Request $request): ResponseFactory
    {
        $school = $this->school();
        $validated = $request->validate(['ticket_id' => ['required', 'integer', 'min:1']]);
        $ticket = $this->findSchoolTicket((int) $validated['ticket_id'], $school->id);
        $ticket->load(['user:id,name,email', 'replies.user:id,name']);

        return Response::structured([
            'action' => 'get',
            'ticket' => [
                ...$this->serialize($ticket),
                'message' => $ticket->message,
                'replies' => $ticket->replies->map(fn ($reply): array => [
                    'id' => $reply->id,
                    'author' => $reply->user?->name ?? 'Staff',
                    'message' => $reply->message,
                    'created_at' => $reply->created_at?->toIso8601String(),
                ])->values()->all(),
            ],
        ]);
    }

    private function reply(Request $request, \App\Models\User $user, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'ticket_id' => ['required', 'integer', 'min:1'],
            'message' => ['required', 'string', 'min:2', 'max:3000'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $cacheKey = "mcp:ticket:reply:{$schoolId}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $ticket = $this->findSchoolTicket((int) $validated['ticket_id'], $schoolId);
        $reply = $ticket->replies()->create([
            'user_id' => $user->id,
            'message' => mb_trim((string) $validated['message']),
        ]);

        if ($ticket->status === 'open') {
            $ticket->forceFill(['status' => 'in_progress'])->save();
        }

        $payload = [
            'success' => true,
            'action' => 'reply',
            'replayed' => false,
            'ticket_id' => $ticket->id,
            'reply_id' => $reply->id,
            'status' => $ticket->status,
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function updateStatus(Request $request, int $schoolId): ResponseFactory
    {
        $validated = $request->validate([
            'ticket_id' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'string', 'in:open,in_progress,resolved,closed'],
            'priority' => ['nullable', 'string', 'in:low,medium,high,urgent'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $cacheKey = "mcp:ticket:status:{$schoolId}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        $ticket = $this->findSchoolTicket((int) $validated['ticket_id'], $schoolId);
        $updates = ['status' => $validated['status']];
        if (filled($validated['priority'] ?? null)) {
            $updates['priority'] = $validated['priority'];
        }
        $ticket->forceFill($updates)->save();

        $payload = [
            'success' => true,
            'action' => 'update_status',
            'replayed' => false,
            'ticket' => $this->serialize($ticket->fresh('user:id,name,email') ?? $ticket),
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    private function findSchoolTicket(int $ticketId, int $schoolId): HelpTicket
    {
        return HelpTicket::query()
            ->whereHas('user', fn ($q) => $q->where('school_id', $schoolId))
            ->findOrFail($ticketId);
    }

    /** @return array<string, mixed> */
    private function serialize(HelpTicket $t): array
    {
        return [
            'id' => $t->id,
            'subject' => $t->subject,
            'type' => $t->type,
            'status' => $t->status,
            'priority' => $t->priority,
            'reporter_name' => $t->user?->name,
            'reporter_email' => $t->user?->email,
            'created_at' => $t->created_at?->toIso8601String(),
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }
}
