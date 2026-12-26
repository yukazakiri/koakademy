<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Modules\LibrarySystem\Enums\HoldStatus;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\LibraryFine;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function (): void {
    $this->withoutVite();
    Config::set('inertia.testing.ensure_pages_exist', false);

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('redirects guests and renders My Library self-service dashboard with loans, holds, fines, and history for patrons', function (): void {
    get(route('library.my-library.index'))->assertRedirect();

    $school = School::query()->first() ?? School::factory()->create();
    $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
    $book1 = Book::factory()->create(['school_id' => $school->id, 'title' => 'Active Loan Book', 'total_copies' => 2, 'available_copies' => 1]);
    $book2 = Book::factory()->create(['school_id' => $school->id, 'title' => 'Returned History Book', 'total_copies' => 1, 'available_copies' => 1]);
    $book3 = Book::factory()->create(['school_id' => $school->id, 'title' => 'Reserved Pickup Book', 'total_copies' => 1, 'available_copies' => 0]);

    $activeLoan = BorrowRecord::query()->create([
        'school_id' => $school->id,
        'book_id' => $book1->id,
        'user_id' => $student->id,
        'borrowed_at' => now()->subDays(2),
        'due_date' => now()->addDays(5),
        'status' => 'borrowed',
        'renewals_count' => 0,
    ]);

    $returnedLoan = BorrowRecord::query()->create([
        'school_id' => $school->id,
        'book_id' => $book2->id,
        'user_id' => $student->id,
        'borrowed_at' => now()->subDays(20),
        'due_date' => now()->subDays(13),
        'returned_at' => now()->subDays(10),
        'status' => 'returned',
    ]);

    LibraryFine::query()->create([
        'school_id' => $school->id,
        'borrow_record_id' => $returnedLoan->id,
        'user_id' => $student->id,
        'reason' => 'overdue',
        'amount' => 15.00,
        'amount_paid' => 0.00,
        'status' => 'unpaid',
        'assessed_at' => now()->subDays(10),
    ]);

    BookHold::query()->create([
        'school_id' => $school->id,
        'book_id' => $book3->id,
        'user_id' => $student->id,
        'status' => HoldStatus::Ready,
        'queue_position' => 1,
        'placed_at' => now()->subDay(),
        'ready_at' => now()->subHours(3),
        'expires_at' => now()->addDays(3),
    ]);

    actingAs($student)
        ->get(route('library.my-library.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('library/my-library')
            ->where('stats.active_loans', 1)
            ->where('stats.ready_pickups', 1)
            ->where('stats.unpaid_fines', 15)
            ->where('stats.history_count', 1)
            ->where('active_loans.0.id', $activeLoan->id)
            ->where('active_loans.0.can_self_renew', true));
});

it('allows self-renewal when eligible and blocks overdue, queued, or other patrons loans', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $studentA = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
    $studentB = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);

    $book = Book::factory()->create(['school_id' => $school->id, 'title' => 'Linear Algebra Done Right', 'total_copies' => 1, 'available_copies' => 0]);

    $loan = BorrowRecord::query()->create([
        'school_id' => $school->id,
        'book_id' => $book->id,
        'user_id' => $studentA->id,
        'borrowed_at' => now()->subDays(3),
        'due_date' => now()->addDays(4),
        'status' => 'borrowed',
        'renewals_count' => 0,
    ]);

    // Other patron cannot renew studentA's loan
    actingAs($studentB)
        ->postJson(route('library.my-library.loans.renew', $loan))
        ->assertForbidden();

    // StudentA successfully self-renews
    $originalDue = $loan->due_date->copy();
    actingAs($studentA)
        ->postJson(route('library.my-library.loans.renew', $loan))
        ->assertOk()
        ->assertJsonPath('renewals_count', 1);

    $loan->refresh();
    expect($loan->renewals_count)->toBe(1)
        ->and($loan->due_date->greaterThan($originalDue))->toBeTrue();

    // Another patron joins waitlist -> self-renewal is now blocked
    BookHold::query()->create([
        'school_id' => $school->id,
        'book_id' => $book->id,
        'user_id' => $studentB->id,
        'status' => HoldStatus::Queued,
        'queue_position' => 1,
        'placed_at' => now(),
    ]);

    actingAs($studentA)
        ->postJson(route('library.my-library.loans.renew', $loan))
        ->assertStatus(422);

    // Overdue loan cannot be self-renewed even without holds
    BookHold::query()->delete();
    $loan->forceFill(['due_date' => now()->subDays(2)])->save();

    actingAs($studentA)
        ->postJson(route('library.my-library.loans.renew', $loan))
        ->assertStatus(422);
});
