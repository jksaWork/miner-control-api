<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Resources\AdminResource;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Admin authentication: /api/admin/login, /refresh and /logout.
 */
class AdminAuthController extends Controller
{
    /**
     * @param  AuthService  $authService  login/refresh/logout logic
     */
    public function __construct(private readonly AuthService $authService) {}

    /**
     * POST /login — returns the admin (in "data") plus an access token (15 min)
     * and a refresh token (7 days) next to it.
     * Only the admins table is checked, so customer credentials fail here (401).
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $email = $request->validated('email');
        $password = $request->validated('password');

        $login = $this->authService->loginAdmin($email, $password);

        $adminResource = new AdminResource($login['account']);
        $adminResource->additional($login['tokens']); // tokens go next to "data", not inside it

        return $adminResource->response();
    }

    /**
     * POST /refresh — called with the admin refresh token as Bearer.
     * Returns a new token pair; the refresh token that was sent stops working.
     */
    public function refresh(Request $request): JsonResponse
    {
        $admin = $request->user();

        $tokens = $this->authService->refresh($admin);

        $adminResource = new AdminResource($admin);
        $adminResource->additional($tokens);

        return $adminResource->response();
    }

    /**
     * POST /logout — ends this session (its access and refresh token). 204 No Content.
     */
    public function logout(Request $request): Response
    {
        $admin = $request->user();

        $this->authService->logout($admin);

        return response()->noContent();
    }
}
