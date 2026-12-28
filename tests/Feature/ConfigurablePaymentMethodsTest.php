<?php

declare(strict_types=1);

use App\Data\Enrollment\EnrollmentContext;
use App\Enrollment\EnrollmentConfigurationValidator;
use App\Enrollment\EnrollmentPaymentService;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Finance\RecordFinancePayment;
use App\Http\Requests\StoreFinancePaymentRequest;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PaymentMethodSettingsService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

it('allows institutions to add, rename, and disable recorded payment methods while preserving historical labels', function (): void {
    $service = app(PaymentMethodSettingsService::class);

    // Defaults preserve all existing enum methods
    expect($service->enabledValues())->toBe(array_column(PaymentMethod::cases(), 'value'))
        ->and($service->isCash('Cash'))->toBeTrue();

    // Add custom channel, add custom cash drawer, rename Bank Transfer, disable GCash
    $service->update([
        ['value' => 'Cash', 'label' => 'Front Desk Cash', 'enabled' => true, 'is_cash' => true, 'requires_reference' => false],
        ['value' => 'Bank Transfer', 'label' => 'Wire / IBAN Transfer', 'enabled' => true, 'is_cash' => false, 'requires_reference' => true],
        ['value' => 'SEPA Transfer', 'label' => 'SEPA Instant', 'enabled' => true, 'is_cash' => false, 'requires_reference' => true],
        ['value' => 'Campus Till', 'label' => 'Branch Cash Till', 'enabled' => true, 'is_cash' => true, 'requires_reference' => false],
        ['value' => 'GCash', 'label' => 'GCash (Legacy)', 'enabled' => false, 'is_cash' => false, 'requires_reference' => true],
    ]);

    expect($service->isEnabled('SEPA Transfer'))->toBeTrue()
        ->and($service->isEnabled('GCash'))->toBeFalse()
        ->and($service->isCash('Campus Till'))->toBeTrue()
        ->and($service->isCash('SEPA Transfer'))->toBeFalse()
        ->and($service->labelFor('Bank Transfer'))->toBe('Wire / IBAN Transfer')
        ->and($service->labelFor('GCash'))->toBe('GCash (Legacy)');

    $legacyEnrollment = new StudentEnrollment(['workflow_runtime' => StudentEnrollment::WorkflowRuntimeLegacy]);
    expect(array_column($service->enrollmentOptions($legacyEnrollment), 'value'))->toBe([
        'Cash', 'Bank Transfer', 'SEPA Transfer', 'Campus Till',
    ]);

    // StoreFinancePaymentRequest accepts custom method and rejects disabled GCash
    $request = new StoreFinancePaymentRequest;
    $rules = $request->rules();
    $student = Student::factory()->create();

    $pass = Validator::make([
        'student_id' => $student->id,
        'payment_method' => 'SEPA Transfer',
        'reference_number' => 'SEPA-001',
        'items' => [['type' => 'fee', 'fee_key' => 'miscellaneous', 'amount' => 100]],
    ], $rules);
    expect($pass->errors()->has('payment_method'))->toBeFalse();

    $fail = Validator::make([
        'student_id' => $student->id,
        'payment_method' => 'GCash',
        'items' => [['type' => 'fee', 'fee_key' => 'miscellaneous', 'amount' => 100]],
    ], $rules);
    expect($fail->fails())->toBeTrue()
        ->and($fail->errors()->has('payment_method'))->toBeTrue();

    // Central RecordFinancePayment writer rejects disabled GCash and records custom method
    $cashier = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $writer = app(RecordFinancePayment::class);

    expect(fn () => $writer->record($cashier, [
        'student_id' => $student->id,
        'payment_method' => 'GCash',
        'items' => [['type' => 'fee', 'fee_key' => 'others', 'amount' => 50]],
    ]))->toThrow(ValidationException::class);

    // EnrollmentConfigurationValidator accepts configured custom method and rejects disabled one
    $validator = app(EnrollmentConfigurationValidator::class);
    $validPolicy = [
        'workflow' => [
            'entry_step_key' => 'submitted',
            'completion_step_key' => 'enrolled',
            'steps' => [
                ['key' => 'submitted', 'label' => 'Submitted', 'status' => 'Submitted', 'allowed_roles' => ['registrar'], 'transitions' => [['to' => 'enrolled']]],
                ['key' => 'enrolled', 'label' => 'Enrolled', 'status' => 'Enrolled', 'allowed_roles' => ['cashier'], 'transitions' => []],
            ],
        ],
        'billing' => ['allowed_payment_methods' => ['SEPA Transfer', 'Cash']],
    ];
    expect(fn () => $validator->validate($validPolicy))->not->toThrow(ValidationException::class);

    $disabledPolicy = $validPolicy;
    $disabledPolicy['billing']['allowed_payment_methods'] = ['GCash'];
    expect(fn () => $validator->validate($disabledPolicy))->toThrow(ValidationException::class);

    // EnrollmentPaymentService enforces policy allowlist restriction on top of configured methods
    $enrollment = StudentEnrollment::factory()->create(['student_id' => $student->id]);
    $context = new EnrollmentContext(
        schoolId: $enrollment->school_id,
        studentType: 'college',
        courseId: $enrollment->course_id,
        schoolYear: $enrollment->school_year,
        semester: $enrollment->semester,
        enrollment: $enrollment,
        actor: $cashier,
        pinnedPolicyConfiguration: [
            'billing' => ['allowed_payment_methods' => ['SEPA Transfer']],
        ],
        student: $student,
    );
    $paymentService = app(EnrollmentPaymentService::class);
    $res = $paymentService->record(
        context: $context,
        configuration: [
            'runtime_payload' => ['payment_method' => 'Bank Transfer', 'invoicenumber' => 'OR-1'],
        ],
        idempotencyKey: 'dcc-129-test-1',
    );
    expect($res->successful)->toBeFalse()
        ->and($res->message)->toContain('not allowed by this enrollment policy');
});

