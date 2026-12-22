<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Modules\LibrarySystem\Models\ResearchPaper;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function (): void {
    $this->withoutVite();
    Config::set('inertia.testing.ensure_pages_exist', false);
    Storage::fake('library');
    Storage::fake('public');

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('lists only approved public research papers on the repository and streams PDFs with citations', function (): void {
    Storage::disk('library')->put('library/research/documents/approved.pdf', "%PDF-1.4\nApproved paper");
    Storage::disk('library')->put('library/research/documents/private.pdf', "%PDF-1.4\nPrivate draft");

    $published = ResearchPaper::factory()->create([
        'title' => 'AI-Assisted Learning Analytics in Campus Portals',
        'type' => 'thesis',
        'advisor_name' => 'Dr. Elena Santos',
        'contributors' => 'Juan Dela Cruz, Maria Santos',
        'publication_year' => 2026,
        'status' => 'submitted',
        'review_status' => 'approved',
        'is_public' => true,
        'document_path' => 'library/research/documents/approved.pdf',
    ]);

    $privatePending = ResearchPaper::factory()->create([
        'title' => 'Unreviewed Confidential Draft',
        'type' => 'capstone',
        'status' => 'submitted',
        'review_status' => 'pending_review',
        'is_public' => false,
        'document_path' => 'library/research/documents/private.pdf',
    ]);

    // Guest sees published work, never private pending work
    get(route('library.research.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('library/research/index')
            ->where('stats.total', 1)
            ->has('papers.data', 1)
            ->where('papers.data.0.id', $published->id));

    // Guest can view detail + citations and stream approved PDF
    get(route('library.research.show', $published))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('library/research/show')
            ->where('paper.id', $published->id)
            ->where('paper.has_document', true)
            ->has('paper.citations.apa')
            ->has('paper.citations.mla')
            ->has('paper.citations.chicago')
            ->has('paper.citations.bibtex'));

    get(route('library.research.document', $published))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    // Guest receives 404 for private/pending submission (detail & document)
    get(route('library.research.show', $privatePending))->assertNotFound();
    get(route('library.research.document', $privatePending))->assertNotFound();
});

it('supports student self-submission on private disk and librarian revision/approval workflow', function (): void {
    Queue::fake();

    $school = School::query()->first() ?? School::factory()->create();
    $studentUser = User::factory()->create([
        'name' => 'Ana Reyes',
        'email' => 'ana.reyes@school.test',
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);
    $otherStudent = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);

    Student::factory()->create([
        'school_id' => $school->id,
        'first_name' => 'Ana',
        'last_name' => 'Reyes',
        'email' => 'ana.reyes@school.test',
    ]);

    $pdf = UploadedFile::fake()->createWithContent('capstone.pdf', "%PDF-1.4\n%fake-pdf-body");

    actingAs($studentUser)
        ->post(route('library.research.submit.store'), [
            'title' => 'Smart Solar Microgrid Telemetry for Philippine Campuses',
            'type' => 'capstone',
            'advisor_name' => 'Engr. Roberto Cruz',
            'contributors' => 'Ana Reyes, Paolo Garcia',
            'publication_year' => 2026,
            'abstract' => 'This study designs and evaluates an IoT telemetry architecture for campus solar microgrids.',
            'keywords' => 'solar, microgrid, IoT',
            'document_upload' => $pdf,
        ])
        ->assertRedirect(route('library.research.submit.create'));

    $paper = ResearchPaper::query()->where('submitted_by_user_id', $studentUser->id)->firstOrFail();

    expect($paper->review_status)->toBe('pending_review')
        ->and($paper->is_public)->toBeFalse()
        ->and($paper->document_path)->not->toBeNull();
    Storage::disk('library')->assertExists($paper->document_path);

    // Owner can view their own pending submission & PDF; other students cannot
    actingAs($studentUser)->get(route('library.research.show', $paper))->assertOk();
    actingAs($studentUser)->get(route('library.research.document', $paper))->assertOk();
    actingAs($otherStudent)->get(route('library.research.show', $paper))->assertNotFound();
    actingAs($otherStudent)->get(route('library.research.document', $paper))->assertNotFound();

    // Librarian requests revision (requires notes)
    actingAs($librarian)
        ->postJson(route('administrators.library.research-papers.review', $paper), [
            'decision' => 'request_revision',
        ])
        ->assertStatus(422);

    actingAs($librarian)
        ->postJson(route('administrators.library.research-papers.review', $paper), [
            'decision' => 'request_revision',
            'review_notes' => 'Please add the signed approval sheet on page 2.',
        ])
        ->assertOk()
        ->assertJsonPath('review_status', 'revision_requested');

    // Librarian approves & publishes publicly
    actingAs($librarian)
        ->postJson(route('administrators.library.research-papers.review', $paper), [
            'decision' => 'approve',
            'publish_publicly' => true,
        ])
        ->assertOk()
        ->assertJsonPath('review_status', 'approved')
        ->assertJsonPath('is_public', true);

    // Now visible publicly in repository
    get(route('library.research.show', $paper))->assertOk();
});
