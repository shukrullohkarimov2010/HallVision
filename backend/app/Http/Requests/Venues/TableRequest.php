<?php

namespace App\Http\Requests\Venues;

use App\Models\Table;
use App\Models\Venue;
use App\Models\Zone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class TableRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('venue.tables', $this->route('table') ?? $this->route('venue'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $table = $this->route('table');
        $venue = $this->route('venue');
        $venueId = $table instanceof Table ? $table->venue_id : ($venue instanceof Venue ? $venue->id : null);
        $req = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'number' => [$req, 'string', 'min:1', 'max:16', Rule::unique('tables', 'number')->where('venue_id', $venueId)->whereNull('deleted_at')->ignore($table instanceof Table ? $table->id : null)],
            'seats' => ['sometimes', 'integer', 'between:1,30'],
            'kind' => ['sometimes', 'in:table,bar,sofa'],
            // the zone must belong to the same venue (and, through the tenant scope, the same organization)
            'zone_id' => ['sometimes', 'nullable', 'integer', Rule::exists(Zone::class, 'id')->where('venue_id', $venueId)],
            'is_active' => ['sometimes', 'boolean'],
            ...self::layoutRules('layout'),
            'layout' => ['sometimes', 'array'],
        ];
    }

    /** @return array<string, list<string>> */
    public static function layoutRules(string $prefix): array
    {
        return [
            "$prefix.x" => ['required_with:'.$prefix, 'numeric', 'between:0,1000'],
            "$prefix.y" => ['required_with:'.$prefix, 'numeric', 'between:0,1000'],
            "$prefix.w" => ['required_with:'.$prefix, 'numeric', 'between:1,1000'],
            "$prefix.h" => ['required_with:'.$prefix, 'numeric', 'between:1,1000'],
            "$prefix.rotation" => ['sometimes', 'numeric', 'between:0,359'],
        ];
    }
}
