<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Notifications\ClassScheduleChangedNotification;
use App\Services\ClassEnrollmentService;
use App\Services\ClassScheduleChangeNotificationService;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    $this->school = School::factory()->create();
    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);
    $this->faculty = Faculty::factory()->create(['school_id' => $this->school->id]);
    $this->facultyUser = User::factory()->create([
        'role' => UserRole::Instructor,
        'email' => $this->faculty->email,
        'record_id' => $this->faculty->id,
        'faculty_id_number' => $this->faculty->faculty_id_number,
        'school_id' => $this->school->id,
    ]);
    $this->class = Classes::factory()->create([
        'school_id' => $this->school->id,
        'faculty_id' => $this->faculty->id,
    ]);
});

it('persists canonical enrollment_status and synced boolean status on store via status string', function (string $status, bool $expectedBool): void {
    $student = Student::factory()->create(['school_id' => $this->school->id]);

    $response = $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/class-enrollments', [
            'class_id' => $this->class->id,
            'student_id' => $student->id,
            'status' => $status,
        ])
        ->assertCreated()
        ->assertJsonPath('data.enrollment_status', $status)
        ->assertJsonPath('data.status', $expectedBool);

    $enrollment = ClassEnrollment::query()->findOrFail($response->json('data.id'));

    expect($enrollment->enrollment_status)->toBe($status)
        ->and($enrollment->status)->toBe($expectedBool);
})->with([
    'enrolled' => [ClassEnrollment::STATUS_ENROLLED, true],
    'dropped' => [ClassEnrollment::STATUS_DROPPED, false],
    'withdrawn' => [ClassEnrollment::STATUS_WITHDRAWN, false],
    'incomplete' => [ClassEnrollment::STATUS_INCOMPLETE, true],
    'audit' => [ClassEnrollment::STATUS_AUDIT, true],
]);

it('persists canonical enrollment_status and synced boolean status on store via enrollment_status', function (string $status, bool $expectedBool): void {
    $student = Student::factory()->create(['school_id' => $this->school->id]);

    $response = $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/class-enrollments', [
            'class_id' => $this->class->id,
            'student_id' => $student->id,
            'enrollment_status' => $status,
        ])
        ->assertCreated()
        ->assertJsonPath('data.enrollment_status', $status)
        ->assertJsonPath('data.status', $expectedBool);

    $enrollment = ClassEnrollment::query()->findOrFail($response->json('data.id'));

    expect($enrollment->enrollment_status)->toBe($status)
        ->and($enrollment->status)->toBe($expectedBool);
})->with([
    'enrolled' => [ClassEnrollment::STATUS_ENROLLED, true],
    'dropped' => [ClassEnrollment::STATUS_DROPPED, false],
    'withdrawn' => [ClassEnrollment::STATUS_WITHDRAWN, false],
    'incomplete' => [ClassEnrollment::STATUS_INCOMPLETE, true],
    'audit' => [ClassEnrollment::STATUS_AUDIT, true],
]);

it('handles legacy boolean status inputs and default status consistently on store', function (mixed $statusInput, string $expectedStatus, bool $expectedBool): void {
    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $payload = [
        'class_id' => $this->class->id,
        'student_id' => $student->id,
    ];

    if ($statusInput !== '__omitted__') {
        $payload['status'] = $statusInput;
    }

    $response = $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/class-enrollments', $payload)
        ->assertCreated()
        ->assertJsonPath('data.enrollment_status', $expectedStatus)
        ->assertJsonPath('data.status', $expectedBool);

    $enrollment = ClassEnrollment::query()->findOrFail($response->json('data.id'));

    expect($enrollment->enrollment_status)->toBe($expectedStatus)
        ->and($enrollment->status)->toBe($expectedBool);
})->with([
    'omitted defaults to enrolled' => ['__omitted__', ClassEnrollment::STATUS_ENROLLED, true],
    'null defaults to enrolled' => [null, ClassEnrollment::STATUS_ENROLLED, true],
    'boolean true' => [true, ClassEnrollment::STATUS_ENROLLED, true],
    'boolean false' => [false, ClassEnrollment::STATUS_DROPPED, false],
    'integer 1' => [1, ClassEnrollment::STATUS_ENROLLED, true],
    'integer 0' => [0, ClassEnrollment::STATUS_DROPPED, false],
    'string true' => ['true', ClassEnrollment::STATUS_ENROLLED, true],
    'string false' => ['false', ClassEnrollment::STATUS_DROPPED, false],
    'string 1' => ['1', ClassEnrollment::STATUS_ENROLLED, true],
    'string 0' => ['0', ClassEnrollment::STATUS_DROPPED, false],
]);

