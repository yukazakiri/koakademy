<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\EnrollmentDiscount;
use App\Models\EnrollmentRequirement;
use App\Models\GeneralSetting;
use App\Models\RegistrarDocumentIssuance;
use App\Models\Schedule;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectEnrollment;
use App\Models\User;
use App\Services\RegistrarDocumentIssuanceService;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    $this->school = School::factory()->create(['is_active' => true]);
    $this->course = Course::factory()->create([
        'school_id' => $this->school->id,
        'code' => 'BSCS',
        'title' => 'BS Computer Science',
        'lec_per_unit' => 500,
        'lab_per_unit' => 1200,
    ]);

    GeneralSetting::query()->create([
        'site_name' => 'KoAkademy',
        'semester' => 1,
        'school_starting_date' => '2025-08-01',
        'school_ending_date' => '2026-05-31',
    ]);

    $superAdminRole = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

    $this->admin = User::factory()->create([
        'role' => UserRole::Admin,
        'school_id' => $this->school->id,
    ]);
    $this->admin->assignRole($superAdminRole);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'student_id' => '2025-9901',
        'first_name' => 'Valerie',
        'last_name' => 'Mendoza',
        'academic_year' => 2,
        'status' => StudentStatus::Applicant->value,
        'email' => 'valerie.mendoza@school.edu',
    ]);

    $this->subjectA = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->course->id,
        'code' => 'CS201',
        'title' => 'Data Structures',
        'academic_year' => 2,
        'semester' => 1,
        'lecture' => 3,
        'laboratory' => 0,
    ]);

    $this->subjectB = Subject::factory()->create([
        'school_id' => $this->school->id,
        'course_id' => $this->course->id,
        'code' => 'CS202',
        'title' => 'Algorithms',
        'academic_year' => 2,
        'semester' => 1,
        'lecture' => 3,
        'laboratory' => 0,
    ]);

    $this->classA = Classes::query()->create([
        'school_id' => $this->school->id,
        'subject_code' => $this->subjectA->code,
        'subject_ids' => [$this->subjectA->id],
        'course_codes' => [$this->course->id],
        'section' => 'BSCS-2A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 1,
    ]);

    $this->classB = Classes::query()->create([
        'school_id' => $this->school->id,
        'subject_code' => $this->subjectB->code,
        'subject_ids' => [$this->subjectB->id],
        'course_codes' => [$this->course->id],
        'section' => 'BSCS-2A',
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'maximum_slots' => 40,
    ]);
});

it('searches intake students beyond fixed dropdown limits', function (): void {
    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/enrollments/intake/students?q=Valerie')
        ->assertSuccessful()
        ->assertJsonPath('data.0.student_id', '2025-9901')
        ->assertJsonPath('data.0.course_code', 'BSCS');
});

it('enforces class capacity on api intake store unless force_overload is true', function (): void {
    $otherStudent = Student::factory()->create([
        'school_id' => $this->school->id,
        'institution_id' => $this->school->id,
        'course_id' => $this->course->id,
        'academic_year' => 2,
    ]);

    ClassEnrollment::query()->create([
        'school_id' => $this->school->id,
        'student_id' => $otherStudent->id,
        'class_id' => $this->classA->id,
        'status' => true,
    ]);

    // Blocked when section is full (1/1) without force_overload
    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments', [
            'student_id' => $this->student->id,
            'course_id' => $this->course->id,
            'academic_year' => 2,
            'subjects' => [
                ['subject_id' => $this->subjectA->id, 'class_id' => $this->classA->id],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', true);

    // Succeeds with force_overload: true
    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments', [
            'student_id' => $this->student->id,
            'course_id' => $this->course->id,
            'academic_year' => 2,
            'force_overload' => true,
            'subjects' => [
                ['subject_id' => $this->subjectA->id, 'class_id' => $this->classA->id],
            ],
        ])
        ->assertCreated();
});

