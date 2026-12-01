<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\SubjectEnrolledEnum;
use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('returns real enrolled courses, schedule sessions, and tuition data for an authenticated student', function (): void {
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

    ClassEnrollment::query()->create([
        'class_id' => $class->id,
        'student_id' => $student->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
        'midterm_grade' => 1.50,
        'finals_grade' => 1.25,
        'total_average' => 1.25,
        'school_id' => $school->id,
    ]);

    StudentTuition::query()->create([
        'student_id' => $student->id,
        'semester' => 1,
        'school_year' => '2026-2027',
        'academic_year' => 2,
        'total_tuition' => 28000,
        'total_lectures' => 24000,
        'total_laboratory' => 2000,
        'total_miscelaneous_fees' => 2000,
        'overall_tuition' => 28000,
        'paid' => 15000,
        'total_balance' => 13000,
        'status' => 'partial',
    ]);

    Sanctum::actingAs($user, ['mobile:read']);

    $response = $this->getJson('/api/v1/student/portal');

    $response->assertOk()
        ->assertJson([
            'data' => [
                'student' => [
                    'student_id' => '20260099',
                    'full_name' => 'Santos, Elena Reyes',
                ],
                'finance' => [
                    'tuition_total' => 28000,
                    'tuition_balance' => '₱13,000.00',
                ],
            ],
        ]);

    expect($response->json('data.courses'))->toHaveCount(1)
        ->and($response->json('data.courses.0.code'))->toBe('IT-201')
        ->and($response->json('data.courses.0.sessions.0.day'))->toBe('Mon');
});

it('rejects non-student users on the student portal endpoint', function (): void {
    $facultyUser = User::factory()->create([
        'role' => UserRole::Professor,
    ]);

    Sanctum::actingAs($facultyUser, ['mobile:read']);

    $this->getJson('/api/v1/student/portal')->assertForbidden();
});
