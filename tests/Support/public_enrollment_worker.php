<?php

declare(strict_types=1);

use App\Models\School;
use App\Services\TenantContext;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Runs one public enrollment POST /enrollment request in an isolated PHP process
 * so concurrency tests exercise genuinely independent database connections.
 */
$root = dirname(__DIR__, 2);

require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$httpKernel = $app->make(HttpKernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$payload = json_decode((string) ($argv[1] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);

$database = (string) ($payload['database'] ?? '');
if ($database !== '') {
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => $database,
        'database.connections.sqlite.busy_timeout' => 15000,
        'database.connections.sqlite.journal_mode' => 'WAL',
        'database.connections.sqlite.synchronous' => 'NORMAL',
        'mail.default' => 'array',
        'cache.default' => 'array',
        'session.driver' => 'array',
        'queue.default' => 'sync',
    ]);
    DB::purge('sqlite');
}

if (isset($payload['school_id']) && is_int($payload['school_id'])) {
    $school = School::query()->find($payload['school_id']);
    if ($school instanceof School) {
        app(TenantContext::class)->setCurrentSchool($school);
    }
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
    $request = Request::create(
        uri: '/enrollment',
        method: 'POST',
        parameters: (array) ($payload['form'] ?? []),
        server: ['REMOTE_ADDR' => (string) ($payload['ip'] ?? '127.0.0.1')],
    );

    $response = $httpKernel->handle($request);
    $session = $request->hasSession() ? $request->session() : null;
    $flash = $session ? $session->get('flash', []) : [];
    $errors = $session && $session->has('errors') ? $session->get('errors')->toArray() : [];

    $httpKernel->terminate($request, $response);

    $result = [
        'ok' => true,
        'status' => $response->getStatusCode(),
        'flash' => $flash,
        'errors' => $errors,
    ];
} catch (Throwable $exception) {
    $result = [
        'ok' => false,
        'error' => $exception::class,
        'message' => $exception->getMessage(),
    ];
}

file_put_contents($resultFile, json_encode($result, JSON_THROW_ON_ERROR));
