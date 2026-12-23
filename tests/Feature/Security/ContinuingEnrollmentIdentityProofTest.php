<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Mail\EnrollmentIdentityVerificationMail;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\User;
use App\Services\Enrollment\EnrollmentIdentityProofService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

function makeContinuingContext(?School $school = null): array
{
    $school ??= School::factory()->create(['is_active' => true]);

    GeneralSetting::factory()->create([
        'school_id' => $school->id,
        'site_name' => 'KoAkademy Test',
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);

    $course = Course::factory()->create([
        'school_id' => $school->id,
        'lec_per_unit' => 500,
        'lab_per_unit' => 1000,
        'miscelaneous' => 150.25,
        'is_active' => true,
    ]);

    $student = Student::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'email' => 'alice.continuing@example.com',
        'student_id' => '20260001',
        'academic_year' => 1,
        'status' => StudentStatus::Enrolled->value,
        'privacy_consent_at' => null,
        'marketing_consent' => false,
        'marketing_consent_at' => null,
    ]);

    $subject = Subject::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'code' => 'IT201',
        'lecture' => 3,
        'laboratory' => 1,
        'academic_year' => 2,
        'semester' => 1,
    ]);

    return compact('school', 'course', 'student', 'subject');
}

/**
 * @return array{otp: string, cookie: string|null}
 */
function requestOtpFor(object $test, Student $student, string $action = EnrollmentIdentityProofService::ACTION_CONTINUING_LOOKUP, ?string $sessionCookieValue = null): array
{
    $cookieName = (string) config('session.cookie');
    $client = $sessionCookieValue !== null
        ? $test->withCredentials()->withCookie($cookieName, $sessionCookieValue)
        : $test->withCredentials();

    $response = $client->postJson(route('enrollment.identity-proof.request'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'action' => $action,
    ])->assertOk();

    $cookie = $response->getCookie($cookieName)?->getValue() ?? $sessionCookieValue;
    if ($cookie !== null) {
        $test->withCredentials()->withCookie($cookieName, $cookie);
    }

    $otp = null;
    Mail::assertQueued(EnrollmentIdentityVerificationMail::class, function (EnrollmentIdentityVerificationMail $mail) use ($student, &$otp): bool {
        if ($mail->hasTo(Str::lower((string) $student->email))) {
            $otp = $mail->otp;
        }

        return true;
    });

    expect($otp)->toBeString()->toHaveLength(6);

    return [
        'otp' => $otp,
        'cookie' => $cookie,
    ];
}

it('blocks unauthenticated continuing-enrollment lookup, subjects, submit, and status with only email and student ID', function (): void {
    $ctx = makeContinuingContext();
    $student = $ctx['student'];
    $subject = $ctx['subject'];

    $this->postJson(route('enrollment.lookup'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
    ])
        ->assertUnauthorized()
        ->assertJsonPath('matched', false)
        ->assertJsonPath('verification_required', true)
        ->assertJsonMissingPath('student');

    $this->postJson(route('enrollment.subjects'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
    ])
        ->assertUnauthorized()
        ->assertJsonPath('verification_required', true)
        ->assertJsonMissingPath('course')
        ->assertJsonMissingPath('subjects');

    $this->postJson(route('enrollment.status.check'), [
        'email' => $student->email,
        'reference_id' => (string) $student->student_id,
    ])
        ->assertUnauthorized()
        ->assertJsonPath('found', false)
        ->assertJsonPath('verification_required', true)
        ->assertJsonMissingPath('application');

    $this->post(route('enrollment.continuing.store'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'academic_year' => 2,
        'subjects' => [
            ['subject_id' => $subject->id, 'is_modular' => false],
        ],
        'consent' => true,
        'marketing_consent' => true,
    ])
        ->assertUnauthorized()
        ->assertJsonPath('verification_required', true);

    $this->post(route('enrollment.continuing.store'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'academic_year' => 2,
        'subjects' => [
            ['subject_id' => $subject->id, 'is_modular' => false],
        ],
        'consent' => true,
        'marketing_consent' => true,
    ], ['X-Inertia' => 'true'])
        ->assertRedirect()
        ->assertSessionHasErrors('identity_proof');

    $student->refresh();
    expect($student->privacy_consent_at)->toBeNull()
        ->and($student->marketing_consent)->toBeFalse()
        ->and($student->marketing_consent_at)->toBeNull()
        ->and(StudentEnrollment::query()->withoutSchoolScope()->where('student_id', $student->id)->exists())->toBeFalse();
});

