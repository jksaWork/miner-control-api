<?php

namespace App\Http\Resources;

use App\Models\PendingPoolChange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Never exposes the code or its hash.
 *
 * @mixin PendingPoolChange
 */
class PendingPoolChangeResource extends JsonResource
{
    /**
     * The public fields of one item. Anything not listed here is never sent.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'miner_id' => $this->miner_id,
            'new_pool_url' => $this->new_pool_url,
            'new_worker_name' => $this->new_worker_name,
            'expires_at' => $this->expires_at,
            'message' => 'A confirmation code was sent to your email.',
        ];
    }
}
