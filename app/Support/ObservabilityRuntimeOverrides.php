<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\ConfigCacheCommand;
use Throwable;

/**
 * Loads and persists admin-saved observability overrides as a lightweight
 * runtime snapshot so vendor providers (Laralyze, Pulse, Trail, Nightwatch,
 * LaraOwl, SimpleStats) see the active state before register() and boot().
 *
 * Stored secrets remain encrypted with APP_KEY inside the snapshot file and
 * are decrypted lazily using Illuminate's Encrypter directly from loaded config.
 */
final class ObservabilityRuntimeOverrides
{
    public const string ENCRYPTED_PREFIX = 'enc:';

    public const string WRITE_WRITTEN = 'written';

    public const string WRITE_SKIPPED_STALE = 'skipped_stale';

    public const string WRITE_FAILED = 'failed';

    /**
     * Granular Laralyze recorder keys mapped to their recorder classes.
     *
     * @var array<string, class-string>
     */
    public const array LARALYZE_RECORDER_MAP = [
        'requests' => \MohammedMojaly\Laralyze\Recorders\Requests::class,
        'queries' => \MohammedMojaly\Laralyze\Recorders\Queries::class,
        'database' => \MohammedMojaly\Laralyze\Recorders\Database::class,
        'exceptions' => \MohammedMojaly\Laralyze\Recorders\Exceptions::class,
        'jobs' => \MohammedMojaly\Laralyze\Recorders\Jobs::class,
        'scheduled_tasks' => \MohammedMojaly\Laralyze\Recorders\ScheduledTasks::class,
        'commands' => \MohammedMojaly\Laralyze\Recorders\Commands::class,
        'cache' => \MohammedMojaly\Laralyze\Recorders\Cache::class,
        'outgoing_requests' => \MohammedMojaly\Laralyze\Recorders\OutgoingRequests::class,
        'mail' => \MohammedMojaly\Laralyze\Recorders\Mail::class,
        'notifications' => \MohammedMojaly\Laralyze\Recorders\Notifications::class,
        'logs' => \MohammedMojaly\Laralyze\Recorders\Logs::class,
        'users' => \MohammedMojaly\Laralyze\Recorders\Users::class,
        'servers' => \MohammedMojaly\Laralyze\Recorders\Servers::class,
        'visits' => \MohammedMojaly\Laralyze\Recorders\Visits::class,
    ];

    private static ?string $customSnapshotPath = null;

    public static function setCustomSnapshotPath(?string $path): void
    {
        self::$customSnapshotPath = $path;
    }

    public static function snapshotPath(?Application $app = null): string
    {
        if (self::$customSnapshotPath !== null) {
            return self::$customSnapshotPath;
        }

        $app ??= app();

        if ($app->environment('testing')) {
            return self::testingSnapshotPath($app->storagePath());
        }

        return $app->storagePath('framework/observability-overrides.json');
    }

    /**
     * Resolve the testing snapshot path isolated per parallel test worker.
     * Serial runs (no TEST_TOKEN) stay isolated from parallel worker files.
     */
    public static function testingSnapshotPath(string $storagePath): string
    {
        $token = self::testingWorkerToken();
        $filename = $token !== ''
            ? "observability-overrides-worker-{$token}.json"
            : 'observability-overrides.json';

        return mb_rtrim($storagePath, '/\\').DIRECTORY_SEPARATOR.'framework'.DIRECTORY_SEPARATOR.'testing'.DIRECTORY_SEPARATOR.$filename;
    }

    /**
     * Detect whether Laravel is currently booting a fresh application inside
     * `config:cache` (or `optimize`), so runtime observability overrides and
     * decrypted secrets are never serialized into `bootstrap/cache/config.php`.
     */
    public static function isGeneratingConfigCache(): bool
    {
        if (! class_exists(ConfigCacheCommand::class, false)) {
            return false;
        }

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? null;
            $function = $frame['function'];

            if (is_string($class)
                && $function === 'getFreshConfiguration'
                && is_a($class, ConfigCacheCommand::class, true)) {
                return true;
            }
        }

