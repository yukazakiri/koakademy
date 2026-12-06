<?php

declare(strict_types=1);

use App\Enums\AttendanceStatus;
use App\Enums\ClassPostType;
use App\Enums\StudentStatus;
use App\Enums\SubjectEnrolledEnum;
use App\Enums\UserRole;
use App\Models\AdditionalFee;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassAttendanceSession;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\GradeReleaseClearance;
use App\Models\PaymentAllocation;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\School;
use App\Models\ShsStrand;
use App\Models\ShsTrack;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\StudentTuitionInstallment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GradeReleaseService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('returns real enrolled courses, schedule sessions, and tuition data without querying non-existent installment columns', function (): void {
    $school = School::query()->firstOrCreate(
        ['code' => 'MAIN'],
        ['name' => 'KoAkademy Main Campus', 'is_active' => true],
    );

    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
    ]);

    $course = Course::query()->firstOrCreate(
        ['code' => 'BSIT'],
        ['title' => 'Bachelor of Science in Information Technology', 'department' => 'IT', 'school_id' => $school->id],
    );

    $user = User::factory()->create([
        'email' => 'portal.student@student.koakademy.edu',
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $user->id,
        'student_id' => '20260099',
        'first_name' => 'Elena',
        'middle_name' => 'Reyes',
        'last_name' => 'Santos',
        'birth_date' => '2004-05-15',
        'gender' => 'Female',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'portal.student@student.koakademy.edu',
        'course_id' => $course->id,
        'academic_year' => 2,
    ]);

    $subject = Subject::withoutSchoolScope()->firstOrCreate(
        ['code' => 'IT-201', 'course_id' => $course->id],
        [
            'school_id' => $school->id,
            'classification' => SubjectEnrolledEnum::INTERNAL,
            'title' => 'Web Systems and Technologies',
            'units' => 3,
            'lecture' => 2,
            'laboratory' => 1,
            'academic_year' => 2,
            'semester' => 1,
        ],
    );

    $room = Room::query()->firstOrCreate(
        ['name' => 'Room 304'],
        ['class_code' => 'R304', 'capacity' => 40, 'school_id' => $school->id],
    );

    $class = Classes::query()->create([
        'subject_code' => 'IT-201',
        'section' => 'IT-2A',
        'school_year' => '2026-2027',
        'semester' => 1,
        'academic_year' => '2',
        'room_id' => $room->id,
        'school_id' => $school->id,
        'subject_id' => $subject->id,
    ]);

    Schedule::query()->create([
        'class_id' => $class->id,
        'room_id' => $room->id,
        'day_of_week' => 'Monday',
        'start_time' => '09:00:00',
        'end_time' => '10:30:00',
    ]);

    $classEnrollment = ClassEnrollment::query()->create([
        'class_id' => $class->id,
        'student_id' => $student->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
        'midterm_grade' => 1.50,
        'finals_grade' => 1.25,
        'total_average' => 1.25,
        'school_id' => $school->id,
    ]);

    $tuition = StudentTuition::query()->create([
        'student_id' => $student->id,
        'semester' => 1,
        'school_year' => '2026-2027',
        'academic_year' => 2,
        'total_tuition' => 28000,
        'total_lectures' => 24000,
        'total_laboratory' => 2000,
        'total_miscelaneous_fees' => 2000,
        'overall_tuition' => 28000,
        'downpayment' => 10000,
        'paid' => 16000,
        'total_balance' => 12000,
        'status' => 'partial',
    ]);

    StudentTuitionInstallment::query()->create([
        'student_tuition_id' => $tuition->id,
        'term' => 'prelim',
        'sequence' => 1,
        'percentage' => 33.33,
        'amount' => 6000,
        'source' => 'generated',
    ]);
    StudentTuitionInstallment::query()->create([
        'student_tuition_id' => $tuition->id,
        'term' => 'midterm',
        'sequence' => 2,
        'percentage' => 33.33,
        'amount' => 6000,
        'source' => 'generated',
    ]);
    StudentTuitionInstallment::query()->create([
        'student_tuition_id' => $tuition->id,
        'term' => 'finals',
        'sequence' => 3,
        'percentage' => 33.34,
        'amount' => 6000,
        'source' => 'generated',
    ]);

    // Verify AttendanceStatus BackedEnum values do not trigger string conversion crashes
    $sessions = collect(['2026-08-10', '2026-08-12', '2026-08-14', '2026-08-17'])->map(
        static fn (string $date): ClassAttendanceSession => ClassAttendanceSession::query()->create([
            'class_id' => $class->id,
            'session_date' => $date,
        ]),
    );
    $statuses = [
        AttendanceStatus::Present,
        AttendanceStatus::Late,
        AttendanceStatus::Excused,
        AttendanceStatus::Absent,
    ];
    foreach ($sessions as $idx => $session) {
        ClassAttendanceRecord::query()->create([
            'class_attendance_session_id' => $session->id,
            'class_enrollment_id' => $classEnrollment->id,
            'class_id' => $class->id,
            'student_id' => $student->id,
            'status' => $statuses[$idx],
        ]);
    }

    // Verify large transaction amounts (>= 10,000) are not truncated by comma formatting
    // when falling back to Transaction settlements, and explicit row amounts are preserved.
    $tx = Transaction::query()->create([
        'description' => 'Tuition payment',
        'payment_method' => 'Cashier',
        'status' => 'paid',
        'transaction_date' => now(),
        'settlements' => ['tuition_fee' => 12500.50],
        'invoicenumber' => 'OR-2026-0001',
    ]);
    StudentTransaction::query()->create([
        'student_id' => $student->id,
        'transaction_id' => $tx->id,
        'amount' => 0,
        'status' => 'paid',
    ]);
    $tx2 = Transaction::query()->create([
        'description' => 'Lab fee payment',
        'payment_method' => 'Online Transfer',
        'status' => 'paid',
        'transaction_date' => now(),
        'settlements' => ['lab_fee' => 3500.00],
        'invoicenumber' => 'OR-2026-0002',
    ]);
    StudentTransaction::query()->create([
        'student_id' => $student->id,
        'transaction_id' => $tx2->id,
        'amount' => 3500.00,
        'status' => 'paid',
    ]);

    ClassPost::query()->create([
        'class_id' => $class->id,
        'type' => ClassPostType::Announcement,
        'title' => 'Lab 1 submission',
        'content' => '<p>Submit before Friday 5 PM.</p>',
    ]);

    StudentHold::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'office' => 'finance',
        'hold_type' => 'balance',
        'severity' => 'advisory',
        'title' => 'Balance Reminder',
        'reason' => 'Midterm installment pending',
        'status' => 'active',
        'placed_at' => now(),
    ]);

    Sanctum::actingAs($user, ['mobile:read']);

    $executedSql = [];
    DB::listen(static function ($query) use (&$executedSql): void {
        $executedSql[] = $query->sql;
    });

    $response = $this->getJson('/api/v1/student/portal');

    $response->assertOk()
        ->assertHeader('ETag')
        ->assertJson([
            'data' => [
                'term_start_date' => '2026-08-01',
                'term_end_date' => '2027-05-31',
                'student' => [
                    'student_id' => '20260099',
                    'full_name' => 'Santos, Elena Reyes',
                ],
                'finance' => [
                    'tuition_total' => 28000,
                    'tuition_balance' => '₱12,000.00',
                    'tuition_due' => 'Midterm installment',
                ],
            ],
        ]);

    expect($response->json('data.courses'))->toHaveCount(1)
        ->and($response->json('data.courses.0.code'))->toBe('IT-201')
        ->and($response->json('data.courses.0.final_rating'))->toBe('—')
        ->and($response->json('data.courses.0.final_grade'))->toBe('—')
        ->and($response->json('data.courses.0.sessions.0.day'))->toBe('Mon')
        ->and($response->json('data.courses.0.attendance_percent'))->toBe(75)
        ->and($response->json('data.hold_note'))->toContain('Balance Reminder')
        ->and(collect($response->json('data.finance.payments'))->pluck('amount')->all())
        ->toContain('₱12,500.50', '₱3,500.00');

    // Guard against MySQL/PostgreSQL unknown-column regressions hidden by SQLite DQS_DML.
    $installmentQueries = array_filter(
        $executedSql,
        static fn (string $sql): bool => str_contains(mb_strtolower($sql), 'student_tuition_installments'),
    );
    expect($installmentQueries)->not->toBeEmpty();
    foreach ($installmentQueries as $sql) {
        expect(mb_strtolower($sql))
            ->not->toContain('status')
            ->not->toContain('due_date');
    }

    $etag = (string) $response->headers->get('ETag');
    $this->withHeaders(['If-None-Match' => $etag])
        ->getJson('/api/v1/student/portal')
        ->assertStatus(304);
});

