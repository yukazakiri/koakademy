<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Classes;
use App\Models\ConnectedAccount;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\Schedule;
use App\Models\School;
use App\Models\User;
use App\Services\CalendarScheduleService;
use Carbon\Carbon;
use Google\Client as GoogleClient;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Psr\Http\Message\RequestInterface;

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-06-01 07:00:00', 'UTC'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function connectCalendarUser(User $user): void
{
    ConnectedAccount::create([
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => 'google-'.$user->id,
        'token' => 'test-token',
        'expires_at' => now()->addHour(),
    ]);
}

function addCalendarSchedule(User $user): Classes
{
    if (GeneralSetting::query()->doesntExist()) {
        GeneralSetting::factory()->create([
            'school_starting_date' => '2026-06-01',
            'school_ending_date' => '2027-03-31',
            'semester' => 1,
        ]);
    }

    $school = School::query()->first() ?? School::factory()->create();
    if ($user->school_id === null) {
        $user->forceFill(['school_id' => $school->id])->save();
    }

    $faculty = Faculty::factory()->create(['email' => $user->email, 'school_id' => $user->school_id]);
    $class = Classes::factory()->create([
        'faculty_id' => $faculty->id,
        'school_id' => $user->school_id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    Schedule::factory()->create([
        'class_id' => $class->id,
        'day_of_week' => 'Monday',
        'start_time' => '08:00',
        'end_time' => '09:00',
    ]);

    return $class;
}

/** @param list<Response> $responses */
function fakeCalendarHttp(array $responses, array &$history): void
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    $client = new GoogleClient;
    $client->setHttpClient(new HttpClient(['handler' => $stack]));
    app()->instance(GoogleClient::class, $client);
}

function calendarJson(array $body, int $status = 200): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
}

function calendarEvent(string $id, ?string $marker = null): array
{
    $event = ['id' => $id, 'summary' => 'Class: Personal', 'description' => 'Section: My plans'];
    if ($marker !== null) {
        $event['extendedProperties'] = ['private' => ['koakademy_schedule_owner' => $marker]];
    }

    return $event;
}

function calendarRequestQuery(RequestInterface $request): array
{
    parse_str($request->getUri()->getQuery(), $query);

    return $query;
}

/**
 * @param  array{request: RequestInterface}  $entry
 * @return array<string, mixed>
 */
function calendarRequestBody(array $entry): array
{
    return json_decode((string) $entry['request']->getBody(), true);
}

/**
 * @param  array<string, mixed>  $body
 * @return array<string, mixed>
 */
function calendarEventFromRequestBody(array $body, string $id): array
{
    return [
        'id' => $id,
        'summary' => $body['summary'],
        'location' => $body['location'],
        'description' => $body['description'],
        'start' => $body['start'],
        'end' => $body['end'],
        'recurrence' => $body['recurrence'],
        'extendedProperties' => $body['extendedProperties'],
        'iCalUID' => $body['iCalUID'],
    ];
}

it('tags inserted events with a persistent user marker and removes them after an application rename', function (): void {
    $user = User::factory()->create(['role' => UserRole::Instructor]);
    connectCalendarUser($user);
    addCalendarSchedule($user);
    config(['app.name' => 'Original Academy']);
    $history = [];
    fakeCalendarHttp([calendarJson(['items' => []]), calendarJson(['id' => 'first'])], $history);

    $this->actingAs($user)->postJson('/integrations/google/sync')
        ->assertOk()->assertJsonPath('message', 'Synced 1 events to Google Calendar.');
    $marker = $user->fresh()->google_calendar_marker;
    expect($marker)->toBeString()->toHaveLength(64);
    expect($user->fresh()->toArray())->not->toHaveKey('google_calendar_marker');
    $insertedBody = json_decode((string) $history[1]['request']->getBody(), true);
    expect($insertedBody['extendedProperties']['private']['koakademy_schedule_owner'])->toBe($marker);
    expect($insertedBody['extendedProperties']['private'])->toHaveKey('koakademy_schedule_event_key');

    config(['app.name' => 'Renamed Academy']);
    $history = [];
    fakeCalendarHttp([calendarJson(['items' => [calendarEventFromRequestBody($insertedBody, 'first')]])], $history);
    $this->postJson('/integrations/google/sync')->assertOk();
    expect($user->fresh()->google_calendar_marker)->toBe($marker);
    expect(calendarRequestQuery($history[0]['request'])['privateExtendedProperty'])
        ->toBe('koakademy_schedule_owner='.$marker);
    expect($history)->toHaveCount(1);

    $history = [];
    fakeCalendarHttp([calendarJson(['items' => [calendarEvent('first', $marker)]]), new Response(204)], $history);
    $this->postJson('/integrations/google/unsync')->assertOk()
        ->assertJsonPath('message', 'Removed 1 events from Google Calendar.');

    expect(calendarRequestQuery($history[0]['request'])['privateExtendedProperty'])->toBe('koakademy_schedule_owner='.$marker);
    expect($history[1]['request']->getMethod())->toBe('DELETE');
    expect($history[1]['request']->getUri()->getPath())->toEndWith('/events/first');
});

