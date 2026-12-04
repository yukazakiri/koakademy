<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\GeneralSettingsService;
use App\Services\ObservabilityToolsSettingsService;
use App\Support\ObservabilityRuntimeOverrides;
use App\Support\SystemManagementPermissions;
use Astro\Trail\Capture\Sampler;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use MohammedMojaly\Laralyze\Recorders\Cache as LaralyzeCacheRecorder;
use MohammedMojaly\Laralyze\Recorders\Queries as LaralyzeQueriesRecorder;
use MohammedMojaly\Laralyze\Recorders\Visits as LaralyzeVisitsRecorder;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\withoutMiddleware;

function grantObservabilityToolsPermissions(User $user, array $sections): void
{
    foreach ($sections as $section) {
        $viewPermission = SystemManagementPermissions::viewPermission($section);
        Permission::firstOrCreate(['name' => $viewPermission, 'guard_name' => 'web']);
        $user->givePermissionTo($viewPermission);

        $updatePermission = SystemManagementPermissions::updatePermission($section);
        if ($updatePermission !== null) {
            Permission::firstOrCreate(['name' => $updatePermission, 'guard_name' => 'web']);
            $user->givePermissionTo($updatePermission);
        }
    }
}

/** @return array<string, mixed> */
function validObservabilityToolsPayload(array $overrides = []): array
{
    $payload = [
        'tools' => [
            'laralyze' => [
                'enabled' => true,
                'retention' => 45,
                'requests_sample_rate' => 0.5,
                'slow_request_threshold' => 750,
                'traces_enabled' => true,
                'traces_sample_rate' => 0.25,
                'ai_recorder_enabled' => true,
                'assistant_enabled' => false,
                'recorders' => [
                    'requests' => true,
                    'queries' => false,
                    'database' => true,
                    'exceptions' => true,
                    'jobs' => true,
                    'scheduled_tasks' => true,
                    'commands' => true,
                    'cache' => false,
                    'outgoing_requests' => true,
                    'mail' => true,
                    'notifications' => true,
                    'logs' => true,
                    'users' => true,
                    'servers' => true,
                    'visits' => false,
                ],
                'alerts' => [
                    'mail' => 'ops@example.edu, alerts@example.edu',
                    'slack_webhook' => 'https://hooks.slack.com/services/T000/B000/secretSlack1234',
                    'clear_slack_webhook' => false,
                    'discord_webhook' => 'https://discord.com/api/webhooks/123456/secretDiscord5678',
                    'clear_discord_webhook' => false,
                    'every' => 30,
                    'rules_exceptions' => true,
                    'rules_error_rate' => 10,
                    'rules_failed_jobs' => 15,
                ],
            ],
            'pulse' => [
                'enabled' => true,
                'user_requests_sample_rate' => 0.2,
                'slow_requests_sample_rate' => 0.3,
                'slow_queries_sample_rate' => 0.4,
                'cache_interactions_sample_rate' => 0.1,
            ],
            'trail' => [
                'enabled' => true,
                'dashboard_enabled' => false,
                'sampling' => 0.75,
                'retention' => 21,
                'capture_enabled' => true,
                'capture_system_prompt' => false,
            ],
            'telescope' => [
                'enabled' => false,
            ],
            'nightwatch' => [
                'enabled' => true,
                'token' => 'nw-secret-token-123456',
                'clear_token' => false,
                'requests_sample_rate' => 0.25,
                'commands_sample_rate' => 0.5,
                'exceptions_sample_rate' => 1.0,
                'scheduled_tasks_sample_rate' => 0.5,
                'capture_request_payload' => false,
                'capture_exception_source_code' => true,
                'ingest_uri' => '127.0.0.1:2407',
            ],
            'laraowl' => [
                'enabled' => true,
                'server_url' => 'https://laraowl.example.edu',
                'token' => 'lo-secret-token-987654',
                'clear_token' => false,
                'requests_sample_rate' => 0.5,
                'commands_sample_rate' => 0.5,
                'exceptions_sample_rate' => 1.0,
                'tasks_sample_rate' => 0.5,
                'capture_payload' => false,
            ],
            'simplestats' => [
                'enabled' => true,
                'api_url' => 'https://simplestats.io/api/v1/',
                'api_token' => 'ss-secret-token-abcdef',
                'clear_token' => false,
                'beacon_enabled' => true,
                'log_errors' => true,
            ],
        ],
    ];

    return array_replace_recursive($payload, $overrides);
}

it('renders the observability page with tools metadata, diagnostics, and masked legacy secrets', function (): void {
    $this->withoutVite();
    app(GeneralSettingsService::class)->replaceGlobalSettings(null);
    app(ObservabilityToolsSettingsService::class)->resetCache();

    GeneralSetting::factory()->create([
        'more_configs' => [
            'observability_tools' => [
                // Legacy unencrypted token remains backwards-compatible
                'nightwatch' => ['enabled' => true, 'token' => 'nw-super-secret-value-9999'],
            ],
        ],
    ]);

    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);

    actingAs($user)
        ->get(portalUrlForAdministrators('/administrators/system-management/observability'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/system-management/observability', false)
            ->has('observability_tools.tools.laralyze.recorders')
            ->has('observability_tools.tools.laralyze.alerts')
            ->has('observability_tools.tools.pulse')
            ->has('observability_tools.tools.trail')
            ->has('observability_tools.tools.nightwatch')
            ->has('observability_tools.tools.laraowl')
            ->has('observability_tools.tools.simplestats')
            ->has('observability_tools.meta.laralyze.dashboard_url')
            ->has('observability_tools.meta.pulse.dashboard_url')
            ->has('observability_tools.meta.trail.dashboard_url')
            ->has('observability_tools.meta.horizon.dashboard_url')
            ->has('observability_tools.diagnostics.runtime')
            ->has('observability_tools.diagnostics.laralyze')
            ->has('observability_tools.diagnostics.pulse')
            ->has('observability_tools.diagnostics.trail')
            ->where('observability_tools.has_saved_overrides', true)
            ->where('observability_tools.tools.nightwatch.has_token', true)
            ->where('observability_tools.tools.nightwatch.token', ''));
});

