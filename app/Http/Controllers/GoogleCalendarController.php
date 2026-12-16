<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ConnectedAccount;
use App\Models\User;
use App\Services\ApplicationIntegrationSettingsService;
use App\Services\CalendarScheduleService;
use Carbon\CarbonImmutable;
use Exception;
use Google\Client;
use Google\Service\Calendar;
use Google\Service\Calendar\Event;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use RuntimeException;

final class GoogleCalendarController extends Controller
{
    private const string OWNER_PROPERTY = 'koakademy_schedule_owner';

    private const string EVENT_KEY_PROPERTY = 'koakademy_schedule_event_key';

    private const string EVENT_UID_DOMAIN = '@koakademy.edu';

    public function __construct(
        private readonly CalendarScheduleService $calendarScheduleService,
    ) {}

    public function connect()
    {
        $settings = app(ApplicationIntegrationSettingsService::class);
        if (! $settings->isGoogleCalendarEnabled()) {
            return redirect('/profile')->with('error', 'Google Calendar integration is disabled by the administrator.');
        }

        $settings->applyRuntimeConfig();

        return Socialite::driver('google')
            ->scopes(['https://www.googleapis.com/auth/calendar'])
            ->with(['access_type' => 'offline', 'prompt' => 'consent select_account'])
            ->redirect();
    }

    public function callback()
    {
        try {
            app(ApplicationIntegrationSettingsService::class)->applyRuntimeConfig();
            $googleUser = Socialite::driver('google')->user();
            $user = Auth::user();

            ConnectedAccount::updateOrCreate(
                [
                    'user_id' => $user->id,
                    'provider' => 'google',
                ],
                [
                    'provider_id' => $googleUser->getId(),
                    'name' => $googleUser->getName(),
                    'nickname' => $googleUser->getNickname(),
                    'email' => $googleUser->getEmail(),
                    'avatar_path' => $googleUser->getAvatar(),
                    'token' => $googleUser->token,
                    'refresh_token' => $googleUser->refreshToken,
                    'expires_at' => now()->addSeconds($googleUser->expiresIn),
                ]
            );

            return redirect('/profile')->with('success', 'Google Calendar connected successfully!');
        } catch (Exception $e) {
            Log::error('Google OAuth Error: '.$e->getMessage());

            return redirect('/profile')->with('error', 'Failed to connect Google Calendar.');
        }
    }

    public function disconnect()
    {
        $user = Auth::user();
        ConnectedAccount::where('user_id', $user->id)->where('provider', 'google')->delete();

        return redirect('/profile')->with('success', 'Google Calendar disconnected.');
    }

    public function sync(Request $request)
    {
        $settings = app(ApplicationIntegrationSettingsService::class);
        if (! $settings->isGoogleCalendarEnabled()) {
            return response()->json(['message' => 'Google Calendar integration is disabled by system administrator.'], 403);
        }

        $user = Auth::user();
        $account = ConnectedAccount::where('user_id', $user->id)
            ->where('provider', 'google')
            ->latest('id')
            ->first();

        if (! $account) {
            return response()->json(['message' => 'Not connected'], 400);
        }

        try {
            $client = $this->getGoogleClient($account);
            $service = new Calendar($client);

            // Fetch schedules based on user role and the current academic period.
            $occurrences = $this->calendarScheduleService->getOccurrences($user);
            $ownerMarker = $this->calendarOwnerMarker($user, $occurrences !== []);

            if ($ownerMarker === null) {
                return response()->json([
                    'message' => 'Synced 0 events to Google Calendar.',
                    'created' => 0,
                    'updated' => 0,
                    'retained' => 0,
                    'removed' => 0,
                ]);
            }

            $result = $this->reconcileOwnedEvents($service, 'primary', $ownerMarker, $occurrences);
            $syncedCount = $result['created'] + $result['updated'] + $result['retained'];
            $message = "Synced {$syncedCount} events to Google Calendar.";

            if ($result['removed'] > 0) {
                $message .= " Removed {$result['removed']} outdated events.";
            }

            return response()->json([
                'message' => $message,
                ...$result,
            ]);

        } catch (Exception $e) {
            Log::error('Google Calendar Sync Error: '.$e->getMessage());

            return response()->json(['message' => 'Failed to sync calendar.'], 500);
        }
    }

