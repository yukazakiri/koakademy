<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\Faculty;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

it('supports soft delete, with_trashed lookup, restore with attachments intact, and permanent forceDelete', function (): void {
    Storage::fake('private');
    Storage::fake('public');

    $school = School::factory()->create();
    $user = User::factory()->create(['role' => UserRole::SuperAdmin, 'school_id' => $school->id]);
    $faculty = Faculty::query()->create([
        'id' => (string) Str::uuid(),
        'first_name' => 'Prof',
        'last_name' => 'Soft',
        'email' => $user->email,
        'password' => bcrypt('secret'),
        'status' => 'active',
        'faculty_id_number' => 'FAC-SD1',
        'school_id' => $school->id,
    ]);
    $class = Classes::query()->create([
        'subject_code' => 'CS102',
        'section' => 'B',
        'faculty_id' => $faculty->id,
        'school_year' => '2025-2026',
        'semester' => 1,
        'maximum_slots' => 40,
        'school_id' => $school->id,
    ]);

    Storage::disk('private')->put('posts/keep.pdf', 'keep');

    $post = ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Recoverable Post',
        'content' => 'Content.',
        'type' => 'announcement',
        'status' => 'published',
        'attachments' => ['posts/keep.pdf'],
    ]);

    $this->actingAs($user, 'sanctum')->deleteJson("/api/class-posts/{$post->id}")->assertOk();
    expect(ClassPost::query()->find($post->id))->toBeNull()
        ->and(ClassPost::withTrashed()->find($post->id)?->deleted_at)->not->toBeNull()
        ->and(Storage::disk('private')->exists('posts/keep.pdf'))->toBeTrue();

    $this->actingAs($user, 'sanctum')->getJson("/api/class-posts/{$post->id}?with_trashed=1")->assertOk();

    $this->actingAs($user, 'sanctum')->postJson("/api/class-posts/{$post->id}/restore")->assertOk();
    expect(ClassPost::query()->find($post->id))->not->toBeNull()
        ->and(Storage::disk('private')->exists('posts/keep.pdf'))->toBeTrue();

    $this->actingAs($user, 'sanctum')->deleteJson("/api/class-posts/{$post->id}/force")->assertOk();
    expect(ClassPost::withTrashed()->find($post->id))->toBeNull()
        ->and(Storage::disk('private')->exists('posts/keep.pdf'))->toBeFalse();
});
