<?php

declare(strict_types=1);

use App\Enums\CurriculumFramework;
use App\Models\GeneralSetting;
use App\Services\SetupExecutionService;

it('derives curriculum year from submitted dates after 2027 without falling back to 2026-2027 for MATATAG', function (): void {
    $service = app(SetupExecutionService::class);

    $service->execute([
        'admin_name' => 'Future Admin',
        'admin_email' => 'future-admin@example.edu',
        'admin_password' => 'SecurePass123!',
        'school_name' => 'Future Academy',
        'school_code' => 'FUT2028',
        'country_code' => 'PH',
        'school_level' => App\Enums\SchoolLevel::JuniorHigh->value,
        'curriculum_framework' => CurriculumFramework::DepedMatatag->value,
        'school_starting_date' => '2028-08-15',
        'school_ending_date' => '2029-05-30',
        'semester' => 1,
        'curriculum_year' => '',
        'currency' => 'PHP',
    ]);

    expect(GeneralSetting::query()->first()?->curriculum_year)->toBe('2028-2029');
});

it('preserves an explicitly selected historical or custom curriculum year', function (): void {
    $service = app(SetupExecutionService::class);

    $service->execute([
        'admin_name' => 'Archive Admin',
        'admin_email' => 'archive-admin@example.edu',
        'admin_password' => 'SecurePass123!',
        'school_name' => 'Archive College',
        'school_code' => 'ARC2022',
        'country_code' => 'US',
        'school_level' => 'higher_education',
        'school_starting_date' => '2022-09-01',
        'school_ending_date' => '2023-06-15',
        'semester' => 1,
        'curriculum_year' => '2022-2023',
        'currency' => 'USD',
    ]);

    expect(GeneralSetting::query()->first()?->curriculum_year)->toBe('2022-2023');
});
