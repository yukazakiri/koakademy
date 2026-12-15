<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentIdChangeLog;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\StudentConfigurationService;
use Laravel\Sanctum\Sanctum;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\LaravelPdf\PdfBuilder;

beforeEach(function (): void {
    $this->school = School::factory()->create(['is_active' => true]);
    $this->course = Course::factory()->create(['code' => 'BSCS', 'title' => 'BS Computer Science']);

    GeneralSetting::query()->create([
        'site_name' => 'KoAkademy',
        'semester' => 1,
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-31',
    ]);

    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);
});

it('forbids non-admin accounts from managing students', function (): void {
    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
    ]);

    $this->actingAs($studentUser, 'sanctum')
        ->getJson('/api/v1/admin/students/options')
        ->assertForbidden();

    $this->actingAs($studentUser, 'sanctum')
        ->postJson('/api/v1/admin/students', [
            'first_name' => 'Test',
            'last_name' => 'Student',
        ])
        ->assertForbidden();
});

it('returns student form options and creates a new student with auto ID', function (): void {
    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/students/options')
        ->assertSuccessful()
        ->assertJsonStructure([
            'data' => ['suggested_student_id', 'courses', 'statuses', 'student_types', 'hold_offices'],
        ]);

    $created = $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/students', [
            'first_name' => 'Maria',
            'last_name' => 'Clara',
            'email' => 'maria.clara@school.edu',
            'course_id' => $this->course->id,
            'academic_year' => 2,
            'status' => StudentStatus::Enrolled->value,
        ]);

    $created->assertCreated()
        ->assertJsonPath('data.full_name', 'Clara, Maria');

    $student = Student::query()->find((int) $created->json('data.id'));
    expect($student)->not->toBeNull()
        ->and($student->student_id)->not->toBeEmpty()
        ->and((int) $student->course_id)->toBe($this->course->id);
});

it('manages clearance, status, portal account, archive, restore, and bulk actions', function (): void {
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'academic_year' => 1,
        'status' => StudentStatus::Enrolled->value,
        'email' => 'juan.delacruz@school.edu',
        'user_id' => null,
    ]);

    // Toggle clearance off then on
    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/students/{$student->id}/clearance", [
            'is_cleared' => false,
            'remarks' => 'Pending registrar form',
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.is_cleared', false);

    // Filter not_cleared finds this student
    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/students?clearance=not_cleared')
        ->assertSuccessful()
        ->assertJsonPath('data.0.id', (string) $student->id);

    // Update status
    $this->actingAs($this->admin, 'sanctum')
        ->patchJson("/api/v1/admin/students/{$student->id}/status", [
            'status' => StudentStatus::OnLeave->value,
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.status_key', StudentStatus::OnLeave->value);

    // Provision portal account
    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/students/{$student->id}/portal-account")
        ->assertCreated()
        ->assertJsonPath('data.created', true);

    expect($student->fresh()->user_id)->not->toBeNull();

    // Bulk promote & clear
    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/students/bulk-action', [
            'student_ids' => [$student->id],
            'action' => 'promote',
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.affected', 1);

    expect((int) $student->fresh()->academic_year)->toBe(2);

    // Archive and restore
    $this->actingAs($this->admin, 'sanctum')
        ->deleteJson("/api/v1/admin/students/{$student->id}")
        ->assertSuccessful();

    expect($student->fresh()->trashed())->toBeTrue();

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/students?archived=only')
        ->assertSuccessful()
        ->assertJsonPath('data.0.is_archived', true);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/students/{$student->id}/restore")
        ->assertSuccessful();

    expect($student->fresh()->trashed())->toBeFalse();
});

