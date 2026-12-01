<?php

namespace Database\Factories;

use App\Enums\MinerStatus;
use App\Models\Customer;
use App\Models\Miner;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Builds miners for tests and seeders.
 *
 * @extends Factory<Miner>
 */
class MinerFactory extends Factory
{
    /**
     * Default miner: unassigned, offline, no pool set. Each one gets its own
     * private IP, because ip + port is unique per device.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => null,
            'ip' => fake()->unique()->localIpv4(),
            'port' => 4028, // the usual miner API port
            'pool_url' => null,
            'worker_name' => null,
            'status' => MinerStatus::Offline,
        ];
    }

    /**
     * Miner owned by the given customer.
     *
     * @param  Customer  $customer  the owner
     */
    public function assignedTo(Customer $customer): static
    {
        return $this->state(fn () => ['customer_id' => $customer->id]);
    }

    /**
     * Miner that already mines to a pool (for tests that check old values or "unchanged").
     *
     * @param  string  $poolUrl  current pool URL
     * @param  string  $workerName  current worker name
     */
    public function withPool(string $poolUrl = 'stratum+tcp://pool.example.com:3333', string $workerName = 'rig01'): static
    {
        return $this->state(fn () => ['pool_url' => $poolUrl, 'worker_name' => $workerName]);
    }
}
