<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $initialPassword = Hash::make(env('OWENS_INITIAL_PASSWORD', 'password'));

        User::firstOrCreate(['email' => 'admin@owens.com'], [
            'name' => 'N. Admin',
            'password' => $initialPassword,
            'role' => 'admin',
        ]);
        User::firstOrCreate(['email' => 'cajero@owens.com'], [
            'name' => 'N. Cajero',
            'password' => $initialPassword,
            'role' => 'cajero',
        ]);
        User::firstOrCreate(['email' => 'cocinero@owens.com'], [
            'name' => 'N. Cocinero',
            'password' => $initialPassword,
            'role' => 'cocinero',
        ]);
    }
}