it('isolates users and installations even when they share an application name', function (): void {
    $first = User::factory()->create(['role' => UserRole::Instructor]);
    $second = User::factory()->create(['role' => UserRole::Instructor]);
    connectCalendarUser($first);
    connectCalendarUser($second);
    addCalendarSchedule($first);
    addCalendarSchedule($second);
    config(['app.name' => 'Same School']);
    $history = [];
    fakeCalendarHttp([
        calendarJson(['items' => []]),
        calendarJson(['id' => 'one']),
        calendarJson(['items' => []]),
        calendarJson(['id' => 'two']),
    ], $history);

    $this->actingAs($first)->postJson('/integrations/google/sync')->assertOk();
    $this->actingAs($second)->postJson('/integrations/google/sync')->assertOk();
    $firstMarker = $first->fresh()->google_calendar_marker;
    $secondMarker = $second->fresh()->google_calendar_marker;
    expect($firstMarker)->not->toBe($secondMarker);
    expect(json_decode((string) $history[3]['request']->getBody(), true)['extendedProperties']['private']['koakademy_schedule_owner'])->toBe($secondMarker);

    // A second installation generates its own marker even for the same user and APP_NAME.
    DB::table('users')->where('id', $first->id)->update(['google_calendar_marker' => null]);
    $history = [];
    fakeCalendarHttp([calendarJson(['items' => []]), calendarJson(['id' => 'other-installation'])], $history);
    $this->actingAs($first->fresh())->postJson('/integrations/google/sync')->assertOk();
    $otherInstallationMarker = $first->fresh()->google_calendar_marker;
    expect($otherInstallationMarker)->not->toBe($firstMarker);

    $history = [];
    fakeCalendarHttp([calendarJson(['items' => [
        calendarEvent('other-installation', $otherInstallationMarker),
        calendarEvent('other-user', $secondMarker),
        calendarEvent('first-installation', $firstMarker),
    ]]), new Response(204)], $history);
    $this->postJson('/integrations/google/unsync')->assertOk()
        ->assertJsonPath('message', 'Removed 1 events from Google Calendar.');
    expect($history)->toHaveCount(2);
    expect($history[1]['request']->getUri()->getPath())->toEndWith('/events/other-installation');
});

it('leaves personal events and legacy events untouched even if the provider returns them', function (): void {
    $user = User::factory()->create();
    connectCalendarUser($user);
    $marker = str_repeat('a', 64);
    DB::table('users')->where('id', $user->id)->update(['google_calendar_marker' => $marker]);
    $history = [];
    fakeCalendarHttp([calendarJson(['items' => [
        calendarEvent('personal'),
        [...calendarEvent('legacy'), 'extendedProperties' => ['private' => ['app_event_type' => 'koakademy_schedule']]],
        calendarEvent('another-installation', str_repeat('b', 64)),
        ['id' => 'teaching', 'summary' => 'Teaching: Personal', 'description' => 'Section: Personal'],
    ]])], $history);

    $this->actingAs($user->fresh())->postJson('/integrations/google/unsync')->assertOk()
        ->assertJsonPath('message', 'No synced events found to remove.');

    expect($history)->toHaveCount(1);
    expect($history[0]['request']->getMethod())->toBe('GET');
    expect(calendarRequestQuery($history[0]['request']))->not->toHaveKey('q');
});

