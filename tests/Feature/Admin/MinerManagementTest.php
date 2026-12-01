<?php

namespace Tests\Feature\Admin;

use App\Enums\MinerStatus;
use App\Models\Admin;
use App\Models\Customer;
use App\Models\Miner;
use App\Models\MinerAuditLog;
use App\Models\PendingPoolChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Admin miner management (scenarios M1–M9): register, update, filter, delete,
 * one record per device, cursor pagination, and the rule that admins can
 * never set a miner's pool or worker.
 */
class MinerManagementTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The logged-in admin (checked as the actor in audit rows).
     */
    private Admin $admin;

    /**
     * Every test runs as a logged-in admin.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = Admin::factory()->create();
        Sanctum::actingAs($this->admin, ['admin']);
    }

    /**
     * M1 — A miner registered without an owner starts unassigned and offline,
     * and nothing is audited (no owner changed).
     */
    public function test_register_a_miner_without_owner(): void
    {
        $payload = ['ip' => '10.0.0.5', 'port' => 4028];

        $response = $this->postJson('/api/admin/miners', $payload);

        $response->assertCreated();
        $response->assertJsonPath('data.customer_id', null);
        $response->assertJsonPath('data.status', 'offline');
        $this->assertDatabaseHas('miners', ['ip' => '10.0.0.5', 'port' => 4028, 'customer_id' => null]);
        $this->assertDatabaseCount('miner_audit_logs', 0);
    }

    /**
     * M2 — Registering a miner with an owner counts as an assignment and writes
     * a miner_assigned audit row, so ownership never changes silently.
     */
    public function test_register_with_owner_is_audited_as_assignment(): void
    {
        $customer = Customer::factory()->create();
        $payload = ['ip' => '10.0.0.5', 'port' => 4028, 'customer_id' => $customer->id];

        $response = $this->postJson('/api/admin/miners', $payload);

        $response->assertCreated();
        $response->assertJsonPath('data.customer.id', $customer->id);

        $minerId = $response->json('data.id');
        $this->assertDatabaseHas('miner_audit_logs', [
            'action' => 'miner_assigned',
            'actor_type' => 'admin',
            'actor_id' => $this->admin->id,
            'miner_id' => $minerId,
        ]);
    }

    /**
     * M3 — An invalid IP and an out-of-range port are rejected (422); nothing is saved.
     */
    public function test_invalid_ip_or_port_returns_422(): void
    {
        $payload = ['ip' => 'not-an-ip', 'port' => 70000];

        $response = $this->postJson('/api/admin/miners', $payload);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['ip', 'port']);
        $this->assertDatabaseCount('miners', 0);
    }

    /**
     * M4 — pool_url / worker_name sent by an admin are ignored on register and update.
     *
     * Security rule: one stolen admin account must not be able to redirect
     * customers' earnings. Only the owner can set these, with the emailed code.
     */
    public function test_admin_cannot_set_pool_or_worker(): void
    {
        $evilPool = ['pool_url' => 'stratum+tcp://evil.example.com:3333', 'worker_name' => 'evil'];
        $registerPayload = ['ip' => '10.0.0.5', 'port' => 4028, ...$evilPool];
        $updatePayload = ['ip' => '10.0.0.6', 'port' => 4028, ...$evilPool];

        $registerResponse = $this->postJson('/api/admin/miners', $registerPayload);
        $registerResponse->assertCreated();
        $minerId = $registerResponse->json('data.id');

        $this->assertDatabaseHas('miners', ['id' => $minerId, 'pool_url' => null, 'worker_name' => null]);

        $updateResponse = $this->putJson("/api/admin/miners/{$minerId}", $updatePayload);
        $updateResponse->assertOk();

        $this->assertDatabaseHas('miners', ['id' => $minerId, 'ip' => '10.0.0.6', 'pool_url' => null, 'worker_name' => null]);
    }

    /**
     * M5 — An admin can change where a miner is reachable (ip/port).
     */
    public function test_update_ip_and_port(): void
    {
        $miner = Miner::factory()->create();
        $payload = ['ip' => '192.168.1.20', 'port' => 8080];

        $response = $this->putJson("/api/admin/miners/{$miner->id}", $payload);

        $response->assertOk();
        $response->assertJsonPath('data.ip', '192.168.1.20');
        $this->assertDatabaseHas('miners', ['id' => $miner->id, 'ip' => '192.168.1.20', 'port' => 8080]);
    }

    /**
     * M6 — List filters return only matching miners: unassigned, by owner,
     * by status. An unknown status value is a 422, not an empty list.
     */
    public function test_list_filters(): void
    {
        $customer = Customer::factory()->create();
        $ownedMiner = Miner::factory()->assignedTo($customer)->create(['status' => MinerStatus::Online]);
        $freeMiner = Miner::factory()->create(['status' => MinerStatus::Offline]);

        $unassignedList = $this->getJson('/api/admin/miners?unassigned=1');
        $customerList = $this->getJson("/api/admin/miners?customer_id={$customer->id}");
        $onlineList = $this->getJson('/api/admin/miners?status=online');
        $badStatusList = $this->getJson('/api/admin/miners?status=exploding');

        $unassignedList->assertJsonCount(1, 'data');
        $unassignedList->assertJsonPath('data.0.id', $freeMiner->id);

        $customerList->assertJsonCount(1, 'data');
        $customerList->assertJsonPath('data.0.id', $ownedMiner->id);

        $onlineList->assertJsonCount(1, 'data');
        $onlineList->assertJsonPath('data.0.id', $ownedMiner->id);

        $badStatusList->assertUnprocessable();
    }

    /**
     * M7 — Deleting a miner removes its pending pool changes (FK cascade)
     * but keeps its audit rows, so the history is never lost.
     */
    public function test_delete_removes_pending_changes_but_keeps_audit_rows(): void
    {
        $customer = Customer::factory()->create();
        $miner = Miner::factory()->create();

        $assignResponse = $this->patchJson("/api/admin/miners/{$miner->id}/assign", ['customer_id' => $customer->id]);
        $assignResponse->assertOk(); // writes 1 audit row

        PendingPoolChange::query()->forceCreate([
            'customer_id' => $customer->id,
            'miner_id' => $miner->id,
            'new_pool_url' => 'stratum+tcp://p.example.com:1',
            'new_worker_name' => 'w',
            'code_hash' => 'x',
            'expires_at' => now()->addMinutes(10),
        ]);

        $deleteResponse = $this->deleteJson("/api/admin/miners/{$miner->id}");

        $deleteResponse->assertNoContent();
        $this->assertDatabaseMissing('miners', ['id' => $miner->id]);
        $this->assertDatabaseMissing('pending_pool_changes', ['miner_id' => $miner->id]);

        $auditRowsLeft = MinerAuditLog::query()->where('miner_id', $miner->id)->count();
        $this->assertSame(1, $auditRowsLeft);
    }

    /**
     * M8 — One record per device: registering an ip:port that already exists
     * is refused (422), so the same machine can't be given to two customers.
     * The same IP on another port is a different device and is allowed.
     */
    public function test_duplicate_ip_and_port_is_rejected(): void
    {
        Miner::factory()->create(['ip' => '10.0.0.5', 'port' => 4028]);
        $sameAddress = ['ip' => '10.0.0.5', 'port' => 4028];
        $otherPort = ['ip' => '10.0.0.5', 'port' => 4029];

        $duplicateResponse = $this->postJson('/api/admin/miners', $sameAddress);
        $otherPortResponse = $this->postJson('/api/admin/miners', $otherPort);

        $duplicateResponse->assertUnprocessable();
        $duplicateResponse->assertJsonValidationErrors('ip');
        $otherPortResponse->assertCreated();
        $this->assertDatabaseCount('miners', 2);
    }

    /**
     * M8 (update) — Moving a miner onto another miner's ip:port is refused;
     * saving a miner with its own unchanged address is fine.
     */
    public function test_update_cannot_take_another_miners_address(): void
    {
        $takenMiner = Miner::factory()->create(['ip' => '10.0.0.5', 'port' => 4028]);
        $miner = Miner::factory()->create(['ip' => '10.0.0.6', 'port' => 4028]);
        $takenAddress = ['ip' => $takenMiner->ip, 'port' => $takenMiner->port];
        $ownAddress = ['ip' => '10.0.0.6', 'port' => 4028];

        $takeOtherResponse = $this->putJson("/api/admin/miners/{$miner->id}", $takenAddress);
        $keepOwnResponse = $this->putJson("/api/admin/miners/{$miner->id}", $ownAddress);

        $takeOtherResponse->assertUnprocessable();
        $takeOtherResponse->assertJsonValidationErrors('ip');
        $keepOwnResponse->assertOk();
    }

    /**
     * M9 — The miner list and the audit log use cursor (keyset) pagination:
     * the response has a next_cursor and no total, so deep pages stay fast on big tables.
     */
    public function test_large_lists_use_cursor_pagination(): void
    {
        Miner::factory()->count(21)->create();

        $firstPage = $this->getJson('/api/admin/miners');

        $firstPage->assertOk();
        $firstPage->assertJsonCount(20, 'data');
        $firstPage->assertJsonMissingPath('meta.total');

        $nextCursor = $firstPage->json('meta.next_cursor');
        $this->assertNotNull($nextCursor);

        $secondPage = $this->getJson("/api/admin/miners?cursor={$nextCursor}");
        $secondPage->assertJsonCount(1, 'data');

        $auditLogPage = $this->getJson('/api/admin/audit-logs');
        $auditLogPage->assertOk();
        $auditLogPage->assertJsonStructure(['meta' => ['next_cursor', 'prev_cursor']]);
    }
}
