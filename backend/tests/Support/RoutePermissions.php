<?php

namespace Tests\Support;

/**
 * HTTP-level role matrix of docs/03-api.md section 3, written from the document (not from PermissionMatrix).
 * Key = "METHOD uri" exactly as in TenantEndpoints (or EXTRA); value = letters of the roles that may call it:
 * O owner, M manager, H host, W waiter, I installer. Every other role must get 403.
 * A letter after "/" marks a role with a per-object rule (waiter: own tables) that PermissionMatrixTest covers:
 * it is neither required to pass nor to fail here. "*" = any member (the controller checks the object).
 */
final class RoutePermissions
{
    /** @var array<string, string> */
    public const ALLOWED = [
        'GET venues/{venue}' => 'OMHWI',
        'PATCH venues/{venue}' => 'OM',
        'DELETE venues/{venue}' => 'O',
        'GET venues/{venue}/settings' => 'OM',
        'PATCH venues/{venue}/settings' => 'OM',
        'GET venues/{venue}/privacy' => 'OM',
        'PATCH venues/{venue}/privacy' => 'OM',
        'GET venues/{venue}/zones' => 'OMHWI',
        'POST venues/{venue}/zones' => 'OM',
        'GET zones/{zone}' => 'OMHWI',
        'PATCH zones/{zone}' => 'OM',
        'DELETE zones/{zone}' => 'OM',
        'GET venues/{venue}/tables' => 'OMHWI',
        'POST venues/{venue}/tables' => 'OMI',
        'POST venues/{venue}/tables/bulk-layout' => 'OMI',
        'GET tables/{table}' => 'OMHWI',
        'PATCH tables/{table}' => 'OMI',
        'DELETE tables/{table}' => 'OMI',
        'GET team?venue_id={venue}' => 'OM',
        'PATCH team/{membership}' => 'OM',
        'DELETE team/{membership}' => 'OM',
        'GET venues/{venue}/edge-devices' => 'OMI',
        'POST venues/{venue}/edge-devices' => 'OMI',
        'GET edge-devices/{edge_device}' => 'OMI',
        'PATCH edge-devices/{edge_device}' => 'OMI',
        'DELETE edge-devices/{edge_device}' => 'OMI',
        'GET venues/{venue}/cameras' => 'OMI',
        'POST venues/{venue}/cameras' => 'OMI',
        'GET cameras/{camera}' => 'OMI',
        'PATCH cameras/{camera}' => 'OMI',
        'DELETE cameras/{camera}' => 'OMI',
        'GET cameras/{camera}/rois' => 'OMI',
        'GET cameras/{camera}/areas' => 'OMI',
        'PUT cameras/{camera}/rois' => 'OMI',
        'PUT cameras/{camera}/areas' => 'OMI',
        'GET cameras/{camera}/snapshot' => 'OMI',
        'POST cameras/{camera}/snapshot' => 'OMI',
        'POST cameras/{camera}/test' => 'OMI',
        'GET venues/{venue}/hall-state' => 'OMHWI',
        'GET venues/{venue}/events' => 'OMHW',
        'GET venues/{venue}/sessions' => 'OMHW',
        'GET tables/{table}/sessions' => 'OMHW',
        'PATCH tables/{table}/status' => 'OMH/W',
        'POST tables/{table}/service-started' => 'OMH/W',
        'POST tables/{table}/cleaned' => 'OMH/W',
        'POST tables/{table}/feedback' => 'OMHWI',
        'GET venues/{venue}/clips' => 'OM',
        'GET clips/{clip}' => 'OM',
        'DELETE clips/{clip}' => 'OM',
        'GET venues/{venue}/shifts' => 'OMHW',
        'POST venues/{venue}/shifts/start' => 'OMHW',
        'POST shifts/{shift}/end' => 'OMH',
        'PUT shifts/{shift}/assignments' => 'OMH',
        'GET venues/{venue}/notification-rules' => 'OM',
        'POST venues/{venue}/notification-rules' => 'OM',
        'GET notification-rules/{notification_rule}' => 'OM',
        'PATCH notification-rules/{notification_rule}' => 'OM',
        'DELETE notification-rules/{notification_rule}' => 'OM',
        // A notification is addressed to one user: any member may call it, the controller checks the recipient.
        'POST notifications/{notification}/ack' => '*',
        'GET analytics/occupancy?venue_id={venue}' => 'OMH',
        'GET analytics/hourly-profile?venue_id={venue}' => 'OMH',
        'GET analytics/waiting?venue_id={venue}' => 'OM',
        'GET analytics/turnover?venue_id={venue}' => 'OM',
        'GET analytics/flow?venue_id={venue}' => 'OM',
        'GET analytics/waiters?venue_id={venue}' => 'OMW',
        'GET analytics/forecast?venue_id={venue}' => 'OMH',
        'GET analytics/heatmap?venue_id={venue}' => 'OM',
        'GET analytics/export?venue_id={venue}&type=occupancy&format=csv' => 'OM',
        'GET ai-reports?venue_id={venue}' => 'OM',
        'GET ai-reports/{ai_report}' => 'OM',
        // Endpoints without an object id in the path (still tenant endpoints, listed here for the guard).
        'GET organization' => 'O',
        'PATCH organization' => 'O',
        'GET venues' => '*',
        'POST venues' => 'O',
        'GET notifications' => '*',
        'GET audit-logs' => 'O',
        'POST invitations' => 'OM',
        'POST ai-reports/generate' => 'OM',
        'GET team' => 'OM',
    ];

    /**
     * Endpoints that carry no object id in the path: they are exercised by RoutePermissionsTest and the ones
     * that name a venue in the body also by the isolation test (a foreign venue id must answer 404).
     *
     * @var list<array{method: string, uri: string, body?: array<mixed>}>
     */
    public const EXTRA = [
        ['method' => 'GET', 'uri' => 'organization'],
        ['method' => 'PATCH', 'uri' => 'organization', 'body' => ['name' => 'Hacked']],
        ['method' => 'GET', 'uri' => 'venues'],
        ['method' => 'POST', 'uri' => 'venues', 'body' => ['name' => 'New', 'timezone' => 'Asia/Almaty']],
        ['method' => 'GET', 'uri' => 'notifications'],
        ['method' => 'GET', 'uri' => 'audit-logs'],
        ['method' => 'POST', 'uri' => 'invitations', 'body' => ['email' => 'x@example.com', 'role' => 'waiter', 'venue_id' => '{venue}']],
        ['method' => 'POST', 'uri' => 'ai-reports/generate', 'body' => ['venue_id' => '{venue}', 'period_type' => 'daily']],
        ['method' => 'GET', 'uri' => 'team'],
    ];

    /** @return array{0: string, 1: string} [required letters, free letters] */
    public static function split(string $spec): array
    {
        if ($spec === '*') {
            return ['OMHWI', ''];
        }
        [$required, $free] = array_pad(explode('/', $spec), 2, '');

        return [$required, $free];
    }
}
