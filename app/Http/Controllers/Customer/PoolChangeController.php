<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\ConfirmPoolChangeRequest;
use App\Http\Requests\Customer\RequestPoolChangeRequest;
use App\Http\Resources\MinerResource;
use App\Http\Resources\PendingPoolChangeResource;
use App\Services\PoolChangeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * The owner changes a miner's pool/worker in two steps (request, then confirm with the emailed code).
 * Both routes are rate limited (throttle:pool-change).
 */
class PoolChangeController extends Controller
{
    /**
     * @param  PoolChangeService  $poolChangeService  the two-step change logic
     */
    public function __construct(private readonly PoolChangeService $poolChangeService) {}

    /**
     * POST /miners/{miner}/pool-change — step 1.
     * 202 Accepted: the code is emailed, nothing changes until it is confirmed.
     */
    public function request(RequestPoolChangeRequest $request, int $miner): JsonResponse
    {
        $customer = $request->user();
        $data = $request->validated();

        $pendingChange = $this->poolChangeService->requestChange($customer, $miner, $data);
        $pendingChangeResource = new PendingPoolChangeResource($pendingChange);

        return $pendingChangeResource->response()->setStatusCode(Response::HTTP_ACCEPTED);
    }

    /**
     * POST /pool-changes/{pendingChange}/confirm — step 2.
     * 200 with the updated miner, or 422 when the code can't be used.
     */
    public function confirm(ConfirmPoolChangeRequest $request, int $pendingChange): MinerResource
    {
        $customer = $request->user();
        $code = $request->validated('code');
        $clientIp = $request->ip();

        $updatedMiner = $this->poolChangeService->confirmChange($customer, $pendingChange, $code, $clientIp);

        return new MinerResource($updatedMiner);
    }
}
