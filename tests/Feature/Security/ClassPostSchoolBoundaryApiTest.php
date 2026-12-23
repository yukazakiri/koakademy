<?php

declare(strict_types=1);

use App\Enums\ClassPostType;
use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\Faculty;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use App\Services\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    Storage::fake('private');
    Storage::fake('public');

    $this->allPermissions = [
        'ViewAny:ClassPost',
        'View:ClassPost',
        'Create:ClassPost',
        'Update:ClassPost',
        'Delete:ClassPost',
        'Restore:ClassPost',
        'ForceDelete:ClassPost',
    ];

    foreach ($this->allPermissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $this->schoolA = School::factory()->create(['is_active' => true]);
    $this->schoolB = School::factory()->create(['is_active' => true]);
    $this->schoolC = School::factory()->create(['is_active' => true]);

    $this->facultyA = Faculty::factory()->create(['school_id' => $this->schoolA->id]);
    $this->facultyB = Faculty::factory()->create(['school_id' => $this->schoolB->id]);

    $this->classA = Classes::factory()->create([
        'school_id' => $this->schoolA->id,
        'faculty_id' => $this->facultyA->id,
    ]);
    $this->classB = Classes::factory()->create([
        'school_id' => $this->schoolB->id,
        'faculty_id' => $this->facultyB->id,
    ]);
    $this->archivedClassA = Classes::factory()->create([
        'school_id' => $this->schoolA->id,
        'faculty_id' => $this->facultyA->id,
    ]);

    Storage::disk('private')->put('class-post-attachments/school-a.pdf', '%PDF-school-a');
    Storage::disk('private')->put('class-post-attachments/school-b.pdf', '%PDF-school-b');

    $this->postA = ClassPost::create([
        'class_id' => $this->classA->id,
        'title' => 'School A Post',
        'content' => 'Visible in School A',
        'type' => ClassPostType::Announcement,
        'status' => 'published',
        'attachments' => ['class-post-attachments/school-a.pdf'],
    ]);
    $this->postB = ClassPost::create([
        'class_id' => $this->classB->id,
        'title' => 'School B Secret Post',
        'content' => 'Confidential to School B',
        'type' => ClassPostType::Announcement,
        'status' => 'published',
        'attachments' => ['class-post-attachments/school-b.pdf'],
    ]);
    $this->archivedPostA = ClassPost::create([
        'class_id' => $this->archivedClassA->id,
        'title' => 'Archived Class Post in School A',
        'content' => 'Belongs to soft-deleted class',
        'type' => ClassPostType::Announcement,
        'status' => 'published',
    ]);
    $this->archivedClassA->delete();

    $this->registrarA = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->schoolA->id,
    ]);
    $this->registrarA->givePermissionTo($this->allPermissions);

    $this->tenantlessRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => null,
    ]);
    $this->tenantlessRegistrar->givePermissionTo($this->allPermissions);
});

it('scopes class-post listings and filters strictly to the registrar selected school', function (): void {
    Sanctum::actingAs($this->registrarA, ['*']);

    $ids = collect($this->getJson('/api/class-posts')->assertOk()->json('data'))
        ->pluck('id')
        ->all();

    expect($ids)->toContain($this->postA->id)
        ->not->toContain($this->postB->id)
        ->not->toContain($this->archivedPostA->id);

    $filteredIds = collect($this->getJson("/api/class-posts?class_id={$this->classB->id}")->assertOk()->json('data'))
        ->pluck('id')
        ->all();

    expect($filteredIds)->toBeEmpty();

    $this->getJson("/api/class-posts/class/{$this->classB->id}")->assertNotFound();
    $this->getJson("/api/class-posts/class/{$this->archivedClassA->id}")->assertNotFound();
    $this->getJson("/api/class-posts/class/{$this->classA->id}")
        ->assertOk()
        ->assertJsonPath('data.0.id', $this->postA->id);
});

