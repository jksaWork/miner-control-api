<?php

namespace Tests\Feature\Customer;

use App\Mail\PoolChangeCodeMail;
use App\Models\Customer;
use App\Models\Miner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * REQUIRED BY THE TASK — the ownership rule (scenarios O1–O5).
 *
 * Only the owner of a miner can see it or change its pool/worker.
 * Another customer always gets 404 (not 403, so miner IDs can't be probed),
 * and nothing is written: no pending change, no email, no audit row.
 */
class PoolChangeOwnershipTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Customer who owns $miner.
     */
    private Customer $owner;

    /**
     * A second, valid customer who must not be able to touch $miner.
     */
    private Customer $intruder;

    /**
     * The owner's miner, already mining to stratum+tcp://pool.example.com:3333 as rig01.
     */
    private Miner $miner;

    /**
     * Mail is faked so tests can check that no code was sent, or read the code that was.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->owner = Customer::factory()->create();
        $this->intruder = Customer::factory()->create();
        $this->miner = Miner::factory()->assignedTo($this->owner)->withPool()->create();
    }

    /**
     * O1 — The miner list only contains the customer's own miners
     * (not another customer's, not unassigned ones).
     */
    public function test_customer_lists_only_own_miners(): void
    {
        Miner::factory()->assignedTo($this->intruder)->create();
        Miner::factory()->create(); // unassigned
        Sanctum::actingAs($this->owner, ['customer']);

        $response = $this->getJson('/api/customer/miners');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $this->miner->id);
    }

    /**
     * O2 — Opening another customer's miner gives a plain 404,
     * the same body as a miner that doesn't exist.
     */
    public function test_customer_cannot_open_another_customers_miner(): void
    {
        Sanctum::actingAs($this->intruder, ['customer']);

        $response = $this->getJson("/api/customer/miners/{$this->miner->id}");

        $response->assertNotFound();
        $response->assertExactJson(['message' => 'Not found.']);
    }

    /**
     * O3 — Requesting a pool change on another customer's miner gives 404,
     * and no pending change, email or audit row is created.
     */
    public function test_customer_cannot_request_change_on_another_customers_miner(): void
    {
        $payload = ['pool_url' => 'stratum+tcp://evil.example.com:3333', 'worker_name' => 'evil'];
        Sanctum::actingAs($this->intruder, ['customer']);

        $response = $this->postJson("/api/customer/miners/{$this->miner->id}/pool-change", $payload);

        $response->assertNotFound();
        $this->assertDatabaseCount('pending_pool_changes', 0);
        $this->assertDatabaseCount('miner_audit_logs', 0);
        Mail::assertNothingOutgoing();
    }

    /**
     * O4 — Even with the correct code, another customer can't confirm the
     * owner's pending change (404). The miner keeps its old pool and no audit row is written.
     *
     * This covers a leaked or forwarded code: the code alone is not enough.
     */
    public function test_customer_cannot_confirm_another_customers_pending_change_even_with_the_code(): void
    {
        $payload = ['pool_url' => 'stratum+tcp://new.example.com:3333', 'worker_name' => 'rig2'];

        // The owner requests a change and receives the code.
        Sanctum::actingAs($this->owner, ['customer']);
        $requestResponse = $this->postJson("/api/customer/miners/{$this->miner->id}/pool-change", $payload);
        $requestResponse->assertAccepted();
        $pendingId = $requestResponse->json('data.id');
        $code = $this->sentCode();

        // The intruder tries to confirm it with the real code.
        Sanctum::actingAs($this->intruder, ['customer']);
        $confirmResponse = $this->postJson("/api/customer/pool-changes/{$pendingId}/confirm", ['code' => $code]);

        $confirmResponse->assertNotFound();
        $this->assertDatabaseHas('miners', [
            'id' => $this->miner->id,
            'pool_url' => 'stratum+tcp://pool.example.com:3333',
            'worker_name' => 'rig01',
        ]);
        $this->assertDatabaseCount('miner_audit_logs', 0);
    }

    /**
     * O5 — An unassigned miner belongs to nobody, so no customer can change it (404).
     */
    public function test_customer_cannot_request_change_on_unassigned_miner(): void
    {
        $freeMiner = Miner::factory()->create();
        $payload = ['pool_url' => 'stratum+tcp://new.example.com:3333', 'worker_name' => 'rig2'];
        Sanctum::actingAs($this->owner, ['customer']);

        $response = $this->postJson("/api/customer/miners/{$freeMiner->id}/pool-change", $payload);

        $response->assertNotFound();
        $this->assertDatabaseCount('pending_pool_changes', 0);
    }

    /**
     * Read the 6-digit code from the faked (queued) confirmation email.
     */
    private function sentCode(): string
    {
        $code = null;

        Mail::assertQueued(PoolChangeCodeMail::class, function (PoolChangeCodeMail $mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        return $code;
    }
}
