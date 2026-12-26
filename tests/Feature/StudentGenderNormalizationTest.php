<?php

declare(strict_types=1);

use App\Ai\Tools\ManageStudentTool as AiManageStudentTool;
use App\Dashboards\Support\StatAggregates;
use App\Enums\Gender;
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
use App\Services\TenantContext;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Tools\Request as AiRequest;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    Config::set('activitylog.enabled', false);
    Config::set('api.mcp.enabled', true);
    Config::set('api.mcp.write_enabled', true);

    GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'KoAkademy Gender Normalization Test School',
    ]);

    $this->school = School::factory()->create(['name' => 'Gender Test Academy', 'code' => 'GTA']);
    app(TenantContext::class)->setCurrentSchool($this->school);

    $department = Department::factory()->create(['school_id' => $this->school->id, 'code' => 'CCS']);
    $this->course = Course::factory()->create([
        'school_id' => $this->school->id,
        'department_id' => $department->id,
        'code' => 'BSIT',
    ]);

    app(StudentConfigurationService::class)->update(
        StudentConfigurationService::defaults(legacy: true),
        $this->school->id,
    );

    $permissions = ['View:Student', 'Create:Student', 'Update:Student', 'Delete:Student', 'Restore:Student'];
    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);
    $this->admin->givePermissionTo($permissions);
    $token = $this->admin->createToken('Registrar MCP Agent', ['mcp:read', 'mcp:write']);
    $this->admin->withAccessToken($token->accessToken);
});

describe('Gender enum helpers', function (): void {
    it('exposes canonical lowercase values and normalizes legacy and variant inputs', function (): void {
        expect(Gender::values())->toBe(['male', 'female', 'other', 'prefer_not_to_say']);

        expect(Gender::tryFromInput(Gender::Male))->toBe(Gender::Male)
            ->and(Gender::tryFromInput('male'))->toBe(Gender::Male)
            ->and(Gender::tryFromInput('Male'))->toBe(Gender::Male)
            ->and(Gender::tryFromInput('  M  '))->toBe(Gender::Male)
            ->and(Gender::tryFromInput('female'))->toBe(Gender::Female)
            ->and(Gender::tryFromInput('FEMALE'))->toBe(Gender::Female)
            ->and(Gender::tryFromInput('f'))->toBe(Gender::Female)
            ->and(Gender::tryFromInput('Other'))->toBe(Gender::Other)
            ->and(Gender::tryFromInput('prefer_not_to_say'))->toBe(Gender::PreferNotToSay)
            ->and(Gender::tryFromInput('prefer-not-to-say'))->toBe(Gender::PreferNotToSay)
            ->and(Gender::tryFromInput('Prefer not to say'))->toBe(Gender::PreferNotToSay)
            ->and(Gender::tryFromInput('  Prefer  Not-To_Say  '))->toBe(Gender::PreferNotToSay)
            ->and(Gender::tryFromInput(''))->toBeNull()
            ->and(Gender::tryFromInput('   '))->toBeNull()
            ->and(Gender::tryFromInput(null))->toBeNull()
            ->and(Gender::tryFromInput(123))->toBeNull()
            ->and(Gender::tryFromInput(['male']))->toBeNull()
            ->and(Gender::tryFromInput('non_binary'))->toBeNull();

        expect(Gender::normalizeInput(null))->toBeNull()
            ->and(Gender::normalizeInput(''))->toBeNull()
            ->and(Gender::normalizeInput('   '))->toBeNull()
            ->and(Gender::normalizeInput(Gender::Female))->toBe('female')
            ->and(Gender::normalizeInput('Male'))->toBe('male')
            ->and(Gender::normalizeInput('M'))->toBe('male')
            ->and(Gender::normalizeInput('Female'))->toBe('female')
            ->and(Gender::normalizeInput('F'))->toBe('female')
            ->and(Gender::normalizeInput('Other'))->toBe('other')
            ->and(Gender::normalizeInput('prefer-not-to-say'))->toBe('prefer_not_to_say')
            ->and(Gender::normalizeInput('Prefer not to say'))->toBe('prefer_not_to_say');

        expect(fn () => Gender::normalizeInput('unknown_value'))
            ->toThrow(InvalidArgumentException::class, 'male, female, other, prefer_not_to_say');

        expect(fn () => Gender::normalizeInput(42))
            ->toThrow(InvalidArgumentException::class, 'male, female, other, prefer_not_to_say');
    });
});

