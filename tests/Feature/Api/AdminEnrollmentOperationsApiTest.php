<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    $this->school = School::factory()->create(['is_active' => true]);
    $this->course = Course::factory()->create([
        'school_id' => $this->school->id,
        'code' => 'BSCS',
        'title' => 'BS Computer Science',
        'lec_per_unit' => 500,
        'lab_per_unit' => 1000,
    ]);
    $this->altCourse = Course::factory()->create([
        'school_id' => $this->school->id,
        'code' => 'BSIT',
        'title' => 'BS Information Technology',
        'lec_per_unit' => 500,
        'lab_per_unit' => 1000,
    ]);

    GeneralSetting::query()->create([
        'site_name' => 'KoAkademy',
        'semester' => 1,
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-31',
    ]);

    $superAdminRole = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);
    $this->admin->assignRole($superAdminRole);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'academic_year' => 1,
        'status' => StudentStatus::Enrolled->value,
    ]);

    $this->sub1 = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->course->id,
        'code' => 'CS101',
        'title' => 'Intro to Computing',
        'academic_year' => 1,
        'semester' => 1,
        'lecture' => 3,
        'laboratory' => 0,
    ]);
    $this->sub2 = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->course->id,
        'code' => 'CS102',
        'title' => 'Programming Fundamentals',
        'academic_year' => 1,
        'semester' => 1,
        'lecture' => 3,
        'laboratory' => 1,
    ]);

    $this->classA = Classes::query()->create([
        'school_id' => $this->school->id,
        'subject_code' => $this->sub1->code,
        'subject_ids' => [$this->sub1->id],
        'course_codes' => [$this->course->id],
        'section' => 'BSCS-1A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 35,
    ]);
    $this->classB = Classes::query()->create([
        'school_id' => $this->school->id,
        'subject_code' => $this->sub1->code,
        'subject_ids' => [$this->sub1->id],
        'course_codes' => [$this->course->id],
        'section' => 'BSCS-1B',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 35,
    ]);
});

it('configures enrollment period windows via Sanctum API', function (): void {
    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/enrollments/period')
        ->assertSuccessful()
        ->assertJsonStructure(['data' => ['phase', 'phase_label', 'can_enroll']]);

    $this->actingAs($this->admin, 'sanctum')
        ->putJson('/api/v1/admin/enrollments/period', [
            'regular_starts_at' => now()->subDays(5)->toDateString(),
            'regular_ends_at' => now()->addDays(10)->toDateString(),
            'late_fee_amount' => 500,
            'late_fee_label' => 'Late Registration Fee',
            'auto_apply_late_fee' => true,
            'enforce_windows' => true,
            'is_manually_closed' => false,
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.phase', 'regular')
        ->assertJsonPath('data.enforce_windows', true);
});

it('limits waitlist auto-assignment by literal search and selected IDs in the API', function (): void {
    $ordinary = $this->student;
    $literal = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'first_name' => 'Literal%_Name',
        'status' => StudentStatus::Enrolled->value,
    ]);
    $third = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'status' => StudentStatus::Enrolled->value,
    ]);

    $makeCandidate = function (Student $student): SubjectEnrollment {
        $enrollment = StudentEnrollment::factory()->create([
            'school_id' => $this->school->id,
            'course_id' => $this->course->id,
            'student_id' => $student->id,
            'school_year' => '2025 - 2026',
            'semester' => 1,
        ]);

        return SubjectEnrollment::factory()->create([
            'school_id' => $this->school->id,
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'subject_id' => $this->sub1->id,
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'academic_year' => 1,
        ]);
    };
    [$ordinaryEntry, $literalEntry, $thirdEntry] = array_map($makeCandidate, [$ordinary, $literal, $third]);
    $url = '/api/v1/admin/enrollments/waitlists/auto-assign';
    $term = ['school_year' => '2025-2026', 'semester' => 1, 'waitlist_when_full' => false];

    $this->actingAs($this->admin, 'sanctum')
        ->postJson($url, $term + ['scope' => 'filtered', 'search' => '%_'])
        ->assertSuccessful()
        ->assertJsonPath('data.assigned_count', 1);
    expect($literalEntry->fresh()->class_id)->not->toBeNull();
    expect($ordinaryEntry->fresh()->class_id)->toBeNull();
    expect($thirdEntry->fresh()->class_id)->toBeNull();

    $this->actingAs($this->admin, 'sanctum')
        ->postJson($url, $term + ['scope' => 'selected', 'subject_enrollment_ids' => [$ordinaryEntry->id]])
        ->assertSuccessful()
        ->assertJsonPath('data.assigned_count', 1);
    expect($ordinaryEntry->fresh()->class_id)->not->toBeNull();
    expect($thirdEntry->fresh()->class_id)->toBeNull();
    expect(ClassEnrollment::query()->whereIn('student_id', [$ordinary->id, $literal->id, $third->id])->count())->toBe(2);
});

