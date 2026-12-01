<?php

namespace Database\Factories;

use App\Models\Admin;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * Builds admins for tests.
 *
 * @extends Factory<Admin>
 */
class AdminFactory extends Factory
{
    /**
     * Hash of "password", computed once and reused (hashing is slow).
     */
    protected static ?string $password;

    /**
     * Default admin, password "password".
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => static::$password ??= Hash::make('password'),
        ];
    }
}
