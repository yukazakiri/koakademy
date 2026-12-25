<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\ClassAttendanceSession;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->schoolA = School::factory()->create(['is_active' => true]);
    $this->schoolB = School::factory()->create(['is_active' => true]);

    $this->roomA = Room::factory()->create([
        'school_id' => $this->schoolA->id,
        'name' => 'Alpha Room 101',
        'class_code' => 'A-101',
    ]);
    $this->roomB = Room::factory()->create([
        'school_id' => $this->schoolA->id,
        'name' => 'Secret Faculty B Room',
        'class_code' => 'B-202',
    ]);
    $this->roomOtherSchool = Room::factory()->create([
        'school_id' => $this->schoolB->id,
        'name' => 'Foreign School Room 999',
        'class_code' => 'FS-999',
    ]);

    $courseA = Course::factory()->create(['school_id' => $this->schoolA->id]);
    $subjectA = Subject::factory()->create([
        'school_id' => $this->schoolA->id,
        'course_id' => $courseA->id,
        'code' => 'CS101',
    ]);

    $courseB = Course::factory()->create(['school_id' => $this->schoolB->id]);
    $subjectB = Subject::factory()->create([
        'school_id' => $this->schoolB->id,
        'course_id' => $courseB->id,
        'code' => 'MATH201',
    ]);

    $this->facultyA = Faculty::factory()->create([
        'school_id' => $this->schoolA->id,
        'email' => 'faculty.a.attendance@example.com',
        'faculty_id_number' => 'FAC-ATT-001',
    ]);
    $this->userA = User::factory()->create([
        'role' => UserRole::Instructor,
        'email' => $this->facultyA->email,
        'faculty_id_number' => $this->facultyA->faculty_id_number,
        'record_id' => $this->facultyA->id,
        'school_id' => $this->schoolA->id,
    ]);
    $this->userA->organizations()->syncWithoutDetaching([$this->schoolA->id => ['is_primary' => true]]);

    $this->facultyB = Faculty::factory()->create([
        'school_id' => $this->schoolA->id,
        'email' => 'faculty.b.attendance@example.com',
        'faculty_id_number' => 'FAC-ATT-002',
    ]);
    $this->userB = User::factory()->create([
        'role' => UserRole::Instructor,
        'email' => $this->facultyB->email,
        'faculty_id_number' => $this->facultyB->faculty_id_number,
        'record_id' => $this->facultyB->id,
        'school_id' => $this->schoolA->id,
    ]);
    $this->userB->organizations()->syncWithoutDetaching([$this->schoolA->id => ['is_primary' => true]]);

    $this->facultyOtherSchool = Faculty::factory()->create([
        'school_id' => $this->schoolB->id,
        'email' => 'faculty.other.attendance@example.com',
        'faculty_id_number' => 'FAC-ATT-003',
    ]);
    $this->userOtherSchool = User::factory()->create([
        'role' => UserRole::Instructor,
        'email' => $this->facultyOtherSchool->email,
        'faculty_id_number' => $this->facultyOtherSchool->faculty_id_number,
        'record_id' => $this->facultyOtherSchool->id,
        'school_id' => $this->schoolB->id,
    ]);
    $this->userOtherSchool->organizations()->syncWithoutDetaching([$this->schoolB->id => ['is_primary' => true]]);

    $this->classA = Classes::factory()->create([
        'school_id' => $this->schoolA->id,
        'faculty_id' => $this->facultyA->id,
        'room_id' => $this->roomA->id,
        'subject_id' => $subjectA->id,
        'subject_code' => 'CS101',
        'section' => 'A',
        'school_year' => '2026 - 2027',
        'semester' => '1',
        'start_date' => '2026-12-01',
    ]);

    $this->classB = Classes::factory()->create([
        'school_id' => $this->schoolA->id,
        'faculty_id' => $this->facultyB->id,
        'room_id' => $this->roomB->id,
        'subject_id' => $subjectA->id,
        'subject_code' => 'CS101',
        'section' => 'B',
        'school_year' => '2026 - 2027',
        'semester' => '1',
        'start_date' => '2026-12-01',
    ]);

    $this->classOtherSchool = Classes::factory()->create([
        'school_id' => $this->schoolB->id,
        'faculty_id' => $this->facultyOtherSchool->id,
        'room_id' => $this->roomOtherSchool->id,
        'subject_id' => $subjectB->id,
        'subject_code' => 'MATH201',
        'section' => 'X',
        'school_year' => '2026 - 2027',
        'semester' => '1',
        'start_date' => '2026-12-01',
    ]);

    $this->scheduleA = Schedule::factory()->create([
        'class_id' => $this->classA->id,
        'room_id' => $this->roomA->id,
        'day_of_week' => 'Monday',
        'start_time' => '08:00',
        'end_time' => '09:30',
    ]);

    $this->scheduleB = Schedule::factory()->create([
        'class_id' => $this->classB->id,
        'room_id' => $this->roomB->id,
        'day_of_week' => 'Tuesday',
        'start_time' => '10:00',
        'end_time' => '11:30',
    ]);

    $this->scheduleOtherSchool = Schedule::factory()->create([
        'class_id' => $this->classOtherSchool->id,
        'room_id' => $this->roomOtherSchool->id,
        'day_of_week' => 'Wednesday',
        'start_time' => '13:00',
        'end_time' => '14:30',
    ]);

    $this->softDeletedScheduleA = Schedule::factory()->create([
        'class_id' => $this->classA->id,
        'room_id' => $this->roomA->id,
        'day_of_week' => 'Thursday',
        'start_time' => '15:00',
        'end_time' => '16:30',
    ]);
    $this->softDeletedScheduleA->delete();
});

