<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\ManageStudentTool;
use App\Models\Course;
use App\Models\Department;
use App\Models\GeneralSetting;
use App\Models\IdSequence;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\IdentifierGenerator;
use App\Services\StudentConfigurationService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    Config::set('activitylog.enabled', false);
    Config::set('api.mcp.enabled', true);
    Config::set('api.mcp.write_enabled', true);

    GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'KoAkademy Batch Context Test',
    ]);

    $this->schoolOne = School::factory()->create(['name' => 'School One', 'code' => 'ONE']);
    $this->schoolTwo = School::factory()->create(['name' => 'School Two', 'code' => 'TWO']);

    expect($this->schoolTwo->id)->toBeGreaterThan(1)
        ->and($this->schoolTwo->id)->not->toBe($this->schoolOne->id);

    $this->deptOne = Department::factory()->create(['school_id' => $this->schoolOne->id, 'code' => 'D1']);
    $this->courseOne = Course::factory()->create(['school_id' => $this->schoolOne->id, 'department_id' => $this->deptOne->id, 'code' => 'ONE-CS']);

    $this->deptTwo = Department::factory()->create(['school_id' => $this->schoolTwo->id, 'code' => 'D2']);
    $this->courseTwo = Course::factory()->create(['school_id' => $this->schoolTwo->id, 'department_id' => $this->deptTwo->id, 'code' => 'TWO-CS']);

    $configService = app(StudentConfigurationService::class);

    $schoolOneConfig = StudentConfigurationService::defaults();
    $schoolOneConfig['enabled_types'] = ['college', 'shs'];
    $schoolOneConfig['external_identifier'] = [
        ...$schoolOneConfig['external_identifier'],
        'enabled' => false,
        'student_types' => ['shs'],
        'use_as_student_id' => false,
    ];
    $configService->update($schoolOneConfig, $this->schoolOne->id);

    $schoolTwoConfig = StudentConfigurationService::defaults();
    $schoolTwoConfig['enabled_types'] = ['college', 'shs'];
    $schoolTwoConfig['philippine_reporting'] = true;
    $schoolTwoConfig['external_identifier'] = [
        ...$schoolTwoConfig['external_identifier'],
        'enabled' => true,
        'label' => 'LRN',
        'student_types' => ['shs'],
        'format' => 'digits',
        'min_length' => 12,
        'max_length' => 12,
        'required' => false,
        'use_as_student_id' => true,
    ];
    $configService->update($schoolTwoConfig, $this->schoolTwo->id);

    $idGenerator = app(IdentifierGenerator::class);
    $tenantContext = app(TenantContext::class);

    $tenantContext->setCurrentSchool($this->schoolOne);
    $idGenerator->updateConfiguration([
        IdentifierGenerator::Student => [
            'start_number' => 100,
            'next_number' => 100,
            'padding' => 4,
            'prefix_mode' => 'static',
            'prefix_value' => 'S1-',
            'character_set' => 'alphanumeric',
            'legacy_format' => false,
        ],
    ]);

    $tenantContext->setCurrentSchool($this->schoolTwo);
    $idGenerator->updateConfiguration([
        IdentifierGenerator::Student => [
            'start_number' => 500,
            'next_number' => 500,
            'padding' => 4,
            'prefix_mode' => 'static',
            'prefix_value' => 'S2-',
            'character_set' => 'alphanumeric',
            'legacy_format' => false,
        ],
    ]);

    foreach (['View:Student', 'Create:Student', 'Update:Student'] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $this->schoolTwoAdmin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->schoolTwo->id,
    ]);
    $this->schoolTwoAdmin->givePermissionTo(['View:Student', 'Create:Student', 'Update:Student']);
    $token = $this->schoolTwoAdmin->createToken('School Two Registrar', ['mcp:read', 'mcp:write']);
    $this->schoolTwoAdmin->withAccessToken($token->accessToken);
});

