<?php

declare(strict_types=1);

use App\Ai\Tools\CommitSubmissionGradeTool;
use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Enums\UserRole;
use App\Features\Toggles\StudentClasses;
use App\Http\Controllers\ClassPostAttachmentController;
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
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Tools\Request as AiToolRequest;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    Storage::fake('private');
    Storage::fake('public');

    Feature::activateForEveryone(StudentClasses::class);

    config([
        'activitylog.enabled' => false,
        'api.mcp.enabled' => true,
        'api.mcp.write_enabled' => true,
        'mobile.lms_classroom_enabled' => true,
    ]);

    $schoolYear = now()->year.' - '.(now()->year + 1);

    GeneralSetting::query()->create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'KoAkademy Test Campus',
    ]);
    GeneralSettingsService::flushGlobalSetting();

    $this->schoolA = School::factory()->create(['is_active' => true]);
    $this->schoolB = School::factory()->create(['is_active' => true]);

    app(TenantContext::class)->setCurrentSchool($this->schoolA);

    $this->courseA = Course::factory()->create(['school_id' => $this->schoolA->id, 'code' => 'BSCS']);
    $this->subjectA = Subject::factory()->create([
        'school_id' => $this->schoolA->id,
        'course_id' => $this->courseA->id,
        'code' => 'CS201',
        'title' => 'Data Structures',
    ]);

    $this->facultyA = Faculty::factory()->create([
        'school_id' => $this->schoolA->id,
        'first_name' => 'Marisol',
        'last_name' => 'Cruz',
        'email' => 'faculty-a-lms@koakademy.test',
    ]);
    $this->facultyUserA = User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $this->schoolA->id,
        'email' => $this->facultyA->email,
        'record_id' => $this->facultyA->id,
        'faculty_id_number' => $this->facultyA->faculty_id_number,
    ]);

    $this->otherFacultyA = Faculty::factory()->create([
        'school_id' => $this->schoolA->id,
        'email' => 'faculty-other-a@koakademy.test',
    ]);
    $this->otherFacultyUserA = User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $this->schoolA->id,
        'email' => $this->otherFacultyA->email,
        'record_id' => $this->otherFacultyA->id,
        'faculty_id_number' => $this->otherFacultyA->faculty_id_number,
    ]);

    $this->classA = Classes::factory()->create([
        'school_id' => $this->schoolA->id,
        'faculty_id' => (string) $this->facultyA->id,
        'subject_id' => $this->subjectA->id,
        'subject_code' => 'CS201',
        'section' => 'CS-2A',
        'school_year' => $schoolYear,
        'semester' => 1,
        'settings' => [
            'allow_late_submissions' => false,
        ],
    ]);

    $this->studentA = Student::factory()->create([
        'school_id' => $this->schoolA->id,
        'institution_id' => $this->schoolA->id,
        'course_id' => $this->courseA->id,
        'email' => 'student-a-lms@koakademy.test',
    ]);
    $this->studentUserA = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->schoolA->id,
        'email' => $this->studentA->email,
        'record_id' => $this->studentA->id,
    ]);
    $this->studentA->update(['user_id' => $this->studentUserA->id]);

    $this->enrollmentA = ClassEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'class_id' => $this->classA->id,
        'student_id' => $this->studentA->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
    ]);

    $this->facultyB = Faculty::factory()->create([
        'school_id' => $this->schoolB->id,
        'email' => 'faculty-b-lms@koakademy.test',
    ]);
    $this->classB = Classes::factory()->create([
        'school_id' => $this->schoolB->id,
        'faculty_id' => (string) $this->facultyB->id,
        'subject_code' => 'IT101',
        'section' => 'IT-1A',
        'school_year' => $schoolYear,
        'semester' => 1,
    ]);
    $this->studentB = Student::factory()->create([
        'school_id' => $this->schoolB->id,
        'institution_id' => $this->schoolB->id,
        'email' => 'student-b-lms@koakademy.test',
    ]);
    $this->studentUserB = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->schoolB->id,
        'email' => $this->studentB->email,
        'record_id' => $this->studentB->id,
    ]);
    $this->studentB->update(['user_id' => $this->studentUserB->id]);
    $this->enrollmentB = ClassEnrollment::factory()->create([
        'school_id' => $this->schoolB->id,
        'class_id' => $this->classB->id,
        'student_id' => $this->studentB->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
    ]);
});

