<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Modules\LibrarySystem\Jobs\AnalyzeResearchPaperIntegrityJob;
use Modules\LibrarySystem\Models\ResearchIntegrityReport;
use Modules\LibrarySystem\Models\ResearchPaper;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    $this->withoutVite();
    Http::preventStrayRequests();
    Config::set('inertia.testing.ensure_pages_exist', false);
    Config::set('librarysystem.research_integrity.external_driver', 'none');
    Config::set('librarysystem.research_integrity.external_citation_lookup', false);
    Config::set('librarysystem.research_integrity.auto_scan_on_submit', true);
    Storage::fake('library');
    Storage::fake('public');

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('detects overlapping passages against existing campus repository papers and scores unrelated papers at zero', function (): void {
    Http::fake([
        'https://api.crossref.org/*' => Http::response(['message' => ['items' => []]], 200),
        'https://api.openalex.org/*' => Http::response(['results' => []], 200),
    ]);

    $school = School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);

    $sharedParagraph = 'Distributed solar microgrid telemetry improves campus energy resilience by combining real time inverter diagnostics with automated battery load shedding across academic buildings during peak afternoon demand periods.';

    $archivePaper = ResearchPaper::factory()->create([
        'school_id' => $school->id,
        'title' => 'Campus Solar Microgrid Diagnostics',
        'publication_year' => 2025,
        'extracted_text' => "Introduction. {$sharedParagraph} Additional methodology regarding photovoltaic efficiency in tropical regions.",
    ]);

    $copiedSubmission = ResearchPaper::factory()->create([
        'school_id' => $school->id,
        'title' => 'Smart Energy Monitoring for University Buildings',
        'publication_year' => 2026,
        'extracted_text' => "Background overview. {$sharedParagraph} Conclusion summarizes future campus deployment.",
    ]);

    $originalSubmission = ResearchPaper::factory()->create([
        'school_id' => $school->id,
        'title' => 'Philippine Coastal Mangrove Carbon Sequestration Study',
        'publication_year' => 2026,
        'extracted_text' => 'Coastal mangrove ecosystems sequester substantial organic carbon within intertidal sediments across Visayan marine sanctuaries and estuaries.',
    ]);

    actingAs($librarian)
        ->postJson(route('administrators.library.research-papers.integrity-scan', $copiedSubmission))
        ->assertOk()
        ->assertJsonPath('report.status', 'completed')
        ->assertJsonPath('report.provider', 'builtin')
        ->assertJsonPath('report.campus_matches.0.paper_id', $archivePaper->id);

    $report = ResearchIntegrityReport::query()->where('research_paper_id', $copiedSubmission->id)->firstOrFail();

    expect($report->campus_similarity_percent)->toBeGreaterThan(40.0)
        ->and($report->overall_similarity_percent)->toBe($report->campus_similarity_percent)
        ->and($report->campus_matches)->toHaveCount(1)
        ->and($report->campus_matches[0]['sample_excerpts'])->not->toBeEmpty();

    actingAs($librarian)
        ->postJson(route('administrators.library.research-papers.integrity-scan', $originalSubmission))
        ->assertOk()
        ->assertJsonPath('report.campus_similarity_percent', 0)
        ->assertJsonPath('report.campus_matches', []);

    Http::assertNothingSent();
});

