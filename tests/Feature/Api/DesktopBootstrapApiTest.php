<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;

beforeEach(function (): void {
    $this->schoolA = School::factory()->create([
        'name' => 'School of Arts and Sciences',
        'code' => 'SAS',
        'is_active' => true,
    ]);
    $this->schoolB = School::factory()->create([
        'name' => 'College of Engineering',
        'code' => 'COE',
        'is_active' => true,
    ]);

    GeneralSetting::query()->create([
        'site_name' => 'KoAkademy',
        'semester' => 1,
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-31',
    ]);

    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->schoolA->id,
    ]);
    $this->admin->addToOrganization($this->schoolA, ['is_primary' => true, 'role' => 'admin']);

    $this->superAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $this->schoolA->id,
    ]);
});

it('requires authentication for desktop bootstrap and context endpoints', function (): void {
    $this->getJson('/api/v1/desktop/bootstrap')->assertUnauthorized();
    $this->getJson('/api/v1/admin/organizations')->assertUnauthorized();
    $this->putJson('/api/v1/admin/context', ['semester' => 2])->assertUnauthorized();
});

it('forbids non-admin users from desktop bootstrap and context endpoints', function (): void {
    $student = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->schoolA->id,
    ]);
    $student->addToOrganization($this->schoolA, ['is_primary' => true, 'role' => 'student']);

    $this->actingAs($student, 'sanctum')
        ->getJson('/api/v1/desktop/bootstrap')
        ->assertForbidden();

    $this->actingAs($student, 'sanctum')
        ->getJson('/api/v1/admin/organizations')
        ->assertForbidden();

    $this->actingAs($student, 'sanctum')
        ->putJson('/api/v1/admin/context', ['semester' => 2])
        ->assertForbidden();
});

it('returns a complete desktop bootstrap payload for administrative users', function (): void {
    $response = $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/desktop/bootstrap');

    $response->assertSuccessful()
        ->assertJsonStructure([
            'data' => [
                'user' => ['id', 'name', 'email', 'role', 'role_label', 'can_access_all_organizations', 'permissions'],
                'branding' => ['app_name', 'app_short_name', 'organization_name', 'theme_color', 'currency', 'version', 'environment'],
                'context' => [
                    'current_school_id',
                    'current_school',
                    'accessible_schools',
                    'semester',
                    'semester_label',
                    'school_year_start',
                    'school_year_string',
                    'institution_semester',
                    'institution_school_year_start',
                    'is_historical_term',
                    'available_semesters',
                    'available_school_years',
                ],
                'desks',
                'default_desk_id',
                'modules' => ['library', 'inventory', 'cashier', 'announcements', 'medical_records', 'notification_center', 'enterprise_reporting', 'ai_assistant'],
                'sidebar_counts' => ['students', 'enrollments', 'faculties', 'users', 'classes', 'rooms', 'departments', 'unread_notifications'],
                'server_time',
            ],
        ])
        ->assertJsonPath('data.user.id', $this->admin->id)
        ->assertJsonPath('data.context.current_school_id', $this->schoolA->id)
        ->assertJsonPath('data.context.semester', 1)
        ->assertJsonPath('data.context.is_historical_term', false);
});

it('lists accessible organizations and enforces tenant access on context updates', function (): void {
    $this->actingAs($this->superAdmin, 'sanctum')
        ->getJson('/api/v1/admin/organizations')
        ->assertSuccessful()
        ->assertJsonPath('data.can_access_all_organizations', true)
        ->assertJsonCount(2, 'data.organizations');

    // School-scoped registrar cannot switch into a school they do not belong to
    $registrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->schoolA->id,
    ]);
    $registrar->addToOrganization($this->schoolA, ['is_primary' => true, 'role' => 'registrar']);

    $this->actingAs($registrar, 'sanctum')
        ->putJson('/api/v1/admin/context', [
            'school_id' => $this->schoolB->id,
        ])
        ->assertForbidden();

    // Super admin can switch schools via X-KoAkademy-School header or context payload
    $this->actingAs($this->superAdmin, 'sanctum')
        ->putJson('/api/v1/admin/context', [
            'school_id' => $this->schoolB->id,
            'semester' => 2,
            'school_year_start' => 2024,
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.context.current_school_id', $this->schoolB->id)
        ->assertJsonPath('data.context.semester', 2)
        ->assertJsonPath('data.context.school_year_start', 2024)
        ->assertJsonPath('data.context.is_historical_term', true);
});

