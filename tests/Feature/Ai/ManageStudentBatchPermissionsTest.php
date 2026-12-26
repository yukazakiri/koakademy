<?php

declare(strict_types=1);

use App\Ai\Tools\ManageStudentTool;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Department;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentConfigurationService;
use App\Services\TenantContext;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Tools\Request as AiRequest;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    config(['activitylog.enabled' => false]);

    $this->school = School::factory()->create();

    GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'KoAkademy Batch Permissions Test School',
    ]);

    $department = Department::factory()->create(['school_id' => $this->school->id]);
    $this->course = Course::factory()->create([
        'department_id' => $department->id,
        'school_id' => $this->school->id,
        'code' => 'BSIT',
    ]);

    app(TenantContext::class)->setCurrentSchool($this->school);

    $studentConfig = app(StudentConfigurationService::class);
    $cfg = $studentConfig->get($this->school->id);
    $cfg['enabled_types'] = ['college', 'shs'];
    $cfg['external_identifier']['enabled'] = true;
    $cfg['external_identifier']['student_types'] = ['shs'];
    $cfg['external_identifier']['use_as_student_id'] = false;
    $studentConfig->update($cfg, $this->school->id);

    foreach (['View:Student', 'Create:Student', 'Update:Student'] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'developer', 'guard_name' => 'web']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->existingStudent = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'student_id' => '2026-0100',
        'lrn' => '123456789012',
        'first_name' => 'Maria',
        'last_name' => 'Santos',
        'email' => 'maria.santos@example.com',
        'academic_year' => 1,
        'status' => 'applicant',
    ]);

    $this->tool = new ManageStudentTool;
});

function configureBatchApprovalMode(bool $autoApprove): void
{
    config(['ai.mcp.allow_non_destructive_auto_approve' => $autoApprove]);
    session(['ai_auto_approve_actions' => $autoApprove]);
}

function makeBatchStaffUser(School $school, array $permissions, UserRole $role = UserRole::Admin): User
{
    $user = User::factory()->create([
        'role' => $role,
        'school_id' => $school->id,
    ]);

    if ($permissions !== []) {
        $user->givePermissionTo($permissions);
    }

    return $user;
}

function newStudentRow(string $email = 'new.student@example.com'): array
{
    return [
        'first_name' => 'Juan',
        'last_name' => 'Dela Cruz',
        'email' => $email,
        'course_code' => 'BSIT',
        'academic_year' => 1,
        'status' => 'applicant',
        'birth_date' => '2005-01-15',
    ];
}

it('allows create-only users to create new students in both explicit and auto-approval paths', function (bool $autoApprove): void {
    $user = makeBatchStaffUser($this->school, ['Create:Student']);
    $this->actingAs($user);
    configureBatchApprovalMode($autoApprove);

    $request = new AiRequest([
        'action' => 'batch_upsert',
        'students' => [newStudentRow()],
    ]);

    $approval = $this->tool->shouldRequestApproval($request);
    if ($autoApprove) {
        expect($approval)->toBeNull();
    } else {
        expect($approval)->toBeInstanceOf(Approval::class);
    }

    $result = json_decode((string) $this->tool->handle($request), true);

    expect($result['success'] ?? false)->toBeTrue()
        ->and($result['error'] ?? false)->toBeFalse()
        ->and($result['created_count'] ?? 0)->toBe(1)
        ->and($result['updated_count'] ?? 0)->toBe(0)
        ->and($result['errors'] ?? [])->toBe([]);

    expect(Student::query()->where('email', 'new.student@example.com')->exists())->toBeTrue();
    expect($this->existingStudent->fresh()->first_name)->toBe('Maria');
})->with([
    'explicit approval' => false,
    'auto-approval' => true,
]);

