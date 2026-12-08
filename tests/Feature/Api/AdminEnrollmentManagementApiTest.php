<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;

beforeEach(function (): void {
    $this->school = School::factory()->create(['is_active' => true]);
    $this->course = Course::factory()->create(['code' => 'BSCS', 'title' => 'BS Computer Science']);

    GeneralSetting::query()->create([
        'site_name' => 'KoAkademy',
        'semester' => 1,
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-31',
    ]);

    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'academic_year' => 2,
        'status' => StudentStatus::Applicant->value,
        'email' => 'alicia.mercado@school.edu',
    ]);
});

it('forbids non-admin accounts from accessing enrollment management endpoints', function (): void {
    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
    ]);

    $this->actingAs($studentUser, 'sanctum')
        ->getJson('/api/v1/admin/enrollments')
        ->assertForbidden();

    $this->actingAs($studentUser, 'sanctum')
        ->postJson('/api/v1/admin/enrollments', [
            'student_id' => $this->student->id,
        ])
        ->assertForbidden();
});

it('creates, lists, inspects, advances, verifies payment, cancels, reopens, archives, restores, and bulk-updates enrollments', function (): void {
    // 1. Options endpoint
    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/enrollments/options')
        ->assertSuccessful()
        ->assertJsonStructure([
            'data' => ['school_year', 'semester', 'courses', 'students', 'pipeline_steps', 'payment_methods'],
        ]);

    // 2. Create enrollment with initial tuition assessment
    $createRes = $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments', [
            'student_id' => $this->student->id,
            'course_id' => $this->course->id,
            'academic_year' => 2,
            'overall_tuition' => 25000,
            'downpayment' => 5000,
            'remarks' => 'Walk-in desktop enrollment',
        ]);

    $createRes->assertCreated()
        ->assertJsonPath('data.overall_tuition', 25000)
        ->assertJsonPath('data.balance', 25000);

    $enrollmentId = (int) $createRes->json('data.id');

    // Duplicate enrollment for same term is prevented
    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments', [
            'student_id' => $this->student->id,
            'course_id' => $this->course->id,
        ])
        ->assertStatus(422);

    // 3. List with pipeline analytics and unpaid filter
    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/enrollments?payment=unpaid')
        ->assertSuccessful()
        ->assertJsonPath('analytics.active_count', 1)
        ->assertJsonPath('analytics.unpaid_count', 1)
        ->assertJsonPath('data.0.id', (string) $enrollmentId);

    // 4. Inspect dossier
    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/v1/admin/enrollments/{$enrollmentId}")
        ->assertSuccessful()
        ->assertJsonPath('data.student_record_id', (string) $this->student->id)
        ->assertJsonPath('data.remarks', 'Walk-in desktop enrollment');

    // 5. Advance pipeline stage
    $advanceRes = $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/advance", [
            'remarks' => 'Documents checked by registrar',
        ]);
    $advanceRes->assertSuccessful();
    $advancedStatus = $advanceRes->json('data.status');
    expect($advancedStatus)->not->toBeEmpty();

    // 6. Verify cashier payment (records payment & marks enrolled)
    $payRes = $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/verify-payment", [
            'amount' => 5000,
            'payment_method' => 'cash',
            'invoice_number' => 'OR-2026-0001',
            'mark_enrolled' => true,
        ]);

    $payRes->assertSuccessful()
        ->assertJsonPath('data.is_completed', true)
        ->assertJsonPath('data.total_paid', 5000)
        ->assertJsonPath('data.balance', 20000);

    expect($this->student->fresh()->status)->toBe(StudentStatus::Enrolled);

    // 7. Cancel & Reopen
    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/cancel", [
            'reason' => 'Student deferred to next term',
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.is_cancelled', true);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/enrollments?status=cancelled')
        ->assertSuccessful()
        ->assertJsonPath('data.0.id', (string) $enrollmentId);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/reopen", [
            'reason' => 'Student returned',
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.is_cancelled', false);

    // 8. Soft-delete (archive) & Restore
    $this->actingAs($this->admin, 'sanctum')
        ->deleteJson("/api/v1/admin/enrollments/{$enrollmentId}")
        ->assertSuccessful();

    expect(StudentEnrollment::query()->withTrashed()->find($enrollmentId)?->trashed())->toBeTrue();

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/restore")
        ->assertSuccessful();

    expect(StudentEnrollment::query()->find($enrollmentId))->not->toBeNull();

    // 9. Bulk delete & bulk restore
    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments/bulk-action', [
            'action' => 'delete',
            'enrollment_ids' => [$enrollmentId],
        ])
        ->assertSuccessful()
        ->assertJsonPath('affected', 1);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments/bulk-action', [
            'action' => 'restore',
            'enrollment_ids' => [$enrollmentId],
        ])
        ->assertSuccessful()
        ->assertJsonPath('affected', 1);
});
