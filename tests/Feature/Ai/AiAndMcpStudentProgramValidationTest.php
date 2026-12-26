<?php

declare(strict_types=1);

use App\Ai\Tools\ManageStudentTool as AiManageStudentTool;
use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\ManageStudentTool as McpManageStudentTool;
use App\Models\Course;
use App\Models\Department;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentConfigurationService;
use App\Services\StudentProgramResolver;
use App\Services\TenantContext;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Tools\Request as AiRequest;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    config([
        'activitylog.enabled' => false,
        'api.mcp.enabled' => true,
        'api.mcp.write_enabled' => true,
    ]);

    GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'Program Validation Test',
    ]);

    foreach (['View:Student', 'Create:Student', 'Update:Student', 'Delete:Student', 'Restore:Student'] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    // Create School A first so School B has id !== 1, catching any hardcoded fallback to 1.
    $this->schoolA = School::factory()->create(['name' => 'Foreign Academy', 'code' => 'FOREIGN']);
    $this->schoolB = School::factory()->create(['name' => 'Active Institute', 'code' => 'ACTIVE']);
    expect($this->schoolB->id)->not->toBe(1);

    $studentConfig = app(StudentConfigurationService::class);
    $configB = $studentConfig->get($this->schoolB->id);
    $configB['enabled_types'] = ['college', 'shs', 'tesda', 'dhrt'];
    $configB['default_type'] = 'college';
    $studentConfig->update($configB, $this->schoolB->id);

    $this->adminB = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->schoolB->id,
    ]);
    $this->adminB->givePermissionTo(['View:Student', 'Create:Student', 'Update:Student']);
    $token = $this->adminB->createToken('Registrar Token', ['mcp:read', 'mcp:write']);
    $this->adminB->withAccessToken($token->accessToken);

    app(TenantContext::class)->clear();

    $this->unassignedCourse = Course::factory()->create([
        'school_id' => null,
        'department_id' => null,
        'code' => 'ORPHAN-CS',
        'title' => 'Unassigned Legacy Program',
        'curriculum_kind' => 'program',
        'is_active' => true,
    ]);
    expect($this->unassignedCourse->fresh()->school_id)->toBeNull();

    app(TenantContext::class)->setCurrentSchool($this->schoolB);

    $this->deptA = Department::factory()->create(['school_id' => $this->schoolA->id, 'code' => 'FCCS']);
    $this->deptBCollege = Department::factory()->create(['school_id' => $this->schoolB->id, 'code' => 'CCS']);
    $this->deptBTesda = Department::factory()->create(['school_id' => $this->schoolB->id, 'code' => 'TESDA']);

    $this->foreignCourse = Course::factory()->create([
        'school_id' => $this->schoolA->id,
        'department_id' => $this->deptA->id,
        'code' => 'SECRET-BSX',
        'title' => 'Confidential Foreign Program',
        'curriculum_kind' => 'program',
        'is_active' => true,
    ]);
    $this->collegeCourse = Course::factory()->create([
        'school_id' => $this->schoolB->id,
        'department_id' => $this->deptBCollege->id,
        'code' => 'BSCS',
        'title' => 'Computer Science',
        'curriculum_kind' => 'program',
        'is_active' => true,
    ]);
    $this->otherCollegeCourse = Course::factory()->create([
        'school_id' => $this->schoolB->id,
        'department_id' => $this->deptBCollege->id,
        'code' => 'BSIT',
        'title' => 'Information Technology',
        'curriculum_kind' => 'program',
        'is_active' => true,
    ]);
    $this->inactiveCourse = Course::factory()->create([
        'school_id' => $this->schoolB->id,
        'department_id' => $this->deptBCollege->id,
        'code' => 'OLD-BSCS',
        'title' => 'Retired Computer Science',
        'curriculum_kind' => 'program',
        'is_active' => false,
    ]);
    $this->tesdaCourse = Course::factory()->create([
        'school_id' => $this->schoolB->id,
        'department_id' => $this->deptBTesda->id,
        'code' => 'CSS-NC2',
        'title' => 'Computer Systems Servicing NC II',
        'curriculum_kind' => 'tesda_qualification',
        'is_active' => true,
    ]);
    $this->legacyTesdaCourse = Course::factory()->create([
        'school_id' => $this->schoolB->id,
        'department_id' => $this->deptBTesda->id,
        'code' => 'COOK-NC2',
        'title' => 'Cookery NC II',
        'curriculum_kind' => 'legacy',
        'is_active' => true,
    ]);

    $this->existingStudent = Student::factory()->create([
        'school_id' => $this->schoolB->id,
        'institution_id' => $this->schoolB->id,
        'student_type' => StudentType::College->value,
        'course_id' => $this->collegeCourse->id,
        'email' => 'existing.student@active.edu',
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'academic_year' => 1,
    ]);
});