it('updates both enrollment_status and boolean status atomically for every canonical state', function (string $field, string $targetStatus, bool $expectedBool): void {
    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $enrollment = ClassEnrollment::factory()->create([
        'school_id' => $this->school->id,
        'class_id' => $this->class->id,
        'student_id' => $student->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->putJson("/api/class-enrollments/{$enrollment->id}", [
            $field => $targetStatus,
            'status_reason' => 'Updated via API contract test',
        ])
        ->assertOk()
        ->assertJsonPath('data.enrollment_status', $targetStatus)
        ->assertJsonPath('data.status', $expectedBool)
        ->assertJsonPath('data.status_reason', 'Updated via API contract test');

    $fresh = $enrollment->fresh();
    expect($fresh->enrollment_status)->toBe($targetStatus)
        ->and($fresh->status)->toBe($expectedBool)
        ->and($fresh->status_reason)->toBe('Updated via API contract test');
})->with([
    'status=enrolled' => ['status', ClassEnrollment::STATUS_ENROLLED, true],
    'status=dropped' => ['status', ClassEnrollment::STATUS_DROPPED, false],
    'status=withdrawn' => ['status', ClassEnrollment::STATUS_WITHDRAWN, false],
    'status=incomplete' => ['status', ClassEnrollment::STATUS_INCOMPLETE, true],
    'status=audit' => ['status', ClassEnrollment::STATUS_AUDIT, true],
    'enrollment_status=enrolled' => ['enrollment_status', ClassEnrollment::STATUS_ENROLLED, true],
    'enrollment_status=dropped' => ['enrollment_status', ClassEnrollment::STATUS_DROPPED, false],
    'enrollment_status=withdrawn' => ['enrollment_status', ClassEnrollment::STATUS_WITHDRAWN, false],
    'enrollment_status=incomplete' => ['enrollment_status', ClassEnrollment::STATUS_INCOMPLETE, true],
    'enrollment_status=audit' => ['enrollment_status', ClassEnrollment::STATUS_AUDIT, true],
]);

it('preserves detailed states on same-polarity legacy boolean updates and ignores omitted or null status fields', function (): void {
    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $audit = ClassEnrollment::factory()->create([
        'school_id' => $this->school->id,
        'class_id' => $this->class->id,
        'student_id' => $student->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_AUDIT,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->patchJson("/api/class-enrollments/{$audit->id}", ['status' => true])
        ->assertOk()
        ->assertJsonPath('data.enrollment_status', ClassEnrollment::STATUS_AUDIT)
        ->assertJsonPath('data.status', true);

    $this->actingAs($this->admin, 'sanctum')
        ->patchJson("/api/class-enrollments/{$audit->id}", ['remarks' => 'Keeping audit', 'status' => null, 'enrollment_status' => null])
        ->assertOk()
        ->assertJsonPath('data.enrollment_status', ClassEnrollment::STATUS_AUDIT)
        ->assertJsonPath('data.status', true)
        ->assertJsonPath('data.remarks', 'Keeping audit');

    $withdrawn = ClassEnrollment::factory()->create([
        'school_id' => $this->school->id,
        'class_id' => $this->class->id,
        'student_id' => Student::factory()->create(['school_id' => $this->school->id])->id,
        'status' => false,
        'enrollment_status' => ClassEnrollment::STATUS_WITHDRAWN,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->patchJson("/api/class-enrollments/{$withdrawn->id}", ['status' => false])
        ->assertOk()
        ->assertJsonPath('data.enrollment_status', ClassEnrollment::STATUS_WITHDRAWN)
        ->assertJsonPath('data.status', false);

    $this->actingAs($this->admin, 'sanctum')
        ->patchJson("/api/class-enrollments/{$withdrawn->id}", ['status' => true])
        ->assertOk()
        ->assertJsonPath('data.enrollment_status', ClassEnrollment::STATUS_ENROLLED)
        ->assertJsonPath('data.status', true);
});

it('accepts matching status and enrollment_status pairs and rejects conflicting or invalid values with 422', function (): void {
    $student = Student::factory()->create(['school_id' => $this->school->id]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/class-enrollments', [
            'class_id' => $this->class->id,
            'student_id' => $student->id,
            'status' => false,
            'enrollment_status' => ClassEnrollment::STATUS_WITHDRAWN,
        ])
        ->assertCreated()
        ->assertJsonPath('data.enrollment_status', ClassEnrollment::STATUS_WITHDRAWN)
        ->assertJsonPath('data.status', false);

    $otherStudent = Student::factory()->create(['school_id' => $this->school->id]);

    foreach ([
        ['status' => true, 'enrollment_status' => ClassEnrollment::STATUS_DROPPED],
        ['status' => false, 'enrollment_status' => ClassEnrollment::STATUS_AUDIT],
        ['status' => ClassEnrollment::STATUS_ENROLLED, 'enrollment_status' => ClassEnrollment::STATUS_WITHDRAWN],
        ['status' => 'completed'],
        ['enrollment_status' => 'completed'],
        ['status' => 'invalid'],
        ['enrollment_status' => 'invalid'],
        ['status' => ['dropped']],
        ['status' => 2],
    ] as $badFields) {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/class-enrollments', [
                'class_id' => $this->class->id,
                'student_id' => $otherStudent->id,
                ...$badFields,
            ])
            ->assertUnprocessable();
    }

    $existing = ClassEnrollment::factory()->create([
        'school_id' => $this->school->id,
        'class_id' => $this->class->id,
        'student_id' => $otherStudent->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->putJson("/api/class-enrollments/{$existing->id}", [
            'status' => true,
            'enrollment_status' => ClassEnrollment::STATUS_DROPPED,
        ])
        ->assertUnprocessable();
});

it('filters index and byClass accurately across canonical states and legacy inconsistent rows', function (): void {
    $createRow = function (bool $status, ?string $enrollmentStatus): ClassEnrollment {
        return ClassEnrollment::factory()->create([
            'school_id' => $this->school->id,
            'class_id' => $this->class->id,
            'student_id' => Student::factory()->create(['school_id' => $this->school->id])->id,
            'status' => $status,
            'enrollment_status' => $enrollmentStatus,
        ]);
    };

    $enrolled = $createRow(true, ClassEnrollment::STATUS_ENROLLED);
    $incomplete = $createRow(true, ClassEnrollment::STATUS_INCOMPLETE);
    $audit = $createRow(true, ClassEnrollment::STATUS_AUDIT);
    $dropped = $createRow(false, ClassEnrollment::STATUS_DROPPED);
    $droppedWithTrueBool = $createRow(true, ClassEnrollment::STATUS_DROPPED);
    $legacyInactiveEnrolled = $createRow(false, ClassEnrollment::STATUS_ENROLLED);
    $legacyInactiveAudit = $createRow(false, ClassEnrollment::STATUS_AUDIT);
    $withdrawn = $createRow(false, ClassEnrollment::STATUS_WITHDRAWN);
    $withdrawnWithTrueBool = $createRow(true, ClassEnrollment::STATUS_WITHDRAWN);

    $expected = [
        ClassEnrollment::STATUS_ENROLLED => [$enrolled->id],
        ClassEnrollment::STATUS_INCOMPLETE => [$incomplete->id],
        ClassEnrollment::STATUS_AUDIT => [$audit->id],
        ClassEnrollment::STATUS_DROPPED => [
            $dropped->id,
            $droppedWithTrueBool->id,
            $legacyInactiveEnrolled->id,
            $legacyInactiveAudit->id,
        ],
        ClassEnrollment::STATUS_WITHDRAWN => [
            $withdrawn->id,
            $withdrawnWithTrueBool->id,
        ],
    ];

    foreach ($expected as $state => $ids) {
        sort($ids);

        foreach (['status', 'enrollment_status'] as $param) {
            foreach ([
                "/api/class-enrollments?class_id={$this->class->id}&{$param}={$state}&per_page=100",
                "/api/class-enrollments/class/{$this->class->id}?{$param}={$state}&per_page=100",
            ] as $url) {
                $response = $this->actingAs($this->admin, 'sanctum')
                    ->getJson($url)
                    ->assertOk();

                $returnedIds = collect($response->json('data'))->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
                expect($returnedIds)->toBe($ids, "Mismatch for {$url}");

                foreach ($response->json('data') as $row) {
                    expect($row['enrollment_status'])->toBe($state)
                        ->and($row['status'])->toBe(ClassEnrollment::statusBooleanFor($state));
                }
            }
        }
    }

    $activeIds = collect([$enrolled->id, $incomplete->id, $audit->id])->sort()->values()->all();
    $inactiveIds = collect([
        $dropped->id,
        $droppedWithTrueBool->id,
        $legacyInactiveEnrolled->id,
        $legacyInactiveAudit->id,
        $withdrawn->id,
        $withdrawnWithTrueBool->id,
    ])->sort()->values()->all();

    foreach (['true', '1'] as $truthy) {
        $returned = collect(
            $this->actingAs($this->admin, 'sanctum')
                ->getJson("/api/class-enrollments?class_id={$this->class->id}&status={$truthy}&per_page=100")
                ->assertOk()
                ->json('data')
        )->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();

        expect($returned)->toBe($activeIds);
    }

    foreach (['false', '0'] as $falsy) {
        $returned = collect(
            $this->actingAs($this->admin, 'sanctum')
                ->getJson("/api/class-enrollments?class_id={$this->class->id}&status={$falsy}&per_page=100")
                ->assertOk()
                ->json('data')
        )->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();

        expect($returned)->toBe($inactiveIds);
    }

    // Invalid and conflicting filters return 422 instead of comparing strings to booleans
    foreach ([
        "/api/class-enrollments?class_id={$this->class->id}&status=completed",
        "/api/class-enrollments?class_id={$this->class->id}&status=bogus",
        "/api/class-enrollments?class_id={$this->class->id}&status=enrolled&enrollment_status=dropped",
        "/api/class-enrollments/class/{$this->class->id}?status=true&enrollment_status=dropped",
    ] as $invalidUrl) {
        $this->actingAs($this->admin, 'sanctum')
            ->getJson($invalidUrl)
            ->assertUnprocessable();
    }
});

it('hides status_reason from students while returning consistent resolved status fields', function (): void {
    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
    ]);
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $studentUser->id,
        'email' => $studentUser->email,
    ]);
    $enrollment = ClassEnrollment::factory()->create([
        'school_id' => $this->school->id,
        'class_id' => $this->class->id,
        'student_id' => $student->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_DROPPED,
        'status_reason' => 'Internal registrar note',
    ]);

    $this->actingAs($studentUser, 'sanctum')
        ->getJson("/api/class-enrollments/{$enrollment->id}")
        ->assertOk()
        ->assertJsonPath('data.enrollment_status', ClassEnrollment::STATUS_DROPPED)
        ->assertJsonPath('data.status', false)
        ->assertJsonPath('data.status_reason', null);
});

it('never casts string statuses to truthy booleans in ClassEnrollmentService', function (): void {
    $service = app(ClassEnrollmentService::class);
    $studentA = Student::factory()->create(['school_id' => $this->school->id]);

    $created = $service->enrollOnce((int) $studentA->id, (int) $this->class->id, [
        'status' => ClassEnrollment::STATUS_DROPPED,
    ]);
    expect($created->fresh()->enrollment_status)->toBe(ClassEnrollment::STATUS_DROPPED)
        ->and($created->fresh()->status)->toBeFalse();

    $updated = $service->enrollOnce((int) $studentA->id, (int) $this->class->id, [
        'status' => ClassEnrollment::STATUS_WITHDRAWN,
    ]);
    expect($updated->id)->toBe($created->id)
        ->and($updated->fresh()->enrollment_status)->toBe(ClassEnrollment::STATUS_WITHDRAWN)
        ->and($updated->fresh()->status)->toBeFalse();

    $reenrolled = $service->enrollOnce((int) $studentA->id, (int) $this->class->id, [
        'enrollment_status' => ClassEnrollment::STATUS_AUDIT,
    ]);
    expect($reenrolled->fresh()->enrollment_status)->toBe(ClassEnrollment::STATUS_AUDIT)
        ->and($reenrolled->fresh()->status)->toBeTrue();

    $droppedAgain = $service->enrollOnce((int) $studentA->id, (int) $this->class->id, [
        'enrollment_status' => ClassEnrollment::STATUS_DROPPED,
    ]);
    expect($droppedAgain->fresh()->enrollment_status)->toBe(ClassEnrollment::STATUS_DROPPED)
        ->and($droppedAgain->fresh()->status)->toBeFalse();

    expect(fn () => $service->enrollOnce((int) $studentA->id, (int) $this->class->id, [
        'status' => 'completed',
    ]))->toThrow(InvalidArgumentException::class);
});

it('excludes dropped, withdrawn, and legacy inactive enrollments from schedule change notifications', function (): void {
    Notification::fake();
    Cache::flush();

    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
    ]);

    $course = Course::query()->create([
        'school_id' => $this->school->id,
        'code' => 'BSIT',
        'title' => 'BS Information Technology',
        'department' => 'CCS',
        'units' => 150,
        'year_level' => 4,
        'semester' => 1,
        'is_active' => true,
    ]);
    $subject = Subject::withoutSchoolScope()->create([
        'school_id' => $this->school->id,
        'classification' => 'internal',
        'code' => 'IT 101',
        'title' => 'Intro to Computing',
        'units' => 3,
        'lecture' => 2,
        'laboratory' => 1,
        'course_id' => $course->id,
        'academic_year' => 1,
        'semester' => 1,
    ]);
    $room = Room::withoutSchoolScope()->create([
        'school_id' => $this->school->id,
        'name' => 'Lab 101',
        'class_code' => 'L101',
        'building' => 'Main',
        'capacity' => 40,
        'is_active' => true,
    ]);
    $class = Classes::withoutSchoolScope()->create([
        'school_id' => $this->school->id,
        'subject_id' => $subject->id,
        'subject_code' => 'IT 101',
        'section' => 'A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'room_id' => $room->id,
        'maximum_slots' => 40,
    ]);
    $schedule = Schedule::query()->create([
        'class_id' => $class->id,
        'subject_id' => $subject->id,
        'room_id' => $room->id,
        'day_of_week' => 'Thursday',
        'start_time' => '09:00:00',
        'end_time' => '10:30:00',
        'delivery_mode' => 'face_to_face',
        'status' => 'published',
    ]);

    $makeStudentWithEnrollment = function (string $key, bool $status, string $enrollmentStatus) use ($course, $class): array {
        $user = User::factory()->create([
            'role' => UserRole::Student,
            'school_id' => $this->school->id,
            'email' => "{$key}@example.test",
        ]);
        $student = Student::withoutSchoolScope()->create([
            'school_id' => $this->school->id,
            'institution_id' => $this->school->id,
            'user_id' => $user->id,
            'student_id' => sprintf('2026-%04d', $user->id),
            'first_name' => mb_ucfirst($key),
            'last_name' => 'Tester',
            'birth_date' => '2005-01-01',
            'gender' => 'Female',
            'status' => StudentStatus::Enrolled->value,
            'email' => $user->email,
            'course_id' => $course->id,
            'academic_year' => 1,
        ]);
        ClassEnrollment::factory()->create([
            'school_id' => $this->school->id,
            'class_id' => $class->id,
            'student_id' => $student->id,
            'status' => $status,
            'enrollment_status' => $enrollmentStatus,
        ]);

        return ['user' => $user, 'student' => $student];
    };

    $enrolled = $makeStudentWithEnrollment('enrolled', true, ClassEnrollment::STATUS_ENROLLED);
    $incomplete = $makeStudentWithEnrollment('incomplete', true, ClassEnrollment::STATUS_INCOMPLETE);
    $audit = $makeStudentWithEnrollment('audit', true, ClassEnrollment::STATUS_AUDIT);
    $dropped = $makeStudentWithEnrollment('dropped', false, ClassEnrollment::STATUS_DROPPED);
    $droppedBoolTrue = $makeStudentWithEnrollment('dropped-true', true, ClassEnrollment::STATUS_DROPPED);
    $withdrawn = $makeStudentWithEnrollment('withdrawn', false, ClassEnrollment::STATUS_WITHDRAWN);
    $withdrawnBoolTrue = $makeStudentWithEnrollment('withdrawn-true', true, ClassEnrollment::STATUS_WITHDRAWN);
    $legacyInactive = $makeStudentWithEnrollment('legacy-false', false, ClassEnrollment::STATUS_ENROLLED);

    $scheduleService = app(ClassScheduleChangeNotificationService::class);
    $snapshot = $scheduleService->snapshot($class);
    $schedule->update(['start_time' => '10:00:00']);
    $scheduleService->notifyIfChanged($class, $snapshot, null, false);

    $notifiedIds = $class->scheduleChanges()->firstOrFail()
        ->studentNotifications()
        ->pluck('student_id')
        ->map(fn ($id): int => (int) $id)
        ->sort()
        ->values()
        ->all();

    $expectedEligibleIds = collect([
        $enrolled['student']->id,
        $incomplete['student']->id,
        $audit['student']->id,
    ])->sort()->values()->all();

    expect($notifiedIds)->toBe($expectedEligibleIds);
    expect($scheduleService->notifyPendingForClass($class))->toBe([
        'count' => 3,
        'recipients' => 6,
        'failed' => 0,
    ]);
    Notification::assertSentOnDemandTimes(ClassScheduleChangedNotification::class, 3);
    foreach ([$enrolled, $incomplete, $audit] as $eligible) {
        Notification::assertSentTo($eligible['user'], ClassScheduleChangedNotification::class);
    }
    foreach ([$dropped, $droppedBoolTrue, $withdrawn, $withdrawnBoolTrue, $legacyInactive] as $ineligible) {
        Notification::assertNotSentTo($ineligible['user'], ClassScheduleChangedNotification::class);
    }
});

