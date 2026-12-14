<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Student;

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

#[Description('Create a new campus help ticket or add a follow-up reply to one of the authenticated student\'s own help tickets. Opt-in student self-service gated by mcp_student_self_service_enabled and mcp:student-action scope.')]
#[IsIdempotent]
final class ManageMyHelpTicketTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForStudent(requireSelfService: true);
    }

    public function handle(Request $request): ResponseFactory
    {
        ['user' => $user, 'student' => $student] = $this->requireStudentSelfService($request);
        $school = $this->school(forMutation: true);

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:create,reply'],
            'ticket_id' => ['nullable', 'integer', 'min:1'],
            'subject' => ['nullable', 'string', 'min:3', 'max:200'],
            'type' => ['nullable', 'string', 'in:general,technical,academic,billing,enrollment'],
            'priority' => ['nullable', 'string', 'in:low,medium,high'],
            'message' => ['required', 'string', 'min:3', 'max:3000'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:96'],
        ]);

        $cacheKey = "mcp:student_ticket:{$school->id}:{$student->id}:{$validated['action']}:{$validated['idempotency_key']}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return Response::structured([...$cached, 'replayed' => true]);
        }

        if ($validated['action'] === 'create') {
            $request->validate(['subject' => ['required', 'string', 'min:3', 'max:200']]);

            $ticket = HelpTicket::query()->create([
                'user_id' => $user->id,
                'subject' => mb_trim((string) $validated['subject']),
                'type' => $validated['type'] ?? 'general',
                'priority' => $validated['priority'] ?? 'medium',
                'status' => 'open',
                'message' => mb_trim((string) $validated['message']),
            ]);

            $payload = [
                'success' => true,
                'action' => 'create',
                'replayed' => false,
                'ticket' => [
                    'id' => $ticket->id,
                    'subject' => $ticket->subject,
                    'type' => $ticket->type,
                    'priority' => $ticket->priority,
                    'status' => $ticket->status,
                ],
            ];
            Cache::put($cacheKey, $payload, now()->addHours(24));

            return Response::structured($payload);
        }

        $request->validate(['ticket_id' => ['required', 'integer', 'min:1']]);
        $ticket = HelpTicket::query()
            ->where('user_id', $user->id)
            ->findOrFail((int) $validated['ticket_id']);

        $reply = $ticket->replies()->create([
            'user_id' => $user->id,
            'message' => mb_trim((string) $validated['message']),
        ]);

        $payload = [
            'success' => true,
            'action' => 'reply',
            'replayed' => false,
            'ticket_id' => $ticket->id,
            'reply_id' => $reply->id,
        ];
        Cache::put($cacheKey, $payload, now()->addHours(24));

        return Response::structured($payload);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create', 'reply'])->required()->description('Create a new ticket or reply to an existing ticket you own.'),
            'ticket_id' => $schema->integer()->min(1)->description('Ticket ID (required for reply).'),
            'subject' => $schema->string()->min(3)->max(200)->description('Ticket subject (required for create).'),
            'type' => $schema->string()->enum(['general', 'technical', 'academic', 'billing', 'enrollment'])->description('Ticket category (defaults to general).'),
            'priority' => $schema->string()->enum(['low', 'medium', 'high'])->description('Priority level (defaults to medium).'),
            'message' => $schema->string()->min(3)->max(3000)->required()->description('Ticket description or reply body.'),
            'idempotency_key' => $schema->string()->min(1)->max(96)->required()->description('Unique key for safe replay.'),
        ];
    }
}