it('persists encrypted secrets, writes early boot snapshot, and applies granular config', function (): void {
    app(GeneralSettingsService::class)->replaceGlobalSettings(null);
    app(ObservabilityToolsSettingsService::class)->resetCache();

    $settings = GeneralSetting::factory()->create();
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload(),
        )
        ->assertRedirect()
        ->assertSessionHas('success');

    $settings->refresh();
    $stored = $settings->more_configs['observability_tools'] ?? [];

    // Secrets are encrypted at rest in DB (never stored in plaintext)
    expect($stored['nightwatch']['token'])->toStartWith('enc:')
        ->and($stored['nightwatch']['token'])->not->toContain('nw-secret-token-123456')
        ->and($stored['laraowl']['token'])->toStartWith('enc:')
        ->and($stored['simplestats']['api_token'])->toStartWith('enc:')
        ->and($stored['laralyze']['alerts']['slack'])->toStartWith('enc:')
        ->and($stored['laralyze']['alerts']['discord'])->toStartWith('enc:')
        ->and($stored['laralyze']['enabled'])->toBeTrue()
        ->and($stored['laralyze']['retention'])->toBe(45);

    // Decrypted runtime config matches saved values, including granular recorders and alerts
    expect(config('laralyze.enabled'))->toBeTrue()
        ->and(config('laralyze.retention'))->toBe(45)
        ->and(config('laralyze.recorders')[LaralyzeQueriesRecorder::class]['enabled'])->toBeFalse()
        ->and(config('laralyze.recorders')[LaralyzeCacheRecorder::class]['enabled'])->toBeFalse()
        ->and(config('laralyze.recorders')[LaralyzeVisitsRecorder::class]['enabled'])->toBeFalse()
        ->and(config('laralyze.alerts.mail'))->toBe('ops@example.edu, alerts@example.edu')
        ->and(config('laralyze.alerts.slack'))->toBe('https://hooks.slack.com/services/T000/B000/secretSlack1234')
        ->and(config('laralyze.alerts.discord'))->toBe('https://discord.com/api/webhooks/123456/secretDiscord5678')
        ->and(config('laralyze.alerts.every'))->toBe(30)
        ->and(config('laralyze.alerts.rules.error_rate'))->toBe(10)
        ->and(config('laralyze.alerts.rules.failed_jobs'))->toBe(15)
        ->and(config('pulse.enabled'))->toBeTrue()
        ->and(config('trail.enabled'))->toBeTrue()
        ->and(config('trail.dashboard.enabled'))->toBeFalse()
        ->and(config('trail.retention'))->toBe(21)
        ->and(config('nightwatch.enabled'))->toBeTrue()
        ->and(config('nightwatch.token'))->toBe('nw-secret-token-123456')
        ->and(config('laraowl.enabled'))->toBeTrue()
        ->and(config('laraowl.server_url'))->toBe('https://laraowl.example.edu')
        ->and(config('laraowl.token'))->toBe('lo-secret-token-987654')
        ->and(config('simplestats-client.enabled'))->toBeTrue()
        ->and(config('simplestats-client.api_token'))->toBe('ss-secret-token-abcdef')
        ->and(config('simplestats-client.beacon.enabled'))->toBeTrue();

    // Runtime snapshot file exists, holds encrypted secrets only, and bootstraps cleanly before providers
    $snapshotPath = ObservabilityRuntimeOverrides::snapshotPath();
    expect(is_file($snapshotPath))->toBeTrue();
    $rawSnapshot = (string) file_get_contents($snapshotPath);
    expect($rawSnapshot)->not->toContain('nw-secret-token-123456')
        ->and($rawSnapshot)->not->toContain('secretSlack1234');

    // Simulate a fresh request boot where defaults start disabled
    config([
        'laralyze.enabled' => false,
        'pulse.enabled' => false,
        'nightwatch.enabled' => false,
        'nightwatch.token' => null,
        'laraowl.enabled' => false,
        'laraowl.token' => null,
        'simplestats-client.enabled' => false,
        'simplestats-client.api_token' => null,
        'laralyze.alerts.slack' => null,
    ]);

    ObservabilityRuntimeOverrides::bootstrap(app());

    expect(config('laralyze.enabled'))->toBeTrue()
        ->and(config('pulse.enabled'))->toBeTrue()
        ->and(config('nightwatch.enabled'))->toBeTrue()
        ->and(config('nightwatch.token'))->toBe('nw-secret-token-123456')
        ->and(config('laraowl.enabled'))->toBeTrue()
        ->and(config('laraowl.token'))->toBe('lo-secret-token-987654')
        ->and(config('simplestats-client.enabled'))->toBeTrue()
        ->and(config('simplestats-client.api_token'))->toBe('ss-secret-token-abcdef')
        ->and(config('laralyze.alerts.slack'))->toBe('https://hooks.slack.com/services/T000/B000/secretSlack1234');
});

