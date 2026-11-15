<?php

namespace Database\Factories;

use App\Models\EdgeDevice;
use App\Models\Venue;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EdgeDevice> */
class EdgeDeviceFactory extends Factory
{
    protected $model = EdgeDevice::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'venue_id' => Venue::factory(),
            'organization_id' => fn (array $attrs) => Venue::withoutGlobalScopes()->find($attrs['venue_id'])->organization_id,
            'name' => 'hv-edge-'.fake()->numerify('##'),
            'status' => 'pending',
            'config_version' => 1,
            'metrics' => [],
        ];
    }
}