it('excludes dropped, withdrawn, and legacy inactive enrollments from daily student class reminders', function (): void {
    Cache::flush();

    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
    ]);

    $course = Course::query()->create([
        'school_id' => $this->school->id,
        'code' => 'BSIT',
        'title' => 'BS Information Technology',
        'department' => 'CCS',
        'units' => 150,
        'year_level' => 4,
        'semester' => 1,
        'is_active' => true,
    ]);
    $subject = Subject::withoutSchoolScope()->create([
        'school_id' => $this->school->id,
        'classification' => 'internal',
        'code' => 'IT 102',
        'title' => 'Data Structures',
        'units' => 3,
        'lecture' => 2,
        'laboratory' => 1,
        'course_id' => $course->id,
        'academic_year' => 1,
        'semester' => 1,
    ]);
    $room = Room::withoutSchoolScope()->create([
        'school_id' => $this->school->id,
        'name' => 'Lab 102',
        'class_code' => 'L102',
        'building' => 'Main',
        'capacity' => 40,
        'is_active' => true,
    ]);
    $class = Classes::withoutSchoolScope()->create([
        'school_id' => $this->school->id,
        'subject_id' => $subject->id,
        'subject_code' => 'IT 102',
        'section' => 'A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'room_id' => $room->id,
        'maximum_slots' => 40,
    ]);
    Schedule::query()->create([
        'class_id' => $class->id,
        'subject_id' => $subject->id,
        'room_id' => $room->id,
        'day_of_week' => 'Thursday',
        'start_time' => '09:00:00',
        'end_time' => '10:30:00',
        'delivery_mode' => 'face_to_face',
        'status' => 'published',
    ]);

    $makeStudentWithEnrollment = function (string $key, bool $status, string $enrollmentStatus) use ($course, $class): array {
        $user = User::factory()->create([
            'role' => UserRole::Student,
            'school_id' => $this->school->id,
            'email' => "reminder-{$key}@example.test",
        ]);
        $student = Student::withoutSchoolScope()->create([
            'school_id' => $this->school->id,
            'institution_id' => $this->school->id,
            'user_id' => $user->id,
            'student_id' => sprintf('2026-%04d', $user->id),
            'first_name' => mb_ucfirst($key),
            'last_name' => 'Reminder',
            'birth_date' => '2005-01-01',
            'gender' => 'Female',
            'status' => StudentStatus::Enrolled->value,
            'email' => $user->email,
            'course_id' => $course->id,
            'academic_year' => 1,
        ]);
        ClassEnrollment::factory()->create([
            'school_id' => $this->school->id,
            'class_id' => $class->id,
            'student_id' => $student->id,
            'status' => $status,
            'enrollment_status' => $enrollmentStatus,
        ]);

        return ['user' => $user, 'student' => $student];
    };

    $enrolled = $makeStudentWithEnrollment('enrolled', true, ClassEnrollment::STATUS_ENROLLED);
    $incomplete = $makeStudentWithEnrollment('incomplete', true, ClassEnrollment::STATUS_INCOMPLETE);
    $audit = $makeStudentWithEnrollment('audit', true, ClassEnrollment::STATUS_AUDIT);
    $dropped = $makeStudentWithEnrollment('dropped', false, ClassEnrollment::STATUS_DROPPED);
    $droppedBoolTrue = $makeStudentWithEnrollment('dropped-true', true, ClassEnrollment::STATUS_DROPPED);
    $withdrawn = $makeStudentWithEnrollment('withdrawn', false, ClassEnrollment::STATUS_WITHDRAWN);
    $withdrawnBoolTrue = $makeStudentWithEnrollment('withdrawn-true', true, ClassEnrollment::STATUS_WITHDRAWN);
    $legacyInactive = $makeStudentWithEnrollment('legacy-false', false, ClassEnrollment::STATUS_ENROLLED);

    $this->artisan('students:send-class-reminders', ['--now' => '2026-12-03 07:05'])
        ->assertSuccessful();

    foreach ([$enrolled, $incomplete, $audit] as $eligible) {
        expect($eligible['user']->notifications()->count())->toBe(1);
    }

    foreach ([$dropped, $droppedBoolTrue, $withdrawn, $withdrawnBoolTrue, $legacyInactive] as $ineligible) {
        expect($ineligible['user']->notifications()->count())->toBe(0);
    }
});