it('blocks a school-scoped registrar from viewing, mutating, restoring, or force-deleting another school posts', function (): void {
    Sanctum::actingAs($this->registrarA, ['*']);

    // Detail (with and without with_trashed) and archived parent class
    $this->getJson("/api/class-posts/{$this->postB->id}")->assertNotFound();
    $this->getJson("/api/class-posts/{$this->postB->id}?with_trashed=1")->assertNotFound();
    $this->getJson("/api/class-posts/{$this->archivedPostA->id}")->assertNotFound();

    // Create targeting School B or soft-deleted School A class
    $this->postJson('/api/class-posts', [
        'class_id' => $this->classB->id,
        'title' => 'Cross-school inject',
        'type' => ClassPostType::Announcement->value,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['class_id']);

    $this->postJson('/api/class-posts', [
        'class_id' => $this->archivedClassA->id,
        'title' => 'Archived class inject',
        'type' => ClassPostType::Announcement->value,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['class_id']);

    expect(ClassPost::query()->where('title', 'Cross-school inject')->exists())->toBeFalse()
        ->and(ClassPost::query()->where('title', 'Archived class inject')->exists())->toBeFalse();

    // Update School B post directly or while trying to claim a School A class_id
    $this->putJson("/api/class-posts/{$this->postB->id}", [
        'title' => 'Overwritten Title',
    ])->assertNotFound();

    $this->putJson("/api/class-posts/{$this->postB->id}", [
        'title' => 'Stolen Post',
        'class_id' => $this->classA->id,
    ])->assertNotFound();

    // Move School A post into School B class
    $this->putJson("/api/class-posts/{$this->postA->id}", [
        'title' => 'Moved To School B',
        'class_id' => $this->classB->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['class_id']);

    expect($this->postB->fresh()->title)->toBe('School B Secret Post')
        ->and($this->postB->fresh()->class_id)->toBe($this->classB->id)
        ->and($this->postA->fresh()->class_id)->toBe($this->classA->id);

    // Delete, force-delete, restore
    $this->deleteJson("/api/class-posts/{$this->postB->id}")->assertNotFound();
    $this->deleteJson("/api/class-posts/{$this->postB->id}/force")->assertNotFound();
    $this->postJson("/api/class-posts/{$this->postB->id}/restore")->assertNotFound();
    $this->postJson("/api/class-posts/{$this->postA->id}/restore")->assertNotFound();

    expect(ClassPost::query()->find($this->postB->id))->not->toBeNull();
    Storage::disk('private')->assertExists('class-post-attachments/school-b.pdf');
});

it('blocks a school-scoped registrar from attachment operations on another school posts', function (): void {
    Sanctum::actingAs($this->registrarA, ['*']);

    $this->getJson("/api/class-posts/{$this->postB->id}/attachments/0/download")->assertNotFound();

    $this->postJson("/api/class-posts/{$this->postB->id}/attachments", [
        'attachments' => [UploadedFile::fake()->create('note.pdf', 10, 'application/pdf')],
    ])->assertNotFound();

    $this->deleteJson("/api/class-posts/{$this->postB->id}/attachments/0")->assertNotFound();

    expect($this->postB->fresh()->attachments)->toBe(['class-post-attachments/school-b.pdf']);
    Storage::disk('private')->assertExists('class-post-attachments/school-b.pdf');
});

it('rejects spoofed X-KoAkademy-School headers for unauthorized schools', function (): void {
    Sanctum::actingAs($this->registrarA, ['*']);

    $this->withHeader('X-KoAkademy-School', (string) $this->schoolB->id)
        ->getJson('/api/class-posts')
        ->assertForbidden();

    $this->withHeader('X-KoAkademy-School', (string) $this->schoolB->id)
        ->getJson("/api/class-posts/{$this->postB->id}")
        ->assertForbidden();
});

it('allows full same-school operations for a permissioned registrar', function (): void {
    Sanctum::actingAs($this->registrarA, ['*']);

    $this->getJson("/api/class-posts/{$this->postA->id}")
        ->assertOk()
        ->assertJsonPath('data.title', 'School A Post');

    $this->getJson("/api/class-posts/{$this->postA->id}/attachments/0/download")
        ->assertOk();

    $createdId = $this->postJson('/api/class-posts', [
        'class_id' => $this->classA->id,
        'title' => 'Registrar Created Post',
        'content' => 'Same school creation',
        'type' => ClassPostType::Announcement->value,
    ])->assertCreated()
        ->json('data.id');

    $this->putJson("/api/class-posts/{$createdId}", [
        'title' => 'Registrar Updated Post',
    ])->assertOk()
        ->assertJsonPath('data.title', 'Registrar Updated Post');

    $uploadResponse = $this->postJson("/api/class-posts/{$createdId}/attachments", [
        'attachments' => [UploadedFile::fake()->create('handout.pdf', 12, 'application/pdf')],
    ])->assertOk();

    $uploadedPath = $uploadResponse->json('data.new_attachments.0');
    Storage::disk('private')->assertExists($uploadedPath);

    $this->getJson("/api/class-posts/{$createdId}/attachments/0/download")->assertOk();

    $this->deleteJson("/api/class-posts/{$createdId}/attachments/0")->assertOk();
    Storage::disk('private')->assertMissing($uploadedPath);

    $this->deleteJson("/api/class-posts/{$createdId}")->assertOk();
    expect(ClassPost::query()->find($createdId))->toBeNull();

    $forceCreatedId = $this->postJson('/api/class-posts', [
        'class_id' => $this->classA->id,
        'title' => 'Force Deletable Post',
        'type' => ClassPostType::Announcement->value,
    ])->assertCreated()
        ->json('data.id');

    $this->deleteJson("/api/class-posts/{$forceCreatedId}/force")->assertOk();
    expect(ClassPost::query()->find($forceCreatedId))->toBeNull();
});

it('switches visible class posts when a multi-school registrar changes the selected school header', function (): void {
    $this->registrarA->addToOrganization($this->schoolB);

    Sanctum::actingAs($this->registrarA, ['*']);

    // Default school A
    $idsA = collect($this->getJson('/api/class-posts')->assertOk()->json('data'))->pluck('id')->all();
    expect($idsA)->toContain($this->postA->id)->not->toContain($this->postB->id);

    // Switch to school B
    $idsB = collect(
        $this->withHeader('X-KoAkademy-School', (string) $this->schoolB->id)
            ->getJson('/api/class-posts')
            ->assertOk()
            ->json('data')
    )->pluck('id')->all();
    expect($idsB)->toContain($this->postB->id)->not->toContain($this->postA->id);

    $this->withHeader('X-KoAkademy-School', (string) $this->schoolB->id)
        ->getJson("/api/class-posts/{$this->postB->id}")
        ->assertOk();
    $this->withHeader('X-KoAkademy-School', (string) $this->schoolB->id)
        ->getJson("/api/class-posts/{$this->postA->id}")
        ->assertNotFound();

    // Still cannot switch to unassigned school C
    $this->withHeader('X-KoAkademy-School', (string) $this->schoolC->id)
        ->getJson('/api/class-posts')
        ->assertForbidden();
});

it('scopes non-platform permission holders and school-bound admins and super admins to their selected school', function (UserRole $role): void {
    $user = User::factory()->create([
        'role' => $role,
        'school_id' => $this->schoolA->id,
    ]);
    $user->givePermissionTo($this->allPermissions);

    Sanctum::actingAs($user, ['*']);

    $ids = collect($this->getJson('/api/class-posts')->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toContain($this->postA->id)->not->toContain($this->postB->id);

    $this->getJson("/api/class-posts/{$this->postA->id}")->assertOk();
    $this->getJson("/api/class-posts/{$this->postB->id}")->assertNotFound();
    $this->getJson("/api/class-posts/class/{$this->classB->id}")->assertNotFound();
    $this->putJson("/api/class-posts/{$this->postB->id}", ['title' => 'Nope'])->assertNotFound();
    $this->deleteJson("/api/class-posts/{$this->postB->id}")->assertNotFound();
    $this->getJson("/api/class-posts/{$this->postB->id}/attachments/0/download")->assertNotFound();
})->with([
    'registrar' => UserRole::Registrar,
    'dean' => UserRole::Dean,
    'permissioned support staff' => UserRole::AdministrativeAssistant,
    'school-bound admin' => UserRole::Admin,
    'school-bound super admin' => UserRole::SuperAdmin,
]);

it('lets a school-bound super admin switch to another school explicitly via header', function (): void {
    $superAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $this->schoolA->id,
    ]);

    Sanctum::actingAs($superAdmin, ['*']);

    $ids = collect(
        $this->withHeader('X-KoAkademy-School', (string) $this->schoolB->id)
            ->getJson('/api/class-posts')
            ->assertOk()
            ->json('data')
    )->pluck('id')->all();

    expect($ids)->toContain($this->postB->id)->not->toContain($this->postA->id);

    $this->withHeader('X-KoAkademy-School', (string) $this->schoolB->id)
        ->getJson("/api/class-posts/{$this->postB->id}")
        ->assertOk();
    $this->withHeader('X-KoAkademy-School', (string) $this->schoolB->id)
        ->getJson("/api/class-posts/{$this->postA->id}")
        ->assertNotFound();
});

it('fails closed for tenantless privileged non-platform staff on API and policy layers', function (): void {
    Sanctum::actingAs($this->tenantlessRegistrar, ['*']);

    $this->getJson('/api/class-posts')->assertForbidden();
    $this->getJson("/api/class-posts/{$this->postA->id}")->assertForbidden();
    $this->getJson("/api/class-posts/{$this->postB->id}")->assertForbidden();

    app(TenantContext::class)->reset();
    $policy = app(ClassPostPolicy::class);

    expect($policy->viewAny($this->tenantlessRegistrar))->toBeFalse()
        ->and($policy->hasBroadListAccess($this->tenantlessRegistrar))->toBeFalse()
        ->and($policy->view($this->tenantlessRegistrar, $this->postA))->toBeFalse()
        ->and($policy->view($this->tenantlessRegistrar, $this->postB))->toBeFalse()
        ->and($policy->create($this->tenantlessRegistrar, $this->classA))->toBeFalse()
        ->and($policy->update($this->tenantlessRegistrar, $this->postA))->toBeFalse()
        ->and($policy->delete($this->tenantlessRegistrar, $this->postA))->toBeFalse()
        ->and($policy->restore($this->tenantlessRegistrar, $this->postA))->toBeFalse()
        ->and($policy->forceDelete($this->tenantlessRegistrar, $this->postA))->toBeFalse();

    $query = ClassPost::query();
    $policy->scopeToAccessibleSchool($query, $this->tenantlessRegistrar);
    expect($query->count())->toBe(0);
});

it('preserves deliberate global access for unscoped platform administrators', function (UserRole $role): void {
    $platformAdmin = User::factory()->create([
        'role' => $role,
        'school_id' => null,
    ]);

    Sanctum::actingAs($platformAdmin, ['*']);

    $ids = collect($this->getJson('/api/class-posts')->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toContain($this->postA->id, $this->postB->id)
        ->not->toContain($this->archivedPostA->id);

    $this->getJson("/api/class-posts/{$this->postA->id}")->assertOk();
    $this->getJson("/api/class-posts/{$this->postB->id}")->assertOk();
    $this->getJson("/api/class-posts/class/{$this->classB->id}")->assertOk();
    $this->getJson("/api/class-posts/{$this->postB->id}/attachments/0/download")->assertOk();

    $newId = $this->postJson('/api/class-posts', [
        'class_id' => $this->classB->id,
        'title' => 'Global Admin Post',
        'type' => ClassPostType::Announcement->value,
    ])->assertCreated()
        ->json('data.id');

    $this->putJson("/api/class-posts/{$newId}", ['title' => 'Global Admin Updated'])->assertOk();
    $this->deleteJson("/api/class-posts/{$newId}")->assertOk();
})->with([
    'unscoped super admin' => UserRole::SuperAdmin,
    'unscoped developer' => UserRole::Developer,
    'unscoped admin' => UserRole::Admin,
]);

it('enforces school boundaries in ClassPostPolicy even when a cross-school class relation is preloaded', function (): void {
    $policy = app(ClassPostPolicy::class);
    $tenantContext = app(TenantContext::class);

    $this->postB->setRelation('class', $this->classB);
    $this->postA->setRelation('class', $this->classA);
    $this->archivedPostA->setRelation('class', $this->archivedClassA);

    $tenantContext->setApiSchool($this->schoolA);

    expect($policy->view($this->registrarA, $this->postA))->toBeTrue()
        ->and($policy->view($this->registrarA, $this->postB))->toBeFalse()
        ->and($policy->view($this->registrarA, $this->archivedPostA))->toBeFalse()
        ->and($policy->create($this->registrarA, $this->classA))->toBeTrue()
        ->and($policy->create($this->registrarA, $this->classB))->toBeFalse()
        ->and($policy->create($this->registrarA, $this->archivedClassA))->toBeFalse()
        ->and($policy->update($this->registrarA, $this->postA))->toBeTrue()
        ->and($policy->update($this->registrarA, $this->postB))->toBeFalse()
        ->and($policy->delete($this->registrarA, $this->postA))->toBeTrue()
        ->and($policy->delete($this->registrarA, $this->postB))->toBeFalse()
        ->and($policy->restore($this->registrarA, $this->postA))->toBeTrue()
        ->and($policy->restore($this->registrarA, $this->postB))->toBeFalse()
        ->and($policy->forceDelete($this->registrarA, $this->postA))->toBeTrue()
        ->and($policy->forceDelete($this->registrarA, $this->postB))->toBeFalse();

    $schoolBoundAdmin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->schoolA->id,
    ]);
    expect($policy->view($schoolBoundAdmin, $this->postA))->toBeTrue()
        ->and($policy->view($schoolBoundAdmin, $this->postB))->toBeFalse()
        ->and($policy->update($schoolBoundAdmin, $this->postB))->toBeFalse()
        ->and($policy->delete($schoolBoundAdmin, $this->postB))->toBeFalse();

    // Even if a faculty member is anomalously assigned to a class in another school,
    // policy ownership checks must reject cross-school access.
    $facultyUserA = User::factory()->create([
        'role' => UserRole::Instructor,
        'email' => $this->facultyA->email,
        'record_id' => $this->facultyA->id,
        'school_id' => $this->schoolA->id,
    ]);
    $this->classB->update(['faculty_id' => $this->facultyA->id]);
    $this->postB->setRelation('class', $this->classB->fresh());
    expect($policy->ownsClass($facultyUserA, $this->classB->fresh()))->toBeFalse()
        ->and($policy->view($facultyUserA, $this->postB))->toBeFalse();

    // Unscoped platform admin keeps global access.
    $globalAdmin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => null,
    ]);
    $tenantContext->setApiGlobalAccess();
    expect($policy->view($globalAdmin, $this->postA))->toBeTrue()
        ->and($policy->view($globalAdmin, $this->postB))->toBeTrue()
        ->and($policy->view($globalAdmin, $this->archivedPostA))->toBeFalse();
});