it('separates publication_status from workflow status while maintaining legacy ClassPost status compatibility', function (): void {
    // Legacy ClassPost::create(['status' => 'draft' | 'published']) compatibility
    $legacyDraft = ClassPost::query()->create([
        'class_id' => $this->classA->id,
        'title' => 'Legacy Draft',
        'content' => 'Hidden draft',
        'type' => ClassPostType::Announcement->value,
        'status' => 'draft',
    ]);
    $legacyPublished = ClassPost::query()->create([
        'class_id' => $this->classA->id,
        'title' => 'Legacy Published',
        'content' => 'Visible published',
        'type' => ClassPostType::Announcement->value,
        'status' => 'published',
    ]);

    expect($legacyDraft->publication_status)->toBe(ClassPostPublicationStatus::Draft->value)
        ->and($legacyDraft->status)->toBe('backlog')
        ->and($legacyPublished->publication_status)->toBe(ClassPostPublicationStatus::Published->value)
        ->and($legacyPublished->status)->toBe('backlog');

    // Web FacultyClassController requires published_at when scheduled
    $this->actingAs($this->facultyUserA)
        ->post("/faculty/classes/{$this->classA->id}/posts", [
            'title' => 'Scheduled Missing Timestamp',
            'content' => 'Needs published_at',
            'type' => 'announcement',
            'publication_status' => 'scheduled',
            'status' => 'in_progress',
        ])
        ->assertSessionHasErrors(['published_at']);

    // Create scheduled post (future) + archived post + published post with workflow status
    $futureScheduled = ClassPost::query()->create([
        'class_id' => $this->classA->id,
        'title' => 'Future Scheduled Lab',
        'content' => 'Not visible yet',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => ClassPostPublicationStatus::Scheduled->value,
        'published_at' => now()->addHours(2),
        'status' => 'in_progress',
    ]);
    $pastScheduled = ClassPost::query()->create([
        'class_id' => $this->classA->id,
        'title' => 'Past Scheduled Lab',
        'content' => 'Already went live',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => ClassPostPublicationStatus::Scheduled->value,
        'published_at' => now()->subMinutes(10),
        'status' => 'review',
    ]);
    $archivedDone = ClassPost::query()->create([
        'class_id' => $this->classA->id,
        'title' => 'Archived Done Task',
        'content' => 'Hidden after archiving',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => ClassPostPublicationStatus::Archived->value,
        'status' => 'done',
    ]);

    Sanctum::actingAs($this->studentUserA, ['mobile:read', 'mobile:write']);
    $visibleTitles = collect(
        $this->getJson("/api/v1/student/classes/{$this->classA->id}")
            ->assertOk()
            ->json('data.posts')
    )->pluck('title')->all();

    expect($visibleTitles)
        ->toContain('Legacy Published', 'Past Scheduled Lab')
        ->not->toContain('Legacy Draft', 'Future Scheduled Lab', 'Archived Done Task');

    // MCP ManageClassPostTool keeps publication_status and workflow status independent
    $this->facultyUserA->createToken('mcp', ['mcp:read', 'mcp:write']);
    KoAkademyServer::actingAs($this->facultyUserA)
        ->tool(ManageClassPostTool::class, [
            'action' => 'create',
            'class_id' => $this->classA->id,
            'title' => 'MCP Published Review Task',
            'content' => 'Check status separation',
            'type' => 'assignment',
            'publication_status' => 'published',
            'status' => 'review',
            'total_points' => 40,
            'idempotency_key' => 'mcp-pub-sep-1',
        ])
        ->assertOk();

    $mcpPost = ClassPost::query()->where('title', 'MCP Published Review Task')->firstOrFail();
    expect($mcpPost->publication_status)->toBe('published')
        ->and($mcpPost->status)->toBe('review');
});

