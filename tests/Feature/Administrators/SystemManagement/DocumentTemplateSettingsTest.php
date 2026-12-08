<?php

declare(strict_types=1);

use App\Contracts\AssessmentFormPdfRenderer;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Department;
use App\Models\GeneralSetting;
use App\Models\RegistrarDocumentIssuance;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Documents\BuiltInDocumentTemplateProvider;
use App\Services\Documents\DocumentTemplateSettingsService;
use App\Services\RegistrarDocumentIssuanceService;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    $this->withoutVite();
    activity()->enableLogging();
});

function createDocumentTemplateAdmin(bool $grantPermissions = true): User
{
    $school = School::factory()->create();
    $user = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $school->id,
    ]);

    if ($grantPermissions) {
        foreach (['View:SystemManagementDocumentTemplates', 'Update:SystemManagementDocumentTemplates'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $user->givePermissionTo([
            'View:SystemManagementDocumentTemplates',
            'Update:SystemManagementDocumentTemplates',
        ]);
    }

    return $user;
}

function validDocumentTemplatePayload(array $overrides = []): array
{
    return array_replace_recursive([
        'provider' => BuiltInDocumentTemplateProvider::PROVIDER_KEY,
        'default_template' => 'modern_minimal',
        'document_templates' => [
            'assessment_form' => 'koakademy_assessment',
            'certificate_of_enrollment' => 'classic_registrar',
            'registration_form' => null,
            'grade_report' => null,
            'official_receipt' => 'compact_official',
            'official_invoice' => null,
        ],
        'options' => [
            'paper_size' => 'Letter',
            'accent_color' => '#0f766e',
            'use_school_brand_color' => false,
            'show_logo' => true,
            'show_qr_verification' => true,
            'show_signatories' => true,
            'show_document_control_number' => true,
            'footer_note' => 'Verified official campus record.',
            'signatories' => [
                'assessed_by_label' => 'Adviser / Assessor',
                'registrar_label' => 'University Registrar',
                'registrar_name' => 'Dr. Elena Reyes',
                'cashier_label' => 'Chief Cashier',
                'cashier_name' => 'Roberto Santos',
            ],
        ],
        'change_reason' => 'Adopt refreshed registrar template for SY 2026-2027',
    ], $overrides);
}

it('renders document template settings with koakademy_assessment as default', function (): void {
    $admin = createDocumentTemplateAdmin();

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/system-management/document-templates'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/system-management/document-templates', false)
            ->where('document_template_settings.provider', BuiltInDocumentTemplateProvider::PROVIDER_KEY)
            ->where('document_template_settings.default_template', BuiltInDocumentTemplateProvider::DEFAULT_TEMPLATE)
            ->where('document_template_settings.revision', 1)
            ->has('document_template_providers', 1)
            ->has('document_template_types', 6)
            ->has('document_template_audit_logs'));
});

it('forbids administrators without document template permissions', function (): void {
    $admin = createDocumentTemplateAdmin(grantPermissions: false);

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/system-management/document-templates'))
        ->assertForbidden();

    $this->actingAs($admin)
        ->put(portalUrlForAdministrators('/administrators/system-management/document-templates'), validDocumentTemplatePayload())
        ->assertForbidden();
});

