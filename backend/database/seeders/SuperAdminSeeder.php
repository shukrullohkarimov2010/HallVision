<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = config('hallvision.superadmin.email');
        $password = config('hallvision.superadmin.password');

        if (! $email || ! $password) {
            $this->command?->warn('SUPERADMIN_EMAIL / SUPERADMIN_PASSWORD are not set: super admin not seeded.');

            return;
        }

        $user = User::withTrashed()->firstOrNew(['email' => $email]);
        $user->forceFill(['name' => $user->name ?: 'Super Admin', 'password' => $password, 'is_super_admin' => true, 'locale' => $user->locale ?: 'ru'])->save();
        $user->restore();
    }
}
