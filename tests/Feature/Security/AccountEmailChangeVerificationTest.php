<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Features\Toggles\StudentInformationUpdates;
use App\Filament\Auth\EditProfile;
use App\Models\EmailChangeRequest;
use App\Models\Faculty;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Notifications\EmailChangeReauthCodeNotification;
use App\Notifications\EmailChangeRequestedNotification;
use App\Notifications\FilamentEmailAuthenticationCode;
use App\Notifications\MagicLoginLinkNotification;
use App\Notifications\SecurityActivityNotification;
use App\Notifications\VerifyEmailChangeNotification;
use Illuminate\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function (): void {
    config(['activitylog.enabled' => false]);
    $this->school = School::factory()->create();
    Feature::activateForEveryone(StudentInformationUpdates::class);
});

function extractEmailChangeToken(string $url): string
{
    return basename((string) parse_url($url, PHP_URL_PATH));
}

function lastSentVerifyNotification(string $newEmail): VerifyEmailChangeNotification
{
    $notification = Notification::sent(
        Notification::route('mail', $newEmail),
        VerifyEmailChangeNotification::class,
    )->last();

    expect($notification)->toBeInstanceOf(VerifyEmailChangeNotification::class);

    return $notification;
}

function lastSentRequestedNotification(string $oldEmail): EmailChangeRequestedNotification
{
    $notification = Notification::sent(
        Notification::route('mail', $oldEmail),
        EmailChangeRequestedNotification::class,
    )->last();

    expect($notification)->toBeInstanceOf(EmailChangeRequestedNotification::class);

    return $notification;
}

