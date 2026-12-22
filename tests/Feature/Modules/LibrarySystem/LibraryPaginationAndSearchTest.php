<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\LibrarySystem\Enums\BookFormat;
use Modules\LibrarySystem\Models\Author;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\ResearchPaper;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->withoutVite();
    Config::set('inertia.testing.ensure_pages_exist', false);

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('paginates borrow records, authors, and research papers instead of truncating at 50', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
    $book = Book::factory()->create(['school_id' => $school->id, 'total_copies' => 60, 'available_copies' => 60]);

    Author::factory()->count(25)->create(['school_id' => $school->id]);
    ResearchPaper::factory()->count(25)->create(['school_id' => $school->id]);

    foreach (range(1, 25) as $index) {
        BorrowRecord::query()->create([
            'school_id' => $school->id,
            'book_id' => $book->id,
            'user_id' => $student->id,
            'borrowed_at' => now()->subHours($index),
            'due_date' => now()->addDays(7),
            'status' => 'borrowed',
        ]);
    }

    actingAs($librarian)
        ->get(route('administrators.library.borrow-records.index', ['per_page' => 10, 'page' => 2]))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.total', 25)
            ->where('records.current_page', 2)
            ->where('records.last_page', 3)
            ->has('records.data', 10));

    actingAs($librarian)
        ->get(route('administrators.library.authors.index', ['per_page' => 10, 'page' => 2]))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('authors.current_page', 2)
            ->has('authors.data', 10));

    actingAs($librarian)
        ->get(route('administrators.library.research-papers.index', ['per_page' => 10, 'page' => 2]))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('papers.total', 25)
            ->where('papers.current_page', 2)
            ->where('papers.last_page', 3)
            ->has('papers.data', 10));
});

it('provides authorized bounded async search endpoints for borrowers, physical books, and students', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    $cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $school->id]);

    $borrower = User::factory()->create([
        'name' => 'Zelda Nightingale',
        'email' => 'zelda.nightingale@example.test',
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $physicalBook = Book::factory()->create([
        'school_id' => $school->id,
        'title' => 'Algorithms Illuminated',
        'isbn' => '978-0-9992829-0-8',
        'format' => BookFormat::Physical,
    ]);

    Book::factory()->create([
        'school_id' => $school->id,
        'title' => 'Algorithms Ebook Only',
        'isbn' => '978-0-9992829-9-9',
        'format' => BookFormat::Ebook,
        'total_copies' => 0,
        'available_copies' => 0,
    ]);

    $student = Student::factory()->create([
        'school_id' => $school->id,
        'first_name' => 'Zara',
        'last_name' => 'Velasquez',
        'student_id' => 'STU-2026-9999',
    ]);

    actingAs($cashier)->getJson(route('administrators.library.borrow-records.search-users', ['search' => 'Zelda']))->assertForbidden();
    actingAs($cashier)->getJson(route('administrators.library.borrow-records.search-books', ['search' => 'Algorithms']))->assertForbidden();
    actingAs($cashier)->getJson(route('administrators.library.research-papers.search-students', ['search' => 'Velasquez']))->assertForbidden();

    actingAs($librarian)
        ->getJson(route('administrators.library.borrow-records.search-users', ['search' => 'zelda.nightingale']))
        ->assertSuccessful()
        ->assertJsonCount(1, 'options')
        ->assertJsonPath('options.0.value', $borrower->id);

    actingAs($librarian)
        ->getJson(route('administrators.library.borrow-records.search-books', ['search' => 'Algorithms']))
        ->assertSuccessful()
        ->assertJsonCount(1, 'options')
        ->assertJsonPath('options.0.value', $physicalBook->id);

    actingAs($librarian)
        ->getJson(route('administrators.library.research-papers.search-students', ['search' => 'STU-2026-9999']))
        ->assertSuccessful()
        ->assertJsonCount(1, 'options')
        ->assertJsonPath('options.0.value', (string) $student->id);
});
