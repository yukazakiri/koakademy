<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Enums\DigitalEditionStatus;
use Modules\LibrarySystem\Enums\HoldStatus;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\DigitalEdition;
use Modules\LibrarySystem\Notifications\LibraryDigitalLicenseExpiringNotification;
use Modules\LibrarySystem\Notifications\LibraryHoldReadyNotification;
use Modules\LibrarySystem\Notifications\LibraryLoanDueSoonNotification;
use Modules\LibrarySystem\Notifications\LibraryLoanOverdueNotification;

it('dispatches due-soon, overdue, hold-ready (with expiry cascade), and digital license expiry notifications idempotently', function (): void {
    Notification::fake();

    $librarian = User::factory()->create(['role' => UserRole::Librarian]);
    $dueSoonStudent = User::factory()->create(['role' => UserRole::Student]);
    $overdueStudent = User::factory()->create(['role' => UserRole::Student]);
    $expiredHolder = User::factory()->create(['role' => UserRole::Student]);
    $nextInQueue = User::factory()->create(['role' => UserRole::Student]);

    $bookA = Book::factory()->create(['title' => 'Due Soon Physics', 'total_copies' => 1, 'available_copies' => 0]);
    $bookB = Book::factory()->create(['title' => 'Overdue Calculus', 'total_copies' => 1, 'available_copies' => 0]);
    $bookC = Book::factory()->create(['title' => 'Waitlisted Chemistry', 'total_copies' => 1, 'available_copies' => 0]);
    $bookD = Book::factory()->create(['title' => 'Expiring eBook License', 'total_copies' => 0, 'available_copies' => 0]);

    // 1. Due-soon loan (due tomorrow)
    $dueSoonLoan = BorrowRecord::query()->create([
        'book_id' => $bookA->id,
        'user_id' => $dueSoonStudent->id,
        'borrowed_at' => now()->subDays(6),
        'due_date' => now()->addDay(),
        'status' => 'borrowed',
    ]);

    // 2. Overdue loan (5 days past due)
    $overdueLoan = BorrowRecord::query()->create([
        'book_id' => $bookB->id,
        'user_id' => $overdueStudent->id,
        'borrowed_at' => now()->subDays(12),
        'due_date' => now()->subDays(5),
        'status' => 'borrowed',
    ]);

    // 3. Expired pickup hold + next patron in FIFO queue
    $copyC = $bookC->copies()->create([
        'accession_number' => 'CHEM-001',
        'status' => CopyStatus::Reserved,
    ]);
    $expiredHold = BookHold::query()->create([
        'book_id' => $bookC->id,
        'book_copy_id' => $copyC->id,
        'user_id' => $expiredHolder->id,
        'status' => HoldStatus::Ready,
        'queue_position' => 1,
        'placed_at' => now()->subDays(5),
        'ready_at' => now()->subDays(4),
        'expires_at' => now()->subHours(3),
        'notified_ready_at' => now()->subDays(4),
    ]);
    $queuedHold = BookHold::query()->create([
        'book_id' => $bookC->id,
        'user_id' => $nextInQueue->id,
        'status' => HoldStatus::Queued,
        'queue_position' => 1,
        'placed_at' => now()->subDays(2),
    ]);

    // 4. Digital edition expiring in 10 days
    $edition = DigitalEdition::query()->create([
        'book_id' => $bookD->id,
        'disk' => 'library',
        'path' => 'ebooks/expiring.pdf',
        'original_name' => 'expiring.pdf',
        'size_bytes' => 1024,
        'sha256' => hash('sha256', 'expiring'),
        'status' => DigitalEditionStatus::Published,
        'rights_expires_at' => now()->addDays(10),
    ]);

    // First run dispatches every notification once
    $exitCode = Artisan::call('library:process-notifications');
    expect($exitCode)->toBe(0);

    Notification::assertSentTo($dueSoonStudent, LibraryLoanDueSoonNotification::class);
    Notification::assertSentTo($overdueStudent, LibraryLoanOverdueNotification::class);
    Notification::assertSentTo($nextInQueue, LibraryHoldReadyNotification::class);
    Notification::assertSentTo($librarian, LibraryDigitalLicenseExpiringNotification::class);

    $expiredHold->refresh();
    $queuedHold->refresh();
    $dueSoonLoan->refresh();
    $overdueLoan->refresh();
    $edition->refresh();

    expect($expiredHold->resolvedStatus())->toBe(HoldStatus::Expired)
        ->and($queuedHold->resolvedStatus())->toBe(HoldStatus::Ready)
        ->and($queuedHold->notified_ready_at)->not->toBeNull()
        ->and($dueSoonLoan->due_soon_notified_at)->not->toBeNull()
        ->and($overdueLoan->last_overdue_notified_at)->not->toBeNull()
        ->and($edition->expiry_notified_at)->not->toBeNull();

    // Second immediate run is idempotent — sends 0 duplicate notifications
    Notification::fake();
    Artisan::call('library:process-notifications');

    Notification::assertNothingSent();
});
