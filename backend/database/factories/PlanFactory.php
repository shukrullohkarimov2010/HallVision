<?php

namespace Database\Factories;

use App\Models\Plan;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Plan> */
class PlanFactory extends Factory
{
    protected $model = Plan::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'code' => 'plan_'.fake()->unique()->numerify('####'),
            'name' => 'Test plan',
            'price_month_minor' => 0,
            'currency' => 'KZT',
            'limits' => [
                'max_venues' => null, 'max_cameras' => null, 'max_tables' => null, 'history_days' => 180,
                'ai_reports' => true, 'api_access' => false, 'clips' => true, 'forecast' => true, 'waiter_kpi' => true,
            ],
            'is_active' => true,
        ];
    }
}