it('denies create-only users from updating existing students matched by any identifier in both approval paths', function (string $matchType, bool $autoApprove): void {
    $user = makeBatchStaffUser($this->school, ['Create:Student']);
    $this->actingAs($user);
    configureBatchApprovalMode($autoApprove);

    $row = match ($matchType) {
        'database id' => [
            'student_id' => (string) $this->existingStudent->id,
            'first_name' => 'Tampered',
            'last_name' => 'Santos',
            'email' => 'tampered-id@example.com',
            'academic_year' => 4,
        ],
        'student number' => [
            'student_id' => ' 2026-0100 ',
            'first_name' => 'Tampered',
            'last_name' => 'Santos',
            'email' => 'tampered-number@example.com',
            'academic_year' => 4,
        ],
        'email (case-insensitive)' => [
            'first_name' => 'Tampered',
            'last_name' => 'Santos',
            'email' => 'MARIA.SANTOS@EXAMPLE.COM',
            'academic_year' => 4,
        ],
        'lrn' => [
            'lrn' => ' 123456789012 ',
            'first_name' => 'Tampered',
            'last_name' => 'Santos',
            'email' => 'tampered-lrn@example.com',
            'academic_year' => 4,
        ],
    };

    $request = new AiRequest([
        'action' => 'batch_upsert',
        'students' => [$row],
    ]);

    $approval = $this->tool->shouldRequestApproval($request);
    if ($autoApprove) {
        expect($approval)->toBeNull();
    } else {
        expect($approval)->toBeInstanceOf(Approval::class);
    }

    $result = json_decode((string) $this->tool->handle($request), true);

    expect($result['error'] ?? false)->toBeTrue()
        ->and($result['success'] ?? false)->toBeFalse()
        ->and($result['message'] ?? '')->toContain('not permitted to update')
        ->and($result['message'] ?? '')->not->toContain('Maria')
        ->and($result['message'] ?? '')->not->toContain('2026-0100');

    $fresh = $this->existingStudent->fresh();
    expect($fresh->first_name)->toBe('Maria')
        ->and($fresh->email)->toBe('maria.santos@example.com')
        ->and($fresh->academic_year)->toBe(1)
        ->and(Student::query()->count())->toBe(1);
})->with([
    'database id',
    'student number',
    'email (case-insensitive)',
    'lrn',
])->with([
    'explicit approval' => false,
    'auto-approval' => true,
]);

it('denies create-only users on mixed batches without mutating either row', function (bool $autoApprove): void {
    $user = makeBatchStaffUser($this->school, ['Create:Student']);
    $this->actingAs($user);
    configureBatchApprovalMode($autoApprove);

    $request = new AiRequest([
        'action' => 'batch_upsert',
        'students' => [
            newStudentRow('mixed.new@example.com'),
            [
                'student_id' => '2026-0100',
                'first_name' => 'Tampered',
                'last_name' => 'Santos',
                'email' => 'maria.santos@example.com',
                'academic_year' => 3,
            ],
        ],
    ]);

    $approval = $this->tool->shouldRequestApproval($request);
    if ($autoApprove) {
        expect($approval)->toBeNull();
    } else {
        expect($approval)->toBeInstanceOf(Approval::class);
    }

    $result = json_decode((string) $this->tool->handle($request), true);

    expect($result['error'] ?? false)->toBeTrue()
        ->and($result['success'] ?? false)->toBeFalse()
        ->and($result['message'] ?? '')->toContain('not permitted to update');

    expect(Student::query()->where('email', 'mixed.new@example.com')->exists())->toBeFalse()
        ->and($this->existingStudent->fresh()->first_name)->toBe('Maria')
        ->and($this->existingStudent->fresh()->academic_year)->toBe(1);
})->with([
    'explicit approval' => false,
    'auto-approval' => true,
]);

it('rolls back intra-batch duplicate emails for create-only users so no update occurs', function (): void {
    $user = makeBatchStaffUser($this->school, ['Create:Student']);
    $this->actingAs($user);
    configureBatchApprovalMode(true);

    $result = json_decode((string) $this->tool->handle(new AiRequest([
        'action' => 'batch_upsert',
        'students' => [
            newStudentRow('duplicate.row@example.com'),
            [
                'first_name' => 'Updated',
                'last_name' => 'Duplicate',
                'email' => 'DUPLICATE.ROW@example.com',
                'course_code' => 'BSIT',
                'academic_year' => 2,
            ],
        ],
    ])), true);

    expect($result['error'] ?? false)->toBeTrue()
        ->and($result['success'] ?? false)->toBeFalse()
        ->and($result['message'] ?? '')->toContain('not permitted to update')
        ->and(Student::query()->where('email', 'duplicate.row@example.com')->exists())->toBeFalse()
        ->and(Student::query()->count())->toBe(1);
});

