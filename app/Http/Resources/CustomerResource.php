<?php

namespace App\Http\Resources;

use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * JSON shape of a customer (admin API and customer login). Never includes the password.
 *
 * @mixin Customer
 */
class CustomerResource extends JsonResource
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
            'name' => $this->name,
            'email' => $this->email,
            'miners_count' => $this->whenCounted('miners'),
            'created_at' => $this->created_at,
        ];
    }
}