it('does not search for legacy events when the user has never synced with an ownership marker', function (): void {
    $user = User::factory()->create();
    connectCalendarUser($user);
    $history = [];
    fakeCalendarHttp([], $history);

    $this->actingAs($user)->postJson('/integrations/google/unsync')->assertOk()
        ->assertJsonPath('message', 'No synced events found to remove.');

    expect($history)->toBeEmpty();
});

it('preserves the existing marker when a stale user starts another sync', function (): void {
    $user = User::factory()->create(['role' => UserRole::Instructor]);
    connectCalendarUser($user);
    addCalendarSchedule($user);
    $marker = str_repeat('a', 64);
    DB::table('users')->where('id', $user->id)->update(['google_calendar_marker' => $marker]);
    $history = [];
    fakeCalendarHttp([calendarJson(['items' => []]), calendarJson(['id' => 'one'])], $history);

    $this->actingAs($user)->postJson('/integrations/google/sync')->assertOk();

    expect($user->fresh()->google_calendar_marker)->toBe($marker);
    expect(json_decode((string) $history[1]['request']->getBody(), true)['extendedProperties']['private']['koakademy_schedule_owner'])->toBe($marker);
});

it('keeps the marker after a partial sync failure so inserted events can be removed', function (): void {
    $user = User::factory()->create(['role' => UserRole::Instructor]);
    connectCalendarUser($user);
    $class = addCalendarSchedule($user);
    Schedule::factory()->create(['class_id' => $class->id]);
    $history = [];
    fakeCalendarHttp([
        calendarJson(['items' => []]),
        calendarJson(['id' => 'one']),
        calendarJson(['error' => ['message' => 'unavailable']], 503),
    ], $history);

    $this->actingAs($user)->postJson('/integrations/google/sync')->assertInternalServerError();
    $marker = $user->fresh()->google_calendar_marker;
    expect($marker)->toBeString()->toHaveLength(64);
    expect(json_decode((string) $history[1]['request']->getBody(), true)['extendedProperties']['private']['koakademy_schedule_owner'])->toBe($marker);

    $history = [];
    fakeCalendarHttp([calendarJson(['items' => [calendarEvent('one', $marker)]]), new Response(204)], $history);
    $this->postJson('/integrations/google/unsync')->assertOk()
        ->assertJsonPath('message', 'Removed 1 events from Google Calendar.');
    expect($history[1]['request']->getUri()->getPath())->toEndWith('/events/one');
});

it('keeps the ownership marker when a Google account is disconnected and reconnected', function (): void {
    $user = User::factory()->create(['role' => UserRole::Instructor]);
    connectCalendarUser($user);
    addCalendarSchedule($user);
    $history = [];
    fakeCalendarHttp([calendarJson(['items' => []]), calendarJson(['id' => 'one'])], $history);
    $this->actingAs($user)->postJson('/integrations/google/sync')->assertOk();
    $marker = $user->fresh()->google_calendar_marker;

    $this->post('/integrations/google/disconnect')->assertRedirect();
    connectCalendarUser($user);
    $history = [];
    fakeCalendarHttp([calendarJson(['items' => [calendarEvent('one', $marker)]]), new Response(204)], $history);
    $this->postJson('/integrations/google/unsync')->assertOk()
        ->assertJsonPath('message', 'Removed 1 events from Google Calendar.');

    expect($user->fresh()->google_calendar_marker)->toBe($marker);
    expect($history[1]['request']->getUri()->getPath())->toEndWith('/events/one');
});

