<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;

it('shows installed modules in the marketplace and persists status changes', function (): void {
    $statusesPath = storage_path('framework/testing/module-marketplace-'.uniqid().'.json');
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $user->assignRole(UserRole::Admin->value);

    try {
        File::put($statusesPath, json_encode([
            'Announcement' => true,
            'Cashier' => true,
            'Inventory' => true,
            'LibrarySystem' => true,
            'NotificationCenter' => true,
            'OnlineResources' => true,
            'StudentMedicalRecords' => true,
        ], JSON_THROW_ON_ERROR));

        config([
            'modules-marketplace.enabled' => true,
            'modules-marketplace.registry_url' => null,
            'modules.statuses-file' => $statusesPath,
        ]);

        $this->app->forgetInstance(App\Modules\ModuleStateRepository::class);
        $this->app->forgetInstance(Nwidart\Modules\Contracts\ActivatorInterface::class);
        $this->app->forgetInstance(Nwidart\Modules\Contracts\RepositoryInterface::class);
        $this->app->forgetInstance('modules');

        actingAs($user)
            ->get(portalUrlForAdministrators('/administrators/module-marketplace'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('administrators/module-marketplace/index', false)
                ->where('marketplace.enabled', true)
                ->where('marketplace.instant_activation', true)
                ->has('marketplace.modules', 10)
                ->where('marketplace.modules.0.installed', true)
                ->where('marketplace.modules.0.installation_source', 'composer'));

        Cache::put('admin-navigation-routes:v2', ['stale-route']);

        actingAs($user)
            ->post(portalUrlForAdministrators('/administrators/module-marketplace/Announcement/disable'))
            ->assertRedirect();

        expect(json_decode(File::get($statusesPath), true, 512, JSON_THROW_ON_ERROR)['Announcement'])->toBeFalse()
            ->and((bool) DB::table('module_installations')->where('module_name', 'Announcement')->value('enabled'))->toBeFalse()
            ->and((bool) DB::table('module_installations')->where('module_name', 'Announcement')->value('restart_required'))->toBeFalse()
            ->and(Cache::has('admin-navigation-routes:v2'))->toBeFalse();
    } finally {
        File::delete($statusesPath);
    }
});

it('prevents non-super administrators from changing module status', function (): void {
    $user = User::factory()->create(['role' => UserRole::Registrar]);

    actingAs($user)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/Announcement/disable'))
        ->assertForbidden();
});

it('keeps installed compatibility separate from a newer incompatible catalog release', function (): void {
    $url = 'https://registry.example.test/newer-incompatible.json';
    $data = app(App\Modules\ModuleManifestRepository::class)->find('Announcement')->toArray();
    $data['version'] = '99.0.0';
    $data['requires'] = ['core' => '>=99.0.0'];
    $data['versions'] = [[
        'version' => '99.0.0', 'asset_url' => 'https://example.test/announcement.zip', 'sha256' => str_repeat('a', 64),
        'requires' => ['core' => '>=99.0.0'],
    ]];
    config([
        'modules-marketplace.enabled' => true,
        'modules-marketplace.registry_url' => $url,
        'modules-marketplace.require_signature' => false,
    ]);
    Illuminate\Support\Facades\Http::preventStrayRequests();
    Illuminate\Support\Facades\Http::fake([
        $url => Illuminate\Support\Facades\Http::response(['schema' => 1, 'modules' => [$data]]),
        'https://api.github.com/repos/yukazakiri/koakademy/*' => Illuminate\Support\Facades\Http::response([]),
    ]);
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $user->assignRole(UserRole::Admin);

    actingAs($user)->get(portalUrlForAdministrators('/administrators/module-marketplace'))
        ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('marketplace.modules.0.name', 'Announcement')
        ->where('marketplace.modules.0.compatible', true)
        ->where('marketplace.modules.0.update_available', true)
        ->where('marketplace.modules.0.update_compatible', false));
});

