<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Room;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Manage classroom facilities: create new rooms, update capacity or status, or inspect schedule allocations.')]
final class ManageRoomTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['View:Room', 'Create:Room', 'Update:Room']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $action = mb_strtolower((string) $request->get('action'));

        if ($action === 'get') {
            $user = $this->requireAdmin($request);
            $this->requirePermission($user, 'View:Room', 'You are not permitted to view rooms.');

            $room = $this->resolveRoom($request, forWrite: false);
            if (! $room instanceof Room) {
                return Response::structured(['found' => false, 'message' => 'Room not found.']);
            }

            return Response::structured([
                'found' => true,
                'id' => $room->id,
                'name' => $room->name,
                'is_active' => (bool) $room->is_active,
                'scheduled_classes' => $room->classes()->count(),
            ]);
        }

        $user = $this->requireAdminWrite($request);

        if ($action === 'create') {
            $this->requirePermission($user, 'Create:Room', 'You are not permitted to create rooms.');

            return $this->handleCreate($request);
        }

        if ($action === 'update') {
            $this->requirePermission($user, 'Update:Room', 'You are not permitted to modify rooms.');

            return $this->handleUpdate($request, $user);
        }

        return Response::structured(['error' => true, 'message' => "Unsupported action '{$action}'."]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create', 'update', 'get'])->required()->description('Operation: create, update, get.'),
            'room_id' => $schema->integer()->description('Room ID.'),
            'name' => $schema->string()->description('Room name (e.g. Room 204).'),
            'class_code' => $schema->string()->description('Optional room code.'),
            'is_active' => $schema->boolean()->description('Whether room is active.'),
        ];
    }

    private function handleCreate(Request $request): ResponseFactory
    {
        $school = $this->school(forMutation: true);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'class_code' => ['nullable', 'string', 'max:50'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $room = Room::query()->create([
            'name' => mb_trim($validated['name']),
            'class_code' => $validated['class_code'] ?? null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'school_id' => $school->id,
        ]);

        return Response::structured([
            'success' => true,
            'action' => 'create',
            'room' => [
                'id' => $room->id,
                'name' => $room->name,
                'is_active' => $room->is_active,
                'school_id' => $room->school_id,
            ],
        ]);
    }

    private function handleUpdate(Request $request, User $actor): ResponseFactory
    {
        $room = $this->resolveRoom($request, forWrite: true);
        if (! $room instanceof Room) {
            return Response::structured(['error' => true, 'message' => 'Room not found in the selected school.']);
        }

        if ($room->school_id === null && ! $this->isPlatformSuperAdmin($actor)) {
            throw new AuthorizationException('Only platform super administrators may modify shared/unscoped rooms.');
        }

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:100'],
            'class_code' => ['nullable', 'string', 'max:50'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $updates = array_filter([
            'name' => $validated['name'] ?? null,
            'class_code' => $validated['class_code'] ?? null,
            'is_active' => isset($validated['is_active']) ? (bool) $validated['is_active'] : null,
        ], fn ($val): bool => $val !== null);

        $room->update($updates);

        return Response::structured([
            'success' => true,
            'action' => 'update',
            'room' => [
                'id' => $room->id,
                'name' => $room->name,
                'is_active' => $room->is_active,
                'school_id' => $room->school_id,
            ],
        ]);
    }

    private function resolveRoom(Request $request, bool $forWrite): ?Room
    {
        $school = $this->school(forMutation: $forWrite);
        $query = Room::query()->where(function ($q) use ($school): void {
            $q->where('school_id', $school->id)->orWhereNull('school_id');
        });

        $id = $request->get('room_id');
        if ($id && is_numeric($id)) {
            $found = (clone $query)->find((int) $id);
            if ($found instanceof Room) {
                return $found;
            }
        }

        $name = $request->get('name');
        if (is_string($name) && filled($name)) {
            $escaped = addcslashes(mb_trim($name), '%_\\');

            return (clone $query)->where('name', 'like', "%{$escaped}%")->first();
        }

        return null;
    }
}