it('creates and lists an attendance session with an owned schedule and compatible date', function (): void {
    Sanctum::actingAs($this->userA, ['mobile:read', 'mobile:write']);

    // 2026-12-07 is a Monday
    $this->postJson(route('api.faculty.store-attendance-session', ['classId' => $this->classA->id]), [
        'session_date' => '2026-12-07',
        'starts_at' => '08:00',
        'ends_at' => '09:30',
        'schedule_id' => $this->scheduleA->id,
        'topic' => 'Owned schedule lecture',
    ])
        ->assertCreated()
        ->assertJsonPath('data.class_id', $this->classA->id)
        ->assertJsonPath('data.session_date', '2026-12-07')
        ->assertJsonPath('data.topic', 'Owned schedule lecture');

    $session = ClassAttendanceSession::query()
        ->where('class_id', $this->classA->id)
        ->sole();

    expect($session->schedule_id)->toBe($this->scheduleA->id)
        ->and($session->session_date?->toDateString())->toBe('2026-12-07')
        ->and((string) $session->taken_by)->toBe((string) $this->facultyA->id)
        ->and($session->topic)->toBe('Owned schedule lecture');

    $this->getJson(route('api.faculty.attendance-sessions', ['classId' => $this->classA->id]))
        ->assertSuccessful()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.schedule.id', $this->scheduleA->id)
        ->assertJsonPath('data.0.schedule.day_of_week', 'Monday')
        ->assertJsonPath('data.0.schedule.start_time', '08:00')
        ->assertJsonPath('data.0.schedule.end_time', '09:30')
        ->assertJsonPath('data.0.schedule.room.name', 'Alpha Room 101')
        ->assertJsonPath('data.0.schedule.room.code', 'A-101');
});

it('preserves unscheduled session creation when schedule_id is omitted or null', function (array $schedulePayload): void {
    Sanctum::actingAs($this->userA, ['mobile:read', 'mobile:write']);

    // 2026-12-08 is a Tuesday (no schedule check required for unscheduled sessions)
    $this->postJson(route('api.faculty.store-attendance-session', ['classId' => $this->classA->id]), [
        'session_date' => '2026-12-08',
        'topic' => 'Unscheduled makeup session',
        ...$schedulePayload,
    ])
        ->assertCreated()
        ->assertJsonPath('data.class_id', $this->classA->id)
        ->assertJsonPath('data.session_date', '2026-12-08');

    $session = ClassAttendanceSession::query()
        ->where('class_id', $this->classA->id)
        ->sole();

    expect($session->schedule_id)->toBeNull()
        ->and($session->session_date?->toDateString())->toBe('2026-12-08')
        ->and($session->topic)->toBe('Unscheduled makeup session');

    $this->getJson(route('api.faculty.attendance-sessions', ['classId' => $this->classA->id]))
        ->assertSuccessful()
        ->assertJsonPath('data.0.schedule', null);
})->with([
    'omitted' => [[]],
    'null' => [['schedule_id' => null]],
]);

