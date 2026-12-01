<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Entry point of `php artisan db:seed`.
 */
class DatabaseSeeder extends Seeder
{
    /**
     * Demo data: 1 admin, 2 customers, 2 miners each + 1 unassigned miner.
     * All demo passwords are "password" (local development only).
     * Order matters: miners need the customers to exist.
     */
    public function run(): void
    {
        $this->call([
            AdminSeeder::class,
            CustomerSeeder::class,
            MinerSeeder::class,
        ]);
    }
}