it('creates students in a non-default school using that school context, sequence, and external identifier rules even when TenantContext starts cleared', function (): void {
    app(TenantContext::class)->clear();

    $response = KoAkademyServer::actingAs($this->schoolTwoAdmin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'students' => [
            [
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'email' => 'ada@school-two.test',
                'birth_date' => '2005-01-10',
                'student_type' => 'college',
                'course_code' => 'TWO-CS',
                'academic_year' => 1,
                'lrn' => '111222333444',
                'status' => 'enrolled',
            ],
            [
                'first_name' => 'Mae',
                'last_name' => 'Jemison',
                'email' => 'mae@school-two.test',
                'birth_date' => '2008-06-15',
                'student_type' => 'shs',
                'course_id' => $this->courseTwo->id,
                'academic_year' => 11,
                'lrn' => '  987654321012  ',
                'status' => 'enrolled',
            ],
            [
                'first_name' => 'Radia',
                'last_name' => 'Perlman',
                'email' => 'radia@school-two.test',
                'birth_date' => '2004-09-20',
                'student_type' => 'college',
                'course_code' => 'TWO-CS',
                'academic_year' => 2,
                'status' => 'applicant',
            ],
        ],
    ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('status', 'completed')
                ->where('partial', false)
                ->where('action', 'batch_upsert')
                ->where('preview', false)
                ->where('total_requested', 3)
                ->where('created_count', 3)
                ->where('updated_count', 0)
                ->where('error_count', 0)
                ->where('failed_count', 0)
                ->where('total_processed', 3)
                ->where('results.0.row', 1)
                ->where('results.0.status', 'created')
                ->where('results.0.student_number', 'S2-0500')
                ->where('results.1.row', 2)
                ->where('results.1.status', 'created')
                ->where('results.1.student_number', '987654321012')
                ->where('results.2.row', 3)
                ->where('results.2.status', 'created')
                ->where('results.2.student_number', 'S2-0501')
                ->where('errors', [])
                ->etc();
        });

    $ada = Student::query()->withoutSchoolScope()->where('email', 'ada@school-two.test')->firstOrFail();
    $mae = Student::query()->withoutSchoolScope()->where('email', 'mae@school-two.test')->firstOrFail();
    $radia = Student::query()->withoutSchoolScope()->where('email', 'radia@school-two.test')->firstOrFail();

    expect($ada->school_id)->toBe($this->schoolTwo->id)
        ->and($ada->institution_id)->toBe($this->schoolTwo->id)
        ->and($ada->institution_id)->not->toBe(1)
        ->and($ada->student_id)->toBe('S2-0500')
        ->and($ada->lrn)->toBeNull()
        ->and($ada->course_id)->toBe($this->courseTwo->id)
        ->and($mae->school_id)->toBe($this->schoolTwo->id)
        ->and($mae->institution_id)->toBe($this->schoolTwo->id)
        ->and($mae->student_type)->toBe(StudentType::SeniorHighSchool)
        ->and($mae->student_id)->toBe('987654321012')
        ->and($mae->lrn)->toBe('987654321012')
        ->and($radia->school_id)->toBe($this->schoolTwo->id)
        ->and($radia->institution_id)->toBe($this->schoolTwo->id)
        ->and($radia->student_id)->toBe('S2-0501');

    // School One's sequence must remain completely untouched.
    $schoolOneNext = IdSequence::query()
        ->where('scope', StudentConfigurationService::scope($this->schoolOne->id))
        ->where('key', IdentifierGenerator::Student)
        ->value('next_number');
    expect($schoolOneNext)->toBe(100);
});

it('reports accurate counts and per-row outcomes for mixed and partial batches in a non-default school', function (): void {
    app(TenantContext::class)->setCurrentSchool($this->schoolTwo);

    $existing = Student::factory()->create([
        'school_id' => $this->schoolTwo->id,
        'institution_id' => $this->schoolTwo->id,
        'course_id' => $this->courseTwo->id,
        'first_name' => 'Barbara',
        'last_name' => 'Liskov',
        'email' => 'barbara@school-two.test',
        'academic_year' => 1,
        'status' => StudentStatus::Applicant->value,
    ]);

    $response = KoAkademyServer::actingAs($this->schoolTwoAdmin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'students' => [
            [
                'email' => 'barbara@school-two.test',
                'academic_year' => 3,
                'status' => 'enrolled',
            ],
            [
                'first_name' => 'Donald',
                'last_name' => 'Knuth',
                'email' => 'donald@school-two.test',
                'birth_date' => '2005-03-08',
                'course_code' => 'TWO-CS',
                'academic_year' => 1,
                'status' => 'enrolled',
            ],
            [
                'student_id' => '   ',
                'email' => 'incomplete@school-two.test',
                'academic_year' => 2,
            ],
            [
                'first_name' => 'Foreign',
                'last_name' => 'Program',
                'email' => 'foreign-course@school-two.test',
                'birth_date' => '2005-03-09',
                'course_id' => $this->courseOne->id,
            ],
        ],
    ]);

    $response->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('status', 'partial')
                ->where('partial', true)
                ->where('total_requested', 4)
                ->where('created_count', 1)
                ->where('updated_count', 1)
                ->where('error_count', 2)
                ->where('failed_count', 2)
                ->where('total_processed', 2)
                ->where('results.0.row', 1)
                ->where('results.0.status', 'updated')
                ->where('results.1.row', 2)
                ->where('results.1.status', 'created')
                ->where('results.1.student_number', 'S2-0500')
                ->where('results.2.row', 3)
                ->where('results.2.status', 'failed')
                ->where('results.2.identifier', 'incomplete@school-two.test')
                ->where('results.3.row', 4)
                ->where('results.3.status', 'failed')
                ->where('results.3.identifier', 'foreign-course@school-two.test')
                ->has('errors', 2)
                ->etc();
        });

    $existing->refresh();
    $donald = Student::query()->withoutSchoolScope()->where('email', 'donald@school-two.test')->firstOrFail();

    expect($existing->academic_year)->toBe(3)
        ->and($existing->status)->toBe(StudentStatus::Enrolled)
        ->and($donald->school_id)->toBe($this->schoolTwo->id)
        ->and($donald->institution_id)->toBe($this->schoolTwo->id)
        ->and(Student::query()->withoutSchoolScope()->whereIn('email', ['incomplete@school-two.test', 'foreign-course@school-two.test'])->count())->toBe(0);
});

