<?php

declare(strict_types=1);

use App\Ai\Tools\CommitSubmissionGradeTool;
use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Enums\LatePolicy;
use App\Enums\UserRole;
use App\Learning\SubmissionService;
use App\Mcp\Servers\KoAkademyServer;
use App\Mcp\Tools\Faculty\GradeAssignmentSubmissionTool;
use App\Mcp\Tools\Faculty\ManageClassPostTool;
use App\Mcp\Tools\Student\GetStudentClassPostsAndAssignmentsTool;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use App\Services\GeneralSettingsService;
use App\Services\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request as AiToolRequest;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;

function setupLmsChallengerFixture(): array
{
    Storage::fake('private');
    Storage::fake('public');

    config([
        'activitylog.enabled' => false,
        'api.mcp.enabled' => true,
        'api.mcp.write_enabled' => true,
        'mobile.lms_classroom_enabled' => true,
    ]);

    foreach ([
        'ViewAny:ClassPost',
        'View:ClassPost',
        'Create:ClassPost',
        'Update:ClassPost',
        'Delete:ClassPost',
    ] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $schoolA = School::factory()->create(['is_active' => true, 'name' => 'School Alpha']);
    $schoolB = School::factory()->create(['is_active' => true, 'name' => 'School Beta']);

    $settings = app(GeneralSettingsService::class);
    $schoolYear = $settings->getCurrentSchoolYearString();
    $semester = $settings->getCurrentSemester();

    if (GeneralSetting::query()->doesntExist()) {
        GeneralSetting::factory()->create([
            'school_id' => $schoolA->id,
            'school_starting_date' => now()->startOfYear(),
            'school_ending_date' => now()->endOfYear(),
            'semester' => $semester,
        ]);
    }

    $courseA = Course::factory()->create(['school_id' => $schoolA->id, 'code' => 'BSCS-A']);
    $subjectA = Subject::factory()->create(['school_id' => $schoolA->id, 'course_id' => $courseA->id, 'code' => 'CS101']);

    $facultyA = Faculty::factory()->create([
        'school_id' => $schoolA->id,
        'email' => 'challenger-faculty-a@schoola.test',
    ]);
    $facultyUserA = User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $schoolA->id,
        'email' => $facultyA->email,
        'record_id' => $facultyA->id,
        'faculty_id_number' => $facultyA->faculty_id_number,
    ]);
    $facultyUserA->addToOrganization($schoolA, ['is_primary' => true, 'is_active' => true]);

    $facultyB = Faculty::factory()->create([
        'school_id' => $schoolB->id,
        'email' => 'challenger-faculty-b@schoolb.test',
    ]);
    $facultyUserB = User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $schoolB->id,
        'email' => $facultyB->email,
        'record_id' => $facultyB->id,
        'faculty_id_number' => $facultyB->faculty_id_number,
    ]);
    $facultyUserB->addToOrganization($schoolB, ['is_primary' => true, 'is_active' => true]);

    $classA = Classes::factory()->create([
        'school_id' => $schoolA->id,
        'faculty_id' => $facultyA->id,
        'subject_id' => $subjectA->id,
        'subject_code' => 'CS101',
        'section' => 'A1',
        'school_year' => $schoolYear,
        'semester' => $semester,
        'settings' => Classes::getDefaultSettings(),
    ]);

    $classB = Classes::factory()->create([
        'school_id' => $schoolB->id,
        'faculty_id' => $facultyB->id,
        'subject_code' => 'CS202',
        'section' => 'B1',
        'school_year' => $schoolYear,
        'semester' => $semester,
        'settings' => Classes::getDefaultSettings(),
    ]);

    $studentA = Student::factory()->create([
        'school_id' => $schoolA->id,
        'institution_id' => $schoolA->id,
        'course_id' => $courseA->id,
        'email' => 'challenger-student-a@schoola.test',
    ]);
    $studentUserA = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $schoolA->id,
        'email' => $studentA->email,
        'record_id' => $studentA->id,
    ]);
    $studentA->update(['user_id' => $studentUserA->id]);
    $studentUserA->addToOrganization($schoolA, ['is_primary' => true, 'is_active' => true]);

    $enrollmentA = ClassEnrollment::factory()->create([
        'school_id' => $schoolA->id,
        'class_id' => $classA->id,
        'student_id' => $studentA->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
    ]);

    return compact(
        'schoolA',
        'schoolB',
        'schoolYear',
        'semester',
        'courseA',
        'subjectA',
        'facultyA',
        'facultyUserA',
        'facultyB',
        'facultyUserB',
        'classA',
        'classB',
        'studentA',
        'studentUserA',
        'enrollmentA',
    );
}

// =========================================================================
// 1. Cross-School & P0 Authorization Probes
// =========================================================================

