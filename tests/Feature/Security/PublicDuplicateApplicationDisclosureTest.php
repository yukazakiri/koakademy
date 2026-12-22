<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\StudentType;
use App\Http\Controllers\EnrollmentRegistrationController;
use App\Models\Course;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Notifications\DuplicateApplicationRecoveryNotification;
use App\Services\StudentConfigurationService;
use App\Services\TenantContext;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Cache::flush();

    $configuration = StudentConfigurationService::defaults(legacy: true);
    app(StudentConfigurationService::class)->update($configuration);

    $this->school = School::factory()->create(['name' => 'KoAkademy Main', 'is_active' => true]);
    app(StudentConfigurationService::class)->update($configuration, $this->school->id);
    app(TenantContext::class)->setCurrentSchool($this->school);

    $this->course = Course::factory()->create([
        'school_id' => $this->school->id,
        'department' => 'TESDA',
        'curriculum_kind' => 'tesda_qualification',
        'is_active' => true,
    ]);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function publicEnrollmentPayload(Course $course, array $overrides = []): array
{
    return array_replace_recursive([
        'first_name' => 'Different',
        'last_name' => 'Applicant',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2003-04-15',
        'gender' => 'female',
        'nationality' => 'Filipino',
        'address' => '123 Sample St',
        'email' => 'different.applicant@example.test',
        'phone' => '09123456789',
        'civil_status' => 'Single',
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'personal_contact' => '09123456789',
            'emergency_contact_name' => 'Emergency Contact',
            'emergency_contact_phone' => '09987654321',
            'emergency_contact_relationship' => 'Guardian',
        ],
        'parents' => [
            'guardian_name' => 'Guardian Person',
            'guardian_relationship' => 'Guardian',
            'guardian_contact' => '09987654321',
        ],
        'consent' => true,
    ], $overrides);
}

it('returns identical generic duplicate errors without student ID or matching-field oracles', function (): void {
    Notification::fake();

    $existing = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'user_id' => null,
        'student_id' => '2026-SECRET-9001',
        'first_name' => 'Maria',
        'last_name' => 'Santos',
        'birth_date' => '2001-08-20',
        'email' => 'maria.santos@example.test',
        'status' => StudentStatus::Enrolled,
        'student_type' => StudentType::College,
        'course_id' => $this->course->id,
    ]);

    $emailOnlyResponse = $this->from(route('enrollment.create'))
        ->post(route('enrollment.store'), publicEnrollmentPayload($this->course, [
            'email' => '  MARIA.SANTOS@example.test ',
            'first_name' => 'Completely',
            'last_name' => 'Other',
            'birth_date' => '1999-01-02',
        ]));

    Cache::flush();

    $nameDobOnlyResponse = $this->from(route('enrollment.create'))
        ->post(route('enrollment.store'), publicEnrollmentPayload($this->course, [
            'email' => 'attacker@evil.test',
            'first_name' => '  maria ',
            'last_name' => ' SANTOS ',
            'birth_date' => '2001-08-20',
        ]));

    Cache::flush();

    $bothMatchResponse = $this->from(route('enrollment.create'))
        ->post(route('enrollment.store'), publicEnrollmentPayload($this->course, [
            'email' => 'maria.santos@example.test',
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'birth_date' => '2001-08-20',
        ]));

    $emailFlash = $emailOnlyResponse->getSession()->get('flash');
    $nameDobFlash = $nameDobOnlyResponse->getSession()->get('flash');
    $bothFlash = $bothMatchResponse->getSession()->get('flash');

    foreach ([$emailOnlyResponse, $nameDobOnlyResponse, $bothMatchResponse] as $response) {
        $response->assertRedirect(route('enrollment.create'));
    }

    expect($emailFlash)->toBe(['error' => EnrollmentRegistrationController::DUPLICATE_APPLICATION_MESSAGE])
        ->and($nameDobFlash)->toBe($emailFlash)
        ->and($bothFlash)->toBe($emailFlash);

    $errorMessage = mb_strtolower((string) $emailFlash['error']);

    expect($errorMessage)
        ->not->toContain(mb_strtolower((string) $existing->student_id))
        ->not->toContain('same email')
        ->not->toContain('email address')
        ->not->toContain('name and date of birth')
        ->not->toContain('birth')
        ->not->toContain('returning-student');

    expect(Student::query()->count())->toBe(1);
});

