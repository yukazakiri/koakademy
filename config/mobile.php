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
        'official_sha256' => (string) env(
            'MOBILE_OFFICIAL_ANDROID_SHA256',
            '5A:55:5B:44:80:07:3A:4E:68:89:03:8D:D5:FC:85:98:1A:27:0D:E1:6A:C4:46:C0:4F:12:FA:BB:96:F8:3B:84',
        ),
        'white_label_package' => (string) env('MOBILE_WHITE_LABEL_PACKAGE', ''),
        'white_label_sha256' => (string) env('MOBILE_WHITE_LABEL_SHA256', ''),
    ],
    'fcm' => [
        'enabled' => filter_var(env('FCM_ENABLED', false), FILTER_VALIDATE_BOOL),
        'project_id' => (string) env('FCM_PROJECT_ID', ''),
        'service_account_path' => (string) env('FCM_SERVICE_ACCOUNT_PATH', ''),
        'service_account_json' => (string) env('FCM_SERVICE_ACCOUNT_JSON', ''),
        'daily_briefing_hour' => (int) env('MOBILE_CLASS_REMINDER_MORNING_HOUR', 7),
        'default_lead_minutes' => (int) env('MOBILE_CLASS_REMINDER_LEAD_MINUTES', 15),
    ],
];
