<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\LibrarySystem\Enums\BookFormat;
use Modules\LibrarySystem\Enums\DigitalEditionStatus;
use Modules\LibrarySystem\Enums\DigitalRightsBasis;
use Modules\LibrarySystem\Models\Author;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\DigitalEdition;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->withoutVite();
    Config::set('inertia.testing.ensure_pages_exist', false);

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('calculates positive integer days_overdue in Carbon 3', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
    $book = Book::factory()->create(['school_id' => $school->id]);

    $overdueRecord = BorrowRecord::query()->create([
        'book_id' => $book->id,
        'user_id' => $student->id,
        'borrowed_at' => now()->subDays(12),
        'due_date' => now()->subDays(5)->subHours(4),
        'status' => 'borrowed',
    ]);

    $onTimeRecord = BorrowRecord::query()->create([
        'book_id' => $book->id,
        'user_id' => $student->id,
        'borrowed_at' => now(),
        'due_date' => now()->addDays(7),
        'status' => 'borrowed',
    ]);

    expect($overdueRecord->isOverdue())->toBeTrue()
        ->and($overdueRecord->days_overdue)->toBe(5)
        ->and($onTimeRecord->isOverdue())->toBeFalse()
        ->and($onTimeRecord->days_overdue)->toBe(0);
});

it('rejects borrowing ebook-only titles and enforces stock inside borrow transactions', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);

    $ebookOnly = Book::factory()->create([
        'school_id' => $school->id,
        'format' => BookFormat::Ebook,
        'total_copies' => 0,
        'available_copies' => 0,
    ]);

    actingAs($librarian)
        ->post(route('administrators.library.borrow-records.store'), [
            'book_id' => $ebookOnly->id,
            'user_id' => $student->id,
            'borrowed_at' => now()->toDateTimeString(),
            'due_date' => now()->addDays(7)->toDateTimeString(),
            'status' => 'borrowed',
        ])
        ->assertRedirect()
        ->assertSessionHas('flash.type', 'error');

    expect(BorrowRecord::query()->where('book_id', $ebookOnly->id)->count())->toBe(0);

    $physicalBook = Book::factory()->create([
        'school_id' => $school->id,
        'format' => BookFormat::Physical,
        'total_copies' => 1,
        'available_copies' => 1,
        'status' => 'available',
    ]);

    actingAs($librarian)
        ->post(route('administrators.library.borrow-records.store'), [
            'book_id' => $physicalBook->id,
            'user_id' => $student->id,
            'borrowed_at' => now()->toDateTimeString(),
            'due_date' => now()->addDays(7)->toDateTimeString(),
            'status' => 'borrowed',
        ])
        ->assertRedirect(route('administrators.library.borrow-records.index'));

    expect($physicalBook->fresh()->available_copies)->toBe(0)
        ->and($physicalBook->fresh()->status)->toBe('borrowed');

    // Second borrow attempt fails cleanly without going negative
    actingAs($librarian)
        ->post(route('administrators.library.borrow-records.store'), [
            'book_id' => $physicalBook->id,
            'user_id' => $student->id,
            'borrowed_at' => now()->toDateTimeString(),
            'due_date' => now()->addDays(7)->toDateTimeString(),
            'status' => 'borrowed',
        ])
        ->assertRedirect()
        ->assertSessionHas('flash.type', 'error');

    expect($physicalBook->fresh()->available_copies)->toBe(0)
        ->and(BorrowRecord::query()->where('book_id', $physicalBook->id)->count())->toBe(1);
});

it('includes hybrid books in the physical copies catalog shelf and stats', function (): void {
    $physicalBook = Book::factory()->create([
        'title' => 'Print Textbook',
        'format' => BookFormat::Physical,
        'total_copies' => 3,
        'available_copies' => 3,
    ]);

    $hybridBook = Book::factory()->create([
        'title' => 'Hybrid Textbook',
        'format' => BookFormat::Hybrid,
        'total_copies' => 2,
        'available_copies' => 2,
    ]);
    DigitalEdition::query()->create([
        'book_id' => $hybridBook->id,
        'disk' => 'library',
        'path' => 'books/hybrid.pdf',
        'original_name' => 'hybrid.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 1024,
        'sha256' => hash('sha256', 'hybrid'),
        'status' => DigitalEditionStatus::Published,
        'rights_basis' => DigitalRightsBasis::OpenLicense,
        'rights_confirmed_at' => now(),
    ]);

    $ebookOnly = Book::factory()->create([
        'title' => 'Digital Only Manual',
        'format' => BookFormat::Ebook,
        'total_copies' => 0,
        'available_copies' => 0,
    ]);
    DigitalEdition::query()->create([
        'book_id' => $ebookOnly->id,
        'disk' => 'library',
        'path' => 'books/ebook.pdf',
        'original_name' => 'ebook.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 1024,
        'sha256' => hash('sha256', 'ebook'),
        'status' => DigitalEditionStatus::Published,
        'rights_basis' => DigitalRightsBasis::OpenLicense,
        'rights_confirmed_at' => now(),
    ]);

    $this->get(route('library.index', ['availability' => 'catalog']))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('stats.catalog_books', 3)
            ->where('stats.available_online', 2)
            ->where('stats.physical_books', 2)
            ->where('books.total', 2));
});

it('searches authors by both name and nationality', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);

    Author::factory()->create(['school_id' => $school->id, 'name' => 'Jose Rizal', 'nationality' => 'Filipino']);
    Author::factory()->create(['school_id' => $school->id, 'name' => 'Ada Lovelace', 'nationality' => 'British']);

    actingAs($librarian)
        ->get(route('administrators.library.authors.index', ['search' => 'Filipino']))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('authors.data.0.name', 'Jose Rizal'));
});

it('does not expose the scaffold api v1 librarysystems endpoint', function (): void {
    expect(Route::has('api.librarysystem.index'))->toBeFalse();
});
