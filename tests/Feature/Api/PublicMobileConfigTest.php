<?php

declare(strict_types=1);

use App\Models\GeneralSetting;
use App\Settings\SiteSettings;

it('returns the public mobile bootstrap manifest with branding and capabilities', function (): void {
    $siteSettings = app(SiteSettings::class);
    $siteSettings->portal_name = 'St. Jude College';
    $siteSettings->app_short_name = 'SJC';
    $siteSettings->theme_color = '#1B6B4A';
    $siteSettings->logo = '/images/stjude-logo.png';
    $siteSettings->support_email = 'registrar@stjude.edu.ph';
    $siteSettings->support_phone = '+63284440100';
    $siteSettings->currency = 'PHP';
    $siteSettings->save();

    $general = GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'St. Jude College',
    ]);
    $general->update([
        'library_module_enabled' => true,
        'enable_clearance_check' => true,
        'online_enrollment_enabled' => true,
        'enable_qr_codes' => true,
    ]);

    config([
        'app.version' => '1.29.0',
        'mobile.min_version' => '1.0.0',
        'mobile.email_otp_enabled' => true,
        'mobile.passkeys_enabled' => false,
        'passkeys.relying_party_id' => 'portal.stjude.edu.ph',
    ]);

    $response = $this->getJson('/api/v1/public/mobile-config');

    $response->assertOk()
        ->assertJson([
            'api_version' => 1,
            'server_version' => '1.29.0',
            'min_mobile_version' => '1.0.0',
            'institution' => [
                'name' => 'St. Jude College',
                'short_name' => 'SJC',
                'primary_color' => '#1B6B4A',
                'support_email' => 'registrar@stjude.edu.ph',
                'support_phone' => '+63284440100',
                'currency' => 'PHP',
            ],
        ]);

    $payload = $response->json();

    expect($payload['institution']['logo_url'])
        ->toStartWith('http')
        ->toEndWith('/images/stjude-logo.png')
        ->and($payload['capabilities'])->toContain(
            'auth.sanctum',
            'auth.email_otp',
            'student.schedule',
            'student.grades',
            'student.finance',
            'faculty.attendance',
            'faculty.grading',
            'module.announcements',
            'module.library',
            'module.clearance',
            'module.enrollment',
            'module.qr',
        )
        ->not->toContain('auth.passkeys');
});

it('advertises native passkeys when the mobile passkey setting is enabled', function (): void {
    config(['mobile.passkeys_enabled' => true]);

    $response = $this->getJson('/api/v1/public/mobile-config')->assertOk();

    expect($response->json('capabilities'))->toContain('auth.passkeys');
});

it('omits disabled and incompatible modules from the mobile capabilities list', function (): void {
    $general = GeneralSetting::firstOrCreateGlobal([
        'site_name' => 'KoAkademy',
    ]);
    $general->update([
        'library_module_enabled' => false,
        'enable_clearance_check' => false,
        'online_enrollment_enabled' => false,
        'enable_qr_codes' => false,
    ]);

    config([
        'mobile.email_otp_enabled' => false,
        'app.version' => '1.25.0',
    ]);

    $response = $this->getJson('/api/v1/public/mobile-config');

    $response->assertOk();

    $capabilities = $response->json('capabilities');

    expect($capabilities)
        ->toContain('auth.sanctum', 'student.schedule', 'student.grades')
        ->not->toContain(
            'auth.email_otp',
            'module.announcements',
            'module.library',
            'module.clearance',
            'module.enrollment',
            'module.qr',
        );
});

it('returns not found for mobile config when the api is disabled', function (): void {
    config(['api.enabled' => false]);

    $this->getJson('/api/v1/public/mobile-config')->assertNotFound();
});
