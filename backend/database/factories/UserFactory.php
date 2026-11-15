<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<User> */
class UserFactory extends Factory
{
    protected $model = User::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => 'Password123!',
            'locale' => 'ru',
        ];
    }

    public function superAdmin(): static
    {
        return $this->afterCreating(function (User $user) {
            $user->forceFill(['is_super_admin' => true])->save();
        });
    }
}
