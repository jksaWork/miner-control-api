<?php

namespace App\Models;

use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * A customer who rents miners. Sees only their own miners and changes their
 * pool/worker. Logs in through /api/customer/login; its tokens carry the
 * "customer" ability.
 *
 * Admins and customers are separate tables with no link between them.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password
 */
class Customer extends Authenticatable
{
    /** @use HasFactory<CustomerFactory> */
    use HasApiTokens, HasFactory;

    /**
     * Columns that may be filled from request data.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * Never included when the model is turned into JSON.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
    ];

    /**
     * Column casts. `password` is hashed automatically when it is set.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
        ];
    }

    /**
     * Miners this customer owns. Customer endpoints always query through this
     * relation, so another customer's miner is simply "not found".
     *
     * @return HasMany<Miner, $this>
     */
    public function miners(): HasMany
    {
        return $this->hasMany(Miner::class);
    }
}
