<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

function makePosAssessmentStudent(School $school, string $studentId): Student
{
    return Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'student_id' => $studentId,
        'first_name' => 'Fixture',
        'last_name' => 'Learner',
        'birth_date' => '2004-01-01',
        'gender' => 'Female',
        'status' => StudentStatus::Enrolled->value,
        'email' => "{$studentId}@example.test",
        'academic_year' => 2,
    ]);
}

function makePosAssessment(Student $student, string $schoolYear, int $semester, int $balance): StudentTuition
{
    return StudentTuition::query()->create([
        'student_id' => $student->id,
        'school_year' => $schoolYear,
        'semester' => $semester,
        'academic_year' => 2,
        'total_tuition' => $balance,
        'overall_tuition' => $balance,
        'total_balance' => $balance,
    ]);
}

beforeEach(function (): void {
    $this->school = School::factory()->create();
    $this->otherSchool = School::factory()->create();
    $this->cashier = User::factory()->create(['role' => UserRole::Cashier, 'school_id' => $this->school->id]);

    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'Fixture Academy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
        'school_portal_maintenance' => false,
    ]);

    $this->student = makePosAssessmentStudent($this->school, '2026-8805');
    $this->otherStudent = makePosAssessmentStudent($this->school, '2026-8806');
    $this->externalStudent = makePosAssessmentStudent($this->otherSchool, '2026-8807');
    $this->older = makePosAssessment($this->student, '2025-2026', 2, 1000);
    $this->latest = makePosAssessment($this->student, '2026-2027', 1, 2000);
    $this->otherAssessment = makePosAssessment($this->otherStudent, '2026-2027', 1, 500);
    $this->externalAssessment = makePosAssessment($this->externalStudent, '2026-2027', 1, 750);

    Sanctum::actingAs($this->cashier, ['*']);
});

it('lists only the selected student assessment IDs and authoritative balances in the cashier school', function (): void {
    $this->getJson("/api/v1/admin/records/students/{$this->student->id}/payment-assessments?per_page=1")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.tuition_id', $this->latest->id)
        ->assertJsonPath('data.0.school_year', '2026-2027')
        ->assertJsonPath('data.0.semester', 1)
        ->assertJsonPath('data.0.balance_due', 2000)
        ->assertJsonPath('meta.has_more', true)
        ->assertJsonPath('meta.total', 2);

    $this->getJson("/api/v1/admin/records/students/{$this->student->id}/payment-assessments?per_page=1&page=2")
        ->assertOk()
        ->assertJsonPath('data.0.tuition_id', $this->older->id);

    $this->getJson("/api/v1/admin/records/students/{$this->externalStudent->id}/payment-assessments")
        ->assertNotFound();
});

it('posts to the explicitly selected assessment and returns the actual receipt term', function (): void {
    // A historical payment recorded in the current term must not become an inferred current-term payment.
    $this->travelTo(now()->setDate(2026, 12, 12));
    $response = $this->postJson('/api/v1/admin/records/payments', [
        'student_query' => $this->student->student_id,
        'tuition_id' => $this->older->id,
        'amount' => 250,
        'payment_method' => 'Cash',
    ])->assertCreated()
        ->assertJsonPath('data.tuition_id', $this->older->id)
        ->assertJsonPath('data.school_year', '2025-2026')
        ->assertJsonPath('data.semester', 2)
        ->assertJsonPath('data.balance_after', 750)
        ->assertJsonStructure(['data' => ['receipt_number', 'paid_at']]);

    expect($response->json('data.paid_at'))->toBeString();
    expect((float) $this->older->refresh()->total_balance)->toBe(750.0);
    expect((float) $this->latest->refresh()->total_balance)->toBe(2000.0);
    $this->getJson("/api/v1/admin/records/students/{$this->student->id}/payment-assessments")
        ->assertOk()
        ->assertJsonPath('data.0.tuition_id', $this->latest->id)
        ->assertJsonPath('data.0.balance_due', 2000)
        ->assertJsonPath('data.1.tuition_id', $this->older->id)
        ->assertJsonPath('data.1.balance_due', 750);
});

it('does not count one allocated payment against a second assessment linked to the same enrollment', function (): void {
    $enrollment = StudentEnrollment::factory()->legacyWorkflow()->create([
        'student_id' => $this->student->id,
        'school_id' => $this->school->id,
        'school_year' => '2026-2027',
        'semester' => 1,
    ]);
    $this->older->update(['enrollment_id' => $enrollment->id]);
    $this->latest->update(['enrollment_id' => $enrollment->id]);

    $this->postJson('/api/v1/admin/records/payments', [
        'student_query' => $this->student->student_id,
        'tuition_id' => $this->latest->id,
        'amount' => 300,
        'payment_method' => 'Cash',
    ])->assertCreated()->assertJsonPath('data.balance_after', 1700);

    $this->getJson("/api/v1/admin/records/students/{$this->student->id}/payment-assessments")
        ->assertOk()
        ->assertJsonPath('data.0.balance_due', 1700)
        ->assertJsonPath('data.1.balance_due', 1000);
});

it('preserves latest-assessment behavior when the ID is omitted', function (): void {
    $this->postJson('/api/v1/admin/records/payments', [
        'student_query' => $this->student->student_id,
        'amount' => 150,
        'payment_method' => 'Cash',
    ])->assertCreated()
        ->assertJsonPath('data.tuition_id', $this->latest->id)
        ->assertJsonPath('data.school_year', '2026-2027')
        ->assertJsonPath('data.balance_after', 1850);

    expect((float) $this->older->refresh()->total_balance)->toBe(1000.0);
});

it('rejects invalid and unrelated IDs without charging the latest assessment', function (): void {
    $stale = makePosAssessment($this->student, '2024-2025', 1, 900);
    $stale->delete();
    $before = DB::table('transactions')->count();

    foreach ([null, 0, $this->otherAssessment->id, $this->externalAssessment->id, $stale->id] as $tuitionId) {
        $this->postJson('/api/v1/admin/records/payments', [
            'student_query' => $this->student->student_id,
            'tuition_id' => $tuitionId,
            'amount' => 100,
            'payment_method' => 'Cash',
        ])->assertUnprocessable()->assertJsonValidationErrors('tuition_id');
    }

    $this->postJson('/api/v1/admin/records/payments', [
        'student_query' => (string) $this->externalStudent->id,
        'tuition_id' => $this->externalAssessment->id,
        'amount' => 100,
        'payment_method' => 'Cash',
    ])->assertNotFound();

    expect(DB::table('transactions')->count())->toBe($before);
    expect((float) $this->latest->refresh()->total_balance)->toBe(2000.0);
});

it('does not give a registrar access to cashier assessment data', function (): void {
    Sanctum::actingAs(User::factory()->create([
        'role' => UserRole::Registrar,
        'school_id' => $this->school->id,
    ]), ['*']);

    $this->getJson("/api/v1/admin/records/students/{$this->student->id}/payment-assessments")
        ->assertForbidden();
});
