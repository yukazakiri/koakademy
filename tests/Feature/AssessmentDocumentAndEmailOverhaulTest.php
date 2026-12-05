<?php

declare(strict_types=1);

use App\Enrollment\EnrollmentPolicyPreset;
use App\Enums\EnrollStat;
use App\Enums\UserRole;
use App\Jobs\SendClassChangeNotificationJob;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentPolicySnapshot;
use App\Models\GeneralSetting;
use App\Models\Resource;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Notifications\MigrateToStudent;
use App\Services\AssessmentFormDataService;
use App\Services\PdfGenerationService;
use App\Support\PrivateExportStorage;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\LaravelPdf\PdfBuilder;

beforeEach(function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);
});

it('builds unified assessment data with enrollment course, online labels, sunday schedule, hidden drafts, and dynamic modular rate', function (): void {
    $studentCourse = Course::factory()->create(['code' => 'BSBA', 'title' => 'Bachelor of Science in Business Administration']);
    $enrollmentCourse = Course::factory()->create(['code' => 'BSCS', 'title' => 'Bachelor of Science in Computer Science', 'lec_per_unit' => 500, 'lab_per_unit' => 800]);
    $room = Room::factory()->create(['name' => 'Room 304']);

    $student = Student::factory()->create([
        'course_id' => $studentCourse->id,
        'academic_year' => 2,
    ]);

    $configuration = EnrollmentPolicyPreset::standard();
    $configuration['billing']['configuration']['modular_fee'] = 1750;
    $snapshot = EnrollmentPolicySnapshot::factory()->create(['configuration' => $configuration]);

    $enrollment = StudentEnrollment::withoutEvents(fn () => StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $enrollmentCourse->id,
        'school_year' => '2026 - 2027',
        'semester' => 2,
        'academic_year' => 2,
        'status' => EnrollStat::Pending->value,
        'workflow_runtime' => StudentEnrollment::WorkflowRuntimePolicyV1,
        'enrollment_policy_snapshot_id' => $snapshot->id,
    ]));

    $subject = Subject::factory()->create([
        'course_id' => $enrollmentCourse->id,
        'code' => 'CS201',
        'title' => 'Data Structures',
        'lecture' => 3,
        'laboratory' => 1,
        'units' => 4,
    ]);

    $class = Classes::factory()->create([
        'subject_id' => $subject->id,
        'subject_code' => $subject->code,
        'section' => 'A',
        'room_id' => $room->id,
        'school_year' => '2026 - 2027',
        'semester' => 2,
    ]);

    Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $room->id,
        'day_of_week' => 'Sunday',
        'start_time' => '09:00:00',
        'end_time' => '11:00:00',
        'delivery_mode' => Classes::DELIVERY_ONLINE_SYNCHRONOUS,
        'status' => 'published',
    ]);

    Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $room->id,
        'day_of_week' => 'Tuesday',
        'start_time' => '13:00:00',
        'end_time' => '15:00:00',
        'delivery_mode' => Classes::DELIVERY_FACE_TO_FACE,
        'status' => 'draft',
    ]);

    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'class_id' => $class->id,
        'academic_year' => 2,
        'school_year' => '2026 - 2027',
        'semester' => 2,
        'enrolled_lecture_units' => 3,
        'enrolled_laboratory_units' => 1,
        'lecture_fee' => 1500,
        'laboratory_fee' => 800,
        'is_modular' => true,
    ]);

    StudentTuition::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'school_year' => '2026 - 2027',
        'semester' => 2,
        'academic_year' => 2,
        'total_lectures' => 1500,
        'total_laboratory' => 800,
        'total_tuition' => 4050,
        'total_miscelaneous_fees' => 1000,
        'overall_tuition' => 5050,
        'total_balance' => 3050,
        'discount' => 0,
        'downpayment' => 2000,
        'status' => 'partially_paid',
    ]);

    $service = app(AssessmentFormDataService::class);
    $data = $service->build($enrollment);

    expect($data['student']['course_code'])->toBe('BSCS')
        ->and($data['enrollment']['is_official'])->toBeFalse()
        ->and($data['enrollment']['copy_label'])->toBe('Preliminary Assessment Copy')
        ->and($data['enrollment']['semester_label'])->toBe('2nd Semester')
        ->and($data['has_sunday_schedule'])->toBeTrue()
        ->and($data['totals']['modular_fee_per_subject'])->toBe(1750.0)
        ->and($data['totals']['modular_fee'])->toBe(1750.0)
        ->and($data['subjects'][0]['schedule']['sunday'])->toHaveCount(1)
        ->and($data['subjects'][0]['schedule']['sunday'][0]['is_online'])->toBeTrue()
        ->and($data['subjects'][0]['schedule']['sunday'][0]['location'])->not->toContain('Room:')
        ->and($data['subjects'][0]['schedule']['tuesday'])->toBeEmpty();

    $html = view('pdf.assesment-form', $service->buildViewData($enrollment))->render();

    expect($html)
        ->toContain('BSCS')
        ->toContain('Preliminary Assessment')
        ->toContain('Sun')
        ->toContain('1,750.00')
        ->not->toContain('2,400.00')
        ->not->toContain('Room: TBA');

    $options = PdfGenerationService::assessmentPdfOptions();
    expect($options['format'])->toBe('A4')
        ->and($options['landscape'])->toBeTrue()
        ->and($options['print_background'])->toBeTrue()
        ->and($options['margin_top'])->toBe('8mm')
        ->and($options['margin_right'])->toBe('8mm')
        ->and($options['margin_bottom'])->toBe('8mm')
        ->and($options['margin_left'])->toBe('8mm');
});

