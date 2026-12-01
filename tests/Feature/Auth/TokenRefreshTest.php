<?php

namespace Tests\Feature\Auth;

use App\Models\Admin;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Refresh tokens for admins and customers (scenarios R1–R9).
 *
 * Login gives a short access token (15 min) and a long refresh token (7 days).
 * Proves that each kind of token only does its own job, that a refresh token
 * works once (rotation), that admin and customer refresh tokens can't be mixed,
 * and that logout on one device doesn't log out the others.
 */
class TokenRefreshTest extends TestCase
{
    use RefreshDatabase;

    /**
     * R1 — An admin refresh token gives a new token pair. The new access token
     * works on the admin API.
     */
    public function test_admin_refresh_returns_a_new_working_token_pair(): void
    {
        $admin = Admin::factory()->create();
        $login = $this->loginAdmin($admin);
        $refreshToken = $login->json('refresh_token');
        $oldAccessToken = $login->json('access_token');

        $refreshed = $this->withToken($refreshToken)->postJson('/api/admin/refresh');

        $refreshed->assertOk();
        $refreshed->assertJsonPath('data.id', $admin->id);
        $refreshed->assertJsonStructure(['access_token', 'access_token_expires_at', 'refresh_token', 'refresh_token_expires_at']);

        $newAccessToken = $refreshed->json('access_token');
        $this->assertNotSame($oldAccessToken, $newAccessToken);

        $apiCall = $this->withFreshToken($newAccessToken)->getJson('/api/admin/customers');
        $apiCall->assertOk();
    }

    /**
     * R2 — A customer refresh token gives a new token pair. The new access token
     * works on the customer API.
     */
    public function test_customer_refresh_returns_a_new_working_token_pair(): void
    {
        $customer = Customer::factory()->create();
        $login = $this->loginCustomer($customer);
        $refreshToken = $login->json('refresh_token');

        $refreshed = $this->withToken($refreshToken)->postJson('/api/customer/refresh');

        $refreshed->assertOk();
        $refreshed->assertJsonPath('data.id', $customer->id);

        $newAccessToken = $refreshed->json('access_token');
        $apiCall = $this->withFreshToken($newAccessToken)->getJson('/api/customer/miners');
        $apiCall->assertOk();
    }

    /**
     * R3 — Rotation: a refresh token works once. Using it again gives 401, and
     * the session's old access token is revoked too. Still exactly one token
     * pair exists afterwards.
     */
    public function test_refresh_token_works_only_once_and_old_access_token_is_revoked(): void
    {
        $admin = Admin::factory()->create();
        $login = $this->loginAdmin($admin);
        $refreshToken = $login->json('refresh_token');
        $oldAccessToken = $login->json('access_token');

        $firstRefresh = $this->withToken($refreshToken)->postJson('/api/admin/refresh');
        $firstRefresh->assertOk();

        $secondRefresh = $this->withFreshToken($refreshToken)->postJson('/api/admin/refresh');
        $secondRefresh->assertUnauthorized();

        $oldAccessCall = $this->withFreshToken($oldAccessToken)->getJson('/api/admin/customers');
        $oldAccessCall->assertUnauthorized();

        $this->assertDatabaseCount('personal_access_tokens', 2);
    }

    /**
     * R4 — A refresh token can't call the API (403): if one leaks, it can't be
     * used to read or change anything directly.
     */
    public function test_refresh_token_cannot_call_the_api(): void
    {
        $customer = Customer::factory()->create();
        $login = $this->loginCustomer($customer);
        $refreshToken = $login->json('refresh_token');

        $apiCall = $this->withToken($refreshToken)->getJson('/api/customer/miners');

        $apiCall->assertForbidden();
    }

    /**
     * R5 — An access token can't be used to refresh (403): only the refresh token can.
     */
    public function test_access_token_cannot_refresh(): void
    {
        $admin = Admin::factory()->create();
        $login = $this->loginAdmin($admin);
        $accessToken = $login->json('access_token');

        $refreshCall = $this->withToken($accessToken)->postJson('/api/admin/refresh');

        $refreshCall->assertForbidden();
    }

