<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentTuition;
use App\Models\User;
use App\Notifications\StatementOfAccountAdjustedNotification;
use App\Services\GeneralSettingsService;
use App\Services\StatementOfAccountService;
use App\Settings\SiteSettings;
use App\Support\Currency;

it('normalizes and formats supported currencies with accurate symbols and minor units', function (): void {
    expect(Currency::codes())->toContain('PHP', 'USD', 'EUR', 'GBP', 'JPY', 'SGD', 'AUD', 'CAD')
        ->and(Currency::isSupported('usd'))->toBeTrue()
        ->and(Currency::isSupported('ZZZ'))->toBeFalse()
        ->and(Currency::symbol('PHP'))->toBe('₱')
        ->and(Currency::symbol('USD'))->toBe('$')
        ->and(Currency::symbol('EUR'))->toBe('€')
        ->and(Currency::symbol('JPY'))->toBe('¥')
        ->and(Currency::decimals('JPY'))->toBe(0)
        ->and(Currency::decimals('USD'))->toBe(2)
        ->and(Currency::format(1234.5, 'PHP'))->toBe('₱1,234.50')
        ->and(Currency::format(1234.5, 'USD'))->toBe('$1,234.50')
        ->and(Currency::format(1234.5, 'EUR'))->toBe('€1,234.50')
        ->and(Currency::format(1235, 'JPY'))->toBe('¥1,235')
        ->and(Currency::format(-50, 'USD'))->toBe('-$50.00');
});

it('rejects unsupported currency codes and keeps GeneralSetting and SiteSettings synchronized on brand update', function (): void {
    $school = School::factory()->create();
    $admin = User::factory()->create([
        'role' => UserRole::SuperAdmin,
        'school_id' => $school->id,
    ]);

    GeneralSetting::factory()->create([
        'currency' => 'PHP',
    ]);

    $this->actingAs($admin)
        ->from('/administrators/system-management/brand')
        ->put('/administrators/system-management/brand', [
            'currency' => 'ZZZ',
            'auth_layout' => 'split',
        ])
        ->assertSessionHasErrors('currency');

    $this->actingAs($admin)
        ->put('/administrators/system-management/brand', [
            'currency' => 'EUR',
            'auth_layout' => 'split',
        ])
        ->assertSessionHasNoErrors();

    app()->forgetInstance(SiteSettings::class);
    expect(app(SiteSettings::class)->getCurrency())->toBe('EUR')
        ->and(GeneralSetting::query()->first()?->currency)->toBe('EUR')
        ->and(app(GeneralSettingsService::class)->getCurrency())->toBe('EUR');
});

it('renders configured currency consistently across StudentTuition, notifications, emails, and PDFs without mutating historical snapshots', function (): void {
    $school = School::factory()->create(['name' => 'Global Campus']);
    $student = Student::factory()->create(['school_id' => $school->id]);
    $user = User::factory()->create(['school_id' => $school->id]);

    $siteSettings = app(SiteSettings::class);
    $siteSettings->currency = 'JPY';
    $siteSettings->save();
    app()->forgetInstance(SiteSettings::class);

    $enrollment = StudentEnrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
    ]);
    $tuition = StudentTuition::query()->create([
        'student_id' => $student->id,
        'enrollment_id' => $enrollment->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'academic_year' => 1,
        'total_tuition' => 50000,
        'overall_tuition' => 50000,
        'total_balance' => 50000,
        'downpayment' => 10000,
    ]);

    expect($tuition->formatted_total_balance)->toContain('¥')
        ->and($tuition->formatted_total_balance)->not->toContain('₱');

    $notification = new StatementOfAccountAdjustedNotification(
        studentId: $student->id,
        studentName: 'Test Student',
        schoolYear: '2025 - 2026',
        semester: 1,
        before: ['total_balance' => 50000],
        after: ['total_balance' => 40000],
        adjustmentNote: 'Paid deposit',
        changedByUserId: $user->id,
        changedByName: $user->name,
    );
    expect($notification->toArray($user)['message'])->toContain('¥40,000')
        ->and($notification->toArray($user)['message'])->not->toContain('₱');

    $markdown = app(Illuminate\Mail\Markdown::class);
    $statusEmailHtml = (string) $markdown->render('emails.enrollment.status_update', [
        'student' => $student,
        'student_name' => 'Test Student',
        'status' => 'For Cashier',
        'step_name' => 'Cashier Verification',
        'include_tuition' => true,
        'tuition' => $tuition,
        'subjects' => collect(),
        'status_description' => 'Ready for payment.',
        'portalUrl' => 'https://example.test/student',
    ]);
    expect($statusEmailHtml)->toContain('¥50,000')
        ->and($statusEmailHtml)->not->toContain('₱');

    $deptEmailHtml = (string) $markdown->render('emails.enrollment.verified_by_dept_head', [
        'student' => $student,
        'student_name' => 'Test Student',
        'intro' => 'Your subjects have been approved.',
        'tuition' => $tuition,
        'subjects' => collect(),
        'downpaymentDue' => 10000.0,
    ]);
    expect($deptEmailHtml)->toContain('¥50,000')
        ->and($deptEmailHtml)->toContain('¥10,000')
        ->and($deptEmailHtml)->not->toContain('₱');

    // Issue SOA snapshot while currency is JPY
    $soa = app(StatementOfAccountService::class)->issue($student, $user, '2025 - 2026', 1);
    expect($soa['issuance']->snapshot['currency_code'])->toBe('JPY')
        ->and($soa['issuance']->snapshot['currency_symbol'])->toBe('¥');

    $pdfHtml = view('pdf.student-soa', $soa['view_data'])->render();
    expect($pdfHtml)->toContain('¥50,000')
        ->and($pdfHtml)->not->toContain('¥50,000.00');

    // Changing configured currency later must NOT alter already-issued snapshot metadata
    $siteSettings = app(SiteSettings::class);
    $siteSettings->currency = 'USD';
    $siteSettings->save();
    app()->forgetInstance(SiteSettings::class);

    $issuanceFresh = $soa['issuance']->fresh();
    expect($issuanceFresh?->snapshot['currency_code'])->toBe('JPY')
        ->and($issuanceFresh?->snapshot['currency_symbol'])->toBe('¥');
});