it('renders MigrateToStudent email with pdfAttached banner, enrollment summary, enrollment term, and valid download link', function (): void {
    $course = Course::factory()->create(['code' => 'BSIT', 'title' => 'BS Information Technology']);
    $student = Student::factory()->create([
        'course_id' => $course->id,
        'email' => 'official.student@example.com',
        'student_id' => 202699,
    ]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'academic_year' => 3,
        'status' => EnrollStat::VerifiedByCashier->value,
    ]);
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'IT301',
        'title' => 'Systems Integration',
        'units' => 3,
    ]);
    SubjectEnrollment::query()->create([
        'enrollment_id' => $enrollment->id,
        'student_id' => $student->id,
        'subject_id' => $subject->id,
        'academic_year' => 3,
        'school_year' => '2025 - 2026',
        'semester' => 2,
        'enrolled_lecture_units' => 3,
        'enrolled_laboratory_units' => 0,
        'lecture_fee' => 1500,
        'laboratory_fee' => 0,
    ]);

    Storage::fake('private_exports');
    $pdfPath = 'assessments/assessment-official-test.pdf';
    $pdfBytes = "%PDF-1.4\n%Official PDF\n%%EOF";
    Storage::disk('private_exports')->put($pdfPath, $pdfBytes);

    Resource::query()->create([
        'resourceable_type' => StudentEnrollment::class,
        'resourceable_id' => $enrollment->id,
        'type' => 'assessment',
        'file_path' => $pdfPath,
        'file_name' => 'Assessment_Official.pdf',
        'mime_type' => 'application/pdf',
        'disk' => 'private_exports',
        'file_size' => mb_strlen($pdfBytes, '8bit'),
        'metadata' => [
            'storage_disk' => 'private_exports',
            'school_year' => '2025 - 2026',
            'semester' => 2,
        ],
    ]);

    $notification = new MigrateToStudent($enrollment->fresh(), $pdfPath, requiresAttachment: true);
    $mail = $notification->toMail(new stdClass);
    $html = (string) $mail->render();

    expect($mail->rawAttachments)->toHaveCount(1)
        ->and($html)
        ->toContain('BSIT')
        ->toContain('IT301')
        ->toContain('2025 - 2026')
        ->toContain('2nd Semester')
        ->not->toContain('Semester 2nd Semester')
        ->toContain('Your Assessment Form PDF is attached to this email for easy reference.');

    $dbPayload = $notification->toDatabase(new stdClass);
    expect($dbPayload['actions'][0]['url'] ?? '')->toContain((string) $enrollment->id);
});

