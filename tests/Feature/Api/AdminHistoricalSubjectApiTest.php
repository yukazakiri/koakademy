<?php

declare(strict_types=1);

use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->school = School::factory()->create(['is_active' => true]);
    $this->course = Course::factory()->create(['school_id' => $this->school->id]);
    $this->student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'student_type' => StudentType::College,
    ]);
    $this->subject = Subject::factory()->create([
        'school_id' => $this->school->id, 'course_id' => $this->course->id,
    ]);
    $this->registrar = User::factory()->create(['role' => UserRole::Registrar, 'school_id' => $this->school->id]);
    $this->endpoint = "/api/v1/admin/students/{$this->student->id}/subjects/{$this->subject->id}";
    $this->payload = [
        'enrollment_record_id' => null,
        'is_new_record' => true,
        'grade' => '91',
        'remarks' => 'Registrar correction',
        'classification' => 'internal',
        'school_year' => '2022 - 2023',
        'semester' => 1,
        'academic_year' => 2,
    ];
});

it('updates only the selected historical attempt and returns it on the checklist', function (): void {
    Sanctum::actingAs($this->registrar, ['mobile:read', 'mobile:write']);
    $first = $this->patchJson($this->endpoint, $this->payload)->assertCreated()->json('data.id');
    $latest = $this->patchJson($this->endpoint, [
        ...$this->payload, 'school_year' => '2023 - 2024', 'grade' => '93',
    ])->assertCreated()->json('data.id');

    $this->patchJson($this->endpoint, [
        ...$this->payload, 'enrollment_record_id' => $first, 'is_new_record' => false, 'grade' => '87',
    ])->assertOk()->assertJsonPath('data.id', $first);

    $this->assertDatabaseHas('subject_enrollments', ['id' => $first, 'school_id' => $this->school->id, 'grade' => 87]);
    $this->assertDatabaseHas('subject_enrollments', ['id' => $latest, 'school_id' => $this->school->id, 'grade' => 93]);

    $detail = $this->getJson("/api/v1/admin/records/students/{$this->student->id}")->assertOk();
    $history = collect($detail->json('data.checklist'))->pluck('semesters')->flatten(1)
        ->pluck('subjects')->flatten(1)->firstWhere('id', (string) $this->subject->id)['history'];
    expect(collect($history)->firstWhere('id', $first)['grade'])->toBe('87');
});

it('uses the student term for a new attempt and links transfer credit to the route subject', function (): void {
    $term = StudentEnrollment::factory()->create([
        'student_id' => $this->student->id, 'course_id' => $this->course->id, 'school_id' => $this->school->id,
        'semester' => 1, 'school_year' => '2022-2023',
    ]);
    Sanctum::actingAs($this->registrar, ['mobile:write']);
    $id = $this->patchJson($this->endpoint, [
        ...$this->payload,
        'classification' => 'credited',
        'school_name' => 'Example College',
        'external_subject_code' => 'EXT101',
        'external_subject_title' => 'Transfer Course',
        'external_subject_units' => 3,
        'grade' => '1.50',
    ])->assertCreated()->json('data.id');

    $this->assertDatabaseHas('subject_enrollments', [
        'id' => $id, 'enrollment_id' => $term->id, 'student_id' => $this->student->id,
        'school_year' => '2022-2023', 'credited_subject_id' => $this->subject->id,
        'classification' => 'credited', 'grade' => 1.5,
    ]);
});

it('rejects missing or mismatched attempt identifiers, invalid grades, and changes to the attempt term', function (): void {
    Sanctum::actingAs($this->registrar, ['mobile:write']);
    $id = $this->patchJson($this->endpoint, $this->payload)->assertCreated()->json('data.id');

    $this->patchJson($this->endpoint, [...$this->payload, 'is_new_record' => false])
        ->assertUnprocessable()->assertJsonValidationErrors('enrollment_record_id');
    $otherSubject = Subject::factory()->create(['school_id' => $this->school->id, 'course_id' => $this->course->id]);
    $this->patchJson("/api/v1/admin/students/{$this->student->id}/subjects/{$otherSubject->id}", [
        ...$this->payload, 'is_new_record' => false, 'enrollment_record_id' => $id,
    ])->assertNotFound();

    $otherStudent = Student::factory()->create([
        'school_id' => $this->school->id, 'institution_id' => $this->school->id,
        'course_id' => $this->course->id, 'student_type' => StudentType::College,
    ]);
    $this->patchJson("/api/v1/admin/students/{$otherStudent->id}/subjects/{$this->subject->id}", [
        ...$this->payload, 'is_new_record' => false, 'enrollment_record_id' => $id,
    ])->assertNotFound();

    $this->patchJson($this->endpoint, [...$this->payload, 'grade' => '99999'])
        ->assertUnprocessable()->assertJsonValidationErrors('grade');
    $this->patchJson($this->endpoint, [
        ...$this->payload, 'is_new_record' => false, 'enrollment_record_id' => $id, 'semester' => 2,
    ])->assertUnprocessable()->assertJsonValidationErrors('school_year');
    expect(SubjectEnrollment::query()->where('student_id', $this->student->id)->count())->toBe(1);
});

it('requires a write token, checklist editing permissions, and access to the school', function (): void {
    $this->patchJson($this->endpoint, $this->payload)->assertUnauthorized();
    Sanctum::actingAs($this->registrar, ['mobile:read']);
    $this->patchJson($this->endpoint, $this->payload)->assertForbidden();

    $cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $this->school->id]);
    Sanctum::actingAs($cashier, ['mobile:write']);
    $this->patchJson($this->endpoint, $this->payload)->assertForbidden();

    $otherRegistrar = User::factory()->create(['role' => UserRole::Registrar, 'school_id' => School::factory()->create()->id]);
    Sanctum::actingAs($otherRegistrar, ['mobile:write']);
    $this->patchJson($this->endpoint, $this->payload)->assertNotFound();
    expect(SubjectEnrollment::withoutSchoolScope()->where('student_id', $this->student->id)->count())->toBe(0);
});

it('removes only the chosen attempt using the desktop API', function (): void {
    Sanctum::actingAs($this->registrar, ['mobile:write']);
    $first = $this->patchJson($this->endpoint, $this->payload)->assertCreated()->json('data.id');
    $second = $this->patchJson($this->endpoint, [
        ...$this->payload, 'school_year' => '2023 - 2024',
    ])->assertCreated()->json('data.id');
    $otherStudent = Student::factory()->create(['school_id' => $this->school->id]);

    $this->deleteJson("/api/v1/admin/students/{$otherStudent->id}/subjects/{$first}")->assertForbidden();
    $this->deleteJson("/api/v1/admin/students/{$this->student->id}/subjects/{$first}")
        ->assertOk()->assertJsonPath('message', 'Subject removed successfully.');

    $this->assertDatabaseMissing('subject_enrollments', ['id' => $first]);
    $this->assertDatabaseHas('subject_enrollments', ['id' => $second]);
});
