<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentClassWaitlist;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * @return array{
 *     admin: User,
 *     class: Classes,
 *     subject_enrollments: list<SubjectEnrollment>
 * }
 */
function makeConcurrentWaitlistScenario(int $studentCount): array
{
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $course = Course::factory()->create(['code' => 'BSIT']);
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'IT101',
    ]);

    $class = Classes::factory()->create([
        'subject_code' => 'IT101',
        'subject_ids' => [$subject->id],
        'course_codes' => [(string) $course->id],
        'section' => 'BSIT-1A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 30,
    ]);

    $subjectEnrollments = [];

    for ($index = 0; $index < $studentCount; $index++) {
        $student = Student::factory()->create(['course_id' => $course->id]);
        $enrollment = StudentEnrollment::factory()->create([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'school_id' => null,
        ]);

        $subjectEnrollments[] = SubjectEnrollment::query()->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'academic_year' => 1,
            'school_id' => null,
        ]);
    }

    return [
        'admin' => $admin,
        'class' => $class,
        'subject_enrollments' => $subjectEnrollments,
    ];
}

/**
 * @param  list<Process>  $processes
 */
function waitForConcurrentWorkers(array $processes, string $startFile, array $readyFiles): void
{
    $deadline = microtime(true) + 30;

    foreach ($readyFiles as $readyFile) {
        while (! file_exists($readyFile)) {
            if (microtime(true) >= $deadline) {
                foreach ($processes as $process) {
                    $process->stop(0);
                }

                throw new RuntimeException('A waitlist concurrency worker did not become ready in time.');
            }

            usleep(10_000);
        }
    }

    file_put_contents($startFile, 'go');

    foreach ($processes as $process) {
        $process->wait();
    }

    foreach ($processes as $process) {
        if (! $process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                "Waitlist concurrency worker failed.\nSTDOUT: %s\nSTDERR: %s",
                $process->getOutput(),
                $process->getErrorOutput(),
            ));
        }
    }
}