function callAiStudentTool(array $payload): array
{
    return json_decode((string) (new AiManageStudentTool)->handle(new AiRequest($payload)), true);
}

function callMcpStudentTool(User $user, array $payload): array
{
    $response = KoAkademyServer::actingAs($user)->tool(McpManageStudentTool::class, $payload);

    $structured = [];
    $response->assertStructuredContent(function ($json) use (&$structured): void {
        $structured = $json->toArray();
        $json->etc();
    });

    if (($structured['status'] ?? null) === 'failed') {
        $response->assertHasErrors();
    } else {
        $response->assertOk();
    }

    return $structured;
}

it('requires a valid program for non-SHS student creation and leaves omitted SHS program unassigned across AI and MCP tools', function (): void {
    $this->actingAs($this->adminB);

    // College create without program must fail in AI single, AI batch, MCP single, MCP batch, and MCP preview.
    $aiCreate = callAiStudentTool([
        'action' => 'create',
        'first_name' => 'No',
        'last_name' => 'Program',
        'email' => 'noprogram.ai@active.edu',
        'birth_date' => '2004-05-10',
    ]);
    expect($aiCreate['error'] ?? false)->toBeTrue()
        ->and(Student::query()->withoutSchoolScope()->where('email', 'noprogram.ai@active.edu')->exists())->toBeFalse();

    $aiBatch = callAiStudentTool([
        'action' => 'batch_upsert',
        'students' => [[
            'first_name' => 'No',
            'last_name' => 'BatchProgram',
            'email' => 'noprogram.aibatch@active.edu',
            'birth_date' => '2004-05-10',
        ]],
    ]);
    expect($aiBatch['created_count'] ?? -1)->toBe(0)
        ->and($aiBatch['errors'])->toHaveCount(1)
        ->and(Student::query()->withoutSchoolScope()->where('email', 'noprogram.aibatch@active.edu')->exists())->toBeFalse();

    $mcpCreate = callMcpStudentTool($this->adminB, [
        'action' => 'create',
        'first_name' => 'No',
        'last_name' => 'McpProgram',
        'email' => 'noprogram.mcp@active.edu',
        'birth_date' => '2004-05-10',
    ]);
    expect($mcpCreate['error'] ?? false)->toBeTrue()
        ->and(Student::query()->withoutSchoolScope()->where('email', 'noprogram.mcp@active.edu')->exists())->toBeFalse();

    $mcpPreview = callMcpStudentTool($this->adminB, [
        'action' => 'batch_upsert',
        'preview' => true,
        'students' => [[
            'first_name' => 'No',
            'last_name' => 'McpPreview',
            'email' => 'noprogram.mcppreview@active.edu',
            'birth_date' => '2004-05-10',
        ]],
    ]);
    expect($mcpPreview['created_count'] ?? -1)->toBe(0)
        ->and($mcpPreview['error_count'] ?? 0)->toBe(1);

    $mcpBatch = callMcpStudentTool($this->adminB, [
        'action' => 'batch_upsert',
        'students' => [[
            'first_name' => 'No',
            'last_name' => 'McpBatch',
            'email' => 'noprogram.mcpbatch@active.edu',
            'birth_date' => '2004-05-10',
        ]],
    ]);
    expect($mcpBatch['created_count'] ?? -1)->toBe(0)
        ->and($mcpBatch['error_count'] ?? 0)->toBe(1)
        ->and(Student::query()->withoutSchoolScope()->where('email', 'noprogram.mcpbatch@active.edu')->exists())->toBeFalse();

    // SHS create with omitted program explicitly stores null rather than an arbitrary first course or ID 1.
    $aiShs = callAiStudentTool([
        'action' => 'create',
        'first_name' => 'Shs',
        'last_name' => 'Ai',
        'email' => 'shs.ai@active.edu',
        'birth_date' => '2004-05-10',
        'student_type' => 'shs',
        'academic_year' => 11,
    ]);
    expect($aiShs['success'] ?? false)->toBeTrue()
        ->and($aiShs['student']['program_id'])->toBeNull()
        ->and(Student::query()->withoutSchoolScope()->where('email', 'shs.ai@active.edu')->value('course_id'))->toBeNull();

    $aiShsBatch = callAiStudentTool([
        'action' => 'batch_upsert',
        'students' => [[
            'first_name' => 'Shs',
            'last_name' => 'AiBatch',
            'email' => 'shs.aibatch@active.edu',
            'birth_date' => '2004-05-10',
            'student_type' => 'shs',
            'academic_year' => 11,
        ]],
    ]);
    expect($aiShsBatch['created_count'] ?? 0)->toBe(1)
        ->and($aiShsBatch['errors'] ?? ['fail'])->toBe([])
        ->and(Student::query()->withoutSchoolScope()->where('email', 'shs.aibatch@active.edu')->value('course_id'))->toBeNull();

    $mcpShs = callMcpStudentTool($this->adminB, [
        'action' => 'create',
        'first_name' => 'Shs',
        'last_name' => 'Mcp',
        'email' => 'shs.mcp@active.edu',
        'birth_date' => '2004-05-10',
        'student_type' => 'shs',
        'academic_year' => 11,
    ]);
    expect($mcpShs['success'] ?? false)->toBeTrue()
        ->and(Student::query()->withoutSchoolScope()->where('email', 'shs.mcp@active.edu')->value('course_id'))->toBeNull();

    $mcpShsBatch = callMcpStudentTool($this->adminB, [
        'action' => 'batch_upsert',
        'students' => [[
            'first_name' => 'Shs',
            'last_name' => 'McpBatch',
            'email' => 'shs.mcpbatch@active.edu',
            'birth_date' => '2004-05-10',
            'student_type' => 'shs',
            'academic_year' => 11,
        ]],
    ]);
    expect($mcpShsBatch['created_count'] ?? 0)->toBe(1)
        ->and($mcpShsBatch['error_count'] ?? -1)->toBe(0)
        ->and(Student::query()->withoutSchoolScope()->where('email', 'shs.mcpbatch@active.edu')->value('course_id'))->toBeNull();
});

