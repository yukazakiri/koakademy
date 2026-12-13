<?php

declare(strict_types=1);

use App\Enums\EnrollStat;
use App\Enums\StudentStatus;
use App\Enums\SubjectEnrolledEnum;
use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentPeriod;
use App\Models\GeneralSetting;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\User;
use App\Services\DigitalIdCardService;
use Laravel\Sanctum\Sanctum;

function seedUnenrolledPortalContext(array $settingOverrides = [], string $studentStatus = 'enrolled'): array
{
    $school = School::query()->firstOrCreate(
        ['code' => 'UNENROLL-MAIN'],
        ['name' => 'KoAkademy Main Campus', 'is_active' => true],
    );

    GeneralSetting::query()->delete();
    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
        'online_enrollment_enabled' => true,
        ...$settingOverrides,
    ]);

    $course = Course::query()->firstOrCreate(
        ['code' => 'BSIT'],
        ['title' => 'Bachelor of Science in Information Technology', 'department' => 'IT', 'school_id' => $school->id],
    );

    $user = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $user->id,
        'student_id' => (string) random_int(20250001, 20259999),
        'first_name' => 'Camille',
        'last_name' => 'Reyes',
        'birth_date' => '2004-04-10',
        'gender' => 'Female',
        'status' => $studentStatus,
        'email' => $user->email,
        'course_id' => $course->id,
        'academic_year' => 2,
    ]);

    $pastSubject = Subject::withoutSchoolScope()->firstOrCreate(
        ['code' => 'IT-102', 'course_id' => $course->id],
        [
            'school_id' => $school->id,
            'classification' => SubjectEnrolledEnum::INTERNAL,
            'title' => 'Intermediate Programming',
            'units' => 3,
            'lecture' => 2,
            'laboratory' => 1,
            'academic_year' => 1,
            'semester' => 2,
        ],
    );

    $room = Room::query()->firstOrCreate(
        ['name' => 'Room 201'],
        ['class_code' => 'R201', 'capacity' => 40, 'school_id' => $school->id],
    );

    $pastClass = Classes::query()->create([
        'subject_code' => 'IT-102',
        'section' => 'IT-1A',
        'school_year' => '2025-2026',
        'semester' => 2,
        'academic_year' => '1',
        'room_id' => $room->id,
        'school_id' => $school->id,
        'subject_id' => $pastSubject->id,
    ]);

    Schedule::query()->create([
        'class_id' => $pastClass->id,
        'room_id' => $room->id,
        'day_of_week' => 'Tuesday',
        'start_time' => '10:00:00',
        'end_time' => '11:30:00',
    ]);

    ClassEnrollment::query()->create([
        'class_id' => $pastClass->id,
        'student_id' => $student->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
        'midterm_grade' => 1.50,
        'finals_grade' => 1.25,
        'total_average' => 1.25,
        'school_id' => $school->id,
    ]);

    return compact('school', 'course', 'user', 'student', 'pastClass', 'pastSubject');
}

it('keeps current term honest, returns empty active courses, separates past-term archive, and invalidates digital ID for eligible returning student', function (): void {
    $ctx = seedUnenrolledPortalContext();
    Sanctum::actingAs($ctx['user'], ['mobile:read']);

    $response = $this->getJson('/api/v1/student/portal')->assertOk();

    expect($response->json('data.school_year'))->toBe('2026 - 2027')
        ->and($response->json('data.semester'))->toBe(1)
        ->and($response->json('data.term'))->toBe('First Semester · A.Y. 2026 - 2027')
        ->and($response->json('data.is_enrolled_current_term'))->toBeFalse()
        ->and($response->json('data.enrollment_state'))->toBe('eligible')
        ->and($response->json('data.enrollment_status.can_self_enroll'))->toBeTrue()
        ->and($response->json('data.enrollment_status.digital_id_valid'))->toBeFalse()
        ->and($response->json('data.courses'))->toBe([])
        ->and($response->json('data.previous_term_label'))->toBe('Second Semester · A.Y. 2025 - 2026')
        ->and($response->json('data.previous_term_courses'))->toHaveCount(1)
        ->and($response->json('data.previous_term_courses.0.code'))->toBe('IT-102')
        ->and($response->json('data.enrollment_status.last_completed_term.subjects_count'))->toBe(1)
        ->and($response->json('data.enrollment_status.last_completed_term.units'))->toBe(3);

    $card = app(DigitalIdCardService::class)->generateStudentIdCard($ctx['student']);
    expect($card['is_valid'])->toBeFalse()
        ->and($card['card_data']['term_enrollment_state'])->toBe('eligible')
        ->and($card['card_data']['term_enrollment_badge'])->toBe('Not Enrolled (Current Term)');
});

