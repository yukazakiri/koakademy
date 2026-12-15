<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Jobs\GenerateStudentSoaPdfJob;
use App\Models\Course;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\LaravelPdf\PdfBuilder;

use function Pest\Laravel\actingAs;

it('queues administrator student SOA PDF generation', function (): void {
    Bus::fake();

    School::factory()->create();

    $admin = User::factory()->create(['role' => UserRole::Admin->value]);
    $course = Course::factory()->create();
    $student = Student::factory()->create([
        'course_id' => $course->id,
        'student_id' => '20260001',
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'semester' => 1,
        'school_year' => '2025 - 2026',
        'academic_year' => 1,
    ]);

    App\Models\StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'semester' => 1,
        'school_year' => '2025 - 2026',
        'academic_year' => 1,
        'total_lectures' => 15000,
        'total_laboratory' => 5000,
        'total_miscelaneous_fees' => 3000,
        'total_tuition' => 20000,
        'overall_tuition' => 23000,
        'downpayment' => 5000,
        'discount' => 0,
        'total_balance' => 18000,
        'status' => 'pending',
    ]);

    $response = actingAs($admin)->getJson(route('administrators.students.tuition.soa', [
        'student' => $student->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]));

    $response->assertAccepted()
        ->assertJsonPath('message', 'SOA PDF generation queued. You will be notified when the file is ready.');

    Bus::assertDispatched(GenerateStudentSoaPdfJob::class);
});

it('queues SOA PDF generation even when tuition data is missing', function (): void {
    Bus::fake();

    School::factory()->create();

    $admin = User::factory()->create(['role' => UserRole::Admin->value]);
    $course = Course::factory()->create();
    $student = Student::factory()->create([
        'course_id' => $course->id,
        'student_id' => '20260002',
    ]);

    $response = actingAs($admin)->getJson(route('administrators.students.tuition.soa', [
        'student' => $student->id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
    ]));

    $response->assertAccepted()
        ->assertJsonPath('message', 'SOA PDF generation queued. You will be notified when the file is ready.');

    Bus::assertDispatched(GenerateStudentSoaPdfJob::class);
});

it('downloads the same term billing statement directly through Desktop', function (): void {
    Bus::fake();
    Pdf::fake();
    $school = School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $student = Student::factory()->create(['school_id' => $school->id, 'student_id' => '20265001']);
    $other = Student::factory()->create(['school_id' => School::factory()->create()->id]);
    $enrollment = StudentEnrollment::factory()->create([
        'school_id' => $school->id, 'student_id' => $student->id,
        'school_year' => '2025 - 2026', 'semester' => 2,
    ]);
    App\Models\StudentTuition::query()->create([
        'student_id' => $student->id, 'enrollment_id' => $enrollment->id,
        'school_year' => '2025 - 2026', 'semester' => 2, 'academic_year' => 1, 'overall_tuition' => 18000, 'total_balance' => 14000,
    ]);
    Sanctum::actingAs($admin, ['mobile:read']);
    $base = '/api/v1/admin/students';
    $this->getJson("{$base}/{$other->id}/soa")->assertNotFound();
    $this->getJson("{$base}/{$student->id}/soa?semester=4")->assertUnprocessable();
    $this->get("{$base}/{$student->id}/soa?school_year=2025%20-%202026&semester=2")->assertOk();

    Pdf::assertRespondedWithPdf(function (PdfBuilder $pdf): bool {
        expect($pdf->viewName)->toBe('pdf.student-soa')
            ->and($pdf->viewData['filters']['semester'])->toBe(2)
            ->and((float) $pdf->viewData['tuition']->total_balance)->toBe(14000.0)
            ->and($pdf->getHtml())->toContain('Statement of Account', '20265001', '14,000.00');

        return true;
    });
    Bus::assertNotDispatched(GenerateStudentSoaPdfJob::class);
});
