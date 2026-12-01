<?php

namespace App\Models;

use App\Enums\AuditAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * One audit row: who did what to which miner, the old and new values,
 * from which IP and when. Written only by AuditLogService::record().
 *
 * "Who" can be an admin (assign/unassign) or a customer (pool change),
 * so it is stored as actor_type ("admin" | "customer") + actor_id.
 *
 * The table has no foreign keys on purpose, so history survives when a
 * miner, customer or admin is deleted.
 *
 * @property int $id
 * @property AuditAction $action
 * @property string $actor_type "admin" or "customer"
 * @property int $actor_id id in the admins or customers table
 * @property int $miner_id
 * @property array<string, mixed>|null $old_values
 * @property array<string, mixed> $new_values
 * @property string|null $ip
 * @property Carbon $created_at
 */
class MinerAuditLog extends Model
{
    /**
     * Audit rows are written once and never updated, so there is no updated_at column.
     */
    public const UPDATED_AT = null;

    /**
     * Columns filled by AuditLogService::record().
     *
     * @var list<string>
     */
    protected $fillable = [
        'action',
        'miner_id',
        'old_values',
        'new_values',
        'ip',
    ];

    /**
     * Column casts. old/new values are stored as JSON.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => AuditAction::class,
            'old_values' => 'array',
            'new_values' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * The admin or customer who did it (may be null if that account was deleted since).
     *
     * @return MorphTo<Model, $this>
     */
    public function actor(): MorphTo
    {
        return $this->morphTo();
    }
}
