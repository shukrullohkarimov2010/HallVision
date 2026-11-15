<?php

namespace App\Support;

use Closure;

/** Static accessor for the CurrentOrganization singleton. */
final class Tenant
{
    public static function context(): CurrentOrganization
    {
        return app(CurrentOrganization::class);
    }

    public static function id(): ?int
    {
        return self::context()->id();
    }

    public static function set(?int $organizationId): void
    {
        self::context()->set($organizationId);
    }

    public static function runAs(int $organizationId, Closure $callback): mixed
    {
        return self::context()->runAs($organizationId, $callback);
    }

    public static function withoutScope(Closure $callback): mixed
    {
        return self::context()->withoutScope($callback);
    }
}
