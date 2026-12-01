<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Resources\CustomerResource;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Customer authentication: /api/customer/login, /refresh and /logout.
 */
class AuthController extends Controller
{
    /**
     * @param  AuthService  $authService  login/refresh/logout logic
     */
    public function __construct(private readonly AuthService $authService) {}

    /**
     * POST /login — returns the customer (in "data") plus an access token (15 min)
     * and a refresh token (7 days) next to it.
     * Only the customers table is checked, so admin credentials fail here (401).
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $email = $request->validated('email');
        $password = $request->validated('password');

        $login = $this->authService->loginCustomer($email, $password);

        $customerResource = new CustomerResource($login['account']);
        $customerResource->additional($login['tokens']); // tokens go next to "data", not inside it

        return $customerResource->response();
    }

    /**
     * POST /refresh — called with the customer refresh token as Bearer.
     * Returns a new token pair; the refresh token that was sent stops working.
     */
    public function refresh(Request $request): JsonResponse
    {
        $customer = $request->user();

        $tokens = $this->authService->refresh($customer);

        $customerResource = new CustomerResource($customer);
        $customerResource->additional($tokens);

        return $customerResource->response();
    }

    /**
     * POST /logout — ends this session (its access and refresh token). 204 No Content.
     */
    public function logout(Request $request): Response
    {
        $customer = $request->user();

        $this->authService->logout($customer);

        return response()->noContent();
    }
}
