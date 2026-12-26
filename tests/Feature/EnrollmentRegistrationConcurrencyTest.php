<?php

declare(strict_types=1);

use App\Http\Controllers\EnrollmentRegistrationController;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\IdSequence;
use App\Models\School;
use App\Models\Student;
use App\Services\IdentifierGenerator;
use App\Services\StudentConfigurationService;
use App\Services\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

function runConcurrentPublicEnrollments(string $databasePath, array $jobs): array
{
    $runDir = sys_get_temp_dir().'/koakademy-enrollment-concurrency-'.bin2hex(random_bytes(8));
    mkdir($runDir, 0777, true);

    $startFile = $runDir.'/start';
    $processes = [];
    $readyFiles = [];
    $resultFiles = [];

    try {
        foreach ($jobs as $index => $job) {
            $readyFile = "{$runDir}/ready-{$index}";
            $resultFile = "{$runDir}/result-{$index}.json";
            $readyFiles[] = $readyFile;
            $resultFiles[] = $resultFile;

            $payload = json_encode([
                'database' => $databasePath,
                'school_id' => $job['school_id'] ?? null,
                'ip' => $job['ip'] ?? '127.0.0.'.($index + 10),
                'form' => $job['form'],
                'ready_file' => $readyFile,
                'start_file' => $startFile,
                'result_file' => $resultFile,
            ], JSON_THROW_ON_ERROR);

            $process = new Process([
                PHP_BINARY,
                base_path('tests/Support/public_enrollment_worker.php'),
                $payload,
            ], base_path());
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;
        }

        $readyDeadline = microtime(true) + 30;
        foreach ($readyFiles as $readyFile) {
            while (! file_exists($readyFile)) {
                if (microtime(true) >= $readyDeadline) {
                    throw new RuntimeException('Timed out waiting for concurrent public enrollment workers to boot.');
                }
                usleep(5_000);
            }
        }

        file_put_contents($startFile, 'go');

        $results = [];
        foreach ($processes as $index => $process) {
            $process->wait();
            $raw = file_exists($resultFiles[$index]) ? file_get_contents($resultFiles[$index]) : false;
            expect($raw)->not->toBeFalse('Worker exited with stderr: '.$process->getErrorOutput());
            $results[] = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
        }

        return $results;
    } finally {
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
        foreach (glob($runDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($runDir);
    }
}

function withIsolatedEnrollmentSqliteCopy(callable $callback): void
{
    $sourceDb = (string) config('database.connections.sqlite.database');
    $copyDb = sys_get_temp_dir().'/koakademy-enroll-copy-'.bin2hex(random_bytes(8)).'.sqlite';

    // Ensure current test transaction changes are flushed to a standalone file for worker processes.
    copy($sourceDb, $copyDb);

    $previousDb = $sourceDb;
    $pdo = null;

    try {
        $pdo = new PDO('sqlite:'.$copyDb);
        $pdo->exec('PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 15000;');
        $pdo = null;

        config([
            'database.connections.sqlite.database' => $copyDb,
            'database.connections.sqlite.busy_timeout' => 15000,
        ]);
        DB::purge('sqlite');

        $callback($copyDb);
    } finally {
        DB::purge('sqlite');
        config(['database.connections.sqlite.database' => $previousDb]);
        DB::purge('sqlite');
        @unlink($copyDb);
        @unlink($copyDb.'-wal');
        @unlink($copyDb.'-shm');
    }
}

function makePublicFormPayload(int $courseId, array $overrides = []): array
{
    return [
        'first_name' => 'Concurrent',
        'last_name' => 'Applicant',
        'email' => 'concurrent.applicant@example.com',
        'student_type' => 'tesda',
        'course_id' => $courseId,
        'birth_date' => '2002-04-15',
        'gender' => 'female',
        'nationality' => 'Filipino',
        'address' => '123 Concurrency Way',
        'academic_year' => 1,
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'emergency_contact_name' => 'Jane Doe',
            'emergency_contact_phone' => '09987654321',
        ],
        'parents' => [
            'guardian_name' => 'Jane Doe',
            'guardian_relationship' => 'Mother',
            'guardian_contact' => '09987654321',
        ],
        'consent' => true,
        ...$overrides,
    ];
}

it('rechecks duplicates under the school sequence lock before allocating IDs or saving uploaded documents', function (): void {
    Storage::fake('private');

    $school = School::factory()->create(['name' => 'Locked Recheck School']);
    app(TenantContext::class)->setCurrentSchool($school);
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true));
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $school->id);

    GeneralSetting::query()->updateOrCreate(
        ['site_name' => 'KoAkademy'],
        [
            'semester' => 1,
            'school_starting_date' => '2035-08-01',
            'school_ending_date' => '2036-05-31',
        ],
    );

    $course = Course::factory()->create([
        'school_id' => $school->id,
        'department' => 'TESDA',
        'is_active' => true,
        'miscelaneous' => 3500,
    ]);

    $sequenceBefore = app(IdentifierGenerator::class)->sequenceFor(IdentifierGenerator::Student, lock: false, schoolId: $school->id)->next_number;

    // Simulate a competing applicant committing after the pre-transaction fast-path check
    // and right as this request acquires the school sequence lock inside DB::transaction().
    $injected = false;
    DB::listen(static function ($query) use (&$injected, $school, $course): void {
        if (! $injected && DB::transactionLevel() > 0 && str_contains($query->sql, 'id_sequences') && str_contains(mb_strtolower($query->sql), 'update')) {
            $injected = true;
            Student::withoutSchoolScope()->create([
                'school_id' => $school->id,
                'institution_id' => $school->id,
                'course_id' => $course->id,
                'student_id' => '2035-9999',
                'first_name' => 'Winner',
                'last_name' => 'Record',
                'email' => 'race.recheck@example.com',
                'birth_date' => '2001-01-01',
                'age' => 25,
                'gender' => 'female',
                'status' => 'applicant',
            ]);
        }
    });

    $response = $this->post(route('enrollment.store'), makePublicFormPayload($course->id, [
        'first_name' => 'Second',
        'last_name' => 'Racer',
        'email' => '  RACE.RECHECK@example.com  ',
        'documents' => [
            [
                'type' => 'other',
                'file' => UploadedFile::fake()->create('id.pdf', 50, 'application/pdf'),
            ],
        ],
    ]));

    $response->assertRedirect()
        ->assertSessionHas('flash.error', EnrollmentRegistrationController::DUPLICATE_APPLICATION_MESSAGE)
        ->assertSessionMissing('flash.success');

    $errorMessage = (string) session('flash.error');
    expect($errorMessage)->not->toContain('2035-9999')
        ->and(Student::withoutSchoolScope()->where('school_id', $school->id)->count())->toBe(1)
        ->and(IdSequence::query()->where('scope', 'school:'.$school->id)->where('key', IdentifierGenerator::Student)->value('next_number'))
        ->toBe($sequenceBefore)
        ->and(Storage::disk('private')->allFiles())->toBe([]);
});