describe('AI ManageStudentTool gender normalization', function (): void {
    it('advertises canonical Gender::values() in top-level and batch schemas', function (): void {
        $tool = new AiManageStudentTool;
        $schema = $tool->schema(new JsonSchemaTypeFactory);

        $topLevel = $schema['gender']->toArray();
        $batchRow = $schema['students']->toArray()['items']['properties']['gender'];

        expect($topLevel['enum'])->toBe(Gender::values())
            ->and($topLevel['description'])->toContain('normalized')
            ->and($batchRow['enum'])->toBe(Gender::values())
            ->and($batchRow['description'])->toContain('normalized');
    });

    it('normalizes gender on create, defaults omitted/blank to prefer_not_to_say, and rejects invalid values', function (): void {
        $this->actingAs($this->admin);
        $tool = new AiManageStudentTool;

        $cases = [
            ['email' => 'ai.lower@example.com', 'gender' => 'female', 'expected' => 'female'],
            ['email' => 'ai.legacy@example.com', 'gender' => 'Male', 'expected' => 'male'],
            ['email' => 'ai.short@example.com', 'gender' => 'F', 'expected' => 'female'],
            ['email' => 'ai.other@example.com', 'gender' => 'Other', 'expected' => 'other'],
            ['email' => 'ai.pns.hyphen@example.com', 'gender' => 'prefer-not-to-say', 'expected' => 'prefer_not_to_say'],
            ['email' => 'ai.pns.space@example.com', 'gender' => 'Prefer not to say', 'expected' => 'prefer_not_to_say'],
            ['email' => 'ai.blank@example.com', 'gender' => '   ', 'expected' => 'prefer_not_to_say'],
        ];

        foreach ($cases as $i => $case) {
            $response = json_decode((string) $tool->handle(new AiRequest([
                'action' => 'create',
                'first_name' => 'Student',
                'last_name' => "Case{$i}",
                'email' => $case['email'],
                'course_code' => 'BSIT',
                'birth_date' => '2004-05-10',
                'gender' => $case['gender'],
            ])), true);

            expect($response['success'] ?? false)->toBeTrue();
            $stored = Student::query()->where('email', $case['email'])->firstOrFail();
            expect($stored->gender)->toBe($case['expected']);
        }

        // Omitted gender defaults to prefer_not_to_say (never invents 'male').
        $omittedResponse = json_decode((string) $tool->handle(new AiRequest([
            'action' => 'create',
            'first_name' => 'Omitted',
            'last_name' => 'Gender',
            'email' => 'ai.omitted@example.com',
            'course_code' => 'BSIT',
            'birth_date' => '2004-05-10',
        ])), true);

        expect($omittedResponse['success'] ?? false)->toBeTrue();
        expect(Student::query()->where('email', 'ai.omitted@example.com')->firstOrFail()->gender)
            ->toBe(Gender::PreferNotToSay->value);

        // Invalid gender is rejected cleanly.
        $invalidResponse = json_decode((string) $tool->handle(new AiRequest([
            'action' => 'create',
            'first_name' => 'Invalid',
            'last_name' => 'Gender',
            'email' => 'ai.invalid@example.com',
            'course_code' => 'BSIT',
            'birth_date' => '2004-05-10',
            'gender' => 'alien',
        ])), true);

        expect($invalidResponse['error'] ?? false)->toBeTrue()
            ->and($invalidResponse['message'])->toContain('male, female, other, prefer_not_to_say')
            ->and(Student::query()->where('email', 'ai.invalid@example.com')->exists())->toBeFalse();
    });

    it('normalizes gender on update, preserves existing when omitted or blank, and rejects invalid values', function (): void {
        $this->actingAs($this->admin);
        $tool = new AiManageStudentTool;

        $student = Student::factory()->create([
            'school_id' => $this->school->id,
            'institution_id' => $this->school->id,
            'course_id' => $this->course->id,
            'gender' => 'female',
        ]);

        // Omitted gender preserves existing value.
        $preserveOmitted = json_decode((string) $tool->handle(new AiRequest([
            'action' => 'update',
            'student_id' => (string) $student->id,
            'first_name' => 'UpdatedName',
        ])), true);
        expect($preserveOmitted['success'] ?? false)->toBeTrue()
            ->and($student->refresh()->gender)->toBe('female');

        // Blank gender preserves existing value.
        $preserveBlank = json_decode((string) $tool->handle(new AiRequest([
            'action' => 'update',
            'student_id' => (string) $student->id,
            'last_name' => 'UpdatedLast',
            'gender' => '   ',
        ])), true);
        expect($preserveBlank['success'] ?? false)->toBeTrue()
            ->and($student->refresh()->gender)->toBe('female');

        // Legacy title-case updates to canonical lowercase.
        $updateLegacy = json_decode((string) $tool->handle(new AiRequest([
            'action' => 'update',
            'student_id' => (string) $student->id,
            'gender' => 'Male',
        ])), true);
        expect($updateLegacy['success'] ?? false)->toBeTrue()
            ->and($student->refresh()->gender)->toBe('male');

        // Variant prefer_not_to_say updates to canonical value.
        $updatePns = json_decode((string) $tool->handle(new AiRequest([
            'action' => 'update',
            'student_id' => (string) $student->id,
            'gender' => 'Prefer not to say',
        ])), true);
        expect($updatePns['success'] ?? false)->toBeTrue()
            ->and($student->refresh()->gender)->toBe('prefer_not_to_say');

        // Invalid gender returns error JSON without mutating stored value.
        $invalid = json_decode((string) $tool->handle(new AiRequest([
            'action' => 'update',
            'student_id' => (string) $student->id,
            'gender' => 'not_valid',
        ])), true);
        expect($invalid['error'] ?? false)->toBeTrue()
            ->and($invalid['message'])->toContain('male, female, other, prefer_not_to_say')
            ->and($student->refresh()->gender)->toBe('prefer_not_to_say');
    });

    it('normalizes gender per-row in batch_upsert and isolates invalid rows without failing valid rows', function (): void {
        $this->actingAs($this->admin);
        $tool = new AiManageStudentTool;

        $existingPreserve = Student::factory()->create([
            'school_id' => $this->school->id,
            'institution_id' => $this->school->id,
            'course_id' => $this->course->id,
            'email' => 'batch.preserve@example.com',
            'gender' => 'female',
        ]);

        $existingUpdate = Student::factory()->create([
            'school_id' => $this->school->id,
            'institution_id' => $this->school->id,
            'course_id' => $this->course->id,
            'email' => 'batch.update@example.com',
            'gender' => 'male',
        ]);

        $response = json_decode((string) $tool->handle(new AiRequest([
            'action' => 'batch_upsert',
            'students' => [
                [
                    'first_name' => 'New',
                    'last_name' => 'Legacy',
                    'email' => 'batch.new.legacy@example.com',
                    'course_code' => 'BSIT',
                    'birth_date' => '2004-05-10',
                    'gender' => 'Female',
                ],
                [
                    'first_name' => 'New',
                    'last_name' => 'Omitted',
                    'email' => 'batch.new.omitted@example.com',
                    'course_code' => 'BSIT',
                    'birth_date' => '2004-05-10',
                ],
                [
                    'first_name' => 'Existing',
                    'last_name' => 'Preserve',
                    'email' => 'batch.preserve@example.com',
                    'gender' => '   ',
                ],
                [
                    'first_name' => 'Existing',
                    'last_name' => 'Update',
                    'email' => 'batch.update@example.com',
                    'gender' => 'prefer-not-to-say',
                ],
                [
                    'first_name' => 'Bad',
                    'last_name' => 'Row',
                    'email' => 'batch.invalid@example.com',
                    'course_code' => 'BSIT',
                    'birth_date' => '2004-05-10',
                    'gender' => 'mystery',
                ],
                [
                    'first_name' => 'NonString',
                    'last_name' => 'Row',
                    'email' => 'batch.nonstring@example.com',
                    'course_code' => 'BSIT',
                    'birth_date' => '2004-05-10',
                    'gender' => 123,
                ],
                [
                    'first_name' => 'TooLong',
                    'last_name' => 'Row',
                    'email' => 'batch.toolong@example.com',
                    'course_code' => 'BSIT',
                    'birth_date' => '2004-05-10',
                    'gender' => str_repeat('a', 40),
                ],
            ],
        ])), true);

        expect($response['success'] ?? false)->toBeTrue()
            ->and($response['created_count'])->toBe(2)
            ->and($response['updated_count'])->toBe(2)
            ->and($response['errors'])->toHaveCount(3)
            ->and($response['errors'][0])->toContain('Bad Row')
            ->and($response['errors'][0])->toContain('male, female, other, prefer_not_to_say')
            ->and($response['errors'][1])->toContain('NonString Row')
            ->and($response['errors'][2])->toContain('TooLong Row');

        expect(Student::query()->where('email', 'batch.new.legacy@example.com')->firstOrFail()->gender)->toBe('female')
            ->and(Student::query()->where('email', 'batch.new.omitted@example.com')->firstOrFail()->gender)->toBe('prefer_not_to_say')
            ->and($existingPreserve->refresh()->gender)->toBe('female')
            ->and($existingUpdate->refresh()->gender)->toBe('prefer_not_to_say')
            ->and(Student::query()->where('email', 'batch.invalid@example.com')->exists())->toBeFalse()
            ->and(Student::query()->where('email', 'batch.nonstring@example.com')->exists())->toBeFalse()
            ->and(Student::query()->where('email', 'batch.toolong@example.com')->exists())->toBeFalse();
    });
});

