<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Models\Admin;
use App\Models\Customer;
use App\Models\Miner;
use App\Models\PendingPoolChange;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Miner management for admins (register, update, delete, assign, unassign)
 * and read-only access for customers (their own miners only).
 */
class MinerService
{
    /**
     * Rows per page on every miner list.
     */
    private const PER_PAGE = 20;

    /**
     * @param  AuditLogService  $auditLogService  writes the assign/unassign audit rows
     */
    public function __construct(private readonly AuditLogService $auditLogService) {}

    // ---------------------------------------------------------------- admin

    /**
     * All miners page by page, with their owner.
     * Cursor (keyset) pagination on id, so deep pages stay fast on a large fleet.
     *
     * @param  array{customer_id?: int, status?: string, unassigned?: bool}  $filters  optional filters from the query string
     * @return CursorPaginator<int, Miner>
     */
    public function paginateAll(array $filters): CursorPaginator
    {
        $query = Miner::query()->with('customer'); // load owners in one query (no N+1)

        if (! empty($filters['customer_id'])) {
            $query->where('customer_id', $filters['customer_id']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['unassigned'])) {
            $query->whereNull('customer_id');
        }

        $miners = $query->orderBy('id')->cursorPaginate(self::PER_PAGE);

        return $miners->withQueryString();
    }

    /**
     * One miner with its owner (admin view).
     *
     * @param  int  $id  miner id from the URL
     */
    public function find(int $id): Miner
    {
        $miner = Miner::query()->with('customer')->findOrFail($id);

        return $miner;
    }

    /**
     * Register a miner installed in the facility.
     *
     * Pool/worker are never set here: only the owner can set them, through
     * the confirmed flow. Registering with an owner counts as an assignment
     * and is audited.
     *
     * @param  array{ip: string, port: int, customer_id?: int|null}  $data  validated input
     * @param  Admin  $admin  the admin doing it (for the audit row)
     * @param  string|null  $ip  client IP (for the audit row)
     *
     * @throws ValidationException when the ip:port is already registered
     */
    public function register(array $data, Admin $admin, ?string $ip): Miner
    {
        try {
            $miner = DB::transaction(function () use ($data, $admin, $ip) {
                $newMiner = Miner::query()->create([
                    'ip' => $data['ip'],
                    'port' => $data['port'],
                ]);

                if (empty($data['customer_id'])) {
                    return $newMiner->load('customer');
                }

                return $this->assign($newMiner->id, $data['customer_id'], $admin, $ip);
            });
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicateAddressError();
        }

        return $miner;
    }

    /**
     * Change where the miner is reachable. Only ip and port can change here.
     *
     * @param  int  $id  miner id from the URL
     * @param  array{ip: string, port: int}  $data  validated input
     *
     * @throws ValidationException when the new ip:port belongs to another miner
     */
    public function update(int $id, array $data): Miner
    {
        $miner = $this->find($id);

        $miner->ip = $data['ip'];
        $miner->port = $data['port'];

        try {
            $miner->save();
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicateAddressError();
        }

        return $miner;
    }

    /**
     * Delete a miner. Its pending changes go with it (FK cascade);
     * its audit rows stay (the audit table has no FK).
     *
     * @param  int  $id  miner id from the URL
     */
    public function delete(int $id): void
    {
        $miner = Miner::query()->findOrFail($id);

        $miner->delete();
    }

    /**
     * Give a miner to a customer.
     *
     * The new owner can redirect the miner's earnings, so this is audited,
     * and any open pool-change code of the previous owner stops working.
     *
     * @param  int  $minerId  miner id from the URL
     * @param  int  $customerId  the new owner
     * @param  Admin  $admin  the admin doing it (for the audit row)
     * @param  string|null  $ip  client IP (for the audit row)
     */
    public function assign(int $minerId, int $customerId, Admin $admin, ?string $ip): Miner
    {
        $customer = Customer::query()->findOrFail($customerId);

        $miner = $this->changeOwner($minerId, $customer, AuditAction::MinerAssigned, $admin, $ip);

        return $miner;
    }

    /**
     * Take a miner away from its customer. Audited; open codes stop working.
     *
     * @param  int  $minerId  miner id from the URL
     * @param  Admin  $admin  the admin doing it (for the audit row)
     * @param  string|null  $ip  client IP (for the audit row)
     */
    public function unassign(int $minerId, Admin $admin, ?string $ip): Miner
    {
        $noOwner = null;

        $miner = $this->changeOwner($minerId, $noOwner, AuditAction::MinerUnassigned, $admin, $ip);

        return $miner;
    }

    // ------------------------------------------------------------- customer

    /**
     * The customer's own miners, page by page.
     *
     * @param  Customer  $customer  the logged-in customer
     * @return LengthAwarePaginator<int, Miner>
     */
    public function paginateForCustomer(Customer $customer): LengthAwarePaginator
    {
        $miners = $customer->miners()->orderBy('id')->paginate(self::PER_PAGE);

        return $miners;
    }

    /**
     * One of the customer's own miners. Another customer's miner gives 404
     * (not 403), so miner IDs can't be probed.
     *
     * @param  Customer  $customer  the logged-in customer
     * @param  int  $id  miner id from the URL
     */
    public function findForCustomer(Customer $customer, int $id): Miner
    {
        $miner = $customer->miners()->findOrFail($id);

        return $miner;
    }

    // -------------------------------------------------------------- private

    /**
     * Shared by assign/unassign: in one transaction, cancel open pool changes,
     * set the new owner and write the audit row.
     *
     * @param  int  $minerId  miner to change
     * @param  Customer|null  $newOwner  new owner, or null to unassign
     * @param  AuditAction  $action  MinerAssigned or MinerUnassigned
     * @param  Admin  $admin  the admin doing it
     * @param  string|null  $ip  client IP
     */
    private function changeOwner(int $minerId, ?Customer $newOwner, AuditAction $action, Admin $admin, ?string $ip): Miner
    {
        return DB::transaction(function () use ($minerId, $newOwner, $action, $admin, $ip) {
            // Lock order everywhere: miner row first, then its pending changes
            // (same as PoolChangeService), so the two can't deadlock.
            $miner = Miner::query()->lockForUpdate()->findOrFail($minerId);

            $oldValues = ['customer_id' => $miner->customer_id];
            $newValues = ['customer_id' => $newOwner?->id];

            // The previous owner's open codes must stop working.
            PendingPoolChange::query()
                ->where('miner_id', $miner->id)
                ->open()
                ->update(['cancelled_at' => now()]);

            $miner->customer_id = $newOwner?->id;
            $miner->save();

            $this->auditLogService->record($action, $admin, $miner, $oldValues, $newValues, $ip);

            return $miner->load('customer');
        });
    }

    /**
     * The 422 error for an ip:port that is already registered. Same message as
     * the FormRequest rule; this one covers two requests racing past that rule
     * and hitting the unique (ip, port) index.
     */
    private function duplicateAddressError(): ValidationException
    {
        $errors = ['ip' => 'A miner with this IP and port is already registered.'];

        return ValidationException::withMessages($errors);
    }
}
