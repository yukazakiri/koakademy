<?php

declare(strict_types=1);

use App\Contracts\AssessmentFormPdfRenderer;
use App\Enums\EnrollStat;
use App\Enums\UserRole;
use App\Jobs\SendAssessmentNotificationJob;
use App\Models\Classes;
use App\Models\Course;
use App\Models\Department;
use App\Models\EnrollmentDiscount;
use App\Models\GeneralSetting;
use App\Models\Resource;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AssessmentFormDataService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    if (! Schema::hasTable('additional_fees')) {
        Schema::create('additional_fees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('enrollment_id');
            $table->string('fee_name');
            $table->decimal('amount', 10, 2);
            $table->boolean('is_separate_transaction')->default(false);
            $table->string('transaction_number')->nullable();
            $table->timestamps();
        });
    }

    if (Schema::hasTable('resources')) {
        Schema::table('resources', function (Blueprint $table): void {
            if (! Schema::hasColumn('resources', 'file_name')) {
                $table->string('file_name')->nullable();
            }

            if (! Schema::hasColumn('resources', 'disk')) {
                $table->string('disk')->nullable();
            }

            if (! Schema::hasColumn('resources', 'metadata')) {
                $table->json('metadata')->nullable();
            }
        });
    }
});

it('allows administrative users to view the enrollments management page', function (): void {
    $user = User::factory()->create([
        'role' => UserRole::Admin,
    ]);

    $this->actingAs($user)
        ->get(portalUrlForAdministrators('/administrators/enrollments'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/enrollments/index', false)
            ->has('applicantsCount')
            ->has('enrollments')
            ->has('analytics')
            ->has('filters')
            ->has('filament.student_enrollments.index_url')
            ->has('filament.student_enrollments.create_url')
        );
});

it('lists pinned policy enrollments when legacy pipeline settings are absent and rollout is off', function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2024-08-01', 'school_ending_date' => '2025-05-30', 'semester' => 1,
        'more_configs' => [],
    ]);
    $enrollment = StudentEnrollment::factory()->create(['school_year' => '2024 - 2025', 'semester' => 1]);
    $enrollment->forceFill(['workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1])->save();
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $this->actingAs($admin)->get(portalUrlForAdministrators('/administrators/enrollments'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('workflow_setup_required', false)
            ->where('enrollments.data.0.id', $enrollment->id));
});

it('provides exact course identifiers and titles for enrollment filtering', function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2024-08-01',
        'school_ending_date' => '2025-05-30',
        'semester' => 1,
        'more_configs' => [
            'enrollment_pipeline' => [
                'steps' => [
                    [
                        'key' => 'pending',
                        'status' => 'Pending',
                        'label' => 'Pending',
                        'color' => 'amber',
                        'allowed_roles' => ['student'],
                        'action_type' => 'standard',
                    ],
                    [
                        'key' => 'cashier_verification',
                        'status' => 'Verified By Cashier',
                        'label' => 'Verified By Cashier',
                        'color' => 'green',
                        'allowed_roles' => ['cashier'],
                        'action_type' => 'cashier_verification',
                    ],
                ],
                'entry_step_key' => 'pending',
                'completion_step_key' => 'cashier_verification',
            ],
        ],
    ]);

    $user = User::factory()->create(['role' => UserRole::Admin]);
    $course = Course::factory()->create([
        'code' => 'BSIT',
        'title' => 'Bachelor of Science in Information Technology',
    ]);
    $student = Student::factory()->create(['course_id' => $course->id]);

    StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2024 - 2025',
        'semester' => 1,
    ]);

    $this->actingAs($user)
        ->get(portalUrlForAdministrators('/administrators/enrollments'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('enrollments.data.0.course_id', $course->id)
            ->where('enrollments.data.0.course', 'BSIT')
            ->where('enrollments.data.0.course_title', 'Bachelor of Science in Information Technology')
            ->where('filters.course_filter', 'all')
        );
});

it('returns 404 when enrollments path receives a non-numeric identifier', function (): void {
    $user = User::factory()->create([
        'role' => UserRole::Admin,
    ]);

    $this->actingAs($user)
        ->get(portalUrlForAdministrators('/administrators/enrollments/avatar.png'))
        ->assertNotFound();
});

it('supports partial reloads for enrollment table updates', function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2024-08-01',
        'school_ending_date' => '2025-05-30',
        'semester' => 1,
        'more_configs' => [
            'enrollment_pipeline' => [
                'steps' => [
                    [
                        'key' => 'pending',
                        'status' => 'Pending',
                        'label' => 'Pending',
                        'color' => 'amber',
                        'allowed_roles' => ['student'],
                        'action_type' => 'standard',
                    ],
                    [
                        'key' => 'department_review',
                        'status' => 'Verified By Department',
                        'label' => 'Verified By Department',
                        'color' => 'blue',
                        'allowed_roles' => ['admin'],
                        'action_type' => 'department_verification',
                    ],
                    [
                        'key' => 'cashier_verification',
                        'status' => 'Verified By Cashier',
                        'label' => 'Verified By Cashier',
                        'color' => 'green',
                        'allowed_roles' => ['cashier'],
                        'action_type' => 'cashier_verification',
                    ],
                ],
                'entry_step_key' => 'pending',
                'completion_step_key' => 'cashier_verification',
            ],
        ],
    ]);

    $user = User::factory()->create([
        'role' => UserRole::Admin,
    ]);

    $manifest = public_path('build/manifest.json');
    $inertiaVersion = config('app.asset_url')
        ? hash('xxh128', (string) config('app.asset_url'))
        : (file_exists($manifest) ? hash_file('xxh128', $manifest) : '');

    $this->actingAs($user)
        ->get(portalUrlForAdministrators('/administrators/enrollments?search=Jane'), [
            'X-Inertia' => 'true',
            'X-Inertia-Partial-Component' => 'administrators/enrollments/index',
            'X-Inertia-Partial-Data' => 'enrollments,filters',
            'X-Inertia-Version' => $inertiaVersion,
        ])
        ->assertSuccessful()
        ->assertJsonPath('component', 'administrators/enrollments/index')
        ->assertJsonStructure([
            'props' => [
                'enrollments',
                'filters',
            ],
        ])
        ->assertJsonMissingPath('props.analytics')
        ->assertJsonMissingPath('props.applicantsCount');
});

