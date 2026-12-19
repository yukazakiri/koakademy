<?php

declare(strict_types=1);

use App\Models\EnrollmentClassWaitlist;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\EnrollmentWaitlistService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

/**
 * Runs one waitlist operation in its own process so concurrency tests can use
 * genuinely independent database connections.
 *
 * Usage: php tests/Support/waitlist_worker.php '<json payload>'
 * The payload provides the database path, a ready file, a start file and a
 * result file. The worker reports ready, waits for the start signal, runs the
 * operation and writes a JSON result.
 */
$root = dirname(__DIR__, 2);

require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$payload = json_decode((string) ($argv[1] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);

$database = (string) ($payload['database'] ?? '');
if ($database !== '') {
    config([
        'database.connections.sqlite.database' => $database,
        'database.connections.sqlite.busy_timeout' => 15000,
        'database.connections.sqlite.journal_mode' => 'WAL',
        'database.connections.sqlite.synchronous' => 'NORMAL',
    ]);
    DB::purge('sqlite');
}

$readyFile = (string) $payload['ready_file'];
$startFile = (string) $payload['start_file'];
$resultFile = (string) $payload['result_file'];

file_put_contents($readyFile, 'ready');

$deadline = microtime(true) + 30;
while (! file_exists($startFile)) {
    if (microtime(true) >= $deadline) {
        file_put_contents($resultFile, json_encode([
            'ok' => false,
            'error' => RuntimeException::class,
            'message' => 'Timed out waiting for the concurrency test start signal.',
        ], JSON_THROW_ON_ERROR));

        exit(1);
    }

    usleep(5_000);
}

try {
    $service = app(EnrollmentWaitlistService::class);
    $actor = User::query()->findOrFail((int) $payload['actor_id']);

    $result = match ((string) $payload['operation']) {
        'add' => (function () use ($service, $actor, $payload): array {
            $subjectEnrollment = SubjectEnrollment::query()->findOrFail((int) $payload['subject_enrollment_id']);
            $entry = $service->addToWaitlist($subjectEnrollment, $actor);

            return [
                'ok' => true,
                'id' => (int) $entry->id,
                'position' => (int) $entry->position,
                'status' => $entry->status,
            ];
        })(),
        'promote' => (function () use ($service, $actor, $payload): array {
            $entry = EnrollmentClassWaitlist::query()->findOrFail((int) $payload['waitlist_id']);
            $updated = $service->promoteWaitlist(
                $entry,
                $actor,
                isset($payload['target_class_id']) ? (int) $payload['target_class_id'] : null,
            );

            return [
                'ok' => true,
                'id' => (int) $updated->id,
                'status' => $updated->status,
            ];
        })(),
        default => throw new InvalidArgumentException('Unknown waitlist worker operation.'),
    };
} catch (Throwable $exception) {
    $result = [
        'ok' => false,
        'error' => $exception::class,
        'message' => $exception->getMessage(),
    ];
}

file_put_contents($resultFile, json_encode($result, JSON_THROW_ON_ERROR));
