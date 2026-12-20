<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enterprise\EnterpriseMarketplaceService;
use App\Mcp\ModuleMcpRegistry;
use App\Models\User;
use App\Modules\CompatibilityChecker;
use App\Modules\Contracts\ModuleManifest;
use App\Modules\Contracts\ModuleRelease;
use App\Modules\Contracts\RegistryEntry;
use App\Modules\Exceptions\ModuleRegistryException;
use App\Modules\ModuleManifestRepository;
use App\Modules\ModulePermissionService;
use App\Modules\ModuleStateRepository;
use App\Modules\RegistryClient;
use App\Modules\Runtime\ExtensionInstallerService;
use App\Modules\Runtime\RuntimeExtensionStore;
use App\Services\Ai\AiEndpointGuard;
use App\Services\ModuleAdminNavigationService;
use App\Services\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Module;
use RuntimeException;
use Throwable;

final class AdministratorModuleMarketplaceController extends Controller
{
    public function __construct(
        private readonly ModuleManifestRepository $manifests,
        private readonly RegistryClient $registry,
        private readonly CompatibilityChecker $compatibility,
        private readonly ModuleStateRepository $states,
        private readonly RepositoryInterface $modules,
        private readonly ModuleAdminNavigationService $moduleAdminNavigation,
        private readonly ModulePermissionService $modulePermissions,
        private readonly RuntimeExtensionStore $runtimeStore,
        private readonly ExtensionInstallerService $installer,
    ) {}

    public function index(Request $request, EnterpriseMarketplaceService $enterprise, TenantContext $tenants): Response
    {
        $user = $this->administrator();
        $registryEntries = [];
        $registryError = null;

        if ((bool) config('modules-marketplace.enabled', false)) {
            try {
                $registryEntries = $this->registry->all($request->boolean('refresh'));
            } catch (ModuleRegistryException) {
                $registryError = 'The signed module catalog is temporarily unavailable. Installed modules are still shown below.';
            } catch (Throwable $exception) {
                report($exception);
                $registryError = 'The module catalog could not be reached. Installed modules are still shown below.';
            }
        }

        return Inertia::render('administrators/module-marketplace/index', [
            'user' => $this->userPayload($user),
            'flash' => session('flash'),
            'enterprise' => $enterprise->summary($user, $tenants->getCurrentSchool()),
            'marketplace' => [
                'enabled' => (bool) config('modules-marketplace.enabled', false),
                'instant_activation' => true,
                'runtime_install_enabled' => $this->installer->isEnabled(),
                'deploy_webhook_configured' => is_string(config('modules-marketplace.deploy_webhook_url'))
                    && mb_trim((string) config('modules-marketplace.deploy_webhook_url')) !== '',
                'registry_url' => config('modules-marketplace.registry_url'),
                'registry_error' => $registryError,
                'modules' => $this->modulePayload($registryEntries),
            ],
        ]);
    }

    public function enable(string $module): RedirectResponse
    {
        return $this->setStatus($module, true);
    }

    public function disable(string $module): RedirectResponse
    {
        return $this->setStatus($module, false);
    }

    public function install(Request $request, string $module): RedirectResponse
    {
        $this->administrator();
        abort_unless($this->installer->isEnabled(), 404);

        $validated = $request->validate([
            'version' => ['nullable', 'string', 'regex:/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/'],
        ]);

        try {
            $result = $this->installer->install(
                identifier: $module,
                targetVersion: is_string($validated['version'] ?? null) ? $validated['version'] : null,
                enableAfterInstall: true,
            );
        } catch (Throwable $exception) {
            throw ValidationException::withMessages([
                'module' => $exception->getMessage(),
            ]);
        }

        return back()->with('flash', [
            'type' => 'success',
            'message' => $result->message,
        ]);
    }

    public function update(Request $request, string $module): RedirectResponse
    {
        $this->administrator();
        abort_unless($this->installer->isEnabled(), 404);

        $validated = $request->validate([
            'version' => ['nullable', 'string', 'regex:/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/'],
        ]);

        try {
            $result = $this->installer->install(
                identifier: $module,
                targetVersion: is_string($validated['version'] ?? null) ? $validated['version'] : null,
                enableAfterInstall: false,
            );
        } catch (Throwable $exception) {
            throw ValidationException::withMessages([
                'module' => $exception->getMessage(),
            ]);
        }

        return back()->with('flash', [
            'type' => 'success',
            'message' => $result->message,
        ]);
    }