it('validates desktop context update parameters', function (array $payload, string $errorField): void {
    $this->actingAs($this->admin, 'sanctum')
        ->putJson('/api/v1/admin/context', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$errorField]);
})->with([
    'invalid semester' => [['semester' => 3], 'semester'],
    'school year too low' => [['school_year_start' => 1990], 'school_year_start'],
    'nonexistent school' => [['school_id' => 999999], 'school_id'],
]);

it('advertises the documented workflows independently from permission', function (): void {
    $support = User::factory()->create(['role' => UserRole::ITSupport, 'school_id' => $this->schoolA->id]);
    $support->addToOrganization($this->schoolA, ['is_primary' => true, 'role' => 'it_support']);

    $this->actingAs($support, 'sanctum')
        ->getJson('/api/v1/desktop/bootstrap')
        ->assertOk()
        ->assertJsonPath('data.desktop_capabilities.version', 1)
        ->assertJsonPath('data.context.current_school_id', $this->schoolA->id)
        ->assertJsonFragment(['student_documents.hub' => ['supported' => true, 'permitted' => false]])
        ->assertJsonFragment(['student_documents.review' => ['supported' => true, 'permitted' => false]])
        ->assertJsonFragment(['grades.release' => ['supported' => true, 'permitted' => false]])
        ->assertJsonFragment(['student_operations.batch_import' => ['supported' => true, 'permitted' => false]]);

    $this->getJson('/api/v1/admin/students/documents/hub')->assertForbidden();
    $this->withHeader('X-KoAkademy-School', (string) $this->schoolB->id)
        ->getJson('/api/v1/desktop/bootstrap')
        ->assertForbidden()
        ->assertJsonMissingPath('data.desktop_capabilities');
});

it('reflects read-only token abilities instead of granting write permissions to an admin token', function (): void {
    $token = $this->admin->createToken('Desktop API contract test', [(string) config('api.abilities.read', 'mobile:read')])->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/v1/desktop/bootstrap')
        ->assertOk()
        ->assertJsonFragment(['student_documents.hub' => ['supported' => true, 'permitted' => true]])
        ->assertJsonFragment(['student_documents.review' => ['supported' => true, 'permitted' => false]])
        ->assertJsonFragment(['student_operations.duplicates_scan' => ['supported' => true, 'permitted' => true]])
        ->assertJsonFragment(['student_operations.duplicates_merge' => ['supported' => true, 'permitted' => false]])
        ->assertJsonFragment(['student_operations.permanent_delete' => ['supported' => true, 'permitted' => false]]);

    $this->postJson('/api/v1/admin/students/batch-import/validate', [])->assertForbidden();
});

it('reports feature support if all registered routes exist and refreshes hints on school switch', function (): void {
    $response = $this->actingAs($this->superAdmin, 'sanctum')
        ->putJson('/api/v1/admin/context', ['school_id' => $this->schoolB->id])
        ->assertOk()
        ->assertJsonPath('data.context.current_school_id', $this->schoolB->id)
        ->assertJsonPath('data.desktop_capabilities.version', 1);

    expect($response->json('data.desktop_capabilities.features'))->toEqual(array_fill_keys([
        'student_documents.hub',
        'student_documents.dossier',
        'student_documents.review',
        'grades.release',
        'grades.clearance',
        'student_operations.batch_import',
        'student_operations.bulk_email',
        'student_operations.duplicates_scan',
        'student_operations.duplicates_merge',
        'student_operations.program_shift',
        'student_operations.student_id_changes',
        'student_operations.permanent_delete',
    ], ['supported' => true, 'permitted' => true]));
});