describe('MCP ManageStudentTool gender normalization', function (): void {
    it('advertises canonical Gender::values() in top-level and batch schemas', function (): void {
        $tool = new McpManageStudentTool;
        $schema = $tool->schema(new JsonSchemaTypeFactory);

        $topLevel = $schema['gender']->toArray();
        $batchRow = $schema['students']->toArray()['items']['properties']['gender'];

        expect($topLevel['enum'])->toBe(Gender::values())
            ->and($batchRow['enum'])->toBe(Gender::values());
    });

    it('normalizes gender across MCP create, update, and batch_upsert', function (): void {
        // 1. Create with legacy Male
        $createMale = KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
            'action' => 'create',
            'first_name' => 'Mcp',
            'last_name' => 'Male',
            'email' => 'mcp.male@example.com',
            'course_code' => 'BSIT',
            'birth_date' => '2004-05-10',
            'gender' => 'Male',
        ]);
        $createMale->assertOk()->assertStructuredContent(fn ($json) => $json->where('success', true)->etc());
        $maleStudent = Student::query()->where('email', 'mcp.male@example.com')->firstOrFail();
        expect($maleStudent->gender)->toBe('male');

        // 2. Create with prefer-not-to-say
        $createPns = KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
            'action' => 'create',
            'first_name' => 'Mcp',
            'last_name' => 'Hyphen',
            'email' => 'mcp.pns@example.com',
            'course_code' => 'BSIT',
            'birth_date' => '2004-05-10',
            'gender' => 'prefer-not-to-say',
        ]);
        $createPns->assertOk()->assertStructuredContent(fn ($json) => $json->where('success', true)->etc());
        expect(Student::query()->where('email', 'mcp.pns@example.com')->firstOrFail()->gender)->toBe('prefer_not_to_say');

        // 3. Create with omitted gender -> prefer_not_to_say
        $createOmitted = KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
            'action' => 'create',
            'first_name' => 'Mcp',
            'last_name' => 'Omitted',
            'email' => 'mcp.omitted@example.com',
            'course_code' => 'BSIT',
            'birth_date' => '2004-05-10',
        ]);
        $createOmitted->assertOk()->assertStructuredContent(fn ($json) => $json->where('success', true)->etc());
        expect(Student::query()->where('email', 'mcp.omitted@example.com')->firstOrFail()->gender)->toBe('prefer_not_to_say');

        // 4. Create with invalid gender -> rejected
        $createInvalid = KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
            'action' => 'create',
            'first_name' => 'Mcp',
            'last_name' => 'Invalid',
            'email' => 'mcp.invalid@example.com',
            'course_code' => 'BSIT',
            'birth_date' => '2004-05-10',
            'gender' => 'invalid_choice',
        ]);
        $createInvalid->assertOk()->assertStructuredContent(fn ($json) => $json->where('error', true)->etc());
        expect(Student::query()->where('email', 'mcp.invalid@example.com')->exists())->toBeFalse();

        // 5. Update with Prefer not to say, preserve on omitted/blank, reject invalid
        $updatePns = KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
            'action' => 'update',
            'student_id' => (string) $maleStudent->id,
            'gender' => 'Prefer not to say',
        ]);
        $updatePns->assertOk()->assertStructuredContent(fn ($json) => $json->where('success', true)->etc());
        expect($maleStudent->refresh()->gender)->toBe('prefer_not_to_say');

        $updateOmitted = KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
            'action' => 'update',
            'student_id' => (string) $maleStudent->id,
            'first_name' => 'McpUpdated',
        ]);
        $updateOmitted->assertOk()->assertStructuredContent(fn ($json) => $json->where('success', true)->etc());
        expect($maleStudent->refresh()->gender)->toBe('prefer_not_to_say');

        $updateInvalid = KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
            'action' => 'update',
            'student_id' => (string) $maleStudent->id,
            'gender' => 'bogus',
        ]);
        $updateInvalid->assertOk()->assertStructuredContent(fn ($json) => $json->where('error', true)->etc());
        expect($maleStudent->refresh()->gender)->toBe('prefer_not_to_say');

        // 6. Batch upsert: creates, updates, omitted create vs update, invalid isolation
        $batch = KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
            'action' => 'batch_upsert',
            'students' => [
                [
                    'first_name' => 'Batch',
                    'last_name' => 'One',
                    'email' => 'mcp.batch.1@example.com',
                    'course_code' => 'BSIT',
                    'birth_date' => '2004-05-10',
                    'gender' => 'F',
                ],
                [
                    'first_name' => 'Batch',
                    'last_name' => 'Two',
                    'email' => 'mcp.batch.2@example.com',
                    'course_code' => 'BSIT',
                    'birth_date' => '2004-05-10',
                    'gender' => 'Prefer not to say',
                ],
                [
                    'first_name' => 'Batch',
                    'last_name' => 'Omitted',
                    'email' => 'mcp.batch.3@example.com',
                    'course_code' => 'BSIT',
                    'birth_date' => '2004-05-10',
                ],
                [
                    'student_id' => (string) $maleStudent->id,
                    'last_name' => 'PreservedGender',
                    'gender' => '  ',
                ],
                [
                    'first_name' => 'Batch',
                    'last_name' => 'Invalid',
                    'email' => 'mcp.batch.invalid@example.com',
                    'course_code' => 'BSIT',
                    'birth_date' => '2004-05-10',
                    'gender' => 'not_real',
                ],
                [
                    'first_name' => 'Batch',
                    'last_name' => 'NonString',
                    'email' => 'mcp.batch.nonstring@example.com',
                    'course_code' => 'BSIT',
                    'birth_date' => '2004-05-10',
                    'gender' => 123,
                ],
                [
                    'first_name' => 'Batch',
                    'last_name' => 'TooLong',
                    'email' => 'mcp.batch.toolong@example.com',
                    'course_code' => 'BSIT',
                    'birth_date' => '2004-05-10',
                    'gender' => str_repeat('x', 40),
                ],
            ],
        ]);

        $batch->assertOk()->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('status', 'partial')
                ->where('created_count', 3)
                ->where('updated_count', 1)
                ->where('error_count', 3)
                ->etc();
        });

        expect(Student::query()->where('email', 'mcp.batch.1@example.com')->firstOrFail()->gender)->toBe('female')
            ->and(Student::query()->where('email', 'mcp.batch.2@example.com')->firstOrFail()->gender)->toBe('prefer_not_to_say')
            ->and(Student::query()->where('email', 'mcp.batch.3@example.com')->firstOrFail()->gender)->toBe('prefer_not_to_say')
            ->and($maleStudent->refresh()->gender)->toBe('prefer_not_to_say')
            ->and(Student::query()->where('email', 'mcp.batch.invalid@example.com')->exists())->toBeFalse()
            ->and(Student::query()->where('email', 'mcp.batch.nonstring@example.com')->exists())->toBeFalse()
            ->and(Student::query()->where('email', 'mcp.batch.toolong@example.com')->exists())->toBeFalse();
    });
});

