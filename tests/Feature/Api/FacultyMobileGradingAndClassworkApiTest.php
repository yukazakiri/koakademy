<?php

declare(strict_types=1);

use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Enums\LatePolicy;
use App\Enums\StudentStatus;
use App\Enums\SubjectEnrolledEnum;
use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassGradingCategory;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\ClassTopic;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\GeneralSettingsService;
use App\Services\GradeReleaseService;
use App\Services\GradingSystemService;
use App\Services\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Storage::fake('private');
    Storage::fake('public');

    config([
        'activitylog.enabled' => false,
        'mobile.lms_classroom_enabled' => true,
    ]);

    $schoolYear = now()->year.' - '.(now()->year + 1);

    GeneralSetting::query()->create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'KoAkademy Mobile API Test',
    ]);
    GeneralSettingsService::flushGlobalSetting();

    $this->school = School::factory()->create(['is_active' => true]);
    app(TenantContext::class)->setCurrentSchool($this->school);

    $this->course = Course::factory()->create(['school_id' => $this->school->id, 'code' => 'BSCS']);
    $this->subject = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->course->id,
        'code' => 'CS401',
        'title' => 'Software Engineering',
        'units' => 3,
        'academic_year' => 1,
        'semester' => 1,
    ]);

    $this->faculty = Faculty::factory()->create([
        'school_id' => $this->school->id,
        'first_name' => 'Marco',
        'last_name' => 'Diaz',
        'email' => 'mobile-faculty@koakademy.test',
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
        'subject_code' => 'CS401',
        'classification' => 'college',
        'section' => 'CS-4A',
        'school_year' => $schoolYear,
        'semester' => 1,
        'settings' => Classes::getDefaultSettings(),
    ]);

    $this->student1 = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'status' => StudentStatus::Enrolled->value,
        'first_name' => 'Lia',
        'last_name' => 'Torres',
        'email' => 'mobile-student1@koakademy.test',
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
        'status' => StudentStatus::Enrolled->value,
        'first_name' => 'Noah',
        'last_name' => 'Lim',
        'email' => 'mobile-student2@koakademy.test',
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

it('returns grading_policy, is_shs, auto_average, grades_finalized, and full student grade fields on GET /api/faculty/classes/{classId}', function (): void {
    Sanctum::actingAs($this->facultyUser, ['mobile:read', 'mobile:write']);

    $this->enrollment1->update([
        'prelim_grade' => 88,
        'midterm_grade' => 90,
        'finals_grade' => 92,
        'total_average' => 90.2,
        'grade_symbol' => 'A',
        'grade_outcome' => 'pass',
        'grade_quality_points' => 4.0,
        'grading_components' => ['prelim' => 88, 'midterm' => 90, 'final' => 92],
        'is_grades_verified' => true,
    ]);

    $this->getJson("/api/faculty/classes/{$this->collegeClass->id}")
        ->assertOk()
        ->assertJsonPath('data.is_shs', false)
        ->assertJsonPath('data.auto_average', true)
        ->assertJsonStructure([
            'data' => [
                'grading_policy' => ['input_type', 'numeric_min', 'numeric_max', 'direction', 'decimal_places', 'bands', 'components'],
                'grades_finalized' => ['total', 'finalized', 'all_finalized', 'any_finalized'],
            ],
        ])
        ->assertJsonPath('data.students.0.grades.is_verified', true)
        ->assertJsonPath('data.students.0.grades.symbol', 'A')
        ->assertJsonPath('data.students.0.grades.outcome', 'pass')
        ->assertJsonPath('data.students.0.grades.quality_points', '4.00')
        ->assertJsonPath('data.students.0.grades.components.prelim', 88);
});

