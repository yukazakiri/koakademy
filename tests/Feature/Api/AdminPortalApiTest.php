<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Classes;
use App\Models\Event;
use App\Models\GeneralSetting;
use App\Models\HelpTicket;
use App\Models\PendingEnrollment;
use App\Models\Room;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentClearance;
use App\Models\StudentHold;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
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

it('returns role-scoped desk, finance summary, rooms, upcoming events, and term context', function (): void {
    GeneralSetting::query()->create([
        'site_name' => 'KoAkademy Test',
        'semester' => 1,
        'online_enrollment_enabled' => true,
        'school_portal_maintenance' => false,
    ]);

    $room = Room::query()->create([
        'name' => 'Lab 301',
        'building' => 'Science Wing',
        'type' => 'Computer Lab',
        'capacity' => 40,
        'is_active' => true,
        'school_id' => $this->school->id,
    ]);

    Event::query()->create([
        'title' => 'Foundation Day Assembly',
        'category' => 'Campus',
        'location' => 'Main Auditorium',
        'start_datetime' => now()->addDays(2),
        'end_datetime' => now()->addDays(2)->addHours(2),
        'max_attendees' => 300,
        'status' => 'published',
        'created_by' => $this->admin->id,
    ]);

    $registrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->school->id,
    ]);

    $this->actingAs($registrar, 'sanctum')
        ->getJson('/api/v1/admin/portal')
        ->assertOk()
        ->assertJsonPath('data.desk.key', 'registrar')
        ->assertJsonPath('data.term_context.semester', 1)
        ->assertJsonPath('data.rooms.0.name', 'Lab 301')
        ->assertJsonPath('data.upcoming_events.0.title', 'Foundation Day Assembly');

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/rooms/{$room->id}/toggle-active")
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    expect($room->fresh()->is_active)->toBeFalse();

    $this->actingAs($this->admin, 'sanctum')
        ->patchJson('/api/v1/admin/term', ['semester' => 2])
        ->assertOk()
        ->assertJsonPath('data.semester', 2)
        ->assertJsonPath('data.semester_label', '2nd Semester');

    $this->actingAs($this->admin, 'sanctum')
        ->patchJson('/api/v1/admin/feature-toggles', [
            'key' => 'school_portal_maintenance',
            'enabled' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.enabled', true);
});

it('searches student dossiers, places holds, searches classes, and persists field incident reports', function (): void {
    $student = Student::factory()->create([
        'student_id' => 2026099,
        'first_name' => 'Kira',
        'last_name' => 'Mendoza',
        'email' => 'kira.mendoza@school.edu',
        'school_id' => $this->school->id,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/students/{$student->id}/holds", [
            'office' => 'accounting',
            'title' => 'Unsettled lab fee',
            'reason' => 'Pending payment at cashier',
            'severity' => 'blocking',
        ])
        ->assertCreated()
        ->assertJsonPath('data.title', 'Unsettled lab fee');

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/students?q=kira')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.active_holds_count', 1)
        ->assertJsonPath('data.0.active_holds.0.title', 'Unsettled lab fee');

    Classes::query()->create([
        'subject_code' => 'CS301',
        'section' => 'BSCS-3A',
        'school_year' => '2026-2027',
        'semester' => 1,
        'maximum_slots' => 45,
        'school_id' => $this->school->id,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/classes?q=CS301')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.subject_code', 'CS301')
        ->assertJsonPath('data.0.section', 'BSCS-3A');

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/incidents', [
            'location' => 'Science Wing 302',
            'notes' => 'Projector bulb burned out before 10 AM lecture.',
            'category' => 'Facility',
        ])
        ->assertCreated()
        ->assertJsonPath('data.location', 'Science Wing 302');

    expect(HelpTicket::query()->where('type', 'campus_incident')->where('subject', '[Facility] Science Wing 302')->exists())->toBeTrue();
});

it('allows admin login with email MFA auto-dispatch and supports AI assistant and grade release publishing', function (): void {
    Notification::fake();

    $mfaAdmin = User::factory()->create([
        'email' => 'dean.mfa@school.edu',
        'password' => 'SecretPass123!',
        'role' => UserRole::Dean,
        'school_id' => $this->school->id,
        'has_email_authentication' => true,
    ]);

    $loginResponse = $this->postJson('/api/v1/auth/login', [
        'email' => 'dean.mfa@school.edu',
        'password' => 'SecretPass123!',
        'device_name' => 'KoAkademy Android',
    ]);

    $loginResponse->assertStatus(202)
        ->assertJsonPath('data.methods', ['email'])
        ->assertJsonPath('data.email_code_sent', true);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/ai/ask', [
            'prompt' => 'Give me a campus briefing on tuition and enrollments',
        ])
        ->assertOk()
        ->assertJsonStructure(['data' => ['answer', 'metrics', 'suggestions']]);

    $cls = Classes::query()->create([
        'subject_code' => 'CS401',
        'section' => 'BSCS-4A',
        'school_year' => '2026-2027',
        'semester' => 1,
        'maximum_slots' => 40,
        'school_id' => $this->school->id,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/grade-releases')
        ->assertOk()
        ->assertJsonPath('data.0.subject_code', 'CS401');

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/grade-releases/{$cls->id}/publish")
        ->assertOk()
        ->assertJsonPath('data.is_published', true);
});
