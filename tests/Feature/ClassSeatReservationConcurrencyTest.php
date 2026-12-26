<?php

declare(strict_types=1);

use App\Data\Enrollment\EnrollmentContext;
use App\Enrollment\EnrollmentAssignmentService;
use App\Enums\UserRole;
use App\Features\DynamicEnrollmentPolicies;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\ClassEnrollmentService;
use App\Services\EnrollmentWaitlistService;
use App\Services\StudentConfigurationService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use Symfony\Component\Process\Process;

/**
 * @template T
 *
 * @param  Closure(string, string): T  $callback
 * @return T
 */
function withIsolatedSeatConcurrencyDatabase(Closure $callback): mixed
{
    if (! class_exists(SQLite3::class)) {
        test()->markTestSkipped('The SQLite3 extension is required for class seat concurrency tests.');
    }

    $sourceDatabase = (string) config('database.connections.sqlite.database');
    if ($sourceDatabase === ':memory:' || ! is_file($sourceDatabase)) {
        test()->markTestSkipped('Class seat concurrency tests require a file-backed SQLite test database.');
    }

    $directory = storage_path('framework/testing/seat-concurrency-'.Str::uuid());
    File::ensureDirectoryExists($directory);
    $database = $directory.'/seat-concurrency.sqlite';

    $source = new SQLite3($sourceDatabase, SQLITE3_OPEN_READONLY);
    $target = new SQLite3($database, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);

    try {
        if (! $source->backup($target)) {
            throw new RuntimeException('Could not create an isolated SQLite database for seat concurrency testing.');
        }
    } finally {
        $source->close();
        $target->close();
    }

    config([
        'database.connections.seat_concurrency' => array_merge(
            config('database.connections.sqlite'),
            [
                'database' => $database,
                'busy_timeout' => 15000,
                'journal_mode' => 'WAL',
                'synchronous' => 'NORMAL',
            ],
        ),
    ]);

    DB::purge('seat_concurrency');

    $originalConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('seat_concurrency');

    try {
        return $callback($database, $directory);
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('seat_concurrency');
        app(TenantContext::class)->reset();
        File::deleteDirectory($directory);
    }
}

/**
 * @param  list<array<string, mixed>>  $workerPayloads
 * @return list<array<string, mixed>>
 */
function runSeatReservationWorkers(string $database, string $directory, string $prefix, array $workerPayloads): array
{
    DB::purge('seat_concurrency');

    $worker = base_path('tests/Support/seat_reservation_worker.php');
    $startFile = $directory."/{$prefix}-start";
    $processes = [];
    $readyFiles = [];
    $resultFiles = [];

    foreach ($workerPayloads as $index => $payload) {
        $readyFile = $directory."/{$prefix}-ready-{$index}";
        $resultFile = $directory."/{$prefix}-result-{$index}";
        $readyFiles[] = $readyFile;
        $resultFiles[] = $resultFile;

        $fullPayload = [
            ...$payload,
            'database' => $database,
            'start_file' => $startFile,
            'ready_file' => $readyFile,
            'result_file' => $resultFile,
        ];

        $process = new Process(
            [PHP_BINARY, $worker, json_encode($fullPayload, JSON_THROW_ON_ERROR)],
            env: [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $database,
                'CACHE_STORE' => 'array',
                'SESSION_DRIVER' => 'array',
                'MAIL_MAILER' => 'array',
                'QUEUE_CONNECTION' => 'sync',
                'SCOUT_DRIVER' => 'database',
            ],
        );
        $process->setTimeout(60);
        $process->start();
        $processes[] = $process;
    }

    $deadline = microtime(true) + 30;
    foreach ($readyFiles as $readyFile) {
        while (! file_exists($readyFile)) {
            if (microtime(true) >= $deadline) {
                foreach ($processes as $process) {
                    $process->stop(0);
                }

                throw new RuntimeException('A seat reservation concurrency worker did not become ready in time.');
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
                "Seat reservation concurrency worker crashed.\nSTDOUT: %s\nSTDERR: %s",
                $process->getOutput(),
                $process->getErrorOutput(),
            ));
        }
    }

    return array_map(
        static fn (string $file): array => json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR),
        $resultFiles,
    );
}

/**
 * @return array<string, mixed>
 */
