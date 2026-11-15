<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Venues\ReplaceAreasRequest;
use App\Http\Requests\Venues\ReplaceRoisRequest;
use App\Models\Camera;
use App\Models\CameraArea;
use App\Models\TableRoi;
use App\Services\Audit;
use App\Services\Edge\ConfigVersion;
use App\Support\Geometry;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Table ROIs and camera areas (docs/03 section 5). Both are replaced as a whole by PUT. */
class CameraGeometryController extends Controller
{
    public function rois(Camera $camera): JsonResponse
    {
        Gate::authorize('venue.devices', $camera);

        return response()->json(['data' => $this->roiList($camera)]);
    }

    public function replaceRois(ReplaceRoisRequest $request, Camera $camera): JsonResponse
    {
        /** @var list<array{table_id: int, polygon: array<int, array<int, float|int>>}> $items */
        $items = $request->validated('items');
        $before = $camera->rois()->where('is_active', true)->pluck('table_id')->sort()->values()->all();

        $changed = DB::transaction(function () use ($camera, $items): bool {
            $changed = false;
            $active = $camera->rois()->where('is_active', true)->get()->keyBy('table_id');
            $keep = [];

            foreach ($items as $item) {
                $polygon = Geometry::round($item['polygon']);
                $keep[] = $item['table_id'];
                $roi = $active->get($item['table_id']);

                if ($roi === null) {
                    $version = (int) TableRoi::query()->where('camera_id', $camera->id)->where('table_id', $item['table_id'])->max('version');
                    TableRoi::create([
                        'organization_id' => $camera->organization_id,
                        'camera_id' => $camera->id,
                        'table_id' => $item['table_id'],
                        'polygon' => $polygon,
                        'version' => $version + 1,
                        'is_active' => true,
                    ]);
                    $changed = true;
                } elseif ($roi->polygon != $polygon) {
                    $roi->forceFill(['polygon' => $polygon, 'version' => $roi->version + 1])->save();
                    $changed = true;
                }
            }

            $retired = $active->keys()->diff($keep);
            if ($retired->isNotEmpty()) {
                // Retired, not deleted: history keeps pointing at the table that used to be watched here.
                $camera->rois()->where('is_active', true)->whereIn('table_id', $retired->all())->update(['is_active' => false]);
                $changed = true;
            }

            return $changed;
        });

        if ($changed) {
            ConfigVersion::bumpDevice($camera->edge_device_id);
            Audit::log('camera.rois_updated', $camera, ['table_ids' => $before], ['table_ids' => collect($items)->pluck('table_id')->sort()->values()->all()]);
        }

        return response()->json(['data' => $this->roiList($camera)]);
    }

    public function areas(Camera $camera): JsonResponse
    {
        Gate::authorize('venue.devices', $camera);

        return response()->json(['data' => $this->areaList($camera)]);
    }

    public function replaceAreas(ReplaceAreasRequest $request, Camera $camera): JsonResponse
    {
        /** @var list<array{id?: int|null, type: string, name: string, geometry: array<string, mixed>}> $items */
        $items = $request->validated('items');
        $before = $this->areaList($camera);

        $changed = DB::transaction(function () use ($camera, $items): bool {
            $changed = false;
            $existing = $camera->areas()->get()->keyBy('id');
            $keep = [];

            foreach ($items as $item) {
                $attrs = ['type' => $item['type'], 'name' => $item['name'], 'geometry' => $this->canonicalGeometry($item['type'], $item['geometry'])];
                $area = isset($item['id']) ? $existing->get($item['id']) : null;

                if ($area === null) {
                    $keep[] = CameraArea::create($attrs + ['organization_id' => $camera->organization_id, 'camera_id' => $camera->id])->id;
                    $changed = true;

                    continue;
                }

                $keep[] = $area->id;
                $area->fill($attrs);
                if ($area->isDirty()) {
                    $area->save();
                    $changed = true;
                }
            }

            $removed = $existing->keys()->diff($keep);
            if ($removed->isNotEmpty()) {
                $camera->areas()->whereIn('id', $removed->all())->delete(); // flow_counts.area_id becomes NULL
                $changed = true;
            }

            return $changed;
        });

        if ($changed) {
            ConfigVersion::bumpDevice($camera->edge_device_id);
            Audit::log('camera.areas_updated', $camera, ['areas' => $before], ['areas' => $this->areaList($camera)]);
        }

        return response()->json(['data' => $this->areaList($camera)]);
    }

    /** @return list<array<string, mixed>> */
    private function roiList(Camera $camera): array
    {
        return $camera->rois()->where('is_active', true)->orderBy('id')->get()
            ->map(fn (TableRoi $r) => ['id' => $r->id, 'table_id' => $r->table_id, 'polygon' => $r->polygon, 'version' => $r->version])
            ->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function areaList(Camera $camera): array
    {
        return $camera->areas()->orderBy('id')->get()
            ->map(fn (CameraArea $a) => ['id' => $a->id, 'type' => $a->type, 'name' => $a->name, 'geometry' => $a->geometry])
            ->values()->all();
    }

    /**
     * Only the documented keys, coordinates rounded like ROIs.
     *
     * @param  array<string, mixed>  $geometry
     * @return array<string, mixed>
     */
    private function canonicalGeometry(string $type, array $geometry): array
    {
        if ($type === 'entrance_line') {
            return [
                'p1' => Geometry::round([$geometry['p1']])[0],
                'p2' => Geometry::round([$geometry['p2']])[0],
                'in_side' => $geometry['in_side'],
            ];
        }

        return ['polygon' => Geometry::round($geometry['polygon'])];
    }
}
