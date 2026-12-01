<?php

namespace Database\Seeders;

use App\Models\Admin;
use Illuminate\Database\Seeder;

/**
 * Demo admin account: admin@example.com / password.
 */
class AdminSeeder extends Seeder
{
    /**
     * Create the admin, or update it if it already exists (safe to run twice).
     */
    public function run(): void
    {
        Admin::query()->updateOrCreate(
            ['email' => 'admin@example.com'],
            ['name' => 'Facility Admin', 'password' => 'password'],
        );
    }
}