it('collects every page before deleting owned series, including after an empty page', function (): void {
    $user = User::factory()->create();
    connectCalendarUser($user);
    $marker = str_repeat('c', 64);
    DB::table('users')->where('id', $user->id)->update(['google_calendar_marker' => $marker]);
    $history = [];
    fakeCalendarHttp([
        calendarJson(['items' => [], 'nextPageToken' => 'page-2']),
        calendarJson(['items' => [calendarEvent('one', $marker)], 'nextPageToken' => 'page-3']),
        calendarJson(['items' => [
            calendarEvent('one', $marker),
            calendarEvent('two', $marker),
            [...calendarEvent('cancelled-instance', $marker), 'recurringEventId' => 'one', 'status' => 'cancelled'],
            [...calendarEvent('cancelled-series', $marker), 'status' => 'cancelled'],
            calendarEvent('foreign', str_repeat('d', 64)),
        ]]),
        new Response(204),
        new Response(204),
    ], $history);

    $this->actingAs($user->fresh())->postJson('/integrations/google/unsync')->assertOk()
        ->assertJsonPath('message', 'Removed 2 events from Google Calendar.');

    expect(array_map(fn ($entry) => $entry['request']->getMethod(), $history))->toBe(['GET', 'GET', 'GET', 'DELETE', 'DELETE']);
    expect(calendarRequestQuery($history[0]['request']))->not->toHaveKey('pageToken');
    expect(calendarRequestQuery($history[1]['request'])['pageToken'])->toBe('page-2');
    expect(calendarRequestQuery($history[2]['request'])['pageToken'])->toBe('page-3');
    expect(calendarRequestQuery($history[2]['request'])['singleEvents'])->toBe('false');
    expect($history[3]['request']->getUri()->getPath())->toEndWith('/events/one');
    expect($history[4]['request']->getUri()->getPath())->toEndWith('/events/two');
});

it('does not delete any events when a later provider page fails', function (): void {
    $user = User::factory()->create();
    connectCalendarUser($user);
    $marker = str_repeat('e', 64);
    DB::table('users')->where('id', $user->id)->update(['google_calendar_marker' => $marker]);
    $history = [];
    fakeCalendarHttp([
        calendarJson(['items' => [calendarEvent('one', $marker)], 'nextPageToken' => 'page-2']),
        calendarJson(['error' => ['message' => 'unavailable']], 503),
    ], $history);

    $this->actingAs($user->fresh())->postJson('/integrations/google/unsync')->assertInternalServerError();

    expect(array_map(fn ($entry) => $entry['request']->getMethod(), $history))->toBe(['GET', 'GET']);
});

it('fails safely if the provider repeats a page token', function (): void {
    $user = User::factory()->create();
    connectCalendarUser($user);
    $marker = str_repeat('e', 64);
    DB::table('users')->where('id', $user->id)->update(['google_calendar_marker' => $marker]);
    $history = [];
    fakeCalendarHttp([
        calendarJson(['items' => [calendarEvent('one', $marker)], 'nextPageToken' => 'same-page']),
        calendarJson(['items' => [calendarEvent('two', $marker)], 'nextPageToken' => 'same-page']),
    ], $history);

    $this->actingAs($user->fresh())->postJson('/integrations/google/unsync')->assertInternalServerError();

    expect(array_map(fn ($entry) => $entry['request']->getMethod(), $history))->toBe(['GET', 'GET']);
});

it('reports a partial deletion failure and allows a later retry', function (): void {
    $user = User::factory()->create();
    connectCalendarUser($user);
    $marker = str_repeat('f', 64);
    DB::table('users')->where('id', $user->id)->update(['google_calendar_marker' => $marker]);
    $history = [];
    fakeCalendarHttp([
        calendarJson(['items' => [calendarEvent('one', $marker), calendarEvent('two', $marker)]]),
        new Response(204),
        calendarJson(['error' => ['message' => 'unavailable']], 503),
    ], $history);

    $this->actingAs($user->fresh())->postJson('/integrations/google/unsync')->assertInternalServerError()
        ->assertJsonPath('message', 'Failed to finish unsyncing. Some events may have been removed; please try again.');
    expect(array_map(fn ($entry) => $entry['request']->getMethod(), $history))->toBe(['GET', 'DELETE', 'DELETE']);

    $history = [];
    fakeCalendarHttp([calendarJson(['items' => [calendarEvent('two', $marker)]]), new Response(204)], $history);
    $this->postJson('/integrations/google/unsync')->assertOk()
        ->assertJsonPath('message', 'Removed 1 events from Google Calendar.');
    expect($history[1]['request']->getUri()->getPath())->toEndWith('/events/two');
});