function buildPublicRegistrationPayload(int $courseId, string $firstName, string $lastName, ?string $email = null): array
{
    return [
        'first_name' => $firstName,
        'last_name' => $lastName,
        'email' => $email ?? Str::lower($firstName.'.'.$lastName.'.'.Str::random(6).'@example.test'),
        'student_type' => 'tesda',
        'course_id' => $courseId,
        'birth_date' => '2001-05-15',
        'gender' => 'female',
        'nationality' => 'Filipino',
        'address' => '123 Concurrency Way',
        'academic_year' => 1,
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'emergency_contact_name' => 'Test Guardian',
            'emergency_contact_phone' => '09987654321',
        ],
        'parents' => [
            'guardian_name' => 'Test Guardian',
            'guardian_relationship' => 'Parent',
            'guardian_contact' => '09987654321',
        ],
        'consent' => true,
    ];
}

/**
 * @param  list<array{section: string, maximum_slots: int|null}>  $sectionDefinitions
 * @return array{
 *     school: School,
 *     admin: User,
 *     course: Course,
 *     subject: Subject,
 *     school_year: string,
 *     semester: int,
 *     classes: list<Classes>
 * }
 */
function seedLegacySeatScenario(array $sectionDefinitions): array
{
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true));
    $school = School::factory()->create(['name' => 'KoAkademy', 'is_active' => true]);
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $school->id);
    app(TenantContext::class)->setCurrentSchool($school);

    Feature::deactivate(DynamicEnrollmentPolicies::class);
    Feature::activate(App\Features\Toggles\OnlineTesdaEnrollment::class);

    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $settings = GeneralSetting::query()->updateOrCreate(
        ['site_name' => 'KoAkademy'],
        [
            'semester' => 1,
            'school_starting_date' => now()->startOfYear()->toDateString(),
            'school_ending_date' => now()->startOfYear()->addYear()->toDateString(),
            'more_configs' => [
                'enrollment_pipeline' => [
                    'submitted_label' => 'Submitted',
                    'steps' => [
                        ['key' => 'pending', 'status' => 'Pending', 'label' => 'Pending', 'color' => 'yellow', 'allowed_roles' => [], 'action_type' => 'standard'],
                    ],
                    'entry_step_key' => 'pending',
                    'completion_step_key' => 'pending',
                    'automation' => [
                        'auto_create_student_enrollment' => true,
                        'auto_assign_subjects' => true,
                        'default_new_applicant_to_first_year' => true,
                    ],
                ],
            ],
        ],
    );

    $schoolYear = $settings->getSchoolYearString();
    $semester = 1;

    $course = Course::factory()->create([
        'school_id' => $school->id,
        'department' => 'TESDA',
        'is_active' => true,
    ]);

    $subject = Subject::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'code' => 'SEAT101',
        'academic_year' => 1,
        'semester' => $semester,
    ]);

    $classes = [];
    foreach ($sectionDefinitions as $definition) {
        $classes[] = Classes::factory()->create([
            'school_id' => $school->id,
            'subject_id' => $subject->id,
            'subject_ids' => [$subject->id],
            'subject_code' => $subject->code,
            'course_codes' => [(string) $course->id],
            'section' => $definition['section'],
            'academic_year' => 1,
            'school_year' => $schoolYear,
            'semester' => $semester,
            'maximum_slots' => $definition['maximum_slots'],
        ]);
    }

    return [
        'school' => $school,
        'admin' => $admin,
        'course' => $course,
        'subject' => $subject,
        'school_year' => $schoolYear,
        'semester' => $semester,
        'classes' => $classes,
    ];
}

/**
 * @return array{student: Student, enrollment: StudentEnrollment, subject_enrollment: SubjectEnrollment}
 */
function createPendingStudentSubjectEnrollment(
    School $school,
    Course $course,
    Subject $subject,
    string $schoolYear,
    int $semester,
): array {
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => $schoolYear,
        'semester' => $semester,
        'academic_year' => 1,
    ]);

    $subjectEnrollment = SubjectEnrollment::query()->create([
        'school_id' => $school->id,
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'school_year' => $schoolYear,
        'semester' => $semester,
        'academic_year' => 1,
    ]);

    return [
        'student' => $student,
        'enrollment' => $enrollment,
        'subject_enrollment' => $subjectEnrollment,
    ];
}