it('allows update-only users to update existing students in both explicit and auto-approval paths', function (bool $autoApprove): void {
    $user = makeBatchStaffUser($this->school, ['Update:Student']);
    $this->actingAs($user);
    configureBatchApprovalMode($autoApprove);

    $request = new AiRequest([
        'action' => 'batch_upsert',
        'students' => [
            [
                'student_id' => '2026-0100',
                'first_name' => 'Maria Clara',
                'last_name' => 'Santos',
                'email' => 'maria.santos@example.com',
                'academic_year' => 2,
                'status' => 'enrolled',
            ],
        ],
    ]);

    $approval = $this->tool->shouldRequestApproval($request);
    if ($autoApprove) {
        expect($approval)->toBeNull();
    } else {
        expect($approval)->toBeInstanceOf(Approval::class);
    }

    $result = json_decode((string) $this->tool->handle($request), true);

    expect($result['success'] ?? false)->toBeTrue()
        ->and($result['created_count'] ?? 0)->toBe(0)
        ->and($result['updated_count'] ?? 0)->toBe(1)
        ->and($result['errors'] ?? [])->toBe([]);

    $fresh = $this->existingStudent->fresh();
    expect($fresh->first_name)->toBe('Maria Clara')
        ->and($fresh->academic_year)->toBe(2)
        ->and(Student::query()->count())->toBe(1);
})->with([
    'explicit approval' => false,
    'auto-approval' => true,
]);

it('denies update-only users on new-only and mixed batches without mutating data', function (string $batchType, bool $autoApprove): void {
    $user = makeBatchStaffUser($this->school, ['Update:Student']);
    $this->actingAs($user);
    configureBatchApprovalMode($autoApprove);

    $students = $batchType === 'new-only'
        ? [newStudentRow('blocked.create@example.com')]
        : [
            [
                'student_id' => '2026-0100',
                'first_name' => 'Tampered',
                'last_name' => 'Santos',
                'email' => 'maria.santos@example.com',
                'academic_year' => 3,
            ],
            newStudentRow('blocked.mixed@example.com'),
        ];

    $request = new AiRequest([
        'action' => 'batch_upsert',
        'students' => $students,
    ]);

    $approval = $this->tool->shouldRequestApproval($request);
    if ($autoApprove) {
        expect($approval)->toBeNull();
    } else {
        expect($approval)->toBeInstanceOf(Approval::class);
    }

    $result = json_decode((string) $this->tool->handle($request), true);

    expect($result['error'] ?? false)->toBeTrue()
        ->and($result['success'] ?? false)->toBeFalse()
        ->and($result['message'] ?? '')->toContain('not permitted to create');

    expect(Student::query()->count())->toBe(1)
        ->and($this->existingStudent->fresh()->first_name)->toBe('Maria')
        ->and($this->existingStudent->fresh()->academic_year)->toBe(1);
})->with([
    'new-only',
    'mixed',
])->with([
    'explicit approval' => false,
    'auto-approval' => true,
]);

it('allows both-permission users to execute new, existing, and mixed batches in both approval paths', function (string $batchType, bool $autoApprove): void {
    $user = makeBatchStaffUser($this->school, ['Create:Student', 'Update:Student']);
    $this->actingAs($user);
    configureBatchApprovalMode($autoApprove);

    $students = match ($batchType) {
        'new-only' => [newStudentRow('both.new@example.com')],
        'existing-only' => [[
            'student_id' => '2026-0100',
            'first_name' => 'Maria Updated',
            'last_name' => 'Santos',
            'email' => 'maria.santos@example.com',
            'academic_year' => 2,
        ]],
        'mixed' => [
            [
                'student_id' => '2026-0100',
                'first_name' => 'Maria Mixed',
                'last_name' => 'Santos',
                'email' => 'maria.santos@example.com',
                'academic_year' => 3,
            ],
            newStudentRow('both.mixed@example.com'),
        ],
    };

    $request = new AiRequest([
        'action' => 'batch_upsert',
        'students' => $students,
    ]);

    $approval = $this->tool->shouldRequestApproval($request);
    if ($autoApprove) {
        expect($approval)->toBeNull();
    } else {
        expect($approval)->toBeInstanceOf(Approval::class);
    }

    $result = json_decode((string) $this->tool->handle($request), true);

    expect($result['success'] ?? false)->toBeTrue()
        ->and($result['errors'] ?? [])->toBe([]);

    if ($batchType === 'new-only') {
        expect($result['created_count'])->toBe(1)->and($result['updated_count'])->toBe(0);
    } elseif ($batchType === 'existing-only') {
        expect($result['created_count'])->toBe(0)->and($result['updated_count'])->toBe(1);
    } else {
        expect($result['created_count'])->toBe(1)->and($result['updated_count'])->toBe(1);
    }
})->with([
    'new-only',
    'existing-only',
    'mixed',
])->with([
    'explicit approval' => false,
    'auto-approval' => true,
]);

