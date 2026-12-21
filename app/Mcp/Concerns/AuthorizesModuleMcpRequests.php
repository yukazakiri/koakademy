<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Enterprise\CapabilityAccessService;
use App\Mcp\ModuleMcpRegistry;
use App\Models\School;
use App\Models\User;
use App\Modules\Contracts\InstalledModule;
use App\Modules\ModuleAccessService;
use App\Modules\ModuleManifestRepository;
use App\Services\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;

trait AuthorizesModuleMcpRequests
{
    use AuthorizesMcpRequests;

    protected function moduleName(): string
    {
        return app(ModuleAccessService::class)->owningClass(static::class)?->manifest->name ?? '';
    }

    /**
     * @param  string|array<int, string>|null  $anyPermission
     */
    protected function canRegisterForModuleAdmin(string|array|null $anyPermission = null, ?string $capability = null): bool
    {
        if (! $this->isModuleMcpAvailable()) {
            return false;
        }

        if (! $this->canRegisterForAdmin($anyPermission)) {
            return false;
        }

        return $this->canRegisterModuleCapability($capability);
    }

    protected function canRegisterForModuleFaculty(?string $capability = null): bool
    {
        if (! $this->isModuleMcpAvailable()) {
            return false;
        }

        if (! $this->canRegisterForFaculty()) {
            return false;
        }

        return $this->canRegisterModuleCapability($capability);
    }

    protected function canRegisterForModuleStudent(bool $requireSelfService = false, ?string $capability = null): bool
    {
        if (! $this->isModuleMcpAvailable()) {
            return false;
        }

        if (! $this->canRegisterForStudent($requireSelfService)) {
            return false;
        }

        return $this->canRegisterModuleCapability($capability);
    }

    /**
     * @throws AuthorizationException
     */
    protected function requireModuleCapability(string $capabilityKey, User $user, ?School $school = null): void
    {
        $school ??= $this->school();
        $decision = app(CapabilityAccessService::class)->decide($capabilityKey, $user, $school);

        if (! $decision->allowed) {
            throw new AuthorizationException(
                'You are not authorized: '.($decision->reason !== '' ? $decision->reason : "Missing required capability [{$capabilityKey}]."),
            );
        }
    }

    protected function isModuleMcpAvailable(): bool
    {
        $name = $this->moduleName();
        if ($name === '') {
            return false;
        }

        $module = app(ModuleManifestRepository::class)->installedModule($name);
        if (! $module instanceof InstalledModule) {
            return false;
        }

        $registry = app(ModuleMcpRegistry::class);

        return ! $registry->isExcluded($module)
            && app(ModuleAccessService::class)->isAvailable($module->manifest->name)
            && $registry->isModuleMcpEnabled($module);
    }

    private function canRegisterModuleCapability(?string $capability): bool
    {
        if ($capability === null || $capability === '') {
            return true;
        }

        $user = $this->currentRegistrationUser();
        if (! $user instanceof User) {
            return true;
        }

        $school = app(TenantContext::class)->getCurrentSchool();
        if (! $school instanceof School && $user->school_id) {
            $school = $user->school;
        }

        if (! $school instanceof School) {
            return false;
        }

        return app(CapabilityAccessService::class)->decide($capability, $user, $school)->allowed;
    }
}
