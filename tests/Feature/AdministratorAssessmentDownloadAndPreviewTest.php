<?php

declare(strict_types=1);

use App\Contracts\AssessmentFormPdfRenderer;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Department;
use App\Models\GeneralSetting;
use App\Models\Resource;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    Storage::fake('private');
    Storage::fake('public');

    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);

    $this->school = School::factory()->create();
    $this->department = Department::factory()->create(['school_id' => $this->school->id]);
    $this->course = Course::factory()->create([
        'school_id' => $this->school->id,
        'department_id' => $this->department->id,
    ]);
    $this->student = Student::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->course->id,
    ]);
    $this->enrollment = StudentEnrollment::factory()->create([
        'student_id' => $this->student->id,
        'course_id' => $this->course->id,
        'school_id' => $this->school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    $this->registrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->school->id,
    ]);
    $this->studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'email' => $this->student->email,
        'record_id' => $this->student->id,
        'school_id' => $this->school->id,
    ]);
});

it('generates and stores an assessment PDF on demand when downloading from the administrator portal with no existing file', function (): void {
    $fakePdf = '%PDF-1.4 On-Demand Generated Assessment';

    $this->app->instance(AssessmentFormPdfRenderer::class, new class($fakePdf) implements AssessmentFormPdfRenderer
    {
        public int $renderCount = 0;

        public function __construct(private string $pdfBytes) {}

        public function render(StudentEnrollment $enrollment, string $outputPath): void
        {
            $this->renderCount++;
            file_put_contents($outputPath, $this->pdfBytes);
        }
    });

    $response = $this->actingAs($this->registrar)
        ->get(portalUrlForAdministrators("/administrators/enrollments/{$this->enrollment->id}/assessment-download"));

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->getContent())->toBe($fakePdf)
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment; filename="assessment-'.$this->enrollment->id);

    $storedResource = $this->enrollment->resources()->where('type', 'assessment')->latest('id')->first();
    expect($storedResource)->not->toBeNull()
        ->and($storedResource->disk)->toBe('private');

    Storage::disk('private')->assertExists($storedResource->file_path);
});

it('normalizes legacy absolute storage paths when downloading a stored assessment resource', function (): void {
    $pdfContent = '%PDF-1.4 Legacy Absolute Path Assessment';
    $relativePath = 'assessments/legacy-abs-assessment.pdf';
    Storage::disk('private')->put($relativePath, $pdfContent);

    $resource = Resource::create([
        'resourceable_id' => $this->enrollment->id,
        'resourceable_type' => StudentEnrollment::class,
        'type' => 'assessment',
        'file_path' => '/var/www/html/storage/app/private/'.$relativePath,
        'file_name' => 'legacy-abs-assessment.pdf',
        'mime_type' => 'application/pdf',
        'disk' => 'private',
        'file_size' => mb_strlen($pdfContent),
    ]);

    $response = $this->actingAs($this->registrar)
        ->get(portalUrlForAdministrators("/administrators/enrollments/{$this->enrollment->id}/assessment-download?resource={$resource->id}"));

    $response->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="legacy-abs-assessment.pdf"')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->getContent())->toBe($pdfContent);
});

it('blocks students from downloading via the administrator portal assessment download route', function (): void {
    $this->actingAs($this->studentUser)
        ->get(portalUrlForAdministrators("/administrators/enrollments/{$this->enrollment->id}/assessment-download"))
        ->assertForbidden();
});

it('returns 404 for soft-deleted enrollments on the portal assessment download route with or without resource parameter', function (): void {
    $filePath = 'assessments/trashed-assessment.pdf';
    Storage::disk('private')->put($filePath, '%PDF-1.4 Trashed');

    $resource = Resource::create([
        'resourceable_id' => $this->enrollment->id,
        'resourceable_type' => StudentEnrollment::class,
        'type' => 'assessment',
        'file_path' => $filePath,
        'file_name' => 'trashed-assessment.pdf',
        'mime_type' => 'application/pdf',
        'disk' => 'private',
        'file_size' => 16,
    ]);

    $this->enrollment->delete();

    $this->actingAs($this->registrar)
        ->get(portalUrlForAdministrators("/administrators/enrollments/{$this->enrollment->id}/assessment-download"))
        ->assertNotFound();

    $this->actingAs($this->registrar)
        ->get(portalUrlForAdministrators("/administrators/enrollments/{$this->enrollment->id}/assessment-download?resource={$resource->id}"))
        ->assertNotFound();
});

it('exposes relative portal assessment download URLs on enrollment show and hides mobile navigation on assessment preview', function (): void {
    $resource = Resource::create([
        'resourceable_id' => $this->enrollment->id,
        'resourceable_type' => StudentEnrollment::class,
        'type' => 'assessment',
        'file_path' => 'assessments/stored-assessment.pdf',
        'file_name' => 'stored-assessment.pdf',
        'mime_type' => 'application/pdf',
        'disk' => 'private',
        'file_size' => 128,
    ]);

    $expectedBasePath = "/administrators/enrollments/{$this->enrollment->id}/assessment-download";

    $this->actingAs($this->registrar)
        ->get(portalUrlForAdministrators("/administrators/enrollments/{$this->enrollment->id}"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('document_links.assessment_download_url', $expectedBasePath)
            ->where('enrollment.resources.0.download_url', "{$expectedBasePath}?resource={$resource->id}")
        );

    $this->actingAs($this->registrar)
        ->get(portalUrlForAdministrators("/administrators/enrollments/{$this->enrollment->id}/assessment-preview"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/enrollments/assessment-preview', false)
            ->where('assessmentDownloadUrl', $expectedBasePath)
            ->where('hideMobileNavigation', true)
        );
});
