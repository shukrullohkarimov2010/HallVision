<?php

namespace Tests\Support;

use App\Models\AiReport;
use App\Models\Camera;
use App\Models\Clip;
use App\Models\EdgeDevice;
use App\Models\Membership;
use App\Models\Notification;
use App\Models\NotificationRule;
use App\Models\Organization;
use App\Models\Shift;
use App\Models\Table;
use App\Models\Venue;
use App\Models\Zone;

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

    /** @var list<array{method: string, uri: string, body?: array<mixed>}> */
    public const ENDPOINTS = [
        // Probe routes registered by TenancyIsolationTest (they prove the middleware + binding mechanism).
        ['method' => 'GET', 'uri' => '_probe/venues/{venue}'],
        ['method' => 'GET', 'uri' => '_probe/tables/{table}'],

        // T09: venues, settings, zones, tables
        ['method' => 'GET', 'uri' => 'venues/{venue}'],
        ['method' => 'PATCH', 'uri' => 'venues/{venue}', 'body' => ['name' => 'Hacked']],
        ['method' => 'DELETE', 'uri' => 'venues/{venue}'],
        ['method' => 'GET', 'uri' => 'venues/{venue}/settings'],
        ['method' => 'PATCH', 'uri' => 'venues/{venue}/settings', 'body' => ['use_tableware' => false]],
        ['method' => 'GET', 'uri' => 'venues/{venue}/privacy'],
        ['method' => 'PATCH', 'uri' => 'venues/{venue}/privacy', 'body' => ['clips_enabled' => false]],
        ['method' => 'GET', 'uri' => 'venues/{venue}/zones'],
        ['method' => 'POST', 'uri' => 'venues/{venue}/zones', 'body' => ['name' => 'Z', 'type' => 'hall']],
        ['method' => 'GET', 'uri' => 'zones/{zone}'],
        ['method' => 'PATCH', 'uri' => 'zones/{zone}', 'body' => ['name' => 'Hacked']],
        ['method' => 'DELETE', 'uri' => 'zones/{zone}'],
        ['method' => 'GET', 'uri' => 'venues/{venue}/tables'],
        ['method' => 'POST', 'uri' => 'venues/{venue}/tables', 'body' => ['number' => 'X1']],
        ['method' => 'POST', 'uri' => 'venues/{venue}/tables/bulk-layout', 'body' => [['id' => 1, 'layout' => ['x' => 1, 'y' => 1, 'w' => 1, 'h' => 1]]]],
        ['method' => 'GET', 'uri' => 'tables/{table}'],
        ['method' => 'PATCH', 'uri' => 'tables/{table}', 'body' => ['seats' => 2]],
        ['method' => 'DELETE', 'uri' => 'tables/{table}'],

        // T10: team and invitations (GET /invitations/{token} is public and tenant-less)
        ['method' => 'GET', 'uri' => 'team?venue_id={venue}'],
        ['method' => 'PATCH', 'uri' => 'team/{membership}', 'body' => ['role' => 'host']],
        ['method' => 'DELETE', 'uri' => 'team/{membership}'],
        // T13: edge devices
        ['method' => 'GET', 'uri' => 'venues/{venue}/edge-devices'],
        ['method' => 'POST', 'uri' => 'venues/{venue}/edge-devices', 'body' => ['name' => 'x']],
        ['method' => 'GET', 'uri' => 'edge-devices/{edge_device}'],
        ['method' => 'PATCH', 'uri' => 'edge-devices/{edge_device}', 'body' => ['name' => 'x']],
        ['method' => 'DELETE', 'uri' => 'edge-devices/{edge_device}'],
        // T14: cameras, ROI, areas, snapshots
        ['method' => 'GET', 'uri' => 'venues/{venue}/cameras'],
        ['method' => 'POST', 'uri' => 'venues/{venue}/cameras', 'body' => ['name' => 'x', 'rtsp_url' => 'rtsp://10.0.0.1/s']],
        ['method' => 'GET', 'uri' => 'cameras/{camera}'],
        ['method' => 'PATCH', 'uri' => 'cameras/{camera}', 'body' => ['name' => 'x']],
        ['method' => 'DELETE', 'uri' => 'cameras/{camera}'],
        ['method' => 'GET', 'uri' => 'cameras/{camera}/rois'],
        ['method' => 'GET', 'uri' => 'cameras/{camera}/areas'],
        ['method' => 'PUT', 'uri' => 'cameras/{camera}/rois', 'body' => []],
        ['method' => 'PUT', 'uri' => 'cameras/{camera}/areas', 'body' => []],
        ['method' => 'GET', 'uri' => 'cameras/{camera}/snapshot'],
        ['method' => 'POST', 'uri' => 'cameras/{camera}/snapshot'],
        ['method' => 'POST', 'uri' => 'cameras/{camera}/test'],
        // T17: hall, events, sessions, manual actions
        ['method' => 'GET', 'uri' => 'venues/{venue}/hall-state'],
        ['method' => 'GET', 'uri' => 'venues/{venue}/events'],
        ['method' => 'GET', 'uri' => 'venues/{venue}/sessions'],
        ['method' => 'GET', 'uri' => 'tables/{table}/sessions'],
        ['method' => 'PATCH', 'uri' => 'tables/{table}/status', 'body' => ['status' => 'free']],
        ['method' => 'POST', 'uri' => 'tables/{table}/service-started'],
        ['method' => 'POST', 'uri' => 'tables/{table}/cleaned'],
        ['method' => 'POST', 'uri' => 'tables/{table}/feedback', 'body' => ['kind' => 'wrong_status', 'expected_status' => 'free']],
        // T19: clips
        ['method' => 'GET', 'uri' => 'venues/{venue}/clips'],
        ['method' => 'GET', 'uri' => 'clips/{clip}'],
        ['method' => 'DELETE', 'uri' => 'clips/{clip}'],
        // T21: shifts
        ['method' => 'GET', 'uri' => 'venues/{venue}/shifts'],
        ['method' => 'POST', 'uri' => 'venues/{venue}/shifts/start'],
        ['method' => 'POST', 'uri' => 'shifts/{shift}/end'],
        ['method' => 'PUT', 'uri' => 'shifts/{shift}/assignments', 'body' => []],
        // T22: notification rules
        ['method' => 'GET', 'uri' => 'venues/{venue}/notification-rules'],
        ['method' => 'POST', 'uri' => 'venues/{venue}/notification-rules', 'body' => ['type' => 'long_stay']],
        ['method' => 'GET', 'uri' => 'notification-rules/{notification_rule}'],
        ['method' => 'PATCH', 'uri' => 'notification-rules/{notification_rule}', 'body' => ['is_active' => false]],
        ['method' => 'DELETE', 'uri' => 'notification-rules/{notification_rule}'],
        // T23: notifications
        ['method' => 'POST', 'uri' => 'notifications/{notification}/ack', 'body' => ['action' => 'accepted']],
        // T26: analytics (venue_id in the query)
        ['method' => 'GET', 'uri' => 'analytics/occupancy?venue_id={venue}'],
        ['method' => 'GET', 'uri' => 'analytics/hourly-profile?venue_id={venue}'],
        ['method' => 'GET', 'uri' => 'analytics/waiting?venue_id={venue}'],
        ['method' => 'GET', 'uri' => 'analytics/turnover?venue_id={venue}'],
        ['method' => 'GET', 'uri' => 'analytics/flow?venue_id={venue}'],
        ['method' => 'GET', 'uri' => 'analytics/waiters?venue_id={venue}'],
        ['method' => 'GET', 'uri' => 'analytics/forecast?venue_id={venue}'],
        ['method' => 'GET', 'uri' => 'analytics/heatmap?venue_id={venue}'],
        // T28: AI reports
        ['method' => 'GET', 'uri' => 'ai-reports?venue_id={venue}'],
        ['method' => 'GET', 'uri' => 'ai-reports/{ai_report}'],
        ['method' => 'GET', 'uri' => 'analytics/export?venue_id={venue}&type=occupancy&format=csv'],
        // Append new endpoints below as they are added (T24+).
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
        $zone = Zone::factory()->create(['venue_id' => $venue->id]);

        $device = EdgeDevice::factory()->create(['venue_id' => $venue->id, 'organization_id' => $org->id]);
        $camera = Camera::factory()->create(['edge_device_id' => $device->id]);
        $member = Membership::factory()->create(['organization_id' => $org->id, 'role' => 'waiter', 'venue_id' => $venue->id]);

        return ['venue' => $venue->id, 'table' => $table->id, 'zone' => $zone->id, 'membership' => $member->id, 'edge_device' => $device->id, 'camera' => $camera->id, 'notification' => Notification::create(['organization_id' => $org->id, 'venue_id' => $venue->id, 'user_id' => $member->user_id, 'type' => 'wait_exceeded', 'title' => 't', 'body' => 'b', 'data' => [], 'channel' => 'screen', 'status' => 'sent'])->id, 'notification_rule' => NotificationRule::create(['organization_id' => $org->id, 'venue_id' => $venue->id, 'type' => 'wait_exceeded', 'recipient_roles' => ['waiter'], 'escalate_roles' => ['manager']])->id, 'shift' => Shift::create(['organization_id' => $org->id, 'venue_id' => $venue->id, 'user_id' => $member->user_id, 'started_at' => now()])->id, 'ai_report' => AiReport::create(['organization_id' => $org->id, 'venue_id' => $venue->id, 'period_type' => 'daily', 'period_start' => '2026-11-15', 'period_end' => '2026-11-15', 'language' => 'ru', 'text' => 't', 'structured' => []])->id, 'clip' => Clip::create(['organization_id' => $org->id, 'venue_id' => $venue->id, 'camera_id' => $camera->id, 'storage_path' => 'clips/x.mp4', 'duration_sec' => 20, 'faces_blurred' => true, 'status' => 'ready', 'expires_at' => now()->addDay()])->id];
    }

    /** @param  array<string, int>  $ids */
    public static function uri(string $template, array $ids): string
    {
        return '/api/v1/'.preg_replace_callback('/\{(\w+)\}/', fn ($m) => (string) ($ids[$m[1]] ?? 999999), ltrim($template, '/'));
    }
}
