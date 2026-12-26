<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\ConnectedAccount;
use App\Models\Course;
use App\Models\Department;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\GeneralSettingsService;
use App\Services\SettingsShareService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteTwoUser;
use Spatie\Permission\Models\Permission;
use STS\FilamentImpersonate\Events\EnterImpersonation;
use STS\FilamentImpersonate\Events\LeaveImpersonation;

/**
 * DCC-94 / GitHub #633 — Validate the selected school when a guest session becomes authenticated.
 */
beforeEach(function (): void {
    config(['activitylog.enabled' => false]);

    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
        'social_network' => [
            'google_enabled' => true,
            'google_client_id' => 'test-client-id',
            'google_client_secret' => 'test-client-secret',
        ],
    ]);

    foreach (['ViewAny:Student', 'View:Student', 'Update:Student', 'Delete:Student'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $this->schoolA = School::factory()->create(['name' => 'Alpha College', 'code' => 'ALPHA', 'is_active' => true]);
    $this->schoolB = School::factory()->create(['name' => 'Beta Institute', 'code' => 'BETA', 'is_active' => true]);

    $this->departmentA = Department::factory()->create(['school_id' => $this->schoolA->id, 'code' => 'CS-A']);
    $this->courseA = Course::factory()->create([
        'school_id' => $this->schoolA->id,
        'department_id' => $this->departmentA->id,
        'code' => 'BSCS-A',
    ]);

    $this->studentA = Student::factory()->create([
        'school_id' => $this->schoolA->id,
        'first_name' => 'Alice',
        'last_name' => 'AlphaStudent',
    ]);
    $this->studentB = Student::factory()->create([
        'school_id' => $this->schoolB->id,
        'first_name' => 'Bob',
        'last_name' => 'BetaStudent',
    ]);

    $this->registrarB = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->schoolB->id,
        'email' => 'registrar.b@beta.test',
    ]);
    $this->registrarB->givePermissionTo(['ViewAny:Student', 'View:Student', 'Update:Student', 'Delete:Student']);
});

function selectSchoolAGuestEnrollment(mixed $test, int $courseId, int $schoolAId): void
{
    // Submitting a course belonging to School A triggers StudentConfigurationService::resolvePublicSchool($courseId).
    // Validation fails intentionally on missing applicant fields after the session school is set.
    $test->post(route('enrollment.store'), [
        'course_id' => $courseId,
    ])->assertSessionHasErrors();

    expect(Session::get('current_school_id'))->toBe($schoolAId);
    expect(app(TenantContext::class)->getCurrentSchoolId())->toBe($schoolAId);
}

function assertScopedToSchoolBAndCannotTouchSchoolA(mixed $test, Student $studentA, Student $studentB, int $schoolBId): void
{
    $test->get(route('administrators.students.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('students.data', fn ($rows): bool => collect($rows)->pluck('id')->contains($studentB->id)
                && ! collect($rows)->pluck('id')->contains($studentA->id)));

    expect(Session::get('current_school_id'))->toBe($schoolBId);

    $test->get(route('administrators.students.show', $studentA))->assertNotFound();
    $test->get(route('administrators.students.edit', $studentA))->assertNotFound();

    $originalFirstName = $studentA->first_name;

    $test->put(route('administrators.students.update', $studentA), [
        'student_type' => $studentA->student_type?->value ?? 'college',
        'first_name' => 'Tampered',
        'last_name' => $studentA->last_name,
        'gender' => $studentA->gender ?? 'male',
        'birth_date' => '2004-01-15',
        'nationality' => 'Filipino',
    ])->assertNotFound();

    $test->delete(route('administrators.students.destroy', $studentA))->assertNotFound();

    $freshA = Student::withoutSchoolScope()->withTrashed()->findOrFail($studentA->id);
    expect($freshA->first_name)->toBe($originalFirstName)
        ->and($freshA->trashed())->toBeFalse();

    $test->get(route('administrators.students.show', $studentB))->assertOk();
}

function fakePasskeyCredentialPayload(): array
{
    return [
        'id' => 'Y3JlZGVudGlhbA',
        'rawId' => 'Y3JlZGVudGlhbA',
        'type' => 'public-key',
        'response' => [
            'clientDataJSON' => mb_rtrim(strtr(base64_encode(json_encode([
                'type' => 'webauthn.get',
                'challenge' => 'Y2hhbGxlbmdl',
                'origin' => 'http://localhost',
            ])), '+/', '-_'), '='),
            'authenticatorData' => base64_encode(str_repeat('a', 32).chr(1).pack('N', 0)),
            'signature' => base64_encode('signature'),
        ],
    ];
}

