<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Modules\LibrarySystem\Enums\BookFormat;
use Modules\LibrarySystem\Enums\DigitalEditionStatus;
use Modules\LibrarySystem\Enums\DigitalRightsBasis;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\DigitalEdition;
use Modules\LibrarySystem\Models\LibraryStudyNote;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    $this->withoutVite();
    Config::set('inertia.testing.ensure_pages_exist', false);
    Storage::fake('library');

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('syncs study notes in the digital reader and enforces strict per-user ownership', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $studentA = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
    $studentB = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);

    $book = Book::factory()->create([
        'school_id' => $school->id,
        'title' => 'Quantum Computing Primer',
        'format' => BookFormat::Ebook,
    ]);

    Storage::disk('library')->put('ebooks/quantum.pdf', "%PDF-1.4\n%fake-pdf");

    DigitalEdition::query()->create([
        'book_id' => $book->id,
        'disk' => 'library',
        'path' => 'ebooks/quantum.pdf',
        'original_name' => 'quantum.pdf',
        'size_bytes' => 128,
        'sha256' => hash('sha256', 'quantum'),
        'status' => DigitalEditionStatus::Published,
        'rights_basis' => DigitalRightsBasis::OpenLicense,
        'rights_confirmed_at' => now(),
    ]);

    // Guest cannot create notes
    postJson(route('library.books.notes.store', $book), [
        'page' => 3,
        'note' => 'Guest note',
    ])->assertUnauthorized();

    // Student A creates a note with selected text quote
    $created = actingAs($studentA)
        ->postJson(route('library.books.notes.store', $book), [
            'page' => 12,
            'selected_text' => 'Superposition enables parallel amplitude interference.',
            'note' => 'Review this definition before midterm.',
            'color' => 'sky',
        ])
        ->assertCreated()
        ->assertJsonPath('page', 12)
        ->assertJsonPath('color', 'sky');

    $noteId = (int) $created->json('id');

    // Reader page delivers synced study notes to Student A only
    actingAs($studentA)
        ->get(route('library.books.read', $book))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('library/read')
            ->has('reader.notes', 1)
            ->where('reader.notes.0.id', $noteId));

    actingAs($studentB)
        ->get(route('library.books.read', $book))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('library/read')
            ->has('reader.notes', 0));

    // Student B cannot update or delete Student A's note
    actingAs($studentB)
        ->putJson(route('library.books.notes.update', [$book, $noteId]), ['note' => 'Tampered'])
        ->assertNotFound();

    actingAs($studentB)
        ->deleteJson(route('library.books.notes.destroy', [$book, $noteId]))
        ->assertNotFound();

    // Student A updates and deletes their own note
    actingAs($studentA)
        ->putJson(route('library.books.notes.update', [$book, $noteId]), [
            'note' => 'Updated study takeaway.',
            'color' => 'emerald',
        ])
        ->assertOk()
        ->assertJsonPath('color', 'emerald');

    actingAs($studentA)
        ->deleteJson(route('library.books.notes.destroy', [$book, $noteId]))
        ->assertNoContent();

    expect(LibraryStudyNote::query()->whereKey($noteId)->exists())->toBeFalse();
});
