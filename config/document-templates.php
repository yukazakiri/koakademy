<?php

declare(strict_types=1);

use App\Services\Documents\BuiltInDocumentTemplateProvider;

return [
    /*
    |--------------------------------------------------------------------------
    | Configurable Document Template Providers
    |--------------------------------------------------------------------------
    |
    | Official student and registrar PDFs resolve their layout, styling tokens,
    | and page options through registered DocumentTemplateProvider adapters.
    | The default template ("koakademy_assessment") mirrors KoAkademy's native
    | student Assessment Form design. Installations or modules may register
    | additional providers here without modifying core PDF controllers or jobs.
    |
    */
    'default_provider' => (string) env('DOCUMENT_TEMPLATE_PROVIDER', BuiltInDocumentTemplateProvider::PROVIDER_KEY),

    'default_template' => (string) env('DOCUMENT_TEMPLATE_DEFAULT', BuiltInDocumentTemplateProvider::DEFAULT_TEMPLATE),

    'providers' => [
        BuiltInDocumentTemplateProvider::PROVIDER_KEY => [
            'class' => BuiltInDocumentTemplateProvider::class,
            'enabled' => true,
        ],
    ],
];
