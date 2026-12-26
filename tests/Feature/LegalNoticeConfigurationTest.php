<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Features\Toggles\OnlineCollegeEnrollment;
use App\Models\Course;
use App\Models\EnrollmentConsentRecord;
use App\Models\LegalNoticeConfiguration;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\LegalNoticeSettingsService;
use App\Services\LegalNoticeTemplates;
use App\Services\StudentConfigurationService;
use App\Services\TenantContext;
use App\Support\SystemManagementPermissions;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

function grantLegalNoticePermissions(User $user, bool $includeUpdate = true): void
{
    $permissions = [SystemManagementPermissions::viewPermission('legal_notices')];
    if ($includeUpdate) {
        $permissions[] = SystemManagementPermissions::updatePermission('legal_notices');
    }

    foreach ($permissions as $permission) {
        if ($permission !== null) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
            $user->givePermissionTo($permission);
        }
    }
}

function validApplicantPayload(Course $course, array $overrides = []): array
{
    return array_replace_recursive([
        'first_name' => 'Amina',
        'last_name' => 'Reyes',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2001-05-10',
        'gender' => 'female',
        'nationality' => 'Global',
        'address' => '100 Main Road',
        'email' => 'amina.applicant@example.edu',
        'phone' => '+15550100100',
        'civil_status' => 'Single',
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'personal_contact' => '+15550100100',
            'emergency_contact_name' => 'Parent Example',
            'emergency_contact_phone' => '+15550100101',
            'emergency_contact_relationship' => 'Parent',
        ],
        'parents' => [
            'guardian_name' => 'Parent Example',
            'guardian_relationship' => 'Parent',
            'guardian_contact' => '+15550100101',
        ],
        'education' => [
            'elementary_school' => 'Central Elementary',
        ],
        'consent' => true,
        'marketing_consent' => false,
    ], $overrides);
}

function validLegalNoticeUpdatePayload(string $scopeType, ?int $schoolId = null, array $overrides = []): array
{
    $defaults = LegalNoticeTemplates::unconfiguredDefaults();

    return array_replace_recursive([
        'scope_type' => $scopeType,
        'school_id' => $schoolId,
        'privacy' => $defaults['privacy'],
        'terms' => $defaults['terms'],
        'enrollment_consent' => $defaults['enrollment_consent'],
    ], $overrides);
}

function assertNoHardcodedLegacyDefaults(string $serialized): void
{
    expect($serialized)
        ->not->toContain('10173')
        ->not->toContain('Data Privacy Act of 2012')
        ->not->toContain('National Privacy Commission')
        ->not->toContain('privacy.gov.ph')
        ->not->toContain('Baguio')
        ->not->toContain('Cordillera')
        ->not->toContain('Pasay City')
        ->not->toContain('support@koakademy.edu')
        ->not->toContain('December 6, 2025');
}

it('shows explicit safe unconfigured notices with no jurisdiction defaults or project email', function (): void {
    $this->withoutVite();

    $privacyResponse = get(route('privacy-policy'))->assertOk();
    $privacyResponse->assertInertia(fn (Assert $page): Assert => $page
        ->component('privacy-policy', false)
        ->where('document.mode', 'unconfigured')
        ->where('document.version', 'unconfigured')
        ->where('document.contact_email', null)
        ->where('scope', 'unconfigured'));
    assertNoHardcodedLegacyDefaults(json_encode($privacyResponse->viewData('page'), JSON_THROW_ON_ERROR));

    $termsResponse = get(route('terms-of-service'))->assertOk();
    $termsResponse->assertInertia(fn (Assert $page): Assert => $page
        ->component('terms-of-service', false)
        ->where('document.mode', 'unconfigured')
        ->where('document.version', 'unconfigured')
        ->where('document.contact_email', null)
        ->where('scope', 'unconfigured'));
    assertNoHardcodedLegacyDefaults(json_encode($termsResponse->viewData('page'), JSON_THROW_ON_ERROR));

    $school = School::factory()->create(['name' => 'Neutral Campus', 'is_active' => true]);
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $school->id);
    app(TenantContext::class)->setCurrentSchool($school);

    $enrollmentPage = get(route('enrollment.create'))->assertOk();
    $enrollmentPage->assertInertia(fn (Assert $page): Assert => $page
        ->component('enrollment/index', false)
        ->where('legal_notice.scope', 'unconfigured')
        ->where('legal_notice.privacy.mode', 'unconfigured')
        ->where('legal_notice.privacy.version', 'unconfigured')
        ->where('legal_notice.notice_hash', fn (string $hash): bool => mb_strlen($hash) === 64));
    assertNoHardcodedLegacyDefaults(json_encode($enrollmentPage->viewData('page')['props']['legal_notice'], JSON_THROW_ON_ERROR));

    $course = Course::factory()->create([
        'school_id' => $school->id,
        'department' => 'TESDA',
        'is_active' => true,
    ]);

    $noticeHash = $enrollmentPage->viewData('page')['props']['legal_notice']['notice_hash'];

    post(route('enrollment.store'), validApplicantPayload($course, [
        'legal_notice_hash' => $noticeHash,
    ]))->assertRedirect(route('enrollment.create'));

    $student = Student::withoutSchoolScope()->where('email', 'amina.applicant@example.edu')->firstOrFail();
    expect($student->privacy_consent_at)->not->toBeNull();

    $record = EnrollmentConsentRecord::query()->where('student_id', $student->id)->sole();
    expect($record->flow)->toBe(EnrollmentConsentRecord::FLOW_PUBLIC_APPLICANT)
        ->and($record->notice_mode)->toBe('unconfigured')
        ->and($record->notice_scope)->toBe('unconfigured')
        ->and($record->notice_version)->toBe('unconfigured')
        ->and($record->notice_content_sha256)->toBe($noticeHash)
        ->and(mb_strlen($record->notice_content_sha256))->toBe(64);
});

