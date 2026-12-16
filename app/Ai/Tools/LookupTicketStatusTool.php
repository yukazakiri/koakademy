<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Models\HelpTicket;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class LookupTicketStatusTool implements Tool
{
    public function description(): Stringable|string
    {
        return 'Look up the status, latest staff replies, and resolution progress for an existing Help Ticket ID belonging to the authenticated user (or within the school for administrators).';
    }

    public function handle(Request $request): Stringable|string
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return json_encode(['error' => true, 'message' => 'Authentication is required.'], JSON_PRETTY_PRINT);
        }

        $validated = $request->validate([
            'ticket_id' => 'required|integer',
        ]);

        $ticket = HelpTicket::query()
            ->with(['replies', 'user'])
            ->find($validated['ticket_id']);

        if (! $ticket instanceof HelpTicket) {
            return "Help Ticket #{$validated['ticket_id']} was not found in active records.";
        }

        $schoolId = app(TenantContext::class)->getCurrentSchoolId() ?? $user->school_id;
        $isOwner = (int) $ticket->user_id === (int) $user->id;
        $isSameSchoolAdmin = $user->isMcpAdmin()
            && ($schoolId === null || $ticket->user === null || (int) $ticket->user->school_id === (int) $schoolId);

        if (! $isOwner && ! $isSameSchoolAdmin) {
            return json_encode([
                'error' => true,
                'denied' => true,
                'message' => 'You are not permitted to access this help ticket.',
            ], JSON_PRETTY_PRINT);
        }

        return json_encode([
            'ticket_id' => $ticket->id,
            'subject' => $ticket->subject,
            'type' => $ticket->type,
            'status' => $ticket->status,
            'priority' => $ticket->priority,
            'opened_by' => $ticket->user?->name ?? 'User',
            'created_at' => $ticket->created_at?->toFormattedDateString(),
            'reply_count' => $ticket->replies->count(),
            'latest_reply' => $ticket->replies->last()?->message ?? 'No replies recorded yet. Ticket is queued with department staff.',
        ], JSON_PRETTY_PRINT);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ticket_id' => $schema->integer()->required(),
        ];
    }
}