it('returns identical non-enumerating responses when requesting OTP for unknown, ambiguous, or valid students', function (): void {
    Mail::fake();
    $ctx = makeContinuingContext();
    $student = $ctx['student'];

    $validResponse = $this->postJson(route('enrollment.identity-proof.request'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'action' => EnrollmentIdentityProofService::ACTION_CONTINUING_LOOKUP,
    ])->assertOk();

    $unknownResponse = $this->postJson(route('enrollment.identity-proof.request'), [
        'email' => 'nobody@example.com',
        'student_id' => '99999999',
        'action' => EnrollmentIdentityProofService::ACTION_CONTINUING_LOOKUP,
    ])->assertOk();

    $wrongIdResponse = $this->postJson(route('enrollment.identity-proof.request'), [
        'email' => $student->email,
        'student_id' => 'WRONG-ID',
        'action' => EnrollmentIdentityProofService::ACTION_CONTINUING_LOOKUP,
    ])->assertOk();

    expect($unknownResponse->json())->toBe($validResponse->json())
        ->and($wrongIdResponse->json())->toBe($validResponse->json())
        ->and($validResponse->json())->not->toHaveKey('otp')
        ->and($validResponse->json())->not->toHaveKey('code');

    Mail::assertQueued(EnrollmentIdentityVerificationMail::class, 1);
    Mail::assertQueued(EnrollmentIdentityVerificationMail::class, fn (EnrollmentIdentityVerificationMail $mail): bool => $mail->hasTo(Str::lower((string) $student->email)));

    // Cross-school duplicate with no active tenant must fail closed and send no OTP.
    Mail::fake();
    app(TenantContext::class)->setCurrentSchool(null);
    $schoolB = School::factory()->create(['is_active' => true]);
    Student::factory()->create([
        'school_id' => $schoolB->id,
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
    ]);

    $ambiguousResponse = $this->postJson(route('enrollment.identity-proof.request'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'action' => EnrollmentIdentityProofService::ACTION_CONTINUING_LOOKUP,
    ])->assertOk();

    expect($ambiguousResponse->json())->toBe($validResponse->json());
    Mail::assertNothingQueued();
});