function assertNoLockErrors(array $results): void
{
    foreach ($results as $result) {
        $message = mb_strtolower((string) ($result['message'] ?? ''));
        $error = (string) ($result['error'] ?? '');
        $detail = json_encode($result, JSON_UNESCAPED_SLASHES);

        expect($error)->not->toContain('QueryException', "Unexpected DB error: {$detail}")
            ->and($message)->not->toContain('database is locked', "Unexpected lock error: {$detail}")
            ->and($message)->not->toContain('deadlock', "Unexpected deadlock error: {$detail}");
    }
}

// =========================================================================
// True multi-process / multi-connection concurrency tests
// =========================================================================

it('enforces a single remaining seat when public registration races waitlist assignClass', function (): void {
    withIsolatedSeatConcurrencyDatabase(function (string $database, string $directory): void {
        $scenario = seedLegacySeatScenario([
            ['section' => 'RACE-A', 'maximum_slots' => 1],
        ]);
        $class = $scenario['classes'][0];
        $waitlistTarget = createPendingStudentSubjectEnrollment(
            $scenario['school'],
            $scenario['course'],
            $scenario['subject'],
            $scenario['school_year'],
            $scenario['semester'],
        );

        $results = runSeatReservationWorkers($database, $directory, 'public-vs-waitlist', [
            [
                'operation' => 'public_register',
                'remote_addr' => '10.0.0.1',
                'form_data' => buildPublicRegistrationPayload($scenario['course']->id, 'Public', 'Racer'),
            ],
            [
                'operation' => 'waitlist_assign',
                'actor_id' => $scenario['admin']->id,
                'subject_enrollment_id' => $waitlistTarget['subject_enrollment']->id,
                'class_id' => $class->id,
            ],
        ]);

        assertNoLockErrors($results);

        $publicResult = $results[0];
        $waitlistResult = $results[1];

        expect($publicResult['ok'])->toBeTrue(json_encode($publicResult));

        $activeSeatCount = ClassEnrollment::withoutSchoolScope()
            ->where('class_id', $class->id)
            ->activeSeat()
            ->count();

        expect($activeSeatCount)->toBe(1);

        $publicGotSeat = $publicResult['class_id'] === $class->id;
        $waitlistGotSeat = $waitlistResult['ok'] === true && $waitlistResult['class_id'] === $class->id;

        expect($publicGotSeat xor $waitlistGotSeat)->toBeTrue(
            sprintf('Expected exactly one winner. Public: %s, Waitlist: %s', json_encode($publicResult), json_encode($waitlistResult))
        );

        if (! $publicGotSeat) {
            expect($publicResult['class_id'])->toBeNull()
                ->and($publicResult['section'])->toBeNull();
        }
    });
});

it('enforces a single remaining seat when public registration races EnrollmentAssignmentService assignClasses', function (): void {
    withIsolatedSeatConcurrencyDatabase(function (string $database, string $directory): void {
        $scenario = seedLegacySeatScenario([
            ['section' => 'RACE-B', 'maximum_slots' => 1],
        ]);
        $class = $scenario['classes'][0];
        $policyTarget = createPendingStudentSubjectEnrollment(
            $scenario['school'],
            $scenario['course'],
            $scenario['subject'],
            $scenario['school_year'],
            $scenario['semester'],
        );

        $results = runSeatReservationWorkers($database, $directory, 'public-vs-policy', [
            [
                'operation' => 'public_register',
                'remote_addr' => '10.0.0.2',
                'form_data' => buildPublicRegistrationPayload($scenario['course']->id, 'Public', 'PolicyRacer'),
            ],
            [
                'operation' => 'policy_assign',
                'actor_id' => $scenario['admin']->id,
                'enrollment_id' => $policyTarget['enrollment']->id,
                'configuration' => ['mode' => 'first_available'],
            ],
        ]);

        assertNoLockErrors($results);

        $publicResult = $results[0];
        $policyResult = $results[1];

        expect($publicResult['ok'])->toBeTrue(json_encode($publicResult));

        $activeSeatCount = ClassEnrollment::withoutSchoolScope()
            ->where('class_id', $class->id)
            ->activeSeat()
            ->count();

        expect($activeSeatCount)->toBe(1);

        $publicGotSeat = $publicResult['class_id'] === $class->id;
        $policyGotSeat = $policyResult['ok'] === true && count($policyResult['assignments'] ?? []) === 1;

        expect($publicGotSeat xor $policyGotSeat)->toBeTrue(
            sprintf('Expected exactly one winner. Public: %s, Policy: %s', json_encode($publicResult), json_encode($policyResult))
        );
    });
});