it('preserves selected school in guest enrollment sessions while unauthenticated', function (): void {
    selectSchoolAGuestEnrollment($this, $this->courseA->id, $this->schoolA->id);

    $this->assertGuest();
    app(TenantContext::class)->reset();

    expect(app(TenantContext::class)->getCurrentSchoolId())->toBe($this->schoolA->id);
});

it('clears guest school context on password login and prevents cross-school reads and writes', function (): void {
    selectSchoolAGuestEnrollment($this, $this->courseA->id, $this->schoolA->id);

    $this->post('/login', [
        'email' => $this->registrarB->email,
        'password' => 'password',
    ])->assertRedirect();

    $this->assertAuthenticatedAs($this->registrarB);
    expect(Session::has('current_school_id'))->toBeFalse();

    assertScopedToSchoolBAndCannotTouchSchoolA($this, $this->studentA, $this->studentB, $this->schoolB->id);
});

it('clears guest school context on social OAuth callback login', function (): void {
    ConnectedAccount::create([
        'user_id' => $this->registrarB->id,
        'provider' => 'google',
        'provider_id' => 'google-reg-b',
        'name' => $this->registrarB->name,
        'email' => $this->registrarB->email,
        'token' => 'oauth-token',
    ]);

    $socialUser = new SocialiteTwoUser;
    $socialUser->map([
        'id' => 'google-reg-b',
        'name' => $this->registrarB->name,
        'email' => $this->registrarB->email,
    ])->setRaw(['email_verified' => true])->setToken('oauth-token');

    $driver = Mockery::mock(Provider::class);
    $driver->shouldReceive('with')->andReturnSelf();
    $driver->shouldReceive('user')->andReturn($socialUser);
    Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

    selectSchoolAGuestEnrollment($this, $this->courseA->id, $this->schoolA->id);

    $this->get('/auth/google/callback')->assertRedirect();

    $this->assertAuthenticatedAs($this->registrarB);
    expect(Session::has('current_school_id'))->toBeFalse();

    assertScopedToSchoolBAndCannotTouchSchoolA($this, $this->studentA, $this->studentB, $this->schoolB->id);
});

it('clears guest school context on magic link login', function (): void {
    $token = Str::random(40);
    Cache::put("magic_link:{$this->registrarB->id}:{$token}", true, now()->addMinutes(15));

    $consumeUrl = URL::temporarySignedRoute(
        'magic-link.consume',
        now()->addMinutes(5),
        [
            'user' => $this->registrarB->id,
            'token' => $token,
            'remember' => 0,
        ],
    );

    selectSchoolAGuestEnrollment($this, $this->courseA->id, $this->schoolA->id);

    $this->post($consumeUrl)->assertRedirect();

    $this->assertAuthenticatedAs($this->registrarB);
    expect(Session::has('current_school_id'))->toBeFalse();

    assertScopedToSchoolBAndCannotTouchSchoolA($this, $this->studentA, $this->studentB, $this->schoolB->id);
});

it('clears guest school context on passkey login', function (): void {
    $passkey = $this->registrarB->passkeys()->create([
        'name' => 'Registrar B Passkey',
        'credential_id' => 'Y3JlZGVudGlhbA',
        'credential' => [],
    ]);
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()->andReturn($passkey);

    selectSchoolAGuestEnrollment($this, $this->courseA->id, $this->schoolA->id);

    $this->postJson('/passkeys/options', [])->assertOk();
    $this->postJson('/passkeys/login', [
        'credential' => fakePasskeyCredentialPayload(),
    ])->assertOk();

    $this->assertAuthenticatedAs($this->registrarB);
    expect(Session::has('current_school_id'))->toBeFalse();

    assertScopedToSchoolBAndCannotTouchSchoolA($this, $this->studentA, $this->studentB, $this->schoolB->id);
});

it('clears guest school context on completed two-factor authentication via recovery code', function (): void {
    $this->registrarB->forceFill([
        'app_authentication_secret' => 'JBSWY3DPEHPK3PXP',
        'app_authentication_recovery_codes' => ['recovery-code-dcc94'],
        'security_two_factor_enabled' => true,
    ])->save();

    selectSchoolAGuestEnrollment($this, $this->courseA->id, $this->schoolA->id);

    $this->post('/login', [
        'email' => $this->registrarB->email,
        'password' => 'password',
    ])->assertRedirect(route('two-factor.login'));

    $this->assertGuest();
    expect(Session::has('current_school_id'))->toBeFalse();

    // Even if School A is placed into the session while the 2FA challenge is pending,
    // completing 2FA clears it before the authenticated session begins.
    Session::put('current_school_id', $this->schoolA->id);

    $this->post('/two-factor-challenge', [
        'recovery_code' => 'recovery-code-dcc94',
    ])->assertRedirect();

    $this->assertAuthenticatedAs($this->registrarB);
    expect(Session::has('current_school_id'))->toBeFalse();

    assertScopedToSchoolBAndCannotTouchSchoolA($this, $this->studentA, $this->studentB, $this->schoolB->id);
});

