<?php

declare(strict_types=1);

use App\Enums\PaymentMethod;
use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Finance\RecordFinancePayment;
use App\Models\AdminTransaction;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\PaymentAllocation;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\StudentTuitionUpdateRequest;
use App\Models\Transaction;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('rejects non-admin users from admin transactions analytics endpoints', function (): void {
    $studentUser = User::factory()->create([
        'role' => UserRole::Student,
    ]);

    Sanctum::actingAs($studentUser, ['*']);

    $this->getJson('/api/v1/admin/transactions')->assertForbidden();
});

it('tracks transaction origins, supports multi-facet filtering, and computes accurate analytics', function (): void {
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
        'name' => 'Maria Reyes',
        'email' => 'maria.cashier@koakademy.edu',
        'role' => UserRole::Admin,
        'school_id' => $school->id,
    ]);

    $cashier2 = User::factory()->create([
        'name' => 'Carlo Lim',
        'email' => 'carlo.bursar@koakademy.edu',
        'role' => UserRole::Cashier,
        'school_id' => $school->id,
    ]);

    $bscs = Course::query()->firstOrCreate(
        ['code' => 'BSCS'],
        ['title' => 'BS Computer Science', 'department' => 'CCS', 'school_id' => $school->id, 'units' => 150, 'year_level' => 4, 'semester' => 1, 'is_active' => true],
    );
    $bsa = Course::query()->firstOrCreate(
        ['code' => 'BSA'],
        ['title' => 'BS Accountancy', 'department' => 'CBA', 'school_id' => $school->id, 'units' => 170, 'year_level' => 4, 'semester' => 1, 'is_active' => true],
    );

    $student1 = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'student_id' => '2026-1001',
        'first_name' => 'Ada',
        'last_name' => 'Santos',
        'birth_date' => '2005-04-12',
        'gender' => 'Female',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'ada.tx@student.koakademy.edu',
        'course_id' => $bscs->id,
        'academic_year' => 2,
    ]);

    $student2 = Student::withoutSchoolScope()->create([
        'school_id' => $school->id,
        'institution_id' => $school->id,
        'student_id' => '2026-1002',
        'first_name' => 'Marco',
        'last_name' => 'Villanueva',
        'birth_date' => '2004-08-22',
        'gender' => 'Male',
        'status' => StudentStatus::Enrolled->value,
        'email' => 'marco.tx@student.koakademy.edu',
        'course_id' => $bsa->id,
        'academic_year' => 3,
    ]);

    $enrollment1 = StudentEnrollment::query()->create([
        'school_id' => $school->id,
        'student_id' => $student1->id,
        'course_id' => $bscs->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'academic_year' => 2,
        'status' => 'Enrolled',
    ]);

    $tuition1 = StudentTuition::query()->create([
        'student_id' => $student1->id,
        'enrollment_id' => $enrollment1->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'academic_year' => 2,
        'total_tuition' => 35000,
        'overall_tuition' => 35000,
        'paid' => 0,
        'total_balance' => 35000,
        'discount' => 0,
        'status' => 'Unpaid',
    ]);

    $tuition2 = StudentTuition::query()->create([
        'student_id' => $student2->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'academic_year' => 3,
        'total_tuition' => 40000,
        'overall_tuition' => 40000,
        'paid' => 0,
        'total_balance' => 40000,
        'discount' => 0,
        'status' => 'Unpaid',
    ]);

    $recorder = app(RecordFinancePayment::class);

    // 1. Web Cashier Desk payment with mixed tuition + misc fee
    $webRecorded = $recorder->record($admin, [
        'student_id' => $student1->id,
        'payment_method' => PaymentMethod::GCash->value,
        'reference_number' => 'OR-WEB-1001',
        'remarks' => 'Walk-in midterm settlement',
        'items' => [
            ['type' => 'tuition', 'tuition_id' => $tuition1->id, 'amount' => 10000],
            ['type' => 'fee', 'fee_key' => 'miscelanous_fee', 'amount' => 1500],
        ],
    ]);

    // 2. Historical untagged Enrollment Counter transaction (tests legacy origin inference)
    $enrollTx = Transaction::query()->create([
        'description' => 'Downpayment for student Tuition',
        'payment_method' => PaymentMethod::Cash->value,
        'status' => 'Paid',
        'transaction_date' => now()->subDays(1),
        'settlements' => ['tuition_fee' => 8000, 'registration_fee' => 1000],
        'invoicenumber' => 'OR-ENR-2002',
        'user_id' => $cashier2->id,
    ]);
    StudentTransaction::query()->create([
        'student_id' => $student1->id,
        'student_enrollment_id' => $enrollment1->id,
        'transaction_id' => $enrollTx->id,
        'amount' => 9000,
        'status' => 'Paid',
    ]);
    AdminTransaction::query()->create([
        'admin_id' => $cashier2->id,
        'transaction_id' => $enrollTx->id,
        'amount' => 9000,
        'type' => 'credit',
        'description' => 'Enrollment tuition payment',
        'status' => 'Paid',
    ]);

    // 3. Tuition Update Request resolved transaction
    $turTx = Transaction::query()->create([
        'description' => 'Tuition request #55: Verified bank deposit slip',
        'payment_method' => PaymentMethod::BankTransfer->value,
        'transaction_type' => 'tuition_request',
        'status' => 'paid',
        'transaction_date' => now()->subDays(2),
        'settlements' => ['tuition_fee' => 12000],
        'invoicenumber' => 'BPI-88441',
        'user_id' => $admin->id,
    ]);
    StudentTransaction::query()->create([
        'student_id' => $student2->id,
        'transaction_id' => $turTx->id,
        'amount' => 12000,
        'status' => 'paid',
    ]);
    StudentTuitionUpdateRequest::query()->create([
        'submitted_by_user_id' => $admin->id,
        'student_id' => $student2->id,
        'student_tuition_id' => $tuition2->id,
        'school_year' => '2026-2027',
        'semester' => 1,
        'concern_type' => StudentTuitionUpdateRequest::ConcernMissingPayment,
        'amount' => 12000,
        'receipt_number' => 'BPI-88441',
        'details' => 'Bank transfer screenshot attached',
        'status' => StudentTuitionUpdateRequest::StatusResolved,
        'reviewed_by_user_id' => $admin->id,
        'resolved_transaction_id' => $turTx->id,
        'resolution_note' => 'Verified with accounting ledger',
        'resolved_at' => now()->subDays(2),
    ]);

    // 4. Prior-window transaction (10 days ago) to verify 7d period-over-period growth %
    $priorTx = Transaction::query()->create([
        'description' => 'Prior week payment',
        'payment_method' => PaymentMethod::Cash->value,
        'status' => 'Paid',
        'transaction_date' => now()->subDays(10),
        'settlements' => ['tuition_fee' => 10000],
        'invoicenumber' => 'OR-PRIOR-01',
        'user_id' => $admin->id,
    ]);
    StudentTransaction::query()->create([
        'student_id' => $student2->id,
        'transaction_id' => $priorTx->id,
        'amount' => 10000,
        'status' => 'Paid',
    ]);

    Sanctum::actingAs($admin, ['*']);

    // 5. Record a Mobile Cashier payment via API — should auto-tag origin = mobile_admin
    $this->postJson('/api/v1/admin/records/payments', [
        'student_query' => '2026-1002',
        'amount' => 5000,
        'payment_method' => 'Maya',
        'reference_number' => 'MAYA-7712',
    ])->assertCreated();

    // Query 7-day analytics: should include Web (11,500) + Enrollment (9,000) + Tuition Req (12,000) + Mobile (5,000) = 37,500
    // Prior 7-day window had 10,000 -> growth = +275.0%
    $res7d = $this->getJson('/api/v1/admin/transactions?range=7d');
    $res7d->assertOk()
        ->assertJsonPath('analytics.range', '7d')
        ->assertJsonPath('analytics.transaction_count', 4)
        ->assertJsonPath('analytics.total_volume', 37500)
        ->assertJsonPath('analytics.previous_period_volume', 10000)
        ->assertJsonPath('analytics.growth_percent', 275)
        ->assertJsonCount(7, 'analytics.trend');

    $origins = collect($res7d->json('analytics.by_origin'))->keyBy('key');
    expect($origins->has('cashier_web'))->toBeTrue();
    expect($origins->has('enrollment'))->toBeTrue();
    expect($origins->has('tuition_request'))->toBeTrue();
    expect($origins->has('mobile_admin'))->toBeTrue();
    expect((float) $origins['cashier_web']['volume'])->toBe(11500.0);
    expect((float) $origins['enrollment']['volume'])->toBe(9000.0);
    expect((float) $origins['tuition_request']['volume'])->toBe(12000.0);
    expect((float) $origins['mobile_admin']['volume'])->toBe(5000.0);

    // Category breakdown should split tuition_fee vs miscelanous_fee vs registration_fee accurately
    $categories = collect($res7d->json('analytics.by_category'))->keyBy('key');
    expect((float) $categories['tuition_fee']['volume'])->toBe(35000.0);
    expect((float) $categories['miscelanous_fee']['volume'])->toBe(1500.0);
    expect((float) $categories['registration_fee']['volume'])->toBe(1000.0);

    // Filter by origin=mobile_admin while keeping available_origins facet populated for switching chips
    $mobileFiltered = $this->getJson('/api/v1/admin/transactions?range=7d&origin=mobile_admin');
    $mobileFiltered->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.origin_key', 'mobile_admin')
        ->assertJsonPath('data.0.origin_label', 'Mobile Cashier')
        ->assertJsonPath('data.0.payment_method', 'Maya');
    expect(count($mobileFiltered->json('analytics.available_origins')))->toBe(4);

    // Single transaction provenance detail endpoint
    $detail = $this->getJson("/api/v1/admin/transactions/{$turTx->id}");
    $detail->assertOk()
        ->assertJsonPath('data.origin_key', 'tuition_request')
        ->assertJsonPath('data.origin_label', 'Tuition Request')
        ->assertJsonPath('data.linked_tuition_request.receipt_number', 'BPI-88441')
        ->assertJsonPath('data.student_id', '2026-1002');

    // Enriched /records/payments returns origin provenance fields
    $legacyPayments = $this->getJson('/api/v1/admin/records/payments');
    $legacyPayments->assertOk();
    $firstPayment = $legacyPayments->json('data.0');
    expect($firstPayment)->toHaveKeys(['transaction_id', 'origin_key', 'origin_label', 'cashier_name', 'primary_category_label']);
});
