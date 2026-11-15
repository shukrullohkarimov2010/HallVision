<?php

namespace Database\Factories;

use App\Models\Venue;
use App\Models\Zone;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Zone> */
class ZoneFactory extends Factory
{
    protected $model = Zone::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'venue_id' => Venue::factory(),
            'organization_id' => fn (array $attrs) => Venue::withoutGlobalScopes()->find($attrs['venue_id'])->organization_id,
            'name' => fake()->unique()->word().' '.fake()->numerify('##'),
            'type' => 'hall',
            'sort' => 0,
        ];
    }
}
