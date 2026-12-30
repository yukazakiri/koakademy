<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Models\User;
use Closure;

/**
 * Attribution only: does not authenticate the worker or grant permissions.
 * Restore the previous context even when a queued mutation throws.
 */
final class AuditJobContext
{
    private ?User $actor = null;

    private ?int $actorId = null;

    private ?string $jobId = null;

    public function run(?int $actorId, string $jobId, Closure $mutation): mixed
    {
        $previous = [$this->actor, $this->actorId, $this->jobId];

        try {
            $this->actor = $actorId !== null ? User::query()->withoutGlobalScopes()->find($actorId) : null;
            $this->actorId = $actorId;
            $this->jobId = $jobId;

            return $mutation();
        } finally {
            [$this->actor, $this->actorId, $this->jobId] = $previous;
        }
    }

    public function actor(): ?User
    {
        return $this->actor;
    }

    public function actorId(): ?int
    {
        return $this->actorId;
    }

    public function jobId(): ?string
    {
        return $this->jobId;
    }
}
