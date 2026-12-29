<?php

declare(strict_types=1);

use App\Ai\Tools\DetectAtRiskStudentsTool;
use App\Enums\UserRole;
use App\Learning\ClassCommentService;
use App\Learning\ClassPostService;
use App\Learning\SubmissionGradingService;
use App\Learning\SubmissionService;
use App\Mcp\Tools\Faculty\GetFacultyAtRiskStudentsTool;
use App\Models\AssessmentExport;
use App\Models\CampusGateLog;
use App\Models\ClassAttendanceRecord;
use App\Models\ClassAttendanceSession;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\Course;
use App\Models\EnrollmentClassWaitlist;
use App\Models\Faculty;
use App\Models\FacultyDeadline;
use App\Models\GeneralSetting;
use App\Models\MobileDeviceToken;
use App\Models\Schedule;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Notifications\LmsActivityNotification;
use App\Notifications\StudentClassReminderNotification;
use App\Notifications\StudentGradesPublishedNotification;
use App\Policies\ClassPostPolicy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Tools\Request as AiToolRequest;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Sanctum\Sanctum;

it('serves ETag-cached GET /api/v1/faculty/portal with real attendance, grading queue, deadlines, and policy-driven at-risk alerts', function (): void {
    $school = School::factory()->create([
        'metadata' => [
            'at_risk_alert_policy' => [
                'version' => '2.0',
                'attendance_enabled' => true,
                'absence_medium_threshold' => 2,
                'absence_high_threshold' => 4,
                'late_medium_threshold' => 3,
                'failing_components_high_threshold' => 1,
            ],
        ],
    ]);

    GeneralSetting::firstOrCreateGlobal([
        'semester' => 1,
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
    ]);

    $faculty = Faculty::factory()->create([
        'school_id' => $school->id,
        'email' => 'prof.portal@example.test',
    ]);
    $facultyUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Professor,
        'email' => $faculty->email,
        'record_id' => $faculty->id,
    ]);

    $class = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $faculty->id,
        'subject_code' => 'CS301',
        'section' => 'BSCS-3A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $student = Student::factory()->create([
        'school_id' => $school->id,
        'first_name' => 'Ana',
        'last_name' => 'Reyes',
    ]);
    $enrollment = $class->class_enrollments()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'status' => true,
        'grade_outcome' => 'fail',
    ]);

    // Create 4 attendance sessions: 2 present, 2 absent => 50% attendance & triggers school policy (threshold 2)
    foreach ([1, 2, 3, 4] as $idx) {
        $sess = ClassAttendanceSession::query()->create([
            'class_id' => $class->id,
            'session_date' => now()->subDays($idx)->toDateString(),
            'topic' => "Lecture {$idx}",
        ]);
        ClassAttendanceRecord::query()->create([
            'class_attendance_session_id' => $sess->id,
            'class_enrollment_id' => $enrollment->id,
            'class_id' => $class->id,
            'student_id' => $student->id,
            'status' => $idx <= 2 ? 'present' : 'absent',
        ]);
    }

    $post = ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Midterm Lab Report',
        'type' => 'assignment',
        'publication_status' => 'published',
        'total_points' => 100,
    ]);
    ClassPostSubmission::query()->create([
        'class_post_id' => $post->id,
        'student_id' => $student->id,
        'status' => 'submitted',
        'submitted_at' => now()->subHour(),
    ]);

    FacultyDeadline::query()->create([
        'title' => 'Final Grade Encoding Cutoff',
        'description' => 'Encode all college final grades.',
        'due_date' => now()->addDays(5),
        'priority' => 'high',
        'type' => 'grading',
        'faculty_id' => (string) $faculty->id,
        'class_id' => $class->id,
        'is_active' => true,
    ]);

    Sanctum::actingAs($facultyUser, ['mobile:read', 'mobile:write']);

    $res = $this->getJson('/api/v1/faculty/portal');
    $res->assertOk();
    $etag = $res->headers->get('ETag');
    expect($etag)->not->toBeNull();

    $data = $res->json('data');
    expect($data['classes'])->toHaveCount(1)
        ->and($data['classes'][0]['students'][0]['attendance_percent'])->toBe(50)
        ->and($data['classes'][0]['students'][0]['at_risk'])->toBeTrue()
        ->and($data['grading_queue'])->toHaveCount(1)
        ->and($data['grading_queue'][0]['activity'])->toBe('Midterm Lab Report')
        ->and($data['deadlines'])->toHaveCount(1)
        ->and($data['grading_deadline_notice'])->toContain('Final Grade Encoding Cutoff')
        ->and($data['at_risk_alerts'])->toHaveCount(1)
        ->and($data['at_risk_alerts'][0]['risk_level'])->toBe('high');

    // Verify ETag 304 Not Modified
    $this->withHeaders(['If-None-Match' => (string) $etag])
        ->get('/api/v1/faculty/portal')
        ->assertStatus(304);

    // Verify faculty search endpoint
    $searchRes = $this->getJson('/api/v1/faculty/search?q=Midterm');
    $searchRes->assertOk()
        ->assertJsonPath('data.posts.0.title', 'Midterm Lab Report');
});

it('persists campus gate logs with idempotency, offline scanned_at, and updates admin portal stats', function (): void {
    $school = School::factory()->create();
    $admin = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Admin]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'student_id' => '2026-00421',
        'first_name' => 'Marco',
        'last_name' => 'Diaz',
    ]);

    StudentHold::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'office' => 'accounting',
        'hold_type' => 'financial',
        'severity' => StudentHold::SeverityBlocking,
        'title' => 'Unpaid balance',
        'reason' => 'Settle balance',
        'status' => StudentHold::StatusActive,
        'placed_by' => $admin->id,
        'placed_at' => now(),
    ]);

    Sanctum::actingAs($admin, ['mobile:read', 'mobile:write']);

    $scannedAt = now()->subMinutes(15)->toIso8601String();
    $payload = [
        'student_id' => '2026-00421',
        'direction' => 'entry',
        'gate_label' => 'North Gate',
        'checkpoint_type' => 'gate_entry',
        'scanned_at' => $scannedAt,
        'client_scan_id' => 'scan-uuid-1001',
    ];

    $first = $this->postJson('/api/v1/admin/gate-logs', $payload);
    $first->assertCreated()
        ->assertJsonPath('data.status', 'hold')
        ->assertJsonPath('data.gate_label', 'North Gate')
        ->assertJsonPath('data.guard_id', (string) $admin->id)
        ->assertJsonPath('gate_check_ins_today', 1);

    // Idempotent retry with same client_scan_id does not duplicate
    $second = $this->postJson('/api/v1/admin/gate-logs', $payload);
    $second->assertOk()
        ->assertJsonPath('duplicate', true)
        ->assertJsonPath('gate_check_ins_today', 1);

    expect(CampusGateLog::query()->count())->toBe(1);

    // Admin portal reflects real gate check-in count instead of hardcoded 0
    $portal = $this->getJson('/api/v1/admin/portal');
    $portal->assertOk()
        ->assertJsonPath('data.stats.gate_check_ins_today', 1);

    // Gate log history endpoint returns the persisted scan
    $this->getJson('/api/v1/admin/gate-logs?direction=entry')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.student_id', '2026-00421');
});

it('paginates admin approvals and grade releases beyond legacy caps', function (): void {
    $school = School::factory()->create();
    $admin = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Admin]);

    for ($i = 1; $i <= 14; $i++) {
        $st = Student::factory()->create(['school_id' => $school->id]);
        StudentHold::query()->create([
            'school_id' => $school->id,
            'student_id' => $st->id,
            'office' => 'registrar',
            'hold_type' => 'administrative',
            'severity' => StudentHold::SeverityWarning,
            'title' => "Hold #{$i}",
            'reason' => 'Verification required',
            'status' => StudentHold::StatusActive,
            'placed_by' => $admin->id,
            'placed_at' => now()->subMinutes($i),
        ]);
    }

    Sanctum::actingAs($admin, ['mobile:read', 'mobile:write']);

    $page1 = $this->getJson('/api/v1/admin/approvals?category=clearance&per_page=10&page=1');
    $page1->assertOk()
        ->assertJsonPath('meta.total', 14)
        ->assertJsonPath('meta.has_more', true);
    expect($page1->json('data'))->toHaveCount(10);

    $page2 = $this->getJson('/api/v1/admin/approvals?category=clearance&per_page=10&page=2');
    $page2->assertOk()
        ->assertJsonPath('meta.has_more', false);
    expect($page2->json('data'))->toHaveCount(4);

    // Batch decide first two holds
    $firstTwoIds = collect($page1->json('data'))->take(2)->pluck('id')->all();
    $this->postJson('/api/v1/admin/approvals/batch-decide', [
        'approval_ids' => $firstTwoIds,
        'decision' => 'approved',
        'note' => 'Batch cleared',
    ])->assertOk()->assertJsonCount(2, 'data.succeeded');
});

