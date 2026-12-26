<?php

declare(strict_types=1);

use App\Http\Requests\StoreEnrollmentRegistrationRequest;
use App\Models\Course;
use App\Models\School;
use App\Services\IncomeBracketPolicyService;
use App\Services\StudentConfigurationService;
use App\Services\TenantContext;
use App\Settings\SiteSettings;
use App\Support\RegistrarStudentProfileWorkbook;
use Illuminate\Support\Facades\Validator;

it('supports two schools with different income bands, disabled collection, explicit PHP basis, and historical labels', function (): void {
    $policyService = app(IncomeBracketPolicyService::class);
    $defaults = StudentConfigurationService::defaults(legacy: true);
    app(StudentConfigurationService::class)->update($defaults);

    $schoolA = School::factory()->create(['name' => 'Euro University']);
    $schoolB = School::factory()->create(['name' => 'Disabled College']);
    $schoolC = School::factory()->create(['name' => 'PH Campus']);

    $policyService->updateForSchool($schoolA->id, [
        'enabled' => true,
        'preset' => IncomeBracketPolicyService::PRESET_CUSTOM,
        'version' => 'eu_v1',
        'currency' => 'EUR',
        'default_mode' => 'monthly',
        'modes' => [
            'monthly' => [
                'label' => 'Monthly Household Income',
                'brackets' => [
                    'under_2k' => ['label' => 'Under {symbol}2,000', 'min' => 0, 'max' => 1999],
                    '2k_to_5k' => ['label' => '{symbol}2,000 - {symbol}5,000', 'min' => 2000, 'max' => 5000],
                ],
            ],
        ],
    ]);

    $policyService->updateForSchool($schoolB->id, [
        'enabled' => false,
        'preset' => IncomeBracketPolicyService::PRESET_DISABLED,
        'version' => 'disabled_v1',
    ]);

    // Changing global currency to USD must NOT silently relabel PH standard PHP bands as $250,000
    $siteSettings = app(SiteSettings::class);
    $siteSettings->currency = 'USD';
    $siteSettings->save();

    $phModes = $policyService->modesForForm($schoolC->id);
    expect($phModes[0]['currency'])->toBe('PHP')
        ->and($phModes[0]['version'])->toBe('ph_standard_v1')
        ->and(collect($phModes)->firstWhere('value', 'annual')['brackets'][0]['label'])->toContain('₱');

    // School A uses custom EUR bands
    $euModes = $policyService->modesForForm($schoolA->id);
    expect($euModes)->toHaveCount(1)
        ->and($euModes[0]['currency'])->toBe('EUR')
        ->and($euModes[0]['brackets'][0]['label'])->toBe('Under €2,000');

    // School B disables collection
    expect($policyService->isEnabled($schoolB->id))->toBeFalse()
        ->and($policyService->modesForForm($schoolB->id))->toBe([]);

    // Historical label for retired PH key remains explicitly preserved under School A's custom policy
    expect($policyService->labelFor('below_250k', 'annual', $schoolA->id))->toBe('₱250,000 and below (PHP, historical)');

    // Workbook reflects School A custom options and omits choice list for School B (disabled)
    app(TenantContext::class)->setCurrentSchool($schoolA);
    $euFields = collect((new RegistrarStudentProfileWorkbook)->fields())->keyBy('key');
    expect($euFields['family_income_bracket']['options'] ?? [])->toBe([
        'under_2k' => 'Under €2,000',
        '2k_to_5k' => '€2,000 - €5,000',
    ]);

    app(TenantContext::class)->setCurrentSchool($schoolB);
    $disabledFields = collect((new RegistrarStudentProfileWorkbook)->fields())->keyBy('key');
    expect($disabledFields['family_income_bracket']['options'] ?? null)->toBeNull();

    // Validation uses School A's custom keys (rejects PH key) and allows empty on School B
    $courseA = Course::factory()->create(['school_id' => $schoolA->id, 'is_active' => true]);
    $courseB = Course::factory()->create(['school_id' => $schoolB->id, 'is_active' => true]);
    app(StudentConfigurationService::class)->update($defaults, $schoolA->id);
    app(StudentConfigurationService::class)->update($defaults, $schoolB->id);

    app(TenantContext::class)->reset();
    $reqA = StoreEnrollmentRegistrationRequest::create('/enrollment', 'POST', [
        'course_id' => $courseA->id,
        'student_type' => 'tesda',
        'income_bracket_mode' => 'monthly',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
    ]);
    expect(Validator::make($reqA->all(), $reqA->rules())->errors()->has('family_income_bracket'))->toBeTrue();

    app(TenantContext::class)->reset();
    $reqAValid = StoreEnrollmentRegistrationRequest::create('/enrollment', 'POST', [
        'course_id' => $courseA->id,
        'student_type' => 'tesda',
        'income_bracket_mode' => 'monthly',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'under_2k',
    ]);
    expect(Validator::make($reqAValid->all(), $reqAValid->rules())->errors()->has('family_income_bracket'))->toBeFalse();

    app(TenantContext::class)->reset();
    $reqB = StoreEnrollmentRegistrationRequest::create('/enrollment', 'POST', [
        'course_id' => $courseB->id,
        'student_type' => 'tesda',
        'use_same_parent_income' => true,
    ]);
    expect(Validator::make($reqB->all(), $reqB->rules())->errors()->has('family_income_bracket'))->toBeFalse();
});
