<?php

declare(strict_types=1);

use App\Data\Enrollment\EnrollmentContext;
use App\Enrollment\EnrollmentAssignmentService;
use App\Models\Classes;
use App\Models\EnrollmentClassWaitlist;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\ClassEnrollmentService;
use App\Services\EnrollmentWaitlistService;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Runs one seat-reservation operation in its own process so concurrency tests
 * can exercise genuinely independent database connections across public
 * registration, waitlist assignment/promotion, policy assignment, and direct
 * ClassEnrollmentService reservations.
 */
$root = dirname(__DIR__, 2);

require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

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
        'scout.driver' => 'database',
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
    $operation = (string) ($payload['operation'] ?? '');

    $result = match ($operation) {
        'public_register' => (function () use ($app, $payload): array {
            /** @var HttpKernel $httpKernel */
            $httpKernel = $app->make(HttpKernel::class);
            /** @var array<string, mixed> $formData */
            $formData = is_array($payload['form_data'] ?? null) ? $payload['form_data'] : [];

            $request = Request::create(
                uri: '/enrollment',
                method: 'POST',
                parameters: $formData,
                server: ['HTTP_ACCEPT' => 'text/html', 'REMOTE_ADDR' => (string) ($payload['remote_addr'] ?? '127.0.0.1')],
            );

            $response = $httpKernel->handle($request);
            $httpKernel->terminate($request, $response);

            $exception = property_exists($response, 'exception') ? $response->exception : null;
            if ($exception instanceof Throwable) {
                throw $exception;
            }

            $flash = $request->hasSession() ? $request->session()->get('flash') : null;
            $errors = $request->hasSession() && $request->session()->has('errors')
                ? $request->session()->get('errors')->getBag('default')->toArray()
                : [];

            $student = Student::withoutSchoolScope()
                ->where('first_name', (string) ($formData['first_name'] ?? ''))
                ->where('last_name', (string) ($formData['last_name'] ?? ''))
                ->latest('id')
                ->first();

            $subjectEnrollment = $student instanceof Student
                ? SubjectEnrollment::withoutSchoolScope()
                    ->where('student_id', $student->id)
                    ->latest('id')
                    ->first()
                : null;

            return [
                'ok' => $response->getStatusCode() === 302 && is_array($flash) && isset($flash['success']) && $errors === [],
                'status' => $response->getStatusCode(),
                'flash' => $flash,
                'errors' => $errors,
                'student_id' => $student?->id,
                'class_id' => $subjectEnrollment?->class_id,
                'section' => $subjectEnrollment?->section,
            ];
        })(),
        'waitlist_assign' => (function () use ($payload): array {
            $service = app(EnrollmentWaitlistService::class);
            $actor = User::query()->findOrFail((int) $payload['actor_id']);
            $subjectEnrollment = SubjectEnrollment::query()->findOrFail((int) $payload['subject_enrollment_id']);
            $class = Classes::query()->findOrFail((int) $payload['class_id']);

            $service->assignClass(
                subjectEnrollment: $subjectEnrollment,
                class: $class,
                actor: $actor,
                forceOverload: (bool) ($payload['force_overload'] ?? false),
            );

            $fresh = $subjectEnrollment->fresh();

            return [
                'ok' => true,
                'class_id' => $fresh?->class_id,
                'section' => $fresh?->section,
            ];
        })(),
        'waitlist_promote' => (function () use ($payload): array {
            $service = app(EnrollmentWaitlistService::class);
            $actor = User::query()->findOrFail((int) $payload['actor_id']);
            $waitlist = EnrollmentClassWaitlist::query()->findOrFail((int) $payload['waitlist_id']);
            $targetClassId = isset($payload['target_class_id']) ? (int) $payload['target_class_id'] : null;

            $updated = $service->promoteWaitlist(
                waitlist: $waitlist,
                actor: $actor,
                targetClassId: $targetClassId,
                forceOverload: (bool) ($payload['force_overload'] ?? false),
            );

            return [
                'ok' => true,
                'promoted_class_id' => $updated->promoted_class_id,
                'status' => $updated->status,
            ];
        })(),
        'policy_assign' => (function () use ($payload): array {
            $service = app(EnrollmentAssignmentService::class);
            $enrollment = StudentEnrollment::withoutSchoolScope()->findOrFail((int) $payload['enrollment_id']);
            $actor = isset($payload['actor_id']) ? User::query()->find((int) $payload['actor_id']) : null;
            /** @var array<string, mixed> $configuration */
            $configuration = is_array($payload['configuration'] ?? null)
                ? $payload['configuration']
                : ['mode' => 'first_available'];

            $context = new EnrollmentContext(
                schoolId: $enrollment->school_id !== null ? (int) $enrollment->school_id : null,
                studentType: null,
                courseId: $enrollment->course_id !== null ? (int) $enrollment->course_id : null,
                schoolYear: (string) $enrollment->school_year,
                semester: (int) $enrollment->semester,
                yearLevel: $enrollment->academic_year !== null ? (int) $enrollment->academic_year : null,
                channel: (string) ($payload['channel'] ?? 'administrator'),
                enrollment: $enrollment,
                actor: $actor instanceof User ? $actor : null,
            );

            $actionResult = $service->assignClasses($context, $configuration);

            return [
                'ok' => $actionResult->successful,
                'message' => $actionResult->message,
                'assignments' => $actionResult->metadata['assignments'] ?? [],
            ];
        })(),
        'reserve_seat' => (function () use ($payload): array {
            $service = app(ClassEnrollmentService::class);
            $actor = isset($payload['actor_id']) ? User::query()->find((int) $payload['actor_id']) : null;
            $reserved = $service->reserveSeat(
                studentId: (int) $payload['student_id'],
                classId: (int) $payload['class_id'],
                attributes: is_array($payload['attributes'] ?? null) ? $payload['attributes'] : [],
                forceOverload: (bool) ($payload['force_overload'] ?? false),
                actor: $actor instanceof User ? $actor : null,
                restoreTrashed: (bool) ($payload['restore_trashed'] ?? false),
            );

            return [
                'ok' => true,
                'enrollment_id' => (int) $reserved['enrollment']->id,
                'class_id' => (int) $reserved['class']->id,
                'already_active' => (bool) $reserved['already_active'],
                'overloaded' => (bool) $reserved['overloaded'],
            ];
        })(),
        default => throw new InvalidArgumentException("Unknown seat reservation worker operation [{$operation}]."),
    };
} catch (Throwable $exception) {
    $result = [
        'ok' => false,
        'error' => $exception::class,
        'message' => $exception->getMessage(),
    ];
}

file_put_contents($resultFile, json_encode($result, JSON_THROW_ON_ERROR));