it('detects missing past-due submissions via left-join in DetectAtRiskStudentsTool and fixes fail/policy/SHS in GetFacultyAtRiskStudentsTool', function (): void {
    $school = School::factory()->create([
        'metadata' => [
            'at_risk_alert_policy' => [
                'version' => '1.1',
                'attendance_enabled' => true,
                'absence_medium_threshold' => 2,
                'absence_high_threshold' => 4,
                'late_medium_threshold' => 3,
                'failing_components_high_threshold' => 1,
            ],
        ],
    ]);

    GeneralSetting::firstOrCreateGlobal([
        'semester' => 1,
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
    ]);

    $faculty = Faculty::factory()->create(['school_id' => $school->id, 'email' => 'atrisk.fac@example.test']);
    $facultyUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Professor,
        'email' => $faculty->email,
        'record_id' => $faculty->id,
    ]);

    $class = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $faculty->id,
        'subject_code' => 'SHS-MATH',
        'classification' => 'shs',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $studentA = Student::factory()->create(['school_id' => $school->id, 'first_name' => 'NoSub', 'last_name' => 'Student']);
    $studentB = Student::factory()->create(['school_id' => $school->id, 'first_name' => 'Submitted', 'last_name' => 'Student']);

    // StudentA has failing SHS Q1 grade (65 on default 0-100 scale) and NO submission row for past-due assignment
    $class->class_enrollments()->create([
        'school_id' => $school->id,
        'student_id' => $studentA->id,
        'status' => true,
        'grading_components' => ['q1' => 65.0],
        'grade_outcome' => 'fail',
    ]);
    $class->class_enrollments()->create([
        'school_id' => $school->id,
        'student_id' => $studentB->id,
        'status' => true,
        'grading_components' => ['q1' => 92.0],
        'grade_outcome' => 'pass',
    ]);

    $pastDue = ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Problem Set 1',
        'type' => 'assignment',
        'publication_status' => 'published',
        'due_at' => now()->subDays(2),
    ]);

    // Only studentB submitted; studentA has zero rows in class_post_submissions
    ClassPostSubmission::query()->create([
        'class_post_id' => $pastDue->id,
        'student_id' => $studentB->id,
        'status' => 'submitted',
        'submitted_at' => now()->subDays(3),
    ]);

    $this->actingAs($facultyUser);
    $detectJson = json_decode((string) (new DetectAtRiskStudentsTool)->handle(new AiToolRequest([
        'class_id' => $class->id,
    ])), true);

    expect($detectJson['at_risk_count'])->toBe(1)
        ->and($detectJson['students'][0]['student_id'])->toBe($studentA->id)
        ->and($detectJson['students'][0]['missing_submissions'])->toBe(1)
        ->and($detectJson['signals_evaluated'])->toContain('submissions');

    // Verify GetFacultyAtRiskStudentsTool catches 'fail' outcome & SHS quarter components + school policy
    $mcpRequest = new McpRequest(['class_id' => $class->id]);
    $mcpTool = app(GetFacultyAtRiskStudentsTool::class);
    $mcpResponse = $mcpTool->handle($mcpRequest);
    $structured = $mcpResponse->getStructuredContent();

    expect($structured['alerts_count'])->toBe(1)
        ->and($structured['policy']['source'])->toBe('school_policy')
        ->and($structured['alerts'][0]['student_id'])->toBe($studentA->id)
        ->and($structured['alerts'][0]['risk_level'])->toBe('high');
});

it('delivers broadcast & FcmChannel when configured, honors device quiet hours & channel prefs, and emits LMS lifecycle notifications', function (): void {
    Notification::fake();

    $school = School::factory()->create();
    $faculty = Faculty::factory()->create(['school_id' => $school->id, 'email' => 'lms.prof@example.test']);
    $facultyUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Professor,
        'email' => $faculty->email,
        'record_id' => $faculty->id,
    ]);
    $studentUser = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'user_id' => $studentUser->id,
        'email' => $studentUser->email,
    ]);

    // Check channel preference & quiet hours logic on MobileDeviceToken
    $device = MobileDeviceToken::query()->create([
        'user_id' => $studentUser->id,
        'school_id' => $school->id,
        'token_hash' => MobileDeviceToken::hashToken('fcm-test-token-1234567890abcdef'),
        'token' => 'fcm-test-token-1234567890abcdef',
        'platform' => 'android',
        'timezone' => 'Asia/Manila',
        'class_reminders_enabled' => true,
        'reminder_minutes_before' => 30,
        'grades_notifications_enabled' => false,
        'dues_notifications_enabled' => true,
        'quiet_hours_start' => '22:00',
        'quiet_hours_end' => '07:00',
    ]);

    $daytime = Illuminate\Support\Carbon::parse('2026-12-10 14:00:00', 'Asia/Manila');
    $nighttime = Illuminate\Support\Carbon::parse('2026-12-10 23:30:00', 'Asia/Manila');
    expect($device->allowsNotification('ko_academic', 'grades', $daytime))->toBeFalse()
        ->and($device->allowsNotification('ko_finance', 'finance', $daytime))->toBeTrue()
        ->and($device->allowsNotification('ko_finance', 'finance', $nighttime))->toBeFalse()
        ->and($device->allowsNotification('ko_finance', 'finance', $nighttime, bypassQuietHours: true))->toBeTrue();

    // Verify dynamic broadcast channel activation on StudentGradesPublishedNotification
    config()->set('broadcasting.default', 'reverb');
    $gradeNotif = new StudentGradesPublishedNotification('2026 - 2027', 1, 'database');
    expect($gradeNotif->via($studentUser))->toContain('database', 'broadcast');

    // Verify LMS lifecycle notifications across ClassPostService, SubmissionService, SubmissionGradingService, ClassCommentService
    $class = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $faculty->id,
        'subject_code' => 'IT201',
    ]);
    $class->class_enrollments()->create(['school_id' => $school->id, 'student_id' => $student->id, 'status' => true]);

    $post = app(ClassPostService::class)->createPost($class, [
        'title' => 'Database Normalization Exercise',
        'type' => 'assignment',
        'publication_status' => 'published',
        'total_points' => 50,
    ], [], $faculty);

    Notification::assertSentTo($studentUser, LmsActivityNotification::class);

    $submission = app(SubmissionService::class)->submit($class, $post, $student, 'Here is my 3NF schema.');
    Notification::assertSentTo($facultyUser, LmsActivityNotification::class);

    app(SubmissionGradingService::class)->grade($submission, 48, 'Excellent work!');
    Notification::assertSentToTimes($studentUser, LmsActivityNotification::class, 2);

    $this->actingAs($studentUser);
    $policy = app(ClassPostPolicy::class);
    app(ClassCommentService::class)->create($class, $post, $studentUser, $policy, [
        'body' => 'Thank you for the feedback!',
        'visibility' => 'private',
    ]);
    Notification::assertSentToTimes($facultyUser, LmsActivityNotification::class, 2);
});

it('dispatches class reminders respecting per-school term, device timezone & lead minutes, and includes faculty classes', function (): void {
    Notification::fake();
    Cache::flush();

    $school = School::factory()->create([
        'metadata' => [
            'current_school_year' => '2026 - 2027',
            'current_semester' => 1,
        ],
    ]);

    $faculty = Faculty::factory()->create(['school_id' => $school->id, 'email' => 'rem.prof@example.test']);
    $facultyUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Professor,
        'email' => $faculty->email,
        'record_id' => $faculty->id,
    ]);
    $studentUser = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'user_id' => $studentUser->id,
        'email' => $studentUser->email,
    ]);

    // Student wants 45 min lead time in Asia/Manila; class starts at 10:00 AM Manila (02:00 UTC)
    MobileDeviceToken::query()->create([
        'user_id' => $studentUser->id,
        'school_id' => $school->id,
        'token_hash' => MobileDeviceToken::hashToken('student-tz-token-1234567890abcd'),
        'token' => 'student-tz-token-1234567890abcd',
        'platform' => 'android',
        'timezone' => 'Asia/Manila',
        'class_reminders_enabled' => true,
        'reminder_minutes_before' => 45,
        'last_seen_at' => now(),
    ]);

    MobileDeviceToken::query()->create([
        'user_id' => $facultyUser->id,
        'school_id' => $school->id,
        'token_hash' => MobileDeviceToken::hashToken('faculty-tz-token-1234567890abcd'),
        'token' => 'faculty-tz-token-1234567890abcd',
        'platform' => 'android',
        'timezone' => 'Asia/Manila',
        'class_reminders_enabled' => true,
        'reminder_minutes_before' => 45,
        'last_seen_at' => now(),
    ]);

    $class = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $faculty->id,
        'subject_code' => 'MATH101',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    $class->class_enrollments()->create(['student_id' => $student->id, 'status' => true]);

    // Thursday 10:00 - 11:30
    Schedule::query()->create([
        'class_id' => $class->id,
        'day_of_week' => 'Thursday',
        'start_time' => '10:00:00',
        'end_time' => '11:30:00',
    ]);

    // 09:20 Asia/Manila is 40 minutes before 10:00 -> within 45 min custom lead window!
    $exit = Artisan::call('students:send-class-reminders', [
        '--now' => '2026-12-03 09:20:00 +08:00',
        '--upcoming-only' => true,
    ]);

    expect($exit)->toBe(0);
    Notification::assertSentTo($studentUser, StudentClassReminderNotification::class);
    Notification::assertSentTo($facultyUser, StudentClassReminderNotification::class);
});

it('supports student attendance log, rotating QR check-in, cross-section publish, bulk submission actions, and calendar feed API', function (): void {
    Notification::fake();

    $school = School::factory()->create();
    $faculty = Faculty::factory()->create(['school_id' => $school->id, 'email' => 'qr.prof@example.test']);
    $facultyUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Professor,
        'email' => $faculty->email,
        'record_id' => $faculty->id,
    ]);
    $studentUser = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'user_id' => $studentUser->id,
        'email' => $studentUser->email,
    ]);

    $class1 = Classes::factory()->create(['school_id' => $school->id, 'faculty_id' => $faculty->id, 'subject_code' => 'CS401', 'section' => 'A']);
    $class2 = Classes::factory()->create(['school_id' => $school->id, 'faculty_id' => $faculty->id, 'subject_code' => 'CS401', 'section' => 'B']);
    $class1->class_enrollments()->create(['school_id' => $school->id, 'student_id' => $student->id, 'status' => true]);

    Sanctum::actingAs($facultyUser, ['mobile:read', 'mobile:write']);

    // Idempotent find_or_create attendance session
    $sessRes1 = $this->postJson("/api/faculty/classes/{$class1->id}/attendance/sessions", [
        'session_date' => now()->toDateString(),
        'topic' => 'QR Roll Call Demo',
        'find_or_create' => true,
    ])->assertCreated();
    $sessionId = (int) $sessRes1->json('data.id');

    $sessRes2 = $this->postJson("/api/faculty/classes/{$class1->id}/attendance/sessions", [
        'session_date' => now()->toDateString(),
        'find_or_create' => true,
    ])->assertOk();
    expect((int) $sessRes2->json('data.id'))->toBe($sessionId);

    // Generate rotating QR token
    $qrRes = $this->postJson("/api/faculty/classes/{$class1->id}/attendance/sessions/{$sessionId}/qr-token")
        ->assertOk();
    $qrToken = (string) $qrRes->json('data.token');
    expect($qrToken)->not->toBeEmpty();

    // Cross-section post publish
    $postRes = $this->postJson("/api/v1/faculty/classes/{$class1->id}/posts", [
        'title' => 'Week 5 Quiz',
        'type' => 'assignment',
        'publication_status' => 'published',
        'total_points' => 20,
        'target_class_ids' => [$class2->id],
    ])->assertCreated();
    expect($postRes->json('cross_published'))->toHaveCount(1);
    $postId = (int) $postRes->json('data.id');

    // Bulk submission action: excuse missing student
    $this->postJson("/api/v1/faculty/classes/{$class1->id}/posts/{$postId}/submissions/bulk-action", [
        'action' => 'excuse_missing',
        'feedback' => 'Medical excuse',
    ])->assertOk()->assertJsonPath('data.affected_count', 1);

    // Switch to Student: QR check-in + attendance log + calendar feed
    Sanctum::actingAs($studentUser, ['mobile:read', 'mobile:write']);

    $this->postJson("/api/v1/student/classes/{$class1->id}/attendance/check-in", [
        'token' => $qrToken,
    ])->assertOk()->assertJsonPath('data.status', 'present');

    $this->getJson("/api/v1/student/classes/{$class1->id}/attendance")
        ->assertOk()
        ->assertJsonPath('data.summary.present', 1)
        ->assertJsonPath('data.summary.attendance_percent', 100);

    $feedRes = $this->getJson('/api/v1/profile/calendar-feed')->assertOk();
    expect($feedRes->json('data'))->toHaveKeys(['enabled', 'feed_url', 'webcal_url']);
});

