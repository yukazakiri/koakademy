<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Mcp\McpOAuth;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Role;

final class UserSystemRoleService
{
    public static function fromName(string $name): ?UserRole
    {
        if ($name === (string) config('filament-shield.super_admin.name', 'super_admin')) {
            return UserRole::SuperAdmin;
        }

        return UserRole::tryFrom($name) ?? collect(UserRole::cases())
            ->first(fn (UserRole $role): bool => $role->getLabel() === $name);
    }

    /** @return list<UserRole> */
    public function assigned(User $user): array
    {
        if (! $user->exists) {
            return [];
        }

        return $user->roles->where('guard_name', 'web')
            ->map(fn (Role $role): ?UserRole => self::fromName($role->name))
            ->filter()->unique(fn (UserRole $role): string => $role->value)
            ->sortByDesc(fn (UserRole $role): int => $role->getHierarchyLevel())
            ->values()->all();
    }

    /** @param list<int>|null $additionalRoleIds null preserves existing custom access */
    public function assign(User $user, UserRole $role, ?array $additionalRoleIds = null): void
    {
        $previousRole = $user->role;

        DB::transaction(function () use ($user, $role, $additionalRoleIds): void {
            $before = $user->roles()->orderBy('name')->pluck('name')->all();
            $extras = $additionalRoleIds === null
                ? $user->roles()->get()
                : Role::query()->whereIn('id', $additionalRoleIds)->get();
            $extras = $extras->filter(fn (Role $assigned): bool => $assigned->guard_name === 'web' && self::fromName($assigned->name) === null);
            $name = $role === UserRole::SuperAdmin
                ? (string) config('filament-shield.super_admin.name', $role->value)
                : $role->value;
            $systemRole = Role::findOrCreate($name, 'web');
            $user->syncRoles($extras->push($systemRole));
            // Compatibility projection for legacy SQL reports and filters; not a second selector.
            DB::table('users')->where('id', $user->id)->update(['role' => $role->value]);
            $user->setRawAttributes(array_replace($user->getAttributes(), ['role' => $role->value]), true);
            $user->unsetRelation('roles');
            $after = $user->roles()->orderBy('name')->pluck('name')->all();
            if ($before !== $after) {
                activity('access-control')->performedOn($user)->event('roles_changed')
                    ->withChanges(['old' => ['roles' => $before], 'attributes' => ['roles' => $after]])
                    ->log('User role assignments changed');
            }
        });

        if ($previousRole !== $role) {
            $user->revokeMcpOAuthTokens();

            $isDowngrade = ($previousRole instanceof UserRole && $role->getHierarchyLevel() < $previousRole->getHierarchyLevel())
                || ! McpOAuth::userMayWrite($user);

            if ($isDowngrade) {
                $writeAbility = (string) config('api.mcp.abilities.write', 'mcp:write');

                $user->tokens()->get()->each(static function (PersonalAccessToken $token) use ($writeAbility): void {
                    $abilities = is_array($token->abilities) ? $token->abilities : [];
                    if (in_array($writeAbility, $abilities, true) || in_array('*', $abilities, true)) {
                        $token->delete();
                    }
                });
            }
        }
    }
}