it('shares an absolute avatar URL for authenticated admin data', function (): void {
    $user = User::factory()->create([
        'role' => UserRole::Admin,
        'avatar_url' => 'avatar.png',
    ]);

    $this->actingAs($user)
        ->get(portalUrlForAdministrators('/administrators/enrollments'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('auth.user.avatar', Storage::url('avatar.png'))
        );
});

it('provides accurate enrollment analytics', function (): void {
    // 1. Setup Current Academic Period: SY 2024-2025, Semester 1
    GeneralSetting::factory()->create([
        'school_starting_date' => '2024-08-01',
        'school_ending_date' => '2025-05-30',
        'semester' => 1,
        'more_configs' => [
            'enrollment_pipeline' => [
                'steps' => [
                    [
                        'key' => 'pending',
                        'status' => 'Pending',
                        'label' => 'Pending',
                        'color' => 'amber',
                        'allowed_roles' => ['student'],
                        'action_type' => 'standard',
                    ],
                    [
                        'key' => 'department_review',
                        'status' => 'Verified By Department',
                        'label' => 'Verified By Department',
                        'color' => 'blue',
                        'allowed_roles' => ['admin'],
                        'action_type' => 'department_verification',
                    ],
                    [
                        'key' => 'cashier_verification',
                        'status' => 'Verified By Cashier',
                        'label' => 'Verified By Cashier',
                        'color' => 'green',
                        'allowed_roles' => ['cashier'],
                        'action_type' => 'cashier_verification',
                    ],
                ],
                'entry_step_key' => 'pending',
                'completion_step_key' => 'cashier_verification',
            ],
        ],
    ]);

    $user = User::factory()->create(['role' => UserRole::Admin]);

    // 2. Setup Courses
    $ccsDepartment = Department::factory()->create(['code' => 'CCS', 'name' => 'College of Computer Studies']);
    $cbaDepartment = Department::factory()->create(['code' => 'CBA', 'name' => 'College of Business Administration']);

    $bscs = Course::factory()->create(['code' => 'BSCS', 'department_id' => $ccsDepartment->id]);
    $bsba = Course::factory()->create(['code' => 'BSBA', 'department_id' => $cbaDepartment->id]);

    // 3. Setup Enrollments

    // Group A: Enrolled in Current Period (2024 - 2025, Sem 1) - Total 3
    // 2 BSCS students, 1 BSBA student
    // Year Levels: 1st Year (2), 2nd Year (1)
    StudentEnrollment::factory()->create([
        'school_year' => '2024 - 2025',
        'semester' => 1,
        'status' => 'Verified By Cashier',
        'course_id' => $bscs->id,
        'academic_year' => 1,
    ]);

    StudentEnrollment::factory()->create([
        'school_year' => '2024 - 2025',
        'semester' => 1,
        'status' => 'Verified By Cashier',
        'course_id' => $bscs->id,
        'academic_year' => 1,
    ]);

    StudentEnrollment::factory()->create([
        'school_year' => '2024 - 2025',
        'semester' => 1,
        'status' => 'Verified By Cashier',
        'course_id' => $bsba->id,
        'academic_year' => 2,
    ]);

    // Group B: Enrolled in Previous Period (2023 - 2024, Sem 2) - Total 1
    StudentEnrollment::factory()->create([
        'school_year' => '2023 - 2024',
        'semester' => 2,
        'status' => 'Verified By Cashier',
        'course_id' => $bscs->id,
        'academic_year' => 1,
    ]);

    // Group C: Pending in Current Period (Should not count)
    StudentEnrollment::factory()->create([
        'school_year' => '2024 - 2025',
        'semester' => 1,
        'status' => 'Pending',
        'course_id' => $bscs->id,
        'academic_year' => 1,
    ]);

    // 4. Execute Request
    $this->actingAs($user)
        ->get(portalUrlForAdministrators('/administrators/enrollments'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('administrators/enrollments/index', false)
            ->has('analytics', fn (AssertableInertia $analytics) => $analytics
                ->where('current_semester_count', 3)
                ->where('current_school_year_count', 3)
                ->where('previous_semester_count', 1)
                ->has('by_department', 2)
                ->where('by_year_level', function ($yearLevels) {
                    $year1 = collect($yearLevels)->firstWhere('year_level', 1);
                    $year2 = collect($yearLevels)->firstWhere('year_level', 2);

                    return $year1['count'] === 2 && $year2['count'] === 1;
                })
                ->etc()
            )
        );
});

it('calculates the assessment preview balance from paid transactions', function (): void {
    config(['activitylog.enabled' => false]);

    $user = User::factory()->create(['role' => UserRole::Admin]);

    $course = Course::factory()->create();
    $studentId = fake()->numberBetween(900000, 999999);
    $student = Student::factory()->createQuietly([
        'id' => $studentId,
        'course_id' => $course->id,
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
    ]);

    StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'total_lectures' => 9375,
        'total_laboratory' => 4000,
        'total_miscelaneous_fees' => 3700,
        'total_tuition' => 13375,
        'overall_tuition' => 19075,
        'downpayment' => 3000,
        'total_balance' => 13075,
        'discount' => 0,
        'academic_year' => 2,
    ]);

    $transaction = Transaction::create([
        'description' => 'Downpayment for student Tuition',
        'payment_method' => 'cash',
        'status' => 'completed',
        'transaction_date' => now(),
        'settlements' => [
            'tuition_fee' => 3000,
        ],
        'user_id' => $user->id,
        'school_year' => $enrollment->school_year,
        'semester' => $enrollment->semester,
        'academic_period_source' => Transaction::PERIOD_SOURCE_EXPLICIT,
    ]);

    $transaction->forceFill([
        'created_at' => '2025-12-01 10:00:00',
    ])->save();

    StudentTransaction::create([
        'student_id' => $student->id,
        'transaction_id' => $transaction->id,
        'amount' => 3000,
        'status' => 'completed',
    ]);

    $this->actingAs($user)
        ->getJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/assessment-preview-data"))
        ->assertOk()
        ->assertJsonPath('tuition.total_balance', 16075);

    expect((float) $enrollment->studentTuition()->first()?->total_balance)->toBe(16075.0);
});

it('returns readable structured schedule entries for assessment previews', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $course = Course::factory()->create([
        'lec_per_unit' => 375,
        'lab_per_unit' => 2000,
    ]);
    $student = Student::factory()->create([
        'course_id' => $course->id,
    ]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    $subjectTitle = 'Introduction to Computing with Applied Productivity Tools and Systems Analysis';
    $roomName = 'Computer Laboratory Room 501 - Main Building Annex';
    $secondRoomName = 'Lecture Room 302 - West Wing';
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'ITW 101',
        'title' => $subjectTitle,
        'units' => 3,
        'lecture' => 3,
        'laboratory' => 0,
    ]);
    $class = Classes::factory()->create([
        'subject_id' => $subject->id,
        'subject_code' => $subject->code,
        'section' => 'B',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'course_codes' => [(string) $course->id],
    ]);
    $room = Room::factory()->create(['name' => $roomName]);
    $secondRoom = Room::factory()->create(['name' => $secondRoomName]);

    Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $room->id,
        'day_of_week' => 'Monday',
        'start_time' => '11:00',
        'end_time' => '12:30',
    ]);
    Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $secondRoom->id,
        'day_of_week' => 'Monday',
        'start_time' => '13:00',
        'end_time' => '14:00',
    ]);

    $enrollment->subjectsEnrolled()->create([
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'class_id' => $class->id,
        'academic_year' => 1,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'total_lectures' => 1125,
        'total_laboratory' => 0,
        'total_miscelaneous_fees' => 3700,
        'total_tuition' => 1125,
        'overall_tuition' => 4825,
        'downpayment' => 1000,
        'total_balance' => 3825,
        'discount' => 0,
        'academic_year' => 1,
    ]);

    $this->actingAs($user)
        ->getJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/assessment-preview-data"))
        ->assertOk()
        ->assertJsonPath('subjects.0.title', $subjectTitle)
        ->assertJsonCount(2, 'subjects.0.schedule.monday')
        ->assertJsonPath('subjects.0.schedule.monday.0.room', $roomName)
        ->assertJsonPath('subjects.0.schedule.monday.1.room', $secondRoomName);
});

it('returns sunday and exact edge-time meetings in assessment preview data and page props', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $course = Course::factory()->create([
        'code' => 'BSIT',
        'lec_per_unit' => 375,
        'lab_per_unit' => 2000,
    ]);
    $student = Student::factory()->create([
        'course_id' => $course->id,
    ]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'IT-401',
        'title' => 'Capstone Project',
        'units' => 3,
        'lecture' => 3,
        'laboratory' => 0,
    ]);
    $class = Classes::factory()->create([
        'subject_id' => $subject->id,
        'subject_code' => $subject->code,
        'section' => 'A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'course_codes' => [(string) $course->id],
    ]);
    $room = Room::factory()->create(['name' => 'Room 601']);

    foreach ([
        ['Sunday', '09:30', '10:45'],
        ['Sunday', '14:00', '15:30'],
        ['Monday', '06:00', '07:35'],
        ['Monday', '20:30', '22:00'],
    ] as [$day, $startTime, $endTime]) {
        Schedule::factory()->create([
            'class_id' => $class->id,
            'room_id' => $room->id,
            'day_of_week' => $day,
            'start_time' => $startTime,
            'end_time' => $endTime,
        ]);
    }

    $enrollment->subjectsEnrolled()->create([
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'class_id' => $class->id,
        'academic_year' => 1,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'total_lectures' => 1125,
        'total_laboratory' => 0,
        'total_miscelaneous_fees' => 3700,
        'total_tuition' => 1125,
        'overall_tuition' => 4825,
        'downpayment' => 1000,
        'total_balance' => 3825,
        'discount' => 0,
        'academic_year' => 1,
    ]);

    $response = $this->actingAs($user)
        ->getJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/assessment-preview-data"))
        ->assertOk()
        ->assertJsonPath('has_sunday_schedule', true)
        ->assertJsonCount(2, 'subjects.0.schedule.sunday')
        ->assertJsonCount(2, 'subjects.0.schedule.monday');

    $sundayTimes = collect($response->json('subjects.0.schedule.sunday'))->pluck('time')->all();
    $mondayTimes = collect($response->json('subjects.0.schedule.monday'))->pluck('time')->all();

    expect($sundayTimes)->toContain('9:30 AM-10:45 AM', '2:00 PM-3:30 PM')
        ->and($mondayTimes)->toContain('6:00 AM-7:35 AM', '8:30 PM-10:00 PM')
        ->and(collect($response->json('subjects.0.schedule.sunday'))->pluck('room')->unique()->all())->toBe(['Room 601']);

    $this->withoutVite();
    $this->actingAs($user)
        ->get(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/assessment-preview"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/enrollments/assessment-preview', false)
            ->where('data.has_sunday_schedule', true)
            ->has('data.subjects.0.schedule.sunday', 2)
            ->has('data.subjects.0.schedule.monday', 2)
        );
});

it('renders full subject and room names in the assessment PDF view', function (): void {
    $course = Course::factory()->create([
        'lec_per_unit' => 375,
        'lab_per_unit' => 2000,
    ]);
    $student = Student::factory()->create([
        'course_id' => $course->id,
    ]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    $subjectTitle = 'Readings in the Philippine History with Complete Civic Context';
    $roomName = 'Room 502 - Bonifacio Campus Long Room Name';
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'GE-2',
        'title' => $subjectTitle,
        'units' => 3,
        'lecture' => 3,
        'laboratory' => 0,
    ]);
    $class = Classes::factory()->create([
        'subject_id' => $subject->id,
        'subject_code' => $subject->code,
        'section' => 'A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'course_codes' => [(string) $course->id],
    ]);
    $room = Room::factory()->create(['name' => $roomName]);

    Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $room->id,
        'day_of_week' => 'Wednesday',
        'start_time' => '10:00',
        'end_time' => '12:00',
    ]);

    $enrollment->subjectsEnrolled()->create([
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'class_id' => $class->id,
        'academic_year' => 1,
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'total_lectures' => 1125,
        'total_laboratory' => 0,
        'total_miscelaneous_fees' => 3700,
        'total_tuition' => 1125,
        'overall_tuition' => 5075,
        'assessment_adjustment' => 250,
        'downpayment' => 1000,
        'total_balance' => 3825,
        'discount' => 0,
        'academic_year' => 1,
    ]);

    $view = $this->view(
        'pdf.assesment-form',
        app(AssessmentFormDataService::class)->buildViewData($enrollment->fresh())
    );

    $view
        ->assertSeeText($subjectTitle)
        ->assertSeeText('Room: '.$roomName)
        ->assertSeeText('Finance Adjustment');
});