it('reports in_progress 4-step journey and remaining downpayment for pending and dept-verified enrollments', function (): void {
    $ctx = seedUnenrolledPortalContext();

    $enrollment = StudentEnrollment::withoutGlobalScopes()->create([
        'school_id' => $ctx['school']->id,
        'student_id' => $ctx['student']->id,
        'course_id' => $ctx['course']->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'academic_year' => 2,
        'status' => EnrollStat::Pending->value,
        'downpayment' => 5000,
    ]);

    Sanctum::actingAs($ctx['user'], ['mobile:read']);

    $pendingResp = $this->getJson('/api/v1/student/portal')->assertOk();
    expect($pendingResp->json('data.enrollment_state'))->toBe('in_progress')
        ->and($pendingResp->json('data.is_enrolled_current_term'))->toBeFalse()
        ->and($pendingResp->json('data.enrollment_status.can_self_enroll'))->toBeFalse()
        ->and($pendingResp->json('data.enrollment_status.journey.current_step'))->toBe(2)
        ->and($pendingResp->json('data.enrollment_status.journey.status_label'))->toBe('Awaiting Dept Head Advising');

    $enrollment->update(['status' => EnrollStat::VerifiedByDeptHead->value]);
    StudentTuition::query()->create([
        'student_id' => $ctx['student']->id,
        'enrollment_id' => $enrollment->id,
        'semester' => 1,
        'school_year' => '2026-2027',
        'academic_year' => 2,
        'total_tuition' => 20000,
        'overall_tuition' => 20000,
        'downpayment' => 5000,
        'paid' => 1500,
        'total_balance' => 18500,
        'status' => 'partial',
    ]);

    $verifiedResp = $this->getJson('/api/v1/student/portal')->assertOk();
    expect($verifiedResp->json('data.enrollment_state'))->toBe('in_progress')
        ->and($verifiedResp->json('data.enrollment_status.journey.current_step'))->toBe(3)
        ->and($verifiedResp->json('data.enrollment_status.journey.status_label'))->toBe('Awaiting Cashier Payment')
        ->and((float) $verifiedResp->json('data.enrollment_status.journey.downpayment_remaining'))->toBe(3500.0)
        ->and($verifiedResp->json('data.enrollment_status.journey.downpayment_formatted'))->toBe('₱3,500.00');
});

it('reports blocked state with structured hold and prior-balance blockers', function (): void {
    $ctx = seedUnenrolledPortalContext();

    StudentHold::query()->create([
        'school_id' => $ctx['school']->id,
        'student_id' => $ctx['student']->id,
        'office' => 'accounting',
        'hold_type' => 'balance',
        'severity' => StudentHold::SeverityBlocking,
        'blocks_enrollment' => true,
        'title' => 'Accounting Clearance Hold',
        'reason' => 'Settle prior semester arrears.',
        'status' => StudentHold::StatusActive,
        'placed_at' => now(),
    ]);

    StudentTuition::query()->create([
        'student_id' => $ctx['student']->id,
        'semester' => 2,
        'school_year' => '2025-2026',
        'academic_year' => 1,
        'total_tuition' => 15000,
        'overall_tuition' => 15000,
        'paid' => 10500,
        'total_balance' => 4500,
        'status' => 'partial',
    ]);

    Sanctum::actingAs($ctx['user'], ['mobile:read']);

    $response = $this->getJson('/api/v1/student/portal')->assertOk();
    $blockers = collect($response->json('data.enrollment_status.blockers'));

    expect($response->json('data.enrollment_state'))->toBe('blocked')
        ->and($response->json('data.enrollment_status.can_self_enroll'))->toBeFalse()
        ->and($blockers->firstWhere('type', 'hold')['blocking'])->toBeTrue()
        ->and((float) $blockers->firstWhere('type', 'balance')['amount'])->toBe(4500.0);
});