    public function rollback(string $module): RedirectResponse
    {
        $this->administrator();
        abort_unless($this->installer->isEnabled(), 404);

        try {
            $result = $this->installer->rollback($module);
        } catch (Throwable $exception) {
            throw ValidationException::withMessages([
                'module' => $exception->getMessage(),
            ]);
        }

        return back()->with('flash', [
            'type' => 'success',
            'message' => $result->message,
        ]);
    }

    public function uninstall(string $module): RedirectResponse
    {
        $this->administrator();
        abort_unless($this->installer->isEnabled(), 404);

        try {
            $result = $this->installer->uninstall($module);
        } catch (Throwable $exception) {
            throw ValidationException::withMessages([
                'module' => $exception->getMessage(),
            ]);
        }

        return back()->with('flash', [
            'type' => 'success',
            'message' => $result->message,
        ]);
    }

    public function acknowledgeRestart(): RedirectResponse
    {
        $this->administrator();
        abort_unless((bool) config('modules-marketplace.enabled', false), 404);

        $cleared = $this->states->acknowledgeRestart();
        $this->moduleAdminNavigation->forgetCache();

        if (app()->bound(ModuleMcpRegistry::class)) {
            app()->forgetInstance(ModuleMcpRegistry::class);
        }

        return back()->with('flash', [
            'type' => 'success',
            'message' => $cleared > 0
                ? "Cleared pending restart status for {$cleared} module(s)."
                : 'All module statuses are already up to date.',
        ]);
    }