it('blocks School B admins and registrars from School A web attachments and mobile classroom APIs', function (UserRole $role): void {
    $fx = setupLmsChallengerFixture();

    Storage::disk('private')->put('class-post-attachments/post-a.pdf', '%PDF-post-a');
    Storage::disk('private')->put('class-post-submissions/sub-a.pdf', '%PDF-sub-a');

    $postA = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'School A Assignment',
        'type' => ClassPostType::Assignment,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'total_points' => 100,
        'attachments' => [[
            'name' => 'post-a.pdf',
            'path' => 'class-post-attachments/post-a.pdf',
            'url' => route('classes.posts.attachments.download', [$fx['classA']->id, 'post-a.pdf']),
            'kind' => 'file',
        ]],
    ]);

    $subA = ClassPostSubmission::create([
        'class_post_id' => $postA->id,
        'student_id' => $fx['studentA']->id,
        'content' => 'My work',
        'status' => 'submitted',
        'attachments' => [[
            'name' => 'sub-a.pdf',
            'path' => 'class-post-submissions/sub-a.pdf',
            'url' => route('classes.posts.submissions.attachments.download', [$fx['classA']->id, $postA->id, 'sub-a.pdf']),
            'kind' => 'file',
        ]],
    ]);

    $schoolBAdmin = User::factory()->create([
        'role' => $role,
        'school_id' => $fx['schoolB']->id,
    ]);
    $schoolBAdmin->addToOrganization($fx['schoolB'], ['is_primary' => true, 'is_active' => true]);
    $schoolBAdmin->givePermissionTo(['ViewAny:ClassPost', 'View:ClassPost', 'Create:ClassPost', 'Update:ClassPost']);

    expect($schoolBAdmin->canAccessAdminPortal())->toBeTrue();

    // Web attachment routes (SchoolScope scopes route model binding for non-global users; policy must also deny)
    $postDownloadStatus = $this->actingAs($schoolBAdmin)
        ->get(route('classes.posts.attachments.download', [$fx['classA']->id, 'post-a.pdf']))
        ->getStatusCode();
    expect($postDownloadStatus)->toBeIn([403, 404]);

    $subDownloadStatus = $this->actingAs($schoolBAdmin)
        ->get(route('classes.posts.submissions.attachments.download', [$fx['classA']->id, $postA->id, 'sub-a.pdf']))
        ->getStatusCode();
    expect($subDownloadStatus)->toBeIn([403, 404]);

    // Mobile Faculty & Student Classroom APIs
    Sanctum::actingAs($schoolBAdmin, ['*']);

    expect($this->getJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts")->getStatusCode())->toBeIn([403, 404]);
    expect($this->postJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts", [
        'title' => 'Injected',
        'type' => 'announcement',
    ])->getStatusCode())->toBeIn([403, 404]);
    expect($this->getJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts/{$postA->id}/submissions")->getStatusCode())->toBeIn([403, 404]);
    expect($this->postJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts/{$postA->id}/submissions/{$subA->id}/grade", [
        'points' => 50,
    ])->getStatusCode())->toBeIn([403, 404]);

    expect($this->getJson('/api/v1/student/classes')->getStatusCode())->toBe(403);
    expect($this->getJson("/api/v1/student/classes/{$fx['classA']->id}")->getStatusCode())->toBeIn([403, 404]);
    expect($this->postJson("/api/v1/student/classes/{$fx['classA']->id}/posts/{$postA->id}/submit", [
        'content' => 'Spoof',
    ])->getStatusCode())->toBeIn([403, 404]);

    // Spoofed X-KoAkademy-School header to School A
    $this->withHeader('X-KoAkademy-School', (string) $fx['schoolA']->id)
        ->getJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts")
        ->assertForbidden();
})->with([
    'registrar' => UserRole::Registrar,
    'school-bound admin' => UserRole::Admin,
    'school-bound super admin' => UserRole::SuperAdmin,
]);

it('blocks AI CommitSubmissionGradeTool from grading another school submission when caller is an unscoped/other-school admin', function (): void {
    $fx = setupLmsChallengerFixture();

    $postA = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'School A Assignment',
        'type' => ClassPostType::Assignment,
        'total_points' => 100,
    ]);
    $subA = ClassPostSubmission::create([
        'class_post_id' => $postA->id,
        'student_id' => $fx['studentA']->id,
        'content' => 'Answer',
        'status' => 'submitted',
    ]);

    $schoolBRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $fx['schoolB']->id,
    ]);
    $schoolBRegistrar->addToOrganization($fx['schoolB'], ['is_primary' => true, 'is_active' => true]);

    app(TenantContext::class)->setCurrentSchool($fx['schoolB']);
    Auth::login($schoolBRegistrar);

    $rawResult = app(CommitSubmissionGradeTool::class)->handle(new AiToolRequest([
        'submission_id' => $subA->id,
        'points' => 88,
        'feedback' => 'Cross-school tamper',
    ]));

    $decoded = json_decode((string) $rawResult, true);
    expect($decoded['error'] ?? false)->toBeTrue()
        ->and($subA->fresh()->points)->toBeNull();
});

it('rejects mismatched record_id vs email students and dropped/withdrawn enrollments across Web and API', function (): void {
    $fx = setupLmsChallengerFixture();

    Storage::disk('private')->put('class-post-attachments/lesson.pdf', '%PDF-lesson');
    $post = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Week 1 Lesson',
        'type' => ClassPostType::Assignment,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'total_points' => 100,
        'attachments' => [[
            'name' => 'lesson.pdf',
            'path' => 'class-post-attachments/lesson.pdf',
            'url' => route('classes.posts.attachments.download', [$fx['classA']->id, 'lesson.pdf']),
            'kind' => 'file',
        ]],
    ]);

    // 1. User with mismatched record_id pointing to enrolled studentA, while email is completely different
    $impostorUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $fx['schoolA']->id,
        'email' => 'impostor@schoola.test',
        'record_id' => $fx['studentA']->id,
    ]);
    $impostorUser->addToOrganization($fx['schoolA'], ['is_primary' => true, 'is_active' => true]);

    $impostorStatus = $this->actingAs($impostorUser)
        ->get(route('student.classes.show', $fx['classA']))
        ->getStatusCode();
    expect($impostorStatus)->toBeIn([403, 404]);

    $this->actingAs($impostorUser)
        ->get(route('classes.posts.attachments.download', [$fx['classA']->id, 'lesson.pdf']))
        ->assertForbidden();

    Sanctum::actingAs($impostorUser, ['*']);
    $apiImpostorStatus = $this->getJson("/api/v1/student/classes/{$fx['classA']->id}")->getStatusCode();
    expect($apiImpostorStatus)->toBeIn([403, 404]);
    $this->postJson("/api/v1/student/classes/{$fx['classA']->id}/posts/{$post->id}/submit", [
        'content' => 'Impostor attempt',
    ])->assertForbidden();
    $this->getJson("/api/v1/student/classes/{$fx['classA']->id}/posts/attachments/lesson.pdf")->assertForbidden();

    // 1b. Student record with empty email already bound to studentUserA must not resolve for another user via record_id
    $unemailedStudent = Student::factory()->create([
        'school_id' => $fx['schoolA']->id,
        'institution_id' => $fx['schoolA']->id,
        'email' => '',
        'user_id' => $fx['studentUserA']->id,
    ]);
    $foreignRecordImpostor = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $fx['schoolA']->id,
        'email' => 'foreign-record@schoola.test',
        'record_id' => $unemailedStudent->id,
    ]);
    $foreignRecordImpostor->addToOrganization($fx['schoolA'], ['is_primary' => true, 'is_active' => true]);
    expect(app(ClassPostPolicy::class)->resolveAuthenticatedStudent($foreignRecordImpostor))->toBeNull();

    // 2. Dropped / Withdrawn enrollments must be rejected even if status boolean is true
    foreach ([ClassEnrollment::STATUS_DROPPED, ClassEnrollment::STATUS_WITHDRAWN] as $droppedStatus) {
        $fx['enrollmentA']->update([
            'status' => true,
            'enrollment_status' => $droppedStatus,
        ]);

        $this->actingAs($fx['studentUserA'])
            ->get(route('student.classes.show', $fx['classA']))
            ->assertForbidden();

        $this->actingAs($fx['studentUserA'])
            ->post(route('student.classes.posts.submit', [$fx['classA'], $post]), [
                'content' => 'Dropped student submit',
            ])
            ->assertForbidden();

        $this->actingAs($fx['studentUserA'])
            ->get(route('classes.posts.attachments.download', [$fx['classA']->id, 'lesson.pdf']))
            ->assertForbidden();

        Sanctum::actingAs($fx['studentUserA'], ['*']);
        expect($this->getJson('/api/v1/student/classes')->assertOk()->json('data'))->toBeEmpty();
        $this->getJson("/api/v1/student/classes/{$fx['classA']->id}")->assertForbidden();
        $this->postJson("/api/v1/student/classes/{$fx['classA']->id}/posts/{$post->id}/submit", [
            'content' => 'Dropped student API submit',
        ])->assertForbidden();
        $this->getJson("/api/v1/student/classes/{$fx['classA']->id}/posts/attachments/lesson.pdf")->assertForbidden();
    }
});