it('does not auto-publish the Philippine template for Philippine schools until explicitly opted in', function (): void {
    $this->withoutVite();

    $phSchool = School::factory()->create([
        'name' => 'Makati Institute of Technology',
        'country_code' => 'PH',
        'is_active' => true,
    ]);
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $phSchool->id);

    $privacyUnconfigured = get(route('privacy-policy', ['school' => $phSchool->id]))->assertOk();
    $privacyUnconfigured->assertInertia(fn (Assert $page): Assert => $page
        ->where('document.mode', 'unconfigured')
        ->where('institution.name', 'Makati Institute of Technology'));
    assertNoHardcodedLegacyDefaults(json_encode($privacyUnconfigured->viewData('page'), JSON_THROW_ON_ERROR));

    // Verify the opt-in template itself contains no support@koakademy.edu, Baguio/Cordillera, or duplicated Terms sections
    $template = LegalNoticeTemplates::philippinesTemplate();
    expect($template['configuration']['privacy']['contact_email'])->toBe('')
        ->and($template['configuration']['terms']['contact_email'])->toBe('')
        ->and($template['configuration']['privacy']['effective_date'])->toBeNull()
        ->and($template['configuration']['terms']['body'])->not->toContain('Baguio')
        ->and($template['configuration']['terms']['body'])->not->toContain('Cordillera')
        ->and($template['configuration']['terms']['body'])->not->toContain('5.3 Institutional Data')
        ->and(mb_substr_count($template['configuration']['terms']['body'], '## 14. Contact Information'))->toBe(0);

    $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $phConfig = $template['configuration'];
    $phConfig['privacy']['version'] = 'ph-2026.1';
    $phConfig['privacy']['effective_date'] = '2026-08-01';
    $phConfig['privacy']['last_updated'] = '2026-08-01';
    $phConfig['privacy']['contact_email'] = 'dpo@makati-institute.edu.ph';
    $phConfig['privacy']['body'] = str_replace(['[Institution Name]', '[Short Name]', '[Portal / System Name]'], ['Makati Institute of Technology', 'MIT', 'MIT Portal'], $phConfig['privacy']['body']);
    $phConfig['terms']['version'] = 'ph-2026.1';
    $phConfig['terms']['effective_date'] = '2026-08-01';
    $phConfig['terms']['last_updated'] = '2026-08-01';
    $phConfig['terms']['contact_email'] = 'registrar@makati-institute.edu.ph';
    $phConfig['terms']['body'] = str_replace(
        ['[Institution Name]', '[Short Name]', '[Portal / System Name]', "[City / Region — e.g., your institution's registered location]"],
        ['Makati Institute of Technology', 'MIT', 'MIT Portal', 'Makati City, Metro Manila'],
        $phConfig['terms']['body'],
    );
    $phConfig['enrollment_consent']['statement'] = str_replace('[Institution Name]', 'Makati Institute of Technology', $phConfig['enrollment_consent']['statement']);

    actingAs($admin)
        ->put(portalUrlForAdministrators('/administrators/system-management/legal-notices'), validLegalNoticeUpdatePayload('school', $phSchool->id, $phConfig))
        ->assertRedirect();

    $phPrivacy = get(route('privacy-policy', ['school' => $phSchool->id]))->assertOk();
    $phPrivacy->assertInertia(fn (Assert $page): Assert => $page
        ->where('scope', "school:{$phSchool->id}")
        ->where('document.mode', 'custom')
        ->where('document.version', 'ph-2026.1')
        ->where('document.effective_date', '2026-08-01')
        ->where('document.contact_email', 'dpo@makati-institute.edu.ph')
        ->where('document.template_key', LegalNoticeTemplates::PHILIPPINES_TEMPLATE_KEY)
        ->where('otherNoticeUrl', '/terms-of-service?school='.$phSchool->id));
    expect(json_encode($phPrivacy->viewData('page'), JSON_THROW_ON_ERROR))
        ->toContain('10173')
        ->not->toContain('support@koakademy.edu');

    $phTerms = get(route('terms-of-service', ['school' => $phSchool->id]))->assertOk();
    $phTerms->assertInertia(fn (Assert $page): Assert => $page
        ->where('document.mode', 'custom')
        ->where('document.contact_email', 'registrar@makati-institute.edu.ph')
        ->where('otherNoticeUrl', '/privacy-policy?school='.$phSchool->id));
    expect(json_encode($phTerms->viewData('page'), JSON_THROW_ON_ERROR))
        ->toContain('Makati City, Metro Manila')
        ->not->toContain('support@koakademy.edu')
        ->not->toContain('Baguio');

    // Switch back to guest context to submit public applicant enrollment
    auth()->logout();
    app(TenantContext::class)->setCurrentSchool($phSchool);
    $course = Course::factory()->create([
        'school_id' => $phSchool->id,
        'department' => 'TESDA',
        'is_active' => true,
    ]);

    $enrollmentPage = get(route('enrollment.create', ['school' => $phSchool->id]))->assertOk();
    $noticeHash = $enrollmentPage->viewData('page')['props']['legal_notice']['notice_hash'];

    post(route('enrollment.store'), validApplicantPayload($course, [
        'email' => 'ph.applicant@example.edu',
        'marketing_consent' => true,
        'legal_notice_hash' => $noticeHash,
    ]))->assertRedirect(route('enrollment.create'));

    $student = Student::withoutSchoolScope()->where('email', 'ph.applicant@example.edu')->firstOrFail();
    $record = EnrollmentConsentRecord::query()->where('student_id', $student->id)->sole();
    expect($student->privacy_consent_at)->not->toBeNull()
        ->and($student->marketing_consent)->toBeTrue()
        ->and($student->marketing_consent_at)->not->toBeNull()
        ->and($record->school_id)->toBe($phSchool->id)
        ->and($record->notice_scope)->toBe("school:{$phSchool->id}")
        ->and($record->notice_mode)->toBe('custom')
        ->and($record->notice_version)->toBe('ph-2026.1')
        ->and($record->notice_effective_date?->format('Y-m-d'))->toBe('2026-08-01')
        ->and($record->notice_content_sha256)->toBe($noticeHash)
        ->and($record->notice_snapshot['privacy']['contact_email'])->toBe('dpo@makati-institute.edu.ph')
        ->and($record->notice_snapshot['privacy']['template_key'])->toBe(LegalNoticeTemplates::PHILIPPINES_TEMPLATE_KEY);
});