it('regenerates a fresh assessment PDF when resending assessment emails', function (): void {
    config(['filesystems.default' => 'assessment-resend-test']);
    config(['filesystems.private_disk' => 'assessment-resend-test']);
    Storage::fake('assessment-resend-test');

    $student = Student::factory()->create(['email' => 'student@example.test']);
    $enrollment = StudentEnrollment::factory()->create(['student_id' => $student->id]);

    StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'semester' => '1st Semester',
        'school_year' => '2025 - 2026',
        'total_tuition' => 10000,
        'total_lectures' => 8000,
        'total_laboratory' => 1000,
        'total_miscelaneous_fees' => 1000,
        'overall_tuition' => 10000,
        'downpayment' => 1000,
        'total_balance' => 9000,
        'discount' => 0,
        'academic_year' => 1,
    ]);

    Storage::disk('assessment-resend-test')->put('assessments/stale.pdf', 'stale-pdf');

    Resource::query()->create([
        'resourceable_id' => $enrollment->id,
        'resourceable_type' => $enrollment::class,
        'name' => 'stale.pdf',
        'type' => 'assessment',
        'file_path' => 'assessments/stale.pdf',
        'file_name' => 'stale.pdf',
        'mime_type' => 'application/pdf',
        'disk' => 'assessment-resend-test',
        'file_size' => 9,
    ]);

    $renderer = new class($enrollment) implements AssessmentFormPdfRenderer
    {
        public int $calls = 0;

        public function __construct(private readonly StudentEnrollment $expectedEnrollment) {}

        public function render(StudentEnrollment $enrollment, string $outputPath): void
        {
            $this->calls++;
            expect($enrollment->is($this->expectedEnrollment))->toBeTrue();
            file_put_contents($outputPath, 'fresh-pdf');
        }
    };

    app()->instance(AssessmentFormPdfRenderer::class, $renderer);

    Illuminate\Support\Facades\Notification::fake();
    $job = new SendAssessmentNotificationJob($enrollment->fresh(), 'assessment_resend_test');
    $job->handle();

    $resource = $enrollment->resources()->where('type', 'assessment')->latest()->first();
    expect($resource)->not->toBeNull()
        ->and($resource->file_path)->toStartWith('assessments/assmt-'.$enrollment->id.'-')
        ->and($resource->file_path)->not->toBe('assessments/stale.pdf');

    Storage::disk('assessment-resend-test')->assertExists($resource->file_path);
    expect(Storage::disk('assessment-resend-test')->get($resource->file_path))->toBe('fresh-pdf');
    expect($renderer->calls)->toBe(1);
});

it('allows administrators to edit enrollment details', function (): void {
    config(['activitylog.enabled' => false]);

    $user = User::factory()->create(['role' => UserRole::Admin]);

    $course = Course::factory()->create([
        'lec_per_unit' => 100,
        'lab_per_unit' => 200,
        'miscelaneous' => 3500,
    ]);

    $studentId = fake()->numberBetween(900000, 999999);
    $student = Student::factory()->createQuietly([
        'id' => $studentId,
        'course_id' => $course->id,
        'academic_year' => 1,
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);

    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'lecture' => 3,
        'laboratory' => 1,
        'code' => 'ENG101',
    ]);

    $enrollment->subjectsEnrolled()->create([
        'subject_id' => $subject->id,
        'student_id' => $student->id,
        'academic_year' => $enrollment->academic_year,
        'school_year' => $enrollment->school_year,
        'semester' => $enrollment->semester,
        'is_modular' => false,
        'lecture_fee' => 400,
        'laboratory_fee' => 200,
        'enrolled_lecture_units' => $subject->lecture,
        'enrolled_laboratory_units' => $subject->laboratory,
    ]);

    StudentTuition::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'total_tuition' => 0,
        'total_balance' => 0,
        'total_lectures' => 0,
        'total_laboratory' => 0,
        'total_miscelaneous_fees' => 3500,
        'discount' => 0,
        'downpayment' => 0,
        'overall_tuition' => 3500,
        'semester' => $enrollment->semester,
        'school_year' => $enrollment->school_year,
        'academic_year' => $enrollment->academic_year,
    ]);

    $discount = EnrollmentDiscount::query()->create([
        'name' => 'Merit Discount',
        'normalized_name' => 'merit discount',
        'percentage' => 10,
    ]);

    $enrollment->studentTuition()->update([
        'discount' => 10,
        'discount_id' => $discount->id,
        'total_miscelaneous_fees' => 3250,
    ]);

    $this->actingAs($user)
        ->get(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/edit"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/enrollments/edit', false)
            ->where('enrollment.id', $enrollment->id)
            ->where('enrollment.student.id', $student->id)
            ->where('enrollment.tuition.discount_id', $discount->id)
            ->where('enrollment.tuition.miscellaneous_fee', fn ($value): bool => (float) $value === 3250.0)
            ->has('enrollment.subjects', 1)
            ->where('discounts', fn ($discounts): bool => collect($discounts)->contains(
                fn (array $option): bool => $option['id'] === $discount->id
            ))
        );

    $this->actingAs($user)
        ->put(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}"), [
            'student_id' => $student->id,
            'semester' => 1,
            'academic_year' => 1,
            'subjects' => [
                [
                    'subject_id' => $subject->id,
                    'class_id' => null,
                    'is_modular' => false,
                    'lecture_fee' => 400,
                    'laboratory_fee' => 200,
                    'enrolled_lecture_units' => $subject->lecture,
                    'enrolled_laboratory_units' => $subject->laboratory,
                ],
            ],
            'discount' => 10,
            'discount_id' => $discount->id,
            'downpayment' => 0,
            'additional_fees' => [
                [
                    'fee_name' => 'Library',
                    'amount' => 1000,
                ],
            ],
        ])
        ->assertRedirect();

    $tuition = $enrollment->studentTuition()->first();

    expect((float) $tuition?->overall_tuition)->toBe(4810.0)
        ->and((float) $tuition?->total_lectures)->toBe(360.0)
        ->and((float) $tuition?->total_laboratory)->toBe(200.0)
        ->and((float) $tuition?->total_balance)->toBe(4810.0);
});

it('removes class enrollment when subject is removed from enrollment', function (): void {
    config(['activitylog.enabled' => false]);

    $user = User::factory()->create(['role' => UserRole::Admin]);

    $course = Course::factory()->create([
        'lec_per_unit' => 100,
        'lab_per_unit' => 200,
        'miscelaneous' => 3500,
    ]);

    $studentId = fake()->numberBetween(900000, 999999);
    $student = Student::factory()->createQuietly([
        'id' => $studentId,
        'course_id' => $course->id,
        'academic_year' => 1,
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
    ]);

    // Create two subjects
    $subject1 = Subject::factory()->create([
        'course_id' => $course->id,
        'lecture' => 3,
        'laboratory' => 0,
        'code' => 'ENG101',
    ]);

    $subject2 = Subject::factory()->create([
        'course_id' => $course->id,
        'lecture' => 3,
        'laboratory' => 1,
        'code' => 'CS101',
    ]);

    // Create classes for both subjects
    $class1 = Classes::factory()->create([
        'subject_code' => $subject1->code,
        'subject_id' => $subject1->id,
        'course_codes' => [$course->id],
        'semester' => 1,
        'school_year' => '2025 - 2026',
    ]);

    $class2 = Classes::factory()->create([
        'subject_code' => $subject2->code,
        'subject_id' => $subject2->id,
        'course_codes' => [$course->id],
        'semester' => 1,
        'school_year' => '2025 - 2026',
    ]);

    // Create subject enrollments
    $subjectEnrollment1 = $enrollment->subjectsEnrolled()->create([
        'subject_id' => $subject1->id,
        'class_id' => $class1->id,
        'student_id' => $student->id,
        'academic_year' => $enrollment->academic_year,
        'school_year' => $enrollment->school_year,
        'semester' => $enrollment->semester,
        'is_modular' => false,
        'lecture_fee' => 300,
        'laboratory_fee' => 0,
        'enrolled_lecture_units' => 3,
        'enrolled_laboratory_units' => 0,
    ]);

    $subjectEnrollment2 = $enrollment->subjectsEnrolled()->create([
        'subject_id' => $subject2->id,
        'class_id' => $class2->id,
        'student_id' => $student->id,
        'academic_year' => $enrollment->academic_year,
        'school_year' => $enrollment->school_year,
        'semester' => $enrollment->semester,
        'is_modular' => false,
        'lecture_fee' => 400,
        'laboratory_fee' => 200,
        'enrolled_lecture_units' => 3,
        'enrolled_laboratory_units' => 1,
    ]);

    // Create class enrollments for both subjects
    $classEnrollment1 = App\Models\ClassEnrollment::query()->create([
        'class_id' => $class1->id,
        'student_id' => $student->id,
        'status' => true,
    ]);

    $classEnrollment2 = App\Models\ClassEnrollment::query()->create([
        'class_id' => $class2->id,
        'student_id' => $student->id,
        'status' => true,
    ]);

    StudentTuition::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'total_tuition' => 0,
        'total_balance' => 0,
        'total_lectures' => 700,
        'total_laboratory' => 200,
        'total_miscelaneous_fees' => 3500,
        'discount' => 0,
        'downpayment' => 0,
        'overall_tuition' => 4400,
        'semester' => $enrollment->semester,
        'school_year' => $enrollment->school_year,
        'academic_year' => $enrollment->academic_year,
    ]);

    // Verify initial state
    expect($enrollment->subjectsEnrolled()->count())->toBe(2);
    expect(App\Models\ClassEnrollment::query()->where('student_id', $student->id)->count())->toBe(2);

    // Update enrollment, removing subject2 (keeping only subject1)
    $this->actingAs($user)
        ->put(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}"), [
            'student_id' => $student->id,
            'semester' => 1,
            'academic_year' => 1,
            'subjects' => [
                [
                    'subject_id' => $subject1->id,
                    'class_id' => $class1->id,
                    'is_modular' => false,
                    'lecture_fee' => 300,
                    'laboratory_fee' => 0,
                    'enrolled_lecture_units' => 3,
                    'enrolled_laboratory_units' => 0,
                ],
                // Note: subject2 is intentionally removed
            ],
            'discount' => 0,
            'downpayment' => 0,
            'additional_fees' => [],
        ])
        ->assertRedirect();

    // Verify subject2 was removed and only subject1 remains
    $enrollment->refresh();
    expect($enrollment->subjectsEnrolled()->count())->toBe(1);
    expect($enrollment->subjectsEnrolled()->first()->subject_id)->toBe($subject1->id);

    // Verify class enrollment for subject2 was also deleted
    expect(App\Models\ClassEnrollment::query()->where('student_id', $student->id)->where('class_id', $class1->id)->exists())->toBeTrue();
    expect(App\Models\ClassEnrollment::query()->where('student_id', $student->id)->where('class_id', $class2->id)->exists())->toBeFalse();
});

