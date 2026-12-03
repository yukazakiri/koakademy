<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Department;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('views full student record details and updates core and related student info tables directly', function (): void {
    $school = School::query()->firstOrCreate(
        ['code' => 'MAIN'],
        ['name' => 'KoAkademy Main Campus', 'is_active' => true],
    );

    $admin = User::factory()->create([
        'email' => 'registrar.edit@koakademy.edu',
        'role' => UserRole::Admin,
        'school_id' => $school->id,
    ]);

    $bscs = Course::query()->firstOrCreate(
        ['code' => 'BSCS'],
        ['title' => 'BS Computer Science', 'department' => 'CCS', 'school_id' => $school->id, 'units' => 150, 'year_level' => 4, 'semester' => 1, 'is_active' => true],
    );

    $bsit = Course::query()->firstOrCreate(
        ['code' => 'BSIT'],
        ['title' => 'BS Information Technology', 'department' => 'CCS', 'school_id' => $school->id, 'units' => 148, 'year_level' => 4, 'semester' => 1, 'is_active' => true],
    );

    $linkedUser = User::factory()->create([
        'name' => 'Ada Santos',
        'email' => 'ada.sis@student.koakademy.edu',
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $linkedUser->id,
        'student_id' => '2026-9901',
        'lrn' => '109876543210',
        'student_type' => StudentType::College->value,
        'first_name' => 'Ada',
        'middle_name' => 'L.',
        'last_name' => 'Santos',
        'birth_date' => '2005-04-12',
        'gender' => 'Female',
        'civil_status' => 'Single',
        'nationality' => 'Filipino',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'ada.sis@student.koakademy.edu',
        'phone' => '+63 917 000 1111',
        'course_id' => $bscs->id,
        'academic_year' => 2,
    ]);

    Sanctum::actingAs($admin, ['*']);

    // 1. Fetch detailed student record including identity, personal, and linked user
    $this->getJson("/api/v1/admin/records/students/{$student->id}")
        ->assertOk()
        ->assertJsonPath('data.student_id', '2026-9901')
        ->assertJsonPath('data.lrn', '109876543210')
        ->assertJsonPath('data.first_name', 'Ada')
        ->assertJsonPath('data.last_name', 'Santos')
        ->assertJsonPath('data.status_key', 'enrolled')
        ->assertJsonPath('data.linked_user.email', 'ada.sis@student.koakademy.edu');

    // 2. Directly update core student info + all 4 related tables (personal, contacts, parents, education)
    $update = $this->putJson("/api/v1/admin/records/students/{$student->id}", [
        'first_name' => 'Adaline',
        'middle_name' => 'Lopez',
        'last_name' => 'Santos',
        'suffix' => '',
        'lrn' => '109876543299',
        'course_id' => $bsit->id,
        'academic_year' => 3,
        'status' => StudentStatus::OnLeave->value,
        'phone' => '+63 917 888 2222',
        'gender' => 'Female',
        'civil_status' => 'Single',
        'nationality' => 'Filipino',
        'religion' => 'Catholic',
        'address' => '123 Rizal St, Quezon City',
        'birthplace' => 'Manila',
        'blood_type' => 'O+',
        'permanent_address' => '123 Rizal St, Quezon City',
        'emergency_contact_name' => 'Elena Santos',
        'emergency_contact_phone' => '+63 917 777 3333',
        'emergency_contact_relationship' => 'Mother',
        'father_name' => 'Roberto Santos',
        'father_occupation' => 'Engineer',
        'father_contact' => '+63 917 666 4444',
        'mother_name' => 'Elena Santos',
        'mother_occupation' => 'Teacher',
        'guardian_name' => 'Elena Santos',
        'guardian_relationship' => 'Mother',
        'guardian_contact' => '+63 917 777 3333',
        'family_address' => '123 Rizal St, Quezon City',
        'elementary_school' => 'Manila Central Elementary',
        'elementary_year_graduated' => '2017',
        'junior_high_school' => 'Quezon Science High School',
        'junior_high_year_graduated' => '2021',
        'senior_high_school' => 'Quezon Science SHS',
        'senior_high_year_graduated' => '2023',
        'remarks' => 'Approved medical leave for 1 term',
    ]);

    $update->assertOk()
        ->assertJsonPath('data.first_name', 'Adaline')
        ->assertJsonPath('data.program', 'BSIT')
        ->assertJsonPath('data.academic_year', 3)
        ->assertJsonPath('data.year_level', '3rd Year')
        ->assertJsonPath('data.status_key', 'on_leave')
        ->assertJsonPath('data.status', 'On Leave')
        ->assertJsonPath('data.birthplace', 'Manila')
        ->assertJsonPath('data.blood_type', 'O+')
        ->assertJsonPath('data.emergency_contact_name', 'Elena Santos')
        ->assertJsonPath('data.father_name', 'Roberto Santos')
        ->assertJsonPath('data.mother_name', 'Elena Santos')
        ->assertJsonPath('data.senior_high_school', 'Quezon Science SHS')
        ->assertJsonPath('data.remarks', 'Approved medical leave for 1 term');

    $student->refresh();
    expect($student->student_personal_id)->not->toBeNull()
        ->and($student->student_contact_id)->not->toBeNull()
        ->and($student->student_parent_info)->not->toBeNull()
        ->and($student->student_education_id)->not->toBeNull();
});

