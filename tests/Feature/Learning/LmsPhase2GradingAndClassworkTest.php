<?php

declare(strict_types=1);

use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Enums\LatePolicy;
use App\Enums\UserRole;
use App\Features\Toggles\FacultyClasses;
use App\Features\Toggles\FacultyGrades;
use App\Features\Toggles\StudentClasses;
use App\Learning\ClassGradingService;
use App\Models\ClassComment;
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
use App\Models\ShsStrand;
use App\Models\ShsTrack;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\GeneralSettingsService;
use App\Services\GradingSystemService;
use App\Services\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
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

it('recomputes grade_symbol, grade_outcome, and grade_quality_points on manual average override with 3-4 decimal precision', function (): void {
    $gradingSystem = app(GradingSystemService::class);
    $gradingSystem->publishForSchool($this->school, [
        ...$gradingSystem->defaults(),
        'name' => '4-Decimal Point Scale',
        'input_type' => 'numeric',
        'numeric_min' => 1.0,
        'numeric_max' => 5.0,
        'direction' => 'lower_is_better',
        'decimal_places' => 4,
        'bands' => [
            ['id' => 'pass', 'label' => 'Passing', 'symbol' => 'PASS', 'min' => 1.0, 'max' => 3.0, 'outcome' => 'pass', 'quality_points' => 3.5, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Failing', 'symbol' => 'FAIL', 'min' => 3.0001, 'max' => 5.0, 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 1],
        ],
    ], author: $this->facultyUser);

    // Component values compute to ~2.00 (passing), but manual average override is 3.7525 (failing)
    $this->actingAs($this->facultyUser)
        ->put(route('faculty.classes.grades.update', $this->collegeClass), [
            'grades' => [
                [
                    'enrollment_id' => $this->enrollment1->id,
                    'prelim' => 2.0,
                    'midterm' => 2.0,
                    'final' => 2.0,
                    'average' => 3.7525,
                ],
            ],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $fresh = $this->enrollment1->fresh();
    expect((float) $fresh->total_average)->toBe(3.7525)
        ->and($fresh->grade_symbol)->toBe('FAIL')
        ->and($fresh->grade_outcome)->toBe('fail')
        ->and((float) $fresh->grade_quality_points)->toBe(0.0);

    // Now override back to passing 1.3333 -> should recompute PASS / pass / 3.5
    $this->actingAs($this->facultyUser)
        ->put(route('faculty.classes.grades.update', $this->collegeClass), [
            'grades' => [
                [
                    'enrollment_id' => $this->enrollment1->id,
                    'prelim' => 4.0,
                    'midterm' => 4.0,
                    'final' => 4.0,
                    'average' => 1.3333,
                ],
            ],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $fresh = $this->enrollment1->fresh();
    expect((float) $fresh->total_average)->toBe(1.3333)
        ->and($fresh->grade_symbol)->toBe('PASS')
        ->and($fresh->grade_outcome)->toBe('pass')
        ->and((float) $fresh->grade_quality_points)->toBe(3.5);
});

it('blocks grade updates and LMS sync on is_grades_finalized and is_grades_verified enrollments while updating unlocked ones', function (): void {
    $this->enrollment1->update(['is_grades_finalized' => true, 'total_average' => 88.0]);
    $this->enrollment2->update(['is_grades_verified' => true, 'total_average' => 84.0]);

    $this->actingAs($this->facultyUser)
        ->putJson(route('faculty.classes.grades.update', $this->collegeClass), [
            'grades' => [
                ['enrollment_id' => $this->enrollment1->id, 'prelim' => 95, 'midterm' => 95, 'final' => 95],
                ['enrollment_id' => $this->enrollment2->id, 'prelim' => 95, 'midterm' => 95, 'final' => 95],
            ],
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'GRADES_FINALIZED');

    expect((float) $this->enrollment1->fresh()->total_average)->toBe(88.0)
        ->and((float) $this->enrollment2->fresh()->total_average)->toBe(84.0);

    // Unlock student 2, keep student 1 finalized, configure classwork & sync
    $this->enrollment2->update(['is_grades_verified' => false, 'total_average' => null]);

    $this->actingAs($this->facultyUser)
        ->putJson(route('faculty.classes.grading-setup.update', $this->collegeClass), [
            'preset_key' => 'custom',
            'score_entry_mode' => 'raw_points',
            'categories' => [
                ['key' => 'cw', 'label' => 'Coursework', 'weight' => 100],
            ],
        ])
        ->assertOk();

    $category = ClassGradingCategory::query()->where('class_id', $this->collegeClass->id)->firstOrFail();

    $post = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Midterm Quiz',
        'type' => ClassPostType::Quiz->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'total_points' => 20,
        'grading_category_id' => $category->id,
        'term_period_key' => 'midterm',
    ]);

    foreach ([[$this->student1, 19], [$this->student2, 18]] as [$student, $pts]) {
        ClassPostSubmission::query()->create([
            'class_post_id' => $post->id,
            'student_id' => $student->id,
            'content' => 'Done',
            'status' => 'graded',
            'points' => $pts,
            'submitted_at' => now(),
            'graded_at' => now(),
        ]);
    }

    $this->actingAs($this->facultyUser)
        ->getJson(route('faculty.classes.grades.sync-preview', $this->collegeClass).'?term_period_key=midterm')
        ->assertOk()
        ->assertJsonPath('data.summary.will_update', 1)
        ->assertJsonPath('data.summary.skipped_locked', 1);

    $this->actingAs($this->facultyUser)
        ->postJson(route('faculty.classes.grades.sync-from-classwork', $this->collegeClass), [
            'term_period_key' => 'midterm',
        ])
        ->assertOk()
        ->assertJsonPath('data.updated_count', 1)
        ->assertJsonPath('data.skipped_locked_count', 1);

    expect((float) $this->enrollment1->fresh()->total_average)->toBe(88.0)
        ->and((float) $this->enrollment2->fresh()->midterm_grade)->toBe(90.0);
});

it('allows SHS teachers to configure Layer 2 classwork gradebook while keeping official term mutation and sync 403 LIS_MANAGED', function (): void {
    $track = ShsTrack::factory()->create();
    $strand = ShsStrand::factory()->create(['track_id' => $track->id]);

    $shsClass = Classes::factory()->create([
        'school_id' => $this->school->id,
        'faculty_id' => (string) $this->faculty->id,
        'shs_track_id' => $track->id,
        'shs_strand_id' => $strand->id,
        'subject_code' => 'SHS-STEM-1',
        'classification' => 'shs',
        'section' => 'STEM-11A',
        'school_year' => $this->collegeClass->school_year,
        'semester' => 1,
    ]);

    $shsEnrollment = ClassEnrollment::factory()->create([
        'school_id' => $this->school->id,
        'class_id' => $shsClass->id,
        'student_id' => $this->student1->id,
        'status' => true,
        'enrollment_status' => ClassEnrollment::STATUS_ENROLLED,
    ]);

    $this->actingAs($this->facultyUser)
        ->get(route('faculty.classes.show', $shsClass))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('is_shs', true)
            ->has('class_grading_setup.categories')
            ->has('classwork_gradebook.rows', 1)
        );

    $this->actingAs($this->facultyUser)
        ->putJson(route('faculty.classes.grading-setup.update', $shsClass), [
            'preset_key' => 'deped_shs',
            'score_entry_mode' => 'raw_points',
            'transmutation_enabled' => true,
            'categories' => [
                ['key' => 'written_work', 'label' => 'Written Work', 'weight' => 25],
                ['key' => 'performance_task', 'label' => 'Performance Task', 'weight' => 50],
                ['key' => 'quarterly_assessment', 'label' => 'Quarterly Assessment', 'weight' => 25],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.preset_key', 'deped_shs')
        ->assertJsonPath('data.transmutation_enabled', true);

    $wwCategory = ClassGradingCategory::query()
        ->where('class_id', $shsClass->id)
        ->where('key', 'written_work')
        ->firstOrFail();

    $post = ClassPost::query()->create([
        'class_id' => $shsClass->id,
        'title' => 'SHS WW 1',
        'type' => ClassPostType::Activity->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'total_points' => 20,
        'grading_category_id' => $wwCategory->id,
    ]);

    ClassPostSubmission::query()->create([
        'class_post_id' => $post->id,
        'student_id' => $this->student1->id,
        'content' => 'Submitted activity',
        'status' => 'graded',
        'points' => 16, // 80% raw -> transmuted = 75 + ((80-60)/40)*25 = 87.5
        'submitted_at' => now(),
        'graded_at' => now(),
    ]);

    $gradebook = app(ClassGradingService::class)->buildGradebook($shsClass);
    expect($gradebook['students'][0]['overall_percentage'])->toBe(80.0)
        ->and($gradebook['students'][0]['transmuted_percentage'])->toBe(87.5)
        ->and($gradebook['students'][0]['proposed_grade'])->toBe(87.5);

    // Official term sheet mutation, submit, and sync remain blocked
    $this->actingAs($this->facultyUser)
        ->putJson(route('faculty.classes.grades.update', $shsClass), [
            'grades' => [['enrollment_id' => $shsEnrollment->id, 'prelim' => 90]],
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'LIS_MANAGED');

    $this->actingAs($this->facultyUser)
        ->postJson(route('faculty.classes.grades.submit', $shsClass), [])
        ->assertStatus(403)
        ->assertJsonPath('code', 'LIS_MANAGED');

    $this->actingAs($this->facultyUser)
        ->postJson(route('faculty.classes.grades.sync-from-classwork', $shsClass), [
            'term_period_key' => 'final',
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'LIS_MANAGED');
});

it('validates Layer 2 weights, modes, treat_missing_as_zero before drop_lowest, excused exclusion, and symbolic sync', function (): void {
    // Reject weights not summing to 100
    $this->actingAs($this->facultyUser)
        ->putJson(route('faculty.classes.grading-setup.update', $this->collegeClass), [
            'preset_key' => 'custom',
            'score_entry_mode' => 'raw_points',
            'categories' => [
                ['key' => 'quizzes', 'label' => 'Quizzes', 'weight' => 40],
                ['key' => 'exams', 'label' => 'Exams', 'weight' => 40],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['categories']);

    // Configure drop_lowest + treat_missing_as_zero + allow_excused
    $this->actingAs($this->facultyUser)
        ->putJson(route('faculty.classes.grading-setup.update', $this->collegeClass), [
            'preset_key' => 'custom',
            'score_entry_mode' => 'raw_points',
            'drop_lowest_enabled' => true,
            'treat_missing_as_zero' => true,
            'allow_excused' => true,
            'categories' => [
                ['key' => 'quizzes', 'label' => 'Quizzes', 'weight' => 100, 'drop_lowest_count' => 1],
            ],
        ])
        ->assertOk();

    $cat = ClassGradingCategory::query()->where('class_id', $this->collegeClass->id)->firstOrFail();

    // 3 past-due quizzes + 1 ungraded (null total_points)
    $q1 = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Quiz 1',
        'type' => ClassPostType::Quiz->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'total_points' => 10,
        'due_at' => now()->subDays(2),
        'grading_category_id' => $cat->id,
        'term_period_key' => 'final',
    ]);
    $q2 = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Quiz 2',
        'type' => ClassPostType::Quiz->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'total_points' => 10,
        'due_at' => now()->subDay(),
        'grading_category_id' => $cat->id,
        'term_period_key' => 'final',
    ]);
    $q3 = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Quiz 3 (Excused for student 1, missing for student 2)',
        'type' => ClassPostType::Quiz->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'total_points' => 10,
        'due_at' => now()->subHours(2),
        'grading_category_id' => $cat->id,
        'term_period_key' => 'final',
    ]);
    $ungraded = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Ungraded Reflection',
        'type' => ClassPostType::Activity->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'total_points' => null,
        'grading_category_id' => $cat->id,
        'term_period_key' => 'final',
    ]);

    // Student 1: q1 = 10/10 (100%), q2 = 6/10 (60%), q3 = excused, ungraded = 5 -> drop lowest (60%) -> avg = 100%
    ClassPostSubmission::query()->create(['class_post_id' => $q1->id, 'student_id' => $this->student1->id, 'content' => 'ok', 'status' => 'graded', 'points' => 10, 'submitted_at' => now(), 'graded_at' => now()]);
    ClassPostSubmission::query()->create(['class_post_id' => $q2->id, 'student_id' => $this->student1->id, 'content' => 'ok', 'status' => 'graded', 'points' => 6, 'submitted_at' => now(), 'graded_at' => now()]);
    ClassPostSubmission::query()->create(['class_post_id' => $q3->id, 'student_id' => $this->student1->id, 'content' => null, 'status' => 'graded', 'is_excused' => true, 'points' => null, 'submitted_at' => now(), 'graded_at' => now()]);
    ClassPostSubmission::query()->create(['class_post_id' => $ungraded->id, 'student_id' => $this->student1->id, 'content' => 'ok', 'status' => 'graded', 'points' => 5, 'submitted_at' => now(), 'graded_at' => now()]);

    // Student 2: q1 = 8/10 (80%), q2 = 8/10 (80%), q3 = missing (0% before drop_lowest) -> drops 0% -> avg = 80%
    ClassPostSubmission::query()->create(['class_post_id' => $q1->id, 'student_id' => $this->student2->id, 'content' => 'ok', 'status' => 'graded', 'points' => 8, 'submitted_at' => now(), 'graded_at' => now()]);
    ClassPostSubmission::query()->create(['class_post_id' => $q2->id, 'student_id' => $this->student2->id, 'content' => 'ok', 'status' => 'graded', 'points' => 8, 'submitted_at' => now(), 'graded_at' => now()]);

    $service = app(ClassGradingService::class);
    $book = $service->buildGradebook($this->collegeClass, 'final');
    $s1Row = collect($book['students'])->firstWhere('student_id', $this->student1->id);
    $s2Row = collect($book['students'])->firstWhere('student_id', $this->student2->id);

    expect($s1Row['overall_percentage'])->toBe(100.0)
        ->and($s2Row['overall_percentage'])->toBe(80.0);

    // Existing scores must never be reinterpreted when changing score entry mode.
    $this->actingAs($this->facultyUser)
        ->putJson(route('faculty.classes.grading-setup.update', $this->collegeClass), [
            'preset_key' => 'custom',
            'score_entry_mode' => 'percentage',
            'categories' => [
                ['id' => $cat->id, 'key' => 'quizzes', 'label' => 'Quizzes', 'weight' => 100],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['score_entry_mode']);

    expect($service->getSetup($this->collegeClass)['score_entry_mode'])->toBe('raw_points');

    ClassPostSubmission::query()->whereIn('class_post_id', [$q1->id, $q2->id, $q3->id, $ungraded->id])->delete();

    // Switch to percentage mode on unscored work.
    $this->actingAs($this->facultyUser)
        ->putJson(route('faculty.classes.grading-setup.update', $this->collegeClass), [
            'preset_key' => 'custom',
            'score_entry_mode' => 'percentage',
            'categories' => [
                ['id' => $cat->id, 'key' => 'quizzes', 'label' => 'Quizzes', 'weight' => 100],
            ],
        ])
        ->assertOk();

    $pctPost = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Percentage Activity',
        'type' => ClassPostType::Activity->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'total_points' => null,
        'grading_category_id' => $cat->id,
        'term_period_key' => 'prelim',
    ]);
    ClassPostSubmission::query()->create(['class_post_id' => $pctPost->id, 'student_id' => $this->student1->id, 'content' => 'ok', 'status' => 'graded', 'points' => 92.5, 'submitted_at' => now(), 'graded_at' => now()]);

    $pctBook = $service->buildGradebook($this->collegeClass, 'prelim');
    expect(collect($pctBook['students'])->firstWhere('student_id', $this->student1->id)['overall_percentage'])->toBe(92.5);

    ClassPostSubmission::query()->where('class_post_id', $pctPost->id)->delete();

    // Switch school to 1.00-5.00 and school_scale entry mode.
    $gradingSystem = app(GradingSystemService::class);
    $gradingSystem->publishForSchool($this->school, [
        ...$gradingSystem->defaults(),
        'numeric_min' => 1.0,
        'numeric_max' => 5.0,
        'direction' => 'lower_is_better',
        'bands' => [
            ['id' => 'pass', 'label' => 'Pass', 'min' => 1.0, 'max' => 3.0, 'symbol' => null, 'outcome' => 'pass', 'quality_points' => 3.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Fail', 'min' => 3.0001, 'max' => 5.0, 'symbol' => null, 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 1],
        ],
    ], author: $this->facultyUser);

    $this->actingAs($this->facultyUser)
        ->putJson(route('faculty.classes.grading-setup.update', $this->collegeClass), [
            'preset_key' => 'custom',
            'score_entry_mode' => 'school_scale',
            'categories' => [
                ['id' => $cat->id, 'key' => 'quizzes', 'label' => 'Quizzes', 'weight' => 100],
            ],
        ])
        ->assertOk();

    // Direct school-scale entry must round-trip unchanged.
    ClassPostSubmission::query()->create(['class_post_id' => $pctPost->id, 'student_id' => $this->student1->id, 'content' => 'ok', 'status' => 'graded', 'points' => 2.0, 'submitted_at' => now(), 'graded_at' => now()]);

    $scaleBook = $service->buildGradebook($this->collegeClass, 'prelim');
    $s1Scale = collect($scaleBook['students'])->firstWhere('student_id', $this->student1->id);
    expect($s1Scale['overall_percentage'])->toBe(87.5)
        ->and($s1Scale['proposed_grade'])->toBe(2.0);

    foreach ([1.0, 2.0, 3.0] as $grade) {
        $percentage = $service->normalizeSubmissionToPercentage($grade, $pctPost, 'school_scale', $scaleBook['grading_policy']);
        $evaluation = $service->percentageToPolicyScale($percentage, $scaleBook['grading_policy']);

        expect($evaluation['numeric_grade'])->toBe($grade)
            ->and($evaluation['outcome'])->toBe('pass');
    }

    ClassPostSubmission::query()->where('class_post_id', $pctPost->id)->delete();

    // Switch school to symbolic policy & verify symbolic sync-from-classwork
    $gradingSystem->publishForSchool($this->school, [
        ...$gradingSystem->defaults(),
        'input_type' => 'symbol',
        'bands' => [
            ['id' => 'dist', 'symbol' => 'D', 'label' => 'Distinction', 'outcome' => 'pass', 'min' => null, 'max' => null, 'quality_points' => 4.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'pass', 'symbol' => 'P', 'label' => 'Pass', 'outcome' => 'pass', 'min' => null, 'max' => null, 'quality_points' => 2.0, 'color' => 'success', 'sort_order' => 1],
            ['id' => 'ref', 'symbol' => 'R', 'label' => 'Refer', 'outcome' => 'fail', 'min' => null, 'max' => null, 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 2],
        ],
        'components' => [],
    ], author: $this->facultyUser);

    $this->actingAs($this->facultyUser)
        ->putJson(route('faculty.classes.grading-setup.update', $this->collegeClass), [
            'preset_key' => 'custom',
            'score_entry_mode' => 'percentage',
            'categories' => [
                ['id' => $cat->id, 'key' => 'quizzes', 'label' => 'Quizzes', 'weight' => 100],
            ],
        ])
        ->assertOk();

    ClassPostSubmission::query()
        ->whereIn('class_post_id', [$q1->id, $q2->id, $q3->id, $ungraded->id])
        ->delete();
    ClassPost::query()->whereIn('id', [$q1->id, $q2->id, $q3->id, $ungraded->id])->delete();

    ClassPostSubmission::query()->create(['class_post_id' => $pctPost->id, 'student_id' => $this->student1->id, 'content' => 'ok', 'status' => 'graded', 'points' => 96.0, 'submitted_at' => now(), 'graded_at' => now()]);

    $this->actingAs($this->facultyUser)
        ->postJson(route('faculty.classes.grades.sync-from-classwork', $this->collegeClass), [
            'term_period_key' => 'overall',
        ])
        ->assertOk()
        ->assertJsonPath('data.updated_count', 1);

    $synced1 = $this->enrollment1->fresh();
    expect($synced1->grade_symbol)->toBe('D')
        ->and($synced1->grade_outcome)->toBe('pass')
        ->and((float) $synced1->grade_quality_points)->toBe(4.0)
        ->and($synced1->total_average)->toBeNull();
});

it('enforces class_id-scoped Topics CRUD and reorder validation', function (): void {
    $otherClass = Classes::factory()->create([
        'school_id' => $this->school->id,
        'faculty_id' => (string) $this->faculty->id,
        'classification' => 'college',
        'school_year' => $this->collegeClass->school_year,
        'semester' => 1,
    ]);
    $foreignTopic = ClassTopic::query()->create([
        'class_id' => $otherClass->id,
        'title' => 'Foreign Module',
        'sort_order' => 0,
    ]);

    $t1Res = $this->actingAs($this->facultyUser)
        ->postJson(route('faculty.classes.topics.store', $this->collegeClass), [
            'title' => 'Module 1: Foundations',
            'description' => 'Core readings',
        ])
        ->assertCreated();
    $topic1Id = $t1Res->json('data.id');

    $t2Res = $this->actingAs($this->facultyUser)
        ->postJson(route('faculty.classes.topics.store', $this->collegeClass), [
            'title' => 'Module 2: Practice',
        ])
        ->assertCreated();
    $topic2Id = $t2Res->json('data.id');

    $this->actingAs($this->facultyUser)
        ->putJson(route('faculty.classes.topics.update', [$this->collegeClass, $topic1Id]), [
            'title' => 'Module 1: Foundations Updated',
            'is_collapsed' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.title', 'Module 1: Foundations Updated')
        ->assertJsonPath('data.is_collapsed', true);

    // Reject foreign topic_id on post store
    $this->actingAs($this->facultyUser)
        ->post(route('faculty.classes.posts.store', $this->collegeClass), [
            'title' => 'Invalid Topic Post',
            'type' => 'assignment',
            'topic_id' => $foreignTopic->id,
        ])
        ->assertSessionHasErrors(['topic_id']);

    // Reject foreign topic_ids on reorder
    $this->actingAs($this->facultyUser)
        ->postJson(route('faculty.classes.topics.reorder', $this->collegeClass), [
            'topic_ids' => [$topic2Id, $foreignTopic->id],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['topic_ids']);

    // Valid reorder
    $this->actingAs($this->facultyUser)
        ->postJson(route('faculty.classes.topics.reorder', $this->collegeClass), [
            'topic_ids' => [$topic2Id, $topic1Id],
        ])
        ->assertOk()
        ->assertJsonPath('data.0.id', $topic2Id)
        ->assertJsonPath('data.1.id', $topic1Id);

    // Deleting topic nulls post.topic_id
    $post = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'topic_id' => $topic1Id,
        'title' => 'Linked Post',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
    ]);

    $this->actingAs($this->facultyUser)
        ->deleteJson(route('faculty.classes.topics.destroy', [$this->collegeClass, $topic1Id]))
        ->assertOk();

    expect($post->fresh()->topic_id)->toBeNull();
});

it('supports activity/quiz/assignment submissions, unsubmit & attempts, decimal/rubric grading, missing/excuse, POST+_method=PUT attachments, and class/private comments', function (): void {
    // 1. Create post with attachment, then clear attachments via POST + _method=PUT + attachments_present=1
    $file = UploadedFile::fake()->create('syllabus.pdf', 128, 'application/pdf');
    $this->actingAs($this->facultyUser)
        ->post(route('faculty.classes.posts.store', $this->collegeClass), [
            'title' => 'Lab Activity 1',
            'type' => 'activity',
            'publication_status' => 'published',
            'due_at' => now()->addDays(2)->toIso8601String(),
            'late_policy' => LatePolicy::Block->value,
            'allow_unsubmit' => true,
            'total_points' => null,
            'rubric' => [
                [
                    'title' => 'Completeness',
                    'points' => 10,
                    'levels' => [
                        ['title' => 'Full', 'description' => 'All parts done'],
                        ['title' => 'Partial', 'description' => 'Half done'],
                    ],
                ],
            ],
            'files' => [$file],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $post = ClassPost::query()->where('class_id', $this->collegeClass->id)->firstOrFail();
    expect($post->attachments)->toHaveCount(1)
        ->and($post->total_points)->toBeNull();

    // Clear attachments via POST + _method=PUT + attachments_present=1 (no start_date needed)
    $this->actingAs($this->facultyUser)
        ->post(route('faculty.classes.posts.update', [$this->collegeClass, $post]), [
            '_method' => 'PUT',
            'title' => 'Lab Activity 1 Edited',
            'type' => 'activity',
            'attachments_present' => '1',
            'attachments' => [],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($post->fresh()->attachments)->toBe([])
        ->and($post->fresh()->title)->toBe('Lab Activity 1 Edited');

    // 2. Quiz post with future due_at & block policy -> student1 submits, unsubmits, resubmits -> 2 attempts!
    $quizPost = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Unit Quiz 1',
        'type' => ClassPostType::Quiz->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'due_at' => now()->addHour(),
        'late_policy' => LatePolicy::Block->value,
        'allow_unsubmit' => true,
        'total_points' => 20,
    ]);

    $this->actingAs($this->studentUser1)
        ->post(route('student.classes.posts.submit', [$this->collegeClass, $quizPost]), [
            'content' => 'First quiz attempt',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    // Unsubmit allowed before due_at even when late_policy = block
    $this->actingAs($this->studentUser1)
        ->post(route('student.classes.posts.unsubmit', [$this->collegeClass, $quizPost]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->actingAs($this->studentUser1)
        ->post(route('student.classes.posts.submit', [$this->collegeClass, $quizPost]), [
            'content' => 'Second quiz attempt',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $submission = ClassPostSubmission::query()
        ->where('class_post_id', $quizPost->id)
        ->where('student_id', $this->student1->id)
        ->with('attempts')
        ->firstOrFail();

    expect($submission->attempt_number)->toBe(2)
        ->and($submission->attempts)->toHaveCount(2);

    // Move due_at into the past and verify late_policy = block rejects unsubmit
    $quizPost->update(['due_at' => now()->subMinute()]);
    $this->actingAs($this->studentUser1)
        ->post(route('student.classes.posts.unsubmit', [$this->collegeClass, $quizPost]))
        ->assertSessionHasErrors(['due_at']);

    // 3. Teacher grades with decimal points + rubric_scores + feedback
    $this->actingAs($this->facultyUser)
        ->postJson(route('faculty.classes.posts.submissions.grade', [$this->collegeClass, $quizPost, $submission]), [
            'points' => 17.75,
            'feedback' => 'Strong second attempt.',
            'rubric_scores' => [
                ['criterion_index' => 0, 'title' => 'Accuracy', 'points' => 17.75, 'max_points' => 20, 'level_title' => 'Proficient'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.points', 17.75)
        ->assertJsonPath('data.feedback', 'Strong second attempt.');

    // 4. Missing students includes student2, then faculty excuses student2
    $this->actingAs($this->facultyUser)
        ->getJson(route('faculty.classes.posts.submissions', [$this->collegeClass, $quizPost]))
        ->assertOk()
        ->assertJsonCount(1, 'submissions')
        ->assertJsonCount(1, 'missing_students')
        ->assertJsonPath('missing_students.0.student_db_id', $this->student2->id);

    $this->actingAs($this->facultyUser)
        ->postJson(route('faculty.classes.posts.submissions.excuse', [$this->collegeClass, $quizPost]), [
            'student_id' => $this->student2->id,
            'is_excused' => true,
            'feedback' => 'Medical excuse verified.',
        ])
        ->assertOk()
        ->assertJsonPath('data.is_excused', true);

    // 5. Class + private comments visibility & authorization
    $this->actingAs($this->studentUser1)
        ->postJson(route('student.classes.posts.comments.store', [$this->collegeClass, $quizPost]), [
            'body' => 'Public class question',
            'visibility' => 'class',
        ])
        ->assertCreated();

    $privCommentRes = $this->actingAs($this->studentUser1)
        ->postJson(route('student.classes.posts.comments.store', [$this->collegeClass, $quizPost]), [
            'body' => 'Private note to teacher',
            'visibility' => 'private',
        ])
        ->assertCreated();
    $privCommentId = $privCommentRes->json('data.id');

    $this->actingAs($this->facultyUser)
        ->postJson(route('faculty.classes.posts.comments.store', [$this->collegeClass, $quizPost]), [
            'body' => 'Private reply to Ada',
            'visibility' => 'private',
            'student_id' => $this->student1->id,
        ])
        ->assertCreated();

    // Student 2 sees public class comment ONLY (cannot see student 1's private thread)
    $this->actingAs($this->studentUser2)
        ->get(route('student.classes.show', $this->collegeClass))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('topics')
            ->has('classwork_grades.items')
            ->where('posts', function ($posts) use ($quizPost): bool {
                $target = collect($posts)->firstWhere('id', $quizPost->id);

                return is_array($target)
                    && collect($target['comments'] ?? [])->pluck('body')->all() === ['Public class question'];
            })
        );

    // Student 2 cannot delete Student 1's private comment
    $this->actingAs($this->studentUser2)
        ->deleteJson(route('student.classes.posts.comments.destroy', [$this->collegeClass, $quizPost, $privCommentId]))
        ->assertStatus(403);

    // Faculty can delete comment
    $this->actingAs($this->facultyUser)
        ->deleteJson(route('faculty.classes.posts.comments.destroy', [$this->collegeClass, $quizPost, $privCommentId]))
        ->assertOk();

    expect(ClassComment::query()->find($privCommentId))->toBeNull();
});

it('clears nullable post fields when empty strings are sent on web and mobile post edits', function (): void {
    $topic = ClassTopic::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Unit 1',
        'sort_order' => 0,
    ]);

    $setup = app(ClassGradingService::class)->getSetup($this->collegeClass);
    $categoryId = $setup['categories'][0]['id'];

    $post = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'topic_id' => $topic->id,
        'title' => 'Editable Assignment',
        'content' => 'Initial content',
        'type' => 'assignment',
        'publication_status' => 'published',
        'status' => 'backlog',
        'total_points' => 100,
        'grading_category_id' => $categoryId,
        'term_period_key' => 'prelim',
        'due_date' => now()->addDays(3)->toDateString(),
        'due_at' => now()->addDays(3),
        'late_policy' => 'mark_late',
    ]);

    // 1. Web edit clears nullable fields via empty strings
    $this->actingAs($this->facultyUser)
        ->post(route('faculty.classes.posts.update', [$this->collegeClass, $post]), [
            '_method' => 'PUT',
            'title' => 'Editable Assignment (Cleared via Web)',
            'content' => 'Updated content',
            'type' => 'assignment',
            'publication_status' => 'published',
            'topic_id' => '',
            'total_points' => '',
            'grading_category_id' => '',
            'term_period_key' => '',
            'due_at' => '',
            'due_date' => '',
        ])
        ->assertRedirect();

    $post->refresh();
    expect($post->title)->toBe('Editable Assignment (Cleared via Web)')
        ->and($post->topic_id)->toBeNull()
        ->and($post->total_points)->toBeNull()
        ->and($post->grading_category_id)->toBeNull()
        ->and($post->term_period_key)->toBeNull()
        ->and($post->due_at)->toBeNull()
        ->and($post->due_date)->toBeNull();

    // Re-populate fields, then verify Mobile API edit also clears them via _method=PUT + empty strings
    $post->update([
        'topic_id' => $topic->id,
        'total_points' => 50,
        'grading_category_id' => $categoryId,
        'term_period_key' => 'midterm',
        'due_date' => now()->addDays(5)->toDateString(),
        'due_at' => now()->addDays(5),
    ]);

    Sanctum::actingAs($this->facultyUser, ['mobile:read', 'mobile:write']);

    $this->post("/api/v1/faculty/classes/{$this->collegeClass->id}/posts/{$post->id}", [
        '_method' => 'PUT',
        'title' => 'Editable Assignment (Cleared via Mobile)',
        'content' => 'Mobile updated',
        'type' => 'assignment',
        'publication_status' => 'published',
        'topic_id' => '',
        'total_points' => '',
        'grading_category_id' => '',
        'term_period_key' => '',
        'due_at' => '',
        'due_date' => '',
        'late_policy' => '',
    ])
        ->assertOk()
        ->assertJsonPath('data.title', 'Editable Assignment (Cleared via Mobile)')
        ->assertJsonPath('data.topic_id', null)
        ->assertJsonPath('data.total_points', null)
        ->assertJsonPath('data.grading_category_id', null)
        ->assertJsonPath('data.term_period_key', null)
        ->assertJsonPath('data.due_at', null);

    $post->refresh();
    expect($post->topic_id)->toBeNull()
        ->and($post->total_points)->toBeNull()
        ->and($post->grading_category_id)->toBeNull()
        ->and($post->term_period_key)->toBeNull()
        ->and($post->due_at)->toBeNull()
        ->and($post->due_date)->toBeNull()
        ->and($post->late_policy)->toBeNull();
});

it('keeps proposed_symbol null across buildGradebook, studentClassworkGrades, and previewSync when a numeric policy has leftover band symbols', function (): void {
    $gradingSystem = app(GradingSystemService::class);
    $gradingSystem->publishForSchool($this->school, [
        ...$gradingSystem->defaults(),
        'name' => 'Numeric With Leftover Band Symbols',
        'input_type' => 'numeric',
        'numeric_min' => 0.0,
        'numeric_max' => 100.0,
        'direction' => 'higher_is_better',
        'decimal_places' => 2,
        'bands' => [
            ['id' => 'pass', 'label' => 'Passing', 'symbol' => 'A', 'min' => 75.0, 'max' => 100.0, 'outcome' => 'pass', 'quality_points' => 4.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Failing', 'symbol' => 'F', 'min' => 0.0, 'max' => 74.999, 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 1],
        ],
    ], author: $this->facultyUser);

    $service = app(ClassGradingService::class);
    $service->updateSetup($this->collegeClass, [
        'preset_key' => 'custom',
        'score_entry_mode' => 'raw_points',
        'categories' => [
            ['key' => 'cw', 'label' => 'Coursework', 'weight' => 100],
        ],
    ], $this->facultyUser);

    $category = ClassGradingCategory::query()->where('class_id', $this->collegeClass->id)->firstOrFail();

    $post = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Midterm Project',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'total_points' => 100,
        'grading_category_id' => $category->id,
        'term_period_key' => 'midterm',
    ]);

    ClassPostSubmission::query()->create([
        'class_post_id' => $post->id,
        'student_id' => $this->student1->id,
        'content' => 'Submitted project',
        'status' => 'graded',
        'points' => 92,
        'submitted_at' => now(),
        'graded_at' => now(),
    ]);

    $gradebook = $service->buildGradebook($this->collegeClass, 'midterm');
    $studentRow = collect($gradebook['students'])->firstWhere('student_id', $this->student1->id);

    expect($studentRow)->not->toBeNull()
        ->and($studentRow['proposed_grade'])->toBe(92.0)
        ->and($studentRow['proposed_symbol'])->toBeNull()
        ->and($studentRow['proposed_outcome'])->toBe('pass');

    $studentGrades = $service->studentClassworkGrades($this->collegeClass, $this->student1);
    expect($studentGrades['proposed_grade'])->toBe(92.0)
        ->and($studentGrades['proposed_symbol'])->toBeNull()
        ->and($studentGrades['proposed_outcome'])->toBe('pass');

    $preview = $service->previewSync($this->collegeClass, 'midterm');
    $previewRow = collect($preview['rows'])->firstWhere('enrollment_id', $this->enrollment1->id);

    expect($previewRow)->not->toBeNull()
        ->and($previewRow['proposed_term_score'])->toBe(92.0)
        ->and($previewRow['proposed_symbol'])->toBeNull()
        ->and($previewRow['will_update'])->toBeTrue();
});

it('does not reinterpret percentage entry as raw assignment points', function (): void {
    $post = new ClassPost(['total_points' => 20]);
    $service = app(ClassGradingService::class);

    expect($service->normalizeSubmissionToPercentage(80.0, $post, 'percentage', []))->toBe(80.0)
        ->and($service->normalizeSubmissionToPercentage(16.0, $post, 'raw_points', []))->toBe(80.0);
});

it('excludes individually assigned classwork from other students gradebooks', function (): void {
    $post = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Individual assignment',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'total_points' => 20,
        'audience_mode' => 'specific_students',
        'assigned_student_ids' => [$this->enrollment1->id],
    ]);
    $service = app(ClassGradingService::class);

    expect(collect($service->studentClassworkGrades($this->collegeClass, $this->student1)['items'])->pluck('post_id')->all())->toContain($post->id)
        ->and(collect($service->studentClassworkGrades($this->collegeClass, $this->student2)['items'])->pluck('post_id')->all())->not->toContain($post->id);
});

it('rejects invalid missing scores without creating a submission and enforces the assignment audience', function (): void {
    $post = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Individual activity score',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'total_points' => 20,
        'audience_mode' => 'specific_students',
        'assigned_student_ids' => [$this->enrollment1->id],
    ]);

    $this->actingAs($this->facultyUser)
        ->postJson(route('faculty.classes.posts.submissions.excuse', [$this->collegeClass, $post]), [
            'student_id' => $this->student1->id,
            'is_excused' => false,
            'points' => 21,
        ])
        ->assertUnprocessable();

    $this->postJson(route('faculty.classes.posts.submissions.excuse', [$this->collegeClass, $post]), [
        'student_id' => $this->student2->id,
        'is_excused' => true,
    ])->assertUnprocessable();

    expect(ClassPostSubmission::query()->where('class_post_id', $post->id)->doesntExist())->toBeTrue();
});

it('does not count ungraded future assignments as zero when another student is graded early', function (): void {
    $service = app(ClassGradingService::class);
    $setup = $service->updateSetup($this->collegeClass, [
        'preset_key' => 'custom',
        'score_entry_mode' => 'raw_points',
        'treat_missing_as_zero' => true,
        'categories' => [
            ['key' => 'activities', 'label' => 'Activities', 'weight' => 100],
        ],
    ]);

    $post = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Future assignment',
        'type' => ClassPostType::Assignment->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'total_points' => 20,
        'due_at' => now()->addDay(),
        'grading_category_id' => $setup['categories'][0]['id'],
    ]);

    ClassPostSubmission::query()->create([
        'class_post_id' => $post->id,
        'student_id' => $this->student1->id,
        'status' => 'graded',
        'points' => 20,
        'submitted_at' => now(),
        'graded_at' => now(),
    ]);

    $book = $service->buildGradebook($this->collegeClass);
    expect(collect($book['students'])->firstWhere('student_id', $this->student2->id)['overall_percentage'])->toBeNull();

    $post->update(['due_at' => now()->subDay()]);
    $book = $service->buildGradebook($this->collegeClass);
    expect(collect($book['students'])->firstWhere('student_id', $this->student2->id)['overall_percentage'])->toBe(0.0);
});

it('syncs a historical final term key to the configured finals component without losing grades', function (): void {
    $gradingSystem = app(GradingSystemService::class);
    $gradingSystem->publishForSchool($this->school, [
        ...$gradingSystem->defaults(),
        'components' => [
            ['key' => 'prelim', 'label' => 'Prelim', 'weight' => 30, 'required' => true],
            ['key' => 'midterm', 'label' => 'Midterm', 'weight' => 30, 'required' => true],
            ['key' => 'finals', 'label' => 'Finals', 'weight' => 40, 'required' => true],
        ],
    ], author: $this->facultyUser);

    $service = app(ClassGradingService::class);
    $setup = $service->updateSetup($this->collegeClass, [
        'preset_key' => 'custom',
        'score_entry_mode' => 'raw_points',
        'categories' => [
            ['key' => 'activities', 'label' => 'Activities', 'weight' => 100],
        ],
    ]);

    $this->enrollment1->update([
        'prelim_grade' => 80,
        'midterm_grade' => 90,
        'finals_grade' => 75,
        'grading_components' => ['prelim' => 80, 'midterm' => 90, 'final' => 75],
    ]);

    $post = ClassPost::query()->create([
        'class_id' => $this->collegeClass->id,
        'title' => 'Legacy final exam',
        'type' => ClassPostType::Quiz->value,
        'publication_status' => ClassPostPublicationStatus::Published->value,
        'total_points' => 100,
        'term_period_key' => 'final',
        'grading_category_id' => $setup['categories'][0]['id'],
    ]);
    ClassPostSubmission::query()->create([
        'class_post_id' => $post->id,
        'student_id' => $this->student1->id,
        'status' => 'graded',
        'points' => 90,
        'submitted_at' => now(),
        'graded_at' => now(),
    ]);

    $preview = $service->previewSync($this->collegeClass, 'finals');
    $row = collect($preview['rows'])->firstWhere('enrollment_id', $this->enrollment1->id);
    expect($row['current_term_score'])->toBe(75.0)
        ->and($row['proposed_term_score'])->toBe(90.0);

    $service->syncToOfficial($this->collegeClass, 'final', [$this->enrollment1->id], $this->facultyUser);
    $fresh = $this->enrollment1->fresh();
    expect((float) $fresh->finals_grade)->toBe(90.0)
        ->and((float) $fresh->total_average)->toBe(87.0)
        ->and((float) $fresh->grading_components['finals'])->toBe(90.0);
});