    public function unsync(Request $request)
    {
        $user = Auth::user();
        $account = ConnectedAccount::where('user_id', $user->id)
            ->where('provider', 'google')
            ->latest('id')
            ->first();

        if (! $account) {
            return response()->json(['message' => 'Not connected'], 400);
        }

        $ownerMarker = $user->google_calendar_marker;
        if (! is_string($ownerMarker) || $ownerMarker === '') {
            return response()->json(['message' => 'No synced events found to remove.']);
        }

        try {
            $client = $this->getGoogleClient($account);
            $service = new Calendar($client);
            $calendarId = 'primary';
            $eventIds = [];

            // Finish listing before deleting: deleting during pagination can change the result set.
            foreach ($this->listOwnedEvents($service, $calendarId, $ownerMarker) as $event) {
                $properties = $event->getExtendedProperties()?->getPrivate() ?? [];
                $marker = $properties[self::OWNER_PROPERTY] ?? null;
                $eventId = $event->getId();

                if (
                    is_string($marker)
                    && hash_equals($ownerMarker, $marker)
                    && is_string($eventId)
                    && $eventId !== ''
                    && ! $event->getRecurringEventId()
                    && $event->getStatus() !== 'cancelled'
                ) {
                    $eventIds[] = $eventId;
                }
            }

            $deletedCount = 0;
            foreach (array_unique($eventIds) as $eventId) {
                $service->events->delete($calendarId, $eventId);
                $deletedCount++;
            }

            if ($deletedCount === 0) {
                return response()->json(['message' => 'No synced events found to remove.']);
            }

            return response()->json(['message' => "Removed $deletedCount events from Google Calendar."]);

        } catch (Exception $e) {
            Log::error('Google Calendar Unsync Error: '.$e->getMessage());

            return response()->json(['message' => 'Failed to finish unsyncing. Some events may have been removed; please try again.'], 500);
        }
    }

    private function getGoogleClient(ConnectedAccount $account): Client
    {
        app(ApplicationIntegrationSettingsService::class)->applyRuntimeConfig();

        $client = app(Client::class);
        $client->setClientId(config('services.google.client_id'));
        $client->setClientSecret(config('services.google.client_secret'));
        $client->setAccessToken($account->token);

        if ($account->expires_at->isPast()) {
            if ($account->refresh_token) {
                $client->fetchAccessTokenWithRefreshToken($account->refresh_token);
                $newToken = $client->getAccessToken();

                $account->update([
                    'token' => $newToken['access_token'],
                    'expires_at' => now()->addSeconds($newToken['expires_in']),
                ]);
            } else {
                throw new Exception('Token expired and no refresh token available.');
            }
        }

        return $client;
    }

    private function calendarOwnerMarker(User $user, bool $create): ?string
    {
        if ($create) {
            // The conditional update keeps concurrent first syncs from replacing each other's marker.
            $user->newQuery()->whereKey($user->getKey())->whereNull('google_calendar_marker')
                ->update(['google_calendar_marker' => bin2hex(random_bytes(32))]);
        }

        $marker = $user->newQuery()->whereKey($user->getKey())->value('google_calendar_marker');
        if (! is_string($marker) || $marker === '') {
            if ($create) {
                throw new RuntimeException('Could not establish Google Calendar event ownership.');
            }

            return null;
        }

        $user->setAttribute('google_calendar_marker', $marker);

        return $marker;
    }

    /**
     * Reconcile the desired class meetings with the events this installation already owns.
     *
     * Events are matched through the stable per-installation event key stored in their
     * private extended properties, so a retry updates an existing series instead of
     * inserting a duplicate. Events whose key is no longer desired are removed, and
     * events owned by another user or installation are left untouched.
     *
     * @param  list<array{
     *     uid: string,
     *     title: string,
     *     room: string,
     *     description: string,
     *     starts_at: CarbonImmutable,
     *     ends_at: CarbonImmutable,
     *     rrule: string,
     *     recurrence_until: CarbonImmutable|null,
     * }>  $occurrences
     * @return array{created: int, updated: int, retained: int, removed: int}
     */
    private function reconcileOwnedEvents(Calendar $service, string $calendarId, string $ownerMarker, array $occurrences): array
    {
        $desired = [];
        foreach ($occurrences as $occurrence) {
            $desired[$this->providerEventKey($ownerMarker, $occurrence['uid'])] = $occurrence;
        }

        $existingByKey = [];
        $staleEvents = [];

        foreach ($this->listOwnedEvents($service, $calendarId, $ownerMarker) as $event) {
            if ($event->getStatus() === 'cancelled' || $event->getRecurringEventId()) {
                continue;
            }

            $properties = $event->getExtendedProperties()?->getPrivate() ?? [];
            $marker = $properties[self::OWNER_PROPERTY] ?? null;
            $eventId = $event->getId();

            if (
                ! is_string($marker)
                || ! hash_equals($ownerMarker, $marker)
                || ! is_string($eventId)
                || $eventId === ''
            ) {
                continue;
            }

            $eventKey = $properties[self::EVENT_KEY_PROPERTY] ?? null;

            // A duplicate key or an event without a key (created by an older version)
            // cannot be reconciled safely, so it is removed after the desired events
            // have been created or updated.
            if (! is_string($eventKey) || $eventKey === '' || ! isset($desired[$eventKey]) || isset($existingByKey[$eventKey])) {
                $staleEvents[] = $event;

                continue;
            }

            $existingByKey[$eventKey] = $event;
        }

        $created = 0;
        $updated = 0;
        $retained = 0;

        foreach ($desired as $eventKey => $occurrence) {
            $existing = $existingByKey[$eventKey] ?? null;

            if ($existing === null) {
                $service->events->insert(
                    $calendarId,
                    $this->buildCalendarEvent($occurrence, $ownerMarker, $eventKey, withICalUid: true),
                );
                $created++;

                continue;
            }

            $desiredEvent = $this->buildCalendarEvent($occurrence, $ownerMarker, $eventKey, withICalUid: false);

            if ($this->eventMatches($existing, $desiredEvent)) {
                $retained++;

                continue;
            }

            $eventId = $existing->getId();
            if (! is_string($eventId) || $eventId === '') {
                $service->events->insert(
                    $calendarId,
                    $this->buildCalendarEvent($occurrence, $ownerMarker, $eventKey, withICalUid: true),
                );
                $created++;

                continue;
            }

            $service->events->patch($calendarId, $eventId, $desiredEvent);
            $updated++;
        }

        $removed = 0;
        foreach ($staleEvents as $event) {
            $eventId = $event->getId();
            if (! is_string($eventId) || $eventId === '') {
                continue;
            }

            $service->events->delete($calendarId, $eventId);
            $removed++;
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'retained' => $retained,
            'removed' => $removed,
        ];
    }

