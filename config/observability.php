<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Allowed Private Observability Hosts
    |--------------------------------------------------------------------------
    |
    | Comma-separated hosts, wildcards (*.internal.local), IPs, or CIDRs that
    | administrators are permitted to target for external observability tools
    | (LaraOwl, SimpleStats, alert webhooks). Cloud metadata ranges are always
    | blocked regardless of this allowlist.
    |
    */
    'allowed_private_hosts' => env('OBSERVABILITY_ALLOWED_PRIVATE_HOSTS', ''),
];
