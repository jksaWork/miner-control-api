<?php

namespace Tests\Feature\Admin;

use App\Mail\PoolChangeCodeMail;
use App\Models\Admin;
use App\Models\Customer;
use App\Models\Miner;
use App\Models\MinerAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Assigning miners to customers and taking them back (scenarios S1–S5).
 *
 * The new owner can redirect a miner's earnings, so every ownership change
 * must be audited, and the previous owner must lose access immediately,
 * including any pool-change code they already received.
 */
class MinerAssignmentTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The admin doing the assignments (checked as the actor in audit rows).
     */
    private Admin $admin;

    /**
     * Mail is faked so tests can read the emailed code instead of sending it.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->admin = Admin::factory()->create();
    }

    /**
     * S1 — Assigning sets the owner and writes a full audit row:
     * action, admin as actor, old owner (none) → new owner, and the IP.
     */
    public function test_assign_sets_owner_and_writes_audit_row(): void
    {
        $customer = Customer::factory()->create();
        $miner = Miner::factory()->create();
        $payload = ['customer_id' => $customer->id];
        Sanctum::actingAs($this->admin, ['admin']);

        $response = $this->patchJson("/api/admin/miners/{$miner->id}/assign", $payload);

        $response->assertOk();
        $response->assertJsonPath('data.customer.id', $customer->id);
        $this->assertDatabaseHas('miners', ['id' => $miner->id, 'customer_id' => $customer->id]);

        $auditLog = MinerAuditLog::query()->sole();
        $this->assertSame('miner_assigned', $auditLog->action->value);
        $this->assertSame('admin', $auditLog->actor_type);
        $this->assertSame($this->admin->id, $auditLog->actor_id);
        $this->assertSame(['customer_id' => null], $auditLog->old_values);
        $this->assertSame(['customer_id' => $customer->id], $auditLog->new_values);
        $this->assertNotNull($auditLog->ip);
    }

    /**
     * S2 — A miner can only be given to an existing customer: a missing or
     * unknown customer_id is rejected (422) and nothing changes.
     */
    public function test_assign_without_valid_customer_returns_422(): void
    {
        $miner = Miner::factory()->create();
        $assignUrl = "/api/admin/miners/{$miner->id}/assign";
        Sanctum::actingAs($this->admin, ['admin']);

        $missingCustomerResponse = $this->patchJson($assignUrl, []);
        $unknownCustomerResponse = $this->patchJson($assignUrl, ['customer_id' => 999999]);

        $missingCustomerResponse->assertUnprocessable();
        $missingCustomerResponse->assertJsonValidationErrors('customer_id');
        $unknownCustomerResponse->assertUnprocessable();
        $unknownCustomerResponse->assertJsonValidationErrors('customer_id');
        $this->assertDatabaseHas('miners', ['id' => $miner->id, 'customer_id' => null]);
        $this->assertDatabaseCount('miner_audit_logs', 0);
    }

    /**
     * S3 — Reassigning a miner cancels the old owner's open pool change.
     *
     * Steps: the old owner requests a change and gets a code; the admin
     * reassigns the miner; the old owner then tries the code. It must fail
     * (422) and the miner's pool must stay as it was.
     */
    public function test_reassign_cancels_old_owners_pending_change(): void
    {
        $oldOwner = Customer::factory()->create();
        $newOwner = Customer::factory()->create();
        $miner = Miner::factory()->assignedTo($oldOwner)->withPool()->create();
        $poolChangePayload = ['pool_url' => 'stratum+tcp://new.example.com:3333', 'worker_name' => 'rig99'];

        // 1. The old owner requests a change and receives a code.
        Sanctum::actingAs($oldOwner, ['customer']);
        $requestResponse = $this->postJson("/api/customer/miners/{$miner->id}/pool-change", $poolChangePayload);
        $requestResponse->assertAccepted();
        $pendingId = $requestResponse->json('data.id');
        $code = $this->sentCode();

        // 2. The admin gives the miner to someone else.
        Sanctum::actingAs($this->admin, ['admin']);
        $assignResponse = $this->patchJson("/api/admin/miners/{$miner->id}/assign", ['customer_id' => $newOwner->id]);
        $assignResponse->assertOk();
        $this->assertDatabaseMissing('pending_pool_changes', ['id' => $pendingId, 'cancelled_at' => null]);

        // 3. The old owner's code no longer works.
        Sanctum::actingAs($oldOwner, ['customer']);
        $confirmResponse = $this->postJson("/api/customer/pool-changes/{$pendingId}/confirm", ['code' => $code]);
        $confirmResponse->assertUnprocessable();

        $this->assertDatabaseHas('miners', ['id' => $miner->id, 'pool_url' => 'stratum+tcp://pool.example.com:3333']);
    }

    /**
     * S4 — Unassigning clears the owner and writes a miner_unassigned audit row
     * (old owner → none).
     */
    public function test_unassign_clears_owner_and_is_audited(): void
    {
        $customer = Customer::factory()->create();
        $miner = Miner::factory()->assignedTo($customer)->create();
        Sanctum::actingAs($this->admin, ['admin']);

        $response = $this->patchJson("/api/admin/miners/{$miner->id}/unassign");

        $response->assertOk();
        $response->assertJsonPath('data.customer_id', null);
        $this->assertDatabaseHas('miners', ['id' => $miner->id, 'customer_id' => null]);

        $auditLog = MinerAuditLog::query()->sole();
        $this->assertSame('miner_unassigned', $auditLog->action->value);
        $this->assertSame(['customer_id' => $customer->id], $auditLog->old_values);
        $this->assertSame(['customer_id' => null], $auditLog->new_values);
    }

    /**
     * S5 — After unassign, the old owner can't even see the miner any more (404).
     */
    public function test_old_owner_gets_404_after_unassign(): void
    {
        $customer = Customer::factory()->create();
        $miner = Miner::factory()->assignedTo($customer)->create();

        Sanctum::actingAs($this->admin, ['admin']);
        $unassignResponse = $this->patchJson("/api/admin/miners/{$miner->id}/unassign");
        $unassignResponse->assertOk();

        Sanctum::actingAs($customer, ['customer']);
        $showResponse = $this->getJson("/api/customer/miners/{$miner->id}");
        $showResponse->assertNotFound();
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
