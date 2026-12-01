<?php

namespace App\Services;

use App\Exceptions\CustomerHasMinersException;
use App\Models\Customer;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Admin customer management: list, create, show, update, delete.
 */
class CustomerService
{
    /**
     * Rows per page on the customer list.
     */
    private const PER_PAGE = 20;

    /**
     * Customers page by page, with how many miners each owns.
     *
     * @param  string|null  $search  optional start of the name or email
     * @return LengthAwarePaginator<int, Customer>
     */
    public function paginate(?string $search): LengthAwarePaginator
    {
        $query = Customer::query()->withCount('miners');

        if (filled($search)) {
            $this->whereNameOrEmailStartsWith($query, $search);
        }

        $customers = $query->orderBy('id')->paginate(self::PER_PAGE);

        return $customers->withQueryString();
    }

    /**
     * One customer, with their miner count.
     *
     * @param  int  $id  customer id from the URL
     */
    public function find(int $id): Customer
    {
        $customer = Customer::query()->withCount('miners')->findOrFail($id);

        return $customer;
    }

    /**
     * Create a customer account.
     *
     * @param  array{name: string, email: string, password: string}  $data  validated input
     */
    public function create(array $data): Customer
    {
        $customer = Customer::query()->create($data); // the model cast hashes the password

        $customer->loadCount('miners');

        return $customer;
    }

    /**
     * Update name/email, and the password only when a new one was sent.
     *
     * A new password logs the customer out everywhere (all access and refresh
     * tokens are deleted): when an admin resets a compromised account, a stolen
     * refresh token must stop working at once, not after 7 days.
     *
     * @param  int  $id  customer id from the URL
     * @param  array{name: string, email: string, password?: string|null}  $data  validated input
     */
    public function update(int $id, array $data): Customer
    {
        $customer = $this->find($id);

        // An empty password means "keep the current one".
        $passwordChanged = ! empty($data['password']);
        if (! $passwordChanged) {
            unset($data['password']);
        }

        DB::transaction(function () use ($customer, $data, $passwordChanged) {
            $customer->fill($data);
            $customer->save();

            if ($passwordChanged) {
                $customer->tokens()->delete();
            }
        });

        return $customer;
    }

    /**
     * Delete a customer and all their tokens.
     *
     * @param  int  $id  customer id from the URL
     *
     * @throws CustomerHasMinersException when the customer still owns miners (HTTP 409)
     */
    public function delete(int $id): void
    {
        $customer = $this->find($id);

        // Also enforced by the DB (miners.customer_id is restrictOnDelete).
        $ownsMiners = $customer->miners()->exists();
        if ($ownsMiners) {
            throw new CustomerHasMinersException;
        }

        DB::transaction(function () use ($customer) {
            $customer->tokens()->delete(); // tokens are polymorphic, so no FK cascade removes them
            $customer->delete();
        });
    }

    /**
     * Keep customers whose name or email STARTS with the search text.
     *
     * A prefix match ("ali" finds "Alice" and "alice@...") lets MySQL use the
     * name and email indexes; a leading % would scan the whole table.
     * % and _ typed by the admin are escaped, so they are matched literally.
     *
     * @param  Builder  $query  the customer query to narrow
     * @param  string  $search  text typed by the admin
     */
    private function whereNameOrEmailStartsWith(Builder $query, string $search): void
    {
        $escapedSearch = addcslashes($search, '\%_');
        $prefixPattern = $escapedSearch.'%';

        $query->where(function (Builder $query) use ($prefixPattern) {
            $query->where('name', 'like', $prefixPattern);
            $query->orWhere('email', 'like', $prefixPattern);
        });
    }
}
