<?php

declare(strict_types=1);

use App\Enums\FinancialDocumentStatus;
use App\Enums\FinancialDocumentType;
use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Features\Toggles\StudentTuition as StudentTuitionFeature;
use App\Jobs\GenerateStudentSoaPdfJob;
use App\Models\Course;
use App\Models\EnrollmentDiscount;
use App\Models\FinancialDocumentIssuance;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\StatementOfAccountIssuance;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\Transaction;
use App\Models\User;
use App\Services\FeatureAccessService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;

function createStudentFinanceFixture(string $email = 'finance.student@student.koakademy.edu'): array
{
    $school = School::query()->firstOrCreate(
        ['code' => 'FIN-TEST'],
        ['name' => 'KoAkademy Finance Campus', 'is_active' => true],
    );

    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
    ]);

    $course = Course::query()->firstOrCreate(
        ['code' => 'BSCS-FIN'],
        ['title' => 'BS Computer Science', 'department' => 'CS', 'school_id' => $school->id],
    );

    $user = User::factory()->create([
        'email' => $email,
        'role' => UserRole::Student,
        'school_id' => $school->id,
    ]);

    $student = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'user_id' => $user->id,
        'student_id' => (string) random_int(20260001, 20269999),
        'first_name' => 'Maya',
        'middle_name' => 'Cruz',
        'last_name' => 'Villanueva',
        'birth_date' => '2005-03-11',
        'gender' => 'Female',
        'status' => StudentStatus::Enrolled->value,
        'email' => $email,
        'course_id' => $course->id,
        'academic_year' => 2,
    ]);

    return [$school, $course, $user, $student];
}

it('calculates real percentage discount amounts, adjustments, overpayment credits, and enriched payment provenance', function (): void {
    Bus::fake();
    [$school, $course, $user, $student] = createStudentFinanceFixture();

    $cashier = User::factory()->create([
        'name' => 'Cashier Maria',
        'role' => UserRole::Cashier,
        'school_id' => $school->id,
    ]);

    $discount = EnrollmentDiscount::query()->create([
        'name' => 'Academic Scholar',
        'normalized_name' => 'academic scholar',
        'percentage' => 20,
    ]);

    $enrollment = StudentEnrollment::query()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 2,
        'status' => 'Officially Enrolled',
    ]);
    $enrollment->resources()->create([
        'type' => 'assessment',
        'file_name' => 'Assessment_Form_Test.pdf',
        'file_path' => 'exports/assessments/test.pdf',
        'disk' => 'private',
    ]);

    StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'semester' => 1,
        'school_year' => '2026 - 2027',
        'academic_year' => 2,
        'gross_lecture' => 10000,
        'total_lectures' => 8000,
        'total_laboratory' => 1000,
        'total_tuition' => 9000,
        'total_miscelaneous_fees' => 1000,
        'discount' => 20,
        'discount_id' => $discount->id,
        'assessment_adjustment' => -500,
        'adjustment_note' => 'Early bird rebate',
        'overall_tuition' => 9500,
        'downpayment' => 2500,
        'paid' => 10000,
        'total_balance' => 0,
        'status' => 'paid',
    ]);

    $tx = Transaction::query()->create([
        'user_id' => $cashier->id,
        'transaction_type' => 'cashier_web',
        'description' => 'Full tuition settlement',
        'payment_method' => 'Cash',
        'status' => 'paid',
        'transaction_date' => now(),
        'settlements' => ['tuition_fee' => 10000.00],
        'invoicenumber' => 'OR-2026-9001',
    ]);
    StudentTransaction::query()->create([
        'student_id' => $student->id,
        'student_enrollment_id' => $enrollment->id,
        'transaction_id' => $tx->id,
        'amount' => 10000.00,
        'status' => 'paid',
    ]);
    FinancialDocumentIssuance::query()->updateOrCreate(
        [
            'type' => FinancialDocumentType::Receipt->value,
            'transaction_id' => $tx->id,
        ],
        [
            'uuid' => fake()->uuid(),
            'status' => FinancialDocumentStatus::Ready->value,
            'student_id' => $student->id,
            'enrollment_id' => $enrollment->id,
            'issued_by' => $cashier->id,
            'document_number' => 'EREC-20260801-0001',
            'verification_token' => 'tok-test-receipt-1',
            'verification_token_hash' => hash('sha256', 'tok-test-receipt-1'),
            'integrity_signature' => hash_hmac('sha256', '{}', (string) config('app.key')),
            'snapshot' => ['amount' => 10000],
            'issued_at' => now(),
        ],
    );

    Sanctum::actingAs($user, ['mobile:read']);

    $response = $this->getJson('/api/v1/student/portal');

    $response->assertOk()
        ->assertJsonPath('data.finance_enabled', true)
        ->assertJsonPath('data.finance.enabled', true)
        ->assertJsonPath('data.finance.discount_percent', 20)
        ->assertJsonPath('data.finance.discount_name', 'Academic Scholar')
        ->assertJsonPath('data.finance.adjustment_note', 'Early bird rebate')
        ->assertJsonPath('data.finance.has_assessment_pdf', true)
        ->assertJsonPath('data.finance.credit', '₱500.00')
        ->assertJsonPath('data.finance.tuition_balance', '₱0.00');

    expect((float) $response->json('data.finance.discount_amount'))->toBe(2000.0)
        ->and((float) $response->json('data.finance.assessment_adjustment'))->toBe(-500.0)
        ->and((float) $response->json('data.finance.credit_amount'))->toBe(500.0);

    $fees = collect($response->json('data.finance.fees'))->keyBy('label');
    expect($fees->get('Tuition / Lecture fees')['amount'] ?? null)->toBe('₱10,000.00')
        ->and($fees->get('Academic Scholar (20%)')['amount'] ?? null)->toBe('-₱2,000.00')
        ->and($fees->get('Assessment adjustment · Early bird rebate')['amount'] ?? null)->toBe('-₱500.00');

    $payment = $response->json('data.finance.payments.0');
    expect($payment['transaction_id'])->toBe($tx->id)
        ->and($payment['description'])->toBe('Full tuition settlement')
        ->and($payment['status'])->toBe('Verified')
        ->and($payment['origin_label'])->toBe('Cashier Desk')
        ->and($payment['cashier_name'])->toBe('Cashier Maria')
        ->and($payment['official_receipt_available'])->toBeTrue()
        ->and($payment['official_receipt_document_number'])->toBe('EREC-20260801-0001');
});

