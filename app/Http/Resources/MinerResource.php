<?php

namespace App\Http\Resources;

use App\Models\Miner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * JSON shape of a miner (admin and customer API).
 *
 * @mixin Miner
 */
class MinerResource extends JsonResource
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
            'ip' => $this->ip,
            'port' => $this->port,
            'pool_url' => $this->pool_url,
            'worker_name' => $this->worker_name,
            'status' => $this->status,
            'customer_id' => $this->customer_id,
            // Admin endpoints load the owner; customer endpoints don't need it.
            'customer' => $this->whenLoaded('customer', fn () => $this->ownerSummary()),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * The owner's id, name and email, or null when the miner is unassigned.
     *
     * @return array{id: int, name: string, email: string}|null
     */
    private function ownerSummary(): ?array
    {
        $owner = $this->customer;

        if ($owner === null) {
            return null;
        }

        return [
            'id' => $owner->id,
            'name' => $owner->name,
            'email' => $owner->email,
        ];
    }
}