    public function triggerDeploy(AiEndpointGuard $endpointGuard): RedirectResponse
    {
        $this->administrator();
        abort_unless((bool) config('modules-marketplace.enabled', false), 404);

        $rawUrl = config('modules-marketplace.deploy_webhook_url');
        if (! is_string($rawUrl) || mb_trim($rawUrl) === '') {
            throw ValidationException::withMessages([
                'deploy' => 'No platform deploy webhook URL is configured.',
            ]);
        }

        $url = mb_trim($rawUrl);

        // Enforce HTTPS independently of AiEndpointGuard's AI_ALLOWED_PRIVATE_HOSTS
        // allowlist so deployment credentials are never transmitted in cleartext
        // or routed to private/internal hosts intended only for local AI services.
        if (! str_starts_with(mb_strtolower($url), 'https://')) {
            throw ValidationException::withMessages([
                'deploy' => 'The deploy webhook URL must use HTTPS.',
            ]);
        }

        try {
            $addresses = $endpointGuard->validatedAddresses($url);
        } catch (Throwable $exception) {
            throw ValidationException::withMessages([
                'deploy' => $exception->getMessage(),
            ]);
        }

        if ($addresses === []) {
            throw ValidationException::withMessages([
                'deploy' => 'The deploy webhook host could not be resolved.',
            ]);
        }

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw ValidationException::withMessages([
                    'deploy' => 'The deploy webhook URL must resolve only to public network addresses.',
                ]);
            }
        }

        $method = mb_strtoupper((string) config('modules-marketplace.deploy_webhook_method', 'POST'));
        if (! in_array($method, ['GET', 'POST'], true)) {
            $method = 'POST';
        }

        $token = config('modules-marketplace.deploy_webhook_token');
        $parts = parse_url($url);
        $host = is_array($parts) ? mb_trim((string) ($parts['host'] ?? ''), '[]') : '';
        $safeHost = $host !== '' ? $host : 'configured-host';

        try {
            $request = Http::connectTimeout(5)
                ->timeout(15)
                ->withoutRedirecting()
                ->withOptions([
                    'proxy' => '',
                    'allow_redirects' => false,
                ]);

            if ($host !== '' && filter_var($host, FILTER_VALIDATE_IP) === false) {
                $port = (int) ($parts['port'] ?? 443);
                $formatted = array_map(
                    static fn (string $address): string => str_contains($address, ':') ? "[{$address}]" : $address,
                    $addresses,
                );
                $request = $request->withOptions([
                    'curl' => [
                        CURLOPT_RESOLVE => ["{$host}:{$port}:".implode(',', $formatted)],
                    ],
                ]);
            }

            if (is_string($token) && mb_trim($token) !== '') {
                $request = $request->withToken(mb_trim($token));
            }

            $response = $method === 'GET'
                ? $request->get($url)
                : $request->post($url, [
                    'source' => 'koakademy-marketplace',
                    'triggered_at' => now()->toIso8601String(),
                ]);

            if (! $response->successful()) {
                return back()->with('flash', [
                    'type' => 'error',
                    'message' => "Deploy webhook returned HTTP {$response->status()}. Check your hosting panel logs.",
                ]);
            }
        } catch (Throwable) {
            // Do not pass the raw HTTP client exception to report() because Guzzle
            // embeds the full request URL (including secret path/query tokens).
            report(new RuntimeException("Deploy webhook request to [{$safeHost}] failed."));

            return back()->with('flash', [
                'type' => 'error',
                'message' => 'Could not reach the configured deploy webhook. Verify your server network and webhook URL.',
            ]);
        }

        return back()->with('flash', [
            'type' => 'success',
            'message' => 'Platform update triggered. Your hosting platform is pulling the latest KoAkademy image and rolling out the update.',
        ]);
    }

    /**
     * @param  list<RegistryEntry>  $registryEntries
     * @return list<array<string, mixed>>
     */
    private function modulePayload(array $registryEntries): array
    {
        $catalog = [];

        foreach ($registryEntries as $entry) {
            $catalog[mb_strtolower($entry->manifest->name)] = [
                'manifest' => $entry->manifest,
                'entry' => $entry,
            ];
        }

        foreach ($this->manifests->all() as $manifest) {
            $key = mb_strtolower($manifest->name);

            if (! isset($catalog[$key])) {
                $catalog[$key] = [
                    'manifest' => $manifest,
                    'entry' => null,
                ];
            }
        }

        $modules = array_map(
            fn (array $item): array => $this->serializeModule($item['manifest'], $item['entry']),
            array_values($catalog),
        );

        usort($modules, static fn (array $first, array $second): int => strcasecmp((string) $first['name'], (string) $second['name']));

        return array_values($modules);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeModule(ModuleManifest $manifest, ?RegistryEntry $entry): array
    {
        $installedRecord = $this->manifests->installedModule($manifest->name);
        $installedManifest = $installedRecord?->manifest;
        $installedModule = $this->modules->find($manifest->name);
        $runtimeRecord = $this->runtimeStore->find($manifest->name);
        $isInstalled = $installedRecord !== null || $installedModule instanceof Module;
        $isEnabled = $isInstalled && ($installedModule instanceof Module
            ? $installedModule->isEnabled()
            : $this->states->isEnabled($manifest->name));
        $activationManifest = $installedManifest ?? $manifest;
        $compatibility = $this->compatibility->check($activationManifest);
        $catalogCompatibility = $this->compatibility->check($manifest);
        $activationErrors = $this->activationErrors($activationManifest, $isInstalled, $isEnabled);
        $latestRelease = $entry?->latestRelease();
        $restartRequired = $isInstalled && $this->states->restartRequired($manifest->name);
        $status = ! $isInstalled
            ? 'not_installed'
            : ($restartRequired ? 'restart_required' : ($isEnabled ? 'enabled' : 'disabled'));
        $installationSource = $installedRecord !== null
            ? $installedRecord->source
            : $this->installationSource($installedModule);
        $updateAvailable = $installedManifest !== null
            && $latestRelease !== null
            && version_compare($latestRelease->version, $installedManifest->version, '>');
        $runtimeEnabled = $this->installer->isEnabled();
        $canRollback = $runtimeEnabled
            && $runtimeRecord !== null
            && $this->runtimeStore->canRollback($runtimeRecord);
        $rollbackVersion = $runtimeRecord !== null
            ? ($runtimeRecord->previousVersion ?? $runtimeRecord->bundledVersion)
            : null;

        return [
            'name' => $manifest->name,
            'alias' => $manifest->alias,
            'version' => $latestRelease?->version ?? $manifest->version,
            'installed_version' => $installedManifest?->version,
            'description' => $manifest->description,
            'author' => $manifest->author,
            'license' => $manifest->license,
            'composer_package' => $manifest->composerPackage,
            'repository' => $entry?->repository ?? $manifest->repository,
            'homepage' => $entry?->homepage ?? $manifest->homepage,
            'installed' => $isInstalled,
            'enabled' => $isEnabled,
            'status' => $status,
            'restart_required' => $restartRequired,
            'update_available' => $updateAvailable,
            'installation_source' => $installationSource,
            'update_command' => $this->updateCommand($manifest, $latestRelease, $installationSource),
            'compatible' => $compatibility->isCompatible() && $activationErrors === [],
            'compatibility_errors' => [...$compatibility->errors, ...$activationErrors],
            'update_compatible' => $catalogCompatibility->isCompatible(),
            'update_compatibility_errors' => $catalogCompatibility->errors,
            'can_install' => ! $isInstalled && $runtimeEnabled && $entry !== null && $catalogCompatibility->isCompatible(),
            'can_update' => $updateAvailable && $runtimeEnabled && $entry !== null && $catalogCompatibility->isCompatible(),
            'can_rollback' => $canRollback,
            'rollback_version' => $rollbackVersion,
            'can_uninstall' => $runtimeEnabled && $runtimeRecord !== null,
            'is_runtime_overlay' => $runtimeRecord !== null && $runtimeRecord->bundledVersion !== null,
            'asset_url' => $latestRelease?->assetUrl,
            'released_at' => $latestRelease?->releasedAt,
        ];
    }

    private function installationSource(?Module $module): ?string
    {
        if (! $module instanceof Module) {
            return null;
        }

        $modulePath = str_replace('\\', '/', realpath($module->getPath()) ?: $module->getPath());
        $vendorPath = mb_rtrim(str_replace('\\', '/', base_path('vendor')), '/');

        return str_starts_with($modulePath, $vendorPath.'/') ? 'composer' : 'source';
    }

    private function updateCommand(ModuleManifest $manifest, ?ModuleRelease $release, ?string $installationSource): ?string
    {
        if ($installationSource !== 'composer' || $manifest->composerPackage === null || $release === null) {
            return null;
        }

        return "composer require {$manifest->composerPackage}:{$release->version} --update-with-dependencies";
    }

    private function setStatus(string $moduleName, bool $enabled): RedirectResponse
    {
        $this->administrator();
        abort_unless((bool) config('modules-marketplace.enabled', false), 404);

        $installedRecord = $this->manifests->installedModule($moduleName);
        $module = $this->modules->find($moduleName);
        abort_unless($installedRecord !== null || $module instanceof Module, 404);

        $canonicalName = $installedRecord?->manifest->name ?? $module->getName();
        $manifest = $installedRecord?->manifest ?? $this->manifests->find($canonicalName);
        abort_unless($manifest instanceof ModuleManifest, 404);

        $currentlyEnabled = $module instanceof Module
            ? $module->isEnabled()
            : $this->states->isEnabled($canonicalName);

        $activationErrors = [...$this->compatibility->check($manifest)->errors, ...$this->activationErrors($manifest, true, $currentlyEnabled)];

        if ($enabled && $activationErrors !== []) {
            throw ValidationException::withMessages(['module' => $activationErrors]);
        }

        if (! $enabled) {
            $dependent = collect($this->manifests->enabled())
                ->first(function (ModuleManifest $candidate) use ($manifest): bool {
                    if (strcasecmp($candidate->name, $manifest->name) === 0) {
                        return false;
                    }

                    return collect(array_keys($candidate->requires['modules'] ?? []))
                        ->contains(fn (string $required): bool => strcasecmp($required, $manifest->name) === 0);
                });

            if ($dependent instanceof ModuleManifest) {
                throw ValidationException::withMessages([
                    'module' => "Disable dependent module [{$dependent->name}] before disabling [{$manifest->name}].",
                ]);
            }
        }

        if ($enabled) {
            $this->modulePermissions->sync();
            if ($module instanceof Module) {
                $module->enable();
            } else {
                $this->states->setEnabled($canonicalName, true);
            }
        } else {
            if ($module instanceof Module) {
                $module->disable();
            } else {
                $this->states->setEnabled($canonicalName, false);
            }
        }

        $this->moduleAdminNavigation->forgetCache();

        if (app()->bound(ModuleMcpRegistry::class)) {
            app()->forgetInstance(ModuleMcpRegistry::class);
        }

        $message = $enabled
            ? "Module [{$canonicalName}] is now enabled and active immediately."
            : "Module [{$canonicalName}] has been disabled immediately.";

        return back()->with('flash', [
            'type' => 'success',
            'message' => $message,
        ]);
    }

    /**
     * @return list<string>
     */
    private function activationErrors(ModuleManifest $manifest, bool $isInstalled, bool $isEnabled): array
    {
        if (! $isInstalled || $isEnabled) {
            return [];
        }

        $errors = [];

        foreach (array_keys($manifest->requires['modules'] ?? []) as $requiredModule) {
            $dependency = $this->manifests->installedModule($requiredModule);

            if ($dependency !== null && ! $this->states->isEnabled($dependency->manifest->name)) {
                $errors[] = "Enable module [{$dependency->manifest->name}] first.";
            }
        }

        return $errors;
    }

    private function administrator(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);
        abort_unless($user->is_super_admin, 403);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function userPayload(User $user): array
    {
        return [
            'id' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'avatar' => $user->avatar_url,
            'role' => $user->role?->getLabel() ?? 'Administrator',
            'permissions' => $user->getAllPermissions()->pluck('name')->values()->all(),
        ];
    }
}