it('isolates Philippine and non-Philippine schools including external URL notices and invalid school queries', function (): void {
    $this->withoutVite();

    $phSchool = School::factory()->create(['name' => 'Philippine Campus', 'country_code' => 'PH', 'is_active' => true]);
    $deSchool = School::factory()->create(['name' => 'Berlin Applied University', 'country_code' => 'DE', 'is_active' => true]);
    $inactiveSchool = School::factory()->inactive()->create(['name' => 'Closed Campus', 'country_code' => 'US']);

    $service = app(LegalNoticeSettingsService::class);
    $service->update('school', $phSchool->id, validLegalNoticeUpdatePayload('school', $phSchool->id, [
        'privacy' => [
            'mode' => 'custom',
            'title' => 'PH Campus Privacy',
            'version' => 'ph-v1',
            'effective_date' => '2026-07-01',
            'body' => 'Philippine campus specific policy referencing RA 10173.',
            'contact_email' => 'privacy@ph.example.edu',
        ],
    ]));
    $service->update('school', $deSchool->id, validLegalNoticeUpdatePayload('school', $deSchool->id, [
        'privacy' => [
            'mode' => 'external_url',
            'title' => 'GDPR Privacy Notice',
            'version' => 'de-2026.2',
            'effective_date' => '2026-09-01',
            'external_url' => 'https://berlin.example.edu/privacy',
            'summary' => 'Published in accordance with EU GDPR.',
            'contact_email' => 'datenschutz@berlin.example.edu',
            'regulator_info' => 'Berliner Beauftragte für Datenschutz und Informationsfreiheit',
        ],
        'terms' => [
            'mode' => 'custom',
            'title' => 'Nutzungsbedingungen',
            'version' => 'de-tos-1',
            'effective_date' => '2026-09-01',
            'body' => 'German institutional terms of use.',
        ],
        'enrollment_consent' => [
            'heading' => 'GDPR Enrollment Notice',
            'statement' => 'Berlin Applied University processes applicant data under EU GDPR.',
            'marketing_label' => 'Optional campus newsletter consent.',
        ],
    ]));

    // Non-PH school sees only its own GDPR external notice
    $deResponse = get(route('privacy-policy', ['school' => $deSchool->id]))->assertOk();
    $deResponse->assertInertia(fn (Assert $page): Assert => $page
        ->where('scope', "school:{$deSchool->id}")
        ->where('institution.name', 'Berlin Applied University')
        ->where('document.mode', 'external_url')
        ->where('document.external_url', 'https://berlin.example.edu/privacy')
        ->where('document.version', 'de-2026.2')
        ->where('document.contact_email', 'datenschutz@berlin.example.edu'));
    assertNoHardcodedLegacyDefaults(json_encode($deResponse->viewData('page'), JSON_THROW_ON_ERROR));

    // PH school sees only its own PH notice
    get(route('privacy-policy', ['school' => $phSchool->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('scope', "school:{$phSchool->id}")
            ->where('document.title', 'PH Campus Privacy'));

    // Multi-school guest without ?school= does not leak either school's notice
    $ambiguous = get(route('privacy-policy'))->assertOk();
    $ambiguous->assertInertia(fn (Assert $page): Assert => $page
        ->where('scope', 'unconfigured')
        ->where('multiSchoolAmbiguous', true)
        ->where('document.mode', 'unconfigured')
        ->where('institution.name', null));

    // Invalid and inactive ?school= values return safe unconfigured state without leaking metadata
    foreach ([$inactiveSchool->id, 999999, 'not-an-id'] as $badSchool) {
        $resp = get('/privacy-policy?school='.$badSchool)->assertOk();
        $resp->assertInertia(fn (Assert $page): Assert => $page
            ->where('scope', 'unconfigured')
            ->where('invalidSchool', true)
            ->where('institution.name', null)
            ->where('document.mode', 'unconfigured'));
        expect(json_encode($resp->viewData('page'), JSON_THROW_ON_ERROR))->not->toContain('Closed Campus');
    }

    // Enrollment with invalid/inactive school fails closed
    get('/enrollment?school='.$inactiveSchool->id)
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->component('enrollment/closed', false));
});

it('rejects unauthorized admin access and prevents cross-school operator mutations', function (): void {
    $schoolA = School::factory()->create(['name' => 'School A', 'is_active' => true]);
    $schoolB = School::factory()->create(['name' => 'School B', 'is_active' => true]);

    // Guest redirected to login
    get(portalUrlForAdministrators('/administrators/system-management/legal-notices'))->assertRedirect();

    // Student & Faculty forbidden
    $student = User::factory()->create(['role' => UserRole::Student]);
    actingAs($student)->get(portalUrlForAdministrators('/administrators/system-management/legal-notices'))->assertForbidden();

    $faculty = User::factory()->create(['role' => UserRole::Instructor]);
    actingAs($faculty)->get(portalUrlForAdministrators('/administrators/system-management/legal-notices'))->assertForbidden();

    // View-only operator can view but cannot update
    $viewOnly = User::factory()->create(['role' => UserRole::ITSupport, 'school_id' => $schoolA->id]);
    grantLegalNoticePermissions($viewOnly, includeUpdate: false);

    actingAs($viewOnly)
        ->get(portalUrlForAdministrators('/administrators/system-management/legal-notices?scope_type=school&school_id='.$schoolA->id))
        ->assertOk();

    actingAs($viewOnly)
        ->put(portalUrlForAdministrators('/administrators/system-management/legal-notices'), validLegalNoticeUpdatePayload('school', $schoolA->id))
        ->assertForbidden();

    // Scoped operator with Update permission can edit own school, but NOT installation or School B
    $operatorA = User::factory()->create(['role' => UserRole::ITSupport, 'school_id' => $schoolA->id]);
    grantLegalNoticePermissions($operatorA, includeUpdate: true);

    actingAs($operatorA)
        ->put(portalUrlForAdministrators('/administrators/system-management/legal-notices'), validLegalNoticeUpdatePayload('school', $schoolA->id, [
            'privacy' => [
                'mode' => 'custom',
                'title' => 'School A Privacy',
                'version' => 'a-1',
                'body' => 'School A privacy body.',
            ],
        ]))
        ->assertRedirect();

    actingAs($operatorA)
        ->put(portalUrlForAdministrators('/administrators/system-management/legal-notices'), validLegalNoticeUpdatePayload('school', $schoolB->id, [
            'privacy' => [
                'mode' => 'custom',
                'title' => 'Tampered School B',
                'version' => 'b-evil',
                'body' => 'Should be forbidden.',
            ],
        ]))
        ->assertForbidden();

    actingAs($operatorA)
        ->put(portalUrlForAdministrators('/administrators/system-management/legal-notices'), validLegalNoticeUpdatePayload('installation'))
        ->assertForbidden();

    actingAs($operatorA)
        ->get(portalUrlForAdministrators('/administrators/system-management/legal-notices?scope_type=school&school_id='.$schoolB->id))
        ->assertForbidden();

    expect(LegalNoticeConfiguration::query()->where('scope', "school:{$schoolB->id}")->exists())->toBeFalse();
});

it('rejects dangerous external URL schemes and incomplete published notices with 422', function (string $badUrl): void {
    $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);

    actingAs($admin)
        ->put(portalUrlForAdministrators('/administrators/system-management/legal-notices'), validLegalNoticeUpdatePayload('installation', null, [
            'privacy' => [
                'mode' => 'external_url',
                'title' => 'Privacy Policy',
                'version' => '1.0',
                'external_url' => $badUrl,
            ],
        ]))
        ->assertSessionHasErrors('privacy.external_url');
})->with([
    'javascript scheme' => ['javascript:alert(1)'],
    'data uri' => ['data:text/html,<script>alert(1)</script>'],
    'vbscript scheme' => ['vbscript:msgbox(1)'],
    'protocol-relative' => ['//evil.example/privacy'],
    'backslash' => ['https://example.edu\\@evil.example/privacy'],
]);

