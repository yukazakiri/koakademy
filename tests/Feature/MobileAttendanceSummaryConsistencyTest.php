<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassAttendanceSession;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Str;

it('keeps attendance session summary consistent on mobile updates and rejects cross-class enrollment IDs atomically', function (): void {
    $school = School::factory()->create();
    $facultyUser = User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $school->id,
        'email' => 'mob-att@example.edu',
        'faculty_id_number' => 'FAC-MA1',
    ]);
    $faculty = Faculty::query()->create([
        'id' => (string) Str::uuid(),
        'first_name' => 'Prof',
        'last_name' => 'Mobile',
        'email' => 'mob-att@example.edu',
        'password' => bcrypt('secret'),
        'status' => 'active',
        'faculty_id_number' => 'FAC-MA1',
        'school_id' => $school->id,
    ]);
    $classA = Classes::query()->create([
        'subject_code' => 'CS110',
        'section' => 'A',
        'faculty_id' => $faculty->id,
        'school_year' => '2025-2026',
        'semester' => 1,
        'maximum_slots' => 40,
        'school_id' => $school->id,
    ]);
    $classB = Classes::query()->create([
        'subject_code' => 'CS120',
        'section' => 'B',
        'faculty_id' => $faculty->id,
        'school_year' => '2025-2026',
        'semester' => 1,
        'maximum_slots' => 40,
        'school_id' => $school->id,
    ]);

    $s1 = Student::factory()->create(['school_id' => $school->id]);
    $s2 = Student::factory()->create(['school_id' => $school->id]);
    $e1 = ClassEnrollment::query()->create(['class_id' => $classA->id, 'student_id' => $s1->id, 'status' => true, 'school_id' => $school->id]);
    $e2 = ClassEnrollment::query()->create(['class_id' => $classA->id, 'student_id' => $s2->id, 'status' => true, 'school_id' => $school->id]);
    $otherEnrollment = ClassEnrollment::query()->create(['class_id' => $classB->id, 'student_id' => $s1->id, 'status' => true, 'school_id' => $school->id]);

    $session = ClassAttendanceSession::query()->create([
        'class_id' => $classA->id,
        'session_date' => '2025-09-10',
        'taken_by' => $faculty->id,
        'summary' => ['present' => 99, 'late' => 0, 'absent' => 0, 'excused' => 0, 'total' => 99],
    ]);

    // Mixed valid + cross-class batch must be rejected with 422 without saving partial records
    $this->actingAs($facultyUser, 'sanctum')
        ->postJson("/api/faculty/classes/{$classA->id}/attendance/sessions/{$session->id}/records", [
            'records' => [
                ['enrollment_id' => $e1->id, 'status' => 'present'],
                ['enrollment_id' => $otherEnrollment->id, 'status' => 'absent'],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'INVALID_CLASS_ENROLLMENT');

    expect(ClassAttendanceRecord::query()->where('class_attendance_session_id', $session->id)->count())->toBe(0);

    // Valid batch atomically saves records and recomputes summary from current records
    $this->actingAs($facultyUser, 'sanctum')
        ->postJson("/api/faculty/classes/{$classA->id}/attendance/sessions/{$session->id}/records", [
            'records' => [
                ['enrollment_id' => $e1->id, 'status' => 'present'],
                ['enrollment_id' => $e2->id, 'status' => 'absent'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('summary.present', 1)
        ->assertJsonPath('summary.absent', 1)
        ->assertJsonPath('summary.total', 2);

    expect($session->fresh()->summary)->toMatchArray([
        'present' => 1,
        'late' => 0,
        'absent' => 1,
        'excused' => 0,
        'total' => 2,
    ]);
});