it('preserves stored tokens and webhooks when blank and allows disabling tools and clearing secrets', function (): void {
    app(GeneralSettingsService::class)->replaceGlobalSettings(null);
    app(ObservabilityToolsSettingsService::class)->resetCache();

    GeneralSetting::factory()->create();
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload(),
        )
        ->assertRedirect();

    // Update again with blank token & webhooks: existing secrets must be preserved
    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload([
                'tools' => [
                    'nightwatch' => ['token' => '', 'clear_token' => false],
                    'laralyze' => [
                        'alerts' => [
                            'slack_webhook' => '',
                            'clear_slack_webhook' => false,
                            'discord_webhook' => '',
                            'clear_discord_webhook' => false,
                        ],
                    ],
                ],
            ]),
        )
        ->assertRedirect();

    expect(config('nightwatch.token'))->toBe('nw-secret-token-123456')
        ->and(config('laralyze.alerts.slack'))->toBe('https://hooks.slack.com/services/T000/B000/secretSlack1234')
        ->and(config('laralyze.alerts.discord'))->toBe('https://discord.com/api/webhooks/123456/secretDiscord5678');

    // Disable and clear tokens + webhooks
    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload([
                'tools' => [
                    'laralyze' => [
                        'enabled' => false,
                        'alerts' => [
                            'slack_webhook' => '',
                            'clear_slack_webhook' => true,
                            'discord_webhook' => '',
                            'clear_discord_webhook' => true,
                        ],
                    ],
                    'pulse' => ['enabled' => false],
                    'nightwatch' => ['enabled' => false, 'token' => '', 'clear_token' => true],
                    'laraowl' => ['enabled' => false, 'token' => '', 'clear_token' => true],
                    'simplestats' => ['enabled' => false, 'api_token' => '', 'clear_token' => true],
                ],
            ]),
        )
        ->assertRedirect();

    expect(config('laralyze.enabled'))->toBeFalse()
        ->and(config('laralyze.alerts.slack'))->toBeNull()
        ->and(config('laralyze.alerts.discord'))->toBeNull()
        ->and(config('pulse.enabled'))->toBeFalse()
        ->and(config('nightwatch.enabled'))->toBeFalse()
        ->and(config('nightwatch.token'))->toBeNull()
        ->and(config('laraowl.enabled'))->toBeFalse()
        ->and(config('simplestats-client.enabled'))->toBeFalse();
});

it('rejects enabling external observability tools without a token', function (): void {
    app(GeneralSettingsService::class)->replaceGlobalSettings(null);
    app(ObservabilityToolsSettingsService::class)->resetCache();
    config([
        'nightwatch.token' => null,
        'laraowl.token' => null,
        'simplestats-client.api_token' => null,
    ]);

    GeneralSetting::factory()->create();
    $user = User::factory()->create(['role' => UserRole::Admin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload([
                'tools' => [
                    'nightwatch' => ['enabled' => true, 'token' => ''],
                    'laraowl' => ['enabled' => true, 'token' => ''],
                    'simplestats' => ['enabled' => true, 'api_token' => ''],
                ],
            ]),
        )
        ->assertSessionHasErrors([
            'tools.nightwatch.token',
            'tools.laraowl.token',
            'tools.simplestats.api_token',
        ]);
});

it('rejects SSRF URLs, invalid ingest URIs, and unsafe webhook URLs', function (array $override, string $expectedErrorKey): void {
    app(GeneralSettingsService::class)->replaceGlobalSettings(null);
    app(ObservabilityToolsSettingsService::class)->resetCache();

    GeneralSetting::factory()->create();
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload($override),
        )
        ->assertSessionHasErrors($expectedErrorKey);
})->with([
    'AWS metadata IP in LaraOwl URL' => [
        ['tools' => ['laraowl' => ['server_url' => 'http://169.254.169.254/latest/meta-data']]],
        'tools.laraowl.server_url',
    ],
    'GCP metadata host in SimpleStats URL' => [
        ['tools' => ['simplestats' => ['api_url' => 'https://metadata.google.internal/computeMetadata/v1/']]],
        'tools.simplestats.api_url',
    ],
    'Private RFC1918 IP in LaraOwl URL' => [
        ['tools' => ['laraowl' => ['server_url' => 'https://10.0.0.5/api']]],
        'tools.laraowl.server_url',
    ],
    'Loopback host in SimpleStats URL' => [
        ['tools' => ['simplestats' => ['api_url' => 'https://localhost:8080/api']]],
        'tools.simplestats.api_url',
    ],
    'Non-HTTP scheme in LaraOwl URL' => [
        ['tools' => ['laraowl' => ['server_url' => 'file:///etc/passwd']]],
        'tools.laraowl.server_url',
    ],
    'Scheme included in Nightwatch ingest URI' => [
        ['tools' => ['nightwatch' => ['ingest_uri' => 'http://127.0.0.1:2407']]],
        'tools.nightwatch.ingest_uri',
    ],
    'Metadata IP in Nightwatch ingest URI' => [
        ['tools' => ['nightwatch' => ['ingest_uri' => '169.254.169.254:2407']]],
        'tools.nightwatch.ingest_uri',
    ],
    'Out of range port in Nightwatch ingest URI' => [
        ['tools' => ['nightwatch' => ['ingest_uri' => '127.0.0.1:70000']]],
        'tools.nightwatch.ingest_uri',
    ],
    'Invalid alert email address' => [
        ['tools' => ['laralyze' => ['alerts' => ['mail' => 'valid@example.edu, not-an-email']]]],
        'tools.laralyze.alerts.mail',
    ],
    'Plain HTTP Slack webhook' => [
        ['tools' => ['laralyze' => ['alerts' => ['slack_webhook' => 'http://hooks.slack.com/services/a/b/c']]]],
        'tools.laralyze.alerts.slack_webhook',
    ],
    'Loopback Discord webhook' => [
        ['tools' => ['laralyze' => ['alerts' => ['discord_webhook' => 'https://127.0.0.1/api/webhooks/1/2']]]],
        'tools.laralyze.alerts.discord_webhook',
    ],
]);