it('preserves faculty ownership and student audience checks within the selected school', function (): void {
    $student = Student::factory()->create(['school_id' => $this->schoolA->id]);
    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->schoolA->id,
        'email' => $student->email,
        'record_id' => $student->id,
    ]);
    $student->update(['user_id' => $studentUser->id]);

    $otherStudent = Student::factory()->create(['school_id' => $this->schoolA->id]);
    $otherEnrollment = ClassEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'class_id' => $this->classA->id,
        'student_id' => $otherStudent->id,
    ]);
    ClassEnrollment::factory()->create([
        'school_id' => $this->schoolA->id,
        'class_id' => $this->classA->id,
        'student_id' => $student->id,
    ]);

    $draft = ClassPost::create([
        'class_id' => $this->classA->id,
        'title' => 'School A Draft',
        'type' => ClassPostType::Announcement,
        'status' => 'draft',
    ]);
    $targeted = ClassPost::create([
        'class_id' => $this->classA->id,
        'title' => 'Targeted Assignment',
        'type' => ClassPostType::Assignment,
        'status' => 'published',
        'audience_mode' => 'specific_students',
        'assigned_student_ids' => [$otherEnrollment->id],
    ]);

    Sanctum::actingAs($studentUser, ['*']);

    $studentIds = collect($this->getJson('/api/class-posts')->assertOk()->json('data'))->pluck('id')->all();
    expect($studentIds)->toContain($this->postA->id)
        ->not->toContain($draft->id, $targeted->id, $this->postB->id);
    $this->getJson("/api/class-posts/{$draft->id}")->assertForbidden();
    $this->getJson("/api/class-posts/{$targeted->id}")->assertForbidden();
    $this->getJson("/api/class-posts/{$this->postB->id}")->assertNotFound();

    $facultyUserA = User::factory()->create([
        'role' => UserRole::Instructor,
        'email' => $this->facultyA->email,
        'record_id' => $this->facultyA->id,
        'school_id' => $this->schoolA->id,
    ]);

    Sanctum::actingAs($facultyUserA, ['*']);

    $facultyIds = collect($this->getJson('/api/class-posts')->assertOk()->json('data'))->pluck('id')->all();
    expect($facultyIds)->toContain($this->postA->id, $draft->id, $targeted->id)
        ->not->toContain($this->postB->id);
    $this->getJson("/api/class-posts/{$this->postB->id}")->assertNotFound();
});

