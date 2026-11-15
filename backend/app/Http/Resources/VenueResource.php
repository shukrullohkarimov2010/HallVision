<?php

namespace App\Http\Resources;

use App\Models\Venue;
use App\Support\Iso;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Venue */
class VenueResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'name' => $this->name,
            'address' => $this->address,
            'city' => $this->city,
            'country' => $this->country,
            'timezone' => $this->timezone,
            'locale' => $this->locale,
            'status' => $this->status,
            'working_hours' => $this->working_hours,
            'settings' => $this->settings,
            'privacy' => $this->privacy,
            'created_at' => Iso::format($this->created_at),
        ];
    }
}