it('rejects non-student users on the student portal endpoint', function (): void {
    $facultyUser = User::factory()->create([
        'role' => UserRole::Professor,
    ]);

    Sanctum::actingAs($facultyUser, ['mobile:read']);

    $this->getJson('/api/v1/student/portal')->assertForbidden();
});

it('handles students with no tuition or classes and SHS strands gracefully', function (): void {
    $school = School::query()->firstOrCreate(
        ['code' => 'SHS-MAIN'],
        ['name' => 'KoAkademy SHS Campus', 'is_active' => true],
    );

    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
    ]);

    $track = ShsTrack::query()->create([
        'track_name' => 'Academic Track',
    ]);
    $strand = ShsStrand::query()->create([
        'strand_name' => 'STEM',
        'track_id' => $track->id,
    ]);

    $user = User::factory()->create([
        'email' => 'shs.student@student.koakademy.edu',
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $user->id,
        'student_id' => '20260155',
        'first_name' => 'Marco',
        'last_name' => 'Dela Cruz',
        'birth_date' => '2009-03-20',
        'gender' => 'Male',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'shs.student@student.koakademy.edu',
        'shs_strand_id' => $strand->id,
        'academic_year' => 11,
    ]);

    Sanctum::actingAs($user, ['mobile:read']);

    $this->getJson('/api/v1/student/portal')
        ->assertOk()
        ->assertJsonPath('data.student.program', 'STEM')
        ->assertJsonPath('data.courses', [])
        ->assertJsonPath('data.finance.tuition_due', 'Up to date');
});