it('verifies DOIs and bibliography lines via Crossref and OpenAlex, flags retracted citations, and discovers related literature', function (): void {
    Config::set('librarysystem.research_integrity.external_citation_lookup', true);

    Http::fake([
        'https://api.crossref.org/works/10.1000%2Fvalid-study' => Http::response([
            'message' => [
                'DOI' => '10.1000/valid-study',
                'title' => ['Adaptive Learning Systems in Higher Education'],
                'author' => [['given' => 'Maria', 'family' => 'Santos']],
                'published-print' => ['date-parts' => [[2024]]],
                'is-referenced-by-count' => 87,
                'URL' => 'https://doi.org/10.1000/valid-study',
            ],
        ], 200),
        'https://api.crossref.org/works/10.1000%2Fretracted-study' => Http::response([
            'message' => [
                'DOI' => '10.1000/retracted-study',
                'title' => ['Flawed Automated Grading Experiment'],
                'author' => [['given' => 'John', 'family' => 'Roe']],
                'published-online' => ['date-parts' => [[2021]]],
                'relation' => [
                    'is-retracted-by' => [['id' => '10.1000/retraction-notice']],
                ],
                'URL' => 'https://doi.org/10.1000/retracted-study',
            ],
        ], 200),
        'https://api.crossref.org/works?*' => Http::response([
            'message' => ['items' => []],
        ], 200),
        'https://api.openalex.org/works?*' => Http::response([
            'results' => [
                [
                    'id' => 'https://openalex.org/W1001',
                    'doi' => 'https://doi.org/10.1234/oa-1',
                    'display_name' => 'Open Analytics for Campus Learning Platforms',
                    'publication_year' => 2025,
                    'cited_by_count' => 42,
                    'authorships' => [
                        ['author' => ['display_name' => 'Dr. Elena Cruz']],
                    ],
                    'open_access' => ['oa_url' => 'https://example.edu/papers/oa-1.pdf'],
                    'primary_location' => ['landing_page_url' => 'https://example.edu/papers/oa-1'],
                ],
                [
                    'id' => 'https://openalex.org/W1002',
                    'doi' => 'https://doi.org/10.1234/oa-2',
                    'display_name' => 'Predictive Retention Models in Universities',
                    'publication_year' => 2024,
                    'cited_by_count' => 19,
                    'authorships' => [
                        ['author' => ['display_name' => 'Prof. Carlo Reyes']],
                    ],
                    'open_access' => ['oa_url' => null],
                    'primary_location' => ['landing_page_url' => 'https://example.edu/papers/oa-2'],
                ],
            ],
        ], 200),
    ]);

    $school = School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);

    $paper = ResearchPaper::factory()->create([
        'school_id' => $school->id,
        'title' => 'AI Learning Analytics in Higher Education',
        'status' => 'submitted',
        'review_status' => 'approved',
        'is_public' => true,
        'extracted_text' => <<<'TEXT'
Abstract: This paper investigates adaptive learning analytics dashboards for undergraduate advising.

References
1. Santos, M. (2024). Adaptive Learning Systems in Higher Education. https://doi.org/10.1000/valid-study
2. Roe, J. (2021). Flawed Automated Grading Experiment. doi:10.1000/retracted-study
3. Phantom, A. (2025). Completely Fabricated Nonexistent Study Without DOI in Imaginary Journal of Everything.
TEXT,
    ]);

    actingAs($librarian)
        ->postJson(route('administrators.library.research-papers.integrity-scan', $paper))
        ->assertOk()
        ->assertJsonPath('report.total_references_found', 3)
        ->assertJsonPath('report.verified_references_count', 1)
        ->assertJsonPath('report.retracted_references_count', 1)
        ->assertJsonPath('report.unverified_references_count', 1)
        ->assertJsonCount(2, 'report.related_literature');

    // Admin report endpoint returns the persisted report
    actingAs($librarian)
        ->getJson(route('administrators.library.research-papers.integrity-report', $paper))
        ->assertOk()
        ->assertJsonPath('report.retracted_references_count', 1)
        ->assertJsonPath('driver.active_driver', 'builtin');

    // Admin index & edit pages include integrity metadata
    actingAs($librarian)
        ->get(route('administrators.library.research-papers.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('administrators/library/research-papers/index')
            ->where('papers.data.0.integrity.verified_references_count', 1)
            ->where('papers.data.0.integrity.retracted_references_count', 1));

    actingAs($librarian)
        ->get(route('administrators.library.research-papers.edit', $paper))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('administrators/library/research-papers/edit')
            ->where('integrity_report.total_references_found', 3)
            ->where('integrity_report.retracted_references_count', 1));

    Auth::forgetGuards();
    $this->assertGuest();

    // Public repository detail exposes ONLY related_literature (never internal plagiarism scores)
    get(route('library.research.show', $paper))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('library/research/show')
            ->has('paper.related_literature', 2)
            ->where('paper.related_literature.0.title', 'Open Analytics for Campus Learning Platforms')
            ->missing('paper.integrity_report')
            ->missing('paper.overall_similarity_percent')
            ->missing('paper.campus_matches'));
});