it('allows super administrators to clear legacy restart-required markers from the marketplace', function (): void {
    $superAdmin = User::factory()->create(['role' => UserRole::Admin]);
    $superAdmin->assignRole(UserRole::Admin->value);
    $registrar = User::factory()->create(['role' => UserRole::Registrar]);

    DB::table('module_installations')->upsert([[
        'module_name' => 'OnlineResources',
        'enabled' => true,
        'restart_required' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]], ['module_name'], ['enabled', 'restart_required', 'updated_at']);

    config(['modules-marketplace.enabled' => true]);

    actingAs($registrar)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/acknowledge-restart'))
        ->assertForbidden();

    expect((bool) DB::table('module_installations')->where('module_name', 'OnlineResources')->value('restart_required'))->toBeTrue();

    actingAs($superAdmin)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/acknowledge-restart'))
        ->assertRedirect();

    expect((bool) DB::table('module_installations')->where('module_name', 'OnlineResources')->value('restart_required'))->toBeFalse();
});

it('triggers an SSRF-safe deploy webhook and rejects private webhook destinations', function (): void {
    Spatie\Permission\Models\Role::firstOrCreate(['name' => UserRole::Admin->value, 'guard_name' => 'web']);
    Spatie\Permission\Models\Role::firstOrCreate(['name' => UserRole::Registrar->value, 'guard_name' => 'web']);
    $superAdmin = User::factory()->create(['role' => UserRole::Admin]);
    $superAdmin->assignRole(UserRole::Admin->value);
    $registrar = User::factory()->create(['role' => UserRole::Registrar]);
    $registrar->assignRole(UserRole::Registrar->value);

    config([
        'modules-marketplace.enabled' => true,
        'modules-marketplace.deploy_webhook_url' => 'http://127.0.0.1:3000/api/deploy',
    ]);

    actingAs($registrar)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/trigger-deploy'))
        ->assertForbidden();

    actingAs($superAdmin)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/trigger-deploy'))
        ->assertRedirect()
        ->assertSessionHasErrors('deploy');

    config([
        'modules-marketplace.deploy_webhook_url' => 'https://169.254.169.254/latest/meta-data/',
    ]);

    actingAs($superAdmin)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/trigger-deploy'))
        ->assertRedirect()
        ->assertSessionHasErrors('deploy');

    // AI_ALLOWED_PRIVATE_HOSTS must never allow plaintext HTTP or private IPs
    // for deployment credentials.
    $this->travel(65)->seconds();
    config([
        'ai.security.allowed_private_hosts' => ['127.0.0.1'],
        'modules-marketplace.deploy_webhook_url' => 'http://127.0.0.1:3000/api/deploy',
    ]);

    actingAs($superAdmin)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/trigger-deploy'))
        ->assertRedirect()
        ->assertSessionHasErrors('deploy');

    config([
        'modules-marketplace.deploy_webhook_url' => 'https://127.0.0.1:3000/api/deploy',
    ]);

    actingAs($superAdmin)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/trigger-deploy'))
        ->assertRedirect()
        ->assertSessionHasErrors('deploy');

    // Two rapid attempts hit the route's throttle:2,1 guard; advance past the window
    // before verifying an allowed public HTTPS webhook.
    $this->travel(65)->seconds();
    config(['ai.security.allowed_private_hosts' => []]);

    Illuminate\Support\Facades\Http::fake([
        'https://1.1.1.1/hooks/koakademy' => Illuminate\Support\Facades\Http::response(['ok' => true], 200),
    ]);

    config([
        'modules-marketplace.deploy_webhook_url' => 'https://1.1.1.1/hooks/koakademy',
        'modules-marketplace.deploy_webhook_token' => 'secret-deploy-token',
        'modules-marketplace.deploy_webhook_method' => 'POST',
    ]);

    actingAs($superAdmin)
        ->post(portalUrlForAdministrators('/administrators/module-marketplace/trigger-deploy'))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    Illuminate\Support\Facades\Http::assertSent(fn (Illuminate\Http\Client\Request $req): bool => $req->url() === 'https://1.1.1.1/hooks/koakademy'
        && $req->hasHeader('Authorization', 'Bearer secret-deploy-token'));
});
