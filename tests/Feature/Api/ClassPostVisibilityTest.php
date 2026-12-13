<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\Faculty;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\GeneralSettingsService;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;

/**
 * Students must only see posts (and attachments) that are published and
 * addressed to their own enrollment, across every read surface.
 */
function createClassPostVisibilityContext(): array
{
    Storage::fake('private');

    $school = School::factory()->create();
    $generalSettings = app(GeneralSettingsService::class);
    $class = Classes::factory()->create([
        'school_id' => $school->id,
        'school_year' => $generalSettings->getCurrentSchoolYearString(),
        'semester' => $generalSettings->getCurrentSemester(),
    ]);

    $makeStudent = function (string $email) use ($school): array {
        $student = Student::factory()->create([
            'school_id' => $school->id,
            'email' => $email,
        ]);
        $user = User::factory()->create([
            'role' => UserRole::Student,
            'school_id' => $school->id,
            'email' => $email,
        ]);
        $student->update(['user_id' => $user->id]);

        return [$user, $student];
    };

    [$recipientUser, $recipient] = $makeStudent('dcc82-recipient@example.test');
    [$otherUser, $other] = $makeStudent('dcc82-other@example.test');

    $recipientEnrollment = ClassEnrollment::factory()->create([
        'school_id' => $school->id,
        'class_id' => $class->id,
        'student_id' => $recipient->id,
        'status' => true,
    ]);
    $otherEnrollment = ClassEnrollment::factory()->create([
        'school_id' => $school->id,
        'class_id' => $class->id,
        'student_id' => $other->id,
        'status' => true,
    ]);

    $attachment = static fn (string $file): array => [
        'name' => $file,
        'path' => "class-post-attachments/{$file}",
        'kind' => 'file',
    ];

    $files = [
        'dcc82-draft.pdf',
        'dcc82-recipient.pdf',
        'dcc82-other.pdf',
        'dcc82-general.pdf',
    ];
    foreach ($files as $file) {
        Storage::disk('private')->put("class-post-attachments/{$file}", "contents of {$file}");
    }

    $draft = ClassPost::create([
        'class_id' => $class->id,
        'title' => 'Draft announcement',
        'type' => 'announcement',
        'status' => 'draft',
        'attachments' => [$attachment('dcc82-draft.pdf')],
    ]);
    $recipientAssignment = ClassPost::create([
        'class_id' => $class->id,
        'title' => 'Assignment for recipient',
        'type' => 'assignment',
        'status' => 'published',
        'audience_mode' => 'specific_students',
        'assigned_student_ids' => [$recipientEnrollment->id],
        'attachments' => [$attachment('dcc82-recipient.pdf')],
    ]);
    $otherAssignment = ClassPost::create([
        'class_id' => $class->id,
        'title' => 'Assignment for other student',
        'type' => 'assignment',
        'status' => 'published',
        'audience_mode' => 'specific_students',
        'assigned_student_ids' => [$otherEnrollment->id],
        'attachments' => [$attachment('dcc82-other.pdf')],
    ]);
    $general = ClassPost::create([
        'class_id' => $class->id,
        'title' => 'General announcement',
        'type' => 'announcement',
        'status' => 'published',
        'attachments' => [$attachment('dcc82-general.pdf')],
    ]);

    return [
        $school,
        $class,
        $recipientUser,
        $recipient,
        $recipientEnrollment,
        $otherUser,
        $other,
        $otherEnrollment,
        $draft,
        $recipientAssignment,
        $otherAssignment,
        $general,
    ];
}

