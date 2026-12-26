<?php

declare(strict_types=1);

use App\Enums\StudentType;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\Auth\SignupOtpService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    Cache::flush();
});

/**
 * Create an isolated shared cache workspace and worker script for real OS concurrency tests.
 *
 * @return array{dir: string, worker: string, driver: string, path: string, cleanup: Closure(): void}
 */
function createSharedOtpCacheEnv(string $driver): array
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'koakademy-otp-'.bin2hex(random_bytes(8));
    if (! mkdir($dir, 0777, true) && ! is_dir($dir)) {
        throw new RuntimeException('Unable to create temporary OTP concurrency test directory.');
    }

    $path = $driver === 'database'
        ? $dir.DIRECTORY_SEPARATOR.'cache.sqlite'
        : $dir.DIRECTORY_SEPARATOR.'files';

    if ($driver === 'database') {
        $pdo = new PDO('sqlite:'.$path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec('PRAGMA busy_timeout = 5000;');
        $pdo->exec('CREATE TABLE IF NOT EXISTS cache (key TEXT PRIMARY KEY, value TEXT NOT NULL, expiration INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS cache_locks (key TEXT PRIMARY KEY, owner TEXT NOT NULL, expiration INTEGER NOT NULL)');
        $pdo = null;
    } else {
        mkdir($path, 0777, true);
    }

    $worker = $dir.DIRECTORY_SEPARATOR.'worker.php';
    $autoload = var_export(base_path('vendor/autoload.php'), true);
    $bootstrap = var_export(base_path('bootstrap/app.php'), true);

    file_put_contents($worker, <<<PHP
<?php
declare(strict_types=1);

require {$autoload};

\$payload = json_decode(\$argv[1], true, 512, JSON_THROW_ON_ERROR);
\$app = require {$bootstrap};
\$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();

\$app['config']->set('app.key', \$payload['app_key']);
\$app['config']->set('cache.prefix', \$payload['cache_prefix']);
\$app['config']->set('security.otp_max_attempts', \$payload['max_attempts']);

if (\$payload['driver'] === 'database') {
    \$app['config']->set('database.connections.otp_shared_cache', [
        'driver' => 'sqlite',
        'database' => \$payload['path'],
        'prefix' => '',
        'foreign_key_constraints' => false,
        'busy_timeout' => 5000,
        'journal_mode' => 'WAL',
        'synchronous' => 'NORMAL',
    ]);
    \$app['config']->set('cache.stores.otp_shared', [
        'driver' => 'database',
        'connection' => 'otp_shared_cache',
        'table' => 'cache',
        'lock_connection' => 'otp_shared_cache',
        'lock_table' => 'cache_locks',
    ]);
} else {
    \$app['config']->set('cache.stores.otp_shared', [
        'driver' => 'file',
        'path' => \$payload['path'],
        'lock_path' => \$payload['path'],
    ]);
}

\$app['config']->set('cache.default', 'otp_shared');
\$app['cache']->forgetDriver('otp_shared');
\$app['cache']->setDefaultDriver('otp_shared');

file_put_contents(\$payload['ready_file'], '1');
\$deadline = microtime(true) + 20.0;
while (! file_exists(\$payload['go_file'])) {
    if (microtime(true) > \$deadline) {
        fwrite(STDERR, 'Barrier timeout');
        exit(2);
    }
    usleep(2000);
}

\$service = \$app->make(App\\Services\\Auth\\SignupOtpService::class);
\$result = match (\$payload['action']) {
    'issue' => ['challenge_id' => \$service->issue(\$payload['email'], \$payload['code'])],
    'verify' => \$service->verifyWithStatus(
        \$payload['email'],
        \$payload['code'],
        consume: false,
        expectedChallengeId: \$payload['expected_challenge_id'] ?? null,
    ),
    'consume' => \$service->verifyWithStatus(
        \$payload['email'],
        \$payload['code'],
        consume: true,
        expectedChallengeId: \$payload['expected_challenge_id'] ?? null,
    ),
    'status' => [
        'attempts' => \$service->attempts(\$payload['email']),
        'exhausted' => \$service->exhausted(\$payload['email']),
    ],
    default => throw new InvalidArgumentException('Unknown worker action.'),
};

echo json_encode(\$result, JSON_THROW_ON_ERROR);
PHP);

    $cleanup = static function () use ($dir): void {
        if (! is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($dir);
    };

    return [
        'dir' => $dir,
        'worker' => $worker,
        'driver' => $driver,
        'path' => $path,
        'cleanup' => $cleanup,
    ];
}

/**
 * Run a single action against the isolated shared cache store.
 *
 * @param  array{dir: string, worker: string, driver: string, path: string}  $env
 * @param  array<string, mixed>  $spec
 * @return array<string, mixed>
 */
function runSharedOtpWorker(array $env, array $spec): array
{
    $readyFile = $env['dir'].DIRECTORY_SEPARATOR.'ready-single-'.bin2hex(random_bytes(4));
    $goFile = $env['dir'].DIRECTORY_SEPARATOR.'go-single-'.bin2hex(random_bytes(4));
    file_put_contents($goFile, '1');

    $payload = array_merge($spec, [
        'driver' => $env['driver'],
        'path' => $env['path'],
        'app_key' => (string) config('app.key'),
        'cache_prefix' => (string) config('cache.prefix'),
        'max_attempts' => 5,
        'ready_file' => $readyFile,
        'go_file' => $goFile,
    ]);

    $process = new Process([
        PHP_BINARY,
        '-d',
        'opcache.enable_cli=0',
        $env['worker'],
        json_encode($payload, JSON_THROW_ON_ERROR),
    ], base_path(), ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array'], null, 30.0);

    $process->mustRun();

    return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * Spawn multiple worker processes released simultaneously via a ready/go barrier.
 *
 * @param  array{dir: string, worker: string, driver: string, path: string}  $env
 * @param  array<int, array<string, mixed>>  $specs
 * @return array<int, array<string, mixed>>
 */
function runParallelSharedOtpWorkers(array $env, array $specs): array
{
    $goFile = $env['dir'].DIRECTORY_SEPARATOR.'go-'.bin2hex(random_bytes(4));
    $readyFiles = [];
    $processes = [];

    foreach ($specs as $index => $spec) {
        $readyFile = $env['dir'].DIRECTORY_SEPARATOR.'ready-'.$index.'-'.bin2hex(random_bytes(4));
        $readyFiles[] = $readyFile;

        $payload = array_merge($spec, [
            'driver' => $env['driver'],
            'path' => $env['path'],
            'app_key' => (string) config('app.key'),
            'cache_prefix' => (string) config('cache.prefix'),
            'max_attempts' => 5,
            'ready_file' => $readyFile,
            'go_file' => $goFile,
        ]);

        $process = new Process([
            PHP_BINARY,
            '-d',
            'opcache.enable_cli=0',
            $env['worker'],
            json_encode($payload, JSON_THROW_ON_ERROR),
        ], base_path(), ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array'], null, 30.0);

        $process->start();
        $processes[] = $process;
    }

    $deadline = microtime(true) + 20.0;
    while (true) {
        $allReady = true;
        foreach ($readyFiles as $readyFile) {
            if (! file_exists($readyFile)) {
                $allReady = false;
                break;
            }
        }

        if ($allReady) {
            break;
        }

        foreach ($processes as $process) {
            if (! $process->isRunning() && ! $process->isSuccessful()) {
                throw new RuntimeException('Worker exited early: '.$process->getErrorOutput().$process->getOutput());
            }
        }

        if (microtime(true) > $deadline) {
            foreach ($processes as $process) {
                $process->stop(0);
            }
            throw new RuntimeException('Timed out waiting for parallel OTP workers to reach barrier.');
        }

        usleep(5000);
    }

    file_put_contents($goFile, '1');

    $results = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
        $results[] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    return $results;
}

it('enforces the five-attempt limit across concurrent wrong guesses on a shared cache store', function (string $driver): void {
    $env = createSharedOtpCacheEnv($driver);

    try {
        $email = 'concurrent.limit@example.com';
        runSharedOtpWorker($env, ['action' => 'issue', 'email' => $email, 'code' => '123456']);

        $specs = [];
        for ($i = 1; $i <= 8; $i++) {
            $specs[] = [
                'action' => 'verify',
                'email' => $email,
                'code' => sprintf('00000%d', $i),
            ];
        }

        $results = runParallelSharedOtpWorkers($env, $specs);

        foreach ($results as $result) {
            expect($result['verified'])->toBeFalse();
        }

        $status = runSharedOtpWorker($env, ['action' => 'status', 'email' => $email]);
        expect($status['attempts'])->toBe(5)
            ->and($status['exhausted'])->toBeTrue();

        $afterLock = runSharedOtpWorker($env, ['action' => 'verify', 'email' => $email, 'code' => '123456']);
        expect($afterLock['verified'])->toBeFalse()
            ->and($afterLock['exhausted'])->toBeTrue();
    } finally {
        ($env['cleanup'])();
    }
})->with(['database', 'file']);

it('allows exactly one concurrent consumer to redeem a valid OTP', function (string $driver): void {
    $env = createSharedOtpCacheEnv($driver);

    try {
        $email = 'concurrent.consume@example.com';
        runSharedOtpWorker($env, ['action' => 'issue', 'email' => $email, 'code' => '654321']);

        $specs = array_fill(0, 6, [
            'action' => 'consume',
            'email' => $email,
            'code' => '654321',
        ]);

        $results = runParallelSharedOtpWorkers($env, $specs);
        $successCount = count(array_filter($results, static fn (array $r): bool => $r['verified'] === true));

        expect($successCount)->toBe(1);

        $replay = runSharedOtpWorker($env, ['action' => 'consume', 'email' => $email, 'code' => '654321']);
        expect($replay['verified'])->toBeFalse()
            ->and($replay['exhausted'])->toBeFalse();
    } finally {
        ($env['cleanup'])();
    }
})->with(['database', 'file']);

it('prevents stale concurrent attempts from affecting or restoring over a reissued challenge', function (string $driver): void {
    $env = createSharedOtpCacheEnv($driver);

    try {
        $email = 'concurrent.reissue@example.com';
        $issuedA = runSharedOtpWorker($env, ['action' => 'issue', 'email' => $email, 'code' => '111111']);
        $challengeA = $issuedA['challenge_id'];

        $specs = [
            ['action' => 'issue', 'email' => $email, 'code' => '222222'],
        ];
        for ($i = 1; $i <= 5; $i++) {
            $specs[] = [
                'action' => 'verify',
                'email' => $email,
                'code' => sprintf('99999%d', $i),
                'expected_challenge_id' => $challengeA,
            ];
        }

        $results = runParallelSharedOtpWorkers($env, $specs);

        foreach ($results as $index => $result) {
            if ($index === 0) {
                expect($result['challenge_id'])->not->toBe($challengeA);
            } else {
                expect($result['verified'])->toBeFalse();
            }
        }

        // Regardless of whether stale guesses ran before or after reissue,
        // the old code is invalid and the replacement challenge stays intact.
        $oldCodeCheck = runSharedOtpWorker($env, ['action' => 'verify', 'email' => $email, 'code' => '111111']);
        $status = runSharedOtpWorker($env, ['action' => 'status', 'email' => $email]);
        $newCodeCheck = runSharedOtpWorker($env, ['action' => 'verify', 'email' => $email, 'code' => '222222']);

        expect($oldCodeCheck['verified'])->toBeFalse()
            ->and($status['exhausted'])->toBeFalse()
            ->and($newCodeCheck['verified'])->toBeTrue();
    } finally {
        ($env['cleanup'])();
    }
})->with(['database', 'file']);

it('never lets a stale challenge ID restore, consume, unlock, or delete a replacement challenge', function (): void {
    $service = app(SignupOtpService::class);
    $email = 'stale.challenge@example.com';

    $challengeA = $service->issue($email, '111111');
    for ($i = 0; $i < 5; $i++) {
        $service->verify($email, 'WRONG'.$i);
    }
    expect($service->exhausted($email))->toBeTrue();

    $challengeB = $service->issue($email, '222222');
    expect($challengeB)->not->toBe($challengeA)
        ->and($service->exhausted($email))->toBeFalse()
        ->and($service->attempts($email))->toBe(0);

    // Stale attempts carrying challenge A cannot alter challenge B.
    expect($service->verify($email, '111111', $challengeA))->toBeFalse()
        ->and($service->verify($email, 'WRONG', $challengeA))->toBeFalse()
        ->and($service->consume($email, '222222', $challengeA))->toBeFalse()
        ->and($service->forget($email, $challengeA))->toBeFalse()
        ->and($service->attempts($email))->toBe(0)
        ->and($service->exhausted($email))->toBeFalse()
        ->and($service->verify($email, '222222', $challengeB))->toBeTrue();

    // Once challenge B is exhausted, stale challenge A still cannot unlock or remove it.
    for ($i = 0; $i < 5; $i++) {
        $service->verify($email, 'BAD'.$i, $challengeB);
    }
    expect($service->exhausted($email))->toBeTrue()
        ->and($service->verify($email, '222222', $challengeA))->toBeFalse()
        ->and($service->forget($email, $challengeA))->toBeFalse()
        ->and($service->exhausted($email))->toBeTrue();
});

it('preserves challenge expiry across failed attempts', function (): void {
    $service = app(SignupOtpService::class);
    $email = 'expiry.otp@example.com';

    $service->issue($email, '445566');

    $this->travel(550)->seconds();
    for ($i = 0; $i < 3; $i++) {
        expect($service->verify($email, '00000'.$i))->toBeFalse();
    }

    expect($service->attempts($email))->toBe(3)
        ->and($service->verify($email, '445566'))->toBeTrue();

    // 51 seconds later is 601s after issue (even though only 51s after the failed guesses).
    $this->travel(51)->seconds();

    expect($service->verify($email, '445566'))->toBeFalse()
        ->and($service->exhausted($email))->toBeFalse()
        ->and($service->attempts($email))->toBe(0)
        ->and(Cache::get('signup_otp_expiry.otp@example.com'))->toBeNull();
});

it('stores OTP codes hashed and normalizes email casing and whitespace', function (): void {
    $service = app(SignupOtpService::class);

    $challengeId = $service->issue('  Mixed.Case@Example.COM  ', '654321');
    $stored = Cache::get('signup_otp_mixed.case@example.com');

    expect($stored)->toBeArray()
        ->and($stored['challenge_id'] ?? null)->toBe($challengeId)
        ->and($stored)->toHaveKey('code_hash')
        ->and($stored)->not->toHaveKey('code')
        ->and(json_encode($stored))->not->toContain('654321')
        ->and($service->consume('mixed.case@example.com', '654321'))->toBeTrue()
        ->and(Cache::get('signup_otp_mixed.case@example.com'))->toBeNull();
});

it('upgrades legacy plain-string OTP entries to hashed counted challenges', function (): void {
    $service = app(SignupOtpService::class);
    $email = 'legacy.otp@example.com';

    Cache::put('signup_otp_'.$email, 'LEG123', 600);

    expect($service->verify($email, 'WRONG'))->toBeFalse()
        ->and($service->attempts($email))->toBe(1);

    $upgraded = Cache::get('signup_otp_'.$email);
    expect($upgraded)->toBeArray()
        ->and($upgraded)->toHaveKey('code_hash')
        ->and($upgraded)->not->toHaveKey('code')
        ->and(json_encode($upgraded))->not->toContain('LEG123');

    for ($i = 0; $i < 4; $i++) {
        expect($service->verify($email, 'WRONG'))->toBeFalse();
    }

    expect($service->exhausted($email))->toBeTrue()
        ->and($service->verify($email, 'LEG123'))->toBeFalse();
});

it('upgrades a legacy plain-string entry on verify so challenge-scoped forget removes it', function (): void {
    $service = app(SignupOtpService::class);
    $email = 'legacy.verify@example.com';

    Cache::put('signup_otp_'.$email, 'LEG999', 600);

    $result = $service->verifyWithStatus($email, 'LEG999');

    expect($result['verified'])->toBeTrue()
        ->and($result['challenge_id'])->toBeString()->not->toBe('')
        ->and($service->forget($email, $result['challenge_id']))->toBeTrue()
        ->and(Cache::get('signup_otp_'.$email))->toBeNull();
});

it('fails closed and discards malformed or tampered cache payloads', function (mixed $payload): void {
    $service = app(SignupOtpService::class);
    $email = 'tampered.otp@example.com';

    Cache::put('signup_otp_'.$email, $payload, 600);

    expect($service->verify($email, '123456'))->toBeFalse()
        ->and($service->exhausted($email))->toBeFalse()
        ->and(Cache::get('signup_otp_'.$email))->toBeNull();
})->with([
    'empty string' => [''],
    'integer' => [123456],
    'missing metadata' => [['code' => '123456']],
    'empty code_hash' => [['code_hash' => '', 'challenge_id' => 'abc', 'attempts' => 0, 'locked' => false, 'expires_at' => time() + 600]],
    'code_hash with plaintext fallback' => [['code_hash' => str_repeat('a', 64), 'code' => '123456', 'challenge_id' => 'abc', 'attempts' => 0, 'locked' => false, 'expires_at' => time() + 600]],
    'truncated code_hash' => [['code_hash' => 'deadbeef', 'challenge_id' => 'abc', 'attempts' => 0, 'locked' => false, 'expires_at' => time() + 600]],
    'negative attempts' => [['code_hash' => str_repeat('a', 64), 'challenge_id' => 'abc', 'attempts' => -1, 'locked' => false, 'expires_at' => time() + 600]],
    'string attempts' => [['code_hash' => str_repeat('a', 64), 'challenge_id' => 'abc', 'attempts' => '0', 'locked' => false, 'expires_at' => time() + 600]],
    'string locked flag' => [['code_hash' => str_repeat('a', 64), 'challenge_id' => 'abc', 'attempts' => 0, 'locked' => 'false', 'expires_at' => time() + 600]],
    'missing expires_at' => [['code_hash' => str_repeat('a', 64), 'challenge_id' => 'abc', 'attempts' => 0, 'locked' => false]],
]);

it('fails closed on null and failover cache stores that cannot guarantee single-store locks', function (string $store): void {
    Config::set('cache.stores.failover_test', [
        'driver' => 'failover',
        'stores' => ['array'],
    ]);
    Config::set('cache.default', $store);
    Cache::setDefaultDriver($store);

    $service = app(SignupOtpService::class);

    expect(fn () => $service->issue('store.test@example.com', '123456'))->toThrow(LogicException::class)
        ->and(fn () => $service->verify('store.test@example.com', '123456'))->toThrow(LogicException::class)
        ->and(fn () => $service->consume('store.test@example.com', '123456'))->toThrow(LogicException::class);
})->with([
    'null store' => 'null',
    'failover store' => 'failover_test',
]);

it('prevents unlocked stale wrong guesses from restoring an old code when racing with reissue', function (string $driver): void {
    $env = createSharedOtpCacheEnv($driver);

    try {
        $email = 'concurrent.reissue.unlocked@example.com';
        runSharedOtpWorker($env, ['action' => 'issue', 'email' => $email, 'code' => '111111']);

        $specs = [
            ['action' => 'issue', 'email' => $email, 'code' => '222222'],
        ];
        for ($i = 1; $i <= 5; $i++) {
            $specs[] = [
                'action' => 'verify',
                'email' => $email,
                'code' => '111111',
            ];
        }

        runParallelSharedOtpWorkers($env, $specs);

        // Whether each '111111' guess arrived before or after reissue:
        // - If after reissue, it counts against challenge B and fails (never restores '111111').
        // - If before reissue, it matches A and is overwritten by B with attempts = 0.
        $status = runSharedOtpWorker($env, ['action' => 'status', 'email' => $email]);
        expect($status['attempts'])->toBeLessThanOrEqual(5);

        $oldCodeAfter = runSharedOtpWorker($env, ['action' => 'verify', 'email' => $email, 'code' => '111111']);
        expect($oldCodeAfter['verified'])->toBeFalse();
    } finally {
        ($env['cleanup'])();
    }
})->with(['database', 'file']);

it('handles lock timeout cleanly on web and API signup and OTP send endpoints', function (): void {
    $school = School::factory()->create();
    $course = Course::factory()->create(['school_id' => $school->id]);
    Student::factory()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'email' => 'locked.student@example.com',
        'student_id' => 'LOCK-001',
        'student_type' => StudentType::College,
        'course_id' => $course->id,
        'status' => 'enrolled',
    ]);

    Cache::extend('timing_out_lock', static function () {
        $store = new class extends ArrayStore implements LockProvider
        {
            public function lock($name, $seconds = 0, $owner = null): Lock
            {
                return new class implements Lock
                {
                    public function get($callback = null): bool
                    {
                        return false;
                    }

                    public function block($seconds, $callback = null): mixed
                    {
                        throw new LockTimeoutException;
                    }

                    public function release(): bool
                    {
                        return false;
                    }

                    public function owner(): string
                    {
                        return 'timeout';
                    }

                    public function forceRelease(): void {}
                };
            }
        };

        return Cache::repository($store);
    });

    Config::set('cache.stores.timeout_test', ['driver' => 'timing_out_lock']);
    Config::set('cache.default', 'timeout_test');
    Cache::setDefaultDriver('timeout_test');

    $this->post(route('signup'), [
        'name' => 'Locked Student',
        'email' => 'locked.student@example.com',
        'password' => 'StrongPass!1234',
        'password_confirmation' => 'StrongPass!1234',
        'user_type' => 'student',
        'student_id' => 'LOCK-001',
        'otp' => '123456',
    ])->assertSessionHasErrors('otp');

    $this->postJson('/api/v1/auth/signup', [
        'name' => 'Locked Student',
        'email' => 'locked.student@example.com',
        'password' => 'StrongPass!1234',
        'password_confirmation' => 'StrongPass!1234',
        'user_type' => 'student',
        'student_id' => 'LOCK-001',
        'otp' => '123456',
    ])->assertTooManyRequests();

    $this->postJson(route('signup.send-otp'), [
        'email' => 'locked.student@example.com',
        'user_type' => 'student',
        'student_id' => 'LOCK-001',
    ])->assertTooManyRequests();

    $this->postJson('/api/v1/auth/signup/send-otp', [
        'email' => 'locked.student@example.com',
        'user_type' => 'student',
        'student_id' => 'LOCK-001',
    ])->assertTooManyRequests();

    $this->assertDatabaseMissing('users', ['email' => 'locked.student@example.com']);
});

it('preserves valid OTP on student ID typo, consumes it on web signup success, and rejects replay', function (): void {
    $school = School::factory()->create();
    $course = Course::factory()->create(['school_id' => $school->id]);
    Student::factory()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'email' => 'retry.student@example.com',
        'student_id' => 'REAL-123',
        'student_type' => StudentType::College,
        'course_id' => $course->id,
        'status' => 'enrolled',
    ]);

    app(SignupOtpService::class)->issue('retry.student@example.com', '789012');

    // Typoed student ID fails without burning the OTP.
    $this->post(route('signup'), [
        'name' => 'Retry Student',
        'email' => 'retry.student@example.com',
        'password' => 'StrongPass!1234',
        'password_confirmation' => 'StrongPass!1234',
        'user_type' => 'student',
        'student_id' => 'WRONG-999',
        'otp' => '789012',
    ])->assertSessionHasErrors('student_id');

    // Corrected submission succeeds and clears the challenge.
    $this->post(route('signup'), [
        'name' => 'Retry Student',
        'email' => 'retry.student@example.com',
        'password' => 'StrongPass!1234',
        'password_confirmation' => 'StrongPass!1234',
        'user_type' => 'student',
        'student_id' => 'REAL-123',
        'otp' => '789012',
    ])->assertRedirect('/student/dashboard');

    expect(Cache::get('signup_otp_retry.student@example.com'))->toBeNull()
        ->and(User::query()->where('email', 'retry.student@example.com')->count())->toBe(1);

    auth()->logout();

    // Replay with the same OTP is refused.
    $this->post(route('signup'), [
        'name' => 'Retry Student',
        'email' => 'retry.student@example.com',
        'password' => 'StrongPass!1234',
        'password_confirmation' => 'StrongPass!1234',
        'user_type' => 'student',
        'student_id' => 'REAL-123',
        'otp' => '789012',
    ])->assertSessionHasErrors('email');

    expect(User::query()->where('email', 'retry.student@example.com')->count())->toBe(1);
});

