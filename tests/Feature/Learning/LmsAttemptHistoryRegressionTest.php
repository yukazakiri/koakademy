<?php

declare(strict_types=1);

use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Enums\LatePolicy;
use App\Enums\UserRole;
use App\Features\Toggles\FacultyClasses;
use App\Features\Toggles\FacultyGrades;
use App\Features\Toggles\StudentClasses;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\GeneralSettingsService;
use App\Services\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Storage::fake('private');
    Storage::fake('public');

    config([
        'activitylog.enabled' => false,
        'inertia.testing.ensure_pages_exist' => false,
    ]);

    Feature::activateForEveryone(FacultyClasses::class);
    Feature::activateForEveryone(FacultyGrades::class);
    Feature::activateForEveryone(StudentClasses::class);

    $schoolYear = now()->year.' - '.(now()->year + 1);

    GeneralSetting::query()->create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'KoAkademy Phase 2 Test',
    ]);
    GeneralSettingsService::flushGlobalSetting();

    $this->school = School::factory()->create(['is_active' => true]);
    app(TenantContext::class)->setCurrentSchool($this->school);

    $this->course = Course::factory()->create(['school_id' => $this->school->id, 'code' => 'BSIT']);
    $this->subject = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->course->id,
        'code' => 'IT301',
        'title' => 'Systems Integration',
    ]);

    $this->faculty = Faculty::factory()->create([
        'school_id' => $this->school->id,
        'first_name' => 'Elena',
        'last_name' => 'Navarro',
        'email' => 'faculty-phase2@koakademy.test',
    ]);
    $this->facultyUser = User::factory()->create([
        'role' => UserRole::Instructor,
        'school_id' => $this->school->id,
        'email' => $this->faculty->email,
        'record_id' => $this->faculty->id,
        'faculty_id_number' => $this->faculty->faculty_id_number,
    ]);
    $this->facultyUser->addToOrganization($this->school, ['is_primary' => true, 'is_active' => true]);

    $this->collegeClass = Classes::factory()->create([
        'school_id' => $this->school->id,
        'faculty_id' => (string) $this->faculty->id,
        'subject_id' => $this->subject->id,
        'subject_code' => 'IT301',
        'classification' => 'college',
        'section' => 'IT-3A',
        'school_year' => $schoolYear,
        'semester' => 1,
        'settings' => Classes::getDefaultSettings(),
    ]);

    $this->student1 = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'first_name' => 'Ada',
        'last_name' => 'Santos',
        'email' => 'student1-phase2@koakademy.test',
    ]);
    $this->studentUser1 = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'email' => $this->student1->email,
        'record_id' => $this->student1->id,
    ]);
    $this->student1->update(['user_id' => $this->studentUser1->id]);

    $this->enrollment1 = ClassEnrollment::factory()->create([
        'school_id' => $this->school->id,
        'class_id' => $this->collegeClass->id,
        'student_id' => $this->student1->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
        'is_grades_finalized' => false,
        'is_grades_verified' => false,
    ]);

    $this->student2 = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'first_name' => 'Ben',
        'last_name' => 'Reyes',
        'email' => 'student2-phase2@koakademy.test',
    ]);
    $this->studentUser2 = User::factory()->create([
        'role' => UserRole::Student,
        'school_id' => $this->school->id,
        'email' => $this->student2->email,
        'record_id' => $this->student2->id,
    ]);
    $this->student2->update(['user_id' => $this->studentUser2->id]);

    $this->enrollment2 = ClassEnrollment::factory()->create([
        'school_id' => $this->school->id,
        'class_id' => $this->collegeClass->id,
        'student_id' => $this->student2->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
        'is_grades_finalized' => false,
        'is_grades_verified' => false,
    ]);
});

it('preserves authorized access to historical attachment downloads and rejects stale attempt grading', function (): void {
    $post = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Resubmission lifecycle',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'due_at' => now()->addHour(),
        'late_policy' => LatePolicy::Block->value,
        'allow_unsubmit' => true,
        'total_points' => 20,
    ]);

    $this->actingAs($this->studentUser1)
        ->post(route('student.classes.posts.submit', [$this->collegeClass, $post]), [
            'content' => 'First attempt',
            'files' => [UploadedFile::fake()->create('first.pdf', 1, 'application/pdf')],
        ])
        ->assertSessionHasNoErrors();

    $submission = ClassPostSubmission::query()->where('class_post_id', $post->id)->where('student_id', $this->student1->id)->firstOrFail();
    $file = basename($submission->attachments[0]['path']);
    $download = route('classes.posts.submissions.attachments.download', [
        'class' => $this->collegeClass->id, 'post' => $post->id, 'file' => $file,
    ]);

    $this->actingAs($this->studentUser1)
        ->post(route('student.classes.posts.unsubmit', [$this->collegeClass, $post]))
        ->assertSessionHasNoErrors();
    $this->actingAs($this->facultyUser)
        ->postJson(route('faculty.classes.posts.submissions.grade', [$this->collegeClass, $post, $submission]), [
            'points' => 10, 'attempt_number' => 1,
        ])
        ->assertUnprocessable()->assertJsonValidationErrors(['submission']);

    $this->actingAs($this->studentUser1)
        ->post(route('student.classes.posts.submit', [$this->collegeClass, $post]), [
            'content' => 'Second attempt',
        ])
        ->assertSessionHasNoErrors();
    expect($submission->fresh()->attempt_number)->toBe(2);

    $this->actingAs($this->studentUser1)->get($download)->assertDownload('first.pdf');
    $this->actingAs($this->studentUser2)->get($download)->assertForbidden();
    $this->actingAs($this->facultyUser)->get($download)->assertDownload('first.pdf');

    $this->actingAs($this->facultyUser)
        ->postJson(route('faculty.classes.posts.submissions.grade', [$this->collegeClass, $post, $submission]), [
            'points' => 10, 'attempt_number' => 1,
        ])
        ->assertUnprocessable()->assertJsonValidationErrors(['submission']);
    expect($submission->fresh()->points)->toBeNull();

    Sanctum::actingAs($this->facultyUser, ['mobile:read', 'mobile:write']);
    $this->postJson("/api/v1/faculty/classes/{$this->collegeClass->id}/posts/{$post->id}/submissions/{$submission->id}/grade", [
        'points' => 10, 'attempt_number' => 1,
    ])->assertUnprocessable()->assertJsonValidationErrors(['submission']);

    $this->postJson("/api/v1/faculty/classes/{$this->collegeClass->id}/posts/{$post->id}/submissions/{$submission->id}/grade", [
        'points' => 10, 'attempt_number' => 2,
    ])->assertOk();
    expect($submission->fresh()->status)->toBe('graded');
});