it('retains the Finance assessment adjustment when enrollment fees are recalculated', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $course = Course::factory()->create([
        'lec_per_unit' => 100,
        'lab_per_unit' => 0,
        'miscelaneous' => 3500,
    ]);
    $student = Student::factory()->create(['course_id' => $course->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'FIN-101',
        'lecture' => 3,
        'laboratory' => 0,
    ]);
    $enrollment->subjectsEnrolled()->create([
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'academic_year' => 1,
        'school_year' => $enrollment->school_year,
        'semester' => 1,
        'lecture_fee' => 300,
        'laboratory_fee' => 0,
        'enrolled_lecture_units' => 3,
        'enrolled_laboratory_units' => 0,
    ]);
    StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'total_tuition' => 300,
        'total_lectures' => 300,
        'total_laboratory' => 0,
        'total_miscelaneous_fees' => 3500,
        'overall_tuition' => 4300,
        'assessment_adjustment' => 500,
        'total_balance' => 4300,
        'discount' => 0,
        'downpayment' => 0,
        'semester' => 1,
        'school_year' => $enrollment->school_year,
        'academic_year' => 1,
    ]);

    $this->actingAs($user)
        ->put(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}"), [
            'student_id' => $student->id,
            'semester' => 1,
            'academic_year' => 1,
            'subjects' => [[
                'subject_id' => $subject->id,
                'class_id' => null,
                'is_modular' => false,
                'exclude_from_tuition' => false,
                'lecture_fee' => 300,
                'laboratory_fee' => 0,
                'enrolled_lecture_units' => 3,
                'enrolled_laboratory_units' => 0,
            ]],
            'discount' => 0,
            'downpayment' => 0,
            'miscellaneous_fee' => 2750,
            'additional_fees' => [],
        ])
        ->assertRedirect();

    $tuition = $enrollment->studentTuition()->firstOrFail();

    expect((float) $tuition->total_tuition)->toBe(300.0)
        ->and((float) $tuition->total_miscelaneous_fees)->toBe(2750.0)
        ->and((float) $tuition->assessment_adjustment)->toBe(500.0)
        ->and((float) $tuition->overall_tuition)->toBe(3550.0)
        ->and((float) $tuition->total_balance)->toBe(3550.0);
});

it('excludes selected subjects from tuition calculations', function (): void {
    config(['activitylog.enabled' => false]);

    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);

    $user = User::factory()->create(['role' => UserRole::Admin]);

    $course = Course::factory()->create([
        'lec_per_unit' => 100,
        'lab_per_unit' => 200,
        'miscelaneous' => 3500,
    ]);

    $student = Student::factory()->create([
        'id' => fake()->numberBetween(900000, 999999),
        'course_id' => $course->id,
        'academic_year' => 1,
    ]);

    $billableSubject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'GE-1',
        'lecture' => 3,
        'laboratory' => 0,
    ]);

    $excludedSubject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'CS-1',
        'lecture' => 3,
        'laboratory' => 1,
    ]);

    $this->actingAs($user)
        ->post(portalUrlForAdministrators('/administrators/enrollments'), [
            'student_id' => (string) $student->id,
            'semester' => 1,
            'academic_year' => 1,
            'subjects' => [
                [
                    'subject_id' => $billableSubject->id,
                    'class_id' => null,
                    'is_modular' => false,
                    'exclude_from_tuition' => false,
                    'lecture_fee' => 300,
                    'laboratory_fee' => 0,
                    'enrolled_lecture_units' => 3,
                    'enrolled_laboratory_units' => 0,
                ],
                [
                    'subject_id' => $excludedSubject->id,
                    'class_id' => null,
                    'is_modular' => false,
                    'exclude_from_tuition' => true,
                    'lecture_fee' => 400,
                    'laboratory_fee' => 200,
                    'enrolled_lecture_units' => 3,
                    'enrolled_laboratory_units' => 1,
                ],
            ],
            'discount' => 0,
            'downpayment' => 0,
            'additional_fees' => [
                [
                    'fee_name' => 'Library',
                    'amount' => 500,
                ],
            ],
        ])
        ->assertRedirect();

    $enrollment = StudentEnrollment::query()
        ->where('student_id', $student->id)
        ->firstOrFail();

    expect($enrollment->subjectsEnrolled()->where('subject_id', $excludedSubject->id)->first()?->exclude_from_tuition)->toBeTrue()
        ->and((float) $enrollment->studentTuition()->first()?->total_lectures)->toBe(300.0)
        ->and((float) $enrollment->studentTuition()->first()?->total_laboratory)->toBe(0.0)
        ->and((float) $enrollment->studentTuition()->first()?->overall_tuition)->toBe(4300.0);
});

it('creates class enrollments when storing an enrollment with assigned classes', function (): void {
    config(['activitylog.enabled' => false]);

    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);

    $user = User::factory()->create(['role' => UserRole::Admin]);

    $course = Course::factory()->create([
        'lec_per_unit' => 100,
        'lab_per_unit' => 200,
        'miscelaneous' => 3500,
    ]);

    $student = Student::factory()->create([
        'id' => fake()->numberBetween(900000, 999999),
        'course_id' => $course->id,
        'academic_year' => 1,
    ]);

    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'GE-1',
        'lecture' => 3,
        'laboratory' => 0,
    ]);

    $class = Classes::factory()->create([
        'subject_code' => $subject->code,
        'subject_id' => $subject->id,
        'course_codes' => [$course->id],
        'semester' => 1,
        'school_year' => '2026 - 2027',
    ]);

    $this->actingAs($user)
        ->post(portalUrlForAdministrators('/administrators/enrollments'), [
            'student_id' => (string) $student->id,
            'semester' => 1,
            'academic_year' => 1,
            'subjects' => [
                [
                    'subject_id' => $subject->id,
                    'class_id' => $class->id,
                    'is_modular' => false,
                    'lecture_fee' => 300,
                    'laboratory_fee' => 0,
                    'enrolled_lecture_units' => 3,
                    'enrolled_laboratory_units' => 0,
                ],
            ],
            'discount' => 0,
            'downpayment' => 0,
            'additional_fees' => [],
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('student_enrollment', [
        'student_id' => $student->id,
        'semester' => 1,
    ]);

    expect(App\Models\ClassEnrollment::query()->where('student_id', $student->id)->where('class_id', $class->id)->exists())->toBeTrue();
});