it('falls through to the second candidate section when concurrent public registrations race for two single-seat sections', function (): void {
    withIsolatedSeatConcurrencyDatabase(function (string $database, string $directory): void {
        $scenario = seedLegacySeatScenario([
            ['section' => 'SEC-1', 'maximum_slots' => 1],
            ['section' => 'SEC-2', 'maximum_slots' => 1],
        ]);
        [$classA, $classB] = $scenario['classes'];

        $results = runSeatReservationWorkers($database, $directory, 'multi-candidate-race', [
            [
                'operation' => 'public_register',
                'remote_addr' => '10.0.1.1',
                'form_data' => buildPublicRegistrationPayload($scenario['course']->id, 'Applicant', 'One'),
            ],
            [
                'operation' => 'public_register',
                'remote_addr' => '10.0.1.2',
                'form_data' => buildPublicRegistrationPayload($scenario['course']->id, 'Applicant', 'Two'),
            ],
        ]);

        assertNoLockErrors($results);

        expect($results[0]['ok'])->toBeTrue(json_encode($results[0]))
            ->and($results[1]['ok'])->toBeTrue(json_encode($results[1]));

        $assignedClassIds = [(int) $results[0]['class_id'], (int) $results[1]['class_id']];
        sort($assignedClassIds);

        expect($assignedClassIds)->toBe([$classA->id, $classB->id])
            ->and(ClassEnrollment::withoutSchoolScope()->where('class_id', $classA->id)->activeSeat()->count())->toBe(1)
            ->and(ClassEnrollment::withoutSchoolScope()->where('class_id', $classB->id)->activeSeat()->count())->toBe(1);
    });
});

it('handles concurrent idempotent retries for an already-seated student in a now-full class without duplicating seats', function (): void {
    withIsolatedSeatConcurrencyDatabase(function (string $database, string $directory): void {
        $scenario = seedLegacySeatScenario([
            ['section' => 'IDEMP-A', 'maximum_slots' => 1],
        ]);
        $class = $scenario['classes'][0];
        $seated = createPendingStudentSubjectEnrollment(
            $scenario['school'],
            $scenario['course'],
            $scenario['subject'],
            $scenario['school_year'],
            $scenario['semester'],
        );

        $existing = app(ClassEnrollmentService::class)->reserveSeat(
            studentId: (int) $seated['student']->id,
            classId: (int) $class->id,
            attributes: ['school_id' => $scenario['school']->id],
        );

        $results = runSeatReservationWorkers($database, $directory, 'idempotent-retry', [
            [
                'operation' => 'reserve_seat',
                'student_id' => $seated['student']->id,
                'class_id' => $class->id,
                'attributes' => ['school_id' => $scenario['school']->id],
            ],
            [
                'operation' => 'reserve_seat',
                'student_id' => $seated['student']->id,
                'class_id' => $class->id,
                'attributes' => ['school_id' => $scenario['school']->id],
            ],
        ]);

        assertNoLockErrors($results);

        expect($results[0]['ok'])->toBeTrue(json_encode($results[0]))
            ->and($results[1]['ok'])->toBeTrue(json_encode($results[1]))
            ->and($results[0]['already_active'])->toBeTrue()
            ->and($results[1]['already_active'])->toBeTrue()
            ->and($results[0]['enrollment_id'])->toBe($existing['enrollment']->id)
            ->and($results[1]['enrollment_id'])->toBe($existing['enrollment']->id)
            ->and(ClassEnrollment::withoutSchoolScope()->where('class_id', $class->id)->activeSeat()->count())->toBe(1);
    });
});

// =========================================================================
// Domain and feature seat-counting / policy / override tests
// =========================================================================