        return false;
    }

    public static function hasSnapshot(?Application $app = null): bool
    {
        return is_file(self::snapshotPath($app));
    }

    public static function snapshotRevision(?Application $app = null): int
    {
        $decoded = self::readSnapshotArray(self::snapshotPath($app));

        return is_int($decoded['_revision'] ?? null) ? $decoded['_revision'] : 0;
    }

    /**
     * Execute a critical section while holding the exclusive snapshot coordination lock.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withCoordinationLock(callable $callback, ?Application $app = null): mixed
    {
        $path = self::snapshotPath($app);
        $dir = dirname($path);

        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new \App\Exceptions\ObservabilitySnapshotException(
                'Failed to prepare observability snapshot storage directory. Verify storage permissions and try again.'
            );
        }

        $lockPath = $path.'.lock';
        $handle = @fopen($lockPath, 'c+');
        if ($handle === false) {
            throw new \App\Exceptions\ObservabilitySnapshotException(
                'Failed to acquire observability snapshot coordination lock. Verify storage permissions and try again.'
            );
        }

        try {
            if (! @flock($handle, LOCK_EX)) {
                throw new \App\Exceptions\ObservabilitySnapshotException(
                    'Failed to lock observability snapshot storage. Verify storage permissions and try again.'
                );
            }

            try {
                return $callback();
            } finally {
                @flock($handle, LOCK_UN);
            }
        } finally {
            @fclose($handle);
        }
    }

    /**
     * Stage an overrides payload into a private temporary file without making it
     * visible to concurrent application boots. Returns the temp file path or null on failure.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function stageSnapshot(array $overrides, ?Application $app = null): ?string
    {
        try {
            $path = self::snapshotPath($app);
            $dir = dirname($path);

            if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
                return null;
            }

            $encoded = json_encode(
                $overrides,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );

            $tmp = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
            if (@file_put_contents($tmp, $encoded, LOCK_EX) === false) {
                @unlink($tmp);

                return null;
            }

            @chmod($tmp, 0600);

            return $tmp;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Atomically publish a previously staged temporary snapshot file.
     * Intended for callers already holding `withCoordinationLock()`.
     */
    public static function publishStagedSnapshot(string $tmpPath, ?Application $app = null): bool
    {
        $path = self::snapshotPath($app);

        if (! is_file($tmpPath)) {
            return false;
        }

        if (! @rename($tmpPath, $path)) {
            // Windows rename fails if destination already exists on older PHP/FS setups.
            if (@copy($tmpPath, $path)) {
                @chmod($path, 0600);
                @unlink($tmpPath);

                return true;
            }

            @unlink($tmpPath);

            return false;
        }

        return true;
    }

    /**
     * Delete the snapshot file without re-acquiring the coordination lock.
     * Intended for callers already holding `withCoordinationLock()`.
     */
    public static function clearSnapshotUnlocked(?Application $app = null): bool
    {
        $path = self::snapshotPath($app);

        if (! file_exists($path) && ! is_link($path)) {
            return true;
        }

        $unlinked = @unlink($path);

        return $unlinked && ! file_exists($path) && ! is_link($path);
    }

    /**
     * Write the encrypted overrides snapshot to disk, returning an explicit status
     * distinguishing completed writes (`WRITE_WRITTEN`), skipped stale revisions
     * (`WRITE_SKIPPED_STALE`), and I/O failures (`WRITE_FAILED`).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function writeSnapshotWithStatus(
        array $overrides,
        ?Application $app = null,
        bool $force = false,
        bool $alreadyLocked = false,
    ): string {
        $perform = static function () use ($overrides, $app, $force): string {
            $path = self::snapshotPath($app);

            if (! $force && is_int($overrides['_revision'] ?? null)) {
                $existing = self::readSnapshotArray($path);
                $existingRevision = is_int($existing['_revision'] ?? null) ? $existing['_revision'] : null;

                if ($existingRevision !== null && $overrides['_revision'] < $existingRevision) {
                    return self::WRITE_SKIPPED_STALE;
                }
            }

            $tmp = self::stageSnapshot($overrides, $app);
            if ($tmp === null) {
                return self::WRITE_FAILED;
            }

            return self::publishStagedSnapshot($tmp, $app)
                ? self::WRITE_WRITTEN
                : self::WRITE_FAILED;
        };

        try {
            if ($alreadyLocked) {
                return $perform();
            }

            return self::withCoordinationLock($perform, $app);
        } catch (Throwable) {
            return self::WRITE_FAILED;
        }
    }

    /**
     * Atomically write the encrypted overrides snapshot to disk.
     * Returns true only when the payload was actually written (false on stale skip or I/O error).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function writeSnapshot(array $overrides, ?Application $app = null, bool $force = false): bool
    {
        return self::writeSnapshotWithStatus($overrides, $app, $force) === self::WRITE_WRITTEN;
    }

    public static function clearSnapshot(?Application $app = null): bool
    {
        $path = self::snapshotPath($app);
        $dir = dirname($path);

        if (! is_dir($dir)) {
            return ! file_exists($path) && ! is_link($path);
        }

        try {
            return self::withCoordinationLock(
                static fn (): bool => self::clearSnapshotUnlocked($app),
                $app,
            );
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Early bootstrap hook invoked right after LoadConfiguration and before
     * RegisterProviders so every vendor service provider sees saved overrides.
     */
    public static function bootstrap(Application $app): void
    {
        if (self::isGeneratingConfigCache()) {
            return;
        }

        try {
            $path = self::snapshotPath($app);

            if (! is_file($path)) {
                return;
            }

            $decoded = self::readSnapshotArray($path);
            if ($decoded === []) {
                return;
            }

            /** @var ConfigRepository $config */
            $config = $app->make('config');
            $encrypter = self::buildEncrypter($config);

            $decrypt = static function (mixed $value) use ($encrypter): string {
                return self::decryptValue($value, $encrypter);
            };

            self::applyArrayToRepository($config, $decoded, $decrypt);
        } catch (Throwable) {
            // Never prevent the application from booting if the snapshot is corrupt or unreadable.
        }
    }

    /**
     * Apply saved observability overrides directly onto a Laravel config repository.
     *
     * @param  array<string, mixed>  $saved
     * @param  callable(mixed): string  $decrypt
     */
    public static function applyArrayToRepository(ConfigRepository $config, array $saved, callable $decrypt): void
    {
        if (is_array($saved['laralyze'] ?? null)) {
            self::applyLaralyze($config, $saved['laralyze'], $decrypt);
        }

        if (is_array($saved['pulse'] ?? null)) {
            self::applyPulse($config, $saved['pulse']);
        }

        if (is_array($saved['trail'] ?? null)) {
            self::applyTrail($config, $saved['trail']);
        }

        if (is_array($saved['telescope'] ?? null)) {
            $config->set('telescope.enabled', (bool) ($saved['telescope']['enabled'] ?? false));
        }

        if (is_array($saved['nightwatch'] ?? null)) {
            self::applyNightwatch($config, $saved['nightwatch'], $decrypt);
        }

        if (is_array($saved['laraowl'] ?? null)) {
            self::applyLaraowl($config, $saved['laraowl'], $decrypt);
        }

        if (is_array($saved['simplestats'] ?? null)) {
            self::applySimpleStats($config, $saved['simplestats'], $decrypt);
        }
    }

    /**
     * @param  array<string, mixed>  $laralyze
     * @param  callable(mixed): string  $decrypt
     */
    private static function applyLaralyze(ConfigRepository $config, array $laralyze, callable $decrypt): void
    {
        if (array_key_exists('enabled', $laralyze)) {
            $config->set('laralyze.enabled', (bool) $laralyze['enabled']);
        }

        if (array_key_exists('retention', $laralyze)) {
            $config->set('laralyze.retention', max(1, min(365, (int) $laralyze['retention'])));
        }

        if (array_key_exists('assistant_enabled', $laralyze)) {
            $config->set('laralyze.assistant.enabled', (bool) $laralyze['assistant_enabled']);
        }

        $recorders = $config->get('laralyze.recorders', []);
        if (is_array($recorders)) {
            $reqClass = \MohammedMojaly\Laralyze\Recorders\Requests::class;
            if (isset($recorders[$reqClass]) && is_array($recorders[$reqClass])) {
                if (array_key_exists('requests_sample_rate', $laralyze)) {
                    $recorders[$reqClass]['sample_rate'] = max(0.0, min(1.0, (float) $laralyze['requests_sample_rate']));
                }
                if (array_key_exists('slow_request_threshold', $laralyze)) {
                    $recorders[$reqClass]['threshold'] = max(100, min(60000, (int) $laralyze['slow_request_threshold']));
                }
            }

            $traceClass = \MohammedMojaly\Laralyze\Recorders\Traces::class;
            if (isset($recorders[$traceClass]) && is_array($recorders[$traceClass])) {
                if (array_key_exists('traces_enabled', $laralyze)) {
                    $recorders[$traceClass]['enabled'] = (bool) $laralyze['traces_enabled'];
                }
                if (array_key_exists('traces_sample_rate', $laralyze)) {
                    $recorders[$traceClass]['sample_rate'] = max(0.0, min(1.0, (float) $laralyze['traces_sample_rate']));
                }
            }

            $aiClass = \MohammedMojaly\Laralyze\Recorders\Ai::class;
            if (isset($recorders[$aiClass]) && is_array($recorders[$aiClass]) && array_key_exists('ai_recorder_enabled', $laralyze)) {
                $recorders[$aiClass]['enabled'] = (bool) $laralyze['ai_recorder_enabled'];
            }

            $savedRecorders = is_array($laralyze['recorders'] ?? null) ? $laralyze['recorders'] : [];
            foreach (self::LARALYZE_RECORDER_MAP as $shortKey => $className) {
                if (array_key_exists($shortKey, $savedRecorders) && isset($recorders[$className]) && is_array($recorders[$className])) {
                    $recorders[$className]['enabled'] = (bool) $savedRecorders[$shortKey];
                }
            }

            $config->set('laralyze.recorders', $recorders);
        }

        if (is_array($laralyze['alerts'] ?? null)) {
            $alerts = $laralyze['alerts'];

            if (array_key_exists('mail', $alerts)) {
                $mail = mb_trim((string) ($alerts['mail'] ?? ''));
                $config->set('laralyze.alerts.mail', $mail !== '' ? $mail : null);
            }

            if (array_key_exists('slack', $alerts)) {
                $slack = $decrypt($alerts['slack']);
                $config->set('laralyze.alerts.slack', $slack !== '' ? $slack : null);
            }

            if (array_key_exists('discord', $alerts)) {
                $discord = $decrypt($alerts['discord']);
                $config->set('laralyze.alerts.discord', $discord !== '' ? $discord : null);
            }

            if (array_key_exists('every', $alerts)) {
                $config->set('laralyze.alerts.every', max(1, min(1440, (int) $alerts['every'])));
            }

            if (array_key_exists('rules_exceptions', $alerts)) {
                $config->set('laralyze.alerts.rules.exceptions', (bool) $alerts['rules_exceptions']);
            }

            if (array_key_exists('rules_error_rate', $alerts)) {
                $config->set('laralyze.alerts.rules.error_rate', max(1, min(100, (int) $alerts['rules_error_rate'])));
            }

            if (array_key_exists('rules_failed_jobs', $alerts)) {
                $config->set('laralyze.alerts.rules.failed_jobs', max(1, min(10000, (int) $alerts['rules_failed_jobs'])));
            }
        }
    }

    /** @param array<string, mixed> $pulse */
    private static function applyPulse(ConfigRepository $config, array $pulse): void
    {
        if (array_key_exists('enabled', $pulse)) {
            $config->set('pulse.enabled', (bool) $pulse['enabled']);
        }

        $recorders = $config->get('pulse.recorders', []);
        if (is_array($recorders)) {
            $map = [
                \Laravel\Pulse\Recorders\UserRequests::class => 'user_requests_sample_rate',
                \Laravel\Pulse\Recorders\SlowRequests::class => 'slow_requests_sample_rate',
                \Laravel\Pulse\Recorders\SlowQueries::class => 'slow_queries_sample_rate',
                \Laravel\Pulse\Recorders\CacheInteractions::class => 'cache_interactions_sample_rate',
            ];

            foreach ($map as $recorderClass => $field) {
                if (array_key_exists($field, $pulse) && isset($recorders[$recorderClass]) && is_array($recorders[$recorderClass])) {
                    $recorders[$recorderClass]['sample_rate'] = max(0.0, min(1.0, (float) $pulse[$field]));
                }
            }

            $config->set('pulse.recorders', $recorders);
        }
    }

    /** @param array<string, mixed> $trail */
    private static function applyTrail(ConfigRepository $config, array $trail): void
    {
        if (array_key_exists('enabled', $trail)) {
            $config->set('trail.enabled', (bool) $trail['enabled']);
        }

        if (array_key_exists('dashboard_enabled', $trail)) {
            $config->set('trail.dashboard.enabled', (bool) $trail['dashboard_enabled']);
        }

        if (array_key_exists('sampling', $trail)) {
            $config->set('trail.sampling', max(0.0, min(1.0, (float) $trail['sampling'])));
        }

        if (array_key_exists('retention', $trail)) {
            $config->set('trail.retention', max(1, min(365, (int) $trail['retention'])));
        }

        if (array_key_exists('capture_enabled', $trail)) {
            $config->set('trail.capture.enabled', (bool) $trail['capture_enabled']);
        }

        if (array_key_exists('capture_system_prompt', $trail)) {
            $config->set('trail.capture.system_prompt', (bool) $trail['capture_system_prompt']);
        }
    }

    /**
     * @param  array<string, mixed>  $nightwatch
     * @param  callable(mixed): string  $decrypt
     */
    private static function applyNightwatch(ConfigRepository $config, array $nightwatch, callable $decrypt): void
    {
        $token = array_key_exists('token', $nightwatch)
            ? $decrypt($nightwatch['token'])
            : mb_trim((string) $config->get('nightwatch.token', ''));

        $enabled = array_key_exists('enabled', $nightwatch)
            ? (bool) $nightwatch['enabled']
            : (bool) $config->get('nightwatch.enabled', false);

        $config->set('nightwatch.enabled', $enabled && $token !== '');
        $config->set('nightwatch.token', $token !== '' ? $token : null);

        foreach ([
            'requests_sample_rate' => 'nightwatch.sampling.requests',
            'commands_sample_rate' => 'nightwatch.sampling.commands',
            'exceptions_sample_rate' => 'nightwatch.sampling.exceptions',
            'scheduled_tasks_sample_rate' => 'nightwatch.sampling.scheduled_tasks',
        ] as $field => $key) {
            if (array_key_exists($field, $nightwatch)) {
                $config->set($key, max(0.0, min(1.0, (float) $nightwatch[$field])));
            }
        }

        if (array_key_exists('capture_request_payload', $nightwatch)) {
            $config->set('nightwatch.capture_request_payload', (bool) $nightwatch['capture_request_payload']);
        }

        if (array_key_exists('capture_exception_source_code', $nightwatch)) {
            $config->set('nightwatch.capture_exception_source_code', (bool) $nightwatch['capture_exception_source_code']);
        }

        if (array_key_exists('ingest_uri', $nightwatch)) {
            $uri = mb_trim((string) $nightwatch['ingest_uri']);
            if ($uri !== '') {
                $config->set('nightwatch.ingest.uri', $uri);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $laraowl
     * @param  callable(mixed): string  $decrypt
     */
    private static function applyLaraowl(ConfigRepository $config, array $laraowl, callable $decrypt): void
    {
        $token = array_key_exists('token', $laraowl)
            ? $decrypt($laraowl['token'])
            : mb_trim((string) $config->get('laraowl.token', ''));

        $enabled = array_key_exists('enabled', $laraowl)
            ? (bool) $laraowl['enabled']
            : (bool) $config->get('laraowl.enabled', false);

        $config->set('laraowl.enabled', $enabled && $token !== '');
        $config->set('laraowl.token', $token !== '' ? $token : null);

        if (array_key_exists('server_url', $laraowl)) {
            $url = mb_trim((string) $laraowl['server_url']);
            if ($url !== '') {
                $config->set('laraowl.server_url', $url);
            }
        }

        foreach ([
            'requests_sample_rate' => 'laraowl.sampling.requests',
            'commands_sample_rate' => 'laraowl.sampling.commands',
            'exceptions_sample_rate' => 'laraowl.sampling.exceptions',
            'tasks_sample_rate' => 'laraowl.sampling.tasks',
        ] as $field => $key) {
            if (array_key_exists($field, $laraowl)) {
                $config->set($key, max(0.0, min(1.0, (float) $laraowl[$field])));
            }
        }

        if (array_key_exists('capture_payload', $laraowl)) {
            $config->set('laraowl.privacy.capture_payload', (bool) $laraowl['capture_payload']);
        }
    }

    /**
     * @param  array<string, mixed>  $simplestats
     * @param  callable(mixed): string  $decrypt
     */
    private static function applySimpleStats(ConfigRepository $config, array $simplestats, callable $decrypt): void
    {
        $token = array_key_exists('api_token', $simplestats)
            ? $decrypt($simplestats['api_token'])
            : mb_trim((string) $config->get('simplestats-client.api_token', ''));

        $enabled = array_key_exists('enabled', $simplestats)
            ? (bool) $simplestats['enabled']
            : (bool) $config->get('simplestats-client.enabled', false);

        $config->set('simplestats-client.enabled', $enabled && $token !== '');
        $config->set('simplestats-client.api_token', $token !== '' ? $token : null);

        if (array_key_exists('api_url', $simplestats)) {
            $url = mb_trim((string) $simplestats['api_url']);
            if ($url !== '') {
                $config->set('simplestats-client.api_url', $url);
            }
        }

        if (array_key_exists('beacon_enabled', $simplestats)) {
            $config->set('simplestats-client.beacon.enabled', (bool) $simplestats['beacon_enabled']);
        }

        if (array_key_exists('log_errors', $simplestats)) {
            $config->set('simplestats-client.log_errors', (bool) $simplestats['log_errors']);
        }
    }

    private static function buildEncrypter(ConfigRepository $config): ?Encrypter
    {
        try {
            $rawKey = $config->get('app.key');
            if (! is_string($rawKey) || $rawKey === '') {
                return null;
            }

            $key = self::parseAppKey($rawKey);
            if ($key === '') {
                return null;
            }

            $cipher = (string) $config->get('app.cipher', 'AES-256-CBC');
            $encrypter = new Encrypter($key, $cipher);

            $previousKeys = $config->get('app.previous_keys', []);
            if (is_array($previousKeys) && $previousKeys !== []) {
                $parsedPrevious = array_values(array_filter(
                    array_map(static fn (mixed $item): string => is_string($item) ? self::parseAppKey($item) : '', $previousKeys),
                    static fn (string $item): bool => $item !== '',
                ));
                if ($parsedPrevious !== []) {
                    $encrypter->previousKeys($parsedPrevious);
                }
            }

            return $encrypter;
        } catch (Throwable) {
            return null;
        }
    }

    private static function parseAppKey(string $key): string
    {
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(mb_substr($key, 7), true);

            return is_string($decoded) ? $decoded : '';
        }

        return $key;
    }

    private static function decryptValue(mixed $value, ?Encrypter $encrypter): string
    {
        if (! is_string($value)) {
            return '';
        }

        $trimmed = mb_trim($value);
        if ($trimmed === '') {
            return '';
        }

        if (! str_starts_with($trimmed, self::ENCRYPTED_PREFIX)) {
            return $trimmed;
        }

        if ($encrypter === null) {
            return '';
        }

        try {
            return mb_trim($encrypter->decryptString(mb_substr($trimmed, mb_strlen(self::ENCRYPTED_PREFIX))));
        } catch (Throwable) {
            return '';
        }
    }

    private static function testingWorkerToken(): string
    {
        $raw = $_SERVER['TEST_TOKEN'] ?? $_ENV['TEST_TOKEN'] ?? getenv('TEST_TOKEN');
        if (! is_string($raw) && ! is_int($raw)) {
            return '';
        }

        return preg_replace('/[^A-Za-z0-9_-]/', '', (string) $raw) ?? '';
    }

    /**
     * @return array<string, mixed>
     */
    private static function readSnapshotArray(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $contents = @file_get_contents($path);
        if (! is_string($contents) || $contents === '') {
            return [];
        }

        $decoded = json_decode($contents, true);

        return is_array($decoded) ? $decoded : [];
    }
}
