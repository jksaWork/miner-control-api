<?php

namespace App\Console\Commands;

use App\Jobs\PollMinerStatus;
use App\Models\Miner;
use Illuminate\Console\Command;

/**
 * miners:poll — queues one PollMinerStatus job per miner.
 * Runs every 5 minutes from the scheduler (routes/console.php).
 *
 * It only dispatches jobs and makes no HTTP calls itself, so it finishes
 * in milliseconds even when many devices are down.
 */
class DispatchMinerPolls extends Command
{
    /**
     * Miners read from the database per query.
     */
    private const CHUNK_SIZE = 100;

    /**
     * The command name used in the terminal and the scheduler.
     *
     * @var string
     */
    protected $signature = 'miners:poll';

    /**
     * Shown in `php artisan list`.
     *
     * @var string
     */
    protected $description = 'Queue one status poll job per miner';

    /**
     * Walk through all miners and dispatch a job for each.
     */
    public function handle(): int
    {
        // lazyById reads CHUNK_SIZE rows per query, so memory stays flat however
        // many miners exist. Only the id is loaded: the job stores the id and
        // reloads the full miner when it runs.
        $miners = Miner::query()->select('id')->lazyById(self::CHUNK_SIZE);

        $dispatchedCount = 0;

        foreach ($miners as $miner) {
            PollMinerStatus::dispatch($miner);
            $dispatchedCount++;
        }

        // A miner whose previous job is still waiting/running is skipped by ShouldBeUnique.
        $this->info("Dispatched polls for {$dispatchedCount} miners (miners with a job already queued are skipped).");

        return self::SUCCESS;
    }
}