it('returns an explicit MCP error and structured failure payload when zero rows can be processed, without caching the failed idempotency key', function (): void {
    app(TenantContext::class)->setCurrentSchool($this->schoolTwo);

    $failedResponse = KoAkademyServer::actingAs($this->schoolTwoAdmin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'idempotency_key' => 'retry-after-all-fail',
        'students' => [
            ['student_id' => 'MISSING-1', 'academic_year' => 2],
            ['first_name' => 'Bad', 'last_name' => 'Course', 'email' => 'bad-1@school-two.test', 'birth_date' => '2005-03-09', 'course_id' => $this->courseOne->id],
            ['first_name' => 'Bad', 'last_name' => 'Course', 'email' => 'bad-2@school-two.test', 'birth_date' => '2005-03-09', 'course_id' => $this->courseOne->id],
            ['first_name' => 'Bad', 'last_name' => 'Course', 'email' => 'bad-3@school-two.test', 'birth_date' => '2005-03-09', 'course_id' => $this->courseOne->id],
            ['first_name' => 'Bad', 'last_name' => 'Course', 'email' => 'bad-4@school-two.test', 'birth_date' => '2005-03-09', 'course_id' => $this->courseOne->id],
            ['first_name' => 'Bad', 'last_name' => 'Course', 'email' => 'bad-5@school-two.test', 'birth_date' => '2005-03-09', 'course_id' => $this->courseOne->id],
        ],
    ]);

    $failedResponse->assertHasErrors(['none of the 6 requested student row(s) could be processed', '(+1 more).'])
        ->assertStructuredContent(function ($json): void {
            $json->where('success', false)
                ->where('error', true)
                ->where('status', 'failed')
                ->where('partial', false)
                ->where('total_requested', 6)
                ->where('created_count', 0)
                ->where('updated_count', 0)
                ->where('error_count', 6)
                ->where('failed_count', 6)
                ->where('total_processed', 0)
                ->has('results', 6)
                ->has('errors', 6)
                ->etc();
        });

    // Preview mode must also signal failure when no rows can be processed.
    KoAkademyServer::actingAs($this->schoolTwoAdmin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'preview' => true,
        'students' => [
            ['student_id' => 'MISSING-PREVIEW', 'academic_year' => 2],
        ],
    ])->assertHasErrors()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', false)
                ->where('error', true)
                ->where('status', 'failed')
                ->where('action', 'batch_upsert_preview')
                ->where('preview', true)
                ->where('total_processed', 0)
                ->where('failed_count', 1)
                ->etc();
        });

    // Retrying with the same idempotency_key must execute because the failed batch was not cached.
    $retryResponse = KoAkademyServer::actingAs($this->schoolTwoAdmin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'idempotency_key' => 'retry-after-all-fail',
        'students' => [
            [
                'first_name' => 'Tim',
                'last_name' => 'Berners-Lee',
                'email' => 'tim@school-two.test',
                'birth_date' => '2004-06-08',
                'course_code' => 'TWO-CS',
                'academic_year' => 1,
            ],
        ],
    ]);

    $retryResponse->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('status', 'completed')
                ->where('replayed', false)
                ->where('created_count', 1)
                ->where('total_processed', 1)
                ->etc();
        });

    $tim = Student::query()->withoutSchoolScope()->where('email', 'tim@school-two.test')->firstOrFail();
    expect($tim->school_id)->toBe($this->schoolTwo->id)
        ->and($tim->institution_id)->toBe($this->schoolTwo->id)
        ->and($tim->student_id)->toBe('S2-0500');
});

