<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentHold;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\LibraryFine;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->withoutVite();
    Config::set('inertia.testing.ensure_pages_exist', false);

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('places a library StudentHold, blocks new checkouts, and auto-releases once overdue books and fines are settled', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    $user = User::factory()->create([
        'name' => 'Juan Dela Cruz',
        'email' => 'juan@school.test',
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);
    $student = Student::factory()->create([
        'first_name' => 'Juan',
        'last_name' => 'Dela Cruz',
        'email' => 'juan@school.test',
        'student_id' => '2026-1001',
        'school_id' => $school->id,
    ]);

    $overdueBook = Book::factory()->create(['school_id' => $school->id, 'title' => 'Overdue Physics', 'total_copies' => 2, 'available_copies' => 1]);
    $otherBook = Book::factory()->create(['school_id' => $school->id, 'title' => 'Calculus II', 'total_copies' => 2, 'available_copies' => 2]);

    $overdueLoan = BorrowRecord::query()->create([
        'school_id' => $school->id,
        'book_id' => $overdueBook->id,
        'user_id' => $user->id,
        'borrowed_at' => now()->subDays(15),
        'due_date' => now()->subDays(5),
        'status' => 'borrowed',
    ]);

    // 1. Place library clearance hold from Circulation Desk
    actingAs($librarian)
        ->postJson(route('administrators.library.circulation.patrons.place-hold', $user), [
            'title' => 'Overdue Library Book',
            'reason' => 'Unreturned copy of Overdue Physics (5 days overdue).',
            'blocks_enrollment' => true,
        ])
        ->assertCreated()
        ->assertJsonPath('patron.stats.active_holds_count', 1);

    $hold = StudentHold::query()
        ->where('student_id', $student->id)
        ->where('office', 'library')
        ->active()
        ->first();

    expect($hold)->not->toBeNull()
        ->and($hold?->blocks_enrollment)->toBeTrue();

    // 2. Active library hold blocks new checkout
    actingAs($librarian)
        ->postJson(route('administrators.library.circulation.checkout'), [
            'user_id' => $user->id,
            'book_id' => $otherBook->id,
        ])
        ->assertUnprocessable();

    // 3. Return overdue book -> assesses overdue fine (25.00), so hold stays active while fine is unpaid
    $checkin = actingAs($librarian)
        ->postJson(route('administrators.library.borrow-records.checkin', $overdueLoan))
        ->assertSuccessful();

    $fineId = (int) $checkin->json('fine.id');
    expect($fineId)->toBeGreaterThan(0)
        ->and($hold->fresh()->status)->toBe(StudentHold::StatusActive);

    // 4. Pay the fine in full -> auto-releases the library_delinquency StudentHold!
    $fine = LibraryFine::query()->findOrFail($fineId);

    actingAs($librarian)
        ->postJson(route('administrators.library.fines.pay', $fine), [
            'amount' => (float) $fine->amount,
            'payment_reference' => 'OR-2026-555',
        ])
        ->assertSuccessful();

    expect($hold->fresh()->status)->toBe(StudentHold::StatusReleased)
        ->and($hold->fresh()->release_notes)->toContain('settled');
});
