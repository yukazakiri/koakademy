<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\ResearchPaper;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->withoutVite();
    Config::set('inertia.testing.ensure_pages_exist', false);
    Storage::fake('library');
    Storage::fake('public');

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('lists soft-deleted records, restores books, and cleans up files on permanent force delete', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $school->id]);

    Storage::disk('library')->put('library/research/documents/purge-me.pdf', "%PDF-1.4\nPurge");
    Storage::disk('public')->put('library/covers/keep-until-force.jpg', 'jpg-bytes');

    $book = Book::factory()->create([
        'school_id' => $school->id,
        'title' => 'Accidentally Deleted Book',
        'cover_image_path' => 'library/covers/keep-until-force.jpg',
    ]);
    $book->delete();

    $paper = ResearchPaper::factory()->create([
        'school_id' => $school->id,
        'title' => 'Purgeable Research Paper',
        'document_path' => 'library/research/documents/purge-me.pdf',
    ]);
    $paper->delete();

    // Non-librarian staff receive 403
    actingAs($cashier)->get(route('administrators.library.trash.index'))->assertForbidden();

    // Admin sees trashed items
    actingAs($admin)
        ->get(route('administrators.library.trash.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('administrators/library/trash/index')
            ->has('trash.books', 1)
            ->has('trash.research_papers', 1));

    // Restore soft-deleted book
    actingAs($admin)
        ->postJson(route('administrators.library.trash.restore', ['type' => 'books', 'id' => $book->id]))
        ->assertOk();

    expect(Book::query()->whereKey($book->id)->exists())->toBeTrue();
    Storage::disk('public')->assertExists('library/covers/keep-until-force.jpg');

    // Permanently force-delete research paper -> deletes private PDF too
    actingAs($admin)
        ->deleteJson(route('administrators.library.trash.force-destroy', ['type' => 'research_papers', 'id' => $paper->id]))
        ->assertOk();

    expect(ResearchPaper::withTrashed()->whereKey($paper->id)->exists())->toBeFalse();
    Storage::disk('library')->assertMissing('library/research/documents/purge-me.pdf');
});
