<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Services\TenantContext;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Session;

final class ClearTenantContextOnLogin
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    public function handle(Login $event): void
    {
        if (! in_array($event->guard, ['web', 'portal'], true)) {
            return;
        }

        // Discard any pre-authentication (e.g., public enrollment) or prior-user
        // tenant selection so the authenticated session resolves strictly from the
        // signed-in user's authorized context.
        if (request()->hasSession() || Session::isStarted()) {
            $this->tenantContext->clear();

            return;
        }

        $this->tenantContext->reset();
    }
}
