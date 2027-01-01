<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\User;
use App\Services\CalendarFeedService;

beforeEach(function (): void {
    $this->user = User::factory()->create([
        'role' => UserRole::Instructor,
        'email' => 'faculty.calendar@example.com',
        'faculty_id_number' => 'FAC-TEST-001',
    ]);
});

it('provides calendar feed data in profile page inertia response', function (): void {
    $response = $this
        ->actingAs($this->user)
        ->get('/faculty/profile');

    $response->assertSuccessful();
    $response->assertInertia(fn ($page) => $page
        ->has('calendar_feed')
        ->has('calendar_feed.feed_url')
        ->has('calendar_feed.webcal_url')
        ->has('calendar_feed.download_url')
    );
});

it('serves valid iCalendar RFC 5545 format for valid token', function (): void {
    $service = app(CalendarFeedService::class);
    $token = $service->generateToken($this->user);

    $response = $this->get("/calendar/feed/{$this->user->id}/{$token}.ics");

    $response->assertSuccessful();
    $response->assertHeader('Content-Type', 'text/calendar; charset=utf-8');
    $response->assertHeader('Content-Disposition', 'inline; filename="koakademy-schedule.ics"');

    $content = $response->getContent();
    expect($content)->toContain('BEGIN:VCALENDAR')
        ->toContain('VERSION:2.0')
        ->toContain('PRODID:-//KoAkademy//Timetable Schedule Feed//EN')
        ->toContain('END:VCALENDAR');
});

it('rejects calendar feed with invalid token', function (): void {
    $response = $this->get("/calendar/feed/{$this->user->id}/invalid-token-12345.ics");

    $response->assertForbidden();
});

it('allows authenticated users to download their ics schedule file', function (): void {
    $response = $this
        ->actingAs($this->user)
        ->get('/calendar/download');

    $response->assertSuccessful();
    $response->assertHeader('Content-Type', 'text/calendar; charset=utf-8');
    $response->assertHeader('Content-Disposition', 'attachment; filename="koakademy-schedule.ics"');

    $content = $response->getContent();
    expect($content)->toContain('BEGIN:VCALENDAR')
        ->toContain('END:VCALENDAR');
});

it('redirects unauthenticated download requests to login', function (): void {
    $response = $this->get('/calendar/download');

    $response->assertRedirect('/login');
});

/**
 * Expand a weekly VEVENT emitted by CalendarFeedService by parsing its actual
 * DTSTART/DTEND/RRULE/VTIMEZONE lines rather than mocking timezone math.
 *
 * @return list<array{start: DateTimeImmutable, end: DateTimeImmutable}>
 */
function expandEmittedWeeklyIcsEvents(string $ics): array
{
    $lines = preg_split("/\r\n/", mb_trim($ics)) ?: [];
    $dtStartRaw = null;
    $dtEndRaw = null;
    $tzid = null;
    $rrule = null;
    $inEvent = false;

    foreach ($lines as $line) {
        if ($line === 'BEGIN:VEVENT') {
            $inEvent = true;

            continue;
        }
        if ($line === 'END:VEVENT') {
            break;
        }
        if (! $inEvent) {
            continue;
        }
        if (str_starts_with($line, 'DTSTART;TZID=')) {
            [$prop, $dtStartRaw] = explode(':', $line, 2);
            $tzid = mb_substr($prop, mb_strlen('DTSTART;TZID='));
        } elseif (str_starts_with($line, 'DTSTART:')) {
            $dtStartRaw = mb_substr($line, mb_strlen('DTSTART:'));
            $tzid = 'UTC';
        } elseif (str_starts_with($line, 'DTEND;TZID=')) {
            [, $dtEndRaw] = explode(':', $line, 2);
        } elseif (str_starts_with($line, 'DTEND:')) {
            $dtEndRaw = mb_substr($line, mb_strlen('DTEND:'));
        } elseif (str_starts_with($line, 'RRULE:')) {
            $rrule = mb_substr($line, mb_strlen('RRULE:'));
        }
    }

    expect($dtStartRaw)->not->toBeNull()
        ->and($dtEndRaw)->not->toBeNull()
        ->and($tzid)->not->toBeNull()
        ->and($rrule)->not->toBeNull();

    $tz = new DateTimeZone((string) $tzid);
    $format = str_ends_with((string) $dtStartRaw, 'Z') ? 'Ymd\THis\Z' : 'Ymd\THis';
    $start = DateTimeImmutable::createFromFormat($format, (string) $dtStartRaw, $tz);
    $end = DateTimeImmutable::createFromFormat($format, (string) $dtEndRaw, $tz);
    expect($start)->toBeInstanceOf(DateTimeImmutable::class)
        ->and($end)->toBeInstanceOf(DateTimeImmutable::class);

    $parts = [];
    foreach (explode(';', (string) $rrule) as $segment) {
        [$k, $v] = explode('=', $segment, 2);
        $parts[$k] = $v;
    }

    $results = [];
    $durationSeconds = $end->getTimestamp() - $start->getTimestamp();
    $cursor = $start;
    $maxIterations = isset($parts['COUNT']) ? (int) $parts['COUNT'] : 52;
    $until = isset($parts['UNTIL'])
        ? DateTimeImmutable::createFromFormat('Ymd\THis\Z', $parts['UNTIL'], new DateTimeZone('UTC'))
        : null;

    for ($i = 0; $i < $maxIterations; $i++) {
        if ($until !== null && $cursor->getTimestamp() > $until->getTimestamp()) {
            break;
        }
        $results[] = [
            'start' => $cursor,
            'end' => $cursor->setTimestamp($cursor->getTimestamp() + $durationSeconds)->setTimezone($tz),
        ];
        // Advance wall-clock date by 7 days in the event's own TZID (RFC 5545 semantics).
        $cursor = $cursor->modify('+7 days');
    }

    return $results;
}