it('supports the pluggable CORE open-access full-text plagiarism driver', function (): void {
    Config::set('librarysystem.research_integrity.external_driver', 'core');
    Config::set('librarysystem.research_integrity.core.api_key', 'test-core-api-key');

    $distinctiveSentence = 'Autonomous agricultural drones equipped with multispectral cameras accurately estimate rice crop nitrogen deficiency across irrigated lowland farms.';

    Http::fake([
        'https://api.openalex.org/*' => Http::response(['results' => []], 200),
        'https://api.crossref.org/*' => Http::response(['message' => ['items' => []]], 200),
        'https://api.core.ac.uk/v3/search/works*' => Http::response([
            'results' => [
                [
                    'id' => 987654,
                    'title' => 'Multispectral Drone Imaging for Rice Nitrogen Detection',
                    'yearPublished' => 2024,
                    'doi' => '10.9999/core-drone-study',
                    'downloadUrl' => 'https://core.ac.uk/download/pdf/987654.pdf',
                    'authors' => [['name' => 'Dr. Luis Mendoza']],
                    'abstract' => $distinctiveSentence,
                ],
            ],
        ], 200),
    ]);

    $school = School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);

    $paper = ResearchPaper::factory()->create([
        'school_id' => $school->id,
        'title' => 'Drone Multispectral Nitrogen Estimation in Rice Fields',
        'extracted_text' => $distinctiveSentence,
    ]);

    actingAs($librarian)
        ->postJson(route('administrators.library.research-papers.integrity-scan', $paper))
        ->assertOk()
        ->assertJsonPath('report.provider', 'core')
        ->assertJsonPath('report.status', 'completed')
        ->assertJsonPath('report.external_matches.0.source', 'core')
        ->assertJsonPath('report.external_matches.0.title', 'Multispectral Drone Imaging for Rice Nitrogen Detection');

    $report = ResearchIntegrityReport::query()->where('research_paper_id', $paper->id)->firstOrFail();
    expect($report->external_similarity_percent)->toBeGreaterThan(0.0)
        ->and($report->overall_similarity_percent)->toBeGreaterThan(0.0);
});

