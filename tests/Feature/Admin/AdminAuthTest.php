<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Authentication and the admin/customer split (scenarios A1–A10).
 *
 * Admins and customers are separate tables. Proves that each login only
 * accepts its own kind of account, that a token can only call its own half
 * of the API, and that tokens expire, can be revoked and that login is rate limited.
 */
class AdminAuthTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A1 — An admin with correct credentials gets an access token and a refresh token.
     *
     * The access token carries only the "admin" ability (opens the admin routes);
     * the refresh token carries only "admin-refresh" (opens /api/admin/refresh, nothing else).
     */
    public function test_admin_can_log_in_and_gets_an_admin_token_pair(): void
    {
        $admin = Admin::factory()->create();
        $credentials = ['email' => $admin->email, 'password' => 'password'];

        $response = $this->postJson('/api/admin/login', $credentials);

        $response->assertOk();
        $response->assertJsonStructure([
            'data' => ['id', 'name', 'email'],
            'token_type', 'access_token', 'access_token_expires_at', 'refresh_token', 'refresh_token_expires_at',
        ]);
        $response->assertJsonPath('data.id', $admin->id);

        $tokenAbilities = $admin->tokens()->orderBy('id')->pluck('abilities')->all();
        $this->assertSame([['admin'], ['admin-refresh']], $tokenAbilities);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_type' => 'admin', 'tokenable_id' => $admin->id]);
    }

    /**
     * A1 (customer) — A customer logs in through the customer login and gets a
     * "customer" access token and a "customer-refresh" refresh token.
     */
    public function test_customer_can_log_in_and_gets_a_customer_token_pair(): void
    {
        $customer = Customer::factory()->create();
        $credentials = ['email' => $customer->email, 'password' => 'password'];

        $response = $this->postJson('/api/customer/login', $credentials);

        $response->assertOk();
        $response->assertJsonStructure(['data' => ['id', 'name', 'email'], 'access_token', 'refresh_token']);
        $response->assertJsonPath('data.id', $customer->id);

        $tokenAbilities = $customer->tokens()->orderBy('id')->pluck('abilities')->all();
        $this->assertSame([['customer'], ['customer-refresh']], $tokenAbilities);
    }

    /**
     * A2 — A wrong password is rejected with 401 and no token is created.
     */
    public function test_wrong_password_returns_401_and_creates_no_token(): void
    {
        $admin = Admin::factory()->create();
        $credentials = ['email' => $admin->email, 'password' => 'wrong-password'];

        $response = $this->postJson('/api/admin/login', $credentials);

        $response->assertUnauthorized();
        $response->assertJsonPath('message', 'Invalid credentials.');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    /**
     * A3 — A customer can't log in through the admin login: the admin login
     * only looks in the admins table.
     *
     * The message is the same as for a wrong password, so the endpoint
     * doesn't reveal that the email exists as a customer.
     */
    public function test_customer_cannot_use_the_admin_login(): void
    {
        $customer = Customer::factory()->create();
        $credentials = ['email' => $customer->email, 'password' => 'password'];

        $response = $this->postJson('/api/admin/login', $credentials);

        $response->assertUnauthorized();
        $response->assertJsonPath('message', 'Invalid credentials.');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    /**
     * A4 — A valid customer token is refused on admin routes (403), and the
     * body is only the message, even with APP_DEBUG on.
     */
    public function test_customer_token_is_rejected_on_admin_routes(): void
    {
        config(['app.debug' => true]); // the body must stay clean even in debug mode
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, ['customer']);

        $response = $this->getJson('/api/admin/customers');

        $response->assertForbidden();
        $response->assertExactJson(['message' => 'Invalid ability provided.']);
    }

    /**
     * A5 — A valid admin token is refused on customer routes (403).
     *
     * Admins must not be able to use the customer pool-change flow.
     */
    public function test_admin_token_is_rejected_on_customer_routes(): void
    {
        $admin = Admin::factory()->create();
        Sanctum::actingAs($admin, ['admin']);

        $response = $this->getJson('/api/customer/miners');

        $response->assertForbidden();
    }

    /**
     * A6 — Without a token, both halves of the API answer 401 (in JSON).
     */
    public function test_request_without_token_returns_401(): void
    {
        $adminResponse = $this->getJson('/api/admin/customers');
        $customerResponse = $this->getJson('/api/customer/miners');

        $adminResponse->assertUnauthorized();
        $customerResponse->assertUnauthorized();
    }

    /**
     * A7 — An access token stops working after 15 minutes (its own expires_at),
     * so a stolen access token is only useful briefly.
     *
     * Uses a real token from the login endpoint, then moves the clock 16 minutes ahead.
     */
    public function test_access_token_older_than_15_minutes_is_rejected(): void
    {
        $admin = Admin::factory()->create();
        $credentials = ['email' => $admin->email, 'password' => 'password'];
        $accessToken = $this->postJson('/api/admin/login', $credentials)->json('access_token');

        $freshCall = $this->withToken($accessToken)->getJson('/api/admin/customers');
        $freshCall->assertOk();

        $this->travel(16)->minutes();
        $this->app['auth']->forgetGuards(); // tests reuse one app; a real next request starts clean

        $expiredCall = $this->withToken($accessToken)->getJson('/api/admin/customers');
        $expiredCall->assertUnauthorized();
    }

    /**
     * A8 — Logout ends the session: its access token AND its refresh token are
     * deleted, so neither can be used again.
     */
    public function test_logout_revokes_the_access_and_refresh_token(): void
    {
        $admin = Admin::factory()->create();
        $credentials = ['email' => $admin->email, 'password' => 'password'];
        $login = $this->postJson('/api/admin/login', $credentials);
        $accessToken = $login->json('access_token');
        $refreshToken = $login->json('refresh_token');

        $logout = $this->withToken($accessToken)->postJson('/api/admin/logout');

        $logout->assertNoContent();
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->app['auth']->forgetGuards();
        $apiCallAfterLogout = $this->withToken($accessToken)->getJson('/api/admin/customers');
        $apiCallAfterLogout->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $refreshAfterLogout = $this->withToken($refreshToken)->postJson('/api/admin/refresh');
        $refreshAfterLogout->assertUnauthorized();
    }

    /**
     * A9 — One login attempt over the per-account limit (config/rate_limits.php,
     * 8 a minute per email + IP) is blocked (429), even with the right password. Slows down password guessing. The body is
     * only "Too Many Attempts." (no stack trace, even with APP_DEBUG on) and
     * the Retry-After header tells the client when to try again.
     */
    public function test_login_is_rate_limited_per_account(): void
    {
        $admin = Admin::factory()->create();
        $wrongCredentials = ['email' => $admin->email, 'password' => 'wrong'];
        $rightCredentials = ['email' => $admin->email, 'password' => 'password'];
        $limit = config('rate_limits.login.per_account_per_minute');

        for ($attempt = 1; $attempt <= $limit; $attempt++) {
            $failedLogin = $this->postJson('/api/admin/login', $wrongCredentials);
            $failedLogin->assertUnauthorized();
        }

        config(['app.debug' => true]); // the body must stay clean even in debug mode
        $loginOverLimit = $this->postJson('/api/admin/login', $rightCredentials);

        $loginOverLimit->assertTooManyRequests();
        $loginOverLimit->assertExactJson(['message' => 'Too Many Attempts.']); // no exception, file or trace
        $loginOverLimit->assertHeader('Retry-After');
    }

    /**
     * A10 — One IP can't try many different emails (credential stuffing): one
     * attempt over the per-IP limit (config/rate_limits.php, 30 a minute) is blocked (429).
     */
    public function test_login_is_rate_limited_per_ip_across_emails(): void
    {
        $limit = config('rate_limits.login.per_ip_per_minute');

        for ($attempt = 1; $attempt <= $limit; $attempt++) {
            $credentials = ['email' => "user{$attempt}@example.com", 'password' => 'wrong'];

            $failedLogin = $this->postJson('/api/admin/login', $credentials);
            $failedLogin->assertUnauthorized();
        }

        $nextCredentials = ['email' => 'another@example.com', 'password' => 'wrong'];
        $loginOverLimit = $this->postJson('/api/admin/login', $nextCredentials);
        $loginOverLimit->assertTooManyRequests();
    }
}