it('only returns sections whose subject code matches exactly when fetching sections for a subject', function (): void {
    config(['activitylog.enabled' => false]);

    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);

    $user = User::factory()->create(['role' => UserRole::Admin]);

    $bsba = Course::factory()->create(['code' => 'BSBA']);
    $otherCourse = Course::factory()->create(['code' => 'BSIT']);

    $mgmt1 = Subject::factory()->create([
        'course_id' => $bsba->id,
        'code' => 'MGMT 1',
        'lecture' => 3,
        'laboratory' => 0,
    ]);

    $bmgmt1 = Subject::factory()->create([
        'course_id' => $otherCourse->id,
        'code' => 'BMGMT 1',
        'lecture' => 3,
        'laboratory' => 0,
    ]);

    $correctClass = Classes::factory()->create([
        'subject_code' => 'MGMT 1',
        'subject_id' => $mgmt1->id,
        'subject_ids' => [$mgmt1->id],
        'course_codes' => [$bsba->id],
        'semester' => 1,
        'school_year' => '2026 - 2027',
        'section' => 'A',
    ]);

    $falsePositivePrefixClass = Classes::factory()->create([
        'subject_code' => 'BMGMT 1',
        'subject_id' => $bmgmt1->id,
        'subject_ids' => [$bmgmt1->id],
        'course_codes' => [$bsba->id, $otherCourse->id],
        'semester' => 1,
        'school_year' => '2026 - 2027',
        'section' => 'B',
    ]);

    $falsePositiveCsvClass = Classes::factory()->create([
        'subject_code' => 'BMGMT 1, BMGMT 1',
        'subject_id' => $bmgmt1->id,
        'subject_ids' => [$bmgmt1->id],
        'course_codes' => [$bsba->id, $otherCourse->id],
        'semester' => 1,
        'school_year' => '2026 - 2027',
        'section' => 'C',
    ]);

    $response = $this->actingAs($user)->getJson(portalUrlForAdministrators(
        '/administrators/enrollments/api/sections?subject_id='.$mgmt1->id.'&course_id='.$bsba->id
    ));

    $response->assertOk();

    $ids = collect($response->json())->pluck('id')->all();

    expect($ids)->toContain($correctClass->id)
        ->and($ids)->not->toContain($falsePositivePrefixClass->id)
        ->and($ids)->not->toContain($falsePositiveCsvClass->id);
});

it('exposes reusable discount presets on the enrollment form', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);

    EnrollmentDiscount::query()->create([
        'name' => 'Athletic Scholarship',
        'normalized_name' => 'athletic scholarship',
        'percentage' => 75,
    ]);

    $this->actingAs($user)
        ->get(portalUrlForAdministrators('/administrators/enrollments/create'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('administrators/enrollments/create', false)
            ->where('discounts', fn ($discounts): bool => collect($discounts)->contains(
                fn (array $discount): bool => $discount['name'] === 'Academic Discount' && $discount['percentage'] === 50
            )
                && collect($discounts)->contains(
                    fn (array $discount): bool => $discount['name'] === 'Full Academic Discount' && $discount['percentage'] === 100
                )
                && collect($discounts)->contains(
                    fn (array $discount): bool => $discount['name'] === 'Athletic Scholarship' && $discount['percentage'] === 75
                ))
        );
});

it('allows administrators to create reusable discount presets', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);

    $this->actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/enrollments/discounts'), [
            'name' => '  Athletic Scholarship  ',
            'percentage' => 25,
        ])
        ->assertCreated()
        ->assertJson([
            'name' => 'Athletic Scholarship',
            'percentage' => 25,
        ]);

    $this->assertDatabaseHas('enrollment_discounts', [
        'name' => 'Athletic Scholarship',
        'normalized_name' => 'athletic scholarship',
        'percentage' => 25,
    ]);

    $this->actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/enrollments/discounts'), [
            'name' => 'ATHLETIC SCHOLARSHIP',
            'percentage' => 30,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['normalized_name']);
});

it('rejects discount percentages outside the supported range', function (int $percentage): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);

    $this->actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/enrollments/discounts'), [
            'name' => 'Invalid Discount',
            'percentage' => $percentage,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['percentage']);
})->with([
    'zero percent' => 0,
    'over one hundred percent' => 101,
]);

it('rejects invalid miscellaneous overrides and tampered discount percentages', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $course = Course::factory()->create();
    $student = Student::factory()->create([
        'id' => fake()->numberBetween(900000, 999999),
        'course_id' => $course->id,
    ]);
    $subject = Subject::factory()->create(['course_id' => $course->id]);
    $discount = EnrollmentDiscount::query()->where('percentage', 50)->firstOrFail();
    $payload = [
        'student_id' => $student->id,
        'semester' => 1,
        'academic_year' => 1,
        'subjects' => [[
            'subject_id' => $subject->id,
            'class_id' => null,
            'is_modular' => false,
            'exclude_from_tuition' => false,
            'lecture_fee' => 0,
            'laboratory_fee' => 0,
            'enrolled_lecture_units' => 0,
            'enrolled_laboratory_units' => 0,
        ]],
        'discount' => 50,
        'discount_id' => $discount->id,
        'miscellaneous_fee' => -1,
        'downpayment' => 0,
        'additional_fees' => [],
    ];

    $this->actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/enrollments'), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['miscellaneous_fee']);

    $this->actingAs($user)
        ->postJson(portalUrlForAdministrators('/administrators/enrollments'), [
            ...$payload,
            'discount' => 49,
            'miscellaneous_fee' => 0,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['discount']);
});

it('persists a miscellaneous override and discounts lecture fees only', function (): void {
    config(['activitylog.enabled' => false]);

    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);

    $user = User::factory()->create(['role' => UserRole::Admin]);
    $course = Course::factory()->create([
        'lec_per_unit' => 100,
        'lab_per_unit' => 200,
        'miscelaneous' => 3500,
    ]);
    $student = Student::factory()->create([
        'id' => fake()->numberBetween(900000, 999999),
        'course_id' => $course->id,
        'academic_year' => 1,
    ]);
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'SCI-101',
        'lecture' => 3,
        'laboratory' => 1,
    ]);
    $discount = EnrollmentDiscount::query()->where('percentage', 50)->firstOrFail();

    $this->actingAs($user)
        ->post(portalUrlForAdministrators('/administrators/enrollments'), [
            'student_id' => $student->id,
            'semester' => 1,
            'academic_year' => 1,
            'subjects' => [[
                'subject_id' => $subject->id,
                'class_id' => null,
                'is_modular' => false,
                'exclude_from_tuition' => false,
                'lecture_fee' => 400,
                'laboratory_fee' => 200,
                'enrolled_lecture_units' => 3,
                'enrolled_laboratory_units' => 1,
            ]],
            'discount' => 50,
            'discount_id' => $discount->id,
            'miscellaneous_fee' => 1200,
            'downpayment' => 0,
            'additional_fees' => [[
                'fee_name' => 'Identification Card',
                'amount' => 100,
            ]],
        ])
        ->assertRedirect();

    $tuition = StudentTuition::query()->where('student_id', $student->id)->firstOrFail();

    expect($tuition->discount_id)->toBe($discount->id)
        ->and($tuition->discount)->toBe(50)
        ->and((float) $tuition->total_lectures)->toBe(200.0)
        ->and((float) $tuition->total_laboratory)->toBe(200.0)
        ->and((float) $tuition->total_miscelaneous_fees)->toBe(1200.0)
        ->and((float) $tuition->overall_tuition)->toBe(1700.0)
        ->and((float) $tuition->total_balance)->toBe(1700.0);
});

it('keeps laboratory modular miscellaneous and additional fees outside a full lecture discount', function (): void {
    config(['activitylog.enabled' => false]);

    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);

    $user = User::factory()->create(['role' => UserRole::Admin]);
    $course = Course::factory()->create([
        'lec_per_unit' => 100,
        'lab_per_unit' => 200,
        'miscelaneous' => 3500,
    ]);
    $student = Student::factory()->create([
        'id' => fake()->numberBetween(900000, 999999),
        'course_id' => $course->id,
        'academic_year' => 1,
    ]);
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'MOD-101',
        'lecture' => 3,
        'laboratory' => 1,
    ]);
    $discount = EnrollmentDiscount::query()->where('percentage', 100)->firstOrFail();

    $this->actingAs($user)
        ->post(portalUrlForAdministrators('/administrators/enrollments'), [
            'student_id' => $student->id,
            'semester' => 1,
            'academic_year' => 1,
            'subjects' => [[
                'subject_id' => $subject->id,
                'class_id' => null,
                'is_modular' => true,
                'exclude_from_tuition' => false,
                'lecture_fee' => 400,
                'laboratory_fee' => 100,
                'enrolled_lecture_units' => 3,
                'enrolled_laboratory_units' => 1,
            ]],
            'discount' => 100,
            'discount_id' => $discount->id,
            'miscellaneous_fee' => 800,
            'downpayment' => 0,
            'additional_fees' => [[
                'fee_name' => 'Processing',
                'amount' => 50,
            ]],
        ])
        ->assertRedirect();

    $tuition = StudentTuition::query()->where('student_id', $student->id)->firstOrFail();

    expect((float) $tuition->total_lectures)->toBe(0.0)
        ->and((float) $tuition->total_laboratory)->toBe(100.0)
        ->and((float) $tuition->total_tuition)->toBe(2500.0)
        ->and((float) $tuition->total_miscelaneous_fees)->toBe(800.0)
        ->and((float) $tuition->overall_tuition)->toBe(3350.0);
});

