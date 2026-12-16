<?php

declare(strict_types=1);

use App\Contracts\GoogleIdTokenVerifier;
use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\ConnectedAccount;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentTuition;
use App\Models\User;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

it('blocks low-privilege support staff from escalating against higher admins or mutating system/finance/academic records', function (): void {
    $school = School::factory()->create();
    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
        'school_portal_maintenance' => false,
    ]);

    $superAdmin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $school->id,
    ]);
    $securityGuard = User::factory()->create([
        'role' => UserRole::SecurityGuard,
        'school_id' => $school->id,
    ]);
    $registrar = User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $school->id,
    ]);
    $cashier = User::factory()->create([
        'role' => UserRole::Cashier,
        'school_id' => $school->id,
    ]);

    $course = Course::query()->firstOrCreate(
        ['code' => 'BSCS'],
        ['title' => 'BS Computer Science', 'department' => 'CCS', 'school_id' => $school->id, 'units' => 150, 'year_level' => 4, 'semester' => 1, 'is_active' => true],
    );
    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'student_id' => '2026-9901',
        'first_name' => 'Ada',
        'last_name' => 'Santos',
        'birth_date' => '2005-04-12',
        'gender' => 'Female',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'ada.sec@student.koakademy.edu',
        'course_id' => $course->id,
        'academic_year' => 2,
    ]);
    StudentTuition::query()->create([
        'student_id' => $student->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'academic_year' => 2,
        'total_tuition' => 20000,
        'overall_tuition' => 20000,
        'paid' => 0,
        'total_balance' => 20000,
        'discount' => 0,
        'status' => 'Unpaid',
    ]);

    // 1. Security guard cannot suspend, revoke sessions, reset password, or verify email of SuperAdmin
    $this->actingAs($securityGuard, 'sanctum')
        ->postJson("/api/v1/admin/users/{$superAdmin->id}/toggle-suspend")
        ->assertForbidden()
        ->assertJsonPath('code', 'INSUFFICIENT_AUTHORITY');

    $this->actingAs($securityGuard, 'sanctum')
        ->postJson("/api/v1/admin/users/{$superAdmin->id}/revoke-sessions")
        ->assertForbidden()
        ->assertJsonPath('code', 'INSUFFICIENT_AUTHORITY');

    $this->actingAs($securityGuard, 'sanctum')
        ->postJson("/api/v1/admin/users/{$superAdmin->id}/send-password-reset")
        ->assertForbidden()
        ->assertJsonPath('code', 'INSUFFICIENT_AUTHORITY');

    $this->actingAs($securityGuard, 'sanctum')
        ->postJson("/api/v1/admin/users/{$superAdmin->id}/verify-email")
        ->assertForbidden()
        ->assertJsonPath('code', 'INSUFFICIENT_AUTHORITY');

    expect($superAdmin->fresh()->suspended_at)->toBeNull();

    // 2. Security guard cannot mutate system toggles, academic term, maintenance, failed jobs, student records, or payments
    $this->actingAs($securityGuard, 'sanctum')
        ->patchJson('/api/v1/admin/feature-toggles', ['key' => 'school_portal_maintenance', 'enabled' => true])
        ->assertForbidden();

    $this->actingAs($securityGuard, 'sanctum')
        ->patchJson('/api/v1/admin/term', ['semester' => 2])
        ->assertForbidden();

    $this->actingAs($securityGuard, 'sanctum')
        ->patchJson('/api/v1/admin/records/maintenance', ['enabled' => true])
        ->assertForbidden();

    $this->actingAs($securityGuard, 'sanctum')
        ->postJson('/api/v1/admin/jobs/retry-failed')
        ->assertForbidden();

    $this->actingAs($securityGuard, 'sanctum')
        ->patchJson("/api/v1/admin/records/students/{$student->id}", ['first_name' => 'Tampered'])
        ->assertForbidden();

    $this->actingAs($securityGuard, 'sanctum')
        ->postJson('/api/v1/admin/records/payments', [
            'student_query' => '2026-9901',
            'amount' => 1000,
            'payment_method' => 'cash',
        ])
        ->assertForbidden();

    $this->actingAs($securityGuard, 'sanctum')
        ->getJson('/api/v1/admin/tuition-update-requests')
        ->assertForbidden();

    // 3. Legitimate domain roles retain their intended access
    $this->actingAs($registrar, 'sanctum')
        ->patchJson("/api/v1/admin/records/students/{$student->id}", ['first_name' => 'Adaline'])
        ->assertOk();

    expect($student->fresh()->first_name)->toBe('Adaline');

    $this->actingAs($cashier, 'sanctum')
        ->getJson('/api/v1/admin/tuition-update-requests')
        ->assertOk();

    // 4. SuperAdmin CAN suspend SecurityGuard and increments session_version
    $beforeVersion = (int) ($securityGuard->session_version ?? 0);
    $this->actingAs($superAdmin, 'sanctum')
        ->postJson("/api/v1/admin/users/{$securityGuard->id}/toggle-suspend")
        ->assertOk()
        ->assertJsonPath('data.is_suspended', true);

    expect($securityGuard->fresh()->suspended_at)->not->toBeNull()
        ->and((int) $securityGuard->fresh()->session_version)->toBeGreaterThan($beforeVersion);
});