it('prevents cross-school updates and fails closed without an authorized school context in batch_upsert', function (): void {
    $schoolOneStudent = Student::factory()->create([
        'school_id' => $this->schoolOne->id,
        'institution_id' => $this->schoolOne->id,
        'course_id' => $this->courseOne->id,
        'student_id' => 'S1-0100',
        'lrn' => '555666777888',
        'email' => 'student@school-one.test',
        'academic_year' => 1,
    ]);

    app(TenantContext::class)->setCurrentSchool($this->schoolTwo);

    $crossSchoolResponse = KoAkademyServer::actingAs($this->schoolTwoAdmin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'students' => [
            ['student_id' => (string) $schoolOneStudent->id, 'academic_year' => 4],
            ['student_id' => 'S1-0100', 'academic_year' => 4],
            ['email' => 'student@school-one.test', 'academic_year' => 4],
            ['lrn' => '555666777888', 'academic_year' => 4],
        ],
    ]);

    $crossSchoolResponse->assertHasErrors()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', false)
                ->where('status', 'failed')
                ->where('created_count', 0)
                ->where('updated_count', 0)
                ->where('failed_count', 4)
                ->where('total_processed', 0)
                ->etc();
        });

    expect($schoolOneStudent->fresh()->academic_year)->toBe(1)
        ->and($schoolOneStudent->fresh()->school_id)->toBe($this->schoolOne->id);

    // Unscoped super-admin must provide an explicit school context for mutations.
    app(TenantContext::class)->clear();
    $superAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => null,
    ]);
    $superToken = $superAdmin->createToken('Super Admin', ['mcp:read', 'mcp:write']);
    $superAdmin->withAccessToken($superToken->accessToken);

    KoAkademyServer::actingAs($superAdmin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'students' => [
            ['first_name' => 'No', 'last_name' => 'School', 'email' => 'noschool@example.test', 'birth_date' => '2005-05-05'],
        ],
    ])->assertHasErrors(['explicit school selection']);

    // Non-super-admin with no school assignment fails closed.
    app(TenantContext::class)->clear();
    $homelessRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => null,
    ]);
    $homelessRegistrar->givePermissionTo(['Create:Student', 'Update:Student']);
    $registrarToken = $homelessRegistrar->createToken('Homeless Registrar', ['mcp:read', 'mcp:write']);
    $homelessRegistrar->withAccessToken($registrarToken->accessToken);

    KoAkademyServer::actingAs($homelessRegistrar)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'students' => [
            ['first_name' => 'No', 'last_name' => 'School', 'email' => 'noschool2@example.test', 'birth_date' => '2005-05-05'],
        ],
    ])->assertHasErrors(['accessible school context']);

    expect(Student::query()->withoutSchoolScope()->whereIn('email', ['noschool@example.test', 'noschool2@example.test'])->count())->toBe(0);
});