it('unifies grade validation and feedback across Web, API, MCP, and AI including null total_points', function (): void {
    $ungradedCapPost = ClassPost::query()->create([
        'class_id' => $this->classA->id,
        'title' => 'Formative Reflection',
        'content' => 'No fixed max score',
        'type' => ClassPostType::Activity->value,
        'publication_status' => 'published',
        'total_points' => null,
    ]);
    $cappedPost = ClassPost::query()->create([
        'class_id' => $this->classA->id,
        'title' => 'Midterm Project',
        'content' => 'Max 100 points',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => 'published',
        'total_points' => 100,
    ]);

    $subNullCap = ClassPostSubmission::query()->create([
        'class_post_id' => $ungradedCapPost->id,
        'student_id' => $this->studentA->id,
        'content' => 'My reflection',
        'status' => 'submitted',
        'submitted_at' => now(),
    ]);
    $subCapped = ClassPostSubmission::query()->create([
        'class_post_id' => $cappedPost->id,
        'student_id' => $this->studentA->id,
        'content' => 'My project',
        'status' => 'submitted',
        'submitted_at' => now(),
    ]);

    // 1. Web FacultyClassController: total_points = null works + feedback saved; 101 rejected on 100-cap
    $this->actingAs($this->facultyUserA)
        ->post("/faculty/classes/{$this->classA->id}/posts/{$ungradedCapPost->id}/submissions/{$subNullCap->id}/grade", [
            'points' => 42,
            'feedback' => 'Web feedback on null total_points.',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($subNullCap->fresh()->points)->toBe(42)
        ->and($subNullCap->fresh()->feedback)->toBe('Web feedback on null total_points.')
        ->and($subNullCap->fresh()->status)->toBe('graded');

    $this->actingAs($this->facultyUserA)
        ->post("/faculty/classes/{$this->classA->id}/posts/{$cappedPost->id}/submissions/{$subCapped->id}/grade", [
            'points' => 101,
            'feedback' => 'Should fail',
        ])
        ->assertSessionHasErrors(['points']);

    // 2. API FacultyClassApiController
    Sanctum::actingAs($this->facultyUserA, ['mobile:read', 'mobile:write']);
    $this->postJson("/api/v1/faculty/classes/{$this->classA->id}/posts/{$cappedPost->id}/submissions/{$subCapped->id}/grade", [
        'points' => 101,
        'feedback' => 'Too high',
    ])->assertUnprocessable()->assertJsonValidationErrors(['points']);

    $this->postJson("/api/v1/faculty/classes/{$this->classA->id}/posts/{$ungradedCapPost->id}/submissions/{$subNullCap->id}/grade", [
        'points' => 55,
        'feedback' => 'API feedback updated.',
    ])->assertOk()
        ->assertJsonPath('data.points', 55)
        ->assertJsonPath('data.feedback', 'API feedback updated.');

    // 3. MCP GradeAssignmentSubmissionTool
    $facultyMcpToken = $this->facultyUserA->createToken('mcp-grade', ['mcp:read', 'mcp:write']);
    $this->facultyUserA->withAccessToken($facultyMcpToken->accessToken);
    KoAkademyServer::actingAs($this->facultyUserA)
        ->tool(GradeAssignmentSubmissionTool::class, [
            'submission_id' => $subCapped->id,
            'points' => 101,
            'feedback' => 'Exceeds cap',
            'confirm' => true,
            'idempotency_key' => 'mcp-grade-over-1',
        ])
        ->assertOk()
        ->assertSee('cannot exceed');

    KoAkademyServer::actingAs($this->facultyUserA)
        ->tool(GradeAssignmentSubmissionTool::class, [
            'submission_id' => $subNullCap->id,
            'points' => 60,
            'feedback' => 'MCP feedback recorded.',
            'confirm' => true,
            'idempotency_key' => 'mcp-grade-null-1',
        ])
        ->assertOk()
        ->assertSee('MCP feedback recorded.');

    // 4. AI CommitSubmissionGradeTool
    $this->actingAs($this->facultyUserA);
    $aiTool = new CommitSubmissionGradeTool;
    $aiOver = json_decode((string) $aiTool->handle(new AiToolRequest([
        'submission_id' => $subCapped->id,
        'points' => 101,
        'feedback' => 'Over cap',
    ])), true);
    expect($aiOver['error'])->toBeTrue();

    $aiOk = json_decode((string) $aiTool->handle(new AiToolRequest([
        'submission_id' => $subCapped->id,
        'points' => 94,
        'feedback' => 'AI feedback published to student.',
    ])), true);
    expect($aiOk['success'])->toBeTrue()
        ->and($aiOk['points'])->toBe(94)
        ->and($aiOk['feedback'])->toBe('AI feedback published to student.');

    // 5. Student surfaces all receive feedback (Web Inertia, API V1, and MCP)
    $this->actingAs($this->studentUserA)
        ->get("/student/classes/{$this->classA->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('student/classes/show')
            ->has('posts', 2)
            ->where('posts', function ($posts) use ($cappedPost, $ungradedCapPost): bool {
                $byId = collect($posts)->keyBy('id');

                return ($byId[$cappedPost->id]['my_submission']['feedback'] ?? null) === 'AI feedback published to student.'
                    && ($byId[$ungradedCapPost->id]['my_submission']['feedback'] ?? null) === 'MCP feedback recorded.';
            })
        );

    Sanctum::actingAs($this->studentUserA, ['mobile:read']);
    $apiPosts = collect(
        $this->getJson("/api/v1/student/classes/{$this->classA->id}")
            ->assertOk()
            ->json('data.posts')
    )->keyBy('id');

    expect($apiPosts[$cappedPost->id]['my_submission']['feedback'])->toBe('AI feedback published to student.')
        ->and($apiPosts[$ungradedCapPost->id]['my_submission']['feedback'])->toBe('MCP feedback recorded.');

    $studentMcpToken = $this->studentUserA->createToken('mcp-student', ['mcp:read']);
    $this->studentUserA->withAccessToken($studentMcpToken->accessToken);
    KoAkademyServer::actingAs($this->studentUserA)
        ->tool(GetStudentClassPostsAndAssignmentsTool::class, [
            'class_id' => $this->classA->id,
        ])
        ->assertOk()
        ->assertSee('AI feedback published to student.')
        ->assertSee('MCP feedback recorded.');
});

it('fixes P0 cross-school admin attachment access, student resolution integrity, and visibility checks on downloads', function (): void {
    Storage::disk('private')->put('class-post-attachments/p0-post.pdf', '%PDF-post');
    Storage::disk('private')->put('class-post-submissions/p0-sub.pdf', '%PDF-sub');

    $post = ClassPost::query()->create([
        'class_id' => $this->classA->id,
        'title' => 'P0 Security Lab',
        'content' => 'Attachment security check',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => 'published',
        'attachments' => [
            [
                'name' => 'p0-post.pdf',
                'path' => 'class-post-attachments/p0-post.pdf',
                'url' => "/classes/{$this->classA->id}/posts/attachments/p0-post.pdf",
                'kind' => 'file',
            ],
        ],
    ]);
    $submission = ClassPostSubmission::query()->create([
        'class_post_id' => $post->id,
        'student_id' => $this->studentA->id,
        'content' => 'See attached',
        'attachments' => [
            [
                'name' => 'p0-sub.pdf',
                'path' => 'class-post-submissions/p0-sub.pdf',
                'url' => "/classes/{$this->classA->id}/posts/{$post->id}/submissions/attachments/p0-sub.pdf",
                'kind' => 'file',
            ],
        ],
        'status' => 'submitted',
        'submitted_at' => now(),
    ]);

    // Cross-school portal staff (canAccessAdminPortal() === true, school_id = schoolB) must be blocked (404 on tenant-scoped route + 403 at controller/policy)
    $registrarSchoolB = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->schoolB->id,
    ]);
    expect($registrarSchoolB->canAccessAdminPortal())->toBeTrue();

    $this->actingAs($registrarSchoolB)
        ->get("/classes/{$this->classA->id}/posts/attachments/p0-post.pdf")
        ->assertNotFound();

    $this->actingAs($registrarSchoolB)
        ->get("/classes/{$this->classA->id}/posts/{$post->id}/submissions/attachments/p0-sub.pdf")
        ->assertNotFound();

    // Even if $classA is passed directly (bypassing SchoolScope), policy + ClassPostAttachmentController reject with 403
    $policy = app(ClassPostPolicy::class);
    expect($policy->hasSchoolScopedAdminAccess($registrarSchoolB, $this->classA))->toBeFalse();
    $reqAsSchoolB = Request::create("/classes/{$this->classA->id}/posts/attachments/p0-post.pdf", 'GET');
    $reqAsSchoolB->setUserResolver(static fn () => $registrarSchoolB);
    expect(fn () => app(ClassPostAttachmentController::class)->downloadPostAttachment($reqAsSchoolB, $this->classA, 'p0-post.pdf'))
        ->toThrow(HttpException::class);
    expect(fn () => app(ClassPostAttachmentController::class)->downloadSubmissionAttachment($reqAsSchoolB, $this->classA, $post, 'p0-sub.pdf'))
        ->toThrow(HttpException::class);

    // Same-school admin/registrar is allowed
    $adminSchoolA = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->schoolA->id,
    ]);
    app(TenantContext::class)->setCurrentSchool($this->schoolA);
    $this->actingAs($adminSchoolA)
        ->get("/classes/{$this->classA->id}/posts/attachments/p0-post.pdf")
        ->assertOk();
    $this->actingAs($adminSchoolA)
        ->get("/classes/{$this->classA->id}/posts/{$post->id}/submissions/attachments/p0-sub.pdf")
        ->assertOk();

    // Student with mismatched record_id (email doesn't match studentA) cannot hijack studentA
    $spoofedStudentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->schoolA->id,
        'email' => 'attacker@koakademy.test',
        'record_id' => $this->studentA->id,
    ]);
    $this->actingAs($spoofedStudentUser)
        ->get("/student/classes/{$this->classA->id}")
        ->assertNotFound();

    Sanctum::actingAs($spoofedStudentUser, ['mobile:read', 'mobile:write']);
    $this->getJson('/api/v1/student/classes')->assertNotFound();
    $this->getJson("/api/v1/student/classes/{$this->classA->id}")->assertNotFound();

    // Student can download own submission attachment while post is published
    $this->actingAs($this->studentUserA)
        ->get("/classes/{$this->classA->id}/posts/{$post->id}/submissions/attachments/p0-sub.pdf")
        ->assertOk();

    // Reverted to draft -> student download blocked (403)
    $post->update(['publication_status' => 'draft']);
    $this->actingAs($this->studentUserA)
        ->get("/classes/{$this->classA->id}/posts/{$post->id}/submissions/attachments/p0-sub.pdf")
        ->assertForbidden();

    // Dropped enrollment -> student denied across Web, API, and Attachment controller
    $post->update(['publication_status' => 'published']);
    $this->enrollmentA->update(['enrollment_status' => ClassEnrollment::STATUS_DROPPED]);

    $this->actingAs($this->studentUserA)
        ->get("/student/classes/{$this->classA->id}")
        ->assertForbidden();

    Sanctum::actingAs($this->studentUserA, ['mobile:read']);
    $this->getJson("/api/v1/student/classes/{$this->classA->id}")->assertForbidden();
    $this->actingAs($this->studentUserA)
        ->get("/classes/{$this->classA->id}/posts/attachments/p0-post.pdf")
        ->assertForbidden();
});

