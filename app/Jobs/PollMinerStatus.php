<?php

namespace App\Jobs;

use App\Models\Miner;
use App\Services\MinerStatusService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Polls one miner's status. Queued by the miners:poll command, one job per miner,
 * so a slow or dead device only delays its own job.
 *
 * How it avoids piling up while a device is down:
 * - ShouldBeUnique: at most one job per miner is waiting or running
 *   (the lock lives in the cache store, so the store must be shared: database/redis);
 * - the HTTP call gives up after 3 seconds (MinerStatusService);
 * - a failed poll is not retried: the next 5-minute round tries again.
 */
class PollMinerStatus implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Run once. Retrying would stack up behind the next round's job.
     */
    public int $tries = 1;

    /**
     * Seconds before the worker kills the job. Well above the 3s HTTP timeout.
     */
    public int $timeout = 10;

    /**
     * Seconds the unique lock may live if a worker dies mid-job (one polling round).
     * Normally the lock is released as soon as the job finishes.
     */
    public int $uniqueFor = 300;

    /**
     * If the miner was deleted before the job ran, drop the job quietly instead of failing it.
     */
    public bool $deleteWhenMissingModels = true;

    /**
     * Runs on its own "polling" queue with its own worker, so thousands of
     * polls every 5 minutes never delay other jobs (e.g. the code emails on "mail").
     *
     * @param  Miner  $miner  the miner to poll (stored as its id, reloaded fresh when the job runs)
     */
    public function __construct(public Miner $miner)
    {
        $this->onQueue('polling');
    }

    /**
     * The unique key: one job per miner id.
     */
    public function uniqueId(): string
    {
        return (string) $this->miner->id;
    }

    /**
     * Run the poll. All the logic lives in the service.
     *
     * @param  MinerStatusService  $minerStatusService  injected by the container
     */
    public function handle(MinerStatusService $minerStatusService): void
    {
        $minerStatusService->poll($this->miner);
    }
}