it('returns curriculum checklist grouped by year and semester with published grades, retakes, and hides drafts', function (): void {
    $school = School::query()->firstOrCreate(
        ['code' => 'CHK-MAIN'],
        ['name' => 'KoAkademy Checklist Campus', 'is_active' => true],
    );

    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
        'more_configs' => ['grade_release' => ['require_clearance' => false]],
    ]);

    $course = Course::query()->firstOrCreate(
        ['code' => 'BSCS-CHK'],
        ['title' => 'BS Computer Science', 'department' => 'CS', 'school_id' => $school->id],
    );

    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $school->id,
    ]);

    $user = User::factory()->create([
        'email' => 'checklist.student@student.koakademy.edu',
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $user->id,
        'student_id' => '20260301',
        'first_name' => 'Mika',
        'last_name' => 'Villanueva',
        'birth_date' => '2005-03-10',
        'gender' => 'Female',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'checklist.student@student.koakademy.edu',
        'course_id' => $course->id,
        'academic_year' => 2,
    ]);

    $cs101 = Subject::withoutSchoolScope()->create([
        'course_id' => $course->id,
        'school_id' => $school->id,
        'classification' => SubjectEnrolledEnum::INTERNAL,
        'code' => 'CS-101',
        'title' => 'Intro to Computing',
        'units' => 3,
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $math101 = Subject::withoutSchoolScope()->create([
        'course_id' => $course->id,
        'school_id' => $school->id,
        'classification' => SubjectEnrolledEnum::INTERNAL,
        'code' => 'MATH-101',
        'title' => 'Calculus 1',
        'units' => 3,
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $cs201 = Subject::withoutSchoolScope()->create([
        'course_id' => $course->id,
        'school_id' => $school->id,
        'classification' => SubjectEnrolledEnum::INTERNAL,
        'code' => 'CS-201',
        'title' => 'Data Structures',
        'units' => 3,
        'lecture' => 2,
        'laboratory' => 1,
        'academic_year' => 2,
        'semester' => 1,
    ]);

    $cs202 = Subject::withoutSchoolScope()->create([
        'course_id' => $course->id,
        'school_id' => $school->id,
        'classification' => SubjectEnrolledEnum::INTERNAL,
        'code' => 'CS-202',
        'title' => 'Algorithms',
        'units' => 3,
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 2,
        'semester' => 2,
    ]);

    $enrollmentY1S1 = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $school->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);
    $enrollmentY1S2 = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $school->id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
    ]);
    $enrollmentY2S1 = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_id' => $school->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    // 1st Year Sem 1: CS-101 passed; MATH-101 failed first take, passed retake in Sem 2
    SubjectEnrollment::withoutSchoolScope()->create([
        'enrollment_id' => $enrollmentY1S1->id,
        'student_id' => $student->id,
        'subject_id' => $cs101->id,
        'school_id' => $school->id,
        'academic_year' => 1,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'classification' => SubjectEnrolledEnum::INTERNAL->value,
        'grade' => 92,
        'grade_outcome' => 'pass',
        'remarks' => 'Passed',
    ]);

    SubjectEnrollment::withoutSchoolScope()->create([
        'enrollment_id' => $enrollmentY1S1->id,
        'student_id' => $student->id,
        'subject_id' => $math101->id,
        'school_id' => $school->id,
        'academic_year' => 1,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'classification' => SubjectEnrolledEnum::INTERNAL->value,
        'grade' => 68,
        'grade_outcome' => 'fail',
        'remarks' => 'Needs retake',
    ]);

    SubjectEnrollment::withoutSchoolScope()->create([
        'enrollment_id' => $enrollmentY1S2->id,
        'student_id' => $student->id,
        'subject_id' => $math101->id,
        'school_id' => $school->id,
        'academic_year' => 1,
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'classification' => SubjectEnrolledEnum::INTERNAL->value,
        'grade' => 86,
        'grade_outcome' => 'pass',
        'remarks' => 'Passed on retake',
    ]);

    // 2nd Year Sem 1: draft grade NOT yet published -> must stay hidden (In Progress)
    SubjectEnrollment::withoutSchoolScope()->create([
        'enrollment_id' => $enrollmentY2S1->id,
        'student_id' => $student->id,
        'subject_id' => $cs201->id,
        'school_id' => $school->id,
        'academic_year' => 2,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'classification' => SubjectEnrolledEnum::INTERNAL->value,
        'grade' => 95,
        'grade_outcome' => 'pass',
    ]);

    $gradeReleases = app(GradeReleaseService::class);
    $gradeReleases->publish($student, '2025 - 2026', 1, $admin);
    $gradeReleases->publish($student, '2025 - 2026', 2, $admin);

    Sanctum::actingAs($user, ['mobile:read']);

    $response = $this->getJson('/api/v1/student/portal')->assertOk();

    $summary = $response->json('data.checklist.summary');
    expect($summary['total_units'])->toBe(12)
        ->and($summary['completed_units'])->toBe(6)
        ->and($summary['in_progress_units'])->toBe(3)
        ->and($summary['remaining_units'])->toBe(3)
        ->and($summary['completed_subjects'])->toBe(2)
        ->and($summary['in_progress_subjects'])->toBe(1)
        ->and($summary['not_completed_subjects'])->toBe(1)
        ->and($summary['overall_gwa'])->toBe('89.00');

    $years = $response->json('data.checklist.years');
    expect($years)->toHaveCount(2)
        ->and($years[0]['label'])->toBe('1st Year')
        ->and($years[0]['semesters'][0]['subjects'])->toHaveCount(2);

    $subjectsY1S1 = collect($years[0]['semesters'][0]['subjects'])->keyBy('code');
    expect($subjectsY1S1['CS-101']['status'])->toBe('Passed')
        ->and($subjectsY1S1['CS-101']['grade'])->toBe('92.00')
        ->and($subjectsY1S1['MATH-101']['status'])->toBe('Passed')
        ->and($subjectsY1S1['MATH-101']['grade'])->toBe('86.00')
        ->and($subjectsY1S1['MATH-101']['retake_count'])->toBe(1)
        ->and($subjectsY1S1['MATH-101']['history'])->toHaveCount(2);

    $subjectsY2S1 = collect($years[1]['semesters'][0]['subjects'])->keyBy('code');
    // Draft grade must remain hidden until published
    expect($subjectsY2S1['CS-201']['status'])->toBe('In Progress')
        ->and($subjectsY2S1['CS-201']['grade'])->toBeNull();

    $subjectsY2S2 = collect($years[1]['semesters'][1]['subjects'])->keyBy('code');
    expect($subjectsY2S2['CS-202']['status'])->toBe('Not Completed')
        ->and($subjectsY2S2['CS-202']['grade'])->toBeNull();
});

