<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Models\Author;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BorrowRecord;

beforeEach(function (): void {
    $this->withoutVite();
    Config::set('inertia.testing.ensure_pages_exist', false);

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('exposes live physical availability, next due date, sanitized copies, multi-authors, and academic citations on OPAC', function (): void {
    $primaryAuthor = Author::factory()->create(['name' => 'Robert Martin']);
    $coAuthor = Author::factory()->create(['name' => 'Martin Fowler']);
    $borrower = User::factory()->create(['name' => 'Secret Patron Name', 'role' => UserRole::Student]);

    $book = Book::factory()->create([
        'title' => 'Refactoring Clean Systems',
        'author_id' => $primaryAuthor->id,
        'publisher' => 'Addison-Wesley',
        'publication_year' => 2024,
        'isbn' => '978-0132350884',
        'location' => 'Main Stacks A2',
        'total_copies' => 1,
        'available_copies' => 0,
    ]);
    $book->authors()->sync([
        $primaryAuthor->id => ['position' => 0, 'role' => 'primary'],
        $coAuthor->id => ['position' => 1, 'role' => 'co-author'],
    ]);

    $copy = $book->copies()->create([
        'accession_number' => 'RCS-001',
        'shelf_location' => 'Main Stacks A2',
        'status' => CopyStatus::Borrowed->value,
    ]);
    $book->syncInventoryCountsFromCopies();

    $dueDate = now()->addDays(5)->startOfDay();
    BorrowRecord::query()->create([
        'book_id' => $book->id,
        'book_copy_id' => $copy->id,
        'user_id' => $borrower->id,
        'borrowed_at' => now()->subDays(2),
        'due_date' => $dueDate,
        'status' => 'borrowed',
    ]);

    // Catalog index exposes copy counts and multi-author display
    $this->get(route('library.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('library/index')
            ->where('books.data.0.has_physical_copies', true)
            ->where('books.data.0.total_copies', 1)
            ->where('books.data.0.available_copies', 0)
            ->where('books.data.0.author', 'Robert Martin, Martin Fowler'));

    // Detail page exposes physical availability, next due date, citations, and no borrower PII
    $response = $this->get(route('library.books.show', $book))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('library/show')
            ->where('book.physical_availability.total_copies', 1)
            ->where('book.physical_availability.available_copies', 0)
            ->where('book.physical_availability.shelf_location', 'Main Stacks A2')
            ->where('book.physical_availability.copies.0.accession_number', 'RCS-001')
            ->where('book.physical_availability.copies.0.status', 'borrowed')
            ->has('book.physical_availability.next_due_date')
            ->where('book.citations.apa', fn (string $apa): bool => str_contains($apa, 'Martin, R., & Fowler, M.') && str_contains($apa, '(2024)'))
            ->where('book.citations.mla', fn (string $mla): bool => str_contains($mla, 'Martin, Robert, and Martin Fowler'))
            ->where('book.citations.chicago', fn (string $chi): bool => str_contains($chi, 'Addison-Wesley, 2024'))
            ->where('book.citations.bibtex', fn (string $bib): bool => str_contains($bib, '@book{') && str_contains($bib, '978-0132350884')));

    // Confirm borrower personal identity is never leaked on public OPAC
    expect($response->getContent())->not->toContain('Secret Patron Name');
});