it('rejects unknown, empty, inactive, cross-school, and unassigned programs on AI and MCP create, update, and batch paths', function (string $scenario, callable $payloadBuilder): void {
    $this->actingAs($this->adminB);
    $programArgs = $payloadBuilder($this);

    $assertNoForeignLeak = function (string $message): void {
        expect($message)
            ->not->toContain('Confidential Foreign Program')
            ->not->toContain('Foreign Academy')
            ->not->toContain('Unassigned Legacy Program');
    };

    // AI create
    $aiCreate = callAiStudentTool([
        'action' => 'create',
        'first_name' => 'Bad',
        'last_name' => 'AiCreate',
        'email' => "bad.aicreate.{$scenario}@active.edu",
        'birth_date' => '2004-05-10',
        ...$programArgs,
    ]);
    expect($aiCreate['error'] ?? false)->toBeTrue();
    $assertNoForeignLeak((string) ($aiCreate['message'] ?? ''));
    expect(Student::query()->withoutSchoolScope()->where('email', "bad.aicreate.{$scenario}@active.edu")->exists())->toBeFalse();

    // AI update
    $aiUpdate = callAiStudentTool([
        'action' => 'update',
        'student_id' => (string) $this->existingStudent->id,
        'academic_year' => 3,
        ...$programArgs,
    ]);
    expect($aiUpdate['error'] ?? false)->toBeTrue();
    $assertNoForeignLeak((string) ($aiUpdate['message'] ?? ''));
    expect($this->existingStudent->fresh()->course_id)->toBe($this->collegeCourse->id)
        ->and($this->existingStudent->fresh()->academic_year)->toBe(1);

    // AI batch (new + existing)
    $aiBatch = callAiStudentTool([
        'action' => 'batch_upsert',
        'students' => [
            [
                'first_name' => 'Bad',
                'last_name' => 'AiBatchNew',
                'email' => "bad.aibatch.{$scenario}@active.edu",
                'birth_date' => '2004-05-10',
                ...$programArgs,
            ],
            [
                'student_id' => (string) $this->existingStudent->id,
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'email' => $this->existingStudent->email,
                'academic_year' => 3,
                ...$programArgs,
            ],
        ],
    ]);
    expect($aiBatch['created_count'] ?? -1)->toBe(0)
        ->and($aiBatch['updated_count'] ?? -1)->toBe(0)
        ->and($aiBatch['errors'])->toHaveCount(2);
    foreach ($aiBatch['errors'] as $err) {
        $assertNoForeignLeak($err);
    }
    expect($this->existingStudent->fresh()->course_id)->toBe($this->collegeCourse->id)
        ->and($this->existingStudent->fresh()->academic_year)->toBe(1);

    // MCP create
    $mcpCreate = callMcpStudentTool($this->adminB, [
        'action' => 'create',
        'first_name' => 'Bad',
        'last_name' => 'McpCreate',
        'email' => "bad.mcpcreate.{$scenario}@active.edu",
        'birth_date' => '2004-05-10',
        ...$programArgs,
    ]);
    expect($mcpCreate['error'] ?? false)->toBeTrue();
    $assertNoForeignLeak((string) ($mcpCreate['message'] ?? ''));
    expect(Student::query()->withoutSchoolScope()->where('email', "bad.mcpcreate.{$scenario}@active.edu")->exists())->toBeFalse();

    // MCP update
    $mcpUpdate = callMcpStudentTool($this->adminB, [
        'action' => 'update',
        'student_id' => (string) $this->existingStudent->id,
        'academic_year' => 3,
        ...$programArgs,
    ]);
    expect($mcpUpdate['error'] ?? false)->toBeTrue();
    $assertNoForeignLeak((string) ($mcpUpdate['message'] ?? ''));
    expect($this->existingStudent->fresh()->course_id)->toBe($this->collegeCourse->id)
        ->and($this->existingStudent->fresh()->academic_year)->toBe(1);

    // MCP batch (new + existing)
    $mcpBatch = callMcpStudentTool($this->adminB, [
        'action' => 'batch_upsert',
        'students' => [
            [
                'first_name' => 'Bad',
                'last_name' => 'McpBatchNew',
                'email' => "bad.mcpbatch.{$scenario}@active.edu",
                'birth_date' => '2004-05-10',
                ...$programArgs,
            ],
            [
                'student_id' => (string) $this->existingStudent->id,
                'academic_year' => 3,
                ...$programArgs,
            ],
        ],
    ]);
    expect($mcpBatch['created_count'] ?? -1)->toBe(0)
        ->and($mcpBatch['updated_count'] ?? -1)->toBe(0)
        ->and($mcpBatch['error_count'] ?? 0)->toBe(2);
    foreach ($mcpBatch['errors'] as $err) {
        $assertNoForeignLeak($err);
    }
    expect($this->existingStudent->fresh()->course_id)->toBe($this->collegeCourse->id)
        ->and($this->existingStudent->fresh()->academic_year)->toBe(1);
})->with([
    'unknown_code' => ['unknown_code', fn () => ['course_code' => 'NO-SUCH-CODE']],
    'empty_code' => ['empty_code', fn () => ['course_code' => '   ']],
    'unknown_id' => ['unknown_id', fn () => ['course_id' => 999999]],
    'zero_id' => ['zero_id', fn () => ['course_id' => 0]],
    'inactive_by_id' => ['inactive_by_id', fn ($t) => ['course_id' => $t->inactiveCourse->id]],
    'inactive_by_code' => ['inactive_by_code', fn ($t) => ['course_code' => $t->inactiveCourse->code]],
    'cross_school_by_id' => ['cross_school_by_id', fn ($t) => ['course_id' => $t->foreignCourse->id]],
    'cross_school_by_code' => ['cross_school_by_code', fn ($t) => ['course_code' => $t->foreignCourse->code]],
    'unassigned_null_school_by_id' => ['unassigned_id', fn ($t) => ['course_id' => $t->unassignedCourse->id]],
    'unassigned_null_school_by_code' => ['unassigned_code', fn ($t) => ['course_code' => $t->unassignedCourse->code]],
    'conflicting_id_and_code' => ['conflict', fn ($t) => ['course_id' => $t->collegeCourse->id, 'course_code' => $t->otherCollegeCourse->code]],
    'wrong_category_tesda_for_college' => ['tesda_for_college', fn ($t) => ['course_code' => $t->tesdaCourse->code]],
    'wrong_category_legacy_tesda_for_college' => ['legacy_tesda_for_college', fn ($t) => ['course_code' => $t->legacyTesdaCourse->code]],
]);

