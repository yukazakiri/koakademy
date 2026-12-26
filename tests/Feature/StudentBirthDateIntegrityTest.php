<?php

declare(strict_types=1);

use App\Ai\Tools\ManageStudentTool as AiManageStudentTool;
use App\Enums\UserRole;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\ManageStudentTool as McpManageStudentTool;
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
use Carbon\Carbon;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Tools\Request as AiRequest;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    Config::set('activitylog.enabled', false);
    Config::set('api.mcp.enabled', true);
    Config::set('api.mcp.write_enabled', true);
    Config::set('ai.mcp.allow_non_destructive_auto_approve', true);
    session(['ai_auto_approve_actions' => true]);

    $this->school = School::factory()->create(['name' => 'Birth Date Test School', 'code' => 'BDT']);

    GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'Birth Date Integrity School',
    ]);

    $department = Department::factory()->create(['school_id' => $this->school->id, 'code' => 'CCS']);
    $this->course = Course::factory()->create([
        'school_id' => $this->school->id,
        'department_id' => $department->id,
        'code' => 'BSCS',
    ]);

    app(TenantContext::class)->setCurrentSchool($this->school);

    $studentConfig = app(StudentConfigurationService::class);
    $cfg = $studentConfig->get($this->school->id);
    $cfg['enabled_types'] = ['college'];
    $studentConfig->update($cfg, $this->school->id);

    foreach (['View:Student', 'Create:Student', 'Update:Student'] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);
    $this->admin->givePermissionTo(['View:Student', 'Create:Student', 'Update:Student']);
    $this->actingAs($this->admin);
});

it('advertises birth_date consistently in both AI and MCP single and batch schemas', function (): void {
    $factory = new JsonSchemaTypeFactory;

    $aiSchema = (new AiManageStudentTool)->schema($factory);
    $mcpSchema = (new McpManageStudentTool)->schema($factory);

    expect($aiSchema)->toHaveKey('birth_date')
        ->and($aiSchema)->toHaveKey('students')
        ->and($mcpSchema)->toHaveKey('birth_date')
        ->and($mcpSchema)->toHaveKey('students');

    $aiBirthDate = $aiSchema['birth_date']->toArray();
    $mcpBirthDate = $mcpSchema['birth_date']->toArray();
    $aiStudents = $aiSchema['students']->toArray();
    $mcpStudents = $mcpSchema['students']->toArray();

    expect($aiBirthDate['description'] ?? '')->toContain('YYYY-MM-DD')
        ->and(mb_strtolower((string) ($aiBirthDate['description'] ?? '')))->toContain('required')
        ->and($mcpBirthDate['description'] ?? '')->toContain('YYYY-MM-DD')
        ->and(mb_strtolower((string) ($mcpBirthDate['description'] ?? '')))->toContain('required')
        ->and($aiStudents['items']['properties'] ?? [])->toHaveKey('birth_date')
        ->and($mcpStudents['items']['properties'] ?? [])->toHaveKey('birth_date');
});

it('rejects omitted or invalid birth_date on AI single create without burning student ID sequences', function (mixed $invalidBirthDate): void {
    $sequenceBefore = app(IdentifierGenerator::class)->sequenceFor(IdentifierGenerator::Student, lock: false, schoolId: $this->school->id)->next_number;

    $payload = [
        'action' => 'create',
        'first_name' => 'NoBirth',
        'last_name' => 'Date',
        'email' => 'nobirth.ai@example.com',
        'course_code' => $this->course->code,
    ];

    if ($invalidBirthDate !== '__OMIT__') {
        $payload['birth_date'] = $invalidBirthDate;
    }

    expect(fn () => (new AiManageStudentTool)->handle(new AiRequest($payload)))
        ->toThrow(Illuminate\Validation\ValidationException::class);

    expect(Student::withoutSchoolScope()->where('email', 'nobirth.ai@example.com')->exists())->toBeFalse()
        ->and(IdSequence::query()->where('scope', 'school:'.$this->school->id)->where('key', IdentifierGenerator::Student)->value('next_number'))
        ->toBe($sequenceBefore);
})->with([
    'omitted' => ['__OMIT__'],
    'empty string' => [''],
    'today' => [fn () => now()->toDateString()],
    'future date' => [fn () => now()->addDay()->toDateString()],
]);