it('sends recovery details strictly to the stored email and never to an attacker-supplied email', function (): void {
    Notification::fake();

    $existing = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'user_id' => null,
        'student_id' => '2026-APP-4402',
        'first_name' => 'Elena',
        'last_name' => 'Reyes',
        'birth_date' => '2002-11-03',
        'email' => 'elena.real@example.test',
        'status' => StudentStatus::Applicant,
        'student_type' => StudentType::TESDA,
        'course_id' => $this->course->id,
    ]);

    $this->from(route('enrollment.create'))
        ->post(route('enrollment.store'), publicEnrollmentPayload($this->course, [
            'email' => 'attacker@evil.test',
            'first_name' => 'Elena',
            'last_name' => 'Reyes',
            'birth_date' => '2002-11-03',
        ]))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.error', EnrollmentRegistrationController::DUPLICATE_APPLICATION_MESSAGE);

    Notification::assertSentOnDemandTimes(DuplicateApplicationRecoveryNotification::class, 1);
    Notification::assertSentOnDemand(
        DuplicateApplicationRecoveryNotification::class,
        function (DuplicateApplicationRecoveryNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($existing): bool {
            $mail = $notification->toMail($notifiable);
            $body = implode("\n", [...$mail->introLines, ...$mail->outroLines]);

            return $channels === ['mail']
                && $notifiable->routes['mail'] === 'elena.real@example.test'
                && $notification->mode === DuplicateApplicationRecoveryNotification::MODE_APPLICANT_STATUS
                && $notification->referenceId === (string) $existing->student_id
                && ! str_contains((string) $mail->subject, (string) $existing->student_id)
                && ! str_contains($body, 'attacker@evil.test')
                && str_contains((string) $mail->actionUrl, '/enrollment/status')
                && str_contains((string) $mail->actionUrl, 'reference_id=2026-APP-4402')
                && ! str_contains((string) $mail->actionUrl, '/signup');
        }
    );
});

it('sends portal activation recovery for unclaimed registerable students and omits IDs for claimed or restricted records', function (string $scenario): void {
    Notification::fake();

    $status = match ($scenario) {
        'rejected' => StudentStatus::Rejected,
        default => StudentStatus::Enrolled,
    };

    if ($scenario === 'recovery_disabled') {
        $config = app(StudentConfigurationService::class)->get($this->school->id);
        $config['signup']['allow_identifier_recovery'] = false;
        app(StudentConfigurationService::class)->update($config, $this->school->id);
    }

    $studentEmail = "{$scenario}@example.test";

    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'user_id' => null,
        'student_id' => '2026-ID-7788',
        'first_name' => 'Carlos',
        'last_name' => 'Mendoza',
        'birth_date' => '2000-06-12',
        'email' => $studentEmail,
        'status' => $status,
        'student_type' => StudentType::College,
        'course_id' => $this->course->id,
    ]);

    if ($scenario === 'claimed_user') {
        User::factory()->create(['email' => $studentEmail, 'school_id' => $this->school->id]);
    }

    $this->from(route('enrollment.create'))
        ->post(route('enrollment.store'), publicEnrollmentPayload($this->course, [
            'email' => $studentEmail,
        ]))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.error', EnrollmentRegistrationController::DUPLICATE_APPLICATION_MESSAGE);

    Notification::assertSentOnDemand(
        DuplicateApplicationRecoveryNotification::class,
        function (DuplicateApplicationRecoveryNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($scenario, $student, $studentEmail): bool {
            $mail = $notification->toMail($notifiable);
            $rendered = implode("\n", [$mail->subject, ...$mail->introLines, ...$mail->outroLines, (string) $mail->actionUrl]);

            if ($notifiable->routes['mail'] !== $studentEmail) {
                return false;
            }

            return match ($scenario) {
                'enrolled_unclaimed' => $notification->mode === DuplicateApplicationRecoveryNotification::MODE_PORTAL_ACTIVATION
                    && $notification->referenceId === (string) $student->student_id
                    && str_contains((string) $mail->actionUrl, '/signup?email='),
                'claimed_user' => $notification->mode === DuplicateApplicationRecoveryNotification::MODE_PORTAL_ACCOUNT
                    && $notification->referenceId === null
                    && ! str_contains($rendered, (string) $student->student_id)
                    && str_contains((string) $mail->actionUrl, '/login'),
                'recovery_disabled' => $notification->mode === DuplicateApplicationRecoveryNotification::MODE_PORTAL_ACTIVATION
                    && $notification->referenceId === null
                    && ! str_contains($rendered, (string) $student->student_id)
                    && ! str_contains((string) $mail->actionUrl, '/signup'),
                'rejected' => $notification->mode === DuplicateApplicationRecoveryNotification::MODE_CONTACT_REGISTRAR
                    && $notification->referenceId === null
                    && ! str_contains($rendered, (string) $student->student_id)
                    && ! str_contains((string) $mail->actionUrl, '/signup'),
            };
        }
    );
})->with([
    'enrolled_unclaimed',
    'claimed_user',
    'recovery_disabled',
    'rejected',
]);

