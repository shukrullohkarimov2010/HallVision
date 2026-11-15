<?php

namespace Database\Factories;

use App\Models\Table;
use App\Models\Venue;
use App\Support\VenueDefaults;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Table> */
class TableFactory extends Factory
{
    protected $model = Table::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'venue_id' => Venue::factory(),
            'organization_id' => fn (array $attrs) => Venue::withoutGlobalScopes()->find($attrs['venue_id'])->organization_id,
            'number' => 'T'.fake()->unique()->numerify('###'),
            'seats' => 4,
            'kind' => 'table',
            'layout' => VenueDefaults::layout(),
            'status' => 'free',
            'status_since' => now(),
            'is_active' => true,
        ];
    }
}