it('enforces configured references for new finance transactions without revalidating historical idempotent receipts', function (): void {
    $settings = app(PaymentMethodSettingsService::class);
    $settings->update([
        ['value' => 'Wire', 'requires_reference' => true, 'is_cash' => false],
        ['value' => 'Campus Till', 'requires_reference' => false, 'is_cash' => true],
    ]);
    $student = Student::factory()->create();
    $actor = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $writer = app(RecordFinancePayment::class);
    $payload = [
        'student_id' => $student->id,
        'payment_method' => 'Wire',
        'items' => [['type' => 'fee', 'fee_key' => 'others', 'amount' => 100]],
    ];

    expect(fn () => $writer->record($actor, $payload))->toThrow(ValidationException::class);
    expect(fn () => $writer->record($actor, [...$payload, 'reference_number' => '   ']))->toThrow(ValidationException::class);
    expect(Transaction::query()->count())->toBe(0);

    $receipt = $writer->record($actor, [...$payload, 'reference_number' => ' WIRE-123 '], 'wire-reference-test');
    expect($receipt->transaction->invoicenumber)->toBe('WIRE-123');

    $cash = $writer->record($actor, [...$payload, 'payment_method' => 'Campus Till'], 'cash-reference-test');
    expect($cash->transaction->invoicenumber)->toBeNull();

    $settings->update([
        ['value' => 'Wire', 'enabled' => false, 'requires_reference' => true],
        ['value' => 'Campus Till', 'requires_reference' => true, 'is_cash' => true],
    ]);
    $retry = $writer->record($actor, [...$payload, 'payment_method' => 'Campus Till'], 'cash-reference-test');
    expect($retry->duplicate)->toBeTrue()
        ->and($retry->transaction->id)->toBe($cash->transaction->id)
        ->and($retry->transaction->invoicenumber)->toBeNull()
        ->and(Transaction::query()->count())->toBe(2);
});

it('requires references on every newly recorded enrollment transaction even when receipt mode is optional', function (): void {
    app(PaymentMethodSettingsService::class)->update([
        ['value' => 'Wire', 'requires_reference' => true, 'is_cash' => false],
        ['value' => 'Cash', 'requires_reference' => false, 'is_cash' => true],
    ]);
    $actor = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $enrollment = StudentEnrollment::factory()->create();
    $fee = $enrollment->additionalFees()->create([
        'fee_name' => 'Laboratory kit',
        'amount' => 50,
        'is_separate_transaction' => true,
    ]);
    $context = EnrollmentContext::fromEnrollment($enrollment, actor: $actor);
    $service = app(EnrollmentPaymentService::class);
    $config = ['receipt_mode' => 'optional', 'record_transaction' => true];
    $payload = ['payment_method' => 'Wire', 'settlements' => ['tuition_fee' => 100]];

    $missing = $service->record($context, [...$config, 'runtime_payload' => $payload], 'wire-enrollment');
    expect($missing->successful)->toBeFalse()
        ->and($missing->message)->toContain('reference is required');

    $missingFee = $service->record($context, [...$config, 'runtime_payload' => [...$payload, 'invoicenumber' => 'WIRE-MAIN']], 'wire-enrollment');
    expect($missingFee->successful)->toBeFalse()
        ->and($missingFee->message)->toContain('Laboratory kit')
        ->and(Transaction::query()->count())->toBe(0);

    $result = $service->record($context, [...$config, 'runtime_payload' => [
        ...$payload, 'invoicenumber' => 'WIRE-MAIN', "separate_fee_{$fee->id}_transaction" => 'WIRE-FEE',
    ]], 'wire-enrollment');
    expect($result->successful)->toBeTrue()
        ->and(Transaction::query()->count())->toBe(2)
        ->and(Transaction::query()->where('invoicenumber', 'WIRE-MAIN')->exists())->toBeTrue()
        ->and(Transaction::query()->where('invoicenumber', 'WIRE-FEE')->exists())->toBeTrue();

    $noReceipt = $service->record($context, [
        'receipt_mode' => 'none', 'record_transaction' => false,
        'runtime_payload' => ['reason' => 'Authorized workflow verification without a new transaction'],
    ], 'no-transaction');
    expect($noReceipt->successful)->toBeTrue()
        ->and(Transaction::query()->count())->toBe(2);
});