it('reports closed state when enrollment period is manually closed', function (): void {
    $ctx = seedUnenrolledPortalContext();

    EnrollmentPeriod::withoutGlobalScopes()->create([
        'school_id' => $ctx['school']->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'enforce_windows' => true,
        'is_manually_closed' => true,
    ]);

    Sanctum::actingAs($ctx['user'], ['mobile:read']);

    $response = $this->getJson('/api/v1/student/portal')->assertOk();

    expect($response->json('data.enrollment_state'))->toBe('closed')
        ->and($response->json('data.enrollment_status.can_self_enroll'))->toBeFalse()
        ->and($response->json('data.enrollment_status.period.is_open'))->toBeFalse();
});

it('reports on_leave, former, and graduated states distinctly without blockers or self-enroll CTA', function (): void {
    $loaCtx = seedUnenrolledPortalContext([], StudentStatus::OnLeave->value);
    Sanctum::actingAs($loaCtx['user'], ['mobile:read']);

    $loaResp = $this->getJson('/api/v1/student/portal')->assertOk();
    expect($loaResp->json('data.enrollment_state'))->toBe('on_leave')
        ->and($loaResp->json('data.enrollment_status.can_self_enroll'))->toBeFalse()
        ->and($loaResp->json('data.enrollment_status.digital_id_valid'))->toBeFalse()
        ->and($loaResp->json('data.enrollment_status.digital_id_badge'))->toBe('On Leave');

    $withdrawnCtx = seedUnenrolledPortalContext([], StudentStatus::Withdrawn->value);
    Sanctum::actingAs($withdrawnCtx['user'], ['mobile:read']);

    $withdrawnResp = $this->getJson('/api/v1/student/portal')->assertOk();
    expect($withdrawnResp->json('data.enrollment_state'))->toBe('former')
        ->and($withdrawnResp->json('data.enrollment_status.can_self_enroll'))->toBeFalse()
        ->and($withdrawnResp->json('data.enrollment_status.digital_id_valid'))->toBeFalse()
        ->and($withdrawnResp->json('data.enrollment_status.digital_id_badge'))->toBe('Withdrawn')
        ->and($withdrawnResp->json('data.enrollment_status.blockers'))->toBe([])
        ->and($withdrawnResp->json('data.alumni'))->toBeNull();

    $gradCtx = seedUnenrolledPortalContext([], StudentStatus::Graduated->value);
    $gradCtx['student']->forceFill([
        'year_graduated' => 2025,
        'graduation_school_year' => '2024-2025',
        'graduation_semester' => 2,
    ])->save();
    Sanctum::actingAs($gradCtx['user'], ['mobile:read']);

    $gradResp = $this->getJson('/api/v1/student/portal')->assertOk();
    expect($gradResp->json('data.enrollment_state'))->toBe('graduated')
        ->and($gradResp->json('data.enrollment_status.can_self_enroll'))->toBeFalse()
        ->and($gradResp->json('data.enrollment_status.digital_id_valid'))->toBeFalse()
        ->and($gradResp->json('data.enrollment_status.digital_id_badge'))->toBe('Alumni · Class of 2025')
        ->and($gradResp->json('data.student.section'))->toBe('Class of 2025')
        ->and($gradResp->json('data.enrollment_status.blockers'))->toBe([])
        ->and($gradResp->json('data.alumni.year_graduated'))->toBe(2025)
        ->and($gradResp->json('data.alumni.graduation_term_label'))->toBe('Second Semester · A.Y. 2024 - 2025');
});

it('exposes aligned graduated enrollment_journey state on the web student dashboard', function (): void {
    $gradCtx = seedUnenrolledPortalContext([], StudentStatus::Graduated->value);
    $gradCtx['student']->forceFill(['year_graduated' => 2025])->save();

    $this->actingAs($gradCtx['user'])
        ->get(route('student.dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('student/dashboard')
            ->where('student_data.enrollment_journey.state', 'graduated')
            ->where('student_data.enrollment_journey.can_self_enroll', false)
            ->where('student_data.enrollment_journey.is_enrolled_current_term', false)
            ->where('student_data.enrollment_journey.alumni.year_graduated', 2025)
            ->where('id_card.is_valid', false)
            ->where('id_card.card_data.pass_type', 'alumni')
            ->where('id_card.card_data.term_enrollment_state', 'graduated')
        );
});
