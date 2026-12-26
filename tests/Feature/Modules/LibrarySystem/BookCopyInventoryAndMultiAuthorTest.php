<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Modules\LibrarySystem\Enums\CopyCondition;
use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Enums\MaterialType;
use Modules\LibrarySystem\Models\Author;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\Category;
use Modules\LibrarySystem\Services\LibraryBorrowStockService;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->withoutVite();
    Config::set('inertia.testing.ensure_pages_exist', false);

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('manages individual physical copies, batch generation, and syncs title inventory counts', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    $cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $school->id]);

    $book = Book::factory()->create([
        'school_id' => $school->id,
        'title' => 'Database System Concepts',
        'call_number' => 'QA76.9.D3',
        'location' => 'Main Stacks B-04',
        'total_copies' => 1,
        'available_copies' => 1,
    ]);

    // Unauthorized staff blocked
    actingAs($cashier)
        ->postJson(route('administrators.library.books.copies.generate', $book), ['quantity' => 2])
        ->assertForbidden();

    // Generate 3 copies with sequential accession/barcode
    actingAs($librarian)
        ->postJson(route('administrators.library.books.copies.generate', $book), [
            'quantity' => 3,
            'prefix' => 'DSC-2026',
            'replacement_cost' => 1250.00,
        ])
        ->assertCreated()
        ->assertJsonCount(3, 'copies');

    expect($book->fresh()->total_copies)->toBe(3)
        ->and($book->fresh()->available_copies)->toBe(3);

    $copy = $book->copies()->firstOrFail();

    // Update one copy to damaged/maintenance
    actingAs($librarian)
        ->putJson(route('administrators.library.books.copies.update', [$book, $copy]), [
            'accession_number' => $copy->accession_number,
            'barcode' => $copy->barcode,
            'status' => CopyStatus::Maintenance->value,
            'condition' => CopyCondition::Damaged->value,
        ])
        ->assertSuccessful();

    expect($book->fresh()->total_copies)->toBe(3)
        ->and($book->fresh()->available_copies)->toBe(2);

    // Delete maintenance copy -> total drops to 2, available stays 2
    actingAs($librarian)
        ->deleteJson(route('administrators.library.books.copies.destroy', [$book, $copy]))
        ->assertNoContent();

    expect($book->fresh()->total_copies)->toBe(2)
        ->and($book->fresh()->available_copies)->toBe(2);
});

it('syncs copy status and book inventory when borrowing and returning a specific BookCopy', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
    $book = Book::factory()->create(['school_id' => $school->id, 'total_copies' => 2, 'available_copies' => 2]);

    $copy1 = $book->copies()->create(['school_id' => $school->id, 'accession_number' => 'CP-001', 'barcode' => 'BC-001']);
    $copy2 = $book->copies()->create(['school_id' => $school->id, 'accession_number' => 'CP-002', 'barcode' => 'BC-002']);
    $book->syncInventoryCountsFromCopies();

    $stock = app(LibraryBorrowStockService::class);

    $record = BorrowRecord::query()->create([
        'school_id' => $school->id,
        'book_id' => $book->id,
        'book_copy_id' => $copy1->id,
        'user_id' => $student->id,
        'borrowed_at' => now(),
        'due_date' => now()->addDays(7),
        'status' => 'borrowed',
    ]);
    $stock->recordCreated($record);

    expect($copy1->fresh()->resolvedStatus())->toBe(CopyStatus::Borrowed)
        ->and($copy2->fresh()->resolvedStatus())->toBe(CopyStatus::Available)
        ->and($book->fresh()->available_copies)->toBe(1);

    // Cannot delete a currently borrowed copy
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    actingAs($librarian)
        ->deleteJson(route('administrators.library.books.copies.destroy', [$book, $copy1]))
        ->assertUnprocessable();

    // Return copy -> becomes available again
    $record->update(['status' => 'returned', 'returned_at' => now()]);
    $stock->recordUpdated($record, $book->id, 'borrowed', $copy1->id);

    expect($copy1->fresh()->resolvedStatus())->toBe(CopyStatus::Available)
        ->and($book->fresh()->available_copies)->toBe(2);
});

it('supports multiple authors and material_type on books', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    $primary = Author::factory()->create(['school_id' => $school->id, 'name' => 'Abraham Silberschatz']);
    $co1 = Author::factory()->create(['school_id' => $school->id, 'name' => 'Henry F. Korth']);
    $co2 = Author::factory()->create(['school_id' => $school->id, 'name' => 'S. Sudarshan']);
    $category = Category::factory()->create(['school_id' => $school->id]);

    actingAs($librarian)
        ->post(route('administrators.library.books.store'), [
            'title' => 'Reference Encyclopedia of Computing',
            'material_type' => MaterialType::Reference->value,
            'author_id' => $primary->id,
            'co_author_ids' => [$co1->id, $co2->id],
            'category_id' => $category->id,
            'total_copies' => 2,
            'status' => 'available',
        ])
        ->assertRedirect(route('administrators.library.books.index'));

    $book = Book::query()->where('title', 'Reference Encyclopedia of Computing')->firstOrFail();

    expect($book->resolvedMaterialType())->toBe(MaterialType::Reference)
        ->and($book->isLoanable())->toBeFalse()
        ->and($book->authors()->count())->toBe(3)
        ->and($book->authors->pluck('name')->all())->toBe([
            'Abraham Silberschatz',
            'Henry F. Korth',
            'S. Sudarshan',
        ]);
});