it('rejects no-permission admin users upfront without creating an approval or mutating data', function (string $batchType, bool $autoApprove): void {
    $user = makeBatchStaffUser($this->school, []);
    $this->actingAs($user);
    configureBatchApprovalMode($autoApprove);

    $students = match ($batchType) {
        'new-only' => [newStudentRow('none.new@example.com')],
        'existing-only' => [[
            'student_id' => '2026-0100',
            'first_name' => 'Tampered',
            'last_name' => 'Santos',
            'email' => 'maria.santos@example.com',
        ]],
        'mixed' => [
            newStudentRow('none.mixed@example.com'),
            [
                'student_id' => '2026-0100',
                'first_name' => 'Tampered',
                'last_name' => 'Santos',
                'email' => 'maria.santos@example.com',
            ],
        ],
    };

    $request = new AiRequest([
        'action' => 'batch_upsert',
        'students' => $students,
    ]);

    expect($this->tool->shouldRequestApproval($request))->toBeNull();

    $result = json_decode((string) $this->tool->handle($request), true);

    expect($result['error'] ?? false)->toBeTrue()
        ->and($result['success'] ?? false)->toBeFalse()
        ->and($result['message'] ?? '')->toContain('not permitted to insert or update');

    expect(Student::query()->count())->toBe(1)
        ->and($this->existingStudent->fresh()->first_name)->toBe('Maria');
})->with([
    'new-only',
    'existing-only',
    'mixed',
])->with([
    'explicit approval' => false,
    'auto-approval' => true,
]);

it('keeps batch_upsert approval fail-closed and denies execution for non-admin callers', function (): void {
    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
    ]);
    $this->actingAs($studentUser);
    configureBatchApprovalMode(true);

    $request = new AiRequest([
        'action' => 'batch_upsert',
        'students' => [newStudentRow('student.attempt@example.com')],
    ]);

    expect($this->tool->shouldRequestApproval($request))->toBeInstanceOf(Approval::class);

    $result = json_decode((string) $this->tool->handle($request), true);

    expect($result['error'] ?? false)->toBeTrue()
        ->and(Student::query()->count())->toBe(1);
});

it('preserves full mixed batch_upsert access for privileged roles', function (string $roleCase, bool $autoApprove): void {
    $user = match ($roleCase) {
        'spatie super_admin' => tap(
            makeBatchStaffUser($this->school, [], UserRole::Admin),
            fn (User $u) => $u->assignRole('super_admin'),
        ),
        'enum SuperAdmin' => makeBatchStaffUser($this->school, [], UserRole::SuperAdmin),
        'enum Developer' => makeBatchStaffUser($this->school, [], UserRole::Developer),
    };

    $this->actingAs($user);
    configureBatchApprovalMode($autoApprove);

    $request = new AiRequest([
        'action' => 'batch_upsert',
        'students' => [
            [
                'student_id' => '2026-0100',
                'first_name' => 'Maria Privileged',
                'last_name' => 'Santos',
                'email' => 'maria.santos@example.com',
                'academic_year' => 4,
            ],
            newStudentRow('privileged.new@example.com'),
        ],
    ]);

    $approval = $this->tool->shouldRequestApproval($request);
    if ($autoApprove) {
        expect($approval)->toBeNull();
    } else {
        expect($approval)->toBeInstanceOf(Approval::class);
    }

    $result = json_decode((string) $this->tool->handle($request), true);

    expect($result['success'] ?? false)->toBeTrue()
        ->and($result['created_count'] ?? 0)->toBe(1)
        ->and($result['updated_count'] ?? 0)->toBe(1)
        ->and($this->existingStudent->fresh()->first_name)->toBe('Maria Privileged')
        ->and(Student::query()->where('email', 'privileged.new@example.com')->exists())->toBeTrue();
})->with([
    'spatie super_admin',
    'enum SuperAdmin',
    'enum Developer',
])->with([
    'explicit approval' => false,
    'auto-approval' => true,
]);