it('runs scheduled reminder commands (events, lms deadlines 24h/2h, tuition due, faculty digests) and exposes AI agents metadata', function (): void {
    Notification::fake();
    Cache::flush();

    $school = School::factory()->create();
    GeneralSetting::firstOrCreateGlobal([
        'semester' => 1,
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2026-12-17',
    ]);

    $faculty = Faculty::factory()->create(['school_id' => $school->id, 'email' => 'sched.prof@example.test']);
    $facultyUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Professor,
        'email' => $faculty->email,
        'record_id' => $faculty->id,
    ]);
    $studentUser = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'user_id' => $studentUser->id,
        'email' => $studentUser->email,
    ]);

    $class = Classes::factory()->create(['school_id' => $school->id, 'faculty_id' => $faculty->id, 'subject_code' => 'ENG101']);
    $class->class_enrollments()->create(['school_id' => $school->id, 'student_id' => $student->id, 'status' => true]);

    // Assignment due in 90 minutes -> triggers 2h bucket reminder
    $post = ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Essay Draft',
        'type' => 'assignment',
        'publication_status' => 'published',
        'due_at' => Illuminate\Support\Carbon::parse('2026-12-10 11:30:00'),
    ]);

    // Submitted work for another post triggers faculty action digest
    $post2 = ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Reading Response',
        'type' => 'assignment',
        'publication_status' => 'published',
    ]);
    ClassPostSubmission::query()->create([
        'class_post_id' => $post2->id,
        'student_id' => $student->id,
        'status' => 'submitted',
        'submitted_at' => now(),
    ]);

    // Unpaid tuition triggers 7d reminder on 2026-12-10 (term end 2026-12-17)
    StudentTuition::query()->create([
        'student_id' => $student->id,
        'academic_year' => 1,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'total_tuition' => 15000,
        'overall_tuition' => 15000,
        'total_balance' => 5000,
        'paid' => 10000,
    ]);

    expect(Artisan::call('lms:send-deadline-reminders', ['--now' => '2026-12-10 10:00:00']))->toBe(0);
    expect(Artisan::call('finance:send-tuition-reminders', ['--now' => '2026-12-10 08:00:00']))->toBe(0);
    expect(Artisan::call('faculty:send-action-digests', ['--now' => '2026-12-10 07:30:00']))->toBe(0);
    expect(Artisan::call('events:send-reminders'))->toBe(0);

    Notification::assertSentToTimes($studentUser, LmsActivityNotification::class, 2);
    Notification::assertSentTo($facultyUser, LmsActivityNotification::class);

    // Verify Sanctum /api/v1/ai/agents returns role-gated payload cleanly
    Sanctum::actingAs($facultyUser, ['mobile:read', 'mobile:write']);
    $this->getJson('/api/v1/ai/agents')
        ->assertOk()
        ->assertJsonStructure(['data' => ['ai_enabled', 'provider_ready', 'agents']]);
});

it('supports student excuse slip upload, faculty excuse review, auto-graded quizzes, interventions, load-change tracker, guardian companion, hybrid dean switcher, and delta holds/gate logs', function (): void {
    Notification::fake();

    $school = School::factory()->create();
    GeneralSetting::firstOrCreateGlobal([
        'semester' => 1,
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
    ]);

    // Hybrid Dean user who also has a linked Faculty record
    $deanFaculty = Faculty::factory()->create([
        'school_id' => $school->id,
        'email' => 'dean.hybrid@example.test',
    ]);
    $deanUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Dean,
        'email' => $deanFaculty->email,
        'record_id' => $deanFaculty->id,
    ]);

    $studentUser = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'user_id' => $studentUser->id,
        'email' => $studentUser->email,
        'student_id' => '2026-99001',
    ]);

    $class = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $deanFaculty->id,
        'subject_code' => 'CS410',
        'section' => 'BSCS-4A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    $enrollment = $class->class_enrollments()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'status' => true,
    ]);

    // 1. Hybrid Dean/Chair role switcher flags on /api/v1/auth/me + direct access to /api/v1/faculty/portal
    Sanctum::actingAs($deanUser, ['mobile:read', 'mobile:write']);
    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.can_switch_to_faculty', true);

    $this->getJson('/api/v1/faculty/portal')
        ->assertOk()
        ->assertJsonCount(1, 'data.classes');

    // 2. Closed-loop at-risk intervention sends real notification to student
    $this->postJson("/api/v1/faculty/classes/{$class->id}/interventions", [
        'student_id' => $student->id,
        'category' => 'attendance',
        'message' => 'Please see me during office hours to catch up on missed labs.',
        'follow_up_date' => '2026-12-20',
    ])->assertCreated()
        ->assertJsonPath('data.notified', true);
    Notification::assertSentTo($studentUser, LmsActivityNotification::class);

    // 3. Attendance excuse slip upload (student) -> review & approve (faculty) -> status becomes excused
    $session = ClassAttendanceSession::query()->create([
        'class_id' => $class->id,
        'session_date' => '2026-12-10',
        'topic' => 'Concurrency Lab',
    ]);
    ClassAttendanceRecord::query()->create([
        'class_attendance_session_id' => $session->id,
        'class_enrollment_id' => $enrollment->id,
        'class_id' => $class->id,
        'student_id' => $student->id,
        'status' => 'absent',
    ]);

    Sanctum::actingAs($studentUser, ['mobile:read', 'mobile:write']);
    $excuseRes = $this->postJson("/api/v1/student/classes/{$class->id}/attendance/{$session->id}/excuse", [
        'reason' => 'Medical clinic consultation with signed doctor slip.',
    ])->assertCreated()
        ->assertJsonPath('data.excuse_status', 'pending');
    $recordId = (int) $excuseRes->json('data.record_id');

    Sanctum::actingAs($deanUser, ['mobile:read', 'mobile:write']);
    $this->postJson("/api/faculty/classes/{$class->id}/attendance/sessions/{$session->id}/records/{$recordId}/review-excuse", [
        'decision' => 'approved',
        'note' => 'Medical slip verified.',
    ])->assertOk()
        ->assertJsonPath('data.status', 'excused')
        ->assertJsonPath('data.excuse_status', 'approved');

    // 4. Interactive auto-graded quiz: answer key hidden on student show, instant score on quiz-attempt
    $quizPost = ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Week 6 Auto-Quiz',
        'type' => 'quiz',
        'publication_status' => 'published',
        'total_points' => 5,
        'quiz_questions' => [
            ['id' => 'q1', 'kind' => 'multiple_choice', 'prompt' => 'HTTP 304 means?', 'choices' => ['OK', 'Not Modified'], 'correct_answer' => 'Not Modified', 'points' => 3],
            ['id' => 'q2', 'kind' => 'true_false', 'prompt' => 'SQLite supports FTS5.', 'choices' => ['True', 'False'], 'correct_answer' => 'True', 'points' => 2],
        ],
    ]);

    Sanctum::actingAs($studentUser, ['mobile:read', 'mobile:write']);
    $showRes = $this->getJson("/api/v1/student/classes/{$class->id}")->assertOk();
    $quizPayload = collect($showRes->json('data.posts'))->firstWhere('id', $quizPost->id);
    expect($quizPayload['quiz_questions'])->toHaveCount(2)
        ->and(array_key_exists('correct_answer', $quizPayload['quiz_questions'][0]))->toBeFalse();

    $attemptRes = $this->postJson("/api/v1/student/classes/{$class->id}/posts/{$quizPost->id}/quiz-attempt", [
        'answers' => ['q1' => 'Not Modified', 'q2' => 'False'],
    ])->assertOk();
    expect($attemptRes->json('data.earned_points'))->toBe(3)
        ->and($attemptRes->json('data.max_points'))->toBe(5)
        ->and($attemptRes->json('data.correct_count'))->toBe(1);

    // 5. Student self-service load-changes & waitlists endpoint responds cleanly
    $this->getJson('/api/v1/student/enrollments/load-changes')
        ->assertOk()
        ->assertJsonStructure(['data' => ['enrollment_id', 'enrolled_subjects', 'available_subjects', 'load_changes', 'waitlists']]);
    $this->getJson('/api/v1/student/enrollments/waitlists')->assertOk();

    // 6. Parent/Guardian read-only companion link create -> read summary -> revoke -> 401
    $linkRes = $this->postJson('/api/v1/student/guardian-links', [
        'guardian_name' => 'Elena Reyes',
        'relationship' => 'Mother',
        'expires_in_days' => 30,
    ])->assertCreated();
    $guardianToken = (string) $linkRes->json('data.token');
    $linkId = (int) $linkRes->json('data.id');

    $this->withHeaders(['X-Guardian-Token' => $guardianToken])
        ->getJson('/api/v1/guardian/summary')
        ->assertOk()
        ->assertJsonPath('data.read_only', true)
        ->assertJsonPath('data.student.student_id', '2026-99001')
        ->assertJsonPath('data.attendance.excused', 1);

    $this->deleteJson("/api/v1/student/guardian-links/{$linkId}")->assertOk();
    $this->withHeaders(['X-Guardian-Token' => $guardianToken])
        ->getJson('/api/v1/guardian/summary')
        ->assertUnauthorized();

    // 7. Expanded /api/v1/admin/sync/delta supports optional holds & gate_logs entities
    CampusGateLog::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'student_number' => '2026-99001',
        'student_name' => $student->full_name,
        'direction' => 'entry',
        'gate_label' => 'Main Gate',
        'status' => 'verified',
        'scanned_at' => now(),
    ]);

    Sanctum::actingAs($deanUser, ['mobile:read', 'mobile:write']);
    $deltaRes = $this->getJson('/api/v1/admin/sync/delta?entities=students,holds,gate_logs')
        ->assertOk();
    expect($deltaRes->json('data.gate_logs.upserts'))->toHaveCount(1)
        ->and($deltaRes->json('data.gate_logs.upserts.0.gate_label'))->toBe('Main Gate');
});