it('rejects schedules not belonging to the class with the same generic validation error', function (string $target): void {
    Sanctum::actingAs($this->userA, ['mobile:read', 'mobile:write']);

    $scheduleId = match ($target) {
        'other_faculty' => $this->scheduleB->id,
        'other_school' => $this->scheduleOtherSchool->id,
        'soft_deleted' => $this->softDeletedScheduleA->id,
        'non_existent' => 999999,
        'zero' => 0,
    };

    $response = $this->postJson(route('api.faculty.store-attendance-session', ['classId' => $this->classA->id]), [
        'session_date' => '2026-12-07',
        'schedule_id' => $scheduleId,
        'topic' => 'Attempted hijack',
    ]);

    $response->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.schedule_id', ['The selected schedule is not part of this class.'])
        ->assertDontSee('Secret Faculty B Room')
        ->assertDontSee('Foreign School Room 999')
        ->assertDontSee('Tuesday')
        ->assertDontSee('Wednesday')
        ->assertDontSee('10:00')
        ->assertDontSee('13:00');

    expect(ClassAttendanceSession::query()->count())->toBe(0);

    $this->getJson(route('api.faculty.attendance-sessions', ['classId' => $this->classA->id]))
        ->assertSuccessful()
        ->assertJsonCount(0, 'data');
})->with([
    'another faculty member schedule' => ['other_faculty'],
    'cross-school schedule' => ['other_school'],
    'soft-deleted owned schedule' => ['soft_deleted'],
    'non-existent schedule' => ['non_existent'],
    'zero schedule id' => ['zero'],
]);