it('re-checks permissions at execution time if revoked between approval proposal and approval', function (): void {
    $user = makeBatchStaffUser($this->school, ['Create:Student', 'Update:Student']);
    $this->actingAs($user);
    configureBatchApprovalMode(false);

    $request = new AiRequest([
        'action' => 'batch_upsert',
        'students' => [
            newStudentRow('toctou.new@example.com'),
            [
                'student_id' => '2026-0100',
                'first_name' => 'Tampered',
                'last_name' => 'Santos',
                'email' => 'maria.santos@example.com',
                'academic_year' => 4,
            ],
        ],
    ]);

    expect($this->tool->shouldRequestApproval($request))->toBeInstanceOf(Approval::class);

    // Revoke Update:Student after approval prompt was issued, before execution.
    $user->revokePermissionTo('Update:Student');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $user->unsetRelation('permissions');

    $result = json_decode((string) $this->tool->handle($request), true);

    expect($result['error'] ?? false)->toBeTrue()
        ->and($result['success'] ?? false)->toBeFalse()
        ->and($result['message'] ?? '')->toContain('not permitted to update')
        ->and(Student::query()->where('email', 'toctou.new@example.com')->exists())->toBeFalse()
        ->and($this->existingStudent->fresh()->first_name)->toBe('Maria')
        ->and($this->existingStudent->fresh()->academic_year)->toBe(1);
});

it('scopes batch_upsert permission matching strictly to the active school', function (): void {
    $otherSchool = School::factory()->create();
    $otherDept = Department::factory()->create(['school_id' => $otherSchool->id]);
    $otherCourse = Course::factory()->create([
        'department_id' => $otherDept->id,
        'school_id' => $otherSchool->id,
        'code' => 'BSCS',
    ]);
    $otherStudent = Student::factory()->create([
        'school_id' => $otherSchool->id,
        'institution_id' => $otherSchool->id,
        'course_id' => $otherCourse->id,
        'student_id' => '2026-9999',
        'lrn' => '999888777666',
        'first_name' => 'Foreign',
        'last_name' => 'Student',
        'email' => 'foreign@beta.example.com',
        'academic_year' => 1,
    ]);

    $updateOnlyUser = makeBatchStaffUser($this->school, ['Update:Student']);
    $this->actingAs($updateOnlyUser);
    configureBatchApprovalMode(true);

    $updateCrossSchool = json_decode((string) $this->tool->handle(new AiRequest([
        'action' => 'batch_upsert',
        'students' => [
            [
                'student_id' => (string) $otherStudent->id,
                'first_name' => 'Tampered',
                'last_name' => 'Student',
                'email' => 'foreign@beta.example.com',
                'academic_year' => 4,
            ],
        ],
    ])), true);

    expect($updateCrossSchool['error'] ?? false)->toBeTrue()
        ->and($updateCrossSchool['message'] ?? '')->toContain('not permitted to create')
        ->and($otherStudent->fresh()->first_name)->toBe('Foreign')
        ->and(Student::query()->withoutSchoolScope()->count())->toBe(2);

    $createOnlyUser = makeBatchStaffUser($this->school, ['Create:Student']);
    $this->actingAs($createOnlyUser);

    $createSameEmailAsOtherSchool = json_decode((string) $this->tool->handle(new AiRequest([
        'action' => 'batch_upsert',
        'students' => [
            [
                'first_name' => 'Local',
                'last_name' => 'Student',
                'email' => 'foreign@beta.example.com',
                'lrn' => '999888777666',
                'course_code' => 'BSIT',
                'birth_date' => '2005-02-20',
            ],
        ],
    ])), true);

    expect($createSameEmailAsOtherSchool['success'] ?? false)->toBeTrue()
        ->and($createSameEmailAsOtherSchool['created_count'] ?? 0)->toBe(1)
        ->and($createSameEmailAsOtherSchool['updated_count'] ?? 0)->toBe(0)
        ->and($otherStudent->fresh()->first_name)->toBe('Foreign')
        ->and(Student::query()->withoutSchoolScope()->where('school_id', $this->school->id)->where('email', 'foreign@beta.example.com')->exists())->toBeTrue();
});
