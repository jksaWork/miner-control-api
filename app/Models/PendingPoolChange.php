<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A requested pool change waiting for the emailed code (step 1 of 2).
 * The miner itself is only changed when this is confirmed.
 *
 * @property int $id
 * @property int $customer_id customer who requested it
 * @property int $miner_id
 * @property string $new_pool_url
 * @property string $new_worker_name
 * @property string $code_hash hash of the 6-digit code, never the code itself
 * @property int $attempts wrong codes tried so far (cancelled at PoolChangeService::MAX_ATTEMPTS)
 * @property Carbon $expires_at
 * @property Carbon|null $confirmed_at set when the code was used
 * @property Carbon|null $cancelled_at set by a newer request, a reassignment or too many wrong codes
 */
class PendingPoolChange extends Model
{
    /**
     * Columns that may be mass assigned (only by PoolChangeService, never from a request directly).
     *
     * @var list<string>
     */
    protected $fillable = [
        'customer_id',
        'new_pool_url',
        'new_worker_name',
        'code_hash',
        'expires_at',
    ];

    /**
     * Never sent in JSON, even if the model is returned by mistake.
     *
     * @var list<string>
     */
    protected $hidden = [
        'code_hash',
    ];

    /**
     * Column casts.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * The miner this change is for.
     *
     * @return BelongsTo<Miner, $this>
     */
    public function miner(): BelongsTo
    {
        return $this->belongsTo(Miner::class);
    }

    /**
     * The customer who requested the change (and received the code).
     *
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Limit a query to changes that were neither confirmed nor cancelled
     * (they may still be expired).
     *
     * @param  Builder<PendingPoolChange>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('confirmed_at')->whereNull('cancelled_at');
    }

    /**
     * Can this change still be confirmed? Not used, not cancelled and not expired.
     */
    public function isUsable(): bool
    {
        return $this->confirmed_at === null
            && $this->cancelled_at === null
            && $this->expires_at->isFuture();
    }
}