it('enforces quiz visibility/retake integrity, 6-digit QR check-in, excuse attachment download, waitlists, hybrid dean classwork, guardian privacy, and UUID admin export jobs', function (): void {
    Notification::fake();
    Storage::fake('local');

    $school = School::factory()->create();
    $deanFaculty = Faculty::factory()->create([
        'school_id' => $school->id,
        'email' => 'dean.full@example.test',
    ]);
    $otherFaculty = Faculty::factory()->create([
        'school_id' => $school->id,
        'email' => 'other.prof@example.test',
    ]);
    $deanUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Dean,
        'email' => $deanFaculty->email,
        'record_id' => $deanFaculty->id,
    ]);
    $deanUser->addToOrganization($school, ['is_primary' => true, 'is_active' => true]);

    // Admin with colliding record_id but mismatched email must NOT impersonate deanFaculty
    $impersonatorAdmin = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Admin,
        'email' => 'other.admin@example.test',
        'record_id' => $deanFaculty->id,
    ]);
    $impersonatorAdmin->addToOrganization($school, ['is_primary' => true, 'is_active' => true]);

    Sanctum::actingAs($impersonatorAdmin, ['mobile:read', 'mobile:write']);
    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.can_switch_to_faculty', false)
        ->assertJsonPath('data.can_switch_to_admin', false);
    $this->getJson('/api/v1/faculty/portal')->assertNotFound();

    // Hybrid Dean gets BOTH switcher flags and full teaching workflow on owned classes (but 403 on other faculty classes)
    $classA = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $deanFaculty->id,
        'subject_code' => 'CS420',
        'section' => 'BSCS-4A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    $classB = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $deanFaculty->id,
        'subject_code' => 'CS420',
        'section' => 'BSCS-4B',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    $otherClass = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $otherFaculty->id,
        'subject_code' => 'MATH200',
        'section' => 'BSCS-2A',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);

    $studentUser = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student]);
    $studentUser->addToOrganization($school, ['is_primary' => true, 'is_active' => true]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'user_id' => $studentUser->id,
        'email' => $studentUser->email,
        'student_id' => '2026-88001',
    ]);
    $outsiderUser = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student]);
    $outsiderUser->addToOrganization($school, ['is_primary' => true, 'is_active' => true]);
    Student::factory()->create([
        'school_id' => $school->id,
        'user_id' => $outsiderUser->id,
        'email' => $outsiderUser->email,
        'student_id' => '2026-88002',
    ]);
    $enrollment = $classA->class_enrollments()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'status' => true,
    ]);

    Sanctum::actingAs($deanUser, ['mobile:read', 'mobile:write']);
    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.can_switch_to_faculty', true)
        ->assertJsonPath('data.can_switch_to_admin', true);

    // Hybrid Dean can manage their own classes & posts, create a quiz, and clone blueprint (including quiz_questions)
    $this->getJson('/api/faculty/classes')->assertOk();
    $this->getJson("/api/v1/faculty/classes/{$otherClass->id}/posts")->assertForbidden();
    $createdQuiz = $this->postJson("/api/v1/faculty/classes/{$classA->id}/posts", [
        'title' => 'Security Quiz',
        'type' => 'quiz',
        'publication_status' => 'published',
        'total_points' => 4,
        'quiz_questions' => [
            ['id' => 'q1', 'kind' => 'true_false', 'prompt' => 'TLS encrypts in transit.', 'choices' => ['True', 'False'], 'correct_answer' => 'True', 'points' => 4],
        ],
    ])->assertCreated();
    $quizId = (int) $createdQuiz->json('data.id');

    $this->postJson("/api/v1/faculty/classes/{$classB->id}/clone-blueprint", [
        'source_class_id' => $classA->id,
    ])->assertCreated()->assertJsonPath('data.posts_cloned', 1);
    $clonedQuiz = ClassPost::query()->where('class_id', $classB->id)->first();
    expect($clonedQuiz?->quiz_questions)->toHaveCount(1);

    // Self-clone must be rejected
    $this->postJson("/api/v1/faculty/classes/{$classA->id}/clone-blueprint", [
        'source_class_id' => $classA->id,
    ])->assertUnprocessable();

    // Bulk action accepts default_score_missing alias AND bulk term grades work for Hybrid Dean
    $this->postJson("/api/v1/faculty/classes/{$classA->id}/posts/{$quizId}/submissions/bulk-action", [
        'action' => 'default_score_missing',
        'default_score' => 0,
    ])->assertOk()->assertJsonPath('data.affected_count', 1);

    // Reset submission to test quiz security & anti-retake rules
    ClassPostSubmission::query()->where('class_post_id', $quizId)->delete();

    // Unenrolled student is forbidden from viewing attendance AND submitting quizzes
    Sanctum::actingAs($outsiderUser, ['mobile:read', 'mobile:write']);
    $this->getJson("/api/v1/student/classes/{$classA->id}/attendance")->assertForbidden();
    $this->postJson("/api/v1/student/classes/{$classA->id}/posts/{$quizId}/quiz-attempt", [
        'answers' => ['q1' => 'True'],
    ])->assertForbidden();

    // Draft quiz cannot be attempted by enrolled student
    $draftQuiz = ClassPost::query()->create([
        'class_id' => $classA->id,
        'title' => 'Hidden Draft Quiz',
        'type' => 'quiz',
        'publication_status' => 'draft',
        'due_at' => now()->addDays(2),
        'quiz_questions' => [
            ['id' => 'q1', 'kind' => 'true_false', 'prompt' => 'Secret', 'choices' => ['True', 'False'], 'correct_answer' => 'True', 'points' => 5],
        ],
    ]);
    Sanctum::actingAs($studentUser, ['mobile:read', 'mobile:write']);
    $this->postJson("/api/v1/student/classes/{$classA->id}/posts/{$draftQuiz->id}/quiz-attempt", [
        'answers' => ['q1' => 'True'],
    ])->assertForbidden();

    // First quiz attempt grades cleanly; second attempt is blocked (cannot exploit leaked answer key)
    $this->postJson("/api/v1/student/classes/{$classA->id}/posts/{$quizId}/quiz-attempt", [
        'answers' => ['q1' => 'False'],
    ])->assertOk()->assertJsonPath('data.earned_points', 0);
    $this->postJson("/api/v1/student/classes/{$classA->id}/posts/{$quizId}/quiz-attempt", [
        'answers' => ['q1' => 'True'],
    ])->assertUnprocessable()->assertJsonPath('code', 'ALREADY_SUBMITTED');

    // 6-digit QR check-in WITHOUT session_id + excuse attachment download
    $session = ClassAttendanceSession::query()->create([
        'class_id' => $classA->id,
        'session_date' => now()->toDateString(),
        'topic' => 'QR Lab',
    ]);
    Sanctum::actingAs($deanUser, ['mobile:read', 'mobile:write']);
    $qrRes = $this->postJson("/api/faculty/classes/{$classA->id}/attendance/sessions/{$session->id}/qr-token", [
        'ttl_seconds' => 120,
    ])->assertOk();
    $sixDigitCode = (string) $qrRes->json('data.code');

    Sanctum::actingAs($studentUser, ['mobile:read', 'mobile:write']);
    $this->postJson("/api/v1/student/classes/{$classA->id}/attendance/check-in", [
        'code' => $sixDigitCode,
    ])->assertOk();

    $excuseUpload = $this->post("/api/v1/student/classes/{$classA->id}/attendance/{$session->id}/excuse", [
        'reason' => 'Hospital outpatient receipt attached for verification.',
        'attachment' => UploadedFile::fake()->create('medcert.pdf', 12, 'application/pdf'),
    ])->assertCreated();
    $excuseRecordId = (int) $excuseUpload->json('data.record_id');

    Sanctum::actingAs($deanUser, ['mobile:read', 'mobile:write']);
    $sessionsRes = $this->getJson("/api/faculty/classes/{$classA->id}/attendance/sessions?include_records=1")
        ->assertOk();
    $attachmentUrl = (string) $sessionsRes->json('data.0.records.0.excuse_attachment_url');
    expect($attachmentUrl)->toContain('/excuse-attachment');
    $this->get("/api/faculty/classes/{$classA->id}/attendance/sessions/{$session->id}/records/{$excuseRecordId}/excuse-attachment")
        ->assertOk();

    // Student waitlists endpoint works with a REAL EnrollmentClassWaitlist row (previously 500 RelationNotFoundException)
    $course = Course::factory()->create(['school_id' => $school->id]);
    $subject = Subject::factory()->create(['school_id' => $school->id, 'course_id' => $course->id, 'code' => 'CS499']);
    $stuEnrollment = StudentEnrollment::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 4,
        'status' => 'Enrolled',
    ]);
    $subEnrollment = SubjectEnrollment::query()->create([
        'school_id' => $school->id,
        'enrollment_id' => $stuEnrollment->id,
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 4,
    ]);
    EnrollmentClassWaitlist::query()->create([
        'school_id' => $school->id,
        'student_enrollment_id' => $stuEnrollment->id,
        'student_id' => $student->id,
        'subject_enrollment_id' => $subEnrollment->id,
        'subject_id' => $subject->id,
        'preferred_class_id' => $classA->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'position' => 1,
        'status' => EnrollmentClassWaitlist::StatusWaiting,
    ]);
    Sanctum::actingAs($studentUser, ['mobile:read', 'mobile:write']);
    $this->getJson('/api/v1/student/enrollments/waitlists')
        ->assertOk()
        ->assertJsonPath('data.0.subject_code', 'CS499')
        ->assertJsonPath('data.0.section', 'BSCS-4A')
        ->assertJsonPath('data.0.position', 1);

    // Guardian summary does NOT leak draft posts in upcoming_deadlines
    $linkRes = $this->postJson('/api/v1/student/guardian-links', [
        'guardian_name' => 'Parent Guard',
        'relationship' => 'Father',
    ])->assertCreated();
    $gToken = (string) $linkRes->json('data.token');
    $gSummary = $this->withHeaders(['X-Guardian-Token' => $gToken])
        ->getJson('/api/v1/guardian/summary')
        ->assertOk();
    $deadlineTitles = collect($gSummary->json('data.upcoming_deadlines'))->pluck('title')->all();
    expect($deadlineTitles)->not->toContain('Hidden Draft Quiz');

    // Admin UUID export job route accepts UUID (whereNumber removed)
    Sanctum::actingAs($deanUser, ['mobile:read', 'mobile:write']);
    $export = AssessmentExport::query()->create([
        'user_id' => $deanUser->id,
        'school_id' => $school->id,
        'status' => 'failed',
        'stage' => 'failed',
        'filters' => [],
        'percentage' => 40,
        'message' => 'Failed export',
        'error_message' => 'Timeout',
    ]);
    $this->getJson("/api/v1/admin/jobs/{$export->id}")
        ->assertOk()
        ->assertJsonPath('job.id', (string) $export->id);

    // Hybrid Dean can bulk-update grades via PATCH /api/class-enrollments/class/{id}/bulk-grades using enrollment_id
    $this->patchJson("/api/class-enrollments/class/{$classA->id}/bulk-grades", [
        'grades' => [
            ['enrollment_id' => $enrollment->id, 'prelim_grade' => 92],
        ],
    ])->assertOk();

    // Intervention by enrollment_id targets the exact enrollment
    $this->postJson("/api/v1/faculty/classes/{$classA->id}/interventions", [
        'enrollment_id' => $enrollment->id,
        'category' => 'grades',
        'message' => 'Please review your quiz feedback before next lab.',
    ])->assertCreated()
        ->assertJsonPath('data.student_id', $student->id);

    // MobileDeviceToken equal quiet hours (normalized 08:00 vs 8:00) must NOT silence 24/7
    $tok = new MobileDeviceToken([
        'quiet_hours_start' => '08:00',
        'quiet_hours_end' => '8:00',
        'timezone' => 'Asia/Manila',
    ]);
    expect($tok->isInQuietHours(now()))->toBeFalse();
});

