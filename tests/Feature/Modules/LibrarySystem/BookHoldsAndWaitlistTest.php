<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Enums\HoldStatus;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Models\BorrowRecord;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->withoutVite();
    Config::set('inertia.testing.ensure_pages_exist', false);

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('reserves an available copy for pickup, blocks other patrons from borrowing it, and fulfills on librarian pickup checkout', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    $patronA = User::factory()->create(['role' => UserRole::Student, 'name' => 'Patron Alpha', 'school_id' => $school->id]);
    $patronB = User::factory()->create(['role' => UserRole::Student, 'name' => 'Patron Beta', 'school_id' => $school->id]);

    $book = Book::factory()->create(['school_id' => $school->id, 'title' => 'Algorithms Unlocked', 'total_copies' => 1, 'available_copies' => 1]);
    $copy = $book->copies()->create(['school_id' => $school->id, 'accession_number' => 'ALG-001', 'barcode' => 'BC-ALG-001']);
    $book->syncInventoryCountsFromCopies();

    // Patron A places a hold while a copy is available -> Ready for Pickup immediately
    actingAs($patronA)
        ->postJson(route('library.books.holds.store', $book))
        ->assertCreated()
        ->assertJsonPath('hold.status', HoldStatus::Ready->value)
        ->assertJsonPath('hold.accession_number', 'ALG-001');

    $copy->refresh();
    $book->refresh();
    expect($copy->resolvedStatus())->toBe(CopyStatus::Reserved)
        ->and($book->available_copies)->toBe(0);

    // OPAC detail shows Patron A's ready pickup hold
    actingAs($patronA)
        ->get(route('library.books.show', $book))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('library/show')
            ->where('hold_info.user_hold.status', HoldStatus::Ready->value)
            ->where('hold_info.user_hold.accession_number', 'ALG-001'));

    // Patron B cannot check out Patron A's reserved copy
    actingAs($librarian)
        ->postJson(route('administrators.library.circulation.checkout'), [
            'user_id' => $patronB->id,
            'book_id' => $book->id,
            'book_copy_id' => $copy->id,
        ])
        ->assertStatus(422)
        ->assertJsonFragment(['message' => 'Copy ALG-001 is reserved on hold for another patron.']);

    $hold = BookHold::query()->where('user_id', $patronA->id)->firstOrFail();

    // Librarian fulfills Patron A's pickup hold in one click
    actingAs($librarian)
        ->postJson(route('administrators.library.holds.fulfill', $hold))
        ->assertCreated();

    $hold->refresh();
    $copy->refresh();
    expect($hold->resolvedStatus())->toBe(HoldStatus::Fulfilled)
        ->and($hold->fulfilled_borrow_record_id)->not->toBeNull()
        ->and($copy->resolvedStatus())->toBe(CopyStatus::Borrowed)
        ->and(BorrowRecord::query()->where('user_id', $patronA->id)->where('book_id', $book->id)->where('status', 'borrowed')->exists())->toBeTrue();
});

it('queues patrons in FIFO order when checked out, blocks borrower renewal, auto-assigns on checkin, and cascades on expiration', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    $borrower = User::factory()->create(['role' => UserRole::Student, 'name' => 'Initial Borrower', 'school_id' => $school->id]);
    $patronB = User::factory()->create(['role' => UserRole::Student, 'name' => 'Waitlist First', 'school_id' => $school->id]);
    $patronC = User::factory()->create(['role' => UserRole::Student, 'name' => 'Waitlist Second', 'school_id' => $school->id]);

    $book = Book::factory()->create(['school_id' => $school->id, 'title' => 'Designing Data-Intensive Applications', 'total_copies' => 1, 'available_copies' => 1]);
    $copy = $book->copies()->create(['school_id' => $school->id, 'accession_number' => 'DDIA-001', 'barcode' => 'BC-DDIA-001']);
    $book->syncInventoryCountsFromCopies();

    // Check out the single copy to initial borrower
    $checkout = actingAs($librarian)
        ->postJson(route('administrators.library.circulation.checkout'), [
            'user_id' => $borrower->id,
            'book_id' => $book->id,
            'book_copy_id' => $copy->id,
        ])
        ->assertCreated();

    $recordId = (int) $checkout->json('record_id');

    // Patron B and Patron C join FIFO waitlist
    actingAs($patronB)
        ->postJson(route('library.books.holds.store', $book))
        ->assertCreated()
        ->assertJsonPath('hold.status', HoldStatus::Queued->value)
        ->assertJsonPath('hold.queue_position', 1);

    actingAs($patronC)
        ->postJson(route('library.books.holds.store', $book))
        ->assertCreated()
        ->assertJsonPath('hold.status', HoldStatus::Queued->value)
        ->assertJsonPath('hold.queue_position', 2);

    // Borrower cannot renew without override while another patron is waiting
    actingAs($librarian)
        ->postJson(route('administrators.library.borrow-records.renew', $recordId))
        ->assertStatus(422);

    // Check in the copy -> automatically assigns to Patron B (FIFO #1) and shifts Patron C to #1
    actingAs($librarian)
        ->postJson(route('administrators.library.borrow-records.checkin', $recordId))
        ->assertOk()
        ->assertJsonPath('assigned_hold.patron_id', $patronB->id)
        ->assertJsonPath('assigned_hold.accession_number', 'DDIA-001');

    $holdB = BookHold::query()->where('user_id', $patronB->id)->firstOrFail();
    $holdC = BookHold::query()->where('user_id', $patronC->id)->firstOrFail();

    expect($holdB->resolvedStatus())->toBe(HoldStatus::Ready)
        ->and($holdB->book_copy_id)->toBe($copy->id)
        ->and($holdC->resolvedStatus())->toBe(HoldStatus::Queued)
        ->and($holdC->queue_position)->toBe(1);

    // Patron C cannot cancel Patron B's hold
    actingAs($patronC)
        ->deleteJson(route('library.holds.destroy', $holdB))
        ->assertForbidden();

    // Simulate Patron B missing the pickup window -> expire overdue cascades copy to Patron C
    $holdB->forceFill(['expires_at' => now()->subHours(2)])->save();

    actingAs($librarian)
        ->postJson(route('administrators.library.holds.expire-overdue'))
        ->assertOk()
        ->assertJsonPath('expired_count', 1)
        ->assertJsonPath('reassigned_count', 1);

    $holdB->refresh();
    $holdC->refresh();
    $copy->refresh();

    expect($holdB->resolvedStatus())->toBe(HoldStatus::Expired)
        ->and($holdC->resolvedStatus())->toBe(HoldStatus::Ready)
        ->and($holdC->book_copy_id)->toBe($copy->id)
        ->and($copy->resolvedStatus())->toBe(CopyStatus::Reserved);

    // Patron C cancels their own ready hold -> copy returns to Available
    actingAs($patronC)
        ->deleteJson(route('library.holds.destroy', $holdC))
        ->assertOk();

    $copy->refresh();
    $book->refresh();
    expect($copy->resolvedStatus())->toBe(CopyStatus::Available)
        ->and($book->available_copies)->toBe(1);
});

it('renders admin holds queue page for librarians and blocks unauthorized staff', function (): void {
    $librarian = User::factory()->create(['role' => UserRole::Librarian]);
    $cashier = User::factory()->create(['role' => UserRole::Cashier]);

    actingAs($cashier)
        ->get(route('administrators.library.holds.index'))
        ->assertForbidden();

    actingAs($librarian)
        ->get(route('administrators.library.holds.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('administrators/library/holds/index')
            ->has('holds')
            ->has('stats'));
});