it('enforces the student-tuition feature toggle across mobile config, portal, update requests, and document endpoints', function (): void {
    [, , $user] = createStudentFinanceFixture('disabled.finance@student.koakademy.edu');

    Feature::deactivateForEveryone(StudentTuitionFeature::class);
    app(FeatureAccessService::class)->reset();

    $configResponse = $this->getJson('/api/v1/public/mobile-config')->assertOk();
    expect($configResponse->json('capabilities'))->not->toContain('student.finance');

    Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);

    $this->getJson('/api/v1/student/portal')
        ->assertOk()
        ->assertJsonPath('data.finance_enabled', false)
        ->assertJsonPath('data.finance.enabled', false)
        ->assertJsonPath('data.finance.fees', [])
        ->assertJsonPath('data.finance.terms', []);

    $this->getJson('/api/v1/student/tuition-update-requests')
        ->assertForbidden()
        ->assertJsonPath('code', 'FEATURE_DISABLED');

    $this->postJson('/api/v1/student/finance/soa/issue', [
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ])->assertForbidden()->assertJsonPath('code', 'FEATURE_DISABLED');

    $this->getJson('/api/v1/student/finance/assessment/download')
        ->assertForbidden()
        ->assertJsonPath('code', 'FEATURE_DISABLED');

    // Also verify managed enforced mode disabling student-tuition
    Feature::activateForEveryone(StudentTuitionFeature::class);
    DB::table('feature_definitions')->where('key', 'student-tuition')->update([
        'mode' => 'enforced',
        'enabled' => false,
    ]);
    app(FeatureAccessService::class)->reset();

    expect($this->getJson('/api/v1/public/mobile-config')->assertOk()->json('capabilities'))
        ->not->toContain('student.finance');
    $this->getJson('/api/v1/student/tuition-update-requests')
        ->assertForbidden()
        ->assertJsonPath('code', 'FEATURE_DISABLED');
});

it('issues and downloads official SOA PDFs and prevents cross-student access', function (): void {
    Bus::fake();
    Storage::fake('local');
    config(['filesystems.default' => 'local']);

    [, , $ownerUser, $ownerStudent] = createStudentFinanceFixture('soa.owner@student.koakademy.edu');
    [, , $otherUser] = createStudentFinanceFixture('soa.other@student.koakademy.edu');

    StudentTuition::query()->create([
        'student_id' => $ownerStudent->id,
        'semester' => 1,
        'school_year' => '2026 - 2027',
        'academic_year' => 2,
        'total_lectures' => 5000,
        'total_laboratory' => 1000,
        'total_tuition' => 6000,
        'total_miscelaneous_fees' => 1000,
        'overall_tuition' => 7000,
        'total_balance' => 7000,
        'status' => 'pending',
    ]);

    Sanctum::actingAs($ownerUser, ['mobile:read', 'mobile:write']);

    $issueResponse = $this->postJson('/api/v1/student/finance/soa/issue', [
        'school_year' => '2026 - 2027',
        'semester' => 1,
    ])->assertCreated();

    $issuance = StatementOfAccountIssuance::query()->sole();
    expect($issueResponse->json('issuance.document_number'))->toBe($issuance->document_number)
        ->and($issueResponse->json('issuance.verification_code'))->not->toBeEmpty();
    Bus::assertDispatched(GenerateStudentSoaPdfJob::class, fn (GenerateStudentSoaPdfJob $job): bool => $job->issuanceId === $issuance->id);

    $pdfContent = '%PDF-1.4 OFFICIAL-SOA-BYTES';
    $pdfPath = 'exports/soa/'.$ownerUser->id.'/soa.pdf';
    Storage::disk('local')->put($pdfPath, $pdfContent);
    $issuance->update([
        'status' => 'ready',
        'disk' => 'local',
        'pdf_path' => $pdfPath,
        'pdf_checksum' => hash('sha256', $pdfContent),
    ]);

    $this->get('/api/v1/student/finance/soa/'.$issuance->uuid.'/download')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Document-Number', $issuance->document_number)
        ->assertSee('OFFICIAL-SOA-BYTES', false);

    Sanctum::actingAs($otherUser, ['mobile:read']);
    $this->get('/api/v1/student/finance/soa/'.$issuance->uuid.'/download')->assertForbidden();
});