it('regenerates a fresh assessment PDF on SendClassChangeNotificationJob instead of reusing a stale PDF', function (): void {
    Mail::fake();
    Pdf::fake();
    Storage::fake(PrivateExportStorage::disk());

    $course = Course::factory()->create(['code' => 'BSEE']);
    $student = Student::factory()->create([
        'course_id' => $course->id,
        'email' => 'changed.schedule@example.com',
    ]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'status' => EnrollStat::VerifiedByCashier->value,
    ]);

    $stalePath = 'assessments/stale-assessment.pdf';
    Storage::disk(PrivateExportStorage::disk())->put($stalePath, "%PDF-1.4\nSTALE\n");

    Resource::query()->create([
        'resourceable_type' => StudentEnrollment::class,
        'resourceable_id' => $enrollment->id,
        'type' => 'assessment',
        'file_path' => $stalePath,
        'file_name' => 'stale.pdf',
        'mime_type' => 'application/pdf',
        'metadata' => ['storage_disk' => PrivateExportStorage::disk()],
    ]);

    $job = new SendClassChangeNotificationJob(
        studentEnrollment: $enrollment,
        classChanges: [[
            'subject_code' => 'EE101',
            'subject_title' => 'Circuits 1',
            'old_class_id' => null,
            'new_class_id' => null,
            'old_section' => 'Sec A',
            'new_section' => 'Sec B',
        ]],
        changeReason: 'Section transfer',
    );

    try {
        $job->handle();
    } catch (Throwable) {
        // Pdf::fake() intentionally skips writing bytes to the temporary file path.
    }

    Pdf::assertSaved(function (PdfBuilder $pdf): bool {
        return $pdf->viewName === 'pdf.assesment-form'
            && $pdf->format === 'A4'
            && $pdf->orientation === 'Landscape'
            && ($pdf->margins['top'] ?? null) === 8.0;
    });
});

it('allows a student to download only their own assessment PDF from the student portal', function (): void {
    Storage::fake(PrivateExportStorage::disk());

    $course = Course::factory()->create(['code' => 'BSN']);
    $ownerUser = User::factory()->create(['role' => UserRole::Student, 'email' => 'owner.student@example.com']);
    $otherUser = User::factory()->create(['role' => UserRole::Student, 'email' => 'other.student@example.com']);

    $ownerStudent = Student::factory()->create([
        'user_id' => $ownerUser->id,
        'email' => $ownerUser->email,
        'course_id' => $course->id,
    ]);
    Student::factory()->create([
        'user_id' => $otherUser->id,
        'email' => $otherUser->email,
        'course_id' => $course->id,
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $ownerStudent->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'status' => EnrollStat::VerifiedByCashier->value,
    ]);

    $pdfPath = 'assessments/student-portal-own.pdf';
    Storage::disk(PrivateExportStorage::disk())->put($pdfPath, "%PDF-1.4\n%Own Assessment\n");

    Resource::query()->create([
        'resourceable_type' => StudentEnrollment::class,
        'resourceable_id' => $enrollment->id,
        'type' => 'assessment',
        'file_path' => $pdfPath,
        'file_name' => 'My_Assessment.pdf',
        'mime_type' => 'application/pdf',
        'metadata' => ['storage_disk' => PrivateExportStorage::disk()],
    ]);

    $this->actingAs($ownerUser)
        ->get(route('student.enrollments.assessment.download', $enrollment))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    $this->actingAs($otherUser)
        ->get(route('student.enrollments.assessment.download', $enrollment))
        ->assertForbidden();
});
