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
    'public_key' => env('MODULE_REGISTRY_PUBLIC_KEY', '1GpO3xQvNRd9G6NOxhQn4ZvdUdc7BmzQ_qvjzPp4RfU'),
    'public_key_file' => env('MODULE_REGISTRY_PUBLIC_KEY_FILE'),
];