it('matches specific_students past-due posts by class_enrollments.id rather than student_id in DetectAtRiskStudentsTool', function (): void {
    $school = School::factory()->create();
    $faculty = Faculty::factory()->create(['school_id' => $school->id, 'email' => 'specific.audience@example.test']);
    $facultyUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Professor,
        'email' => $faculty->email,
        'record_id' => $faculty->id,
    ]);

    $fillerClass = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $faculty->id,
        'subject_code' => 'CS100',
    ]);
    $class = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $faculty->id,
        'subject_code' => 'CS202',
    ]);

    $studentAssigned = Student::factory()->create(['school_id' => $school->id, 'first_name' => 'Assigned', 'last_name' => 'Student']);
    $studentUnassigned = Student::factory()->create(['school_id' => $school->id, 'first_name' => 'Unassigned', 'last_name' => 'Student']);
    $studentDropped = Student::factory()->create(['school_id' => $school->id, 'first_name' => 'Dropped', 'last_name' => 'Student']);
    $fillerStudent = Student::factory()->create(['school_id' => $school->id, 'first_name' => 'Filler', 'last_name' => 'Student']);

    // Shift class_enrollments auto-increment so enrollmentAssigned->id collides with studentUnassigned->id (and differs from studentAssigned->id)
    $fillerClass->class_enrollments()->create([
        'school_id' => $school->id,
        'student_id' => $fillerStudent->id,
        'status' => true,
    ]);

    $enrollmentAssigned = $class->class_enrollments()->create([
        'school_id' => $school->id,
        'student_id' => $studentAssigned->id,
        'status' => true,
    ]);
    $class->class_enrollments()->create([
        'school_id' => $school->id,
        'student_id' => $studentUnassigned->id,
        'status' => true,
    ]);
    $droppedEnrollment = $class->class_enrollments()->create([
        'school_id' => $school->id,
        'student_id' => $studentDropped->id,
        'status' => false,
        'enrollment_status' => 'dropped',
    ]);

    expect((int) $enrollmentAssigned->id)->not->toBe((int) $studentAssigned->id)
        ->and((int) $enrollmentAssigned->id)->toBe((int) $studentUnassigned->id);

    $specificPastDue = ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Remedial Lab Worksheet',
        'type' => 'assignment',
        'publication_status' => 'published',
        'audience_mode' => 'specific_students',
        'assigned_student_ids' => ['invalid', (int) $enrollmentAssigned->id, (int) $droppedEnrollment->id],
        'due_at' => now()->subDays(2),
    ]);

    // Scheduled post whose published_at has already passed and due_at has passed MUST also count for assigned students
    $scheduledPastDue = ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Scheduled Live Lab',
        'type' => 'assignment',
        'publication_status' => 'scheduled',
        'published_at' => now()->subDays(3),
        'audience_mode' => 'specific_students',
        'assigned_student_ids' => [(string) $enrollmentAssigned->id],
        'due_at' => now()->subHours(6),
    ]);

    // Legacy draft (publication_status null, status 'draft') must NEVER flag students
    ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Legacy Unreleased Draft',
        'type' => 'assignment',
        'publication_status' => null,
        'status' => 'draft',
        'audience_mode' => 'all_students',
        'due_at' => now()->subDays(2),
    ]);

    // Empty specific_students audience should not falsely flag any student
    ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Empty Audience Post',
        'type' => 'assignment',
        'publication_status' => 'published',
        'audience_mode' => 'specific_students',
        'assigned_student_ids' => [],
        'due_at' => now()->subDay(),
    ]);

    $this->actingAs($facultyUser);
    $result = json_decode((string) (new DetectAtRiskStudentsTool)->handle(new AiToolRequest([
        'class_id' => $class->id,
    ])), true);

    expect($result['at_risk_count'])->toBe(1)
        ->and($result['students'][0]['student_id'])->toBe($studentAssigned->id)
        ->and($result['students'][0]['missing_submissions'])->toBe(2);

    // Once the assigned student submits both past-due posts, nobody is flagged
    ClassPostSubmission::query()->create([
        'class_post_id' => $specificPastDue->id,
        'student_id' => $studentAssigned->id,
        'status' => 'submitted',
        'submitted_at' => now()->subHour(),
    ]);
    ClassPostSubmission::query()->create([
        'class_post_id' => $scheduledPastDue->id,
        'student_id' => $studentAssigned->id,
        'status' => 'submitted',
        'submitted_at' => now()->subMinutes(30),
    ]);

    $afterSubmit = json_decode((string) (new DetectAtRiskStudentsTool)->handle(new AiToolRequest([
        'class_id' => $class->id,
    ])), true);

    expect($afterSubmit['at_risk_count'])->toBe(0)
        ->and($afterSubmit['students'])->toBe([]);
});