    /**
     * R6 — Admin and customer refresh tokens can't be mixed: a customer refresh
     * token on the admin refresh endpoint gets 403, so a customer can never get an admin token.
     */
    public function test_customer_refresh_token_cannot_refresh_on_the_admin_endpoint(): void
    {
        $customer = Customer::factory()->create();
        $login = $this->loginCustomer($customer);
        $customerRefreshToken = $login->json('refresh_token');

        $refreshCall = $this->withToken($customerRefreshToken)->postJson('/api/admin/refresh');

        $refreshCall->assertForbidden();
        $this->assertDatabaseCount('personal_access_tokens', 2); // nothing new was issued
    }

    /**
     * R7 — A refresh token expires after 7 days; after that the user must log in again.
     */
    public function test_refresh_token_expires_after_7_days(): void
    {
        $customer = Customer::factory()->create();
        $login = $this->loginCustomer($customer);
        $refreshToken = $login->json('refresh_token');

        $this->travel(8)->days();
        $refreshCall = $this->withToken($refreshToken)->postJson('/api/customer/refresh');

        $refreshCall->assertUnauthorized();
    }

    /**
     * R8 — Logout ends only its own session: a second login (another device)
     * keeps working and can still refresh.
     */
    public function test_logout_does_not_end_other_sessions(): void
    {
        $customer = Customer::factory()->create();
        $phoneLogin = $this->loginCustomer($customer);
        $laptopLogin = $this->loginCustomer($customer);

        $phoneLogout = $this->withToken($phoneLogin->json('access_token'))->postJson('/api/customer/logout');
        $phoneLogout->assertNoContent();

        $laptopApiCall = $this->withFreshToken($laptopLogin->json('access_token'))->getJson('/api/customer/miners');
        $laptopApiCall->assertOk();

        $laptopRefresh = $this->withFreshToken($laptopLogin->json('refresh_token'))->postJson('/api/customer/refresh');
        $laptopRefresh->assertOk();
    }

    /**
     * R9 — The refresh limit is per account, not per IP: when one customer
     * uses up their refreshes for the minute (config/rate_limits.php, 15), another customer behind the same
     * IP (office, NAT, load balancer) can still refresh.
     */
    public function test_refresh_limit_is_per_account_not_per_ip(): void
    {
        $busyLogin = $this->loginCustomer(Customer::factory()->create());
        $otherLogin = $this->loginCustomer(Customer::factory()->create());

        // The busy customer refreshes up to the limit; each refresh returns the next refresh token.
        $limit = config('rate_limits.refresh.per_account_per_minute');
        $busyRefreshToken = $busyLogin->json('refresh_token');
        for ($i = 0; $i < $limit; $i++) {
            $refreshed = $this->withFreshToken($busyRefreshToken)->postJson('/api/customer/refresh');
            $refreshed->assertOk();

            $busyRefreshToken = $refreshed->json('refresh_token');
        }

        $refreshOverLimit = $this->withFreshToken($busyRefreshToken)->postJson('/api/customer/refresh');
        $refreshOverLimit->assertTooManyRequests();

        $otherCustomerRefresh = $this->withFreshToken($otherLogin->json('refresh_token'))->postJson('/api/customer/refresh');
        $otherCustomerRefresh->assertOk();
    }

    /**
     * Log in an admin through the API (password "password").
     */
    private function loginAdmin(Admin $admin): TestResponse
    {
        $credentials = ['email' => $admin->email, 'password' => 'password'];

        $login = $this->postJson('/api/admin/login', $credentials);
        $login->assertOk();

        return $login;
    }

    /**
     * Log in a customer through the API (password "password").
     */
    private function loginCustomer(Customer $customer): TestResponse
    {
        $credentials = ['email' => $customer->email, 'password' => 'password'];

        $login = $this->postJson('/api/customer/login', $credentials);
        $login->assertOk();

        return $login;
    }

    /**
     * Send the next request with this token as if it were a new HTTP request.
     * Tests reuse one app, and the auth guard would otherwise remember the previous token.
     */
    private function withFreshToken(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }
}