it('streams official assessment form PDFs and official eReceipt PDFs only to the owning student', function (): void {
    Bus::fake();
    Storage::fake('private');
    config(['filesystems.private_disk' => 'private']);

    [$school, $course, $ownerUser, $ownerStudent] = createStudentFinanceFixture('docs.owner@student.koakademy.edu');
    [, , $otherUser] = createStudentFinanceFixture('docs.other@student.koakademy.edu');

    $enrollment = StudentEnrollment::query()->create([
        'school_id' => $school->id,
        'student_id' => $ownerStudent->id,
        'course_id' => $course->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'academic_year' => 2,
        'status' => 'Officially Enrolled',
    ]);
    $assessmentBytes = '%PDF-1.4 OFFICIAL-ASSESSMENT-BYTES';
    Storage::disk('private')->put('exports/assessments/form-1.pdf', $assessmentBytes);
    $enrollment->resources()->create([
        'type' => 'assessment',
        'file_name' => 'Assessment_Form_1.pdf',
        'file_path' => 'exports/assessments/form-1.pdf',
        'disk' => 'private',
    ]);

    $tx = Transaction::query()->create([
        'description' => 'Tuition payment',
        'payment_method' => 'Cash',
        'status' => 'paid',
        'transaction_date' => now(),
        'settlements' => ['tuition_fee' => 4000.00],
        'invoicenumber' => 'OR-2026-8888',
    ]);
    StudentTransaction::query()->create([
        'student_id' => $ownerStudent->id,
        'student_enrollment_id' => $enrollment->id,
        'transaction_id' => $tx->id,
        'amount' => 4000.00,
        'status' => 'paid',
    ]);
    $receiptBytes = '%PDF-1.4 OFFICIAL-RECEIPT-BYTES';
    $receiptPath = 'financial-documents/receipt/test-receipt.pdf';
    Storage::disk('private')->put($receiptPath, $receiptBytes);
    $receiptIssuance = FinancialDocumentIssuance::query()->updateOrCreate(
        [
            'type' => FinancialDocumentType::Receipt->value,
            'transaction_id' => $tx->id,
        ],
        [
            'uuid' => fake()->uuid(),
            'status' => FinancialDocumentStatus::Ready->value,
            'student_id' => $ownerStudent->id,
            'enrollment_id' => $enrollment->id,
            'issued_by' => $ownerUser->id,
            'document_number' => 'EREC-20260801-8888',
            'verification_token' => 'tok-test-receipt-8888',
            'verification_token_hash' => hash('sha256', 'tok-test-receipt-8888'),
            'integrity_signature' => hash_hmac('sha256', '{}', (string) config('app.key')),
            'snapshot' => ['amount' => 4000],
            'disk' => 'private',
            'pdf_path' => $receiptPath,
            'pdf_checksum' => hash('sha256', $receiptBytes),
            'issued_at' => now(),
        ],
    );

    Sanctum::actingAs($ownerUser, ['mobile:read']);

    $this->get('/api/v1/student/finance/assessment/download?enrollment_id='.$enrollment->id)
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertSee('OFFICIAL-ASSESSMENT-BYTES', false);

    $this->get('/api/v1/student/finance/receipts/'.$tx->id.'/download')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Document-Number', $receiptIssuance->document_number)
        ->assertSee('OFFICIAL-RECEIPT-BYTES', false);

    Sanctum::actingAs($otherUser, ['mobile:read']);

    $this->get('/api/v1/student/finance/assessment/download?enrollment_id='.$enrollment->id)->assertForbidden();
    $this->get('/api/v1/student/finance/receipts/'.$tx->id.'/download')->assertForbidden();
});
