<?php

declare(strict_types=1);

use App\Enums\EmploymentStatus;
use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\Event;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentTuition;
use App\Models\User;
use App\Services\DigitalIdCardService;
use Laravel\Sanctum\Sanctum;

function seedAlumniApiContext(string $status = 'graduated'): array
{
    $school = School::query()->firstOrCreate(
        ['code' => 'ALUMNI-MAIN'],
        ['name' => 'KoAkademy Main Campus', 'is_active' => true],
    );

    GeneralSetting::query()->delete();
    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
        'online_enrollment_enabled' => true,
    ]);

    $course = Course::query()->firstOrCreate(
        ['code' => 'BSCS'],
        ['title' => 'Bachelor of Science in Computer Science', 'department' => 'CCS', 'school_id' => $school->id],
    );

    $user = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $user->id,
        'student_id' => (string) random_int(20210001, 20219999),
        'first_name' => 'Marco',
        'last_name' => 'Villanueva',
        'birth_date' => '2002-09-18',
        'gender' => 'Male',
        'status' => $status,
        'email' => $user->email,
        'course_id' => $course->id,
        'academic_year' => 4,
        'year_graduated' => $status === 'graduated' ? 2025 : null,
        'graduation_school_year' => $status === 'graduated' ? '2024-2025' : null,
        'graduation_semester' => $status === 'graduated' ? 2 : null,
    ]);

    return compact('school', 'course', 'user', 'student');
}

it('returns alumni metadata, unpaid balance pre-check, and alumni pass card details for graduated students', function (): void {
    $ctx = seedAlumniApiContext(StudentStatus::Graduated->value);

    StudentTuition::query()->create([
        'student_id' => $ctx['student']->id,
        'semester' => 2,
        'school_year' => '2024-2025',
        'academic_year' => 4,
        'total_tuition' => 25000,
        'overall_tuition' => 25000,
        'paid' => 22500,
        'total_balance' => 2500,
        'status' => 'partial',
    ]);

    Sanctum::actingAs($ctx['user'], ['mobile:read']);

    $resp = $this->getJson('/api/v1/student/portal')->assertOk();

    expect($resp->json('data.enrollment_state'))->toBe('graduated')
        ->and($resp->json('data.student.section'))->toBe('Class of 2025')
        ->and($resp->json('data.alumni.year_graduated'))->toBe(2025)
        ->and($resp->json('data.alumni.graduation_term_label'))->toBe('Second Semester · A.Y. 2024 - 2025')
        ->and((float) $resp->json('data.alumni.unpaid_balance'))->toBe(2500.0)
        ->and($resp->json('data.alumni.unpaid_balance_formatted'))->toBe('₱2,500.00')
        ->and($resp->json('data.alumni.has_unpaid_balance'))->toBeTrue()
        ->and($resp->json('data.alumni.career_profile_complete'))->toBeFalse();

    $card = app(DigitalIdCardService::class)->generateStudentIdCard($ctx['student']);
    expect($card['is_valid'])->toBeFalse()
        ->and($card['card_data']['pass_type'])->toBe('alumni')
        ->and($card['card_data']['term_enrollment_state'])->toBe('graduated')
        ->and($card['card_data']['term_enrollment_badge'])->toBe('Alumni · Class of 2025')
        ->and($card['card_data']['scanner_note'])->toContain('Alumni pass');
});

it('allows graduated students to update and clear their graduate career tracer profile', function (): void {
    $ctx = seedAlumniApiContext(StudentStatus::Graduated->value);
    Sanctum::actingAs($ctx['user'], ['mobile:read', 'mobile:write']);

    $update = $this->patchJson('/api/v1/student/alumni/career', [
        'employment_status' => EmploymentStatus::Employed->value,
        'employer_name' => 'KoAkademy Labs Inc.',
        'employment_date' => '2025-07-01',
        'employed_by_institution' => true,
    ])->assertOk();

    expect($update->json('data.alumni.employment_status'))->toBe('employed')
        ->and($update->json('data.alumni.employment_status_label'))->toBe('Employed')
        ->and($update->json('data.alumni.employer_name'))->toBe('KoAkademy Labs Inc.')
        ->and($update->json('data.alumni.employment_date'))->toBe('2025-07-01')
        ->and($update->json('data.alumni.employed_by_institution'))->toBeTrue()
        ->and($update->json('data.alumni.career_profile_complete'))->toBeTrue();

    $ctx['student']->refresh();
    expect($ctx['student']->employment_status)->toBe(EmploymentStatus::Employed)
        ->and($ctx['student']->employer_name)->toBe('KoAkademy Labs Inc.')
        ->and($ctx['student']->employed_by_institution)->toBeTrue();

    $cleared = $this->patchJson('/api/v1/student/alumni/career', [
        'employment_status' => EmploymentStatus::Unemployed->value,
        'employer_name' => 'Should Be Cleared',
        'employed_by_institution' => true,
    ])->assertOk();

    expect($cleared->json('data.alumni.employment_status'))->toBe('unemployed')
        ->and($cleared->json('data.alumni.employer_name'))->toBeNull()
        ->and($cleared->json('data.alumni.employment_date'))->toBeNull()
        ->and($cleared->json('data.alumni.employed_by_institution'))->toBeFalse();
});

