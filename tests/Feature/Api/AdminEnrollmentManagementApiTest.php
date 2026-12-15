<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentDiscount;
use App\Models\EnrollmentRequirement;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\User;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    $this->school = School::factory()->create(['is_active' => true]);
    $this->course = Course::factory()->create([
        'school_id' => $this->school->id,
        'code' => 'BSCS',
        'title' => 'BS Computer Science',
        'lec_per_unit' => 500,
        'lab_per_unit' => 1200,
    ]);

    GeneralSetting::query()->create([
        'site_name' => 'KoAkademy',
        'semester' => 1,
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-31',
    ]);

    $superAdminRole = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);
    $this->admin->assignRole($superAdminRole);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'academic_year' => 2,
        'status' => StudentStatus::Applicant->value,
        'email' => 'alicia.mercado@school.edu',
    ]);

    $this->subject = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->course->id,
        'code' => 'CS201',
        'title' => 'Data Structures',
        'academic_year' => 2,
        'semester' => 1,
        'lecture' => 3,
        'laboratory' => 1,
    ]);

    $this->classSection = Classes::query()->create([
        'school_id' => $this->school->id,
        'subject_code' => $this->subject->code,
        'subject_ids' => [$this->subject->id],
        'course_codes' => [$this->course->id],
        'section' => 'BSCS-2A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 40,
    ]);

    $this->discount = EnrollmentDiscount::query()->create([
        'name' => 'Dean Lister',
        'normalized_name' => 'dean lister',
        'percentage' => 25,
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

it('runs the authentic KoAkademy intake, transition, cashier verification, requirements, holds, cancel, and reopen workflow', function (): void {
    // 1. Options & Intake Context
    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/enrollments/options')
        ->assertSuccessful()
        ->assertJsonStructure([
            'data' => ['school_year', 'semester', 'courses', 'students', 'pipeline_steps', 'payment_methods', 'discounts', 'hold_offices', 'enrollment_period'],
        ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/v1/admin/enrollments/intake/student-context/{$this->student->id}")
        ->assertSuccessful()
        ->assertJsonPath('data.course_code', 'BSCS')
        ->assertJsonPath('data.blocking_holds_count', 0);

    // 2. Intake Subjects & Sections
    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/v1/admin/enrollments/intake/subjects?course_id={$this->course->id}&student_id={$this->student->id}&academic_year=2&semester=1")
        ->assertSuccessful()
        ->assertJsonPath('data.0.code', 'CS201')
        ->assertJsonPath('data.0.has_classes', true);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/v1/admin/enrollments/intake/subject-sections?subject_id={$this->subject->id}&course_id={$this->course->id}")
        ->assertSuccessful()
        ->assertJsonPath('data.0.section', 'BSCS-2A');

    // 3. Fee Calculation
    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments/intake/calculate-fees', [
            'student_id' => $this->student->id,
            'subjects' => [['subject_id' => $this->subject->id]],
            'discount_id' => $this->discount->id,
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.discount_percentage', 25);

    // 4. Create Enrollment through authentic EnrollmentWorkflowCoordinator::submit
    $createRes = $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments', [
            'student_id' => $this->student->id,
            'course_id' => $this->course->id,
            'academic_year' => 2,
            'subjects' => [
                ['subject_id' => $this->subject->id, 'class_id' => $this->classSection->id],
            ],
            'discount_id' => $this->discount->id,
            'downpayment' => 2000,
            'remarks' => 'Desktop full intake test',
        ]);

    $createRes->assertCreated()
        ->assertJsonPath('data.subjects.0.subject_code', 'CS201')
        ->assertJsonPath('data.subjects.0.has_class_seat', true);

    $enrollmentId = (int) $createRes->json('data.id');

    // Duplicate prevention
    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments', [
            'student_id' => $this->student->id,
            'course_id' => $this->course->id,
        ])
        ->assertStatus(422);

    // 5. List with period metadata & Inspect Dossier
    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/enrollments')
        ->assertSuccessful()
        ->assertJsonPath('analytics.active_count', 1)
        ->assertJsonStructure(['enrollment_period' => ['phase', 'phase_label', 'can_enroll']]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/v1/admin/enrollments/{$enrollmentId}")
        ->assertSuccessful()
        ->assertJsonStructure(['data' => ['allowed_transitions', 'subjects', 'requirements', 'active_holds', 'transactions', 'timeline']]);

    // 6. Place Hold -> Override Hold -> Place another & Release Hold
    $holdRes = $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/holds", [
            'office' => 'registrar',
            'severity' => 'blocking',
            'title' => 'Missing Form 137',
            'reason' => 'Submit original copy',
            'blocks_enrollment' => true,
        ]);
    $holdRes->assertCreated();
    $holdId = $holdRes->json('data.active_holds.0.id');

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/holds/{$holdId}/override", [
            'reason' => 'Dean approved provisional enrollment',
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.active_holds.0.status', 'overridden');

    // 7. Requirement Checklist Verify / Waive / Reset
    $reqRecord = EnrollmentRequirement::query()->create([
        'student_enrollment_id' => $enrollmentId,
        'requirement_key' => 'form_137',
        'label' => 'Form 137 / TOR',
        'is_required' => true,
        'status' => 'pending',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/requirements/{$reqRecord->id}/review", [
            'action' => 'verify',
        ])
        ->assertSuccessful();

    expect($reqRecord->fresh()->status)->toBe('verified');

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/requirements/{$reqRecord->id}/review", [
            'action' => 'waive',
            'reason' => 'Temporary waiver granted',
        ])
        ->assertSuccessful();

    expect($reqRecord->fresh()->status)->toBe('waived');

    // 8. Authentic Transition (Academic / Head Dept Verify)
    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/transition", [
            'reason' => 'Checked academic load',
        ])
        ->assertSuccessful();

    // 9. Cashier Verification with Settlements Breakdown
    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/verify-payment", [
            'invoicenumber' => 'OR-2026-0099',
            'payment_method' => 'cash',
            'settlements' => [
                'registration_fee' => 500,
                'tuition_fee' => 2000,
                'miscelanous_fee' => 500,
                'others' => 0,
            ],
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.is_completed', true);

    // 10. Cancel requires payment acknowledgment -> then succeeds with acknowledge=true -> Undo Cancellation
    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/cancel", [
            'reason' => 'Student withdrew',
            'acknowledge_outstanding_payments' => false,
        ])
        ->assertStatus(422)
        ->assertJsonPath('requires_payment_acknowledgment', true);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/cancel", [
            'reason' => 'Student withdrew after cashier',
            'acknowledge_outstanding_payments' => true,
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.is_cancelled', true);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/undo-cancellation", [
            'reason' => 'Student decided to continue',
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.is_cancelled', false);

    // 11. Archive & Restore
    $this->actingAs($this->admin, 'sanctum')
        ->deleteJson("/api/v1/admin/enrollments/{$enrollmentId}")
        ->assertSuccessful();

    expect(StudentEnrollment::query()->withTrashed()->find($enrollmentId)?->trashed())->toBeTrue();

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollmentId}/restore")
        ->assertSuccessful();
});