it('submits async Copyleaks scans and securely ingests verified completion webhooks', function (): void {
    Config::set('librarysystem.research_integrity.external_driver', 'copyleaks');
    Config::set('librarysystem.research_integrity.copyleaks.email', 'library@school.edu');
    Config::set('librarysystem.research_integrity.copyleaks.api_key', 'copyleaks-secret-key');
    Config::set('librarysystem.research_integrity.copyleaks.webhook_secret', 'webhook-shared-secret-123');
    Config::set('librarysystem.research_integrity.copyleaks.sandbox', true);

    Http::fake([
        'https://api.openalex.org/*' => Http::response(['results' => []], 200),
        'https://api.crossref.org/*' => Http::response(['message' => ['items' => []]], 200),
        'https://id.copyleaks.com/v3/account/login/api' => Http::response([
            'access_token' => 'mock-copyleaks-jwt',
        ], 200),
        'https://api.copyleaks.com/v3/scans/submit/file/*' => Http::response([], 201),
    ]);

    $school = School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);

    $paper = ResearchPaper::factory()->create([
        'school_id' => $school->id,
        'title' => 'Blockchain Credential Verification for Registrars',
        'extracted_text' => 'Academic diploma verification systems increasingly leverage cryptographic signatures and decentralized registries to prevent credential tampering.',
    ]);

    $scanResponse = actingAs($librarian)
        ->postJson(route('administrators.library.research-papers.integrity-scan', $paper))
        ->assertOk()
        ->assertJsonPath('report.provider', 'copyleaks')
        ->assertJsonPath('report.status', 'pending');

    $scanId = (string) $scanResponse->json('report.external_scan_id');
    expect($scanId)->toStartWith('koa-rp-'.$paper->id.'-');

    $webhookPayload = [
        'results' => [
            'score' => ['aggregatedScore' => 42.5],
            'internet' => [
                [
                    'title' => 'Decentralized Academic Credentials Whitepaper',
                    'url' => 'https://example.org/credentials-whitepaper',
                    'matchedWords' => 120,
                    'introduction' => 'Academic diploma verification systems increasingly leverage cryptographic signatures...',
                ],
            ],
        ],
    ];

    Auth::forgetGuards();
    $this->assertGuest();

    // Reject missing or invalid webhook secret
    postJson("/api/v1/library/webhooks/copyleaks/completed/{$scanId}", $webhookPayload)
        ->assertForbidden();

    postJson("/api/v1/library/webhooks/copyleaks/completed/{$scanId}", $webhookPayload, [
        'X-Copyleaks-Secret' => 'wrong-secret',
    ])->assertForbidden();

    // Accept valid webhook secret and finalize report
    postJson("/api/v1/library/webhooks/copyleaks/completed/{$scanId}", $webhookPayload, [
        'X-Copyleaks-Secret' => 'webhook-shared-secret-123',
    ])
        ->assertOk()
        ->assertJsonPath('received', true)
        ->assertJsonPath('status', 'completed')
        ->assertJsonPath('overall_similarity_percent', 42.5);

    $updatedReport = ResearchIntegrityReport::query()->withoutGlobalScopes()->where('external_scan_id', $scanId)->firstOrFail();
    expect($updatedReport->status)->toBe('completed')
        ->and($updatedReport->external_similarity_percent)->toBe(42.5)
        ->and($updatedReport->overall_similarity_percent)->toBe(42.5)
        ->and($updatedReport->external_matches)->toHaveCount(1)
        ->and($updatedReport->external_matches[0]['source'])->toBe('copyleaks');
});

it('enforces librarian authorization on integrity endpoints and auto-dispatches integrity checks on student submission', function (): void {
    Queue::fake();

    $school = School::factory()->create();
    $cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $school->id]);
    $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);

    $paper = ResearchPaper::factory()->create(['school_id' => $school->id]);

    actingAs($cashier)
        ->getJson(route('administrators.library.research-papers.integrity-report', $paper))
        ->assertForbidden();

    actingAs($cashier)
        ->postJson(route('administrators.library.research-papers.integrity-scan', $paper))
        ->assertForbidden();

    $pdf = UploadedFile::fake()->createWithContent('thesis.pdf', "%PDF-1.4\n%student-thesis");

    actingAs($student)
        ->post(route('library.research.submit.store'), [
            'title' => 'Automated Campus Library Queue Analytics',
            'type' => 'thesis',
            'advisor_name' => 'Dr. Ramon Villanueva',
            'contributors' => 'Student Researcher',
            'publication_year' => 2026,
            'abstract' => 'This thesis evaluates real-time library circulation queues and digital hold analytics for higher education campuses.',
            'keywords' => 'library, queues, analytics',
            'document_upload' => $pdf,
        ])
        ->assertRedirect(route('library.research.submit.create'));

    $submittedPaper = ResearchPaper::query()->where('submitted_by_user_id', $student->id)->firstOrFail();

    Queue::assertPushed(
        AnalyzeResearchPaperIntegrityJob::class,
        fn (AnalyzeResearchPaperIntegrityJob $job): bool => $job->researchPaperId === $submittedPaper->id
            && $job->triggeredByUserId === $student->id,
    );
});
