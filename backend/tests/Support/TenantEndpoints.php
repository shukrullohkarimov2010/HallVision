<?php

namespace Tests\Support;

use App\Models\Organization;
use App\Models\Table;
use App\Models\Venue;

/**
 * Registry of object-addressed client endpoints for TenancyIsolationTest.
 *
 * Add every new endpoint that takes an object id (route parameter) here: a user of ANOTHER organization must
 * get 404. `uri` may contain {venue}, {table}, {zone}, {camera}, ... placeholders filled from seed().
 * A guard test fails when a route with the `org` middleware and a route parameter is missing from this list.
 */
final class TenantEndpoints
{
    /** URIs deliberately excluded from the registry (with the reason). */
    public const EXEMPT = [];

    /** @return list<array{0: string, 1: string, 2: array<string, mixed>}> */
    public static function all(): array
    {
        return array_map(fn (array $e) => [$e['method'], $e['uri'], $e['body'] ?? []], self::ENDPOINTS);
    }

    /** @var list<array{method: string, uri: string, body?: array<string, mixed>}> */
    public const ENDPOINTS = [
        // Probe routes registered by TenancyIsolationTest (they prove the middleware + binding mechanism).
        ['method' => 'GET', 'uri' => '_probe/venues/{venue}'],
        ['method' => 'GET', 'uri' => '_probe/tables/{table}'],
        // Real endpoints are appended below from T09 on (venues, zones, tables, cameras, ...).
    ];

    /**
     * Creates the objects of organization A that the endpoints refer to.
     *
     * @return array<string, int>
     */
    public static function seed(Organization $org): array
    {
        $venue = Venue::factory()->create(['organization_id' => $org->id]);
        $table = Table::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]);

        return ['venue' => $venue->id, 'table' => $table->id];
    }

    /** @param  array<string, int>  $ids */
    public static function uri(string $template, array $ids): string
    {
        return '/api/v1/'.preg_replace_callback('/\{(\w+)\}/', fn ($m) => (string) ($ids[$m[1]] ?? 999999), ltrim($template, '/'));
    }
}
