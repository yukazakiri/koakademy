<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Public module registry
    |--------------------------------------------------------------------------
    |
    | Marketplace registry access is enabled by default (MODULE_MARKETPLACE_ENABLED=true)
    | and verifies Ed25519 signatures against the configured trust root before
    | exposing catalog metadata. Composer and the application image remain the
    | sole code delivery boundary.
    |
    */
    'enabled' => (bool) env('MODULE_MARKETPLACE_ENABLED', true),
    'registry_url' => env('MODULE_REGISTRY_URL', 'https://yukazakiri.github.io/koakademy-modules/registry.json'),
    'cache_ttl' => (int) env('MODULE_REGISTRY_CACHE_TTL', 3600),
    'require_signature' => (bool) env('MODULE_REGISTRY_REQUIRE_SIGNATURE', true),
    'public_key' => env('MODULE_REGISTRY_PUBLIC_KEY', 'iM9NHKLtskyFT6idp3RWkAUoBOmFKyTBcAq7lHkgKCc'),
    'public_key_file' => env('MODULE_REGISTRY_PUBLIC_KEY_FILE'),

    /*
    |--------------------------------------------------------------------------
    | Optional Platform Redeploy Webhook (Dokploy, Coolify, Portainer, etc.)
    |--------------------------------------------------------------------------
    |
    | Operators running self-hosted Docker stacks can provide an HTTPS deploy
    | webhook URL so super administrators can trigger an image pull & redeploy
    | directly from the Extensions & Licenses screen without SSH access.
    |
    */
    'deploy_webhook_url' => env('MODULE_DEPLOY_WEBHOOK_URL'),
    'deploy_webhook_token' => env('MODULE_DEPLOY_WEBHOOK_TOKEN'),
    'deploy_webhook_method' => mb_strtoupper((string) env('MODULE_DEPLOY_WEBHOOK_METHOD', 'POST')),

    /*
    |--------------------------------------------------------------------------
    | Signed Runtime Extension Installer
    |--------------------------------------------------------------------------
    |
    | Allows super administrators to install, update, roll back, and uninstall
    | Ed25519 + SHA-256 verified extension archives directly into persistent
    | storage/app/extensions without SSH, Composer CLI, or image rebuilds.
    | Operators running strict immutable/GitOps images can set
    | MODULE_RUNTIME_INSTALL_ENABLED=false.
    |
    */
    'runtime_install' => [
        'enabled' => (bool) env('MODULE_RUNTIME_INSTALL_ENABLED', true),
        'path' => env('MODULE_RUNTIME_EXTENSIONS_PATH', storage_path('app/extensions')),
        'max_archive_bytes' => (int) env('MODULE_RUNTIME_MAX_ARCHIVE_BYTES', 25 * 1024 * 1024),
        'max_extracted_bytes' => (int) env('MODULE_RUNTIME_MAX_EXTRACTED_BYTES', 64 * 1024 * 1024),
        'max_entries' => (int) env('MODULE_RUNTIME_MAX_ENTRIES', 4000),
        'auto_reload_octane' => (bool) env('MODULE_RUNTIME_AUTO_RELOAD_OCTANE', true),
        'allowed_download_hosts' => array_values(array_filter(array_map(
            static fn (string $host): string => mb_strtolower(mb_trim($host)),
            explode(',', (string) env(
                'MODULE_RUNTIME_ALLOWED_DOWNLOAD_HOSTS',
                'github.com,codeload.github.com,objects.githubusercontent.com,release-assets.githubusercontent.com',
            )),
        ))),
    ],
];
