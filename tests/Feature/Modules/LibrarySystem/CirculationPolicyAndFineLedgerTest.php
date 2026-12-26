<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\CirculationPolicy;
use Modules\LibrarySystem\Models\LibraryFine;
use Modules\LibrarySystem\Services\CirculationPolicyService;
use Modules\LibrarySystem\Services\LibraryFineService;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->withoutVite();
    Config::set('inertia.testing.ensure_pages_exist', false);

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('resolves role-based default circulation policies and respects custom overrides', function (): void {
    $policyService = app(CirculationPolicyService::class);

    $student = User::factory()->create(['role' => UserRole::Student]);
    $faculty = User::factory()->create(['role' => UserRole::Professor]);
    $shs = User::factory()->create(['role' => UserRole::ShsStudent]);

    expect($policyService->policyFor($student)->loan_days)->toBe(7)
        ->and($policyService->policyFor($faculty)->loan_days)->toBe(14)
        ->and($policyService->policyFor($faculty)->max_active_loans)->toBe(10)
        ->and($policyService->policyFor($shs)->loan_days)->toBe(5);

    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    actingAs($librarian)
        ->post(route('administrators.library.policies.store'), [
            'patron_group' => 'student',
            'material_type' => 'default',
            'max_active_loans' => 4,
            'loan_days' => 10,
            'max_renewals' => 2,
            'renewal_days' => 5,
            'grace_period_days' => 2,
            'daily_fine_rate' => 10.00,
            'max_fine_amount' => 250.00,
            'lost_item_fee' => 50.00,
            'block_on_overdue' => true,
            'max_unpaid_fines' => 100.00,
            'is_active' => true,
        ])
        ->assertRedirect(route('administrators.library.policies.index'));

    $resolved = $policyService->policyFor($student);
    expect($resolved->loan_days)->toBe(10)
        ->and($resolved->max_active_loans)->toBe(4)
        ->and($resolved->grace_period_days)->toBe(2)
        ->and((float) $resolved->daily_fine_rate)->toBe(10.0);
});

it('calculates overdue fines with grace period and max cap, and tracks partial/full payment and waiver', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
    $book = Book::factory()->create(['school_id' => $school->id]);

    CirculationPolicy::query()->create([
        'patron_group' => 'student',
        'material_type' => 'default',
        'max_active_loans' => 3,
        'loan_days' => 7,
        'max_renewals' => 1,
        'renewal_days' => 7,
        'grace_period_days' => 1,
        'daily_fine_rate' => 15.00,
        'max_fine_amount' => 50.00,
        'block_on_overdue' => true,
        'max_unpaid_fines' => 100.00,
        'is_active' => true,
    ]);

    $record = BorrowRecord::query()->create([
        'school_id' => $school->id,
        'book_id' => $book->id,
        'user_id' => $student->id,
        'borrowed_at' => now()->subDays(12),
        'due_date' => now()->subDays(5),
        'status' => 'borrowed',
    ]);

    $policyService = app(CirculationPolicyService::class);
    $calc = $policyService->calculateOverdueFine($record);

    // 5 days overdue - 1 grace day = 4 billable days * 15 = 60 -> capped at 50
    expect($calc['days_overdue'])->toBe(5)
        ->and($calc['billable_days'])->toBe(4)
        ->and($calc['amount'])->toBe(50.0);

    $fineService = app(LibraryFineService::class);
    $fine = $fineService->assessFine($record, 'overdue', $calc['amount'], $librarian);

    expect((float) $record->fresh()->fine_amount)->toBe(50.0)
        ->and($fineService->openBalanceForUser($student))->toBe(50.0);

    // Partial payment via endpoint
    actingAs($librarian)
        ->postJson(route('administrators.library.fines.pay', $fine), [
            'amount' => 20.00,
            'payment_reference' => 'OR-1001',
        ])
        ->assertSuccessful()
        ->assertJsonPath('fine.status', LibraryFine::StatusPartial)
        ->assertJsonPath('fine.balance', 30);

    expect($fineService->openBalanceForUser($student))->toBe(30.0);

    // Waive remaining balance via endpoint
    actingAs($librarian)
        ->postJson(route('administrators.library.fines.waive', $fine), [
            'reason' => 'Approved librarian amnesty',
        ])
        ->assertSuccessful()
        ->assertJsonPath('fine.status', LibraryFine::StatusWaived);

    expect($fineService->openBalanceForUser($student))->toBe(0.0);
});
