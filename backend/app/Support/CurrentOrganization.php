<?php

namespace App\Support;

use Closure;

/**
 * Holds the organization of the current request / job (tenant context).
 * Bound as a singleton; set by the EnsureOrganization middleware, the edge guard or explicitly.
 */
final class CurrentOrganization
{
    private ?int $id = null;

    private bool $unscoped = false;

    public function id(): ?int
    {
        return $this->id;
    }

    public function set(?int $id): void
    {
        $this->id = $id;
    }

    public function isUnscoped(): bool
    {
        return $this->unscoped;
    }

    /** Run a callback inside the given organization, restoring the previous context afterwards. */
    public function runAs(int $organizationId, Closure $callback): mixed
    {
        [$prevId, $prevUnscoped] = [$this->id, $this->unscoped];
        $this->id = $organizationId;
        $this->unscoped = false;
        try {
            return $callback();
        } finally {
            [$this->id, $this->unscoped] = [$prevId, $prevUnscoped];
        }
    }

    /** Explicit cross-tenant context: super-admin tooling, console commands, system jobs. */
    public function withoutScope(Closure $callback): mixed
    {
        $prev = $this->unscoped;
        $this->unscoped = true;
        try {
            return $callback();
        } finally {
            $this->unscoped = $prev;
        }
    }
}
