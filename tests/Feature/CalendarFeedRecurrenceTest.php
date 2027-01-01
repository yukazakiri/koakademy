<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\CalendarFeedService;
use App\Services\CalendarScheduleService;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-06-01 07:00:00', 'UTC'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function calendarFeedSettings(string $start = '2026-06-01', string $end = '2027-03-31', int $semester = 1): GeneralSetting
{
    return GeneralSetting::factory()->create([
        'school_starting_date' => $start,
        'school_ending_date' => $end,
        'semester' => $semester,
    ]);
}

/**
 * @return array<string, array<string, string>>
 */
function calendarFeedEventBlocks(string $ics): array
{
    preg_match_all('/BEGIN:VEVENT\r\n(.*?)END:VEVENT/s', $ics, $matches);

    $events = [];

    foreach ($matches[1] as $block) {
        $event = [];

        foreach (explode("\r\n", mb_trim($block)) as $line) {
            $parts = explode(':', $line, 2);

            if (count($parts) === 2) {
                $event[$parts[0]] = $parts[1];
            }
        }

        $events[(string) ($event['UID'] ?? '')] = $event;
    }

    return $events;
}

/**
 * @return array{0: User, 1: Faculty}
 */
function calendarFeedFacultyUser(): array
{
    $user = User::factory()->create([
        'role' => UserRole::Instructor,
        'email' => 'calendar.faculty.'.uniqid().'@example.com',
    ]);

    $faculty = Faculty::factory()->create(['email' => $user->email]);

    return [$user, $faculty];
}

function calendarFeedClass(
    Faculty $faculty,
    string $subjectTitle,
    string $schoolYear = '2026 - 2027',
    int $semester = 1,
): Classes {
    $subject = Subject::factory()->create([
        'title' => $subjectTitle,
        'code' => 'CAL'.fake()->unique()->numberBetween(100, 999),
    ]);

    return Classes::factory()->create([
        'faculty_id' => $faculty->id,
        'subject_id' => $subject->id,
        'subject_code' => $subject->code,
        'school_year' => $schoolYear,
        'semester' => $semester,
        'section' => 'A',
    ]);
}

function calendarFeedSchedule(
    Classes $class,
    string $day,
    string $start,
    string $end,
    string $status = 'published',
): Schedule {
    return Schedule::factory()->create([
        'class_id' => $class->id,
        'day_of_week' => $day,
        'start_time' => $start,
        'end_time' => $end,
        'status' => $status,
    ]);
}

function calendarFeedRender(User $user): string
{
    return app(CalendarFeedService::class)->renderIcs($user);
}

function calendarFeedOnlyEvent(string $ics): array
{
    $events = calendarFeedEventBlocks($ics);

    expect($events)->toHaveCount(1);

    return Arr::first($events);
}

it('keeps meeting UIDs stable across consecutive-day refreshes', function (): void {
    calendarFeedSettings();
    [$user, $faculty] = calendarFeedFacultyUser();
    $class = calendarFeedClass($faculty, 'Anchored Subject');
    calendarFeedSchedule($class, 'Monday', '08:00', '09:00');

    $mondayEvent = calendarFeedOnlyEvent(calendarFeedRender($user));
    expect($mondayEvent['DTSTART'])->toBe('20260601T080000Z');

    Carbon::setTestNow(Carbon::parse('2026-06-02 07:00:00', 'UTC'));

    $tuesdayEvent = calendarFeedOnlyEvent(calendarFeedRender($user));

    expect($tuesdayEvent['UID'])->toBe($mondayEvent['UID'])
        ->and($tuesdayEvent['DTSTART'])->toBe('20260608T080000Z');
});

it('schedules a still-upcoming meeting today and moves past one that already started', function (): void {
    calendarFeedSettings();
    [$user, $faculty] = calendarFeedFacultyUser();
    $class = calendarFeedClass($faculty, 'Same Day Subject');
    calendarFeedSchedule($class, 'Monday', '08:00', '09:00');

    $before = calendarFeedOnlyEvent(calendarFeedRender($user));
    expect($before['DTSTART'])->toBe('20260601T080000Z');

    Carbon::setTestNow(Carbon::parse('2026-06-01 08:00:00', 'UTC'));
    $atStart = calendarFeedOnlyEvent(calendarFeedRender($user));
    expect($atStart['DTSTART'])->toBe('20260608T080000Z')
        ->and($atStart['UID'])->toBe($before['UID']);

    Carbon::setTestNow(Carbon::parse('2026-06-01 10:00:00', 'UTC'));
    $after = calendarFeedOnlyEvent(calendarFeedRender($user));
    expect($after['DTSTART'])->toBe('20260608T080000Z')
        ->and($after['UID'])->toBe($before['UID']);
});

