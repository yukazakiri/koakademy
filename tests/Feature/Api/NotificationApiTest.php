<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('lists, marks read, marks all read, and deletes notifications with pusher realtime config', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    config([
        'broadcasting.default' => 'pusher',
        'broadcasting.connections.pusher.key' => 'test-pusher-key',
        'broadcasting.connections.pusher.secret' => 'test-pusher-secret',
        'broadcasting.connections.pusher.app_id' => '123456',
        'broadcasting.connections.pusher.options.cluster' => 'ap1',
        'broadcasting.connections.pusher.options.host' => 'api-ap1.pusher.com',
        'broadcasting.connections.pusher.options.port' => 443,
        'broadcasting.connections.pusher.options.scheme' => 'https',
        'broadcasting.connections.pusher.options.useTLS' => true,
    ]);

    $id1 = (string) Str::uuid();
    $id2 = (string) Str::uuid();

    $student->notifications()->create([
        'id' => $id1,
        'type' => 'App\\Notifications\\GradePostedNotification',
        'data' => [
            'title' => 'Midterm Grade Posted',
            'message' => 'Your IT-201 midterm grade is now available.',
            'type' => 'success',
        ],
    ]);

    $student->notifications()->create([
        'id' => $id2,
        'type' => 'App\\Notifications\\TuitionPaymentApproved',
        'data' => [
            'title' => 'Payment Verified',
            'message' => 'Your tuition receipt #901 has been verified.',
            'type' => 'info',
        ],
    ]);

    $token = $student->createToken('KoAkademy Android', ['mobile:read', 'mobile:write'])->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/v1/notifications')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.unread_count', 2)
        ->assertJsonPath('realtime.enabled', true)
        ->assertJsonPath('realtime.driver', 'pusher')
        ->assertJsonPath('realtime.key', 'test-pusher-key')
        ->assertJsonPath('realtime.ws_host', 'ws-ap1.pusher.com')
        ->assertJsonPath('realtime.channel', "private-App.Models.User.{$student->id}")
        ->assertJsonPath('realtime.auth_endpoint', '/api/v1/broadcasting/auth');

    $this->withToken($token)
        ->postJson("/api/v1/notifications/{$id1}/read")
        ->assertOk()
        ->assertJsonPath('unread_count', 1);

    $this->withToken($token)
        ->postJson('/api/v1/notifications/read-all')
        ->assertOk()
        ->assertJsonPath('unread_count', 0);

    $this->withToken($token)
        ->deleteJson("/api/v1/notifications/{$id2}")
        ->assertOk()
        ->assertJsonPath('unread_count', 0);

    $this->withToken($token)
        ->getJson('/api/v1/notifications')
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

it('authorizes own private user channel via pusher broadcast auth and rejects others', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);
    $other = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    config([
        'broadcasting.default' => 'pusher',
        'broadcasting.connections.pusher.key' => 'test-pusher-key',
        'broadcasting.connections.pusher.secret' => 'test-pusher-secret',
        'broadcasting.connections.pusher.app_id' => '123456',
        'broadcasting.connections.pusher.options.cluster' => 'ap1',
    ]);
    Illuminate\Support\Facades\Broadcast::purge();
    require base_path('routes/channels.php');

    $token = $student->createToken('KoAkademy Android', ['mobile:read', 'mobile:write'])->plainTextToken;

    $this->withToken($token)
        ->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => '12345.67890',
            'channel_name' => "private-App.Models.User.{$student->id}",
        ])
        ->assertOk()
        ->assertJsonStructure(['auth']);

    $this->withToken($token)
        ->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => '12345.67890',
            'channel_name' => "private-App.Models.User.{$other->id}",
        ])
        ->assertForbidden();
});

it('marks notifications unread, clears read or all notifications, and isolates other users', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);
    $other = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $id1 = (string) Str::uuid();
    $id2 = (string) Str::uuid();
    $otherId = (string) Str::uuid();

    $student->notifications()->create([
        'id' => $id1,
        'type' => 'App\\Notifications\\GradePostedNotification',
        'data' => ['title' => 'First', 'message' => 'Body 1'],
    ]);
    $student->notifications()->create([
        'id' => $id2,
        'type' => 'App\\Notifications\\TuitionPaymentApproved',
        'data' => ['title' => 'Second', 'message' => 'Body 2'],
    ]);
    $other->notifications()->create([
        'id' => $otherId,
        'type' => 'App\\Notifications\\GradePostedNotification',
        'data' => ['title' => 'Other User', 'message' => 'Should stay'],
    ]);

    $token = $student->createToken('KoAkademy Android', ['mobile:read', 'mobile:write'])->plainTextToken;

    $this->withToken($token)
        ->postJson("/api/v1/notifications/{$id1}/read")
        ->assertOk()
        ->assertJsonPath('unread_count', 1)
        ->assertJsonPath('total', 2);

    $this->withToken($token)
        ->postJson("/api/v1/notifications/{$id1}/unread")
        ->assertOk()
        ->assertJsonPath('unread_count', 2)
        ->assertJsonPath('total', 2)
        ->assertJsonPath('read_at', null);

    // Mark id1 read again, then clear only read notifications
    $this->withToken($token)
        ->postJson("/api/v1/notifications/{$id1}/read")
        ->assertOk();

    $this->withToken($token)
        ->deleteJson('/api/v1/notifications?scope=read')
        ->assertOk()
        ->assertJsonPath('deleted_count', 1)
        ->assertJsonPath('unread_count', 1)
        ->assertJsonPath('total', 1);

    // Clear remaining notifications
    $this->withToken($token)
        ->deleteJson('/api/v1/notifications?scope=all')
        ->assertOk()
        ->assertJsonPath('deleted_count', 1)
        ->assertJsonPath('unread_count', 0)
        ->assertJsonPath('total', 0);

    // Other user's notification must remain untouched
    expect($other->notifications()->count())->toBe(1);
});

it('rejects malformed non-uuid notification ids cleanly and deletes idempotently', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);
    $token = $student->createToken('KoAkademy Android', ['mobile:read', 'mobile:write'])->plainTextToken;

    $this->withToken($token)
        ->postJson('/api/v1/notifications/rt-123456/read')
        ->assertNotFound();

    $this->withToken($token)
        ->postJson('/api/v1/notifications/rt-123456/unread')
        ->assertNotFound();

    $this->withToken($token)
        ->deleteJson('/api/v1/notifications/rt-123456')
        ->assertNotFound();

    $missingUuid = (string) Str::uuid();
    $this->withToken($token)
        ->deleteJson("/api/v1/notifications/{$missingUuid}")
        ->assertOk()
        ->assertJsonPath('deleted', false)
        ->assertJsonPath('unread_count', 0)
        ->assertJsonPath('total', 0);
});
