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
use Illuminate\Support\Facades\Cache;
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