it('forbids a student from downloading their own submission attachment once a post becomes draft, archived, or restricted away from them', function (): void {
    $fx = setupLmsChallengerFixture();

    Storage::disk('private')->put('class-post-submissions/own-work.pdf', '%PDF-own');

    $otherStudent = Student::factory()->create(['school_id' => $fx['schoolA']->id]);
    $otherEnrollment = ClassEnrollment::factory()->create([
        'school_id' => $fx['schoolA']->id,
        'class_id' => $fx['classA']->id,
        'student_id' => $otherStudent->id,
        'status' => true,
    ]);

    $post = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Lab 1',
        'type' => ClassPostType::Assignment,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'audience_mode' => 'all_students',
    ]);

    ClassPostSubmission::create([
        'class_post_id' => $post->id,
        'student_id' => $fx['studentA']->id,
        'content' => 'Submitted work',
        'status' => 'submitted',
        'attachments' => [[
            'name' => 'own-work.pdf',
            'path' => 'class-post-submissions/own-work.pdf',
            'url' => route('classes.posts.submissions.attachments.download', [$fx['classA']->id, $post->id, 'own-work.pdf']),
            'kind' => 'file',
        ]],
    ]);

    // Baseline: allowed while published to all students
    $this->actingAs($fx['studentUserA'])
        ->get(route('classes.posts.submissions.attachments.download', [$fx['classA']->id, $post->id, 'own-work.pdf']))
        ->assertOk();

    Sanctum::actingAs($fx['studentUserA'], ['*']);
    $this->get("/api/v1/student/classes/{$fx['classA']->id}/posts/{$post->id}/submissions/attachments/own-work.pdf")
        ->assertOk();

    // Case 1: Faculty reverts post to draft
    $post->update(['publication_status' => ClassPostPublicationStatus::Draft->value]);
    $this->actingAs($fx['studentUserA'])
        ->get(route('classes.posts.submissions.attachments.download', [$fx['classA']->id, $post->id, 'own-work.pdf']))
        ->assertForbidden();
    Sanctum::actingAs($fx['studentUserA'], ['*']);
    $this->get("/api/v1/student/classes/{$fx['classA']->id}/posts/{$post->id}/submissions/attachments/own-work.pdf")
        ->assertForbidden();

    // Case 2: Faculty archives post
    $post->update(['publication_status' => ClassPostPublicationStatus::Archived->value]);
    $this->actingAs($fx['studentUserA'])
        ->get(route('classes.posts.submissions.attachments.download', [$fx['classA']->id, $post->id, 'own-work.pdf']))
        ->assertForbidden();
    Sanctum::actingAs($fx['studentUserA'], ['*']);
    $this->get("/api/v1/student/classes/{$fx['classA']->id}/posts/{$post->id}/submissions/attachments/own-work.pdf")
        ->assertForbidden();

    // Case 3: Faculty restricts audience_mode to specific_students excluding studentA
    $post->update([
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'audience_mode' => 'specific_students',
        'assigned_student_ids' => [$otherEnrollment->id],
    ]);
    $this->actingAs($fx['studentUserA'])
        ->get(route('classes.posts.submissions.attachments.download', [$fx['classA']->id, $post->id, 'own-work.pdf']))
        ->assertForbidden();
    Sanctum::actingAs($fx['studentUserA'], ['*']);
    $this->get("/api/v1/student/classes/{$fx['classA']->id}/posts/{$post->id}/submissions/attachments/own-work.pdf")
        ->assertForbidden();
});

it('rejects path traversal, directory escape, and null-byte filenames on Web and API attachment downloads without 500 errors', function (): void {
    $fx = setupLmsChallengerFixture();

    Storage::disk('private')->put('class-post-attachments/valid.pdf', '%PDF-valid');
    Storage::disk('private')->put('secret.txt', 'TOP-SECRET');

    ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Valid Post',
        'type' => ClassPostType::Announcement,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'attachments' => [[
            'name' => 'valid.pdf',
            'path' => 'class-post-attachments/valid.pdf',
            'url' => route('classes.posts.attachments.download', [$fx['classA']->id, 'valid.pdf']),
            'kind' => 'file',
        ]],
    ]);

    $payloads = [
        '..',
        '..%2fsecret.txt',
        '..%5csecret.txt',
        '%2e%2e',
        'valid.pdf%00.txt',
        '%00',
    ];

    foreach ($payloads as $payload) {
        $webStatus = $this->actingAs($fx['studentUserA'])
            ->get("/classes/{$fx['classA']->id}/posts/attachments/{$payload}")
            ->getStatusCode();
        expect($webStatus)->toBeIn([400, 404], "Web attachment route returned unexpected status {$webStatus} for payload: {$payload}");

        Sanctum::actingAs($fx['studentUserA'], ['*']);
        $apiStatus = $this->get("/api/v1/student/classes/{$fx['classA']->id}/posts/attachments/{$payload}")
            ->getStatusCode();
        expect($apiStatus)->toBeIn([400, 404], "API attachment route returned unexpected status {$apiStatus} for payload: {$payload}");
    }
});