it('bounds weekly occurrences to the configured academic term', function (): void {
    calendarFeedSettings(end: '2026-06-10');
    [$user, $faculty] = calendarFeedFacultyUser();
    $class = calendarFeedClass($faculty, 'Short Term Subject');
    calendarFeedSchedule($class, 'Monday', '08:00', '09:00');

    $event = calendarFeedOnlyEvent(calendarFeedRender($user));
    expect($event['RRULE'])->toBe('FREQ=WEEKLY;UNTIL=20260608T080000Z');

    Carbon::setTestNow(Carbon::parse('2026-06-09 07:00:00', 'UTC'));
    expect(calendarFeedEventBlocks(calendarFeedRender($user)))->toBeEmpty();
});

it('uses the configured semester boundary instead of the whole school year', function (): void {
    $settings = calendarFeedSettings();
    [$user, $faculty] = calendarFeedFacultyUser();
    $class = calendarFeedClass($faculty, 'Semester Subject');
    calendarFeedSchedule($class, 'Monday', '08:00', '09:00');

    $firstSemester = calendarFeedOnlyEvent(calendarFeedRender($user));
    expect($firstSemester['RRULE'])->toBe('FREQ=WEEKLY;UNTIL=20261228T080000Z');

    $settings->update(['semester' => 2]);
    $class->update(['semester' => 2]);
    Carbon::setTestNow(Carbon::parse('2027-01-04 07:00:00', 'UTC'));

    $secondSemester = calendarFeedOnlyEvent(calendarFeedRender($user));
    expect($secondSemester['DTSTART'])->toBe('20270104T080000Z')
        ->and($secondSemester['RRULE'])->toBe('FREQ=WEEKLY;UNTIL=20270329T080000Z');
});

it('includes only current faculty classes and ignores draft meetings', function (): void {
    calendarFeedSettings();
    [$user, $faculty] = calendarFeedFacultyUser();
    $current = calendarFeedClass($faculty, 'Current Subject');
    $historical = calendarFeedClass($faculty, 'Historical Subject', '2024 - 2025', 1);

    calendarFeedSchedule($current, 'Monday', '08:00', '09:00');
    calendarFeedSchedule($current, 'Tuesday', '10:00', '11:00', 'draft');
    calendarFeedSchedule($historical, 'Wednesday', '13:00', '14:00');

    $events = calendarFeedEventBlocks(calendarFeedRender($user));

    expect($events)->toHaveCount(1);
    expect((string) Arr::first($events)['SUMMARY'])->toBe('Teaching: Current Subject');
});

it('includes only current active student enrollments', function (): void {
    calendarFeedSettings();

    $user = User::factory()->create([
        'role' => UserRole::Student,
        'email' => 'calendar.student.'.uniqid().'@example.com',
    ]);
    $student = Student::factory()->create([
        'email' => $user->email,
        'user_id' => $user->id,
    ]);

    $current = calendarFeedClass(Faculty::factory()->create(), 'Active Subject');
    $dropped = calendarFeedClass(Faculty::factory()->create(), 'Dropped Subject');
    $historical = calendarFeedClass(Faculty::factory()->create(), 'Past Subject', '2024 - 2025', 1);

    calendarFeedSchedule($current, 'Monday', '08:00', '09:00');
    calendarFeedSchedule($dropped, 'Tuesday', '08:00', '09:00');
    calendarFeedSchedule($historical, 'Wednesday', '08:00', '09:00');

    ClassEnrollment::factory()->create([
        'class_id' => $current->id,
        'student_id' => $student->id,
        'status' => true,
        'enrollment_status' => 'enrolled',
    ]);
    ClassEnrollment::factory()->create([
        'class_id' => $dropped->id,
        'student_id' => $student->id,
        'status' => false,
        'enrollment_status' => 'dropped',
    ]);
    ClassEnrollment::factory()->create([
        'class_id' => $historical->id,
        'student_id' => $student->id,
        'status' => true,
        'enrollment_status' => 'enrolled',
    ]);

    $events = calendarFeedEventBlocks(calendarFeedRender($user));

    expect($events)->toHaveCount(1);
    expect((string) Arr::first($events)['SUMMARY'])->toBe('Class: Active Subject');
});