it('applies a chosen year only to students with that configured level', function (): void {
    $this->actingAs($this->admin, 'sanctum');

    $college = Student::factory()->create([
        'school_id' => $this->school->id,
        'student_type' => StudentType::College,
        'academic_year' => 1,
    ]);
    $vocational = Student::factory()->create([
        'school_id' => $this->school->id,
        'student_type' => StudentType::TESDA,
        'academic_year' => 1,
    ]);

    app(StudentConfigurationService::class)->update([
        'year_levels' => [
            'college' => [['value' => 1, 'label' => 'Year 1'], ['value' => 4, 'label' => 'Year 4']],
            'tesda' => [['value' => 1, 'label' => 'Level 1'], ['value' => 2, 'label' => 'Level 2']],
        ],
    ], $this->school->id);

    $this->postJson('/api/v1/admin/students/bulk-action', [
        'student_ids' => [$college->id, $vocational->id],
        'action' => 'promote',
        'target_year_level' => 4,
    ])->assertSuccessful()
        ->assertJsonPath('data.affected', 1)
        ->assertJsonPath('data.skipped_invalid_year_level', 1);

    expect((int) $college->fresh()->academic_year)->toBe(4)
        ->and((int) $vocational->fresh()->academic_year)->toBe(1);

    $this->postJson('/api/v1/admin/students/bulk-action', [
        'student_ids' => [$vocational->id],
        'action' => 'promote',
        'target_year_level' => 4,
    ])->assertUnprocessable()->assertJsonValidationErrors('target_year_level');

    expect((int) $vocational->fresh()->academic_year)->toBe(1);
});

it('advances to the next configured level without inventing missing or terminal levels', function (): void {
    $this->actingAs($this->admin, 'sanctum');

    $first = Student::factory()->create(['school_id' => $this->school->id, 'academic_year' => 1]);
    $terminal = Student::factory()->create(['school_id' => $this->school->id, 'academic_year' => 3]);

    app(StudentConfigurationService::class)->update([
        'year_levels' => ['college' => [['value' => 1, 'label' => 'Year 1'], ['value' => 3, 'label' => 'Year 3']]],
    ], $this->school->id);

    $this->postJson('/api/v1/admin/students/bulk-action', [
        'student_ids' => [$first->id, $terminal->id],
        'action' => 'promote',
        'target_year_level' => null,
    ])->assertSuccessful()
        ->assertJsonPath('data.affected', 1)
        ->assertJsonPath('data.skipped_invalid_year_level', 0);

    expect((int) $first->fresh()->academic_year)->toBe(3)
        ->and((int) $terminal->fresh()->academic_year)->toBe(3);
});

it('scans and merges duplicate students without taking records owned by another student', function (): void {
    $schoolId = $this->school->id;
    $otherSchool = School::factory()->create();
    $unrelated = Student::factory()->create(['school_id' => $schoolId]);
    $outside = Student::factory()->create(['school_id' => $otherSchool->id, 'email' => 'duplicate@example.test']);
    $target = Student::factory()->create(['school_id' => $schoolId, 'email' => 'duplicate@example.test']);
    $source = Student::factory()->create([
        'school_id' => $schoolId, 'email' => 'duplicate@example.test',
        'student_id' => (string) $unrelated->id,
    ]);
    $moved = StudentEnrollment::factory()->create(['school_id' => $schoolId, 'student_id' => $source->id]);
    $untouched = StudentEnrollment::factory()->create(['school_id' => $schoolId, 'student_id' => $unrelated->id]);
    $base = '/api/v1/admin/students/duplicates';
    $payload = ['source_student_id' => (string) $source->id, 'target_student_id' => (string) $target->id];

    Sanctum::actingAs($this->admin, ['mobile:read']);
    $this->getJson($base)->assertOk()
        ->assertJsonPath('data.stats.affected_students', 2)
        ->assertJsonPath('data.clusters.0.students.0.id', $target->id);
    $this->postJson("{$base}/merge", $payload)->assertForbidden();
    Sanctum::actingAs($this->admin, ['mobile:write']);
    $this->postJson("{$base}/preview", [...$payload, 'source_student_id' => (string) $outside->id])->assertNotFound();
    $this->postJson("{$base}/preview", $payload)->assertOk()
        ->assertJsonPath('data.safe_to_proceed', true)
        ->assertJsonPath('data.source_id', (string) $source->id)
        ->assertJsonPath('data.records_to_transfer.enrollments_count', 1);
    $this->postJson("{$base}/merge", [...$payload, 'archive_source' => true])->assertOk()->assertJsonStructure(['message']);
    $this->assertSoftDeleted($source);
    expect((int) $moved->fresh()->student_id)->toBe($target->id)
        ->and((int) $untouched->fresh()->student_id)->toBe($unrelated->id);
    $this->postJson("{$base}/merge", $payload)->assertNotFound();
});