// =========================================================================
// 2. State & Lifecycle Edge Cases
// =========================================================================

it('requires published_at when publication_status is scheduled and enforces future/past/archived visibility', function (): void {
    $fx = setupLmsChallengerFixture();

    // Web: missing published_at -> 422 validation error
    $this->actingAs($fx['facultyUserA'])
        ->post(route('faculty.classes.posts.store', $fx['classA']), [
            'title' => 'Scheduled Without Date Web',
            'type' => 'announcement',
            'publication_status' => 'scheduled',
        ])
        ->assertSessionHasErrors(['published_at']);

    // Legacy API: missing published_at -> 422
    Sanctum::actingAs($fx['facultyUserA'], ['*']);
    $this->postJson('/api/class-posts', [
        'class_id' => $fx['classA']->id,
        'title' => 'Scheduled Without Date Legacy API',
        'type' => 'announcement',
        'publication_status' => 'scheduled',
    ])->assertUnprocessable()->assertJsonValidationErrors(['published_at']);

    // Mobile Faculty API: missing published_at -> 422
    $this->postJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts", [
        'title' => 'Scheduled Without Date Mobile API',
        'type' => 'announcement',
        'publication_status' => 'scheduled',
    ])->assertUnprocessable()->assertJsonValidationErrors(['published_at']);

    // MCP Tool: missing published_at -> validation error
    $mcpFaculty = $fx['facultyUserA']->fresh();
    $mcpFacultyToken = $mcpFaculty->createToken('MCP', ['mcp:read', 'mcp:write']);
    $mcpFaculty->withAccessToken($mcpFacultyToken->accessToken);
    KoAkademyServer::actingAs($mcpFaculty)
        ->tool(ManageClassPostTool::class, [
            'action' => 'create',
            'class_id' => $fx['classA']->id,
            'title' => 'Scheduled Without Date MCP',
            'content' => 'Needs published_at',
            'type' => 'announcement',
            'publication_status' => 'scheduled',
            'idempotency_key' => 'sched-missing-date-1',
        ])
        ->assertHasErrors();

    // Create future scheduled, past scheduled, and archived posts
    Storage::disk('private')->put('class-post-attachments/future.pdf', '%PDF-future');
    Storage::disk('private')->put('class-post-attachments/past.pdf', '%PDF-past');

    $futureScheduled = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Future Scheduled Post',
        'type' => ClassPostType::Assignment,
        'publication_status' => ClassPostPublicationStatus::Scheduled->value,
        'published_at' => now()->addDay(),
        'due_at' => now()->addDays(3),
        'attachments' => ['class-post-attachments/future.pdf'],
    ]);

    $pastScheduled = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Past Scheduled Post',
        'type' => ClassPostType::Assignment,
        'publication_status' => ClassPostPublicationStatus::Scheduled->value,
        'published_at' => now()->subMinute(),
        'due_at' => now()->addDays(2),
        'attachments' => ['class-post-attachments/past.pdf'],
    ]);

    $archived = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Archived Post',
        'type' => ClassPostType::Announcement,
        'publication_status' => ClassPostPublicationStatus::Archived->value,
    ]);

    Sanctum::actingAs($fx['studentUserA'], ['*']);

    // /api/v1/student/classes/{class}
    $workspaceIds = collect(
        $this->getJson("/api/v1/student/classes/{$fx['classA']->id}")
            ->assertOk()
            ->json('data.posts')
    )->pluck('id')->all();
    expect($workspaceIds)->toContain($pastScheduled->id)
        ->not->toContain($futureScheduled->id, $archived->id);

    // /api/v1/student/classes due_soon
    $dueSoonIds = collect(
        $this->getJson('/api/v1/student/classes')
            ->assertOk()
            ->json('due_soon')
    )->pluck('post_id')->all();
    expect($dueSoonIds)->toContain($pastScheduled->id)
        ->not->toContain($futureScheduled->id);

    // /api/v1/student/portal announcements
    $portalTitles = collect(
        $this->getJson('/api/v1/student/portal')
            ->assertOk()
            ->json('data.announcements')
    )->pluck('title')->all();
    expect($portalTitles)->toContain('Past Scheduled Post')
        ->not->toContain('Future Scheduled Post', 'Archived Post');

    // Attachment download respects scheduled timestamp
    $this->get("/api/v1/student/classes/{$fx['classA']->id}/posts/attachments/future.pdf")->assertNotFound();
    $this->get("/api/v1/student/classes/{$fx['classA']->id}/posts/attachments/past.pdf")->assertOk();

    // MCP student tool respects scheduled & archived
    $mcpStudent = $fx['studentUserA']->fresh();
    $mcpToken = $mcpStudent->createToken('MCP Student', ['mcp:read']);
    $mcpStudent->withAccessToken($mcpToken->accessToken);
    KoAkademyServer::actingAs($mcpStudent)
        ->tool(GetStudentClassPostsAndAssignmentsTool::class, ['class_id' => $fx['classA']->id])
        ->assertOk()
        ->assertSee('Past Scheduled Post')
        ->assertDontSee('Future Scheduled Post')
        ->assertDontSee('Archived Post');
});

