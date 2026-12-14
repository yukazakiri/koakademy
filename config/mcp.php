<?php

declare(strict_types=1);

$configuredDomains = array_values(array_filter(array_map(
    static fn (string $domain): string => mb_trim($domain),
    explode(',', (string) env('MCP_REDIRECT_DOMAINS', '')),
)));

return [
    // Permit known trusted MCP client hosts and native loopback callbacks by default.
    // Set MCP_REDIRECT_DOMAINS='*' only if you explicitly want to allow arbitrary HTTPS hosts.
    // Non-loopback plain HTTP is always rejected by McpOAuthRegisterController.
    'redirect_domains' => $configuredDomains !== [] ? $configuredDomains : [
        'http://localhost',
        'http://127.0.0.1',
        'http://[::1]',
        'https://claude.ai',
        'https://chatgpt.com',
        'https://chat.openai.com',
        'https://vscode.dev',
        'https://insiders.vscode.dev',
        'https://cursor.sh',
    ],
    'custom_schemes' => ['cursor', 'vscode', 'claude'],
];
