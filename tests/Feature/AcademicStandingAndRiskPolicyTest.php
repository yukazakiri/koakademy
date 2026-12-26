<?php

declare(strict_types=1);

use App\Enums\AttendanceStatus;
use App\Features\Toggles\FacultyAtRiskAlerts;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassAttendanceSession;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Faculty;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStandingPolicyService;
use App\Services\TenantContext;
use Laravel\Pennant\Feature;

it('suppresses authoritative standing and honors labels when no institutional standing policy is configured', function (): void {
    $school = School::factory()->create(['metadata' => []]);
    $service = app(AcademicStandingPolicyService::class);

    $result = $service->evaluateStanding(
        school: $school,
        gradingConfig: ['direction' => 'higher_is_better'],
        cumulativeGwa: 3.9,
        progressPercentage: 95.0,
        failedSubjectsCount: 4,
        deficienciesCount: 1,
    );

    expect($result['academic_standing'])->toBe('Not Configured')
        ->and($result['standing_policy_configured'])->toBeFalse()
        ->and($result['standing_is_official'])->toBeFalse()
        ->and($result['standing_indicator'])->toBeNull()
        ->and($result['standing_explanation'])->toContain('suppressed');
});

it('evaluates alternative standing thresholds, 0-4 higher-is-better GPA scales, lower-is-better scales, and policy direction mismatches', function (): void {
    $service = app(AcademicStandingPolicyService::class);

    // 0-4 higher-is-better GPA school (cannot meet legacy hardcoded 90.0 threshold)
    $gpaSchool = School::factory()->create([
        'metadata' => [
            'academic_standing_policy' => [
                'version' => '2026.2',
                'probation_failed_subjects' => 2,
                'warning_failed_subjects' => 1,
                'graduating_progress_percentage' => 90.0,
                'graduating_max_deficiencies' => 2,
                'honors_gwa_threshold' => 3.5,
                'honors_scale_direction' => 'higher_is_better',
                'honors_max_failed_subjects' => 0,
            ],
        ],
    ]);

    $honors = $service->evaluateStanding($gpaSchool, ['direction' => 'higher_is_better'], 3.75, 50.0, 0, 10);
    expect($honors['standing_indicator'])->toBe('honors_candidate')
        ->and($honors['standing_policy_version'])->toBe('2026.2')
        ->and($honors['standing_is_official'])->toBeFalse()
        ->and($honors['standing_explanation'])->toContain('3.50');

    // Custom probation threshold (2 failed subjects)
    $probation = $service->evaluateStanding($gpaSchool, ['direction' => 'higher_is_better'], 2.1, 40.0, 2, 5);
    expect($probation['standing_indicator'])->toBe('probation')
        ->and($probation['standing_explanation'])->toContain('threshold (2)');

    // Policy direction mismatch suppresses honors instead of misapplying the wrong scale direction
    $mismatch = $service->evaluateStanding($gpaSchool, ['direction' => 'lower_is_better'], 1.25, 50.0, 0, 10);
    expect($mismatch['standing_indicator'])->toBe('good_standing');

    // Lower-is-better scale (1.0-5.0)
    $phSchool = School::factory()->create([
        'metadata' => [
            'academic_standing_policy' => [
                'version' => '1.1',
                'honors_gwa_threshold' => 1.5,
                'honors_scale_direction' => 'lower_is_better',
                'honors_max_failed_subjects' => 0,
            ],
        ],
    ]);
    $phHonors = $service->evaluateStanding($phSchool, ['direction' => 'lower_is_better'], 1.40, 60.0, 0, 5);
    expect($phHonors['standing_indicator'])->toBe('honors_candidate')
        ->and($phHonors['standing_policy_version'])->toBe('1.1');
});

it('applies school-defined attendance risk thresholds in FacultyAtRiskController and exposes policy source metadata', function (): void {
    $school = School::factory()->create([
        'metadata' => [
            'at_risk_alert_policy' => [
                'version' => '2026.1',
                'attendance_enabled' => true,
                'absence_medium_threshold' => 4,
                'absence_high_threshold' => 6,
                'late_medium_threshold' => 5,
            ],
        ],
    ]);
    app(TenantContext::class)->setCurrentSchool($school);
    App\Models\GeneralSetting::factory()->create([
        'is_setup' => true,
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-30',
        'semester' => 1,
    ]);

    $facultyUser = User::factory()->create([
        'role' => App\Enums\UserRole::Instructor,
        'school_id' => $school->id,
        'email' => 'policy-faculty@example.edu',
        'faculty_id_number' => 'FAC-POL01',
    ]);
    $faculty = Faculty::query()->create([
        'id' => (string) Illuminate\Support\Str::uuid(),
        'first_name' => 'Policy',
        'last_name' => 'Faculty',
        'email' => 'policy-faculty@example.edu',
        'password' => bcrypt('password'),
        'status' => 'active',
        'faculty_id_number' => $facultyUser->faculty_id_number,
        'school_id' => $school->id,
    ]);
    $class = Classes::query()->create([
        'subject_code' => 'CS201',
        'section' => 'A',
        'faculty_id' => $faculty->id,
        'school_year' => '2025-2026',
        'semester' => 1,
        'maximum_slots' => 40,
        'school_id' => $school->id,
    ]);
    $student = Student::factory()->create(['school_id' => $school->id]);
    $enrollment = ClassEnrollment::query()->create([
        'class_id' => $class->id,
        'student_id' => $student->id,
        'status' => true,
        'prelim_grade' => 88,
        'midterm_grade' => 90,
        'school_id' => $school->id,
    ]);

    foreach (['2025-09-01', '2025-09-03', '2025-09-05'] as $date) {
        $session = ClassAttendanceSession::query()->create([
            'class_id' => $class->id,
            'session_date' => $date,
            'taken_by' => $faculty->id,
        ]);
        ClassAttendanceRecord::query()->create([
            'class_attendance_session_id' => $session->id,
            'class_enrollment_id' => $enrollment->id,
            'class_id' => $class->id,
            'student_id' => $student->id,
            'status' => AttendanceStatus::Absent,
        ]);
    }

    Feature::for($facultyUser)->activate(FacultyAtRiskAlerts::class);

    // 3 absences is BELOW the school's custom medium threshold (4) -> no alert
    $this->actingAs($facultyUser)
        ->get('/faculty/at-risk-alerts')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('summary.total_alerts', 0)
            ->where('criteria.source', 'school_policy')
            ->where('criteria.absence_medium_threshold', 4)
        );

    // 4th absence crosses threshold (4) -> medium risk flagged with school_policy source
    $session4 = ClassAttendanceSession::query()->create([
        'class_id' => $class->id,
        'session_date' => '2025-09-08',
        'taken_by' => $faculty->id,
    ]);
    ClassAttendanceRecord::query()->create([
        'class_attendance_session_id' => $session4->id,
        'class_enrollment_id' => $enrollment->id,
        'class_id' => $class->id,
        'student_id' => $student->id,
        'status' => AttendanceStatus::Absent,
    ]);

    $this->actingAs($facultyUser)
        ->get('/faculty/at-risk-alerts')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('summary.total_alerts', 1)
            ->where('alerts.0.risk_level', 'medium')
            ->where('alerts.0.criteria_source', 'school_policy')
            ->where('alerts.0.is_official_determination', false)
        );
});