it('tests LaraOwl and SimpleStats connections safely using candidate credentials', function (): void {
    Http::fake([
        'https://laraowl.example.edu/api/records' => Http::response(['status' => 'ok'], 200),
        'https://simplestats.io/api/v1/stats-views' => Http::response(['message' => 'Validation error'], 422),
    ]);

    GeneralSetting::factory()->create();
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/system-management/observability/tools/test'), [
            'tool' => 'laraowl',
            'candidate' => [
                'server_url' => 'https://laraowl.example.edu',
                'token' => 'lo-test-token',
            ],
        ])
        ->assertSuccessful()
        ->assertJsonPath('ok', true);

    actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/system-management/observability/tools/test'), [
            'tool' => 'simplestats',
            'candidate' => [
                'api_url' => 'https://simplestats.io/api/v1/',
                'api_token' => 'ss-test-token',
            ],
        ])
        ->assertSuccessful()
        ->assertJsonPath('ok', true);
});

it('reports authentication failure and blocks SSRF targets on connection probe', function (): void {
    Http::fake([
        'https://simplestats.io/api/v1/stats-views' => Http::response(['message' => 'Unauthenticated'], 401),
    ]);

    GeneralSetting::factory()->create();
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/system-management/observability/tools/test'), [
            'tool' => 'simplestats',
            'candidate' => [
                'api_url' => 'https://simplestats.io/api/v1/',
                'api_token' => 'invalid-token',
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('ok', false);

    actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/system-management/observability/tools/test'), [
            'tool' => 'laraowl',
            'candidate' => [
                'server_url' => 'http://169.254.169.254/latest/meta-data',
                'token' => 'lo-token',
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('ok', false);
});

it('pauses and resumes Trail recording via its cache flag', function (): void {
    Cache::forget(Sampler::PAUSE_KEY);
    GeneralSetting::factory()->create();
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/system-management/observability/tools/trail-recording'), [
            'action' => 'pause',
        ])
        ->assertSuccessful()
        ->assertJsonPath('paused', true);

    expect((bool) Cache::get(Sampler::PAUSE_KEY, false))->toBeTrue();

    actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/system-management/observability/tools/trail-recording'), [
            'action' => 'resume',
        ])
        ->assertSuccessful()
        ->assertJsonPath('paused', false);

    expect((bool) Cache::get(Sampler::PAUSE_KEY, false))->toBeFalse();
});

it('resets saved observability overrides and clears the runtime snapshot', function (): void {
    app(GeneralSettingsService::class)->replaceGlobalSettings(null);
    app(ObservabilityToolsSettingsService::class)->resetCache();

    $settings = GeneralSetting::factory()->create();
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload(),
        )
        ->assertRedirect();

    expect(ObservabilityRuntimeOverrides::hasSnapshot())->toBeTrue();

    actingAs($user)
        ->delete(portalUrlForAdministrators('/administrators/system-management/observability/tools'))
        ->assertRedirect()
        ->assertSessionHas('success');

    $settings->refresh();

    expect($settings->more_configs['observability_tools'] ?? null)->toBeNull()
        ->and(ObservabilityRuntimeOverrides::hasSnapshot())->toBeFalse()
        ->and(app(ObservabilityToolsSettingsService::class)->hasSavedOverrides())->toBeFalse();
});

it('forbids mutating, probing, pausing, or resetting observability tools without update permission', function (): void {
    GeneralSetting::factory()->create();
    $user = User::factory()->create(['role' => UserRole::Admin]);
    grantObservabilityToolsPermissions($user, []);
    withoutMiddleware();

    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload(),
        )
        ->assertForbidden();

    actingAs($user)
        ->delete(portalUrlForAdministrators('/administrators/system-management/observability/tools'))
        ->assertForbidden();

    actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/system-management/observability/tools/test'), [
            'tool' => 'laraowl',
        ])
        ->assertForbidden();

    actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/system-management/observability/tools/trail-recording'), [
            'action' => 'pause',
        ])
        ->assertForbidden();
});

it('leaves default config untouched when no observability tool overrides are saved', function (): void {
    app(GeneralSettingsService::class)->replaceGlobalSettings(null);
    app(ObservabilityToolsSettingsService::class)->resetCache();
    GeneralSetting::factory()->create(['more_configs' => []]);

    config(['pulse.enabled' => false, 'nightwatch.enabled' => false]);

    app(ObservabilityToolsSettingsService::class)->applyToConfig();

    expect(config('pulse.enabled'))->toBeFalse()
        ->and(config('nightwatch.enabled'))->toBeFalse();
});

