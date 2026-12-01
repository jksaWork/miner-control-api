<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\Miner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Admin customer management (scenarios C1–C10): create, list/search, show,
 * update, delete, and the rules that keep passwords and tokens safe.
 */
class CustomerManagementTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every test runs as a logged-in admin.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $admin = Admin::factory()->create();
        Sanctum::actingAs($admin, ['admin']);
    }

    /**
     * C1 — An admin creates a customer. The row goes into the customers table
     * and the password is stored hashed, never as plain text.
     */
    public function test_admin_creates_a_customer(): void
    {
        $payload = [
            'name' => 'New Customer',
            'email' => 'new@example.com',
            'password' => 'secret-password',
        ];

        $response = $this->postJson('/api/admin/customers', $payload);

        $response->assertCreated();
        $response->assertJsonPath('data.email', 'new@example.com');
        $response->assertJsonPath('data.miners_count', 0);

        $customer = Customer::query()->where('email', 'new@example.com')->firstOrFail();
        $this->assertNotSame('secret-password', $customer->password);
        $this->assertTrue(Hash::check('secret-password', $customer->password));
        $this->assertDatabaseCount('admins', 1); // only the logged-in admin: no admin was created
    }

    /**
     * C2 — A duplicate email and a too-short password are both rejected with 422 field errors.
     */
    public function test_duplicate_email_or_short_password_returns_422(): void
    {
        $existingCustomer = Customer::factory()->create();
        $payload = ['name' => 'X', 'email' => $existingCustomer->email, 'password' => 'short'];

        $response = $this->postJson('/api/admin/customers', $payload);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['email', 'password']);
    }

    /**
     * C3 — The list searches name/email, is paginated, and includes how many
     * miners each customer owns.
     */
    public function test_list_is_searchable_paginated_and_counts_miners(): void
    {
        $alice = Customer::factory()->create(['name' => 'Alice Smith', 'email' => 'alice@example.com']);
        Customer::factory()->create(['name' => 'Bob Jones', 'email' => 'bob@example.com']);
        Miner::factory()->count(2)->assignedTo($alice)->create();

        $response = $this->getJson('/api/admin/customers?search=alice');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $alice->id);
        $response->assertJsonPath('data.0.miners_count', 2);
        $response->assertJsonStructure(['data', 'links', 'meta' => ['current_page', 'total']]);
    }

    /**
     * C4 — Show and update work, and updating without a password keeps the old one.
     */
    public function test_show_and_update_a_customer_keeps_password_when_not_sent(): void
    {
        $customer = Customer::factory()->create();
        $oldPasswordHash = $customer->password;
        $payload = ['name' => 'Renamed', 'email' => $customer->email];

        $showResponse = $this->getJson("/api/admin/customers/{$customer->id}");
        $updateResponse = $this->putJson("/api/admin/customers/{$customer->id}", $payload);

        $showResponse->assertOk();
        $showResponse->assertJsonPath('data.id', $customer->id);
        $updateResponse->assertOk();
        $updateResponse->assertJsonPath('data.name', 'Renamed');
        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'name' => 'Renamed', 'password' => $oldPasswordHash]);
    }

    /**
     * C5 — An unknown customer ID gives the same plain 404 on show, update and delete.
     */
    public function test_unknown_customer_returns_404(): void
    {
        $unknownUrl = '/api/admin/customers/999999';
        $payload = ['name' => 'X', 'email' => 'x@example.com'];

        $showResponse = $this->getJson($unknownUrl);
        $updateResponse = $this->putJson($unknownUrl, $payload);
        $deleteResponse = $this->deleteJson($unknownUrl);

        $showResponse->assertNotFound();
        $showResponse->assertExactJson(['message' => 'Not found.']);
        $updateResponse->assertNotFound();
        $deleteResponse->assertNotFound();
    }

    /**
     * C6 — A customer who still owns miners can't be deleted (409) and is kept.
     */
    public function test_customer_with_miners_cannot_be_deleted(): void
    {
        $customer = Customer::factory()->create();
        Miner::factory()->assignedTo($customer)->create();

        $response = $this->deleteJson("/api/admin/customers/{$customer->id}");

        $response->assertConflict();
        $response->assertJsonPath('message', 'This customer still has miners. Unassign them first.');
        $this->assertDatabaseHas('customers', ['id' => $customer->id]);
    }

    /**
     * C7 — A customer without miners is deleted together with their tokens,
     * so a token stolen earlier stops working too.
     */
    public function test_customer_without_miners_is_deleted_with_tokens(): void
    {
        $customer = Customer::factory()->create();
        $customer->createToken('customer-api', ['customer']);

        $response = $this->deleteJson("/api/admin/customers/{$customer->id}");

        $response->assertNoContent();
        $this->assertDatabaseMissing('customers', ['id' => $customer->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_type' => 'customer', 'tokenable_id' => $customer->id]);
    }

    /**
     * C8 — The password (even hashed) never appears in a response.
     */
    public function test_responses_never_contain_the_password(): void
    {
        $customer = Customer::factory()->create();

        $showResponse = $this->getJson("/api/admin/customers/{$customer->id}");
        $listResponse = $this->getJson('/api/admin/customers');

        $showResponse->assertJsonMissingPath('data.password');
        $listResponse->assertJsonMissingPath('data.0.password');
    }

    /**
     * C9 — Setting a new password logs the customer out everywhere: all their
     * access and refresh tokens are deleted, so a stolen token stops working at once.
     */
    public function test_new_password_revokes_all_customer_tokens(): void
    {
        $customer = Customer::factory()->create();
        $customer->createToken('access:s1', ['customer']);
        $customer->createToken('refresh:s1', ['customer-refresh']);
        $payload = ['name' => $customer->name, 'email' => $customer->email, 'password' => 'brand-new-password'];

        $response = $this->putJson("/api/admin/customers/{$customer->id}", $payload);

        $response->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_type' => 'customer', 'tokenable_id' => $customer->id]);
    }

    /**
     * C9 (no password) — Updating only the name keeps the customer's tokens.
     */
    public function test_update_without_password_keeps_tokens(): void
    {
        $customer = Customer::factory()->create();
        $customer->createToken('access:s1', ['customer']);
        $payload = ['name' => 'Renamed', 'email' => $customer->email];

        $response = $this->putJson("/api/admin/customers/{$customer->id}", $payload);

        $response->assertOk();
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_type' => 'customer', 'tokenable_id' => $customer->id]);
    }

    /**
     * C10 — Search matches the START of the name or email (so it can use an
     * index), and % / _ typed in the search are matched literally, not as wildcards.
     */
    public function test_search_is_a_prefix_match_without_wildcards(): void
    {
        Customer::factory()->create(['name' => 'Alice Smith', 'email' => 'alice@example.com']);

        $prefixSearch = $this->getJson('/api/admin/customers?search=ali');
        $middleOfNameSearch = $this->getJson('/api/admin/customers?search=smith');
        $wildcardSearch = $this->getJson('/api/admin/customers?search=%25'); // "%" URL-encoded

        $prefixSearch->assertJsonCount(1, 'data');
        $middleOfNameSearch->assertJsonCount(0, 'data'); // not at the start
        $wildcardSearch->assertJsonCount(0, 'data');     // "%" is not "match all"
    }
}