it('rejects cross-student attempts for both authenticated users and swapped guest proofs', function (): void {
    Mail::fake();
    $ctx = makeContinuingContext();
    $alice = $ctx['student'];
    $subject = $ctx['subject'];

    $aliceUser = User::factory()->create([
        'school_id' => $ctx['school']->id,
        'email' => $alice->email,
        'role' => UserRole::Student,
    ]);
    $alice->forceFill(['user_id' => $aliceUser->id])->save();

    $bob = Student::factory()->create([
        'school_id' => $ctx['school']->id,
        'course_id' => $ctx['course']->id,
        'email' => 'bob.target@example.com',
        'student_id' => '20260002',
        'privacy_consent_at' => null,
        'marketing_consent' => false,
    ]);

    // Authenticated Alice tries to access Bob's record directly.
    $this->actingAs($aliceUser)
        ->postJson(route('enrollment.lookup'), [
            'email' => $bob->email,
            'student_id' => (string) $bob->student_id,
        ])->assertForbidden()->assertJsonPath('matched', false);

    $this->actingAs($aliceUser)
        ->postJson(route('enrollment.subjects'), [
            'email' => $bob->email,
            'student_id' => (string) $bob->student_id,
        ])->assertForbidden();

    $this->actingAs($aliceUser)
        ->postJson(route('enrollment.status.check'), [
            'email' => $bob->email,
            'reference_id' => (string) $bob->student_id,
        ])->assertForbidden()->assertJsonPath('found', false);

    $this->actingAs($aliceUser)
        ->post(route('enrollment.continuing.store'), [
            'email' => $bob->email,
            'student_id' => (string) $bob->student_id,
            'academic_year' => 2,
            'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
            'consent' => true,
            'marketing_consent' => true,
        ])->assertForbidden();

    // Guest swaps Alice's OTP and action proofs to Bob's email/student_id.
    auth()->logout();
    $aliceOtp = requestOtpFor($this, $alice);

    $this->postJson(route('enrollment.lookup'), [
        'email' => $bob->email,
        'student_id' => (string) $bob->student_id,
        'verification_code' => $aliceOtp['otp'],
    ])->assertForbidden()->assertJsonPath('matched', false);

    $this->postJson(route('enrollment.lookup'), [
        'email' => $alice->email,
        'student_id' => (string) $bob->student_id,
        'verification_code' => $aliceOtp['otp'],
    ])->assertForbidden()->assertJsonPath('matched', false);

    $lookup = $this->postJson(route('enrollment.lookup'), [
        'email' => $alice->email,
        'student_id' => (string) $alice->student_id,
        'verification_code' => $aliceOtp['otp'],
    ])->assertOk();

    $this->postJson(route('enrollment.subjects'), [
        'email' => $bob->email,
        'student_id' => (string) $bob->student_id,
        'proof_token' => $lookup->json('subjects_proof'),
    ])->assertForbidden();

    $this->post(route('enrollment.continuing.store'), [
        'email' => $bob->email,
        'student_id' => (string) $bob->student_id,
        'proof_token' => $lookup->json('submit_proof'),
        'academic_year' => 2,
        'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
        'consent' => true,
        'marketing_consent' => true,
    ])->assertForbidden();

    // Even if authenticated as Alice and holding a valid proof for Bob, deny cross-student write.
    $bobOtp = requestOtpFor($this, $bob);
    $bobLookup = $this->postJson(route('enrollment.lookup'), [
        'email' => $bob->email,
        'student_id' => (string) $bob->student_id,
        'verification_code' => $bobOtp['otp'],
    ])->assertOk();

    $this->actingAs($aliceUser)
        ->post(route('enrollment.continuing.store'), [
            'email' => $bob->email,
            'student_id' => (string) $bob->student_id,
            'proof_token' => $bobLookup->json('submit_proof'),
            'academic_year' => 2,
            'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
            'consent' => true,
            'marketing_consent' => true,
        ])->assertForbidden();

    $bob->refresh();
    expect($bob->privacy_consent_at)->toBeNull()
        ->and($bob->marketing_consent)->toBeFalse()
        ->and(StudentEnrollment::query()->withoutSchoolScope()->where('student_id', $bob->id)->exists())->toBeFalse();
});

it('rejects cross-school and cross-action proofs', function (): void {
    Mail::fake();
    $schoolA = School::factory()->create(['is_active' => true]);
    $schoolB = School::factory()->create(['is_active' => true]);
    $ctx = makeContinuingContext($schoolA);
    $student = $ctx['student'];
    $subject = $ctx['subject'];

    // Request under School A context.
    $this->withSession(['current_school_id' => $schoolA->id]);
    session()->save();
    app(TenantContext::class)->setCurrentSchool($schoolA);
    $statusOtp = requestOtpFor($this, $student, EnrollmentIdentityProofService::ACTION_STATUS_LOOKUP);
    $continuingOtp = requestOtpFor($this, $student, EnrollmentIdentityProofService::ACTION_CONTINUING_LOOKUP);

    // Cross-action: status OTP rejected on continuing lookup, continuing OTP rejected on status check.
    $this->postJson(route('enrollment.lookup'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'verification_code' => $statusOtp['otp'],
    ])->assertForbidden()->assertJsonPath('matched', false);

    $this->postJson(route('enrollment.status.check'), [
        'email' => $student->email,
        'reference_id' => (string) $student->student_id,
        'verification_code' => $continuingOtp['otp'],
    ])->assertForbidden()->assertJsonPath('found', false);

    // Cross-school: proof issued for School A rejected under School B context.
    session()->put('current_school_id', $schoolB->id);
    session()->save();
    app(TenantContext::class)->setCurrentSchool($schoolB);
    $this->postJson(route('enrollment.lookup'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'verification_code' => $continuingOtp['otp'],
    ])->assertForbidden()->assertJsonPath('matched', false);

    // Back in School A: exchange continuing OTP for scoped action proofs.
    session()->put('current_school_id', $schoolA->id);
    session()->save();
    app(TenantContext::class)->setCurrentSchool($schoolA);
    $lookup = $this->postJson(route('enrollment.lookup'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'verification_code' => $continuingOtp['otp'],
    ])->assertOk();

    // Cross-action: subjects_proof rejected on submit, submit_proof rejected on subjects.
    $this->post(route('enrollment.continuing.store'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $lookup->json('subjects_proof'),
        'academic_year' => 2,
        'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
        'consent' => true,
    ])->assertForbidden();

    $this->postJson(route('enrollment.subjects'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $lookup->json('submit_proof'),
    ])->assertForbidden();

    // Cross-school: submit_proof issued for School A fails if tenant switches to School B.
    session()->put('current_school_id', $schoolB->id);
    session()->save();
    app(TenantContext::class)->setCurrentSchool($schoolB);
    $this->post(route('enrollment.continuing.store'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $lookup->json('submit_proof'),
        'academic_year' => 2,
        'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
        'consent' => true,
    ])->assertForbidden();

    session()->forget('current_school_id');
    session()->save();
    app(TenantContext::class)->setCurrentSchool(null);
    expect(StudentEnrollment::query()->withoutSchoolScope()->where('student_id', $student->id)->exists())->toBeFalse();
});