it('keeps observability overrides and decrypted secrets out of config:cache output while still applying on normal boots', function (): void {
    app(GeneralSettingsService::class)->replaceGlobalSettings(null);
    app(ObservabilityToolsSettingsService::class)->resetCache();

    GeneralSetting::factory()->create();
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload([
                'tools' => [
                    'nightwatch' => [
                        'enabled' => true,
                        'token' => 'nw-never-serialize-into-config-cache',
                    ],
                ],
            ]),
        )
        ->assertRedirect();

    $cacheDir = storage_path('framework/testing');
    if (! is_dir($cacheDir)) {
        mkdir($cacheDir, 0755, true);
    }
    $relativeCacheFile = 'storage/framework/testing/obs_config_cache_'.bin2hex(random_bytes(6)).'.php';
    $cacheFile = base_path($relativeCacheFile);
    $previousCacheGetenv = getenv('APP_CONFIG_CACHE');
    $hadCacheEnv = array_key_exists('APP_CONFIG_CACHE', $_ENV);
    $previousCacheEnv = $_ENV['APP_CONFIG_CACHE'] ?? null;
    $hadCacheServer = array_key_exists('APP_CONFIG_CACHE', $_SERVER);
    $previousCacheServer = $_SERVER['APP_CONFIG_CACHE'] ?? null;

    putenv("APP_CONFIG_CACHE={$relativeCacheFile}");
    $_ENV['APP_CONFIG_CACHE'] = $relativeCacheFile;
    $_SERVER['APP_CONFIG_CACHE'] = $relativeCacheFile;

    $originalApp = $this->app;
    $restoreOriginalApp = static function () use ($originalApp): void {
        Container::setInstance($originalApp);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($originalApp);
        Model::setConnectionResolver($originalApp->make('db'));
        Model::setEventDispatcher($originalApp->make('events'));
    };

    $bootFreshConfig = static function () use ($restoreOriginalApp): array {
        $bootedApp = null;

        try {
            $bootedApp = require base_path('bootstrap/app.php');
            $bootedApp->setBasePath(base_path());
            $bootedApp->make(Kernel::class)->bootstrap();

            return [
                'cached' => $bootedApp->configurationIsCached(),
                'enabled' => $bootedApp['config']->get('nightwatch.enabled'),
                'token' => $bootedApp['config']->get('nightwatch.token'),
            ];
        } finally {
            $bootedApp?->flush();
            $restoreOriginalApp();
        }
    };

    try {
        try {
            $exitCode = Artisan::call('config:cache');
        } finally {
            // ConfigCacheCommand::getFreshConfiguration() boots an inner Application
            // which overwrites global Container/Facade/Model singletons.
            $restoreOriginalApp();
        }

        expect($exitCode)->toBe(0)
            ->and(is_file($cacheFile))->toBeTrue();

        $cachedContents = (string) file_get_contents($cacheFile);
        expect($cachedContents)->not->toContain('nw-never-serialize-into-config-cache');

        /** @var array<string, mixed> $cachedConfig */
        $cachedConfig = require $cacheFile;
        expect($cachedConfig['nightwatch']['token'] ?? null)->not->toBe('nw-never-serialize-into-config-cache');

        // Normal boot reading the cached config must still overlay runtime overrides dynamically.
        $booted = $bootFreshConfig();

        expect($booted['cached'])->toBeTrue()
            ->and($booted['enabled'])->toBeTrue()
            ->and($booted['token'])->toBe('nw-never-serialize-into-config-cache');

        // After resetting overrides, a fresh boot reading the same cached config returns to deployment defaults.
        $originalApp->make(ObservabilityToolsSettingsService::class)->resetToDefaults($user);

        $afterReset = $bootFreshConfig();

        expect($afterReset['token'])->not->toBe('nw-never-serialize-into-config-cache');
    } finally {
        $restoreOriginalApp();
        @unlink($cacheFile);
        if ($previousCacheGetenv === false) {
            putenv('APP_CONFIG_CACHE');
        } else {
            putenv("APP_CONFIG_CACHE={$previousCacheGetenv}");
        }
        if ($hadCacheEnv) {
            $_ENV['APP_CONFIG_CACHE'] = $previousCacheEnv;
        } else {
            unset($_ENV['APP_CONFIG_CACHE']);
        }
        if ($hadCacheServer) {
            $_SERVER['APP_CONFIG_CACHE'] = $previousCacheServer;
        } else {
            unset($_SERVER['APP_CONFIG_CACHE']);
        }
    }
});

it('blocks embedded IPv4 cloud metadata addresses in IPv6 transition forms even when allowlisted', function (): void {
    $guard = app(App\Services\ObservabilityEndpointGuard::class);

    // Ordinary local agents remain allowed.
    expect($guard->validateHostPort('127.0.0.1:2407'))->toBeNull()
        ->and($guard->validateHostPort('[::1]:2407'))->toBeNull();

    // Embedded IPv4 metadata targets must always be rejected.
    expect($guard->validateHostPort('[::ffff:100.100.100.200]:80'))->not->toBeNull()
        ->and($guard->validateHostPort('[::ffff:6464:64c8]:80'))->not->toBeNull()
        ->and($guard->validateHostPort('[64:ff9b::100.100.100.200]:80'))->not->toBeNull()
        ->and($guard->validateHostPort('[::ffff:169.254.169.254]:80'))->not->toBeNull();

    // Even if allowlisted, mapped Alibaba metadata must still be unconditionally blocked.
    config()->set('observability.allowed_private_hosts', '::ffff:100.100.100.200,::ffff:0:0/96');
    expect($guard->validateExternalUrl('https://[::ffff:100.100.100.200]/api', requireHttps: true, resolveDns: false))
        ->not->toBeNull();
});

