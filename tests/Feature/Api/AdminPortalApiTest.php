<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\PendingEnrollment;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentClearance;
use App\Models\StudentHold;
use App\Models\User;
use Modules\Announcement\Models\Announcement;

beforeEach(function (): void {
    $this->school = School::factory()->create();
    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);
});

it('forbids non-admin users from accessing admin portal endpoints', function (): void {
    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
    ]);

    $this->actingAs($studentUser, 'sanctum')
        ->getJson('/api/v1/admin/portal')
        ->assertForbidden();

    $this->actingAs($studentUser, 'sanctum')
        ->postJson('/api/v1/admin/broadcasts', [
            'title' => 'Unauthorized',
            'message' => 'Should fail',
        ])
        ->assertForbidden();
});

it('decides pending enrollment, clearance, and hold approvals', function (): void {
    $student = Student::factory()->create([
        'student_id' => 2026001,
        'email' => 'ada@school.edu',
        'school_id' => $this->school->id,
    ]);

    $pending = PendingEnrollment::query()->create([
        'data' => ['first_name' => 'Ada', 'last_name' => 'Santos', 'email' => 'ada@school.edu'],
        'status' => 'pending',
    ]);

    $clearance = StudentClearance::query()->create([
        'student_id' => $student->id,
        'academic_year' => '2026-2027',
        'semester' => 1,
        'is_cleared' => false,
    ]);

    $hold = StudentHold::query()->create([
        'school_id' => $this->school->id,
        'student_id' => $student->id,
        'office' => 'accounting',
        'hold_type' => 'financial',
        'severity' => StudentHold::SeverityBlocking,
        'title' => 'Unpaid balance',
        'reason' => 'Balance due',
        'status' => StudentHold::StatusActive,
        'placed_by' => $this->admin->id,
        'placed_at' => now(),
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/approvals/ENR-{$pending->id}/decide", [
            'decision' => 'approved',
            'note' => 'Verified on mobile',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');

    expect($pending->fresh()->status)->toBe('approved')
        ->and($pending->fresh()->approved_by)->toBe($this->admin->id);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/approvals/CLR-{$clearance->id}/decide", [
            'decision' => 'approved',
            'note' => 'Cleared',
        ])
        ->assertOk();

    expect($clearance->fresh()->is_cleared)->toBeTrue();

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/approvals/HOLD-{$hold->id}/decide", [
            'decision' => 'approved',
            'note' => 'Settled at cashier',
        ])
        ->assertOk();

    expect($hold->fresh()->status)->toBe(StudentHold::StatusReleased);
});

it('publishes a campus broadcast as an announcement and surfaces it in portal snapshot', function (): void {
    $response = $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/broadcasts', [
            'title' => 'Classes suspended due to typhoon',
            'message' => 'All afternoon classes are suspended.',
            'audience' => 'Students Only',
            'urgent' => true,
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.title', 'Classes suspended due to typhoon')
        ->assertJsonPath('data.urgent', true);

    expect(Announcement::query()->where('title', 'Classes suspended due to typhoon')->exists())->toBeTrue();

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/portal')
        ->assertOk()
        ->assertJsonPath('data.broadcasts.0.title', 'Classes suspended due to typhoon');
});

it('searches users, verifies email, and sends password reset link', function (): void {
    $target = User::factory()->unverified()->create([
        'name' => 'Zelda Quintero',
        'email' => 'zelda.quintero@school.edu',
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/users?q=zelda')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.email', 'zelda.quintero@school.edu')
        ->assertJsonPath('data.0.email_verified', false);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/users/{$target->id}/verify-email")
        ->assertOk()
        ->assertJsonPath('data.email_verified', true);

    expect($target->fresh()->hasVerifiedEmail())->toBeTrue();

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/users/{$target->id}/send-password-reset")
        ->assertOk()
        ->assertJsonPath('data.email', 'zelda.quintero@school.edu');
});

it('verifies a student at the gate by student_id alone and flags active blocking holds', function (): void {
    $student = Student::factory()->create([
        'student_id' => 2026042,
        'email' => 'gate.student@school.edu',
        'status' => 'enrolled',
        'school_id' => $this->school->id,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/students/verify', [
            'student_id' => '2026042',
        ])
        ->assertOk()
        ->assertJsonPath('data.exists', true)
        ->assertJsonPath('data.status', 'enrolled');

    StudentHold::query()->create([
        'school_id' => $this->school->id,
        'student_id' => $student->id,
        'office' => 'accounting',
        'hold_type' => 'financial',
        'severity' => StudentHold::SeverityBlocking,
        'title' => 'Tuition Hold',
        'reason' => 'Pending balance',
        'status' => StudentHold::StatusActive,
        'placed_by' => $this->admin->id,
        'placed_at' => now(),
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/students/verify', [
            'student_id' => '2026042',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'hold');
});

it('retries failed jobs cleanly', function (): void {
    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/jobs/retry-failed')
        ->assertOk()
        ->assertJsonPath('data.failed_jobs', 0);
});