it('keeps Action Center workflow statuses visible to students while honoring legacy status draft/published mapping', function (): void {
    $fx = setupLmsChallengerFixture();

    $legacyDraft = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Legacy Draft',
        'type' => ClassPostType::Announcement,
        'status' => 'draft',
    ]);
    $legacyPublished = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Legacy Published',
        'type' => ClassPostType::Announcement,
        'status' => 'published',
    ]);

    expect($legacyDraft->publication_status)->toBe('draft')
        ->and($legacyDraft->status)->toBe('backlog')
        ->and($legacyPublished->publication_status)->toBe('published')
        ->and($legacyPublished->status)->toBe('backlog');

    $workflowPosts = [];
    foreach (['review', 'done', 'blocked'] as $workflowStatus) {
        $workflowPosts[$workflowStatus] = ClassPost::create([
            'class_id' => $fx['classA']->id,
            'title' => "Workflow {$workflowStatus}",
            'type' => ClassPostType::Assignment,
            'status' => $workflowStatus,
        ]);
        expect($workflowPosts[$workflowStatus]->publication_status)->toBe('published')
            ->and($workflowPosts[$workflowStatus]->status)->toBe($workflowStatus);
    }

    Sanctum::actingAs($fx['studentUserA'], ['*']);
    $visibleIds = collect(
        $this->getJson("/api/v1/student/classes/{$fx['classA']->id}")
            ->assertOk()
            ->json('data.posts')
    )->pluck('id')->all();

    expect($visibleIds)
        ->toContain($legacyPublished->id)
        ->toContain($workflowPosts['review']->id)
        ->toContain($workflowPosts['done']->id)
        ->toContain($workflowPosts['blocked']->id)
        ->not->toContain($legacyDraft->id);
});

it('preserves kept file attachment paths across Web and API metadata-only updates', function (): void {
    $fx = setupLmsChallengerFixture();

    Storage::disk('private')->put('class-post-attachments/keep-me.pdf', '%PDF-keep');

    $post = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Initial Title',
        'content' => 'Initial Body',
        'type' => ClassPostType::Assignment,
        'instruction' => 'Do work',
        'audience_mode' => 'all_students',
        'total_points' => 100,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'attachments' => [[
            'name' => 'keep-me.pdf',
            'path' => 'class-post-attachments/keep-me.pdf',
            'url' => route('classes.posts.attachments.download', [$fx['classA']->id, 'keep-me.pdf']),
            'kind' => 'file',
        ]],
    ]);

    // 1. Web update where Inertia sends kept file item WITHOUT 'path'
    $this->actingAs($fx['facultyUserA'])
        ->put(route('faculty.classes.posts.update', [$fx['classA'], $post]), [
            'title' => 'Web Kept Attachment Update',
            'content' => 'Updated Body',
            'type' => 'assignment',
            'instruction' => 'Do work',
            'audience_mode' => 'all_students',
            'total_points' => 100,
            'attachments' => [[
                'name' => 'keep-me.pdf',
                'url' => route('classes.posts.attachments.download', [$fx['classA']->id, 'keep-me.pdf']),
                'kind' => 'file',
            ]],
        ])
        ->assertRedirect();

    $afterWebKept = $post->fresh();
    expect($afterWebKept->title)->toBe('Web Kept Attachment Update')
        ->and($afterWebKept->attachments)->toHaveCount(1)
        ->and($afterWebKept->attachments[0]['path'])->toBe('class-post-attachments/keep-me.pdf');
    Storage::disk('private')->assertExists('class-post-attachments/keep-me.pdf');

    // 2. Legacy API PUT omitting 'attachments' preserves existing attachments
    Sanctum::actingAs($fx['facultyUserA'], ['*']);
    $this->putJson("/api/class-posts/{$post->id}", [
        'title' => 'API Metadata Only Update',
    ])->assertOk()
        ->assertJsonPath('data.title', 'API Metadata Only Update');

    expect($post->fresh()->attachments)->toHaveCount(1)
        ->and($post->fresh()->attachments[0]['path'])->toBe('class-post-attachments/keep-me.pdf');

    // 3. Mobile Faculty API PUT omitting 'attachments' and 'links' preserves existing attachments
    $this->putJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts/{$post->id}", [
        'title' => 'Mobile Faculty API Metadata Only Update',
    ])->assertOk()
        ->assertJsonPath('data.title', 'Mobile Faculty API Metadata Only Update');

    expect($post->fresh()->attachments)->toHaveCount(1)
        ->and($post->fresh()->attachments[0]['path'])->toBe('class-post-attachments/keep-me.pdf');
});

it('preserves existing file attachments on Web metadata-only updates', function (): void {
    $fx = setupLmsChallengerFixture();

    Storage::disk('private')->put('class-post-attachments/keep-web.pdf', '%PDF-keep-web');
    Storage::disk('private')->put('class-post-attachments/keep-mobile.pdf', '%PDF-keep-mobile');

    $webPost = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Web Post',
        'content' => 'Body',
        'type' => ClassPostType::Assignment,
        'instruction' => 'Do work',
        'audience_mode' => 'all_students',
        'total_points' => 100,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'attachments' => [[
            'name' => 'keep-web.pdf',
            'path' => 'class-post-attachments/keep-web.pdf',
            'url' => route('classes.posts.attachments.download', [$fx['classA']->id, 'keep-web.pdf']),
            'kind' => 'file',
        ]],
    ]);

    // Web metadata-only update omitting 'attachments' must preserve existing file attachments
    $this->actingAs($fx['facultyUserA'])
        ->put(route('faculty.classes.posts.update', [$fx['classA'], $webPost]), [
            'title' => 'Web Metadata Only Update',
            'content' => 'Updated Body 2',
            'type' => 'assignment',
            'instruction' => 'Do work',
            'audience_mode' => 'all_students',
            'total_points' => 100,
        ])
        ->assertRedirect();

    $afterWebMeta = $webPost->fresh();
    expect($afterWebMeta->title)->toBe('Web Metadata Only Update')
        ->and($afterWebMeta->attachments)->toHaveCount(1)
        ->and($afterWebMeta->attachments[0]['path'])->toBe('class-post-attachments/keep-web.pdf');
    Storage::disk('private')->assertExists('class-post-attachments/keep-web.pdf');
});