describe('StatAggregates canonical gender counting', function (): void {
    it('classifies raw legacy title-case gender as unspecified while AI and MCP normalized records land in canonical buckets', function (): void {
        $aggregates = new StatAggregates;

        // First prove the case-sensitive DB behavior with raw legacy 'Male'.
        $rawLegacy = Student::factory()->create([
            'school_id' => $this->school->id,
            'institution_id' => $this->school->id,
            'course_id' => $this->course->id,
            'gender' => 'Male',
        ]);

        $rawStats = $aggregates->studentStats();
        expect((int) $rawStats->gender_male)->toBe(0)
            ->and((int) $rawStats->gender_unspecified)->toBe(1);

        $rawLegacy->forceDelete();

        // Now write records via AI and MCP tools using legacy and variant gender inputs.
        $this->actingAs($this->admin);
        $aiTool = new AiManageStudentTool;

        $aiTool->handle(new AiRequest([
            'action' => 'create',
            'first_name' => 'Ai',
            'last_name' => 'Male',
            'email' => 'stats.ai.male@example.com',
            'course_code' => 'BSIT',
            'birth_date' => '2004-05-10',
            'gender' => 'Male',
        ]));

        $aiTool->handle(new AiRequest([
            'action' => 'create',
            'first_name' => 'Ai',
            'last_name' => 'Other',
            'email' => 'stats.ai.other@example.com',
            'course_code' => 'BSIT',
            'birth_date' => '2004-05-10',
            'gender' => 'Other',
        ]));

        KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
            'action' => 'create',
            'first_name' => 'Mcp',
            'last_name' => 'Female',
            'email' => 'stats.mcp.female@example.com',
            'course_code' => 'BSIT',
            'birth_date' => '2004-05-10',
            'gender' => 'Female',
        ])->assertOk();

        KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
            'action' => 'create',
            'first_name' => 'Mcp',
            'last_name' => 'PreferNot',
            'email' => 'stats.mcp.pns@example.com',
            'course_code' => 'BSIT',
            'birth_date' => '2004-05-10',
            'gender' => 'Prefer not to say',
        ])->assertOk();

        $stats = $aggregates->studentStats();
        expect((int) $stats->gender_male)->toBe(1)
            ->and((int) $stats->gender_female)->toBe(1)
            ->and((int) $stats->gender_other)->toBe(1)
            ->and((int) $stats->gender_prefer_not_to_say)->toBe(1)
            ->and((int) $stats->gender_unspecified)->toBe(0);

        expect($aggregates->genderDistribution($stats))->toBe([
            ['gender' => 'Male', 'count' => 1],
            ['gender' => 'Female', 'count' => 1],
            ['gender' => 'Other', 'count' => 1],
            ['gender' => 'Prefer not to say', 'count' => 1],
            ['gender' => 'Unspecified', 'count' => 0],
        ]);
    });
});