it('rejects incomplete custom published notices lacking version or body', function (): void {
    $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);

    actingAs($admin)
        ->put(portalUrlForAdministrators('/administrators/system-management/legal-notices'), validLegalNoticeUpdatePayload('installation', null, [
            'privacy' => [
                'mode' => 'custom',
                'title' => 'Privacy Policy',
                'version' => 'unconfigured',
                'body' => '',
            ],
        ]))
        ->assertSessionHasErrors(['privacy.version', 'privacy.body']);
});

it('rejects stale legal_notice_hash on applicant and continuing enrollment and preserves historical audit snapshots', function (): void {
    Feature::activate(OnlineCollegeEnrollment::class);

    $school = School::factory()->create(['name' => 'Snapshot University', 'country_code' => 'US', 'is_active' => true]);
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $school->id);
    app(TenantContext::class)->setCurrentSchool($school);

    $settingsService = app(LegalNoticeSettingsService::class);
    $settingsService->update('school', $school->id, validLegalNoticeUpdatePayload('school', $school->id, [
        'privacy' => [
            'mode' => 'custom',
            'title' => 'Privacy v1',
            'version' => '2026.1',
            'effective_date' => '2026-01-01',
            'body' => 'Original version 1 body.',
            'contact_email' => 'privacy-v1@snapshot.edu',
        ],
    ]));

    $resolvedV1 = $settingsService->resolveForSchoolId($school->id);
    $hashV1 = $resolvedV1['notice_hash'];

    $course = Course::factory()->create([
        'school_id' => $school->id,
        'department' => 'TESDA',
        'is_active' => true,
    ]);

    // First applicant consents to v1
    post(route('enrollment.store'), validApplicantPayload($course, [
        'email' => 'applicant.v1@snapshot.edu',
        'legal_notice_hash' => $hashV1,
    ]))->assertRedirect(route('enrollment.create'));

    // Operator updates notice to v2
    $settingsService->update('school', $school->id, validLegalNoticeUpdatePayload('school', $school->id, [
        'privacy' => [
            'mode' => 'custom',
            'title' => 'Privacy v2',
            'version' => '2026.2',
            'effective_date' => '2026-06-01',
            'body' => 'Updated version 2 body.',
            'contact_email' => 'privacy-v2@snapshot.edu',
        ],
    ]));

    $resolvedV2 = $settingsService->resolveForSchoolId($school->id);
    $hashV2 = $resolvedV2['notice_hash'];
    expect($hashV2)->not->toBe($hashV1);

    // Applicant attempting to submit stale v1 hash gets 422 validation error
    post(route('enrollment.store'), validApplicantPayload($course, [
        'first_name' => 'Marco',
        'last_name' => 'Santos',
        'birth_date' => '2002-01-15',
        'email' => 'applicant.stale@snapshot.edu',
        'legal_notice_hash' => $hashV1,
    ]))->assertSessionHasErrors('legal_notice_hash');

    expect(Student::withoutSchoolScope()->where('email', 'applicant.stale@snapshot.edu')->exists())->toBeFalse();

    // Continuing student tests: stale hash rejected, re-enrollment appends new row without mutating old row
    $collegeCourse = Course::factory()->create(['school_id' => $school->id, 'is_active' => true]);
    $subject = Subject::factory()->create(['course_id' => $collegeCourse->id, 'academic_year' => 2, 'semester' => 1]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'email' => 'continuing@snapshot.edu',
        'student_id' => 'SNAP-2001',
        'course_id' => $collegeCourse->id,
        'student_type' => StudentType::College,
        'status' => StudentStatus::Enrolled,
        'academic_year' => 2,
    ]);

    Illuminate\Support\Facades\Mail::fake();
    $issueContinuingProof = function () use ($student): string {
        $sessionCookie = (string) config('session.cookie');
        $otpResponse = $this->postJson(route('enrollment.identity-proof.request'), [
            'email' => $student->email,
            'student_id' => (string) $student->student_id,
            'action' => 'continuing_lookup',
        ])->assertOk();

        $cookieValue = $otpResponse->getCookie($sessionCookie)?->getValue();
        if ($cookieValue !== null) {
            $this->withCredentials()->withCookie($sessionCookie, $cookieValue);
        }

        $otp = null;
        Illuminate\Support\Facades\Mail::assertQueued(App\Mail\EnrollmentIdentityVerificationMail::class, function (App\Mail\EnrollmentIdentityVerificationMail $mail) use (&$otp): bool {
            $otp = $mail->otp;

            return true;
        });

        $lookup = $this->postJson(route('enrollment.lookup'), [
            'email' => $student->email,
            'student_id' => (string) $student->student_id,
            'verification_code' => $otp,
        ])->assertOk()->assertJsonPath('matched', true);

        return (string) $lookup->json('submit_proof');
    };

    post(route('enrollment.continuing.store'), [
        'email' => 'continuing@snapshot.edu',
        'student_id' => 'SNAP-2001',
        'proof_token' => $issueContinuingProof(),
        'academic_year' => 2,
        'semester' => 1,
        'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
        'consent' => true,
        'marketing_consent' => false,
        'legal_notice_hash' => $hashV1,
    ])->assertSessionHasErrors('legal_notice_hash');

    // Submit with valid v2 hash
    post(route('enrollment.continuing.store'), [
        'email' => 'continuing@snapshot.edu',
        'student_id' => 'SNAP-2001',
        'proof_token' => $issueContinuingProof(),
        'academic_year' => 2,
        'semester' => 1,
        'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
        'consent' => true,
        'marketing_consent' => true,
        'legal_notice_hash' => $hashV2,
    ])->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    // Update notice to v3 and re-enroll for semester 2
    $settingsService->update('school', $school->id, validLegalNoticeUpdatePayload('school', $school->id, [
        'privacy' => [
            'mode' => 'external_url',
            'title' => 'Privacy v3',
            'version' => '2026.3',
            'effective_date' => '2026-10-01',
            'external_url' => 'https://snapshot.edu/privacy-v3',
        ],
    ]));
    $resolvedV3 = $settingsService->resolveForSchoolId($school->id);

    post(route('enrollment.continuing.store'), [
        'email' => 'continuing@snapshot.edu',
        'student_id' => 'SNAP-2001',
        'proof_token' => $issueContinuingProof(),
        'academic_year' => 2,
        'semester' => 2,
        'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
        'consent' => true,
        'marketing_consent' => false,
        'legal_notice_hash' => $resolvedV3['notice_hash'],
    ])->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    // Verify original applicant record from v1 is completely unchanged
    $applicant = Student::withoutSchoolScope()->where('email', 'applicant.v1@snapshot.edu')->firstOrFail();
    $applicantRecord = EnrollmentConsentRecord::query()->where('student_id', $applicant->id)->sole();
    expect($applicantRecord->notice_version)->toBe('2026.1')
        ->and($applicantRecord->notice_mode)->toBe('custom')
        ->and($applicantRecord->notice_content_sha256)->toBe($hashV1)
        ->and($applicantRecord->notice_snapshot['privacy']['contact_email'])->toBe('privacy-v1@snapshot.edu');

    // Verify continuing student has TWO separate historical consent records (v2 and v3)
    $continuingRecords = EnrollmentConsentRecord::query()
        ->where('student_id', $student->id)
        ->orderBy('id')
        ->get();
    expect($continuingRecords)->toHaveCount(2)
        ->and($continuingRecords[0]->notice_version)->toBe('2026.2')
        ->and($continuingRecords[0]->marketing_consented)->toBeTrue()
        ->and($continuingRecords[0]->student_enrollment_id)->not->toBeNull()
        ->and($continuingRecords[1]->notice_version)->toBe('2026.3')
        ->and($continuingRecords[1]->notice_mode)->toBe('external_url')
        ->and($continuingRecords[1]->notice_url)->toBe('https://snapshot.edu/privacy-v3')
        ->and($continuingRecords[1]->marketing_consented)->toBeFalse();

    // Ensure backwards-compatible columns on students remain populated
    $student->refresh();
    expect($student->privacy_consent_at)->not->toBeNull()
        ->and($student->marketing_consent)->toBeFalse()
        ->and($student->marketing_consent_at)->toBeNull();
});

