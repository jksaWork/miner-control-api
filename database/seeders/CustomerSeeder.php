<?php

namespace Database\Seeders;

use App\Models\Customer;
use Illuminate\Database\Seeder;

/**
 * Demo customers: alice@example.com and bob@example.com (password: "password").
 */
class CustomerSeeder extends Seeder
{
    /**
     * Create the customers, or update them if they already exist (safe to run twice).
     */
    public function run(): void
    {
        $customers = [
            ['email' => 'alice@example.com', 'name' => 'Alice Customer'],
            ['email' => 'bob@example.com', 'name' => 'Bob Customer'],
        ];

        foreach ($customers as $customer) {
            Customer::query()->updateOrCreate(
                ['email' => $customer['email']],
                ['name' => $customer['name'], 'password' => 'password'],
            );
        }
    }
}
