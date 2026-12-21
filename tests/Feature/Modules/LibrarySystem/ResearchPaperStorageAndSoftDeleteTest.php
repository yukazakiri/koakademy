<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\ResearchPaper;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->withoutVite();
    Config::set('inertia.testing.ensure_pages_exist', false);
    Config::set('librarysystem.ebooks.disk', 'library-test');
    Config::set('filesystems.disks.library-test', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/disks/library-test'),
        'throw' => true,
    ]);

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);

    Storage::fake('public');
    Storage::fake('library-test');
});

it('stores research paper PDFs on the private library disk and streams them only to authorized staff', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    $cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $school->id]);

    $pdf = UploadedFile::fake()->createWithContent(
        'thesis.pdf',
        "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF"
    );

    actingAs($librarian)
        ->post(route('administrators.library.research-papers.store'), [
            'title' => 'Private Capstone Study',
            'type' => 'capstone',
            'status' => 'draft',
            'is_public' => false,
            'document_upload' => $pdf,
        ])
        ->assertRedirect(route('administrators.library.research-papers.index'));

    $paper = ResearchPaper::query()->where('title', 'Private Capstone Study')->firstOrFail();

    expect($paper->document_path)->not->toBeNull();
    Storage::disk('library-test')->assertExists($paper->document_path);
    Storage::disk('public')->assertMissing($paper->document_path);

    // Guests cannot access the admin document route
    auth()->logout();
    $this->get(route('administrators.library.research-papers.document', $paper))
        ->assertRedirect('/login');

    // Non-librarian staff receive 403
    actingAs($cashier)
        ->get(route('administrators.library.research-papers.document', $paper))
        ->assertForbidden();

    // Librarian can stream the private PDF inline with security headers
    actingAs($librarian)
        ->get(route('administrators.library.research-papers.document', $paper))
        ->assertSuccessful()
        ->assertHeader('content-type', 'application/pdf')
        ->assertHeader('x-content-type-options', 'nosniff')
        ->assertHeader('x-robots-tag', 'noindex, nofollow');
});

it('rejects non-pdf uploads and unsafe document URLs on research papers', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);

    $fakePdf = UploadedFile::fake()->createWithContent('spoof.pdf', '<html>not a pdf</html>');

    actingAs($librarian)
        ->post(route('administrators.library.research-papers.store'), [
            'title' => 'Spoofed PDF Paper',
            'type' => 'research',
            'status' => 'draft',
            'document_upload' => $fakePdf,
            'document_url' => 'javascript:alert(1)',
        ])
        ->assertSessionHasErrors(['document_upload', 'document_url']);
});

it('preserves cover image and document files when soft-deleting books and research papers', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);

    $bookCoverPath = UploadedFile::fake()->image('book-cover.jpg')->storePublicly('library/books/covers', 'public');
    $book = Book::factory()->create(['school_id' => $school->id, 'cover_image_path' => $bookCoverPath]);

    actingAs($librarian)
        ->delete(route('administrators.library.books.destroy', $book))
        ->assertRedirect(route('administrators.library.books.index'));

    expect($book->fresh()->trashed())->toBeTrue();
    Storage::disk('public')->assertExists($bookCoverPath);

    $paperCoverPath = UploadedFile::fake()->image('paper-cover.jpg')->storePublicly('library/research/covers', 'public');
    $paperDocPath = 'library/research/documents/keep-me.pdf';
    Storage::disk('library-test')->put($paperDocPath, "%PDF-1.4\n%%EOF");
    $paper = ResearchPaper::factory()->create([
        'school_id' => $school->id,
        'cover_image_path' => $paperCoverPath,
        'document_path' => $paperDocPath,
    ]);

    actingAs($librarian)
        ->delete(route('administrators.library.research-papers.destroy', $paper))
        ->assertRedirect(route('administrators.library.research-papers.index'));

    expect($paper->fresh()->trashed())->toBeTrue();
    Storage::disk('public')->assertExists($paperCoverPath);
    Storage::disk('library-test')->assertExists($paperDocPath);
});