it('preserves an existing legacy discount while updating its miscellaneous fee', function (): void {
    config(['activitylog.enabled' => false]);

    $user = User::factory()->create(['role' => UserRole::Admin]);
    $course = Course::factory()->create([
        'lec_per_unit' => 100,
        'lab_per_unit' => 200,
        'miscelaneous' => 3500,
    ]);
    $student = Student::factory()->createQuietly([
        'id' => fake()->numberBetween(900000, 999999),
        'course_id' => $course->id,
        'academic_year' => 1,
    ]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 1,
    ]);
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'LEG-101',
        'lecture' => 3,
        'laboratory' => 0,
    ]);
    $enrollment->subjectsEnrolled()->create([
        'subject_id' => $subject->id,
        'student_id' => $student->id,
        'academic_year' => 1,
        'school_year' => $enrollment->school_year,
        'semester' => 1,
        'is_modular' => false,
        'lecture_fee' => 300,
        'laboratory_fee' => 0,
        'enrolled_lecture_units' => 3,
        'enrolled_laboratory_units' => 0,
    ]);
    StudentTuition::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'total_tuition' => 225,
        'total_balance' => 3725,
        'total_lectures' => 225,
        'total_laboratory' => 0,
        'total_miscelaneous_fees' => 3500,
        'discount' => 25,
        'discount_id' => null,
        'downpayment' => 0,
        'overall_tuition' => 3725,
        'semester' => 1,
        'school_year' => $enrollment->school_year,
        'academic_year' => 1,
    ]);

    $this->actingAs($user)
        ->put(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}"), [
            'student_id' => $student->id,
            'semester' => 1,
            'academic_year' => 1,
            'subjects' => [[
                'subject_id' => $subject->id,
                'class_id' => null,
                'is_modular' => false,
                'exclude_from_tuition' => false,
                'lecture_fee' => 300,
                'laboratory_fee' => 0,
                'enrolled_lecture_units' => 3,
                'enrolled_laboratory_units' => 0,
            ]],
            'discount' => 25,
            'discount_id' => null,
            'miscellaneous_fee' => 2750,
            'downpayment' => 0,
            'additional_fees' => [],
        ])
        ->assertRedirect();

    $tuition = $enrollment->studentTuition()->firstOrFail();

    expect($tuition->discount_id)->toBeNull()
        ->and($tuition->discount)->toBe(25)
        ->and((float) $tuition->total_miscelaneous_fees)->toBe(2750.0)
        ->and((float) $tuition->overall_tuition)->toBe(2975.0);
});

it('returns sections whose course_codes store the course id as a string', function (): void {
    config(['activitylog.enabled' => false]);

    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);

    $user = User::factory()->create(['role' => UserRole::Admin]);

    $bsba = Course::factory()->create(['code' => 'BSBA']);

    $mgmt1 = Subject::factory()->create([
        'course_id' => $bsba->id,
        'code' => 'MGMT 1',
        'lecture' => 3,
        'laboratory' => 0,
    ]);

    $stringCodedClass = Classes::factory()->create([
        'subject_code' => 'MGMT 1',
        'subject_id' => $mgmt1->id,
        'subject_ids' => [$mgmt1->id],
        'course_codes' => [(string) $bsba->id],
        'semester' => 1,
        'school_year' => '2026 - 2027',
        'section' => 'A',
    ]);

    $intCodedClass = Classes::factory()->create([
        'subject_code' => 'MGMT 1',
        'subject_id' => $mgmt1->id,
        'subject_ids' => [$mgmt1->id],
        'course_codes' => [$bsba->id],
        'semester' => 1,
        'school_year' => '2026 - 2027',
        'section' => 'B',
    ]);

    $response = $this->actingAs($user)->getJson(portalUrlForAdministrators(
        '/administrators/enrollments/api/sections?subject_id='.$mgmt1->id.'&course_id='.$bsba->id
    ));

    $response->assertOk();

    $ids = collect($response->json())->pluck('id')->all();

    expect($ids)->toContain($stringCodedClass->id)
        ->and($ids)->toContain($intCodedClass->id);
});

it('returns sections whose subject_ids store the subject id as a string in json', function (): void {
    config(['activitylog.enabled' => false]);

    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);

    $user = User::factory()->create(['role' => UserRole::Admin]);

    $bsba = Course::factory()->create(['code' => 'BSBA']);

    $cordi = Subject::factory()->create([
        'course_id' => $bsba->id,
        'code' => 'CORDI 101',
        'lecture' => 3,
        'laboratory' => 0,
    ]);

    $sectionA = Classes::factory()->create([
        'subject_code' => 'CORDI 101, Cordi 101, cordi 101',
        'subject_id' => $cordi->id,
        'subject_ids' => [(string) $cordi->id],
        'course_codes' => [$bsba->id],
        'semester' => 1,
        'school_year' => '2026 - 2027',
        'section' => 'A',
    ]);

    $sectionB = Classes::factory()->create([
        'subject_code' => 'cordi 101',
        'subject_id' => $cordi->id,
        'subject_ids' => [(string) $cordi->id],
        'course_codes' => [$bsba->id],
        'semester' => 1,
        'school_year' => '2026 - 2027',
        'section' => 'B',
    ]);

    $response = $this->actingAs($user)->getJson(portalUrlForAdministrators(
        '/administrators/enrollments/api/sections?subject_id='.$cordi->id.'&course_id='.$bsba->id
    ));

    $response->assertOk();

    $ids = collect($response->json())->pluck('id')->all();

    expect($ids)->toContain($sectionA->id)
        ->and($ids)->toContain($sectionB->id);
});

it('returns the school student_id in the search and details student endpoints', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);

    $course = Course::factory()->create(['code' => 'BSBA']);
    $student = Student::factory()->create([
        'student_id' => 208323,
        'course_id' => $course->id,
    ]);

    $searchResponse = $this->actingAs($user)->getJson(portalUrlForAdministrators(
        '/administrators/enrollments/api/students?search='.$student->last_name
    ));

    $searchResponse->assertOk();

    $match = collect($searchResponse->json())->firstWhere('id', $student->id);

    expect($match)->not->toBeNull()
        ->and((string) $match['student_id'])->toBe('208323');

    $detailsResponse = $this->actingAs($user)->getJson(portalUrlForAdministrators(
        '/administrators/enrollments/api/student-details?student_id='.$student->id
    ));

    $detailsResponse->assertOk();

    $details = $detailsResponse->json();
    expect($details['id'])->toBe($student->id)
        ->and((string) $details['student_id'])->toBe('208323');
});

it('returns the curriculum pathway when selecting a TESDA applicant for enrollment', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $course = Course::factory()->create([
        'code' => 'CSS-NC2',
        'title' => 'Computer System Servicing NC II',
        'department_id' => null,
        'curriculum_kind' => 'tesda_qualification',
        'qualification_level' => 'NC II',
    ]);
    $student = Student::factory()->create([
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'student_id' => 208324,
    ]);

    $detailsResponse = $this->actingAs($user)->getJson(portalUrlForAdministrators(
        '/administrators/enrollments/api/student-details?student_id='.$student->id
    ));

    $detailsResponse->assertOk();

    expect($detailsResponse->json())
        ->toMatchArray([
            'course_code' => 'CSS-NC2',
            'course_name' => 'Computer System Servicing NC II',
            'curriculum_kind' => 'tesda_qualification',
            'qualification_level' => 'NC II',
        ]);
});

it('finds a student in the search endpoint when typing their school student_id', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);

    $student = Student::factory()->create([
        'student_id' => 208323,
    ]);

    $response = $this->actingAs($user)->getJson(portalUrlForAdministrators(
        '/administrators/enrollments/api/students?search=208323'
    ));

    $response->assertOk();

    $ids = collect($response->json())->pluck('id')->all();

    expect($ids)->toContain($student->id);
});

it('exposes the student profile url on the enrollment show page', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $student = Student::factory()->create();
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
    ]);

    $this->actingAs($user)
        ->get(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('administrators/enrollments/show', false)
            ->where('enrollment.student.id', $student->id)
            ->where('enrollment.student.student_url', route('administrators.students.show', $student->id))
        );
});

it('cancels a legacy enrollment through the administrator endpoint and records the audited outcome', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $enrollment = StudentEnrollment::factory()->create([
        'status' => EnrollStat::Pending->value,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimeLegacy,
    ]);
    $user->givePermissionTo(Spatie\Permission\Models\Permission::findOrCreate('Cancel:StudentEnrollment', 'web'));

    $this->actingAs($user)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/cancel"), [
            'reason' => 'Applicant withdrew before the term started.',
            'idempotency_key' => 'legacy-cancel-1',
        ])
        ->assertOk()
        ->assertJsonPath('terminalOutcome', 'cancelled');

    expect($enrollment->refresh()->terminal_outcome)->toBe('cancelled')
        ->and($enrollment->status)->toBe(EnrollStat::Pending->value)
        ->and(App\Models\EnrollmentWorkflowEvent::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->where('event_type', 'cancelled')
            ->value('reason'))->toBe('Applicant withdrew before the term started.');

    $this->actingAs($user)
        ->getJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}"))
        ->assertOk();
});

