<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Filament\Resources\StudentEnrollments\Api\Transformers\StudentEnrollmentTransformer;
use App\Models\Course;
use App\Models\Department;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentDocumentRecord;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

it('serves pulse analytics and supports simple admin record views & management endpoints', function (): void {
    $school = School::query()->firstOrCreate(
        ['code' => 'MAIN'],
        ['name' => 'KoAkademy Main Campus', 'is_active' => true],
    );

    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
        'school_portal_maintenance' => false,
    ]);

    $admin = User::factory()->create([
        'email' => 'revamp.admin@koakademy.edu',
        'role' => UserRole::Admin,
        'school_id' => $school->id,
    ]);

    $course = Course::query()->firstOrCreate(
        ['code' => 'BSCS'],
        ['title' => 'Bachelor of Science in Computer Science', 'department' => 'CCS', 'school_id' => $school->id, 'units' => 150, 'year_level' => 4, 'semester' => 1, 'is_active' => true],
    );

    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'student_id' => '2026-8801',
        'first_name' => 'Ada',
        'middle_name' => 'L.',
        'last_name' => 'Santos',
        'birth_date' => '2005-04-12',
        'gender' => 'Female',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'ada.revamp@student.koakademy.edu',
        'course_id' => $course->id,
        'academic_year' => 2,
    ]);

    $tuition = StudentTuition::query()->create([
        'student_id' => $student->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'academic_year' => 2,
        'total_tuition' => 30000,
        'overall_tuition' => 30000,
        'paid' => 10000,
        'total_balance' => 20000,
        'discount' => 0,
        'status' => 'Partial',
    ]);

    $faculty = Faculty::query()->create([
        'id' => (string) Str::uuid(),
        'school_id' => $school->id,
        'faculty_id_number' => 'F-2026-01',
        'first_name' => 'Marisol',
        'last_name' => 'Cruz',
        'email' => 'marisol.cruz@koakademy.edu',
        'password' => bcrypt('secret123'),
        'department' => 'Computer Studies',
        'position' => 'Associate Professor',
        'status' => 'active',
    ]);

    $doc = StudentDocumentRecord::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'document_key' => 'psa_birth_certificate',
        'status' => StudentDocumentRecord::StatusPendingReview,
        'file_name' => 'psa_ada.pdf',
        'mime_type' => 'application/pdf',
    ]);

    $hold = StudentHold::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'office' => 'accounting',
        'hold_type' => 'balance',
        'severity' => StudentHold::SeverityBlocking,
        'title' => 'Unsettled Prelim Balance',
        'reason' => 'Pending installment verification',
        'status' => StudentHold::StatusActive,
        'placed_by' => $admin->id,
        'placed_at' => now(),
    ]);

    Sanctum::actingAs($admin, ['*']);

    // 1. Admin Portal includes Pulse analytics & DOC approval
    $portal = $this->getJson('/api/v1/admin/portal');
    $portal->assertOk()
        ->assertJsonCount(7, 'data.analytics.revenue_series')
        ->assertJsonPath('data.analytics.payment_health.partial', 1)
        ->assertJsonPath('data.analytics.enrollment_funnel.pending_documents', 1)
        ->assertJsonPath('data.analytics.enrollment_funnel.active_holds', 1);

    // 2. Records overview + Faculty list + status update
    $this->getJson('/api/v1/admin/records/overview')
        ->assertOk()
        ->assertJsonPath('data.counts.faculty', 1)
        ->assertJsonPath('data.counts.pending_documents', 1)
        ->assertJsonPath('data.counts.active_holds', 1);

    $this->getJson('/api/v1/admin/records/faculty?q=Marisol')
        ->assertOk()
        ->assertJsonPath('data.0.faculty_id', 'F-2026-01');

    $this->postJson("/api/v1/admin/records/faculty/{$faculty->id}/status", ['status' => 'on_leave'])
        ->assertOk()
        ->assertJsonPath('data.status', 'on_leave');

    // 3. Create & update Department
    $deptRes = $this->postJson('/api/v1/admin/records/departments', [
        'code' => 'CENG99',
        'name' => 'College of Engineering & Robotics',
        'head_name' => 'Dr. Ramon Bautista',
        'location' => 'Science Wing 2F',
    ]);
    $deptRes->assertCreated()->assertJsonPath('data.code', 'CENG99');
    $deptId = $deptRes->json('data.id');

    $this->patchJson("/api/v1/admin/records/departments/{$deptId}", ['is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    // 4. Create Room & Event
    $this->postJson('/api/v1/admin/records/rooms', [
        'name' => 'CS Lab 405',
        'building' => 'Innovation Hall',
        'type' => 'Computer Lab',
        'capacity' => 45,
    ])->assertCreated()->assertJsonPath('data.name', 'CS Lab 405');

    $this->postJson('/api/v1/admin/records/events', [
        'title' => 'Finals Clearance Townhall',
        'category' => 'Academic',
        'location' => 'Main Auditorium',
        'max_attendees' => 300,
    ])->assertCreated()->assertJsonPath('data.title', 'Finals Clearance Townhall');

    // 5. Verify Student Document & Release Hold
    $this->postJson("/api/v1/admin/records/documents/{$doc->id}/decide", ['decision' => 'verified'])
        ->assertOk()
        ->assertJsonPath('data.status', 'verified');

    $this->postJson("/api/v1/admin/records/holds/{$hold->id}/release", ['note' => 'Verified at bursar'])
        ->assertOk()
        ->assertJsonPath('data.status', 'released');

    // 6. Quick Cashier Payment deducts from student tuition balance
    $payRes = $this->postJson('/api/v1/admin/records/payments', [
        'student_query' => '2026-8801',
        'amount' => 5000,
        'payment_method' => 'GCash',
        'reference_number' => 'GCASH-99112',
    ]);
    $payRes->assertCreated()
        ->assertJsonPath('data.amount', 5000)
        ->assertJsonPath('data.balance_after', 15000);

    expect((float) $tuition->refresh()->total_balance)->toBe(15000.0);

    // 7. Courses catalog + Maintenance toggle
    $this->getJson('/api/v1/admin/records/courses?q=BSCS')
        ->assertOk()
        ->assertJsonPath('data.0.code', 'BSCS');

    $this->patchJson('/api/v1/admin/records/maintenance', ['enabled' => true])
        ->assertOk()
        ->assertJsonPath('data.maintenance_mode', true);

    // 8. Student Detail, Class Detail & Searchable Schedules + Expanded Pulse Analytics
    $this->getJson("/api/v1/admin/records/students/{$student->id}")
        ->assertOk()
        ->assertJsonPath('data.student_id', '2026-8801')
        ->assertJsonPath('data.balance', 15000);

    $this->getJson('/api/v1/admin/records/schedules?day=All')
        ->assertOk()
        ->assertJsonStructure(['data']);

    $this->getJson('/api/v1/admin/portal')
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                'analytics' => [
                    'payment_methods',
                    'year_levels',
                    'schedule_load',
                    'room_utilization' => ['active_rooms', 'total_rooms', 'avg_fill_percent'],
                ],
            ],
        ]);
});

