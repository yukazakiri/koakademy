<?php

declare(strict_types=1);

use App\Services\GradeEvaluationService;
use App\Services\GradingSystemService;

it('calculates the default prelim midterm final weighting', function (): void {
    $policy = GradingSystemService::defaults();
    $result = app(GradeEvaluationService::class)->calculate([
        'prelim' => 80,
        'midterm' => 90,
        'final' => 100,
    ], $policy);

    expect($result['numeric_grade'])->toBe(91.0)
        ->and($result['outcome'])->toBe('pass')
        ->and($result['components'])->toBe([
            'prelim' => 80.0,
            'midterm' => 90.0,
            'final' => 100.0,
        ]);
});

it('evaluates a lower-is-better international numeric scale', function (): void {
    $policy = [
        ...GradingSystemService::defaults(),
        'numeric_min' => 1,
        'numeric_max' => 5,
        'direction' => 'lower_is_better',
        'bands' => [
            ['id' => 'pass', 'label' => 'Pass', 'min' => 1, 'max' => 3, 'symbol' => null, 'outcome' => 'pass', 'quality_points' => 2, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Fail', 'min' => 3.0001, 'max' => 5, 'symbol' => null, 'outcome' => 'fail', 'quality_points' => 0, 'color' => 'destructive', 'sort_order' => 1],
        ],
    ];

    $service = app(GradeEvaluationService::class);

    expect($service->evaluate(2.5, $policy)['outcome'])->toBe('pass')
        ->and($service->evaluate(4.0, $policy)['outcome'])->toBe('fail');
});

it('evaluates symbolic grades without a country-specific numeric threshold', function (): void {
    $policy = [
        ...GradingSystemService::defaults(),
        'input_type' => 'symbol',
        'bands' => [
            ['id' => 'distinction', 'label' => 'Distinction', 'min' => null, 'max' => null, 'symbol' => 'D', 'outcome' => 'pass', 'quality_points' => 4, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'refer', 'label' => 'Refer', 'min' => null, 'max' => null, 'symbol' => 'R', 'outcome' => 'fail', 'quality_points' => 0, 'color' => 'destructive', 'sort_order' => 1],
        ],
    ];

    $service = app(GradeEvaluationService::class);

    expect($service->evaluate('d', $policy))->toMatchArray([
        'symbol' => 'D',
        'outcome' => 'pass',
        'quality_points' => 4.0,
    ])
        ->and($service->evaluate('R', $policy)['outcome'])->toBe('fail');
});

it('treats a numeric grade of zero as dropped when zero_is_dropped is enabled', function (): void {
    $policy = [...GradingSystemService::defaults(), 'zero_is_dropped' => true];
    $service = app(GradeEvaluationService::class);

    $result = $service->evaluate(0, $policy);
    expect($result['outcome'])->toBe('withdrawn')
        ->and($result['numeric_grade'])->toBe(0.0)
        ->and($result['symbol'])->toBe('DROPPED');
});

it('treats a numeric grade of zero as failing when zero_is_dropped is disabled', function (): void {
    $policy = [...GradingSystemService::defaults(), 'zero_is_dropped' => false];
    $service = app(GradeEvaluationService::class);

    $result = $service->evaluate(0.0, $policy);
    expect($result['outcome'])->toBe('fail')
        ->and($result['numeric_grade'])->toBe(0.0);
});

it('treats string DRP and DROPPED as dropped', function (): void {
    $policy = GradingSystemService::defaults();
    $service = app(GradeEvaluationService::class);

    expect($service->evaluate('DRP', $policy)['outcome'])->toBe('withdrawn')
        ->and($service->evaluate('DRP', $policy)['symbol'])->toBe('DROPPED')
        ->and($service->evaluate('DROPPED', $policy)['outcome'])->toBe('withdrawn')
        ->and($service->evaluate('DROP', $policy)['outcome'])->toBe('withdrawn');
});

it('treats string W and WITHDRAWN as withdrawn', function (): void {
    $policy = GradingSystemService::defaults();
    $service = app(GradeEvaluationService::class);

    expect($service->evaluate('W', $policy)['outcome'])->toBe('withdrawn')
        ->and($service->evaluate('WITHDRAWN', $policy)['outcome'])->toBe('withdrawn');
});

it('preserves all component scores in calculate even if an earlier required component is missing', function (): void {
    $policy = GradingSystemService::defaults();
    $service = app(GradeEvaluationService::class);

    $scores = [
        'prelim' => null,
        'midterm' => 85.0,
        'final' => 90.0,
    ];

    $result = $service->calculate($scores, $policy);
    expect($result['outcome'])->toBe('incomplete')
        ->and($result['components'])->toMatchArray([
            'prelim' => null,
            'midterm' => 85.0,
            'final' => 90.0,
        ]);
});

it('returns incomplete and null numeric grade when every optional component is null', function (): void {
    $policy = [
        ...GradingSystemService::defaults(),
        'components' => [
            ['id' => 'prelim', 'key' => 'prelim', 'label' => 'Prelim', 'weight' => 50, 'required' => false, 'sort_order' => 0],
            ['id' => 'final', 'key' => 'final', 'label' => 'Final', 'weight' => 50, 'required' => false, 'sort_order' => 1],
        ],
    ];

    $result = app(GradeEvaluationService::class)->calculate([
        'prelim' => null,
        'final' => null,
    ], $policy);

    expect($result['numeric_grade'])->toBeNull()
        ->and($result['symbol'])->toBeNull()
        ->and($result['outcome'])->toBe('incomplete')
        ->and($result['quality_points'])->toBeNull()
        ->and($result['components'])->toBe([
            'prelim' => null,
            'final' => null,
        ]);
});

it('recognizes transferee decimal point grades in an institutional percentage policy only when transferee context is present', function (): void {
    $policy = [
        ...GradingSystemService::defaults(),
        'numeric_min' => 0,
        'numeric_max' => 100,
        'transferee_scale_enabled' => true,
        'transferee_point_scale_min' => 1.0,
        'transferee_point_scale_max' => 5.0,
        'transferee_point_passing_grade' => 3.0,
        'transferee_point_direction' => 'lower_is_better',
        'transferee_conversion_method' => 'formula',
        'bands' => [
            ['id' => 'pass', 'label' => 'Passing', 'min' => 75, 'max' => 100, 'symbol' => null, 'outcome' => 'pass', 'quality_points' => 4.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Failing', 'min' => 0, 'max' => 74.9999, 'symbol' => null, 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 1],
        ],
    ];

    $service = app(GradeEvaluationService::class);

    // Without transferee context (e.g. internal class average 2%), it evaluates against primary scale (failing)
    $internalRes = $service->evaluate(2.0, $policy);
    expect($internalRes['outcome'])->toBe('fail')
        ->and($internalRes['quality_points'])->toBe(0.0)
        ->and($internalRes['numeric_grade'])->toBe(2.0);

    // With transferee context: 1.50 in a 1.0-5.0 lower-is-better scale is a high pass
    $res15 = $service->evaluate(1.5, $policy, ['is_transferee' => true]);
    expect($res15['outcome'])->toBe('pass')
        ->and($res15['numeric_grade'])->toBe(1.5)
        ->and($res15['quality_points'])->toBe(4.0) // Matches Passing band's configured quality points (GPA), NOT 93.75
        ->and($res15['equivalent_percentage'])->toBe(93.75);

    // 3.0 is exact passing threshold -> 75%
    $res30 = $service->evaluate(3.0, $policy, ['classification' => 'credited']);
    expect($res30['outcome'])->toBe('pass')
        ->and($res30['quality_points'])->toBe(4.0)
        ->and($res30['equivalent_percentage'])->toBe(75.0);

    // 5.0 is failing
    $res50 = $service->evaluate(5.0, $policy, ['classification' => 'non_credited']);
    expect($res50['outcome'])->toBe('fail')
        ->and($res50['quality_points'])->toBe(0.0)
        ->and($res50['equivalent_percentage'])->toBeLessThan(75.0);
});

it('detects transferee alternate scale before primary-scale rounding', function (): void {
    $policy = [
        ...GradingSystemService::defaults(),
        'numeric_min' => 0,
        'numeric_max' => 100,
        'decimal_places' => 0, // Zero decimal places configured in primary policy
        'transferee_scale_enabled' => true,
        'transferee_point_scale_min' => 1.0,
        'transferee_point_scale_max' => 5.0,
        'transferee_point_passing_grade' => 3.0,
        'transferee_point_direction' => 'lower_is_better',
        'transferee_conversion_method' => 'formula',
    ];

    $service = app(GradeEvaluationService::class);

    // 1.50 should NOT be pre-rounded to 2.0
    $res = $service->evaluate(1.50, $policy, ['is_transferee' => true]);
    expect($res['outcome'])->toBe('pass')
        ->and($res['numeric_grade'])->toBe(1.50)
        ->and($res['equivalent_percentage'])->toBe(93.75);

    // 3.1 should NOT be pre-rounded to 3.0 (which would falsely pass)
    $res31 = $service->evaluate(3.1, $policy, ['is_transferee' => true]);
    expect($res31['outcome'])->toBe('fail')
        ->and($res31['numeric_grade'])->toBe(3.1);
});

it('supports higher-is-better transferee point scales in formula and table modes', function (): void {
    $policy = [
        ...GradingSystemService::defaults(),
        'numeric_min' => 0,
        'numeric_max' => 100,
        'transferee_scale_enabled' => true,
        'transferee_point_scale_min' => 1.0,
        'transferee_point_scale_max' => 5.0,
        'transferee_point_passing_grade' => 3.0,
        'transferee_point_direction' => 'higher_is_better',
        'transferee_conversion_method' => 'formula',
    ];

    $service = app(GradeEvaluationService::class);

    // 5.0 is highest pass -> 100%
    $res5 = $service->evaluate(5.0, $policy, ['is_transferee' => true]);
    expect($res5['outcome'])->toBe('pass')
        ->and($res5['equivalent_percentage'])->toBe(100.0);

    // 3.0 is passing threshold -> 75%
    $res3 = $service->evaluate(3.0, $policy, ['is_transferee' => true]);
    expect($res3['outcome'])->toBe('pass')
        ->and($res3['equivalent_percentage'])->toBe(75.0);

    // 2.0 is failing (< 3.0)
    $res2 = $service->evaluate(2.0, $policy, ['is_transferee' => true]);
    expect($res2['outcome'])->toBe('fail')
        ->and($res2['equivalent_percentage'])->toBeLessThan(75.0);
});

it('supports CHED table conversion for transferee decimal grades', function (): void {
    $policy = [
        ...GradingSystemService::defaults(),
        'numeric_min' => 70,
        'numeric_max' => 100,
        'transferee_scale_enabled' => true,
        'transferee_conversion_method' => 'table',
    ];

    $service = app(GradeEvaluationService::class);

    expect($service->evaluate(1.0, $policy, ['is_transferee' => true])['equivalent_percentage'])->toBe(99.0)
        ->and($service->evaluate(1.25, $policy, ['is_transferee' => true])['equivalent_percentage'])->toBe(96.0)
        ->and($service->evaluate(1.5, $policy, ['is_transferee' => true])['equivalent_percentage'])->toBe(93.0)
        ->and($service->evaluate(2.0, $policy, ['is_transferee' => true])['equivalent_percentage'])->toBe(87.0)
        ->and($service->evaluate(3.0, $policy, ['is_transferee' => true])['equivalent_percentage'])->toBe(75.0);
});

it('re-normalizes weights when optional components are left blank', function (): void {
    $policy = [
        ...GradingSystemService::defaults(),
        'decimal_places' => 2,
        'components' => [
            ['id' => 'prelim', 'key' => 'prelim', 'label' => 'Prelim', 'weight' => 30, 'required' => true, 'sort_order' => 0],
            ['id' => 'midterm', 'key' => 'midterm', 'label' => 'Midterm', 'weight' => 30, 'required' => true, 'sort_order' => 1],
            ['id' => 'project', 'key' => 'project', 'label' => 'Optional Project', 'weight' => 40, 'required' => false, 'sort_order' => 2],
        ],
    ];

    // (80 * 0.30 + 90 * 0.30) / 0.60 = 51 / 0.60 = 85.0
    $result = app(GradeEvaluationService::class)->calculate([
        'prelim' => 80,
        'midterm' => 90,
        'project' => null,
    ], $policy);

    expect($result['numeric_grade'])->toBe(85.0)
        ->and($result['outcome'])->toBe('pass')
        ->and($result['components'])->toBe([
            'prelim' => 80.0,
            'midterm' => 90.0,
            'project' => null,
        ]);
});

it('returns incomplete and null when only a zero-weight optional component is entered', function (): void {
    $policy = [
        ...GradingSystemService::defaults(),
        'components' => [
            ['id' => 'bonus', 'key' => 'bonus', 'label' => 'Bonus', 'weight' => 0, 'required' => false, 'sort_order' => 0],
            ['id' => 'final', 'key' => 'final', 'label' => 'Final', 'weight' => 100, 'required' => false, 'sort_order' => 1],
        ],
    ];

    $result = app(GradeEvaluationService::class)->calculate([
        'bonus' => 95,
        'final' => null,
    ], $policy);

    expect($result['numeric_grade'])->toBeNull()
        ->and($result['outcome'])->toBe('incomplete')
        ->and($result['symbol'])->toBeNull();
});

it('preserves 3 and 4 decimal places when configured on the grading policy', function (): void {
    $service = app(GradeEvaluationService::class);

    $policy3 = [
        ...GradingSystemService::defaults(),
        'numeric_min' => 1.0,
        'numeric_max' => 5.0,
        'direction' => 'lower_is_better',
        'decimal_places' => 3,
        'bands' => [
            ['id' => 'pass', 'label' => 'Pass', 'min' => 1.0, 'max' => 3.0, 'symbol' => null, 'outcome' => 'pass', 'quality_points' => 3.0, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Fail', 'min' => 3.0001, 'max' => 5.0, 'symbol' => null, 'outcome' => 'fail', 'quality_points' => 0.0, 'color' => 'destructive', 'sort_order' => 1],
        ],
        'components' => [
            ['id' => 'prelim', 'key' => 'prelim', 'label' => 'Prelim', 'weight' => 30, 'required' => true, 'sort_order' => 0],
            ['id' => 'midterm', 'key' => 'midterm', 'label' => 'Midterm', 'weight' => 30, 'required' => true, 'sort_order' => 1],
            ['id' => 'final', 'key' => 'final', 'label' => 'Final', 'weight' => 40, 'required' => false, 'sort_order' => 2],
        ],
    ];

    // (1.255 * 0.3 + 1.505 * 0.3) / 0.6 = 1.38; test 3-decimal value directly & via calc
    $eval3 = $service->evaluate(1.7554, $policy3);
    expect($eval3['numeric_grade'])->toBe(1.755)
        ->and($eval3['outcome'])->toBe('pass');

    $calc3 = $service->calculate(['prelim' => 1.123, 'midterm' => 1.456, 'final' => 1.789], $policy3);
    // 1.123*0.3 + 1.456*0.3 + 1.789*0.4 = 0.3369 + 0.4368 + 0.7156 = 1.4893 -> 1.489
    expect($calc3['numeric_grade'])->toBe(1.489);

    $policy4 = [
        ...$policy3,
        'decimal_places' => 4,
    ];
    $eval4 = $service->evaluate(1.75254, $policy4);
    expect($eval4['numeric_grade'])->toBe(1.7525);

    $calc4 = $service->calculate(['prelim' => 1.123, 'midterm' => 1.456, 'final' => 1.789], $policy4);
    expect($calc4['numeric_grade'])->toBe(1.4893);
});