it('does not send any email when a name and birth date match has no stored email address', function (): void {
    Notification::fake();

    Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'user_id' => null,
        'student_id' => '2026-NOEMAIL-1',
        'first_name' => 'Noel',
        'last_name' => 'Garcia',
        'birth_date' => '2001-03-10',
        'email' => null,
        'status' => StudentStatus::Applicant,
        'student_type' => StudentType::TESDA,
        'course_id' => $this->course->id,
    ]);

    $this->from(route('enrollment.create'))
        ->post(route('enrollment.store'), publicEnrollmentPayload($this->course, [
            'email' => 'attacker@evil.test',
            'first_name' => 'Noel',
            'last_name' => 'Garcia',
            'birth_date' => '2001-03-10',
        ]))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.error', EnrollmentRegistrationController::DUPLICATE_APPLICATION_MESSAGE);

    Notification::assertNothingSent();
    expect(Student::query()->count())->toBe(1);
});

it('rate-limits duplicate recovery emails across email-only and name-and-dob submissions', function (): void {
    Notification::fake();

    Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'user_id' => null,
        'student_id' => '2026-RL-5500',
        'first_name' => 'Liza',
        'last_name' => 'Tan',
        'birth_date' => '2002-02-14',
        'email' => 'liza.tan@example.test',
        'status' => StudentStatus::Enrolled,
        'student_type' => StudentType::College,
        'course_id' => $this->course->id,
    ]);

    // First attempt matches by email only.
    $this->from(route('enrollment.create'))
        ->post(route('enrollment.store'), publicEnrollmentPayload($this->course, [
            'email' => 'liza.tan@example.test',
            'first_name' => 'Wrong',
            'last_name' => 'Person',
            'birth_date' => '1998-12-31',
        ]))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.error', EnrollmentRegistrationController::DUPLICATE_APPLICATION_MESSAGE);

    // Immediate retry via name + DOB must still be throttled.
    $this->from(route('enrollment.create'))
        ->post(route('enrollment.store'), publicEnrollmentPayload($this->course, [
            'email' => 'attacker@evil.test',
            'first_name' => 'Liza',
            'last_name' => 'Tan',
            'birth_date' => '2002-02-14',
        ]))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.error', EnrollmentRegistrationController::DUPLICATE_APPLICATION_MESSAGE);

    Notification::assertSentOnDemandTimes(DuplicateApplicationRecoveryNotification::class, 1);

    // After the cooldown expires, a new recovery email can be delivered strictly to the stored email.
    $this->travel(16)->minutes();

    $this->from(route('enrollment.create'))
        ->post(route('enrollment.store'), publicEnrollmentPayload($this->course, [
            'email' => 'attacker@evil.test',
            'first_name' => 'Liza',
            'last_name' => 'Tan',
            'birth_date' => '2002-02-14',
        ]))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.error', EnrollmentRegistrationController::DUPLICATE_APPLICATION_MESSAGE);

    Notification::assertSentOnDemandTimes(DuplicateApplicationRecoveryNotification::class, 2);
});