it('preserves immutable enrollment_consent_records when force-deleting a school', function (): void {
    $superAdmin = User::factory()->create(['role' => UserRole::SuperAdmin, 'school_id' => null]);
    School::factory()->create(['name' => 'Keep Me Campus', 'code' => 'KMC']);
    $school = School::factory()->create(['name' => 'Delete Me Campus', 'code' => 'DMC']);
    $settingsService = app(LegalNoticeSettingsService::class);
    $settingsService->update('school', $school->id, validLegalNoticeUpdatePayload('school', $school->id));
    $resolved = $settingsService->resolveForSchoolId($school->id);

    $record = $settingsService->recordEnrollmentConsent(
        resolved: $resolved,
        flow: EnrollmentConsentRecord::FLOW_PUBLIC_APPLICANT,
        student: null,
        studentEnrollmentId: null,
        marketingConsented: false,
    );

    expect($record->school_id)->toBe($school->id);

    actingAs($superAdmin)
        ->delete(route('administrators.system-management.schools.force-destroy', $school))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(School::withTrashed()->find($school->id))->toBeNull();

    $persisted = EnrollmentConsentRecord::query()->find($record->id);
    expect($persisted)->not->toBeNull()
        ->and($persisted->school_id)->toBeNull();

    expect(fn () => $persisted->update(['marketing_consented' => true]))->toThrow(LogicException::class)
        ->and(fn () => $persisted->delete())->toThrow(LogicException::class);
});