it('refuses an unauthorized or unreasoned cancellation request', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $enrollment = StudentEnrollment::factory()->create([
        'status' => EnrollStat::Pending->value,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimeLegacy,
    ]);

    $this->actingAs($user)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/cancel"), [
            'reason' => 'No permission to do this.',
            'idempotency_key' => 'legacy-cancel-denied',
        ])
        ->assertForbidden();

    $user->givePermissionTo(Spatie\Permission\Models\Permission::findOrCreate('Cancel:StudentEnrollment', 'web'));

    $this->actingAs($user)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/cancel"), [
            'reason' => '',
            'idempotency_key' => 'legacy-cancel-no-reason',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('reason');

    expect($enrollment->refresh()->terminal_outcome)->toBeNull();
});

it('cancels a cashier-verified legacy enrollment without undoing verification', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $user->givePermissionTo(Spatie\Permission\Models\Permission::findOrCreate('Cancel:StudentEnrollment', 'web'));
    $enrollment = StudentEnrollment::factory()->create([
        'status' => EnrollStat::VerifiedByCashier->value,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimeLegacy,
    ]);

    $this->actingAs($user)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/cancel"), [
            'reason' => 'Duplicate enrollment.',
            'idempotency_key' => 'legacy-cancel-verified',
        ])
        ->assertSuccessful();

    expect($enrollment->refresh()->terminal_outcome)->toBe('cancelled')
        ->and($enrollment->status)->toBe(EnrollStat::VerifiedByCashier->value)
        ->and(App\Models\EnrollmentWorkflowEvent::query()->where('event_type', 'cancelled')->count())->toBe(1);
});

it('exposes cancellation availability on the enrollment detail page', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $enrollment = StudentEnrollment::factory()->create([
        'status' => EnrollStat::Pending->value,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimeLegacy,
    ]);

    $this->actingAs($user)
        ->get(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('enrollment.workflow.can_cancel', false)
            ->where('enrollment.workflow.terminal_outcome', null)
            ->where('enrollment.workflow.outstanding_payments.transactions', 0)
        );

    $user->givePermissionTo(Spatie\Permission\Models\Permission::findOrCreate('Cancel:StudentEnrollment', 'web'));

    $this->actingAs($user)
        ->get(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('enrollment.workflow.can_cancel', true)
        );

    $enrollment->update(['terminal_outcome' => 'cancelled']);

    $this->actingAs($user)
        ->get(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('enrollment.workflow.can_cancel', false)
            ->where('enrollment.workflow.terminal_outcome', 'cancelled')
        );
});

it('filters the enrollment list by cancelled outcome without hiding the reporting status', function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2024-08-01', 'school_ending_date' => '2025-05-30', 'semester' => 1,
        'more_configs' => [
            'enrollment_pipeline' => [
                'steps' => [
                    [
                        'key' => 'pending',
                        'status' => 'Pending',
                        'label' => 'Pending',
                        'color' => 'amber',
                        'allowed_roles' => ['student'],
                        'action_type' => 'standard',
                    ],
                    [
                        'key' => 'cashier_verification',
                        'status' => 'Verified By Cashier',
                        'label' => 'Verified By Cashier',
                        'color' => 'green',
                        'allowed_roles' => ['cashier'],
                        'action_type' => 'cashier_verification',
                    ],
                ],
                'entry_step_key' => 'pending',
                'completion_step_key' => 'cashier_verification',
            ],
        ],
    ]);
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $cancelled = StudentEnrollment::factory()->create([
        'school_year' => '2024 - 2025',
        'semester' => 1,
        'status' => EnrollStat::Pending->value,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimeLegacy,
        'terminal_outcome' => 'cancelled',
    ]);
    $active = StudentEnrollment::factory()->create([
        'school_year' => '2024 - 2025',
        'semester' => 1,
        'status' => EnrollStat::Pending->value,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimeLegacy,
    ]);

    $this->actingAs($user)
        ->get(portalUrlForAdministrators('/administrators/enrollments?status_filter=cancelled'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('enrollments.data', 1)
            ->where('enrollments.data.0.id', $cancelled->id)
            ->where('enrollments.data.0.terminal_outcome', 'cancelled')
            ->where('enrollments.data.0.status', EnrollStat::Pending->value)
        );

    expect($active->refresh()->terminal_outcome)->toBeNull();
});

it('reopens a cancelled legacy enrollment through the undo cancellation endpoint', function (string $status): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $user->givePermissionTo(Spatie\Permission\Models\Permission::findOrCreate('Cancel:StudentEnrollment', 'web'));
    $enrollment = StudentEnrollment::factory()->create([
        'status' => $status,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimeLegacy,
    ]);
    $class = Classes::factory()->create([
        'semester' => $enrollment->semester,
        'school_year' => $enrollment->school_year,
    ]);
    $seat = App\Models\ClassEnrollment::factory()->createOne([
        'class_id' => $class->id,
        'student_id' => $enrollment->student_id,
        'status' => true,
    ]);
    App\Models\SubjectEnrollment::factory()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $enrollment->student_id,
        'class_id' => $class->id,
        'school_year' => $enrollment->school_year,
        'semester' => $enrollment->semester,
    ]);

    $this->actingAs($user)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/cancel"), [
            'reason' => 'Applicant withdrew.',
            'idempotency_key' => 'legacy-undo-cancel-1',
        ])
        ->assertOk();

    expect($enrollment->refresh()->terminal_outcome)->toBe('cancelled')
        ->and($seat->refresh()->status)->toBeFalse();

    $this->actingAs($user)
        ->postJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/undo-cancellation"), [
            'reason' => 'Cancellation recorded in error.',
        ])
        ->assertForbidden();

    $user->givePermissionTo(Spatie\Permission\Models\Permission::findOrCreate('Reopen:StudentEnrollment', 'web'));

    $this->actingAs($user)
        ->post(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/undo-cancellation"), [
            'reason' => 'Cancellation recorded in error.',
        ])
        ->assertRedirect();

    expect($enrollment->refresh()->terminal_outcome)->toBeNull()
        ->and($enrollment->status)->toBe($status)
        ->and(App\Models\EnrollmentWorkflowEvent::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->where('event_type', 'reopened')
            ->value('reason'))->toBe('Cancellation recorded in error.');

    // The enrollment is actionable again exactly once per cancellation.
    expect($enrollment->refresh()->terminal_outcome)->toBeNull()
        ->and(App\Models\EnrollmentWorkflowEvent::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->where('event_type', 'reopened')
            ->count())->toBe(1);
})->with([
    'pending enrollment' => [EnrollStat::Pending->value],
    'department verified enrollment' => [EnrollStat::VerifiedByDeptHead->value],
]);

it('offers cancellation on cashier-verified enrollment details to permitted staff', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $user->givePermissionTo(Spatie\Permission\Models\Permission::findOrCreate('Cancel:StudentEnrollment', 'web'));
    $enrollment = StudentEnrollment::factory()->create(['status' => EnrollStat::VerifiedByCashier->value, 'workflow_runtime' => StudentEnrollment::WorkflowRuntimeLegacy]);

    $this->actingAs($user)->get(portalUrlForAdministrators('/administrators/enrollments/'.$enrollment->id))
        ->assertSuccessful()->assertInertia(fn (AssertableInertia $page) => $page->where('enrollment.workflow.can_cancel', true));
});

it('requires payment acknowledgement for legacy paid caches before cashier cancellation', function (): void {
    $user = User::factory()->create(['role' => UserRole::Admin]);
    $user->givePermissionTo(Spatie\Permission\Models\Permission::findOrCreate('Cancel:StudentEnrollment', 'web'));
    $enrollment = StudentEnrollment::factory()->legacyWorkflow()->create(['status' => EnrollStat::VerifiedByCashier->value]);
    $tuition = StudentTuition::query()->create(['student_id' => $enrollment->student_id, 'enrollment_id' => $enrollment->id,
        'semester' => $enrollment->semester, 'school_year' => $enrollment->school_year, 'academic_year' => 1,
        'overall_tuition' => 1000, 'paid' => 500]);

    $this->actingAs($user)->postJson(portalUrlForAdministrators('/administrators/enrollments/'.$enrollment->id.'/cancel'), [
        'reason' => 'Student withdrew.', 'idempotency_key' => 'paid-cache-no-ack',
    ])->assertUnprocessable();
    $this->postJson(portalUrlForAdministrators('/administrators/enrollments/'.$enrollment->id.'/cancel'), [
        'reason' => 'Student withdrew; finance review required.', 'idempotency_key' => 'paid-cache-ack', 'acknowledge_outstanding_payments' => true,
    ])->assertSuccessful();

    expect($enrollment->refresh()->terminal_outcome)->toBe('cancelled');
    expect((float) $tuition->refresh()->paid)->toBe(500.0);
    expect((float) $tuition->overall_tuition)->toBe(1000.0);
});