it('returns current and previous semester billing terms with fees and installments', function (): void {
    $school = School::query()->firstOrCreate(
        ['code' => 'FIN-MAIN'],
        ['name' => 'KoAkademy Finance Campus', 'is_active' => true],
    );

    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
    ]);

    $course = Course::query()->firstOrCreate(
        ['code' => 'BSIT-FIN'],
        ['title' => 'BS Information Technology', 'department' => 'IT', 'school_id' => $school->id],
    );

    $user = User::factory()->create([
        'email' => 'finance.history@student.koakademy.edu',
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $user->id,
        'student_id' => '20260401',
        'first_name' => 'Liam',
        'last_name' => 'Navarro',
        'birth_date' => '2004-08-12',
        'gender' => 'Male',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'finance.history@student.koakademy.edu',
        'course_id' => $course->id,
        'academic_year' => 2,
    ]);

    StudentTuition::query()->create([
        'student_id' => $student->id,
        'semester' => 2,
        'school_year' => '2025-2026',
        'academic_year' => 1,
        'total_tuition' => 25000,
        'total_lectures' => 21000,
        'total_laboratory' => 2000,
        'total_miscelaneous_fees' => 2000,
        'overall_tuition' => 25000,
        'downpayment' => 10000,
        'paid' => 25000,
        'total_balance' => 0,
        'status' => 'paid',
    ]);

    $currentTuition = StudentTuition::query()->create([
        'student_id' => $student->id,
        'semester' => 1,
        'school_year' => '2026-2027',
        'academic_year' => 2,
        'total_tuition' => 30000,
        'total_lectures' => 25000,
        'total_laboratory' => 3000,
        'total_miscelaneous_fees' => 2000,
        'overall_tuition' => 30000,
        'downpayment' => 10000,
        'paid' => 18000,
        'total_balance' => 12000,
        'status' => 'partial',
    ]);

    StudentTuitionInstallment::query()->create([
        'student_tuition_id' => $currentTuition->id,
        'term' => 'prelim',
        'sequence' => 1,
        'percentage' => 40,
        'amount' => 8000,
        'source' => 'generated',
    ]);
    StudentTuitionInstallment::query()->create([
        'student_tuition_id' => $currentTuition->id,
        'term' => 'finals',
        'sequence' => 2,
        'percentage' => 60,
        'amount' => 12000,
        'source' => 'generated',
    ]);

    Sanctum::actingAs($user, ['mobile:read']);

    $response = $this->getJson('/api/v1/student/portal')->assertOk();
    $terms = $response->json('data.finance.terms');

    expect($terms)->toHaveCount(2)
        ->and($terms[0]['school_year'])->toBe('2026-2027')
        ->and($terms[0]['is_current'])->toBeTrue()
        ->and($terms[0]['tuition_balance'])->toBe('₱12,000.00')
        ->and($terms[0]['installments'])->toHaveCount(2)
        ->and($terms[0]['installments'][0]['paid'])->toBeTrue()
        ->and($terms[0]['installments'][1]['paid'])->toBeFalse()
        ->and($terms[1]['school_year'])->toBe('2025-2026')
        ->and($terms[1]['status'])->toBe('Settled')
        ->and($terms[1]['tuition_balance'])->toBe('₱0.00');
});

