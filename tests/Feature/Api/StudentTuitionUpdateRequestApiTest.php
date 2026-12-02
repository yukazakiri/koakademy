<?php

declare(strict_types=1);

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentTuition;
use App\Models\StudentTuitionUpdateRequest;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

function createApiTuitionStudent(string $email = 'tuition.req@student.koakademy.edu'): array
{
    $school = School::query()->firstOrCreate(
        ['code' => 'MAIN'],
        ['name' => 'KoAkademy Main Campus', 'is_active' => true],
    );

    GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
    ]);

    $course = Course::query()->firstOrCreate(
        ['code' => 'BSCS'],
        ['title' => 'Bachelor of Science in Computer Science', 'department' => 'CS', 'school_id' => $school->id],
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
        'student_id' => '2026'.random_int(1000, 9999),
        'first_name' => 'Ada',
        'middle_name' => 'Lovelace',
        'last_name' => 'Santos',
        'birth_date' => '2004-06-12',
        'gender' => 'Female',
        'status' => StudentStatus::Enrolled->value,
        'email' => $email,
        'course_id' => $course->id,
        'academic_year' => 2,
    ]);

    StudentTuition::query()->create([
        'student_id' => $student->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'academic_year' => 2,
        'total_tuition' => 24000,
        'overall_tuition' => 24000,
        'paid' => 12000,
        'total_balance' => 12000,
        'discount' => 0,
        'status' => 'Partial',
    ]);

    StudentTuition::query()->create([
        'student_id' => $student->id,
        'school_year' => '2025-2026',
        'semester' => 3,
        'academic_year' => 1,
        'total_tuition' => 9500,
        'overall_tuition' => 9500,
        'paid' => 9500,
        'total_balance' => 0,
        'discount' => 0,
        'status' => 'Paid',
    ]);

    return [$user, $student];
}

it('lists periods with ledger summaries, submits multi-receipt requests, streams receipts, and allows withdrawing pending requests', function (): void {
    Storage::fake('private');
    config()->set('filesystems.private_disk', 'private');

    [$user] = createApiTuitionStudent();
    Sanctum::actingAs($user, ['*']);

    // 1. Index returns periods (including summer term) and concerns
    $index = $this->getJson('/api/v1/student/tuition-update-requests');
    $index->assertOk()
        ->assertJsonPath('data.summary.total', 0)
        ->assertJsonCount(2, 'data.periods')
        ->assertJsonCount(4, 'data.concerns')
        ->assertJsonPath('data.periods.0.school_year', '2026-2027')
        ->assertJsonPath('data.periods.0.tuition_summary.total_balance', 12000);

    // 2. Submit missing_payment with 2 receipts and uploaded proof photo
    $photo = UploadedFile::fake()->image('or-226432.jpg', 640, 480);
    $store = $this->post('/api/v1/student/tuition-update-requests', [
        'school_year' => '2026-2027',
        'semester' => 1,
        'concern_type' => StudentTuitionUpdateRequest::ConcernMissingPayment,
        'details' => 'Paid two installments via cashier window 2 and GCash last Friday; neither is posted yet.',
        'receipts' => [
            [
                'receipt_number' => 'OR-226432',
                'amount' => '3500',
                'image' => $photo,
            ],
            [
                'receipt_number' => 'GCASH-88120',
                'amount' => '2500',
            ],
        ],
    ], ['Accept' => 'application/json']);

    $store->assertCreated()
        ->assertJsonPath('created_request.concern_type', 'missing_payment')
        ->assertJsonPath('created_request.amount', 6000)
        ->assertJsonPath('created_request.can_withdraw', true)
        ->assertJsonCount(2, 'created_request.receipts')
        ->assertJsonPath('created_request.receipts.0.has_image', true)
        ->assertJsonPath('data.summary.open', 1);

    $createdId = (int) $store->json('created_request.id');
    $receiptId = (int) $store->json('created_request.receipts.0.id');

    // 3. Duplicate active request is rejected with 422
    $dup = $this->postJson('/api/v1/student/tuition-update-requests', [
        'school_year' => '2026-2027',
        'semester' => 1,
        'concern_type' => StudentTuitionUpdateRequest::ConcernMissingPayment,
        'amount' => 1500,
        'receipt_number' => 'OR-999999',
        'details' => 'Trying to submit a duplicate open request for the same concern and term.',
    ]);
    $dup->assertUnprocessable()->assertJsonValidationErrors(['concern_type']);

    // 4. Student can stream their uploaded private receipt image via API token
    $receiptRes = $this->get("/api/v1/student/tuition-update-requests/receipts/{$receiptId}");
    $receiptRes->assertOk();

    // 5. Withdraw pending request succeeds and unlocks submitting again
    $withdraw = $this->deleteJson("/api/v1/student/tuition-update-requests/{$createdId}");
    $withdraw->assertOk()->assertJsonPath('data.summary.total', 0);

    // 6. Summer term (semester 3) discount request succeeds
    $summer = $this->postJson('/api/v1/student/tuition-update-requests', [
        'school_year' => '2025-2026',
        'semester' => 3,
        'concern_type' => StudentTuitionUpdateRequest::ConcernDiscount,
        'amount' => 1500,
        'details' => 'Academic scholar discount for summer term was not reflected on my SOA.',
    ]);
    $summer->assertCreated()
        ->assertJsonPath('created_request.semester', 3)
        ->assertJsonPath('created_request.period_label', '2025-2026 · Summer Term');
});

