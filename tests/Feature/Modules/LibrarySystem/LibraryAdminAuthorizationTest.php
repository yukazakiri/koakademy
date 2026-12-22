<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Modules\LibrarySystem\Models\Author;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\Category;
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

it('forbids non-librarian administrative staff from accessing admin library endpoints', function (UserRole $role): void {
    $school = School::factory()->create();
    $staff = User::factory()->create(['role' => $role, 'school_id' => $school->id]);
    $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
    $author = Author::factory()->create(['school_id' => $school->id]);
    $category = Category::factory()->create(['school_id' => $school->id]);
    $book = Book::factory()->create([
        'school_id' => $school->id,
        'author_id' => $author->id,
        'category_id' => $category->id,
    ]);
    $borrowRecord = BorrowRecord::query()->create([
        'school_id' => $school->id,
        'book_id' => $book->id,
        'user_id' => $student->id,
        'borrowed_at' => now(),
        'due_date' => now()->addDays(7),
        'status' => 'borrowed',
    ]);
    $researchPaper = ResearchPaper::factory()->create(['school_id' => $school->id]);

    actingAs($staff)->get(route('administrators.library.index'))->assertForbidden();

    actingAs($staff)->get(route('administrators.library.books.index'))->assertForbidden();
    actingAs($staff)->get(route('administrators.library.books.create'))->assertForbidden();
    actingAs($staff)->getJson(route('administrators.library.books.field-values', ['field' => 'isbn']))->assertForbidden();
    actingAs($staff)->post(route('administrators.library.books.store'), [
        'title' => 'Unauthorized Book',
        'author_id' => $author->id,
        'category_id' => $category->id,
        'total_copies' => 1,
        'status' => 'available',
    ])->assertForbidden();
    actingAs($staff)->get(route('administrators.library.books.edit', $book))->assertForbidden();
    actingAs($staff)->put(route('administrators.library.books.update', $book), [
        'title' => 'Mutated Book',
        'author_id' => $author->id,
        'category_id' => $category->id,
        'total_copies' => 1,
        'status' => 'available',
    ])->assertForbidden();
    actingAs($staff)->delete(route('administrators.library.books.destroy', $book))->assertForbidden();

    actingAs($staff)->get(route('administrators.library.authors.index'))->assertForbidden();
    actingAs($staff)->post(route('administrators.library.authors.store'), ['name' => 'Unauthorized Author'])->assertForbidden();
    actingAs($staff)->put(route('administrators.library.authors.update', $author), ['name' => 'Mutated Author'])->assertForbidden();
    actingAs($staff)->delete(route('administrators.library.authors.destroy', $author))->assertForbidden();

    actingAs($staff)->get(route('administrators.library.categories.index'))->assertForbidden();
    actingAs($staff)->post(route('administrators.library.categories.store'), ['name' => 'Unauthorized Category'])->assertForbidden();
    actingAs($staff)->put(route('administrators.library.categories.update', $category), ['name' => 'Mutated Category'])->assertForbidden();
    actingAs($staff)->delete(route('administrators.library.categories.destroy', $category))->assertForbidden();

    actingAs($staff)->get(route('administrators.library.borrow-records.index'))->assertForbidden();
    actingAs($staff)->post(route('administrators.library.borrow-records.store'), [
        'book_id' => $book->id,
        'user_id' => $student->id,
        'borrowed_at' => now()->toDateTimeString(),
        'due_date' => now()->addDays(7)->toDateTimeString(),
        'status' => 'borrowed',
    ])->assertForbidden();
    actingAs($staff)->put(route('administrators.library.borrow-records.update', $borrowRecord), [
        'book_id' => $book->id,
        'user_id' => $student->id,
        'borrowed_at' => now()->toDateTimeString(),
        'due_date' => now()->addDays(7)->toDateTimeString(),
        'status' => 'returned',
    ])->assertForbidden();
    actingAs($staff)->delete(route('administrators.library.borrow-records.destroy', $borrowRecord))->assertForbidden();

    actingAs($staff)->get(route('administrators.library.research-papers.index'))->assertForbidden();
    actingAs($staff)->post(route('administrators.library.research-papers.store'), [
        'title' => 'Unauthorized Paper',
        'type' => 'thesis',
        'status' => 'draft',
    ])->assertForbidden();
    actingAs($staff)->put(route('administrators.library.research-papers.update', $researchPaper), [
        'title' => 'Mutated Paper',
        'type' => 'thesis',
        'status' => 'draft',
    ])->assertForbidden();
    actingAs($staff)->delete(route('administrators.library.research-papers.destroy', $researchPaper))->assertForbidden();
})->with([
    'cashier' => UserRole::Cashier,
    'hr manager' => UserRole::HRManager,
    'security guard' => UserRole::SecurityGuard,
]);

it('authorizes librarians and administrators via ResearchPaperPolicy and admin library routes', function (UserRole $role): void {
    $actor = User::factory()->create(['role' => $role]);

    expect($actor->can('viewAny', ResearchPaper::class))->toBeTrue()
        ->and($actor->can('create', ResearchPaper::class))->toBeTrue();

    actingAs($actor)->get(route('administrators.library.index'))->assertSuccessful();
    actingAs($actor)->get(route('administrators.library.books.index'))->assertSuccessful();
    actingAs($actor)->get(route('administrators.library.authors.index'))->assertSuccessful();
    actingAs($actor)->get(route('administrators.library.categories.index'))->assertSuccessful();
    actingAs($actor)->get(route('administrators.library.borrow-records.index'))->assertSuccessful();
    actingAs($actor)->get(route('administrators.library.research-papers.index'))->assertSuccessful();
})->with([
    'admin' => UserRole::Admin,
    'librarian' => UserRole::Librarian,
]);
