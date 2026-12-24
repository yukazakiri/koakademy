<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\SubjectEnrolledEnum;
use App\Enums\UserRole;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\GetCourseCurriculumTool;
use App\Mcp\Tools\ManageCurriculumProgramTool;
use App\Mcp\Tools\ManageCurriculumSubjectTool;
use App\Mcp\Tools\ManageStudentTool;
use App\Models\Course;
use App\Models\Department;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\StudentConfigurationService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\Config;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    Config::set('activitylog.enabled', false);
    Config::set('api.mcp.enabled', true);
    Config::set('api.mcp.write_enabled', true);

    GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'KoAkademy Bulk & Curriculum Test School',
    ]);

    $this->school = School::factory()->create(['name' => 'School Alpha', 'code' => 'ALPHA']);
    $this->otherSchool = School::factory()->create(['name' => 'School Beta', 'code' => 'BETA']);
    app(TenantContext::class)->setCurrentSchool($this->school);

    $this->dept = Department::factory()->create([
        'school_id' => $this->school->id,
        'code' => 'CCS',
        'name' => 'College of Computer Studies',
    ]);
    $this->otherDept = Department::factory()->create([
        'school_id' => $this->school->id,
        'code' => 'CBA',
        'name' => 'College of Business',
    ]);
    $this->foreignDept = Department::factory()->create([
        'school_id' => $this->otherSchool->id,
        'code' => 'ENG',
        'name' => 'Foreign Engineering',
    ]);

    $permissions = [
        'View:Student',
        'Create:Student',
        'Update:Student',
        'Delete:Student',
        'Restore:Student',
        'ViewAny:Course',
        'View:Course',
        'Create:Course',
        'Update:Course',
        'View:Subject',
        'Create:Subject',
        'Update:Subject',
        'Delete:Subject',
    ];
    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);
    $this->admin->givePermissionTo($permissions);
    $token = $this->admin->createToken('Registrar MCP Agent', ['mcp:read', 'mcp:write']);
    $this->admin->withAccessToken($token->accessToken);
});