it('unifies attachment JSON schema across Web and API V1 ClassPostController while preserving compatibility', function (): void {
    Sanctum::actingAs($this->facultyUserA, ['*']);

    $created = $this->postJson('/api/class-posts', [
        'class_id' => $this->classA->id,
        'title' => 'Normalized API Post',
        'content' => 'File upload via API',
        'type' => ClassPostType::Assignment->value,
        'attachments' => [
            UploadedFile::fake()->create('guide.pdf', 64, 'application/pdf'),
        ],
    ])->assertCreated();

    $postId = (int) $created->json('data.id');
    $createdAttachments = $created->json('data.attachments');
    expect($createdAttachments)->toHaveCount(1)
        ->and($createdAttachments[0])->toHaveKeys(['name', 'path', 'url', 'kind'])
        ->and($createdAttachments[0]['name'])->toBe('guide.pdf')
        ->and($createdAttachments[0]['kind'])->toBe('file')
        ->and($createdAttachments[0]['path'])->toStartWith('class-post-attachments/');

    Storage::disk('private')->assertExists($createdAttachments[0]['path']);

    // Title-only PUT preserves attachments
    $this->putJson("/api/class-posts/{$postId}", [
        'title' => 'Normalized API Post Renamed',
    ])->assertOk()
        ->assertJsonPath('data.title', 'Normalized API Post Renamed')
        ->assertJsonCount(1, 'data.attachments')
        ->assertJsonPath('data.attachments.0.path', $createdAttachments[0]['path']);

    // Appending attachment returns string path in data.new_attachments AND normalized object in data.post.attachments
    $uploadResp = $this->postJson("/api/class-posts/{$postId}/attachments", [
        'attachments' => [
            UploadedFile::fake()->create('rubric.pdf', 32, 'application/pdf'),
        ],
    ])->assertOk();

    $newPath = $uploadResp->json('data.new_attachments.0');
    expect($newPath)->toBeString()->toStartWith('class-post-attachments/')
        ->and($uploadResp->json('data.post.attachments'))->toHaveCount(2)
        ->and($uploadResp->json('data.post.attachments.1.name'))->toBe('rubric.pdf')
        ->and($uploadResp->json('data.post.attachments.1.kind'))->toBe('file');
});

