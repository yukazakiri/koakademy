<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Student;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Event;
use App\Models\EventRsvp;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List upcoming public/student-visible campus events along with the authenticated student\'s current RSVP status.')]
#[IsReadOnly]
final class ListCampusEventsTool extends Tool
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

        $school = $this->school();

        $validated = $request->validate([
            'include_past' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:30'],
        ]);

        $query = Event::query()
            ->where(function ($q) use ($school): void {
                $q->whereNull('created_by')
                    ->orWhereHas('creator', fn ($u) => $u->where('school_id', $school->id));
            })
            ->whereIn('visibility', ['public', 'students', 'all', 'campus'])
            ->whereNotIn('status', ['cancelled', 'draft'])
            ->with(['rsvps' => fn ($q) => $q->where('user_id', $user->id)]);

        if (! (bool) ($validated['include_past'] ?? false)) {
            $query->where('start_datetime', '>=', now()->startOfDay());
        }

        $events = $query
            ->orderBy('start_datetime')
            ->limit((int) ($validated['limit'] ?? 20))
            ->get()
            ->map(function (Event $event): array {
                /** @var EventRsvp|null $myRsvp */
                $myRsvp = $event->rsvps->first();

                return [
                    'id' => $event->id,
                    'title' => $event->title,
                    'description' => $event->description,
                    'type' => $event->type,
                    'category' => $event->category,
                    'location' => $event->location,
                    'start_datetime' => $event->start_datetime?->toIso8601String(),
                    'end_datetime' => $event->end_datetime?->toIso8601String(),
                    'is_all_day' => (bool) $event->is_all_day,
                    'requires_rsvp' => (bool) $event->requires_rsvp,
                    'max_attendees' => $event->max_attendees,
                    'my_rsvp' => $myRsvp instanceof EventRsvp ? [
                        'response' => $myRsvp->response,
                        'responded_at' => $myRsvp->responded_at?->toIso8601String(),
                    ] : null,
                ];
            })
            ->values()
            ->all();

        return Response::structured([
            'count' => count($events),
            'events' => $events,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'include_past' => $schema->boolean()->description('Include past events. Defaults to false.'),
            'limit' => $schema->integer()->min(1)->max(30)->description('Max events to return. Defaults to 20.'),
        ];
    }
}
