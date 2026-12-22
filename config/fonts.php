<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Google Fonts (Opt-in External Font Loading)
    |--------------------------------------------------------------------------
    |
    | Disabled by default so self-hosted portals use local/system font stacks
    | without disclosing visitor IP or network metadata to Google or failing
    | in isolated/air-gapped networks. Set GOOGLE_FONTS_ENABLED=true only
    | when an operator explicitly opts in to loading Google Fonts.
    |
    */

    'google_fonts' => [
        'enabled' => filter_var(env('GOOGLE_FONTS_ENABLED', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false,
    ],

];
