<?php

namespace Tests\Feature\Jobs;

use App\Enums\MinerStatus;
use App\Jobs\PollMinerStatus;
use App\Models\Customer;
use App\Models\Miner;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * REQUIRED BY THE TASK — the polling job's failure handling (scenarios J1–J14).
 *
 * Proves that valid device answers are saved, that every kind of failure
 * (timeout, HTTP error, redirect, broken data, unusable address) gives our own
 * "unreachable" status and never writes device data, and that jobs can't pile up.
 *
 * The device is always faked with Http::fake(), never the random fake server,
 * so the tests are fast and never flaky.
 */
class PollMinerStatusTest extends TestCase
{
    use RefreshDatabase;

    /**
     * J1 — The device answers {"status":"online"}: the status is saved,
     * the job called the miner's own address (http://ip:port/status), and one
     * "Miner poll succeeded" line with the status goes to the `miners` log.
     */
    public function test_online_answer_is_saved(): void
    {
        Http::fake(['*' => Http::response(['status' => 'online'])]);
        $miner = Miner::factory()->create(['ip' => '10.0.0.7', 'port' => 4028, 'status' => MinerStatus::Offline]);

        Log::shouldReceive('channel')->once()->with('miners')->andReturnSelf();
        Log::shouldReceive('info')->once()->withArgs(function (string $message, array $context) use ($miner) {
            $isSuccessLine = $message === 'Miner poll succeeded';
            $isThisMiner = $context['miner_id'] === $miner->id;
            $hasStatus = $context['status'] === 'online';

            return $isSuccessLine && $isThisMiner && $hasStatus;
        });

        PollMinerStatus::dispatchSync($miner);

        $savedStatus = $miner->fresh()->status;
        $this->assertSame(MinerStatus::Online, $savedStatus);
        Http::assertSent(function (Request $request) {
            return $request->url() === 'http://10.0.0.7:4028/status';
        });
    }

    /**
     * J2 — The device answers {"status":"offline"}: the status is saved.
     */
    public function test_offline_answer_is_saved(): void
    {
        Http::fake(['*' => Http::response(['status' => 'offline'])]);
        $miner = Miner::factory()->create(['status' => MinerStatus::Online]);

        PollMinerStatus::dispatchSync($miner);

        $savedStatus = $miner->fresh()->status;
        $this->assertSame(MinerStatus::Offline, $savedStatus);
    }

    /**
     * J3 — The device doesn't answer (connection failure/timeout): the miner
     * becomes unreachable and one warning with the miner id and the reason
     * goes to the `miners` log channel. The job itself doesn't crash.
     */
    public function test_timeout_marks_unreachable_and_logs(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        $miner = Miner::factory()->create(['status' => MinerStatus::Online]);

        Log::shouldReceive('channel')->once()->with('miners')->andReturnSelf();
        Log::shouldReceive('warning')->once()->withArgs(function (string $message, array $context) use ($miner) {
            $isThisMiner = $context['miner_id'] === $miner->id;
            $isTimeoutReason = $context['reason'] === 'connection failed or timed out';

            return $isThisMiner && $isTimeoutReason;
        });

        PollMinerStatus::dispatchSync($miner);

        $savedStatus = $miner->fresh()->status;
        $this->assertSame(MinerStatus::Unreachable, $savedStatus);
    }

    /**
     * J4–J7 — Every kind of broken answer gives our own "unreachable",
     * and the device's value (e.g. "exploding") never reaches the database.
     *
     * @param  callable  $fakeAnswer  builds the faked device answer
     */
    #[DataProvider('brokenAnswers')]
    public function test_broken_answer_marks_unreachable(callable $fakeAnswer): void
    {
        Http::fake(['*' => $fakeAnswer()]);
        $miner = Miner::factory()->create(['status' => MinerStatus::Online]);

        PollMinerStatus::dispatchSync($miner);

        $savedStatus = $miner->fresh()->status;
        $this->assertSame(MinerStatus::Unreachable, $savedStatus);
        $this->assertDatabaseMissing('miners', ['status' => 'exploding']);
    }

    /**
     * The broken answers used by test_broken_answer_marks_unreachable().
     *
     * @return array<string, array{0: callable}>
     */
    public static function brokenAnswers(): array
    {
        return [
            'J4 http 500' => [fn () => Http::response(['error' => 'boom'], 500)],
            'J5 invalid json' => [fn () => Http::response('{"stat', 200)],
            'J6 missing status' => [fn () => Http::response(['foo' => 1])],
            'J7 unknown status' => [fn () => Http::response(['status' => 'exploding'])],
            'device claims unreachable' => [fn () => Http::response(['status' => 'unreachable'])], // our own value, a device can't set it
            'status is not a string' => [fn () => Http::response(['status' => ['online']])],
        ];
    }