it('enforces PKCE S256 verification on mobile Custom Tab OAuth code exchange and prefixes issued Sanctum tokens', function (): void {
    GeneralSetting::factory()->create([
        'social_network' => [
            'github_client_id' => 'gh-client-id',
            'github_client_secret' => 'gh-client-secret',
            'github_enabled' => true,
            'github_redirect_uri' => portalUrlForAdministrators('/auth/github/callback'),
        ],
    ]);

    $socialUser = SocialiteUser::fake([
        'id' => 'gh-pkce-1',
        'name' => 'PKCE Student',
        'email' => 'pkce.student@example.com',
        'avatar' => 'https://example.com/avatar.jpg',
        'token' => 'gh-token',
    ]);
    $socialUser->setRaw(['email_verified' => true]);
    Socialite::fake('github', $socialUser);

    User::factory()->create([
        'email' => 'pkce.student@example.com',
        'role' => UserRole::Student,
    ]);

    $verifier = str_repeat('a', 64);
    $challenge = mb_rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    // Attempt 1: wrong verifier rejects and burns the single-use code
    $this->get(portalUrlForAdministrators("/auth/github/redirect?mobile=1&code_challenge={$challenge}&code_challenge_method=S256"))
        ->assertRedirect();
    $callback1 = $this->get(portalUrlForAdministrators('/auth/github/callback'))->assertOk();
    parse_str((string) parse_url((string) $callback1->headers->get('X-Mobile-Deep-Link'), PHP_URL_QUERY), $params1);
    $code1 = (string) ($params1['code'] ?? '');
    expect($code1)->not->toBeEmpty();

    $this->postJson('/api/v1/auth/social/exchange', [
        'code' => $code1,
        'code_verifier' => str_repeat('b', 64),
        'device_name' => 'KoAkademy Android',
    ])->assertUnprocessable()->assertJsonPath('code', 'SOCIAL_EXCHANGE_INVALID');

    // Replaying the burned code even with the right verifier fails
    $this->postJson('/api/v1/auth/social/exchange', [
        'code' => $code1,
        'code_verifier' => $verifier,
        'device_name' => 'KoAkademy Android',
    ])->assertUnprocessable()->assertJsonPath('code', 'SOCIAL_EXCHANGE_INVALID');

    // Attempt 2: matching verifier succeeds and returns a koa_-prefixed Sanctum token
    $this->get(portalUrlForAdministrators("/auth/github/redirect?mobile=1&code_challenge={$challenge}&code_challenge_method=S256"))
        ->assertRedirect();
    $callback2 = $this->get(portalUrlForAdministrators('/auth/github/callback'))->assertOk();
    parse_str((string) parse_url((string) $callback2->headers->get('X-Mobile-Deep-Link'), PHP_URL_QUERY), $params2);
    $code2 = (string) ($params2['code'] ?? '');

    $exchange = $this->postJson('/api/v1/auth/social/exchange', [
        'code' => $code2,
        'code_verifier' => $verifier,
        'device_name' => 'KoAkademy Android',
    ])->assertOk();

    expect((string) $exchange->json('data.token'))->toContain('|koa_');
});

it('forwards cryptographic nonce to GoogleIdTokenVerifier on native Google sign-in', function (): void {
    GeneralSetting::factory()->create([
        'social_network' => [
            'google_client_id' => 'google-web-client.apps.googleusercontent.com',
            'google_client_secret' => 'google-secret',
            'google_enabled' => true,
        ],
    ]);

    $user = User::factory()->create([
        'email' => 'nonce.student@example.com',
        'role' => UserRole::Student,
    ]);
    ConnectedAccount::query()->create([
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => 'google-sub-nonce',
        'email' => 'nonce.student@example.com',
        'token' => '',
    ]);

    $verifier = Mockery::mock(GoogleIdTokenVerifier::class);
    $verifier->shouldReceive('verify')
        ->once()
        ->with('id-token-with-nonce', 'google-web-client.apps.googleusercontent.com', 'secure-random-nonce-123')
        ->andReturn([
            'sub' => 'google-sub-nonce',
            'email' => 'nonce.student@example.com',
            'email_verified' => true,
            'name' => 'Nonce Student',
            'picture' => null,
        ]);
    app()->instance(GoogleIdTokenVerifier::class, $verifier);

    $this->postJson('/api/v1/auth/social/google', [
        'id_token' => 'id-token-with-nonce',
        'nonce' => 'secure-random-nonce-123',
        'device_name' => 'KoAkademy Android',
    ])->assertOk()->assertJsonPath('data.user.email', 'nonce.student@example.com');
});

it('applies API rate limiting headers to public settings endpoint', function (): void {
    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
    ]);

    $response = $this->getJson('/api/v1/public/settings');

    $response->assertOk();
    expect($response->headers->get('X-RateLimit-Limit'))->not->toBeNull();
});