it('does not overwrite authenticated session school on GET /enrollment?school= and resolves POST from course school', function (): void {
    Feature::activate(OnlineCollegeEnrollment::class);
    $schoolA = School::factory()->create(['name' => 'Campus A', 'code' => 'CMPA', 'is_active' => true]);
    $schoolB = School::factory()->create(['name' => 'Campus B', 'code' => 'CMPB', 'is_active' => true]);
    $departmentB = App\Models\Department::factory()->create(['school_id' => $schoolB->id, 'code' => 'CITE', 'is_active' => true]);
    $user = User::factory()->create(['role' => UserRole::Student, 'school_id' => $schoolA->id]);

    $settingsService = app(LegalNoticeSettingsService::class);
    $settingsService->update('school', $schoolA->id, validLegalNoticeUpdatePayload('school', $schoolA->id, [
        'privacy' => ['mode' => 'custom', 'title' => 'School A Privacy', 'version' => 'A1', 'body' => 'School A body'],
    ]));
    $settingsService->update('school', $schoolB->id, validLegalNoticeUpdatePayload('school', $schoolB->id, [
        'privacy' => ['mode' => 'custom', 'title' => 'School B Privacy', 'version' => 'B1', 'body' => 'School B body'],
    ]));

    $courseB = Course::factory()->create([
        'school_id' => $schoolB->id,
        'department_id' => $departmentB->id,
        'curriculum_kind' => 'program',
        'is_active' => true,
    ]);
    $resolvedA = $settingsService->resolveForSchoolId($schoolA->id);
    $resolvedB = $settingsService->resolveForSchoolId($schoolB->id);

    actingAs($user)
        ->withSession(['current_school_id' => $schoolA->id])
        ->get('/enrollment?school='.$schoolB->id)
        ->assertOk()
        ->assertSessionHas('current_school_id', $schoolA->id);

    // Submitting a course belonging to School B with stale session pointing to School A rejects School A's hash
    actingAs($user)
        ->withSession(['current_school_id' => $schoolA->id])
        ->post(route('enrollment.store'), validApplicantPayload($courseB, [
            'student_type' => 'college',
            'department' => $departmentB->code,
            'academic_year' => 1,
            'email' => 'cross-school-bad@example.edu',
            'legal_notice_hash' => $resolvedA['notice_hash'],
        ]))->assertSessionHasErrors('legal_notice_hash');

    // Submitting with School B's hash succeeds and attributes both student and consent record to School B
    actingAs($user)
        ->withSession(['current_school_id' => $schoolA->id])
        ->post(route('enrollment.store'), validApplicantPayload($courseB, [
            'student_type' => 'college',
            'department' => $departmentB->code,
            'academic_year' => 1,
            'email' => 'cross-school-good@example.edu',
            'legal_notice_hash' => $resolvedB['notice_hash'],
        ]))->assertRedirect();

    $student = Student::withoutSchoolScope()->where('email', 'cross-school-good@example.edu')->firstOrFail();
    $consent = EnrollmentConsentRecord::query()->where('student_id', $student->id)->sole();
    expect($student->school_id)->toBe($schoolB->id)
        ->and($consent->school_id)->toBe($schoolB->id)
        ->and($consent->notice_version)->toBe('B1');
});

