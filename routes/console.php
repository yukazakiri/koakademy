<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('class-schedule:retry-notifications', function (App\Services\ClassScheduleChangeNotificationService $service): void {
    $service->dispatchPendingAutomatic();
})->purpose('Retry pending automatic class schedule notifications');

Schedule::command('class-schedule:retry-notifications')->everyMinute()->onOneServer()->withoutOverlapping();

Schedule::command('students:send-class-reminders')->everyFiveMinutes()->onOneServer()->withoutOverlapping();

Schedule::command('pennant:activate-scheduled')->everyFiveMinutes()->onOneServer()->withoutOverlapping();

Schedule::command('events:send-reminders')->everyFiveMinutes()->onOneServer()->withoutOverlapping();

Schedule::command('lms:send-deadline-reminders')->everyThirtyMinutes()->onOneServer()->withoutOverlapping();

Schedule::command('finance:send-tuition-reminders')->dailyAt('08:00')->onOneServer()->withoutOverlapping();

Schedule::command('faculty:send-action-digests')->dailyAt('07:30')->onOneServer()->withoutOverlapping();

// Horizon is not a project dependency (see bootstrap/providers.php); it is only
// present inside the production Docker images. Guard its scheduled snapshot with
// the same package-presence check so non-Docker installs do not invoke an
// undefined Artisan command from schedule:run.
if (class_exists(Laravel\Horizon\Horizon::class)) {
    Schedule::command('horizon:snapshot')
        ->everyFiveMinutes()
        ->withoutOverlapping();
}

Schedule::command('assessment-exports:maintain')
    ->everyTenMinutes()
    ->onOneServer()
    ->withoutOverlapping();

// Replaces the former daily `telescope:prune --hours=24` entry. Which sources run,
// how old a record must be, and the run time are settings the administrator controls
// in System Settings -> Logs & Retention; this command only queues the due runs.
Schedule::command('system-logs:prune-due')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping();

// Enable only after a verified signing cutover; never certify legacy evidence.
$integrityMonitorStart = config('activitylog.integrity_monitor_from_id');
if ($integrityMonitorStart !== null) {
    $firstSignedId = filter_var($integrityMonitorStart, FILTER_VALIDATE_INT);
    if ($firstSignedId !== false && $firstSignedId > 0) {
        Schedule::command('audit:verify-integrity', ['--from-id' => $firstSignedId, '--require-signed' => true])
            ->dailyAt('03:15')
            ->onOneServer()
            ->withoutOverlapping()
            ->onFailure(static fn () => Log::critical('audit.integrity_monitor_failed', ['from_id' => $firstSignedId]));
    } else {
        Log::critical('audit.integrity_monitor_invalid_configuration');
    }
}

Schedule::command('sessions:prune')
    ->daily()
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('notifications:prune')
    ->daily()
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('passport:purge --revoked --expired')
    ->daily()
    ->onOneServer()
    ->withoutOverlapping();

Schedule::call(function (): void {
    $passportConn = Laravel\Passport\Passport::client()->getConnection();
    $clientsTable = Laravel\Passport\Passport::client()->getTable();
    $tokensTable = Laravel\Passport\Passport::token()->getTable();
    $cutoff = now()->subDays(30);

    $passportConn->table($clientsTable)
        ->whereNull('secret')
        ->where('created_at', '<', $cutoff)
        ->whereNotExists(function ($query) use ($clientsTable, $tokensTable): void {
            $query->selectRaw('1')
                ->from($tokensTable)
                ->whereColumn($tokensTable.'.client_id', $clientsTable.'.id')
                ->where($tokensTable.'.revoked', false);
        })
        ->delete();
})
    ->name('mcp-prune-stale-oauth-clients')
    ->daily()
    ->onOneServer()
    ->withoutOverlapping();

if (class_exists(Astro\Trail\Trail::class)) {
    Schedule::command('trail:prune')
        ->daily()
        ->environments(['production'])
        ->onOneServer()
        ->withoutOverlapping();

    Schedule::command('trail:sweep')
        ->everyFiveMinutes()
        ->environments(['production'])
        ->onOneServer()
        ->withoutOverlapping();
}

Schedule::command('migrate:fresh --seed --force')
    ->daily()
    ->environments(['demo'])
    ->withoutOverlapping();
