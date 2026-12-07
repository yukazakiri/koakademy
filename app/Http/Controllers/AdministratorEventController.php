<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Event;
use App\Models\EventRsvp;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class AdministratorEventController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $this->authorizeEventAccess(['ViewAny:Event', 'View:Event']);

        $search = mb_strtolower(mb_trim($request->string('search')->toString()));
        $visibility = mb_trim($request->string('visibility')->toString());
        $status = mb_trim($request->string('status')->toString());

        $events = Event::query()
            ->withCount(['attendingRsvps'])
            ->with([
                'creator:id,name',
                'attendingRsvps' => static fn ($q) => $q->with('user:id,name,email,role')->latest('responded_at')->limit(25),
            ])
            ->when($status !== '' && $status !== 'all', static fn ($q) => $q->where('status', $status))
            ->when($visibility !== '' && $visibility !== 'all', static fn ($q) => $q->where('visibility', $visibility))
            ->when($search !== '', static function ($q) use ($search): void {
                $like = '%'.$search.'%';
                $q->where(static function ($nested) use ($like): void {
                    $nested->whereRaw('lower(title) like ?', [$like])
                        ->orWhereRaw('lower(coalesce(location, \'\')) like ?', [$like])
                        ->orWhereRaw('lower(coalesce(category, \'\')) like ?', [$like]);
                });
            })
            ->orderByDesc('start_datetime')
            ->paginate(15)
            ->withQueryString();

        $events->getCollection()->transform(static function (Event $event): array {
            $start = $event->start_datetime;
            $end = $event->end_datetime;

            return [
                'id' => (int) $event->id,
                'title' => (string) $event->title,
                'description' => (string) ($event->description ?? ''),
                'category' => (string) ($event->category ?: $event->type ?: 'Campus'),
                'location' => (string) ($event->location ?: 'Campus Grounds'),
                'start_datetime' => $start?->format('Y-m-d\TH:i'),
                'end_datetime' => $end?->format('Y-m-d\TH:i'),
                'date_label' => $start?->format('M j, Y · g:i A') ?? 'TBA',
                'is_all_day' => (bool) $event->is_all_day,
                'max_attendees' => $event->max_attendees !== null ? (int) $event->max_attendees : null,
                'requires_rsvp' => (bool) $event->requires_rsvp,
                'status' => (string) ($event->status ?? 'active'),
                'visibility' => (string) ($event->visibility ?? 'public'),
                'attendees_count' => (int) ($event->attending_rsvps_count ?? 0),
                'creator_name' => $event->creator?->name,
                'attendees' => $event->attendingRsvps
                    ->map(static fn (EventRsvp $rsvp): array => [
                        'id' => (int) $rsvp->id,
                        'name' => (string) ($rsvp->user?->name ?? 'Attendee'),
                        'email' => $rsvp->user?->email,
                        'responded_at' => $rsvp->responded_at?->format('M j, Y · g:i A'),
                    ])
                    ->values()
                    ->all(),
            ];
        });

        $summary = [
            'total' => Event::query()->count(),
            'upcoming' => Event::query()
                ->whereIn('status', ['active', 'published', 'upcoming'])
                ->where('start_datetime', '>=', now()->startOfDay())
                ->count(),
            'alumni_events' => Event::query()->where('visibility', 'alumni')->count(),
            'total_rsvps' => EventRsvp::query()->where('response', 'attending')->count(),
        ];

        return Inertia::render('administrators/events/index', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->avatar,
                'role' => $user->role?->value,
            ],
            'events' => $events,
            'summary' => $summary,
            'filters' => $request->only(['search', 'visibility', 'status']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->authorizeEventAccess(['Create:Event', 'ViewAny:Event']);
        $validated = $this->validateEventPayload($request);

        $start = Carbon::parse((string) $validated['start_datetime']);
        $end = filled($validated['end_datetime'] ?? null)
            ? Carbon::parse((string) $validated['end_datetime'])
            : $start->copy()->addHours(2);

        if ($end->lessThan($start)) {
            $end = $start->copy()->addHours(2);
        }

        $category = mb_trim((string) ($validated['category'] ?? 'Campus')) ?: 'Campus';

        Event::query()->create([
            'title' => mb_trim((string) $validated['title']),
            'description' => filled($validated['description'] ?? null) ? mb_trim((string) $validated['description']) : null,
            'category' => $category,
            'type' => $category,
            'location' => mb_trim((string) ($validated['location'] ?? 'Main Auditorium')) ?: 'Main Auditorium',
            'start_datetime' => $start,
            'end_datetime' => $end,
            'is_all_day' => (bool) ($validated['is_all_day'] ?? false),
            'max_attendees' => filled($validated['max_attendees'] ?? null) ? (int) $validated['max_attendees'] : null,
            'requires_rsvp' => (bool) ($validated['requires_rsvp'] ?? true),
            'status' => (string) ($validated['status'] ?? 'active'),
            'visibility' => (string) ($validated['visibility'] ?? 'public'),
            'created_by' => $user->id,
        ]);

        return redirect()
            ->route('administrators.events.index')
            ->with('status', 'Campus event created and published.');
    }

    public function update(Request $request, Event $event): RedirectResponse
    {
        $this->authorizeEventAccess(['Update:Event', 'ViewAny:Event']);
        $validated = $this->validateEventPayload($request);

        $start = Carbon::parse((string) $validated['start_datetime']);
        $end = filled($validated['end_datetime'] ?? null)
            ? Carbon::parse((string) $validated['end_datetime'])
            : $start->copy()->addHours(2);

        if ($end->lessThan($start)) {
            $end = $start->copy()->addHours(2);
        }

        $category = mb_trim((string) ($validated['category'] ?? 'Campus')) ?: 'Campus';

        $event->forceFill([
            'title' => mb_trim((string) $validated['title']),
            'description' => filled($validated['description'] ?? null) ? mb_trim((string) $validated['description']) : null,
            'category' => $category,
            'type' => $category,
            'location' => mb_trim((string) ($validated['location'] ?? 'Main Auditorium')) ?: 'Main Auditorium',
            'start_datetime' => $start,
            'end_datetime' => $end,
            'is_all_day' => (bool) ($validated['is_all_day'] ?? false),
            'max_attendees' => filled($validated['max_attendees'] ?? null) ? (int) $validated['max_attendees'] : null,
            'requires_rsvp' => (bool) ($validated['requires_rsvp'] ?? true),
            'status' => (string) ($validated['status'] ?? 'active'),
            'visibility' => (string) ($validated['visibility'] ?? 'public'),
        ])->save();

        return redirect()
            ->route('administrators.events.index')
            ->with('status', "Event \"{$event->title}\" updated.");
    }

    public function destroy(Event $event): RedirectResponse
    {
        $this->authorizeEventAccess(['Delete:Event', 'ViewAny:Event']);
        $title = $event->title;
        $event->delete();

        return redirect()
            ->route('administrators.events.index')
            ->with('status', "Event \"{$title}\" deleted.");
    }

    /**
     * @return array<string, mixed>
     */
    private function validateEventPayload(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:180'],
            'description' => ['nullable', 'string', 'max:2000'],
            'category' => ['nullable', 'string', 'max:60'],
            'location' => ['nullable', 'string', 'max:140'],
            'start_datetime' => ['required', 'date'],
            'end_datetime' => ['nullable', 'date'],
            'is_all_day' => ['sometimes', 'boolean'],
            'max_attendees' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'requires_rsvp' => ['sometimes', 'boolean'],
            'status' => ['required', 'string', Rule::in(['active', 'published', 'upcoming', 'draft', 'cancelled', 'completed'])],
            'visibility' => ['required', 'string', Rule::in(['public', 'students', 'alumni', 'all', 'staff'])],
        ]);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function authorizeEventAccess(array $permissions): User
    {
        /** @var User|null $user */
        $user = Auth::user();

        $this->abortUnlessUserHasAnyPermission(
            $user,
            $permissions,
            [
                UserRole::Admin,
                UserRole::SuperAdmin,
                UserRole::Registrar,
                UserRole::AssistantRegistrar,
                UserRole::StudentAffairsOfficer,
                UserRole::Dean,
                UserRole::DepartmentHead,
            ],
        );

        /** @var User $user */
        return $user;
    }
}