it('notifies distinct matching students only at their own stored email addresses', function (): void {
    Notification::fake();

    $emailMatch = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'user_id' => null,
        'student_id' => '2026-A-1001',
        'first_name' => 'Alice',
        'last_name' => 'One',
        'birth_date' => '1999-01-01',
        'email' => 'alice@example.test',
        'status' => StudentStatus::Enrolled,
        'course_id' => $this->course->id,
    ]);

    $nameDobMatch = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'user_id' => null,
        'student_id' => '2026-B-2002',
        'first_name' => 'Bob',
        'last_name' => 'Two',
        'birth_date' => '2000-07-07',
        'email' => 'bob@example.test',
        'status' => StudentStatus::Applicant,
        'course_id' => $this->course->id,
    ]);

    $this->from(route('enrollment.create'))
        ->post(route('enrollment.store'), publicEnrollmentPayload($this->course, [
            'email' => 'alice@example.test',
            'first_name' => 'Bob',
            'last_name' => 'Two',
            'birth_date' => '2000-07-07',
        ]))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.error', EnrollmentRegistrationController::DUPLICATE_APPLICATION_MESSAGE);

    Notification::assertSentOnDemandTimes(DuplicateApplicationRecoveryNotification::class, 2);
    Notification::assertSentOnDemand(
        DuplicateApplicationRecoveryNotification::class,
        fn (DuplicateApplicationRecoveryNotification $n, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'alice@example.test'
            && $n->referenceId === (string) $emailMatch->student_id
    );
    Notification::assertSentOnDemand(
        DuplicateApplicationRecoveryNotification::class,
        fn (DuplicateApplicationRecoveryNotification $n, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'bob@example.test'
            && $n->referenceId === (string) $nameDobMatch->student_id
    );
});

it('scopes duplicate detection to the target school and does not leak other schools', function (): void {
    Notification::fake();

    $otherSchool = School::factory()->create(['name' => 'Other Campus', 'is_active' => true]);
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $otherSchool->id);
    $otherCourse = Course::factory()->create([
        'school_id' => $otherSchool->id,
        'department' => 'TESDA',
        'curriculum_kind' => 'tesda_qualification',
        'is_active' => true,
    ]);

    Student::factory()->create([
        'school_id' => $otherSchool->id,
        'institution_id' => $otherSchool->id,
        'user_id' => null,
        'student_id' => 'OTHER-9999',
        'first_name' => 'Cross',
        'last_name' => 'Tenant',
        'birth_date' => '2001-05-05',
        'email' => 'cross.tenant@example.test',
        'status' => StudentStatus::Enrolled,
        'course_id' => $otherCourse->id,
    ]);

    // Explicitly clear TenantContext so resolvePublicSchool resolves strictly from course_id.
    app(TenantContext::class)->clear();

    $this->from(route('enrollment.create'))
        ->post(route('enrollment.store'), publicEnrollmentPayload($this->course, [
            'email' => 'cross.tenant@example.test',
            'first_name' => 'Cross',
            'last_name' => 'Tenant',
            'birth_date' => '2001-05-05',
        ]))
        ->assertRedirect(route('enrollment.create'))
        ->assertSessionHas('flash.success');

    Notification::assertSentOnDemandTimes(DuplicateApplicationRecoveryNotification::class, 0);
});