it('preserves local class times across spring and autumn DST transitions in America/New_York', function (): void {
    config()->set('app.timezone', 'America/New_York');
    $faculty = App\Models\Faculty::factory()->create(['email' => $this->user->email]);
    $subject = App\Models\Subject::factory()->create(['title' => 'DST Physics', 'code' => 'DST101']);
    $class = App\Models\Classes::factory()->create([
        'faculty_id' => $faculty->id,
        'subject_id' => $subject->id,
        'subject_code' => $subject->code,
        'school_year' => '2026 - 2027',
        'semester' => 2,
    ]);
    App\Models\Schedule::factory()->create([
        'class_id' => $class->id,
        'day_of_week' => 'Monday',
        'start_time' => '09:00',
        'end_time' => '10:00',
        'status' => 'published',
    ]);

    // Spring transition (2027-03-14 in America/New_York: EST -0500 -> EDT -0400)
    App\Models\GeneralSetting::factory()->create([
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 2,
    ]);
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2027-03-01 07:00:00', 'America/New_York'));
    $springIcs = app(CalendarFeedService::class)->renderIcs($this->user);

    expect($springIcs)
        ->toContain('X-WR-TIMEZONE:America/New_York')
        ->toContain('BEGIN:VTIMEZONE')
        ->toContain('TZID:America/New_York')
        ->toContain('BEGIN:STANDARD')
        ->toContain('BEGIN:DAYLIGHT')
        ->toContain('DTSTART;TZID=America/New_York:20270301T090000')
        ->toContain('DTEND;TZID=America/New_York:20270301T100000')
        ->toContain('RRULE:FREQ=WEEKLY;UNTIL=20270329T130000Z');

    $springEvents = expandEmittedWeeklyIcsEvents($springIcs);
    expect($springEvents)->toHaveCount(5);
    expect($springEvents[0]['start']->format('Y-m-d H:i T'))->toBe('2027-03-01 09:00 EST');
    expect($springEvents[0]['start']->setTimezone(new DateTimeZone('UTC'))->format('H:i'))->toBe('14:00');
    expect($springEvents[2]['start']->format('Y-m-d H:i T'))->toBe('2027-03-15 09:00 EDT');
    expect($springEvents[2]['start']->setTimezone(new DateTimeZone('UTC'))->format('H:i'))->toBe('13:00');
    foreach ($springEvents as $occurrence) {
        expect($occurrence['start']->format('H:i'))->toBe('09:00')
            ->and($occurrence['end']->format('H:i'))->toBe('10:00');
    }

    // Autumn transition (2026-11-01 in America/New_York: EDT -0400 -> EST -0500)
    App\Models\GeneralSetting::query()->delete();
    $class->update(['semester' => 1]);
    App\Models\GeneralSetting::factory()->create([
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
    ]);
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-10-26 07:00:00', 'America/New_York'));
    $autumnIcs = app(CalendarFeedService::class)->renderIcs($this->user);

    expect($autumnIcs)
        ->toContain('DTSTART;TZID=America/New_York:20261026T090000')
        ->toContain('RRULE:FREQ=WEEKLY;UNTIL=');

    $autumnEvents = expandEmittedWeeklyIcsEvents($autumnIcs);
    expect(count($autumnEvents))->toBeGreaterThanOrEqual(4);
    expect($autumnEvents[0]['start']->format('Y-m-d H:i T'))->toBe('2026-10-26 09:00 EDT');
    expect($autumnEvents[1]['start']->format('Y-m-d H:i T'))->toBe('2026-11-02 09:00 EST');
    foreach ($autumnEvents as $occurrence) {
        expect($occurrence['start']->format('H:i'))->toBe('09:00')
            ->and($occurrence['end']->format('H:i'))->toBe('10:00');
    }

    Carbon\Carbon::setTestNow();
});

