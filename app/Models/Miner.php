<?php

namespace App\Models;

use App\Enums\MinerStatus;
use Database\Factories\MinerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A physical mining machine installed in the facility.
 *
 * @property int $id
 * @property int|null $customer_id null = not assigned to a customer yet
 * @property string $ip
 * @property int $port
 * @property string|null $pool_url set only by the owner, through the confirmed flow
 * @property string|null $worker_name set only by the owner, through the confirmed flow
 * @property MinerStatus $status written only by the polling job
 */
class Miner extends Model
{
    /** @use HasFactory<MinerFactory> */
    use HasFactory;

    /**
     * Columns that may be filled from request data: only ip and port.
     *
     * customer_id, pool_url, worker_name and status are set explicitly by services
     * (assign, confirmed pool change, polling), never from a request.
     *
     * @var list<string>
     */
    protected $fillable = [
        'ip',
        'port',
    ];

    /**
     * Default values for a new model (same as the DB defaults).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'offline',
    ];

    /**
     * Column casts.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'status' => MinerStatus::class,
        ];
    }

    /**
     * The customer who owns this miner (null when unassigned).
     *
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Pool changes requested for this miner, waiting for (or past) confirmation.
     *
     * @return HasMany<PendingPoolChange, $this>
     */
    public function pendingPoolChanges(): HasMany
    {
        return $this->hasMany(PendingPoolChange::class);
    }
}