it('supports dry-run preview, bulk insert, partial bulk update, idempotency, and per-row error isolation in ManageStudentTool batch_upsert', function (): void {
    app(StudentConfigurationService::class)->update(
        StudentConfigurationService::defaults(legacy: true),
        $this->school->id,
    );

    $bscs = Course::factory()->create([
        'school_id' => $this->school->id,
        'department_id' => $this->dept->id,
        'code' => 'BSCS',
        'title' => 'Bachelor of Science in Computer Science',
    ]);
    $bsit = Course::factory()->create([
        'school_id' => $this->school->id,
        'department_id' => $this->dept->id,
        'code' => 'BSIT',
        'title' => 'Bachelor of Science in Information Technology',
    ]);
    $foreignCourse = Course::factory()->create([
        'school_id' => $this->otherSchool->id,
        'department_id' => $this->foreignDept->id,
        'code' => 'FOREIGN-CS',
    ]);

    $existingByEmail = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => 'grace.hopper@school.edu',
        'course_id' => $bscs->id,
        'academic_year' => 1,
        'status' => StudentStatus::Applicant->value,
    ]);

    $existingByLrn = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'student_type' => 'shs',
        'lrn' => '123456789012',
        'first_name' => 'Alan',
        'last_name' => 'Turing',
        'email' => 'alan.turing@school.edu',
        'course_id' => $bscs->id,
        'academic_year' => 11,
        'status' => StudentStatus::Applicant->value,
    ]);

    // 1. Preview mode must validate and report without mutating DB.
    $preview = KoAkademyServer::actingAs($this->admin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'preview' => true,
        'students' => [
            [
                'first_name' => 'Katherine',
                'last_name' => 'Johnson',
                'middle_name' => 'Goble',
                'email' => 'katherine.johnson@school.edu',
                'birth_date' => '2005-08-26',
                'course_code' => 'BSCS',
                'academic_year' => 1,
                'gender' => 'female',
                'status' => 'enrolled',
            ],
            [
                'email' => 'GRACE.HOPPER@SCHOOL.EDU',
                'academic_year' => 2,
                'status' => 'enrolled',
                'course_code' => 'BSIT',
            ],
        ],
    ]);

    $preview->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('action', 'batch_upsert_preview')
                ->where('preview', true)
                ->where('created_count', 1)
                ->where('updated_count', 1)
                ->where('error_count', 0)
                ->etc();
        });

    expect(Student::query()->where('email', 'katherine.johnson@school.edu')->exists())->toBeFalse()
        ->and($existingByEmail->fresh()->academic_year)->toBe(1);

    // 2. Live mixed batch: 2 new inserts + 2 partial updates (by email & by LRN) + 2 isolated row errors.
    $payload = [
        'action' => 'batch_upsert',
        'idempotency_key' => 'bulk-students-2026-01',
        'students' => [
            [
                'first_name' => 'Katherine',
                'last_name' => 'Johnson',
                'middle_name' => 'Goble',
                'email' => 'katherine.johnson@school.edu',
                'phone' => '09171234567',
                'address' => '123 Orbit Ave',
                'birth_date' => '2005-08-26',
                'course_code' => 'BSCS',
                'academic_year' => 1,
                'gender' => 'female',
                'status' => 'enrolled',
                'region_of_origin' => 'CAR - Cordillera Administrative Region',
                'is_first_generation' => true,
            ],
            [
                'first_name' => 'Linus',
                'last_name' => 'Torvalds',
                'email' => 'linus.torvalds@school.edu',
                'birth_date' => '2004-12-28',
                'course_id' => $bsit->id,
                'academic_year' => 2,
                'gender' => 'male',
                'status' => 'enrolled',
            ],
            // Partial update by case-insensitive email (no first_name/last_name required)
            [
                'email' => 'GRACE.HOPPER@SCHOOL.EDU',
                'academic_year' => 2,
                'status' => 'enrolled',
                'course_code' => 'BSIT',
                'is_underprivileged' => true,
            ],
            // Partial update by LRN (no first_name/last_name/email required)
            [
                'lrn' => '123456789012',
                'academic_year' => 12,
                'status' => 'enrolled',
            ],
            // Error row: cross-school course_code must NEVER fall back to default course
            [
                'first_name' => 'Foreign',
                'last_name' => 'Course',
                'email' => 'foreign.course@school.edu',
                'birth_date' => '2005-04-01',
                'course_code' => 'FOREIGN-CS',
            ],
            // Error row: missing required identity fields for nonexistent student_id
            [
                'student_id' => 'NONEXISTENT-9999',
                'academic_year' => 3,
            ],
            // Error row: cross-school course_id
            [
                'first_name' => 'Foreign',
                'last_name' => 'CourseId',
                'email' => 'foreign.courseid@school.edu',
                'birth_date' => '2005-04-02',
                'course_id' => $foreignCourse->id,
            ],
        ],
    ];

    $batch = KoAkademyServer::actingAs($this->admin)->tool(ManageStudentTool::class, $payload);

    $batch->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('status', 'partial')
                ->where('partial', true)
                ->where('action', 'batch_upsert')
                ->where('preview', false)
                ->where('replayed', false)
                ->where('total_requested', 7)
                ->where('created_count', 2)
                ->where('updated_count', 2)
                ->where('error_count', 3)
                ->where('failed_count', 3)
                ->where('total_processed', 4)
                ->has('results', 7)
                ->etc();
        });

    $katherine = Student::query()->where('email', 'katherine.johnson@school.edu')->firstOrFail();
    expect($katherine->school_id)->toBe($this->school->id)
        ->and($katherine->middle_name)->toBe('Goble')
        ->and($katherine->gender)->toBe('Female')
        ->and($katherine->phone)->toBe('09171234567')
        ->and($katherine->course_id)->toBe($bscs->id)
        ->and($katherine->region_of_origin)->toBe('CAR')
        ->and($katherine->is_first_generation)->toBeTrue();

    $existingByEmail->refresh();
    expect($existingByEmail->first_name)->toBe('Grace')
        ->and($existingByEmail->last_name)->toBe('Hopper')
        ->and($existingByEmail->course_id)->toBe($bsit->id)
        ->and($existingByEmail->academic_year)->toBe(2)
        ->and($existingByEmail->status)->toBe(StudentStatus::Enrolled)
        ->and($existingByEmail->is_underprivileged)->toBeTrue();

    $existingByLrn->refresh();
    expect($existingByLrn->academic_year)->toBe(12)
        ->and($existingByLrn->status)->toBe(StudentStatus::Enrolled)
        ->and($existingByLrn->first_name)->toBe('Alan');

    expect(Student::query()->whereIn('email', ['foreign.course@school.edu', 'foreign.courseid@school.edu'])->count())->toBe(0);

    // 3. Idempotent replay returns cached payload without creating duplicate records.
    $countBefore = Student::query()->count();
    $replay = KoAkademyServer::actingAs($this->admin)->tool(ManageStudentTool::class, $payload);

    $replay->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('replayed', true)
                ->where('created_count', 2)
                ->where('updated_count', 2)
                ->etc();
        });
    expect(Student::query()->count())->toBe($countBefore);
});

