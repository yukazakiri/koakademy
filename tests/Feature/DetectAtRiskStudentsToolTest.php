<?php

declare(strict_types=1);

use App\Ai\Tools\DetectAtRiskStudentsTool;
use App\Enums\UserRole;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassAttendanceSession;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\Faculty;
use App\Models\Student;
use App\Models\User;
use Laravel\Ai\Tools\Request;

it('reports unavailable signals honestly and never treats missing data as a negative finding', function (): void {
    $faculty = Faculty::factory()->create();
    $facultyUser = User::factory()->create(['role' => UserRole::Professor, 'record_id' => $faculty->id]);
    $class = Classes::factory()->create(['faculty_id' => $faculty->id]);
    $student = Student::factory()->create();
    $class->class_enrollments()->create(['student_id' => $student->id, 'grade_outcome' => null]);

    $this->actingAs($facultyUser);
    $result = json_decode((string) (new DetectAtRiskStudentsTool)->handle(new Request([
        'class_id' => $class->id,
    ])), true);

    expect($result['at_risk_count'])->toBe(0)
        ->and($result['students'])->toBe([])
        ->and($result['signals_evaluated'])->toBe([])
        ->and(collect($result['signals_unavailable'])->pluck('signal')->all())
        ->toContain('grade_trends', 'attendance', 'submissions', 'current_grade_outcome')
        ->and($result['data_availability'])->toBe([
            'attendance_sessions' => 0,
            'submission_records' => 0,
            'graded_enrollments' => 0,
        ]);
});

it('honors absence_threshold and distinguishes observed signals from missing signals per student', function (): void {
    $faculty = Faculty::factory()->create();
    $facultyUser = User::factory()->create(['role' => UserRole::Professor, 'record_id' => $faculty->id]);
    $class = Classes::factory()->create(['faculty_id' => $faculty->id]);
    $student = Student::factory()->create(['first_name' => 'Elena', 'last_name' => 'Cruz']);
    $enrollment = $class->class_enrollments()->create(['student_id' => $student->id, 'grade_outcome' => null]);

    for ($i = 1; $i <= 3; $i++) {
        $session = ClassAttendanceSession::query()->create([
            'class_id' => $class->id,
            'session_date' => now()->subDays($i)->toDateString(),
            'topic' => "Session {$i}",
        ]);
        ClassAttendanceRecord::query()->create([
            'class_attendance_session_id' => $session->id,
            'class_enrollment_id' => $enrollment->id,
            'class_id' => $class->id,
            'student_id' => $student->id,
            'status' => 'absent',
        ]);
    }

    $this->actingAs($facultyUser);
    $tool = new DetectAtRiskStudentsTool;

    // With threshold 2: 3 absences flags the student.
    $flagged = json_decode((string) $tool->handle(new Request([
        'class_id' => $class->id,
        'absence_threshold' => 2,
    ])), true);

    expect($flagged['at_risk_count'])->toBe(1)
        ->and($flagged['rules_applied']['absence_threshold'])->toBe(2)
        ->and($flagged['signals_evaluated'])->toBe(['attendance'])
        ->and(collect($flagged['signals_unavailable'])->pluck('signal')->all())
        ->toContain('grade_trends', 'submissions', 'current_grade_outcome')
        ->and($flagged['students'][0]['absences'])->toBe(3)
        ->and($flagged['students'][0]['missing_submissions'])->toBeNull()
        ->and($flagged['students'][0]['grade_outcome'])->toBeNull()
        ->and($flagged['students'][0]['missing_signals'])->toBe(['submissions', 'current_grade_outcome']);

    // Raising threshold to 4: same 3 absences no longer flags the student.
    $unflagged = json_decode((string) $tool->handle(new Request([
        'class_id' => $class->id,
        'absence_threshold' => 4,
    ])), true);

    expect($unflagged['at_risk_count'])->toBe(0)
        ->and($unflagged['rules_applied']['absence_threshold'])->toBe(4)
        ->and($unflagged['students'])->toBe([]);
});

it('evaluates recorded submissions and failing grade outcomes while denying non-owner faculty', function (): void {
    $owner = Faculty::factory()->create();
    $ownerUser = User::factory()->create(['role' => UserRole::Professor, 'record_id' => $owner->id]);
    $otherFaculty = Faculty::factory()->create();
    $otherUser = User::factory()->create(['role' => UserRole::Professor, 'record_id' => $otherFaculty->id]);

    $class = Classes::factory()->create(['faculty_id' => $owner->id]);
    $student = Student::factory()->create(['first_name' => 'Miguel', 'last_name' => 'Santos']);
    $class->class_enrollments()->create(['student_id' => $student->id, 'grade_outcome' => 'fail']);

    $post = ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Lab 1',
        'content' => 'Submit your lab report.',
        'type' => 'assignment',
    ]);
    ClassPostSubmission::query()->create([
        'class_post_id' => $post->id,
        'student_id' => $student->id,
        'status' => 'missing',
    ]);

    // Non-owner faculty is denied.
    $this->actingAs($otherUser);
    $denied = json_decode((string) (new DetectAtRiskStudentsTool)->handle(new Request([
        'class_id' => $class->id,
    ])), true);
    expect($denied['denied'])->toBeTrue();

    // Owner faculty gets accurate observed signals.
    $this->actingAs($ownerUser);
    $result = json_decode((string) (new DetectAtRiskStudentsTool)->handle(new Request([
        'class_id' => $class->id,
    ])), true);

    expect($result['at_risk_count'])->toBe(1)
        ->and($result['signals_evaluated'])->toBe(['submissions', 'current_grade_outcome'])
        ->and($result['students'][0]['missing_submissions'])->toBe(1)
        ->and($result['students'][0]['grade_outcome'])->toBe('fail')
        ->and($result['students'][0]['absences'])->toBeNull()
        ->and($result['students'][0]['missing_signals'])->toBe(['attendance']);
});
