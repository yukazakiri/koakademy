<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\SendEventReminder;
use App\Models\EventReminder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Dispatches queued SendEventReminder jobs for pending event reminders whose scheduled time has arrived.
 */
final class SendDueEventRemindersCommand extends Command
{
    protected $signature = 'events:send-reminders';

    protected $description = 'Dispatch due pending event reminders via SendEventReminder';

    public function handle(): int
    {
        if (! Schema::hasTable('event_reminders')) {
            return self::SUCCESS;
        }

        $dueReminders = EventReminder::query()
            ->where('status', 'pending')
            ->where('scheduled_at', '<=', now())
            ->with(['event', 'user'])
            ->limit(200)
            ->get();

        $dispatched = 0;
        foreach ($dueReminders as $reminder) {
            $lockKey = "koakademy:event_reminder:dispatched:{$reminder->id}";
            if (! Cache::add($lockKey, true, now()->addMinutes(30))) {
                continue;
            }

            SendEventReminder::dispatch($reminder);
            $dispatched++;
        }

        $this->info("Dispatched {$dispatched} due event reminder(s).");

        return self::SUCCESS;
    }
}