it('never leaks faculty class reminders to student, legacy user, cross-school, or mismatched-email accounts via record_id collision', function (): void {
    Notification::fake();
    Cache::flush();

    $school = School::factory()->create([
        'metadata' => [
            'current_school_year' => '2026 - 2027',
            'current_semester' => 1,
        ],
    ]);
    $otherSchool = School::factory()->create([
        'metadata' => [
            'current_school_year' => '2026 - 2027',
            'current_semester' => 1,
        ],
    ]);

    // Case 1: Faculty has an email with no user account, while a Student, SHS student, legacy User, and unrelated Admin share record_id === faculty.id
    $unregisteredFaculty = Faculty::factory()->create([
        'school_id' => $school->id,
        'email' => 'unregistered.prof@example.test',
    ]);
    $collidingStudentUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Student,
        'email' => 'colliding.student@example.test',
        'record_id' => (string) $unregisteredFaculty->id,
    ]);
    $collidingShsUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::ShsStudent,
        'email' => 'colliding.shs@example.test',
        'record_id' => (string) $unregisteredFaculty->id,
    ]);
    $collidingLegacyUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::User,
        'email' => 'colliding.legacy@example.test',
        'record_id' => (string) $unregisteredFaculty->id,
    ]);
    $mismatchedAdminUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Admin,
        'email' => 'other.admin@example.test',
        'record_id' => (string) $unregisteredFaculty->id,
    ]);

    $class1 = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $unregisteredFaculty->id,
        'subject_code' => 'HIST101',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    Schedule::query()->create([
        'class_id' => $class1->id,
        'day_of_week' => 'Thursday',
        'start_time' => '10:00:00',
        'end_time' => '11:00:00',
    ]);

    // Case 2: Blank-email faculty in School A; colliding Student, legacy User, cross-school Professor (School B),
    // and same-school SecurityGuard are all created BEFORE the actual Professor in School A.
    $noEmailFaculty = Faculty::factory()->create([
        'school_id' => $school->id,
        'email' => '',
    ]);
    $firstCollidingStudent = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Student,
        'email' => 'first.student@example.test',
        'record_id' => (string) $noEmailFaculty->id,
    ]);
    $firstCollidingLegacyUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::User,
        'email' => 'first.legacy@example.test',
        'record_id' => (string) $noEmailFaculty->id,
    ]);
    $crossSchoolProfessor = User::factory()->create([
        'school_id' => $otherSchool->id,
        'role' => UserRole::Professor,
        'email' => 'other.school.prof@example.test',
        'record_id' => (string) $noEmailFaculty->id,
    ]);
    $collidingGuardUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::SecurityGuard,
        'email' => 'guard.same.school@example.test',
        'record_id' => (string) $noEmailFaculty->id,
    ]);
    $actualProfessorUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Professor,
        'email' => 'actual.prof@example.test',
        'record_id' => (string) $noEmailFaculty->id,
    ]);

    $class2 = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $noEmailFaculty->id,
        'subject_code' => 'PHYS101',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    Schedule::query()->create([
        'class_id' => $class2->id,
        'day_of_week' => 'Thursday',
        'start_time' => '10:00:00',
        'end_time' => '11:00:00',
    ]);

    // Case 3: Blank-email faculty in School C whose ONLY colliding record_id user belongs to School B must NOT receive a reminder
    $thirdSchool = School::factory()->create([
        'metadata' => [
            'current_school_year' => '2026 - 2027',
            'current_semester' => 1,
        ],
    ]);
    $crossSchoolOnlyFaculty = Faculty::factory()->create([
        'school_id' => $thirdSchool->id,
        'email' => '',
    ]);
    $isolatedOtherSchoolProf = User::factory()->create([
        'school_id' => $otherSchool->id,
        'role' => UserRole::Professor,
        'email' => 'isolated.other.prof@example.test',
        'record_id' => (string) $crossSchoolOnlyFaculty->id,
    ]);
    $class3 = Classes::factory()->create([
        'school_id' => $thirdSchool->id,
        'faculty_id' => $crossSchoolOnlyFaculty->id,
        'subject_code' => 'CHEM101',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    Schedule::query()->create([
        'class_id' => $class3->id,
        'day_of_week' => 'Thursday',
        'start_time' => '10:00:00',
        'end_time' => '11:00:00',
    ]);

    // Case 4: Blank-email faculty matched via faculty_id_number fallback when record_id is absent
    $fourthSchool = School::factory()->create([
        'metadata' => [
            'current_school_year' => '2026 - 2027',
            'current_semester' => 1,
        ],
    ]);
    $idNumFaculty = Faculty::factory()->create([
        'school_id' => $fourthSchool->id,
        'email' => '',
        'faculty_id_number' => 'FAC-IDNUM-777',
    ]);
    $idNumProfessor = User::factory()->create([
        'school_id' => $fourthSchool->id,
        'role' => UserRole::Professor,
        'email' => 'idnum.prof@example.test',
        'record_id' => null,
        'faculty_id_number' => 'FAC-IDNUM-777',
    ]);
    $class4 = Classes::factory()->create([
        'school_id' => $fourthSchool->id,
        'faculty_id' => $idNumFaculty->id,
        'subject_code' => 'BIO101',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    Schedule::query()->create([
        'class_id' => $class4->id,
        'day_of_week' => 'Thursday',
        'start_time' => '10:00:00',
        'end_time' => '11:00:00',
    ]);

    $exit = Artisan::call('students:send-class-reminders', [
        '--now' => '2026-12-03 09:50:00',
        '--upcoming-only' => true,
        '--lead-minutes' => 15,
    ]);

    expect($exit)->toBe(0);
    Notification::assertNotSentTo($collidingStudentUser, StudentClassReminderNotification::class);
    Notification::assertNotSentTo($collidingShsUser, StudentClassReminderNotification::class);
    Notification::assertNotSentTo($collidingLegacyUser, StudentClassReminderNotification::class);
    Notification::assertNotSentTo($mismatchedAdminUser, StudentClassReminderNotification::class);
    Notification::assertNotSentTo($firstCollidingStudent, StudentClassReminderNotification::class);
    Notification::assertNotSentTo($firstCollidingLegacyUser, StudentClassReminderNotification::class);
    Notification::assertNotSentTo($crossSchoolProfessor, StudentClassReminderNotification::class);
    Notification::assertNotSentTo($collidingGuardUser, StudentClassReminderNotification::class);
    Notification::assertNotSentTo($isolatedOtherSchoolProf, StudentClassReminderNotification::class);
    Notification::assertSentTo($actualProfessorUser, StudentClassReminderNotification::class);
    Notification::assertSentTo($idNumProfessor, StudentClassReminderNotification::class);
});

it('independently duplicates uploaded private attachments onto sibling sections during cross-section publishing', function (): void {
    Notification::fake();
    Storage::fake('private');

    $school = School::factory()->create();
    $faculty = Faculty::factory()->create(['school_id' => $school->id, 'email' => 'cross.attach@example.test']);
    $facultyUser = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Professor,
        'email' => $faculty->email,
        'record_id' => $faculty->id,
    ]);
    $facultyUser->addToOrganization($school, ['is_primary' => true, 'is_active' => true]);

    $otherFaculty = Faculty::factory()->create(['school_id' => $school->id, 'email' => 'other.attach@example.test']);

    $classA = Classes::factory()->create(['school_id' => $school->id, 'faculty_id' => $faculty->id, 'subject_code' => 'CS310', 'section' => 'A']);
    $classB = Classes::factory()->create(['school_id' => $school->id, 'faculty_id' => $faculty->id, 'subject_code' => 'CS310', 'section' => 'B']);
    $classC = Classes::factory()->create(['school_id' => $school->id, 'faculty_id' => $faculty->id, 'subject_code' => 'CS310', 'section' => 'C']);
    $unauthorizedClass = Classes::factory()->create(['school_id' => $school->id, 'faculty_id' => $otherFaculty->id, 'subject_code' => 'CS310', 'section' => 'Z']);

    $primaryStudent = Student::factory()->create(['school_id' => $school->id]);
    $primaryEnrollment = $classA->class_enrollments()->create([
        'school_id' => $school->id,
        'student_id' => $primaryStudent->id,
        'status' => true,
    ]);

    $siblingStudentUser = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student]);
    $siblingStudentUser->addToOrganization($school, ['is_primary' => true, 'is_active' => true]);
    $siblingStudent = Student::factory()->create([
        'school_id' => $school->id,
        'user_id' => $siblingStudentUser->id,
        'email' => $siblingStudentUser->email,
    ]);
    $classB->class_enrollments()->create([
        'school_id' => $school->id,
        'student_id' => $siblingStudent->id,
        'status' => true,
    ]);

    Sanctum::actingAs($facultyUser, ['mobile:read', 'mobile:write']);

    $pdfContent = "%PDF-1.4\nCross-section lab worksheet\n%%EOF";
    $txtContent = "Lab 4 starter notes\n";
    $uploadedPdf = UploadedFile::fake()->createWithContent('lab-handout.pdf', $pdfContent);
    $uploadedTxt = UploadedFile::fake()->createWithContent('starter-notes.txt', $txtContent);

    $res = $this->post("/api/v1/faculty/classes/{$classA->id}/posts", [
        'title' => 'Lab 4 Handout',
        'type' => 'assignment',
        'publication_status' => 'published',
        'audience_mode' => 'specific_students',
        'assigned_student_ids' => [$primaryEnrollment->id],
        'attachments' => [$uploadedPdf, $uploadedTxt],
        'links' => [
            ['name' => 'Reference Docs', 'url' => 'https://example.test/docs'],
        ],
        'target_class_ids' => [$classB->id, $classC->id, $unauthorizedClass->id],
    ], ['Accept' => 'application/json'])->assertCreated();

    expect($res->json('cross_published'))->toHaveCount(2);
    $crossByClass = collect($res->json('cross_published'))->keyBy('class_id');
    expect($crossByClass->has($classB->id))->toBeTrue()
        ->and($crossByClass->has($classC->id))->toBeTrue()
        ->and(ClassPost::query()->where('class_id', $unauthorizedClass->id)->count())->toBe(0);

    $primaryPost = ClassPost::query()->findOrFail((int) $res->json('data.id'));
    $siblingPostB = ClassPost::query()->findOrFail((int) $crossByClass->get($classB->id)['post_id']);
    $siblingPostC = ClassPost::query()->findOrFail((int) $crossByClass->get($classC->id)['post_id']);

    expect($primaryPost->audience_mode)->toBe('specific_students')
        ->and($siblingPostB->audience_mode)->toBe('all_students')
        ->and($siblingPostC->audience_mode)->toBe('all_students');

    $primaryFiles = collect($primaryPost->attachments)->where('kind', 'file')->values();
    $siblingFilesB = collect($siblingPostB->attachments)->where('kind', 'file')->values();
    $siblingFilesC = collect($siblingPostC->attachments)->where('kind', 'file')->values();
    $siblingLinkB = collect($siblingPostB->attachments)->firstWhere('kind', 'link');

    expect($primaryFiles)->toHaveCount(2)
        ->and($siblingFilesB)->toHaveCount(2)
        ->and($siblingFilesC)->toHaveCount(2)
        ->and($siblingLinkB)->not->toBeNull();

    $primaryPdf = $primaryFiles->firstWhere('name', 'lab-handout.pdf');
    $siblingBPdf = $siblingFilesB->firstWhere('name', 'lab-handout.pdf');
    $siblingCPdf = $siblingFilesC->firstWhere('name', 'lab-handout.pdf');

    // Every section must own an independent stored private file path
    expect(count(array_unique([$primaryPdf['path'], $siblingBPdf['path'], $siblingCPdf['path']])))->toBe(3)
        ->and(Storage::disk('private')->get($siblingBPdf['path']))->toBe($pdfContent)
        ->and(Storage::disk('private')->get($siblingCPdf['path']))->toBe($pdfContent);

    // Sibling section's posts API returns a working download URL for faculty
    $siblingPostsRes = $this->getJson("/api/v1/faculty/classes/{$classB->id}/posts")->assertOk();
    $siblingApiFile = collect($siblingPostsRes->json('data.0.attachments'))->firstWhere('name', 'lab-handout.pdf');
    expect($siblingApiFile)->not->toBeNull();

    $facultyDownload = $this->get($siblingApiFile['url']);
    $facultyDownload->assertOk();
    expect($facultyDownload->streamedContent())->toBe($pdfContent);

    // Editing the primary post to replace its files deletes old primary files WITHOUT breaking sibling files
    $replacementPdf = UploadedFile::fake()->createWithContent('revised-primary.pdf', "%PDF-1.4\nRevised\n%%EOF");
    $this->post("/api/v1/faculty/classes/{$classA->id}/posts/{$primaryPost->id}", [
        '_method' => 'PATCH',
        'title' => 'Lab 4 Handout (Revised)',
        'attachments' => [$replacementPdf],
    ], ['Accept' => 'application/json'])->assertOk();

    expect(Storage::disk('private')->exists($primaryPdf['path']))->toBeFalse()
        ->and(Storage::disk('private')->exists($siblingBPdf['path']))->toBeTrue()
        ->and(Storage::disk('private')->exists($siblingCPdf['path']))->toBeTrue();

    // Force-deleting the primary section's post + its stored file must ALSO leave sibling files untouched
    app(ClassPostService::class)->deletePost($primaryPost->fresh(), force: true);
    expect(Storage::disk('private')->exists($siblingBPdf['path']))->toBeTrue()
        ->and(Storage::disk('private')->exists($siblingCPdf['path']))->toBeTrue();

    // Enrolled student in sibling section can still download the cloned file after primary edit & deletion
    Sanctum::actingAs($siblingStudentUser, ['mobile:read', 'mobile:write']);
    $siblingFilename = basename((string) $siblingBPdf['path']);
    $studentDownload = $this->get("/api/v1/student/classes/{$classB->id}/posts/attachments/{$siblingFilename}");
    $studentDownload->assertOk();
    expect($studentDownload->streamedContent())->toBe($pdfContent);
});