it('uses the current academic term instead of a hardcoded 18-week recurrence', function (): void {
    $user = User::factory()->create(['role' => UserRole::Instructor]);
    connectCalendarUser($user);
    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2026-06-10',
        'semester' => 1,
    ]);
    addCalendarSchedule($user);
    $history = [];
    fakeCalendarHttp([calendarJson(['items' => []]), calendarJson(['id' => 'series'])], $history);

    $this->actingAs($user)->postJson('/integrations/google/sync')
        ->assertOk()->assertJsonPath('message', 'Synced 1 events to Google Calendar.');

    $body = json_decode((string) $history[1]['request']->getBody(), true);
    $feedUid = app(CalendarScheduleService::class)->getOccurrences($user)[0]['uid'];
    $providerUid = hash('sha256', 'google-calendar:'.$user->fresh()->google_calendar_marker.':'.$feedUid);

    expect($body['start']['dateTime'])->toBe('2026-06-01T08:00:00')
        ->and($body['end']['dateTime'])->toBe('2026-06-01T09:00:00')
        ->and($body['recurrence'])->toBe(['RRULE:FREQ=WEEKLY;UNTIL=20260608T080000Z'])
        ->and($body['iCalUID'])->toBe($providerUid.'@koakademy.edu');
});

it('reconciles repeated syncs without inserting duplicate events', function (): void {
    $user = User::factory()->create(['role' => UserRole::Instructor]);
    connectCalendarUser($user);
    addCalendarSchedule($user);

    $history = [];
    fakeCalendarHttp([calendarJson(['items' => []]), calendarJson(['id' => 'series-one'])], $history);
    $this->actingAs($user)->postJson('/integrations/google/sync')->assertOk()
        ->assertJsonPath('created', 1)
        ->assertJsonPath('updated', 0)
        ->assertJsonPath('retained', 0)
        ->assertJsonPath('removed', 0);

    $insertedBody = calendarRequestBody($history[1]);
    $marker = $user->fresh()->google_calendar_marker;

    $history = [];
    fakeCalendarHttp([calendarJson(['items' => [calendarEventFromRequestBody($insertedBody, 'series-one')]])], $history);
    $this->postJson('/integrations/google/sync')->assertOk()
        ->assertJsonPath('created', 0)
        ->assertJsonPath('updated', 0)
        ->assertJsonPath('retained', 1)
        ->assertJsonPath('removed', 0);

    expect(array_map(fn ($entry) => $entry['request']->getMethod(), $history))->toBe(['GET']);
    expect(calendarRequestQuery($history[0]['request'])['privateExtendedProperty'])
        ->toBe('koakademy_schedule_owner='.$marker);
    expect(calendarRequestQuery($history[0]['request'])['singleEvents'])->toBe('false');
});

it('retries a partial sync without duplicating the event that was already inserted', function (): void {
    $user = User::factory()->create(['role' => UserRole::Instructor]);
    connectCalendarUser($user);
    $class = addCalendarSchedule($user);
    Schedule::factory()->create([
        'class_id' => $class->id,
        'day_of_week' => 'Tuesday',
        'start_time' => '10:00',
        'end_time' => '11:00',
    ]);

    $history = [];
    fakeCalendarHttp([
        calendarJson(['items' => []]),
        calendarJson(['id' => 'inserted-one']),
        calendarJson(['error' => ['message' => 'unavailable']], 503),
    ], $history);
    $this->actingAs($user)->postJson('/integrations/google/sync')->assertInternalServerError();

    $firstBody = calendarRequestBody($history[1]);

    $history = [];
    fakeCalendarHttp([
        calendarJson(['items' => [calendarEventFromRequestBody($firstBody, 'inserted-one')]]),
        calendarJson(['id' => 'inserted-two']),
    ], $history);
    $this->postJson('/integrations/google/sync')->assertOk()
        ->assertJsonPath('created', 1)
        ->assertJsonPath('updated', 0)
        ->assertJsonPath('retained', 1)
        ->assertJsonPath('removed', 0);

    expect(array_map(fn ($entry) => $entry['request']->getMethod(), $history))->toBe(['GET', 'POST']);
    expect(calendarRequestBody($history[1])['extendedProperties']['private']['koakademy_schedule_event_key'])
        ->not->toBe($firstBody['extendedProperties']['private']['koakademy_schedule_event_key']);
});

