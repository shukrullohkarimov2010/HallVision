<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            ['code' => 'starter', 'name' => 'Starter', 'price_month_minor' => 25000, 'limits' => [
                'max_venues' => 1, 'max_cameras' => 4, 'max_tables' => 30, 'history_days' => 30,
                'ai_reports' => false, 'api_access' => false, 'clips' => true, 'forecast' => true, 'waiter_kpi' => false,
            ]],
            ['code' => 'pro', 'name' => 'Pro', 'price_month_minor' => 75000, 'limits' => [
                'max_venues' => 5, 'max_cameras' => 20, 'max_tables' => 150, 'history_days' => 180,
                'ai_reports' => true, 'api_access' => false, 'clips' => true, 'forecast' => true, 'waiter_kpi' => true,
            ]],
            // null = unlimited; price 0 = on request
            ['code' => 'network', 'name' => 'Network', 'price_month_minor' => 0, 'limits' => [
                'max_venues' => null, 'max_cameras' => null, 'max_tables' => null, 'history_days' => 366,
                'ai_reports' => true, 'api_access' => true, 'clips' => true, 'forecast' => true, 'waiter_kpi' => true,
            ]],
        ];

        foreach ($plans as $plan) {
            Plan::updateOrCreate(['code' => $plan['code']], $plan + ['currency' => 'KZT', 'is_active' => true]);
        }
    }
}