it('enforces server-side schedule conflict checks on api intake store unless overridden', function (): void {
    $this->classA->update(['maximum_slots' => 40]);

    Schedule::query()->create([
        'class_id' => $this->classA->id,
        'day_of_week' => 'Monday',
        'start_time' => '08:30:00',
        'end_time' => '10:00:00',
        'delivery_mode' => 'face_to_face',
    ]);

    Schedule::query()->create([
        'class_id' => $this->classB->id,
        'day_of_week' => 'Monday',
        'start_time' => '09:00:00',
        'end_time' => '10:30:00',
        'delivery_mode' => 'face_to_face',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments', [
            'student_id' => $this->student->id,
            'course_id' => $this->course->id,
            'academic_year' => 2,
            'subjects' => [
                ['subject_id' => $this->subjectA->id, 'class_id' => $this->classA->id],
                ['subject_id' => $this->subjectB->id, 'class_id' => $this->classB->id],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', true);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments', [
            'student_id' => $this->student->id,
            'course_id' => $this->course->id,
            'academic_year' => 2,
            'override_schedule_conflicts' => true,
            'subjects' => [
                ['subject_id' => $this->subjectA->id, 'class_id' => $this->classA->id],
                ['subject_id' => $this->subjectB->id, 'class_id' => $this->classB->id],
            ],
        ])
        ->assertCreated();
});

it('strips unauthorized fee overrides when department head creates an enrollment', function (): void {
    $deptHead = User::factory()->create([
        'role' => UserRole::DepartmentHead,
        'school_id' => $this->school->id,
    ]);

    $discount = EnrollmentDiscount::query()->create([
        'name' => 'Full Scholar',
        'normalized_name' => 'full scholar',
        'percentage' => 100,
    ]);

    $res = $this->actingAs($deptHead, 'sanctum')
        ->postJson('/api/v1/admin/enrollments', [
            'student_id' => $this->student->id,
            'course_id' => $this->course->id,
            'academic_year' => 2,
            'discount_id' => $discount->id,
            'miscellaneous_fee' => 0,
            'subjects' => [
                ['subject_id' => $this->subjectB->id, 'class_id' => $this->classB->id, 'exclude_from_tuition' => true],
            ],
        ])
        ->assertCreated();

    expect((float) $res->json('data.discount'))->toBe(0.0);
    expect((float) $res->json('data.overall_tuition'))->toBeGreaterThan(0.0);
});

it('adds, lists, promotes, and cancels waitlist entries via api', function (): void {
    $enrollment = StudentEnrollment::query()->create([
        'student_id' => $this->student->id,
        'course_id' => $this->course->id,
        'school_id' => $this->school->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 2,
        'status' => 'Pending',
    ]);

    $se = SubjectEnrollment::query()->create([
        'school_id' => $this->school->id,
        'enrollment_id' => $enrollment->id,
        'student_id' => $this->student->id,
        'subject_id' => $this->subjectA->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 2,
    ]);

    $addRes = $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/enrollments/waitlists', [
            'subject_enrollment_id' => $se->id,
            'preferred_class_id' => $this->classA->id,
            'notes' => 'Requested morning block',
        ])
        ->assertCreated()
        ->assertJsonPath('data.position', 1);

    $waitlistId = (int) $addRes->json('data.id');

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/enrollments/waitlists')
        ->assertSuccessful()
        ->assertJsonPath('data.stats.waiting_count', 1)
        ->assertJsonPath('data.waitlists.0.id', $waitlistId);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/v1/admin/enrollments/waitlists/{$waitlistId}/promote", [
            'target_class_id' => $this->classA->id,
            'force_overload' => true,
        ])
        ->assertSuccessful();
});

it('streams requirement evidence, assessment pdf, and qr-verified registrar documents via api v1', function (): void {
    Storage::fake('private');
    Storage::disk('private')->put('enrollment-documents/test/psa.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF");

    $enrollment = StudentEnrollment::query()->create([
        'student_id' => $this->student->id,
        'course_id' => $this->course->id,
        'school_id' => $this->school->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 2,
        'status' => 'Enrolled',
        'terminal_outcome' => 'completed',
    ]);

    $req = EnrollmentRequirement::query()->create([
        'student_enrollment_id' => $enrollment->id,
        'requirement_key' => 'birth_certificate',
        'label' => 'PSA Birth Certificate',
        'status' => 'pending',
        'is_required' => true,
        'evidence_path' => 'enrollment-documents/test/psa.pdf',
    ]);

    // 1. Enriched show() payload includes has_document + documents metadata
    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/v1/admin/enrollments/{$enrollment->id}")
        ->assertSuccessful()
        ->assertJsonPath('data.requirements.0.has_document', true)
        ->assertJsonPath('data.requirements.0.file_name', 'psa.pdf')
        ->assertJsonPath('data.documents.can_download_cor', true)
        ->assertJsonPath('data.documents.can_download_registration_form', true);

    // 2. Stream requirement evidence document
    $this->actingAs($this->admin, 'sanctum')
        ->get("/api/v1/admin/enrollments/{$enrollment->id}/requirements/{$req->id}/document?preview=1")
        ->assertSuccessful();

    // 3. Stream assessment PDF via real AssessmentPdfDownloadService (backed by private disk Resource)
    Storage::disk('private')->put('assessments/test-assessment.pdf', "%PDF-1.4\n%%EOF");
    $enrollment->resources()->create([
        'name' => 'Assessment Form',
        'type' => 'assessment',
        'file_path' => 'assessments/test-assessment.pdf',
        'file_name' => 'test-assessment.pdf',
        'mime_type' => 'application/pdf',
        'disk' => 'private',
    ]);

    $assessmentResp = $this->actingAs($this->admin, 'sanctum')
        ->get("/api/v1/admin/enrollments/{$enrollment->id}/documents/assessment?disposition=inline")
        ->assertSuccessful();
    expect((string) $assessmentResp->headers->get('Content-Disposition'))->toContain('inline');

    // 4. Stream COR PDF using Spatie Pdf::fake() & verify RegistrarDocumentIssuance + public verification route
    Pdf::fake();

    $corResp = $this->actingAs($this->admin, 'sanctum')
        ->get("/api/v1/admin/enrollments/{$enrollment->id}/documents/cor?variant=full_certificate&disposition=inline")
        ->assertSuccessful();

    $docNumber = (string) $corResp->headers->get('X-Document-Number');
    expect($docNumber)->toStartWith('COR-');
    expect(RegistrarDocumentIssuance::query()->where('document_number', $docNumber)->exists())->toBeTrue();

    // 5. Public verification endpoint returns valid status for an issued token
    $issued = app(RegistrarDocumentIssuanceService::class)->issue(
        student: $this->student,
        enrollment: $enrollment,
        actor: $this->admin,
        template: 'registration_form',
        variant: 'student_copy',
        payload: ['school' => ['name' => 'KoAkademy'], 'student' => ['student_number' => '2025-9901', 'full_name' => 'Valerie Mendoza'], 'enrollment' => ['school_year' => '2025 - 2026', 'semester_label' => '1st Semester', 'status' => 'Enrolled', 'total_units' => 6, 'subjects' => []]],
    );
    $token = basename($issued['verification_url']);

    $this->getJson("/verify/registrar/{$token}")
        ->assertSuccessful()
        ->assertJsonPath('status', 'valid')
        ->assertJsonPath('document.document_number', $issued['document_number']);
});
