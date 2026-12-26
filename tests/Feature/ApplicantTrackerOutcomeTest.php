<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Mail\EnrollmentIdentityVerificationMail;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Services\Enrollment\EnrollmentIdentityProofService;
use App\Services\StudentConfigurationService;
use Illuminate\Support\Facades\Mail;

it('does not mark pending or cancelled applicants as approved or eligible for portal activation', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $school->id);
    $sessionCookie = (string) config('session.cookie');

    $lookupStatus = function (string $referenceId, string $email) use ($sessionCookie) {
        Mail::fake();

        $otpResponse = $this->postJson(route('enrollment.identity-proof.request'), [
            'reference_id' => $referenceId,
            'student_id' => $referenceId,
            'email' => $email,
            'action' => EnrollmentIdentityProofService::ACTION_STATUS_LOOKUP,
        ])->assertOk();

        $cookieValue = $otpResponse->getCookie($sessionCookie)?->getValue();
        if ($cookieValue !== null) {
            $this->withCredentials()->withCookie($sessionCookie, $cookieValue);
        }

        $otp = null;
        Mail::assertQueued(EnrollmentIdentityVerificationMail::class, function (EnrollmentIdentityVerificationMail $mail) use (&$otp): bool {
            $otp = $mail->otp;

            return true;
        });

        return $this->postJson('/enrollment/status', [
            'reference_id' => $referenceId,
            'email' => $email,
            'verification_code' => $otp,
        ]);
    };

    // 1. Applicant with Pending enrollment must NOT be eligible for portal activation
    $pendingStudent = Student::factory()->create([
        'school_id' => $school->id,
        'student_id' => 'APP-2026-0001',
        'email' => 'pending@example.edu',
        'status' => StudentStatus::Applicant,
    ]);
    StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $pendingStudent->id,
        'status' => 'Pending',
        'terminal_outcome' => null,
    ]);

    $lookupStatus('APP-2026-0001', 'pending@example.edu')
        ->assertOk()
        ->assertJsonPath('application.timeline.1.state', 'current')
        ->assertJsonPath('application.timeline.2.state', 'upcoming')
        ->assertJsonPath('application.can_activate_portal', false)
        ->assertJsonPath('application.signup_url', null);

    // 2. Cancelled enrollment with stale active status must still show closed/cancelled via terminal_outcome
    $cancelledStudent = Student::factory()->create([
        'school_id' => $school->id,
        'student_id' => 'APP-2026-0002',
        'email' => 'cancelled@example.edu',
        'status' => StudentStatus::Enrolled,
    ]);
    StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $cancelledStudent->id,
        'status' => 'Pending',
        'terminal_outcome' => 'cancelled',
    ]);

    $lookupStatus('APP-2026-0002', 'cancelled@example.edu')
        ->assertOk()
        ->assertJsonPath('application.status_label', 'Application Closed / Cancelled')
        ->assertJsonPath('application.can_activate_portal', false);

    // 3. Enrolled student without account and with self-signup enabled CAN activate portal
    $enrolledStudent = Student::factory()->create([
        'school_id' => $school->id,
        'student_id' => 'APP-2026-0003',
        'email' => 'enrolled@example.edu',
        'status' => StudentStatus::Enrolled,
    ]);
    StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $enrolledStudent->id,
        'status' => 'Enrolled',
        'terminal_outcome' => 'completed',
    ]);

    $lookupStatus('APP-2026-0003', 'enrolled@example.edu')
        ->assertOk()
        ->assertJsonPath('application.can_activate_portal', true);

    // 4. Disable student self-signup -> link suppressed even for Enrolled student
    $cfg = app(StudentConfigurationService::class)->get($school->id);
    $cfg['signup']['allow_student_self_signup'] = false;
    app(StudentConfigurationService::class)->update($cfg, $school->id);

    $lookupStatus('APP-2026-0003', 'enrolled@example.edu')
        ->assertOk()
        ->assertJsonPath('application.can_activate_portal', false)
        ->assertJsonPath('application.signup_url', null);
});
