<?php

namespace App\Http\Resources;

use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * JSON shape of an admin, returned by the admin login. Never includes the password.
 *
 * @mixin Admin
 */
class AdminResource extends JsonResource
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
        ];
    }
}
