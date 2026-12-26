<?php

declare(strict_types=1);

use App\Models\PaymentAllocation;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\StudentTuitionUpdateRequest;
use App\Models\Transaction;
use App\Models\User;

it('matches transactions strictly by explicit academic period without date-window overlap', function (): void {
    $school = School::factory()->create();
    $student = Student::factory()->create(['school_id' => $school->id]);

    $sem1Enrollment = StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);
    $sem2Enrollment = StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
    ]);

    // Both payments occurred on the exact same overlapping calendar date (Dec 15, 2025)
    $sem1Tx = Transaction::query()->create([
        'description' => 'Sem 1 payment in overlap month',
        'payment_method' => 'cash',
        'transaction_type' => 'enrollment',
        'status' => 'paid',
        'transaction_date' => '2025-12-15',
        'settlements' => ['tuition_fee' => 3000],
    ]);
    StudentTransaction::query()->create([
        'student_id' => $student->id,
        'student_enrollment_id' => $sem1Enrollment->id,
        'transaction_id' => $sem1Tx->id,
        'amount' => 3000,
        'status' => 'paid',
    ]);

    $sem2Tx = Transaction::query()->create([
        'description' => 'Early Sem 2 payment in overlap month',
        'payment_method' => 'cash',
        'transaction_type' => 'enrollment',
        'status' => 'paid',
        'transaction_date' => '2025-12-15',
        'settlements' => ['tuition_fee' => 4500],
    ]);
    StudentTransaction::query()->create([
        'student_id' => $student->id,
        'student_enrollment_id' => $sem2Enrollment->id,
        'transaction_id' => $sem2Tx->id,
        'amount' => 4500,
        'status' => 'paid',
    ]);

    // Unattributed payment on the same date must NOT appear in either term
    $unattributedTx = Transaction::query()->create([
        'description' => 'Unattributed historical payment',
        'payment_method' => 'cash',
        'transaction_type' => 'enrollment',
        'status' => 'paid',
        'transaction_date' => '2025-12-15',
        'settlements' => ['tuition_fee' => 1000],
    ]);
    StudentTransaction::query()->create([
        'student_id' => $student->id,
        'student_enrollment_id' => null,
        'transaction_id' => $unattributedTx->id,
        'amount' => 1000,
        'status' => 'paid',
    ]);

    $sem1Ids = Transaction::query()->forAcademicPeriod('2025-2026', 1)->pluck('id')->all();
    $sem2Ids = Transaction::query()->forAcademicPeriod('2025 - 2026', 2)->pluck('id')->all();
    $unattributedIds = Transaction::query()->unattributedPeriod()->pluck('id')->all();

    expect($sem1Ids)->toBe([$sem1Tx->id])
        ->and($sem2Ids)->toBe([$sem2Tx->id])
        ->and($unattributedIds)->toBe([$unattributedTx->id])
        ->and($sem1Tx->fresh()->academic_period)->toMatchArray([
            'school_year' => '2025 - 2026',
            'semester' => 1,
            'source' => Transaction::PERIOD_SOURCE_ENROLLMENT,
            'ambiguous' => false,
        ])
        ->and($unattributedTx->fresh()->academic_period)->toMatchArray([
            'school_year' => null,
            'semester' => null,
            'source' => 'unattributed',
            'ambiguous' => false,
        ]);
});

it('attributes payments for summer term 3, payment allocations, tuition update requests, and explicit columns', function (): void {
    $school = School::factory()->create();
    $student = Student::factory()->create(['school_id' => $school->id]);
    $user = User::factory()->create(['school_id' => $school->id]);

    $tuitionSem3 = StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => null,
        'school_year' => '2025 - 2026',
        'semester' => 3,
        'academic_year' => 1,
        'total_tuition' => 2000,
        'overall_tuition' => 2000,
        'total_balance' => 2000,
    ]);

    $allocatedTx = Transaction::query()->create([
        'description' => 'Allocated summer payment',
        'payment_method' => 'cash',
        'transaction_type' => 'tuition_payment',
        'status' => 'paid',
        'transaction_date' => '2026-01-10', // custom calendar date outside default Apr-Aug
        'settlements' => ['tuition_fee' => 2000],
    ]);
    PaymentAllocation::query()->create([
        'transaction_id' => $allocatedTx->id,
        'student_id' => $student->id,
        'student_tuition_id' => $tuitionSem3->id,
        'student_enrollment_id' => null,
        'amount' => 2000,
    ]);

    $requestTx = Transaction::query()->create([
        'description' => 'Tuition update request payment',
        'payment_method' => 'cash',
        'transaction_type' => 'tuition_payment',
        'status' => 'paid',
        'transaction_date' => '2026-02-01',
        'settlements' => ['tuition_fee' => 1500],
    ]);
    StudentTuitionUpdateRequest::query()->create([
        'student_id' => $student->id,
        'submitted_by_user_id' => $user->id,
        'student_tuition_id' => $tuitionSem3->id,
        'school_year' => '2025 - 2026',
        'semester' => 3,
        'concern_type' => StudentTuitionUpdateRequest::ConcernMissingPayment,
        'amount' => 1500,
        'receipt_number' => 'OR-SUMMER-01',
        'details' => 'Summer payment receipt',
        'status' => StudentTuitionUpdateRequest::StatusResolved,
        'reviewed_by_user_id' => $user->id,
        'resolved_transaction_id' => $requestTx->id,
        'resolved_at' => now(),
    ]);

    $explicitTx = Transaction::query()->create([
        'description' => 'Explicit standalone summer transaction',
        'payment_method' => 'cash',
        'transaction_type' => 'other',
        'status' => 'paid',
        'user_id' => $user->id,
        'school_year' => '2025-2026',
        'semester' => 3,
        'academic_period_source' => Transaction::PERIOD_SOURCE_EXPLICIT,
        'transaction_date' => '2026-03-01',
        'settlements' => ['misc' => 500],
    ]);

    $sem3Ids = Transaction::query()
        ->forCampusAcademicPeriod('2025 - 2026', 3, $school->id)
        ->pluck('id')
        ->sort()
        ->values()
        ->all();

    expect($sem3Ids)->toBe(
        collect([$allocatedTx->id, $requestTx->id, $explicitTx->id])->sort()->values()->all()
    )
        ->and($allocatedTx->fresh()->academic_period['source'])->toBe(Transaction::PERIOD_SOURCE_ALLOCATION)
        ->and($requestTx->fresh()->academic_period['source'])->toBe(Transaction::PERIOD_SOURCE_TUITION_REQUEST)
        ->and($explicitTx->fresh()->academic_period['source'])->toBe(Transaction::PERIOD_SOURCE_EXPLICIT)
        ->and(Transaction::query()->forAcademicPeriod('2025 - 2026', 1)->pluck('id')->all())->toBeEmpty()
        ->and(Transaction::query()->forAcademicPeriod('2025 - 2026', 2)->pluck('id')->all())->toBeEmpty();
});

it('returns an empty-safe query for invalid school year format or invalid semester value', function (): void {
    $invalidYear = Transaction::query()->forAcademicPeriod('1', 1);
    $invalidSemester = Transaction::query()->forAcademicPeriod('2024-2025', 4);

    expect($invalidYear->toSql())->toContain('"transactions"."id" is null')
        ->and($invalidYear->getBindings())->toBeEmpty()
        ->and($invalidSemester->toSql())->toContain('"transactions"."id" is null')
        ->and($invalidSemester->getBindings())->toBeEmpty();
});