it('consumes OTP on API signup success and rejects replay', function (): void {
    $school = School::factory()->create();
    $course = Course::factory()->create(['school_id' => $school->id]);
    Student::factory()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'email' => 'api.once@example.com',
        'student_id' => 'API-ONCE-1',
        'student_type' => StudentType::College,
        'course_id' => $course->id,
        'status' => 'enrolled',
    ]);

    app(SignupOtpService::class)->issue('api.once@example.com', '314159');

    $payload = [
        'name' => 'API Once Student',
        'email' => 'api.once@example.com',
        'password' => 'StrongPass!1234',
        'password_confirmation' => 'StrongPass!1234',
        'user_type' => 'student',
        'student_id' => 'API-ONCE-1',
        'otp' => '314159',
    ];

    $this->postJson('/api/v1/auth/signup', $payload)->assertCreated();
    expect(Cache::get('signup_otp_api.once@example.com'))->toBeNull();

    $this->postJson('/api/v1/auth/signup', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');

    expect(User::query()->where('email', 'api.once@example.com')->count())->toBe(1);
});

it('preserves signup send-otp and signup-attempt rate limits on web and API endpoints', function (): void {
    Mail::fake();

    $school = School::factory()->create();
    Faculty::factory()->create([
        'school_id' => $school->id,
        'email' => 'ratelimit.faculty@example.com',
        'faculty_id_number' => 'FAC-RL-1',
    ]);

    for ($i = 0; $i < 5; $i++) {
        $this->postJson(route('signup.send-otp'), [
            'email' => 'ratelimit.faculty@example.com',
            'user_type' => 'faculty',
            'faculty_id_number' => 'FAC-RL-1',
        ])->assertOk();
    }

    $this->postJson(route('signup.send-otp'), [
        'email' => 'ratelimit.faculty@example.com',
        'user_type' => 'faculty',
        'faculty_id_number' => 'FAC-RL-1',
    ])->assertTooManyRequests();

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Rate Limited',
            'email' => 'ratelimit.attempt@example.com',
            'password' => 'StrongPass!1234',
            'password_confirmation' => 'StrongPass!1234',
            'faculty_id_number' => 'FAC-RL-2',
            'otp' => '000000',
        ])->assertUnprocessable();
    }

    $this->postJson('/api/v1/auth/signup', [
        'name' => 'Rate Limited',
        'email' => 'ratelimit.attempt@example.com',
        'password' => 'StrongPass!1234',
        'password_confirmation' => 'StrongPass!1234',
        'faculty_id_number' => 'FAC-RL-2',
        'otp' => '000000',
    ])->assertTooManyRequests();
});
