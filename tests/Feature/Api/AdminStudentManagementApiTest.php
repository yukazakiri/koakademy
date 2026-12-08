<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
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
});

it('forbids non-admin accounts from managing students', function (): void {
    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
    ]);

    $this->actingAs($studentUser, 'sanctum')
        ->getJson('/api/v1/admin/students/options')
        ->assertForbidden();

    $this->actingAs($studentUser, 'sanctum')
        ->postJson('/api/v1/admin/students', [
            'first_name' => 'Test',
            'last_name' => 'Student',
        ])
        ->assertForbidden();
});

it('returns student form options and creates a new student with auto ID', function (): void {
    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/students/options')
        ->assertSuccessful()
        ->assertJsonStructure([
            'data' => ['suggested_student_id', 'courses', 'statuses', 'student_types', 'hold_offices'],
        ]);

    $created = $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/students', [
            'first_name' => 'Maria',
            'last_name' => 'Clara',
            'email' => 'maria.clara@school.edu',
            'course_id' => $this->course->id,
            'academic_year' => 2,
            'status' => StudentStatus::Enrolled->value,
        ]);

    $created->assertCreated()
        ->assertJsonPath('data.full_name', 'Clara, Maria');

    $student = Student::query()->find((int) $created->json('data.id'));
    expect($student)->not->toBeNull()
        ->and($student->student_id)->not->toBeEmpty()
        ->and((int) $student->course_id)->toBe($this->course->id);
});

it('manages clearance, status, portal account, archive, restore, and bulk actions', function (): void {
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'academic_year' => 1,
        'status' => StudentStatus::Enrolled->value,
        'email' => 'juan.delacruz@school.edu',
        'user_id' => null,
    ]);

    // Toggle clearance off then on
    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/students/{$student->id}/clearance", [
            'is_cleared' => false,
            'remarks' => 'Pending registrar form',
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.is_cleared', false);

    // Filter not_cleared finds this student
    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/students?clearance=not_cleared')
        ->assertSuccessful()
        ->assertJsonPath('data.0.id', (string) $student->id);

    // Update status
    $this->actingAs($this->admin, 'sanctum')
        ->patchJson("/api/v1/admin/students/{$student->id}/status", [
            'status' => StudentStatus::OnLeave->value,
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.status_key', StudentStatus::OnLeave->value);

    // Provision portal account
    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/students/{$student->id}/portal-account")
        ->assertCreated()
        ->assertJsonPath('data.created', true);

    expect($student->fresh()->user_id)->not->toBeNull();

    // Bulk promote & clear
    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/students/bulk-action', [
            'student_ids' => [$student->id],
            'action' => 'promote',
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.affected', 1);

    expect((int) $student->fresh()->academic_year)->toBe(2);

    // Archive and restore
    $this->actingAs($this->admin, 'sanctum')
        ->deleteJson("/api/v1/admin/students/{$student->id}")
        ->assertSuccessful();

    expect($student->fresh()->trashed())->toBeTrue();

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/students?archived=only')
        ->assertSuccessful()
        ->assertJsonPath('data.0.is_archived', true);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/students/{$student->id}/restore")
        ->assertSuccessful();

    expect($student->fresh()->trashed())->toBeFalse();
});