it('supports PATCH and X-HTTP-Method-Override PATCH grades across 0-100%, 1.00-5.00, 0.00-4.00, symbolic, manual override, locks, SHS, and submit', function (): void {
    Sanctum::actingAs($this->facultyUser, ['mobile:read', 'mobile:write']);
    $gradingSystem = app(GradingSystemService::class);

    // 1. 0-100% scale via PATCH with manual average override
    $gradingSystem->publishForSchool($this->school, [
        ...$gradingSystem->defaults(),
        'bands' => [
            ['id' => 'pass', 'label' => 'Passing', 'symbol' => 'P', 'min' => 75, 'max' => 100, 'outcome' => 'pass', 'quality_points' => 4.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Failing', 'symbol' => 'F', 'min' => 0, 'max' => 74.9999, 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 1],
        ],
    ], author: $this->facultyUser);

    $this->patchJson("/api/faculty/classes/{$this->collegeClass->id}/enrollments/{$this->enrollment1->id}/grades", [
        'components' => ['prelim' => 80, 'midterm' => 80, 'final' => 80],
        'average' => 72.5,
        'remarks' => 'Manual override applied',
    ])
        ->assertOk()
        ->assertJsonPath('data.grade_outcome', 'fail')
        ->assertJsonPath('data.grade_symbol', 'F')
        ->assertJsonPath('data.remarks', 'Manual override applied');

    expect((float) $this->enrollment1->fresh()->total_average)->toBe(72.5);

    // 2. 1.00-5.00 scale via POST + X-HTTP-Method-Override: PATCH
    $gradingSystem->publishForSchool($this->school, [
        ...$gradingSystem->defaults(),
        'numeric_min' => 1.0,
        'numeric_max' => 5.0,
        'direction' => 'lower_is_better',
        'decimal_places' => 3,
        'bands' => [
            ['id' => 'pass', 'label' => 'Pass', 'symbol' => null, 'min' => 1.0, 'max' => 3.0, 'outcome' => 'pass', 'quality_points' => 3.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Fail', 'symbol' => null, 'min' => 3.0001, 'max' => 5.0, 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 1],
        ],
    ], author: $this->facultyUser);

    $this->postJson(
        "/api/faculty/classes/{$this->collegeClass->id}/enrollments/{$this->enrollment1->id}/grades",
        ['components' => ['prelim' => 1.255, 'midterm' => 1.505, 'final' => 1.755]],
        ['X-HTTP-Method-Override' => 'PATCH'],
    )
        ->assertOk()
        ->assertJsonPath('data.grade_outcome', 'pass');

    // 1.255*0.3 + 1.505*0.3 + 1.755*0.4 = 0.3765 + 0.4515 + 0.702 = 1.53
    expect((float) $this->enrollment1->fresh()->total_average)->toBe(1.53);

    // 3. 0.00-4.00 GPA scale with 4 decimal places
    $gradingSystem->publishForSchool($this->school, [
        ...$gradingSystem->defaults(),
        'numeric_min' => 0.0,
        'numeric_max' => 4.0,
        'direction' => 'higher_is_better',
        'decimal_places' => 4,
        'bands' => [
            ['id' => 'pass', 'label' => 'Pass', 'symbol' => null, 'min' => 1.0, 'max' => 4.0, 'outcome' => 'pass', 'quality_points' => 4.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Fail', 'symbol' => null, 'min' => 0.0, 'max' => 0.9999, 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 1],
        ],
    ], author: $this->facultyUser);

    $this->patchJson("/api/faculty/classes/{$this->collegeClass->id}/enrollments/{$this->enrollment1->id}/grades", [
        'components' => ['prelim' => 3.1234, 'midterm' => 3.5678, 'final' => 3.9111],
    ])
        ->assertOk()
        ->assertJsonPath('data.grade_outcome', 'pass');

    // 3.1234*0.3 + 3.5678*0.3 + 3.9111*0.4 = 0.93702 + 1.07034 + 1.56444 = 3.5718
    expect((float) $this->enrollment1->fresh()->total_average)->toBe(3.5718);

    // 4. Symbolic policy
    $gradingSystem->publishForSchool($this->school, [
        ...$gradingSystem->defaults(),
        'input_type' => 'symbol',
        'bands' => [
            ['id' => 'dist', 'symbol' => 'D', 'label' => 'Distinction', 'outcome' => 'pass', 'min' => null, 'max' => null, 'quality_points' => 4.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'ref', 'symbol' => 'R', 'label' => 'Refer', 'outcome' => 'fail', 'min' => null, 'max' => null, 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 1],
        ],
        'components' => [],
    ], author: $this->facultyUser);

    $this->patchJson("/api/faculty/classes/{$this->collegeClass->id}/enrollments/{$this->enrollment1->id}/grades", [
        'grade_symbol' => 'D',
    ])
        ->assertOk()
        ->assertJsonPath('data.grade_symbol', 'D')
        ->assertJsonPath('data.grade_outcome', 'pass')
        ->assertJsonPath('data.total_average', null);

    // 5. Verified / finalized locks return 403
    $this->enrollment1->update(['is_grades_verified' => true]);
    $this->patchJson("/api/faculty/classes/{$this->collegeClass->id}/enrollments/{$this->enrollment1->id}/grades", [
        'grade_symbol' => 'R',
    ])->assertStatus(403);

    $this->enrollment1->update(['is_grades_verified' => false]);

    // 6. Submit grades locks college enrollments
    $this->postJson("/api/faculty/classes/{$this->collegeClass->id}/grades/submit", [])
        ->assertOk();
    expect((bool) $this->enrollment1->fresh()->is_grades_finalized)->toBeTrue();

    $this->patchJson("/api/faculty/classes/{$this->collegeClass->id}/enrollments/{$this->enrollment1->id}/grades", [
        'grade_symbol' => 'R',
    ])->assertStatus(403);

    // 7. SHS returns 403 LIS_MANAGED on PATCH & submit
    $shsClass = Classes::factory()->create([
        'school_id' => $this->school->id,
        'faculty_id' => (string) $this->faculty->id,
        'classification' => 'shs',
        'school_year' => $this->collegeClass->school_year,
        'semester' => 1,
    ]);
    $shsEnrollment = ClassEnrollment::factory()->create([
        'school_id' => $this->school->id,
        'class_id' => $shsClass->id,
        'student_id' => $this->student2->id,
    ]);

    $this->patchJson("/api/faculty/classes/{$shsClass->id}/enrollments/{$shsEnrollment->id}/grades", [
        'grade_symbol' => 'D',
    ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'LIS_MANAGED');

    $this->postJson("/api/faculty/classes/{$shsClass->id}/grades/submit", [])
        ->assertStatus(403)
        ->assertJsonPath('code', 'LIS_MANAGED');
});

it('exercises full /api/v1/faculty/classes/{class} Phase 2 LMS and grading endpoints', function (): void {
    Sanctum::actingAs($this->facultyUser, ['mobile:read', 'mobile:write']);

    // Topics CRUD + reorder
    $topic1Id = $this->postJson("/api/v1/faculty/classes/{$this->collegeClass->id}/topics", [
        'title' => 'Week 1',
    ])->assertCreated()->json('data.id');

    $topic2Id = $this->postJson("/api/v1/faculty/classes/{$this->collegeClass->id}/topics", [
        'title' => 'Week 2',
    ])->assertCreated()->json('data.id');

    $this->putJson("/api/v1/faculty/classes/{$this->collegeClass->id}/topics/{$topic1Id}", [
        'title' => 'Week 1 Revised',
    ])->assertOk()->assertJsonPath('data.title', 'Week 1 Revised');

    $this->postJson("/api/v1/faculty/classes/{$this->collegeClass->id}/topics/reorder", [
        'topic_ids' => [$topic2Id, $topic1Id],
    ])->assertOk()->assertJsonPath('data.0.id', $topic2Id);

    // Grading setup GET & PUT
    $this->getJson("/api/v1/faculty/classes/{$this->collegeClass->id}/grading-setup")
        ->assertOk()
        ->assertJsonStructure(['data' => ['preset_key', 'score_entry_mode', 'categories']]);

    $this->putJson("/api/v1/faculty/classes/{$this->collegeClass->id}/grading-setup", [
        'preset_key' => 'college_standard',
        'score_entry_mode' => 'raw_points',
        'categories' => [
            ['key' => 'quizzes', 'label' => 'Quizzes', 'weight' => 40],
            ['key' => 'exams', 'label' => 'Major Exams', 'weight' => 60],
        ],
    ])->assertOk()->assertJsonPath('data.preset_key', 'college_standard');

    $quizCategory = ClassGradingCategory::query()
        ->where('class_id', $this->collegeClass->id)
        ->where('key', 'quizzes')
        ->firstOrFail();

    // Posts CRUD (with attachment + attachments_present=1 clearing)
    $file = UploadedFile::fake()->create('guide.pdf', 64, 'application/pdf');
    $postId = $this->post("/api/v1/faculty/classes/{$this->collegeClass->id}/posts", [
        'title' => 'Mobile API Quiz',
        'type' => 'quiz',
        'publication_status' => 'published',
        'topic_id' => $topic1Id,
        'grading_category_id' => $quizCategory->id,
        'term_period_key' => 'prelim',
        'total_points' => 20,
        'allow_unsubmit' => true,
        'attachments' => [$file],
    ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('data.id');

    $this->post("/api/v1/faculty/classes/{$this->collegeClass->id}/posts/{$postId}", [
        '_method' => 'PUT',
        'title' => 'Mobile API Quiz Updated',
        'type' => 'quiz',
        'attachments_present' => '1',
        'existing_attachments' => [],
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.title', 'Mobile API Quiz Updated')
        ->assertJsonCount(0, 'data.attachments');

    // Student 1 submits -> Faculty grades with decimal points, rubric_scores, feedback -> Student 2 is missing -> Excused
    $submission = ClassPostSubmission::query()->create([
        'class_post_id' => $postId,
        'student_id' => $this->student1->id,
        'content' => 'API response',
        'status' => 'submitted',
        'attempt_number' => 1,
        'submitted_at' => now(),
    ]);

    $this->getJson("/api/v1/faculty/classes/{$this->collegeClass->id}/posts/{$postId}/submissions")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonCount(1, 'missing_students')
        ->assertJsonPath('missing_students.0.student_id', $this->student2->id);

    $this->postJson("/api/v1/faculty/classes/{$this->collegeClass->id}/posts/{$postId}/submissions/{$submission->id}/grade", [
        'points' => 18.5,
        'feedback' => 'Clean work',
        'rubric_scores' => [
            ['criterion_index' => 0, 'title' => 'Logic', 'points' => 18.5, 'max_points' => 20, 'level_title' => 'High'],
        ],
    ])
        ->assertOk()
        ->assertJsonPath('data.points', 18.5)
        ->assertJsonPath('data.feedback', 'Clean work');

    $this->postJson("/api/v1/faculty/classes/{$this->collegeClass->id}/posts/{$postId}/submissions/excuse", [
        'student_id' => $this->student2->id,
        'is_excused' => true,
        'feedback' => 'Excused absence',
    ])
        ->assertOk()
        ->assertJsonPath('data.is_excused', true);

    // Comments (class + private)
    $this->postJson("/api/v1/faculty/classes/{$this->collegeClass->id}/posts/{$postId}/comments", [
        'body' => 'Class reminder from faculty',
        'visibility' => 'class',
    ])->assertCreated();

    $this->postJson("/api/v1/faculty/classes/{$this->collegeClass->id}/posts/{$postId}/comments", [
        'body' => 'Private feedback note',
        'visibility' => 'private',
        'student_id' => $this->student1->id,
    ])->assertCreated();

    $this->getJson("/api/v1/faculty/classes/{$this->collegeClass->id}/posts/{$postId}/comments")
        ->assertOk()
        ->assertJsonCount(2, 'data');

    // Classwork gradebook + sync-preview + sync-from-classwork
    // Note: students are sorted alphabetically by last_name (Lim = index 0 [excused], Torres = index 1 [92.5%])
    $gradebookResponse = $this->getJson("/api/v1/faculty/classes/{$this->collegeClass->id}/classwork-gradebook")
        ->assertOk();
    $torresRow = collect($gradebookResponse->json('data.students'))->firstWhere('student_id', $this->student1->id);
    expect($torresRow['overall_percentage'])->toBe(92.5);

    $this->getJson("/api/v1/faculty/classes/{$this->collegeClass->id}/grades/sync-preview?term_period_key=prelim")
        ->assertOk()
        ->assertJsonPath('data.summary.will_update', 1);

    $this->postJson("/api/v1/faculty/classes/{$this->collegeClass->id}/grades/sync-from-classwork", [
        'term_period_key' => 'prelim',
    ])
        ->assertOk()
        ->assertJsonPath('data.updated_count', 1);

    expect((float) $this->enrollment1->fresh()->prelim_grade)->toBe(92.5);

    // Delete topic + post cleanup
    $this->deleteJson("/api/v1/faculty/classes/{$this->collegeClass->id}/topics/{$topic2Id}")->assertOk();
    $this->deleteJson("/api/v1/faculty/classes/{$this->collegeClass->id}/posts/{$postId}")->assertOk();
});

it('exposes grading_policy, due_soon, 3-4 decimal formatting, topics, classwork_grades, unsubmit, and comments on Student Mobile API v1', function (): void {
    $gradingSystem = app(GradingSystemService::class);
    $published = $gradingSystem->publishForSchool($this->school, [
        ...$gradingSystem->defaults(),
        'numeric_min' => 0.0,
        'numeric_max' => 4.0,
        'direction' => 'higher_is_better',
        'decimal_places' => 4,
        'bands' => [
            ['id' => 'pass', 'label' => 'Pass', 'symbol' => null, 'min' => 1.0, 'max' => 4.0, 'outcome' => 'pass', 'quality_points' => 4.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Fail', 'symbol' => null, 'min' => 0.0, 'max' => 0.9999, 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 1],
        ],
    ], author: $this->facultyUser);

    $this->enrollment1->update([
        'prelim_grade' => 3.255,
        'midterm_grade' => 3.5125,
        'finals_grade' => 3.75,
        'total_average' => 3.5258,
        'grade_outcome' => 'pass',
        'grading_policy_version_id' => $published['policy_version_id'],
        'is_grades_finalized' => true,
    ]);

    $studentEnrollment = StudentEnrollment::factory()->create([
        'student_id' => $this->student1->id,
        'school_year' => $this->collegeClass->school_year,
        'semester' => 1,
        'academic_year' => 1,
    ]);
    SubjectEnrollment::create([
        'school_id' => $this->school->id,
        'student_id' => $this->student1->id,
        'enrollment_id' => $studentEnrollment->id,
        'subject_id' => $this->subject->id,
        'grade' => 3.5258,
        'academic_year' => 1,
        'school_year' => $this->collegeClass->school_year,
        'semester' => 1,
        'classification' => SubjectEnrolledEnum::INTERNAL->value,
    ]);

    app(GradeReleaseService::class)->publish($this->student1, $this->collegeClass->school_year, 1, $this->facultyUser, 'Initial publish', true);

    $topic = ClassTopic::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Module Alpha',
        'sort_order' => 0,
    ]);

    $duePost = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'topic_id' => $topic->id,
        'title' => 'Upcoming Lab',
        'type' => ClassPostType::Activity->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'due_at' => now()->addDays(3),
        'late_policy' => LatePolicy::Allow->value,
        'allow_unsubmit' => true,
        'total_points' => 50,
    ]);

    Sanctum::actingAs($this->studentUser1, ['mobile:read', 'mobile:write']);

    $this->getJson('/api/v1/student/portal')
        ->assertOk()
        ->assertJsonPath('data.grading_policy.decimal_places', 4)
        ->assertJsonPath('data.courses.0.midterm_rating', '3.5125')
        ->assertJsonPath('data.courses.0.final_rating', '3.5258')
        ->assertJsonPath('data.courses.0.final_grade', '3.5258')
        // Official publication contains subject results, not live faculty component scores.
        ->assertJsonCount(1, 'data.courses.0.components')
        ->assertJsonPath('data.courses.0.components.final', '3.5258')
        ->assertJsonMissingPath('data.courses.0.components.prelim')
        ->assertJsonMissingPath('data.courses.0.components.midterm')
        ->assertJsonPath('data.due_soon.0.post_id', $duePost->id);

    // Submit -> Unsubmit -> Resubmit -> Comments -> Class Show
    $this->postJson("/api/v1/student/classes/{$this->collegeClass->id}/posts/{$duePost->id}/submit", [
        'content' => 'Attempt 1',
    ])->assertCreated()->assertJsonPath('data.attempt_number', 1);

    $this->postJson("/api/v1/student/classes/{$this->collegeClass->id}/posts/{$duePost->id}/unsubmit")
        ->assertOk()
        ->assertJsonPath('data.status', 'unsubmitted');

    $this->postJson("/api/v1/student/classes/{$this->collegeClass->id}/posts/{$duePost->id}/submit", [
        'content' => 'Attempt 2',
    ])->assertCreated()
        ->assertJsonPath('data.attempt_number', 2)
        ->assertJsonCount(2, 'data.attempts');

    $this->postJson("/api/v1/student/classes/{$this->collegeClass->id}/posts/{$duePost->id}/comments", [
        'body' => 'Student private comment',
        'visibility' => 'private',
    ])->assertCreated();

    $this->getJson("/api/v1/student/classes/{$this->collegeClass->id}")
        ->assertOk()
        ->assertJsonPath('data.topics.0.id', $topic->id)
        ->assertJsonPath('data.classwork_grades.enabled', true)
        ->assertJsonPath('data.posts.0.comments_count', 1);
});