it('includes authoritative student checklist grades and grading config in admin student detail API', function (): void {
    $school = School::query()->firstOrCreate(
        ['code' => 'MAIN'],
        ['name' => 'KoAkademy Main Campus', 'is_active' => true],
    );

    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
        'school_portal_maintenance' => false,
    ]);

    $admin = User::factory()->create([
        'email' => 'checklist.admin@koakademy.edu',
        'role' => UserRole::Admin,
        'school_id' => $school->id,
    ]);

    $course = Course::query()->create([
        'code' => 'BSIT-CHK',
        'title' => 'Bachelor of Science in Information Technology',
        'department' => 'CCS',
        'school_id' => $school->id,
        'units' => 150,
        'year_level' => 4,
        'semester' => 1,
        'is_active' => true,
    ]);

    $ge1 = Subject::query()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'code' => 'GE-1',
        'title' => 'Understanding the Self',
        'units' => 3,
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 1,
        'semester' => 1,
        'classification' => 'internal',
    ]);

    $math = Subject::query()->create([
        'school_id' => $school->id,
        'course_id' => $course->id,
        'code' => 'MATH-1',
        'title' => 'Mathematics in the Modern World',
        'units' => 3,
        'lecture' => 3,
        'laboratory' => 0,
        'academic_year' => 1,
        'semester' => 1,
        'classification' => 'internal',
    ]);

    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'student_id' => '2026-9901',
        'first_name' => 'Ken',
        'last_name' => 'Reyes',
        'birth_date' => '2005-05-10',
        'gender' => 'Male',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'ken.reyes@student.koakademy.edu',
        'course_id' => $course->id,
        'academic_year' => 1,
    ]);

    $enrollment = StudentEnrollment::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 1,
        'status' => 'enrolled',
    ]);

    SubjectEnrollment::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'subject_id' => $ge1->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 1,
        'grade' => 91.50,
        'grade_outcome' => 'pass',
        'classification' => 'internal',
    ]);

    SubjectEnrollment::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'subject_id' => $math->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 1,
        'grade' => 68.00,
        'grade_outcome' => 'fail',
        'classification' => 'internal',
    ]);

    Sanctum::actingAs($admin, ['*']);

    $detailRes = $this->getJson("/api/v1/admin/records/students/{$student->id}");
    $detailRes->assertSuccessful()
        ->assertJsonPath('data.checklist.0.year', 1)
        ->assertJsonPath('data.checklist.0.semesters.0.semester', 1)
        ->assertJsonCount(2, 'data.checklist.0.semesters.0.subjects')
        ->assertJsonStructure([
            'data' => [
                'checklist',
                'non_credited_subjects',
                'grading_config' => ['input_type', 'direction', 'decimal_places', 'excluded_keywords', 'excluded_subject_ids', 'bands'],
                'grade_release_settings',
                'grade_release_periods',
            ],
        ]);

    $subjects = collect($detailRes->json('data.checklist.0.semesters.0.subjects'))->keyBy('code');
    expect($subjects->get('GE-1')['grade'])->toBe('91.5')
        ->and($subjects->get('GE-1')['status'])->toBe('Completed')
        ->and($subjects->get('GE-1')['id'])->toBeString()
        ->and($subjects->get('MATH-1')['grade'])->toBe('68')
        ->and($subjects->get('MATH-1')['status'])->toBe('Failed');

    $intakeRes = $this->getJson("/api/v1/admin/enrollments/intake/subjects?course_id={$course->id}&student_id={$student->id}");
    $intakeRes->assertSuccessful();
    $intakeByCode = collect($intakeRes->json('data'))->keyBy('code');
    expect($intakeByCode->get('GE-1')['grade'])->toBe('91.50')
        ->and($intakeByCode->get('MATH-1')['grade'])->toBe('68.00')
        ->and($intakeByCode->get('MATH-1')['grade_outcome'])->toBe('fail');

    $transformed = (new StudentEnrollmentTransformer($enrollment->load('subjectsEnrolled.subject')))
        ->toArray(request());
    $enrolledSubjects = collect($transformed['subjects_enrolled'])->keyBy('subject.code');
    expect((float) $enrolledSubjects->get('GE-1')['grade'])->toBe(91.5)
        ->and((float) $enrolledSubjects->get('MATH-1')['grade'])->toBe(68.0)
        ->and($enrolledSubjects->get('MATH-1')['grade_outcome'])->toBe('fail');
});
