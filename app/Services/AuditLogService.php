<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Models\Admin;
use App\Models\Customer;
use App\Models\Miner;
use App\Models\MinerAuditLog;
use Illuminate\Contracts\Pagination\CursorPaginator;

/**
 * The audit trail of miner changes. This is the only class that writes audit rows,
 * so every audited action has the same shape.
 */
class AuditLogService
{
    /**
     * Rows per page on the audit log list.
     */
    private const PER_PAGE = 20;

    /**
     * Write one audit row. Call it inside the same DB transaction as the change
     * itself, so a change is never saved without its audit row.
     *
     * @param  AuditAction  $action  what happened
     * @param  Admin|Customer  $actor  who did it (customer for pool changes, admin for assignments)
     * @param  Miner  $miner  which miner
     * @param  array<string, mixed>|null  $oldValues  values before the change
     * @param  array<string, mixed>  $newValues  values after the change
     * @param  string|null  $ip  client IP of the request
     */
    public function record(
        AuditAction $action,
        Admin|Customer $actor,
        Miner $miner,
        ?array $oldValues,
        array $newValues,
        ?string $ip,
    ): MinerAuditLog {
        $auditLog = new MinerAuditLog([
            'action' => $action,
            'miner_id' => $miner->id,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip' => $ip,
        ]);

        $auditLog->actor()->associate($actor); // sets actor_type ("admin"/"customer") + actor_id
        $auditLog->save();

        return $auditLog;
    }

    /**
     * Audit rows page by page, newest first.
     *
     * Cursor (keyset) pagination: the audit log grows forever, and OFFSET + COUNT(*)
     * would get slower with every row. The cursor seeks straight to `id < last id`
     * using the primary key; responses carry next/prev cursor links instead of page numbers.
     *
     * @param  array{miner_id?: int, action?: string}  $filters  optional filters from the query string
     * @return CursorPaginator<int, MinerAuditLog>
     */
    public function paginate(array $filters): CursorPaginator
    {
        $query = MinerAuditLog::query();

        if (! empty($filters['miner_id'])) {
            $query->where('miner_id', $filters['miner_id']);
        }

        if (! empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }

        $auditLogs = $query->orderByDesc('id')->cursorPaginate(self::PER_PAGE);

        return $auditLogs->withQueryString();
    }
}