it('rejects career tracer updates from non-graduated students', function (): void {
    $ctx = seedAlumniApiContext(StudentStatus::Enrolled->value);
    Sanctum::actingAs($ctx['user'], ['mobile:read', 'mobile:write']);

    $this->patchJson('/api/v1/student/alumni/career', [
        'employment_status' => EmploymentStatus::Employed->value,
        'employer_name' => 'Test Corp',
    ])->assertStatus(422)
        ->assertJsonPath('code', 'NOT_GRADUATED');
});

it('lists upcoming public campus and alumni events and supports RSVP toggling with capacity guard', function (): void {
    $ctx = seedAlumniApiContext(StudentStatus::Graduated->value);
    $otherUser = User::factory()->create(['role' => UserRole::Student, 'school_id' => $ctx['school']->id]);

    $publicEvent = Event::query()->create([
        'title' => 'Grand Alumni Homecoming 2026',
        'description' => 'Reconnect with batchmates and faculty at the Main Auditorium.',
        'type' => 'alumni',
        'category' => 'Alumni',
        'location' => 'Main Auditorium',
        'start_datetime' => now()->addDays(14)->setTime(18, 0),
        'end_datetime' => now()->addDays(14)->setTime(21, 0),
        'is_all_day' => false,
        'max_attendees' => 2,
        'requires_rsvp' => true,
        'status' => 'active',
        'visibility' => 'public',
        'created_by' => $ctx['user']->id,
    ]);

    $privateEvent = Event::query()->create([
        'title' => 'Internal Faculty Audit',
        'type' => 'meeting',
        'location' => 'Boardroom',
        'start_datetime' => now()->addDays(5),
        'end_datetime' => now()->addDays(5)->addHours(2),
        'status' => 'active',
        'visibility' => 'private',
        'created_by' => $ctx['user']->id,
    ]);

    Sanctum::actingAs($ctx['user'], ['mobile:read', 'mobile:write']);

    $portal = $this->getJson('/api/v1/student/portal')->assertOk();
    expect($portal->json('data.events'))->toHaveCount(1)
        ->and($portal->json('data.events.0.id'))->toBe($publicEvent->id)
        ->and($portal->json('data.events.0.is_attending'))->toBeFalse();

    $rsvpOn = $this->postJson("/api/v1/student/events/{$publicEvent->id}/rsvp", [
        'response' => 'attending',
    ])->assertOk();
    expect($rsvpOn->json('data.is_attending'))->toBeTrue()
        ->and($rsvpOn->json('data.attendees_count'))->toBe(1);

    $portalAfter = $this->getJson('/api/v1/student/portal')->assertOk();
    expect($portalAfter->json('data.events.0.is_attending'))->toBeTrue()
        ->and($portalAfter->json('data.events.0.attendees_count'))->toBe(1);

    $rsvpOff = $this->postJson("/api/v1/student/events/{$publicEvent->id}/rsvp", [
        'response' => 'not_attending',
    ])->assertOk();
    expect($rsvpOff->json('data.is_attending'))->toBeFalse()
        ->and($rsvpOff->json('data.attendees_count'))->toBe(0);

    $this->postJson("/api/v1/student/events/{$privateEvent->id}/rsvp", [
        'response' => 'attending',
    ])->assertNotFound();

    // Verify capacity check
    $publicEvent->update(['max_attendees' => 1]);
    Sanctum::actingAs($otherUser, ['mobile:read', 'mobile:write']);
    $this->postJson("/api/v1/student/events/{$publicEvent->id}/rsvp", [
        'response' => 'attending',
    ])->assertOk();

    Sanctum::actingAs($ctx['user'], ['mobile:read', 'mobile:write']);
    $this->postJson("/api/v1/student/events/{$publicEvent->id}/rsvp", [
        'response' => 'attending',
    ])->assertStatus(422)
        ->assertJsonPath('code', 'EVENT_FULL');
});