it('updates the existing series when a meeting changes', function (): void {
    $user = User::factory()->create(['role' => UserRole::Instructor]);
    connectCalendarUser($user);
    $class = addCalendarSchedule($user);

    $history = [];
    fakeCalendarHttp([calendarJson(['items' => []]), calendarJson(['id' => 'series-one'])], $history);
    $this->actingAs($user)->postJson('/integrations/google/sync')->assertOk();
    $insertedBody = calendarRequestBody($history[1]);

    $class->update(['section' => 'B-2']);
    Schedule::query()->where('class_id', $class->id)->firstOrFail()->update([
        'day_of_week' => 'Tuesday',
        'start_time' => '10:00',
        'end_time' => '11:00',
    ]);

    $history = [];
    fakeCalendarHttp([
        calendarJson(['items' => [calendarEventFromRequestBody($insertedBody, 'series-one')]]),
        calendarJson(['id' => 'series-one']),
    ], $history);
    $this->postJson('/integrations/google/sync')->assertOk()
        ->assertJsonPath('created', 0)
        ->assertJsonPath('updated', 1)
        ->assertJsonPath('retained', 0)
        ->assertJsonPath('removed', 0);

    expect(array_map(fn ($entry) => $entry['request']->getMethod(), $history))->toBe(['GET', 'PATCH']);
    expect($history[1]['request']->getUri()->getPath())->toEndWith('/events/series-one');

    $patchBody = calendarRequestBody($history[1]);
    expect($patchBody['start']['dateTime'])->toBe('2026-06-02T10:00:00')
        ->and($patchBody['end']['dateTime'])->toBe('2026-06-02T11:00:00')
        ->and($patchBody['description'])->toBe('Section: B-2')
        ->and($patchBody)->not->toHaveKey('iCalUID');
});

it('removes only the owned series for a deleted meeting', function (): void {
    $user = User::factory()->create(['role' => UserRole::Instructor]);
    connectCalendarUser($user);
    $class = addCalendarSchedule($user);
    $secondSchedule = Schedule::factory()->create([
        'class_id' => $class->id,
        'day_of_week' => 'Tuesday',
        'start_time' => '10:00',
        'end_time' => '11:00',
    ]);

    $history = [];
    fakeCalendarHttp([
        calendarJson(['items' => []]),
        calendarJson(['id' => 'series-one']),
        calendarJson(['id' => 'series-two']),
    ], $history);
    $this->actingAs($user)->postJson('/integrations/google/sync')->assertOk();

    $firstBody = calendarRequestBody($history[1]);
    $secondBody = calendarRequestBody($history[2]);
    $marker = $user->fresh()->google_calendar_marker;
    $secondSchedule->delete();

    $foreignMarker = str_repeat('b', 64);
    $history = [];
    fakeCalendarHttp([
        calendarJson(['items' => [
            calendarEventFromRequestBody($firstBody, 'series-one'),
            calendarEventFromRequestBody($secondBody, 'series-two'),
            [
                ...calendarEventFromRequestBody($firstBody, 'instance-one'),
                'recurringEventId' => 'series-one',
            ],
            calendarEvent('personal'),
            [
                ...calendarEvent('foreign', $foreignMarker),
                'extendedProperties' => ['private' => [
                    'koakademy_schedule_owner' => $foreignMarker,
                    'koakademy_schedule_event_key' => $secondBody['extendedProperties']['private']['koakademy_schedule_event_key'],
                ]],
            ],
        ]]),
        new Response(204),
    ], $history);

    $this->postJson('/integrations/google/sync')->assertOk()
        ->assertJsonPath('created', 0)
        ->assertJsonPath('updated', 0)
        ->assertJsonPath('retained', 1)
        ->assertJsonPath('removed', 1);

    expect(array_map(fn ($entry) => $entry['request']->getMethod(), $history))->toBe(['GET', 'DELETE']);
    expect($history[1]['request']->getUri()->getPath())->toEndWith('/events/series-two');
});