it('supports full user management lifecycle with role hierarchy protection', function (): void {
    $school = School::query()->firstOrCreate(
        ['code' => 'MAIN'],
        ['name' => 'KoAkademy Main Campus', 'is_active' => true],
    );

    $dept = Department::query()->firstOrCreate(
        ['code' => 'CCS', 'school_id' => $school->id],
        ['name' => 'College of Computer Studies', 'is_active' => true],
    );

    $admin = User::factory()->create([
        'email' => 'portal.admin@koakademy.edu',
        'role' => UserRole::Admin,
        'school_id' => $school->id,
    ]);

    $superAdmin = User::factory()->create([
        'email' => 'portal.super@koakademy.edu',
        'role' => UserRole::SuperAdmin,
        'school_id' => $school->id,
    ]);

    Sanctum::actingAs($admin, ['*']);

    // 1. Options list manageable roles and active departments
    $this->getJson('/api/v1/admin/users/options')
        ->assertOk()
        ->assertJsonPath('data.can_create', true)
        ->assertJsonStructure(['data' => ['roles', 'departments']]);

    // 2. Privilege escalation rejected (Admin cannot create SuperAdmin/Developer)
    $this->postJson('/api/v1/admin/users', [
        'name' => 'Escalated User',
        'email' => 'escalated@koakademy.edu',
        'password' => 'StrongPass123!',
        'role' => UserRole::Developer->value,
    ])->assertStatus(422);

    // 3. Create new faculty user
    $created = $this->postJson('/api/v1/admin/users', [
        'name' => 'Prof. Elena Cruz',
        'email' => 'elena.cruz@koakademy.edu',
        'password' => 'CampusPass123!',
        'role' => UserRole::Instructor->value,
        'department_id' => $dept->id,
        'position' => 'Instructor I',
        'phone' => '+63 917 222 3333',
        'email_verified' => true,
    ]);

    $created->assertCreated()
        ->assertJsonPath('data.name', 'Prof. Elena Cruz')
        ->assertJsonPath('data.role', UserRole::Instructor->value)
        ->assertJsonPath('data.department', 'College of Computer Studies')
        ->assertJsonPath('data.email_verified', true);

    $userId = (int) $created->json('data.id');

    // 4. Show user detail
    $this->getJson("/api/v1/admin/users/{$userId}")
        ->assertOk()
        ->assertJsonPath('data.email', 'elena.cruz@koakademy.edu')
        ->assertJsonPath('data.can_edit', true)
        ->assertJsonPath('data.can_delete', true);

    // 5. Update user details, role, and password
    $this->putJson("/api/v1/admin/users/{$userId}", [
        'name' => 'Dr. Elena Cruz',
        'role' => UserRole::Professor->value,
        'position' => 'Associate Professor',
        'phone' => '+63 917 444 5555',
        'password' => 'UpdatedPass456!',
    ])->assertOk()
        ->assertJsonPath('data.name', 'Dr. Elena Cruz')
        ->assertJsonPath('data.role', UserRole::Professor->value)
        ->assertJsonPath('data.position', 'Associate Professor');

    // 6. Reset 2FA for managed user
    User::query()->whereKey($userId)->update(['security_two_factor_enabled' => true]);
    $this->postJson("/api/v1/admin/users/{$userId}/reset-2fa")
        ->assertOk()
        ->assertJsonPath('data.two_factor_enabled', false);

    // 7. Cannot edit or archive higher-authority user (SuperAdmin)
    $this->putJson("/api/v1/admin/users/{$superAdmin->id}", ['name' => 'Hijacked'])
        ->assertForbidden();
    $this->deleteJson("/api/v1/admin/users/{$superAdmin->id}")
        ->assertForbidden();

    // 8. Cannot archive self
    $this->deleteJson("/api/v1/admin/users/{$admin->id}")
        ->assertStatus(422);

    // 9. Archive (soft-delete), list in archived filter, and restore
    $this->deleteJson("/api/v1/admin/users/{$userId}")
        ->assertOk()
        ->assertJsonPath('data.is_deleted', true);

    $this->getJson('/api/v1/admin/users?filter=archived')
        ->assertOk()
        ->assertJsonPath('data.0.email', 'elena.cruz@koakademy.edu')
        ->assertJsonPath('data.0.is_deleted', true);

    $this->postJson("/api/v1/admin/users/{$userId}/restore")
        ->assertOk()
        ->assertJsonPath('data.is_deleted', false);
});