it('preserves scoped 404 responses when a faculty caller updates a cross-school or missing post with an unowned class_id', function (): void {
    $facultyUserA = User::factory()->create([
        'role' => UserRole::Instructor,
        'email' => $this->facultyA->email,
        'record_id' => $this->facultyA->id,
        'school_id' => $this->schoolA->id,
    ]);

    $otherFacultyA = Faculty::factory()->create(['school_id' => $this->schoolA->id]);
    $otherClassA = Classes::factory()->create([
        'school_id' => $this->schoolA->id,
        'faculty_id' => $otherFacultyA->id,
    ]);

    $missingPostId = ((int) ClassPost::query()->max('id')) + 1000;

    Sanctum::actingAs($facultyUserA, ['*']);

    // Cross-school and nonexistent post IDs must return the same scoped 404 rather than
    // falling through to the body class_id create check (403).
    $this->putJson("/api/class-posts/{$this->postB->id}", [
        'title' => 'Attempted Cross-School Update',
        'class_id' => $otherClassA->id,
    ])->assertNotFound();

    $this->putJson("/api/class-posts/{$missingPostId}", [
        'title' => 'Attempted Missing Update',
        'class_id' => $otherClassA->id,
    ])->assertNotFound();

    expect($this->postB->fresh()->title)->toBe('School B Secret Post')
        ->and($this->postB->fresh()->class_id)->toBe($this->classB->id);

    // Existing create and destination-class authorization checks remain enforced.
    $this->postJson('/api/class-posts', [
        'class_id' => $otherClassA->id,
        'title' => 'Unauthorized Create',
        'type' => ClassPostType::Announcement->value,
    ])->assertForbidden();

    $this->putJson("/api/class-posts/{$this->postA->id}", [
        'title' => 'Unauthorized Move',
        'class_id' => $otherClassA->id,
    ])->assertForbidden();

    expect($this->postA->fresh()->title)->toBe('School A Post')
        ->and($this->postA->fresh()->class_id)->toBe($this->classA->id);
});

