<?php

namespace App\Http\Requests\Venues;

use App\Models\Table;
use App\Models\Venue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** POST /venues/{id}/tables/bulk-layout: body is a JSON array [{"id", "layout"}] (also accepted under "items"). */
class BulkLayoutRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (array_is_list($this->all()) && $this->all() !== []) {
            $this->merge(['items' => $this->all()]);
        }
    }

    public function authorize(): bool
    {
        return Gate::allows('venue.tables', $this->route('venue'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $venue = $this->route('venue');
        $venueId = $venue instanceof Venue ? $venue->id : null;

        return [
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.id' => ['required', 'integer', 'distinct', Rule::exists(Table::class, 'id')->where('venue_id', $venueId)->whereNull('deleted_at')],
            'items.*.layout' => ['required', 'array'],
            ...TableRequest::layoutRules('items.*.layout'),
        ];
    }
}
