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

it('deletes a single class-post attachment without indirect modification errors and removes the stored file only after updating the database', function (): void {
    Storage::fake('private');
    Storage::fake('public');

    $school = School::factory()->create();
    $user = User::factory()->create(['role' => UserRole::SuperAdmin, 'school_id' => $school->id]);
    $faculty = Faculty::query()->create([
        'id' => (string) Str::uuid(),
        'first_name' => 'Prof',
        'last_name' => 'Post',
        'email' => $user->email,
        'password' => bcrypt('secret'),
        'status' => 'active',
        'faculty_id_number' => 'FAC-P1',
        'school_id' => $school->id,
    ]);
    $class = Classes::query()->create([
        'subject_code' => 'CS101',
        'section' => 'A',
        'faculty_id' => $faculty->id,
        'school_year' => '2025-2026',
        'semester' => 1,
        'maximum_slots' => 40,
        'school_id' => $school->id,
    ]);

    Storage::disk('private')->put('posts/first.pdf', 'one');
    Storage::disk('private')->put('posts/second.pdf', 'two');

    $post = ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Syllabus',
        'content' => 'Read attachments.',
        'type' => 'announcement',
        'status' => 'published',
        'attachments' => ['posts/first.pdf', 'posts/second.pdf'],
    ]);

    $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/class-posts/{$post->id}/attachments/0")
        ->assertOk();

    expect($post->fresh()->attachments)->toBe(['posts/second.pdf'])
        ->and(Storage::disk('private')->exists('posts/first.pdf'))->toBeFalse()
        ->and(Storage::disk('private')->exists('posts/second.pdf'))->toBeTrue();

    // Deleting an out-of-range index returns 404 cleanly without touching remaining attachment
    $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/class-posts/{$post->id}/attachments/5")
        ->assertNotFound();

    expect($post->fresh()->attachments)->toBe(['posts/second.pdf'])
        ->and(Storage::disk('private')->exists('posts/second.pdf'))->toBeTrue();
});