it('returns a structured enrollment dossier summary for the slide-over inspection sheet', function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2024-08-01',
        'school_ending_date' => '2025-05-30',
        'semester' => 1,
        'more_configs' => [
            'enrollment_pipeline' => [
                'steps' => [
                    [
                        'key' => 'pending',
                        'status' => 'Pending',
                        'label' => 'Pending',
                        'color' => 'amber',
                        'allowed_roles' => ['admin'],
                        'action_type' => 'standard',
                    ],
                    [
                        'key' => 'department_verification',
                        'status' => 'Verified By Dept Head',
                        'label' => 'Department Verification',
                        'color' => 'blue',
                        'allowed_roles' => ['admin'],
                        'action_type' => 'department_verification',
                    ],
                    [
                        'key' => 'cashier_verification',
                        'status' => 'Verified By Cashier',
                        'label' => 'Cashier Verification',
                        'color' => 'green',
                        'allowed_roles' => ['cashier', 'admin'],
                        'action_type' => 'cashier_verification',
                    ],
                ],
                'entry_step_key' => 'pending',
                'completion_step_key' => 'cashier_verification',
            ],
        ],
    ]);

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $department = Department::factory()->create(['code' => 'IT']);
    $course = Course::factory()->create(['code' => 'BSIT', 'department_id' => $department->id]);
    $student = Student::factory()->create(['course_id' => $course->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2024 - 2025',
        'semester' => 1,
        'status' => 'Pending',
    ]);
    StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'semester' => 1,
        'school_year' => '2024 - 2025',
        'academic_year' => 1,
        'overall_tuition' => 6500,
        'total_tuition' => 6500,
        'total_balance' => 3200,
        'downpayment' => 1500,
    ]);

    $this->actingAs($admin)
        ->getJson(portalUrlForAdministrators("/administrators/enrollments/{$enrollment->id}/summary"))
        ->assertOk()
        ->assertJsonPath('enrollment.id', $enrollment->id)
        ->assertJsonPath('enrollment.course_code', 'BSIT')
        ->assertJsonPath('enrollment.department', 'IT')
        ->assertJsonPath('student.id', $student->id)
        ->assertJsonPath('tuition.overall_tuition', 6500)
        ->assertJsonPath('workflow.next_step.action_type', 'department_verification')
        ->assertJsonStructure([
            'enrollment' => ['id', 'status', 'show_url', 'edit_url', 'assessment_download_url'],
            'student' => ['id', 'full_name', 'email', 'student_url'],
            'workflow' => ['steps', 'next_step'],
            'permissions' => ['can_verify_head', 'can_verify_cashier', 'can_advance_pipeline'],
            'subjects',
            'tuition',
            'transactions',
            'requirements',
            'timeline',
        ]);
});

it('supports board enrollments, unpaid payment filtering, and bulk workflow actions', function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2024-08-01',
        'school_ending_date' => '2025-05-30',
        'semester' => 1,
        'more_configs' => [
            'enrollment_pipeline' => [
                'steps' => [
                    [
                        'key' => 'pending',
                        'status' => 'Pending',
                        'label' => 'Pending',
                        'color' => 'amber',
                        'allowed_roles' => ['admin'],
                        'action_type' => 'standard',
                    ],
                    [
                        'key' => 'department_verification',
                        'status' => 'Verified By Dept Head',
                        'label' => 'Department Verification',
                        'color' => 'blue',
                        'allowed_roles' => ['admin'],
                        'action_type' => 'department_verification',
                    ],
                    [
                        'key' => 'cashier_verification',
                        'status' => 'Verified By Cashier',
                        'label' => 'Cashier Verification',
                        'color' => 'green',
                        'allowed_roles' => ['cashier'],
                        'action_type' => 'cashier_verification',
                    ],
                ],
                'entry_step_key' => 'pending',
                'completion_step_key' => 'cashier_verification',
            ],
        ],
    ]);

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $admin->assignRole(Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
    $course = Course::factory()->create(['code' => 'BSIT']);

    $unpaidEnrollment = StudentEnrollment::factory()->legacyWorkflow()->create([
        'course_id' => $course->id,
        'school_year' => '2024 - 2025',
        'semester' => 1,
        'status' => 'Pending',
    ]);
    StudentTuition::query()->create([
        'student_id' => $unpaidEnrollment->student_id,
        'enrollment_id' => $unpaidEnrollment->id,
        'semester' => 1,
        'school_year' => '2024 - 2025',
        'academic_year' => 1,
        'overall_tuition' => 5000,
        'total_tuition' => 5000,
        'total_balance' => 2500,
    ]);

    $paidEnrollment = StudentEnrollment::factory()->legacyWorkflow()->create([
        'course_id' => $course->id,
        'school_year' => '2024 - 2025',
        'semester' => 1,
        'status' => 'Verified By Dept Head',
    ]);
    StudentTuition::query()->create([
        'student_id' => $paidEnrollment->student_id,
        'enrollment_id' => $paidEnrollment->id,
        'semester' => 1,
        'school_year' => '2024 - 2025',
        'academic_year' => 1,
        'overall_tuition' => 5000,
        'total_tuition' => 5000,
        'total_balance' => 0,
    ]);

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/enrollments?payment_filter=unpaid'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('filters.payment_filter', 'unpaid')
            ->where('analytics.unpaid_count', 1)
            ->where('analytics.unpaid_balance_total', 2500)
            ->where('analytics.in_pipeline_count', 2)
            ->has('enrollments.data', 1)
            ->where('enrollments.data.0.id', $unpaidEnrollment->id)
            ->has('board_enrollments', 1)
        );

    // Bulk advance advances pending->dept head and safely skips dept head->cashier (requires receipt)
    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/enrollments/bulk-action'), [
            'action' => 'advance',
            'ids' => [$unpaidEnrollment->id, $paidEnrollment->id],
        ])
        ->assertRedirect();

    expect($unpaidEnrollment->refresh()->status)->toBe('Verified By Dept Head')
        ->and($paidEnrollment->refresh()->status)->toBe('Verified By Dept Head');

    // Bulk delete & restore
    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/enrollments/bulk-action'), [
            'action' => 'delete',
            'ids' => [$unpaidEnrollment->id],
        ])
        ->assertRedirect();

    expect($unpaidEnrollment->refresh()->trashed())->toBeTrue();

    $this->actingAs($admin)
        ->post(portalUrlForAdministrators('/administrators/enrollments/bulk-action'), [
            'action' => 'restore',
            'ids' => [$unpaidEnrollment->id],
        ])
        ->assertRedirect();

    expect($unpaidEnrollment->refresh()->trashed())->toBeFalse();
});

it('dynamically projects published policy v1 steps and metadata onto the enrollments workspace', function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2024-08-01',
        'school_ending_date' => '2025-05-30',
        'semester' => 1,
        'more_configs' => [],
    ]);

    Laravel\Pennant\Feature::activate(App\Features\DynamicEnrollmentPolicies::class);

    App\Models\EnrollmentPolicy::query()->delete();

    $policy = App\Models\EnrollmentPolicy::query()->create([
        'name' => 'Custom 4-Step Registrar Policy',
        'scope_key' => App\Models\EnrollmentPolicy::scopeKey([]),
        'is_enabled' => true,
    ]);

    $version = App\Models\EnrollmentPolicyVersion::query()->create([
        'enrollment_policy_id' => $policy->id,
        'version' => 1,
        'state' => App\Models\EnrollmentPolicyVersion::Published,
        'schema_version' => 1,
        'checksum' => hash('sha256', 'custom-4-step-policy-v1'),
        'published_at' => now(),
        'configuration' => [
            'workflow' => [
                'steps' => [
                    [
                        'key' => 'intake',
                        'status' => 'Intake Submitted',
                        'label' => 'Intake Review',
                        'color' => 'amber',
                        'entry' => true,
                        'actions' => [],
                        'transitions' => [
                            ['key' => 'to_advising', 'label' => 'Send to Advising', 'to' => 'advising', 'fallback' => true],
                        ],
                    ],
                    [
                        'key' => 'advising',
                        'status' => 'Advising Approved',
                        'label' => 'Academic Advising',
                        'color' => 'blue',
                        'actions' => [['handler' => 'enrollment.verify_academic']],
                        'transitions' => [
                            ['key' => 'to_finance', 'label' => 'Send to Finance', 'to' => 'finance', 'fallback' => true],
                        ],
                    ],
                    [
                        'key' => 'finance',
                        'status' => 'Finance Cleared',
                        'label' => 'Cashier Clearance',
                        'color' => 'purple',
                        'actions' => [['handler' => 'enrollment.verify_payment']],
                        'transitions' => [
                            ['key' => 'to_complete', 'label' => 'Finalize', 'to' => 'complete', 'fallback' => true],
                        ],
                    ],
                    [
                        'key' => 'complete',
                        'status' => 'Officially Enrolled',
                        'label' => 'Officially Enrolled',
                        'color' => 'green',
                        'terminal' => true,
                        'actions' => [],
                        'transitions' => [],
                    ],
                ],
            ],
        ],
    ]);

    $policy->update(['active_version_id' => $version->id]);

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $admin->assignRole(Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web'));

    $this->actingAs($admin)
        ->get(portalUrlForAdministrators('/administrators/enrollments'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('workflow_setup_required', false)
            ->where('pipeline_meta.engine', 'policy_v1')
            ->where('pipeline_meta.policy_name', 'Custom 4-Step Registrar Policy')
            ->where('pipeline_meta.policy_version', 1)
            ->has('enrollment_pipeline.steps', 4)
            ->where('enrollment_pipeline.steps.0.status', 'Intake Submitted')
            ->where('enrollment_pipeline.steps.1.action_type', 'department_verification')
            ->where('enrollment_pipeline.steps.2.action_type', 'cashier_verification')
            ->where('enrollment_pipeline.steps.3.is_completion', true)
        );
});
