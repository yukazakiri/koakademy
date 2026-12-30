<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Models\User;

/** The legacy Filament view is instance-wide; scoped auditors use the portal. */
final class FilamentAuditAuthorization
{
    public function __invoke(mixed $user): bool
    {
        return $user instanceof User && AuditAccess::canView($user) && AuditAccess::isInstanceAuditor($user);
    }
}
