<?php

namespace App\Http\Resources;

use App\Models\MinerAuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * JSON shape of one audit row: who, what, which miner, old/new values, IP, time.
 *
 * @mixin MinerAuditLog
 */
class AuditLogResource extends JsonResource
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
            'action' => $this->action,
            'actor_type' => $this->actor_type, // "admin" or "customer"
            'actor_id' => $this->actor_id,
            'miner_id' => $this->miner_id,
            'old_values' => $this->old_values,
            'new_values' => $this->new_values,
            'ip' => $this->ip,
            'created_at' => $this->created_at,
        ];
    }
}