it('updates document template provider settings and records an auditable activity log diff', function (): void {
    $admin = createDocumentTemplateAdmin();

    $this->actingAs($admin)
        ->put(portalUrlForAdministrators('/administrators/system-management/document-templates'), validDocumentTemplatePayload())
        ->assertRedirect();

    $stored = GeneralSetting::query()->firstOrFail()->more_configs[DocumentTemplateSettingsService::CONFIG_KEY];
    expect($stored['provider'])->toBe(BuiltInDocumentTemplateProvider::PROVIDER_KEY)
        ->and($stored['default_template'])->toBe('modern_minimal')
        ->and($stored['document_templates']['certificate_of_enrollment'])->toBe('classic_registrar')
        ->and($stored['document_templates']['official_receipt'])->toBe('compact_official')
        ->and($stored['options']['paper_size'])->toBe('Letter')
        ->and($stored['options']['accent_color'])->toBe('#0f766e')
        ->and($stored['options']['signatories']['registrar_name'])->toBe('Dr. Elena Reyes')
        ->and($stored['revision'])->toBe(2);

    $activity = Activity::query()
        ->where('log_name', DocumentTemplateSettingsService::AUDIT_LOG_NAME)
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->event)->toBe('updated')
        ->and($activity->causer_id)->toBe($admin->id)
        ->and($activity->subject_type)->toBe(GeneralSetting::class)
        ->and($activity->properties['revision'])->toBe(2)
        ->and($activity->properties['reason'])->toBe('Adopt refreshed registrar template for SY 2026-2027')
        ->and($activity->properties['changed_keys'])->toContain('default_template', 'document_templates.certificate_of_enrollment', 'options.paper_size')
        ->and($activity->properties['old']['default_template'])->toBe('koakademy_assessment')
        ->and($activity->properties['attributes']['default_template'])->toBe('modern_minimal')
        ->and($activity->attribute_changes['old']['default_template'])->toBe('koakademy_assessment')
        ->and($activity->attribute_changes['attributes']['default_template'])->toBe('modern_minimal');
});

it('rejects invalid provider, unknown template, and invalid hex colors', function (): void {
    $admin = createDocumentTemplateAdmin();

    $this->actingAs($admin)
        ->put(portalUrlForAdministrators('/administrators/system-management/document-templates'), validDocumentTemplatePayload([
            'provider' => 'unknown_provider',
            'default_template' => 'non_existent_layout',
            'options' => [
                'accent_color' => 'blue',
                'paper_size' => 'Tabloid',
            ],
        ]))
        ->assertSessionHasErrors([
            'provider',
            'default_template',
            'options.accent_color',
            'options.paper_size',
        ]);
});

it('resets document template settings to koakademy_assessment defaults with audit trail', function (): void {
    $admin = createDocumentTemplateAdmin();
    $service = app(DocumentTemplateSettingsService::class);
    $service->update(validDocumentTemplatePayload(), $admin, 'Initial customization');

    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/system-management/document-templates/reset'), [
            'change_reason' => 'Revert to canonical assessment design',
        ])
        ->assertRedirect();

    $current = $service->get();
    expect($current['default_template'])->toBe('koakademy_assessment')
        ->and($current['document_templates']['certificate_of_enrollment'])->toBeNull()
        ->and($current['revision'])->toBe(3);

    $resetLog = Activity::query()
        ->where('log_name', DocumentTemplateSettingsService::AUDIT_LOG_NAME)
        ->where('event', 'reset')
        ->latest('id')
        ->first();

    expect($resetLog)->not->toBeNull()
        ->and($resetLog->causer_id)->toBe($admin->id)
        ->and($resetLog->properties['reason'])->toBe('Revert to canonical assessment design');
});

it('renders live synthetic HTML previews for every document type and layout', function (string $documentType, string $templateKey): void {
    $admin = createDocumentTemplateAdmin();

    $response = $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/system-management/document-templates/preview?'.http_build_query([
            'document_type' => $documentType,
            'provider' => BuiltInDocumentTemplateProvider::PROVIDER_KEY,
            'template' => $templateKey,
            'accent_color' => '#1e40af',
            'show_logo' => '1',
            'show_qr_verification' => '1',
            'show_signatories' => '1',
            'show_document_control_number' => '1',
        ])));

    $response->assertSuccessful();
    expect($response->getContent())->toContain('tpl-'.$templateKey)
        ->and($response->getContent())->toContain('DELA CRUZ, JUAN SANTOS');
})->with([
    'assessment default' => ['assessment_form', 'koakademy_assessment'],
    'cor classic' => ['certificate_of_enrollment', 'classic_registrar'],
    'registration modern' => ['registration_form', 'modern_minimal'],
    'grade compact' => ['grade_report', 'compact_official'],
    'receipt default' => ['official_receipt', 'koakademy_assessment'],
    'invoice modern' => ['official_invoice', 'modern_minimal'],
]);

