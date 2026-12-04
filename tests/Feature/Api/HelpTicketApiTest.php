<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\HelpTicket;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('allows a student to create, list, view, and reply to help desk tickets', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);
    $other = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);
    $token = $student->createToken('KoAkademy Android', ['mobile:read', 'mobile:write'])->plainTextToken;

    $created = $this->withToken($token)
        ->postJson('/api/v1/help/tickets', [
            'type' => 'support',
            'priority' => 'medium',
            'subject' => 'Missing grade in IT-201',
            'message' => 'My midterm grade is still blank.',
        ])
        ->assertCreated()
        ->assertJsonPath('data.subject', 'Missing grade in IT-201')
        ->assertJsonPath('data.status', 'open');

    $ticketId = $created->json('data.id');

    $this->withToken($token)
        ->getJson('/api/v1/help/tickets')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    HelpTicket::query()->whereKey($ticketId)->update(['status' => 'resolved']);

    $this->withToken($token)
        ->postJson("/api/v1/help/tickets/{$ticketId}/reply", [
            'message' => 'Still not visible after refresh.',
        ])
        ->assertCreated()
        ->assertJsonPath('data.status', 'open')
        ->assertJsonCount(1, 'data.replies');
});

it('forbids viewing or replying to another student ticket', function (): void {
    $school = School::factory()->create();
    $owner = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);
    $other = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $ticket = HelpTicket::query()->create([
        'user_id' => $owner->id,
        'type' => 'support',
        'priority' => 'low',
        'subject' => 'Private ticket',
        'message' => 'Only owner should see this.',
        'status' => 'open',
    ]);

    $otherToken = $other->createToken('Other', ['mobile:read', 'mobile:write'])->plainTextToken;

    $this->withToken($otherToken)
        ->getJson("/api/v1/help/tickets/{$ticket->id}")
        ->assertForbidden();

    $this->withToken($otherToken)
        ->postJson("/api/v1/help/tickets/{$ticket->id}/reply", [
            'message' => 'Intruder reply',
        ])
        ->assertForbidden();
});