it('encrypts plaintext tokens even when they start with the enc: prefix', function (): void {
    app(GeneralSettingsService::class)->replaceGlobalSettings(null);
    app(ObservabilityToolsSettingsService::class)->resetCache();

    $settings = GeneralSetting::factory()->create();
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    $literalToken = 'enc:literal-provider-token-9876';

    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload([
                'tools' => [
                    'nightwatch' => ['enabled' => true, 'token' => $literalToken],
                ],
            ]),
        )
        ->assertRedirect()
        ->assertSessionHas('success');

    $settings->refresh();
    $storedToken = (string) ($settings->more_configs['observability_tools']['nightwatch']['token'] ?? '');

    expect($storedToken)->toStartWith('enc:')
        ->and($storedToken)->not->toBe($literalToken)
        ->and($storedToken)->not->toContain('literal-provider-token-9876')
        ->and(config('nightwatch.token'))->toBe($literalToken)
        ->and(app(ObservabilityToolsSettingsService::class)->get()['nightwatch']['token'])->toBe($literalToken);

    config(['nightwatch.token' => null, 'nightwatch.enabled' => false]);
    ObservabilityRuntimeOverrides::bootstrap(app());

    expect(config('nightwatch.enabled'))->toBeTrue()
        ->and(config('nightwatch.token'))->toBe($literalToken);
});

it('rejects enabled external tools when clear_token is true even if a nonblank token is submitted', function (): void {
    app(GeneralSettingsService::class)->replaceGlobalSettings(null);
    app(ObservabilityToolsSettingsService::class)->resetCache();

    GeneralSetting::factory()->create();
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload([
                'tools' => [
                    'nightwatch' => ['enabled' => true, 'token' => 'nw-ignored', 'clear_token' => true],
                    'laraowl' => ['enabled' => true, 'token' => 'lo-ignored', 'clear_token' => true],
                    'simplestats' => ['enabled' => true, 'api_token' => 'ss-ignored', 'clear_token' => true],
                ],
            ]),
        )
        ->assertSessionHasErrors([
            'tools.nightwatch.token',
            'tools.laraowl.token',
            'tools.simplestats.api_token',
        ]);
});

it('preserves resolved destinations when omitted from partial payloads and resets defaults only on explicit blank', function (): void {
    app(GeneralSettingsService::class)->replaceGlobalSettings(null);
    app(ObservabilityToolsSettingsService::class)->resetCache();

    GeneralSetting::factory()->create();
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload([
                'tools' => [
                    'nightwatch' => ['ingest_uri' => 'nightwatch-agent.internal:2408'],
                    'laraowl' => ['server_url' => 'https://owl.custom.edu'],
                    'simplestats' => ['api_url' => 'https://stats.custom.edu/api/v1/'],
                ],
            ]),
        )
        ->assertRedirect();

    // Omit destination keys while updating sample rates — existing custom destinations must stay intact.
    $partialPayload = validObservabilityToolsPayload([
        'tools' => [
            'laraowl' => ['requests_sample_rate' => 0.25],
        ],
    ]);
    unset(
        $partialPayload['tools']['nightwatch']['ingest_uri'],
        $partialPayload['tools']['laraowl']['server_url'],
        $partialPayload['tools']['simplestats']['api_url'],
    );

    actingAs($user)
        ->put(portalUrlForAdministrators('/administrators/system-management/observability/tools'), $partialPayload)
        ->assertRedirect()
        ->assertSessionHas('success');

    $resolved = app(ObservabilityToolsSettingsService::class)->get();
    expect($resolved['nightwatch']['ingest_uri'])->toBe('nightwatch-agent.internal:2408')
        ->and($resolved['laraowl']['server_url'])->toBe('https://owl.custom.edu')
        ->and($resolved['simplestats']['api_url'])->toBe('https://stats.custom.edu/api/v1/')
        ->and($resolved['laraowl']['requests_sample_rate'])->toBe(0.25);

    // Explicitly blank destination resets to package default.
    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload([
                'tools' => [
                    'nightwatch' => ['ingest_uri' => ''],
                    'laraowl' => ['server_url' => ''],
                    'simplestats' => ['api_url' => ''],
                ],
            ]),
        )
        ->assertRedirect();

    $afterBlank = app(ObservabilityToolsSettingsService::class)->get();
    expect($afterBlank['nightwatch']['ingest_uri'])->toBe('127.0.0.1:2407')
        ->and($afterBlank['laraowl']['server_url'])->toBe('https://laraowl.test')
        ->and($afterBlank['simplestats']['api_url'])->toBe('https://simplestats.io/api/v1/');
});