it('enforces normalized due_at, late_policy, class fallback, and single-submission invariant', function (): void {
    $blockPost = ClassPost::query()->create([
        'class_id' => $this->classA->id,
        'title' => 'Strict Deadline Lab',
        'content' => 'Blocked after due_at',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => 'published',
        'due_at' => now()->subHours(3),
        'late_policy' => 'block',
    ]);
    $markLatePost = ClassPost::query()->create([
        'class_id' => $this->classA->id,
        'title' => 'Mark Late Lab',
        'content' => 'Accepted as late',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => 'published',
        'due_at' => now()->subHours(2),
        'late_policy' => 'mark_late',
    ]);
    $allowPost = ClassPost::query()->create([
        'class_id' => $this->classA->id,
        'title' => 'Allow Late Lab',
        'content' => 'Accepted on time without late flag',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => 'published',
        'due_at' => now()->subHours(2),
        'late_policy' => 'allow',
    ]);
    $fallbackPost = ClassPost::query()->create([
        'class_id' => $this->classA->id,
        'title' => 'Class Setting Fallback Lab',
        'content' => 'Uses class allow_late_submissions',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => 'published',
        'due_at' => now()->subHour(),
        'late_policy' => null,
    ]);
    $announcement = ClassPost::query()->create([
        'class_id' => $this->classA->id,
        'title' => 'Plain Notice',
        'content' => 'Not submittable',
        'type' => ClassPostType::Announcement->value,
        'publication_status' => 'published',
    ]);

    Sanctum::actingAs($this->studentUserA, ['mobile:read', 'mobile:write']);

    // Announcement rejected
    $this->postJson("/api/v1/student/classes/{$this->classA->id}/posts/{$announcement->id}/submit", [
        'content' => 'Attempt',
    ])->assertUnprocessable()->assertJsonValidationErrors(['post']);

    // Empty submission rejected
    $this->postJson("/api/v1/student/classes/{$this->classA->id}/posts/{$allowPost->id}/submit", [
        'content' => '   ',
    ])->assertUnprocessable()->assertJsonValidationErrors(['content']);

    // Block policy rejects overdue submission
    $this->postJson("/api/v1/student/classes/{$this->classA->id}/posts/{$blockPost->id}/submit", [
        'content' => 'Too late',
    ])->assertUnprocessable()->assertJsonValidationErrors(['due_at']);

    // Fallback when class allow_late_submissions=false blocks; when true, marks late
    $this->postJson("/api/v1/student/classes/{$this->classA->id}/posts/{$fallbackPost->id}/submit", [
        'content' => 'Blocked initially',
    ])->assertUnprocessable()->assertJsonValidationErrors(['due_at']);

    $this->classA->update(['settings' => ['allow_late_submissions' => true]]);
    $this->postJson("/api/v1/student/classes/{$this->classA->id}/posts/{$fallbackPost->id}/submit", [
        'content' => 'Now marked late',
    ])->assertCreated()
        ->assertJsonPath('data.is_late', true);

    // mark_late -> is_late = true; duplicate blocked
    $this->postJson("/api/v1/student/classes/{$this->classA->id}/posts/{$markLatePost->id}/submit", [
        'content' => 'Late work',
    ])->assertCreated()
        ->assertJsonPath('data.is_late', true);

    $this->postJson("/api/v1/student/classes/{$this->classA->id}/posts/{$markLatePost->id}/submit", [
        'content' => 'Second attempt',
    ])->assertUnprocessable()->assertJsonValidationErrors(['submission']);

    // allow -> is_late = false
    $this->postJson("/api/v1/student/classes/{$this->classA->id}/posts/{$allowPost->id}/submit", [
        'content' => 'Grace window work',
    ])->assertCreated()
        ->assertJsonPath('data.is_late', false);
});