it('rejects omitted or invalid birth_date on MCP single create without burning student ID sequences', function (mixed $invalidBirthDate): void {
    $sequenceBefore = app(IdentifierGenerator::class)->sequenceFor(IdentifierGenerator::Student, lock: false, schoolId: $this->school->id)->next_number;

    $payload = [
        'action' => 'create',
        'first_name' => 'NoBirth',
        'last_name' => 'Mcp',
        'email' => 'nobirth.mcp@example.com',
        'course_code' => $this->course->code,
    ];

    if ($invalidBirthDate !== '__OMIT__') {
        $payload['birth_date'] = $invalidBirthDate;
    }

    $response = KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, $payload);
    $response->assertHasErrors();

    expect(Student::withoutSchoolScope()->where('email', 'nobirth.mcp@example.com')->exists())->toBeFalse()
        ->and(IdSequence::query()->where('scope', 'school:'.$this->school->id)->where('key', IdentifierGenerator::Student)->value('next_number'))
        ->toBe($sequenceBefore);
})->with([
    'omitted' => ['__OMIT__'],
    'empty string' => [''],
    'today' => [fn () => now()->toDateString()],
    'future date' => [fn () => now()->addDay()->toDateString()],
]);

it('persists supplied birth_date and exact age on AI and MCP create and preserves or updates on update', function (): void {
    $suppliedDob = '2003-04-12';
    $expectedAge = Carbon::parse($suppliedDob)->age;

    $aiCreate = json_decode((string) (new AiManageStudentTool)->handle(new AiRequest([
        'action' => 'create',
        'first_name' => 'Clara',
        'last_name' => 'Barton',
        'email' => 'clara.barton@example.com',
        'course_code' => $this->course->code,
        'birth_date' => $suppliedDob,
    ])), true);

    expect($aiCreate['success'] ?? false)->toBeTrue()
        ->and($aiCreate['student']['birth_date'] ?? null)->toBe($suppliedDob)
        ->and($aiCreate['student']['age'] ?? null)->toBe($expectedAge);

    $clara = Student::withoutSchoolScope()->where('email', 'clara.barton@example.com')->firstOrFail();
    expect($clara->birth_date->format('Y-m-d'))->toBe($suppliedDob)
        ->and($clara->age)->toBe($expectedAge);

    // AI update omitting birth_date preserves existing birth_date & age
    $aiUpdatePreserve = json_decode((string) (new AiManageStudentTool)->handle(new AiRequest([
        'action' => 'update',
        'student_id' => $clara->student_id,
        'academic_year' => 2,
    ])), true);

    $clara->refresh();
    expect($aiUpdatePreserve['success'] ?? false)->toBeTrue()
        ->and($aiUpdatePreserve['student']['birth_date'] ?? null)->toBe($suppliedDob)
        ->and($clara->birth_date->format('Y-m-d'))->toBe($suppliedDob)
        ->and($clara->age)->toBe($expectedAge);

    // AI update supplying new birth_date updates both birth_date & age
    $updatedDob = '2002-02-20';
    $updatedAge = Carbon::parse($updatedDob)->age;
    $aiUpdateChange = json_decode((string) (new AiManageStudentTool)->handle(new AiRequest([
        'action' => 'update',
        'student_id' => $clara->student_id,
        'birth_date' => $updatedDob,
    ])), true);

    $clara->refresh();
    expect($aiUpdateChange['success'] ?? false)->toBeTrue()
        ->and($aiUpdateChange['student']['birth_date'] ?? null)->toBe($updatedDob)
        ->and($clara->birth_date->format('Y-m-d'))->toBe($updatedDob)
        ->and($clara->age)->toBe($updatedAge);

    // MCP single create + update preserve + update change
    $mcpCreateResp = KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
        'action' => 'create',
        'first_name' => 'Alan',
        'last_name' => 'Turing',
        'email' => 'alan.turing@example.com',
        'course_code' => $this->course->code,
        'birth_date' => '2001-06-23',
    ]);
    $mcpCreateResp->assertOk();

    $alan = Student::withoutSchoolScope()->where('email', 'alan.turing@example.com')->firstOrFail();
    expect($alan->birth_date->format('Y-m-d'))->toBe('2001-06-23')
        ->and($alan->age)->toBe(Carbon::parse('2001-06-23')->age);

    $mcpUpdatePreserve = KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
        'action' => 'update',
        'student_id' => $alan->student_id,
        'academic_year' => 3,
    ]);
    $mcpUpdatePreserve->assertOk();

    $alan->refresh();
    expect($alan->birth_date->format('Y-m-d'))->toBe('2001-06-23')
        ->and($alan->age)->toBe(Carbon::parse('2001-06-23')->age);

    $mcpUpdateChange = KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
        'action' => 'update',
        'student_id' => $alan->student_id,
        'birth_date' => '2000-11-05',
    ]);
    $mcpUpdateChange->assertOk();

    $alan->refresh();
    expect($alan->birth_date->format('Y-m-d'))->toBe('2000-11-05')
        ->and($alan->age)->toBe(Carbon::parse('2000-11-05')->age);
});