it('preserves existing file attachments when Mobile Faculty API updates links', function (): void {
    $fx = setupLmsChallengerFixture();

    Storage::disk('private')->put('class-post-attachments/keep-mobile.pdf', '%PDF-keep-mobile');

    // Mobile Faculty API PUT updating links when file attachments exist must not delete stored file attachments
    $mobilePost = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Mobile Post',
        'content' => 'Body',
        'type' => ClassPostType::Assignment,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'attachments' => [[
            'name' => 'keep-mobile.pdf',
            'path' => 'class-post-attachments/keep-mobile.pdf',
            'url' => route('classes.posts.attachments.download', [$fx['classA']->id, 'keep-mobile.pdf']),
            'kind' => 'file',
        ]],
    ]);

    Sanctum::actingAs($fx['facultyUserA'], ['*']);
    $this->putJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts/{$mobilePost->id}", [
        'title' => 'Mobile Faculty API Link Update',
        'links' => [
            ['name' => 'Slides', 'url' => 'https://example.com/slides'],
        ],
    ])->assertOk();

    $afterLinksUpdate = $mobilePost->fresh()->attachments;
    expect(collect($afterLinksUpdate)->pluck('path')->filter()->all())
        ->toContain('class-post-attachments/keep-mobile.pdf');
    Storage::disk('private')->assertExists('class-post-attachments/keep-mobile.pdf');
});

it('allows creating ungraded assignments with total_points = null via Web StoreClassPostRequest', function (): void {
    $fx = setupLmsChallengerFixture();

    $this->actingAs($fx['facultyUserA'])
        ->post(route('faculty.classes.posts.store', $fx['classA']), [
            'title' => 'Ungraded Reflection',
            'content' => 'Reflect on topic',
            'instruction' => 'Write 200 words',
            'type' => 'assignment',
            'audience_mode' => 'all_students',
            'total_points' => null,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $nullPointsPost = ClassPost::query()->where('title', 'Ungraded Reflection')->firstOrFail();
    expect($nullPointsPost->total_points)->toBeNull();
});

it('validates grading bounds for null and numeric total_points and preserves vs updates feedback across Web, API, AI, and MCP', function (): void {
    $fx = setupLmsChallengerFixture();

    $nullPointsPost = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Ungraded Reflection',
        'content' => 'Reflect on topic',
        'instruction' => 'Write 200 words',
        'type' => ClassPostType::Assignment,
        'audience_mode' => 'all_students',
        'total_points' => null,
    ]);

    $nullSub = ClassPostSubmission::create([
        'class_post_id' => $nullPointsPost->id,
        'student_id' => $fx['studentA']->id,
        'content' => 'Reflection answer',
        'status' => 'submitted',
    ]);

    // total_points = null accepts 0, 50, 999 and rejects -1 across Web, API, AI, MCP
    foreach ([0, 50, 999] as $validPts) {
        $this->actingAs($fx['facultyUserA'])
            ->post(route('faculty.classes.posts.submissions.grade', [$fx['classA'], $nullPointsPost, $nullSub]), [
                'points' => $validPts,
                'feedback' => "Feedback {$validPts}",
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        expect($nullSub->fresh()->points)->toBe($validPts)
            ->and($nullSub->fresh()->feedback)->toBe("Feedback {$validPts}");
    }

    // Omitting feedback preserves existing feedback
    $this->actingAs($fx['facultyUserA'])
        ->post(route('faculty.classes.posts.submissions.grade', [$fx['classA'], $nullPointsPost, $nullSub]), [
            'points' => 75,
        ])
        ->assertSessionHasNoErrors();
    expect($nullSub->fresh()->points)->toBe(75)
        ->and($nullSub->fresh()->feedback)->toBe('Feedback 999');

    // -1 rejected on Web & Mobile API
    $this->actingAs($fx['facultyUserA'])
        ->post(route('faculty.classes.posts.submissions.grade', [$fx['classA'], $nullPointsPost, $nullSub]), [
            'points' => -1,
        ])
        ->assertSessionHasErrors('points');

    Sanctum::actingAs($fx['facultyUserA'], ['*']);
    $this->postJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts/{$nullPointsPost->id}/submissions/{$nullSub->id}/grade", [
        'points' => -1,
    ])->assertUnprocessable()->assertJsonValidationErrors(['points']);

    $this->postJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts/{$nullPointsPost->id}/submissions/{$nullSub->id}/grade", [
        'points' => 999,
    ])->assertOk()->assertJsonPath('data.points', 999)->assertJsonPath('data.feedback', 'Feedback 999');

    // total_points = 100 rejects 101 across Web, API, AI Tool, MCP Tool
    $boundedPost = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Bounded Assignment',
        'type' => ClassPostType::Assignment,
        'total_points' => 100,
    ]);
    $boundedSub = ClassPostSubmission::create([
        'class_post_id' => $boundedPost->id,
        'student_id' => $fx['studentA']->id,
        'content' => 'Bounded answer',
        'status' => 'submitted',
    ]);

    // Web: 101 -> validation error
    $this->actingAs($fx['facultyUserA'])
        ->post(route('faculty.classes.posts.submissions.grade', [$fx['classA'], $boundedPost, $boundedSub]), [
            'points' => 101,
            'feedback' => 'Too high',
        ])
        ->assertSessionHasErrors('points');

    // Mobile Faculty API: 101 -> 422
    $this->postJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts/{$boundedPost->id}/submissions/{$boundedSub->id}/grade", [
        'points' => 101,
    ])->assertUnprocessable()->assertJsonValidationErrors(['points']);

    // AI Tool: 101 -> error JSON
    app(TenantContext::class)->setCurrentSchool($fx['schoolA']);
    Auth::setUser($fx['facultyUserA']);
    $aiRes = json_decode((string) app(CommitSubmissionGradeTool::class)->handle(new AiToolRequest([
        'submission_id' => $boundedSub->id,
        'points' => 101,
        'feedback' => 'AI over',
    ])), true);
    expect($aiRes['error'] ?? false)->toBeTrue()
        ->and($boundedSub->fresh()->points)->toBeNull();

    // MCP Tool: 101 -> error
    $mcpFaculty = $fx['facultyUserA']->fresh();
    $mcpFacultyToken = $mcpFaculty->createToken('MCP Grade', ['mcp:read', 'mcp:write']);
    $mcpFaculty->withAccessToken($mcpFacultyToken->accessToken);
    KoAkademyServer::actingAs($mcpFaculty)
        ->tool(GradeAssignmentSubmissionTool::class, [
            'submission_id' => $boundedSub->id,
            'points' => 101,
            'confirm' => true,
            'idempotency_key' => 'grade-over-101',
        ])
        ->assertOk()
        ->assertSee('cannot exceed post total_points');
    expect($boundedSub->fresh()->points)->toBeNull();

    // Valid grade via Mobile Faculty API updates feedback and is visible to student
    Sanctum::actingAs($fx['facultyUserA'], ['*']);
    $this->postJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts/{$boundedPost->id}/submissions/{$boundedSub->id}/grade", [
        'points' => 92,
        'feedback' => 'Solid solution',
    ])->assertOk()
        ->assertJsonPath('data.points', 92)
        ->assertJsonPath('data.feedback', 'Solid solution');

    Sanctum::actingAs($fx['studentUserA'], ['*']);
    $studentPosts = $this->getJson("/api/v1/student/classes/{$fx['classA']->id}")
        ->assertOk()
        ->json('data.posts');
    $matched = collect($studentPosts)->firstWhere('id', $boundedPost->id);
    expect($matched['my_submission']['points'])->toBe(92)
        ->and($matched['my_submission']['feedback'])->toBe('Solid solution');
});