it('rejects expired, replayed, malformed, and cross-session proofs and locks OTP after max attempts', function (): void {
    Mail::fake();
    $ctx = makeContinuingContext();
    $student = $ctx['student'];
    $subject = $ctx['subject'];

    // Expired OTP (> 10 min).
    $expiringOtp = requestOtpFor($this, $student);
    $this->travel(11)->minutes();

    $this->postJson(route('enrollment.lookup'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'verification_code' => $expiringOtp['otp'],
    ])->assertForbidden()->assertJsonPath('matched', false);

    // Reset throttle between independent scenarios inside this test (dedicated limiter test runs separately).
    Cache::flush();

    // Brute-force lockout after 5 wrong guesses burns the challenge.
    $lockOtp = requestOtpFor($this, $student);
    $wrongCode = $lockOtp['otp'] === '000000' ? '111111' : '000000';
    for ($i = 0; $i < 5; $i++) {
        $this->postJson(route('enrollment.lookup'), [
            'email' => $student->email,
            'student_id' => (string) $student->student_id,
            'verification_code' => $wrongCode,
        ])->assertForbidden();
    }

    $this->postJson(route('enrollment.lookup'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'verification_code' => $lockOtp['otp'],
    ])->assertForbidden()->assertJsonPath('matched', false);

    // Malformed / type-juggled codes and tokens are rejected.
    Cache::flush();
    $freshOtp = requestOtpFor($this, $student);
    foreach (['', '0', 'abc123', '12345'] as $badCode) {
        $res = $this->postJson(route('enrollment.lookup'), [
            'email' => $student->email,
            'student_id' => (string) $student->student_id,
            'verification_code' => $badCode,
        ]);
        expect($res->status())->toBeIn([401, 403, 422]);
    }

    // Cross-session replay rejected via EnrollmentIdentityProofService.
    $service = app(EnrollmentIdentityProofService::class);
    $proof = $service->issueActionProof(
        action: EnrollmentIdentityProofService::ACTION_CONTINUING_SUBMIT,
        student: $student,
        email: (string) $student->email,
        studentNumber: (string) $student->student_id,
        sessionId: 'session-alpha',
    );
    expect($service->consumeActionProof(
        token: $proof,
        expectedAction: EnrollmentIdentityProofService::ACTION_CONTINUING_SUBMIT,
        student: $student,
        email: (string) $student->email,
        studentNumber: (string) $student->student_id,
        sessionId: 'session-beta',
    ))->toBeFalse();

    // Plaintext token and OTP must never be stored directly in cache keys or values.
    $rawOtp = $service->issueOtp(
        action: EnrollmentIdentityProofService::ACTION_CONTINUING_LOOKUP,
        email: (string) $student->email,
        studentNumber: (string) $student->student_id,
        sessionId: 'session-alpha',
    );
    $cacheStore = Cache::store()->getStore();
    $reflection = new ReflectionProperty($cacheStore, 'storage');
    $serializedCache = serialize($reflection->getValue($cacheStore));
    expect($serializedCache)->not->toContain($proof)
        ->and($serializedCache)->not->toContain($rawOtp['code']);

    // Expired action proof (> 15 min) rejected.
    $this->travel(16)->minutes();
    expect($service->consumeActionProof(
        token: $proof,
        expectedAction: EnrollmentIdentityProofService::ACTION_CONTINUING_SUBMIT,
        student: $student,
        email: (string) $student->email,
        studentNumber: (string) $student->student_id,
        sessionId: 'session-alpha',
    ))->toBeFalse();

    // Valid OTP is single-use; replaying OTP, subjects_proof, and submit_proof fails.
    Cache::flush();
    $singleUseOtp = requestOtpFor($this, $student);
    $lookup = $this->postJson(route('enrollment.lookup'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'verification_code' => $singleUseOtp['otp'],
    ])->assertOk()->assertJsonPath('matched', true);

    $this->postJson(route('enrollment.lookup'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'verification_code' => $singleUseOtp['otp'],
    ])->assertForbidden()->assertJsonPath('matched', false);

    $subjectsProof = (string) $lookup->json('subjects_proof');
    $submitProof = (string) $lookup->json('submit_proof');

    $this->postJson(route('enrollment.subjects'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $subjectsProof,
    ])->assertOk();

    $this->postJson(route('enrollment.subjects'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $subjectsProof,
    ])->assertForbidden();

    // Missing consent fails validation without burning a valid submit_proof.
    $this->post(route('enrollment.continuing.store'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $submitProof,
        'academic_year' => 2,
        'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
        'consent' => false,
    ])->assertSessionHasErrors('consent');

    // First real submission succeeds; replay is rejected.
    $this->post(route('enrollment.continuing.store'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $submitProof,
        'academic_year' => 2,
        'subjects' => [
            [
                'subject_id' => $subject->id,
                'is_modular' => false,
                'lecture_fee' => 0,
                'laboratory_fee' => 0,
            ],
        ],
        'consent' => true,
        'marketing_consent' => true,
    ])->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success')
        ->assertSessionHas('flash.tuition.overall', 3150.25);

    $this->post(route('enrollment.continuing.store'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $submitProof,
        'academic_year' => 2,
        'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
        'consent' => true,
    ])->assertForbidden();

    expect(StudentEnrollment::query()->withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(1);
});

it('allows legitimate continuing enrollment for an authenticated bound student without OTP and enforces legacy fallback rules', function (): void {
    $ctx = makeContinuingContext();
    $student = $ctx['student'];
    $subject = $ctx['subject'];

    $user = User::factory()->create([
        'school_id' => $ctx['school']->id,
        'email' => $student->email,
        'role' => UserRole::Student,
    ]);
    $student->forceFill(['user_id' => $user->id])->save();

    app(App\Services\StudentConfigurationService::class)->update(
        App\Services\StudentConfigurationService::defaults(legacy: true),
        $ctx['school']->id,
    );
    app(TenantContext::class)->setCurrentSchool($ctx['school']);
    Laravel\Pennant\Feature::activate(App\Features\Toggles\OnlineCollegeEnrollment::class);

    $this->withoutVite()
        ->actingAs($user)
        ->get(route('enrollment.create'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('enrollment/index', false)
            ->where('authenticated_student.student_id', (string) $student->student_id));

    $this->actingAs($user)
        ->postJson(route('enrollment.lookup'), [
            'email' => $student->email,
            'student_id' => (string) $student->student_id,
        ])
        ->assertOk()
        ->assertJsonPath('matched', true)
        ->assertJsonPath('verification_method', 'session')
        ->assertJsonMissingPath('submit_proof');

    $this->actingAs($user)
        ->postJson(route('enrollment.subjects'), [
            'email' => $student->email,
            'student_id' => (string) $student->student_id,
        ])
        ->assertOk()
        ->assertJsonPath('course.miscellaneous', 150.25);

    $this->actingAs($user)
        ->post(route('enrollment.continuing.store'), [
            'email' => $student->email,
            'student_id' => (string) $student->student_id,
            'academic_year' => 2,
            'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
            'consent' => true,
            'marketing_consent' => true,
        ])
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    $student->refresh();
    expect($student->privacy_consent_at)->not->toBeNull()
        ->and($student->marketing_consent)->toBeTrue()
        ->and(StudentEnrollment::query()->withoutSchoolScope()->where('student_id', $student->id)->count())->toBe(1);

    // Legacy unlinked student row: unverified email or non-student role must be rejected.
    $legacyStudent = Student::factory()->create([
        'school_id' => $ctx['school']->id,
        'course_id' => $ctx['course']->id,
        'email' => 'legacy.student@example.com',
        'student_id' => '20260099',
        'user_id' => null,
    ]);
    $unverifiedUser = User::factory()->unverified()->create([
        'school_id' => $ctx['school']->id,
        'email' => 'legacy.student@example.com',
        'role' => UserRole::Student,
        'record_id' => $legacyStudent->id,
    ]);
    $this->actingAs($unverifiedUser)
        ->postJson(route('enrollment.lookup'), [
            'email' => $legacyStudent->email,
            'student_id' => (string) $legacyStudent->student_id,
        ])->assertForbidden();

    $unverifiedUser->forceFill(['email_verified_at' => now()])->save();
    $this->actingAs($unverifiedUser->fresh())
        ->postJson(route('enrollment.lookup'), [
            'email' => $legacyStudent->email,
            'student_id' => (string) $legacyStudent->student_id,
        ])->assertOk()->assertJsonPath('matched', true);
});

it('rate limits identity proof OTP requests per email and IP', function (): void {
    Mail::fake();
    RateLimiter::clear('public-enrollment-otp-request');

    for ($i = 0; $i < 3; $i++) {
        $this->postJson(route('enrollment.identity-proof.request'), [
            'email' => 'rate.limit@example.com',
            'student_id' => '20269999',
            'action' => EnrollmentIdentityProofService::ACTION_CONTINUING_LOOKUP,
        ])->assertOk();
    }

    $this->postJson(route('enrollment.identity-proof.request'), [
        'email' => 'rate.limit@example.com',
        'student_id' => '20269999',
        'action' => EnrollmentIdentityProofService::ACTION_CONTINUING_LOOKUP,
    ])->assertTooManyRequests();
});

it('requires single-use email OTP for status lookup and blocks replay', function (): void {
    Mail::fake();
    $ctx = makeContinuingContext();
    $student = $ctx['student'];

    $statusOtp = requestOtpFor($this, $student, EnrollmentIdentityProofService::ACTION_STATUS_LOOKUP);

    $this->postJson(route('enrollment.status.check'), [
        'email' => $student->email,
        'reference_id' => (string) $student->student_id,
        'verification_code' => $statusOtp['otp'],
    ])
        ->assertOk()
        ->assertJsonPath('found', true)
        ->assertJsonPath('application.reference_id', (string) $student->student_id);

    // Replaying the consumed status OTP fails.
    $this->postJson(route('enrollment.status.check'), [
        'email' => $student->email,
        'reference_id' => (string) $student->student_id,
        'verification_code' => $statusOtp['otp'],
    ])->assertForbidden()->assertJsonPath('found', false);
});

it('returns an explicit re-verification state after a rolled-back continuing submission while rejecting proof replay', function (): void {
    Mail::fake();
    $ctx = makeContinuingContext();
    $student = $ctx['student'];
    $subject = $ctx['subject'];

    $otp = requestOtpFor($this, $student, EnrollmentIdentityProofService::ACTION_CONTINUING_LOOKUP);
    $lookup = $this->postJson(route('enrollment.lookup'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'verification_code' => $otp['otp'],
    ])->assertOk();

    $submitProof = (string) $lookup->json('submit_proof');

    $shouldFail = true;
    StudentEnrollment::creating(static function () use (&$shouldFail): void {
        if ($shouldFail) {
            throw new RuntimeException('Simulated DB failure');
        }
    });

    try {
        $this->post(route('enrollment.continuing.store'), [
            'email' => $student->email,
            'student_id' => (string) $student->student_id,
            'proof_token' => $submitProof,
            'academic_year' => 2,
            'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
            'consent' => true,
        ])
            ->assertRedirect()
            ->assertSessionHasErrors('identity_proof');
    } finally {
        $shouldFail = false;
    }

    // Proof was already consumed and must not be replayable after rollback.
    $this->post(route('enrollment.continuing.store'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'proof_token' => $submitProof,
        'academic_year' => 2,
        'subjects' => [['subject_id' => $subject->id, 'is_modular' => false]],
        'consent' => true,
    ])->assertForbidden();

    expect(StudentEnrollment::query()->withoutSchoolScope()->where('student_id', $student->id)->exists())->toBeFalse();
});
