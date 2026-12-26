<?php

declare(strict_types=1);

use App\Support\RegistrarStudentProfileWorkbook;

it('preserves free-text nationality and religion values while still normalizing presets and enforcing max length', function (): void {
    $workbook = app(RegistrarStudentProfileWorkbook::class);

    // Non-listed free-text values accepted verbatim
    expect($workbook->normalizeInput('nationality', 'Kenyan'))->toBe(['Kenyan', null])
        ->and($workbook->normalizeInput('religion', 'Sikh'))->toBe(['Sikh', null]);

    // Preset choices still normalize canonically
    expect($workbook->normalizeInput('nationality', 'filipino'))->toBe(['Filipino', null])
        ->and($workbook->normalizeInput('religion', 'roman catholic'))->toBe(['Roman Catholic', null]);

    // Excessively long custom values rejected
    [$tooLong, $error] = $workbook->normalizeInput('nationality', str_repeat('a', 101));
    expect($tooLong)->toBeNull()
        ->and($error)->toContain('100 characters');

    // Closed choice fields (e.g. civil_status) still reject unsupported values
    [$badCivil, $civilError] = $workbook->normalizeInput('civil_status', 'NotAStatus');
    expect($badCivil)->toBeNull()
        ->and($civilError)->toContain('unsupported value');
});