it('computes server term_gwa using unit-weighted sum(grade * units) / total graded units and excludes exempted subjects', function (): void {
    $school = School::query()->firstOrCreate(
        ['code' => 'GWA-TERM'],
        ['name' => 'KoAkademy GWA Campus', 'is_active' => true],
    );

    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
        'more_configs' => [
            'grade_release' => [
                'require_publish' => false,
                'require_clearance' => false,
            ],
        ],
    ]);

    app(App\Services\GradingSystemService::class)->publishForSchool($school, [
        ...App\Services\GradingSystemService::defaults(),
        'excluded_keywords' => ['NSTP'],
    ]);

    $course = Course::query()->firstOrCreate(
        ['code' => 'BSCS-GWA'],
        ['title' => 'BS Computer Science', 'department' => 'CS', 'school_id' => $school->id],
    );

    $user = User::factory()->create([
        'email' => 'gwa.student@student.koakademy.edu',
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $user->id,
        'student_id' => '20268888',
        'first_name' => 'Marco',
        'last_name' => 'Reyes',
        'birth_date' => '2004-03-10',
        'gender' => 'Male',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'gwa.student@student.koakademy.edu',
        'course_id' => $course->id,
        'academic_year' => 1,
    ]);

    $subj1 = Subject::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'classification' => SubjectEnrolledEnum::INTERNAL,
        'code' => 'CS-101',
        'title' => 'Programming 1',
        'units' => 3,
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 1,
        'semester' => 1,
    ]);
    $subj2 = Subject::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'classification' => SubjectEnrolledEnum::INTERNAL,
        'code' => 'MATH-101',
        'title' => 'Calculus 1',
        'units' => 5,
        'lecture' => 5,
        'laboratory' => 0,
        'academic_year' => 1,
        'semester' => 1,
    ]);
    $nstp = Subject::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'classification' => SubjectEnrolledEnum::INTERNAL,
        'code' => 'NSTP-1',
        'title' => 'Civic Welfare Training',
        'units' => 3,
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $school->id,
    ]);

    $studentEnrollment = StudentEnrollment::factory()->create([
        'student_id' => (string) $student->id,
        'school_id' => $school->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 1,
    ]);

    foreach ([[$subj1, 90.0], [$subj2, 82.0], [$nstp, 100.0]] as [$subj, $avg]) {
        $class = Classes::query()->create([
            'subject_code' => $subj->code,
            'section' => 'CS-1A',
            'school_year' => '2026 - 2027',
            'semester' => 1,
            'academic_year' => '1',
            'school_id' => $school->id,
            'subject_id' => $subj->id,
        ]);

        ClassEnrollment::query()->create([
            'class_id' => $class->id,
            'student_id' => $student->id,
            'status' => true,
            'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
            'total_average' => $avg,
            'school_id' => $school->id,
        ]);

        SubjectEnrollment::withoutSchoolScope()->create([
            'enrollment_id' => $studentEnrollment->id,
            'student_id' => $student->id,
            'subject_id' => $subj->id,
            'class_id' => $class->id,
            'school_id' => $school->id,
            'academic_year' => 1,
            'school_year' => '2026 - 2027',
            'semester' => 1,
            'classification' => SubjectEnrolledEnum::INTERNAL->value,
            'grade' => $avg,
            'grade_outcome' => 'pass',
        ]);
    }

    app(GradeReleaseService::class)->publish($student, '2026 - 2027', 1, $admin);

    Sanctum::actingAs($user, ['mobile:read']);

    // Expected: (90 * 3 + 82 * 5) / (3 + 5) = (270 + 410) / 8 = 680 / 8 = 85.00 (NSTP excluded!)
    $response = $this->getJson('/api/v1/student/portal')->assertOk();
    $coursesByCode = collect($response->json('data.courses'))->keyBy('code');

    expect($response->json('data.term_gwa'))->toBe('85.00')
        ->and($response->json('data.term_graded_units'))->toBe(8)
        ->and($response->json('data.checklist.summary.overall_gwa'))->toBe('85.00')
        ->and($response->json('data.checklist.years.0.semesters.0.gwa'))->toBe('85.00')
        ->and($coursesByCode['CS-101']['excluded_from_gwa'])->toBeFalse()
        ->and($coursesByCode['MATH-101']['excluded_from_gwa'])->toBeFalse()
        ->and($coursesByCode['NSTP-1']['excluded_from_gwa'])->toBeTrue();
});

