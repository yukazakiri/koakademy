<?php

declare(strict_types=1);

use App\Settings\SiteSettings;

it('returns an empty assetlinks manifest when no android certificate fingerprints are configured', function (): void {
    config([
        'mobile.android.official_package' => 'com.example.myapplication',
        'mobile.android.official_sha256' => '',
        'mobile.android.white_label_package' => '',
        'mobile.android.white_label_sha256' => '',
    ]);

    $response = $this->get('/.well-known/assetlinks.json');

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertExactJson([]);
});

it('returns official and white-label android app link and passkey statements when fingerprints are configured', function (): void {
    $officialFp = 'aa:bb:cc:dd:ee:ff:00:11:22:33:44:55:66:77:88:99:aa:bb:cc:dd:ee:ff:00:11:22:33:44:55:66:77:88:99';
    $whiteLabelFp = '11:22:33:44:55:66:77:88:99:00:aa:bb:cc:dd:ee:ff:11:22:33:44:55:66:77:88:99:00:aa:bb:cc:dd:ee:ff';

    config([
        'mobile.android.official_package' => 'com.example.myapplication',
        'mobile.android.official_sha256' => $officialFp,
        'mobile.android.white_label_package' => 'edu.stjude.mobile',
        'mobile.android.white_label_sha256' => $whiteLabelFp,
    ]);

    $response = $this->get('/.well-known/assetlinks.json');

    $response->assertOk()
        ->assertJson([
            [
                'relation' => [
                    'delegate_permission/common.handle_all_urls',
                    'delegate_permission/common.get_login_creds',
                ],
                'target' => [
                    'namespace' => 'android_app',
                    'package_name' => 'com.example.myapplication',
                    'sha256_cert_fingerprints' => [mb_strtoupper($officialFp)],
                ],
            ],
            [
                'relation' => [
                    'delegate_permission/common.handle_all_urls',
                    'delegate_permission/common.get_login_creds',
                ],
                'target' => [
                    'namespace' => 'android_app',
                    'package_name' => 'edu.stjude.mobile',
                    'sha256_cert_fingerprints' => [mb_strtoupper($whiteLabelFp)],
                ],
            ],
        ]);
});

it('renders the mobile connect page with a scannable qr code and koakademy deep link', function (): void {
    $siteSettings = app(SiteSettings::class);
    $siteSettings->portal_name = 'St. Jude College';
    $siteSettings->theme_color = '#1B6B4A';
    $siteSettings->save();

    $response = $this->get('/mobile/connect');

    $response->assertOk()
        ->assertSee('St. Jude College')
        ->assertSee('koakademy://connect?server=', false)
        ->assertSee('data:image/png;base64,', false);
});