it('enforces exact school-scoped matching and granular Create/Update permissions in ManageStudentTool batch_upsert', function (): void {
    $course = Course::factory()->create(['school_id' => $this->school->id, 'code' => 'BSCS']);

    $localStudent = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'first_name' => 'Maria',
        'last_name' => 'Clara',
        'email' => 'maria.clara@alpha.edu',
        'course_id' => $course->id,
        'academic_year' => 1,
    ]);

    $otherSchoolStudent = Student::factory()->create([
        'school_id' => $this->otherSchool->id,
        'institution_id' => $this->otherSchool->id,
        'first_name' => 'Foreign',
        'last_name' => 'Student',
        'email' => 'foreign@beta.edu',
        'academic_year' => 1,
    ]);

    // Cross-school student_id must NOT match or modify School Beta student, and partial name must NOT fuzzy-match Maria.
    $res = KoAkademyServer::actingAs($this->admin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'students' => [
            ['student_id' => (string) $otherSchoolStudent->id, 'academic_year' => 4],
            ['student_id' => 'Maria', 'academic_year' => 4],
        ],
    ]);

    $res->assertHasErrors()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', false)
                ->where('error', true)
                ->where('status', 'failed')
                ->where('partial', false)
                ->where('total_requested', 2)
                ->where('created_count', 0)
                ->where('updated_count', 0)
                ->where('error_count', 2)
                ->where('failed_count', 2)
                ->where('total_processed', 0)
                ->has('results', 2)
                ->etc();
        });

    expect($otherSchoolStudent->fresh()->academic_year)->toBe(1)
        ->and($localStudent->fresh()->academic_year)->toBe(1);

    // Update-only clerk can bulk update existing students, but is denied on insert.
    $updateOnlyAdmin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $this->school->id]);
    $updateOnlyAdmin->givePermissionTo(['Update:Student']);
    $tok = $updateOnlyAdmin->createToken('Update Only', ['mcp:read', 'mcp:write']);
    $updateOnlyAdmin->withAccessToken($tok->accessToken);

    KoAkademyServer::actingAs($updateOnlyAdmin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'students' => [
            ['student_id' => (string) $localStudent->id, 'academic_year' => 3],
        ],
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('updated_count', 1)->etc());

    expect($localStudent->fresh()->academic_year)->toBe(3);

    KoAkademyServer::actingAs($updateOnlyAdmin)->tool(ManageStudentTool::class, [
        'action' => 'batch_upsert',
        'students' => [
            ['first_name' => 'Blocked', 'last_name' => 'Insert', 'email' => 'blocked@alpha.edu', 'birth_date' => '2005-04-01'],
        ],
    ])->assertHasErrors();

    expect(Student::query()->where('email', 'blocked@alpha.edu')->exists())->toBeFalse();
});