    /**
     * @param  array{
     *     uid: string,
     *     title: string,
     *     room: string,
     *     description: string,
     *     starts_at: CarbonImmutable,
     *     ends_at: CarbonImmutable,
     *     rrule: string,
     *     recurrence_until: CarbonImmutable|null,
     * }  $occurrence
     */
    private function buildCalendarEvent(array $occurrence, string $ownerMarker, string $eventKey, bool $withICalUid): Event
    {
        $event = new Event([
            'summary' => $occurrence['title'],
            'location' => $occurrence['room'],
            'description' => $occurrence['description'],
            'start' => [
                'dateTime' => $occurrence['starts_at']->format('Y-m-d\TH:i:s'),
                'timeZone' => config('app.timezone'),
            ],
            'end' => [
                'dateTime' => $occurrence['ends_at']->format('Y-m-d\TH:i:s'),
                'timeZone' => config('app.timezone'),
            ],
            'recurrence' => ['RRULE:'.$occurrence['rrule']],
            'extendedProperties' => [
                'private' => [
                    self::OWNER_PROPERTY => $ownerMarker,
                    self::EVENT_KEY_PROPERTY => $eventKey,
                ],
            ],
        ]);

        if ($withICalUid) {
            $event->setICalUID($eventKey.self::EVENT_UID_DOMAIN);
        }

        return $event;
    }

    /**
     * @return list<Event>
     */
    private function listOwnedEvents(Calendar $service, string $calendarId, string $ownerMarker): array
    {
        $events = [];
        $pageToken = null;
        $seenPageTokens = [];

        do {
            $options = [
                'privateExtendedProperty' => self::OWNER_PROPERTY.'='.$ownerMarker,
                'singleEvents' => false,
            ];
            if ($pageToken !== null) {
                $options['pageToken'] = $pageToken;
            }

            $response = $service->events->listEvents($calendarId, $options);
            foreach ($response->getItems() ?? [] as $event) {
                if ($event instanceof Event) {
                    $events[] = $event;
                }
            }

            $pageToken = $response->getNextPageToken() ?: null;
            if ($pageToken !== null && isset($seenPageTokens[$pageToken])) {
                throw new RuntimeException('Google Calendar returned a repeated page token.');
            }
            if ($pageToken !== null) {
                $seenPageTokens[$pageToken] = true;
            }
        } while ($pageToken !== null);

        return $events;
    }

    private function providerEventKey(string $ownerMarker, string $occurrenceUid): string
    {
        return hash('sha256', "google-calendar:{$ownerMarker}:{$occurrenceUid}");
    }

    private function eventMatches(Event $existing, Event $desired): bool
    {
        $existingProperties = $existing->getExtendedProperties()?->getPrivate() ?? [];
        $desiredProperties = $desired->getExtendedProperties()?->getPrivate() ?? [];

        foreach ([self::OWNER_PROPERTY, self::EVENT_KEY_PROPERTY] as $property) {
            if (($existingProperties[$property] ?? null) !== ($desiredProperties[$property] ?? null)) {
                return false;
            }
        }

        if (
            $existing->getSummary() !== $desired->getSummary()
            || $existing->getLocation() !== $desired->getLocation()
            || $existing->getDescription() !== $desired->getDescription()
            || ($existing->getRecurrence() ?? []) !== ($desired->getRecurrence() ?? [])
        ) {
            return false;
        }

        return $this->sameDateTime($existing->getStart()?->getDateTime(), $desired->getStart()?->getDateTime())
            && $this->sameDateTime($existing->getEnd()?->getDateTime(), $desired->getEnd()?->getDateTime());
    }

    private function sameDateTime(?string $existing, ?string $desired): bool
    {
        if ($existing === null || $desired === null) {
            return $existing === $desired;
        }

        try {
            return CarbonImmutable::parse($existing)->equalTo(CarbonImmutable::parse($desired));
        } catch (Exception) {
            return $existing === $desired;
        }
    }
}