it('enforces due_at, late_policy variants, class settings fallback, and duplicate single-submission constraints cleanly', function (): void {
    $fx = setupLmsChallengerFixture();
    Sanctum::actingAs($fx['studentUserA'], ['*']);

    // 1. late_policy = block past due_at -> 422
    $blockedPost = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Blocked Late Post',
        'type' => ClassPostType::Assignment,
        'due_at' => now()->subHour(),
        'late_policy' => LatePolicy::Block->value,
    ]);
    $this->postJson("/api/v1/student/classes/{$fx['classA']->id}/posts/{$blockedPost->id}/submit", [
        'content' => 'Late attempt',
    ])->assertUnprocessable()->assertJsonValidationErrors(['due_at']);

    // 2. late_policy = mark_late past due_at -> 201 with is_late = true
    $markLatePost = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Mark Late Post',
        'type' => ClassPostType::Activity,
        'due_at' => now()->subHour(),
        'late_policy' => LatePolicy::MarkLate->value,
    ]);
    $this->postJson("/api/v1/student/classes/{$fx['classA']->id}/posts/{$markLatePost->id}/submit", [
        'content' => 'Submitted late',
    ])->assertCreated()
        ->assertJsonPath('data.is_late', true);

    // Duplicate single-submission enforcement -> 422
    $this->postJson("/api/v1/student/classes/{$fx['classA']->id}/posts/{$markLatePost->id}/submit", [
        'content' => 'Second attempt',
    ])->assertUnprocessable()->assertJsonValidationErrors(['submission']);

    // 3. late_policy = allow past due_at -> 201 with is_late = false
    $allowPost = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Allow Late Post',
        'type' => ClassPostType::Quiz,
        'due_at' => now()->subHour(),
        'late_policy' => LatePolicy::Allow->value,
    ]);
    $this->postJson("/api/v1/student/classes/{$fx['classA']->id}/posts/{$allowPost->id}/submit", [
        'content' => 'Allowed late',
    ])->assertCreated()
        ->assertJsonPath('data.is_late', false);

    // 4. Fallback to class.settings.allow_late_submissions when post.late_policy is null
    $fx['classA']->update(['settings' => [...Classes::getDefaultSettings(), 'allow_late_submissions' => true]]);
    $fallbackAllowPost = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Class Setting Fallback Mark Late',
        'type' => ClassPostType::Assignment,
        'due_at' => now()->subHour(),
        'late_policy' => null,
    ]);
    $this->postJson("/api/v1/student/classes/{$fx['classA']->id}/posts/{$fallbackAllowPost->id}/submit", [
        'content' => 'Fallback late',
    ])->assertCreated()
        ->assertJsonPath('data.is_late', true);

    $fx['classA']->update(['settings' => [...Classes::getDefaultSettings(), 'allow_late_submissions' => false]]);
    $fallbackBlockPost = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Class Setting Fallback Block',
        'type' => ClassPostType::Assignment,
        'due_at' => now()->subHour(),
        'late_policy' => null,
    ]);
    $this->postJson("/api/v1/student/classes/{$fx['classA']->id}/posts/{$fallbackBlockPost->id}/submit", [
        'content' => 'Fallback block',
    ])->assertUnprocessable()->assertJsonValidationErrors(['due_at']);
});

it('converts concurrent double-submit unique constraint races into ValidationException instead of 500', function (): void {
    $fx = setupLmsChallengerFixture();

    $racePost = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Race Post',
        'type' => ClassPostType::Assignment,
        'due_at' => now()->addDay(),
    ]);
    ClassPostSubmission::creating(function () use ($racePost, $fx): void {
        if (ClassPostSubmission::query()->where('class_post_id', $racePost->id)->where('student_id', $fx['studentA']->id)->doesntExist()) {
            ClassPostSubmission::withoutEvents(fn () => ClassPostSubmission::query()->create([
                'class_post_id' => $racePost->id,
                'student_id' => $fx['studentA']->id,
                'content' => 'Concurrent winner',
                'status' => 'submitted',
                'submitted_at' => now(),
            ]));
        }
    });

    try {
        expect(fn () => app(SubmissionService::class)->submit(
            class: $fx['classA'],
            post: $racePost,
            student: $fx['studentA'],
            content: 'Concurrent loser',
        ))->toThrow(ValidationException::class);
    } finally {
        ClassPostSubmission::flushEventListeners();
    }
});