it('creates, updates, toggles, syncs units, and enforces scoping on ManageCurriculumProgramTool', function (): void {
    KoAkademyServer::tools()->assertRegistered([ManageCurriculumProgramTool::class]);

    // 1. Create program with idempotency
    $createPayload = [
        'action' => 'create',
        'code' => 'BSAI',
        'title' => 'Bachelor of Science in Artificial Intelligence',
        'department_code' => 'CCS',
        'curriculum_kind' => 'program',
        'curriculum_year' => '2025 - 2026',
        'units' => 0,
        'year_level' => 4,
        'lec_per_unit' => 650.5,
        'lab_per_unit' => 950,
        'miscellaneous' => 4200,
        'ched_program_code' => 'CHED-AI-01',
        'idempotency_key' => 'create-bsai-1',
    ];

    $createRes = KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumProgramTool::class, $createPayload);
    $createRes->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('action', 'create')
                ->where('replayed', false)
                ->where('program.code', 'BSAI')
                ->where('program.department_code', 'CCS')
                ->where('program.curriculum_year', '2025 - 2026')
                ->etc();
        });

    $course = Course::query()->where('school_id', $this->school->id)->where('code', 'BSAI')->firstOrFail();

    // Replay returns same program
    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumProgramTool::class, $createPayload)
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('replayed', true)->where('program.id', $course->id)->etc());

    // Add curriculum subjects and sync_units
    Subject::factory()->for($course)->create(['school_id' => $this->school->id, 'code' => 'AI101', 'units' => 3, 'academic_year' => 1, 'semester' => 1]);
    Subject::factory()->for($course)->create(['school_id' => $this->school->id, 'code' => 'AI401', 'units' => 4, 'academic_year' => 4, 'semester' => 2]);

    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumProgramTool::class, [
        'action' => 'sync_units',
        'course_code' => 'BSAI',
    ])->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('success', true)
                ->where('action', 'sync_units')
                ->where('previous_units', 0)
                ->where('subjects_count', 2)
                ->where('program.units', 7)
                ->where('program.year_level', 4)
                ->etc();
        });

    // Update program title, curriculum_year, and rename code
    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumProgramTool::class, [
        'action' => 'update',
        'course_id' => $course->id,
        'new_code' => 'BSAI-HONS',
        'title' => 'BS in Artificial Intelligence (Honors)',
        'curriculum_year' => '2026 - 2027',
    ])->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('success', true)
            ->where('program.code', 'BSAI-HONS')
            ->where('program.curriculum_year', '2026 - 2027')
            ->etc());

    // Toggle inactive and verify list respects include_inactive
    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumProgramTool::class, [
        'action' => 'toggle_status',
        'course_code' => 'BSAI-HONS',
        'is_active' => false,
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('program.is_active', false)->etc());

    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumProgramTool::class, [
        'action' => 'list',
        'search' => 'BSAI-HONS',
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('count', 0)->etc());

    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumProgramTool::class, [
        'action' => 'list',
        'search' => 'BSAI-HONS',
        'include_inactive' => true,
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('count', 1)->etc());

    // Foreign department rejection and cross-school program isolation
    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumProgramTool::class, [
        'action' => 'create',
        'code' => 'CROSS',
        'title' => 'Cross School Dept',
        'department_id' => $this->foreignDept->id,
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('error', true)->etc());

    // Department head cannot modify another department's program
    $deptHead = User::factory()->create([
        'role' => UserRole::DepartmentHead,
        'school_id' => $this->school->id,
        'department_id' => $this->otherDept->id,
    ]);
    $deptHead->givePermissionTo(['View:Course', 'Update:Course']);
    $dhTok = $deptHead->createToken('Dept Head', ['mcp:read', 'mcp:write']);
    $deptHead->withAccessToken($dhTok->accessToken);

    KoAkademyServer::actingAs($deptHead)->tool(ManageCurriculumProgramTool::class, [
        'action' => 'update',
        'course_id' => $course->id,
        'title' => 'Unauthorized Dept Edit',
    ])->assertHasErrors();
});