it('serializes concurrent duplicate submissions by email and by name+birth_date across independent processes', function (): void {
    withIsolatedEnrollmentSqliteCopy(function (string $copyDb): void {
        $school = School::factory()->create(['name' => 'Concurrent School']);
        app(TenantContext::class)->setCurrentSchool($school);
        app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true));
        app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $school->id);

        GeneralSetting::query()->updateOrCreate(
            ['site_name' => 'KoAkademy'],
            [
                'semester' => 1,
                'school_starting_date' => '2035-08-01',
                'school_ending_date' => '2036-05-31',
            ],
        );

        $course = Course::factory()->create([
            'school_id' => $school->id,
            'department' => 'TESDA',
            'is_active' => true,
            'miscelaneous' => 3500,
        ]);

        $seqBefore = app(IdentifierGenerator::class)->sequenceFor(IdentifierGenerator::Student, lock: false, schoolId: $school->id)->next_number;

        // 1. Concurrent duplicate by email (different names/DOBs, case/whitespace variance)
        $emailResults = runConcurrentPublicEnrollments($copyDb, [
            [
                'school_id' => $school->id,
                'form' => makePublicFormPayload($course->id, [
                    'first_name' => 'Alpha',
                    'last_name' => 'One',
                    'birth_date' => '2001-03-10',
                    'email' => 'DUPE.RACE@example.com',
                ]),
            ],
            [
                'school_id' => $school->id,
                'form' => makePublicFormPayload($course->id, [
                    'first_name' => 'Beta',
                    'last_name' => 'Two',
                    'birth_date' => '2002-07-22',
                    'email' => '  dupe.race@example.com  ',
                ]),
            ],
        ]);

        $emailSuccesses = collect($emailResults)->filter(fn (array $r): bool => $r['ok'] && isset($r['flash']['success']))->count();
        $emailDuplicates = collect($emailResults)->filter(fn (array $r): bool => $r['ok'] && ($r['flash']['error'] ?? null) === EnrollmentRegistrationController::DUPLICATE_APPLICATION_MESSAGE)->values();

        $winner = Student::withoutSchoolScope()->where('school_id', $school->id)->whereRaw('LOWER(TRIM(email)) = ?', ['dupe.race@example.com'])->firstOrFail();

        expect($emailSuccesses)->toBe(1)
            ->and($emailDuplicates)->toHaveCount(1)
            ->and((string) $emailDuplicates[0]['flash']['error'])->not->toContain((string) $winner->student_id)
            ->and(Student::withoutSchoolScope()->where('school_id', $school->id)->count())->toBe(1)
            ->and(IdSequence::query()->where('scope', 'school:'.$school->id)->where('key', IdentifierGenerator::Student)->value('next_number'))
            ->toBe($seqBefore + 1);

        // 2. Concurrent duplicate by (first_name, last_name, birth_date) with different emails
        $seqBeforeName = IdSequence::query()->where('scope', 'school:'.$school->id)->where('key', IdentifierGenerator::Student)->value('next_number');
        $nameResults = runConcurrentPublicEnrollments($copyDb, [
            [
                'school_id' => $school->id,
                'form' => makePublicFormPayload($course->id, [
                    'first_name' => 'Maria',
                    'last_name' => 'Clara',
                    'birth_date' => '2003-11-05',
                    'email' => 'maria.one@example.com',
                ]),
            ],
            [
                'school_id' => $school->id,
                'form' => makePublicFormPayload($course->id, [
                    'first_name' => '  MARIA ',
                    'last_name' => ' clara ',
                    'birth_date' => '2003-11-05',
                    'email' => 'maria.two@example.com',
                ]),
            ],
        ]);

        $nameSuccesses = collect($nameResults)->filter(fn (array $r): bool => $r['ok'] && isset($r['flash']['success']))->count();
        $nameDuplicates = collect($nameResults)->filter(fn (array $r): bool => $r['ok'] && ($r['flash']['error'] ?? null) === EnrollmentRegistrationController::DUPLICATE_APPLICATION_MESSAGE)->values();

        expect($nameSuccesses)->toBe(1)
            ->and($nameDuplicates)->toHaveCount(1)
            ->and(Student::withoutSchoolScope()->where('school_id', $school->id)->whereRaw('LOWER(TRIM(first_name)) = ?', ['maria'])->count())->toBe(1)
            ->and(IdSequence::query()->where('scope', 'school:'.$school->id)->where('key', IdentifierGenerator::Student)->value('next_number'))
            ->toBe($seqBeforeName + 1);
    });
});

