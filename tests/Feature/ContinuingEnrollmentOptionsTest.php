<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Features\Toggles\OnlineCollegeEnrollment;
use App\Features\Toggles\OnlineTesdaEnrollment;
use App\Mail\EnrollmentIdentityVerificationMail;
use App\Models\Classes;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\GeneralSettingsService;
use App\Services\StudentConfigurationService;
use Illuminate\Support\Facades\Mail;
use Laravel\Pennant\Feature;

function issueContinuingOptionsProofs($test, Student $student): array
{
    Mail::fake();
    $sessionCookie = (string) config('session.cookie');
    $otpResponse = $test->postJson(route('enrollment.identity-proof.request'), [
        'email' => $student->email,
        'student_id' => (string) $student->student_id,
        'action' => 'continuing_lookup',
    ])->assertOk();

    $cookieValue = $otpResponse->getCookie($sessionCookie)?->getValue();
    if ($cookieValue !== null) {
        $test->withCredentials()->withCookie($sessionCookie, $cookieValue);
    }

    $otp = null;
    Mail::assertQueued(EnrollmentIdentityVerificationMail::class, function (EnrollmentIdentityVerificationMail $mail) use (&$otp, $student): bool {
        if ($mail->hasTo($student->email)) {
            $otp = $mail->otp;

            return true;
        }

        return false;
    });

    $lookup = $test->postJson('/enrollment/lookup', [
        'email' => $student->email,
        'student_id' => $student->student_id,
        'verification_code' => $otp,
    ])->assertOk();

    return [
        'lookup' => $lookup,
        'subjects_proof' => (string) $lookup->json('subjects_proof'),
        'submit_proof' => (string) $lookup->json('submit_proof'),
    ];
}

it('returns and validates configured fifth-year and custom vocational levels in continuing enrollment', function (): void {
    Feature::activateForEveryone(OnlineCollegeEnrollment::class);
    Feature::activateForEveryone(OnlineTesdaEnrollment::class);

    $school = School::factory()->create();
    $config = StudentConfigurationService::defaults(legacy: false);
    $config['year_levels']['tesda'] = [
        ['value' => 1, 'label' => 'NC I'],
        ['value' => 2, 'label' => 'NC II'],
        ['value' => 3, 'label' => 'NC III'],
    ];
    app(StudentConfigurationService::class)->update($config, $school->id);

    $course = Course::factory()->create(['school_id' => $school->id, 'is_active' => true]);
    $collegeStudent = Student::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'student_id' => '2025-COL5',
        'email' => 'fifth-year@example.edu',
        'student_type' => StudentType::College,
        'status' => StudentStatus::Enrolled,
        'academic_year' => 5,
    ]);
    $tesdaStudent = Student::factory()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'student_id' => '2025-TVET3',
        'email' => 'tvet@example.edu',
        'student_type' => StudentType::TESDA,
        'status' => StudentStatus::Enrolled,
        'academic_year' => 2,
    ]);
    $subject = Subject::query()->create([
        'course_id' => $course->id,
        'school_id' => $school->id,
        'code' => 'ENG501',
        'title' => 'Capstone',
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 5,
        'semester' => 1,
        'classification' => 'internal',
        'units' => 3,
    ]);

    $collegeProofs = issueContinuingOptionsProofs($this, $collegeStudent);
    $collegeProofs['lookup']
        ->assertJsonPath('student.year_levels.4.value', 5)
        ->assertJsonPath('student.year_levels.4.label', '5th Year');

    $tesdaProofs = issueContinuingOptionsProofs($this, $tesdaStudent);
    $tesdaProofs['lookup']
        ->assertJsonCount(3, 'student.year_levels')
        ->assertJsonPath('student.year_levels.2.label', 'NC III');

    // Rejects year level outside the student's configured vocational levels (e.g., 4)
    $this->post('/enrollment/continuing', [
        'email' => $tesdaStudent->email,
        'student_id' => $tesdaStudent->student_id,
        'proof_token' => $tesdaProofs['submit_proof'],
        'academic_year' => 4,
        'subjects' => [['subject_id' => $subject->id]],
        'consent' => true,
    ])->assertSessionHasErrors('academic_year');
});

it('reflects the requested semester availability and paginates/searches catalogs beyond 200 subjects', function (): void {
    $school = School::factory()->create();
    GeneralSetting::firstOrCreateGlobal()->update([
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-31',
        'semester' => 1,
    ]);

    $course = Course::factory()->create(['school_id' => $school->id, 'is_active' => true]);
    $user = User::factory()->create([
        'school_id' => $school->id,
        'email' => 'catalog@example.edu',
        'role' => UserRole::Student,
    ]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'user_id' => $user->id,
        'course_id' => $course->id,
        'student_id' => '2025-CAT1',
        'email' => 'catalog@example.edu',
        'student_type' => StudentType::College,
        'status' => StudentStatus::Enrolled,
    ]);

    $rows = [];
    for ($i = 1; $i <= 210; $i++) {
        $rows[] = [
            'course_id' => $course->id,
            'school_id' => $school->id,
            'code' => sprintf('SUB%03d', $i),
            'title' => sprintf('Catalog Subject %03d', $i),
            'lecture' => 3,
            'laboratory' => 0,
            'academic_year' => 1,
            'semester' => 1,
            'classification' => 'internal',
            'units' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
    Subject::query()->insert($rows);

    $schoolYear = app(GeneralSettingsService::class)->getSystemDefaultSchoolYearString();
    // Open SUB001 only in semester 1, SUB002 only in semester 2
    Classes::query()->create([
        'school_id' => $school->id,
        'subject_code' => 'SUB001',
        'course_codes' => [$course->id],
        'section' => 'A',
        'school_year' => $schoolYear,
        'semester' => 1,
        'maximum_slots' => 40,
    ]);
    Classes::query()->create([
        'school_id' => $school->id,
        'subject_code' => 'SUB002',
        'course_codes' => [$course->id],
        'section' => 'B',
        'school_year' => $schoolYear,
        'semester' => 2,
        'maximum_slots' => 40,
    ]);

    // Semester 2 request should show SUB002 open and SUB001 closed
    $sem2 = $this->actingAs($user)->postJson('/enrollment/subjects', [
        'email' => $student->email,
        'student_id' => $student->student_id,
        'semester' => 2,
        'page' => 1,
        'per_page' => 50,
    ])->assertOk()
        ->assertJsonPath('period.semester', 2)
        ->assertJsonPath('pagination.total', 210)
        ->assertJsonPath('pagination.has_more', true)
        ->assertJsonCount(50, 'subjects');

    $byCode = collect($sem2->json('subjects'))->keyBy('code');
    expect($byCode['SUB001']['has_classes'])->toBeFalse()
        ->and($byCode['SUB002']['has_classes'])->toBeTrue();

    // Server-side search finds subjects beyond the 200th row
    $this->actingAs($user)->postJson('/enrollment/subjects', [
        'email' => $student->email,
        'student_id' => $student->student_id,
        'semester' => 1,
        'search' => 'SUB209',
        'page' => 1,
        'per_page' => 50,
    ])->assertOk()
        ->assertJsonPath('pagination.total', 1)
        ->assertJsonPath('pagination.has_more', false)
        ->assertJsonPath('subjects.0.code', 'SUB209');
});
