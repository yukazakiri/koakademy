<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Enterprise\CapabilityAccessService;
use App\Mcp\Attributes\RequiresCapability;
use App\Mcp\ModuleMcpRegistry;
use App\Models\School;
use App\Models\User;
use App\Modules\Contracts\InstalledModule;
use App\Modules\ModuleAccessService;
use App\Services\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use ReflectionClass;

trait EnforcesModuleMcpAccess
{
    /**
     * @param  object|class-string  $primitive
     *
     * @throws AuthorizationException
     */
    protected function enforceModuleAccess(object|string $primitive): void
    {
        $class = is_object($primitive) ? $primitive::class : $primitive;
        if (! class_exists($class)) {
            return;
        }

        $access = app(ModuleAccessService::class);
        $registry = app(ModuleMcpRegistry::class);
        $module = $access->owningClass($class) ?? $registry->owningModuleForClass($class);

        if (! $module instanceof InstalledModule) {
            return;
        }

        if ($registry->isExcluded($module)) {
            throw new AuthorizationException('You are not authorized: module is excluded from MCP.');
        }

        if (! $access->isAvailable($module->manifest->name) || ! $registry->isModuleMcpEnabled($module)) {
            throw new AuthorizationException('You are not authorized: extension or module MCP access is unavailable.');
        }

        $attributes = (new ReflectionClass($class))->getAttributes(RequiresCapability::class);
        if ($attributes === []) {
            return;
        }

        $user = Auth::user() ?? request()->user();
        if (! $user instanceof User) {
            throw new AuthorizationException('You are not authorized: authentication is required for this capability.');
        }

        $school = app(TenantContext::class)->getCurrentSchool();
        if (! $school instanceof School && $user->school_id) {
            $school = $user->school;
        }

        if (! $school instanceof School) {
            throw new AuthorizationException('You are not authorized: an active school context is required for this capability.');
        }

        $capabilityAccess = app(CapabilityAccessService::class);

        foreach ($attributes as $attribute) {
            /** @var RequiresCapability $instance */
            $instance = $attribute->newInstance();
            $decision = $capabilityAccess->decide($instance->key, $user, $school);

            if (! $decision->allowed) {
                throw new AuthorizationException(
                    'You are not authorized: '.($decision->reason !== '' ? $decision->reason : 'Missing required enterprise capability.'),
                );
            }
        }
    }
}