it('exposes document template settings and audit logs over Sanctum Admin API with RBAC', function (): void {
    $unauthorized = createDocumentTemplateAdmin(grantPermissions: false);
    Sanctum::actingAs($unauthorized, ['*']);

    $this->getJson('/api/v1/admin/settings/document-templates')->assertForbidden();
    $this->putJson('/api/v1/admin/settings/document-templates', validDocumentTemplatePayload())->assertForbidden();

    $admin = createDocumentTemplateAdmin();
    Sanctum::actingAs($admin, ['*']);

    $this->getJson('/api/v1/admin/settings/document-templates')
        ->assertSuccessful()
        ->assertJsonPath('settings.default_template', 'koakademy_assessment')
        ->assertJsonPath('providers.0.key', BuiltInDocumentTemplateProvider::PROVIDER_KEY);

    $this->putJson('/api/v1/admin/settings/document-templates', validDocumentTemplatePayload())
        ->assertSuccessful()
        ->assertJsonPath('settings.default_template', 'modern_minimal')
        ->assertJsonPath('settings.revision', 2);

    $this->getJson('/api/v1/admin/settings/document-templates/audit-logs')
        ->assertSuccessful()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.event', 'updated')
        ->assertJsonPath('data.0.causer.id', $admin->id);

    $this->postJson('/api/v1/admin/settings/document-templates/reset', ['change_reason' => 'API reset'])
        ->assertSuccessful()
        ->assertJsonPath('settings.default_template', 'koakademy_assessment')
        ->assertJsonPath('settings.revision', 3);
});

it('embeds template provenance in signed registrar issuances, PDF renders, and response headers', function (): void {
    Pdf::fake();

    $school = School::factory()->create();
    $department = Department::factory()->create(['school_id' => $school->id]);
    $course = Course::factory()->create(['school_id' => $school->id, 'department_id' => $department->id]);
    $admin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $school->id,
    ]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
    ]);
    $enrollment = StudentEnrollment::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'academic_year' => 1,
        'status' => 'Enrolled',
        'terminal_outcome' => 'completed',
    ]);

    // 1. Verify AssessmentFormPdfRenderer resolves default koakademy_assessment template
    $tmpPdf = tempnam(sys_get_temp_dir(), 'test_assmt_').'.pdf';
    app(AssessmentFormPdfRenderer::class)->render($enrollment, $tmpPdf);
    @unlink($tmpPdf);

    // 2. Verify RegistrarDocumentIssuanceService signs template provenance & logs document_issuance activity
    $issuanceService = app(RegistrarDocumentIssuanceService::class);
    $issued = $issuanceService->issue(
        student: $student,
        enrollment: $enrollment,
        actor: $admin,
        template: 'certificate_of_enrollment',
        variant: 'full_certificate',
        payload: [
            'school' => ['name' => $school->name],
            'student' => ['student_number' => $student->student_id, 'full_name' => $student->full_name, 'course_code' => $course->code, 'year_level' => 1],
            'enrollment' => ['school_year' => '2026-2027', 'semester' => 1, 'semester_label' => '1st Semester', 'status' => 'Enrolled', 'total_units' => 3, 'subjects' => []],
        ],
    );

    /** @var RegistrarDocumentIssuance $record */
    $record = $issued['issuance'];
    expect($record->snapshot['template_provider'])->toBe('koakademy_builtin')
        ->and($record->snapshot['template_key'])->toBe('koakademy_assessment')
        ->and($record->snapshot['template_revision'])->toBe(1)
        ->and($issuanceService->hasValidIntegrity($record))->toBeTrue();

    $issuanceActivity = Activity::query()
        ->where('log_name', 'document_issuance')
        ->where('subject_type', RegistrarDocumentIssuance::class)
        ->where('subject_id', $record->id)
        ->first();
    expect($issuanceActivity)->not->toBeNull()
        ->and($issuanceActivity->event)->toBe('issued')
        ->and($issuanceActivity->properties['template_key'])->toBe('koakademy_assessment');

    // 3. Switch COR override to classic_registrar and verify API header reflects updated template
    app(DocumentTemplateSettingsService::class)->update(validDocumentTemplatePayload(), $admin, 'COR classic switch');

    Sanctum::actingAs($admin, ['*']);
    $response = $this->get("/api/v1/admin/enrollments/{$enrollment->id}/documents/cor?variant=full_certificate");
    $response->assertSuccessful();
    expect($response->headers->get('X-Document-Template'))->toBe('koakademy_builtin:classic_registrar');
});