it('rejects unauthenticated-password email changes across student, faculty, admin, and mobile API profile endpoints', function (string $scenario): void {
    Notification::fake();

    $oldEmail = "old.{$scenario}@school.edu";
    $newEmail = "attacker.{$scenario}@evil.example";

    [$user, $sendRequest, $assertLinkedUnchanged] = match ($scenario) {
        'student_general' => (function () use ($oldEmail, $newEmail): array {
            $user = User::factory()->create([
                'role' => UserRole::Student,
                'school_id' => $this->school->id,
                'email' => $oldEmail,
                'password' => Hash::make('StrongPass123!'),
            ]);
            $student = Student::factory()->create([
                'user_id' => $user->id,
                'school_id' => $this->school->id,
                'email' => $oldEmail,
            ]);

            return [
                $user,
                fn () => $this->actingAs($user)->put(route('student.profile.update'), [
                    'name' => $user->name,
                    'email' => $newEmail,
                ])->assertSessionHasErrors(['current_password']),
                fn () => expect($student->fresh()->email)->toBe($oldEmail),
            ];
        })(),
        'student_details' => (function () use ($oldEmail, $newEmail): array {
            $user = User::factory()->create([
                'role' => UserRole::Student,
                'school_id' => $this->school->id,
                'email' => $oldEmail,
                'password' => Hash::make('StrongPass123!'),
            ]);
            $student = Student::factory()->create([
                'user_id' => $user->id,
                'school_id' => $this->school->id,
                'email' => $oldEmail,
            ]);

            return [
                $user,
                fn () => $this->actingAs($user)->put(route('student.profile.student.update'), [
                    'first_name' => 'Student',
                    'last_name' => 'One',
                    'email' => $newEmail,
                    'current_password' => 'WrongPassword!',
                ])->assertSessionHasErrors(['current_password']),
                fn () => expect($student->fresh()->email)->toBe($oldEmail),
            ];
        })(),
        'faculty_general' => (function () use ($oldEmail, $newEmail): array {
            $user = User::factory()->create([
                'role' => UserRole::Instructor,
                'school_id' => $this->school->id,
                'email' => $oldEmail,
                'faculty_id_number' => 'FAC-EC-1',
                'password' => Hash::make('StrongPass123!'),
            ]);
            $faculty = Faculty::factory()->create([
                'school_id' => $this->school->id,
                'email' => $oldEmail,
            ]);

            return [
                $user,
                fn () => $this->actingAs($user)->put(portalUrlForAdministrators('/faculty/profile'), [
                    'name' => $user->name,
                    'email' => $newEmail,
                ])->assertSessionHasErrors(['current_password']),
                fn () => expect($faculty->fresh()->email)->toBe($oldEmail),
            ];
        })(),
        'faculty_record_update' => (function () use ($oldEmail, $newEmail): array {
            $user = User::factory()->create([
                'role' => UserRole::Instructor,
                'school_id' => $this->school->id,
                'email' => $oldEmail,
                'faculty_id_number' => 'FAC-EC-2',
                'password' => Hash::make('StrongPass123!'),
            ]);
            $faculty = Faculty::factory()->create([
                'school_id' => $this->school->id,
                'email' => $oldEmail,
            ]);

            return [
                $user,
                fn () => $this->actingAs($user)->put(portalUrlForAdministrators('/faculty/profile/faculty'), [
                    'first_name' => 'Prof',
                    'last_name' => 'One',
                    'email' => $newEmail,
                    'current_password' => 'WrongPassword!',
                ])->assertSessionHasErrors(['current_password']),
                fn () => expect($faculty->fresh()->email)->toBe($oldEmail),
            ];
        })(),
        'faculty_record_create' => (function () use ($oldEmail, $newEmail): array {
            $user = User::factory()->create([
                'role' => UserRole::Instructor,
                'school_id' => $this->school->id,
                'email' => $oldEmail,
                'faculty_id_number' => 'FAC-EC-3',
                'password' => Hash::make('StrongPass123!'),
            ]);

            return [
                $user,
                fn () => $this->actingAs($user)->put(portalUrlForAdministrators('/faculty/profile/faculty'), [
                    'first_name' => 'New',
                    'last_name' => 'Faculty',
                    'email' => $newEmail,
                ])->assertSessionHasErrors(['current_password']),
                fn () => expect(Faculty::withoutSchoolScope()->where('email', $newEmail)->exists())->toBeFalse(),
            ];
        })(),
        'admin_settings' => (function () use ($oldEmail, $newEmail): array {
            $user = User::factory()->create([
                'role' => UserRole::Admin,
                'school_id' => $this->school->id,
                'email' => $oldEmail,
                'password' => Hash::make('StrongPass123!'),
            ]);

            return [
                $user,
                fn () => $this->actingAs($user)->put(portalUrlForAdministrators('/administrators/settings'), [
                    'name' => $user->name,
                    'email' => $newEmail,
                ])->assertSessionHasErrors(['current_password']),
                fn () => expect($user->fresh()->email)->toBe($oldEmail),
            ];
        })(),
        'api_me' => (function () use ($oldEmail, $newEmail): array {
            $user = User::factory()->create([
                'role' => UserRole::Student,
                'school_id' => $this->school->id,
                'email' => $oldEmail,
                'password' => Hash::make('StrongPass123!'),
            ]);
            $student = Student::factory()->create([
                'user_id' => $user->id,
                'school_id' => $this->school->id,
                'email' => $oldEmail,
            ]);
            Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);

            return [
                $user,
                fn () => $this->putJson('/api/v1/profile/me', [
                    'email' => $newEmail,
                ])->assertUnprocessable()->assertJsonValidationErrors(['current_password']),
                fn () => expect($student->fresh()->email)->toBe($oldEmail),
            ];
        })(),
        'api_student' => (function () use ($oldEmail, $newEmail): array {
            $user = User::factory()->create([
                'role' => UserRole::Student,
                'school_id' => $this->school->id,
                'email' => $oldEmail,
                'password' => Hash::make('StrongPass123!'),
            ]);
            $student = Student::factory()->create([
                'user_id' => $user->id,
                'school_id' => $this->school->id,
                'email' => $oldEmail,
            ]);
            Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);

            return [
                $user,
                fn () => $this->putJson('/api/v1/profile/student', [
                    'email' => $newEmail,
                ])->assertUnprocessable()->assertJsonValidationErrors(['current_password']),
                fn () => expect($student->fresh()->email)->toBe($oldEmail),
            ];
        })(),
        'api_faculty' => (function () use ($oldEmail, $newEmail): array {
            $faculty = Faculty::factory()->create([
                'school_id' => $this->school->id,
                'email' => $oldEmail,
            ]);
            $user = User::factory()->create([
                'role' => UserRole::Professor,
                'school_id' => $this->school->id,
                'email' => $oldEmail,
                'record_id' => $faculty->id,
                'password' => Hash::make('StrongPass123!'),
            ]);
            Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);

            return [
                $user,
                fn () => $this->putJson('/api/v1/profile/faculty', [
                    'email' => $newEmail,
                ])->assertUnprocessable()->assertJsonValidationErrors(['current_password']),
                fn () => expect($faculty->fresh()->email)->toBe($oldEmail),
            ];
        })(),
    };

    $sendRequest();
    $assertLinkedUnchanged();

    expect($user->fresh()->email)->toBe($oldEmail)
        ->and($user->fresh()->email_verified_at)->not->toBeNull()
        ->and(EmailChangeRequest::query()->where('user_id', $user->id)->count())->toBe(0);

    Notification::assertNothingSent();
})->with([
    'student_general',
    'student_details',
    'faculty_general',
    'faculty_record_update',
    'faculty_record_create',
    'admin_settings',
    'api_me',
    'api_student',
    'api_faculty',
]);

