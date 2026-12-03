<?php

declare(strict_types=1);

use App\Services\GradingSystemService;

it('computes semester GWA as sum(grade * units) divided by total graded units on both percentage and point scales', function (): void {
    $service = app(GradingSystemService::class);

    // Percentage scale (0-100):
    // (90 * 3 + 85 * 5 + 95 * 2) / (3 + 5 + 2) = (270 + 425 + 190) / 10 = 885 / 10 = 88.50
    $percentConfig = GradingSystemService::defaults();
    $percentResult = $service->computeGwa([
        ['subject_id' => 1, 'code' => 'CS101', 'title' => 'Programming 1', 'units' => 3, 'grade' => 90, 'is_enrolled' => true],
        ['subject_id' => 2, 'code' => 'MATH101', 'title' => 'Calculus 1', 'units' => 5, 'grade' => 85, 'is_enrolled' => true],
        ['subject_id' => 3, 'code' => 'PE101', 'title' => 'Physical Education', 'units' => 2, 'grade' => 95, 'is_enrolled' => true],
    ], $percentConfig);

    expect($percentResult['gwa'])->toBe(88.5)
        ->and($percentResult['gwa_formatted'])->toBe('88.50')
        ->and($percentResult['graded_units'])->toBe(10)
        ->and($percentResult['total_units'])->toBe(10)
        ->and($percentResult['graded_count'])->toBe(3);

    // Point scale (1.00-5.00, lower is better):
    // (1.25 * 3 + 1.50 * 4 + 2.00 * 3) / (3 + 4 + 3) = (3.75 + 6.00 + 6.00) / 10 = 15.75 / 10 = 1.58
    $pointConfig = [
        ...GradingSystemService::defaults(),
        'numeric_min' => 1.0,
        'numeric_max' => 5.0,
        'direction' => 'lower_is_better',
        'decimal_places' => 2,
        'bands' => [
            ['id' => 'pass', 'label' => 'Passing', 'min' => 1.0, 'max' => 3.0, 'symbol' => null, 'outcome' => 'pass', 'quality_points' => null, 'color' => 'success', 'sort_order' => 0],
            ['id' => 'fail', 'label' => 'Failing', 'min' => 3.01, 'max' => 5.0, 'symbol' => null, 'outcome' => 'fail', 'quality_points' => null, 'color' => 'destructive', 'sort_order' => 1],
        ],
    ];
    $pointResult = $service->computeGwa([
        ['subject_id' => 11, 'code' => 'CS201', 'title' => 'Data Structures', 'units' => 3, 'grade' => 1.25, 'is_enrolled' => true],
        ['subject_id' => 12, 'code' => 'MATH201', 'title' => 'Discrete Math', 'units' => 4, 'grade' => 1.50, 'is_enrolled' => true],
        ['subject_id' => 13, 'code' => 'ENG201', 'title' => 'Technical Writing', 'units' => 3, 'grade' => 2.00, 'is_enrolled' => true],
    ], $pointConfig);

    expect($pointResult['gwa'])->toBe(1.58)
        ->and($pointResult['gwa_formatted'])->toBe('1.58')
        ->and($pointResult['graded_units'])->toBe(10);
});