it('keeps UIDs attached to meetings when another meeting is added or a time changes', function (): void {
    calendarFeedSettings();
    [$user, $faculty] = calendarFeedFacultyUser();
    $class = calendarFeedClass($faculty, 'Changing Subject');
    $monday = calendarFeedSchedule($class, 'Monday', '08:00', '09:00');
    calendarFeedSchedule($class, 'Wednesday', '08:00', '09:00');

    $initial = calendarFeedEventBlocks(calendarFeedRender($user));
    expect($initial)->toHaveCount(2);

    $mondayUid = collect($initial)
        ->first(fn (array $event): bool => $event['DTSTART'] === '20260601T080000Z')['UID'];
    $wednesdayUid = collect($initial)
        ->first(fn (array $event): bool => $event['DTSTART'] === '20260603T080000Z')['UID'];

    calendarFeedSchedule($class, 'Tuesday', '10:00', '11:00');
    $withExtraMeeting = calendarFeedEventBlocks(calendarFeedRender($user));

    expect($withExtraMeeting)->toHaveCount(3)
        ->and($withExtraMeeting[$mondayUid]['DTSTART'])->toBe('20260601T080000Z')
        ->and($withExtraMeeting[$wednesdayUid]['DTSTART'])->toBe('20260603T080000Z');

    $monday->update(['start_time' => '09:00', 'end_time' => '10:00']);
    $afterTimeChange = calendarFeedEventBlocks(calendarFeedRender($user));

    expect($afterTimeChange[$mondayUid]['DTSTART'])->toBe('20260601T090000Z');
});

it('produces the same subscriptions when the feed is requested repeatedly', function (): void {
    calendarFeedSettings();
    [$user, $faculty] = calendarFeedFacultyUser();
    $class = calendarFeedClass($faculty, 'Repeated Subject');
    calendarFeedSchedule($class, 'Monday', '08:00', '09:00');

    $first = calendarFeedRender($user);
    $second = calendarFeedRender($user);

    expect($second)->toBe($first);
});

it('resolves the faculty feed period from the feed owner instead of the signed-in session', function (): void {
    calendarFeedSettings();
    [$owner, $faculty] = calendarFeedFacultyUser();

    $semesterTwo = calendarFeedClass($faculty, 'Owner Semester Two', '2026 - 2027', 2);
    $semesterOne = calendarFeedClass($faculty, 'Owner Semester One', '2026 - 2027', 1);
    calendarFeedSchedule($semesterTwo, 'Monday', '08:00', '09:00');
    calendarFeedSchedule($semesterOne, 'Tuesday', '08:00', '09:00');

    UserSetting::query()->create([
        'user_id' => $owner->id,
        'semester' => 2,
        'school_year_start' => 2026,
    ]);

    $viewer = User::factory()->create(['role' => UserRole::Instructor]);
    UserSetting::query()->create([
        'user_id' => $viewer->id,
        'semester' => 1,
        'school_year_start' => 2026,
    ]);

    $this->actingAs($viewer);

    $events = calendarFeedEventBlocks(calendarFeedRender($owner));

    expect($events)->toHaveCount(1);

    $event = Arr::first($events);
    expect($event['SUMMARY'])->toBe('Teaching: Owner Semester Two')
        ->and($event['DTSTART'])->toBe('20270104T080000Z')
        ->and($event['RRULE'])->toBe('FREQ=WEEKLY;UNTIL=20270329T080000Z');

    Auth::logout();

    $token = app(CalendarFeedService::class)->generateToken($owner);
    $response = $this->get("/calendar/feed/{$owner->id}/{$token}.ics")->assertOk();
    $publicEvents = calendarFeedEventBlocks((string) $response->getContent());

    expect($publicEvents)->toHaveCount(1);
    expect((string) Arr::first($publicEvents)['SUMMARY'])->toBe('Teaching: Owner Semester Two');
});

