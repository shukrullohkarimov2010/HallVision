<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\Venue;
use App\Support\VenueDefaults;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Venue> */
class VenueFactory extends Factory
{
    protected $model = Venue::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => fake()->company().' Hall',
            'address' => fake()->streetAddress(),
            'city' => 'Almaty',
            'country' => 'KZ',
            'timezone' => 'Asia/Almaty',
            'locale' => 'ru',
            'status' => 'active',
            'working_hours' => VenueDefaults::workingHours(),
            'settings' => VenueDefaults::settings(),
            'privacy' => VenueDefaults::privacy(),
        ];
    }
}
