<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

final class ApplyWaitlistMaintenance extends Command
{
    protected $signature = 'enrollment:apply-waitlist-maintenance
        {--confirm-writers-drained : Confirm that web, queue, schedulers and integrations cannot write}
        {--confirm-backup-verified : Confirm that the final PostgreSQL backup was restored and checked}';

    protected $description = 'Apply release migrations during a verified enrollment maintenance window';

    public function handle(): int
    {
        if (! $this->option('confirm-writers-drained') || ! $this->option('confirm-backup-verified')) {
            $this->error('Stop all old enrollment writers and verify a restore of the final database backup before confirming both conditions.');

            return self::FAILURE;
        }

        $key = 'app.maintenance.waitlist_writers_drained';
        $original = config($key);
        config([$key => true]);

        try {
            return $this->call('app:migrate-locked');
        } finally {
            config([$key => $original]);
        }
    }
}
