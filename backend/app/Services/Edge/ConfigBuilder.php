<?php

namespace App\Services\Edge;

use App\Models\Camera;
use App\Models\EdgeDevice;
use App\Models\Organization;
use App\Models\Table;
use App\Models\Venue;
use App\Services\Billing\PlanLimits;
use App\Support\Tenant;
use App\Support\VenueDefaults;

/**
 * Builds the configuration an edge agent polls (docs/03 section 10, schema in docs/contracts/edge-config.schema.json).
 * The document contains stream URLs with credentials: it is never logged and never cached by proxies.
 */
final class ConfigBuilder
{
    public const SMOOTHING_SEC = 3;

    public const OBS_HEARTBEAT_SEC = 10;

    public const CLIP_PRE_SEC = 10;

    public const CLIP_POST_SEC = 10;

    /** @return array<string, mixed> */
    public function build(EdgeDevice $device): array
    {
        return Tenant::withoutScope(function () use ($device): array {
            $venue = Venue::query()->findOrFail($device->venue_id);
            $organization = Organization::query()->findOrFail($device->organization_id);

            return [
                'config_version' => $device->config_version,
                'venue' => ['id' => $venue->id, 'timezone' => $venue->timezone],
                'settings' => $this->settings($venue, $organization),
                'model' => ['detector' => $this->detector()],
                'cameras' => $this->cameras($device),
            ];
        });
    }

    /** @return array<string, mixed> */
    private function settings(Venue $venue, Organization $organization): array
    {
        $defaults = VenueDefaults::settings();
        $settings = $venue->settings ?? [];
        $privacy = ($venue->privacy ?? []) + VenueDefaults::privacy();
        $staff = array_replace_recursive($defaults['staff_detection'], $settings['staff_detection'] ?? []);

        return [
            'use_tableware' => (bool) ($settings['use_tableware'] ?? $defaults['use_tableware']),
            'staff_detection' => [
                'mode' => $staff['mode'],
                'uniform_hsv' => $staff['uniform_hsv'],
                'min_ratio' => (float) $staff['min_ratio'],
            ],
            'smoothing_sec' => (int) ($settings['smoothing_sec'] ?? self::SMOOTHING_SEC),
            'obs_heartbeat_sec' => (int) ($settings['obs_heartbeat_sec'] ?? self::OBS_HEARTBEAT_SEC),
            'clip' => [
                'enabled' => (bool) $privacy['clips_enabled'] && PlanLimits::hasFeature($organization, 'clips'),
                'pre_sec' => self::CLIP_PRE_SEC,
                'post_sec' => self::CLIP_POST_SEC,
                'blur_faces' => (bool) $privacy['blur_faces'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function detector(): array
    {
        $m = (array) config('hallvision.edge_model');

        return [
            'name' => $m['name'],
            'version' => $m['version'],
            'url' => $m['url'] ?: null,
            'sha256' => $m['sha256'] ?: null,
            'input' => [(int) $m['input'][0], (int) $m['input'][1]],
            'conf' => (float) $m['conf'],
            'nms' => (float) $m['nms'],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function cameras(EdgeDevice $device): array
    {
        $activeTables = Table::query()->where('venue_id', $device->venue_id)->where('is_active', true)->pluck('id')->flip();

        return Camera::query()
            ->where('edge_device_id', $device->id)
            ->with([
                'rois' => fn ($q) => $q->where('is_active', true)->orderBy('id'),
                'areas' => fn ($q) => $q->orderBy('id'),
            ])
            ->orderBy('id')
            ->get()
            ->map(fn (Camera $c): array => [
                'id' => $c->id,
                'name' => $c->name,
                'source_type' => $c->source_type,
                'url' => $c->source_type === 'rtsp' ? $c->rtsp_url_encrypted : null,
                'file_path' => $c->source_type === 'file' ? $c->file_path : null,
                'fps_target' => $c->fps_target,
                'rois' => $c->rois
                    ->filter(fn ($r) => $activeTables->has($r->table_id))
                    ->map(fn ($r): array => ['table_id' => $r->table_id, 'polygon' => $r->polygon])
                    ->values()->all(),
                'areas' => $c->areas
                    ->map(fn ($a): array => ['id' => $a->id, 'type' => $a->type, 'geometry' => $a->geometry])
                    ->values()->all(),
            ])
            ->values()->all();
    }
}