it('lists only published posts addressed to the student in the API', function (): void {
    [, $class, , , , $otherUser, , , $draft, $recipientAssignment, $otherAssignment, $general] = createClassPostVisibilityContext();

    Sanctum::actingAs($otherUser, ['*']);

    $list = $this->getJson('/api/class-posts')
        ->assertOk()
        ->json('data');

    $ids = collect($list)->pluck('id')->all();
    expect($ids)->toContain($otherAssignment->id, $general->id)
        ->not->toContain($draft->id, $recipientAssignment->id);

    $byClass = $this->getJson("/api/class-posts/class/{$class->id}")
        ->assertOk()
        ->json('data');

    $byClassIds = collect($byClass)->pluck('id')->all();
    expect($byClassIds)->toContain($otherAssignment->id, $general->id)
        ->not->toContain($draft->id, $recipientAssignment->id);
});

it('applies student visibility even when a student has broad post permissions', function (): void {
    [, $class, , , , $user, , , $draft, $otherAssignment, $ownAssignment, $general] = createClassPostVisibilityContext();

    foreach (['ViewAny:ClassPost', 'View:ClassPost'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }
    $user->givePermissionTo(['ViewAny:ClassPost', 'View:ClassPost']);
    expect($user->can('ViewAny:ClassPost'))->toBeTrue()
        ->and($user->can('View:ClassPost'))->toBeTrue();

    Sanctum::actingAs($user, ['*']);

    foreach (['/api/class-posts', "/api/class-posts/class/{$class->id}"] as $url) {
        $ids = collect($this->getJson($url)->assertOk()->json('data'))->pluck('id')->all();
        expect($ids)->toContain($ownAssignment->id, $general->id)
            ->not->toContain($draft->id, $otherAssignment->id);
    }

    foreach ([$draft, $otherAssignment] as $post) {
        $this->getJson("/api/class-posts/{$post->id}")->assertForbidden();
        $this->getJson("/api/class-posts/{$post->id}/attachments/0/download")->assertForbidden();
    }

    $this->actingAs($user)
        ->get(route('classes.posts.attachments.download', [$class, 'dcc82-recipient.pdf']))
        ->assertNotFound();
});

it('does not grant access through a deleted enrollment when another enrollment exists', function (): void {
    [$school, $class, , , , $user, $student, $oldEnrollment, , , $assignment, $general] = createClassPostVisibilityContext();

    $oldEnrollment->delete();
    ClassEnrollment::factory()->create([
        'school_id' => $school->id,
        'class_id' => $class->id,
        'student_id' => $student->id,
    ]);

    Sanctum::actingAs($user, ['*']);

    foreach (['/api/class-posts', "/api/class-posts/class/{$class->id}"] as $url) {
        $ids = collect($this->getJson($url)->assertOk()->json('data'))->pluck('id')->all();
        expect($ids)->toContain($general->id)->not->toContain($assignment->id);
    }

    $this->getJson("/api/class-posts/{$assignment->id}")->assertForbidden();
    $this->getJson("/api/class-posts/{$assignment->id}/attachments/0/download")->assertForbidden();
    $this->actingAs($user)
        ->get(route('classes.posts.attachments.download', [$class, 'dcc82-other.pdf']))
        ->assertNotFound();
});

it('matches assigned enrollment ids across multiple classes and JSON number types', function (): void {
    [$school, $class, , , , $user, $student, , , , $ownAssignment] = createClassPostVisibilityContext();

    $secondClass = Classes::factory()->create(['school_id' => $school->id]);
    $secondEnrollment = ClassEnrollment::factory()->create([
        'school_id' => $school->id,
        'class_id' => $secondClass->id,
        'student_id' => $student->id,
    ]);
    $secondAssignment = ClassPost::create([
        'class_id' => $secondClass->id,
        'title' => 'Second class assignment',
        'type' => 'assignment',
        'status' => 'backlog',
        'audience_mode' => 'specific_students',
        'assigned_student_ids' => [(string) $secondEnrollment->id],
    ]);
    $wrongClassAssignment = ClassPost::create([
        'class_id' => $class->id,
        'title' => 'Wrong enrollment class',
        'type' => 'assignment',
        'status' => 'backlog',
        'audience_mode' => 'specific_students',
        'assigned_student_ids' => [(string) $secondEnrollment->id],
    ]);

    Sanctum::actingAs($user, ['*']);

    $ids = collect($this->getJson('/api/class-posts')->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toContain($ownAssignment->id, $secondAssignment->id)
        ->not->toContain($wrongClassAssignment->id);

    $this->getJson("/api/class-posts/{$secondAssignment->id}")->assertOk();
    $this->getJson("/api/class-posts/{$wrongClassAssignment->id}")->assertForbidden();
});

it('filters class posts from the mobile student portal before limiting the feed', function (): void {
    [, $class, , , , $user] = createClassPostVisibilityContext();

    for ($index = 0; $index < 7; $index++) {
        ClassPost::create([
            'class_id' => $class->id,
            'title' => "Newer draft {$index}",
            'type' => 'announcement',
            'status' => 'draft',
        ])->forceFill(['created_at' => now()->addMinutes($index + 1)])->save();
    }

    Sanctum::actingAs($user, ['mobile:read']);

    $response = $this->getJson('/api/v1/student/portal')->assertOk();
    $titles = collect($response->json('data.announcements'))->pluck('title')->all();

    expect($titles)->toContain('Assignment for other student', 'General announcement')
        ->not->toContain('Draft announcement', 'Assignment for recipient');
    expect(collect($titles)->contains(fn (string $title): bool => str_starts_with($title, 'Newer draft')))->toBeFalse();
});

it('hides drafts and other students assignments from API detail and downloads', function (): void {
    [, , , , , $otherUser, , , $draft, $recipientAssignment, $otherAssignment] = createClassPostVisibilityContext();

    Sanctum::actingAs($otherUser, ['*']);

    $this->getJson("/api/class-posts/{$draft->id}")->assertForbidden();
    $this->getJson("/api/class-posts/{$recipientAssignment->id}")->assertForbidden();
    $this->getJson("/api/class-posts/{$draft->id}/attachments/0/download")->assertForbidden();
    $this->getJson("/api/class-posts/{$recipientAssignment->id}/attachments/0/download")->assertForbidden();

    $this->getJson("/api/class-posts/{$otherAssignment->id}")
        ->assertOk()
        ->assertJsonPath('data.title', 'Assignment for other student');
    $this->getJson("/api/class-posts/{$otherAssignment->id}/attachments/0/download")->assertOk();
});

it('allows the intended recipient to read and download the assignment', function (): void {
    [, , $recipientUser, , , , , , , $recipientAssignment] = createClassPostVisibilityContext();

    Sanctum::actingAs($recipientUser, ['*']);

    $this->getJson("/api/class-posts/{$recipientAssignment->id}")
        ->assertOk()
        ->assertJsonPath('data.title', 'Assignment for recipient');
    $this->getJson("/api/class-posts/{$recipientAssignment->id}/attachments/0/download")->assertOk();
});

it('hides drafts and other students attachments on the web download route', function (): void {
    [, $class, , , , $otherUser] = createClassPostVisibilityContext();

    $this->actingAs($otherUser)
        ->get(route('classes.posts.attachments.download', [$class, 'dcc82-draft.pdf']))
        ->assertNotFound();
    $this->actingAs($otherUser)
        ->get(route('classes.posts.attachments.download', [$class, 'dcc82-recipient.pdf']))
        ->assertNotFound();
    $this->actingAs($otherUser)
        ->get(route('classes.posts.attachments.download', [$class, 'dcc82-other.pdf']))
        ->assertOk();
    $this->actingAs($otherUser)
        ->get(route('classes.posts.attachments.download', [$class, 'dcc82-general.pdf']))
        ->assertOk();
});

it('allows the intended recipient to download the assignment on the web route', function (): void {
    [, $class, $recipientUser] = createClassPostVisibilityContext();

    $this->actingAs($recipientUser)
        ->get(route('classes.posts.attachments.download', [$class, 'dcc82-recipient.pdf']))
        ->assertOk();
});

it('keeps drafts and targeted assignments available to faculty and staff while blocking unrelated faculty', function (): void {
    [$school, $class, , , , , , , $draft, $recipientAssignment, $otherAssignment, $general] = createClassPostVisibilityContext();

    $faculty = Faculty::factory()->create([
        'school_id' => $school->id,
        'email' => 'dcc82-faculty@example.test',
    ]);
    $class->update(['faculty_id' => $faculty->id]);

    $facultyUser = User::factory()->create([
        'role' => UserRole::Professor,
        'school_id' => $school->id,
        'email' => $faculty->email,
    ]);
    Sanctum::actingAs($facultyUser, ['*']);

    $facultyIds = collect($this->getJson('/api/class-posts')->assertOk()->json('data'))->pluck('id')->all();
    expect($facultyIds)->toContain($draft->id, $recipientAssignment->id, $otherAssignment->id, $general->id);

    $facultyByClassIds = collect($this->getJson("/api/class-posts/class/{$class->id}")->assertOk()->json('data'))->pluck('id')->all();
    expect($facultyByClassIds)->toContain($draft->id, $recipientAssignment->id, $otherAssignment->id, $general->id);

    $this->getJson("/api/class-posts/{$draft->id}")->assertOk();
    $this->getJson("/api/class-posts/{$recipientAssignment->id}")->assertOk();
    $this->getJson("/api/class-posts/{$draft->id}/attachments/0/download")->assertOk();
    $this->actingAs($facultyUser)
        ->get(route('classes.posts.attachments.download', [$class, 'dcc82-draft.pdf']))
        ->assertOk();

    $unrelatedFaculty = Faculty::factory()->create([
        'school_id' => $school->id,
        'email' => 'dcc82-unrelated-faculty@example.test',
    ]);
    $unrelatedFacultyUser = User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $school->id,
        'email' => $unrelatedFaculty->email,
    ]);
    Sanctum::actingAs($unrelatedFacultyUser, ['*']);

    $unrelatedIds = collect($this->getJson('/api/class-posts')->assertOk()->json('data'))->pluck('id')->all();
    expect($unrelatedIds)->not->toContain($draft->id, $recipientAssignment->id, $otherAssignment->id, $general->id);
    $this->getJson("/api/class-posts/class/{$class->id}")->assertForbidden();
    $this->getJson("/api/class-posts/{$draft->id}")->assertForbidden();
    $this->getJson("/api/class-posts/{$draft->id}/attachments/0/download")->assertForbidden();
    $this->actingAs($unrelatedFacultyUser)
        ->get(route('classes.posts.attachments.download', [$class, 'dcc82-draft.pdf']))
        ->assertForbidden();

    foreach ([UserRole::Admin, UserRole::Dean] as $staffRole) {
        $staffUser = User::factory()->create([
            'role' => $staffRole,
            'school_id' => $school->id,
        ]);
        Sanctum::actingAs($staffUser, ['*']);

        $staffIds = collect($this->getJson('/api/class-posts')->assertOk()->json('data'))->pluck('id')->all();
        expect($staffIds)->toContain($draft->id, $recipientAssignment->id, $otherAssignment->id, $general->id);

        $staffByClassIds = collect($this->getJson("/api/class-posts/class/{$class->id}")->assertOk()->json('data'))->pluck('id')->all();
        expect($staffByClassIds)->toContain($draft->id, $recipientAssignment->id, $otherAssignment->id, $general->id);

        $this->getJson("/api/class-posts/{$draft->id}")->assertOk();
        $this->getJson("/api/class-posts/{$recipientAssignment->id}")->assertOk();
        $this->getJson("/api/class-posts/{$draft->id}/attachments/0/download")->assertOk();
        $this->actingAs($staffUser)
            ->get(route('classes.posts.attachments.download', [$class, 'dcc82-draft.pdf']))
            ->assertOk();
    }
});
