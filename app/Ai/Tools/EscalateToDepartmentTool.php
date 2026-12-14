<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Models\HelpTicket;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class EscalateToDepartmentTool implements Tool
{
    public function description(): Stringable|string
    {
        return 'Escalate an ongoing inquiry from the authenticated user directly to a specific institutional department office (Registrar, Accounting, IT Support, Guidance Office) with conversation summary.';
    }

    public function handle(Request $request): Stringable|string
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return json_encode(['error' => true, 'message' => 'Authentication is required.'], JSON_PRETTY_PRINT);
        }

        $validated = $request->validate([
            'target_department' => 'required|string|in:Registrar,Accounting,IT_Support,Guidance_Counseling,Student_Affairs',
            'summary_of_inquiry' => 'required|string|max:5000',
            'urgency' => 'sometimes|string|in:low,medium,high,urgent',
        ]);

        // Always attribute escalations strictly to the authenticated user.
        $ticket = HelpTicket::query()->create([
            'user_id' => $user->id,
            'type' => mb_strtolower($validated['target_department']),
            'subject' => "AI Escalation to {$validated['target_department']}: {$user->name}",
            'message' => $validated['summary_of_inquiry'],
            'status' => 'open',
            'priority' => $validated['urgency'] ?? 'medium',
        ]);

        return json_encode([
            'escalation_id' => "esc_{$ticket->id}",
            'target_department' => $validated['target_department'],
            'ticket_id' => $ticket->id,
            'status' => 'escalated_to_staff',
            'message' => "Your inquiry has been escalated to the {$validated['target_department']} department desk. A staff officer will review ticket #{$ticket->id} promptly.",
        ], JSON_PRETTY_PRINT);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'target_department' => $schema->string()->enum(['Registrar', 'Accounting', 'IT_Support', 'Guidance_Counseling', 'Student_Affairs'])->required(),
            'summary_of_inquiry' => $schema->string()->required(),
            'urgency' => $schema->string()->enum(['low', 'medium', 'high', 'urgent']),
        ];
    }
}