it('exposes additional fees, partial installment progress, downpayment, finance review flag, grade clearance, payment allocations, and structured active holds', function (): void {
    $school = School::query()->firstOrCreate(
        ['code' => 'FIN-MAIN'],
        ['name' => 'KoAkademy Finance Campus', 'is_active' => true],
    );

    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
    ]);

    $course = Course::query()->firstOrCreate(
        ['code' => 'BSBA'],
        ['title' => 'BS Business Administration', 'department' => 'Business', 'school_id' => $school->id],
    );

    $user = User::factory()->create([
        'email' => 'finance.detail@student.koakademy.edu',
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $user->id,
        'student_id' => '20260410',
        'first_name' => 'Clara',
        'last_name' => 'Mendoza',
        'birth_date' => '2005-07-04',
        'gender' => 'Female',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'finance.detail@student.koakademy.edu',
        'course_id' => $course->id,
        'academic_year' => 2,
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => (string) $student->id,
        'school_id' => $school->id,
        'course_id' => $course->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'academic_year' => 2,
    ]);

    AdditionalFee::query()->create([
        'enrollment_id' => $enrollment->id,
        'fee_name' => 'Energy & Wi-Fi Fee',
        'amount' => 1500.00,
        'is_separate_transaction' => false,
    ]);
    AdditionalFee::query()->create([
        'enrollment_id' => $enrollment->id,
        'fee_name' => 'Grad Toga Deposit (Separate)',
        'amount' => 800.00,
        'is_separate_transaction' => true,
    ]);

    $tuition = StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'semester' => 1,
        'school_year' => '2026-2027',
        'academic_year' => 2,
        'total_tuition' => 29500,
        'total_lectures' => 24000,
        'total_laboratory' => 2000,
        'total_miscelaneous_fees' => 2000,
        'overall_tuition' => 29500,
        'downpayment' => 10000,
        'paid' => 18500,
        'total_balance' => 11000,
        'status' => 'partial',
        'needs_finance_review' => true,
    ]);

    StudentTuitionInstallment::query()->create([
        'student_tuition_id' => $tuition->id,
        'term' => 'prelim',
        'sequence' => 1,
        'percentage' => 33.33,
        'amount' => 6500,
        'source' => 'generated',
    ]);
    StudentTuitionInstallment::query()->create([
        'student_tuition_id' => $tuition->id,
        'term' => 'midterm',
        'sequence' => 2,
        'percentage' => 33.33,
        'amount' => 6500,
        'source' => 'generated',
    ]);
    StudentTuitionInstallment::query()->create([
        'student_tuition_id' => $tuition->id,
        'term' => 'finals',
        'sequence' => 3,
        'percentage' => 33.34,
        'amount' => 6500,
        'source' => 'generated',
    ]);

    GradeReleaseClearance::query()->create([
        'student_id' => $student->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'is_cleared' => true,
        'remarks' => 'Cleared by Finance Office',
        'cleared_at' => now(),
    ]);

    $tx = Transaction::query()->create([
        'description' => 'Enrollment & Prelim payment',
        'payment_method' => 'Bank Transfer',
        'status' => 'paid',
        'transaction_date' => now(),
        'settlements' => ['tuition_fee' => 18500.00],
        'invoicenumber' => 'OR-2026-0901',
    ]);
    $stx = StudentTransaction::query()->create([
        'student_id' => $student->id,
        'transaction_id' => $tx->id,
        'amount' => 18500.00,
        'status' => 'paid',
    ]);
    PaymentAllocation::query()->create([
        'transaction_id' => $tx->id,
        'student_transaction_id' => $stx->id,
        'student_id' => $student->id,
        'student_enrollment_id' => $enrollment->id,
        'student_tuition_id' => $tuition->id,
        'charge_category' => 'downpayment',
        'target_type' => 'tuition',
        'amount' => 10000.00,
        'notes' => 'Enrollment downpayment',
    ]);
    PaymentAllocation::query()->create([
        'transaction_id' => $tx->id,
        'student_transaction_id' => $stx->id,
        'student_id' => $student->id,
        'student_enrollment_id' => $enrollment->id,
        'student_tuition_id' => $tuition->id,
        'charge_category' => 'prelim_installment',
        'target_type' => 'installment',
        'amount' => 8500.00,
        'notes' => 'Covers prelim + partial midterm',
    ]);

    StudentHold::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'office' => 'accounting',
        'hold_type' => 'balance',
        'severity' => 'blocking',
        'title' => 'Midterm Clearance Hold',
        'reason' => 'Settle remaining midterm balance before finals',
        'blocks_enrollment' => true,
        'blocks_grade_release' => true,
        'status' => 'active',
        'placed_at' => now(),
    ]);

    Sanctum::actingAs($user, ['mobile:read']);

    $response = $this->getJson('/api/v1/student/portal')->assertOk();

    // Additional fee (non-separate) included; separate transaction fee excluded.
    $feeLabels = collect($response->json('data.finance.fees'))->pluck('label')->all();
    expect($feeLabels)->toContain('Energy & Wi-Fi Fee')
        ->and($feeLabels)->not->toContain('Grad Toga Deposit (Separate)');

    // Top-level finance metadata
    expect((float) $response->json('data.finance.downpayment'))->toBe(10000.0)
        ->and($response->json('data.finance.needs_finance_review'))->toBeTrue()
        ->and($response->json('data.finance.grade_clearance.cleared'))->toBeTrue()
        ->and($response->json('data.finance.grade_clearance.remarks'))->toBe('Cleared by Finance Office');

    // Term installments keep 3-element array and expose partial progress:
    // paid=18500 - downpayment=10000 => 8500 towards installments => Prelim 6500 paid (0 left), Midterm 2000 paid (4500 left), Finals 0 paid (6500 left).
    $term = $response->json('data.finance.terms.0');
    expect($term['needs_finance_review'])->toBeTrue()
        ->and((float) $term['downpayment'])->toBe(10000.0)
        ->and($term['grade_clearance']['cleared'])->toBeTrue()
        ->and($term['installments'])->toHaveCount(3)
        ->and($term['installments'][0]['paid'])->toBeTrue()
        ->and((float) $term['installments'][0]['paid_amount'])->toBe(6500.0)
        ->and((float) $term['installments'][0]['remaining_amount'])->toBe(0.0)
        ->and($term['installments'][1]['paid'])->toBeFalse()
        ->and((float) $term['installments'][1]['paid_amount'])->toBe(2000.0)
        ->and((float) $term['installments'][1]['remaining_amount'])->toBe(4500.0)
        ->and($term['installments'][2]['paid'])->toBeFalse()
        ->and((float) $term['installments'][2]['paid_amount'])->toBe(0.0)
        ->and((float) $term['installments'][2]['remaining_amount'])->toBe(6500.0);

    // Payment allocations exposed
    $payment = collect($response->json('data.finance.payments'))->firstWhere('reference', 'OR-2026-0901');
    expect($payment)->not->toBeNull()
        ->and($payment['allocations'])->toHaveCount(2)
        ->and($payment['allocations'][0]['label'])->toBe('Downpayment')
        ->and($payment['allocations'][0]['amount'])->toBe('₱10,000.00')
        ->and($payment['allocations'][1]['label'])->toBe('Prelim installment')
        ->and($payment['allocations'][1]['notes'])->toBe('Covers prelim + partial midterm');

    // Structured active holds exposed alongside hold_note
    $holds = $response->json('data.active_holds');
    expect($holds)->toHaveCount(1)
        ->and($holds[0]['office'])->toBe('accounting')
        ->and($holds[0]['office_label'])->toBe('Accounting & Finance')
        ->and($holds[0]['title'])->toBe('Midterm Clearance Hold')
        ->and($holds[0]['severity'])->toBe('blocking')
        ->and($holds[0]['blocks_enrollment'])->toBeTrue()
        ->and($holds[0]['blocks_grade_release'])->toBeTrue();
});

