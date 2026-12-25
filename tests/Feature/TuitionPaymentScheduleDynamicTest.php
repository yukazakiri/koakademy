<?php

declare(strict_types=1);

use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Models\User;
use App\Services\TuitionPaymentScheduleSettingsService;

it('supports single, two, legacy three, and four+ ordered institution-defined installment schedules while preserving totals', function (): void {
    $service = app(TuitionPaymentScheduleSettingsService::class);

    // Default legacy 3-term schedule remains intact
    $default = $service->installments(10000, StudentType::College->value);
    expect($default)->toHaveCount(3)
        ->and(array_column($default, 'term'))->toBe(['prelim', 'midterm', 'finals'])
        ->and(array_column($default, 'label'))->toBe(['Prelim', 'Midterm', 'Finals'])
        ->and(array_sum(array_column($default, 'amount')))->toBe(10000.0);

    // Configure 1, 2, and 4 installment schedules across student types
    $service->update([
        'profiles' => [
            StudentType::TESDA->value => [
                'enabled' => true,
                'installments' => [
                    ['key' => 'full_payment', 'label' => 'Full Settlement', 'percentage' => 100, 'rounded' => false, 'is_remainder' => true],
                ],
                'rounding_increment' => 1,
                'rounding_mode' => 'nearest',
            ],
            StudentType::SeniorHighSchool->value => [
                'enabled' => true,
                'installments' => [
                    ['key' => 'first_half', 'label' => 'First Half', 'percentage' => 50, 'rounded' => true, 'is_remainder' => false],
                    ['key' => 'second_half', 'label' => 'Second Half', 'percentage' => 50, 'rounded' => false, 'is_remainder' => true],
                ],
                'rounding_increment' => 50,
                'rounding_mode' => 'down',
            ],
            StudentType::College->value => [
                'enabled' => true,
                'installments' => [
                    ['key' => 'q1', 'label' => 'Quarter 1', 'percentage' => 25, 'rounded' => true, 'is_remainder' => false],
                    ['key' => 'q2', 'label' => 'Quarter 2', 'percentage' => 25, 'rounded' => true, 'is_remainder' => false],
                    ['key' => 'q3', 'label' => 'Quarter 3', 'percentage' => 25, 'rounded' => true, 'is_remainder' => false],
                    ['key' => 'q4', 'label' => 'Quarter 4', 'percentage' => 25, 'rounded' => false, 'is_remainder' => true],
                ],
                'rounding_increment' => 100,
                'rounding_mode' => 'nearest',
            ],
        ],
    ]);

    $single = $service->installments(5432.10, StudentType::TESDA->value);
    expect($single)->toHaveCount(1)
        ->and($single[0]['term'])->toBe('full_payment')
        ->and($single[0]['label'])->toBe('Full Settlement')
        ->and($single[0]['amount'])->toBe(5432.10);

    $two = $service->installments(5432.10, StudentType::SeniorHighSchool->value);
    expect($two)->toHaveCount(2)
        ->and($two[0]['amount'])->toBe(2700.0)
        ->and($two[1]['amount'])->toBe(2732.10)
        ->and(round(array_sum(array_column($two, 'amount')), 2))->toBe(5432.10);

    $four = $service->installments(10012.35, StudentType::College->value);
    expect($four)->toHaveCount(4)
        ->and(array_column($four, 'sequence'))->toBe([1, 2, 3, 4])
        ->and(array_column($four, 'label'))->toBe(['Quarter 1', 'Quarter 2', 'Quarter 3', 'Quarter 4'])
        ->and(round(array_sum(array_column($four, 'amount')), 2))->toBe(10012.35);

    // Manual overrides work with custom keys
    $manual = $service->installments(1000, StudentType::SeniorHighSchool->value, ['first_half' => 400, 'second_half' => 600]);
    expect(array_column($manual, 'source'))->toBe(['manual', 'manual'])
        ->and(array_column($manual, 'amount'))->toBe([400.0, 600.0]);
});

it('validates dynamic installment schedule updates via HTTP', function (): void {
    $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);

    // Reject duplicate keys and percentages not totaling 100
    $this->actingAs($admin)
        ->put(route('administrators.system-management.tuition_payment_schedule.update'), [
            'profiles' => [
                'college' => [
                    'enabled' => true,
                    'installments' => [
                        ['key' => 'term_a', 'label' => 'Term A', 'percentage' => 50, 'rounded' => false, 'is_remainder' => false],
                        ['key' => 'term_a', 'label' => 'Term B', 'percentage' => 40, 'rounded' => true, 'is_remainder' => true],
                    ],
                    'rounding_increment' => 10,
                    'rounding_mode' => 'nearest',
                ],
            ],
        ])
        ->assertSessionHasErrors([
            'profiles.college.installments.1.key',
            'profiles.college.installments.1.rounded',
            'profiles.college.installments',
        ]);

    // Accept valid 2-term custom schedule
    $this->actingAs($admin)
        ->put(route('administrators.system-management.tuition_payment_schedule.update'), [
            'profiles' => [
                'college' => [
                    'enabled' => true,
                    'installments' => [
                        ['key' => 'deposit', 'label' => 'Deposit', 'percentage' => 40, 'rounded' => true, 'is_remainder' => false],
                        ['key' => 'balance', 'label' => 'Final Balance', 'percentage' => 60, 'rounded' => false, 'is_remainder' => true],
                    ],
                    'rounding_increment' => 50,
                    'rounding_mode' => 'down',
                ],
            ],
        ])
        ->assertRedirect();

    $defs = app(TuitionPaymentScheduleSettingsService::class)->installmentDefinitions('college');
    expect(array_column($defs, 'key'))->toBe(['deposit', 'balance'])
        ->and(array_column($defs, 'label'))->toBe(['Deposit', 'Final Balance']);
});