it('prevents withdrawing a request once Finance has claimed it into in_review', function (): void {
    [$user] = createApiTuitionStudent('locked.req@student.koakademy.edu');
    Sanctum::actingAs($user, ['*']);

    $store = $this->postJson('/api/v1/student/tuition-update-requests', [
        'school_year' => '2026-2027',
        'semester' => 1,
        'concern_type' => StudentTuitionUpdateRequest::ConcernOther,
        'details' => 'Laboratory fee was double-billed after section transfer.',
    ]);
    $store->assertCreated();
    $requestId = (int) $store->json('created_request.id');

    StudentTuitionUpdateRequest::query()->whereKey($requestId)->update([
        'status' => StudentTuitionUpdateRequest::StatusInReview,
    ]);

    $this->deleteJson("/api/v1/student/tuition-update-requests/{$requestId}")
        ->assertStatus(409)
        ->assertJsonPath('code', 'REQUEST_LOCKED');
});

it('requires the receipt amount paid for missing_payment and deducts the verified amount from overall tuition on admin approval', function (): void {
    Storage::fake('private');
    config()->set('filesystems.private_disk', 'private');

    [$studentUser, $student] = createApiTuitionStudent('deduct.flow@student.koakademy.edu');
    $adminUser = User::factory()->create([
        'email' => 'finance.admin@koakademy.edu',
        'role' => UserRole::Admin,
        'school_id' => $studentUser->school_id,
    ]);

    // 1. Student cannot submit missing_payment without receipt amount
    Sanctum::actingAs($studentUser, ['*']);
    $this->postJson('/api/v1/student/tuition-update-requests', [
        'school_year' => '2026-2027',
        'semester' => 1,
        'concern_type' => StudentTuitionUpdateRequest::ConcernMissingPayment,
        'receipt_number' => 'OR-MISSING-AMT',
        'details' => 'Paid at cashier counter yesterday but forgot to enter how much.',
    ])->assertUnprocessable()->assertJsonValidationErrors(['amount']);

    // 2. Student submits with 2 receipts totaling ₱6,000.00 (balance is ₱12,000.00 of ₱24,000.00 overall tuition)
    $store = $this->post('/api/v1/student/tuition-update-requests', [
        'school_year' => '2026-2027',
        'semester' => 1,
        'concern_type' => StudentTuitionUpdateRequest::ConcernMissingPayment,
        'details' => 'Paid ₱6,000 across GCash and cashier window; please deduct from my overall tuition balance.',
        'receipts' => [
            ['receipt_number' => 'GCASH-1001', 'amount' => '4000'],
            ['receipt_number' => 'OR-1002', 'amount' => '2000'],
        ],
    ], ['Accept' => 'application/json']);
    $store->assertCreated()->assertJsonPath('created_request.amount', 6000);
    $requestId = (int) $store->json('created_request.id');

    // 3. Admin sees enriched tuition request with current ledger balances in both portal & dedicated endpoint
    Sanctum::actingAs($adminUser, ['*']);
    $adminList = $this->getJson('/api/v1/admin/tuition-update-requests');
    $adminList->assertOk()
        ->assertJsonPath('data.summary.open', 1)
        ->assertJsonPath('data.requests.0.id', $requestId)
        ->assertJsonPath('data.requests.0.amount', 6000)
        ->assertJsonPath('data.requests.0.overall_tuition', 24000)
        ->assertJsonPath('data.requests.0.paid_before', 12000)
        ->assertJsonPath('data.requests.0.balance_before', 12000);

    // 4. Attempting to deduct more than remaining balance (₱15,000 > ₱12,000) is blocked cleanly
    $this->postJson("/api/v1/admin/approvals/TUR-{$requestId}/decide", [
        'decision' => 'approved',
        'approved_amount' => 15000,
        'payment_method' => 'GCash',
    ])->assertUnprocessable()->assertJsonValidationErrors(['approved_amount']);

    // 5. Admin approves & deducts the verified ₱6,000.00 via mobile approval endpoint
    $approve = $this->postJson("/api/v1/admin/approvals/TUR-{$requestId}/decide", [
        'decision' => 'approved',
        'approved_amount' => 6000,
        'payment_method' => 'GCash',
        'note' => 'Verified receipts GCASH-1001 & OR-1002 and deducted ₱6,000.00.',
    ]);
    $approve->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.deducted_amount', 6000)
        ->assertJsonPath('data.overall_tuition', 24000)
        ->assertJsonPath('data.paid_before', 12000)
        ->assertJsonPath('data.paid_after', 18000)
        ->assertJsonPath('data.balance_before', 12000)
        ->assertJsonPath('data.balance_after', 6000);

    // 6. Database StudentTuition & Request reflect the exact deduction
    $tuition = StudentTuition::query()
        ->where('student_id', $student->id)
        ->where('school_year', '2026-2027')
        ->where('semester', 1)
        ->firstOrFail();
    expect((float) $tuition->paid)->toBe(18000.0)
        ->and((float) $tuition->total_balance)->toBe(6000.0);

    $req = StudentTuitionUpdateRequest::query()->findOrFail($requestId);
    expect($req->status)->toBe(StudentTuitionUpdateRequest::StatusResolved)
        ->and($req->resolved_transaction_id)->not->toBeNull();

    // 7. Student immediately sees the reduced balance on their mobile board
    Sanctum::actingAs($studentUser, ['*']);
    $this->getJson('/api/v1/student/tuition-update-requests')
        ->assertOk()
        ->assertJsonPath('data.summary.open', 0)
        ->assertJsonPath('data.summary.resolved', 1)
        ->assertJsonPath('data.periods.0.tuition_summary.paid', 18000)
        ->assertJsonPath('data.periods.0.tuition_summary.total_balance', 6000);
});