it('preserves completed updates and caches the partial outcome when a later row fails authorization', function (): void {
    app(TenantContext::class)->setCurrentSchool($this->schoolTwo);

    $existing = Student::factory()->create([
        'school_id' => $this->schoolTwo->id,
        'institution_id' => $this->schoolTwo->id,
        'course_id' => $this->courseTwo->id,
        'email' => 'existing-update-only@school-two.test',
        'academic_year' => 1,
        'status' => StudentStatus::Applicant->value,
    ]);

    $updateOnlyAdmin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->schoolTwo->id,
    ]);
    $updateOnlyAdmin->givePermissionTo(['Update:Student']);
    $token = $updateOnlyAdmin->createToken('Update Only Registrar', ['mcp:read', 'mcp:write']);
    $updateOnlyAdmin->withAccessToken($token->accessToken);

    $payload = [
        'action' => 'batch_upsert',
        'idempotency_key' => 'partial-auth-denied',
        'students' => [
            [
                'student_id' => (string) $existing->id,
                'academic_year' => 3,
                'status' => 'enrolled',
            ],
            [
                'first_name' => 'Blocked',
                'last_name' => 'Create',
                'email' => 'blocked-create@school-two.test',
                'birth_date' => '2005-05-06',
                'academic_year' => 1,
            ],
        ],
    ];

    $response = KoAkademyServer::actingAs($updateOnlyAdmin)->tool(ManageStudentTool::class, $payload);

    $response->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('status', 'partial')
                ->where('partial', true)
                ->where('replayed', false)
                ->where('total_requested', 2)
                ->where('created_count', 0)
                ->where('updated_count', 1)
                ->where('error_count', 1)
                ->where('failed_count', 1)
                ->where('total_processed', 1)
                ->where('results.0.row', 1)
                ->where('results.0.status', 'updated')
                ->where('results.1.row', 2)
                ->where('results.1.status', 'failed')
                ->where('results.1.identifier', 'blocked-create@school-two.test')
                ->where('results.1.error', 'You are not permitted to create student records.')
                ->has('errors', 1)
                ->etc();
        });

    $existing->refresh();
    expect($existing->academic_year)->toBe(3)
        ->and($existing->status)->toBe(StudentStatus::Enrolled)
        ->and(Student::query()->withoutSchoolScope()->where('email', 'blocked-create@school-two.test')->exists())->toBeFalse();

    // Idempotent replay preserves the partial result without re-running the batch.
    $replay = KoAkademyServer::actingAs($updateOnlyAdmin)->tool(ManageStudentTool::class, $payload);
    $replay->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('status', 'partial')
                ->where('partial', true)
                ->where('replayed', true)
                ->where('updated_count', 1)
                ->where('failed_count', 1)
                ->etc();
        });
});

it('resolves student_id and normalized lrn from the same locked external-identifier policy snapshot', function (): void {
    app(TenantContext::class)->setCurrentSchool($this->schoolTwo);
    $configService = app(StudentConfigurationService::class);
    $scope = StudentConfigurationService::scope($this->schoolTwo->id);

    // 1. Enabled -> disabled race: cached config says enabled, DB row now says disabled.
    $enabledConfig = $configService->get($this->schoolTwo->id);
    $disabledConfig = $enabledConfig;
    $disabledConfig['external_identifier'] = [
        ...$disabledConfig['external_identifier'],
        'enabled' => false,
        'use_as_student_id' => false,
    ];
    DB::table('student_configurations')
        ->where('scope', $scope)
        ->update(['configuration' => json_encode($disabledConfig, JSON_THROW_ON_ERROR)]);

    KoAkademyServer::actingAs($this->schoolTwoAdmin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'students' => [
            [
                'first_name' => 'Grace',
                'last_name' => 'Disabled',
                'email' => 'policy-disabled@school-two.test',
                'birth_date' => '2008-04-12',
                'student_type' => 'shs',
                'academic_year' => 11,
                'lrn' => '  987654321012  ',
            ],
        ],
    ])->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('created_count', 1)
            ->where('results.0.student_number', 'S2-0500')
            ->etc());

    $disabledStudent = Student::query()->withoutSchoolScope()->where('email', 'policy-disabled@school-two.test')->firstOrFail();
    expect($disabledStudent->student_id)->toBe('S2-0500')
        ->and($disabledStudent->lrn)->toBeNull();

    // 2. Disabled -> enabled (use_as_student_id=true) race: cached config says disabled, DB row now says enabled.
    $configService->update($disabledConfig, $this->schoolTwo->id);
    $configService->get($this->schoolTwo->id); // Warm request-local snapshot with disabled policy.
    DB::table('student_configurations')
        ->where('scope', $scope)
        ->update(['configuration' => json_encode($enabledConfig, JSON_THROW_ON_ERROR)]);

    KoAkademyServer::actingAs($this->schoolTwoAdmin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'students' => [
            [
                'first_name' => 'Hedy',
                'last_name' => 'Enabled',
                'email' => 'policy-enabled@school-two.test',
                'birth_date' => '2008-05-14',
                'student_type' => 'shs',
                'academic_year' => 11,
                'lrn' => '  987654321013  ',
            ],
        ],
    ])->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('created_count', 1)
            ->where('results.0.student_number', '987654321013')
            ->etc());

    $enabledStudent = Student::query()->withoutSchoolScope()->where('email', 'policy-enabled@school-two.test')->firstOrFail();
    expect($enabledStudent->student_id)->toBe('987654321013')
        ->and($enabledStudent->lrn)->toBe('987654321013');
});