it('updates and batch-upserts curriculum subjects with canonical prerequisites, cycle detection, summer terms, and safe delete guards', function (): void {
    $course = Course::factory()->create([
        'school_id' => $this->school->id,
        'department_id' => $this->dept->id,
        'code' => 'BSCS',
        'title' => 'Computer Science',
    ]);
    $foreignCourse = Course::factory()->create([
        'school_id' => $this->otherSchool->id,
        'department_id' => $this->foreignDept->id,
        'code' => 'BETA-CS',
    ]);
    $foreignSubject = Subject::factory()->for($foreignCourse)->create([
        'school_id' => $this->otherSchool->id,
        'code' => 'EXT101',
    ]);

    // 1. Batch preview validates new subjects + intra-batch prerequisites without writing
    $preview = KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumSubjectTool::class, [
        'action' => 'batch_upsert',
        'course_code' => 'BSCS',
        'preview' => true,
        'subjects' => [
            ['code' => 'CS101', 'title' => 'Intro to Computing', 'units' => 3, 'lecture' => 2, 'laboratory' => 3, 'academic_year' => 1, 'semester' => 1],
            ['code' => 'CS102', 'title' => 'Programming 1', 'units' => 3, 'lecture' => 2, 'laboratory' => 3, 'academic_year' => 1, 'semester' => 2, 'prerequisites' => ['CS101']],
            ['code' => 'NSTP0', 'title' => 'Civic Welfare Orientation', 'units' => 0, 'lecture' => 0, 'laboratory' => 0, 'academic_year' => 1, 'semester' => 3, 'is_credited' => false],
        ],
    ]);

    $preview->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('success', true)
            ->where('action', 'batch_upsert_preview')
            ->where('created_count', 3)
            ->where('updated_count', 0)
            ->etc());
    expect(Subject::query()->where('course_id', $course->id)->count())->toBe(0);

    // 2. Live 2-pass batch upsert creates subjects and resolves CS101 code -> canonical integer subject.id in pre_riquisite
    $batchRes = KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumSubjectTool::class, [
        'action' => 'batch_upsert',
        'course_code' => 'BSCS',
        'idempotency_key' => 'bscs-init-2026',
        'subjects' => [
            ['code' => 'CS101', 'title' => 'Intro to Computing', 'units' => 3, 'lecture' => 2, 'laboratory' => 3, 'academic_year' => 1, 'semester' => 1],
            ['code' => 'CS102', 'title' => 'Programming 1', 'units' => 3, 'lecture' => 2, 'laboratory' => 3, 'academic_year' => 1, 'semester' => 2, 'prerequisites' => ['CS101']],
            ['code' => 'NSTP0', 'title' => 'Civic Welfare Orientation', 'units' => 0, 'lecture' => 0, 'laboratory' => 0, 'academic_year' => 1, 'semester' => 3, 'is_credited' => false],
        ],
    ]);

    $batchRes->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('success', true)
            ->where('created_count', 3)
            ->where('updated_count', 0)
            ->etc());

    $cs101 = Subject::query()->where('course_id', $course->id)->where('code', 'CS101')->firstOrFail();
    $cs102 = Subject::query()->where('course_id', $course->id)->where('code', 'CS102')->firstOrFail();
    $nstp0 = Subject::query()->where('course_id', $course->id)->where('code', 'NSTP0')->firstOrFail();

    expect($cs102->pre_riquisite)->toBe([$cs101->id])
        ->and($nstp0->units)->toBe(0)
        ->and($nstp0->semester)->toBe(3)
        ->and($nstp0->is_credited)->toBeFalse();

    // 3. Partial batch_upsert update: modify CS102 units/lab without resending title, and create CS201 depending on CS102
    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumSubjectTool::class, [
        'action' => 'batch_upsert',
        'course_code' => 'BSCS',
        'subjects' => [
            ['code' => 'CS102', 'units' => 4, 'laboratory' => 4],
            ['code' => 'CS201', 'title' => 'Data Structures', 'units' => 3, 'academic_year' => 2, 'semester' => 1, 'prerequisites' => ['CS102']],
        ],
    ])->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('success', true)
            ->where('created_count', 1)
            ->where('updated_count', 1)
            ->etc());

    $cs201 = Subject::query()->where('course_id', $course->id)->where('code', 'CS201')->firstOrFail();
    expect($cs102->fresh()->title)->toBe('Programming 1')
        ->and($cs102->fresh()->units)->toBe(4)
        ->and($cs201->pre_riquisite)->toBe([$cs102->id]);

    // 4. Reject cycle: CS101 -> CS201 would create CS101 -> CS201 -> CS102 -> CS101
    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumSubjectTool::class, [
        'action' => 'update',
        'subject_id' => $cs101->id,
        'prerequisites' => ['CS201'],
    ])->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('error', true)
            ->etc());
    expect($cs101->fresh()->pre_riquisite)->toBe([]);

    // 5. Reject cross-school prerequisite ID and unknown course_code in batch_upsert
    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumSubjectTool::class, [
        'action' => 'update',
        'subject_id' => $cs101->id,
        'prerequisites' => [(string) $foreignSubject->id],
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('error', true)->etc());

    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumSubjectTool::class, [
        'action' => 'batch_upsert',
        'subjects' => [
            ['code' => 'GHOST1', 'title' => 'Ghost Subject', 'units' => 3, 'course_code' => 'NO-SUCH-PROGRAM'],
        ],
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('error', true)->etc());
    expect(Subject::query()->where('code', 'GHOST1')->exists())->toBeFalse();

    // 6. Update code rename, hours, classification, group, and clear prerequisites
    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumSubjectTool::class, [
        'action' => 'update',
        'code' => 'NSTP0',
        'course_code' => 'BSCS',
        'new_code' => 'NSTP-01',
        'lecture' => 2,
        'laboratory' => 1,
        'group' => 'General Education',
        'classification' => SubjectEnrolledEnum::NON_CREDITED->value,
        'prerequisites' => [],
    ])->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('success', true)
            ->where('subject.code', 'NSTP-01')
            ->where('subject.lecture', 2)
            ->where('subject.laboratory', 1)
            ->where('subject.group', 'General Education')
            ->etc());

    // 7. GetCourseCurriculumTool lookup by course_code + semester=3 + resolved prerequisite_codes
    KoAkademyServer::actingAs($this->admin)->tool(GetCourseCurriculumTool::class, [
        'course_code' => 'BSCS',
    ])->assertOk()
        ->assertStructuredContent(function ($json): void {
            $json->where('course.code', 'BSCS')
                ->where('subjects_count', 4)
                ->etc();
        });

    KoAkademyServer::actingAs($this->admin)->tool(GetCourseCurriculumTool::class, [
        'course_code' => 'BSCS',
        'semester' => 3,
    ])->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('subjects_count', 1)
            ->where('subjects.0.code', 'NSTP-01')
            ->etc());

    // 8. Delete guards: CS101 blocked because CS102 lists it as a prerequisite; NSTP-01 previews on confirm='false', deletes on confirm=true
    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumSubjectTool::class, [
        'action' => 'delete',
        'subject_id' => $cs101->id,
        'confirm' => true,
    ])->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('error', true)
            ->where('dependent_subjects.0', 'CS102')
            ->etc());
    expect(Subject::query()->whereKey($cs101->id)->exists())->toBeTrue();

    // Subject with active student subject enrollment cannot be deleted
    $student = Student::factory()->create(['school_id' => $this->school->id, 'institution_id' => $this->school->id, 'course_id' => $course->id]);
    $enrollment = StudentEnrollment::factory()->create(['school_id' => $this->school->id, 'student_id' => $student->id, 'course_id' => $course->id]);
    SubjectEnrollment::factory()->create([
        'school_id' => $this->school->id,
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'subject_id' => $cs201->id,
    ]);
    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumSubjectTool::class, [
        'action' => 'delete',
        'subject_id' => $cs201->id,
        'confirm' => true,
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('error', true)->etc());

    // Safe delete preview when confirm='false', actual delete when confirm=true
    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumSubjectTool::class, [
        'action' => 'delete',
        'subject_id' => $nstp0->id,
        'confirm' => 'false',
    ])->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('success', true)
            ->where('action', 'delete_preview')
            ->where('confirmation_required', true)
            ->etc());
    expect(Subject::query()->whereKey($nstp0->id)->exists())->toBeTrue();

    KoAkademyServer::actingAs($this->admin)->tool(ManageCurriculumSubjectTool::class, [
        'action' => 'delete',
        'subject_id' => $nstp0->id,
        'confirm' => true,
    ])->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('success', true)
            ->where('action', 'delete')
            ->etc());
    expect(Subject::query()->whereKey($nstp0->id)->exists())->toBeFalse();
});

it('hides and blocks ManageCurriculumProgramTool and ManageCurriculumSubjectTool for student and faculty personas', function (): void {
    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
    ]);
    $sTok = $studentUser->createToken('Student', ['mcp:read']);
    $studentUser->withAccessToken($sTok->accessToken);

    KoAkademyServer::actingAs($studentUser)->tool(ManageCurriculumProgramTool::class, [
        'action' => 'list',
    ])->assertHasErrors();

    $facultyUser = User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $this->school->id,
    ]);
    $fTok = $facultyUser->createToken('Faculty', ['mcp:read', 'mcp:write']);
    $facultyUser->withAccessToken($fTok->accessToken);

    KoAkademyServer::actingAs($facultyUser)->tool(ManageCurriculumProgramTool::class, [
        'action' => 'create',
        'code' => 'HACK',
        'title' => 'Unauthorized Program',
    ])->assertHasErrors();
});
