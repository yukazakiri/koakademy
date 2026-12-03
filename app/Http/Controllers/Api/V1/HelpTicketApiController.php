<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\HelpTicket;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class HelpTicketApiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $tickets = HelpTicket::query()
            ->where('user_id', $user->id)
            ->with(['replies.user:id,name,role'])
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn (HelpTicket $t): array => $this->serializeTicket($t, $user))
            ->values();

        return response()->json([
            'data' => $tickets,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'type' => ['required', 'string', 'in:support,issue,recommendation'],
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
            'priority' => ['required', 'string', 'in:low,medium,high'],
        ]);

        $ticket = HelpTicket::query()->create([
            'user_id' => $user->id,
            'type' => $validated['type'],
            'subject' => mb_trim($validated['subject']),
            'message' => mb_trim($validated['message']),
            'priority' => $validated['priority'],
            'status' => 'open',
        ]);

        $this->notifyAdmins(
            'New Help Ticket',
            'A new ticket has been submitted by "'.$user->name.'": "'.$ticket->subject.'"',
        );

        $ticket->load(['replies.user:id,name,role']);

        return response()->json([
            'message' => 'Ticket submitted successfully.',
            'data' => $this->serializeTicket($ticket, $user),
        ], 201);
    }

    public function show(Request $request, HelpTicket $ticket): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        abort_unless($ticket->user_id === $user->id || $user->canAccessAdminPortal(), 403);

        $ticket->load(['replies.user:id,name,role']);

        return response()->json([
            'data' => $this->serializeTicket($ticket, $user),
        ]);
    }

    public function reply(Request $request, HelpTicket $ticket): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        abort_unless($ticket->user_id === $user->id || $user->canAccessAdminPortal(), 403);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:5000'],
        ]);

        $ticket->replies()->create([
            'user_id' => $user->id,
            'message' => mb_trim($validated['message']),
            'attachments' => [],
        ]);

        if (in_array((string) $ticket->status, ['resolved', 'closed'], true)) {
            $ticket->update(['status' => 'open']);
        }

        if (! $user->canAccessAdminPortal()) {
            $this->notifyAdmins(
                'New Help Ticket Reply',
                "User \"{$user->name}\" replied to ticket #{$ticket->id}: \"{$ticket->subject}\"",
            );
        }

        $ticket->refresh()->load(['replies.user:id,name,role']);

        return response()->json([
            'message' => 'Reply sent successfully.',
            'data' => $this->serializeTicket($ticket, $user),
        ], 201);
    }

    /** @return array<string, mixed> */
    private function serializeTicket(HelpTicket $ticket, User $viewer): array
    {
        $replies = $ticket->replies->sortBy('id')->values()->map(static function ($reply) use ($viewer): array {
            $author = $reply->user;
            $isStaff = $author instanceof User && $author->canAccessAdminPortal();

            return [
                'id' => (string) $reply->id,
                'author' => (string) ($author?->name ?? 'Campus Support'),
                'is_staff' => $isStaff,
                'is_mine' => (int) $reply->user_id === (int) $viewer->id,
                'message' => (string) $reply->message,
                'created_at' => $reply->created_at?->diffForHumans() ?? 'Just now',
            ];
        })->all();

        return [
            'id' => (string) $ticket->id,
            'type' => (string) ($ticket->type ?: 'support'),
            'subject' => (string) $ticket->subject,
            'message' => (string) $ticket->message,
            'status' => (string) ($ticket->status ?: 'open'),
            'priority' => (string) ($ticket->priority ?: 'low'),
            'created_at' => $ticket->created_at?->diffForHumans() ?? 'Just now',
            'updated_at' => $ticket->updated_at?->diffForHumans() ?? 'Just now',
            'replies' => $replies,
        ];
    }

    private function notifyAdmins(string $title, string $body): void
    {
        try {
            $admins = User::query()
                ->whereIn('role', ['admin', 'super_admin', 'developer', 'student_affairs_officer', 'it_support'])
                ->get();
            if ($admins->isNotEmpty()) {
                Notification::make()
                    ->title($title)
                    ->body($body)
                    ->icon('heroicon-o-ticket')
                    ->iconColor('info')
                    ->sendToDatabase($admins);
            }
        } catch (Throwable) {
            // Never fail a ticket submission if notifications table isn't ready.
        }
    }
}