it('rejects ambiguous case-insensitive course codes instead of picking the first match', function (): void {
    $this->actingAs($this->adminB);

    DB::table('courses')->insert([
        [
            'school_id' => $this->schoolB->id,
            'department_id' => $this->deptBCollege->id,
            'code' => 'DUPPROG',
            'title' => 'Duplicate Upper',
            'curriculum_kind' => 'program',
            'is_active' => true,
            'units' => 120,
            'year_level' => 4,
            'semester' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'school_id' => $this->schoolB->id,
            'department_id' => $this->deptBCollege->id,
            'code' => 'dupprog',
            'title' => 'Duplicate Lower',
            'curriculum_kind' => 'program',
            'is_active' => true,
            'units' => 120,
            'year_level' => 4,
            'semester' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    $aiCreate = callAiStudentTool([
        'action' => 'create',
        'first_name' => 'Ambig',
        'last_name' => 'Ai',
        'email' => 'ambig.ai@active.edu',
        'birth_date' => '2004-05-10',
        'course_code' => ' DupProg ',
    ]);
    expect($aiCreate['error'] ?? false)->toBeTrue()
        ->and($aiCreate['message'] ?? '')->toContain('ambiguous');

    $aiUpdate = callAiStudentTool([
        'action' => 'update',
        'student_id' => (string) $this->existingStudent->id,
        'course_code' => 'dupprog',
    ]);
    expect($aiUpdate['error'] ?? false)->toBeTrue()
        ->and($aiUpdate['message'] ?? '')->toContain('ambiguous')
        ->and($this->existingStudent->fresh()->course_id)->toBe($this->collegeCourse->id);

    $mcpCreate = callMcpStudentTool($this->adminB, [
        'action' => 'create',
        'first_name' => 'Ambig',
        'last_name' => 'Mcp',
        'email' => 'ambig.mcp@active.edu',
        'birth_date' => '2004-05-10',
        'course_code' => 'DUPPROG',
    ]);
    expect($mcpCreate['error'] ?? false)->toBeTrue()
        ->and($mcpCreate['message'] ?? '')->toContain('ambiguous');

    $mcpBatch = callMcpStudentTool($this->adminB, [
        'action' => 'batch_upsert',
        'students' => [[
            'first_name' => 'Ambig',
            'last_name' => 'McpBatch',
            'email' => 'ambig.mcpbatch@active.edu',
            'birth_date' => '2004-05-10',
            'course_code' => 'dupprog',
        ]],
    ]);
    expect($mcpBatch['created_count'] ?? -1)->toBe(0)
        ->and($mcpBatch['error_count'] ?? 0)->toBe(1)
        ->and($mcpBatch['errors'][0] ?? '')->toContain('ambiguous');
});

it('enforces TESDA program compatibility and rejects changing student_type onto an incompatible existing course', function (): void {
    $this->actingAs($this->adminB);

    // TESDA student cannot receive a college program in AI or MCP.
    $aiTesda = callAiStudentTool([
        'action' => 'create',
        'first_name' => 'Bad',
        'last_name' => 'Tesda',
        'email' => 'bad.tesda.ai@active.edu',
        'birth_date' => '2004-05-10',
        'student_type' => 'tesda',
        'course_id' => $this->collegeCourse->id,
    ]);
    expect($aiTesda['error'] ?? false)->toBeTrue()
        ->and($aiTesda['message'] ?? '')->toContain('TESDA');

    $mcpTesda = callMcpStudentTool($this->adminB, [
        'action' => 'create',
        'first_name' => 'Bad',
        'last_name' => 'TesdaMcp',
        'email' => 'bad.tesda.mcp@active.edu',
        'birth_date' => '2004-05-10',
        'student_type' => 'tesda',
        'course_code' => $this->collegeCourse->code,
    ]);
    expect($mcpTesda['error'] ?? false)->toBeTrue()
        ->and($mcpTesda['message'] ?? '')->toContain('TESDA');

    // MCP update changing student_type to tesda while keeping college course must fail.
    $mcpTypeFlip = callMcpStudentTool($this->adminB, [
        'action' => 'update',
        'student_id' => (string) $this->existingStudent->id,
        'student_type' => 'tesda',
    ]);
    expect($mcpTypeFlip['error'] ?? false)->toBeTrue()
        ->and($mcpTypeFlip['message'] ?? '')->toContain('TESDA')
        ->and($this->existingStudent->fresh()->student_type)->toBe(StudentType::College);

    // MCP batch update changing student_type to tesda without a compatible course must fail.
    $mcpBatchFlip = callMcpStudentTool($this->adminB, [
        'action' => 'batch_upsert',
        'students' => [[
            'student_id' => (string) $this->existingStudent->id,
            'student_type' => 'tesda',
        ]],
    ]);
    expect($mcpBatchFlip['updated_count'] ?? -1)->toBe(0)
        ->and($mcpBatchFlip['error_count'] ?? 0)->toBe(1)
        ->and($this->existingStudent->fresh()->student_type)->toBe(StudentType::College);

    // Valid TESDA qualification and legacy TESDA-department course succeed.
    $aiValidTesda = callAiStudentTool([
        'action' => 'create',
        'first_name' => 'Good',
        'last_name' => 'Tesda',
        'email' => 'good.tesda.ai@active.edu',
        'birth_date' => '2004-05-10',
        'student_type' => 'tesda',
        'course_code' => ' css-nc2 ',
    ]);
    expect($aiValidTesda['success'] ?? false)->toBeTrue()
        ->and($aiValidTesda['student']['program_id'])->toBe($this->tesdaCourse->id);

    $mcpValidLegacyTesda = callMcpStudentTool($this->adminB, [
        'action' => 'create',
        'first_name' => 'Good',
        'last_name' => 'LegacyTesda',
        'email' => 'good.legacytesda.mcp@active.edu',
        'birth_date' => '2004-05-10',
        'student_type' => 'tesda',
        'course_id' => $this->legacyTesdaCourse->id,
    ]);
    expect($mcpValidLegacyTesda['success'] ?? false)->toBeTrue()
        ->and(Student::query()->withoutSchoolScope()->where('email', 'good.legacytesda.mcp@active.edu')->value('course_id'))
        ->toBe($this->legacyTesdaCourse->id);
});

it('assigns valid active same-school programs and preserves existing assignments when optional updates omit program fields', function (): void {
    $this->actingAs($this->adminB);

    // Matching course_id + case-insensitive trimmed course_code succeeds.
    $aiCreate = callAiStudentTool([
        'action' => 'create',
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => 'grace.valid@active.edu',
        'birth_date' => '2004-05-10',
        'course_id' => $this->otherCollegeCourse->id,
        'course_code' => ' bsit ',
    ]);
    expect($aiCreate['success'] ?? false)->toBeTrue()
        ->and($aiCreate['student']['program_id'])->toBe($this->otherCollegeCourse->id);

    // AI single update without program preserves existing course_id.
    $aiUpdate = callAiStudentTool([
        'action' => 'update',
        'student_id' => (string) $this->existingStudent->id,
        'academic_year' => 2,
    ]);
    expect($aiUpdate['success'] ?? false)->toBeTrue()
        ->and($this->existingStudent->fresh()->academic_year)->toBe(2)
        ->and($this->existingStudent->fresh()->course_id)->toBe($this->collegeCourse->id);

    // AI batch update without program preserves existing course_id.
    $aiBatch = callAiStudentTool([
        'action' => 'batch_upsert',
        'students' => [[
            'student_id' => (string) $this->existingStudent->id,
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => $this->existingStudent->email,
            'academic_year' => 3,
        ]],
    ]);
    expect($aiBatch['updated_count'] ?? 0)->toBe(1)
        ->and($aiBatch['errors'] ?? ['fail'])->toBe([])
        ->and($this->existingStudent->fresh()->academic_year)->toBe(3)
        ->and($this->existingStudent->fresh()->course_id)->toBe($this->collegeCourse->id);

    // MCP single update without program preserves existing course_id; explicit valid update changes it.
    $mcpPreserve = callMcpStudentTool($this->adminB, [
        'action' => 'update',
        'student_id' => (string) $this->existingStudent->id,
        'status' => 'enrolled',
    ]);
    expect($mcpPreserve['success'] ?? false)->toBeTrue()
        ->and($this->existingStudent->fresh()->course_id)->toBe($this->collegeCourse->id);

    $mcpChange = callMcpStudentTool($this->adminB, [
        'action' => 'update',
        'student_id' => (string) $this->existingStudent->id,
        'course_code' => ' bsit ',
    ]);
    expect($mcpChange['success'] ?? false)->toBeTrue()
        ->and($this->existingStudent->fresh()->course_id)->toBe($this->otherCollegeCourse->id);

    // MCP batch update without program preserves existing course_id (now BSIT).
    $mcpBatchPreserve = callMcpStudentTool($this->adminB, [
        'action' => 'batch_upsert',
        'students' => [[
            'student_id' => (string) $this->existingStudent->id,
            'academic_year' => 4,
        ]],
    ]);
    expect($mcpBatchPreserve['updated_count'] ?? 0)->toBe(1)
        ->and($mcpBatchPreserve['error_count'] ?? -1)->toBe(0)
        ->and($this->existingStudent->fresh()->academic_year)->toBe(4)
        ->and($this->existingStudent->fresh()->course_id)->toBe($this->otherCollegeCourse->id);

    // Numeric string IDs and malformed ID strings handled safely by resolver.
    $resolver = app(StudentProgramResolver::class);
    expect($resolver->resolveId($this->schoolB, (string) $this->collegeCourse->id, null, StudentType::College, true))
        ->toBe($this->collegeCourse->id);

    expect(fn () => $resolver->resolveId($this->schoolB, '01', null, StudentType::College, true))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $resolver->resolveId($this->schoolB, '1abc', null, StudentType::College, true))
        ->toThrow(InvalidArgumentException::class);
});

it('isolates null-school legacy lookups and refuses school-owned programs when no school is selected', function (): void {
    $resolver = app(StudentProgramResolver::class);

    expect(fn () => $resolver->resolveId(null, $this->collegeCourse->id, null, StudentType::College, true))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $resolver->resolveId(null, null, $this->collegeCourse->code, StudentType::College, true))
        ->toThrow(InvalidArgumentException::class);
    expect($resolver->resolveId(null, $this->unassignedCourse->id, null, StudentType::College, true))
        ->toBe($this->unassignedCourse->id);
});