it('denies null-school non-admin legal notice access, handles array scope_type without 500, and strips stale metadata', function (): void {
    $school = School::factory()->create(['name' => 'Scoped School', 'code' => 'SCP']);
    $itSupport = User::factory()->create(['role' => UserRole::ITSupport, 'school_id' => null]);
    grantLegalNoticePermissions($itSupport);

    actingAs($itSupport)
        ->get(route('administrators.system-management.legal-notices.index'))
        ->assertForbidden();

    actingAs($itSupport)
        ->put(route('administrators.system-management.legal-notices.update'), validLegalNoticeUpdatePayload('school', $school->id))
        ->assertForbidden();

    $superAdmin = User::factory()->create(['role' => UserRole::SuperAdmin, 'school_id' => null]);
    actingAs($superAdmin)
        ->put(
            route('administrators.system-management.legal-notices.update'),
            array_merge(validLegalNoticeUpdatePayload('installation', null), ['scope_type' => ['school']]),
        )
        ->assertSessionHasErrors('scope_type');

    // Custom -> clearing template_key -> unconfigured strips stale metadata
    $settingsService = app(LegalNoticeSettingsService::class);
    $custom = $settingsService->update('installation', null, validLegalNoticeUpdatePayload('installation', null, [
        'privacy' => [
            'mode' => 'custom',
            'title' => 'Custom Privacy',
            'version' => '2026.1',
            'effective_date' => '2026-02-30', // invalid calendar date must be dropped
            'body' => "Body line 1\x00\nBody line 2",
            'summary' => 'Should be cleared in custom mode',
            'template_key' => LegalNoticeTemplates::PHILIPPINES_TEMPLATE_KEY,
            'contact_name' => 'Privacy Office',
            'contact_email' => 'privacy@example.edu',
            'regulator_info' => 'Example Regulator',
        ],
    ]));

    $savedCustom = $settingsService->normalizeConfiguration($custom->configuration)['privacy'];
    expect($savedCustom['effective_date'])->toBeNull()
        ->and($savedCustom['summary'])->toBeNull()
        ->and($savedCustom['body'])->toBe("Body line 1\nBody line 2")
        ->and($savedCustom['template_key'])->toBe(LegalNoticeTemplates::PHILIPPINES_TEMPLATE_KEY);

    $clearedTemplate = $settingsService->update('installation', null, validLegalNoticeUpdatePayload('installation', null, [
        'privacy' => ['mode' => 'custom', 'template_key' => null, 'body' => 'Reviewed text'],
    ]));
    expect($settingsService->normalizeConfiguration($clearedTemplate->configuration)['privacy']['template_key'])->toBeNull();

    $resetUnconfigured = $settingsService->update('installation', null, [
        'privacy' => array_merge($savedCustom, ['mode' => 'unconfigured']),
        'terms' => ['mode' => 'unconfigured'],
        'enrollment_consent' => ['heading' => 'Privacy Notice & Enrollment Consent'],
    ]);
    $unconfPrivacy = $settingsService->normalizeConfiguration($resetUnconfigured->configuration)['privacy'];
    expect($unconfPrivacy['effective_date'])->toBeNull()
        ->and($unconfPrivacy['contact_email'])->toBeNull()
        ->and($unconfPrivacy['contact_name'])->toBeNull()
        ->and($unconfPrivacy['regulator_info'])->toBeNull()
        ->and($unconfPrivacy['summary'])->toBeNull()
        ->and($unconfPrivacy['body'])->toBeNull()
        ->and($unconfPrivacy['template_key'])->toBeNull();

    // URL and empty-hash hardening
    expect(LegalNoticeSettingsService::sanitizeExternalUrl('https:evil.example'))->toBeNull()
        ->and(LegalNoticeSettingsService::sanitizeExternalUrl('https:///path'))->toBeNull()
        ->and(LegalNoticeSettingsService::sanitizeExternalUrl('https://school.edu@evil.example/p'))->toBeNull()
        ->and(LegalNoticeSettingsService::sanitizeExternalUrl('https://school.edu/\\evil'))->toBeNull()
        ->and(LegalNoticeSettingsService::sanitizeExternalUrl('https://school.edu/privacy'))->toBe('https://school.edu/privacy');

    $resolved = $settingsService->resolveForSchoolId(null);
    expect(fn () => $settingsService->assertNoticeHashMatches($resolved, ''))
        ->toThrow(Illuminate\Validation\ValidationException::class);
});
