<?php

namespace App\Http\Requests\Venues;

use App\Models\Camera;
use App\Support\Geometry;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * PUT /cameras/{id}/rois: the complete set of ROIs of the camera, a JSON array
 * [{"table_id", "polygon": [[x, y], ...]}] (also accepted under "items"). An empty array removes all ROIs.
 */
class ReplaceRoisRequest extends FormRequest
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
            'items' => ['present', 'array', 'max:200'],
            'items.*' => ['array'],
            'items.*.table_id' => ['required', 'integer', 'distinct', Rule::exists('tables', 'id')
                ->where('venue_id', $camera instanceof Camera ? $camera->venue_id : null)
                ->where('organization_id', $camera instanceof Camera ? $camera->organization_id : null)
                ->whereNull('deleted_at')],
            'items.*.polygon' => ['required', 'array'],
        ];
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            /** @var list<array{table_id: int, polygon: array<int, mixed>}> $items */
            $items = $this->input('items', []);
            foreach ($items as $i => $item) {
                if ($error = Geometry::polygonError($item['polygon'])) {
                    $validator->errors()->add("items.$i.polygon", __("validation.polygon.$error"));
                }
            }

            // "ROI are not equal": two tables cannot share the same region.
            foreach ($items as $i => $a) {
                foreach (array_slice($items, $i + 1, null, true) as $j => $b) {
                    if (Geometry::polygonError($a['polygon']) === null && Geometry::polygonError($b['polygon']) === null
                        && Geometry::samePolygon($a['polygon'], $b['polygon'])) {
                        $validator->errors()->add("items.$j.polygon", __('validation.polygon.identical'));
                    }
                }
            }
        }];
    }
}