    /**
     * J8 — A failed poll only changes the status. Owner, pool URL and worker
     * name stay exactly as they were.
     */
    public function test_failure_does_not_touch_other_fields(): void
    {
        Http::fake(['*' => Http::response('garbage', 500)]);
        $owner = Customer::factory()->create();
        $miner = Miner::factory()->assignedTo($owner)->withPool()->create();

        PollMinerStatus::dispatchSync($miner);

        $this->assertDatabaseHas('miners', [
            'id' => $miner->id,
            'customer_id' => $owner->id,
            'pool_url' => 'stratum+tcp://pool.example.com:3333',
            'worker_name' => 'rig01',
            'status' => 'unreachable',
        ]);
    }

    /**
     * J9 — No pile-up: dispatching the same miner twice queues only one job
     * (ShouldBeUnique), so a slow device can't collect a backlog of jobs.
     */
    public function test_same_miner_is_never_queued_twice(): void
    {
        Queue::fake();
        $miner = Miner::factory()->create();

        PollMinerStatus::dispatch($miner);
        PollMinerStatus::dispatch($miner);

        Queue::assertPushed(PollMinerStatus::class, 1);
    }

    /**
     * J10 — The miners:poll command (run every 5 minutes by the scheduler)
     * queues exactly one job for each miner, on the "polling" queue.
     */
    public function test_poll_command_queues_one_job_per_miner(): void
    {
        Queue::fake();
        $miners = Miner::factory()->count(5)->create();
        $expectedOutput = 'Dispatched polls for 5 miners (miners with a job already queued are skipped).';

        $command = $this->artisan('miners:poll');
        $command->expectsOutput($expectedOutput);
        $command->assertSuccessful();
        $command->run();

        Queue::assertPushed(PollMinerStatus::class, 5);
        Queue::assertPushedOn('polling', PollMinerStatus::class); // own queue, own worker

        foreach ($miners as $miner) {
            Queue::assertPushed(PollMinerStatus::class, function (PollMinerStatus $job) use ($miner) {
                return $job->miner->id === $miner->id;
            });
        }
    }

    /**
     * J11 — A miner deleted after its job was queued: a real worker drops the
     * job quietly (no failed job, no HTTP call) instead of crashing.
     */
    public function test_miner_deleted_before_job_runs_is_dropped_quietly(): void
    {
        config(['queue.default' => 'database']); // use a real queue, not "sync"
        Http::fake();
        $miner = Miner::factory()->create();
        $workerOptions = ['--queue' => 'polling', '--once' => true, '--stop-when-empty' => true];

        PollMinerStatus::dispatch($miner);
        $miner->delete();

        $worker = $this->artisan('queue:work', $workerOptions);
        $worker->assertSuccessful();
        $worker->run();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        Http::assertNothingSent();
    }

    /**
     * J12 — A miner with an IPv6 address is polled at http://[ip]:port/status.
     * Without the brackets the URL is invalid and the job used to crash every round.
     */
    public function test_ipv6_miner_is_polled_with_bracketed_host(): void
    {
        Http::fake(['*' => Http::response(['status' => 'online'])]);
        $miner = Miner::factory()->create(['ip' => '2001:db8::1', 'port' => 4028]);

        PollMinerStatus::dispatchSync($miner);

        $savedStatus = $miner->fresh()->status;
        $this->assertSame(MinerStatus::Online, $savedStatus);
        Http::assertSent(function (Request $request) {
            return $request->url() === 'http://[2001:db8::1]:4028/status';
        });
    }

    /**
     * J13 — A device that answers with a redirect is a failed poll: the
     * redirect is NOT followed (only one request is sent), so a fake or
     * hacked device can't make the server call another host.
     */
    public function test_redirect_is_not_followed_and_marks_unreachable(): void
    {
        $redirectAnswer = Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']);
        Http::fake(['*' => $redirectAnswer]);
        $miner = Miner::factory()->create(['status' => MinerStatus::Online]);

        PollMinerStatus::dispatchSync($miner);

        $savedStatus = $miner->fresh()->status;
        $this->assertSame(MinerStatus::Unreachable, $savedStatus);
        Http::assertSentCount(1);
    }

    /**
     * J14 — An address the HTTP client can't use gives "unreachable"
     * instead of a crashed job.
     */
    public function test_unusable_address_marks_unreachable_instead_of_crashing(): void
    {
        Http::fake(function () {
            throw new InvalidArgumentException('Invalid host');
        });
        $miner = Miner::factory()->create(['status' => MinerStatus::Online]);

        PollMinerStatus::dispatchSync($miner);

        $savedStatus = $miner->fresh()->status;
        $this->assertSame(MinerStatus::Unreachable, $savedStatus);
    }

    /**
     * Guards the job settings that prevent pile-up, so they can't be removed by accident:
     * unique per miner, one try, a 10s kill switch, a 5-minute lock limit, and dropping deleted miners.
     */
    public function test_job_settings_prevent_pile_up(): void
    {
        $miner = Miner::factory()->create();

        $job = new PollMinerStatus($miner);

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame(1, $job->tries);
        $this->assertSame(10, $job->timeout);
        $this->assertSame(300, $job->uniqueFor);
        $this->assertTrue($job->deleteWhenMissingModels);
    }
}
