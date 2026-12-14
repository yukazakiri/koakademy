<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentTuition;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('returns multi-semester unpaid tuition balances and fee catalog in cashier context with campus scoping', function (): void {
    $school = School::factory()->create();
    $otherSchool = School::factory()->create();
    app(TenantContext::class)->setCurrentSchool($school);

    GeneralSetting::factory()->create([
        'school_id' => $school->id,
        'school_starting_date' => '2026-08-01',
        'school_ending_date' => '2027-05-31',
        'semester' => 1,
    ]);

    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $student = Student::factory()->create(['school_id' => $school->id, 'student_id' => '20261001']);
    $otherCampusStudent = Student::factory()->create(['school_id' => $otherSchool->id, 'student_id' => '20269999']);

    $priorTuition = new StudentTuition;
    $priorTuition->forceFill([
        'student_id' => $student->id,
        'school_year' => '2025 - 2026',
        'academic_year' => 1,
        'semester' => 2,
        'overall_tuition' => 12000,
        'total_tuition' => 10000,
        'total_balance' => 3200,
        'paid' => 8800,
        'status' => 'partially_paid',
    ])->save();

    $currentTuition = new StudentTuition;
    $currentTuition->forceFill([
        'student_id' => $student->id,
        'school_year' => '2026 - 2027',
        'academic_year' => 2,
        'semester' => 1,
        'overall_tuition' => 15000,
        'total_tuition' => 13000,
        'total_balance' => 15000,
        'paid' => 0,
        'status' => 'unpaid',
    ])->save();

    $this->getJson(route('api.v1.admin.records.students.cashier-context', ['student' => $student->id]))
        ->assertUnauthorized();

    Sanctum::actingAs($admin, ['mobile:read']);

    $this->getJson(route('api.v1.admin.records.students.cashier-context', ['student' => $otherCampusStudent->id]))
        ->assertNotFound();

    $response = $this->getJson(route('api.v1.admin.records.students.cashier-context', ['student' => $student->id]))
        ->assertOk()
        ->assertJsonPath('data.student_number', '20261001')
        ->assertJsonPath('data.outstanding_balance', 18200)
        ->assertJsonPath('data.previous_terms_balance', 3200)
        ->assertJsonPath('data.current_term_balance', 15000)
        ->assertJsonCount(2, 'data.unpaid_tuitions');

    expect($response->json('data.unpaid_tuitions.0.id'))->toBe((string) $priorTuition->id)
        ->and($response->json('data.unpaid_tuitions.0.is_current_term'))->toBeFalse()
        ->and($response->json('data.unpaid_tuitions.1.id'))->toBe((string) $currentTuition->id)
        ->and($response->json('data.unpaid_tuitions.1.is_current_term'))->toBeTrue()
        ->and(collect($response->json('data.fee_catalog'))->pluck('key')->all())
        ->toContain('transcript_of_records', 'certification', 'id_replacement');
});

it('records a single receipt covering prior semester tuition, current tuition, and multiple school services', function (): void {
    $school = School::factory()->create();
    app(TenantContext::class)->setCurrentSchool($school);

    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $student = Student::factory()->create(['school_id' => $school->id, 'student_id' => '20261002']);

    $priorTuition = new StudentTuition;
    $priorTuition->forceFill([
        'student_id' => $student->id,
        'school_year' => '2025 - 2026',
        'academic_year' => 1,
        'semester' => 2,
        'overall_tuition' => 10000,
        'total_tuition' => 10000,
        'total_balance' => 2500,
        'paid' => 7500,
        'status' => 'partially_paid',
    ])->save();

    $currentTuition = new StudentTuition;
    $currentTuition->forceFill([
        'student_id' => $student->id,
        'school_year' => '2026 - 2027',
        'academic_year' => 2,
        'semester' => 1,
        'overall_tuition' => 14000,
        'total_tuition' => 14000,
        'total_balance' => 14000,
        'paid' => 0,
        'status' => 'unpaid',
    ])->save();

    Sanctum::actingAs($admin, ['mobile:write']);

    $response = $this->postJson(route('api.v1.admin.records.payments.store'), [
        'student_query' => '20261002',
        'payment_method' => 'Cash',
        'reference_number' => 'OR-004125',
        'items' => [
            ['type' => 'tuition', 'tuition_id' => $priorTuition->id, 'amount' => 2500],
            ['type' => 'tuition', 'tuition_id' => $currentTuition->id, 'amount' => 4000],
            ['type' => 'fee', 'fee_key' => 'transcript_of_records', 'amount' => 350],
            ['type' => 'fee', 'fee_key' => 'id_replacement', 'amount' => 150],
        ],
    ])
        ->assertCreated()
        ->assertJsonPath('data.receipt_number', 'OR-004125')
        ->assertJsonPath('data.amount', 7000)
        ->assertJsonPath('data.balance_after', 10000);

    $priorTuition->refresh();
    $currentTuition->refresh();
    $tx = Transaction::query()->find((int) $response->json('data.id'));

    expect((float) $priorTuition->total_balance)->toBe(0.0)
        ->and((float) $currentTuition->total_balance)->toBe(10000.0)
        ->and($tx)->not->toBeNull()
        ->and((float) ($tx->settlements['tuition_fee'] ?? 0))->toBe(6500.0)
        ->and((float) ($tx->settlements['transcript_of_records'] ?? 0))->toBe(350.0)
        ->and((float) ($tx->settlements['id_replacement'] ?? 0))->toBe(150.0);
});

it('allows pure service fee receipts without an active tuition balance and keeps flat legacy payments working', function (): void {
    $school = School::factory()->create();
    app(TenantContext::class)->setCurrentSchool($school);

    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $alumnus = Student::factory()->create(['school_id' => $school->id, 'student_id' => '20220010']);
    $active = Student::factory()->create(['school_id' => $school->id, 'student_id' => '20260020']);

    $activeTuition = new StudentTuition;
    $activeTuition->forceFill([
        'student_id' => $active->id,
        'school_year' => '2026 - 2027',
        'academic_year' => 2,
        'semester' => 1,
        'overall_tuition' => 8000,
        'total_tuition' => 8000,
        'total_balance' => 8000,
        'paid' => 0,
        'status' => 'unpaid',
    ])->save();

    Sanctum::actingAs($admin, ['mobile:write']);

    // Pure service receipt with zero tuition assessments
    $this->postJson(route('api.v1.admin.records.payments.store'), [
        'student_query' => '20220010',
        'payment_method' => 'GCash',
        'reference_number' => 'GC-881223',
        'items' => [
            ['type' => 'fee', 'fee_key' => 'transcript_of_records', 'amount' => 400],
            ['type' => 'fee', 'fee_key' => 'certification', 'amount' => 150],
        ],
    ])
        ->assertCreated()
        ->assertJsonPath('data.amount', 550)
        ->assertJsonPath('data.balance_after', 0);

    // Legacy flat amount payload still works for batch / older clients
    $this->postJson(route('api.v1.admin.records.payments.store'), [
        'student_query' => '20260020',
        'amount' => 3000,
        'payment_method' => 'Bank Transfer',
        'reference_number' => 'BDO-551100',
    ])
        ->assertCreated()
        ->assertJsonPath('data.amount', 3000)
        ->assertJsonPath('data.balance_after', 5000);
});