it('excludes exempted keywords, excluded subject IDs, zero-unit subjects, and ungraded subjects from GWA', function (): void {
    $service = app(GradingSystemService::class);

    $config = [
        ...GradingSystemService::defaults(),
        'excluded_keywords' => ['NSTP', 'OJT'],
        'excluded_subject_ids' => [99],
        'exclude_zero_unit_subjects' => true,
    ];

    // Only CS101 (90 * 3 = 270) and IT102 (84 * 3 = 252) count: (270 + 252) / 6 = 87.00
    $result = $service->computeGwa([
        ['subject_id' => 1, 'code' => 'CS101', 'title' => 'Intro to CS', 'units' => 3, 'grade' => 90, 'is_enrolled' => true],
        ['subject_id' => 2, 'code' => 'IT102', 'title' => 'Databases', 'units' => 3, 'grade' => 84, 'is_enrolled' => true],
        ['subject_id' => 3, 'code' => 'NSTP1', 'title' => 'Civic Welfare Training', 'units' => 3, 'grade' => 100, 'is_enrolled' => true],
        ['subject_id' => 99, 'code' => 'SEM101', 'title' => 'Excluded By ID', 'units' => 3, 'grade' => 70, 'is_enrolled' => true],
        ['subject_id' => 5, 'code' => 'GUID0', 'title' => 'Zero Unit Seminar', 'units' => 0, 'grade' => 100, 'is_enrolled' => true],
        ['subject_id' => 6, 'code' => 'IT103', 'title' => 'Pending Grade Subject', 'units' => 3, 'grade' => null, 'is_enrolled' => true],
    ], $config);

    expect($result['gwa'])->toBe(87.0)
        ->and($result['gwa_formatted'])->toBe('87.00')
        ->and($result['graded_units'])->toBe(6)
        ->and($result['graded_count'])->toBe(2)
        ->and($result['excluded_count'])->toBe(3);

    // Even when exclude_zero_unit_subjects is false, a 0-unit subject must NOT be coerced to 1 unit!
    $keepZeroConfig = [
        ...GradingSystemService::defaults(),
        'exclude_zero_unit_subjects' => false,
    ];
    $zeroWeightResult = $service->computeGwa([
        ['subject_id' => 1, 'code' => 'CS101', 'title' => 'Intro to CS', 'units' => 3, 'grade' => 90, 'is_enrolled' => true],
        ['subject_id' => 5, 'code' => 'GUID0', 'title' => 'Zero Unit Seminar', 'units' => 0, 'grade' => 50, 'is_enrolled' => true],
    ], $keepZeroConfig);

    expect($zeroWeightResult['gwa'])->toBe(90.0)
        ->and($zeroWeightResult['graded_units'])->toBe(3);
});

it('respects include_failed_in_gwa, dropped/zero_is_dropped, and transferee grade conversion', function (): void {
    $service = app(GradingSystemService::class);

    $excludeFailedConfig = [
        ...GradingSystemService::defaults(),
        'include_failed_in_gwa' => false,
        'zero_is_dropped' => true,
    ];

    $result = $service->computeGwa([
        ['subject_id' => 1, 'code' => 'CS101', 'title' => 'Intro', 'units' => 3, 'grade' => 92, 'is_enrolled' => true],
        ['subject_id' => 2, 'code' => 'MATH101', 'title' => 'Failed Subj', 'units' => 3, 'grade' => 65, 'is_enrolled' => true],
        ['subject_id' => 3, 'code' => 'ENG101', 'title' => 'Dropped Zero', 'units' => 3, 'grade' => 0, 'is_enrolled' => true],
    ], $excludeFailedConfig);

    expect($result['gwa'])->toBe(92.0)
        ->and($result['graded_units'])->toBe(3)
        ->and($result['graded_count'])->toBe(1);

    // Include failed grades (default): (92 * 3 + 65 * 3) / 6 = 78.50 (zero still dropped)
    $includeFailedConfig = [
        ...GradingSystemService::defaults(),
        'include_failed_in_gwa' => true,
        'zero_is_dropped' => true,
    ];
    $withFailed = $service->computeGwa([
        ['subject_id' => 1, 'code' => 'CS101', 'title' => 'Intro', 'units' => 3, 'grade' => 92, 'is_enrolled' => true],
        ['subject_id' => 2, 'code' => 'MATH101', 'title' => 'Failed Subj', 'units' => 3, 'grade' => 65, 'is_enrolled' => true],
        ['subject_id' => 3, 'code' => 'ENG101', 'title' => 'Dropped Zero', 'units' => 3, 'grade' => 0, 'is_enrolled' => true],
    ], $includeFailedConfig);

    expect($withFailed['gwa'])->toBe(78.5)
        ->and($withFailed['graded_units'])->toBe(6);
});
