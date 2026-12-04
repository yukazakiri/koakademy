<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ObservabilitySnapshotException;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Support\ObservabilityRuntimeOverrides;
use Astro\Trail\Capture\Sampler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class ObservabilityToolsSettingsService
{
    /** @var list<string> */
    public const array TOOL_KEYS = [
        'laralyze',
        'pulse',
        'trail',
        'horizon',
        'telescope',
        'nightwatch',
        'laraowl',
        'simplestats',
    ];

    /** @var list<string> */
    public const array PROBEABLE_TOOLS = [
        'nightwatch',
        'laraowl',
        'simplestats',
    ];

    private const string CONFIG_KEY = 'observability_tools';

    /** @var array<string, mixed>|null */
    private ?array $cachedSaved = null;

    public function __construct(
        private readonly ObservabilityEndpointGuard $endpointGuard,
    ) {}

    public function resetCache(): void
    {
        $this->cachedSaved = null;
    }

    public function hasSavedOverrides(): bool
    {
        return $this->savedConfig() !== [] || ObservabilityRuntimeOverrides::hasSnapshot();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function get(): array
    {
        return $this->resolveAllFromSaved($this->savedConfig());
    }

    /**
     * Admin-facing payload. Stored secrets and alert webhooks are masked and never returned in plaintext.
     *
     * @return array{
     *     tools: array<string, array<string, mixed>>,
     *     meta: array<string, array<string, mixed>>,
     *     diagnostics: array<string, mixed>,
     *     has_saved_overrides: bool
     * }
     */
    public function forAdministration(?User $user = null): array
    {
        $resolved = $this->get();
        $adminTools = $resolved;

        foreach (['nightwatch' => 'token', 'laraowl' => 'token', 'simplestats' => 'api_token'] as $toolKey => $secretField) {
            $rawSecret = (string) ($resolved[$toolKey][$secretField] ?? '');
            unset($adminTools[$toolKey][$secretField]);
            $adminTools[$toolKey]['has_token'] = $rawSecret !== '';
            $adminTools[$toolKey]['token_masked'] = $this->maskSecret($rawSecret);
            $adminTools[$toolKey][$secretField] = '';
            $adminTools[$toolKey]['clear_token'] = false;
        }

        // Mask Laralyze Slack & Discord alert webhooks (they contain embedded secrets).
        $laralyzeAlerts = is_array($resolved['laralyze']['alerts'] ?? null) ? $resolved['laralyze']['alerts'] : [];
        $rawSlack = (string) ($laralyzeAlerts['slack'] ?? '');
        $rawDiscord = (string) ($laralyzeAlerts['discord'] ?? '');
        $adminTools['laralyze']['alerts'] = [
            'mail' => (string) ($laralyzeAlerts['mail'] ?? ''),
            'has_slack_webhook' => $rawSlack !== '',
            'slack_webhook_masked' => $this->maskWebhook($rawSlack),
            'slack_webhook' => '',
            'clear_slack_webhook' => false,
            'has_discord_webhook' => $rawDiscord !== '',
            'discord_webhook_masked' => $this->maskWebhook($rawDiscord),
            'discord_webhook' => '',
            'clear_discord_webhook' => false,
            'every' => (int) ($laralyzeAlerts['every'] ?? 60),
            'rules_exceptions' => (bool) ($laralyzeAlerts['rules_exceptions'] ?? true),
            'rules_error_rate' => (int) ($laralyzeAlerts['rules_error_rate'] ?? 5),
            'rules_failed_jobs' => (int) ($laralyzeAlerts['rules_failed_jobs'] ?? 10),
        ];

        return [
            'tools' => $adminTools,
            'meta' => $this->meta($user),
            'diagnostics' => $this->diagnostics($resolved),
            'has_saved_overrides' => $this->hasSavedOverrides(),
        ];
    }

    /**
     * @return array<string, array{
     *     key: string,
     *     label: string,
     *     category: string,
     *     description: string,
     *     package: string,
     *     installed: bool,
     *     configurable: bool,
     *     requires_token: bool,
     *     dashboard_url: string|null,
     *     in_app_url: string|null,
     *     can_access_dashboard: bool,
     *     restart_note: string|null
     * }>
     */
    public function meta(?User $user = null): array
    {
        $laralyzeInstalled = class_exists(\MohammedMojaly\Laralyze\LaralyzeServiceProvider::class);
        $pulseInstalled = class_exists(\Laravel\Pulse\PulseServiceProvider::class);
        $trailInstalled = class_exists(\Astro\Trail\Trail::class);
        $horizonInstalled = class_exists(\Laravel\Horizon\HorizonApplicationServiceProvider::class);
        $telescopeInstalled = class_exists(\Laravel\Telescope\TelescopeApplicationServiceProvider::class);
        $nightwatchInstalled = class_exists(\Laravel\Nightwatch\NightwatchServiceProvider::class);
        $laraowlInstalled = class_exists(\Laraowl\Client\LaraowlClientServiceProvider::class);
        $simplestatsInstalled = class_exists(\SimpleStatsIo\LaravelClient\SimplestatsClientServiceProvider::class);

        $gate = $user !== null ? Gate::forUser($user) : Gate::getFacadeRoot();

        $laralyzePath = mb_trim((string) config('laralyze.path', 'laralyze'), '/');
        $pulsePath = mb_trim((string) config('pulse.path', 'pulse'), '/');
        $trailPath = mb_trim((string) config('trail.path', 'trail'), '/');
        $horizonPath = mb_trim((string) config('horizon.path', 'horizon'), '/');
        $telescopePath = mb_trim((string) config('telescope.path', 'telescope'), '/');

        return [
            'laralyze' => [
                'key' => 'laralyze',
                'label' => 'Laralyze',
                'category' => 'self_hosted',
                'description' => 'Self-hosted APM for requests, slow queries, jobs, cache, AI token usage, and request traces.',
                'package' => 'mohammed-mojaly/laralyze',
                'installed' => $laralyzeInstalled,
                'configurable' => true,
                'requires_token' => false,
                'dashboard_url' => $laralyzeInstalled ? url($laralyzePath !== '' ? $laralyzePath : 'laralyze') : null,
                'in_app_url' => null,
                'can_access_dashboard' => $laralyzeInstalled && $gate->allows('viewLaralyze'),
                'restart_note' => 'Applied before service providers boot on the next request; restart queue workers for background recorder changes.',
            ],
            'pulse' => [
                'key' => 'pulse',
                'label' => 'Laravel Pulse',
                'category' => 'self_hosted',
                'description' => 'Real-time application performance metrics, slow requests/queries, queue health, and server usage.',
                'package' => 'laravel/pulse',
                'installed' => $pulseInstalled,
                'configurable' => true,
                'requires_token' => false,
                'dashboard_url' => $pulseInstalled ? url($pulsePath !== '' ? $pulsePath : 'pulse') : null,
                'in_app_url' => '/administrators/system-management/pulse',
                'can_access_dashboard' => $pulseInstalled && $gate->allows('viewPulse'),
                'restart_note' => 'Applied before boot on the next request; restart long-running Pulse/queue workers to apply new sample rates.',
            ],
            'trail' => [
                'key' => 'trail',
                'label' => 'Trail (AI Agent Tracing)',
                'category' => 'self_hosted',
                'description' => 'Trace viewer, token pricing, and payload inspection for Laravel AI agent runs and tool calls.',
                'package' => 'astrophp/trail',
                'installed' => $trailInstalled,
                'configurable' => true,
                'requires_token' => false,
                'dashboard_url' => $trailInstalled ? url($trailPath !== '' ? $trailPath : 'trail') : null,
                'in_app_url' => null,
                'can_access_dashboard' => $trailInstalled && $gate->allows('viewTrail'),
                'restart_note' => 'Dashboard routes, sampling, and capture flags apply on subsequent requests; Pause/Resume acts immediately across processes.',
            ],
            'horizon' => [
                'key' => 'horizon',
                'label' => 'Laravel Horizon',
                'category' => 'self_hosted',
                'description' => 'Redis queue supervisor dashboard for job throughput, failed jobs, and worker metrics.',
                'package' => 'laravel/horizon',
                'installed' => $horizonInstalled,
                'configurable' => false,
                'requires_token' => false,
                'dashboard_url' => $horizonInstalled ? url($horizonPath !== '' ? $horizonPath : 'horizon') : null,
                'in_app_url' => null,
                'can_access_dashboard' => $horizonInstalled && $gate->allows('viewHorizon'),
                'restart_note' => 'Horizon supervisors are managed by your deployment process manager (Supervisor / Docker).',
            ],
            'telescope' => [
                'key' => 'telescope',
                'label' => 'Laravel Telescope',
                'category' => 'dev_only',
                'description' => 'Local developer request, query, job, and exception debugger (dev-only package).',
                'package' => 'laravel/telescope',
                'installed' => $telescopeInstalled,
                'configurable' => $telescopeInstalled,
                'requires_token' => false,
                'dashboard_url' => $telescopeInstalled ? url($telescopePath !== '' ? $telescopePath : 'telescope') : null,
                'in_app_url' => null,
                'can_access_dashboard' => $telescopeInstalled && $gate->allows('viewTelescope'),
                'restart_note' => $telescopeInstalled
                    ? 'Telescope is a development dependency and is excluded from production images.'
                    : 'Telescope is not installed in this environment (require-dev only).',
            ],
            'nightwatch' => [
                'key' => 'nightwatch',
                'label' => 'Laravel Nightwatch',
                'category' => 'external',
                'description' => 'Managed Laravel observability & telemetry ingest via the local Nightwatch agent.',
                'package' => 'laravel/nightwatch',
                'installed' => $nightwatchInstalled,
                'configurable' => true,
                'requires_token' => true,
                'dashboard_url' => 'https://nightwatch.laravel.com',
                'in_app_url' => null,
                'can_access_dashboard' => true,
                'restart_note' => 'Requires the Nightwatch agent process (nightwatch:agent) in production alongside a valid token.',
            ],
            'laraowl' => [
                'key' => 'laraowl',
                'label' => 'LaraOwl',
                'category' => 'external',
                'description' => 'External Laravel application monitoring client for requests, commands, exceptions, and tasks.',
                'package' => 'laraowl/client',
                'installed' => $laraowlInstalled,
                'configurable' => true,
                'requires_token' => true,
                'dashboard_url' => null,
                'in_app_url' => null,
                'can_access_dashboard' => false,
                'restart_note' => 'Opt-in external client. Leave disabled if you only use self-hosted tools.',
            ],
            'simplestats' => [
                'key' => 'simplestats',
                'label' => 'SimpleStats',
                'category' => 'external',
                'description' => 'Commercial server-side attribution & user-event analytics client (simplestats.io).',
                'package' => 'simplestats-io/laravel-client',
                'installed' => $simplestatsInstalled,
                'configurable' => true,
                'requires_token' => true,
                'dashboard_url' => 'https://simplestats.io',
                'in_app_url' => null,
                'can_access_dashboard' => true,
                'restart_note' => 'Opt-in third-party service. Keep disabled for strictly self-hosted deployments.',
            ],
        ];
    }

    /**
     * Collect live runtime diagnostics for self-hosted tables, Redis, cache state, and Trail pause status.
     *
     * @param  array<string, array<string, mixed>>|null  $resolved
     * @return array<string, mixed>
     */
    public function diagnostics(?array $resolved = null): array
    {
        $resolved ??= $this->get();
        $skipNetworkProbes = app()->runningUnitTests();

        $laralyzeStorage = (string) config('laralyze.storage.driver', 'database');
        $laralyzeTablesReady = false;
        $laralyzeRows = null;
        $laralyzeBacklog = null;

        if ($laralyzeStorage === 'database') {
            try {
                $conn = DB::connection(config('laralyze.storage.connection'));
                $schema = $conn->getSchemaBuilder();
                $required = ['laralyze_aggregates', 'laralyze_values', 'laralyze_executions'];
                $laralyzeTablesReady = $this->allTablesExist($schema, $required);

                if ($laralyzeTablesReady) {
                    $count = 0;
                    foreach ($required as $table) {
                        $count += $conn->table($table)->count();
                    }
                    if ($schema->hasTable('laralyze_logs')) {
                        $count += $conn->table('laralyze_logs')->count();
                    }
                    if ($schema->hasTable('laralyze_ingest')) {
                        $laralyzeBacklog = $conn->table('laralyze_ingest')->count();
                        $count += $laralyzeBacklog;
                    }
                    $laralyzeRows = $count;
                }
            } catch (Throwable) {
                $laralyzeTablesReady = false;
            }
        }

        $pulseStorage = (string) config('pulse.storage.driver', 'database');
        $pulseIngest = (string) config('pulse.ingest.driver', 'storage');
        $pulseTablesReady = false;
        $pulseRows = null;

        if ($pulseStorage === 'database') {
            try {
                $conn = DB::connection(config('pulse.storage.database.connection'));
                $schema = $conn->getSchemaBuilder();
                $pulseTables = ['pulse_entries', 'pulse_values', 'pulse_aggregates'];
                $pulseTablesReady = $this->allTablesExist($schema, $pulseTables);

                if ($pulseTablesReady) {
                    $pulseRows = array_sum(array_map(
                        static fn (string $table): int => $conn->table($table)->count(),
                        $pulseTables,
                    ));
                }
            } catch (Throwable) {
                $pulseTablesReady = false;
            }
        }

        $trailTablesReady = false;
        $trailRows = null;
        $trailPaused = false;
        $trailLocalWarning = null;

        try {
            $trailConnName = config('trail.storage.connection');
            $conn = DB::connection(is_string($trailConnName) ? $trailConnName : null);
            $schema = $conn->getSchemaBuilder();
            $trailTablesReady = $this->allTablesExist($schema, ['trail_traces', 'trail_spans']);
            if ($trailTablesReady) {
                $trailRows = $conn->table('trail_traces')->count();
            }
        } catch (Throwable) {
            $trailTablesReady = false;
        }

        if (class_exists(Sampler::class)) {
            try {
                $trailPaused = (bool) Cache::get(Sampler::PAUSE_KEY, false);
                $trailLocalWarning = app(Sampler::class)->localFlagWarning();
            } catch (Throwable) {
                $trailPaused = false;
            }
        }

        $horizonInstalled = class_exists(\Laravel\Horizon\HorizonApplicationServiceProvider::class);
        $redisReachable = null;
        if (! $skipNetworkProbes && ($horizonInstalled || $pulseIngest === 'redis')) {
            $redisReachable = $this->probeRedisSocket();
        }

        $nightwatchUri = (string) ($resolved['nightwatch']['ingest_uri'] ?? '127.0.0.1:2407');
        $nightwatchAgentReachable = null;
        if (! $skipNetworkProbes) {
            $parsed = $this->endpointGuard->parseHostPort($nightwatchUri);
            if ($parsed !== null && $this->endpointGuard->validateHostPort($nightwatchUri) === null
                && ($this->isLoopbackAddress($parsed['host']) || (bool) ($resolved['nightwatch']['enabled'] ?? false))) {
                $nightwatchAgentReachable = $this->probeTcpSocket($parsed['host'], $parsed['port'], 0.25);
            }
        }

        return [
            'runtime' => [
                'app_env' => (string) app()->environment(),
                'routes_cached' => app()->routesAreCached(),
                'config_cached' => app()->configurationIsCached(),
                'snapshot_active' => ObservabilityRuntimeOverrides::hasSnapshot(),
            ],
            'laralyze' => [
                'storage_driver' => $laralyzeStorage,
                'tables_ready' => $laralyzeTablesReady,
                'row_count' => $laralyzeRows,
                'ingest_backlog' => $laralyzeBacklog,
            ],
            'pulse' => [
                'storage_driver' => $pulseStorage,
                'ingest_driver' => $pulseIngest,
                'tables_ready' => $pulseTablesReady,
                'row_count' => $pulseRows,
                'redis_reachable' => $pulseIngest === 'redis' ? $redisReachable : null,
            ],
            'trail' => [
                'tables_ready' => $trailTablesReady,
                'row_count' => $trailRows,
                'paused' => $trailPaused,
                'local_cache_warning' => $trailLocalWarning,
            ],
            'horizon' => [
                'installed' => $horizonInstalled,
                'redis_reachable' => $horizonInstalled ? $redisReachable : null,
            ],
            'nightwatch' => [
                'ingest_uri' => $nightwatchUri,
                'agent_reachable' => $nightwatchAgentReachable,
            ],
        ];
    }

    public function hasStoredOrEnvToken(string $toolKey): bool
    {
        return $this->existingTokenForTool($toolKey) !== '';
    }

    /**
     * Evaluate whether an external tool will have a usable token after persistence,
     * using the exact same precedence as `resolveUpdatedSecret()`.
     */
    public function hasEffectiveTokenForUpdate(string $toolKey, mixed $incoming, bool $clear): bool
    {
        return $this->resolveUpdatedSecret($incoming, $clear, $this->existingTokenForTool($toolKey)) !== '';
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{tools: array<string, array<string, mixed>>, meta: array<string, array<string, mixed>>, diagnostics: array<string, mixed>, has_saved_overrides: bool}
     */
    public function save(array $attributes, ?User $actor = null): array
    {
        $toolsInput = is_array($attributes['tools'] ?? null) ? $attributes['tools'] : [];

        $dashboardToggled = false;
        $sanitized = [];

        ObservabilityRuntimeOverrides::withCoordinationLock(function () use (
            $toolsInput,
            &$dashboardToggled,
            &$sanitized,
        ): void {
            $previousSaved = [];
            $stagedTmp = null;

            try {
                DB::transaction(function () use (
                    $toolsInput,
                    &$dashboardToggled,
                    &$sanitized,
                    &$previousSaved,
                    &$stagedTmp,
                ): void {
                    $settings = GeneralSetting::query()->lockForUpdate()->first();
                    if (! $settings instanceof GeneralSetting) {
                        $created = GeneralSetting::firstOrCreateGlobal([
                            'site_name' => (string) config('app.name', 'KoAkademy'),
                        ]);
                        $settings = GeneralSetting::query()->whereKey($created->getKey())->lockForUpdate()->firstOrFail();
                    }

                    $moreConfigs = is_array($settings->more_configs) ? $settings->more_configs : [];
                    $previousSaved = is_array($moreConfigs[self::CONFIG_KEY] ?? null) ? $moreConfigs[self::CONFIG_KEY] : [];
                    $existingResolved = $this->resolveAllFromSaved($previousSaved);

                    $dbRevision = is_int($previousSaved['_revision'] ?? null) ? $previousSaved['_revision'] : 0;
                    $snapshotRevision = ObservabilityRuntimeOverrides::snapshotRevision();

                    $sanitized = [
                        'laralyze' => $this->sanitizeLaralyze(
                            $this->row($toolsInput, 'laralyze'),
                            $existingResolved['laralyze'],
                        ),
                        'pulse' => $this->sanitizePulse($this->row($toolsInput, 'pulse')),
                        'trail' => $this->sanitizeTrail($this->row($toolsInput, 'trail')),
                        'telescope' => $this->sanitizeTelescope($this->row($toolsInput, 'telescope')),
                        'nightwatch' => $this->sanitizeNightwatch(
                            $this->row($toolsInput, 'nightwatch'),
                            $existingResolved['nightwatch'],
                        ),
                        'laraowl' => $this->sanitizeLaraowl(
                            $this->row($toolsInput, 'laraowl'),
                            $existingResolved['laraowl'],
                        ),
                        'simplestats' => $this->sanitizeSimpleStats(
                            $this->row($toolsInput, 'simplestats'),
                            $existingResolved['simplestats'],
                        ),
                        '_revision' => max($dbRevision, $snapshotRevision) + 1,
                    ];

                    // Re-validate required tokens against the locked row so a concurrent
                    // clear/disable cannot leave an enabled external tool without a token.
                    $this->assertRequiredTokensPresent($sanitized);

                    $dashboardToggled = $this->dashboardActivationChanged($existingResolved, $sanitized);

                    // Stage into a private temp file before commit so storage failures roll back
                    // cleanly without ever exposing uncommitted settings to concurrent boots.
                    $stagedTmp = ObservabilityRuntimeOverrides::stageSnapshot($sanitized);
                    if ($stagedTmp === null) {
                        throw new ObservabilitySnapshotException(
                            'Failed to stage observability runtime snapshot. Changes were not saved; verify storage permissions and try again.'
                        );
                    }

                    $moreConfigs[self::CONFIG_KEY] = $sanitized;
                    $settings->update(['more_configs' => $moreConfigs]);
                });
            } catch (Throwable $e) {
                if ($stagedTmp !== null) {
                    @unlink($stagedTmp);
                }

                GeneralSetting::clearCache();
                $this->resetCache();

                throw $e;
            }

            // Publish only after the DB transaction has committed.
            if (! ObservabilityRuntimeOverrides::publishStagedSnapshot($stagedTmp)) {
                $recoveryException = $this->compensateDatabaseOverride($previousSaved);

                GeneralSetting::clearCache();
                $this->resetCache();

                if ($recoveryException !== null) {
                    report($recoveryException);

                    throw new ObservabilitySnapshotException(
                        'Observability settings were saved to the database, but publishing the runtime snapshot failed and database rollback also failed; verify storage permissions and retry saving.',
                        0,
                        $recoveryException,
                    );
                }

                throw new ObservabilitySnapshotException(
                    'Failed to publish observability runtime snapshot. Changes were not saved; verify storage permissions and try again.'
                );
            }
        });

        GeneralSetting::clearCache();
        $this->resetCache();

        $this->applyToConfig();

        if ($dashboardToggled) {
            $this->clearRouteCacheIfNeeded();
        }

        if ($actor !== null && function_exists('activity')) {
            activity('system-settings')
                ->causedBy($actor)
                ->withProperties([
                    'enabled_tools' => array_values(array_filter(
                        array_keys($sanitized),
                        static fn (string $key): bool => is_array($sanitized[$key] ?? null) && (bool) ($sanitized[$key]['enabled'] ?? false),
                    )),
                ])
                ->log('Updated observability tools settings');
        }

        return $this->forAdministration($actor);
    }

    /**
     * Remove all saved database overrides and the runtime snapshot file so
     * deployment `.env` / config file defaults take effect cleanly again.
     */
    public function resetToDefaults(?User $actor = null): void
    {
        ObservabilityRuntimeOverrides::withCoordinationLock(function (): void {
            $previousSaved = [];

            DB::transaction(function () use (&$previousSaved): void {
                $settings = GeneralSetting::query()->lockForUpdate()->first();

                if ($settings instanceof GeneralSetting) {
                    $moreConfigs = is_array($settings->more_configs) ? $settings->more_configs : [];
                    if (array_key_exists(self::CONFIG_KEY, $moreConfigs)) {
                        $previousSaved = is_array($moreConfigs[self::CONFIG_KEY]) ? $moreConfigs[self::CONFIG_KEY] : [];
                        unset($moreConfigs[self::CONFIG_KEY]);
                        $settings->update(['more_configs' => $moreConfigs]);
                    }
                }
            });

            // Always attempt snapshot deletion after commit (even if DB overrides were already
            // absent) so a failed deletion remains retryable and never reports false success.
            if (! ObservabilityRuntimeOverrides::clearSnapshotUnlocked()) {
                $recoveryException = $previousSaved !== []
                    ? $this->compensateDatabaseOverride($previousSaved)
                    : null;

                GeneralSetting::clearCache();
                $this->resetCache();

                if ($recoveryException !== null) {
                    report($recoveryException);

                    throw new ObservabilitySnapshotException(
                        'Failed to remove the observability runtime snapshot file and could not restore prior database overrides; verify storage permissions and retry reset.',
                        0,
                        $recoveryException,
                    );
                }

                throw new ObservabilitySnapshotException(
                    'Failed to remove the observability runtime snapshot file. Verify storage permissions and retry reset.'
                );
            }
        });

        GeneralSetting::clearCache();
        $this->resetCache();
        $this->clearRouteCacheIfNeeded();

        if ($actor !== null && function_exists('activity')) {
            activity('system-settings')
                ->causedBy($actor)
                ->log('Reset observability tools settings to deployment defaults');
        }
    }

    /**
     * Pause or resume Trail recording via its cross-process cache flag.
     *
     * @return array{paused: bool, warning: string|null, message: string}
     */
    public function toggleTrailRecording(string $action, ?User $actor = null): array
    {
        if (! class_exists(Sampler::class)) {
            throw new RuntimeException('Trail package is not installed.');
        }

        /** @var Sampler $sampler */
        $sampler = app(Sampler::class);

        if ($action === 'pause') {
            $sampler->pause();
            $paused = true;
            $message = 'Trail AI recording paused across processes. Runs already in progress will finish.';
        } else {
            $sampler->resume();
            $paused = false;
            $message = 'Trail AI recording resumed.';
        }

        if ($actor !== null && function_exists('activity')) {
            activity('system-settings')
                ->causedBy($actor)
                ->withProperties(['action' => $action])
                ->log($paused ? 'Paused Trail AI trace recording' : 'Resumed Trail AI trace recording');
        }

        return [
            'paused' => $paused,
            'warning' => $sampler->localFlagWarning(),
            'message' => $message,
        ];
    }

    /**
     * Test connectivity to an external observability tool using candidate (possibly unsaved) settings.
     *
     * @param  array<string, mixed>  $candidate
     * @return array{ok: bool, message: string, detail?: string}
     */
    public function testConnection(string $tool, array $candidate): array
    {
        if (! in_array($tool, self::PROBEABLE_TOOLS, true)) {
            throw new RuntimeException("Unsupported observability probe target [{$tool}].");
        }

        $existing = $this->get();

        return match ($tool) {
            'nightwatch' => $this->probeNightwatch($candidate, $existing['nightwatch']),
            'laraowl' => $this->probeLaraowl($candidate, $existing['laraowl']),
            'simplestats' => $this->probeSimpleStats($candidate, $existing['simplestats']),
        };
    }

    /**
     * Overlay admin-saved observability tool settings onto Laravel's runtime config.
     * No-ops when no overrides have been saved so env/config defaults remain untouched.
     */
    public function applyToConfig(): void
    {
        if (ObservabilityRuntimeOverrides::isGeneratingConfigCache()) {
            return;
        }

        try {
            $saved = $this->savedConfig();

            if ($saved === []) {
                return;
            }

            $savedRevision = is_int($saved['_revision'] ?? null) ? $saved['_revision'] : 0;
            if (! ObservabilityRuntimeOverrides::hasSnapshot()
                || ($savedRevision > 0 && ObservabilityRuntimeOverrides::snapshotRevision() < $savedRevision)) {
                $saved = ObservabilityRuntimeOverrides::withCoordinationLock(function (): array {
                    $freshMoreConfigs = GeneralSetting::query()->first()?->more_configs;
                    $authoritative = is_array($freshMoreConfigs) ? ($freshMoreConfigs[self::CONFIG_KEY] ?? []) : [];

                    if (! is_array($authoritative) || $authoritative === []) {
                        return [];
                    }

                    // Background rebuild ignores stale skips; never resurrects overrides removed by reset.
                    ObservabilityRuntimeOverrides::writeSnapshotWithStatus($authoritative, alreadyLocked: true);

                    return $authoritative;
                });

                if ($saved === []) {
                    return;
                }
            }

            ObservabilityRuntimeOverrides::applyArrayToRepository(
                app('config'),
                $saved,
                fn (mixed $value): string => $this->decryptSecret($value),
            );

            $this->syncLiveInstances($saved);
        } catch (Throwable) {
            // Best-effort only; observability overrides must never break application boot.
        }
    }

    /**
     * @param  array<string, mixed>  $saved
     * @return array<string, array<string, mixed>>
     */
    private function resolveAllFromSaved(array $saved): array
    {
        return [
            'laralyze' => $this->resolveLaralyze($this->row($saved, 'laralyze')),
            'pulse' => $this->resolvePulse($this->row($saved, 'pulse')),
            'trail' => $this->resolveTrail($this->row($saved, 'trail')),
            'horizon' => $this->resolveHorizon(),
            'telescope' => $this->resolveTelescope($this->row($saved, 'telescope')),
            'nightwatch' => $this->resolveNightwatch($this->row($saved, 'nightwatch')),
            'laraowl' => $this->resolveLaraowl($this->row($saved, 'laraowl')),
            'simplestats' => $this->resolveSimpleStats($this->row($saved, 'simplestats')),
        ];
    }

    /**
     * @param  array<string, mixed>  $saved
     */
    private function syncLiveInstances(array $saved): void
    {
        if (is_array($saved['laralyze'] ?? null)
            && class_exists(\MohammedMojaly\Laralyze\Laralyze::class)
            && app()->bound(\MohammedMojaly\Laralyze\Laralyze::class)) {
            $instance = app(\MohammedMojaly\Laralyze\Laralyze::class);
            if ((bool) config('laralyze.enabled', false)) {
                $instance->startRecording();
            } else {
                $instance->stopRecording();
            }
        }

        if (is_array($saved['pulse'] ?? null)
            && class_exists(\Laravel\Pulse\Pulse::class)
            && app()->bound(\Laravel\Pulse\Pulse::class)) {
            $instance = app(\Laravel\Pulse\Pulse::class);
            if ((bool) config('pulse.enabled', false)) {
                $instance->startRecording();
            } else {
                $instance->stopRecording();
            }
        }

        if (is_array($saved['telescope'] ?? null) && class_exists(\Laravel\Telescope\Telescope::class)) {
            if ((bool) config('telescope.enabled', false)) {
                \Laravel\Telescope\Telescope::startRecording();
            } else {
                \Laravel\Telescope\Telescope::stopRecording();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $existing
     * @return array{ok: bool, message: string}
     */
    private function probeNightwatch(array $candidate, array $existing): array
    {
        $uri = $this->normalizeString($candidate['ingest_uri'] ?? $existing['ingest_uri'] ?? '127.0.0.1:2407') ?: '127.0.0.1:2407';
        $uriError = $this->endpointGuard->validateHostPort($uri);
        if ($uriError !== null) {
            throw new RuntimeException($uriError);
        }

        $token = $this->resolveUpdatedSecret(
            $candidate['token'] ?? '',
            (bool) ($candidate['clear_token'] ?? false),
            (string) ($existing['token'] ?? ''),
        );

        if ($token === '') {
            throw new RuntimeException('Provide a Nightwatch token before testing the agent connection.');
        }

        $parsed = $this->endpointGuard->parseHostPort($uri);
        if ($parsed === null) {
            throw new RuntimeException('Invalid Nightwatch ingest URI.');
        }

        $hostForTcp = str_contains($parsed['host'], ':') ? "[{$parsed['host']}]" : $parsed['host'];
        $address = "tcp://{$hostForTcp}:{$parsed['port']}";
        $errno = 0;
        $errstr = '';

        $stream = @stream_socket_client($address, $errno, $errstr, 2.0);
        if ($stream === false) {
            throw new RuntimeException(
                "Could not connect to Nightwatch agent at {$uri}"
                .($errstr !== '' ? " ({$errstr})" : '')
                .'. Make sure `php artisan nightwatch:agent` is running.',
            );
        }

        try {
            stream_set_timeout($stream, 2);

            if (class_exists(\Laravel\Nightwatch\Payload::class)) {
                $tokenHash = mb_substr(hash('xxh128', $token), 0, 7);
                $payload = \Laravel\Nightwatch\Payload::text('PING', $tokenHash)->pull();
                @fwrite($stream, $payload);
                $response = (string) @fread($stream, 16);

                if ($response === '2:OK') {
                    return [
                        'ok' => true,
                        'message' => "Connected to Nightwatch agent at {$uri} and received OK acknowledgment.",
                    ];
                }

                throw new RuntimeException(
                    "Nightwatch agent at {$uri} responded unexpectedly"
                    .($response !== '' ? ' ['.mb_substr($response, 0, 32).']' : ' (empty response)')
                    .'. Verify the agent token matches.',
                );
            }

            return [
                'ok' => true,
                'message' => "TCP socket reachable at {$uri}.",
            ];
        } finally {
            @fclose($stream);
        }
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $existing
     * @return array{ok: bool, message: string}
     */
    private function probeLaraowl(array $candidate, array $existing): array
    {
        $serverUrl = $this->normalizeString($candidate['server_url'] ?? $existing['server_url'] ?? '');
        $urlError = $this->endpointGuard->validateExternalUrl(
            $serverUrl,
            requireHttps: app()->isProduction(),
            resolveDns: ! app()->runningUnitTests(),
        );

        if ($urlError !== null) {
            throw new RuntimeException($urlError);
        }

        $token = $this->resolveUpdatedSecret(
            $candidate['token'] ?? '',
            (bool) ($candidate['clear_token'] ?? false),
            (string) ($existing['token'] ?? ''),
        );

        if ($token === '') {
            throw new RuntimeException('Provide a LaraOwl application token before testing the connection.');
        }

        try {
            $response = Http::timeout(5)
                ->withoutRedirecting()
                ->acceptJson()
                ->withToken($token)
                ->post(mb_rtrim($serverUrl, '/').'/api/records', [
                    'app_url' => config('app.url'),
                    'records' => [],
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException("Could not reach LaraOwl server at {$serverUrl}.");
        }

        return match (true) {
            $response->redirect() => throw new RuntimeException(
                "LaraOwl server returned a redirect (HTTP {$response->status()}), which is blocked for security. Configure the direct endpoint URL."
            ),
            $response->successful() => [
                'ok' => true,
                'message' => "Connected to LaraOwl server (HTTP {$response->status()}).",
            ],
            $response->status() === 422 => [
                'ok' => true,
                'message' => 'LaraOwl server reachable and token accepted (empty probe payload rejected as expected).',
            ],
            in_array($response->status(), [401, 403], true) => throw new RuntimeException(
                "LaraOwl rejected the application token (HTTP {$response->status()})."
            ),
            $response->status() === 404 => throw new RuntimeException(
                'LaraOwl ingest endpoint (/api/records) was not found at this server URL.'
            ),
            default => throw new RuntimeException(
                "LaraOwl server returned an unexpected response (HTTP {$response->status()})."
            ),
        };
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $existing
     * @return array{ok: bool, message: string}
     */
    private function probeSimpleStats(array $candidate, array $existing): array
    {
        $apiUrl = $this->normalizeString($candidate['api_url'] ?? $existing['api_url'] ?? '');
        $urlError = $this->endpointGuard->validateExternalUrl(
            $apiUrl,
            requireHttps: app()->isProduction(),
            resolveDns: ! app()->runningUnitTests(),
        );

        if ($urlError !== null) {
            throw new RuntimeException($urlError);
        }

        $token = $this->resolveUpdatedSecret(
            $candidate['api_token'] ?? '',
            (bool) ($candidate['clear_token'] ?? false),
            (string) ($existing['api_token'] ?? ''),
        );

        if ($token === '') {
            throw new RuntimeException('Provide a SimpleStats API token before testing the connection.');
        }

        // Mirrors SimpleStatsIo\LaravelClient\Commands\StatusCommand::api():
        // an empty batch returns 422 after authentication without booking events.
        try {
            $response = Http::baseUrl(mb_rtrim($apiUrl, '/').'/')
                ->withoutRedirecting()
                ->timeout(5)
                ->acceptJson()
                ->withToken($token)
                ->post('stats-views', [
                    'batch_id' => (string) Str::uuid(),
                    'views' => [],
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException("Could not reach SimpleStats API at {$apiUrl}.");
        }

        return match (true) {
            $response->redirect() => throw new RuntimeException(
                "SimpleStats API returned a redirect (HTTP {$response->status()}), which is blocked for security. Configure the direct API URL."
            ),
            $response->status() === 422 => [
                'ok' => true,
                'message' => 'SimpleStats API reachable and API token is valid.',
            ],
            $response->successful() && $response->json('pause') !== null => [
                'ok' => true,
                'message' => 'SimpleStats API reachable, but your account has reached its monthly event limit.',
            ],
            $response->successful() => [
                'ok' => true,
                'message' => "Connected to SimpleStats API (HTTP {$response->status()}).",
            ],
            $response->status() === 429 => [
                'ok' => true,
                'message' => 'SimpleStats API reachable, but requests are currently rate limited (HTTP 429).',
            ],
            in_array($response->status(), [401, 403], true) => throw new RuntimeException(
                "SimpleStats rejected the API token (HTTP {$response->status()})."
            ),
            $response->status() === 404 => throw new RuntimeException(
                'SimpleStats stats-views endpoint was not found at this API URL.'
            ),
            default => throw new RuntimeException(
                "SimpleStats API returned an unexpected response (HTTP {$response->status()})."
            ),
        };
    }

    /**
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    private function resolveLaralyze(array $saved): array
    {
        $recorders = config('laralyze.recorders', []);
        $recorders = is_array($recorders) ? $recorders : [];
        $reqRecorder = $recorders[\MohammedMojaly\Laralyze\Recorders\Requests::class] ?? [];
        $traceRecorder = $recorders[\MohammedMojaly\Laralyze\Recorders\Traces::class] ?? [];
        $aiRecorder = $recorders[\MohammedMojaly\Laralyze\Recorders\Ai::class] ?? [];

        $savedRecorders = is_array($saved['recorders'] ?? null) ? $saved['recorders'] : [];
        $resolvedRecorders = [];
        foreach (ObservabilityRuntimeOverrides::LARALYZE_RECORDER_MAP as $shortKey => $className) {
            $defaultEnabled = (bool) ($recorders[$className]['enabled'] ?? true);
            $resolvedRecorders[$shortKey] = $this->resolveBool($savedRecorders[$shortKey] ?? null, $defaultEnabled);
        }

        $savedAlerts = is_array($saved['alerts'] ?? null) ? $saved['alerts'] : [];
        $slack = array_key_exists('slack', $savedAlerts)
            ? $this->decryptSecret($savedAlerts['slack'])
            : $this->normalizeString(config('laralyze.alerts.slack', ''));
        $discord = array_key_exists('discord', $savedAlerts)
            ? $this->decryptSecret($savedAlerts['discord'])
            : $this->normalizeString(config('laralyze.alerts.discord', ''));

        return [
            'enabled' => $this->resolveBool($saved['enabled'] ?? null, (bool) config('laralyze.enabled', false)),
            'retention' => $this->resolveInt($saved['retention'] ?? null, (int) config('laralyze.retention', 30), 1, 365),
            'requests_sample_rate' => $this->resolveFloat($saved['requests_sample_rate'] ?? null, (float) ($reqRecorder['sample_rate'] ?? 1.0), 0.0, 1.0),
            'slow_request_threshold' => $this->resolveInt($saved['slow_request_threshold'] ?? null, (int) ($reqRecorder['threshold'] ?? 1000), 100, 60000),
            'traces_enabled' => $this->resolveBool($saved['traces_enabled'] ?? null, (bool) ($traceRecorder['enabled'] ?? true)),
            'traces_sample_rate' => $this->resolveFloat($saved['traces_sample_rate'] ?? null, (float) ($traceRecorder['sample_rate'] ?? 0.1), 0.0, 1.0),
            'ai_recorder_enabled' => $this->resolveBool($saved['ai_recorder_enabled'] ?? null, (bool) ($aiRecorder['enabled'] ?? true)),
            'assistant_enabled' => $this->resolveBool($saved['assistant_enabled'] ?? null, (bool) config('laralyze.assistant.enabled', false)),
            'recorders' => $resolvedRecorders,
            'alerts' => [
                'mail' => $this->normalizeString(
                    array_key_exists('mail', $savedAlerts) ? $savedAlerts['mail'] : config('laralyze.alerts.mail', '')
                ),
                'slack' => $slack,
                'discord' => $discord,
                'every' => $this->resolveInt($savedAlerts['every'] ?? null, (int) config('laralyze.alerts.every', 60), 1, 1440),
                'rules_exceptions' => $this->resolveBool($savedAlerts['rules_exceptions'] ?? null, (bool) config('laralyze.alerts.rules.exceptions', true)),
                'rules_error_rate' => $this->resolveInt($savedAlerts['rules_error_rate'] ?? null, (int) config('laralyze.alerts.rules.error_rate', 5), 1, 100),
                'rules_failed_jobs' => $this->resolveInt($savedAlerts['rules_failed_jobs'] ?? null, (int) config('laralyze.alerts.rules.failed_jobs', 10), 1, 10000),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    private function resolvePulse(array $saved): array
    {
        $recorders = config('pulse.recorders', []);
        $recorders = is_array($recorders) ? $recorders : [];

        return [
            'enabled' => $this->resolveBool($saved['enabled'] ?? null, (bool) config('pulse.enabled', false)),
            'user_requests_sample_rate' => $this->resolveFloat($saved['user_requests_sample_rate'] ?? null, (float) ($recorders[\Laravel\Pulse\Recorders\UserRequests::class]['sample_rate'] ?? 0.1), 0.0, 1.0),
            'slow_requests_sample_rate' => $this->resolveFloat($saved['slow_requests_sample_rate'] ?? null, (float) ($recorders[\Laravel\Pulse\Recorders\SlowRequests::class]['sample_rate'] ?? 0.1), 0.0, 1.0),
            'slow_queries_sample_rate' => $this->resolveFloat($saved['slow_queries_sample_rate'] ?? null, (float) ($recorders[\Laravel\Pulse\Recorders\SlowQueries::class]['sample_rate'] ?? 0.1), 0.0, 1.0),
            'cache_interactions_sample_rate' => $this->resolveFloat($saved['cache_interactions_sample_rate'] ?? null, (float) ($recorders[\Laravel\Pulse\Recorders\CacheInteractions::class]['sample_rate'] ?? 0.05), 0.0, 1.0),
        ];
    }

    /**
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    private function resolveTrail(array $saved): array
    {
        return [
            'enabled' => $this->resolveBool($saved['enabled'] ?? null, (bool) config('trail.enabled', true)),
            'dashboard_enabled' => $this->resolveBool($saved['dashboard_enabled'] ?? null, (bool) config('trail.dashboard.enabled', true)),
            'sampling' => $this->resolveFloat($saved['sampling'] ?? null, (float) config('trail.sampling', 1.0), 0.0, 1.0),
            'retention' => $this->resolveInt($saved['retention'] ?? null, (int) config('trail.retention', 14), 1, 365),
            'capture_enabled' => $this->resolveBool($saved['capture_enabled'] ?? null, (bool) config('trail.capture.enabled', true)),
            'capture_system_prompt' => $this->resolveBool($saved['capture_system_prompt'] ?? null, (bool) config('trail.capture.system_prompt', true)),
        ];
    }

    /** @return array{enabled: bool} */
    private function resolveHorizon(): array
    {
        return [
            'enabled' => class_exists(\Laravel\Horizon\HorizonApplicationServiceProvider::class),
        ];
    }

    /**
     * @param  array<string, mixed>  $saved
     * @return array{enabled: bool}
     */
    private function resolveTelescope(array $saved): array
    {
        return [
            'enabled' => $this->resolveBool($saved['enabled'] ?? null, (bool) config('telescope.enabled', false)),
        ];
    }

    /**
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    private function resolveNightwatch(array $saved): array
    {
        $token = array_key_exists('token', $saved)
            ? $this->decryptSecret($saved['token'])
            : $this->normalizeString(config('nightwatch.token', ''));

        return [
            'enabled' => $this->resolveBool($saved['enabled'] ?? null, (bool) config('nightwatch.enabled', false)),
            'token' => $token,
            'requests_sample_rate' => $this->resolveFloat($saved['requests_sample_rate'] ?? null, (float) config('nightwatch.sampling.requests', 0.0), 0.0, 1.0),
            'commands_sample_rate' => $this->resolveFloat($saved['commands_sample_rate'] ?? null, (float) config('nightwatch.sampling.commands', 0.0), 0.0, 1.0),
            'exceptions_sample_rate' => $this->resolveFloat($saved['exceptions_sample_rate'] ?? null, (float) config('nightwatch.sampling.exceptions', 0.0), 0.0, 1.0),
            'scheduled_tasks_sample_rate' => $this->resolveFloat($saved['scheduled_tasks_sample_rate'] ?? null, (float) config('nightwatch.sampling.scheduled_tasks', 0.0), 0.0, 1.0),
            'capture_request_payload' => $this->resolveBool($saved['capture_request_payload'] ?? null, (bool) config('nightwatch.capture_request_payload', false)),
            'capture_exception_source_code' => $this->resolveBool($saved['capture_exception_source_code'] ?? null, (bool) config('nightwatch.capture_exception_source_code', true)),
            'ingest_uri' => $this->normalizeString($saved['ingest_uri'] ?? config('nightwatch.ingest.uri', '127.0.0.1:2407')) ?: '127.0.0.1:2407',
        ];
    }

    /**
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    private function resolveLaraowl(array $saved): array
    {
        $token = array_key_exists('token', $saved)
            ? $this->decryptSecret($saved['token'])
            : $this->normalizeString(config('laraowl.token', ''));

        return [
            'enabled' => $this->resolveBool($saved['enabled'] ?? null, (bool) config('laraowl.enabled', false)),
            'server_url' => $this->normalizeString($saved['server_url'] ?? config('laraowl.server_url', 'https://laraowl.test')) ?: 'https://laraowl.test',
            'token' => $token,
            'requests_sample_rate' => $this->resolveFloat($saved['requests_sample_rate'] ?? null, (float) config('laraowl.sampling.requests', 1.0), 0.0, 1.0),
            'commands_sample_rate' => $this->resolveFloat($saved['commands_sample_rate'] ?? null, (float) config('laraowl.sampling.commands', 1.0), 0.0, 1.0),
            'exceptions_sample_rate' => $this->resolveFloat($saved['exceptions_sample_rate'] ?? null, (float) config('laraowl.sampling.exceptions', 1.0), 0.0, 1.0),
            'tasks_sample_rate' => $this->resolveFloat($saved['tasks_sample_rate'] ?? null, (float) config('laraowl.sampling.tasks', 1.0), 0.0, 1.0),
            'capture_payload' => $this->resolveBool($saved['capture_payload'] ?? null, (bool) config('laraowl.privacy.capture_payload', false)),
        ];
    }

    /**
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    private function resolveSimpleStats(array $saved): array
    {
        $token = array_key_exists('api_token', $saved)
            ? $this->decryptSecret($saved['api_token'])
            : $this->normalizeString(config('simplestats-client.api_token', ''));

        return [
            'enabled' => $this->resolveBool($saved['enabled'] ?? null, (bool) config('simplestats-client.enabled', false)),
            'api_url' => $this->normalizeString($saved['api_url'] ?? config('simplestats-client.api_url', 'https://simplestats.io/api/v1/')) ?: 'https://simplestats.io/api/v1/',
            'api_token' => $token,
            'beacon_enabled' => $this->resolveBool($saved['beacon_enabled'] ?? null, (bool) config('simplestats-client.beacon.enabled', false)),
            'log_errors' => $this->resolveBool($saved['log_errors'] ?? null, (bool) config('simplestats-client.log_errors', false)),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    private function sanitizeLaralyze(array $input, array $existing): array
    {
        $existingRecorders = is_array($existing['recorders'] ?? null) ? $existing['recorders'] : [];
        $incomingRecorders = is_array($input['recorders'] ?? null) ? $input['recorders'] : [];
        $sanitizedRecorders = [];

        foreach (array_keys(ObservabilityRuntimeOverrides::LARALYZE_RECORDER_MAP) as $shortKey) {
            $sanitizedRecorders[$shortKey] = array_key_exists($shortKey, $incomingRecorders)
                ? (bool) $incomingRecorders[$shortKey]
                : (bool) ($existingRecorders[$shortKey] ?? true);
        }

        $existingAlerts = is_array($existing['alerts'] ?? null) ? $existing['alerts'] : [];
        $incomingAlerts = is_array($input['alerts'] ?? null) ? $input['alerts'] : [];

        $slack = $this->resolveUpdatedSecret(
            $incomingAlerts['slack_webhook'] ?? '',
            (bool) ($incomingAlerts['clear_slack_webhook'] ?? false),
            (string) ($existingAlerts['slack'] ?? ''),
        );
        $discord = $this->resolveUpdatedSecret(
            $incomingAlerts['discord_webhook'] ?? '',
            (bool) ($incomingAlerts['clear_discord_webhook'] ?? false),
            (string) ($existingAlerts['discord'] ?? ''),
        );

        return [
            'enabled' => (bool) ($input['enabled'] ?? false),
            'retention' => $this->clampInt($input['retention'] ?? 30, 1, 365),
            'requests_sample_rate' => $this->clampFloat($input['requests_sample_rate'] ?? 1.0, 0.0, 1.0),
            'slow_request_threshold' => $this->clampInt($input['slow_request_threshold'] ?? 1000, 100, 60000),
            'traces_enabled' => (bool) ($input['traces_enabled'] ?? true),
            'traces_sample_rate' => $this->clampFloat($input['traces_sample_rate'] ?? 0.1, 0.0, 1.0),
            'ai_recorder_enabled' => (bool) ($input['ai_recorder_enabled'] ?? true),
            'assistant_enabled' => (bool) ($input['assistant_enabled'] ?? false),
            'recorders' => $sanitizedRecorders,
            'alerts' => [
                'mail' => mb_substr(
                    $this->normalizeString(
                        array_key_exists('mail', $incomingAlerts) ? $incomingAlerts['mail'] : ($existingAlerts['mail'] ?? '')
                    ),
                    0,
                    512,
                ),
                'slack' => $this->encryptSecret(mb_substr($slack, 0, 1024)),
                'discord' => $this->encryptSecret(mb_substr($discord, 0, 1024)),
                'every' => $this->clampInt($incomingAlerts['every'] ?? ($existingAlerts['every'] ?? 60), 1, 1440),
                'rules_exceptions' => array_key_exists('rules_exceptions', $incomingAlerts)
                    ? (bool) $incomingAlerts['rules_exceptions']
                    : (bool) ($existingAlerts['rules_exceptions'] ?? true),
                'rules_error_rate' => $this->clampInt($incomingAlerts['rules_error_rate'] ?? ($existingAlerts['rules_error_rate'] ?? 5), 1, 100),
                'rules_failed_jobs' => $this->clampInt($incomingAlerts['rules_failed_jobs'] ?? ($existingAlerts['rules_failed_jobs'] ?? 10), 1, 10000),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function sanitizePulse(array $input): array
    {
        return [
            'enabled' => (bool) ($input['enabled'] ?? false),
            'user_requests_sample_rate' => $this->clampFloat($input['user_requests_sample_rate'] ?? 0.1, 0.0, 1.0),
            'slow_requests_sample_rate' => $this->clampFloat($input['slow_requests_sample_rate'] ?? 0.1, 0.0, 1.0),
            'slow_queries_sample_rate' => $this->clampFloat($input['slow_queries_sample_rate'] ?? 0.1, 0.0, 1.0),
            'cache_interactions_sample_rate' => $this->clampFloat($input['cache_interactions_sample_rate'] ?? 0.05, 0.0, 1.0),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function sanitizeTrail(array $input): array
    {
        return [
            'enabled' => (bool) ($input['enabled'] ?? false),
            'dashboard_enabled' => (bool) ($input['dashboard_enabled'] ?? true),
            'sampling' => $this->clampFloat($input['sampling'] ?? 1.0, 0.0, 1.0),
            'retention' => $this->clampInt($input['retention'] ?? 14, 1, 365),
            'capture_enabled' => (bool) ($input['capture_enabled'] ?? true),
            'capture_system_prompt' => (bool) ($input['capture_system_prompt'] ?? true),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function sanitizeTelescope(array $input): array
    {
        return [
            'enabled' => (bool) ($input['enabled'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    private function sanitizeNightwatch(array $input, array $existing): array
    {
        $token = $this->resolveUpdatedSecret(
            $input['token'] ?? '',
            (bool) ($input['clear_token'] ?? false),
            (string) ($existing['token'] ?? ''),
        );

        return [
            'enabled' => (bool) ($input['enabled'] ?? false),
            'token' => $this->encryptSecret(mb_substr($token, 0, 2048)),
            'requests_sample_rate' => $this->clampFloat($input['requests_sample_rate'] ?? 0.0, 0.0, 1.0),
            'commands_sample_rate' => $this->clampFloat($input['commands_sample_rate'] ?? 0.0, 0.0, 1.0),
            'exceptions_sample_rate' => $this->clampFloat($input['exceptions_sample_rate'] ?? 0.0, 0.0, 1.0),
            'scheduled_tasks_sample_rate' => $this->clampFloat($input['scheduled_tasks_sample_rate'] ?? 0.0, 0.0, 1.0),
            'capture_request_payload' => (bool) ($input['capture_request_payload'] ?? false),
            'capture_exception_source_code' => (bool) ($input['capture_exception_source_code'] ?? true),
            'ingest_uri' => $this->resolveDestination(
                $input,
                'ingest_uri',
                (string) ($existing['ingest_uri'] ?? ''),
                '127.0.0.1:2407',
                255,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    private function sanitizeLaraowl(array $input, array $existing): array
    {
        $token = $this->resolveUpdatedSecret(
            $input['token'] ?? '',
            (bool) ($input['clear_token'] ?? false),
            (string) ($existing['token'] ?? ''),
        );

        return [
            'enabled' => (bool) ($input['enabled'] ?? false),
            'server_url' => $this->resolveDestination(
                $input,
                'server_url',
                (string) ($existing['server_url'] ?? ''),
                'https://laraowl.test',
                512,
            ),
            'token' => $this->encryptSecret(mb_substr($token, 0, 2048)),
            'requests_sample_rate' => $this->clampFloat($input['requests_sample_rate'] ?? 1.0, 0.0, 1.0),
            'commands_sample_rate' => $this->clampFloat($input['commands_sample_rate'] ?? 1.0, 0.0, 1.0),
            'exceptions_sample_rate' => $this->clampFloat($input['exceptions_sample_rate'] ?? 1.0, 0.0, 1.0),
            'tasks_sample_rate' => $this->clampFloat($input['tasks_sample_rate'] ?? 1.0, 0.0, 1.0),
            'capture_payload' => (bool) ($input['capture_payload'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    private function sanitizeSimpleStats(array $input, array $existing): array
    {
        $token = $this->resolveUpdatedSecret(
            $input['api_token'] ?? '',
            (bool) ($input['clear_token'] ?? false),
            (string) ($existing['api_token'] ?? ''),
        );

        return [
            'enabled' => (bool) ($input['enabled'] ?? false),
            'api_url' => $this->resolveDestination(
                $input,
                'api_url',
                (string) ($existing['api_url'] ?? ''),
                'https://simplestats.io/api/v1/',
                512,
            ),
            'api_token' => $this->encryptSecret(mb_substr($token, 0, 2048)),
            'beacon_enabled' => (bool) ($input['beacon_enabled'] ?? false),
            'log_errors' => (bool) ($input['log_errors'] ?? false),
        ];
    }

    /**
     * Resolve an optional destination URL or host:port field:
     * - Omitted key: preserve the resolved configured destination (saved override or env/config).
     * - Explicitly blank value ('' or null): restore the package default fallback.
     * - Explicit non-blank value: apply the submitted replacement authoritatively.
     *
     * @param  array<string, mixed>  $input
     */
    private function resolveDestination(
        array $input,
        string $field,
        string $existingResolved,
        string $defaultFallback,
        int $maxLength,
    ): string {
        if (! array_key_exists($field, $input)) {
            $preserved = $this->normalizeString($existingResolved);

            return mb_substr($preserved !== '' ? $preserved : $defaultFallback, 0, $maxLength);
        }

        $submitted = $this->normalizeString($input[$field]);

        return mb_substr($submitted !== '' ? $submitted : $defaultFallback, 0, $maxLength);
    }

    private function existingTokenForTool(string $toolKey): string
    {
        $resolved = $this->get();

        return match ($toolKey) {
            'nightwatch' => (string) ($resolved['nightwatch']['token'] ?? ''),
            'laraowl' => (string) ($resolved['laraowl']['token'] ?? ''),
            'simplestats' => (string) ($resolved['simplestats']['api_token'] ?? ''),
            default => '',
        };
    }

    /**
     * Enforce required tokens against the locked sanitized payload so concurrent
     * clear/disable writes cannot persist an enabled external tool with no token.
     *
     * @param  array<string, mixed>  $sanitized
     */
    private function assertRequiredTokensPresent(array $sanitized): void
    {
        $errors = [];

        foreach ([
            'nightwatch' => ['field' => 'token', 'label' => 'Laravel Nightwatch'],
            'laraowl' => ['field' => 'token', 'label' => 'LaraOwl'],
            'simplestats' => ['field' => 'api_token', 'label' => 'SimpleStats'],
        ] as $key => $spec) {
            $row = is_array($sanitized[$key] ?? null) ? $sanitized[$key] : [];
            if (! (bool) ($row['enabled'] ?? false)) {
                continue;
            }

            if ($this->normalizeString($row[$spec['field']] ?? '') === '') {
                $errors["tools.{$key}.{$spec['field']}"] = "A valid token is required when {$spec['label']} is enabled.";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Restore the previous database `observability_tools` override when post-commit
     * snapshot publication or deletion fails. Returns any secondary recovery failure
     * so callers can surface both failures cleanly.
     *
     * @param  array<string, mixed>  $previousSaved
     */
    private function compensateDatabaseOverride(array $previousSaved): ?Throwable
    {
        try {
            DB::transaction(function () use ($previousSaved): void {
                $settings = GeneralSetting::query()->lockForUpdate()->first();
                if (! $settings instanceof GeneralSetting) {
                    return;
                }

                $moreConfigs = is_array($settings->more_configs) ? $settings->more_configs : [];
                if ($previousSaved === []) {
                    unset($moreConfigs[self::CONFIG_KEY]);
                } else {
                    $moreConfigs[self::CONFIG_KEY] = $previousSaved;
                }

                $settings->update(['more_configs' => $moreConfigs]);
            });

            return null;
        } catch (Throwable $e) {
            return $e;
        }
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function dashboardActivationChanged(array $before, array $after): bool
    {
        return (bool) ($before['laralyze']['enabled'] ?? false) !== (bool) ($after['laralyze']['enabled'] ?? false)
            || (bool) ($before['pulse']['enabled'] ?? false) !== (bool) ($after['pulse']['enabled'] ?? false)
            || (bool) ($before['trail']['enabled'] ?? false) !== (bool) ($after['trail']['enabled'] ?? false)
            || (bool) ($before['trail']['dashboard_enabled'] ?? false) !== (bool) ($after['trail']['dashboard_enabled'] ?? false)
            || (bool) ($before['telescope']['enabled'] ?? false) !== (bool) ($after['telescope']['enabled'] ?? false);
    }

    private function clearRouteCacheIfNeeded(): void
    {
        if (! app()->routesAreCached()) {
            return;
        }

        try {
            Artisan::call('route:clear');
        } catch (Throwable) {
            // Read-only filesystem or locked cache; the UI diagnostics banner surfaces routes_cached.
        }
    }

    private function encryptSecret(string $plaintext): string
    {
        $trimmed = $this->normalizeString($plaintext);
        if ($trimmed === '') {
            return '';
        }

        return ObservabilityRuntimeOverrides::ENCRYPTED_PREFIX.Crypt::encryptString($trimmed);
    }

    private function decryptSecret(mixed $value): string
    {
        $raw = $this->normalizeString($value);
        if ($raw === '') {
            return '';
        }

        if (! str_starts_with($raw, ObservabilityRuntimeOverrides::ENCRYPTED_PREFIX)) {
            // Backwards-compatible fallback for legacy plaintext rows.
            return $raw;
        }

        try {
            return $this->normalizeString(
                Crypt::decryptString(mb_substr($raw, mb_strlen(ObservabilityRuntimeOverrides::ENCRYPTED_PREFIX))),
            );
        } catch (Throwable) {
            return '';
        }
    }

    private function resolveUpdatedSecret(mixed $incoming, bool $clear, string $existing): string
    {
        if ($clear) {
            return '';
        }

        $normalized = $this->normalizeString($incoming);

        return $normalized !== '' ? $normalized : $existing;
    }

    private function maskSecret(string $secret): string
    {
        if ($secret === '') {
            return '';
        }

        $length = mb_strlen($secret);
        if ($length <= 8) {
            return str_repeat('•', $length);
        }

        return mb_substr($secret, 0, 4).str_repeat('•', min(12, $length - 8)).mb_substr($secret, -4);
    }

    private function maskWebhook(string $url): string
    {
        if ($url === '') {
            return '';
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            return 'https://'.$host.'/••••'.mb_substr($url, -4);
        }

        return $this->maskSecret($url);
    }

    /** @param list<string> $tables */
    private function allTablesExist(\Illuminate\Database\Schema\Builder $schema, array $tables): bool
    {
        foreach ($tables as $table) {
            if (! $schema->hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    private function probeRedisSocket(): bool
    {
        $connection = (string) config('horizon.use', 'default');
        $cfg = config("database.redis.{$connection}", config('database.redis.default', []));
        $host = is_array($cfg) ? (string) ($cfg['host'] ?? '127.0.0.1') : '127.0.0.1';
        $port = is_array($cfg) ? (int) ($cfg['port'] ?? 6379) : 6379;

        if ($host === '' || $port < 1 || $port > 65535) {
            return false;
        }

        return $this->probeTcpSocket($host, $port, 0.3);
    }

    private function probeTcpSocket(string $host, int $port, float $timeoutSeconds): bool
    {
        $formattedHost = str_contains($host, ':') ? "[{$host}]" : $host;
        $errno = 0;
        $errstr = '';

        $stream = @stream_socket_client("tcp://{$formattedHost}:{$port}", $errno, $errstr, $timeoutSeconds);
        if ($stream === false) {
            return false;
        }

        @fclose($stream);

        return true;
    }

    private function isLoopbackAddress(string $host): bool
    {
        return in_array(mb_strtolower($host), ['127.0.0.1', 'localhost', '::1'], true);
    }

    /** @return array<string, mixed> */
    private function savedConfig(): array
    {
        if ($this->cachedSaved !== null) {
            return $this->cachedSaved;
        }

        try {
            $moreConfigs = app(GeneralSettingsService::class)->getGlobalSettingsModel()?->more_configs;
            $saved = is_array($moreConfigs) ? ($moreConfigs[self::CONFIG_KEY] ?? []) : [];

            return $this->cachedSaved = is_array($saved) ? $saved : [];
        } catch (Throwable) {
            return $this->cachedSaved = [];
        }
    }

    /**
     * @param  array<string, mixed>  $source
     * @return array<string, mixed>
     */
    private function row(array $source, string $key): array
    {
        return is_array($source[$key] ?? null) ? $source[$key] : [];
    }

    private function resolveBool(mixed $value, bool $fallback): bool
    {
        if ($value === null || $value === '') {
            return $fallback;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $fallback;
    }

    private function resolveFloat(mixed $value, float $fallback, float $min, float $max): float
    {
        if ($value === null || $value === '') {
            return $this->clampFloat($fallback, $min, $max);
        }

        return $this->clampFloat($value, $min, $max);
    }

    private function resolveInt(mixed $value, int $fallback, int $min, int $max): int
    {
        if ($value === null || $value === '') {
            return $this->clampInt($fallback, $min, $max);
        }

        return $this->clampInt($value, $min, $max);
    }

    private function clampFloat(mixed $value, float $min, float $max): float
    {
        $float = is_numeric($value) ? (float) $value : $min;

        return min($max, max($min, $float));
    }

    private function clampInt(mixed $value, int $min, int $max): int
    {
        $int = is_numeric($value) ? (int) $value : $min;

        return min($max, max($min, $int));
    }

    private function normalizeString(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        $string = mb_trim((string) $value);

        if ($string === '' || mb_check_encoding($string, 'UTF-8')) {
            return $string;
        }

        return (string) mb_convert_encoding($string, 'UTF-8', 'UTF-8');
    }
}