it('removes every owned series when the schedule becomes empty', function (): void {
    $user = User::factory()->create(['role' => UserRole::Instructor]);
    connectCalendarUser($user);
    $class = addCalendarSchedule($user);
    Schedule::factory()->create([
        'class_id' => $class->id,
        'day_of_week' => 'Tuesday',
        'start_time' => '10:00',
        'end_time' => '11:00',
    ]);

    $history = [];
    fakeCalendarHttp([
        calendarJson(['items' => []]),
        calendarJson(['id' => 'series-one']),
        calendarJson(['id' => 'series-two']),
    ], $history);
    $this->actingAs($user)->postJson('/integrations/google/sync')->assertOk();
    $firstBody = calendarRequestBody($history[1]);
    $secondBody = calendarRequestBody($history[2]);

    Schedule::query()->where('class_id', $class->id)->delete();

    $history = [];
    fakeCalendarHttp([
        calendarJson(['items' => [
            calendarEventFromRequestBody($firstBody, 'series-one'),
            calendarEventFromRequestBody($secondBody, 'series-two'),
        ]]),
        new Response(204),
        new Response(204),
    ], $history);

    $this->postJson('/integrations/google/sync')->assertOk()
        ->assertJsonPath('message', 'Synced 0 events to Google Calendar. Removed 2 outdated events.')
        ->assertJsonPath('created', 0)
        ->assertJsonPath('updated', 0)
        ->assertJsonPath('retained', 0)
        ->assertJsonPath('removed', 2);

    expect(array_map(fn ($entry) => $entry['request']->getMethod(), $history))->toBe(['GET', 'DELETE', 'DELETE']);
});

it('replaces owned events from older syncs that predate reconciliation keys', function (): void {
    $user = User::factory()->create(['role' => UserRole::Instructor]);
    connectCalendarUser($user);
    addCalendarSchedule($user);
    $marker = str_repeat('a', 64);
    DB::table('users')->where('id', $user->id)->update(['google_calendar_marker' => $marker]);

    $history = [];
    fakeCalendarHttp([
        calendarJson(['items' => [calendarEvent('legacy', $marker)]]),
        calendarJson(['id' => 'series-one']),
        new Response(204),
    ], $history);

    $this->actingAs($user->fresh())->postJson('/integrations/google/sync')->assertOk()
        ->assertJsonPath('created', 1)
        ->assertJsonPath('updated', 0)
        ->assertJsonPath('retained', 0)
        ->assertJsonPath('removed', 1);

    expect(array_map(fn ($entry) => $entry['request']->getMethod(), $history))->toBe(['GET', 'POST', 'DELETE']);
    expect($history[2]['request']->getUri()->getPath())->toEndWith('/events/legacy');
});

it('keeps reconciling the same series after disconnect and reconnect', function (): void {
    $user = User::factory()->create(['role' => UserRole::Instructor]);
    connectCalendarUser($user);
    addCalendarSchedule($user);

    $history = [];
    fakeCalendarHttp([calendarJson(['items' => []]), calendarJson(['id' => 'series-one'])], $history);
    $this->actingAs($user)->postJson('/integrations/google/sync')->assertOk();
    $insertedBody = calendarRequestBody($history[1]);
    $marker = $user->fresh()->google_calendar_marker;

    $this->post('/integrations/google/disconnect')->assertRedirect();
    connectCalendarUser($user);

    $history = [];
    fakeCalendarHttp([calendarJson(['items' => [calendarEventFromRequestBody($insertedBody, 'series-one')]])], $history);
    $this->postJson('/integrations/google/sync')->assertOk()
        ->assertJsonPath('created', 0)
        ->assertJsonPath('retained', 1);

    expect($user->fresh()->google_calendar_marker)->toBe($marker);
    expect(array_map(fn ($entry) => $entry['request']->getMethod(), $history))->toBe(['GET']);
});

it('does not use a different user connected account and requires authentication', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    connectCalendarUser($owner);
    $history = [];
    fakeCalendarHttp([], $history);

    $this->postJson('/integrations/google/unsync')->assertUnauthorized();
    $this->actingAs($other)->postJson('/integrations/google/unsync')->assertBadRequest()
        ->assertJsonPath('message', 'Not connected');
    expect($history)->toBeEmpty();
});