it('resolves student enrollments from the feed owner instead of the signed-in session', function (): void {
    calendarFeedSettings();

    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'email' => 'calendar.student.owner.'.uniqid().'@example.com',
    ]);
    $student = Student::factory()->create([
        'email' => $studentUser->email,
        'user_id' => $studentUser->id,
    ]);

    $semesterTwo = calendarFeedClass(Faculty::factory()->create(), 'Student Semester Two', '2026 - 2027', 2);
    $semesterOne = calendarFeedClass(Faculty::factory()->create(), 'Student Semester One', '2026 - 2027', 1);
    calendarFeedSchedule($semesterTwo, 'Monday', '08:00', '09:00');
    calendarFeedSchedule($semesterOne, 'Tuesday', '08:00', '09:00');

    ClassEnrollment::factory()->create([
        'class_id' => $semesterTwo->id,
        'student_id' => $student->id,
        'status' => true,
        'enrollment_status' => 'enrolled',
    ]);
    ClassEnrollment::factory()->create([
        'class_id' => $semesterOne->id,
        'student_id' => $student->id,
        'status' => true,
        'enrollment_status' => 'enrolled',
    ]);

    UserSetting::query()->create([
        'user_id' => $studentUser->id,
        'semester' => 2,
        'school_year_start' => 2026,
    ]);

    $viewer = User::factory()->create(['role' => UserRole::Instructor]);
    UserSetting::query()->create([
        'user_id' => $viewer->id,
        'semester' => 1,
        'school_year_start' => 2026,
    ]);

    $this->actingAs($viewer);

    $events = calendarFeedEventBlocks(calendarFeedRender($studentUser));

    expect($events)->toHaveCount(1);

    $event = Arr::first($events);
    expect($event['SUMMARY'])->toBe('Class: Student Semester Two')
        ->and($event['DTSTART'])->toBe('20270104T080000Z')
        ->and($event['RRULE'])->toBe('FREQ=WEEKLY;UNTIL=20270329T080000Z');
});

it('bounds a past selected school year to its own calendar instead of the global year', function (): void {
    calendarFeedSettings();
    [$owner, $faculty] = calendarFeedFacultyUser();

    $selectedYear = calendarFeedClass($faculty, 'Selected Year Subject', '2025 - 2026', 1);
    $globalYear = calendarFeedClass($faculty, 'Global Year Subject', '2026 - 2027', 1);
    calendarFeedSchedule($selectedYear, 'Monday', '08:00', '09:00');
    calendarFeedSchedule($globalYear, 'Tuesday', '08:00', '09:00');

    UserSetting::query()->create([
        'user_id' => $owner->id,
        'semester' => 1,
        'school_year_start' => 2025,
    ]);

    $bounds = app(CalendarScheduleService::class)->getAcademicPeriodBounds($owner);
    expect($bounds['starts_at']?->format('Y-m-d'))->toBe('2025-06-01')
        ->and($bounds['ends_at']?->format('Y-m-d'))->toBe('2025-12-31');

    expect(calendarFeedEventBlocks(calendarFeedRender($owner)))->toBeEmpty();
});

it('shifts the configured calendar to a future selected school year', function (): void {
    calendarFeedSettings();
    [$owner, $faculty] = calendarFeedFacultyUser();

    $class = calendarFeedClass($faculty, 'Future Year Subject', '2027 - 2028', 1);
    calendarFeedSchedule($class, 'Monday', '08:00', '09:00');

    UserSetting::query()->create([
        'user_id' => $owner->id,
        'semester' => 1,
        'school_year_start' => 2027,
    ]);

    $bounds = app(CalendarScheduleService::class)->getAcademicPeriodBounds($owner);
    expect($bounds['starts_at']?->format('Y-m-d'))->toBe('2027-06-01')
        ->and($bounds['ends_at']?->format('Y-m-d'))->toBe('2027-12-31');

    $event = calendarFeedOnlyEvent(calendarFeedRender($owner));

    expect($event['DTSTART'])->toBe('20270607T080000Z')
        ->and($event['RRULE'])->toBe('FREQ=WEEKLY;UNTIL=20271227T080000Z');
});

it('falls back to the configured duration without inventing missing term dates', function (): void {
    $settings = GeneralSetting::factory()->create([
        'school_starting_date' => null,
        'school_ending_date' => null,
        'semester' => 1,
        'more_configs' => [
            'application_integrations' => [
                'calendar_feed' => ['rrule_weeks' => 7],
            ],
        ],
    ]);

    expect(app(CalendarScheduleService::class)->getAcademicPeriodBounds())
        ->toBe(['starts_at' => null, 'ends_at' => null]);

    [$user, $faculty] = calendarFeedFacultyUser();
    // Keep the selected academic year fixed independently of the real clock,
    // without supplying calendar boundaries that this fallback test omits.
    UserSetting::query()->create([
        'user_id' => $user->id,
        'school_year_start' => 2026,
        'semester' => 1,
    ]);

    $class = calendarFeedClass($faculty, 'Undated Subject');
    calendarFeedSchedule($class, 'Monday', '08:00', '09:00');

    $event = calendarFeedOnlyEvent(calendarFeedRender($user));

    expect($event['DTSTART'])->toBe('20260601T080000Z')
        ->and($event['RRULE'])->toBe('FREQ=WEEKLY;COUNT=7');

    expect($settings->fresh()->school_starting_date)->toBeNull();
});
