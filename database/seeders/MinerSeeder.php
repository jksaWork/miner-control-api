<?php

namespace Database\Seeders;

use App\Enums\MinerStatus;
use App\Models\Customer;
use App\Models\Miner;
use Illuminate\Database\Seeder;

/**
 * Demo miners: 2 for alice, 2 for bob, 1 unassigned.
 *
 * All point at the fake device (Docker: 172.28.0.50), each on its own port
 * (9000–9004), because ip + port is unique per device. The fake device
 * listens on 9000–9009, so ports 9005–9009 are free for registering new
 * miners in Postman.
 *
 * The fake device answers per port: 9000 always "online", 9001 always
 * "offline", the other ports at random. The seeded statuses match that, so
 * miner 1 stays online and miner 2 stays offline after every polling round.
 */
class MinerSeeder extends Seeder
{
    /**
     * Create the demo miners; ip + port is the natural key, so running it twice changes nothing.
     */
    public function run(): void
    {
        $deviceIp = config('miners.fake_device.ip');
        $firstPort = config('miners.fake_device.port'); // each miner takes the next port

        // One entry per miner, in port order: the owner's email (null = not assigned yet)
        // and the starting status.
        $demoMiners = [
            ['owner' => 'alice@example.com', 'status' => MinerStatus::Online],  // port 9000: always online
            ['owner' => 'alice@example.com', 'status' => MinerStatus::Offline], // port 9001: always offline
            ['owner' => 'bob@example.com', 'status' => MinerStatus::Offline],   // port 9002: random, set by the first poll
            ['owner' => 'bob@example.com', 'status' => MinerStatus::Offline],   // port 9003: random, set by the first poll
            ['owner' => null, 'status' => MinerStatus::Offline],                // port 9004: random, set by the first poll
        ];

        foreach ($demoMiners as $position => $demoMiner) {
            $port = $firstPort + $position;
            $miner = Miner::query()->firstOrNew(['ip' => $deviceIp, 'port' => $port]);

            if ($miner->exists) {
                continue;
            }

            if ($demoMiner['owner'] !== null) {
                $this->giveToCustomer($miner, $demoMiner['owner'], $position + 1);
            }

            $miner->status = $demoMiner['status'];
            $miner->save();
        }
    }

    /**
     * Assign the demo miner to a customer, with a starting pool and worker name.
     *
     * @param  Miner  $miner  the new (unsaved) miner
     * @param  string  $ownerEmail  the demo customer's email
     * @param  int  $rigNumber  used in the worker name, e.g. "alice.rig1"
     */
    private function giveToCustomer(Miner $miner, string $ownerEmail, int $rigNumber): void
    {
        $customer = Customer::query()->where('email', $ownerEmail)->firstOrFail();
        $customerName = strstr($ownerEmail, '@', true); // "alice" from "alice@example.com"

        $miner->customer_id = $customer->id;
        $miner->pool_url = 'stratum+tcp://pool.example.com:3333';
        $miner->worker_name = "{$customerName}.rig{$rigNumber}";
    }
}
