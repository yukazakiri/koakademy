<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\ResearchPaper;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('serves public catalog, book details with citations, and research repository via /api/v1/library/*', function (): void {
    $book = Book::factory()->create([
        'title' => 'Mobile Systems Engineering',
        'total_copies' => 2,
        'available_copies' => 2,
    ]);

    ResearchPaper::factory()->create([
        'title' => 'Approved Campus Research',
        'status' => 'submitted',
        'review_status' => 'approved',
        'is_public' => true,
    ]);

    getJson('/api/v1/library/catalog')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $book->id);

    getJson("/api/v1/library/books/{$book->id}")
        ->assertOk()
        ->assertJsonPath('book.id', $book->id)
        ->assertJsonStructure(['book' => ['physical_availability', 'citations'], 'hold_info']);

    getJson('/api/v1/library/research')
        ->assertOk()
        ->assertJsonPath('total', 1);

    // Authenticated endpoints reject guests
    getJson('/api/v1/library/me')->assertUnauthorized();
});

it('supports Sanctum-authenticated patron dossier, holds, self-renewal, and study notes over the Mobile API', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
    Sanctum::actingAs($student);

    $holdBook = Book::factory()->create(['school_id' => $school->id, 'title' => 'Reserve Me Mobile', 'total_copies' => 1, 'available_copies' => 1]);
    $holdBook->copies()->create(['school_id' => $school->id, 'accession_number' => 'MOB-001', 'barcode' => 'BC-MOB-001']);
    $holdBook->syncInventoryCountsFromCopies();

    $loanBook = Book::factory()->create(['school_id' => $school->id, 'title' => 'Renew Me Mobile', 'total_copies' => 1, 'available_copies' => 0]);
    $loan = BorrowRecord::query()->create([
        'school_id' => $school->id,
        'book_id' => $loanBook->id,
        'user_id' => $student->id,
        'borrowed_at' => now()->subDays(2),
        'due_date' => now()->addDays(5),
        'status' => 'borrowed',
        'renewals_count' => 0,
    ]);

    // Place hold via API
    $holdRes = postJson("/api/v1/library/books/{$holdBook->id}/holds")
        ->assertCreated()
        ->assertJsonPath('hold.status', 'ready');

    $holdId = (int) $holdRes->json('hold.id');

    // Patron dossier includes active loan and ready book hold
    getJson('/api/v1/library/me')
        ->assertOk()
        ->assertJsonPath('patron.stats.active_loans', 1)
        ->assertJsonPath('patron.stats.ready_pickups_count', 1);

    // Renew loan via API
    postJson("/api/v1/library/loans/{$loan->id}/renew")
        ->assertOk()
        ->assertJsonPath('renewals_count', 1);

    // Synced study note via API
    $noteRes = postJson("/api/v1/library/books/{$loanBook->id}/notes", [
        'page' => 7,
        'note' => 'Important diagram on page 7.',
        'color' => 'emerald',
    ])->assertCreated();

    $noteId = (int) $noteRes->json('data.id');

    getJson("/api/v1/library/books/{$loanBook->id}/notes")
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->deleteJson("/api/v1/library/books/{$loanBook->id}/notes/{$noteId}")->assertNoContent();
    $this->deleteJson("/api/v1/library/holds/{$holdId}")->assertOk();
});