it('rejects non-integer schedule_id values', function (mixed $invalidScheduleId): void {
    Sanctum::actingAs($this->userA, ['mobile:read', 'mobile:write']);

    $this->postJson(route('api.faculty.store-attendance-session', ['classId' => $this->classA->id]), [
        'session_date' => '2026-12-07',
        'schedule_id' => $invalidScheduleId,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['schedule_id']);

    expect(ClassAttendanceSession::query()->count())->toBe(0);
})->with([
    'string' => ['not-an-id'],
    'array' => [[1]],
]);

it('rejects incompatible session dates for scheduled and pre-start sessions', function (): void {
    Sanctum::actingAs($this->userA, ['mobile:read', 'mobile:write']);

    // 2026-12-08 is a Tuesday, while scheduleA is Monday
    $this->postJson(route('api.faculty.store-attendance-session', ['classId' => $this->classA->id]), [
        'session_date' => '2026-12-08',
        'schedule_id' => $this->scheduleA->id,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.session_date', ['Selected date must fall on Monday to match the schedule.']);

    // 2026-11-30 is a Monday, but precedes classA start_date (2026-12-01)
    $this->postJson(route('api.faculty.store-attendance-session', ['classId' => $this->classA->id]), [
        'session_date' => '2026-11-30',
        'schedule_id' => $this->scheduleA->id,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.session_date', ['Date must be on or after the class start date.']);

    // Unscheduled sessions must also be on or after class start_date
    $this->postJson(route('api.faculty.store-attendance-session', ['classId' => $this->classA->id]), [
        'session_date' => '2026-11-30',
        'schedule_id' => null,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.session_date', ['Date must be on or after the class start date.']);

    expect(ClassAttendanceSession::query()->count())->toBe(0);
});

it('normalizes schedule day_of_week whitespace and casing and compares start_date by calendar date', function (): void {
    $this->scheduleA->update(['day_of_week' => ' monday ']);
    $this->classA->update(['start_date' => '2026-12-07']);

    Sanctum::actingAs($this->userA, ['mobile:read', 'mobile:write']);

    $this->postJson(route('api.faculty.store-attendance-session', ['classId' => $this->classA->id]), [
        'session_date' => '2026-12-07T00:00:00+08:00',
        'schedule_id' => $this->scheduleA->id,
        'topic' => 'Normalized day match',
    ])
        ->assertCreated()
        ->assertJsonPath('data.session_date', '2026-12-07');

    $this->postJson(route('api.faculty.store-attendance-session', ['classId' => $this->classA->id]), [
        'session_date' => '2026-12-08',
        'schedule_id' => $this->scheduleA->id,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.session_date', ['Selected date must fall on Monday to match the schedule.']);
});

it('accepts abbreviated weekday names and rejects mismatched dates on create', function (
    string $dayOfWeek,
    string $expectedLabel,
    string $matchingDate,
    string $mismatchedDate,
): void {
    $this->scheduleA->update(['day_of_week' => $dayOfWeek]);

    Sanctum::actingAs($this->userA, ['mobile:read', 'mobile:write']);

    $this->postJson(route('api.faculty.store-attendance-session', ['classId' => $this->classA->id]), [
        'session_date' => $matchingDate,
        'schedule_id' => $this->scheduleA->id,
        'topic' => "Abbreviated {$expectedLabel} session",
    ])
        ->assertCreated()
        ->assertJsonPath('data.session_date', $matchingDate);

    $this->postJson(route('api.faculty.store-attendance-session', ['classId' => $this->classA->id]), [
        'session_date' => $mismatchedDate,
        'schedule_id' => $this->scheduleA->id,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.session_date', ["Selected date must fall on {$expectedLabel} to match the schedule."]);
})->with([
    'Mon' => ['Mon', 'Mon', '2026-12-07', '2026-12-08'],
    'lowercase padded mon' => [' mon ', 'Mon', '2026-12-07', '2026-12-08'],
    'uppercase TUE' => ['TUE', 'Tue', '2026-12-08', '2026-12-09'],
    'Wed' => ['Wed', 'Wed', '2026-12-09', '2026-12-10'],
    'Thu' => ['Thu', 'Thu', '2026-12-10', '2026-12-11'],
    'Fri' => ['Fri', 'Fri', '2026-12-11', '2026-12-12'],
    'Sat' => ['Sat', 'Sat', '2026-12-12', '2026-12-13'],
    'Sun' => ['Sun', 'Sun', '2026-12-13', '2026-12-14'],
]);

it('accepts abbreviated weekday names and rejects mismatched dates on update', function (): void {
    $this->scheduleA->update(['day_of_week' => 'Mon']);

    $session = ClassAttendanceSession::query()->create([
        'class_id' => $this->classA->id,
        'schedule_id' => $this->scheduleA->id,
        'session_date' => '2026-12-07',
        'taken_by' => $this->facultyA->id,
        'topic' => 'Initial abbreviated day session',
    ]);

    Sanctum::actingAs($this->userA, ['mobile:read', 'mobile:write']);

    // 2026-12-14 is the following Monday
    $this->putJson(route('api.faculty.update-attendance-session', [
        'classId' => $this->classA->id,
        'sessionId' => $session->id,
    ]), [
        'session_date' => '2026-12-14',
    ])
        ->assertSuccessful()
        ->assertJsonPath('data.session_date', '2026-12-14');

    // 2026-12-15 is a Tuesday
    $this->putJson(route('api.faculty.update-attendance-session', [
        'classId' => $this->classA->id,
        'sessionId' => $session->id,
    ]), [
        'session_date' => '2026-12-15',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.session_date', ['Selected date must fall on Mon to match the schedule.']);
});

it('validates session_date consistency on update and ignores schedule_id reassignment', function (): void {
    $session = ClassAttendanceSession::query()->create([
        'class_id' => $this->classA->id,
        'schedule_id' => $this->scheduleA->id,
        'session_date' => '2026-12-07',
        'taken_by' => $this->facultyA->id,
        'topic' => 'Initial topic',
    ]);

    $unscheduled = ClassAttendanceSession::query()->create([
        'class_id' => $this->classA->id,
        'schedule_id' => null,
        'session_date' => '2026-12-07',
        'taken_by' => $this->facultyA->id,
        'topic' => 'Unscheduled topic',
    ]);

    Sanctum::actingAs($this->userA, ['mobile:read', 'mobile:write']);

    // Moving a Monday-scheduled session to Tuesday is rejected
    $this->putJson(route('api.faculty.update-attendance-session', [
        'classId' => $this->classA->id,
        'sessionId' => $session->id,
    ]), [
        'session_date' => '2026-12-08',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.session_date', ['Selected date must fall on Monday to match the schedule.']);

    // Moving before class start_date is rejected
    $this->putJson(route('api.faculty.update-attendance-session', [
        'classId' => $this->classA->id,
        'sessionId' => $session->id,
    ]), [
        'session_date' => '2026-11-30',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.session_date', ['Date must be on or after the class start date.']);

    // Valid next Monday succeeds and ignores any attempted foreign schedule_id reassignment
    $this->putJson(route('api.faculty.update-attendance-session', [
        'classId' => $this->classA->id,
        'sessionId' => $session->id,
    ]), [
        'session_date' => '2026-12-14',
        'schedule_id' => $this->scheduleOtherSchool->id,
        'topic' => 'Updated topic',
    ])
        ->assertSuccessful()
        ->assertJsonPath('data.session_date', '2026-12-14')
        ->assertJsonPath('data.topic', 'Updated topic');

    $session->refresh();
    expect($session->schedule_id)->toBe($this->scheduleA->id)
        ->and($session->session_date?->toDateString())->toBe('2026-12-14');

    // Unscheduled session can move to any valid date on or after class start_date
    $this->putJson(route('api.faculty.update-attendance-session', [
        'classId' => $this->classA->id,
        'sessionId' => $unscheduled->id,
    ]), [
        'session_date' => '2026-12-08',
    ])
        ->assertSuccessful()
        ->assertJsonPath('data.session_date', '2026-12-08');
});

it('does not leak foreign schedule or room details for legacy mismatched sessions', function (): void {
    ClassAttendanceSession::query()->create([
        'class_id' => $this->classA->id,
        'schedule_id' => $this->scheduleB->id,
        'session_date' => '2026-12-08',
        'taken_by' => $this->facultyA->id,
        'topic' => 'Legacy cross-class session',
    ]);

    $legacyOtherSchool = ClassAttendanceSession::query()->create([
        'class_id' => $this->classA->id,
        'schedule_id' => $this->scheduleOtherSchool->id,
        'session_date' => '2026-12-09',
        'taken_by' => $this->facultyA->id,
        'topic' => 'Legacy cross-school session',
    ]);

    Sanctum::actingAs($this->userA, ['mobile:read', 'mobile:write']);

    $this->getJson(route('api.faculty.attendance-sessions', ['classId' => $this->classA->id]))
        ->assertSuccessful()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.schedule', null)
        ->assertJsonPath('data.1.schedule', null)
        ->assertDontSee('Secret Faculty B Room')
        ->assertDontSee('B-202')
        ->assertDontSee('Foreign School Room 999')
        ->assertDontSee('FS-999')
        ->assertDontSee('Tuesday')
        ->assertDontSee('Wednesday')
        ->assertDontSee('10:00')
        ->assertDontSee('13:00');

    // Updating session_date on a legacy mismatched row must not validate against or leak the foreign schedule day
    $this->putJson(route('api.faculty.update-attendance-session', [
        'classId' => $this->classA->id,
        'sessionId' => $legacyOtherSchool->id,
    ]), [
        'session_date' => '2026-12-07',
    ])
        ->assertSuccessful()
        ->assertJsonPath('data.session_date', '2026-12-07');
});

it('requires authentication and enforces class authorization on attendance session creation', function (): void {
    $this->postJson(route('api.faculty.store-attendance-session', ['classId' => $this->classA->id]), [
        'session_date' => '2026-12-07',
        'schedule_id' => $this->scheduleA->id,
    ])->assertUnauthorized();

    Sanctum::actingAs($this->userA, ['mobile:read', 'mobile:write']);

    $this->postJson(route('api.faculty.store-attendance-session', ['classId' => $this->classB->id]), [
        'session_date' => '2026-12-08',
        'schedule_id' => $this->scheduleB->id,
    ])->assertForbidden();

    $this->postJson(route('api.faculty.store-attendance-session', ['classId' => $this->classOtherSchool->id]), [
        'session_date' => '2026-12-09',
        'schedule_id' => $this->scheduleOtherSchool->id,
    ])->assertNotFound();
});