describe('student gender normalization migration', function (): void {
    it('normalizes legacy values idempotently, preserves unknown and blank values, and aligns StatAggregates', function (): void {
        $rows = [
            'legacy_male' => 'Male',
            'legacy_female' => 'Female',
            'legacy_other' => 'Other',
            'short_m' => 'M',
            'short_f' => ' f ',
            'pns_space' => 'Prefer not to say',
            'pns_hyphen' => 'prefer-not-to-say',
            'already_canonical' => 'female',
            'custom_unknown' => 'non_binary',
            'blank_string' => '',
            'whitespace_only' => '   ',
        ];

        $ids = [];
        foreach ($rows as $key => $rawGender) {
            $student = Student::factory()->create([
                'school_id' => $this->school->id,
                'institution_id' => $this->school->id,
                'course_id' => $this->course->id,
                'gender' => 'male',
            ]);
            // Write raw value directly via DB to simulate pre-fix production rows.
            DB::table('students')->where('id', $student->id)->update(['gender' => $rawGender]);
            $ids[$key] = $student->id;
        }

        $migration = require database_path('migrations/2026_12_24_000001_normalize_student_gender_values.php');
        $migration->up();

        $fetch = fn (string $key): ?string => DB::table('students')->where('id', $ids[$key])->value('gender');

        expect($fetch('legacy_male'))->toBe('male')
            ->and($fetch('legacy_female'))->toBe('female')
            ->and($fetch('legacy_other'))->toBe('other')
            ->and($fetch('short_m'))->toBe('male')
            ->and($fetch('short_f'))->toBe('female')
            ->and($fetch('pns_space'))->toBe('prefer_not_to_say')
            ->and($fetch('pns_hyphen'))->toBe('prefer_not_to_say')
            ->and($fetch('already_canonical'))->toBe('female')
            ->and($fetch('custom_unknown'))->toBe('non_binary')
            ->and($fetch('blank_string'))->toBe('')
            ->and($fetch('whitespace_only'))->toBe('   ');

        // Re-running up() and down() is idempotent and preserves all values.
        $migration->up();
        $migration->down();

        expect($fetch('legacy_male'))->toBe('male')
            ->and($fetch('custom_unknown'))->toBe('non_binary')
            ->and($fetch('blank_string'))->toBe('')
            ->and($fetch('whitespace_only'))->toBe('   ');

        $aggregates = new StatAggregates;
        $stats = $aggregates->studentStats();

        expect((int) $stats->gender_male)->toBe(2)
            ->and((int) $stats->gender_female)->toBe(3)
            ->and((int) $stats->gender_other)->toBe(1)
            ->and((int) $stats->gender_prefer_not_to_say)->toBe(2)
            ->and((int) $stats->gender_unspecified)->toBe(3);

        expect($aggregates->genderDistribution($stats))->toBe([
            ['gender' => 'Male', 'count' => 2],
            ['gender' => 'Female', 'count' => 3],
            ['gender' => 'Other', 'count' => 1],
            ['gender' => 'Prefer not to say', 'count' => 2],
            ['gender' => 'Unspecified', 'count' => 3],
        ]);
    });

    it('normalizes late legacy writes via the repeatable students:normalize-gender command', function (): void {
        $student = Student::factory()->create([
            'school_id' => $this->school->id,
            'institution_id' => $this->school->id,
            'course_id' => $this->course->id,
            'gender' => 'male',
        ]);
        DB::table('students')->where('id', $student->id)->update(['gender' => 'Male']);

        $this->artisan('students:normalize-gender', ['--dry-run' => true])->assertSuccessful();
        expect(DB::table('students')->where('id', $student->id)->value('gender'))->toBe('Male');

        $this->artisan('students:normalize-gender')->assertSuccessful();
        expect(DB::table('students')->where('id', $student->id)->value('gender'))->toBe('male');
    });
});
