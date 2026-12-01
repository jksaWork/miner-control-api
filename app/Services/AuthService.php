<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\Customer;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Login, token refresh and logout for admins and customers (Sanctum tokens).
 * Admins and customers are separate tables, so each login only looks in its own table.
 *
 * Every login starts a "session" that owns two tokens:
 * - access token  (name "access:{session}"):  calls the API, ability "admin" or "customer",
 *                                             lives 15 minutes;
 * - refresh token (name "refresh:{session}"): can only call /refresh, ability
 *                                             "admin-refresh" or "customer-refresh", lives 7 days.
 *
 * Refreshing replaces both tokens of the session (the old refresh token works
 * only once). Logout deletes both. Other sessions (other devices) are not touched.
 */
class AuthService
{
    /**
     * Log in an admin and start a new session.
     *
     * @param  string  $email  login email
     * @param  string  $password  plain password from the request
     * @return array{account: Admin, tokens: array<string, string>} the admin and the new token pair
     *
     * @throws AuthenticationException when the email or password is wrong (HTTP 401)
     */
    public function loginAdmin(string $email, string $password): array
    {
        $admin = Admin::query()->where('email', $email)->first();

        $this->checkPassword($admin, $password);

        $session = $this->newSessionId();
        $tokens = $this->issueTokenPair($admin, $session);

        return ['account' => $admin, 'tokens' => $tokens];
    }

    /**
     * Log in a customer and start a new session.
     *
     * @param  string  $email  login email
     * @param  string  $password  plain password from the request
     * @return array{account: Customer, tokens: array<string, string>} the customer and the new token pair
     *
     * @throws AuthenticationException when the email or password is wrong (HTTP 401)
     */
    public function loginCustomer(string $email, string $password): array
    {
        $customer = Customer::query()->where('email', $email)->first();

        $this->checkPassword($customer, $password);

        $session = $this->newSessionId();
        $tokens = $this->issueTokenPair($customer, $session);

        return ['account' => $customer, 'tokens' => $tokens];
    }

    /**
     * Swap the refresh token used for this request for a new token pair
     * in the same session.
     *
     * The old refresh token and the session's old access token are deleted.
     * The delete is the guard against reuse: if two requests send the same
     * refresh token at once, only one of them deletes it and gets new tokens.
     *
     * @param  Admin|Customer  $account  the owner of the refresh token
     * @return array<string, string> the new token pair
     *
     * @throws AuthenticationException when the refresh token was already used (HTTP 401)
     */
    public function refresh(Admin|Customer $account): array
    {
        /** @var PersonalAccessToken $refreshToken */
        $refreshToken = $account->currentAccessToken();
        $session = $this->sessionOf($refreshToken);

        $newTokens = DB::transaction(function () use ($account, $refreshToken, $session) {
            $deletedCount = PersonalAccessToken::query()->whereKey($refreshToken->id)->delete();

            $alreadyUsed = $deletedCount === 0;
            if ($alreadyUsed) {
                throw new AuthenticationException('Invalid refresh token.');
            }

            $oldAccessTokenName = $this->accessTokenName($session);
            $account->tokens()->where('name', $oldAccessTokenName)->delete();

            return $this->issueTokenPair($account, $session);
        });

        return $newTokens;
    }

    /**
     * End the session of the access token used for this request: its access
     * token and its refresh token are deleted. The account's other devices stay logged in.
     *
     * @param  Admin|Customer  $account  the authenticated admin or customer
     */
    public function logout(Admin|Customer $account): void
    {
        $token = $account->currentAccessToken();

        if (! $token instanceof PersonalAccessToken) {
            return; // not a stored token (e.g. Sanctum::actingAs in tests): nothing to delete
        }

        $session = $this->sessionOf($token);
        $sessionTokenNames = [$this->accessTokenName($session), $this->refreshTokenName($session)];

        // The token used for this request, plus both tokens of its session.
        $account->tokens()->whereKey($token->id)->delete();
        $account->tokens()->whereIn('name', $sessionTokenNames)->delete();
    }

    /**
     * Create the access + refresh tokens of one session.
     *
     * The ability comes from the account type ("admin" / "customer", see the
     * morph map in AppServiceProvider), so an admin can never get a customer token.
     *
     * @param  Admin|Customer  $account  the token owner
     * @param  string  $session  id that links the two tokens of one login
     * @return array{token_type: string, access_token: string, access_token_expires_at: string, refresh_token: string, refresh_token_expires_at: string}
     */
    private function issueTokenPair(Admin|Customer $account, string $session): array
    {
        $accountType = $account->getMorphClass(); // "admin" or "customer"

        $accessAbilities = [$accountType];
        $refreshAbilities = ["{$accountType}-refresh"];

        $accessExpiresAt = now()->addMinutes(config('sanctum.access_token_minutes'));
        $refreshExpiresAt = now()->addDays(config('sanctum.refresh_token_days'));

        $accessToken = $account->createToken($this->accessTokenName($session), $accessAbilities, $accessExpiresAt);
        $refreshToken = $account->createToken($this->refreshTokenName($session), $refreshAbilities, $refreshExpiresAt);

        return [
            'token_type' => 'Bearer',
            'access_token' => $accessToken->plainTextToken,
            'access_token_expires_at' => $accessExpiresAt->toIso8601String(),
            'refresh_token' => $refreshToken->plainTextToken,
            'refresh_token_expires_at' => $refreshExpiresAt->toIso8601String(),
        ];
    }

    /**
     * A new random id that links the two tokens of one login.
     */
    private function newSessionId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * Stored name of a session's access token.
     *
     * @param  string  $session  the session id
     */
    private function accessTokenName(string $session): string
    {
        return "access:{$session}";
    }

    /**
     * Stored name of a session's refresh token.
     *
     * @param  string  $session  the session id
     */
    private function refreshTokenName(string $session): string
    {
        return "refresh:{$session}";
    }

    /**
     * Fail the login unless the account exists and the password matches.
     *
     * An unknown email and a wrong password give the same error, so the
     * login endpoint does not reveal which emails exist.
     *
     * @param  Admin|Customer|null  $account  the account found by email, or null
     * @param  string  $password  plain password from the request
     *
     * @throws AuthenticationException
     */
    private function checkPassword(Admin|Customer|null $account, string $password): void
    {
        $accountExists = $account !== null;
        $passwordMatches = $accountExists && Hash::check($password, $account->password);

        if (! $passwordMatches) {
            throw new AuthenticationException('Invalid credentials.');
        }
    }

    /**
     * The session id stored in a token name ("access:{session}" / "refresh:{session}").
     *
     * @param  PersonalAccessToken  $token  a token created by issueTokenPair()
     */
    private function sessionOf(PersonalAccessToken $token): string
    {
        return Str::after($token->name, ':');
    }
}