it('clears guest school context on completed two-factor authentication via passkey', function (): void {
    $this->registrarB->forceFill([
        'app_authentication_secret' => 'JBSWY3DPEHPK3PXP',
        'security_two_factor_enabled' => true,
    ])->save();

    $passkey = $this->registrarB->passkeys()->create([
        'name' => 'Registrar B 2FA Passkey',
        'credential_id' => 'Y3JlZGVudGlhbA',
        'credential' => [],
    ]);
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()->andReturn($passkey);

    $this->withSession([
        ...app(App\Services\Auth\PendingMfaChallengeService::class)->browserPayloadForUser($this->registrarB),
        'current_school_id' => $this->schoolA->id,
    ])->postJson('/two-factor-challenge/passkey-options', [])->assertOk();

    $this->postJson('/two-factor-challenge/passkey-verify', [
        'credential' => fakePasskeyCredentialPayload(),
    ])->assertOk();

    $this->assertAuthenticatedAs($this->registrarB);
    expect(Session::has('current_school_id'))->toBeFalse();

    assertScopedToSchoolBAndCannotTouchSchoolA($this, $this->studentA, $this->studentB, $this->schoolB->id);
});

it('revalidates tampered session school on every web request and falls back to authorized school', function (): void {
    $this->actingAs($this->registrarB)
        ->withSession(['current_school_id' => $this->schoolA->id]);

    assertScopedToSchoolBAndCannotTouchSchoolA($this, $this->studentA, $this->studentB, $this->schoolB->id);
});

it('revalidates revoked organization membership in both session and stored active_school_id', function (): void {
    $this->registrarB->addToOrganization($this->schoolA, ['is_active' => true]);

    UserSetting::query()->create([
        'user_id' => $this->registrarB->id,
        'active_school_id' => $this->schoolA->id,
    ]);

    // While membership is active, switching to School A is allowed.
    $this->actingAs($this->registrarB)
        ->postJson(route('organizations.switch'), ['organization_id' => $this->schoolA->id])
        ->assertOk();

    $this->actingAs($this->registrarB)
        ->get(route('administrators.students.show', $this->studentA))
        ->assertOk();

    // Revoke membership mid-session.
    $this->registrarB->organizations()->updateExistingPivot($this->schoolA->id, ['is_active' => false]);
    app(TenantContext::class)->reset();

    assertScopedToSchoolBAndCannotTouchSchoolA($this, $this->studentA, $this->studentB, $this->schoolB->id);
    expect(app(GeneralSettingsService::class)->getActiveSchoolId())->toBe($this->schoolB->id);
});

it('fails closed when a non-platform user has no active school membership', function (): void {
    $tenantlessRegistrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => null,
        'email' => 'tenantless@test.edu',
    ]);
    $tenantlessRegistrar->givePermissionTo(['ViewAny:Student', 'View:Student', 'Update:Student', 'Delete:Student']);

    selectSchoolAGuestEnrollment($this, $this->courseA->id, $this->schoolA->id);

    $this->post('/login', [
        'email' => $tenantlessRegistrar->email,
        'password' => 'password',
    ])->assertRedirect();

    $this->assertAuthenticatedAs($tenantlessRegistrar);
    expect(Session::has('current_school_id'))->toBeFalse();

    // Even if a tenantless user submits public enrollment with School A's course,
    // School A must not be attached to their authenticated session.
    $this->post(route('enrollment.store'), ['course_id' => $this->courseA->id]);
    expect(Session::has('current_school_id'))->toBeFalse();

    $this->get(route('administrators.students.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('students.data', []));

    $this->get(route('administrators.students.show', $this->studentA))->assertNotFound();
    $this->get(route('administrators.students.edit', $this->studentA))->assertNotFound();
    $this->get(route('administrators.students.show', $this->studentB))->assertNotFound();
    $this->delete(route('administrators.students.destroy', $this->studentA))->assertNotFound();

    expect(Student::withoutSchoolScope()->withTrashed()->findOrFail($this->studentA->id)->trashed())->toBeFalse();
});

it('fails closed when a user primary school is inactive or revoked via organization pivot', function (): void {
    $schoolC = School::factory()->create(['name' => 'Gamma School', 'code' => 'GAMMA', 'is_active' => true]);
    $studentC = Student::factory()->create(['school_id' => $schoolC->id]);
    $registrarC = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $schoolC->id,
    ]);
    $registrarC->givePermissionTo(['ViewAny:Student', 'View:Student']);
    $registrarC->addToOrganization($schoolC, ['is_primary' => true, 'is_active' => false]);

    $this->actingAs($registrarC)
        ->withSession(['current_school_id' => $schoolC->id])
        ->get(route('administrators.students.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('students.data', []));

    $this->actingAs($registrarC)
        ->get(route('administrators.students.show', $studentC))
        ->assertNotFound();
});