it('resolves faculty LMS notifications and action digests past colliding student record_ids, preserves Present on repeat QR check-in, and handles mixed batch approvals', function (): void {
    Notification::fake();
    Cache::flush();

    $school = School::factory()->create();
    $otherSchool = School::factory()->create();

    // Blank-email faculty whose record_id collides with an earlier Student, legacy User, and cross-school Professor
    $faculty = Faculty::factory()->create([
        'school_id' => $school->id,
        'email' => '',
    ]);
    $collidingStudent = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Student,
        'email' => 'lms.collide.student@example.test',
        'record_id' => (string) $faculty->id,
    ]);
    $collidingLegacy = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::User,
        'email' => 'lms.collide.legacy@example.test',
        'record_id' => (string) $faculty->id,
    ]);
    $crossSchoolProf = User::factory()->create([
        'school_id' => $otherSchool->id,
        'role' => UserRole::Professor,
        'email' => 'lms.collide.other@example.test',
        'record_id' => (string) $faculty->id,
    ]);
    $realProfessor = User::factory()->create([
        'school_id' => $school->id,
        'role' => UserRole::Professor,
        'email' => 'lms.real.prof@example.test',
        'record_id' => (string) $faculty->id,
    ]);
    $realProfessor->addToOrganization($school, ['is_primary' => true, 'is_active' => true]);

    $studentUser = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student]);
    $studentUser->addToOrganization($school, ['is_primary' => true, 'is_active' => true]);
    $student = Student::factory()->create([
        'school_id' => $school->id,
        'user_id' => $studentUser->id,
        'email' => $studentUser->email,
    ]);

    $class = Classes::factory()->create([
        'school_id' => $school->id,
        'faculty_id' => $faculty->id,
        'subject_code' => 'CS490',
    ]);
    $enrollment = $class->class_enrollments()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'status' => true,
    ]);
    $post = ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Capstone Defense Outline',
        'type' => 'assignment',
        'publication_status' => 'published',
        'total_points' => 50,
    ]);

    // 1. LmsNotificationService delivers submission notice to realProfessor despite colliding student/legacy/cross-school users
    app(SubmissionService::class)->submit($class, $post, $student, 'Draft outline attached.');
    Notification::assertSentTo($realProfessor, LmsActivityNotification::class);
    Notification::assertNotSentTo($collidingStudent, LmsActivityNotification::class);
    Notification::assertNotSentTo($collidingLegacy, LmsActivityNotification::class);
    Notification::assertNotSentTo($crossSchoolProf, LmsActivityNotification::class);

    // 2. SendFacultyActionDigestsCommand also delivers digest to realProfessor (and never colliding accounts)
    expect(Artisan::call('faculty:send-action-digests', ['--now' => '2026-12-10 07:30:00']))->toBe(0);
    Notification::assertSentToTimes($realProfessor, LmsActivityNotification::class, 2);
    Notification::assertNotSentTo($collidingStudent, LmsActivityNotification::class);
    Notification::assertNotSentTo($crossSchoolProf, LmsActivityNotification::class);

    // 3. Repeat QR check-in after late cutoff preserves an already-Present attendance mark
    $session = ClassAttendanceSession::query()->create([
        'class_id' => $class->id,
        'session_date' => now()->toDateString(),
        'starts_at' => now()->subMinutes(40)->format('H:i:s'),
        'topic' => 'Late Threshold Check',
    ]);
    ClassAttendanceRecord::query()->create([
        'class_attendance_session_id' => $session->id,
        'class_enrollment_id' => $enrollment->id,
        'class_id' => $class->id,
        'student_id' => $student->id,
        'status' => 'present',
        'marked_at' => now()->subMinutes(35),
    ]);

    Sanctum::actingAs($realProfessor, ['mobile:read', 'mobile:write']);
    $qrCode = (string) $this->postJson("/api/faculty/classes/{$class->id}/attendance/sessions/{$session->id}/qr-token")
        ->assertOk()
        ->json('data.code');

    Sanctum::actingAs($studentUser, ['mobile:read', 'mobile:write']);
    $this->postJson("/api/v1/student/classes/{$class->id}/attendance/check-in", [
        'code' => $qrCode,
    ])->assertOk()
        ->assertJsonPath('data.status', 'present')
        ->assertJsonPath('data.already_checked_in', true);

    expect(ClassAttendanceRecord::query()->where('class_attendance_session_id', $session->id)->where('class_enrollment_id', $enrollment->id)->value('status'))
        ->toBe(App\Enums\AttendanceStatus::Present);

    // 4. Batch approval handles mixed valid + invalid IDs gracefully without failing the whole batch
    $admin = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Admin]);
    $hold = StudentHold::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'office' => 'registrar',
        'hold_type' => 'administrative',
        'severity' => StudentHold::SeverityWarning,
        'title' => 'Mixed Batch Test Hold',
        'reason' => 'Review needed',
        'status' => StudentHold::StatusActive,
        'placed_by' => $admin->id,
        'placed_at' => now(),
    ]);
    Sanctum::actingAs($admin, ['mobile:read', 'mobile:write']);
    $batchRes = $this->postJson('/api/v1/admin/approvals/batch-decide', [
        'approval_ids' => ["HOLD-{$hold->id}", 'INVALID-ID', 'HOLD-999999'],
        'decision' => 'approved',
        'note' => 'Batch verification',
    ])->assertOk();

    expect($batchRes->json('data.succeeded'))->toBe(["HOLD-{$hold->id}"])
        ->and($batchRes->json('data.failed'))->toHaveCount(2);
});

