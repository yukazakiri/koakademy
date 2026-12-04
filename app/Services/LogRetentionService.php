<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\CleanSystemLogs;
use App\Models\GeneralSetting;
use App\Models\LogCleanupRun;
use App\Models\User;
use Backstage\Mails\Laravel\Enums\EventType;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use DateTimeInterface;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class LogRetentionService
{
    public const array SOURCES = ['pulse', 'telescope', 'mail', 'activity', 'laralyze', 'trail'];

    /**
     * Laralyze value types that store alert rules & UI state rather than ephemeral metrics.
     *
     * @var list<string>
     */
    private const array LARALYZE_KEPT_VALUES = ['alert_rule', 'alert_state', 'alert_seen', 'alert_setup'];

    /**
     * Child tables linked by trace_id when removing Trail traces.
     *
     * @var list<string>
     */
    private const array TRAIL_CHILD_TABLES = [
        'trail_spans',
        'trail_trace_models',
        'trail_trace_tools',
        'trail_bookmarks',
    ];

    private const string CONFIG_KEY = 'log_retention';

    /** @return array<string, array{enabled: bool, retention_days: int, frequency: string, time: string}> */
    public function policies(): array
    {
        $stored = GeneralSetting::query()->first()?->more_configs[self::CONFIG_KEY] ?? [];
        $defaults = [
            'pulse' => ['enabled' => false, 'retention_days' => 7, 'frequency' => 'daily', 'time' => '02:00'],
            // Preserve the existing daily production Telescope prune until explicitly changed.
            'telescope' => ['enabled' => app()->environment('production'), 'retention_days' => 1, 'frequency' => 'daily', 'time' => '00:00'],
            'mail' => ['enabled' => false, 'retention_days' => (int) config('mails.database.pruning.after', 30), 'frequency' => 'daily', 'time' => '02:00'],
            'activity' => ['enabled' => false, 'retention_days' => (int) config('activitylog.delete_records_older_than_days', 365), 'frequency' => 'weekly', 'time' => '02:00'],
            'laralyze' => ['enabled' => false, 'retention_days' => (int) config('laralyze.retention', 30), 'frequency' => 'daily', 'time' => '02:00'],
            'trail' => ['enabled' => false, 'retention_days' => (int) config('trail.retention', 14), 'frequency' => 'daily', 'time' => '02:00'],
        ];

        foreach (self::SOURCES as $source) {
            $defaults[$source] = array_replace($defaults[$source], is_array($stored[$source] ?? null) ? $stored[$source] : []);
        }

        return $defaults;
    }

    /** @param array<string, array<string, mixed>> $policies */
    public function save(array $policies, User $actor): void
    {
        DB::transaction(function () use ($policies): void {
            $settings = GeneralSetting::query()->lockForUpdate()->first()
                ?? GeneralSetting::firstOrCreateGlobal(['site_name' => (string) config('app.name')]);
            $configs = $settings->more_configs ?? [];
            $configs[self::CONFIG_KEY] = $policies;
            $settings->update(['more_configs' => $configs]);
        });

        activity('system-log-maintenance')->causedBy($actor)
            ->withProperties(['policies' => $policies])->log('Updated log retention schedules');
    }

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $policies = $this->policies();
        $hasHistory = DB::connection()->getSchemaBuilder()->hasTable('log_cleanup_runs');
        $sources = [];

        foreach (self::SOURCES as $source) {
            $state = [
                'key' => $source,
                'collecting' => (bool) config(match ($source) {
                    'pulse' => 'pulse.enabled',
                    'telescope' => 'telescope.enabled',
                    'mail' => 'mails.logging.enabled',
                    'activity' => 'activitylog.enabled',
                    'laralyze' => 'laralyze.enabled',
                    'trail' => 'trail.enabled',
                }),
                'available' => false,
                'error' => null,
                'records' => null,
                'eligible_records' => null,
                'protected_records' => null,
                'policy' => $policies[$source],
                'next_run_at' => $policies[$source]['enabled']
                    ? $this->cron($policies[$source])->getNextRunDate('now', 0, false, (string) config('app.timezone'))->format(DATE_ATOM)
                    : null,
                'active_run' => $hasHistory ? LogCleanupRun::query()->where('source', $source)->whereIn('status', ['queued', 'running'])->latest('id')->first()?->toArray() : null,
                'last_run' => $hasHistory ? LogCleanupRun::query()->where('source', $source)->latest('id')->first()?->toArray() : null,
            ];

            try {
                $state['available'] = $this->available($source);
                if ($state['available']) {
                    $cutoff = CarbonImmutable::now()->subDays($policies[$source]['retention_days']);
                    $tables = $this->tables($source);
                    $state['records'] = array_sum(array_map(fn (array $table): int => $this->connection($source)->table($table['name'])->count(), $tables));
                    $state['eligible_records'] = array_sum(array_map(fn (array $table): int => $this->eligibleQuery($source, $table, $cutoff)->count(), $tables));
                    $state['protected_records'] = match ($source) {
                        'mail' => $state['records'] - $this->eligibleQuery($source, $tables[0])->count(),
                        'laralyze' => $this->connection('laralyze')
                            ->table('laralyze_values')
                            ->whereIn('type', self::LARALYZE_KEPT_VALUES)
                            ->count(),
                        default => 0,
                    };
                }
            } catch (Throwable $exception) {
                report($exception);
                $state['error'] = 'Storage could not be read. Check the configured connection and retry.';
                $state['available'] = false;
            }

            $sources[] = $state;
        }

        return [
            'timezone' => config('app.timezone'),
            'history_available' => $hasHistory,
            'sources' => $sources,
            'recent_runs' => $hasHistory ? LogCleanupRun::query()->latest('id')->limit(12)->get()->toArray() : [],
        ];
    }

    public function queue(string $source, string $mode, ?User $actor = null, bool $scheduled = false): LogCleanupRun
    {
        if (! in_array($source, self::SOURCES, true) || ! in_array($mode, ['prune', 'purge'], true)) {
            throw ValidationException::withMessages(['source' => 'Select a supported log source and cleanup mode.']);
        }

        return Cache::lock('system-log-cleanup:enqueue:'.$source, 15)->block(5, function () use ($source, $mode, $actor, $scheduled): LogCleanupRun {
            if (! $this->available($source) || ! DB::connection()->getSchemaBuilder()->hasTable('log_cleanup_runs')) {
                throw ValidationException::withMessages(['source' => 'Log storage is unavailable. Run migrations and verify its connection first.']);
            }

            if (LogCleanupRun::query()->where('source', $source)->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['source' => 'Cleanup already queued or running for this source.']);
            }

            $now = CarbonImmutable::now();
            $upperIds = [];
            $isolateLaralyzePurge = $source === 'laralyze' && $mode === 'purge';

            if ($source === 'trail') {
                // Trail uses string UUIDv7 primary keys and millisecond timestamps; bound purge
                // by the exact request millisecond plus IDs already present in that millisecond.
                $before = $this->formatTrailTimestamp($now);
                $upperIds['trail_traces_before'] = $before;
                $upperIds['trail_traces_boundary_ids'] = $this->connection('trail')
                    ->table('trail_traces')
                    ->where('created_at', '=', $before)
                    ->pluck('id')
                    ->all();
            } elseif ($isolateLaralyzePurge) {
                $upperIds['laralyze_active_bucket_cutoff'] = $now->getTimestamp();
                $upperIds['laralyze_mutable_isolated'] = true;
            } else {
                foreach ($this->tables($source) as $table) {
                    $upperIds[$table['name']] = $this->connection($source)->table($table['name'])->max($table['id']) ?? 0;
                }
            }

            if ($isolateLaralyzePurge) {
                return $this->queueIsolatedLaralyzePurge($now, $actor, $scheduled, $upperIds);
            }

            $run = LogCleanupRun::query()->create([
                'source' => $source, 'mode' => $mode, 'requested_by' => $actor?->id,
                'scheduled' => $scheduled,
                'cutoff_at' => $mode === 'purge' ? $now : $now->subDays($this->policies()[$source]['retention_days']),
                'upper_ids' => $upperIds,
            ]);

            try {
                if ($actor instanceof User) {
                    activity('system-log-maintenance')->causedBy($actor)
                        ->withProperties(['run_id' => $run->id, 'source' => $source, 'mode' => $mode])
                        ->log('Requested log cleanup');
                }
                CleanSystemLogs::dispatch($run->id, $source);
            } catch (Throwable $exception) {
                $run->update(['status' => 'failed', 'finished_at' => now()]);
                throw $exception;
            }

            return $run;
        });
    }

    /** Process a finite batch. Returns true when no eligible rows remain. */
    public function processBatch(LogCleanupRun $run): bool
    {
        $source = $run->source;
        if (! $this->available($source)) {
            throw new RuntimeException('Log storage is unavailable.');
        }

        if ($source === 'trail') {
            return $this->processTrailBatch($run);
        }

        $deleted = 0;
        $hadCandidates = false;
        $laralyzeIsolated = $source === 'laralyze'
            && $run->mode === 'purge'
            && ($run->upper_ids['laralyze_mutable_isolated'] ?? false) === true;
        $laralyzeActiveCutoff = $source === 'laralyze'
            && $run->mode === 'purge'
            && is_int($run->upper_ids['laralyze_active_bucket_cutoff'] ?? null)
            ? $run->upper_ids['laralyze_active_bucket_cutoff']
            : null;

        foreach ($this->tables($source) as $table) {
            if ($laralyzeIsolated && in_array($table['name'], ['laralyze_values', 'laralyze_ingest'], true)) {
                continue;
            }

            $query = $this->eligibleQuery($source, $table, $run->mode === 'purge' ? null : $run->cutoff_at)
                ->where($table['id'], '<=', $run->upper_ids[$table['name']] ?? 0);

            if ($source === 'laralyze' && $table['name'] === 'laralyze_aggregates' && $laralyzeActiveCutoff !== null) {
                $grammar = $this->connection('laralyze')->getQueryGrammar();
                $bucketCol = $grammar->wrap('bucket');
                $periodCol = $grammar->wrap('period');
                $query->whereRaw("{$bucketCol} <= ? - {$periodCol}", [$laralyzeActiveCutoff]);
            }

            $ids = (clone $query)->orderBy($table['id'])->limit($source === 'mail' ? 50 : 1000)->pluck($table['id']);
            if ($ids->isEmpty()) {
                continue;
            }

            $hadCandidates = true;

            if ($source === 'mail') {
                $this->deleteMailAttachments($ids->all());
            }

            // DELETE (not TRUNCATE) preserves identity sequences and FK cascades.
            $deleted += (clone $query)->whereIn($table['id'], $ids)->delete();
        }

        if ($deleted > 0) {
            $run->increment('deleted_records', $deleted);
        }

        return ! $hadCandidates;
    }

    public function queueDueSchedules(): int
    {
        if (! DB::connection()->getSchemaBuilder()->hasTable('log_cleanup_runs')) {
            return 0;
        }

        $queued = 0;
        foreach ($this->policies() as $source => $policy) {
            if (! $policy['enabled'] || ! $this->cron($policy)->isDue('now', (string) config('app.timezone'))) {
                continue;
            }

            // Durable deduplication survives repeated scheduler ticks and queued jobs.
            if (LogCleanupRun::query()->where('source', $source)->where('scheduled', true)->where('created_at', '>=', now()->startOfMinute())->exists()) {
                continue;
            }

            try {
                $this->queue($source, 'prune', scheduled: true);
                $queued++;
            } catch (ValidationException) {
                // Missing storage or an active cleanup: safely skip this scheduled tick.
            }
        }

        return $queued;
    }

    private function processTrailBatch(LogCleanupRun $run): bool
    {
        $connection = $this->connection('trail');
        $query = $connection->table('trail_traces');

        if ($run->mode === 'purge') {
            $before = is_string($run->upper_ids['trail_traces_before'] ?? null)
                ? $run->upper_ids['trail_traces_before']
                : $this->formatTrailTimestamp($run->cutoff_at);

            if (is_array($run->upper_ids['trail_traces_boundary_ids'] ?? null)) {
                $boundaryIds = array_values(array_filter(
                    $run->upper_ids['trail_traces_boundary_ids'],
                    static fn (mixed $id): bool => is_string($id) && $id !== '',
                ));

                $query->where(static function (Builder $scope) use ($before, $boundaryIds): void {
                    $scope->where('created_at', '<', $before);
                    if ($boundaryIds !== []) {
                        $scope->orWhere(static function (Builder $exact) use ($before, $boundaryIds): void {
                            $exact->where('created_at', '=', $before)
                                ->whereIn('id', $boundaryIds);
                        });
                    }
                });
            } else {
                $query->where('created_at', '<=', $before);
            }
        } else {
            $query->where('created_at', '<', $this->formatTrailTimestamp($run->cutoff_at));
        }

        $ids = $query->orderBy('created_at')->orderBy('id')->limit(500)->pluck('id')->all();
        if ($ids === []) {
            return true;
        }

        $schema = $connection->getSchemaBuilder();
        $childTables = array_values(array_filter(
            self::TRAIL_CHILD_TABLES,
            static fn (string $table): bool => $schema->hasTable($table),
        ));

        /** @var int $deleted */
        $deleted = $connection->transaction(static function () use ($connection, $childTables, $ids): int {
            foreach ($childTables as $childTable) {
                $connection->table($childTable)->whereIn('trace_id', $ids)->delete();
            }

            return $connection->table('trail_traces')->whereIn('id', $ids)->delete();
        });

        if ($deleted > 0) {
            $run->increment('deleted_records', $deleted);
        }

        return false;
    }

    /**
     * Queue a Laralyze purge while isolating mutable active-bucket rows,
     * mutable non-protected value rows, and pre-queue ingest rows synchronously
     * so post-queue requests insert fresh rows instead of upserting into rows
     * slated for worker deletion.
     *
     * @param  array<string, mixed>  $upperIds
     */
    private function queueIsolatedLaralyzePurge(
        CarbonImmutable $now,
        ?User $actor,
        bool $scheduled,
        array $upperIds,
    ): LogCleanupRun {
        $connection = $this->connection('laralyze');
        $tables = $this->tables('laralyze');
        $nowTs = $now->getTimestamp();

        $isolate = function () use ($connection, $tables, $now, $nowTs, $actor, $scheduled, $upperIds): LogCleanupRun {
            foreach ($tables as $table) {
                $upperIds[$table['name']] = $connection->table($table['name'])->max($table['id']) ?? 0;
            }

            $run = LogCleanupRun::query()->create([
                'source' => 'laralyze',
                'mode' => 'purge',
                'requested_by' => $actor?->id,
                'scheduled' => $scheduled,
                'cutoff_at' => $now,
                'upper_ids' => $upperIds,
            ]);

            try {
                $isolatedDeleted = 0;
                $schema = $connection->getSchemaBuilder();

                // 1. Remove pre-queue ingest batches so laralyze:digest cannot merge
                //    pre-queue activity into freshly opened post-queue buckets.
                if ($schema->hasTable('laralyze_ingest') && ($upperIds['laralyze_ingest'] ?? 0) > 0) {
                    $isolatedDeleted += $this->deleteInIdChunks(
                        $connection->table('laralyze_ingest')->where('id', '<=', $upperIds['laralyze_ingest']),
                        'id',
                    );
                }

                // 2. Remove currently active aggregate buckets (bucket + period > now)
                //    so post-queue upserts create brand-new rows instead of incrementing
                //    an existing row that the background purge worker would delete.
                if (($upperIds['laralyze_aggregates'] ?? 0) > 0) {
                    $grammar = $connection->getQueryGrammar();
                    $bucketCol = $grammar->wrap('bucket');
                    $periodCol = $grammar->wrap('period');

                    $isolatedDeleted += $this->deleteInIdChunks(
                        $connection->table('laralyze_aggregates')
                            ->where('id', '<=', $upperIds['laralyze_aggregates'])
                            ->whereRaw("{$bucketCol} > ? - {$periodCol}", [$nowTs]),
                        'id',
                    );
                }

                // 3. Remove mutable non-protected value rows so post-queue upserts by
                //    (type, key_hash) insert new rows rather than reusing a queued ID.
                if (($upperIds['laralyze_values'] ?? 0) > 0) {
                    $isolatedDeleted += $this->deleteInIdChunks(
                        $connection->table('laralyze_values')
                            ->where('id', '<=', $upperIds['laralyze_values'])
                            ->whereNotIn('type', self::LARALYZE_KEPT_VALUES),
                        'id',
                    );
                }

                if ($isolatedDeleted > 0) {
                    $run->increment('deleted_records', $isolatedDeleted);
                }

                if ($actor instanceof User) {
                    activity('system-log-maintenance')->causedBy($actor)
                        ->withProperties(['run_id' => $run->id, 'source' => 'laralyze', 'mode' => 'purge'])
                        ->log('Requested log cleanup');
                }

                CleanSystemLogs::dispatch($run->id, 'laralyze');
            } catch (Throwable $exception) {
                $run->update(['status' => 'failed', 'finished_at' => now()]);
                throw $exception;
            }

            return $run;
        };

        $store = Cache::store()->getStore();
        if ($store instanceof LockProvider) {
            try {
                return $store->lock('laralyze:digest', 60)->block(5, $isolate);
            } catch (LockTimeoutException) {
                throw ValidationException::withMessages([
                    'source' => 'Laralyze digest is currently running. Wait a moment and retry the purge.',
                ]);
            }
        }

        return $isolate();
    }

    private function deleteInIdChunks(Builder $baseQuery, string $idColumn, int $chunkSize = 1000): int
    {
        $deleted = 0;

        while (true) {
            $ids = (clone $baseQuery)->orderBy($idColumn)->limit($chunkSize)->pluck($idColumn);
            if ($ids->isEmpty()) {
                break;
            }

            $deleted += (clone $baseQuery)->whereIn($idColumn, $ids)->delete();
        }

        return $deleted;
    }

    private function formatTrailTimestamp(DateTimeInterface $moment): string
    {
        $timezone = config('app.timezone');

        return CarbonImmutable::instance($moment)
            ->setTimezone(is_string($timezone) && $timezone !== '' ? $timezone : 'UTC')
            ->format('Y-m-d H:i:s.v');
    }

    /** @param array<string, mixed> $policy */
    private function cron(array $policy): CronExpression
    {
        [$hour, $minute] = explode(':', $policy['time']);

        return new CronExpression((int) $minute.' '.(int) $hour.' * * '.($policy['frequency'] === 'weekly' ? '0' : '*'));
    }

    private function available(string $source): bool
    {
        if (($source === 'pulse' && config('pulse.storage.driver') !== 'database')
            || ($source === 'telescope' && config('telescope.driver') !== 'database')
            || ($source === 'laralyze' && config('laralyze.storage.driver', 'database') !== 'database')) {
            return false;
        }

        $schema = $this->connection($source)->getSchemaBuilder();
        foreach ($this->tables($source) as $table) {
            if (! $schema->hasTable($table['name'])) {
                return false;
            }
        }

        // Suppression records and attachment metadata are essential to safe mail cleanup.
        if ($source === 'mail') {
            return $schema->hasTable((string) config('mails.database.tables.events', 'mail_events'))
                && $schema->hasTable((string) config('mails.database.tables.attachments', 'mail_attachments'));
        }

        if ($source === 'trail') {
            return $schema->hasTable('trail_spans');
        }

        return true;
    }

    private function connection(string $source): Connection
    {
        $trailConnection = config('trail.storage.connection');

        return DB::connection(match ($source) {
            'pulse' => config('pulse.storage.database.connection'),
            'telescope' => config('telescope.storage.database.connection'),
            'activity' => (new (config('activitylog.activity_model')))->getConnectionName(),
            'mail' => (new (config('mails.models.mail')))->getConnectionName(),
            'laralyze' => config('laralyze.storage.connection'),
            'trail' => is_string($trailConnection) && $trailConnection !== '' ? $trailConnection : null,
        });
    }

    /** @return list<array{name: string, id: string, date: string}> */
    private function tables(string $source): array
    {
        if ($source === 'laralyze') {
            $tables = [
                ['name' => 'laralyze_aggregates', 'id' => 'id', 'date' => 'bucket'],
                ['name' => 'laralyze_values', 'id' => 'id', 'date' => 'timestamp'],
                ['name' => 'laralyze_executions', 'id' => 'id', 'date' => 'started_at'],
            ];

            $schema = $this->connection('laralyze')->getSchemaBuilder();
            if ($schema->hasTable('laralyze_logs')) {
                $tables[] = ['name' => 'laralyze_logs', 'id' => 'id', 'date' => 'logged_at'];
            }
            if ($schema->hasTable('laralyze_ingest')) {
                $tables[] = ['name' => 'laralyze_ingest', 'id' => 'id', 'date' => 'created_at'];
            }

            return $tables;
        }

        return match ($source) {
            'pulse' => [
                ['name' => 'pulse_entries', 'id' => 'id', 'date' => 'timestamp'],
                ['name' => 'pulse_values', 'id' => 'id', 'date' => 'timestamp'],
                ['name' => 'pulse_aggregates', 'id' => 'id', 'date' => 'bucket'],
            ],
            'telescope' => [['name' => 'telescope_entries', 'id' => 'sequence', 'date' => 'created_at']],
            'mail' => [['name' => (new (config('mails.models.mail')))->getTable(), 'id' => 'id', 'date' => 'created_at']],
            'activity' => [['name' => (new (config('activitylog.activity_model')))->getTable(), 'id' => 'id', 'date' => 'created_at']],
            'trail' => [['name' => 'trail_traces', 'id' => 'id', 'date' => 'created_at']],
        };
    }

    /** @param array{name: string, id: string, date: string} $table */
    private function eligibleQuery(string $source, array $table, ?CarbonImmutable $cutoff = null): Builder
    {
        $query = $this->connection($source)->table($table['name']);
        if ($cutoff !== null) {
            $boundCutoff = match (true) {
                in_array($source, ['pulse', 'laralyze'], true) => $cutoff->getTimestamp(),
                $source === 'trail' => $this->formatTrailTimestamp($cutoff),
                default => $cutoff,
            };

            $query->where($table['date'], '<', $boundCutoff);
        }

        if ($source === 'activity') {
            $query->where(fn (Builder $query) => $query->whereNull('log_name')->orWhere('log_name', '!=', 'system-log-maintenance'));
        }

        if ($source === 'laralyze' && $table['name'] === 'laralyze_values') {
            $query->whereNotIn('type', self::LARALYZE_KEPT_VALUES);
        }

        if ($source === 'mail') {
            $events = (string) config('mails.database.tables.events', 'mail_events');
            $query->whereNotExists(function (Builder $query) use ($events, $table): void {
                $query->selectRaw('1')->from($events)
                    ->whereColumn($events.'.mail_id', $table['name'].'.id')
                    ->whereIn('type', [EventType::HARD_BOUNCED->value, EventType::COMPLAINED->value, EventType::UNSUBSCRIBED->value])
                    ->whereNull('unsuppressed_at');
            });
        }

        return $query;
    }

    /** @param list<int> $mailIds */
    private function deleteMailAttachments(array $mailIds): void
    {
        $table = (string) config('mails.database.tables.attachments', 'mail_attachments');
        $root = mb_trim((string) config('mails.logging.attachments.root', 'mails/attachments'), '/');
        if ($root === '' || str_contains($root, '..') || str_contains($root, '\\')) {
            throw new RuntimeException('Mail attachment root is unsafe for cleanup.');
        }

        foreach ($this->connection('mail')->table($table)->whereIn('mail_id', $mailIds)->cursor() as $attachment) {
            $filename = (string) $attachment->filename;
            if ($filename === '' || $filename === '.' || $filename === '..' || str_contains($filename, '/') || str_contains($filename, '\\')) {
                throw new RuntimeException('Mail attachment filename is unsafe for cleanup.');
            }
            $disk = Storage::disk($attachment->disk);
            $path = $root.'/'.$attachment->id.'/'.$filename;
            if ($disk->exists($path) && ! $disk->delete($path)) {
                throw new RuntimeException('Mail attachment could not be removed.');
            }
        }
    }
}
