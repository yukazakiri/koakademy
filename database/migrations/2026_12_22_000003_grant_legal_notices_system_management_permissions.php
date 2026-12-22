<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Support\SystemManagementPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        $permissions = collect([
            SystemManagementPermissions::viewPermission('legal_notices'),
            SystemManagementPermissions::updatePermission('legal_notices'),
        ])->filter()
            ->map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'));

        Role::query()
            ->whereIn('name', $this->systemRoleNames())
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permissions));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        $permissionNames = array_filter([
            SystemManagementPermissions::viewPermission('legal_notices'),
            SystemManagementPermissions::updatePermission('legal_notices'),
        ]);

        Role::query()
            ->whereIn('name', $this->systemRoleNames())
            ->get()
            ->each(function (Role $role) use ($permissionNames): void {
                foreach ($permissionNames as $permissionName) {
                    if ($role->hasPermissionTo($permissionName)) {
                        $role->revokePermissionTo($permissionName);
                    }
                }
            });

        Permission::query()->whereIn('name', $permissionNames)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** @return list<string> */
    private function systemRoleNames(): array
    {
        return collect([
            UserRole::Developer,
            UserRole::Admin,
            UserRole::SuperAdmin,
        ])->flatMap(fn (UserRole $role): array => array_filter([
            $role->value,
            $role->getLabel(),
        ]))->unique()
            ->values()
            ->all();
    }
};