it('fixes faculty portal class comments, faculty search shape, FcmChannel metadata forwarding, student classes school_year filter, faculty email-changed fallback, AI provider enforcement, partial device preference preservation, and multi-school tuition due dates', function (): void {
    Notification::fake();
    Cache::flush();

    $schoolA = School::factory()->create([
        'metadata' => ['tuition_due_date' => '2026-12-20'],
    ]);
    $schoolB = School::factory()->create([
        'metadata' => ['tuition_due_date' => '2026-12-28'],
    ]);

    // 1. Faculty with updated login email (faculty.email != user.email) linked by record_id + colliding Admin
    $faculty = Faculty::factory()->create([
        'school_id' => $schoolA->id,
        'email' => 'hr.original.prof@example.test',
        'faculty_id_number' => 'FAC-EMAIL-CHANGE',
    ]);
    $collidingAdmin = User::factory()->create([
        'school_id' => $schoolA->id,
        'role' => UserRole::Admin,
        'email' => 'admin.collide@example.test',
        'record_id' => (string) $faculty->id,
        'department' => 'Registrar Office',
    ]);
    $collidingAdmin->addToOrganization($schoolA, ['is_primary' => true, 'is_active' => true]);

    $renamedProf = User::factory()->create([
        'school_id' => $schoolA->id,
        'role' => UserRole::Professor,
        'email' => 'prof.newlogin@example.test',
        'record_id' => (string) $faculty->id,
        'faculty_id_number' => 'FAC-EMAIL-CHANGE',
    ]);
    $renamedProf->addToOrganization($schoolA, ['is_primary' => true, 'is_active' => true]);

    $studentUser = User::factory()->create(['school_id' => $schoolA->id, 'role' => UserRole::Student]);
    $studentUser->addToOrganization($schoolA, ['is_primary' => true, 'is_active' => true]);
    $student = Student::factory()->create([
        'school_id' => $schoolA->id,
        'user_id' => $studentUser->id,
        'email' => $studentUser->email,
        'first_name' => 'Elena',
        'last_name' => 'Vega',
    ]);

    $class = Classes::factory()->create([
        'school_id' => $schoolA->id,
        'faculty_id' => $faculty->id,
        'subject_code' => 'CS455',
        'section' => 'BSCS-4Z',
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ]);
    $class->class_enrollments()->create([
        'school_id' => $schoolA->id,
        'student_id' => $student->id,
        'status' => true,
    ]);
    $post = ClassPost::query()->create([
        'class_id' => $class->id,
        'title' => 'Distributed Systems Paper',
        'type' => 'assignment',
        'publication_status' => 'published',
        'total_points' => 100,
    ]);

    // Private student comment triggers LmsNotificationService to renamedProf (NOT collidingAdmin) WITH student_id metadata
    Sanctum::actingAs($studentUser, ['mobile:read', 'mobile:write']);
    $this->postJson("/api/v1/student/classes/{$class->id}/posts/{$post->id}/comments", [
        'body' => 'Private question about citation format',
        'visibility' => 'private',
    ])->assertCreated();
    Notification::assertSentTo($renamedProf, LmsActivityNotification::class, function (LmsActivityNotification $n) use ($class, $post, $student, $renamedProf): bool {
        $fcm = $n->toFcm($renamedProf);

        return ($fcm['class_id'] ?? null) === (int) $class->id
            && ($fcm['post_id'] ?? null) === (int) $post->id
            && ($fcm['visibility'] ?? null) === 'private'
            && ($fcm['student_id'] ?? null) === (int) $student->id;
    });
    Notification::assertNotSentTo($collidingAdmin, LmsActivityNotification::class);

    // 2. FcmChannel forwards top-level scalar metadata (class_id, post_id, visibility, student_id) through real FcmPushService
    $profToken = str_repeat('fcm_prof_', 6);
    MobileDeviceToken::query()->create([
        'user_id' => $renamedProf->id,
        'school_id' => $schoolA->id,
        'token_hash' => MobileDeviceToken::hashToken($profToken),
        'token' => $profToken,
        'platform' => 'android',
        'lms_notifications_enabled' => true,
    ]);
    config()->set('mobile.fcm.enabled', true);
    config()->set('mobile.fcm.project_id', 'koakademy-test-fcm');
    config()->set('mobile.fcm.service_account_json', json_encode([
        'project_id' => 'koakademy-test-fcm',
        'client_email' => 'fcm-sender@koakademy-test-fcm.iam.gserviceaccount.com',
        'private_key' => 'unused-because-token-cached',
    ], JSON_THROW_ON_ERROR));
    Cache::put(
        'koakademy:fcm:oauth2_access_token:'.hash('sha256', 'koakademy-test-fcm|fcm-sender@koakademy-test-fcm.iam.gserviceaccount.com'),
        'fake-fcm-access-token',
        3600,
    );
    $capturedFcmData = [];
    Illuminate\Support\Facades\Http::fake([
        'https://fcm.googleapis.com/v1/projects/koakademy-test-fcm/messages:send' => function (Illuminate\Http\Client\Request $request) use (&$capturedFcmData) {
            $capturedFcmData = (array) ($request->data()['message']['data'] ?? []);

            return Illuminate\Support\Facades\Http::response(['name' => 'projects/koakademy-test-fcm/messages/1'], 200);
        },
    ]);
    $channel = new App\Notifications\Channels\FcmChannel(app(App\Services\Push\FcmPushService::class));
    $commentNotif = new LmsActivityNotification(
        title: 'CS455 · Private comment',
        message: 'Elena Vega: Private question',
        activityType: 'lms_comment_posted',
        actionUrl: "/faculty/classes/{$class->id}",
        meta: [
            'class_id' => (int) $class->id,
            'post_id' => (int) $post->id,
            'visibility' => 'private',
            'student_id' => (int) $student->id,
        ],
    );
    $commentNotif->id = 'notif-uuid-123';
    $channel->send($renamedProf, $commentNotif);
    expect($capturedFcmData['class_id'] ?? null)->toBe((string) $class->id)
        ->and($capturedFcmData['post_id'] ?? null)->toBe((string) $post->id)
        ->and($capturedFcmData['visibility'] ?? null)->toBe('private')
        ->and($capturedFcmData['student_id'] ?? null)->toBe((string) $student->id)
        ->and($capturedFcmData['notification_id'] ?? null)->toBe('notif-uuid-123');
    config()->set('mobile.fcm.enabled', false);

    // 3. Faculty portal returns student ClassComment in data.messages using classPost relation (no silent RelationNotFoundException)
    $facultyMatchingEmailUser = User::factory()->create([
        'school_id' => $schoolA->id,
        'role' => UserRole::Professor,
        'email' => 'hr.original.prof@example.test',
    ]);
    $facultyMatchingEmailUser->addToOrganization($schoolA, ['is_primary' => true, 'is_active' => true]);
    Sanctum::actingAs($facultyMatchingEmailUser, ['mobile:read', 'mobile:write']);
    $portalRes = $this->getJson('/api/v1/faculty/portal')->assertOk();
    $commentMsg = collect($portalRes->json('data.messages'))->firstWhere('subject', 'Distributed Systems Paper');
    expect($commentMsg)->not->toBeNull()
        ->and($commentMsg['preview'])->toBe('Private question about citation format')
        ->and($commentMsg['class_id'])->toBe((int) $class->id)
        ->and($commentMsg['post_id'])->toBe((int) $post->id);

    // 4. Faculty search returns flat arrays for classes, students, and posts (not nested group maps)
    $searchRes = $this->getJson('/api/v1/faculty/search?q=Distributed')->assertOk();
    expect($searchRes->json('data.classes'))->toBeArray()
        ->and(array_is_list($searchRes->json('data.classes')))->toBeTrue()
        ->and($searchRes->json('data.students'))->toBeArray()
        ->and(array_is_list($searchRes->json('data.students')))->toBeTrue()
        ->and($searchRes->json('data.posts'))->toHaveCount(1)
        ->and($searchRes->json('data.posts.0.title'))->toBe('Distributed Systems Paper');

    // 5. GET /api/v1/student/classes?school_year=2026-2027 works cleanly (no undefined GeneralSettingsService::schoolYearVariants)
    Sanctum::actingAs($studentUser, ['mobile:read', 'mobile:write']);
    $studentClassesRes = $this->getJson('/api/v1/student/classes?school_year=2026-2027&semester=1')->assertOk();
    expect(collect($studentClassesRes->json('data'))->pluck('id'))->toContain($class->id);

    // 6. Approved excuse slip cannot be overwritten back to pending by student
    $session = ClassAttendanceSession::query()->create([
        'class_id' => $class->id,
        'session_date' => now()->toDateString(),
        'topic' => 'Approved Excuse Lock',
    ]);
    ClassAttendanceRecord::query()->create([
        'class_attendance_session_id' => $session->id,
        'class_enrollment_id' => $class->class_enrollments()->firstOrFail()->id,
        'class_id' => $class->id,
        'student_id' => $student->id,
        'status' => 'excused',
        'excuse_status' => 'approved',
        'excuse_reason' => 'Already approved medical leave',
    ]);
    $this->postJson("/api/v1/student/classes/{$class->id}/attendance/{$session->id}/excuse", [
        'reason' => 'Trying to overwrite approved excuse',
    ])->assertUnprocessable()->assertJsonPath('code', 'EXCUSE_ALREADY_APPROVED');

    // 7. Partial POST /api/v1/notifications/devices preserves existing preferences & quiet hours; explicit null clears quiet hours
    $fcmTok = str_repeat('p', 32);
    $this->postJson('/api/v1/notifications/devices', [
        'token' => $fcmTok,
        'platform' => 'android',
        'grades_notifications_enabled' => false,
        'quiet_hours_start' => '22:00',
        'quiet_hours_end' => '07:00',
    ])->assertOk()
        ->assertJsonPath('data.grades_notifications_enabled', false)
        ->assertJsonPath('data.quiet_hours_start', '22:00');

    // Partial re-register omitting preferences must NOT reset them
    $this->postJson('/api/v1/notifications/devices', [
        'token' => $fcmTok,
        'platform' => 'android',
    ])->assertOk()
        ->assertJsonPath('data.grades_notifications_enabled', false)
        ->assertJsonPath('data.quiet_hours_start', '22:00')
        ->assertJsonPath('data.quiet_hours_end', '07:00');

    // Explicit null clears quiet hours
    $this->postJson('/api/v1/notifications/devices', [
        'token' => $fcmTok,
        'quiet_hours_start' => null,
        'quiet_hours_end' => null,
    ])->assertOk()
        ->assertJsonPath('data.quiet_hours_start', null)
        ->assertJsonPath('data.quiet_hours_end', null)
        ->assertJsonPath('data.grades_notifications_enabled', false);

    // 8. AI Copilot rejects disabled/unknown explicit providers with 422 and rejects decisions without conversation_id
    Sanctum::actingAs($collidingAdmin, ['mobile:read', 'mobile:write']);
    $general = GeneralSetting::firstOrCreateGlobal();
    $general->update([
        'ai_settings' => [
            'enabled' => true,
            'primary_provider' => 'openai',
            'providers' => [
                'openai' => ['enabled' => false, 'api_key' => 'sk-disabled'],
                'ollama' => ['enabled' => true, 'api_key' => '', 'base_url' => 'http://localhost:11434', 'default_chat_model' => 'llama3'],
            ],
        ],
    ]);
    $this->postJson('/api/v1/ai/chat', [
        'provider' => 'openai',
        'message' => 'Test disabled provider',
    ])->assertUnprocessable()->assertJsonPath('code', 'PROVIDER_UNAVAILABLE');

    $this->postJson('/api/v1/ai/chat', [
        'provider' => 'ollama',
        'decisions' => ['call-1' => ['action' => 'approve']],
    ])->assertUnprocessable()->assertJsonPath('code', 'CONVERSATION_REQUIRED');

    // 9. Admin portal resolves raw string users.department cleanly and approvals paginates cleanly with has_more=false past end
    $this->getJson('/api/v1/admin/portal')
        ->assertOk()
        ->assertJsonPath('data.admin.office', 'Registrar Office');

    $this->getJson('/api/v1/admin/approvals?category=enrollment&page=5&per_page=10')
        ->assertOk()
        ->assertJsonPath('meta.has_more', false);

    // 10. Per-school tuition due date reminders fire independently per school metadata
    $studentUserB = User::factory()->create(['school_id' => $schoolB->id, 'role' => UserRole::Student]);
    $studentB = Student::factory()->create([
        'school_id' => $schoolB->id,
        'user_id' => $studentUserB->id,
        'email' => $studentUserB->email,
    ]);
    StudentTuition::query()->create([
        'student_id' => $student->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 1,
        'overall_tuition' => 10000,
        'total_tuition' => 10000,
        'paid' => 2000,
        'total_balance' => 8000,
    ]);
    StudentTuition::query()->create([
        'student_id' => $studentB->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 1,
        'overall_tuition' => 12000,
        'total_tuition' => 12000,
        'paid' => 0,
        'total_balance' => 12000,
    ]);

    // 2026-12-19 is 1 day before schoolA's due date (2026-12-20), NOT a milestone for schoolB (2026-12-28 = 9d)
    expect(Artisan::call('finance:send-tuition-reminders', ['--now' => '2026-12-19 08:00:00']))->toBe(0);
    Notification::assertSentTo($studentUser, LmsActivityNotification::class, fn (LmsActivityNotification $n): bool => ($n->toDatabase($studentUser)['type'] ?? '') === 'tuition_due_reminder');
    Notification::assertNotSentTo($studentUserB, LmsActivityNotification::class);
});
