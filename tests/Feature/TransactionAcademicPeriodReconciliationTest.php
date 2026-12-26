<?php

declare(strict_types=1);

use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionAcademicPeriodReconciliationService;
use Illuminate\Support\Facades\Artisan;

it('reports unambiguous vs ambiguous unlinked transactions in dry-run without mutating the database', function (): void {
    $school = School::factory()->create();
    $unambiguousStudent = Student::factory()->create(['school_id' => $school->id]);
    StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $unambiguousStudent->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);
    $unambiguousTx = Transaction::query()->create([
        'description' => 'Historical single-term payment',
        'payment_method' => 'cash',
        'transaction_type' => 'enrollment',
        'status' => 'paid',
        'transaction_date' => '2025-12-15',
        'settlements' => ['tuition' => 5000],
    ]);
    StudentTransaction::query()->create([
        'student_id' => $unambiguousStudent->id,
        'student_enrollment_id' => null,
        'transaction_id' => $unambiguousTx->id,
        'amount' => 5000,
        'status' => 'paid',
    ]);

    $ambiguousStudent = Student::factory()->create(['school_id' => $school->id]);
    StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $ambiguousStudent->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);
    StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $ambiguousStudent->id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
    ]);
    $ambiguousTx = Transaction::query()->create([
        'description' => 'Historical overlap-window payment',
        'payment_method' => 'cash',
        'transaction_type' => 'enrollment',
        'status' => 'paid',
        'transaction_date' => '2025-12-15',
        'settlements' => ['tuition' => 3000],
    ]);
    StudentTransaction::query()->create([
        'student_id' => $ambiguousStudent->id,
        'student_enrollment_id' => null,
        'transaction_id' => $ambiguousTx->id,
        'amount' => 3000,
        'status' => 'paid',
    ]);

    $service = app(TransactionAcademicPeriodReconciliationService::class);
    $dryRun = $service->reconcile(apply: false);

    expect($dryRun['applied'])->toBeFalse()
        ->and($dryRun['scanned'])->toBe(2)
        ->and($dryRun['reconciled'])->toHaveCount(1)
        ->and($dryRun['reconciled'][0]['transaction_id'])->toBe($unambiguousTx->id)
        ->and($dryRun['ambiguous'])->toHaveCount(1)
        ->and($dryRun['ambiguous'][0]['transaction_id'])->toBe($ambiguousTx->id);

    $unambiguousTx->refresh();
    $ambiguousTx->refresh();
    expect($unambiguousTx->school_year)->toBeNull()
        ->and($ambiguousTx->school_year)->toBeNull();
});

it('applies unambiguous attributions, flags ambiguous payments without guessing, and supports audited manual reconciliation', function (): void {
    $school = School::factory()->create();
    $actor = User::factory()->create(['school_id' => $school->id]);

    $singleStudent = Student::factory()->create(['school_id' => $school->id]);
    StudentTuition::query()->create([
        'student_id' => $singleStudent->id,
        'enrollment_id' => null,
        'school_year' => '2025-2026',
        'semester' => 3,
        'academic_year' => 1,
        'total_tuition' => 2500,
        'overall_tuition' => 2500,
        'total_balance' => 2500,
    ]);
    $singleTx = Transaction::query()->create([
        'description' => 'Summer unlinked payment',
        'payment_method' => 'cash',
        'transaction_type' => 'enrollment',
        'status' => 'paid',
        'transaction_date' => '2026-05-10',
        'settlements' => ['tuition' => 2500],
    ]);
    StudentTransaction::query()->create([
        'student_id' => $singleStudent->id,
        'student_enrollment_id' => null,
        'transaction_id' => $singleTx->id,
        'amount' => 2500,
        'status' => 'paid',
    ]);

    $multiStudent = Student::factory()->create(['school_id' => $school->id]);
    StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $multiStudent->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);
    $sem2 = StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $multiStudent->id,
        'school_year' => '2025 - 2026',
        'semester' => 2,
    ]);
    $multiTx = Transaction::query()->create([
        'description' => 'Ambiguous Dec payment',
        'payment_method' => 'cash',
        'transaction_type' => 'enrollment',
        'status' => 'paid',
        'transaction_date' => '2025-12-20',
        'settlements' => ['tuition' => 4000],
    ]);
    StudentTransaction::query()->create([
        'student_id' => $multiStudent->id,
        'student_enrollment_id' => null,
        'transaction_id' => $multiTx->id,
        'amount' => 4000,
        'status' => 'paid',
    ]);

    $exitCode = Artisan::call('finance:reconcile-transaction-periods', [
        '--apply' => true,
        '--actor' => (string) $actor->id,
        '--json' => true,
    ]);
    expect($exitCode)->toBe(0);

    $singleTx->refresh();
    $multiTx->refresh();

    expect($singleTx->school_year)->toBe('2025 - 2026')
        ->and($singleTx->semester)->toBe(3)
        ->and($singleTx->academic_period_source)->toBe(Transaction::PERIOD_SOURCE_RECONCILED_ENROLLMENT)
        ->and($singleTx->period_reconciled_by)->toBe($actor->id)
        ->and($singleTx->period_reconciled_at)->not->toBeNull()
        ->and($singleTx->transaction_date?->toDateString())->toBe('2026-05-10');

    // Ambiguous payment must NOT be silently assigned to Term 1 or Term 2
    expect($multiTx->school_year)->toBeNull()
        ->and($multiTx->semester)->toBeNull()
        ->and($multiTx->academic_period_source)->toBe(Transaction::PERIOD_SOURCE_AMBIGUOUS)
        ->and(Transaction::query()->forAcademicPeriod('2025 - 2026', 1)->whereKey($multiTx->id)->exists())->toBeFalse()
        ->and(Transaction::query()->forAcademicPeriod('2025 - 2026', 2)->whereKey($multiTx->id)->exists())->toBeFalse();

    // Explicit manual reconciliation resolves the ambiguous payment with an audit trail
    $manual = app(TransactionAcademicPeriodReconciliationService::class)->assignExplicitPeriod(
        transaction: $multiTx,
        schoolYear: '2025 - 2026',
        semester: 2,
        actor: $actor,
        note: 'Confirmed against official receipt #OR-2025-1220 for 2nd Sem downpayment.',
        enrollment: $sem2,
    );

    expect($manual->school_year)->toBe('2025 - 2026')
        ->and($manual->semester)->toBe(2)
        ->and($manual->academic_period_source)->toBe(Transaction::PERIOD_SOURCE_MANUAL)
        ->and($manual->period_reconciliation_note)->toContain('OR-2025-1220')
        ->and(Transaction::query()->forAcademicPeriod('2025 - 2026', 2)->whereKey($multiTx->id)->exists())->toBeTrue()
        ->and(Transaction::query()->forAcademicPeriod('2025 - 2026', 1)->whereKey($multiTx->id)->exists())->toBeFalse();
});