it('handles mixed batch_upsert cleanly in AI tool without fabricating birth dates or burning IDs', function (): void {
    $existingKeep = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'student_id' => '2026-0201',
        'first_name' => 'Keep',
        'last_name' => 'Dob',
        'email' => 'keep.dob@example.com',
        'birth_date' => '2001-09-15',
        'age' => Carbon::parse('2001-09-15')->age,
    ]);

    $existingChange = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'student_id' => '2026-0202',
        'first_name' => 'Change',
        'last_name' => 'Dob',
        'email' => 'change.dob@example.com',
        'birth_date' => '2001-01-10',
        'age' => Carbon::parse('2001-01-10')->age,
    ]);

    $sequenceBefore = app(IdentifierGenerator::class)->sequenceFor(IdentifierGenerator::Student, lock: false, schoolId: $this->school->id)->next_number;

    $result = json_decode((string) (new AiManageStudentTool)->handle(new AiRequest([
        'action' => 'batch_upsert',
        'students' => [
            [
                'student_id' => $existingKeep->student_id,
                'first_name' => 'Keep',
                'last_name' => 'Dob',
                'email' => 'keep.dob@example.com',
                'academic_year' => 2,
            ],
            [
                'student_id' => $existingChange->student_id,
                'first_name' => 'Change',
                'last_name' => 'Dob',
                'email' => 'change.dob@example.com',
                'birth_date' => '2002-08-19',
            ],
            [
                'first_name' => 'Valid',
                'last_name' => 'New',
                'email' => 'valid.new.ai@example.com',
                'course_code' => $this->course->code,
                'birth_date' => '2004-03-11',
            ],
            [
                'first_name' => 'Missing',
                'last_name' => 'Dob',
                'email' => 'missing.dob.ai@example.com',
                'course_code' => $this->course->code,
            ],
        ],
    ])), true);

    expect($result['success'] ?? false)->toBeTrue()
        ->and($result['created_count'] ?? null)->toBe(1)
        ->and($result['updated_count'] ?? null)->toBe(2)
        ->and($result['error_count'] ?? null)->toBe(1);

    $existingKeep->refresh();
    $existingChange->refresh();
    $validNew = Student::withoutSchoolScope()->where('email', 'valid.new.ai@example.com')->firstOrFail();

    expect($existingKeep->birth_date->format('Y-m-d'))->toBe('2001-09-15')
        ->and($existingChange->birth_date->format('Y-m-d'))->toBe('2002-08-19')
        ->and($existingChange->age)->toBe(Carbon::parse('2002-08-19')->age)
        ->and($validNew->birth_date->format('Y-m-d'))->toBe('2004-03-11')
        ->and($validNew->age)->toBe(Carbon::parse('2004-03-11')->age)
        ->and(Student::withoutSchoolScope()->where('email', 'missing.dob.ai@example.com')->exists())->toBeFalse()
        ->and(IdSequence::query()->where('scope', 'school:'.$this->school->id)->where('key', IdentifierGenerator::Student)->value('next_number'))
        ->toBe($sequenceBefore + 1);

    // All-failed batch reports failure instead of false success
    $allFailed = json_decode((string) (new AiManageStudentTool)->handle(new AiRequest([
        'action' => 'batch_upsert',
        'students' => [
            [
                'first_name' => 'Only',
                'last_name' => 'Missing',
                'email' => 'only.missing.ai@example.com',
                'course_code' => $this->course->code,
            ],
        ],
    ])), true);

    expect($allFailed['success'] ?? true)->toBeFalse()
        ->and($allFailed['error'] ?? false)->toBeTrue()
        ->and(Student::withoutSchoolScope()->where('email', 'only.missing.ai@example.com')->exists())->toBeFalse();
});

