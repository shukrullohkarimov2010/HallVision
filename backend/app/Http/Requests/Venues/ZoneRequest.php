<?php

namespace App\Http\Requests\Venues;

use App\Models\Venue;
use App\Models\Zone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ZoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('venue.settings', $this->route('zone') ?? $this->route('venue'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $zone = $this->route('zone');
        $venue = $this->route('venue');
        $venueId = $zone instanceof Zone ? $zone->venue_id : ($venue instanceof Venue ? $venue->id : null);
        $req = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'min:1', 'max:80', Rule::unique('zones', 'name')->where('venue_id', $venueId)->ignore($zone instanceof Zone ? $zone->id : null)],
            'type' => [$req, 'in:hall,terrace,bar'],
            'sort' => ['sometimes', 'integer', 'between:0,32000'],
        ];
    }
}