it('blocks cross-school unclaimed student lookup and binds same-school unclaimed student by user_id', function (): void {
    $schoolA = School::factory()->create(['code' => 'SCHA', 'name' => 'School A', 'is_active' => true]);
    $schoolB = School::factory()->create(['code' => 'SCHB', 'name' => 'School B', 'is_active' => true]);

    $victimInSchoolB = Student::withoutSchoolScope()->create([
        'school_id' => $schoolB->id,
        'institution_id' => $schoolB->id,
        'user_id' => null,
        'student_id' => '20268801',
        'first_name' => 'SchoolB',
        'last_name' => 'Student',
        'birth_date' => '2004-06-10',
        'gender' => 'female',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'shared.crossschool@student.koakademy.edu',
        'academic_year' => 2,
    ]);

    $userInSchoolA = User::factory()->create([
        'email' => 'shared.crossschool@student.koakademy.edu',
        'role' => UserRole::Student,
        'school_id' => $schoolA->id,
    ]);

    Sanctum::actingAs($userInSchoolA, ['mobile:read']);

    // Cross-school unclaimed student must not be exposed
    $this->getJson('/api/v1/student/portal')->assertNotFound();
    expect($victimInSchoolB->fresh()?->user_id)->toBeNull();

    // Same-school unclaimed student resolves and permanently binds user_id
    $sameSchoolUser = User::factory()->create([
        'email' => 'same.school.bind@student.koakademy.edu',
        'role' => UserRole::Student,
        'school_id' => $schoolA->id,
    ]);
    $sameSchoolStudent = Student::withoutSchoolScope()->create([
        'school_id' => $schoolA->id,
        'institution_id' => $schoolA->id,
        'user_id' => null,
        'student_id' => '20268802',
        'first_name' => 'SameSchool',
        'last_name' => 'Student',
        'birth_date' => '2004-06-11',
        'gender' => 'male',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'same.school.bind@student.koakademy.edu',
        'academic_year' => 2,
    ]);

    Sanctum::actingAs($sameSchoolUser, ['mobile:read']);
    $this->getJson('/api/v1/student/portal')
        ->assertOk()
        ->assertJsonPath('data.student.student_id', '20268802');

    expect($sameSchoolStudent->fresh()?->user_id)->toBe($sameSchoolUser->id);
});