it('allows ordinary non-duplicates, same-name different-DOB, null-email, soft-deleted, and cross-school submissions', function (): void {
    $schoolA = School::factory()->create(['name' => 'School A', 'code' => 'SCHA']);
    $schoolB = School::factory()->create(['name' => 'School B', 'code' => 'SCHB']);
    app(TenantContext::class)->setCurrentSchool($schoolA);
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true));
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $schoolA->id);
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $schoolB->id);

    GeneralSetting::query()->updateOrCreate(
        ['site_name' => 'KoAkademy'],
        [
            'semester' => 1,
            'school_starting_date' => '2035-08-01',
            'school_ending_date' => '2036-05-31',
        ],
    );

    $courseA = Course::factory()->create(['school_id' => $schoolA->id, 'department' => 'TESDA', 'is_active' => true, 'miscelaneous' => 3500]);
    $courseB = Course::factory()->create(['school_id' => $schoolB->id, 'department' => 'TESDA', 'is_active' => true, 'miscelaneous' => 3500]);

    // 1. Same name, different birth_date -> both allowed
    $this->post(route('enrollment.store'), makePublicFormPayload($courseA->id, [
        'first_name' => 'Jose',
        'last_name' => 'Rizal',
        'birth_date' => '2001-06-19',
        'email' => 'jose.1@example.com',
    ]))->assertRedirect(route('enrollment.create'))->assertSessionHas('flash.success');

    $this->post(route('enrollment.store'), makePublicFormPayload($courseA->id, [
        'first_name' => 'Jose',
        'last_name' => 'Rizal',
        'birth_date' => '2002-06-19',
        'email' => 'jose.2@example.com',
    ]))->assertRedirect(route('enrollment.create'))->assertSessionHas('flash.success');

    // 2. Two distinct applicants with null/blank email -> both allowed
    $this->post(route('enrollment.store'), makePublicFormPayload($courseA->id, [
        'first_name' => 'NoEmail',
        'last_name' => 'First',
        'birth_date' => '2001-01-01',
        'email' => null,
    ]))->assertRedirect(route('enrollment.create'))->assertSessionHas('flash.success');

    $this->post(route('enrollment.store'), makePublicFormPayload($courseA->id, [
        'first_name' => 'NoEmail',
        'last_name' => 'Second',
        'birth_date' => '2001-01-02',
        'email' => '',
    ]))->assertRedirect(route('enrollment.create'))->assertSessionHas('flash.success');

    // 3. Same email and same name+DOB in a different school -> allowed (school-scoped)
    app(TenantContext::class)->setCurrentSchool($schoolB);
    $this->post(route('enrollment.store'), makePublicFormPayload($courseB->id, [
        'first_name' => 'Jose',
        'last_name' => 'Rizal',
        'birth_date' => '2001-06-19',
        'email' => 'jose.1@example.com',
    ]))->assertRedirect(route('enrollment.create'))->assertSessionHas('flash.success');
    app(TenantContext::class)->setCurrentSchool($schoolA);

    // 4. Soft-deleted student does not block new application
    $deleted = Student::withoutSchoolScope()->where('email', 'jose.2@example.com')->firstOrFail();
    $deleted->delete();

    $this->post(route('enrollment.store'), makePublicFormPayload($courseA->id, [
        'first_name' => 'Jose',
        'last_name' => 'Rizal',
        'birth_date' => '2002-06-19',
        'email' => 'jose.2@example.com',
    ]))->assertRedirect(route('enrollment.create'))->assertSessionHas('flash.success');

    expect(Student::withoutSchoolScope()->where('school_id', $schoolA->id)->count())->toBe(4)
        ->and(Student::withoutSchoolScope()->withTrashed()->where('school_id', $schoolA->id)->count())->toBe(5)
        ->and(Student::withoutSchoolScope()->where('school_id', $schoolB->id)->count())->toBe(1);
});