it('excludes schoolless classes from the global query branch to match canAccessClass', function (): void {
    $schoollessClass = Classes::factory()->create([
        'school_id' => null,
        'faculty_id' => null,
    ]);
    $schoollessPost = ClassPost::create([
        'class_id' => $schoollessClass->id,
        'title' => 'Orphaned Schoolless Post',
        'content' => 'Should be excluded even for global admins',
        'type' => ClassPostType::Announcement,
        'status' => 'published',
    ]);

    $globalAdmin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => null,
    ]);

    Sanctum::actingAs($globalAdmin, ['*']);

    $ids = collect($this->getJson('/api/class-posts')->assertOk()->json('data'))
        ->pluck('id')
        ->all();

    expect($ids)->toContain($this->postA->id, $this->postB->id)
        ->not->toContain($schoollessPost->id, $this->archivedPostA->id);

    $this->getJson("/api/class-posts/{$schoollessPost->id}")->assertNotFound();

    $policy = app(ClassPostPolicy::class);
    app(TenantContext::class)->setApiGlobalAccess();

    $query = ClassPost::query();
    $policy->scopeToAccessibleSchool($query, $globalAdmin);
    $scopedIds = $query->pluck('id')->all();

    expect($scopedIds)->toContain($this->postA->id, $this->postB->id)
        ->not->toContain($schoollessPost->id, $this->archivedPostA->id)
        ->and($policy->canAccessClass($globalAdmin, $schoollessClass))->toBeFalse()
        ->and($policy->view($globalAdmin, $schoollessPost))->toBeFalse();
});

