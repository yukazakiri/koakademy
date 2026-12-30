<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Audit\AuditIntegrity;
use Illuminate\Console\Command;
use Override;
use Spatie\Activitylog\Models\Activity;

final class VerifyAuditIntegrity extends Command
{
    #[Override]
    protected $signature = 'audit:verify-integrity {--from-id=1 : First event ID to check} {--to-id= : Last event ID to check (defaults to current maximum)} {--require-signed : Fail if any selected event is unsigned}';

    #[Override]
    protected $description = 'Verify audit event signatures without changing the log or printing private evidence.';

    public function handle(): int
    {
        if (! AuditIntegrity::configured()) {
            $this->error('Configure a dedicated audit integrity key of at least 32 characters.');

            return self::FAILURE;
        }

        $fromId = filter_var($this->option('from-id'), FILTER_VALIDATE_INT);
        if ($fromId === false || $fromId < 1) {
            $this->error('The first event ID must be a positive integer.');

            return self::FAILURE;
        }

        $toOption = $this->option('to-id');
        $toId = $toOption === null ? (int) Activity::query()->max('id') : filter_var($toOption, FILTER_VALIDATE_INT);
        if ($toId === false || ($toOption !== null && $toId < $fromId)) {
            $this->error('The last event ID must be at least the first event ID.');

            return self::FAILURE;
        }

        $counts = ['verified' => 0, 'unsigned' => 0, 'invalid' => 0, 'unverifiable' => 0];
        Activity::query()->whereBetween('id', [$fromId, $toId])->chunkById(250, function ($events) use (&$counts): void {
            foreach ($events as $event) {
                $status = AuditIntegrity::status($event);
                $counts[$status]++;
                if (in_array($status, ['invalid', 'unverifiable'], true)) {
                    $this->error("Audit event {$event->id}: {$status}");
                }
            }
        });

        $this->line(json_encode(['from_id' => $fromId, 'to_id' => $toId, ...$counts], JSON_THROW_ON_ERROR));
        if ($this->option('require-signed') && array_sum($counts) === 0) {
            $this->error('No evidence exists in the selected signed range.');

            return self::FAILURE;
        }

        return $counts['invalid'] > 0 || $counts['unverifiable'] > 0 || ($this->option('require-signed') && $counts['unsigned'] > 0)
            ? self::FAILURE
            : self::SUCCESS;
    }
}
