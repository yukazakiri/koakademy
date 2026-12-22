<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\StocktakingSession;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->withoutVite();
    Config::set('inertia.testing.ensure_pages_exist', false);

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('auto-catalogs book metadata via ISBN lookup with Open Library and Google Books fallback', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);

    Http::fake([
        'openlibrary.org/*' => Http::response([
            'ISBN:9780132350884' => [
                'title' => 'Clean Code',
                'authors' => [['name' => 'Robert C. Martin']],
                'publishers' => [['name' => 'Prentice Hall']],
                'publish_date' => 'August 2008',
                'number_of_pages' => 464,
                'subjects' => [['name' => 'Software Engineering']],
            ],
        ], 200),
    ]);

    actingAs($librarian)
        ->getJson(route('administrators.library.books.lookup-isbn', ['isbn' => '978-0-13-235088-4']))
        ->assertOk()
        ->assertJsonPath('book.source', 'open_library')
        ->assertJsonPath('book.title', 'Clean Code')
        ->assertJsonPath('book.publication_year', 2008)
        ->assertJsonPath('book.pages', 464);
});

it('imports CSV catalog with generated copies and exports CSV and valid MARC21 records', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);

    $csvBody = implode("\n", [
        'title,isbn,call_number,author,category,publisher,publication_year,pages,total_copies,location',
        '"Domain-Driven Design",9780321125217,QA76.76,"Eric Evans","Computer Science","Addison-Wesley",2003,560,2,"Shelf A-1"',
    ]);

    $file = UploadedFile::fake()->createWithContent('catalog.csv', $csvBody);

    actingAs($librarian)
        ->postJson(route('administrators.library.tools.import-csv'), [
            'file' => $file,
            'generate_copies' => true,
        ])
        ->assertOk()
        ->assertJsonPath('created', 1)
        ->assertJsonPath('copies_created', 2);

    $book = Book::query()->where('isbn', '9780321125217')->firstOrFail();
    expect($book->copies()->count())->toBe(2);

    actingAs($librarian)
        ->get(route('administrators.library.tools.export-csv'))
        ->assertOk()
        ->assertSee('Domain-Driven Design');

    $marcResponse = actingAs($librarian)
        ->get(route('administrators.library.tools.export-marc21'))
        ->assertOk();

    expect($marcResponse->getContent())->toContain('Domain-Driven Design')
        ->and($marcResponse->getContent())->toContain("\x1D");

    actingAs($librarian)
        ->get(route('administrators.library.tools.labels'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('administrators/library/tools/labels')
            ->has('labels', 2));
});

it('runs shelf stocktaking audit scans, detects discrepancies, and marks unscanned copies lost when completed', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);

    $book = Book::factory()->create(['school_id' => $school->id, 'title' => 'Systems Engineering', 'location' => 'Shelf B-2']);
    $copyPresent = $book->copies()->create([
        'school_id' => $school->id,
        'accession_number' => 'SYS-001',
        'barcode' => 'BC-SYS-001',
        'shelf_location' => 'Shelf B-2',
        'status' => CopyStatus::Available,
    ]);
    $copyMissing = $book->copies()->create([
        'school_id' => $school->id,
        'accession_number' => 'SYS-002',
        'barcode' => 'BC-SYS-002',
        'shelf_location' => 'Shelf B-2',
        'status' => CopyStatus::Available,
    ]);
    $copyBorrowed = $book->copies()->create([
        'school_id' => $school->id,
        'accession_number' => 'SYS-003',
        'barcode' => 'BC-SYS-003',
        'shelf_location' => 'Shelf B-2',
        'status' => CopyStatus::Borrowed,
    ]);
    $book->syncInventoryCountsFromCopies();

    $started = actingAs($librarian)
        ->postJson(route('administrators.library.tools.stocktaking.start'), [
            'name' => 'Shelf B-2 Audit',
            'shelf_location' => 'Shelf B-2',
        ])
        ->assertCreated()
        ->assertJsonPath('session.stats.expected', 2);

    $sessionId = (int) $started->json('session.id');

    // Scan present copy -> matched
    actingAs($librarian)
        ->postJson(route('administrators.library.tools.stocktaking.scan', $sessionId), ['code' => 'BC-SYS-001'])
        ->assertOk()
        ->assertJsonPath('result', 'matched')
        ->assertJsonPath('session.stats.missing', 1);

    // Scan borrowed copy found on shelf -> discrepancy
    actingAs($librarian)
        ->postJson(route('administrators.library.tools.stocktaking.scan', $sessionId), ['code' => 'BC-SYS-003'])
        ->assertOk()
        ->assertJsonPath('result', 'borrowed_on_shelf');

    // Complete audit and mark missing copy as Lost
    actingAs($librarian)
        ->postJson(route('administrators.library.tools.stocktaking.complete', $sessionId), [
            'mark_missing_as_lost' => true,
        ])
        ->assertOk()
        ->assertJsonPath('marked_lost', 1);

    $copyPresent->refresh();
    $copyMissing->refresh();
    $session = StocktakingSession::query()->findOrFail($sessionId);

    expect($session->status)->toBe('completed')
        ->and($copyPresent->resolvedStatus())->toBe(CopyStatus::Available)
        ->and($copyMissing->resolvedStatus())->toBe(CopyStatus::Lost);
});