it('batches attendance and tuition installment queries and exposes student avatar_url', function (): void {
    $school = School::factory()->create(['code' => 'PERF', 'name' => 'Perf Campus', 'is_active' => true]);
    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
    ]);
    $course = Course::query()->firstOrCreate(
        ['code' => 'BSCS-PERF'],
        ['title' => 'BS Computer Science', 'department' => 'CS', 'school_id' => $school->id],
    );

    $user = User::factory()->create([
        'email' => 'perf.student@student.koakademy.edu',
        'role' => UserRole::Student,
        'school_id' => $school->id,
        'avatar_url' => 'https://cdn.koakademy.edu/avatars/perf.jpg',
    ]);
    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $user->id,
        'student_id' => '20267701',
        'first_name' => 'Perf',
        'last_name' => 'Student',
        'birth_date' => '2004-02-02',
        'gender' => 'female',
        'status' => StudentStatus::Enrolled->value,
        'email' => $user->email,
        'course_id' => $course->id,
        'academic_year' => 2,
    ]);

    for ($i = 1; $i <= 6; $i++) {
        $subject = Subject::withoutSchoolScope()->create([
            'code' => "CS-30{$i}",
            'course_id' => $course->id,
            'school_id' => $school->id,
            'classification' => SubjectEnrolledEnum::INTERNAL,
            'title' => "Computer Science {$i}",
            'units' => 3,
            'lecture' => 3,
            'laboratory' => 0,
            'academic_year' => 2,
            'semester' => 1,
        ]);
        $class = Classes::query()->create([
            'subject_code' => $subject->code,
            'section' => 'CS-2A',
            'school_year' => '2026-2027',
            'semester' => 1,
            'academic_year' => '2',
            'school_id' => $school->id,
            'subject_id' => $subject->id,
        ]);
        $enrollment = ClassEnrollment::query()->create([
            'class_id' => $class->id,
            'student_id' => $student->id,
            'status' => true,
            'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
            'school_id' => $school->id,
        ]);
        $session = ClassAttendanceSession::query()->create([
            'class_id' => $class->id,
            'session_date' => "2026-08-1{$i}",
        ]);
        ClassAttendanceRecord::query()->create([
            'class_attendance_session_id' => $session->id,
            'class_enrollment_id' => $enrollment->id,
            'class_id' => $class->id,
            'student_id' => $student->id,
            'status' => $i % 2 === 0 ? AttendanceStatus::Present : AttendanceStatus::Absent,
        ]);
    }

    foreach ([1, 2] as $sem) {
        $t = StudentTuition::query()->create([
            'student_id' => $student->id,
            'semester' => $sem,
            'school_year' => '2026-2027',
            'academic_year' => 2,
            'total_tuition' => 20000,
            'overall_tuition' => 20000,
            'downpayment' => 5000,
            'paid' => 5000,
            'total_balance' => 15000,
            'status' => 'partial',
        ]);
        StudentTuitionInstallment::query()->create([
            'student_tuition_id' => $t->id,
            'term' => 'prelim',
            'sequence' => 1,
            'percentage' => 50,
            'amount' => 7500,
            'source' => 'generated',
        ]);
    }

    Sanctum::actingAs($user, ['mobile:read']);

    $attendanceQueries = 0;
    $installmentQueries = 0;
    DB::listen(static function ($query) use (&$attendanceQueries, &$installmentQueries): void {
        $sql = mb_strtolower($query->sql);
        if (str_contains($sql, 'sqlite_master') || str_contains($sql, 'pragma') || str_contains($sql, 'information_schema')) {
            return;
        }
        if (str_contains($sql, 'class_attendance_records')) {
            $attendanceQueries++;
        }
        if (str_contains($sql, 'student_tuition_installments')) {
            $installmentQueries++;
        }
    });

    $response = $this->getJson('/api/v1/student/portal')
        ->assertOk()
        ->assertJsonPath('data.student.avatar_url', 'https://cdn.koakademy.edu/avatars/perf.jpg');

    expect($response->json('data.courses'))->toHaveCount(6)
        ->and($attendanceQueries)->toBeLessThanOrEqual(1)
        ->and($installmentQueries)->toBeLessThanOrEqual(2);
});
