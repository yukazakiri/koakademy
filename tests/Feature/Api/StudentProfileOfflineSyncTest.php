<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->school = School::factory()->create();
    $this->registrar = User::factory()->create(['role' => UserRole::Registrar, 'school_id' => $this->school->id]);
    $this->student = Student::factory()->create([
        'school_id' => $this->school->id,
        'first_name' => 'Maria',
        'last_name' => 'Reyes',
        'email' => 'original@example.com',
        'remarks' => 'Original remarks',
    ]);
    $this->path = "/api/v1/admin/records/students/{$this->student->id}";
    Sanctum::actingAs($this->registrar, ['*']);
    $this->withHeader('X-KoAkademy-School', (string) $this->school->id);
});

it('rebases fields independently and safely replays a committed request after a lost response', function (): void {
    $this->getJson($this->path)->assertOk()
        ->assertJsonPath('data.offline_profile.school_id', $this->school->id)
        ->assertJsonPath('data.offline_profile.values.email', 'original@example.com');

    $this->student->update(['remarks' => 'Web edit']);
    $payload = [
        'operation_id' => (string) Str::uuid(),
        'school_id' => $this->school->id,
        'changes' => ['email' => ['before' => 'original@example.com', 'after' => null]],
    ];
    $this->patchJson($this->path.'/offline-profile', $payload)
        ->assertOk()->assertJsonPath('code', 'STUDENT_PROFILE_SYNCED');
    expect($this->student->refresh()->email)->toBeNull()
        ->and($this->student->remarks)->toBe('Web edit');

    $this->student->update(['email' => 'newer@example.com']);
    $this->patchJson($this->path.'/offline-profile', $payload)->assertOk();
    expect($this->student->refresh()->email)->toBe('newer@example.com');

    $payload['changes']['email']['after'] = 'other@example.com';
    $this->patchJson($this->path.'/offline-profile', $payload)
        ->assertConflict()->assertJsonPath('code', 'SYNC_KEY_REUSED');
    $this->assertDatabaseCount('student_profile_sync_receipts', 1);
});

it('preserves both records and pending work when any changed field conflicts', function (): void {
    $this->student->update(['email' => 'server@example.com']);
    $payload = [
        'operation_id' => (string) Str::uuid(),
        'school_id' => $this->school->id,
        'changes' => [
            'email' => ['before' => 'original@example.com', 'after' => 'offline@example.com'],
            'remarks' => ['before' => 'Original remarks', 'after' => 'Offline remarks'],
        ],
    ];
    $this->patchJson($this->path.'/offline-profile', $payload)
        ->assertConflict()->assertJsonPath('current.email', 'server@example.com');
    expect($this->student->refresh()->email)->toBe('server@example.com')
        ->and($this->student->remarks)->toBe('Original remarks');
    $this->assertDatabaseCount('student_profile_sync_receipts', 0);
});

it('rejects proposed names that the student model would rewrite', function (): void {
    $this->patchJson($this->path.'/offline-profile', [
        'operation_id' => (string) Str::uuid(),
        'school_id' => $this->school->id,
        'changes' => [
            'first_name' => ['before' => 'Maria', 'after' => '<b>Ana</b>'],
            'remarks' => ['before' => 'Original remarks', 'after' => 'Offline remarks'],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors('changes.first_name.after');

    expect($this->student->refresh()->first_name)->toBe('Maria')
        ->and($this->student->remarks)->toBe('Original remarks');
    $this->assertDatabaseCount('student_profile_sync_receipts', 0);
});

it('rejects changes outside the sync contract and outside the authenticated campus', function (): void {
    $payload = [
        'operation_id' => (string) Str::uuid(),
        'school_id' => $this->school->id,
        'changes' => ['status' => ['before' => 'applicant', 'after' => 'enrolled']],
    ];
    $this->patchJson($this->path.'/offline-profile', $payload)->assertUnprocessable();
    $payload['changes'] = ['email' => ['before' => 'original@example.com']];
    $this->patchJson($this->path.'/offline-profile', $payload)->assertUnprocessable();
    $payload['changes']['email']['after'] = 'offline@example.com';
    $otherStudent = Student::factory()->create(['school_id' => School::factory()->create()->id]);
    $this->patchJson("/api/v1/admin/records/students/{$otherStudent->id}/offline-profile", $payload)->assertNotFound();

    $viewer = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $this->school->id]);
    Sanctum::actingAs($viewer, ['*']);
    $this->patchJson($this->path.'/offline-profile', $payload)->assertForbidden();
    $this->assertDatabaseCount('student_profile_sync_receipts', 0);
});
