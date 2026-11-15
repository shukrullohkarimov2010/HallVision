<?php

namespace App\Http\Requests\Venues;

use App\Models\Camera;
use App\Support\Geometry;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * PUT /cameras/{id}/areas: the complete set of areas, a JSON array [{"id"?, "type", "name", "geometry"}]
 * (also under "items"). `id` of an existing area keeps its identity (flow history refers to it).
 * entrance_line: {"p1":[x,y],"p2":[x,y],"in_side":"left|right"}; queue_area / ignore_area: {"polygon":[[x,y],...]}.
 */
class ReplaceAreasRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (! $this->has('items') && array_is_list($this->all())) {
            $this->merge(['items' => $this->all()]);
        }
    }

    public function authorize(): bool
    {
        return Gate::allows('venue.devices', $this->route('camera'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $camera = $this->route('camera');

        return [
            'items' => ['present', 'array', 'max:50'],
            'items.*' => ['array'],
            'items.*.id' => ['sometimes', 'nullable', 'integer', 'distinct', Rule::exists('camera_areas', 'id')->where('camera_id', $camera instanceof Camera ? $camera->id : null)],
            'items.*.type' => ['required', 'in:entrance_line,queue_area,ignore_area'],
            'items.*.name' => ['required', 'string', 'min:1', 'max:80'],
            'items.*.geometry' => ['required', 'array'],
        ];
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            /** @var list<array{type: string, geometry: array<string, mixed>}> $items */
            $items = $this->input('items', []);
            foreach ($items as $i => $item) {
                $g = $item['geometry'];
                if ($item['type'] === 'entrance_line') {
                    $this->validateLine($validator, "items.$i.geometry", $g);
                } elseif ($error = Geometry::polygonError($g['polygon'] ?? null)) {
                    $validator->errors()->add("items.$i.geometry.polygon", __("validation.polygon.$error"));
                }
            }
        }];
    }

    /** @param  array<string, mixed>  $g */
    private function validateLine(Validator $validator, string $key, array $g): void
    {
        foreach (['p1', 'p2'] as $p) {
            if (! Geometry::isNormalizedPoint($g[$p] ?? null)) {
                $validator->errors()->add("$key.$p", __('validation.polygon.range'));
            }
        }
        if (! in_array($g['in_side'] ?? null, ['left', 'right'], true)) {
            $validator->errors()->add("$key.in_side", __('validation.in', ['attribute' => 'in_side']));
        }
        if (Geometry::isNormalizedPoint($g['p1'] ?? null) && Geometry::isNormalizedPoint($g['p2'] ?? null)
            && abs($g['p1'][0] - $g['p2'][0]) < Geometry::EPS && abs($g['p1'][1] - $g['p2'][1]) < Geometry::EPS) {
            $validator->errors()->add("$key.p2", __('validation.polygon.duplicate'));
        }
    }
}