it('handles load changes, transfers, waitlists auto-assign, and batch preview/execute', function (): void {
    $enrollment = StudentEnrollment::query()->create([
        'student_id' => $this->student->id,
        'course_id' => $this->course->id,
        'academic_year' => 1,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'status' => 'Enrolled',
        'school_id' => $this->school->id,
    ]);

    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $this->student->id,
        'subject_id' => $this->sub1->id,
        'academic_year' => 1,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'enrolled_lecture_units' => 3,
        'enrolled_laboratory_units' => 0,
        'school_id' => $this->school->id,
    ]);

    StudentTuition::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $this->student->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'total_tuition' => 5000,
        'overall_tuition' => 5000,
        'total_balance' => 5000,
        'paid' => 0,
        'status' => 'unpaid',
    ]);

    // 1. Waitlists snapshot & auto-assign unassigned seat for CS101
    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/enrollments/waitlists')
        ->assertSuccessful()
        ->assertJsonPath('data.stats.unassigned_count', 1)
        ->assertJsonStructure([
            'data' => [
                'stats' => ['unassigned_count', 'auto_assignable_count', 'all_sections_full_count', 'waiting_count', 'promoted_count'],
                'unassigned' => [['subject_enrollment_id', 'student_name', 'student_number', 'subject_code', 'open_classes' => [['id', 'section', 'enrolled_count', 'max_slots']]]],
                'unassigned_pagination' => ['current_page', 'last_page', 'per_page', 'total', 'from', 'to'],
                'waitlists_pagination' => ['current_page', 'last_page', 'per_page', 'total', 'from', 'to'],
            ],
        ]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments/waitlists/auto-assign')
        ->assertStatus(422)
        ->assertJsonPath('error', true);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments/waitlists/auto-assign', [
            'scope' => 'term',
            'confirm_entire_term' => true,
            'school_year' => '2025-2026',
            'semester' => 2,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('school_year');

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments/waitlists/auto-assign', [
            'scope' => 'term',
            'confirm_entire_term' => true,
            'school_year' => '2025-2026',
            'semester' => 1,
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.assigned_count', 1);

    // 2. Load Changes index, preview & submit (Add CS102)
    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/v1/admin/enrollments/{$enrollment->id}/load-changes")
        ->assertSuccessful()
        ->assertJsonPath('data.available_subjects.0.code', 'CS102');

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollment->id}/load-changes/preview", [
            'change_type' => 'add',
            'added_subject_id' => $this->sub2->id,
        ])
        ->assertSuccessful()
        ->assertJsonStructure(['data' => ['units_delta', 'tuition_delta', 'previous_tuition_total', 'new_tuition_total']]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollment->id}/load-changes", [
            'change_type' => 'add',
            'added_subject_id' => $this->sub2->id,
            'reason' => 'Student added programming lab',
            'apply_immediately' => true,
        ])
        ->assertCreated();

    // 3. Transfers options & section transfer preview
    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/v1/admin/enrollments/{$enrollment->id}/transfers")
        ->assertSuccessful()
        ->assertJsonStructure(['data' => ['current_course' => ['id', 'code', 'title'], 'available_sections', 'courses']]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/{$enrollment->id}/transfers/preview", [
            'transfer_type' => 'section_transfer',
            'target_section' => 'BSCS-1B',
        ])
        ->assertSuccessful()
        ->assertJsonStructure(['data' => ['movable_count', 'full_count', 'unmatched_count']]);

    // 4. Batch cohort enrollment preview & execute for another student
    $student2 = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'academic_year' => 1,
        'status' => StudentStatus::Enrolled->value,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/v1/admin/enrollments/batch/preview?course_id={$this->course->id}&source_year_level=1&target_year_level=1&target_semester=1")
        ->assertSuccessful()
        ->assertJsonStructure([
            'data' => [
                'students' => [['id', 'student_number', 'full_name', 'blocking_holds_count']],
                'subjects' => [['id', 'code', 'title', 'total_units']],
                'available_sections' => [['section', 'matched_subjects_count', 'total_subjects_count']],
            ],
        ]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments/batch', [
            'course_id' => $this->course->id,
            'target_year_level' => 1,
            'target_semester' => 1,
            'student_ids' => [$student2->id],
            'subject_ids' => [$this->sub1->id],
            'auto_assign_classes' => true,
        ])
        ->assertSuccessful();
});
