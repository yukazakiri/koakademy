<?php

declare(strict_types=1);

use App\Services\GradeEvaluationService;
use App\Services\GradingSystemService;

it('does not apply hardcoded 1-to-5 CHED cutoffs when table mode is paired with non-standard bounds', function (): void {
    $policy = [
        ...GradingSystemService::defaults(),
        'policy_version_id' => 42,
        'numeric_min' => 0,
        'numeric_max' => 100,
        'transferee_scale_enabled' => true,
        'transferee_point_scale_min' => 0.0,
        'transferee_point_scale_max' => 4.0,
        'transferee_point_passing_grade' => 2.0,
        'transferee_point_direction' => 'higher_is_better',
        'transferee_conversion_method' => 'table',
        'bands' => [
            ['id' => 'pass', 'label' => 'Pass', 'min' => 60, 'max' => 100, 'symbol' => null, 'outcome' => 'pass', 'quality_points' => 3.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Fail', 'min' => 0, 'max' => 59.9999, 'symbol' => null, 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 1],
        ],
    ];

    $service = new GradeEvaluationService;

    $pass = $service->evaluate(4.0, $policy, ['is_transferee' => true]);
    $borderline = $service->evaluate(2.0, $policy, ['is_transferee' => true]);
    $fail = $service->evaluate(1.5, $policy, ['is_transferee' => true]);

    expect($pass['outcome'])->toBe('pass')
        ->and($pass['equivalent_percentage'])->toBe(100.0)
        ->and($pass['conversion_rule'])->toBe('linear_formula_non_ched_bounds')
        ->and($pass['policy_version_id'])->toBe(42)
        ->and($borderline['outcome'])->toBe('pass')
        ->and($borderline['equivalent_percentage'])->toBe(60.0)
        ->and($fail['outcome'])->toBe('fail')
        ->and($fail['equivalent_percentage'])->toBeLessThan(60.0);
});

it('scales CHED table percentages proportionally when institutional passing threshold is not 75', function (): void {
    $policy = [
        ...GradingSystemService::defaults(),
        'numeric_min' => 0,
        'numeric_max' => 100,
        'transferee_scale_enabled' => true,
        'transferee_conversion_method' => 'ched_table',
        'bands' => [
            ['id' => 'pass', 'label' => 'Pass', 'min' => 60, 'max' => 100, 'symbol' => null, 'outcome' => 'pass', 'quality_points' => 4.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Fail', 'min' => 0, 'max' => 59.9999, 'symbol' => null, 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 1],
        ],
    ];

    $service = new GradeEvaluationService;
    $atPassing = $service->evaluate(3.0, $policy, ['is_transferee' => true]);
    $atTop = $service->evaluate(1.0, $policy, ['is_transferee' => true]);

    expect($atPassing['outcome'])->toBe('pass')
        ->and($atPassing['equivalent_percentage'])->toBe(60.0)
        ->and($atPassing['conversion_rule'])->toBe('ched_table')
        ->and($atTop['equivalent_percentage'])->toBe(98.4);
});

it('honors configured source percentage passing threshold in reverse conversion to lower-is-better point scale', function (): void {
    $policy = [
        ...GradingSystemService::defaults(),
        'numeric_min' => 1.0,
        'numeric_max' => 5.0,
        'direction' => 'lower_is_better',
        'transferee_scale_enabled' => true,
        'transferee_source_percentage_min' => 0.0,
        'transferee_source_percentage_max' => 100.0,
        'transferee_source_percentage_passing' => 60.0,
        'bands' => [
            ['id' => 'high', 'label' => 'High Pass', 'min' => 1.0, 'max' => 1.75, 'symbol' => null, 'outcome' => 'pass', 'quality_points' => 4.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'pass', 'label' => 'Pass', 'min' => 1.76, 'max' => 3.0, 'symbol' => null, 'outcome' => 'pass', 'quality_points' => 2.5, 'color' => 'success', 'sort_order' => 1],
            ['id' => 'fail', 'label' => 'Fail', 'min' => 3.01, 'max' => 5.0, 'symbol' => null, 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 2],
        ],
    ];

    $service = new GradeEvaluationService;

    // 65% passes when source pass mark is 60% (previously failed against hardcoded 75%).
    $pass65 = $service->evaluate(65.0, $policy, ['is_transferee' => true]);
    $top100 = $service->evaluate(100.0, $policy, ['is_transferee' => true]);
    $fail55 = $service->evaluate(55.0, $policy, ['is_transferee' => true]);

    expect($pass65['outcome'])->toBe('pass')
        ->and($pass65['equivalent_point_grade'])->toBe(2.75)
        ->and($pass65['quality_points'])->toBe(2.5)
        ->and($pass65['conversion_rule'])->toBe('reverse_percentage_to_point')
        ->and($top100['equivalent_point_grade'])->toBe(1.0)
        ->and($top100['quality_points'])->toBe(4.0)
        ->and($fail55['outcome'])->toBe('fail')
        ->and($fail55['equivalent_point_grade'])->toBeGreaterThan(3.0)
        ->and($fail55['quality_points'])->toBe(0.0);
});

it('honors higher-is-better target direction in reverse percentage-to-point conversion', function (): void {
    $policy = [
        ...GradingSystemService::defaults(),
        'numeric_min' => 0.0,
        'numeric_max' => 4.0,
        'direction' => 'higher_is_better',
        'transferee_scale_enabled' => true,
        'transferee_source_percentage_min' => 0.0,
        'transferee_source_percentage_max' => 100.0,
        'transferee_source_percentage_passing' => 60.0,
        'bands' => [
            ['id' => 'a', 'label' => 'A', 'min' => 3.5, 'max' => 4.0, 'symbol' => 'A', 'outcome' => 'pass', 'quality_points' => 4.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'pass', 'label' => 'Pass', 'min' => 2.0, 'max' => 3.49, 'symbol' => 'C', 'outcome' => 'pass', 'quality_points' => 2.0, 'color' => 'success', 'sort_order' => 1],
            ['id' => 'fail', 'label' => 'Fail', 'min' => 0.0, 'max' => 1.99, 'symbol' => 'F', 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 2],
        ],
    ];

    $service = new GradeEvaluationService;

    $top100 = $service->evaluate(100.0, $policy, ['is_transferee' => true]);
    $borderline60 = $service->evaluate(60.0, $policy, ['is_transferee' => true]);
    $fail30 = $service->evaluate(30.0, $policy, ['is_transferee' => true]);

    expect($top100['outcome'])->toBe('pass')
        ->and($top100['equivalent_point_grade'])->toBe(4.0)
        ->and($top100['quality_points'])->toBe(4.0)
        ->and($borderline60['outcome'])->toBe('pass')
        ->and($borderline60['equivalent_point_grade'])->toBe(2.0)
        ->and($borderline60['quality_points'])->toBe(2.0)
        ->and($fail30['outcome'])->toBe('fail')
        ->and($fail30['equivalent_point_grade'])->toBe(1.0)
        ->and($fail30['quality_points'])->toBe(0.0);
});
