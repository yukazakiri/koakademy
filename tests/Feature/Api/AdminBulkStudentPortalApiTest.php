<?php

declare(strict_types=1);

use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\BulkStudentPortalProvisioner;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    $this->school = School::factory()->create(['is_active' => true]);
    $this->registrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->school->id,
    ]);
    $this->bulkPortalPath = '/api/v1/admin/students/bulk-action';
});

it('creates student accounts in the selected school once without sending setup messages or exposing credentials', function (): void {
    Mail::fake();
    Notification::fake();

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'student_type' => StudentType::College,
        'email' => 'College.Bulk@example.test',
        'user_id' => null,
    ]);

    $this->actingAs($this->registrar, 'sanctum')
        ->postJson($this->bulkPortalPath, [
            'action' => 'provision_portal',
            'student_ids' => [$student->id, $student->id],
            'email' => 'ignore-override@example.test',
            'send_reset_link' => true,
        ])
        ->assertOk()
        ->assertExactJson([
            'message' => 'Created 1 portal account(s). 0 skipped, 0 failed. No password setup emails were sent.',
            'data' => [
                'action' => 'provision_portal',
                'affected' => 1,
                'skipped' => 0,
                'failed' => 0,
                'results' => [['student_id' => $student->id, 'status' => 'created']],
            ],
        ]);

    $student->refresh();
    $account = User::query()->findOrFail($student->user_id);
    expect($account->email)->toBe('college.bulk@example.test')
        ->and($account->role)->toBe(UserRole::Student)
        ->and((int) $account->record_id)->toBe($student->id)
        ->and($account->school_id)->toBe($this->school->id)
        ->and($account->email_verified_at)->toBeNull();
    $this->assertDatabaseHas('organization_user', [
        'school_id' => $this->school->id,
        'user_id' => $account->id,
        'is_primary' => true,
    ]);

    $this->postJson($this->bulkPortalPath, [
        'action' => 'provision_portal',
        'student_ids' => [$student->id],
    ])->assertOk()->assertJsonPath('data.affected', 0)
        ->assertJsonPath('data.results.0.status', 'already_linked');

    expect($student->fresh()->user_id)->toBe($account->id)
        ->and(User::query()->where('email', $account->email)->count())->toBe(1);
    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
});

it('skips unavailable, invalid, existing-account, and duplicate-record email rows without disclosing account data', function (): void {
    $otherSchool = School::factory()->create(['is_active' => true]);
    $staff = User::factory()->create([
        'school_id' => $otherSchool->id,
        'email' => 'case-sensitive@example.test',
        'role' => UserRole::Admin,
    ]);

    $foreign = Student::factory()->create([
        'school_id' => $otherSchool->id,
        'email' => 'other-school@example.test',
        'user_id' => null,
    ]);
    $archived = Student::factory()->create(['school_id' => $this->school->id, 'user_id' => null]);
    $archived->delete();
    $invalid = Student::factory()->create([
        'school_id' => $this->school->id,
        'email' => 'not-an-email',
        'user_id' => null,
    ]);
    $conflict = Student::factory()->create([
        'school_id' => $this->school->id,
        'email' => 'CASE-SENSITIVE@example.test',
        'user_id' => null,
    ]);
    $duplicate = Student::factory()->create([
        'school_id' => $this->school->id,
        'email' => 'shared@example.test',
        'user_id' => null,
    ]);
    $otherDuplicate = Student::factory()->create([
        'school_id' => $this->school->id,
        'email' => 'SHARED@example.test',
        'user_id' => null,
    ]);
    $missingId = max($foreign->id, $archived->id, $invalid->id, $conflict->id, $duplicate->id, $otherDuplicate->id) + 1000;

    $this->actingAs($this->registrar, 'sanctum')
        ->postJson($this->bulkPortalPath, [
            'action' => 'provision_portal',
            'student_ids' => [$foreign->id, $archived->id, $missingId, $invalid->id, $conflict->id, $duplicate->id, $otherDuplicate->id],
        ])->assertOk()->assertJsonPath('data.affected', 0)
        ->assertJsonPath('data.skipped', 7)
        ->assertJsonPath('data.failed', 0)
        ->assertJsonPath('data.results.0.status', 'unavailable')
        ->assertJsonPath('data.results.1.status', 'unavailable')
        ->assertJsonPath('data.results.2.status', 'unavailable')
        ->assertJsonPath('data.results.3.status', 'invalid_email')
        ->assertJsonPath('data.results.4.status', 'email_conflict')
        ->assertJsonPath('data.results.5.status', 'email_conflict')
        ->assertJsonPath('data.results.6.status', 'email_conflict');

    foreach ([$foreign, $archived, $invalid, $conflict, $duplicate, $otherDuplicate] as $student) {
        $this->assertDatabaseHas('students', ['id' => $student->id, 'user_id' => null]);
    }
    expect($staff->fresh()->role)->toBe(UserRole::Admin)
        ->and(User::withTrashed()->where('email', 'shared@example.test')->exists())->toBeFalse();
});

it('rejects non-registrar roles and selections above the synchronous batch cap', function (): void {
    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
    ]);

    $this->actingAs($studentUser, 'sanctum')
        ->postJson($this->bulkPortalPath, ['action' => 'provision_portal', 'student_ids' => [1]])
        ->assertForbidden();

    $this->actingAs($this->registrar, 'sanctum')
        ->postJson($this->bulkPortalPath, [
            'action' => 'provision_portal',
            'student_ids' => range(1, BulkStudentPortalProvisioner::MAX_STUDENTS + 1),
        ])->assertUnprocessable()->assertJsonValidationErrors('student_ids');
});