it('compiles strictly typed PostgreSQL queries without comparing text to boolean status column', function (): void {
    $connection = new Connection(static fn () => null);
    $connection->setQueryGrammar(new PostgresGrammar($connection));
    $connection->setPostProcessor(new PostgresProcessor);

    $cases = [
        fn () => ClassEnrollment::applyResolvedStatusFilter($connection->table('class_enrollments'), ClassEnrollment::STATUS_ENROLLED),
        fn () => ClassEnrollment::applyResolvedStatusFilter($connection->table('class_enrollments'), ClassEnrollment::STATUS_DROPPED),
        fn () => ClassEnrollment::applyResolvedStatusFilter($connection->table('class_enrollments'), ClassEnrollment::STATUS_WITHDRAWN),
        fn () => ClassEnrollment::applyResolvedStatusFilter($connection->table('class_enrollments'), ClassEnrollment::STATUS_INCOMPLETE),
        fn () => ClassEnrollment::applyResolvedStatusFilter($connection->table('class_enrollments'), ClassEnrollment::STATUS_AUDIT),
        fn () => ClassEnrollment::applyLegacyActiveFilter($connection->table('class_enrollments'), true),
        fn () => ClassEnrollment::applyLegacyActiveFilter($connection->table('class_enrollments'), false),
    ];

    foreach ($cases as $buildQuery) {
        $query = $buildQuery();
        $sql = $query->toSql();
        $bindings = $query->getBindings();

        expect($sql)->not->toMatch('/"class_enrollments"\."status"\s*=\s*\'/');

        foreach ($bindings as $binding) {
            if (is_bool($binding)) {
                continue;
            }

            expect($binding)->toBeIn(ClassEnrollment::ENROLLMENT_STATUSES);
        }

        // Every predicate against the boolean status column must use a boolean binding.
        preg_match_all('/"class_enrollments"\."(status|enrollment_status)"\s*(?:=|!=|(?:not\s+)?in\s*\(([^)]+)\))/i', $sql, $matches, PREG_SET_ORDER);
        $bindingIndex = 0;
        foreach ($matches as $match) {
            $column = $match[1];
            $count = isset($match[2]) && $match[2] !== '' ? mb_substr_count($match[2], '?') : 1;
            $slice = array_slice($bindings, $bindingIndex, $count);
            $bindingIndex += $count;

            if ($column === 'status') {
                foreach ($slice as $value) {
                    expect($value)->toBeBool();
                }
            } else {
                foreach ($slice as $value) {
                    expect($value)->toBeString()->toBeIn(ClassEnrollment::ENROLLMENT_STATUSES);
                }
            }
        }
    }
});