it('shifts the student to a scoped program and credits only eligible subjects', function (): void {
    $schoolId = $this->school->id;
    $sourceCourse = Course::factory()->create(['school_id' => $schoolId]);
    $targetCourse = Course::factory()->create(['school_id' => $schoolId]);
    $otherCourse = Course::factory()->create(['school_id' => School::factory()->create()->id]);
    $student = Student::factory()->create(['school_id' => $schoolId, 'course_id' => $sourceCourse->id]);
    $source = Subject::factory()->create(['school_id' => $schoolId, 'course_id' => $sourceCourse->id]);
    $target = Subject::factory()->create(['school_id' => $schoolId, 'course_id' => $targetCourse->id]);
    SubjectEnrollment::factory()->create(['school_id' => $schoolId, 'student_id' => $student->id, 'subject_id' => $source->id, 'grade' => 92]);
    $path = "/api/v1/admin/students/{$student->id}/change-course";
    $payload = ['course_id' => (string) $targetCourse->id, 'credits' => [
        ['source_subject_id' => (string) $source->id, 'target_subject_id' => (string) $target->id],
    ]];

    Sanctum::actingAs($this->admin, ['mobile:read', 'mobile:write']);
    $this->getJson("/api/v1/admin/students/courses/{$targetCourse->id}/subjects")
        ->assertOk()->assertJsonPath('data.0.semesters.0.subjects.0.id', $target->id);
    $this->patchJson($path, [...$payload, 'course_id' => (string) $otherCourse->id])
        ->assertUnprocessable()->assertJsonValidationErrors('course_id');
    $this->patchJson($path, [...$payload, 'credits' => [
        ['source_subject_id' => $source->id, 'target_subject_id' => $source->id],
    ]])->assertUnprocessable()->assertJsonValidationErrors('credits.0.target_subject_id');
    expect($student->fresh()->course_id)->toBe($sourceCourse->id);

    $this->patchJson($path, $payload)->assertOk()->assertJsonStructure(['message']);
    $this->patchJson($path, $payload)->assertOk();
    expect($student->fresh()->course_id)->toBe($targetCourse->id);
    $this->assertDatabaseHas('subject_enrollments', [
        'student_id' => $student->id, 'subject_id' => $target->id, 'school_id' => $schoolId,
        'grade' => 92, 'classification' => 'credited',
    ]);
    expect($student->subjectEnrolled()->where('subject_id', $target->id)->count())->toBe(1);
});

it('records and safely reverts student ID changes through Desktop', function (): void {
    $student = Student::factory()->create(['school_id' => $this->school->id, 'student_id' => '000041']);
    $base = "/api/v1/admin/students/{$student->id}";
    Sanctum::actingAs($this->admin, ['mobile:read', 'mobile:write']);
    $this->patchJson("{$base}/update-id", ['new_student_id' => '000042', 'confirm_operation' => true])->assertOk();
    $change = StudentIdChangeLog::query()->where('new_student_id', '000042')->firstOrFail();
    $detail = "/api/v1/admin/records/students/{$student->id}";
    $this->getJson($detail)->assertOk()->assertJsonPath('data.id_changes.0.id', (string) $change->id)
        ->assertJsonPath('data.id_changes.0.is_undone', false);
    $other = Student::factory()->create(['school_id' => $this->school->id, 'student_id' => '000043']);
    $undo = ['change_log_id' => (string) $change->id, 'confirm_undo' => true];
    $this->postJson("/api/v1/admin/students/{$other->id}/undo-id-change", $undo)->assertUnprocessable();
    $this->postJson("{$base}/undo-id-change", $undo)->assertOk();
    expect($student->fresh()->student_id)->toBe('000041');
    $this->getJson($detail)->assertOk()->assertJsonPath('data.id_changes.0.is_undone', true);
    $this->postJson("{$base}/undo-id-change", $undo)->assertUnprocessable();
});