it('clears malformed session school identifiers without failing', function (): void {
    $this->actingAs($this->registrarB)
        ->withSession(['current_school_id' => ['invalid' => true]]);

    assertScopedToSchoolBAndCannotTouchSchoolA($this, $this->studentA, $this->studentB, $this->schoolB->id);
});

it('does not inherit guest school for multi-school users on login but preserves intentional switching', function (): void {
    $this->registrarB->addToOrganization($this->schoolA, ['is_active' => true]);

    selectSchoolAGuestEnrollment($this, $this->courseA->id, $this->schoolA->id);

    $this->post('/login', [
        'email' => $this->registrarB->email,
        'password' => 'password',
    ])->assertRedirect();

    // Starts in their own primary School B rather than inheriting guest School A.
    $this->get(route('administrators.students.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('students.data', fn ($rows): bool => collect($rows)->pluck('id')->contains($this->studentB->id)
                && ! collect($rows)->pluck('id')->contains($this->studentA->id)));

    // Intentional switch via active-school endpoint works and persists.
    $this->put(route('administrators.settings.active-school.update'), [
        'school_id' => $this->schoolA->id,
    ])->assertRedirect();

    $this->get(route('administrators.students.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('students.data', fn ($rows): bool => collect($rows)->pluck('id')->contains($this->studentA->id)
                && ! collect($rows)->pluck('id')->contains($this->studentB->id)));
});

it('preserves intentional platform admin cross-school access and switching after clearing guest school', function (): void {
    $platformAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => null,
        'email' => 'super@platform.test',
    ]);

    selectSchoolAGuestEnrollment($this, $this->courseA->id, $this->schoolA->id);

    $this->post('/login', [
        'email' => $platformAdmin->email,
        'password' => 'password',
    ])->assertRedirect();

    expect(Session::has('current_school_id'))->toBeFalse();

    $this->get(route('administrators.students.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('students.data', fn ($rows): bool => collect($rows)->pluck('id')->contains($this->studentA->id)
                && collect($rows)->pluck('id')->contains($this->studentB->id)));

    // Intentional switching still works for platform administrators.
    $this->postJson(route('organizations.switch'), [
        'organization_id' => $this->schoolA->id,
    ])->assertOk();

    $this->get(route('administrators.students.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('students.data', fn ($rows): bool => collect($rows)->pluck('id')->contains($this->studentA->id)
                && ! collect($rows)->pluck('id')->contains($this->studentB->id)));
});

it('clears tenant context on impersonation enter and leave events', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $this->schoolA->id]);

    Session::start();
    Session::put('current_school_id', $this->schoolA->id);
    app(TenantContext::class)->setCurrentSchool($this->schoolA);

    event(new EnterImpersonation($admin, $this->registrarB));
    expect(Session::has('current_school_id'))->toBeFalse();

    Session::put('current_school_id', $this->schoolB->id);
    app(TenantContext::class)->setCurrentSchool($this->schoolB);

    event(new LeaveImpersonation($admin, $this->registrarB));
    expect(Session::has('current_school_id'))->toBeFalse();
});

it('shares the resolved tenant as activeSchoolId when stored preference is rejected and user has no primary school_id', function (): void {
    $schoolZ = School::factory()->create(['name' => 'Zeta Campus', 'code' => 'ZETA', 'is_active' => true]);

    $multiOrgUser = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => null,
        'email' => 'multiorg@test.edu',
    ]);
    $multiOrgUser->givePermissionTo(['ViewAny:Student']);
    $multiOrgUser->addToOrganization($this->schoolB, ['is_primary' => false, 'is_active' => true]);
    $multiOrgUser->addToOrganization($schoolZ, ['is_primary' => true, 'is_active' => true]);

    UserSetting::query()->create([
        'user_id' => $multiOrgUser->id,
        'active_school_id' => $this->schoolA->id,
    ]);

    $this->actingAs($multiOrgUser)
        ->get(route('administrators.students.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('settings.activeSchoolId', $schoolZ->id));

    expect(app(TenantContext::class)->getCurrentSchoolId())->toBe($schoolZ->id)
        ->and(app(GeneralSettingsService::class)->getActiveSchoolId())->toBeNull()
        ->and(app(SettingsShareService::class)->getSettings($multiOrgUser)['activeSchoolId'])->toBe($schoolZ->id);
});