it('blocks HTTP redirects during LaraOwl and SimpleStats connection probes', function (): void {
    Http::preventStrayRequests();
    Http::fake([
        'https://laraowl.example.edu/api/records' => Http::response('', 302, ['Location' => 'https://redirected.example.test/laraowl']),
        'https://simplestats.io/api/v1/stats-views' => Http::response('', 302, ['Location' => 'https://redirected.example.test/simplestats']),
    ]);

    GeneralSetting::factory()->create();
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/system-management/observability/tools/test'), [
            'tool' => 'laraowl',
            'candidate' => [
                'server_url' => 'https://laraowl.example.edu',
                'token' => 'lo-test-token',
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('ok', false)
        ->assertJsonPath('message', 'LaraOwl server returned a redirect (HTTP 302), which is blocked for security. Configure the direct endpoint URL.');

    Http::assertSentCount(1);

    actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/system-management/observability/tools/test'), [
            'tool' => 'simplestats',
            'candidate' => [
                'api_url' => 'https://simplestats.io/api/v1/',
                'api_token' => 'ss-test-token',
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('ok', false)
        ->assertJsonPath('message', 'SimpleStats API returned a redirect (HTTP 302), which is blocked for security. Configure the direct API URL.');

    Http::assertSentCount(2);
});

it('preserves sibling global settings, rolls back on snapshot write failure, and enforces monotonic snapshot revisions', function (): void {
    app(GeneralSettingsService::class)->replaceGlobalSettings(null);
    app(ObservabilityToolsSettingsService::class)->resetCache();

    $settings = GeneralSetting::factory()->create([
        'more_configs' => [
            'grade_release' => ['published' => true, 'term' => '1st'],
        ],
    ]);
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    // Successful save preserves sibling keys and stamps revision 1.
    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload(['tools' => ['laralyze' => ['retention' => 45]]]),
        )
        ->assertRedirect()
        ->assertSessionHas('success');

    $settings->refresh();
    expect($settings->more_configs['grade_release'])->toBe(['published' => true, 'term' => '1st'])
        ->and($settings->more_configs['observability_tools']['_revision'])->toBe(1);

    // Older revision cannot overwrite a newer snapshot and reports WRITE_SKIPPED_STALE.
    expect(ObservabilityRuntimeOverrides::writeSnapshotWithStatus([
        '_revision' => 5,
        'laralyze' => ['retention' => 90],
    ]))->toBe(ObservabilityRuntimeOverrides::WRITE_WRITTEN);
    expect(ObservabilityRuntimeOverrides::writeSnapshotWithStatus([
        '_revision' => 2,
        'laralyze' => ['retention' => 10],
    ]))->toBe(ObservabilityRuntimeOverrides::WRITE_SKIPPED_STALE);
    expect(ObservabilityRuntimeOverrides::writeSnapshot([
        '_revision' => 2,
        'laralyze' => ['retention' => 10],
    ]))->toBeFalse();
    expect(ObservabilityRuntimeOverrides::snapshotRevision())->toBe(5);

    // An admin save reconciles past a higher snapshot revision (DB rev 1, disk rev 5 -> rev 6).
    actingAs($user)
        ->put(
            portalUrlForAdministrators('/administrators/system-management/observability/tools'),
            validObservabilityToolsPayload(['tools' => ['laralyze' => ['retention' => 60]]]),
        )
        ->assertRedirect()
        ->assertSessionHas('success');

    $settings->refresh();
    expect($settings->more_configs['observability_tools']['_revision'])->toBe(6)
        ->and(ObservabilityRuntimeOverrides::snapshotRevision())->toBe(6);

    // Point snapshot path at an existing directory so publication fails; DB must roll back and report error.
    $blockingDir = storage_path('framework/testing/unwritable-snapshot-dir-'.bin2hex(random_bytes(4)));
    mkdir($blockingDir, 0755, true);

    try {
        ObservabilityRuntimeOverrides::setCustomSnapshotPath($blockingDir);
        session()->forget('success');

        actingAs($user)
            ->put(
                portalUrlForAdministrators('/administrators/system-management/observability/tools'),
                validObservabilityToolsPayload(['tools' => ['laralyze' => ['retention' => 120]]]),
            )
            ->assertRedirect()
            ->assertSessionHasErrors('observability_tools')
            ->assertSessionMissing('success');

        $settings->refresh();
        expect($settings->more_configs['observability_tools']['laralyze']['retention'])->toBe(60)
            ->and($settings->more_configs['grade_release'])->toBe(['published' => true, 'term' => '1st']);
    } finally {
        ObservabilityRuntimeOverrides::setCustomSnapshotPath(null);
        @unlink($blockingDir.'.lock');
        @rmdir($blockingDir);
    }
});

it('fails reset when snapshot deletion fails even if database overrides are already absent', function (): void {
    app(GeneralSettingsService::class)->replaceGlobalSettings(null);
    app(ObservabilityToolsSettingsService::class)->resetCache();

    $settings = GeneralSetting::factory()->create([
        'more_configs' => [
            'grade_release' => ['published' => true],
        ],
    ]);
    $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
    grantObservabilityToolsPermissions($user, ['observability']);
    withoutMiddleware();

    // Non-empty directory cannot be unlinked, simulating a stubborn/unremovable snapshot.
    $stubbornPath = storage_path('framework/testing/stubborn-snapshot-'.bin2hex(random_bytes(4)));
    mkdir($stubbornPath, 0755, true);
    file_put_contents($stubbornPath.'/keep', 'lock');

    try {
        ObservabilityRuntimeOverrides::setCustomSnapshotPath($stubbornPath);

        actingAs($user)
            ->delete(portalUrlForAdministrators('/administrators/system-management/observability/tools'))
            ->assertRedirect()
            ->assertSessionHasErrors('observability_tools')
            ->assertSessionMissing('success');

        $settings->refresh();
        expect($settings->more_configs['grade_release'])->toBe(['published' => true]);
    } finally {
        ObservabilityRuntimeOverrides::setCustomSnapshotPath(null);
        @unlink($stubbornPath.'.lock');
        @unlink($stubbornPath.'/keep');
        @rmdir($stubbornPath);
    }
});

it('rechecks required tokens under the row lock and does not resurrect a snapshot after reset', function (): void {
    app(GeneralSettingsService::class)->replaceGlobalSettings(null);
    app(ObservabilityToolsSettingsService::class)->resetCache();
    config([
        'nightwatch.token' => null,
        'laraowl.token' => null,
        'simplestats-client.api_token' => null,
    ]);

    GeneralSetting::factory()->create();
    $service = app(ObservabilityToolsSettingsService::class);

    // Simulates a concurrent clear removing the token before save() acquires the row lock.
    expect(fn () => $service->save(validObservabilityToolsPayload([
        'tools' => [
            'nightwatch' => ['enabled' => true, 'token' => '', 'clear_token' => false],
        ],
    ])))->toThrow(Illuminate\Validation\ValidationException::class);

    // Save valid overrides, cache them inside the service, then reset the DB directly to simulate a concurrent reset.
    $service->save(validObservabilityToolsPayload());
    $service->get(); // populates in-memory cachedSaved

    $settings = GeneralSetting::query()->firstOrFail();
    $moreConfigs = $settings->more_configs ?? [];
    unset($moreConfigs['observability_tools']);
    $settings->update(['more_configs' => $moreConfigs]);
    ObservabilityRuntimeOverrides::clearSnapshot();

    // applyToConfig() with stale in-memory cache must re-read authoritative DB and NOT recreate the deleted snapshot.
    $service->applyToConfig();
    expect(ObservabilityRuntimeOverrides::hasSnapshot())->toBeFalse();
});

it('isolates testing observability snapshots per parallel worker token', function (): void {
    $originalStoragePath = app()->storagePath();
    $isolatedStorage = storage_path('framework/testing/worker-isolation-'.bin2hex(random_bytes(6)));
    mkdir($isolatedStorage.'/framework/testing', 0755, true);

    $hadServer = array_key_exists('TEST_TOKEN', $_SERVER);
    $previousServer = $_SERVER['TEST_TOKEN'] ?? null;
    $hadEnv = array_key_exists('TEST_TOKEN', $_ENV);
    $previousEnv = $_ENV['TEST_TOKEN'] ?? null;
    $previousGetenv = getenv('TEST_TOKEN');

    $setToken = static function (?string $token): void {
        if ($token === null) {
            unset($_SERVER['TEST_TOKEN'], $_ENV['TEST_TOKEN']);
            putenv('TEST_TOKEN');
        } else {
            $_SERVER['TEST_TOKEN'] = $token;
            $_ENV['TEST_TOKEN'] = $token;
            putenv("TEST_TOKEN={$token}");
        }
    };

    $worker1Path = null;
    $worker2Path = null;

    try {
        app()->useStoragePath($isolatedStorage);

        $setToken(null);
        $serialPath = ObservabilityRuntimeOverrides::snapshotPath();

        $setToken('1');
        $worker1Path = ObservabilityRuntimeOverrides::snapshotPath();
        ObservabilityRuntimeOverrides::writeSnapshot(['laralyze' => ['enabled' => true]]);

        $setToken('2');
        $worker2Path = ObservabilityRuntimeOverrides::snapshotPath();
        ObservabilityRuntimeOverrides::writeSnapshot(['laralyze' => ['enabled' => false]]);

        expect($serialPath)->not->toBe($worker1Path)
            ->and($worker1Path)->not->toBe($worker2Path)
            ->and(is_file($worker1Path))->toBeTrue()
            ->and(is_file($worker2Path))->toBeTrue();

        // Clearing worker 2 must never delete worker 1's snapshot.
        expect(ObservabilityRuntimeOverrides::clearSnapshot())->toBeTrue()
            ->and(is_file($worker2Path))->toBeFalse()
            ->and(is_file($worker1Path))->toBeTrue();

        $setToken('1');
        expect(ObservabilityRuntimeOverrides::clearSnapshot())->toBeTrue()
            ->and(is_file($worker1Path))->toBeFalse();
    } finally {
        app()->useStoragePath($originalStoragePath);

        if ($hadServer) {
            $_SERVER['TEST_TOKEN'] = $previousServer;
        } else {
            unset($_SERVER['TEST_TOKEN']);
        }
        if ($hadEnv) {
            $_ENV['TEST_TOKEN'] = $previousEnv;
        } else {
            unset($_ENV['TEST_TOKEN']);
        }
        if ($previousGetenv === false) {
            putenv('TEST_TOKEN');
        } else {
            putenv("TEST_TOKEN={$previousGetenv}");
        }

        foreach ([$worker1Path, $worker2Path] as $path) {
            if (is_string($path)) {
                @unlink($path);
                @unlink($path.'.lock');
            }
        }
        @rmdir($isolatedStorage.'/framework/testing');
        @rmdir($isolatedStorage.'/framework');
        @rmdir($isolatedStorage);
    }
});