it('handles non-DST Asia/Manila and UTC calendar feeds accurately including COUNT windows', function (): void {
    // Explicit academic selection keeps the COUNT-window test independent
    // of the server's calendar year while leaving school dates unset.
    App\Models\UserSetting::query()->create([
        'user_id' => $this->user->id,
        'school_year_start' => 2026,
        'semester' => 1,
    ]);

    $faculty = App\Models\Faculty::factory()->create(['email' => $this->user->email]);
    $subject = App\Models\Subject::factory()->create(['title' => 'Timezone Math', 'code' => 'TZM101']);
    $class = App\Models\Classes::factory()->create([
        'faculty_id' => $faculty->id,
        'subject_id' => $subject->id,
        'subject_code' => $subject->code,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    App\Models\Schedule::factory()->create([
        'class_id' => $class->id,
        'day_of_week' => 'Monday',
        'start_time' => '09:00',
        'end_time' => '10:30',
        'status' => 'published',
    ]);

    // Non-DST zone (Asia/Manila) with no academic end date -> preserves COUNT window
    config()->set('app.timezone', 'Asia/Manila');
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-06-01 07:00:00', 'Asia/Manila'));
    $manilaIcs = app(CalendarFeedService::class)->renderIcs($this->user);

    expect($manilaIcs)
        ->toContain('X-WR-TIMEZONE:Asia/Manila')
        ->toContain('BEGIN:VTIMEZONE')
        ->toContain('TZID:Asia/Manila')
        ->toContain('TZOFFSETTO:+0800')
        ->not->toContain('BEGIN:DAYLIGHT')
        ->toContain('DTSTART;TZID=Asia/Manila:20260601T090000')
        ->toContain('DTEND;TZID=Asia/Manila:20260601T103000')
        ->toContain('RRULE:FREQ=WEEKLY;COUNT=');

    $manilaEvents = expandEmittedWeeklyIcsEvents($manilaIcs);
    expect(count($manilaEvents))->toBeGreaterThan(0);
    foreach ($manilaEvents as $occurrence) {
        expect($occurrence['start']->format('H:i P'))->toBe('09:00 +08:00')
            ->and($occurrence['end']->format('H:i P'))->toBe('10:30 +08:00');
    }

    // UTC zone keeps Z timestamps and omits VTIMEZONE
    config()->set('app.timezone', 'UTC');
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-06-01 07:00:00', 'UTC'));
    $utcIcs = app(CalendarFeedService::class)->renderIcs($this->user);

    expect($utcIcs)
        ->toContain('X-WR-TIMEZONE:UTC')
        ->not->toContain('BEGIN:VTIMEZONE')
        ->toContain('DTSTART:20260601T090000Z')
        ->toContain('DTEND:20260601T103000Z');

    $utcEvents = expandEmittedWeeklyIcsEvents($utcIcs);
    foreach ($utcEvents as $occurrence) {
        expect($occurrence['start']->format('H:i P'))->toBe('09:00 +00:00')
            ->and($occurrence['end']->format('H:i P'))->toBe('10:30 +00:00');
    }

    Carbon\Carbon::setTestNow();
});