it('exposes lms.classroom capability, enforces fail-closed gating, and runs full V1 faculty and student API flows', function (): void {
    // 1. Mobile config exposes lms.classroom
    $this->getJson('/api/v1/public/mobile-config')
        ->assertOk()
        ->assertJsonPath('capabilities', fn (array $caps): bool => in_array('lms.classroom', $caps, true));

    // 2. Faculty V1 API CRUD + ownership check
    Sanctum::actingAs($this->otherFacultyUserA, ['mobile:read', 'mobile:write']);
    $this->getJson("/api/v1/faculty/classes/{$this->classA->id}/posts")->assertForbidden();

    Sanctum::actingAs($this->facultyUserA, ['mobile:read', 'mobile:write']);
    $createResp = $this->post("/api/v1/faculty/classes/{$this->classA->id}/posts", [
        'title' => 'Mobile V1 Assignment',
        'content' => 'Implement BFS and DFS.',
        'instruction' => 'Attach your PDF walkthrough.',
        'type' => 'assignment',
        'publication_status' => 'published',
        'status' => 'in_progress',
        'due_at' => now()->addDays(2)->toIso8601String(),
        'late_policy' => 'mark_late',
        'total_points' => 100,
        'attachments' => [
            UploadedFile::fake()->create('bfs-spec.pdf', 40, 'application/pdf'),
        ],
    ])->assertCreated();

    $postId = (int) $createResp->json('data.id');
    $postAttachmentUrl = $createResp->json('data.attachments.0.url');
    expect($postAttachmentUrl)->toContain("/api/v1/faculty/classes/{$this->classA->id}/posts/attachments/");

    $this->getJson("/api/v1/faculty/classes/{$this->classA->id}/posts")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.submission_count', 0);

    $this->patchJson("/api/v1/faculty/classes/{$this->classA->id}/posts/{$postId}", [
        'title' => 'Mobile V1 Assignment Updated',
        'type' => 'assignment',
    ])->assertOk()
        ->assertJsonPath('data.title', 'Mobile V1 Assignment Updated');

    // 3. Student V1 API overview, due_soon, workspace, multipart submit, and Bearer attachment downloads
    Sanctum::actingAs($this->studentUserA, ['mobile:read', 'mobile:write']);

    $this->getJson('/api/v1/student/classes')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->classA->id)
        ->assertJsonPath('data.0.pending_assignments_count', 1)
        ->assertJsonCount(1, 'due_soon')
        ->assertJsonPath('due_soon.0.post_id', $postId);

    $workspace = $this->getJson("/api/v1/student/classes/{$this->classA->id}")
        ->assertOk()
        ->assertJsonPath('data.class.id', $this->classA->id)
        ->assertJsonPath('data.posts.0.id', $postId)
        ->assertJsonPath('data.posts.0.can_submit', true);

    $studentPostAttachmentUrl = $workspace->json('data.posts.0.attachments.0.url');
    expect($studentPostAttachmentUrl)->toContain("/api/v1/student/classes/{$this->classA->id}/posts/attachments/");
    $this->get($studentPostAttachmentUrl)->assertOk();

    // Cross-school student blocked by tenant scope (404) & same-school unenrolled student blocked (403)
    Sanctum::actingAs($this->studentUserB, ['mobile:read', 'mobile:write']);
    $this->getJson("/api/v1/student/classes/{$this->classA->id}")->assertNotFound();
    $this->postJson("/api/v1/student/classes/{$this->classA->id}/posts/{$postId}/submit", [
        'content' => 'Cross-school submit',
    ])->assertNotFound();

    $unenrolledStudentA = Student::factory()->create([
        'school_id' => $this->schoolA->id,
        'institution_id' => $this->schoolA->id,
        'email' => 'unenrolled-a@koakademy.test',
    ]);
    $unenrolledUserA = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->schoolA->id,
        'email' => $unenrolledStudentA->email,
        'record_id' => $unenrolledStudentA->id,
    ]);
    $unenrolledStudentA->update(['user_id' => $unenrolledUserA->id]);
    Sanctum::actingAs($unenrolledUserA, ['mobile:read', 'mobile:write']);
    $this->getJson("/api/v1/student/classes/{$this->classA->id}")->assertForbidden();
    $this->postJson("/api/v1/student/classes/{$this->classA->id}/posts/{$postId}/submit", [
        'content' => 'Unenrolled submit',
    ])->assertForbidden();

    // Student A submits via multipart
    Sanctum::actingAs($this->studentUserA, ['mobile:read', 'mobile:write']);
    $submitResp = $this->post("/api/v1/student/classes/{$this->classA->id}/posts/{$postId}/submit", [
        'content' => 'Here is my BFS/DFS submission.',
        'attachments' => [
            UploadedFile::fake()->create('my-solution.pdf', 50, 'application/pdf'),
        ],
    ])->assertCreated()
        ->assertJsonPath('data.status', 'submitted')
        ->assertJsonPath('data.is_late', false)
        ->assertJsonPath('data.attachments.0.name', 'my-solution.pdf');

    $submissionId = (int) $submitResp->json('data.id');
    $studentSubAttachmentUrl = $submitResp->json('data.attachments.0.url');
    $this->get($studentSubAttachmentUrl)->assertOk();

    // 4. Faculty V1 lists submissions, downloads attachment, and grades with feedback
    Sanctum::actingAs($this->facultyUserA, ['mobile:read', 'mobile:write']);
    $subsResp = $this->getJson("/api/v1/faculty/classes/{$this->classA->id}/posts/{$postId}/submissions")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $submissionId)
        ->assertJsonPath('meta.submission_count', 1);

    $facultySubAttachmentUrl = $subsResp->json('data.0.attachments.0.url');
    $this->get($facultySubAttachmentUrl)->assertOk();

    $this->postJson("/api/v1/faculty/classes/{$this->classA->id}/posts/{$postId}/submissions/{$submissionId}/grade", [
        'points' => 97,
        'feedback' => 'Excellent BFS/DFS walkthrough.',
    ])->assertOk()
        ->assertJsonPath('data.points', 97)
        ->assertJsonPath('data.feedback', 'Excellent BFS/DFS walkthrough.');

    // Student sees grade + feedback and due_soon clears
    Sanctum::actingAs($this->studentUserA, ['mobile:read']);
    $this->getJson('/api/v1/student/classes')
        ->assertOk()
        ->assertJsonPath('data.0.pending_assignments_count', 0)
        ->assertJsonCount(0, 'due_soon');

    $this->getJson("/api/v1/student/classes/{$this->classA->id}")
        ->assertOk()
        ->assertJsonPath('data.posts.0.my_submission.points', 97)
        ->assertJsonPath('data.posts.0.my_submission.feedback', 'Excellent BFS/DFS walkthrough.');

    // 5. Capability disabled fails closed with 403 CAPABILITY_DISABLED
    config(['mobile.lms_classroom_enabled' => false]);

    $this->getJson('/api/v1/public/mobile-config')
        ->assertOk()
        ->assertJsonPath('capabilities', fn (array $caps): bool => ! in_array('lms.classroom', $caps, true));

    $this->getJson('/api/v1/student/classes')
        ->assertForbidden()
        ->assertJsonPath('code', 'CAPABILITY_DISABLED');

    Sanctum::actingAs($this->facultyUserA, ['mobile:read', 'mobile:write']);
    $this->getJson("/api/v1/faculty/classes/{$this->classA->id}/posts")
        ->assertForbidden()
        ->assertJsonPath('code', 'CAPABILITY_DISABLED');
});