it('serializes simultaneous waitlist additions and promotions on independent database connections', function (): void {
    if (! class_exists(SQLite3::class)) {
        $this->markTestSkipped('The SQLite3 extension is required for the waitlist concurrency test.');
    }

    $sourceDatabase = (string) config('database.connections.sqlite.database');

    if ($sourceDatabase === ':memory:' || ! is_file($sourceDatabase)) {
        $this->markTestSkipped('The waitlist concurrency test needs a file-backed SQLite test database.');
    }

    $directory = storage_path('framework/testing/waitlist-concurrency-'.Str::uuid());
    File::ensureDirectoryExists($directory);
    $database = $directory.'/waitlist.sqlite';

    $source = new SQLite3($sourceDatabase, SQLITE3_OPEN_READONLY);
    $target = new SQLite3($database, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);

    try {
        if (! $source->backup($target)) {
            throw new RuntimeException('Could not create an isolated SQLite database for the waitlist concurrency test.');
        }
    } finally {
        $source->close();
        $target->close();
    }

    config([
        'database.connections.waitlist_concurrency' => array_merge(
            config('database.connections.sqlite'),
            [
                'database' => $database,
                'busy_timeout' => 15000,
                'journal_mode' => 'WAL',
                'synchronous' => 'NORMAL',
            ],
        ),
    ]);

    DB::purge('waitlist_concurrency');

    $originalConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('waitlist_concurrency');

    try {
        $scenario = makeConcurrentWaitlistScenario(3);
        $worker = base_path('tests/Support/waitlist_worker.php');

        DB::purge('waitlist_concurrency');

        $addStart = $directory.'/add-start';
        $addProcesses = [];
        $addReadyFiles = [];
        $addResultFiles = [];

        foreach (array_slice($scenario['subject_enrollments'], 0, 2) as $index => $subjectEnrollment) {
            $readyFile = $directory."/add-ready-{$index}";
            $resultFile = $directory."/add-result-{$index}";
            $addReadyFiles[] = $readyFile;
            $addResultFiles[] = $resultFile;

            $payload = [
                'database' => $database,
                'operation' => 'add',
                'actor_id' => $scenario['admin']->id,
                'subject_enrollment_id' => $subjectEnrollment->id,
                'start_file' => $addStart,
                'ready_file' => $readyFile,
                'result_file' => $resultFile,
            ];

            $process = new Process(
                [PHP_BINARY, $worker, json_encode($payload, JSON_THROW_ON_ERROR)],
                env: ['APP_ENV' => 'testing'],
            );
            $process->setTimeout(60);
            $process->start();
            $addProcesses[] = $process;
        }

        waitForConcurrentWorkers($addProcesses, $addStart, $addReadyFiles);

        $addResults = array_map(
            static fn (string $resultFile): array => json_decode((string) file_get_contents($resultFile), true, 512, JSON_THROW_ON_ERROR),
            $addResultFiles,
        );

        expect($addResults)->toHaveCount(2);

        foreach ($addResults as $result) {
            expect($result['ok'])->toBeTrue($result['message'] ?? '');
        }

        $positions = array_map(static fn (array $result): int => (int) $result['position'], $addResults);
        sort($positions);

        expect($positions)->toBe([1, 2]);
        expect(EnrollmentClassWaitlist::query()->waiting()->count())->toBe(2);

        DB::purge('waitlist_concurrency');
        $duplicateStart = $directory.'/duplicate-start';
        $duplicateProcesses = [];
        $duplicateReadyFiles = [];
        $duplicateResultFiles = [];

        foreach ([0, 1] as $index) {
            $readyFile = $directory."/duplicate-ready-{$index}";
            $resultFile = $directory."/duplicate-result-{$index}";
            $duplicateReadyFiles[] = $readyFile;
            $duplicateResultFiles[] = $resultFile;
            $payload = [
                'database' => $database,
                'operation' => 'add',
                'actor_id' => $scenario['admin']->id,
                'subject_enrollment_id' => $scenario['subject_enrollments'][2]->id,
                'start_file' => $duplicateStart,
                'ready_file' => $readyFile,
                'result_file' => $resultFile,
            ];
            $process = new Process(
                [PHP_BINARY, $worker, json_encode($payload, JSON_THROW_ON_ERROR)],
                env: ['APP_ENV' => 'testing'],
            );
            $process->setTimeout(60);
            $process->start();
            $duplicateProcesses[] = $process;
        }

        waitForConcurrentWorkers($duplicateProcesses, $duplicateStart, $duplicateReadyFiles);
        $duplicateResults = array_map(
            static fn (string $file): array => json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR),
            $duplicateResultFiles,
        );
        expect($duplicateResults[0]['ok'])->toBeTrue()
            ->and($duplicateResults[1]['ok'])->toBeTrue()
            ->and($duplicateResults[0]['id'])->toBe($duplicateResults[1]['id'])
            ->and($duplicateResults[0]['position'])->toBe(3)
            ->and(EnrollmentClassWaitlist::query()->waiting()->count())->toBe(3);

        $entries = EnrollmentClassWaitlist::query()->waiting()->where('position', '<=', 2)->orderBy('position')->get();
        expect($entries->pluck('position')->all())->toBe([1, 2]);

        DB::purge('waitlist_concurrency');

        $promoteStart = $directory.'/promote-start';
        $promoteProcesses = [];
        $promoteReadyFiles = [];
        $promoteResultFiles = [];

        foreach ($entries as $index => $entry) {
            $readyFile = $directory."/promote-ready-{$index}";
            $resultFile = $directory."/promote-result-{$index}";
            $promoteReadyFiles[] = $readyFile;
            $promoteResultFiles[] = $resultFile;

            $payload = [
                'database' => $database,
                'operation' => 'promote',
                'actor_id' => $scenario['admin']->id,
                'waitlist_id' => $entry->id,
                'target_class_id' => $scenario['class']->id,
                'start_file' => $promoteStart,
                'ready_file' => $readyFile,
                'result_file' => $resultFile,
            ];

            $process = new Process(
                [PHP_BINARY, $worker, json_encode($payload, JSON_THROW_ON_ERROR)],
                env: ['APP_ENV' => 'testing'],
            );
            $process->setTimeout(60);
            $process->start();
            $promoteProcesses[] = $process;
        }

        waitForConcurrentWorkers($promoteProcesses, $promoteStart, $promoteReadyFiles);

        $promoteResults = array_map(
            static fn (string $resultFile): array => json_decode((string) file_get_contents($resultFile), true, 512, JSON_THROW_ON_ERROR),
            $promoteResultFiles,
        );

        // The entry at position 1 must win. The later entry may either be
        // promoted after it or be rejected for jumping the queue; it must never
        // be promoted while the earlier entry is still waiting.
        $earlier = $entries->firstWhere('position', 1);
        $later = $entries->firstWhere('position', 2);

        expect($earlier->fresh()->status)->toBe(EnrollmentClassWaitlist::StatusPromoted);

        $laterStatus = $later->fresh()->status;
        expect($laterStatus)->toBeIn([
            EnrollmentClassWaitlist::StatusPromoted,
            EnrollmentClassWaitlist::StatusWaiting,
        ]);

        if ($laterStatus === EnrollmentClassWaitlist::StatusPromoted) {
            expect($promoteResults[0]['ok'])->toBeTrue()
                ->and($promoteResults[1]['ok'])->toBeTrue();
        }

        $promotedEntries = EnrollmentClassWaitlist::query()
            ->whereIn('id', [$earlier->id, $later->id])
            ->where('status', EnrollmentClassWaitlist::StatusPromoted)
            ->get();

        $activeEnrollments = ClassEnrollment::query()
            ->where('class_id', $scenario['class']->id)
            ->where('status', true)
            ->get();

        expect($activeEnrollments)->toHaveCount($promotedEntries->count())
            ->and($activeEnrollments->pluck('student_id')->unique())->toHaveCount($promotedEntries->count());
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('waitlist_concurrency');
        File::deleteDirectory($directory);
    }
});