it('fails closed across mobile classroom APIs and omits lms.classroom capability when disabled', function (): void {
    $fx = setupLmsChallengerFixture();

    Storage::disk('private')->put('class-post-attachments/gated.pdf', '%PDF-gated');
    $post = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'Gated Post',
        'type' => ClassPostType::Assignment,
        'attachments' => ['class-post-attachments/gated.pdf'],
    ]);
    $sub = ClassPostSubmission::create([
        'class_post_id' => $post->id,
        'student_id' => $fx['studentA']->id,
        'content' => 'Work',
        'status' => 'submitted',
    ]);

    config(['mobile.lms_classroom_enabled' => false]);

    $caps = $this->getJson('/api/v1/public/mobile-config')
        ->assertOk()
        ->json('capabilities');
    expect($caps)->not->toContain('lms.classroom');

    Sanctum::actingAs($fx['studentUserA'], ['*']);
    $this->getJson('/api/v1/student/classes')->assertForbidden()->assertJsonPath('code', 'CAPABILITY_DISABLED');
    $this->getJson("/api/v1/student/classes/{$fx['classA']->id}")->assertForbidden()->assertJsonPath('code', 'CAPABILITY_DISABLED');
    $this->postJson("/api/v1/student/classes/{$fx['classA']->id}/posts/{$post->id}/submit", ['content' => 'x'])
        ->assertForbidden()->assertJsonPath('code', 'CAPABILITY_DISABLED');
    $this->getJson("/api/v1/student/classes/{$fx['classA']->id}/posts/attachments/gated.pdf")
        ->assertForbidden()->assertJsonPath('code', 'CAPABILITY_DISABLED');

    Sanctum::actingAs($fx['facultyUserA'], ['*']);
    $this->getJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts")->assertForbidden()->assertJsonPath('code', 'CAPABILITY_DISABLED');
    $this->postJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts", [
        'title' => 'x',
        'type' => 'announcement',
    ])->assertForbidden()->assertJsonPath('code', 'CAPABILITY_DISABLED');
    $this->putJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts/{$post->id}", ['title' => 'y'])
        ->assertForbidden()->assertJsonPath('code', 'CAPABILITY_DISABLED');
    $this->deleteJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts/{$post->id}")
        ->assertForbidden()->assertJsonPath('code', 'CAPABILITY_DISABLED');
    $this->getJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts/{$post->id}/submissions")
        ->assertForbidden()->assertJsonPath('code', 'CAPABILITY_DISABLED');
    $this->postJson("/api/v1/faculty/classes/{$fx['classA']->id}/posts/{$post->id}/submissions/{$sub->id}/grade", ['points' => 10])
        ->assertForbidden()->assertJsonPath('code', 'CAPABILITY_DISABLED');
});

it('rejects cross-tenant arbitrary private disk path injection via Web post update attachments', function (): void {
    $fx = setupLmsChallengerFixture();

    Storage::disk('private')->put('class-post-attachments/own-file.pdf', '%PDF-own');
    Storage::disk('private')->put('class-post-attachments/other-school-secret.pdf', '%PDF-other-school-secret');

    ClassPost::create([
        'class_id' => $fx['classB']->id,
        'title' => 'School B Secret Post',
        'type' => ClassPostType::Announcement,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'attachments' => [[
            'name' => 'other-school-secret.pdf',
            'path' => 'class-post-attachments/other-school-secret.pdf',
            'url' => route('classes.posts.attachments.download', [$fx['classB']->id, 'other-school-secret.pdf']),
            'kind' => 'file',
        ]],
    ]);

    $postA = ClassPost::create([
        'class_id' => $fx['classA']->id,
        'title' => 'School A Assignment',
        'content' => 'Body',
        'type' => ClassPostType::Assignment,
        'instruction' => 'Do work',
        'audience_mode' => 'all_students',
        'total_points' => 100,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'attachments' => [[
            'name' => 'own-file.pdf',
            'path' => 'class-post-attachments/own-file.pdf',
            'url' => route('classes.posts.attachments.download', [$fx['classA']->id, 'own-file.pdf']),
            'kind' => 'file',
        ]],
    ]);

    // Attacker (School A faculty) tries to inject School B's private path (both via path and via URL basename)
    $this->actingAs($fx['facultyUserA'])
        ->put(route('faculty.classes.posts.update', [$fx['classA'], $postA]), [
            'title' => 'School A Assignment',
            'content' => 'Body',
            'type' => 'assignment',
            'instruction' => 'Do work',
            'audience_mode' => 'all_students',
            'total_points' => 100,
            'attachments' => [
                [
                    'name' => 'own-file.pdf',
                    'url' => route('classes.posts.attachments.download', [$fx['classA']->id, 'own-file.pdf']),
                    'kind' => 'file',
                ],
                [
                    'name' => 'stolen.pdf',
                    'path' => 'class-post-attachments/other-school-secret.pdf',
                    'url' => 'https://attacker.test/classes/'.$fx['classA']->id.'/posts/attachments/other-school-secret.pdf',
                    'kind' => 'file',
                ],
            ],
        ])
        ->assertRedirect();

    $updatedAttachments = $postA->fresh()->attachments ?? [];
    $storedPaths = collect($updatedAttachments)->pluck('path')->filter()->values()->all();

    expect($storedPaths)->toBe(['class-post-attachments/own-file.pdf'])
        ->not->toContain('class-post-attachments/other-school-secret.pdf');

    // Cannot download School B's file through School A's class route
    $this->actingAs($fx['facultyUserA'])
        ->get(route('classes.posts.attachments.download', [$fx['classA']->id, 'other-school-secret.pdf']))
        ->assertNotFound();

    // Clearing postA attachments or deleting postA must never delete School B's file
    $this->actingAs($fx['facultyUserA'])
        ->put(route('faculty.classes.posts.update', [$fx['classA'], $postA]), [
            'title' => 'School A Assignment',
            'content' => 'Body',
            'type' => 'assignment',
            'instruction' => 'Do work',
            'audience_mode' => 'all_students',
            'total_points' => 100,
            'attachments' => [],
        ])
        ->assertRedirect();

    Storage::disk('private')->assertExists('class-post-attachments/other-school-secret.pdf');
});
