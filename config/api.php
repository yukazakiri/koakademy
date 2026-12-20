<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('API_ENABLED', true),
    'version' => 'v1',
    'token_expiration' => (int) env('API_TOKEN_EXPIRATION', 43200),
    'rate_limit' => (int) env('API_RATE_LIMIT', 60),
    'admin_rate_limit' => (int) env('API_ADMIN_RATE_LIMIT', 300),
    'login_rate_limit' => (int) env('API_LOGIN_RATE_LIMIT', 5),
    'otp_rate_limit' => (int) env('API_OTP_RATE_LIMIT', 5),
    'default_per_page' => (int) env('API_DEFAULT_PER_PAGE', 20),
    'max_per_page' => (int) env('API_MAX_PER_PAGE', 100),
    'max_upload_kb' => (int) env('API_MAX_UPLOAD_KB', 51200),
    'abilities' => [
        'read' => 'mobile:read',
        'write' => 'mobile:write',
    ],
    'mcp' => [
        'enabled' => (bool) env('MCP_ENABLED', true),
        'modules_enabled' => (bool) env('MCP_MODULES_ENABLED', true),
        'excluded_modules' => ['StudentMedicalRecords'],
        'student_self_service_enabled' => (bool) env('MCP_STUDENT_SELF_SERVICE_ENABLED', false),
        'rate_limit' => (int) env('MCP_RATE_LIMIT', 30),
        'abilities' => [
            'read' => 'mcp:read',
            'write' => 'mcp:write',
            'student_action' => 'mcp:student-action',
        ],
    ],
];
