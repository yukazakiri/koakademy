<?php

declare(strict_types=1);

return [
    'min_version' => (string) env('MOBILE_MIN_VERSION', '1.0.0'),
    'email_otp_enabled' => (bool) env('MOBILE_EMAIL_OTP_ENABLED', true),
    'passkeys_enabled' => env('MOBILE_PASSKEYS_ENABLED') !== null
        ? filter_var(env('MOBILE_PASSKEYS_ENABLED'), FILTER_VALIDATE_BOOL)
        : null,
    'android' => [
        'official_package' => (string) env('MOBILE_OFFICIAL_ANDROID_PACKAGE', 'com.koamishin.koakademy'),
        'official_sha256' => (string) env('MOBILE_OFFICIAL_ANDROID_SHA256', ''),
        'white_label_package' => (string) env('MOBILE_WHITE_LABEL_PACKAGE', ''),
        'white_label_sha256' => (string) env('MOBILE_WHITE_LABEL_SHA256', ''),
    ],
];