it('handles mixed batch_upsert and preview cleanly in MCP tool without fabricating birth dates', function (): void {
    $existingKeep = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'student_id' => '2026-0301',
        'first_name' => 'McpKeep',
        'last_name' => 'Dob',
        'email' => 'mcp.keep@example.com',
        'birth_date' => '2000-07-04',
        'age' => Carbon::parse('2000-07-04')->age,
    ]);

    $studentsPayload = [
        ['student_id' => $existingKeep->student_id, 'academic_year' => 3],
        [
            'first_name' => 'McpValid',
            'last_name' => 'Student',
            'email' => 'mcp.valid@example.com',
            'course_code' => $this->course->code,
            'birth_date' => '2004-10-02',
        ],
        [
            'first_name' => 'McpMissing',
            'last_name' => 'Dob',
            'email' => 'mcp.missing@example.com',
            'course_code' => $this->course->code,
        ],
    ];

    // Preview also flags missing birth_date on create
    $previewResp = KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
        'action' => 'batch_upsert',
        'preview' => true,
        'students' => $studentsPayload,
    ]);
    $previewResp->assertOk();
    $previewResp->assertSee('mcp.valid@example.com');
    $previewResp->assertSee('birth_date');
    expect(Student::withoutSchoolScope()->where('email', 'mcp.valid@example.com')->exists())->toBeFalse();

    // Live execution creates only valid row, preserves existing DOB, and rejects missing DOB
    $liveResp = KoAkademyServer::actingAs($this->admin)->tool(McpManageStudentTool::class, [
        'action' => 'batch_upsert',
        'students' => $studentsPayload,
    ]);
    $liveResp->assertOk();

    $existingKeep->refresh();
    $mcpValid = Student::withoutSchoolScope()->where('email', 'mcp.valid@example.com')->firstOrFail();

    expect($existingKeep->birth_date->format('Y-m-d'))->toBe('2000-07-04')
        ->and($mcpValid->birth_date->format('Y-m-d'))->toBe('2004-10-02')
        ->and($mcpValid->age)->toBe(Carbon::parse('2004-10-02')->age)
        ->and(Student::withoutSchoolScope()->where('email', 'mcp.missing@example.com')->exists())->toBeFalse();
});

it('audits suspected fabricated birth dates read-only without mutating any student record', function (): void {
    $createdAt = Carbon::parse('2026-06-15 10:00:00');
    $suspectedDob = $createdAt->copy()->subYears(18)->format('Y-m-d');

    $suspected = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'first_name' => 'Suspected',
        'last_name' => 'Record',
        'email' => 'suspected@example.com',
        'birth_date' => $suspectedDob,
        'age' => 18,
    ]);
    DB::table('students')->where('id', $suspected->id)->update(['created_at' => $createdAt]);

    $ordinary = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'first_name' => 'Ordinary',
        'last_name' => 'Student',
        'email' => 'ordinary@example.com',
        'birth_date' => '2003-01-20',
        'age' => 23,
    ]);
    DB::table('students')->where('id', $ordinary->id)->update(['created_at' => $createdAt]);

    $exitCode = Artisan::call('students:audit-fabricated-birth-dates', [
        '--school' => (string) $this->school->id,
        '--json' => true,
    ]);

    expect($exitCode)->toBe(0);

    $report = json_decode(Artisan::output(), true);
    expect($report['read_only'] ?? false)->toBeTrue()
        ->and($report['scanned_count'] ?? null)->toBe(2)
        ->and($report['candidate_count'] ?? null)->toBe(1)
        ->and($report['candidates'][0]['id'] ?? null)->toBe($suspected->id)
        ->and($report['candidates'][0]['birth_date'] ?? null)->toBe($suspectedDob);

    // Verify neither record was mutated
    $suspected->refresh();
    $ordinary->refresh();
    expect($suspected->birth_date->format('Y-m-d'))->toBe($suspectedDob)
        ->and($suspected->age)->toBe(18)
        ->and($ordinary->birth_date->format('Y-m-d'))->toBe('2003-01-20')
        ->and($ordinary->age)->toBe(23);
});