it('does not leak email uniqueness before strong reauthentication succeeds', function (): void {
    Notification::fake();

    User::factory()->create(['email' => 'taken.secret@school.edu']);
    $user = User::factory()->create([
        'role' => UserRole::Student,
        'email' => 'alice@school.edu',
        'password' => Hash::make('StrongPass123!'),
    ]);

    $this->actingAs($user)
        ->put(route('student.profile.update'), [
            'name' => $user->name,
            'email' => 'taken.secret@school.edu',
        ])
        ->assertSessionHasErrors(['current_password'])
        ->assertSessionDoesntHaveErrors(['email']);

    Notification::assertNothingSent();
});

it('keeps email, recovery links, magic links, and email MFA on the old address while pending, then switches after confirmation', function (): void {
    Notification::fake();

    $oldVerifiedAt = Carbon::parse('2026-01-10 08:00:00');
    $user = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'email' => 'owner.old@school.edu',
        'email_verified_at' => $oldVerifiedAt,
        'password' => Hash::make('StrongPass123!'),
        'has_email_authentication' => true,
        'security_two_factor_enabled' => true,
        'session_version' => 2,
    ]);
    $student = Student::factory()->create([
        'user_id' => $user->id,
        'school_id' => $this->school->id,
        'email' => 'owner.old@school.edu',
    ]);
    $staleToken = $user->createToken('old-device', ['mobile:read']);

    DB::table(config('auth.passwords.users.table', 'password_reset_tokens'))->insert([
        ['email' => 'owner.old@school.edu', 'token' => Hash::make('old-reset'), 'created_at' => now()],
        ['email' => 'owner.new@school.edu', 'token' => Hash::make('new-reset'), 'created_at' => now()],
    ]);

    // Step 1: Initiate email change with valid current password
    $this->actingAs($user)
        ->withSession(['user_session_version' => 2])
        ->put(route('student.profile.update'), [
            'name' => 'Owner Updated',
            'email' => 'OWNER.NEW@SCHOOL.EDU',
            'current_password' => 'StrongPass123!',
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('flash.success');

    $user->refresh();
    $student->refresh();

    // Name updated, email & linked record & email_verified_at MUST remain unchanged
    expect($user->name)->toBe('Owner Updated')
        ->and($user->email)->toBe('owner.old@school.edu')
        ->and($student->email)->toBe('owner.old@school.edu')
        ->and($user->email_verified_at?->toDateTimeString())->toBe($oldVerifiedAt->toDateTimeString());

    $verifyNotification = lastSentVerifyNotification('owner.new@school.edu');
    $requestedNotification = lastSentRequestedNotification('owner.old@school.edu');
    $rawConfirmToken = extractEmailChangeToken($verifyNotification->confirmUrl);
    $rawCancelToken = extractEmailChangeToken($requestedNotification->cancelUrl);

    // Raw tokens must NEVER be stored in plaintext in the database
    $record = EmailChangeRequest::query()->where('user_id', $user->id)->firstOrFail();
    expect($record->confirm_token_hash)->not->toBe($rawConfirmToken)
        ->and($record->cancel_token_hash)->not->toBe($rawCancelToken)
        ->and(mb_strlen($record->confirm_token_hash))->toBe(64)
        ->and(mb_strlen($record->cancel_token_hash))->toBe(64);

    // Step 2: While pending, password reset, magic link, and email MFA strictly target OLD email
    Notification::fake();
    $this->post('/logout');
    $this->travel(2)->minutes();

    $this->post(route('password.email'), ['email' => 'owner.new@school.edu'])->assertRedirect();
    Notification::assertNothingSent();

    $this->post(route('password.email'), ['email' => 'owner.old@school.edu'])->assertRedirect();
    Notification::assertSentTo($user, ResetPasswordNotification::class, fn ($n, $channels, $notifiable): bool => $notifiable->email === 'owner.old@school.edu');

    Notification::fake();
    $this->post(route('magic-link.send'), ['email' => 'owner.new@school.edu'])->assertRedirect();
    Notification::assertNothingSent();

    $this->post(route('magic-link.send'), ['email' => 'owner.old@school.edu'])->assertRedirect();
    Notification::assertSentTo($user, MagicLoginLinkNotification::class, fn ($n, $channels, $notifiable): bool => $notifiable->email === 'owner.old@school.edu');

    Notification::fake();
    $this->withSession(app(App\Services\Auth\PendingMfaChallengeService::class)->browserPayloadForUser($user))
        ->postJson(route('two-factor.send-email'))
        ->assertOk();
    Notification::assertSentTo($user, FilamentEmailAuthenticationCode::class, fn ($n, $channels, $notifiable): bool => $notifiable->email === 'owner.old@school.edu');

    // Step 3: GET verify URL is scanner-safe (does NOT consume token or change email)
    $this->get(route('email-change.verify', ['token' => $rawConfirmToken]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('email-change-confirm')
            ->where('mode', 'confirm'));

    expect($user->fresh()->email)->toBe('owner.old@school.edu')
        ->and($record->fresh()->confirmed_at)->toBeNull();

    // Step 4: POST confirm switches email, sets email_verified_at, syncs student, bumps session_version, revokes tokens & resets
    Notification::fake();
    $this->travel(5)->minutes();

    $this->actingAs($user)
        ->withSession(['user_session_version' => 2])
        ->post(route('email-change.confirm', ['token' => $rawConfirmToken]))
        ->assertRedirect(route('student.profile'));

    $user->refresh();
    $student->refresh();

    expect($user->email)->toBe('owner.new@school.edu')
        ->and($student->email)->toBe('owner.new@school.edu')
        ->and($user->email_verified_at?->greaterThan($oldVerifiedAt))->toBeTrue()
        ->and($user->session_version)->toBe(3)
        ->and(session('user_session_version'))->toBe(3)
        ->and($record->fresh()->confirmed_at)->not->toBeNull()
        ->and(DB::table('personal_access_tokens')->where('id', $staleToken->accessToken->id)->exists())->toBeFalse()
        ->and(DB::table(config('auth.passwords.users.table', 'password_reset_tokens'))->count())->toBe(0);

    Notification::assertSentOnDemand(
        SecurityActivityNotification::class,
        fn (SecurityActivityNotification $n, array $channels, object $notifiable): bool => $n->actionTitle === 'Account Email Address Changed'
            && ($notifiable->routes['mail'] ?? null) === 'owner.old@school.edu',
    );

    // Step 5: Replaying the consumed token is rejected
    $this->post(route('email-change.confirm', ['token' => $rawConfirmToken]))
        ->assertSessionHasErrors(['email']);

    // Step 6: After confirmation, password reset and magic links go strictly to NEW email
    Notification::fake();
    $this->post('/logout');

    $this->post(route('password.email'), ['email' => 'owner.old@school.edu'])->assertRedirect();
    Notification::assertNothingSent();

    $this->post(route('password.email'), ['email' => 'owner.new@school.edu'])->assertRedirect();
    Notification::assertSentTo($user, ResetPasswordNotification::class, fn ($n, $channels, $notifiable): bool => $notifiable->email === 'owner.new@school.edu');

    Notification::fake();
    $this->post(route('magic-link.send'), ['email' => 'owner.old@school.edu'])->assertRedirect();
    Notification::assertNothingSent();

    $this->post(route('magic-link.send'), ['email' => 'owner.new@school.edu'])->assertRedirect();
    Notification::assertSentTo($user, MagicLoginLinkNotification::class, fn ($n, $channels, $notifiable): bool => $notifiable->email === 'owner.new@school.edu');
});

it('rejects expired, superseded, cancelled, session-revoked, suspended, and colliding email change confirmations', function (): void {
    Notification::fake();

    $user = User::factory()->create([
        'role' => UserRole::Admin,
        'email' => 'admin.old@school.edu',
        'password' => Hash::make('StrongPass123!'),
        'session_version' => 1,
    ]);

    // 1. Initiate request #1 then supersede with request #2
    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->put(portalUrlForAdministrators('/administrators/settings'), [
            'name' => $user->name,
            'email' => 'first.new@school.edu',
            'current_password' => 'StrongPass123!',
        ])->assertSessionHasNoErrors();
    $token1 = extractEmailChangeToken(lastSentVerifyNotification('first.new@school.edu')->confirmUrl);

    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->put(portalUrlForAdministrators('/administrators/settings'), [
            'name' => $user->name,
            'email' => 'second.new@school.edu',
            'current_password' => 'StrongPass123!',
        ])->assertSessionHasNoErrors();
    $token2 = extractEmailChangeToken(lastSentVerifyNotification('second.new@school.edu')->confirmUrl);
    $cancelToken2 = extractEmailChangeToken(lastSentRequestedNotification('admin.old@school.edu')->cancelUrl);

    // Superseded token #1 fails
    $this->post(route('email-change.confirm', ['token' => $token1]))->assertSessionHasErrors(['email']);
    expect($user->fresh()->email)->toBe('admin.old@school.edu');

    // Cancel token #2 via scanner-safe GET then POST
    $this->get(route('email-change.cancel', ['token' => $cancelToken2]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('email-change-confirm')->where('mode', 'cancel'));
    $this->post(route('email-change.cancel.submit', ['token' => $cancelToken2]))->assertSessionHas('flash.success');
    // Cancel replay fails
    $this->post(route('email-change.cancel.submit', ['token' => $cancelToken2]))->assertSessionHasErrors(['email']);
    // Confirm after cancel fails
    $this->post(route('email-change.confirm', ['token' => $token2]))->assertSessionHasErrors(['email']);
    expect($user->fresh()->email)->toBe('admin.old@school.edu');

    // 2. Expired token fails
    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->put(portalUrlForAdministrators('/administrators/settings'), [
            'name' => $user->name,
            'email' => 'expire.new@school.edu',
            'current_password' => 'StrongPass123!',
        ])->assertSessionHasNoErrors();
    $expiredToken = extractEmailChangeToken(lastSentVerifyNotification('expire.new@school.edu')->confirmUrl);

    $this->travel(61)->minutes();
    $this->post(route('email-change.confirm', ['token' => $expiredToken]))->assertSessionHasErrors(['email']);
    expect($user->fresh()->email)->toBe('admin.old@school.edu');

    // 3. Authenticated cancel endpoint works
    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->put(portalUrlForAdministrators('/administrators/settings'), [
            'name' => $user->name,
            'email' => 'authcancel.new@school.edu',
            'current_password' => 'StrongPass123!',
        ])->assertSessionHasNoErrors();
    $authCancelToken = extractEmailChangeToken(lastSentVerifyNotification('authcancel.new@school.edu')->confirmUrl);

    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->delete(portalUrlForAdministrators('/administrators/settings/email-change'))
        ->assertSessionHas('flash.success');
    $this->post(route('email-change.confirm', ['token' => $authCancelToken]))->assertSessionHasErrors(['email']);

    // 4. Session version bump (e.g. password reset) invalidates pending confirmation
    $this->actingAs($user)
        ->withSession(['user_session_version' => 1])
        ->put(portalUrlForAdministrators('/administrators/settings'), [
            'name' => $user->name,
            'email' => 'revoked.new@school.edu',
            'current_password' => 'StrongPass123!',
        ])->assertSessionHasNoErrors();
    $revokedToken = extractEmailChangeToken(lastSentVerifyNotification('revoked.new@school.edu')->confirmUrl);
    $user->forceFill(['session_version' => 2])->save();

    $this->post('/logout');
    $this->post(route('email-change.confirm', ['token' => $revokedToken]))->assertSessionHasErrors(['email']);
    expect($user->fresh()->email)->toBe('admin.old@school.edu');

    // 5. Suspended account invalidates pending confirmation
    $user->refresh();
    $this->actingAs($user)
        ->withSession(['user_session_version' => 2])
        ->put(portalUrlForAdministrators('/administrators/settings'), [
            'name' => $user->name,
            'email' => 'suspended.new@school.edu',
            'current_password' => 'StrongPass123!',
        ])->assertSessionHasNoErrors();
    $suspendedToken = extractEmailChangeToken(lastSentVerifyNotification('suspended.new@school.edu')->confirmUrl);
    $user->forceFill(['suspended_at' => now()])->save();

    $this->post('/logout');
    $this->post(route('email-change.confirm', ['token' => $suspendedToken]))->assertSessionHasErrors(['email']);
    expect($user->fresh()->email)->toBe('admin.old@school.edu');

    // 6. Concurrent email collision before confirmation fails cleanly without 500
    $user->forceFill(['suspended_at' => null])->save();
    $this->actingAs($user)
        ->withSession(['user_session_version' => 2])
        ->put(portalUrlForAdministrators('/administrators/settings'), [
            'name' => $user->name,
            'email' => 'race.new@school.edu',
            'current_password' => 'StrongPass123!',
        ])->assertSessionHasNoErrors();
    $raceToken = extractEmailChangeToken(lastSentVerifyNotification('race.new@school.edu')->confirmUrl);

    User::factory()->create(['email' => 'race.new@school.edu']);

    $this->post(route('email-change.confirm', ['token' => $raceToken]))
        ->assertRedirect()
        ->assertSessionHasErrors(['email']);
    expect($user->fresh()->email)->toBe('admin.old@school.edu');
});

it('requires email OTP or TOTP reauthentication for social-only passwordless users and blocks password spoofing', function (): void {
    Notification::fake();

    $user = User::factory()->create([
        'role' => UserRole::Student,
        'email' => 'social.old@school.edu',
        'email_verified_at' => now(),
        'password' => Hash::make(Str::random(40)),
        'preferences' => ['security' => ['password_provisioned' => false]],
    ]);

    // Empty password spoof must be rejected
    $this->actingAs($user)
        ->put(route('student.profile.update'), [
            'name' => $user->name,
            'email' => 'social.new@school.edu',
            'current_password' => '',
        ])
        ->assertSessionHasErrors(['reauth_code']);

    // Request single-use OTP sent strictly to current verified email
    $this->actingAs($user)
        ->post(route('student.profile.email-change.reauth-code'))
        ->assertSessionHas('flash.success');

    $otpNotification = Notification::sent(
        Notification::route('mail', 'social.old@school.edu'),
        EmailChangeReauthCodeNotification::class,
    )->last();
    expect($otpNotification)->toBeInstanceOf(EmailChangeReauthCodeNotification::class);

    // Wrong OTP is rejected
    $this->actingAs($user)
        ->put(route('student.profile.update'), [
            'name' => $user->name,
            'email' => 'social.new@school.edu',
            'reauth_code' => '000000',
        ])
        ->assertSessionHasErrors(['reauth_code']);

    // Valid OTP initiates email change (still unchanged until confirmed)
    $this->actingAs($user)
        ->put(route('student.profile.update'), [
            'name' => $user->name,
            'email' => 'social.new@school.edu',
            'reauth_code' => $otpNotification->code,
        ])
        ->assertSessionHasNoErrors();

    expect($user->fresh()->email)->toBe('social.old@school.edu');

    // Replaying the consumed OTP is rejected
    $this->actingAs($user)
        ->put(route('student.profile.update'), [
            'name' => $user->name,
            'email' => 'social.other@school.edu',
            'reauth_code' => $otpNotification->code,
        ])
        ->assertSessionHasErrors(['reauth_code']);

    // Complete email verification from new inbox
    $verifyToken = extractEmailChangeToken(lastSentVerifyNotification('social.new@school.edu')->confirmUrl);
    $this->post(route('email-change.confirm', ['token' => $verifyToken]))->assertRedirect();
    expect($user->fresh()->email)->toBe('social.new@school.edu');

    // Passwordless user with TOTP enabled can also reauthenticate via authenticator app code
    $google2fa = new Google2FA;
    $secret = $google2fa->generateSecretKey();
    $user->forceFill(['app_authentication_secret' => $secret])->save();
    $validTotp = $google2fa->getCurrentOtp($secret);

    $this->actingAs($user->fresh())
        ->withSession(['user_session_version' => (int) $user->fresh()->session_version])
        ->put(route('student.profile.update'), [
            'name' => $user->name,
            'email' => 'social.totp@school.edu',
            'totp_code' => $validTotp,
        ])
        ->assertSessionHasNoErrors();

    expect(lastSentVerifyNotification('social.totp@school.edu'))->toBeInstanceOf(VerifyEmailChangeNotification::class);
});

it('blocks password-provisioned accounts from downgrading to email OTP reauth codes and blocks impersonated sessions', function (): void {
    Notification::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $student = User::factory()->create([
        'role' => UserRole::Student,
        'email' => 'target@school.edu',
        'password' => Hash::make('StrongPass123!'),
    ]);

    // Password-provisioned account cannot request OTP reauth code
    $this->actingAs($student)
        ->post(route('student.profile.email-change.reauth-code'))
        ->assertSessionHasErrors(['reauth_code']);

    // Impersonated session cannot initiate email change even with a password
    $this->actingAs($student)
        ->withSession(['impersonator_id' => $admin->id])
        ->put(route('student.profile.update'), [
            'name' => $student->name,
            'email' => 'hijack@evil.example',
            'current_password' => 'StrongPass123!',
        ])
        ->assertForbidden();

    expect($student->fresh()->email)->toBe('target@school.edu');
});

it('allows same-email profile updates without reauthentication and blocks direct email edits in Filament EditProfile', function (): void {
    Notification::fake();

    $user = User::factory()->create([
        'role' => UserRole::Student,
        'email' => 'same@school.edu',
        'password' => Hash::make('StrongPass123!'),
    ]);

    $this->actingAs($user)
        ->put(route('student.profile.update'), [
            'name' => 'Renamed Student',
            'email' => 'SAME@school.edu',
            'phone' => '+63 912 000 0000',
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('flash.success', 'Profile updated successfully!');

    expect($user->fresh()->name)->toBe('Renamed Student')
        ->and($user->fresh()->email)->toBe('same@school.edu');
    Notification::assertNothingSent();

    // Filament EditProfile strips email & email_verified_at on update
    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'email' => 'admin.keep@school.edu',
        'email_verified_at' => now(),
    ]);
    $page = new EditProfile;
    $method = new ReflectionMethod($page, 'handleRecordUpdate');
    $method->invoke($page, $admin, [
        'name' => 'Admin Updated',
        'email' => 'bypass@evil.example',
        'email_verified_at' => null,
    ]);

    expect($admin->fresh()->name)->toBe('Admin Updated')
        ->and($admin->fresh()->email)->toBe('admin.keep@school.edu')
        ->and($admin->fresh()->email_verified_at)->not->toBeNull();
});