it('permanently deletes permitted Desktop records and retains protected ledgers', function (): void {
    $schoolId = $this->school->id;
    $archived = Student::factory()->create(['school_id' => $schoolId]);
    $archived->delete();
    $protected = Student::factory()->create(['school_id' => $schoolId]);
    $enrollment = StudentEnrollment::factory()->create(['school_id' => $schoolId, 'student_id' => $protected->id]);
    StudentTuition::query()->create([
        'student_id' => $protected->id, 'enrollment_id' => $enrollment->id,
        'school_year' => $enrollment->school_year, 'semester' => $enrollment->semester, 'academic_year' => $enrollment->academic_year,
    ]);
    $other = Student::factory()->create(['school_id' => School::factory()->create()->id]);

    Sanctum::actingAs($this->admin, ['mobile:read']);
    $this->deleteJson("/api/v1/admin/students/{$archived->id}/force")->assertForbidden();
    Sanctum::actingAs($this->admin, ['mobile:write']);
    $this->deleteJson("/api/v1/admin/students/{$other->id}/force")->assertNotFound();
    $this->deleteJson("/api/v1/admin/students/{$protected->id}/force")->assertConflict();
    $this->deleteJson("/api/v1/admin/students/{$archived->id}/force")->assertOk()->assertJsonStructure(['message']);
    $this->assertModelMissing($archived);
    $this->assertModelExists($other);
    $this->assertModelExists($protected);
    $this->assertModelExists($enrollment);
});

it('renders complete Desktop transcripts with retakes and external credits', function (): void {
    Pdf::fake();
    $schoolId = $this->school->id;
    $student = Student::factory()->create(['school_id' => $schoolId, 'student_id' => '20264000']);
    $subject = Subject::factory()->create(['school_id' => $schoolId, 'code' => 'CS101', 'title' => 'Programming']);
    $attempt = ['school_id' => $schoolId, 'student_id' => $student->id, 'subject_id' => $subject->id];
    SubjectEnrollment::factory()->create([...$attempt, 'school_year' => '2024 - 2025', 'semester' => 1, 'grade' => 72]);
    SubjectEnrollment::factory()->create([...$attempt, 'school_year' => '2025 - 2026', 'semester' => 2, 'grade' => 93]);
    SubjectEnrollment::factory()->create([
        ...$attempt, 'classification' => 'credited', 'subject_id' => $subject->id, 'grade' => null, 'grade_symbol' => 'A',
        'external_subject_code' => 'MTH102', 'external_subject_title' => 'College Algebra', 'school_name' => 'Prior College',
    ]);
    $studentUser = User::factory()->create(['school_id' => $schoolId, 'role' => UserRole::Student]);
    $url = "/api/v1/admin/students/{$student->id}/tor";
    Sanctum::actingAs($studentUser, ['mobile:read']);
    $this->getJson($url)->assertForbidden();
    Sanctum::actingAs($this->admin, ['mobile:read']);
    $this->get($url)->assertOk();

    Pdf::assertRespondedWithPdf(function (PdfBuilder $pdf): bool {
        expect($pdf->viewName)->toBe('pdf.student-transcript')
            ->and($pdf->getHtml())->toContain(
                '20264000', '2024 - 2025', '2025 - 2026', 'CS101', 'Programming', '72', '93',
                'External School Academic Records', 'Prior College', 'MTH102', 'College Algebra', 'Credited as CS101',
            );

        return true;
    });
});
