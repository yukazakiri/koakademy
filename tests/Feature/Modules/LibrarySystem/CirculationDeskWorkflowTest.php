<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Modules\LibrarySystem\Enums\CopyCondition;
use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Enums\MaterialType;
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

it('resolves a patron via Digital ID QR URL or Student ID and looks up items by copy barcode', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    $user = User::factory()->create([
        'name' => 'Maria Clara',
        'email' => 'maria.clara@school.test',
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);
    $student = Student::factory()->create([
        'first_name' => 'Maria',
        'last_name' => 'Clara',
        'email' => 'maria.clara@school.test',
        'student_id' => '2026-0042',
        'school_id' => $school->id,
    ]);

    $qrToken = Crypt::encryptString(json_encode([
        'type' => 'student',
        'id' => $student->student_id,
        'record_id' => $student->id,
        'issued_at' => now()->timestamp,
    ], JSON_THROW_ON_ERROR));

    // Lookup via full Digital ID QR verify URL
    actingAs($librarian)
        ->getJson(route('administrators.library.circulation.lookup-patron', [
            'q' => 'https://portal.school.test/id-card/verify/'.urlencode($qrToken),
        ]))
        ->assertSuccessful()
        ->assertJsonPath('patron.user.id', $user->id)
        ->assertJsonPath('patron.user.student_id', '2026-0042');

    // Lookup via plain Student ID
    actingAs($librarian)
        ->getJson(route('administrators.library.circulation.lookup-patron', ['q' => '2026-0042']))
        ->assertSuccessful()
        ->assertJsonPath('patron.user.id', $user->id);

    $book = Book::factory()->create(['school_id' => $school->id, 'title' => 'Clean Architecture', 'isbn' => '978-0134494166']);
    $copy = $book->copies()->create([
        'accession_number' => 'CA-2026-001',
        'barcode' => 'BC-CLEAN-01',
        'replacement_cost' => 950.00,
    ]);
    $book->syncInventoryCountsFromCopies();

    actingAs($librarian)
        ->getJson(route('administrators.library.circulation.lookup-item', ['q' => 'BC-CLEAN-01']))
        ->assertSuccessful()
        ->assertJsonPath('item.book.id', $book->id)
        ->assertJsonPath('item.copy.id', $copy->id)
        ->assertJsonPath('item.copy.is_available_for_loan', true);
});

it('runs full checkout, renew, policy override, overdue checkin with auto-fine, and mark lost flows', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);

    $book = Book::factory()->create(['school_id' => $school->id, 'title' => 'Operating Systems', 'total_copies' => 2, 'available_copies' => 2]);
    $copy1 = $book->copies()->create(['school_id' => $school->id, 'accession_number' => 'OS-001', 'barcode' => 'BC-OS-01', 'replacement_cost' => 800.00]);
    $copy2 = $book->copies()->create(['school_id' => $school->id, 'accession_number' => 'OS-002', 'barcode' => 'BC-OS-02', 'replacement_cost' => 800.00]);
    $book->syncInventoryCountsFromCopies();

    // 1. Checkout copy1
    $checkout = actingAs($librarian)
        ->postJson(route('administrators.library.circulation.checkout'), [
            'user_id' => $student->id,
            'book_id' => $book->id,
            'book_copy_id' => $copy1->id,
        ])
        ->assertCreated();

    $recordId = (int) $checkout->json('record_id');
    expect($copy1->fresh()->resolvedStatus())->toBe(CopyStatus::Borrowed)
        ->and($book->fresh()->available_copies)->toBe(1);

    // 2. Duplicate title checkout is blocked without override
    actingAs($librarian)
        ->postJson(route('administrators.library.circulation.checkout'), [
            'user_id' => $student->id,
            'book_id' => $book->id,
            'book_copy_id' => $copy2->id,
        ])
        ->assertUnprocessable();

    // 3. Renew once (student default max_renewals = 1)
    $record = BorrowRecord::query()->findOrFail($recordId);
    $originalDue = $record->due_date->copy();

    actingAs($librarian)
        ->postJson(route('administrators.library.borrow-records.renew', $record))
        ->assertSuccessful()
        ->assertJsonPath('renewals_count', 1);

    expect($record->fresh()->due_date->gt($originalDue))->toBeTrue();

    // Second renewal blocked without override
    actingAs($librarian)
        ->postJson(route('administrators.library.borrow-records.renew', $record))
        ->assertUnprocessable();

    // 4. Make loan 4 days overdue and check in -> auto-assesses fine (4 * 5 = 20) & returns copy
    $record->forceFill(['due_date' => now()->subDays(4)->subHours(2)])->save();

    actingAs($librarian)
        ->postJson(route('administrators.library.borrow-records.checkin', $record), [
            'condition' => CopyCondition::Fair->value,
        ])
        ->assertSuccessful()
        ->assertJsonPath('fine.amount', 20);

    expect($record->fresh()->status)->toBe('returned')
        ->and($copy1->fresh()->resolvedStatus())->toBe(CopyStatus::Available)
        ->and($copy1->fresh()->resolvedCondition())->toBe(CopyCondition::Fair)
        ->and($book->fresh()->available_copies)->toBe(2)
        ->and(LibraryFine::query()->where('borrow_record_id', $record->id)->count())->toBe(1);

    // 5. Checkout copy2 and mark lost -> copy becomes Lost and replacement fine (800) assessed
    $checkout2 = actingAs($librarian)
        ->postJson(route('administrators.library.circulation.checkout'), [
            'user_id' => $student->id,
            'book_id' => $book->id,
            'book_copy_id' => $copy2->id,
        ])
        ->assertCreated();

    $record2 = BorrowRecord::query()->findOrFail((int) $checkout2->json('record_id'));

    actingAs($librarian)
        ->postJson(route('administrators.library.borrow-records.mark-lost', $record2))
        ->assertSuccessful();

    expect($record2->fresh()->status)->toBe('lost')
        ->and($copy2->fresh()->resolvedStatus())->toBe(CopyStatus::Lost)
        ->and((float) $record2->fresh()->fine_amount)->toBe(800.0);
});

it('blocks reference-only titles from being checked out without override', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);

    $refBook = Book::factory()->create([
        'school_id' => $school->id,
        'material_type' => MaterialType::Reference,
        'total_copies' => 1,
        'available_copies' => 1,
    ]);

    actingAs($librarian)
        ->postJson(route('administrators.library.circulation.checkout'), [
            'user_id' => $student->id,
            'book_id' => $refBook->id,
        ])
        ->assertUnprocessable();
});

it('renders the Circulation Desk and Loan Policies Inertia pages for authorized librarians', function (): void {
    $librarian = User::factory()->create(['role' => UserRole::Librarian]);

    actingAs($librarian)
        ->get(route('administrators.library.circulation.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('administrators/library/circulation/index')
            ->has('stats')
            ->has('recent_activity')
            ->has('conditions'));

    actingAs($librarian)
        ->get(route('administrators.library.policies.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('administrators/library/policies/index')
            ->has('policies')
            ->has('defaults')
            ->has('options.patron_groups')
            ->has('options.material_types'));
});
