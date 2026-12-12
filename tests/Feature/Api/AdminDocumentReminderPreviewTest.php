<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentDocumentRecord;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

const DOCUMENT_REMINDER_PREVIEW_PATH = '/api/v1/admin/students/documents/bulk-remind/preview';

it('counts only the eligible matching school cohort in bounded pages without sending or exposing recipient details', function (): void {
    Notification::fake();
    Mail::fake();
    Queue::fake();

    $school = School::factory()->create();
    $otherSchool = School::factory()->create();
    $course = Course::factory()->create();
    $otherCourse = Course::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $default = [
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'course_id' => $course->id,
        'student_type' => 'college',
        'academic_year' => 2,
        'first_name' => 'PreviewFixture',
        'user_id' => null,
    ];

    $noContact = Student::factory()->create($default + ['email' => null]);
    $reachable = Student::factory()->create($default + ['email' => 'preview-recipient@example.test']);
    Student::factory()->create(array_replace($default, ['first_name' => 'DifferentSearch']));
    Student::factory()->create(array_replace($default, ['course_id' => $otherCourse->id]));
    Student::factory()->create(array_replace($default, ['academic_year' => 1]));
    Student::factory()->create(array_replace($default, ['student_type' => 'tesda']));
    Student::factory()->create(array_replace($default, ['school_id' => $otherSchool->id, 'institution_id' => $otherSchool->id]));
    foreach ([StudentDocumentRecord::StatusVerified, StudentDocumentRecord::StatusPendingReview, StudentDocumentRecord::StatusRejected] as $status) {
        $hasUpload = Student::factory()->create($default);
        StudentDocumentRecord::query()->create([
            'school_id' => $school->id,
            'student_id' => $hasUpload->id,
            'document_key' => 'birth_certificate',
            'status' => $status,
            'file_path' => 'testing/submitted.pdf',
        ]);
    }

    StudentDocumentRecord::query()->create([
        'school_id' => $school->id,
        'student_id' => $reachable->id,
        'document_key' => 'form_138',
        'status' => StudentDocumentRecord::StatusVerified,
        'file_path' => 'testing/other-slot.pdf',
    ]);

    // Ignore indexing and broadcast jobs created by fixture setup.
    Queue::fake();

    $request = [
        'document_key' => 'birth_certificate',
        'search' => 'PreviewFixture',
        'student_type' => 'college',
        'course_id' => $course->id,
        'year_level' => 2,
        'compliance' => 'missing',
        'missing_doc' => 'birth_certificate',
        'per_page' => 1,
    ];

    $this->actingAs($admin, 'sanctum')
        ->postJson(DOCUMENT_REMINDER_PREVIEW_PATH, $request)
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['data' => [
            'document_key' => 'birth_certificate',
            'examined_count' => 1,
            'eligible_count' => 0,
            'has_more' => true,
            'next_after_student_id' => $noContact->id,
        ]]);

    $this->postJson(DOCUMENT_REMINDER_PREVIEW_PATH, $request + ['after_student_id' => $noContact->id])
        ->assertOk()
        ->assertExactJson(['data' => [
            'document_key' => 'birth_certificate',
            'examined_count' => 1,
            'eligible_count' => 1,
            'has_more' => false,
            'next_after_student_id' => null,
        ]]);

    $this->postJson(DOCUMENT_REMINDER_PREVIEW_PATH, array_replace($request, ['compliance' => 'complete']))
        ->assertOk()
        ->assertJsonPath('data.examined_count', 0)
        ->assertJsonPath('data.eligible_count', 0);

    $this->postJson(DOCUMENT_REMINDER_PREVIEW_PATH, array_replace($request, [
        'after_student_id' => $noContact->id,
        'missing_doc' => 'form_138',
    ]))
        ->assertOk()
        ->assertJsonPath('data.examined_count', 0)
        ->assertJsonPath('data.eligible_count', 0);

    Notification::assertNothingSent();
    Mail::assertNothingSent();
    Queue::assertNothingPushed();
});

it('does not permit unauthenticated or unauthorized callers to preview reminders', function (): void {
    $this->postJson(DOCUMENT_REMINDER_PREVIEW_PATH, ['document_key' => 'birth_certificate'])->assertUnauthorized();

    $school = School::factory()->create();
    $staff = User::factory()->create(['role' => UserRole::SecurityGuard, 'school_id' => $school->id]);
    $this->actingAs($staff, 'sanctum')
        ->postJson(DOCUMENT_REMINDER_PREVIEW_PATH, ['document_key' => 'birth_certificate'])
        ->assertForbidden();
});

it('rejects an undefined document, excessive page size and incompatible selection scope', function (): void {
    $school = School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $this->actingAs($admin, 'sanctum')
        ->postJson(DOCUMENT_REMINDER_PREVIEW_PATH, [
            'document_key' => 'not-a-slot',
            'per_page' => 101,
            'compliance' => 'not-a-filter',
            'student_ids' => [1],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['document_key', 'per_page', 'compliance', 'student_ids']);
});