it('rejects class-post API reads and mutations when the primary-school membership pivot is inactive', function (): void {
    $registrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->schoolA->id,
    ]);

    // Fallback when no pivot row exists: primary school remains accessible.
    expect($registrar->hasAccessToOrganization($this->schoolA))->toBeTrue();

    // Explicitly deactivating the primary-school pivot revokes access.
    $registrar->addToOrganization($this->schoolA, ['is_primary' => true, 'is_active' => false]);

    expect($registrar->fresh()->hasAccessToOrganization($this->schoolA))->toBeFalse();

    Sanctum::actingAs($registrar, ['*']);

    $this->getJson('/api/class-posts')->assertForbidden();
    $this->getJson("/api/class-posts/{$this->postA->id}")->assertForbidden();
    $this->postJson('/api/class-posts', [
        'class_id' => $this->classA->id,
        'title' => 'Revoked Membership Post',
        'type' => ClassPostType::Announcement->value,
    ])->assertForbidden();
    $this->putJson("/api/class-posts/{$this->postA->id}", [
        'title' => 'Revoked Update',
        'class_id' => $this->classA->id,
    ])->assertForbidden();
    $this->deleteJson("/api/class-posts/{$this->postA->id}")->assertForbidden();

    expect($this->postA->fresh()->title)->toBe('School A Post');

    $policy = app(ClassPostPolicy::class);
    app(TenantContext::class)->setCurrentSchool($this->schoolA);
    $query = ClassPost::query();
    $policy->scopeToAccessibleSchool($query, $registrar->fresh());

    expect($query->count())->toBe(0)
        ->and($policy->canAccessClass($registrar->fresh(), $this->classA))->toBeFalse();
});
