<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Student;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Event;
use App\Models\EventRsvp;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Set or update the authenticated student\'s RSVP response (attending, maybe, not_attending) for an upcoming student-visible campus event. Opt-in student self-service gated by mcp_student_self_service_enabled and mcp:student-action scope.')]
#[IsIdempotent]
final class ToggleCampusEventRsvpTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForStudent(requireSelfService: true);
    }

    public function handle(Request $request): ResponseFactory
    {
        ['user' => $user] = $this->requireStudentSelfService($request);
        $school = $this->school(forMutation: true);

        $validated = $request->validate([
            'event_id' => ['required', 'integer', 'min:1'],
            'response' => ['required', 'string', 'in:attending,maybe,not_attending'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $event = Event::query()
            ->where(function ($q) use ($school): void {
                $q->whereNull('created_by')
                    ->orWhereHas('creator', fn ($u) => $u->where('school_id', $school->id));
            })
            ->whereIn('visibility', ['public', 'students', 'all', 'campus'])
            ->whereNotIn('status', ['cancelled', 'draft'])
            ->findOrFail((int) $validated['event_id']);

        $existing = EventRsvp::query()
            ->where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->first();

        if ($validated['response'] === 'attending'
            && $event->max_attendees !== null
            && (! $existing || $existing->response !== 'attending')
            && $event->total_attendees >= (int) $event->max_attendees
        ) {
            return Response::structured([
                'error' => true,
                'message' => 'This event has already reached maximum attendee capacity.',
            ]);
        }

        $rsvp = EventRsvp::query()->updateOrCreate(
            ['event_id' => $event->id, 'user_id' => $user->id],
            [
                'response' => $validated['response'],
                'guest_count' => 0,
                'notes' => isset($validated['notes']) ? mb_trim((string) $validated['notes']) : null,
                'responded_at' => now(),
            ],
        );

        return Response::structured([
            'success' => true,
            'event_id' => $event->id,
            'event_title' => $event->title,
            'response' => $rsvp->response,
            'responded_at' => $rsvp->responded_at?->toIso8601String(),
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'event_id' => $schema->integer()->min(1)->required()->description('Campus event ID from list-campus-events-tool.'),
            'response' => $schema->string()->enum(['attending', 'maybe', 'not_attending'])->required()->description('RSVP status.'),
            'notes' => $schema->string()->max(500)->description('Optional RSVP notes.'),
        ];
    }
}