it('does not count dropped, withdrawn, inconsistent status=true+dropped, or soft-deleted enrollments as active seats across public, waitlist, and policy paths', function (): void {
    $scenario = seedLegacySeatScenario([
        ['section' => 'INACTIVE-TEST', 'maximum_slots' => 3],
    ]);
    $class = $scenario['classes'][0];

    $s1 = Student::factory()->create(['school_id' => $scenario['school']->id, 'course_id' => $scenario['course']->id]);
    $s2 = Student::factory()->create(['school_id' => $scenario['school']->id, 'course_id' => $scenario['course']->id]);
    $s3 = Student::factory()->create(['school_id' => $scenario['school']->id, 'course_id' => $scenario['course']->id]);
    $s4 = Student::factory()->create(['school_id' => $scenario['school']->id, 'course_id' => $scenario['course']->id]);

    // 1. Dropped
    ClassEnrollment::query()->create([
        'school_id' => $scenario['school']->id,
        'class_id' => $class->id,
        'student_id' => $s1->id,
        'status' => false,
        'enrollment_status' => ClassEnrollment::STATUS_DROPPED,
    ]);

    // 2. Withdrawn
    ClassEnrollment::query()->create([
        'school_id' => $scenario['school']->id,
        'class_id' => $class->id,
        'student_id' => $s2->id,
        'status' => false,
        'enrollment_status' => ClassEnrollment::STATUS_WITHDRAWN,
    ]);

    // 3. Inconsistent legacy row: status=true + enrollment_status=dropped
    DB::table('class_enrollments')->insert([
        'school_id' => $scenario['school']->id,
        'class_id' => $class->id,
        'student_id' => $s3->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_DROPPED,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // 4. Soft-deleted active row
    $softDeleted = ClassEnrollment::query()->create([
        'school_id' => $scenario['school']->id,
        'class_id' => $class->id,
        'student_id' => $s4->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
    ]);
    $softDeleted->delete();

    expect($class->activeSeatCount())->toBe(0);

    // Seat 1: Public registration succeeds
    $this->post(route('enrollment.store'), buildPublicRegistrationPayload($scenario['course']->id, 'Public', 'OpenSeat'))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    $publicStudent = Student::query()->where('first_name', 'Public')->where('last_name', 'OpenSeat')->sole();
    expect(SubjectEnrollment::query()->where('student_id', $publicStudent->id)->sole()->class_id)->toBe($class->id);

    // Seat 2: Waitlist assignClass succeeds
    $waitlistCandidate = createPendingStudentSubjectEnrollment(
        $scenario['school'],
        $scenario['course'],
        $scenario['subject'],
        $scenario['school_year'],
        $scenario['semester'],
    );
    app(EnrollmentWaitlistService::class)->assignClass($waitlistCandidate['subject_enrollment'], $class, $scenario['admin']);
    expect($waitlistCandidate['subject_enrollment']->fresh()->class_id)->toBe($class->id);

    // Seat 3: Policy EnrollmentAssignmentService succeeds
    $policyCandidate = createPendingStudentSubjectEnrollment(
        $scenario['school'],
        $scenario['course'],
        $scenario['subject'],
        $scenario['school_year'],
        $scenario['semester'],
    );
    $context = new EnrollmentContext(
        schoolId: $scenario['school']->id,
        studentType: 'tesda',
        courseId: $scenario['course']->id,
        schoolYear: $scenario['school_year'],
        semester: $scenario['semester'],
        yearLevel: 1,
        channel: 'administrator',
        enrollment: $policyCandidate['enrollment'],
        actor: $scenario['admin'],
    );
    $result = app(EnrollmentAssignmentService::class)->assignClasses($context, ['mode' => 'first_available']);

    expect($result->successful)->toBeTrue()
        ->and($policyCandidate['subject_enrollment']->fresh()->class_id)->toBe($class->id)
        ->and($class->activeSeatCount())->toBe(3);
});

it('counts incomplete and audit enrollments as active seats across public, waitlist, and policy paths', function (): void {
    $scenario = seedLegacySeatScenario([
        ['section' => 'NONDEFAULT-ACTIVE', 'maximum_slots' => 2],
    ]);
    $class = $scenario['classes'][0];

    $s1 = Student::factory()->create(['school_id' => $scenario['school']->id, 'course_id' => $scenario['course']->id]);
    $s2 = Student::factory()->create(['school_id' => $scenario['school']->id, 'course_id' => $scenario['course']->id]);

    ClassEnrollment::query()->create([
        'school_id' => $scenario['school']->id,
        'class_id' => $class->id,
        'student_id' => $s1->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_INCOMPLETE,
    ]);
    ClassEnrollment::query()->create([
        'school_id' => $scenario['school']->id,
        'class_id' => $class->id,
        'student_id' => $s2->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_AUDIT,
    ]);

    expect($class->activeSeatCount())->toBe(2);

    // Public path sees class as full -> leaves SubjectEnrollment unassigned
    $this->post(route('enrollment.store'), buildPublicRegistrationPayload($scenario['course']->id, 'Full', 'Applicant'))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');
    $applicant = Student::query()->where('first_name', 'Full')->where('last_name', 'Applicant')->sole();
    $publicSe = SubjectEnrollment::query()->where('student_id', $applicant->id)->sole();
    expect($publicSe->class_id)->toBeNull()
        ->and($publicSe->section)->toBeNull()
        ->and(ClassEnrollment::query()->where('student_id', $applicant->id)->count())->toBe(0);

    // Waitlist path rejects as full
    $waitlistCandidate = createPendingStudentSubjectEnrollment(
        $scenario['school'],
        $scenario['course'],
        $scenario['subject'],
        $scenario['school_year'],
        $scenario['semester'],
    );
    expect(fn () => app(EnrollmentWaitlistService::class)->assignClass($waitlistCandidate['subject_enrollment'], $class, $scenario['admin']))
        ->toThrow(RuntimeException::class, 'full capacity');

    // Policy path fails as full
    $policyCandidate = createPendingStudentSubjectEnrollment(
        $scenario['school'],
        $scenario['course'],
        $scenario['subject'],
        $scenario['school_year'],
        $scenario['semester'],
    );
    $context = new EnrollmentContext(
        schoolId: $scenario['school']->id,
        studentType: 'tesda',
        courseId: $scenario['course']->id,
        schoolYear: $scenario['school_year'],
        semester: $scenario['semester'],
        yearLevel: 1,
        channel: 'administrator',
        enrollment: $policyCandidate['enrollment'],
        actor: $scenario['admin'],
    );
    $policyResult = app(EnrollmentAssignmentService::class)->assignClasses($context, ['mode' => 'first_available']);
    expect($policyResult->successful)->toBeFalse()
        ->and($class->activeSeatCount())->toBe(2);
});

it('does not let a prior inactive enrollment row for the same student bypass full class capacity', function (): void {
    $scenario = seedLegacySeatScenario([
        ['section' => 'NO-BYPASS', 'maximum_slots' => 1],
    ]);
    $class = $scenario['classes'][0];

    // Another student holds the single active seat
    $occupant = Student::factory()->create(['school_id' => $scenario['school']->id, 'course_id' => $scenario['course']->id]);
    ClassEnrollment::query()->create([
        'school_id' => $scenario['school']->id,
        'class_id' => $class->id,
        'student_id' => $occupant->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
    ]);

    // Returning student previously dropped this class
    $returning = createPendingStudentSubjectEnrollment(
        $scenario['school'],
        $scenario['course'],
        $scenario['subject'],
        $scenario['school_year'],
        $scenario['semester'],
    );
    ClassEnrollment::query()->create([
        'school_id' => $scenario['school']->id,
        'class_id' => $class->id,
        'student_id' => $returning['student']->id,
        'status' => false,
        'enrollment_status' => ClassEnrollment::STATUS_DROPPED,
    ]);

    // Direct ClassEnrollmentService must reject
    expect(fn () => app(ClassEnrollmentService::class)->reserveSeat((int) $returning['student']->id, (int) $class->id))
        ->toThrow(RuntimeException::class, 'full capacity');

    // Waitlist assignClass must reject
    expect(fn () => app(EnrollmentWaitlistService::class)->assignClass($returning['subject_enrollment'], $class, $scenario['admin']))
        ->toThrow(RuntimeException::class, 'full capacity');

    // Policy EnrollmentAssignmentService must reject
    $context = new EnrollmentContext(
        schoolId: $scenario['school']->id,
        studentType: 'tesda',
        courseId: $scenario['course']->id,
        schoolYear: $scenario['school_year'],
        semester: $scenario['semester'],
        yearLevel: 1,
        channel: 'administrator',
        enrollment: $returning['enrollment'],
        actor: $scenario['admin'],
    );
    $policyResult = app(EnrollmentAssignmentService::class)->assignClasses($context, [
        'mode' => 'runtime_payload',
        'runtime_payload' => [
            'assignments' => [['subject_id' => $scenario['subject']->id, 'class_id' => $class->id]],
        ],
    ]);

    expect($policyResult->successful)->toBeFalse()
        ->and($class->activeSeatCount())->toBe(1);
});

it('allows reservations into unlimited classes where maximum_slots is 0 or null', function (?int $maximumSlots): void {
    $scenario = seedLegacySeatScenario([
        ['section' => 'UNLIMITED', 'maximum_slots' => $maximumSlots],
    ]);
    $class = $scenario['classes'][0];

    expect($class->hasSeatLimit())->toBeFalse();

    $existing = Student::factory()->create(['school_id' => $scenario['school']->id, 'course_id' => $scenario['course']->id]);
    app(ClassEnrollmentService::class)->reserveSeat((int) $existing->id, (int) $class->id, ['school_id' => $scenario['school']->id]);

    $this->post(route('enrollment.store'), buildPublicRegistrationPayload($scenario['course']->id, 'Unlimited', 'Applicant'))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    $applicant = Student::query()->where('first_name', 'Unlimited')->where('last_name', 'Applicant')->sole();
    $se = SubjectEnrollment::query()->where('student_id', $applicant->id)->sole();

    expect($se->class_id)->toBe($class->id)
        ->and($se->section)->toBe('UNLIMITED')
        ->and($class->activeSeatCount())->toBe(2);
})->with([
    'zero slots' => [0],
    'null slots' => [null],
]);

it('allows authorized staff overload overrides while rejecting unauthorized or null actor overload attempts', function (): void {
    $scenario = seedLegacySeatScenario([
        ['section' => 'OVERLOAD-A', 'maximum_slots' => 1],
    ]);
    $class = $scenario['classes'][0];

    $occupant = Student::factory()->create(['school_id' => $scenario['school']->id, 'course_id' => $scenario['course']->id]);
    app(ClassEnrollmentService::class)->reserveSeat((int) $occupant->id, (int) $class->id, ['school_id' => $scenario['school']->id]);

    $unauthorizedUser = User::factory()->create(['role' => UserRole::Student]);
    $registrar = User::factory()->create(['role' => UserRole::Registrar]);
    $target = createPendingStudentSubjectEnrollment(
        $scenario['school'],
        $scenario['course'],
        $scenario['subject'],
        $scenario['school_year'],
        $scenario['semester'],
    );

    // Null actor rejected by ClassEnrollmentService
    expect(fn () => app(ClassEnrollmentService::class)->reserveSeat(
        studentId: (int) $target['student']->id,
        classId: (int) $class->id,
        forceOverload: true,
        actor: null,
    ))->toThrow(RuntimeException::class, 'not authorized');

    // Unauthorized actor rejected by ClassEnrollmentService & WaitlistService
    expect(fn () => app(ClassEnrollmentService::class)->reserveSeat(
        studentId: (int) $target['student']->id,
        classId: (int) $class->id,
        forceOverload: true,
        actor: $unauthorizedUser,
    ))->toThrow(RuntimeException::class, 'not authorized');

    expect(fn () => app(EnrollmentWaitlistService::class)->assignClass(
        subjectEnrollment: $target['subject_enrollment'],
        class: $class,
        actor: $unauthorizedUser,
        forceOverload: true,
    ))->toThrow(RuntimeException::class, 'not authorized');

    // Unauthorized actor rejected by EnrollmentAssignmentService
    $unauthorizedContext = new EnrollmentContext(
        schoolId: $scenario['school']->id,
        studentType: 'tesda',
        courseId: $scenario['course']->id,
        schoolYear: $scenario['school_year'],
        semester: $scenario['semester'],
        yearLevel: 1,
        channel: 'public',
        enrollment: $target['enrollment'],
        actor: null,
    );
    $rejected = app(EnrollmentAssignmentService::class)->assignClasses($unauthorizedContext, [
        'mode' => 'runtime_payload',
        'force_overload' => true,
        'runtime_payload' => [
            'assignments' => [['subject_id' => $scenario['subject']->id, 'class_id' => $class->id]],
        ],
    ]);
    expect($rejected->successful)->toBeFalse()
        ->and($rejected->message)->toContain('not authorized')
        ->and($class->activeSeatCount())->toBe(1);

    // Authorized staff (Registrar) succeeds
    app(EnrollmentWaitlistService::class)->assignClass(
        subjectEnrollment: $target['subject_enrollment'],
        class: $class,
        actor: $registrar,
        forceOverload: true,
    );

    expect($target['subject_enrollment']->fresh()->class_id)->toBe($class->id)
        ->and($class->activeSeatCount())->toBe(2);
});

it('falls back across multiple candidate sections and leaves SubjectEnrollment unassigned when all sections are full', function (): void {
    $scenario = seedLegacySeatScenario([
        ['section' => 'CAND-1', 'maximum_slots' => 1],
        ['section' => 'CAND-2', 'maximum_slots' => 1],
    ]);
    [$classA, $classB] = $scenario['classes'];

    // Fill CAND-1
    $occupantA = Student::factory()->create(['school_id' => $scenario['school']->id, 'course_id' => $scenario['course']->id]);
    app(ClassEnrollmentService::class)->reserveSeat((int) $occupantA->id, (int) $classA->id, ['school_id' => $scenario['school']->id]);

    // First public applicant should fall back to CAND-2
    $this->post(route('enrollment.store'), buildPublicRegistrationPayload($scenario['course']->id, 'Fallback', 'Winner'))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    $winner = Student::query()->where('first_name', 'Fallback')->where('last_name', 'Winner')->sole();
    $winnerSe = SubjectEnrollment::query()->where('student_id', $winner->id)->sole();
    expect($winnerSe->class_id)->toBe($classB->id)
        ->and($winnerSe->section)->toBe('CAND-2')
        ->and(ClassEnrollment::query()->where('student_id', $winner->id)->where('class_id', $classB->id)->activeSeat()->count())->toBe(1);

    // Second public applicant sees both CAND-1 and CAND-2 full -> unassigned SubjectEnrollment + 0 ClassEnrollment
    $this->post(route('enrollment.store'), buildPublicRegistrationPayload($scenario['course']->id, 'Overflow', 'Unassigned'))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    $unassigned = Student::query()->where('first_name', 'Overflow')->where('last_name', 'Unassigned')->sole();
    $unassignedSe = SubjectEnrollment::query()->where('student_id', $unassigned->id)->sole();

    expect($unassignedSe->class_id)->toBeNull()
        ->and($unassignedSe->section)->toBeNull()
        ->and(ClassEnrollment::query()->where('student_id', $unassigned->id)->count())->toBe(0)
        ->and($classA->activeSeatCount())->toBe(1)
        ->and($classB->activeSeatCount())->toBe(1);
});

it('promotes a waitlisted student into an open fallback candidate section when no explicit target class is provided', function (): void {
    $scenario = seedLegacySeatScenario([
        ['section' => 'WL-FULL', 'maximum_slots' => 1],
        ['section' => 'WL-OPEN', 'maximum_slots' => 1],
    ]);
    [$fullClass, $openClass] = $scenario['classes'];

    $occupant = Student::factory()->create(['school_id' => $scenario['school']->id, 'course_id' => $scenario['course']->id]);
    app(ClassEnrollmentService::class)->reserveSeat((int) $occupant->id, (int) $fullClass->id, ['school_id' => $scenario['school']->id]);

    $waiter = createPendingStudentSubjectEnrollment(
        $scenario['school'],
        $scenario['course'],
        $scenario['subject'],
        $scenario['school_year'],
        $scenario['semester'],
    );

    $waitlistService = app(EnrollmentWaitlistService::class);
    $entry = $waitlistService->addToWaitlist($waiter['subject_enrollment'], $scenario['admin']);
    $promoted = $waitlistService->promoteWaitlist($entry, $scenario['admin']);

    expect($promoted->promoted_class_id)->toBe($openClass->id)
        ->and($waiter['subject_enrollment']->fresh()->class_id)->toBe($openClass->id)
        ->and($waiter['subject_enrollment']->fresh()->section)->toBe('WL-OPEN')
        ->and($openClass->activeSeatCount())->toBe(1);
});