it('applies external identifier rules during batch_upsert preview before reporting would_create', function (): void {
    app(TenantContext::class)->setCurrentSchool($this->schoolTwo);

    Student::factory()->create([
        'school_id' => $this->schoolTwo->id,
        'institution_id' => $this->schoolTwo->id,
        'course_id' => $this->courseTwo->id,
        'student_id' => '777888999000',
        'lrn' => null,
        'email' => 'existing-id-holder@school-two.test',
    ]);

    $preview = KoAkademyServer::actingAs($this->schoolTwoAdmin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'preview' => true,
        'students' => [
            [
                'first_name' => 'Valid',
                'last_name' => 'Shs',
                'email' => 'valid-shs@school-two.test',
                'birth_date' => '2008-08-01',
                'student_type' => 'shs',
                'academic_year' => 11,
                'lrn' => '  987654321012  ',
            ],
            [
                'first_name' => 'Missing',
                'last_name' => 'Lrn',
                'email' => 'missing-lrn@school-two.test',
                'birth_date' => '2008-08-02',
                'student_type' => 'shs',
                'academic_year' => 11,
            ],
            [
                'first_name' => 'Invalid',
                'last_name' => 'Lrn',
                'email' => 'invalid-lrn@school-two.test',
                'birth_date' => '2008-08-03',
                'student_type' => 'shs',
                'academic_year' => 11,
                'lrn' => 'ABC123',
            ],
            [
                'first_name' => 'Duplicate',
                'last_name' => 'StudentId',
                'email' => 'duplicate-student-id@school-two.test',
                'birth_date' => '2008-08-04',
                'student_type' => 'shs',
                'academic_year' => 11,
                'lrn' => '777888999000',
            ],
        ],
    ]);

    $preview->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('status', 'partial')
                ->where('partial', true)
                ->where('action', 'batch_upsert_preview')
                ->where('preview', true)
                ->where('total_requested', 4)
                ->where('created_count', 1)
                ->where('updated_count', 0)
                ->where('error_count', 3)
                ->where('failed_count', 3)
                ->where('total_processed', 1)
                ->where('results.0.row', 1)
                ->where('results.0.status', 'would_create')
                ->where('results.1.row', 2)
                ->where('results.1.status', 'failed')
                ->where('results.2.row', 3)
                ->where('results.2.status', 'failed')
                ->where('results.3.row', 4)
                ->where('results.3.status', 'failed')
                ->has('errors', 3)
                ->etc();
        });

    expect(Student::query()->withoutSchoolScope()->whereIn('email', [
        'valid-shs@school-two.test',
        'missing-lrn@school-two.test',
        'invalid-lrn@school-two.test',
        'duplicate-student-id@school-two.test',
    ])->count())->toBe(0);

    // A single missing-LRN preview row must fail just like live creation.
    KoAkademyServer::actingAs($this->schoolTwoAdmin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'preview' => true,
        'students' => [
            [
                'first_name' => 'Missing',
                'last_name' => 'Only',
                'email' => 'missing-only@school-two.test',
                'birth_date' => '2008-08-05',
                'student_type' => 'shs',
                'academic_year' => 11,
            ],
        ],
    ])->assertHasErrors()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', false)
                ->where('error', true)
                ->where('status', 'failed')
                ->where('action', 'batch_upsert_preview')
                ->where('created_count', 0)
                ->where('failed_count', 1)
                ->etc();
        });

    // When external LRN is enabled without use_as_student_id or required, omitting LRN succeeds in preview too.
    $configService = app(StudentConfigurationService::class);
    $optionalConfig = $configService->get($this->schoolTwo->id);
    $optionalConfig['external_identifier'] = [
        ...$optionalConfig['external_identifier'],
        'enabled' => true,
        'required' => false,
        'use_as_student_id' => false,
    ];
    $configService->update($optionalConfig, $this->schoolTwo->id);

    KoAkademyServer::actingAs($this->schoolTwoAdmin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'preview' => true,
        'students' => [
            [
                'first_name' => 'Optional',
                'last_name' => 'Lrn',
                'email' => 'optional-lrn@school-two.test',
                'birth_date' => '2008-08-06',
                'student_type' => 'shs',
                'academic_year' => 11,
            ],
        ],
    ])->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('status', 'completed')
                ->where('action', 'batch_upsert_preview')
                ->where('created_count', 1)
                ->where('failed_count', 0)
                ->where('results.0.status', 'would_create')
                ->etc();
        });
});
